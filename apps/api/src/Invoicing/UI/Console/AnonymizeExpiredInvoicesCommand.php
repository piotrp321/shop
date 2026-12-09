<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Console;

use App\Invoicing\Application\InvoicePersonalDataRetention;
use App\Shared\UI\Console\BatchSize;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The retention of the documents (docs/features/invoicing/spec.md, D10, F19): removes the data of the buyer from the
 * documents of the real orders placed more than 30 days ago (never of the orders of the demo data generator). The
 * CronJob order-expiry of the chart runs it after ordering:anonymize-expired; locally it is run by hand. Each batch is
 * one transaction; idempotent: a second run finds nothing.
 *
 * Exit codes as ordering:anonymize-expired: 0 done (also when nothing was due), 1 the batch size is not a positive
 * integer (nothing was changed), 2 the run stopped on an error; the batches done until then stay anonymized.
 */
#[AsCommand(name: 'invoicing:anonymize-expired', description: 'Removes the data of the buyer from the documents of the real orders placed more than 30 days ago (in batches).')]
final readonly class AnonymizeExpiredInvoicesCommand
{
    public const int ERROR = 2;
    public const int DEFAULT_BATCH_SIZE = 500;

    public function __construct(private InvoicePersonalDataRetention $retention)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Documents anonymized per batch (each batch is one transaction)')]
        string $batchSize = (string) self::DEFAULT_BATCH_SIZE,
    ): int {
        $size = BatchSize::parse($batchSize);
        if (null === $size) {
            $io->error(BatchSize::INVALID);

            return Command::FAILURE;
        }

        try {
            $anonymized = $this->retention->anonymizeExpired($size);
        } catch (\Throwable $e) {
            $io->error(\sprintf('The retention stopped: %s The batches done so far stay anonymized; run the command again.', rtrim($e->getMessage(), '.').'.'));

            // Handed on, not swallowed: the console reports it and ends with this code.
            throw new \RuntimeException($e->getMessage(), self::ERROR, $e);
        }
        $io->success(0 === $anonymized ? 'No documents past the retention.' : \sprintf('Anonymized %d %s.', $anonymized, 1 === $anonymized ? 'document' : 'documents'));

        return Command::SUCCESS;
    }
}
