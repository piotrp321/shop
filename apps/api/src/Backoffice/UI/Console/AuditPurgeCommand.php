<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Console;

use App\Backoffice\Application\Audit\AuditEntryRetention;
use App\Shared\UI\Console\BatchSize;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The retention of the audit trail (docs/features/audit-log/spec.md, D4), run by the CronJob order-expiry.
 */
#[AsCommand(name: 'backoffice:audit-purge', description: 'Removes the entries of the audit trail older than one year (in batches).')]
final readonly class AuditPurgeCommand
{
    public const int ERROR = 2;
    public const int DEFAULT_BATCH_SIZE = 10_000;

    public function __construct(private AuditEntryRetention $retention)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Entries removed per batch (each batch is one transaction)')]
        string $batchSize = (string) self::DEFAULT_BATCH_SIZE,
    ): int {
        $size = BatchSize::parse($batchSize);
        if (null === $size) {
            $io->error(BatchSize::INVALID);

            return Command::FAILURE;
        }

        try {
            $removed = $this->retention->purgeExpired($size);
        } catch (\Throwable $e) {
            $io->error(\sprintf('The retention stopped: %s The batches done so far stay removed; run the command again.', rtrim($e->getMessage(), '.').'.'));

            // Handed on, not swallowed: the console reports it and ends with this code.
            throw new \RuntimeException($e->getMessage(), self::ERROR, $e);
        }
        $io->success(0 === $removed ? 'No entries past the retention.' : \sprintf('Removed %d %s.', $removed, 1 === $removed ? 'entry' : 'entries'));

        return Command::SUCCESS;
    }
}
