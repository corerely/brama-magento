<?php

declare(strict_types=1);

namespace Brama\Waf\Console;

use Brama\CounterStores;
use Brama\Unban;
use Brama\Waf\Model\Engine;
use Brama\Waf\Model\RootGuard;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** `bin/magento brama:unban <ip>`: lifts the IP's bans, as `brama unban` does. */
class UnbanCommand extends BramaCommand
{
    public function __construct(RootGuard $rootGuard, private readonly Engine $engine)
    {
        parent::__construct($rootGuard);
    }

    protected function configure(): void
    {
        $this->setName('brama:unban')
            ->setDescription("Lift an IP address's bans in the counter store the engine uses")
            ->addArgument('ip', InputArgument::OPTIONAL, 'The banned IPv4 or IPv6 address');
    }

    protected function perform(InputInterface $input, OutputInterface $output): int
    {
        $ip = (string) $input->getArgument('ip');

        return self::relay($output, fn ($out, $err): int => Unban::run($this->engine->paths(), $ip, CounterStores::phpFpmHasApcu(), $out, $err));
    }
}
