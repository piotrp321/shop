<?php

declare(strict_types=1);

namespace App\DemoData\Console;

use App\DemoData\Orders\InvoicesLoader;
use App\DemoData\Profile\RunContextFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Step 9 of the generator: the invoices of the shipped generated orders and the corrections of their returns, numbered
 * in their series, as one pass of SQL over the loaded orders (one process, after every part of the orders). Exit
 * codes: 0 done, 1 refused (bad option) or a series that would pass its last number (nothing written).
 */
#[AsCommand(name: 'demo-data:invoices', description: 'Writes the invoices and the corrections of the generated orders (step 9).')]
final readonly class InvoicesCommand
{
    public function __construct(
        private RunContextFactory $contexts,
        private InvoicesLoader $loader,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Profile of profiles.yaml (not --profile, which the console itself reserves)')]
        string $demoProfile = 'small',
        #[Option(description: 'Reference moment (default: the start of the current UTC day)')]
        ?string $anchor = null,
        #[Option(description: 'Namespace of the seed (a UUID) instead of the one of profiles.yaml')]
        ?string $seed = null,
        #[Option(description: 'Number of products instead of the one of the profile')]
        ?int $products = null,
    ): int {
        try {
            $context = $this->contexts->create($demoProfile, $seed, $products, $anchor);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        // A series past its last number throws (exit code 1): the log and Sentry get it, nothing is written.
        $total = $this->loader->load($context);
        $io->success(\sprintf('invoices: %d invoices, %d corrections', $total['invoices'], $total['corrections']));

        return Command::SUCCESS;
    }
}
