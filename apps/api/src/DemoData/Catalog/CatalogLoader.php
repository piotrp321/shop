<?php

declare(strict_types=1);

namespace App\DemoData\Catalog;

use App\Catalog\Domain\Product\ProductParameter;
use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Copy\CopyWriter;
use App\DemoData\Copy\Sql;
use App\DemoData\Photo\PhotoAssigner;
use App\DemoData\Photo\PhotoKeys;
use App\DemoData\Pricing\PriceGenerator;
use App\DemoData\Pricing\PricingLoader;
use App\DemoData\Pricing\PromotionIndex;
use App\DemoData\Pricing\PromotionPlanner;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Step 1 of the generator: the categories of the tail, then the products with their variants, category links, photos and
 * prices, written with COPY (no aggregates, no events, no outbox; the search index and the caches are refreshed by the end
 * of bin/generate-demo).
 *
 * A part is generated in one pass: for each product the spec (ProductGenerator), its photo keys (PhotoAssigner) and the
 * price timelines of its variants (PriceGenerator, over the promotions of the plan, which no price change may fall into),
 * all pure functions of the seed and the index, and the rows of the part are written together in one transaction. The
 * keys of the originals are known from the files of fixtures/images or the manifest of the pool (PhotoKeys), the files
 * themselves are stored by demo-data:photos, so no later step rewrites the rows of the products.
 *
 * Tables written: catalog_category, catalog_filterable_parameter, catalog_product, catalog_product_variant, catalog_product_category,
 * pricing_variant_price, pricing_price_history. The SKUs are unique by construction (VariantCodes), so the unique index of
 * the column stays in place while the rows are loaded.
 */
