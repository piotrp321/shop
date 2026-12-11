<?php

declare(strict_types=1);

namespace App\DemoData\Console;

use App\DemoData\Profile\RunContextFactory;
use App\DemoData\Reviews\ReviewsLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Step 10 of the generator: the reviews of the delivered generated orders and the ratings of their products, as one pass
 * of SQL over the loaded orders (one process, after every part of the orders). Exit codes: 0 done, 1 refused (bad
 * option, nothing written).
 */
#[AsCommand(name: 'demo-data:reviews', description: 'Writes the reviews of the generated orders and the ratings of their products (step 10).')]
final readonly class ReviewsCommand
{
    public function __construct(
        private RunContextFactory $contexts,
        private ReviewsLoader $loader,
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

        $total = $this->loader->load($context);
        $io->success(\sprintf('reviews: %d reviews, %d products with ratings', $total['reviews'], $total['products']));

        return Command::SUCCESS;
    }
}
