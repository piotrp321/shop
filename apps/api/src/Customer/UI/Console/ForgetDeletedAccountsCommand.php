<?php

declare(strict_types=1);

namespace App\Customer\UI\Console;

use App\Customer\Application\AddressesOfDeletedAccounts;
use App\Shared\UI\Console\BatchSize;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Removes the saved addresses of the customers whose account in Keycloak was deleted
 * (docs/features/checkout-delivery/spec.md, D1). One batch per run, the customers asked longest ago first; the CronJob
 * order-expiry of the chart runs it after invoicing:forget-deleted-accounts. Idempotent. Exit codes: 0 done, 1 the batch size is
 * not a positive integer, 2 Keycloak did not answer (the addresses of the customers checked until then are decided).
 */
#[AsCommand(name: 'customer:forget-deleted-accounts', description: 'Removes the saved addresses of the customers whose account was deleted (one batch).')]
final readonly class ForgetDeletedAccountsCommand
{
    public const int ERROR = 2;
    public const int DEFAULT_BATCH_SIZE = 500;

    public function __construct(private AddressesOfDeletedAccounts $cleanup)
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
        $io->success(0 === $removed ? 'No deleted accounts with saved addresses.' : \sprintf('Removed the addresses of %d %s.', $removed, 1 === $removed ? 'deleted account' : 'deleted accounts'));

        return Command::SUCCESS;
    }
}
