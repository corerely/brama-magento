<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

use Brama\LocalSettings;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\DeploymentConfig\Writer;
use Magento\Framework\Config\File\ConfigFilePool;

/**
 * The engine's local settings in the `brama` section of app/etc/env.php, under the keys
 * local.env uses. Never read on the request path: sync compiles what the request needs into the
 * rules file.
 */
class EnvSettings
{
    public const SECTION = 'brama';

    public const SOURCE = 'app/etc/env.php';

    public function __construct(
        private readonly DeploymentConfig $config,
        private readonly Writer $writer,
    ) {
    }

    /**
     * The list of the keys set by hand, which a second brama:connect keeps unless --reset. It sits
     * inside the section, beside the settings, and is not a setting itself.
     */
    public const SET_BY_HAND = 'set_by_hand';

    /** The settings brama:connect replaces on every run, even when set by hand. */
    public const ALWAYS_REPLACED = ['BRAMA_CLOUD_URL', 'SITE_KEY'];

    /** What sync, ship and brama:config say before brama:connect has written the section. */
    public const NOT_CONNECTED = 'This shop is not connected to Brama Cloud yet: run bin/magento brama:connect with the site key';

    /**
     * The settings as stored, every value as a string.
     *
     * @return array<string, string>
     */
    public function section(): array
    {
        $section = $this->stored();
        unset($section[self::SET_BY_HAND]);

        return array_map('strval', array_filter($section, 'is_scalar'));
    }

    /** @return list<string> */
    public function setByHand(): array
    {
        $keys = $this->stored()[self::SET_BY_HAND] ?? [];

        return \is_array($keys) ? array_values(array_map('strval', array_filter($keys, 'is_scalar'))) : [];
    }

    /** @return array<mixed> */
    private function stored(): array
    {
        $this->config->resetData();
        $section = $this->config->get(self::SECTION);

        return \is_array($section) ? $section : [];
    }

    /**
     * A setting's value as brama:config and the admin page show it: the site key masked but for
     * its last four characters, the Redis password masked entirely, any other as it is.
     */
    public static function shown(string $key, string $value): string
    {
        return match ($key) {
            'SITE_KEY' => self::mask($value, 4),
            'REDIS_PASSWORD' => self::mask($value),
            default => $value,
        };
    }

    /** Stars, then the last $shown characters of a secret of 16 or more, to tell keys apart. */
    private static function mask(string $secret, int $shown = 0): string
    {
        if ($secret === '') {
            return '';
        }

        return '********' . ($shown > 0 && \strlen($secret) >= 16 ? substr($secret, -$shown) : '');
    }

    /**
     * How sync, ship and the self-check read the settings: from env.php each time they are
     * called.
     *
     * @return \Closure(): LocalSettings throws \RuntimeException
     */
    public function loader(): \Closure
    {
        return function (): LocalSettings {
            $settings = $this->section();
            if (!self::connected($settings)) {
                throw new \RuntimeException(self::NOT_CONNECTED);
            }
            try {
                return LocalSettings::fromSettings($settings, self::SOURCE);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException(self::SOURCE . " ('" . self::SECTION . "'): {$e->getMessage()}");
            }
        };
    }

    /**
     * Sets one setting and marks it as set by hand, once the section validates with it.
     *
     * @throws \InvalidArgumentException when the key is unknown or the section would not
     *         validate; nothing is written
     */
    public function set(string $key, string $value): void
    {
        $settings = [$key => $value] + $this->section();
        if (!self::connected($settings)) {
            throw new \InvalidArgumentException(self::NOT_CONNECTED);
        }
        $this->replace($settings, array_values(array_unique([...$this->setByHand(), $key])));
    }

    /**
     * Whether brama:connect has written the section, or someone set its URL or key by hand: with
     * neither, the engine's own check would only say that the URL is not https://.
     *
     * @param array<string, string> $settings
     */
    private static function connected(array $settings): bool
    {
        return ($settings['BRAMA_CLOUD_URL'] ?? '') !== '' || ($settings['SITE_KEY'] ?? '') !== '';
    }

    /**
     * Replaces the whole section, once it validates.
     *
     * @param array<string, string> $settings
     * @param list<string> $setByHand
     * @throws \InvalidArgumentException when the settings would not validate; nothing is written
     */
    public function replace(array $settings, array $setByHand): void
    {
        LocalSettings::fromSettings($settings, self::SOURCE);
        $section = $setByHand === [] ? $settings : $settings + [self::SET_BY_HAND => array_values($setByHand)];
        // With $override, the section replaces the stored one instead of merging into it, so that
        // a key left out is removed.
        $this->writer->saveConfig([ConfigFilePool::APP_ENV => [self::SECTION => $section]], true);
    }
}
