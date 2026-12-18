<?php

declare(strict_types=1);

namespace Brama\Waf\Console;

use Brama\Waf\Model\RootGuard;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** A brama:* command: refused as root before it does anything. */
abstract class BramaCommand extends Command
{
    public function __construct(private readonly RootGuard $rootGuard)
    {
        parent::__construct();
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $refusal = $this->rootGuard->refusal((string) $this->getName());
        if ($refusal !== null) {
            self::errors($output)->writeln($refusal);

            return Command::FAILURE;
        }

        return $this->perform($input, $output);
    }

    abstract protected function perform(InputInterface $input, OutputInterface $output): int;

    protected static function errors(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    /**
     * Runs $run with streams for the engine's output and messages, then prints them.
     *
     * @param \Closure(resource, resource): int $run
     */
    protected static function relay(OutputInterface $output, \Closure $run): int
    {
        $out = fopen('php://temp', 'w+');
        $err = fopen('php://temp', 'w+');
        try {
            return $run($out, $err);
        } finally {
            foreach ([[$out, $output], [$err, self::errors($output)]] as [$stream, $to]) {
                rewind($stream);
                $said = rtrim((string) stream_get_contents($stream));
                fclose($stream);
                if ($said !== '') {
                    $to->writeln($said, OutputInterface::OUTPUT_RAW);
                }
            }
        }
    }
}
