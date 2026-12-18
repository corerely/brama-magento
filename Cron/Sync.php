<?php

declare(strict_types=1);

namespace Brama\Waf\Cron;

/** The brama_sync cron job: pulls the site's signed bundle from Brama Cloud, every minute. */
class Sync extends EngineJob
{
    protected function name(): string
    {
        return 'Brama sync';
    }

    protected function run(int $now, $stderr): int
    {
        return $this->engine->sync($now, $stderr);
    }
}
