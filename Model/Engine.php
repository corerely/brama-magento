<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

use Brama\CounterStores;
use Brama\CrawlerCheck\CrawlerCheck;
use Brama\Paths;
use Brama\SelfCheck\SelfCheck;
use Brama\Ship\RecentEvents;
use Brama\Ship\Ship;
use Brama\Status\Status;
use Brama\Sync\Bundle;
use Brama\Sync\Sync;

/**
 * The engine, driven in-process (PLAN.md, H7.0), with the local settings from env.php and the
 * data directory the engine finds itself, as prepend.php does: brama.data_dir from php.ini, or
 * the project's var/brama.
 */
class Engine
{
    public function __construct(
        private readonly EnvSettings $settings,
        private readonly PlatformReport $platform,
    ) {
    }

    public function paths(): Paths
    {
        return Paths::fromIni($this->agentDir());
    }

    /** The engine's package directory, which holds prepend.php. */
    public function agentDir(): string
    {
        return \dirname((string) (new \ReflectionClass(Paths::class))->getFileName(), 2);
    }

    /** @param resource $stderr */
    public function sync(int $now, $stderr): int
    {
        $paths = $this->paths();

        return (new Sync($paths, $this->settings->loader(), CounterStores::errors($paths), Bundle::builtInKeys(), $stderr))->run($now);
    }

    /** @param resource $stderr */
    public function ship(int $now, $stderr): int
    {
        $paths = $this->paths();

        return (new Ship($paths, $this->settings->loader(), CounterStores::errors($paths), $stderr, platform: $this->platform->report(...)))->run($now);
    }

    /** @param resource $stderr */
    public function crawlers(int $now, $stderr): int
    {
        return (new CrawlerCheck($this->paths(), stderr: $stderr))->run($now);
    }

    /** @param resource $stderr */
    public function selfCheck(int $now, $stderr): int
    {
        return (new SelfCheck($this->paths(), $this->settings->loader(), $stderr))->run($now);
    }

    /** @return list<array<string, mixed>> the last events, newest first (RecentEvents) */
    public function recentEvents(): array
    {
        return (new RecentEvents($this->paths()))->read();
    }

    /** @return array<string, mixed> the status ship sends, with the platform report, as `brama status` prints it */
    public function status(int $now): array
    {
        return Status::collect($this->paths(), $this->settings->loader(), $now, $this->platform->report(...));
    }

    /**
     * A status as brama:status prints it and the admin page shows it: pretty-printed, or null
     * when it cannot be encoded.
     *
     * @param array<string, mixed> $status from status()
     */
    public static function statusJson(array $status): ?string
    {
        $json = json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? null : $json;
    }
}
