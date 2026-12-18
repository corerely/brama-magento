<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

/**
 * The engine's Redis settings, worked out from env.php's cache and session sections: the Redis
 * of the default cache frontend, in the lowest database that no Redis cache frontend and no
 * Redis session store uses, because `cache:flush` empties a cache's whole database.
 *
 * The `server` option is read as Magento's Redis client, Credis, reads it: a host, a
 * `tcp://host[:port]`, a `unix:///path` or a bare `/path` socket.
 */
final class RedisSettings
{
    public const PREFIX = 'brama:';

    /** Every key connect works out; one it leaves out is removed from env.php. */
    public const KEYS = ['USE_REDIS', 'REDIS_HOST', 'REDIS_PORT', 'REDIS_DATABASE', 'REDIS_PREFIX', 'REDIS_SSL', 'REDIS_USERNAME', 'REDIS_PASSWORD'];

    private const BACKENDS = ['magento\framework\cache\backend\redis', 'cm_cache_backend_redis'];

    private const L2_BACKEND = 'magento\framework\cache\backend\remotesynchronizedcache';

    /**
     * @param array<string, string> $settings the local settings, under local.env's keys
     * @param string $said what connect tells the person installing
     */
    private function __construct(public readonly array $settings, public readonly string $said)
    {
    }

    /**
     * @param mixed $cache env.php's cache section
     * @param mixed $session env.php's session section
     */
    public static function fromEnv(mixed $cache, mixed $session): self
    {
        $frontends = \is_array($cache) && \is_array($cache['frontend'] ?? null) ? $cache['frontend'] : [];
        $options = self::redisOptions($frontends['default'] ?? null);
        if ($options === null) {
            return self::off('Magento\'s default cache is not in Redis');
        }
        if (trim((string) ($options['sentinel_master'] ?? '')) !== '' || str_contains((string) ($options['server'] ?? ''), ',')) {
            return self::off('the engine does not support Redis Sentinel or several Redis servers');
        }

        $server = trim((string) ($options['server'] ?? '127.0.0.1'));
        $port = trim((string) ($options['port'] ?? '6379'));
        if (preg_match('#^(tcp|tls|ssl|tlsv\d(?:\.\d)?|unix)://(.+)$#D', $server, $match) === 1) {
            if ($match[1] === 'unix') {
                $server = $match[2];
            } elseif ($match[1] !== 'tcp') {
                return self::off('Magento\'s Redis uses TLS, which the engine does not support yet');
            } elseif (preg_match('#^([^:/]+)(?::([0-9]+))?(?:/.*)?$#D', $match[2], $hostPort) === 1) {
                [$server, $port] = [$hostPort[1], $hostPort[2] ?? $port];
            }
        }
        $socket = str_starts_with($server, '/');

        $database = self::freeDatabase($frontends, $session);
        $settings = array_filter([
            'USE_REDIS' => 'yes',
            'REDIS_HOST' => $server,
            'REDIS_PORT' => $socket ? '' : $port,
            'REDIS_DATABASE' => (string) $database,
            'REDIS_PREFIX' => self::PREFIX,
            'REDIS_USERNAME' => (string) ($options['username'] ?? ''),
            'REDIS_PASSWORD' => (string) ($options['password'] ?? ''),
        ], static fn (string $value): bool => $value !== '');

        return new self($settings, 'Counters go to Magento\'s Redis at ' . ($socket ? $server : "{$server}:{$port}") . ", database {$database}, which Magento does not use, with the prefix " . self::PREFIX . '.');
    }

    private static function off(string $why): self
    {
        return new self(['USE_REDIS' => 'no'], "Redis is off: {$why}. Counters go to APCu, or to files in the data directory.");
    }

    /**
     * The backend options of a frontend kept in Redis, or of the Redis behind an L2 cache.
     *
     * @return array<string, mixed>|null
     */
    private static function redisOptions(mixed $frontend): ?array
    {
        if (!\is_array($frontend)) {
            return null;
        }
        $backend = strtolower(ltrim((string) ($frontend['backend'] ?? ''), '\\'));
        $options = $frontend['backend_options'] ?? null;
        if ($backend === self::L2_BACKEND && \is_array($options)) {
            $backend = strtolower(ltrim((string) ($options['remote_backend'] ?? ''), '\\'));
            $options = $options['remote_backend_options'] ?? null;
        }

        return \in_array($backend, self::BACKENDS, true) && \is_array($options) ? $options : null;
    }

    /** @param array<mixed> $frontends */
    private static function freeDatabase(array $frontends, mixed $session): int
    {
        $used = [];
        foreach ($frontends as $frontend) {
            $options = self::redisOptions($frontend);
            if ($options !== null) {
                $used[] = (int) ($options['database'] ?? 0);
            }
        }
        if (\is_array($session) && ($session['save'] ?? null) === 'redis') {
            $used[] = (int) ($session['redis']['database'] ?? 0);
        }

        for ($database = 0; \in_array($database, $used, true); ++$database) {
        }

        return $database;
    }
}
