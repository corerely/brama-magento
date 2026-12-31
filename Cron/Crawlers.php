<?php

declare(strict_types=1);

namespace Brama\Waf\Cron;

/** The brama_crawlers cron job: looks up the addresses that requests queued, every minute. */
class Crawlers extends EngineJob
{
    protected function name(): string
    {
        return 'Brama crawlers';
    }

    protected function run(int $now, $stderr): int
    {
        return $this->engine->crawlers($now, $stderr);
    }
}
