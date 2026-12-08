<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Console;

use App\Invoicing\Application\Port\InvoicingReset;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Removes all documents, so the demo data starts without invoices (run after the seed of the orders, which removes the
 * orders they belong to; docs/features/invoicing/spec.md, "Dane demo").
 * Exit codes: 0 the documents were removed, 1 the guard refused (nothing was changed); a database failure ends the
 * command with the exception.
 */
#[AsCommand(name: 'invoicing:seed-demo', description: 'Removes all invoices and corrections of the demo data.')]
final readonly class SeedDemoInvoicesCommand
{
    public function __construct(
        private InvoicingReset $reset,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Allow the reset in prod, where it deletes all invoices')]
        bool $forceReset = false,
    ): int {
        if (\in_array($this->environment, ['prod', 'profiler'], true) && !$forceReset) {
            $io->error('The seed deletes all invoices. In prod it needs --force-reset; nothing was changed.');

            return Command::FAILURE;
        }

        $this->reset->reset();
        $io->success('invoices removed');

        return Command::SUCCESS;
    }
}
