<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

/**
 * The kill switch: the file `disabled` in the data directory, which the engine checks before
 * anything else on each request. Turning it on or off needs nothing but that directory, so it
 * works while Brama Cloud is down.
 */
class KillSwitch
{
    /** The ACL resource (etc/acl.xml) a user needs to turn it on or off in the admin. */
    public const ACL_RESOURCE = 'Brama_Waf::kill_switch';

    public function __construct(private readonly Engine $engine)
    {
    }

    public function file(): string
    {
        return $this->engine->paths()->killSwitch();
    }

    public function isOn(): bool
    {
        clearstatcache(true, $this->file());

        return is_file($this->file());
    }

    /** @throws \RuntimeException */
    public function turnOn(): void
    {
        $dir = $this->engine->paths()->dataDir;
        if (!is_dir($dir) && !@mkdir($dir, 0o750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create the data directory {$dir}");
        }
        if (!$this->isOn() && !@touch($this->file())) {
            throw new \RuntimeException("Cannot write {$this->file()}");
        }
    }

    /** @throws \RuntimeException */
    public function turnOff(): void
    {
        if ($this->isOn() && !@unlink($this->file())) {
            throw new \RuntimeException("Cannot delete {$this->file()}");
        }
    }
}
