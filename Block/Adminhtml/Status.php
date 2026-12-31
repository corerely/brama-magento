<?php

declare(strict_types=1);

namespace Brama\Waf\Block\Adminhtml;

use Brama\Waf\Model\CronSchedule;
use Brama\Waf\Model\Engine;
use Brama\Waf\Model\EnvSettings;
use Brama\Waf\Model\KillSwitch;
use Brama\Waf\Model\LocalTime;
use Brama\Waf\Model\StatusDetails;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

/**
 * The admin page (H7.5): what brama:status reports, read from the data directory, when cron runs
 * sync, ship and crawler checks next, the last events, and, for a user allowed Brama_Waf::kill_switch, the kill
 * switch and the full status as JSON. Times are in the shop's timezone. It sets no policy:
 * policy is set only in Brama Cloud.
 */
class Status extends Template
{
    /** @var array<string, mixed>|null */
    private ?array $status = null;

    private ?LocalTime $time = null;

    /** @var array<string, array<string, mixed>> */
    private array $jobs = [];

    /** @param array<string, mixed> $data */
    public function __construct(
        Context $context,
        private readonly Engine $engine,
        private readonly EnvSettings $settings,
        private readonly KillSwitch $killSwitch,
        private readonly CronSchedule $cron,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    public function time(): LocalTime
    {
        return $this->time ??= LocalTime::in($this->_localeDate->getConfigTimezone(), time());
    }

    /**
     * The banner at the top: one word for the state and a sentence on what it means.
     *
     * @return array{tone: 'ok'|'info'|'warn'|'danger'|'idle', title: string, text: string}
     */
    public function health(): array
    {
        $problems = \count($this->problems());
        $attention = $problems === 0 ? '' : ' ' . ($problems === 1 ? (string) __('1 problem needs a look.') : (string) __('%1 problems need a look.', $problems));

        return match (true) {
            !$this->isConnected() => ['tone' => 'idle', 'title' => (string) __('Not connected'),
                'text' => (string) __('Run bin/magento brama:connect with the site key from Brama Cloud.')],
            $this->killSwitchIsOn() => ['tone' => 'danger', 'title' => (string) __('Off: the kill switch is on'),
                'text' => (string) __('Every request goes through unchecked until the kill switch is turned off.')],
            $this->mode() === 'block' => ['tone' => $problems === 0 ? 'ok' : 'warn', 'title' => (string) __('Protecting'),
                'text' => (string) __('Brama checks every request and blocks what the policy says.') . $attention],
            $this->mode() === 'detect' => ['tone' => $problems === 0 ? 'info' : 'warn', 'title' => (string) __('Watching only'),
                'text' => (string) __('Brama records what it would block and lets every request through. Block mode is set in Brama Cloud.') . $attention],
            default => ['tone' => 'danger', 'title' => (string) __('Off: no rules loaded'),
                'text' => (string) __('Every request goes through unchecked.') . $attention],
        };
    }

    public function isConnected(): bool
    {
        return ($this->settings->section()['SITE_KEY'] ?? '') !== '';
    }

    public function siteKey(): string
    {
        $key = $this->settings->section()['SITE_KEY'] ?? '';

        return $key === '' ? 'None' : EnvSettings::shown('SITE_KEY', $key);
    }

    /** Whether the agent reaches Brama Cloud, from the last sync and ship. */
    public function connection(): string
    {
        if (!$this->isConnected()) {
            return 'Not connected: run bin/magento brama:connect';
        }
        $sync = $this->run('sync');
        $ship = $this->run('ship');

        return match (true) {
            ($sync['result'] ?? null) === 'failed' => 'Sync is failing: ' . self::text($sync['error'] ?? null),
            ($ship['result'] ?? null) === 'failed' => 'Ship is failing: ' . self::text($ship['error'] ?? null),
            ($sync['result'] ?? null) === 'no_bundle' => 'Connected; Brama Cloud has no bundle for this site yet',
            $sync === null && $ship === null => 'Not synced yet: cron runs sync and ship each minute',
            default => 'Connected',
        };
    }

    /** off, detect or block, as brama:status reports it. */
    public function mode(): string
    {
        return self::text($this->status()['state'] ?? null);
    }

    /**
     * The last cron job, how it went, and when Magento's cron runs it next.
     *
     * @param 'sync'|'ship'|'crawlers' $name
     * @return array{last: int|null, result: string|null, tone: string, error: string|null, failing_since: int|null, next: int|null, stalled_since: int|null, schedule_known: bool, waiting: int}
     */
    public function job(string $name): array
    {
        return $this->jobs[$name] ??= $this->readJob($name);
    }

    /**
     * @param 'sync'|'ship'|'crawlers' $name
     * @return array{last: int|null, result: string|null, tone: string, error: string|null, failing_since: int|null, next: int|null, stalled_since: int|null, schedule_known: bool, waiting: int}
     */
    private function readJob(string $name): array
    {
        $run = $this->run($name) ?? [];
        $result = \is_string($run['result'] ?? null) ? $run['result'] : null;
        $plan = $this->cron->plan("brama_{$name}", $this->time()->now());
        $timestamp = $run[$name === 'crawlers' ? 'time' : 'last_attempt'] ?? null;
        $last = \is_int($timestamp) ? $timestamp : null;
        // As brama:status counts a run late (Status::STALE_SECONDS).
        $stale = $last !== null && $last < $this->time()->now() - \Brama\Status\Status::STALE_SECONDS;

        return [
            'last' => $last,
            'result' => $stale && $result !== 'failed' ? 'stale' : $result,
            'tone' => match ($stale && $result !== 'failed' ? 'stale' : $result) {
                'applied', 'sent', 'checked' => 'ok',
                'stale' => 'warn',
                'no_bundle' => 'warn',
                'failed' => 'danger',
                default => 'idle',
            },
            'error' => \is_string($run['error'] ?? null) ? $run['error'] : null,
            'failing_since' => \is_int($run['failing_since'] ?? null) ? $run['failing_since'] : null,
            'next' => $plan['next'] ?? null,
            'stalled_since' => $plan['stalled_since'] ?? null,
            'schedule_known' => $plan !== null,
            'waiting' => \is_int($run['outbox']['batches'] ?? null) ? $run['outbox']['batches'] : 0,
        ];
    }

    /**
     * When cron runs a job next, as the page shows it.
     *
     * @param array{next: int|null, stalled_since: int|null, schedule_known: bool} $job from job()
     * @return array{tone: 'ok'|'warn'|'idle', text: string, at: int|null}
     */
    public function next(array $job): array
    {
        return match (true) {
            !$this->isConnected() => ['tone' => 'idle', 'text' => (string) __('After brama:connect'), 'at' => null],
            $job['stalled_since'] !== null => ['tone' => 'warn', 'text' => (string) __('Overdue: cron is not running'), 'at' => null],
            $job['next'] !== null && $job['next'] <= $this->time()->now() => ['tone' => 'ok', 'text' => (string) __('Due now'), 'at' => $job['next']],
            $job['next'] !== null => ['tone' => 'ok', 'text' => $this->time()->relative($job['next']), 'at' => $job['next']],
            !$job['schedule_known'] => ['tone' => 'idle', 'text' => (string) __('Unknown'), 'at' => null],
            default => ['tone' => 'warn', 'text' => (string) __("Not scheduled: is Magento's cron running?"), 'at' => null],
        };
    }

    /** A cron job result as the page shows it. */
    public static function resultLabel(?string $result): string
    {
        return match ($result) {
            'applied' => 'Up to date',
            'no_bundle' => 'No policy yet',
            'sent' => 'Sent',
            'checked' => 'Completed',
            'stale' => 'Stale',
            'failed' => 'Failing',
            null => 'Never',
            default => ucfirst(str_replace('_', ' ', $result)),
        };
    }

    /** off, detect or block, as the page shows it. */
    public function modeLabel(): string
    {
        return match ($this->mode()) {
            'block' => 'Block',
            'detect' => 'Detect',
            'off' => 'Off',
            default => 'Unknown',
        };
    }

    /**
     * The bundle the rules were last compiled from: its policy version and when Brama Cloud
     * signed it and until when it is good.
     *
     * @return array{version: int|null, issued_at: int|null, expires_at: int|null}
     */
    public function bundle(): array
    {
        $bundle = $this->run('sync')['bundle'] ?? null;

        return [
            'version' => \is_int($this->status()['policy_version'] ?? null) ? $this->status()['policy_version'] : null,
            'issued_at' => \is_int($bundle['issued_at'] ?? null) ? $bundle['issued_at'] : null,
            'expires_at' => \is_int($bundle['expires_at'] ?? null) ? $bundle['expires_at'] : null,
        ];
    }

    /** The policy version of the bundle the rules were last compiled from. */
    public function bundleVersion(): string
    {
        $version = $this->bundle()['version'];

        return $version === null ? 'None' : (string) $version;
    }

    /**
     * The check sync runs on the shop's own pages after the rules change.
     *
     * @return array{result: string|null, at: int|null, message: string|null}
     */
    public function selfCheck(): array
    {
        $check = $this->status()['self_check'] ?? null;

        return [
            'result' => \is_string($check['result'] ?? null) ? $check['result'] : null,
            'at' => \is_int($check['checked_at'] ?? null) ? $check['checked_at'] : null,
            'message' => \is_string($check['message'] ?? null) ? $check['message'] : null,
        ];
    }

    /** @return array{checked: ?int, verified: ?int, unanswered: ?int, pending: ?int} */
    public function crawlerCounts(): array
    {
        $run = $this->run('crawlers');
        $count = static fn (string $key): ?int => \is_int($run[$key] ?? null) ? $run[$key] : null;

        return [
            'checked' => $count('checked'),
            'verified' => $count('verified'),
            'unanswered' => $count('unanswered'),
            'pending' => StatusDetails::pending($this->engine->paths()),
        ];
    }

    /** @return array{driver: string, down: bool, server: ?string, database: ?int} */
    public function storage(): array
    {
        $driver = self::text($this->status()['store']['driver'] ?? null);
        $version = $this->status()['rules']['version'] ?? null;
        $redis = $driver === 'redis' && \is_string($version)
            ? StatusDetails::redis($this->engine->paths(), $version)
            : ['server' => null, 'database' => null];

        return [
            'driver' => $driver,
            'down' => ($this->status()['store']['redis_down'] ?? false) === true,
        ] + $redis;
    }

    /**
     * Where the engine and the module live and which files the engine reads and writes, for whoever
     * has to look on the server. A path that should exist and does not is marked missing; the
     * data directory is marked when PHP cannot write to it.
     *
     * @return list<array{key: string, label: string, path: string, note: string, warn: bool}>
     */
    public function files(): array
    {
        $paths = $this->engine->paths();
        $agentDir = $this->engine->agentDir();
        $prepend = (string) ini_get('auto_prepend_file');
        $configured = get_cfg_var(\Brama\Paths::DATA_DIR_INI);
        $version = $this->status()['rules']['version'] ?? null;
        $rules = \is_string($version) ? $paths->rulesDir() . '/' . \Brama\Rules::fileName($version) : $paths->rulesDir();
        $waiting = $this->job('ship')['waiting'];

        $row = static fn (string $key, string $label, string $path, string $note, bool $warn = false): array
            => ['key' => $key, 'label' => $label, 'path' => $path, 'note' => $note, 'warn' => $warn];

        return [
            $row('engine', (string) __('Engine'), $agentDir, $prepend === $agentDir . '/prepend.php'
                ? (string) __('Loaded first, by auto_prepend_file')
                : (string) __("Loaded by Composer's autoload.files. bin/magento brama:prepend prints the line that loads it first.")),
            $row('module', (string) __('Module'), \dirname(__DIR__, 2), (string) __('Brama_Waf: this page, cron and bin/magento')),
            $row('data-dir', (string) __('Data directory'), $paths->dataDir, !is_dir($paths->dataDir)
                ? (string) __('Missing')
                : (!is_writable($paths->dataDir)
                    ? (string) __('PHP cannot write here: sync, ship and the event log stop')
                    : (\is_string($configured) && $configured !== ''
                        ? (string) __('Set by brama.data_dir in php.ini')
                        : (string) __('The default; brama.data_dir in php.ini moves it'))),
                !is_dir($paths->dataDir) || !is_writable($paths->dataDir)),
            $row('policy', (string) __('Policy'), $paths->bundle(), is_file($paths->bundle())
                ? (string) __('The signed bundle from Brama Cloud, as sync last received it')
                : (string) __('Missing: sync has not received a bundle yet'), !is_file($paths->bundle())),
            $row('rules', (string) __('Rules'), $rules, \is_string($version)
                ? (string) __('Compiled from the policy; the engine reads it on every request')
                : (string) __('Missing: no rules compiled yet'), !\is_string($version)),
            $row('settings', (string) __('Local settings'), $this->_filesystem->getDirectoryRead(\Magento\Framework\App\Filesystem\DirectoryList::CONFIG)->getAbsolutePath('env.php'),
                (string) __('The brama section; bin/magento brama:config shows it')),
            $row('event-log', (string) __('Event log'), $paths->eventLog(), (string) __('Events not yet shipped; ship takes them from here')),
            $row('outbox', (string) __('Outbox'), $paths->outboxDir(), match ($waiting) {
                0 => (string) __('Nothing waiting to be sent'),
                1 => (string) __('1 batch waiting to be sent'),
                default => (string) __('%1 batches waiting to be sent', $waiting),
            }),
            $row('kill-switch-file', (string) __('Kill switch file'), $paths->killSwitch(), $this->killSwitchIsOn()
                ? (string) __('Present: the engine lets every request through')
                : (string) __('Absent. Creating it turns the engine off, even when the admin is down'), $this->killSwitchIsOn()),
        ];
    }

    /**
     * The status as brama:status prints it, from the same snapshot as the rest of the page; null
     * if it cannot be encoded.
     */
    public function statusJson(): ?string
    {
        return Engine::statusJson($this->status());
    }

    public function agentId(): string
    {
        return self::text($this->status()['agent_id'] ?? null);
    }

    public function host(): string
    {
        return self::text($this->status()['host'] ?? null);
    }

    /**
     * What is wrong, in local time: a stalled cron first, then what brama:status reports.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = array_map($this->time()->localize(...), array_values(array_filter($this->status()['problems'] ?? [], 'is_string')));
        if (!$this->isConnected()) {
            return $problems;
        }
        $stalled = array_filter([$this->job('sync')['stalled_since'], $this->job('ship')['stalled_since'], $this->job('crawlers')['stalled_since']]);
        if ($stalled !== []) {
            array_unshift($problems, (string) __(
                "At least one Brama cron job has been overdue since %1. Check that the crontab runs bin/magento cron:run (bin/magento cron:install).",
                $this->time()->date(min($stalled)),
            ));
        }

        return $problems;
    }

    public function killSwitchIsOn(): bool
    {
        return $this->killSwitch->isOn();
    }

    public function canUseKillSwitch(): bool
    {
        return $this->_authorization->isAllowed(KillSwitch::ACL_RESOURCE);
    }

    public function killSwitchUrl(): string
    {
        return $this->getUrl('brama/status/toggle');
    }

    /** @return list<array<string, mixed>> the last 20 events, newest first */
    public function events(): array
    {
        return $this->engine->recentEvents();
    }

    /**
     * An event's field as text for the page; the template escapes it.
     *
     * @param array<string, mixed> $event
     */
    public static function field(array $event, string $name): string
    {
        $value = $event[$name] ?? null;

        return \is_scalar($value) ? (string) $value : '';
    }

    /** @param array<string, mixed> $event */
    public static function eventTime(array $event): ?int
    {
        return \is_int($event['date'] ?? null) ? $event['date'] : null;
    }

    /** @return array<string, mixed> */
    private function status(): array
    {
        return $this->status ??= $this->engine->status($this->time()->now());
    }

    /**
     * @param 'sync'|'ship'|'crawlers' $name
     * @return array<string, mixed>|null the job’s latest report
     */
    private function run(string $name): ?array
    {
        $run = $this->status()[$name] ?? null;

        return \is_array($run) ? $run : null;
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : 'unknown';
    }
}
