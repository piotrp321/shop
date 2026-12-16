<?php

declare(strict_types=1);

namespace App\Pricing\UI\Console;

use App\Pricing\Application\Demo\DemoDiscountCodeSeeder;
use App\Pricing\Application\Demo\DemoPriceSeeder;
use App\Pricing\Application\Demo\DemoPromotionSeeder;
use App\Pricing\Application\Port\DemoDiscountCodeSource;
use App\Pricing\Application\Port\DemoPriceSource;
use App\Pricing\Application\Port\DemoPromotionSource;
use App\Pricing\Application\Port\PricingReset;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Removes all prices, their history, all promotions and all discount codes with their usages, then sets the demo price
 * of every variant, matched by its key (run after catalog:seed-demo), plans the demo promotions on the variants their
 * patterns match and creates the demo discount codes. Exit codes: 0 every variant has a price and the promotions and
 * codes are in place, 1 the guard refused, a file is invalid, a variant has no matching price pattern or a promotion
 * has no variant (nothing was changed).
 */
#[AsCommand(name: 'pricing:seed-demo', description: 'Removes all prices, promotions and discount codes, sets the demo prices of the catalog variants, plans the demo promotions and creates the demo discount codes.')]
final readonly class SeedDemoPricesCommand
{
    private const int LISTED_KEYS = 10;

    public function __construct(
        private DemoPriceSource $source,
        private DemoPriceSeeder $seeder,
        private DemoPromotionSource $promotionSource,
        private DemoPromotionSeeder $promotionSeeder,
        private DemoDiscountCodeSource $codeSource,
        private DemoDiscountCodeSeeder $codeSeeder,
        private PricingReset $reset,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Allow the reset in prod, where it deletes all prices, their history, all promotions, all discount codes and their usage history')]
        bool $forceReset = false,
    ): int {
        if (\in_array($this->environment, ['prod', 'profiler'], true) && !$forceReset) {
            $io->error('The seed deletes all prices, their history, all promotions, all discount codes and their usage history. In prod it needs --force-reset; nothing was changed.');

            return Command::FAILURE;
        }

        try {
            $prices = $this->source->load();
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage().' Nothing was changed.');

            return Command::FAILURE;
        }

        $unpriced = $this->seeder->unpricedKeys($prices);
        if ([] !== $unpriced) {
            $more = \count($unpriced) - self::LISTED_KEYS;
            $io->error(\sprintf(
                'No pattern in the demo prices (fixtures/prices.yaml) matches %d demo variants: %s%s. Nothing was changed.',
                \count($unpriced),
                implode(', ', \array_slice($unpriced, 0, self::LISTED_KEYS)),
                $more > 0 ? \sprintf(' and %d more', $more) : '',
            ));

            return Command::FAILURE;
        }

        try {
            $promotions = $this->promotionSource->load();
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage().' Nothing was changed.');

            return Command::FAILURE;
        }

        $problems = $this->promotionSeeder->problems($promotions);
        if ([] !== $problems) {
            $io->error(\sprintf('The demo promotions (fixtures/promotions.yaml) cannot be planned: %s. Nothing was changed.', implode('; ', $problems)));

            return Command::FAILURE;
        }

        try {
            $codes = $this->codeSource->load();
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage().' Nothing was changed.');

            return Command::FAILURE;
        }

        $this->reset->reset();
        $count = $this->seeder->seed($prices);
        $planned = $this->promotionSeeder->seed($promotions);
        $created = $this->codeSeeder->seed($codes);

        $io->success(\sprintf('prices: %d, promotions: %d, discount codes: %d', $count, $planned, $created));

        return Command::SUCCESS;
    }
}
