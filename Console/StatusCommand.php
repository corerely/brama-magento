<?php

declare(strict_types=1);

namespace Brama\Waf\Console;

use Brama\Waf\Model\Engine;
use Brama\Waf\Model\RootGuard;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** `bin/magento brama:status`: the agent's state as JSON, as `brama status` prints it. */
class StatusCommand extends BramaCommand
{
    public function __construct(RootGuard $rootGuard, private readonly Engine $engine)
    {
        parent::__construct($rootGuard);
    }

    protected function configure(): void
    {
        $this->setName('brama:status')
            ->setDescription("The agent's state as JSON: its mode, the last sync, ship and self-check, and any problem");
    }

    protected function perform(InputInterface $input, OutputInterface $output): int
    {
        $json = json_encode($this->engine->status(time()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return Command::FAILURE;
        }
        $output->writeln($json, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