final readonly class CatalogLoader
{
    public function __construct(
        private Connection $connection,
        private CopyWriter $copy,
        private Dictionaries $dictionaries,
        private PhotoKeys $photos,
        private PersonDictionaries $people,
        private PricingLoader $pricing,
    ) {
    }

    /**
     * Writes the categories that the table does not have yet; a department of the seed catalog (found by its slug among
     * the root categories) is reused. Running it again writes nothing.
     *
     * @return array{created: int, existing: int}
     */
    public function prepareCategories(RunContext $context): array
    {
        $slugs = $this->dictionaries->departmentSlugs();
        /** @var array<string, string> $roots */
        $roots = $this->connection->fetchAllKeyValue('SELECT slug, id FROM catalog_category WHERE parent_id IS NULL AND slug IN (?)', [$slugs], [ArrayParameterType::STRING]);
        $specs = CategoryTree::build($this->dictionaries, $context->namespace, $roots);

        $ids = array_map(static fn (CategorySpec $spec): string => $spec->id, $specs);
        /** @var list<string> $present */
        $present = $this->connection->fetchFirstColumn('SELECT id FROM catalog_category WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]);
        $present = array_flip($present);

        $missing = array_values(array_filter($specs, static fn (CategorySpec $spec): bool => !isset($present[$spec->id])));
        $this->connection->transactional(function () use ($missing): void {
            $this->copy->relaxDurability();
            $this->copy->copy(
                'catalog_category',
                ['id', 'name', 'slug', 'parent_id', 'path', 'position', 'version'],
                array_map(static fn (CategorySpec $spec): array => [$spec->id, $spec->name, $spec->slug, $spec->parentId, $spec->path, $spec->position, 1], $missing),
            );
        });

        return ['created' => \count($missing), 'existing' => \count($specs) - \count($missing)];
    }

    /**
     * Puts every parameter name of the product types on the global list of filterable parameters of Catalog
     * (docs/features/es-index/spec.md, D3), before the products whose search documents are built from it. A name the
     * list has without regard to case (from the seed) keeps its form there. Running it again writes nothing.
     *
     * @return int the names written
     */
    public function prepareFilterableParameters(): int
    {
        $names = [];
        foreach ($this->dictionaries->types() as $type) {
            foreach ($type->parameters as $parameter) {
                $names[ProductParameter::keyOfName($parameter->name)] ??= $parameter->name;
            }
        }
        ksort($names, \SORT_STRING);

        $written = 0;
        foreach ($names as $key => $name) {
            $written += Sql::int($this->connection->executeStatement(
                'INSERT INTO catalog_filterable_parameter (name_key, name) VALUES (:key, :name) ON CONFLICT (name_key) DO NOTHING',
                ['key' => (string) $key, 'name' => $name],
            ));
        }

        return $written;
    }

    /**
     * Whether every leaf category that the products point at is in the table.
     */
    public function categoriesArePrepared(RunContext $context): bool
    {
        $ids = array_map(static fn (string $path): string => CategoryTree::leafId($context->namespace, $path), $this->dictionaries->leafPaths());
        $found = Sql::int($this->connection->fetchOne('SELECT count(*) FROM catalog_category WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]));

        return $found === \count($ids);
    }

    /**
     * Writes the parts `worker`, `worker + workers`, `worker + 2 * workers`, … of the products, each in a transaction of
     * its own. The parts do not depend on the number of workers.
     *
     * @param \Closure(int, int, int): void|null $progress called after each part with the part, its products and variants
     *
     * @return array{parts: int, products: int, variants: int}
     *
     * @throws \RuntimeException when the keys of the photos cannot be known (a file or the manifest is missing or invalid)
     */
    public function loadProducts(RunContext $context, int $worker, int $workers, ?\Closure $progress = null): array
    {
        $generator = new ProductGenerator($this->dictionaries, $context->namespace, $context->anchor, $context->profile->products, $context->partSize);
        $keysByGroup = $this->photos->byGroup($context);
        $prices = new PriceGenerator($this->dictionaries, $context->namespace, $context->anchor, $context->profile->staff, $this->people);
        $promotions = PromotionIndex::of(PromotionPlanner::forRun($this->dictionaries, $context)->plan(), $this->dictionaries, $context->namespace);
        $totals = ['parts' => 0, 'products' => 0, 'variants' => 0];

        for ($part = $worker; $part < $context->productParts(); $part += $workers) {
            [$products, $variants] = $this->connection->transactional(fn (): array => $this->loadPart($generator, $prices, $promotions, $context, $keysByGroup, $part));
            ++$totals['parts'];
            $totals['products'] += $products;
            $totals['variants'] += $variants;
            if (null !== $progress) {
                $progress($part, $products, $variants);
            }
        }

        return $totals;
    }

    /**
     * @param PromotionIndex                        $promotions  the promotions of the plan
     * @param array<string, non-empty-list<string>> $keysByGroup the keys of the originals of every photo group
     *
     * @return array{int, int} the products and the variants written
     */
    private function loadPart(ProductGenerator $generator, PriceGenerator $prices, PromotionIndex $promotions, RunContext $context, array $keysByGroup, int $part): array
    {
        $this->copy->relaxDurability();

        $specs = iterator_to_array($generator->part($part), false);
        $images = [];
        $timelines = [];
        foreach ($specs as $spec) {
            $images[] = PhotoAssigner::assign($spec, $keysByGroup[$spec->photoGroup], $context->namespace);
            foreach ($prices->forProduct($spec, $promotions) as $position => $timeline) {
                $timelines[$spec->variants[$position]->id] = $timeline;
            }
        }
        $products = $this->copy->copy(
            'catalog_product',
            ['id', 'code', 'name', 'short_description', 'brand', 'description', 'parameters', 'primary_category_id', 'tax_class', 'images', 'variant_axes', 'status', 'first_published_at', 'updated_by', 'updated_at', 'version'],
            $this->productRows($specs, $images),
        );
        $variants = $this->copy->copy(
            'catalog_product_variant',
            ['id', 'product_id', 'position', 'option_values', 'values_key', 'sku', 'ean'],
            $this->variantRows($specs),
        );
        $this->copy->copy('catalog_product_category', ['product_id', 'category_id'], $this->linkRows($specs));
        $this->pricing->writePrices($timelines);

        return [$products, $variants];
    }

    /**
     * @param list<ProductSpec>                           $specs
     * @param list<list<array{key: string, alt: string}>> $images the photos of every product, in the order of the specs
     *
     * @return \Generator<int, list<mixed>>
     */
    private function productRows(array $specs, array $images): \Generator
    {
        foreach ($specs as $index => $spec) {
            yield [
                $spec->id,
                VariantCodes::product($spec->index),
                $spec->name,
                $spec->shortDescription,
                $spec->brand,
                $spec->description,
                json_encode($spec->parameters, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
                $spec->primaryCategoryId,
                $spec->taxClass,
                json_encode($images[$index], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
                json_encode($spec->axes, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
                $spec->status,
                $spec->firstPublishedAt,
                null,
                $spec->updatedAt,
                1,
            ];
        }
    }

    /**
     * @param list<ProductSpec> $specs
     *
     * @return \Generator<int, list<mixed>>
     */
    private function variantRows(array $specs): \Generator
    {
        foreach ($specs as $spec) {
            foreach ($spec->variants as $variant) {
                yield [$variant->id, $spec->id, $variant->position, json_encode($variant->values, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR), $variant->valuesKey, $variant->sku, $variant->ean];
            }
        }
    }

    /**
     * @param list<ProductSpec> $specs
     *
     * @return \Generator<int, list<mixed>>
     */
    private function linkRows(array $specs): \Generator
    {
        foreach ($specs as $spec) {
            foreach ($spec->additionalCategoryIds as $categoryId) {
                yield [$spec->id, $categoryId];
            }
        }
    }
}
