<?php

declare(strict_types=1);

namespace App\DemoData\Console;

use App\DemoData\Orders\StockLoader;
use App\DemoData\Profile\RunContextFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Step 7 of the generator, run after the checks of the options and before the reset: the sequence of the order numbers past
 * the whole range of the generated orders (the first number plus the orders of the profile). The reset leaves the sequence
 * where it is, so an order placed in the open shop while the reset and the later steps run never gets a number of the
 * generator, which writes its numbers explicitly. Never moves the sequence back.
 * Exit codes: 0 done, 1 refused (bad option).
 */
#[AsCommand(name: 'demo-data:order-numbers', description: 'Sets the sequence of the order numbers past the range of the generated orders (step 7).')]
final readonly class OrderNumbersCommand
{
    public function __construct(
        private RunContextFactory $contexts,
        private StockLoader $loader,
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
        $io->success(\sprintf('the next order number follows R-%d', $this->loader->advanceOrderNumbers($context)));

        return Command::SUCCESS;
    }
}
