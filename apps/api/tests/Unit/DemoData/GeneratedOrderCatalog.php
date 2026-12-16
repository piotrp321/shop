<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Catalog\ProductGenerator;
use App\DemoData\Catalog\ProductSpec;
use App\DemoData\Pricing\PriceGenerator;
use App\DemoData\Pricing\PriceTimeline;
use App\DemoData\Pricing\PromotionIndex;
use App\DemoData\Pricing\PromotionPlanner;
use App\DemoData\Profile\RunContext;

/**
 * The oracle of the tests of the orders: every product of the profile, generated part by part by the generators of the
 * products step, with the price timeline of every variant, kept by id (OrderGenerator computes the few it takes, one by one).
 */
final class GeneratedOrderCatalog
{
    /** @var array<int, ProductSpec> */
    private array $products = [];
    /** @var array<string, PriceTimeline> */
    private array $timelines = [];

    public function __construct(RunContext $context)
    {
        $directory = \dirname(__DIR__, 3).'/fixtures/demo-data';
        $dictionaries = new Dictionaries($directory);
        $generator = new ProductGenerator($dictionaries, $context->namespace, $context->anchor, $context->profile->products, $context->partSize);
        $prices = new PriceGenerator($dictionaries, $context->namespace, $context->anchor, $context->profile->staff, new PersonDictionaries($directory));
        $byVariant = PromotionIndex::of(PromotionPlanner::forRun($dictionaries, $context)->plan(), $dictionaries, $context->namespace);

        for ($part = 0; $part < $context->productParts(); ++$part) {
            foreach ($generator->part($part) as $spec) {
                $this->products[$spec->index] = $spec;
                foreach ($prices->forProduct($spec, $byVariant) as $position => $timeline) {
                    $this->timelines[$spec->variants[$position]->id] = $timeline;
                }
            }
        }
    }

    public function productById(string $id): ProductSpec
    {
        foreach ($this->products as $product) {
            if ($product->id === $id) {
                return $product;
            }
        }

        throw new \OutOfBoundsException('No product '.$id);
    }

    public function timeline(string $variantId): PriceTimeline
    {
        return $this->timelines[$variantId];
    }
}
