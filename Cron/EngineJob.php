<?php

declare(strict_types=1);

namespace Brama\Waf\Cron;

use Brama\Waf\Model\Engine;
use Brama\Waf\Model\RootGuard;
use Psr\Log\LoggerInterface;

/**
 * A cron job of the brama group (etc/crontab.xml) that runs sync, ship or the crawler check once,
 * as `brama sync`, `brama ship` and `brama crawlers` do from a crontab line. Refused as root, like
 * every brama:* command. A refusal or a failed run is thrown, so that Magento marks the job as
 * failed in cron_schedule and logs why in var/log/cron.log; what the engine says on a run that did
 * not fail goes to Magento's log.
 */
abstract class EngineJob
{
    /** The engine's exit codes for a run that did not fail: done, or another run holds the lock. */
    private const NOT_FAILED = [0, 3];

    public function __construct(
        private readonly RootGuard $rootGuard,
        protected readonly Engine $engine,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function execute(): void
    {
        $refusal = $this->rootGuard->refusal('cron:run', $this->name());
        if ($refusal !== null) {
            throw new \RuntimeException($refusal);
        }

        $stderr = fopen('php://temp', 'w+');
        try {
            $exit = $this->run(time(), $stderr);
            rewind($stderr);
            $said = trim((string) stream_get_contents($stderr));
        } finally {
            fclose($stderr);
        }
        if (!\in_array($exit, self::NOT_FAILED, true)) {
            throw new \RuntimeException("{$this->name()} failed with exit code {$exit}" . ($said === '' ? '' : ": {$said}"));
        }
        if ($said !== '') {
            $this->logger->warning("{$this->name()}: {$said}");
        }
    }

    /** "Brama sync", "Brama ship" or "Brama crawlers", for the log. */
    abstract protected function name(): string;

    /**
     * @param resource $stderr
     * @return int the engine's exit code
     */
    abstract protected function run(int $now, $stderr): int;
}
