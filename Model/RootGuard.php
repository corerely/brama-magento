<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

/**
 * Every brama:* command and cron job refuses to run as root (PLAN.md, H7.3): what it writes in
 * the data directory, such as a 0640 rules file, would be root's, and php-fpm could not read it.
 */
class RootGuard
{
    public function __construct(private readonly Engine $engine)
    {
    }

    /**
     * Why this process must not go on, naming the user to run $command as; null when it may.
     * $what is what refuses, $command itself when null.
     */
    public function refusal(string $command, ?string $what = null): ?string
    {
        if (posix_geteuid() !== 0) {
            return null;
        }
        $dir = $this->engine->paths()->dataDir;
        // Before connect there is no data directory: the directory the engine makes it in.
        while (!file_exists($dir) && \dirname($dir) !== $dir) {
            $dir = \dirname($dir);
        }
        $uid = @fileowner($dir);
        $owner = $uid === false ? false : posix_getpwuid($uid);
        $name = \is_array($owner) ? $owner['name'] : (string) $uid;
        $refused = 'Not run: ' . ($what ?? $command) . " refuses to run as root, as the files it writes would be root's and php-fpm could not read them.";
        if ($uid === false || $uid === 0) {
            return "{$refused} {$dir} is root's too: give it to php-fpm's user, then run {$command} as that user.";
        }

        return "{$refused} Run it as {$name}, who owns {$dir}: sudo -u {$name} bin/magento {$command}";
    }
}
