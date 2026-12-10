<?php

declare(strict_types=1);

namespace App\Ordering\UI\Console;

use App\Ordering\Application\PersonalDataRetention;
use App\Shared\UI\Console\BatchSize;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The retention of personal data (docs/features/privacy/spec.md): removes the contact and the address of the real
 * orders placed more than 30 days ago (never of the orders of the demo data generator), with their copies in the
 * customers of the panel. The CronJob order-expiry of the chart runs it every five minutes; locally it is run by hand.
 * Each batch is one transaction; idempotent: a second run finds nothing.
 *
 * Exit codes: 0 done (also when nothing was due), 1 the batch size is not a positive integer (nothing was changed),
 * 2 the run stopped on an error (e.g. the database is unavailable; the command prints a message and hands the error on
 * to the console, which ends with 2). The batches done until then stay anonymized.
 */
#[AsCommand(name: 'ordering:anonymize-expired', description: 'Removes the personal data of the real orders placed and of the return requests submitted more than 30 days ago (in batches).')]
final readonly class AnonymizeExpiredPersonalDataCommand
{
    public const int ERROR = 2;
    public const int DEFAULT_BATCH_SIZE = 500;

    public function __construct(private PersonalDataRetention $retention)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Orders anonymized per batch (each batch is one transaction)')]
        string $batchSize = (string) self::DEFAULT_BATCH_SIZE,
    ): int {
        $size = BatchSize::parse($batchSize);
        if (null === $size) {
            $io->error(BatchSize::INVALID);

            return Command::FAILURE;
        }

        try {
            $anonymized = $this->retention->anonymizeExpired($size);
            $cleared = $this->retention->clearExpiredRequestDescriptions($size);
        } catch (\Throwable $e) {
            $io->error(\sprintf('The retention stopped: %s The batches done so far stay anonymized; run the command again.', rtrim($e->getMessage(), '.').'.'));

            // Handed on, not swallowed: the console reports it (a log with the exception, an event of Sentry) and ends with this code.
            throw new \RuntimeException($e->getMessage(), self::ERROR, $e);
        }
        $io->success(0 === $anonymized + $cleared ? 'No personal data past the retention.' : \sprintf(
            'Anonymized %d %s, cleared the descriptions of %d return %s.',
            $anonymized,
            1 === $anonymized ? 'order' : 'orders',
            $cleared,
            1 === $cleared ? 'request' : 'requests',
        ));

        return Command::SUCCESS;
    }
}
