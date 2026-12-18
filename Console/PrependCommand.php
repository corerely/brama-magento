<?php

declare(strict_types=1);

namespace Brama\Waf\Console;

use Brama\Waf\Model\Engine;
use Brama\Waf\Model\RootGuard;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/magento brama:prepend`: the php.ini line that loads the engine before anything else
 * (level 2), for whoever controls PHP. Composer's autoload.files (level 1) needs nothing; with
 * both, the engine runs once, from the first.
 */
class PrependCommand extends BramaCommand
{
    public function __construct(RootGuard $rootGuard, private readonly Engine $engine)
    {
        parent::__construct($rootGuard);
    }

    protected function configure(): void
    {
        $this->setName('brama:prepend')
            ->setDescription('Print the auto_prepend_file line that loads the engine before Composer and Magento');
    }

    protected function perform(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('auto_prepend_file = ' . $this->engine->agentDir() . '/prepend.php', OutputInterface::OUTPUT_RAW);
        self::errors($output)->writeln(
            "Add that line to a php.ini drop-in that php-fpm reads, such as conf.d/zz-brama.ini, then restart php-fpm. "
            . 'If PHP already sets auto_prepend_file, only one of the two runs. Without it, Composer loads the engine as before.'
        );

        return Command::SUCCESS;
    }
}
