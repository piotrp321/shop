<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use App\DemoData\Copy\Sql;
use App\DemoData\Identity\DemoUuid;
use App\DemoData\Profile\RunContext;
use App\DemoData\Random\Prng;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Promotion\CatalogPromotion;
use App\Pricing\Domain\Promotion\EffectivePrice;
use App\Pricing\Domain\Tax\TaxClass;
use App\Pricing\Domain\Tax\TaxClassWithoutRate;
use App\Pricing\Domain\Tax\VatRate;
use App\Pricing\Domain\Tax\VatRates;
use Doctrine\DBAL\Connection;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Response\Elasticsearch;

/**
 * The check of the search index against the database on a sample of products (W13 of
 * docs/features/performance-program/spec.md): the document of every sampled product in the alias of the index (drafts too)
 * against the database, in the fields the load scenario changes and the ones the document copies without a rule:
 * the document exists, its status and product version are those of the product, it has the variants of the product (in
 * their order), and each variant has the effective price (the current catalog price at the rate of its tax class, lowered
 * by the best catalog promotion running now: EffectivePrice of Pricing) and is purchasable exactly when it has that price
 * and at least one unit not reserved (the rule of Cart, which builds the offer the document copies). The other fields
 * (names, categories, tokens, ratings) are built by Catalog and would need its rules repeated: not compared.
 *
 * The sample: `size` of the generated products drawn uniformly by the seed (the id of a product is computed from its index,
 * so the same seed and data give the same sample), and with a moment (the scoped check after a run of
 * the load scenario) also up to `size` of the products whose price or stock record changed since then (less the margin
 * of VerifiedState), chosen by the seed: a random sample of 10 million products would rarely meet one the run changed.
 * Finding those reads the price and stock records sequentially (their times have no index), like the scope of the orders.
 *
 * The index is written after the database, through queues: the check runs after them (after the wait for the orders of the
 * scenario), and a product that differs is read again every two seconds until it matches or `wait` seconds pass; only the
 * differences that remain are violations, named by the product and the field. A promotion that starts or ends changes
 * the prices of its variants without a write of them: Pricing reindexes them when the boundary is reached, through the
 * same queues, so a whole category may take minutes. A price is therefore also accepted when it is the effective price
 * of BOUNDARY_GRACE before (the promotions running then); outside such a window the two are the same price.
 */
