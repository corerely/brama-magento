<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

use Brama\Crawlers;
use Brama\Paths;
use Brama\Rules;

/** Local diagnostics for Magento only. Neither the queues nor the Redis endpoint go to Cloud. */
final class StatusDetails
{
    /** Count each address once, including batches cron has taken but has not finished. */
    public static function pending(Paths $paths): ?int
    {
        $addresses = [];
        foreach ([$paths->renewalQueue(), $paths->crawlerQueue(), $paths->refusedQueue(), $paths->dnsQueue()] as $queue) {
            foreach ([$queue, $queue . '.taken'] as $file) {
                if (!is_file($file)) {
                    continue;
                }
                // Concurrent appends can take a queue a little over its cap.
                $limit = 2 * Crawlers::QUEUE_CAP;
                $data = @file_get_contents($file, false, null, 0, $limit);
                if ($data === false || \strlen($data) === $limit) {
                    return null;
                }
                foreach (explode("\n", $data) as $line) {
                    $ip = Crawlers::address(explode(' ', $line)[1] ?? null);
                    if ($ip !== null) {
                        $addresses[$ip] = true;
                    }
                }
            }
        }

        return \count($addresses);
    }

    /**
     * Read only the two display fields from the same rules version the status describes.
     *
     * @return array{server: ?string, database: ?int}
     */
    public static function redis(Paths $paths, string $version): array
    {
        $rules = Rules::loadVersion($paths, $version);
        $redis = $rules instanceof Rules ? $rules->section('redis') : null;

        return [
            'server' => self::address($redis ?? []),
            'database' => \is_int($redis['database'] ?? null) ? $redis['database'] : null,
        ];
    }

    /** @param array<string, mixed> $redis */
    public static function address(array $redis): ?string
    {
        $host = $redis['host'] ?? null;
        if (!\is_string($host) || $host === '') {
            return null;
        }
        if (str_starts_with($host, '/')) {
            return $host;
        }
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = '[' . trim($host, '[]') . ']';
        } elseif (!preg_match('/^[a-z0-9._-]+$/iD', $host)) {
            // Never print a URL or user info entered in place of a host.
            return null;
        }

        return \is_int($redis['port'] ?? null) ? $host . ':' . $redis['port'] : null;
    }
}
