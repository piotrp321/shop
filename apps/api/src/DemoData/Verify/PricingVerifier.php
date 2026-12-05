<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use App\DemoData\Copy\Sql;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\Connection;

/**
 * The price checks of demo-data:verify: every generated variant has a current price and a history that ends with it, and
 * no price belongs to a missing variant. Returns the violations; none means the prices are consistent.
 */
final readonly class PricingVerifier
{
    /** The check of the last entry reads the history of every variant it looks at: it covers one variant in this many products of the profile (all in the small profiles). */
    private const int PRODUCTS_PER_CHECKED_VARIANT = 300_000;

    public function __construct(
        private Connection $connection,
        private SeedCatalog $seed,
    ) {
    }

    /**
     * @return list<string>
     */
    public function violations(RunContext $context): array
    {
        $seedSlugs = Sql::textArray(array_keys($this->seed->products()));

        return [
            ...$this->variantsWithout('pricing_variant_price', 'A variant has no current price', $seedSlugs),
            ...$this->variantsWithout('pricing_price_history', 'A variant has no price history entry', $seedSlugs),
            ...$this->currentPriceNotLastEntry($seedSlugs, max(1, intdiv($context->profile->products, self::PRODUCTS_PER_CHECKED_VARIANT))),
            ...$this->pricesWithoutVariant(),
        ];
    }

    /**
     * @return list<string>
     */
    private function variantsWithout(string $table, string $what, string $seedSlugs): array
    {
        /** @var list<string> $slugs */
        $slugs = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT p.slug FROM catalog_product_variant v JOIN catalog_product p ON p.id = v.product_id
             WHERE NOT (p.slug = ANY(?::text[])) AND NOT EXISTS (SELECT 1 FROM '.$table.' t WHERE t.variant_id = v.id) ORDER BY p.slug LIMIT '.(Listing::SHOWN + 1),
            [$seedSlugs],
        );

        return Listing::of($what.' (products)', $slugs);
    }

    /**
     * The condition that a row is in the sample of one in `every`: its hash (an integer expression such as hashtext())
     * divides by `every`. The hash is widened first, because abs() of the smallest integer does not fit an integer.
     */
    public static function inSample(string $hash, int $every): string
    {
        return \sprintf('abs((%s)::bigint) %% %d = 0', $hash, $every);
    }

    /**
     * @param int $every one variant in this many is checked (1: all), a deterministic sample by the id of the variant
     *
     * @return list<string>
     */
    private function currentPriceNotLastEntry(string $seedSlugs, int $every): array
    {
        // The sample is part of the text of the statement, not a parameter: a statement that PostgreSQL has prepared
        // and planned generically cannot tell that most variants are left out, and then joins the tables badly.
        $sample = $every > 1 ? ' AND '.self::inSample('hashtext(pr.variant_id::text)', $every) : '';
        /** @var list<string> $slugs */
        $slugs = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT p.slug FROM pricing_variant_price pr JOIN catalog_product_variant v ON v.id = pr.variant_id JOIN catalog_product p ON p.id = v.product_id
             JOIN LATERAL (SELECT * FROM pricing_price_history h WHERE h.variant_id = pr.variant_id ORDER BY h.changed_at DESC, h.id DESC LIMIT 1) l ON true
             WHERE NOT (p.slug = ANY(?::text[]))'.$sample.'
               AND (l.gross_amount, l.net_amount, l.vat_amount, l.vat_rate_bp, l.tax_class, l.currency, l.changed_at) IS DISTINCT FROM (pr.gross_amount, pr.net_amount, pr.vat_amount, pr.vat_rate_bp, pr.tax_class, pr.currency, pr.updated_at)
             ORDER BY p.slug LIMIT '.(Listing::SHOWN + 1),
            [$seedSlugs],
        );

        return Listing::of('The current price of a variant is not the last entry of its history (products)', $slugs);
    }

    /**
     * @return list<string>
     */
    private function pricesWithoutVariant(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT pr.variant_id FROM pricing_variant_price pr WHERE NOT EXISTS (SELECT 1 FROM catalog_product_variant v WHERE v.id = pr.variant_id) ORDER BY pr.variant_id LIMIT '.(Listing::SHOWN + 1),
        );

        return Listing::of('A price belongs to a variant that does not exist (variants)', $ids);
    }
}
