<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migrated test database and the Doctrine mapping describe the same schema of Ordering (what an empty
 * `doctrine:migrations:diff` checks), and the indexes of the list of the panel are there as the migration made them:
 * descending, on lower(email) (unknown to the mapping) and partial for the pending refunds.
 */
final class OrderingSchemaTest extends KernelTestCase
{
    public function testMigratedSchemaMatchesTheMapping(): void
    {
        $entityManager = $this->entityManager();

        $updates = array_values(array_filter(
            new SchemaTool($entityManager)->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata()),
            static fn (string $sql): bool => str_contains($sql, 'ordering_'),
        ));

        self::assertSame([], $updates);
    }

    public function testTheListOfThePanelHasItsIndexes(): void
    {
        $indexes = $this->entityManager()->getConnection()->fetchAllKeyValue(
            "SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'ordering_order' AND indexname IN ('ordering_order_placed_at_id_idx', 'ordering_order_status_placed_at_id_idx', 'ordering_order_lower_email_idx', 'ordering_order_pending_refund_due_idx', 'ordering_order_pending_refund_placed_idx') ORDER BY indexname",
        );

        self::assertSame([
            'ordering_order_lower_email_idx' => 'CREATE INDEX ordering_order_lower_email_idx ON public.ordering_order USING btree (lower((email)::text))',
            'ordering_order_pending_refund_due_idx' => 'CREATE INDEX ordering_order_pending_refund_due_idx ON public.ordering_order USING btree (pending_refund_due_at, id) WHERE (pending_refund_due_at IS NOT NULL)',
            'ordering_order_pending_refund_placed_idx' => 'CREATE INDEX ordering_order_pending_refund_placed_idx ON public.ordering_order USING btree (placed_at DESC, id DESC) WHERE (pending_refund_due_at IS NOT NULL)',
            'ordering_order_placed_at_id_idx' => 'CREATE INDEX ordering_order_placed_at_id_idx ON public.ordering_order USING btree (placed_at DESC, id DESC)',
            'ordering_order_status_placed_at_id_idx' => 'CREATE INDEX ordering_order_status_placed_at_id_idx ON public.ordering_order USING btree (status, placed_at DESC, id DESC)',
        ], $indexes);
    }

    public function testTheDeliveryHasItsColumnsAndTheTableOfItsVatShares(): void
    {
        $connection = $this->entityManager()->getConnection();

        self::assertSame(
            [
                ['delivery_gross', 'bigint', 'NO', '0'],
                ['delivery_method_id', 'uuid', 'YES', null],
                ['delivery_method_name', 'character varying', 'YES', null],
                ['delivery_net', 'bigint', 'NO', '0'],
                ['delivery_tracking_url_template', 'character varying', 'YES', null],
                ['delivery_vat', 'bigint', 'NO', '0'],
                ['tracking_number', 'character varying', 'YES', null],
            ],
            $connection->fetchAllNumeric("SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'ordering_order' AND (column_name LIKE 'delivery%' OR column_name = 'tracking_number') ORDER BY column_name"),
        );
        self::assertSame(
            ['gross', 'net', 'order_id', 'vat', 'vat_rate_bp'],
            $connection->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name = 'ordering_order_delivery_vat' ORDER BY column_name"),
        );
        self::assertSame(
            'PRIMARY KEY (order_id, vat_rate_bp)',
            $connection->fetchOne("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'ordering_order_delivery_vat'::regclass AND contype = 'p'"),
        );
    }

    public function testTheHistoryOfACustomerHasItsPartialIndex(): void
    {
        $definition = $this->entityManager()->getConnection()->fetchOne(
            "SELECT indexdef FROM pg_indexes WHERE tablename = 'ordering_order' AND indexname = 'ordering_order_customer_placed_at_id_idx'",
        );

        self::assertSame(
            "CREATE INDEX ordering_order_customer_placed_at_id_idx ON public.ordering_order USING btree (customer_id, placed_at DESC, id DESC) WHERE ((owner_type)::text = 'customer'::text)",
            $definition,
        );
    }

    public function testTheCustomerListHasItsSortAndSearchIndexes(): void
    {
        $indexes = $this->entityManager()->getConnection()->fetchAllKeyValue(
            "SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'ordering_customer' AND indexname <> 'ordering_customer_pkey' ORDER BY indexname",
        );

        self::assertSame([
            'ordering_customer_email_bigrams_idx' => 'CREATE INDEX ordering_customer_email_bigrams_idx ON public.ordering_customer USING gin (ordering_text_bigrams(lower((email)::text)))',
            'ordering_customer_email_trgm_idx' => 'CREATE INDEX ordering_customer_email_trgm_idx ON public.ordering_customer USING gin (lower((email)::text) gin_trgm_ops)',
            'ordering_customer_last_order_at_idx' => 'CREATE INDEX ordering_customer_last_order_at_idx ON public.ordering_customer USING btree (last_order_at DESC, customer_id)',
            'ordering_customer_name_bigrams_idx' => 'CREATE INDEX ordering_customer_name_bigrams_idx ON public.ordering_customer USING gin (ordering_text_bigrams(lower((full_name)::text)))',
            'ordering_customer_name_idx' => 'CREATE INDEX ordering_customer_name_idx ON public.ordering_customer USING btree (lower((full_name)::text), customer_id)',
            'ordering_customer_name_trgm_idx' => 'CREATE INDEX ordering_customer_name_trgm_idx ON public.ordering_customer USING gin (lower((full_name)::text) gin_trgm_ops)',
            'ordering_customer_order_count_idx' => 'CREATE INDEX ordering_customer_order_count_idx ON public.ordering_customer USING btree (order_count DESC, customer_id)',
            'ordering_customer_paid_gross_idx' => 'CREATE INDEX ordering_customer_paid_gross_idx ON public.ordering_customer USING btree (paid_gross DESC, customer_id)',
        ], $indexes);
    }

    public function testTheOrderSearchHasItsTrigramAndBigramIndexesOnTheSameExpression(): void
    {
        $indexes = $this->entityManager()->getConnection()->fetchAllKeyValue(
            "SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'ordering_order' AND indexname LIKE 'ordering_order_search_%' ORDER BY indexname",
        );
        $text = "lower((((((number)::text || '\x1f'::text) || (email)::text) || '\x1f'::text) || (full_name)::text))";

        self::assertSame([
            'ordering_order_search_bigrams_idx' => "CREATE INDEX ordering_order_search_bigrams_idx ON public.ordering_order USING gin (ordering_text_bigrams({$text}))",
            'ordering_order_search_trgm_idx' => "CREATE INDEX ordering_order_search_trgm_idx ON public.ordering_order USING gin ({$text} gin_trgm_ops)",
        ], $indexes);
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
