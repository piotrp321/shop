<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A regression test of the rows the products step writes: the digest of the identity columns of the products, their
 * variants, prices and price history, for the profile small with the seed of profiles.yaml and the reference moment of the
 * tests. A change of the generator that moves an id, a slug, a name, a short description, a variant or a price fails here:
 * update the digest only when the change of the values is intended (every product draws from a stream of its own since
 * the products and the prices are written in one pass, so the digests were recomputed then; docs/features/demo-data/spec.md).
 */
final class GeneratedCatalogDigestTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    /** The columns of catalog_product and catalog_product_variant of the catalog step, one line per row. */
    private const string PRODUCTS_AND_VARIANTS = '5fce038606c35206f9e191ea85e03442';
    /** The columns of pricing_variant_price and pricing_price_history of the products step, one line per row. */
    private const string PRICES = 'dee4f9de86ef22fb9b6aa698e33153d8';

    protected function setUp(): void
    {
        self::assertSame(0, $this->int($this->connection()->fetchOne('SELECT count(*) FROM catalog_product')), 'shop_test has catalog rows that are not the ones of this test.');
        self::assertSame(0, $this->int($this->connection()->fetchOne('SELECT count(*) FROM pricing_variant_price')), 'shop_test has price rows that are not the ones of this test.');
    }

    public function testTheIdsSlugsNamesShortDescriptionsAndVariantsAreTheOnesOfTheDigest(): void
    {
        $this->succeeds('demo-data:categories');
        $this->succeeds('demo-data:products');

        $connection = $this->connection();
        self::assertSame(2_000, $this->int($connection->fetchOne('SELECT count(*) FROM catalog_product')));
        $products = $this->text($connection->fetchOne("SELECT md5(string_agg(id || '|' || slug || '|' || name || '|' || short_description, E'\\n' ORDER BY id)) FROM catalog_product"));
        $variants = $this->text($connection->fetchOne("SELECT md5(string_agg(id || '|' || product_id || '|' || position || '|' || option_values::text || '|' || values_key, E'\\n' ORDER BY id)) FROM catalog_product_variant"));

        self::assertSame(self::PRODUCTS_AND_VARIANTS, md5($products.'|'.$variants), 'products '.$products.', variants '.$variants);
    }

    public function testThePricesAndTheirHistoryAreTheOnesOfTheDigest(): void
    {
        $this->succeeds('demo-data:categories');
        $this->succeeds('demo-data:products');

        $connection = $this->connection();
        $prices = $this->text($connection->fetchOne("SELECT md5(string_agg(t::text, E'\\n' ORDER BY t.variant_id)) FROM pricing_variant_price t"));
        $history = $this->text($connection->fetchOne("SELECT md5(string_agg(t::text, E'\\n' ORDER BY t.id)) FROM pricing_price_history t"));

        self::assertSame(self::PRICES, md5($prices.'|'.$history), 'prices '.$prices.', history '.$history);
    }
}
