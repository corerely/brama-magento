<?php

declare(strict_types=1);

namespace Brama\Waf\Console;

use Brama\Rules;
use Brama\RulesError;
use Brama\SelfCheck\Result;
use Brama\Ship\Ship;
use Brama\Waf\Model\Engine;
use Brama\Waf\Model\EnvSettings;
use Brama\Waf\Model\HomePages;
use Brama\Waf\Model\RedisSettings;
use Brama\Waf\Model\RootGuard;
use Magento\Framework\App\DeploymentConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/magento brama:connect <site key>`: the one step after `composer require` and
 * `setup:upgrade`. Writes the local settings into env.php (the site key, Brama Cloud's URL, Redis
 * from Magento's own cache settings, the store views' home pages to self-check), creates the data
 * directory, ships the status so that Brama Cloud sees the agent at once, then tries sync every
 * 10 s for up to 90 s and self-checks the first bundle. A bundle that has not come by then is
 * left to cron.
 *
 * Run again, it replaces the key and the URL, works the other settings out again and keeps those
 * set by hand; --reset works out every one and forgets which were set by hand.
 */
class ConnectCommand extends BramaCommand
{
    public const WAIT_SECONDS = 90;

    public const RETRY_SECONDS = 10;

    public const DEFAULT_CLOUD_URL = 'https://api.bramaweb.com';

    /** The settings connect works out. Any other is left as it is, unless --reset. */
    private const KEYS = ['BRAMA_CLOUD_URL', 'SITE_KEY', ...RedisSettings::KEYS, 'SELF_CHECK_URLS'];

    public function __construct(
        RootGuard $rootGuard,
        private readonly EnvSettings $settings,
        private readonly Engine $engine,
        private readonly DeploymentConfig $config,
        private readonly HomePages $homePages,
    ) {
        parent::__construct($rootGuard);
    }

    protected function configure(): void
    {
        $this->setName('brama:connect')
            ->setDescription('Connect this shop to Brama Cloud with the site key, and fetch its first bundle')
            ->addArgument('site-key', InputArgument::REQUIRED, 'The site key Brama Cloud gave for this site')
            ->addOption('cloud-url', null, InputOption::VALUE_REQUIRED, "Brama Cloud's https:// URL; when left out, the one env.php holds, else " . self::DEFAULT_CLOUD_URL)
            ->addOption('reset', null, InputOption::VALUE_NONE, 'Work out every local setting again, including those set by hand');
    }

    protected function perform(InputInterface $input, OutputInterface $output): int
    {
        $started = time();
        $errors = self::errors($output);
        $cloudUrl = $input->getOption('cloud-url') ?? $this->settings->section()['BRAMA_CLOUD_URL'] ?? self::DEFAULT_CLOUD_URL;

        $redis = RedisSettings::fromEnv($this->config->get('cache'), $this->config->get('session'));
        $pages = $this->homePages->pick();
        $computed = ['BRAMA_CLOUD_URL' => rtrim((string) $cloudUrl, '/'), 'SITE_KEY' => (string) $input->getArgument('site-key')]
            + $redis->settings
            + ($pages['urls'] === [] ? [] : ['SELF_CHECK_URLS' => implode(' ', $pages['urls'])]);
        [$settings, $setByHand, $kept] = $this->merge($computed, (bool) $input->getOption('reset'));
        try {
            $this->settings->replace($settings, $setByHand);
        } catch (\InvalidArgumentException $e) {
            $errors->writeln("Nothing was written: {$e->getMessage()}");

            return Command::FAILURE;
        }
        $output->writeln('Wrote the local settings into the ' . EnvSettings::SECTION . ' section of ' . EnvSettings::SOURCE . '.');
        $output->writeln($redis->said);
        $output->writeln($pages['urls'] === [] ? 'No active store view: nothing to self-check.' : 'The self-check requests ' . implode(', ', $pages['urls']) . '.');
        if ($pages['left_out'] !== []) {
            $output->writeln('Not self-checked, as the self-check takes at most ' . \count($pages['urls']) . ' home pages: the store views ' . implode(', ', $pages['left_out']) . '.');
        }
        if ($kept !== []) {
            $output->writeln('Kept as set by hand: ' . implode(', ', $kept) . '. brama:connect --reset works them out again.');
        }

        $paths = $this->engine->paths();
        // A storefront request before connect makes the engine create the directory with
        // php-fpm's umask, often 0755, so an existing one is made private too.
        if (!is_dir($paths->dataDir) && !@mkdir($paths->dataDir, 0o750, true) && !is_dir($paths->dataDir)) {
            $errors->writeln("Cannot create the data directory {$paths->dataDir}");

            return Command::FAILURE;
        }
        if (!@chmod($paths->dataDir, 0o750)) {
            $errors->writeln("Cannot make the data directory {$paths->dataDir} private (0750); its owner must run brama:connect");

            return Command::FAILURE;
        }

        if ($this->ship($errors) !== Ship::SENT) {
            $errors->writeln('Brama Cloud did not get the status; check the site key and that this server reaches Brama Cloud, then run brama:connect again.');

            return Command::FAILURE;
        }
        $output->writeln('Brama Cloud has the agent\'s status.');

        $deadline = microtime(true) + self::WAIT_SECONDS;
        $output->writeln('Waiting up to ' . self::WAIT_SECONDS . ' s for the first bundle...');
        while (true) {
            $this->sync($errors);
            if ($this->bundleApplied($paths->syncStatus())) {
                break;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                $output->writeln('No bundle yet; Magento\'s cron will apply it once Brama Cloud has signed one. Until then the engine lets every request through.');

                return Command::SUCCESS;
            }
            // The last try is at the deadline, so that connect waits the whole WAIT_SECONDS:
            // time() would cut up to a second off it.
            usleep((int) ceil(min(self::RETRY_SECONDS, $left) * 1_000_000));
        }

        $rules = Rules::load($paths);
        $output->writeln($rules instanceof RulesError
            ? "The bundle applied, but the rules do not load: {$rules->value}"
            : "Connected: the agent runs in {$rules->mode->value} mode.");
        if (isset($settings['SELF_CHECK_URLS'])) {
            $output->writeln($this->selfCheck($paths->selfCheckStatus(), $started, $errors));
        }
        // Shipped again, so that Brama Cloud shows the mode the agent now runs, not "off", and
        // the self-check's result.
        $this->ship($errors);

        return Command::SUCCESS;
    }

    /**
     * The section to write: the settings worked out, except those set by hand, which keep their
     * stored value, and the other stored settings; with $reset, only the settings worked out.
     *
     * @param array<string, string> $computed
     * @return array{array<string, string>, list<string>, list<string>} the settings, the keys set
     *         by hand, and those of them whose stored value differs from the one worked out
     */
    private function merge(array $computed, bool $reset): array
    {
        if ($reset) {
            return [$computed, [], []];
        }
        $stored = $this->settings->section();
        $setByHand = $this->settings->setByHand();
        $settings = $computed + array_diff_key($stored, array_flip(self::KEYS));
        $kept = [];
        foreach (array_diff(array_intersect($setByHand, self::KEYS), EnvSettings::ALWAYS_REPLACED) as $key) {
            if (($stored[$key] ?? null) === ($computed[$key] ?? null)) {
                continue;
            }
            $kept[] = $key;
            if (isset($stored[$key])) {
                $settings[$key] = $stored[$key];
            } else {
                unset($settings[$key]);
            }
        }

        return [$settings, $setByHand, $kept];
    }

    /**
     * The first bundle's self-check: sync runs one when the rules change, and connect runs one
     * when sync did not, as when the bundle was already there.
     */
    private function selfCheck(string $status, int $since, OutputInterface $errors): string
    {
        $check = $this->readJson($status);
        if (!\is_array($check) || ($check['checked_at'] ?? 0) < $since) {
            self::relay($errors, fn ($out, $err): int => $this->engine->selfCheck(time(), $err));
            $check = $this->readJson($status);
        }
        if (!\is_array($check)) {
            return 'The self-check did not run.';
        }

        return ($check['result'] ?? null) === Result::Passed->value
            ? "Self-check passed: {$check['message']}."
            : "Self-check {$check['result']}: {$check['message']}";
    }

    private function ship(OutputInterface $errors): int
    {
        return self::relay($errors, fn ($out, $err): int => $this->engine->ship(time(), $err));
    }

    private function sync(OutputInterface $errors): int
    {
        return self::relay($errors, fn ($out, $err): int => $this->engine->sync(time(), $err));
    }

    private function bundleApplied(string $syncStatus): bool
    {
        $status = $this->readJson($syncStatus);

        return \is_array($status) && ($status['result'] ?? null) === 'applied' && isset($status['bundle']);
    }

    private function readJson(string $file): mixed
    {
        clearstatcache(true, $file);

        return json_decode((string) @file_get_contents($file), true);
    }
}
