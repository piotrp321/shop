<?php

declare(strict_types=1);

namespace App\DemoTraffic;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Keeps the demo traffic away from a generation of the demo data (docs/features/demo-traffic/spec.md, W10): it waits
 * for a run in progress to end, takes the lock of the runs, prints `held` and keeps the lock until it is stopped, so
 * every run meanwhile does nothing. bin/generate-demo and bin/seed-demo start it before their first change of the data
 * (bin/demo-traffic-hold.sh), check between their steps that it still runs and stop it at their end; a process that dies
 * frees the lock with its connection.
 */
#[AsCommand(name: 'demo-traffic:hold', description: 'Holds the lock of the demo traffic runs until stopped (bin/generate-demo)')]
final class HoldDemoTrafficCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // A session lock with no time limit (the console profile of the database timeouts): it waits for the run.
        $this->connection->fetchOne('SELECT pg_advisory_lock(?)', [RunDemoTrafficCommand::LOCK], [ParameterType::INTEGER]);
        $output->writeln('held');
        // A check a minute: a lost connection has lost the lock too, and the command fails instead of holding nothing.
        do {
            sleep(60);
        } while (1 === $this->connection->fetchOne('SELECT 1'));

        throw new \RuntimeException('The connection of the lock of the demo traffic runs answers no more.');
    }
}
