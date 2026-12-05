<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

use App\DemoData\Copy\Sql;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\Connection;

/**
 * The catalog checks of demo-data:verify: a published product has a variant and the number of generated products is the
 * one of the profile (the products of the seed are left out). Returns the violations; none means the data is consistent.
 */
final readonly class CatalogVerifier
{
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
        return [
            ...$this->publishedWithoutVariant(),
            ...$this->counts($context, array_keys($this->seed->products())),
        ];
    }

    /**
     * @return list<string>
     */
    private function publishedWithoutVariant(): array
    {
        /** @var list<string> $slugs */
        $slugs = $this->connection->fetchFirstColumn(
            "SELECT p.slug FROM catalog_product p WHERE p.status = 'published' AND NOT EXISTS (SELECT 1 FROM catalog_product_variant v WHERE v.product_id = p.id) ORDER BY p.slug LIMIT ".(Listing::SHOWN + 1),
        );

        return Listing::of('A published product has no variant', $slugs);
    }

    /**
     * @param list<string> $seedSlugs
     *
     * @return list<string>
     */
    private function counts(RunContext $context, array $seedSlugs): array
    {
        $generated = Sql::int($this->connection->fetchOne('SELECT count(*) FROM catalog_product WHERE NOT (slug = ANY(?::text[]))', [Sql::textArray($seedSlugs)]));
        if ($generated === $context->profile->products) {
            return [];
        }

        return [\sprintf('The profile "%s" has %d products of the generator, the table has %d.', $context->profile->name, $context->profile->products, $generated)];
    }
}
