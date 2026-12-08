<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Console;

use App\Invoicing\Application\BillingDetailsOfDeletedAccounts;
use App\Shared\UI\Console\BatchSize;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Removes the remembered billing details of the customers whose account in Keycloak was deleted
 * (docs/features/invoicing/spec.md, F4). One batch per run, the customers asked longest ago first; the CronJob
 * order-expiry of the chart runs it after invoicing:anonymize-expired. Idempotent. Exit codes: 0 done, 1 the batch size is
 * not a positive integer, 2 Keycloak did not answer (the details of the customers checked until then are decided).
 */
#[AsCommand(name: 'invoicing:forget-deleted-accounts', description: 'Removes the remembered billing details of the customers whose account was deleted (one batch).')]
final readonly class ForgetDeletedAccountsCommand
{
    public const int ERROR = 2;
    public const int DEFAULT_BATCH_SIZE = 500;

    public function __construct(private BillingDetailsOfDeletedAccounts $cleanup)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Customers checked in Keycloak in this run')]
        string $batchSize = (string) self::DEFAULT_BATCH_SIZE,
    ): int {
        $size = BatchSize::parse($batchSize);
        if (null === $size) {
            $io->error(BatchSize::INVALID);

            return Command::FAILURE;
        }

        try {
            $removed = $this->cleanup->forgetDeleted($size);
        } catch (\RuntimeException $e) {
            $io->error(\sprintf('The check of the accounts stopped: %s. Run the command again.', rtrim($e->getMessage(), '.')));

            return self::ERROR;
        }
        $io->success(0 === $removed ? 'No deleted accounts with remembered details.' : \sprintf('Removed the details of %d %s.', $removed, 1 === $removed ? 'deleted account' : 'deleted accounts'));

        return Command::SUCCESS;
    }
}