final readonly class SearchIndexVerifier
{
    private const string STREAM = 'verify-search-index';
    private const int READ_BATCH = 500;
    private const int RECHECK_MICROSECONDS = 2_000_000;
    private const string BOUNDARY_GRACE = '15 minutes';

    public function __construct(
        private Connection $connection,
        private Client $client,
        private string $alias,
        private VatRates $rates,
    ) {
    }

    /**
     * @param int         $size  the products sampled at random, and with a moment the most of the changed ones
     * @param string|null $since the moment the scoped check starts from, null for the full one
     * @param int         $wait  the seconds a difference may take to disappear (the delay of the indexing)
     *
     * @return list<string>
     */
    public function violations(RunContext $context, int $size, ?string $since, int $wait): array
    {
        $sample = $this->sample($context, $size, $since);
        if ($size > 0 && [] === $sample) {
            // Not a pass: nothing was compared (another seed, another profile or no generated catalog).
            return ['The search index check found no product of the seed to compare (another --seed or --demo-profile?)'];
        }
        $differences = $this->differences($sample);
        $deadline = hrtime(true) + $wait * 1_000_000_000;
        while ([] !== $differences && hrtime(true) < $deadline) {
            usleep((int) min(self::RECHECK_MICROSECONDS, max(1, intdiv($deadline - hrtime(true), 1_000))));
            $differences = $this->differences(array_map('strval', array_keys($differences)));
        }

        $byKind = [];
        foreach ($differences as $productId => $found) {
            foreach ($found as [$kind, $detail]) {
                $byKind[$kind][] = $productId.' ('.$detail.')';
            }
        }
        ksort($byKind);
        $violations = [];
        foreach ($byKind as $kind => $items) {
            $violations = [...$violations, ...Listing::counted($kind, $items, \count($items))];
        }

        return $violations;
    }

    /**
     * The ids of the sampled products, in the order of the ids.
     *
     * @return list<string>
     */
    public function sample(RunContext $context, int $size, ?string $since): array
    {
        if ($size < 1) {
            return [];
        }
        // Generated products drawn uniformly by their index (the id of a product is computed from its index, as the
        // generator computes it), each found by its primary key: a product the generator did not write (catalog.yaml, the
        // panel) is left out of the random part. Every index when the sample covers the profile.
        $products = $context->profile->products;
        if ($size >= $products) {
            $indexes = range(0, $products - 1);
        } else {
            $random = Prng::forPart($context->namespace, self::STREAM, 0);
            $indexes = [];
            while (\count($indexes) < $size) {
                $indexes[$random->int(0, $products - 1)] = true;
            }
            $indexes = array_keys($indexes);
        }
        /** @var list<string> $ids */
        $ids = [];
        foreach (array_chunk($indexes, self::READ_BATCH) as $batch) {
            $candidates = array_map(static fn (int $index): string => DemoUuid::v5($context->namespace, 'product:'.$index), $batch);
            /** @var list<string> $found */
            $found = $this->connection->fetchFirstColumn('SELECT id FROM catalog_product WHERE id = ANY(CAST(? AS uuid[]))', [Sql::textArray($candidates)]);
            $ids = [...$ids, ...$found];
        }
        if (null !== $since) {
            $ids = [...$ids, ...$this->changed($context, $size, $since)];
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * Up to `size` of the products whose price or stock record changed since the moment (less the margin), chosen by the seed.
     *
     * @return list<string>
     */
    private function changed(RunContext $context, int $size, string $since): array
    {
        $from = "CAST(:since AS timestamptz) - interval '".VerifiedState::MARGIN."'";
        $this->connection->executeStatement('DROP TABLE IF EXISTS demo_verify_index_variant');
        $this->connection->executeStatement('CREATE TEMP TABLE demo_verify_index_variant (variant_id uuid PRIMARY KEY)');
        $this->connection->executeStatement(
            "INSERT INTO demo_verify_index_variant SELECT variant_id FROM pricing_variant_price WHERE updated_at >= $from
             UNION SELECT variant_id FROM inventory_stock_item WHERE updated_at >= $from",
            ['since' => $since],
        );
        // The planner joins the variants found by their primary key only when it knows how few they are.
        $this->connection->executeStatement('ANALYZE demo_verify_index_variant');
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT v.product_id FROM demo_verify_index_variant c JOIN catalog_product_variant v ON v.id = c.variant_id
             GROUP BY v.product_id ORDER BY md5(CAST(:seed AS text) || v.product_id::text) LIMIT '.$size,
            ['seed' => $context->namespace],
        );
        $this->connection->executeStatement('DROP TABLE demo_verify_index_variant');

        return $ids;
    }

    /**
     * The differences between the index and the database of the products: by product, the kind and the detail of each.
     *
     * @param list<string> $productIds
     *
     * @return array<string, list<array{string, string}>>
     */
    public function differences(array $productIds): array
    {
        $differences = [];
        foreach (array_chunk($productIds, self::READ_BATCH) as $batch) {
            // The database first: a write of the database that the index has not taken yet differs now and matches at a later read.
            $expected = $this->expected($batch);
            $documents = $this->documents($batch);
            foreach ($expected as $productId => $product) {
                $found = self::compare($product, $documents[$productId] ?? null);
                if ([] !== $found) {
                    $differences[$productId] = $found;
                }
            }
        }

        return $differences;
    }

    /**
     * What the documents of the products must hold, by the database now.
     *
     * @param list<string> $productIds
     *
     * @return array<string, array{status: string, version: int, variants: list<array{name: string, gross: int|null, grossBefore: int|null, purchasable: bool}>}>
     */
    private function expected(array $productIds): array
    {
        $moment = Sql::string($this->connection->fetchOne('SELECT clock_timestamp()::text'));
        // One row per variant and per pair of catalog promotions that cover it now (p) and BOUNDARY_GRACE before (b); a
        // product without a variant: one row.
        $rows = $this->connection->iterateAssociative(
            'SELECT cp.id AS product_id, cp.status, cp.version, v.id AS variant_id, v.position, v.sku, pr.gross_amount, pr.tax_class, pr.vat_rate_bp,
                    s.physical - s.reserved AS available, '.CatalogPromotionRows::columns('p', 'now_').', '.CatalogPromotionRows::columns('b', 'before_').'
             FROM catalog_product cp
             LEFT JOIN catalog_product_variant v ON v.product_id = cp.id
             LEFT JOIN pricing_variant_price pr ON pr.variant_id = v.id
             LEFT JOIN inventory_stock_item s ON s.variant_id = v.id'
            .CatalogPromotionRows::join('v.id', 'CAST(:moment AS timestamptz)', 'p')
            .CatalogPromotionRows::join('v.id', "CAST(:moment AS timestamptz) - interval '".self::BOUNDARY_GRACE."'", 'b').'
             WHERE cp.id = ANY(CAST(:ids AS uuid[]))
             ORDER BY cp.id, v.position, v.id',
            ['moment' => $moment, 'ids' => Sql::textArray($productIds)],
        );
        /** @var array<string, array{status: string, version: int, variants: array<string, array{row: array<string, mixed>, now: array<string, CatalogPromotion>, before: array<string, CatalogPromotion>}>}> $products */
        $products = [];
        foreach ($rows as $row) {
            $productId = Sql::string($row['product_id']);
            $products[$productId] ??= ['status' => Sql::string($row['status']), 'version' => Sql::int($row['version']), 'variants' => []];
            if (null === $row['variant_id']) {
                continue;
            }
            $variantId = Sql::string($row['variant_id']);
            $products[$productId]['variants'][$variantId] ??= ['row' => $row, 'now' => [], 'before' => []];
            foreach (['now' => 'now_', 'before' => 'before_'] as $when => $prefix) {
                $promotion = CatalogPromotionRows::promotion($row, $prefix);
                if (null !== $promotion) {
                    $products[$productId]['variants'][$variantId][$when][Sql::string($row[$prefix.'id'])] = $promotion;
                }
            }
        }

        $expected = [];
        foreach ($products as $productId => $product) {
            $variants = [];
            foreach ($product['variants'] as ['row' => $row, 'now' => $now, 'before' => $before]) {
                $gross = $this->effectiveGross($row, array_values($now));
                $available = null === $row['available'] ? 0 : max(0, Sql::int($row['available']));
                $variants[] = [
                    'name' => null === $row['sku'] ? 'position '.Sql::int($row['position']) : 'SKU '.Sql::string($row['sku']),
                    'gross' => $gross,
                    'grossBefore' => $this->effectiveGross($row, array_values($before)),
                    'purchasable' => null !== $gross && $available >= 1,
                ];
            }
            $expected[$productId] = ['status' => $product['status'], 'version' => $product['version'], 'variants' => $variants];
        }

        return $expected;
    }

    /**
     * The effective price of a variant now, null without one: no catalog price, or one at a rate that is not the rate of
     * its tax class (VariantPrice::isCurrent: such a price cannot be bought until it is repaired).
     *
     * @param array<string, mixed>   $row
     * @param list<CatalogPromotion> $promotions
     */
    private function effectiveGross(array $row, array $promotions): ?int
    {
        if (null === $row['gross_amount']) {
            return null;
        }
        try {
            $current = $this->rates->rateFor(TaxClass::fromString(Sql::string($row['tax_class'])))->equals(VatRate::fromBasisPoints(Sql::int($row['vat_rate_bp'])));
        } catch (TaxClassWithoutRate) {
            $current = false;
        }
        if (!$current) {
            return null;
        }

        return EffectivePrice::best(GrossPrice::pln(Sql::int($row['gross_amount'])), $promotions)[0]->amount();
    }

    /**
     * The documents of the products in the alias (drafts too), by product id; a product without a document is left out.
     * A read by id (mget): it sees a document as soon as it is written, not only after the refresh of the index.
     *
     * @param list<string> $productIds
     *
     * @return array<string, array<mixed>>
     */
    private function documents(array $productIds): array
    {
        $response = $this->client->mget([
            'index' => $this->alias,
            '_source_includes' => 'status,product_version,variants.gross,variants.purchasable',
            'body' => ['ids' => $productIds],
        ]);
        \assert($response instanceof Elasticsearch);
        $docs = $response->asArray()['docs'] ?? null;
        if (!\is_array($docs)) {
            throw new \UnexpectedValueException('Elasticsearch returned no documents to a multi get.');
        }
        $documents = [];
        foreach ($docs as $doc) {
            if (!\is_array($doc) || !\is_string($doc['_id'] ?? null)) {
                throw new \UnexpectedValueException('Elasticsearch returned a document without an id to a multi get.');
            }
            if (isset($doc['error'])) {
                throw new \UnexpectedValueException(\sprintf('Elasticsearch could not read the document of %s: %s', $doc['_id'], json_encode($doc['error'], \JSON_THROW_ON_ERROR)));
            }
            if (true === ($doc['found'] ?? false) && \is_array($doc['_source'] ?? null)) {
                $documents[$doc['_id']] = $doc['_source'];
            }
        }

        return $documents;
    }

    /**
     * @param array{status: string, version: int, variants: list<array{name: string, gross: int|null, grossBefore: int|null, purchasable: bool}>} $product
     * @param array<mixed>|null                                                                                                                   $document
     *
     * @return list<array{string, string}> the kind and the detail of each difference
     */
    private static function compare(array $product, ?array $document): array
    {
        if (null === $document) {
            return [['The search index has no document of a product', 'missing document']];
        }
        $found = [];
        if (($document['status'] ?? null) !== $product['status']) {
            $found[] = ['A document of the search index has not the status of its product', \sprintf('index %s, database %s', self::shown($document['status'] ?? null), $product['status'])];
        }
        if (($document['product_version'] ?? null) !== $product['version']) {
            $found[] = ['A document of the search index has not the version of its product', \sprintf('index %s, database %d', self::shown($document['product_version'] ?? null), $product['version'])];
        }
        $variants = \is_array($document['variants'] ?? null) ? array_values($document['variants']) : [];
        if (\count($variants) !== \count($product['variants'])) {
            $found[] = ['A document of the search index has not the variants of its product', \sprintf('index %d, database %d', \count($variants), \count($product['variants']))];

            return $found;
        }
        foreach ($product['variants'] as $i => $variant) {
            $indexed = \is_array($variants[$i]) ? $variants[$i] : [];
            $gross = $indexed['gross'] ?? null;
            if ($gross !== $variant['gross'] && $gross !== $variant['grossBefore']) {
                $found[] = ['A variant in the search index has not its effective price', \sprintf('%s: index %s, database %s', $variant['name'], self::shown($gross), self::shown($variant['gross']))];
            }
            $purchasable = $indexed['purchasable'] ?? null;
            if ($purchasable !== $variant['purchasable']) {
                $found[] = ['A variant in the search index is not purchasable as its price and stock say', \sprintf('%s: index %s, database %s', $variant['name'], self::shown($purchasable), self::shown($variant['purchasable']))];
            }
        }

        return $found;
    }

    private static function shown(mixed $value): string
    {
        return match (true) {
            null === $value => 'none',
            \is_bool($value) => $value ? 'purchasable' : 'not purchasable',
            \is_scalar($value) => (string) $value,
            default => json_encode($value, \JSON_THROW_ON_ERROR),
        };
    }
}
