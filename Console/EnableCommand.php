<?php

declare(strict_types=1);

namespace Brama\Waf\Console;

use Brama\Waf\Model\KillSwitch;
use Brama\Waf\Model\RootGuard;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** `bin/magento brama:enable`: turns the kill switch off, so that the engine checks requests again. */
class EnableCommand extends BramaCommand
{
    public function __construct(RootGuard $rootGuard, private readonly KillSwitch $killSwitch)
    {
        parent::__construct($rootGuard);
    }

    protected function configure(): void
    {
        $this->setName('brama:enable')
            ->setDescription('Turn the kill switch off: the engine checks requests again');
    }

    protected function perform(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->killSwitch->turnOff();
        } catch (\RuntimeException $e) {
            self::errors($output)->writeln($e->getMessage());

            return Command::FAILURE;
        }
        $output->writeln('The kill switch is off: the engine checks requests again.');

        return Command::SUCCESS;
    }
}
