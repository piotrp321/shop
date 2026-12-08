<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Console;

use App\Backoffice\Application\Export\ExportFiles;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sets the CORS rule of the bucket of the exports (docs/features/csv-transfer/spec.md, S3): the Garage CLI of
 * garage-init cannot. Idempotent; `make init`, `make init-test` and the migrate Job of the chart run it.
 */
#[AsCommand(name: 'backoffice:transfers:setup', description: 'Sets the CORS rule of the buckets of the CSV transfers (idempotent).')]
final readonly class TransfersSetupCommand
{
    public function __construct(private ExportFiles $files)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->files->setUp();
        $io->writeln('The CORS rule of the export bucket is set.');

        return Command::SUCCESS;
    }
}
