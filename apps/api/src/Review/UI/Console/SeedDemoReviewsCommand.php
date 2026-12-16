<?php

declare(strict_types=1);

namespace App\Review\UI\Console;

use App\Review\Application\Port\ReviewsReset;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Removes all reviews and ratings, so the demo data starts without them (run after the seed of the orders, which removes
 * the orders they come from; the generated reviews come from bin/generate-demo, docs/features/reviews/spec.md).
 * Exit codes: 0 the reviews were removed, 1 the guard refused (nothing was changed); a database failure ends the
 * command with the exception.
 */
#[AsCommand(name: 'review:seed-demo', description: 'Removes all product reviews and ratings of the demo data.')]
final readonly class SeedDemoReviewsCommand
{
    public function __construct(
        private ReviewsReset $reset,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Allow the reset in prod, where it deletes all reviews')]
        bool $forceReset = false,
    ): int {
        if (\in_array($this->environment, ['prod', 'profiler'], true) && !$forceReset) {
            $io->error('The seed deletes all reviews. In prod it needs --force-reset; nothing was changed.');

            return Command::FAILURE;
        }

        $this->reset->reset();
        $io->success('reviews removed');

        return Command::SUCCESS;
    }
}
