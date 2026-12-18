<?php

declare(strict_types=1);

namespace Brama\Waf\Cron;

/** The brama_ship cron job: sends the counts, the events and the status to Brama Cloud, every minute. */
class Ship extends EngineJob
{
    protected function name(): string
    {
        return 'Brama ship';
    }

    protected function run(int $now, $stderr): int
    {
        return $this->engine->ship($now, $stderr);
    }
}
