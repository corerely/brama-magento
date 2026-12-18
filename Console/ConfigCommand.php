<?php

declare(strict_types=1);

namespace Brama\Waf\Console;

use Brama\LocalSettings;
use Brama\Rules;
use Brama\RulesError;
use Brama\Waf\Model\Engine;
use Brama\Waf\Model\EnvSettings;
use Brama\Waf\Model\RootGuard;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/magento brama:config [KEY value] [--sync]`: the local settings in env.php. With no
 * argument, lists them with the secrets masked. With a key and a value, writes it through
 * Magento's deployment-config writer and marks it as set by hand, so that brama:connect run again
 * keeps it. The rules take it at the next sync, or at once with --sync, which compiles it from the
 * stored bundle when Brama Cloud cannot be reached.
 */
class ConfigCommand extends BramaCommand
{
    public function __construct(
        RootGuard $rootGuard,
        private readonly EnvSettings $settings,
        private readonly Engine $engine,
    ) {
        parent::__construct($rootGuard);
    }

    protected function configure(): void
    {
        $this->setName('brama:config')
            ->setDescription('List the local settings, or set one: KEY value')
            ->addArgument('key', InputArgument::OPTIONAL, 'The setting, such as USE_REAL_IP')
            ->addArgument('value', InputArgument::OPTIONAL, 'Its new value')
            ->addOption('sync', null, InputOption::VALUE_NONE, 'Apply it to the rules now rather than at the next sync');
    }

    protected function perform(InputInterface $input, OutputInterface $output): int
    {
        $key = $input->getArgument('key');
        $value = $input->getArgument('value');
        if ($key === null && !$input->getOption('sync')) {
            $this->list($output);

            return Command::SUCCESS;
        }
        if ($key === null || $value === null) {
            self::errors($output)->writeln('Usage: brama:config KEY value [--sync]');

            return Command::INVALID;
        }

        try {
            $this->settings->set((string) $key, (string) $value);
        } catch (\InvalidArgumentException $e) {
            self::errors($output)->writeln("Nothing was written: {$e->getMessage()}");

            return Command::FAILURE;
        }
        $output->writeln("Wrote {$key} into the " . EnvSettings::SECTION . ' section of ' . EnvSettings::SOURCE
            . (\in_array($key, EnvSettings::ALWAYS_REPLACED, true) ? '; brama:connect run again replaces it.' : '; brama:connect run again keeps it.'));
        if (!$input->getOption('sync')) {
            $output->writeln('The next sync applies it; brama:config --sync applies it now.');

            return Command::SUCCESS;
        }

        $synced = self::relay($output, fn ($out, $err): int => $this->engine->sync(time(), $err));
        if (!$this->rulesHoldTheSettings()) {
            self::errors($output)->writeln('The rules do not have it yet, as sync failed; the next sync that succeeds applies it.');

            return Command::FAILURE;
        }
        $output->writeln($synced === 0
            ? 'Applied: the rules have it now.'
            : 'Applied: the rules have it now, compiled from the stored bundle, as sync could not get one from Brama Cloud.');

        return Command::SUCCESS;
    }

    /** Every local setting: its value in env.php, or its default; the secrets masked. */
    private function list(OutputInterface $output): void
    {
        $stored = $this->settings->section();
        $setByHand = $this->settings->setByHand();
        $width = max(array_map('strlen', array_keys(LocalSettings::DEFAULTS)));
        foreach (LocalSettings::DEFAULTS as $key => $default) {
            $value = $stored[$key] ?? null;
            $shown = $value === null ? ltrim("{$default} (default)") : EnvSettings::shown($key, $value);
            if (\in_array($key, $setByHand, true)) {
                $shown .= ' (set by hand)';
            }
            $output->writeln(rtrim(str_pad($key, $width + 2) . $shown), OutputInterface::OUTPUT_RAW);
        }
        foreach (array_diff_key($stored, LocalSettings::DEFAULTS) as $key => $value) {
            $output->writeln("{$key} is not a local setting; sync refuses the section until it is removed from " . EnvSettings::SOURCE . '.');
        }
    }

    /** Whether the rules in effect hold what the local settings put in them. */
    private function rulesHoldTheSettings(): bool
    {
        $rules = Rules::load($this->engine->paths());
        if ($rules instanceof RulesError) {
            return false;
        }
        $sections = ($this->settings->loader())()->sections();
        foreach (['real_ip', 'redis'] as $name) {
            if ($rules->section($name) != ($sections[$name] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
