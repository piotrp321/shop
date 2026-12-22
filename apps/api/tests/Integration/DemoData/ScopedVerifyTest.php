<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\Ordering\Domain\OrderNumber;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;

/**
 * demo-data:verify --scoped (W13 after a measurement of docs/features/performance-program/spec.md): only what changed
 * after the last verification, relying on the record of a full one, and the orders that are neither of the generator nor
 * of the load scenario named in the violation.
 */
final class ScopedVerifyTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    public function testItRefusesWithoutARecordOfAFullVerification(): void
    {
        $this->allSteps();

        $tester = $this->scoped();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('no full verification is recorded', $this->display($tester));
        self::assertStringNotContainsString('violation(s)', $tester->getDisplay());
    }

    public function testItPassesAfterAFullVerificationAndNamesIt(): void
    {
        $this->allSteps();
        $this->fullVerification();
        $full = $this->record()['full'];

        $tester = $this->scoped();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(
            preg_replace('/[\s!]+/', '', 'relying on the full verification of '.$full) ?? '',
            preg_replace('/[\s!]+/', '', $tester->getDisplay()) ?? '',
        );
    }

    public function testAFullVerificationThatFindsAViolationForgetsTheRecord(): void
    {
        $this->allSteps();
        $this->fullVerification();
        $this->connection()->executeStatement('UPDATE ordering_order SET total_gross = total_gross + 1, total_net = total_net + 1 WHERE number = (SELECT number FROM ordering_order ORDER BY number LIMIT 1 OFFSET 10)');

        self::assertSame(Command::FAILURE, $this->verify(['--only-orders' => true])->getStatusCode());

        self::assertNull($this->connection()->fetchOne('SELECT full_at FROM demo_data_verification') ?: null);
        self::assertSame(Command::FAILURE, $this->scoped()->getStatusCode());
    }

    public function testItDoesNotLookAtDataThatDidNotChangeAfterTheVerification(): void
    {
        $this->allSteps();
        $this->fullVerification();
        // Data the full verification relied on cannot be wrong in a way the scope sees: that is what the record says.
        $this->connection()->executeStatement('UPDATE ordering_order SET total_gross = total_gross + 1, total_net = total_net + 1 WHERE number = (SELECT number FROM ordering_order ORDER BY number LIMIT 1 OFFSET 10)');
        $this->connection()->executeStatement('UPDATE inventory_stock_item SET physical = physical + 5 WHERE variant_id = (SELECT variant_id FROM inventory_stock_movement ORDER BY variant_id LIMIT 1)');

        self::assertSame(Command::SUCCESS, $this->scoped()->getStatusCode());
        self::assertSame(Command::FAILURE, $this->verify(['--only-orders' => true])->getStatusCode());
    }

    public function testItListsAnOrderPlacedAfterTheVerificationWhoseTotalIsNotItsLines(): void
    {
        $this->allSteps();
        $this->fullVerification();
        $number = $this->loadOrder();
        $this->connection()->executeStatement('UPDATE ordering_order SET total_gross = total_gross + 1, total_net = total_net + 1 WHERE number = ?', [$number]);

        $tester = $this->scoped();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('The lines of an order less its discount and with its delivery are not its total: '.$number, $this->display($tester));
    }

    public function testItListsAnOrderWhoseStatusChangedAfterTheVerification(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'paid' ORDER BY number LIMIT 1"));
        $this->fullVerification();
        $this->connection()->executeStatement("UPDATE inventory_reservation SET status = 'committed', updated_at = clock_timestamp() WHERE reservation_key = (SELECT id::text FROM ordering_order WHERE number = ?)", [$number]);

        $tester = $this->scoped();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('A paid order has no active reservation: '.$number, $this->display($tester));
    }

    public function testItListsAPaymentOfAnOrderThatChangedAfterTheVerification(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'paid' ORDER BY number LIMIT 1"));
        $this->fullVerification();
        $this->connection()->executeStatement('UPDATE payment_payment SET amount = amount + 1, completed_at = clock_timestamp() WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);

        $tester = $this->scoped();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('A paid order has no succeeded payment of its total: '.$number, $this->display($tester));
    }

    public function testItListsAnOrderPaidASecondTimeAfterTheVerification(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'paid' ORDER BY number LIMIT 1"));
        $this->fullVerification();
        // A second succeeded payment without a mark for a refund, made now.
        $this->connection()->executeStatement("INSERT INTO payment_payment (id, order_id, provider, amount, currency, status, idempotency_key, request_fingerprint, created_at, completed_at, executed_at)
             SELECT gen_random_uuid(), o.id, 'demo-card', o.total_gross, 'PLN', 'succeeded', 'second-'||o.id::text, repeat('0', 64), clock_timestamp(), clock_timestamp(), clock_timestamp() FROM ordering_order o WHERE o.number = ?", [$number]);

        $tester = $this->scoped();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('An order has two or more succeeded payments without a mark for a refund (paid twice): '.$number, $this->display($tester));
    }

    public function testItListsAVariantWithAMovementAfterTheVerificationThatIsNotItsStock(): void
    {
        $this->allSteps();
        $this->fullVerification();
        $this->connection()->executeStatement(
            "INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, source, occurred_at)
             SELECT gen_random_uuid(), variant_id, 'receipt', 1, 0, physical + 7, reserved, 'admin', clock_timestamp() FROM inventory_stock_item ORDER BY variant_id LIMIT 1",
        );

        $tester = $this->scoped();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('The last movement of a variant is not its stock', $this->display($tester));
    }

    public function testItListsAVariantWhoseStockChangedAfterTheVerificationAgainstItsReservations(): void
    {
        $this->allSteps();
        $this->fullVerification();
        $this->connection()->executeStatement('UPDATE inventory_stock_item SET physical = physical + 1, reserved = reserved + 1, updated_at = clock_timestamp() WHERE variant_id = (SELECT variant_id FROM inventory_stock_item WHERE physical > 0 ORDER BY variant_id LIMIT 1)');

        $tester = $this->scoped();

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('The reserved stock of a variant is not the sum of its active reservations', $this->display($tester));
    }

    public function testAScopedVerificationThatPassesMovesTheRecordAndOneThatFailsDoesNot(): void
    {
        $this->allSteps();
        $this->fullVerification();
        $before = $this->record();
        $number = $this->loadOrder();
        $this->connection()->executeStatement('UPDATE ordering_order SET total_gross = total_gross + 1, total_net = total_net + 1 WHERE number = ?', [$number]);

        self::assertSame(Command::FAILURE, $this->scoped()->getStatusCode());
        self::assertSame($before, $this->record());

        $this->connection()->executeStatement('UPDATE ordering_order SET total_gross = total_gross - 1, total_net = total_net - 1 WHERE number = ?', [$number]);
        self::assertSame(Command::SUCCESS, $this->scoped()->getStatusCode());
        $after = $this->record();
        self::assertSame($before['full'], $after['full']);
        self::assertGreaterThan($before['through'], $after['through']);
    }

    public function testTheLinePricesOfEveryChangedOrderAreCheckedInALargeProfile(): void
    {
        $this->allSteps();
        // The record of a full verification (a profile of 1000000 orders is not the data: the count differs, which is not looked at).
        $this->connection()->executeStatement('INSERT INTO demo_data_verification (id, full_at, through_at) VALUES (1, clock_timestamp(), clock_timestamp())');
        $number = $this->loadOrder(remainder: 3);
        $this->connection()->executeStatement('UPDATE ordering_order_line SET unit_gross = unit_gross + 100 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);

        $tester = $this->scoped(['--orders' => 1_000_000]);

        self::assertStringContainsString('is not the effective price of its variant at the placement: '.$number, $this->display($tester));
    }

    public function testGeneratingTheCategoriesAgainForgetsTheRecord(): void
    {
        $this->allSteps();
        $this->fullVerification();
        self::assertNotFalse($this->connection()->fetchOne('SELECT 1 FROM demo_data_verification'));

        $this->step('demo-data:categories');

        self::assertFalse($this->connection()->fetchOne('SELECT 1 FROM demo_data_verification'));
    }

    public function testTheMigratedSchemaKnowsTheTableOfTheRecord(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(\Doctrine\ORM\EntityManagerInterface::class, $entityManager);

        $updates = array_values(array_filter(
            new \Doctrine\ORM\Tools\SchemaTool($entityManager)->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata()),
            static fn (string $sql): bool => str_contains($sql, 'demo_data_verification'),
        ));

        self::assertSame([], $updates);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function fullVerification(array $input = []): void
    {
        $tester = $this->verify($input + ['--only-orders' => true]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function scoped(array $input = []): \Symfony\Component\Console\Tester\CommandTester
    {
        return $this->verify($input + ['--scoped' => true]);
    }

    /**
     * @return array{full: string, through: string}
     */
    private function record(): array
    {
        $row = $this->connection()->fetchAssociative('SELECT full_at::text AS full, through_at::text AS through FROM demo_data_verification');
        self::assertIsArray($row);

        return ['full' => $this->text($row['full']), 'through' => $this->text($row['through'])];
    }

    private function display(\Symfony\Component\Console\Tester\CommandTester $tester): string
    {
        return preg_replace('/\s+(! )?/', ' ', $tester->getDisplay()) ?? '';
    }

    /**
     * A copy of an unpaid cancelled order of the generator (one whose lines are still at the current price of their variants, without a promotion, since the copy is placed now) as a guest order placed now (after any verification), under a
     * new number after the last one. Returns the number.
     */
    private function loadOrder(string $email = 'load-1-1-1-1@example.com', ?int $remainder = null): string
    {
        $connection = $this->connection();
        $source = $this->text($connection->fetchOne("SELECT id FROM ordering_order WHERE paid_at IS NULL AND status = 'cancelled' AND discount_code IS NULL AND owner_type = 'guest' AND NOT EXISTS (SELECT 1 FROM ordering_order_line l LEFT JOIN pricing_variant_price p ON p.variant_id = l.variant_id WHERE l.order_id = ordering_order.id AND (p.variant_id IS NULL OR l.unit_gross <> p.gross_amount OR l.promotion_id IS NOT NULL)) ORDER BY number LIMIT 1"));
        $last = $this->text($connection->fetchOne('SELECT number FROM ordering_order ORDER BY CAST(substr(number, 3) AS bigint) DESC LIMIT 1'));
        $index = (int) substr($last, 2) + 1;
        while (null !== $remainder && ($index - OrderNumber::FIRST) % 10 !== $remainder) {
            ++$index;
        }
        $number = substr($last, 0, 2).$index;
        $id = $this->text($connection->fetchOne('SELECT gen_random_uuid()'));
        foreach (['ordering_order' => 'id', 'ordering_order_line' => 'order_id', 'ordering_order_status_change' => 'order_id', 'ordering_order_delivery_vat' => 'order_id'] as $table => $key) {
            $connection->executeStatement(\sprintf('CREATE TEMP TABLE clone AS SELECT * FROM %s WHERE %s = ?', $table, $key), [$source]);
            $connection->executeStatement(\sprintf('UPDATE clone SET %s = ?', $key), [$id]);
            if ('ordering_order' === $table) {
                $connection->executeStatement('UPDATE clone SET number = ?, idempotency_key = ?, email = ?, placed_at = clock_timestamp(), payment_deadline = clock_timestamp() + interval \'1 hour\', cancelled_at = clock_timestamp()', [$number, $id, $email]);
            }
            if ('ordering_order_line' === $table) {
                $connection->executeStatement('UPDATE clone SET id = gen_random_uuid()');
            }
            if ('ordering_order_status_change' === $table) {
                $connection->executeStatement('UPDATE clone SET occurred_at = clock_timestamp()');
            }
            $connection->executeStatement(\sprintf('INSERT INTO %s SELECT * FROM clone', $table));
            $connection->executeStatement('DROP TABLE clone');
        }

        return $number;
    }
}
