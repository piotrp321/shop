<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Console;

use App\Backoffice\Application\Export\PurgeTransfers;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The daily purge of the CSV transfers (docs/features/csv-transfer/spec.md, R2), run by a CronJob of the chart.
 */
#[AsCommand(name: 'backoffice:transfers:purge', description: 'Removes the CSV transfers a year after their creation, and the uploads and files no job holds.')]
final readonly class TransfersPurgeCommand
{
    public function __construct(private PurgeTransfers $purge)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $result = ($this->purge)();
        $io->writeln(\sprintf('Expired jobs removed: %d, leftover uploads and files removed: %d.', $result['jobs'], $result['leftovers']));

        return Command::SUCCESS;
    }
}
