<?php

declare(strict_types=1);

namespace Brama\Waf\Console;

use Brama\Waf\Model\KillSwitch;
use Brama\Waf\Model\RootGuard;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** `bin/magento brama:disable`: turns the kill switch on, so that every request goes through. */
class DisableCommand extends BramaCommand
{
    public function __construct(RootGuard $rootGuard, private readonly KillSwitch $killSwitch)
    {
        parent::__construct($rootGuard);
    }

    protected function configure(): void
    {
        $this->setName('brama:disable')
            ->setDescription('Turn the kill switch on: the engine lets every request through, unchecked');
    }

    protected function perform(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->killSwitch->turnOn();
        } catch (\RuntimeException $e) {
            self::errors($output)->writeln($e->getMessage());

            return Command::FAILURE;
        }
        $output->writeln("The kill switch {$this->killSwitch->file()} is on: the engine lets every request through, unchecked, until brama:enable.");

        return Command::SUCCESS;
    }
}
