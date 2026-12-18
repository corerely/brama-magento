<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * When Magento's cron will next run a Brama job (crontab.xml), from its cron_schedule table, for
 * the admin page. Magento writes scheduled_at in UTC.
 */
class CronSchedule
{
    /**
     * A pending run this much older than its time was never started: cron_groups.xml gives a run
     * two minutes (schedule_lifetime) before Magento marks it missed, which only a running cron does.
     */
    public const STALLED_AFTER = 180;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** @return array{next: int|null, stalled_since: int|null}|null null when the table cannot be read */
    public function plan(string $job, int $now): ?array
    {
        try {
            $db = $this->resource->getConnection();
            $times = $db->fetchCol($db->select()
                ->from($this->resource->getTableName('cron_schedule'), ['scheduled_at'])
                ->where('job_code = ?', $job)
                ->where('status = ?', 'pending')
                ->order('scheduled_at ASC')
                ->limit(100));
        } catch (\Throwable) {
            return null;
        }

        return self::fromPending(array_values(array_filter(array_map(
            static fn (mixed $at): int|false => \is_string($at) ? strtotime($at . ' UTC') : false,
            $times,
        ), 'is_int')), $now);
    }

    /**
     * @param list<int> $pending the job's pending runs, oldest first
     * @return array{next: int|null, stalled_since: int|null}
     */
    public static function fromPending(array $pending, int $now): array
    {
        $next = null;
        foreach ($pending as $at) {
            if ($at >= $now - 60) {
                $next = $at;
                break;
            }
        }
        $oldest = $pending[0] ?? null;

        return ['next' => $next, 'stalled_since' => $oldest !== null && $oldest < $now - self::STALLED_AFTER ? $oldest : null];
    }
}
