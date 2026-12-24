<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Orders\InvoicesLoader;
use App\Ordering\Domain\OrderNumber;
use App\Tests\Support\Monotonic;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;

/**
 * The order and stock checks of demo-data:verify on the data of every database step of the profile small, and on each
 * violation of the specification injected into it.
 */
final class OrderVerifyTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    public function testItPassesAfterEveryStep(): void
    {
        $this->allSteps();

        $tester = $this->verify();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testItListsAVariantWithoutAStockRecord(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement('DELETE FROM inventory_stock_item WHERE variant_id = (SELECT variant_id FROM inventory_stock_item WHERE physical = 0 ORDER BY variant_id LIMIT 1)');

        $this->assertViolation('A variant has no stock record');
    }

    public function testItListsReservedStockThatIsNotTheSumOfTheActiveReservations(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement('UPDATE inventory_stock_item SET physical = physical + 1, reserved = reserved + 1 WHERE variant_id = (SELECT variant_id FROM inventory_stock_item WHERE physical > 0 ORDER BY variant_id LIMIT 1)');

        $this->assertViolation('The reserved stock of a variant is not the sum of its active reservations');
    }

    public function testItListsStockThatIsNotTheLastMovement(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement("UPDATE inventory_stock_item SET physical = physical + 5 WHERE variant_id = (SELECT variant_id FROM inventory_stock_movement WHERE type = 'commit' ORDER BY variant_id LIMIT 1)");

        $this->assertViolation('The last movement of a variant is not its stock');
    }

    public function testItListsAVariantWhoseWarehousesDoNotHoldItsPhysicalStock(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement('UPDATE inventory_warehouse_stock SET physical = physical - 1 WHERE variant_id = (SELECT variant_id FROM inventory_warehouse_stock ORDER BY variant_id LIMIT 1)');

        $this->assertViolation('The warehouses of a variant do not hold its physical stock');
    }

    public function testItListsAPaidOrderWithoutAnActiveReservation(): void
    {
        $this->allSteps();
        $number = $this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'paid' ORDER BY number LIMIT 1");
        $this->connection()->executeStatement("UPDATE inventory_reservation SET status = 'committed' WHERE reservation_key = (SELECT id::text FROM ordering_order WHERE number = ?)", [$number]);

        $this->assertViolation('A paid order has no active reservation: '.$this->text($number));
    }

    public function testItListsAnOrderWhoseLinesLessTheDiscountAreNotItsTotal(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT number FROM ordering_order ORDER BY number LIMIT 1 OFFSET 10'));
        $this->connection()->executeStatement('UPDATE ordering_order SET total_gross = total_gross + 1, total_net = total_net + 1 WHERE number = ?', [$number]);

        $this->assertViolation('The lines of an order less its discount and with its delivery are not its total: '.$number);
    }

    public function testItListsAShippedOrderWithoutItsInvoice(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT number FROM ordering_order WHERE shipped_at IS NOT NULL AND returned_at IS NULL ORDER BY number LIMIT 1'));
        $this->connection()->executeStatement('UPDATE invoicing_invoice SET total_gross = total_gross + 1, total_net = total_net + 1 WHERE order_number = ?', [$number]);

        $this->assertViolation('A shipped order of the generator has no single invoice of its total (orders): '.$number);
    }

    public function testItListsAReturnedOrderWithoutItsCorrection(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT number FROM ordering_order WHERE returned_at IS NOT NULL ORDER BY number DESC LIMIT 1'));
        $this->connection()->executeStatement("UPDATE invoicing_invoice SET correction_kind = 'zero' WHERE order_number = ? AND kind = 'KOR'", [$number]);

        $this->assertViolation('A returned order of the generator has no correction of its return (orders): '.$number);
    }

    public function testItListsADocumentWithTheKsefStateOfAnotherDate(): void
    {
        $this->allSteps();
        $document = $this->text($this->connection()->fetchOne("SELECT number FROM invoicing_invoice WHERE kind = 'VAT' AND ksef_status = 'accepted' ORDER BY number LIMIT 1"));
        $this->connection()->executeStatement("UPDATE invoicing_invoice SET ksef_status = 'off', ksef_reference = NULL, ksef_number = NULL, ksef_accepted_at = NULL WHERE number = ?", [$document]);

        $this->assertViolation('A document of the generator has not the KSeF state of its date (off before KSeF was turned on, accepted with a reference and a number after) (documents): '.$document);
    }

    public function testItListsADocumentAfterKsefInAnotherStateThanAccepted(): void
    {
        $this->allSteps();
        $document = $this->text($this->connection()->fetchOne("SELECT number FROM invoicing_invoice WHERE kind = 'VAT' AND ksef_status = 'accepted' ORDER BY number LIMIT 1"));
        $this->connection()->executeStatement("UPDATE invoicing_invoice SET ksef_status = 'rejected' WHERE number = ?", [$document]);

        $this->assertViolation('A document of the generator has not the KSeF state of its date (off before KSeF was turned on, accepted with a reference and a number after) (documents): '.$document);
    }

    public function testItListsASeriesWithAGap(): void
    {
        $this->allSteps();
        $series = $this->text($this->connection()->fetchOne("SELECT series FROM invoicing_invoice WHERE kind = 'VAT' GROUP BY series HAVING count(*) > 3 ORDER BY series LIMIT 1"));
        $this->connection()->executeStatement('UPDATE invoicing_invoice SET sequence = sequence + 1, number = '.InvoicesLoader::number('series', '(sequence + 1)').' WHERE series = ? AND sequence = (SELECT max(sequence) FROM invoicing_invoice WHERE series = ?)', [$series, $series]);

        $this->assertViolation('A series of documents has a gap, a repeated number or a number not of its series and sequence (series): '.$series);
    }

    /**
     * @return iterable<string, array{string}> the change of the delivery of an order that its totals do not follow
     */
    public static function deliveriesNotInTheTotals(): iterable
    {
        yield 'a delivery not added to the totals' => ['UPDATE ordering_order SET delivery_gross = delivery_gross + 1999, delivery_net = delivery_net + 1625, delivery_vat = delivery_vat + 374 WHERE number = ?'];
        yield 'the net and the VAT of the delivery apart from the totals' => ['UPDATE ordering_order SET delivery_net = delivery_net + 1, delivery_vat = delivery_vat - 1 WHERE number = ?'];
    }

    #[DataProvider('deliveriesNotInTheTotals')]
    public function testItListsAnOrderWhoseDeliveryIsNotInItsTotals(string $sql): void
    {
        $this->allSteps();
        $number = $this->unpaidOrder();
        $this->connection()->executeStatement($sql, [$number]);

        $this->assertViolation('The lines of an order less its discount and with its delivery are not its total: '.$number);
    }

    /**
     * A generated order without a payment (whose total no payment has to match) and with a delivery cost.
     */
    private function unpaidOrder(): string
    {
        return $this->text($this->connection()->fetchOne('SELECT number FROM ordering_order WHERE paid_at IS NULL AND delivery_gross > 0 ORDER BY number LIMIT 1'));
    }

    public function testItListsAnOrderWhosePaymentStateIsNotTheOneItsStatusAndItsRefundsGive(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'delivered' ORDER BY number LIMIT 1"));
        $this->connection()->executeStatement("UPDATE ordering_order SET payment_state = 'refunded' WHERE number = ?", [$number]);

        $this->assertViolation('The payment state of an order is not the one its status, payment and refunds give: '.$number);
    }

    public function testItListsAReturnedOrderWhoseRefundIsNotTransferredButWhosePaymentStateIsRefunded(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT o.number FROM ordering_order o JOIN ordering_order_return r ON r.order_id = o.id WHERE r.refund_completed_at IS NULL ORDER BY o.number LIMIT 1'));
        $this->connection()->executeStatement("UPDATE ordering_order SET payment_state = 'refunded' WHERE number = ?", [$number]);

        $this->assertViolation('The payment state of an order is not the one its status, payment and refunds give: '.$number);
    }

    public function testItListsALineWithoutTheSkuOfItsVariant(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT o.number FROM ordering_order o ORDER BY o.number LIMIT 1 OFFSET 20'));
        $this->connection()->executeStatement("UPDATE ordering_order_line SET sku = 'OTHER-1' WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?) AND position = 0", [$number]);

        $this->assertViolation('A line of an order of the generator has not the SKU of its variant: '.$number);
    }

    public function testItListsAnOrderWhoseDeliverySharesAreNotItsDelivery(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT number FROM ordering_order WHERE delivery_gross > 0 ORDER BY number LIMIT 1'));
        $this->connection()->executeStatement('DELETE FROM ordering_order_delivery_vat WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);

        $this->assertViolation('The delivery of an order is not the sum of its shares by VAT rate (or a share has a rate no line has): '.$number);
    }

    public function testItListsTheRequestsOfAnOrderNotNumberedInTheOrderTheyCameIn(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT o.number FROM ordering_order o JOIN ordering_return_request r ON r.order_id = o.id WHERE r.sequence = 2 ORDER BY o.number LIMIT 1'));
        $this->connection()->executeStatement("UPDATE ordering_return_request SET submitted_at = (SELECT p.submitted_at - interval '1 hour' FROM ordering_return_request p WHERE p.order_id = ordering_return_request.order_id AND p.sequence = 1)
            WHERE sequence = 2 AND order_id = (SELECT id FROM ordering_order WHERE number = ?)", [$number]);

        $this->assertViolation('The requests of an order of the generator are not numbered in the order they were submitted: '.$number);
    }

    public function testItListsARefundThatIsNotTheGrossTotalOfTheOrder(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT o.number FROM ordering_order o JOIN ordering_order_return r ON r.order_id = o.id ORDER BY o.number LIMIT 1'));
        $this->connection()->executeStatement('UPDATE ordering_order_return SET refund_amount = refund_amount - 1 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);

        $this->assertViolation('A refund of an order of the generator is not its gross total (a cancellation) or the value of its returned pieces (the returns): '.$number);
    }

    /**
     * @return iterable<string, array{string}> the change of an order whose delivery breaks the rules of its method and status
     */
    public static function inconsistentDeliveries(): iterable
    {
        $shipped = 'o.shipped_at IS NOT NULL AND o.delivery_tracking_url_template IS NOT NULL AND o.pickup_point IS NULL';
        yield 'no delivery method' => ['UPDATE ordering_order SET delivery_method_id = NULL, delivery_method_name = NULL, delivery_tracking_url_template = NULL, tracking_number = NULL WHERE number = (SELECT o.number FROM ordering_order o WHERE o.delivery_gross = 0 AND o.pickup_point IS NULL ORDER BY o.number LIMIT 1) RETURNING number'];
        yield 'a tracking number of a shape Ordering refuses' => ["UPDATE ordering_order SET tracking_number = 'two words' WHERE number = (SELECT o.number FROM ordering_order o WHERE $shipped ORDER BY o.number LIMIT 1) RETURNING number"];
        yield 'a pickup point without billing details' => ['UPDATE ordering_order SET billing_details = NULL WHERE number = (SELECT o.number FROM ordering_order o WHERE o.pickup_point IS NOT NULL ORDER BY o.number LIMIT 1) RETURNING number'];
        yield 'a courier order with billing details of a person' => ['UPDATE ordering_order SET billing_details = \'{"type": "person", "name": "Jan Kowalski", "nip": null, "street": "ul. Polna 1", "postalCode": "00-001", "city": "Warszawa"}\' WHERE number = (SELECT o.number FROM ordering_order o WHERE o.pickup_point IS NULL AND o.billing_details IS NULL ORDER BY o.number LIMIT 1) RETURNING number'];
        yield 'a courier order with a company without a valid NIP' => ["UPDATE ordering_order SET billing_details = jsonb_build_object('type', 'company', 'name', 'Firma', 'nip', '12', 'street', 'ul. Polna 1', 'postalCode', '00-001', 'city', 'Warszawa') WHERE number = (SELECT o.number FROM ordering_order o WHERE o.pickup_point IS NULL AND o.billing_details IS NULL ORDER BY o.number LIMIT 1) RETURNING number"];
        yield 'a courier order with a company whose NIP the KSeF refuses (00 after the first digit, a valid checksum)' => ["UPDATE ordering_order SET billing_details = jsonb_build_object('type', 'company', 'name', 'Firma', 'nip', '7007435673', 'street', 'ul. Polna 1', 'postalCode', '00-001', 'city', 'Warszawa') WHERE number = (SELECT o.number FROM ordering_order o WHERE o.pickup_point IS NULL AND o.billing_details IS NULL ORDER BY o.number LIMIT 1) RETURNING number"];
        yield 'a pickup point order with a company without a NIP' => ["UPDATE ordering_order SET billing_details = jsonb_set(billing_details, '{type}', '\"company\"') - 'nip' WHERE number = (SELECT o.number FROM ordering_order o WHERE o.pickup_point IS NOT NULL ORDER BY o.number LIMIT 1) RETURNING number"];
        yield 'a pickup point order with a company whose NIP the KSeF refuses' => ["UPDATE ordering_order SET billing_details = jsonb_set(billing_details, '{type}', '\"company\"') || '{\"nip\": \"7007435673\"}' WHERE number = (SELECT o.number FROM ordering_order o WHERE o.pickup_point IS NOT NULL ORDER BY o.number LIMIT 1) RETURNING number"];
        yield 'a pickup point without its city' => ["UPDATE ordering_order SET pickup_point = pickup_point - 'city' WHERE number = (SELECT o.number FROM ordering_order o WHERE o.pickup_point IS NOT NULL ORDER BY o.number LIMIT 1) RETURNING number"];
        yield 'an order to an address without its street' => ["UPDATE ordering_order SET street = NULL, postal_code = NULL, city = NULL, pickup_point = '{}' WHERE number = (SELECT o.number FROM ordering_order o WHERE o.pickup_point IS NULL ORDER BY o.number LIMIT 1) RETURNING number"];
    }

    #[DataProvider('inconsistentDeliveries')]
    public function testItListsAnOrderWhoseDeliveryDoesNotFitItsMethodAndStatus(string $sql): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne($sql));

        $this->assertViolation('An order of the generator has no delivery method, or its pickup point, shipping address, billing details or tracking number do not fit its method and status: '.$number);
    }

    public function testATrackingNumberOfAMethodWithoutATemplateIsNoViolation(): void
    {
        $this->allSteps();
        // Staff give a shipment a number whatever its method (W8 of docs/features/delivery/spec.md), the demo traffic too.
        self::assertSame(1, $this->connection()->executeStatement("UPDATE ordering_order SET tracking_number = 'DEMO-1' WHERE number = (SELECT o.number FROM ordering_order o WHERE o.shipped_at IS NOT NULL AND o.delivery_tracking_url_template IS NULL ORDER BY o.number LIMIT 1)"));

        $tester = $this->verify();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testAnOrderWithACartDiscountIsNoViolation(): void
    {
        $this->allSteps();
        $this->orderWithCartDiscount(100);

        $tester = $this->verify();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testItListsAnOrderWhoseLineDiscountsAreNotItsCartDiscount(): void
    {
        $this->allSteps();
        $number = $this->orderWithCartDiscount(101);

        $this->assertViolation('The lines of an order less its discount and with its delivery are not its total: '.$number);
    }

    public function testItListsAPaidOrderWithoutAPaymentOfItsTotal(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'delivered' ORDER BY number LIMIT 1"));
        $this->connection()->executeStatement('UPDATE payment_payment SET amount = amount + 1 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);

        $this->assertViolation('A paid order has no succeeded payment of its total: '.$number);
    }

    public function testItListsAnOrderPaidTwice(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'delivered' ORDER BY number LIMIT 1"));
        $this->secondPayment($number);

        $this->assertViolation('An order has two or more succeeded payments without a mark for a refund (paid twice): '.$number.'; 1 in all.');
    }

    public function testASecondSucceededPaymentMarkedForARefundIsNoViolation(): void
    {
        $this->allSteps();
        // The generator writes such payments (P5 of docs/features/payment/spec.md): the check has to tell them apart.
        self::assertGreaterThan(0, $this->int($this->connection()->fetchOne("SELECT count(*) FROM (SELECT order_id FROM payment_payment WHERE status = 'succeeded' GROUP BY order_id HAVING count(*) > 1) d")));
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'delivered' ORDER BY number LIMIT 1"));
        $this->secondPayment($number, 'duplicate');

        $tester = $this->verify();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testItListsAnOrderWithACodeWithoutItsUsage(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT number FROM ordering_order WHERE discount_code IS NOT NULL ORDER BY number LIMIT 1'));
        $this->connection()->executeStatement('DELETE FROM pricing_discount_code_usage WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);

        $this->assertViolation('An order with a discount code has no usage of the code: '.$number);
    }

    public function testItListsALineWhoseUnitPriceIsNotTheEffectivePriceAtThePlacement(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT number FROM ordering_order WHERE discount_code IS NULL ORDER BY number LIMIT 1 OFFSET 20'));
        $this->connection()->executeStatement('UPDATE ordering_order_line SET unit_gross = unit_gross + 100, unit_net = unit_net + 100 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?) AND position = 0', [$number]);

        $this->assertViolation('The unit price of a line is not the effective price of its variant at the placement: '.$number);
    }

    public function testItListsAWrongPriceOnTheLastLineOfTheLastOrder(): void
    {
        $this->allSteps();
        // The lines are checked as their rows stream in: the last one is checked after the last row.
        $number = $this->text($this->connection()->fetchOne('SELECT number FROM ordering_order ORDER BY number DESC LIMIT 1'));
        $this->connection()->executeStatement('UPDATE ordering_order_line SET unit_gross = unit_gross + 100, unit_net = unit_net + 100 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?) AND position = (SELECT max(position) FROM ordering_order_line WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?))', [$number, $number]);

        $this->assertViolation('The unit price of a line is not the effective price of its variant at the placement: '.$number.'; 1 in all.');
    }

    public function testItListsALineInAPromotionWithoutItsCopy(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne('SELECT o.number FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id WHERE l.promotion_id IS NOT NULL ORDER BY o.number LIMIT 1'));
        $this->connection()->executeStatement('UPDATE ordering_order_line SET promotion_id = NULL, promotion_name = NULL, promotion_percent_off = NULL, regular_unit_gross = NULL WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);

        $this->assertViolation('The unit price of a line is not the effective price of its variant at the placement: '.$number);
    }

    public function testALargeProfileChecksTheLinePricesOfASampleOfTheOrders(): void
    {
        $this->allSteps();
        $connection = $this->connection();
        // --orders 1000000 makes the sample one order in ten by its index (number - 100001); the counts then differ, which is not what is looked at.
        $outOfSample = $this->text($connection->fetchOne('SELECT number FROM ordering_order WHERE (CAST(substr(number, 3) AS bigint) - 100001) % 10 = 3 ORDER BY number LIMIT 1'));
        $connection->executeStatement('UPDATE ordering_order_line SET unit_gross = unit_gross + 100 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$outOfSample]);
        self::assertStringNotContainsString('is not the effective price', $this->verify(['--orders' => 1_000_000])->getDisplay());

        $inSample = $this->text($connection->fetchOne('SELECT number FROM ordering_order WHERE (CAST(substr(number, 3) AS bigint) - 100001) % 10 = 0 ORDER BY number LIMIT 1 OFFSET 3'));
        $connection->executeStatement('UPDATE ordering_order_line SET unit_gross = unit_gross + 100 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$inSample]);

        self::assertStringContainsString('is not the effective price of its variant at the placement: '.$inSample, $this->verify(['--orders' => 1_000_000])->getDisplay());
    }

    public function testItListsACustomerOrderOfACustomerOutsideTheGeneratedAccounts(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE owner_type = 'customer' ORDER BY number LIMIT 1"));
        $this->connection()->executeStatement("UPDATE ordering_order SET customer_id = '6b4f0a52-4a3c-4d8e-9a7e-2f1f0c3e5d11' WHERE number = ?", [$number]);

        $this->assertViolation('An order of a customer is not of a generated account: '.$number);
    }

    public function testItListsAnOrderCountThatDiffersFromTheProfile(): void
    {
        $this->allSteps();
        $id = $this->connection()->fetchOne("SELECT id FROM ordering_order o WHERE status = 'delivered' AND discount_code IS NULL AND placed_at < now() - interval '200 days' AND NOT EXISTS (SELECT 1 FROM ordering_return_request r WHERE r.order_id = o.id) AND NOT EXISTS (SELECT 1 FROM ordering_order_return t WHERE t.order_id = o.id) ORDER BY number LIMIT 1");
        foreach (['ordering_order_line', 'ordering_order_delivery_vat', 'ordering_order_status_change', 'payment_payment'] as $table) {
            $this->connection()->executeStatement('DELETE FROM '.$table.' WHERE order_id = ?', [$id]);
        }
        $this->connection()->executeStatement('DELETE FROM ordering_order WHERE id = ?', [$id]);

        $this->assertViolation('has 5000 orders of the generator, 4999 of them exist');
    }

    public function testAnOrderPastTheRangeOfTheGeneratorIsNoViolationByItsOrigin(): void
    {
        $this->allSteps();
        $this->loadOrder(email: 'jan.kowalski@example.com');
        $this->loadOrder(owner: 'customer');

        $tester = $this->verify();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testAnOrderBelowTheFirstNumberIsNotAnOrderOfTheGeneratorEither(): void
    {
        $this->allSteps();
        // The number index (the number less the first number) is -5: below the range, so it is not counted among the 5000.
        $number = $this->loadOrder(index: -5);
        self::assertSame('R-'.(OrderNumber::FIRST - 5), $number);

        $tester = $this->verify();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testACustomerOrderPastTheRangeIsNotCheckedAgainstTheGeneratedAccounts(): void
    {
        $this->allSteps();
        $number = $this->loadOrder(owner: 'customer');
        $this->connection()->executeStatement("UPDATE ordering_order SET customer_id = '6b4f0a52-4a3c-4d8e-9a7e-2f1f0c3e5d11' WHERE number = ?", [$number]);

        $tester = $this->verify();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    public function testAnOrderPastTheRangeStillHasItsTotalsChecked(): void
    {
        $this->allSteps();
        $number = $this->loadOrder();
        $this->connection()->executeStatement('UPDATE ordering_order SET total_gross = total_gross + 1, total_net = total_net + 1 WHERE number = ?', [$number]);

        $this->assertViolation('The lines of an order less its discount and with its delivery are not its total: '.$number);
    }

    /**
     * More violations of one kind than the line shows: the line says how many there are in all, so one more violation
     * beyond the shown ones changes it (the comparison before and after a run of the load scenario, W13 of docs/features/performance-program/spec.md).
     */
    public function testALineOfMoreViolationsThanShownSaysHowManyThereAreInAll(): void
    {
        $this->allSteps();
        $break = fn (int $count) => $this->connection()->executeStatement(
            "UPDATE payment_payment SET amount = amount + 1 WHERE order_id IN (SELECT id FROM ordering_order WHERE status = 'delivered' ORDER BY number LIMIT ?)", [$count]);
        $break(11);

        $this->assertViolation('A paid order has no succeeded payment of its total: ');
        $this->assertViolation(' and more; 11 in all.');
        $before = $this->verify()->getDisplay();
        $break(12);

        $after = $this->verify()->getDisplay();
        self::assertStringContainsString('and more; 12 in all.', preg_replace('/\s+/', ' ', $after) ?? '');
        self::assertNotSame($before, $after);
    }

    public function testALineOfMoreLinePricesThanShownSaysHowManyThereAreInAll(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement('UPDATE ordering_order_line SET unit_gross = unit_gross + 1 WHERE order_id IN (SELECT id FROM ordering_order ORDER BY number LIMIT 12)');

        $this->assertViolation('The unit price of a line is not the effective price of its variant at the placement: ');
        $this->assertViolation(' and more; 12 in all.');
    }

    public function testALineOfOneViolationSaysSoToo(): void
    {
        $this->allSteps();
        $number = $this->text($this->connection()->fetchOne("SELECT number FROM ordering_order WHERE status = 'delivered' ORDER BY number LIMIT 1"));
        $this->connection()->executeStatement('UPDATE payment_payment SET amount = amount + 1 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);

        $this->assertViolation('A paid order has no succeeded payment of its total: '.$number.'; 1 in all.');
    }

    public function testEveryOrderPastTheRangeHasTheUnitPricesOfItsLinesChecked(): void
    {
        $this->allSteps();
        // --orders 1000000: one order in ten by its index is in the sample, and the range of the generator ends at the index 999999.
        $inRange = $this->loadOrder(remainder: 3);
        $pastRange = $this->loadOrder(index: 1_000_003);
        foreach ([$inRange, $pastRange] as $number) {
            $this->connection()->executeStatement('UPDATE ordering_order_line SET unit_gross = unit_gross + 100 WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?)', [$number]);
        }

        $display = preg_replace('/\s+/', ' ', $this->verify(['--orders' => 1_000_000])->getDisplay()) ?? '';

        self::assertStringContainsString('is not the effective price of its variant at the placement: '.$pastRange, $display);
        // The other checks (totals) name the changed order too: only the message of the line prices tells the two apart.
        $prices = substr($display, (int) strpos($display, 'is not the effective price'));
        self::assertStringNotContainsString($inRange, $prices);
    }

    public function testAnOrderOfTheLoadScenarioStillNewAfterTheWaitIsAViolation(): void
    {
        $this->allSteps();
        $number = $this->loadOrder();
        $this->connection()->executeStatement("UPDATE ordering_order SET status = 'new', cancelled_at = NULL, cancellation_reason = NULL WHERE number = ?", [$number]);
        $this->connection()->executeStatement('DELETE FROM ordering_order_status_change WHERE order_id = (SELECT id FROM ordering_order WHERE number = ?) AND position > 0', [$number]);

        $this->assertViolation('1 orders of the load scenario are still new after 0 s', ['--wait-load-orders' => 0]);
    }

    public function testWaitingForTheLoadScenarioEndsAtOnceWhenNoOrderOfItIsNew(): void
    {
        $this->allSteps();
        $this->loadOrder();

        $started = Monotonic::seconds();
        $tester = $this->verify(['--wait-load-orders' => 60]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('orders of the load scenario: 1 (cancelled 1)', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
        self::assertLessThan(30, Monotonic::seconds() - $started);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedWaits(): iterable
    {
        yield 'a negative time' => [['--wait-load-orders' => -1], '--wait-load-orders must be 0 or more seconds'];
        yield 'a negative search index sample' => [['--index-sample' => -1], '--index-sample must be 0 or more products'];
        yield 'a negative wait for the search index' => [['--index-wait' => -1], '--index-wait must be 0 or more seconds'];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('refusedWaits')]
    public function testAWaitThatCannotBeDoneIsRefused(array $input, string $error): void
    {
        $this->allSteps();

        $tester = $this->verify($input);

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString($error, preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
        self::assertStringNotContainsString('violation(s)', $tester->getDisplay());
    }

    public function testOnlyOrdersLeavesOutTheCatalogAndPriceChecks(): void
    {
        $this->allSteps();
        $this->connection()->executeStatement('DELETE FROM catalog_product WHERE id = (SELECT id FROM catalog_product ORDER BY id LIMIT 1)');
        self::assertSame(Command::FAILURE, $this->verify()->getStatusCode());

        $tester = $this->verify(['--only-orders' => true]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $this->connection()->executeStatement('UPDATE ordering_order SET total_gross = total_gross + 1, total_net = total_net + 1 WHERE number = (SELECT number FROM ordering_order ORDER BY number LIMIT 1 OFFSET 10)');
        $this->assertViolation('The lines of an order less its discount and with its delivery are not its total', ['--only-orders' => true]);
    }

    /**
     * A copy of an unpaid cancelled order of the generator of that owner (a guest or a customer) as an order of the load
     * scenario (or another one: the email), with its lines and history, under a new number after the last one; `remainder` picks the number by its index
     * modulo 10 (the sample of the line prices with --orders 1000000) or `index` picks it outright (its index from the first number). Returns the number.
     */
    private function loadOrder(string $email = 'load-1-1-1-1@example.com', string $owner = 'guest', ?int $remainder = null, ?int $index = null): string
    {
        $connection = $this->connection();
        $source = $this->text($connection->fetchOne("SELECT id FROM ordering_order WHERE paid_at IS NULL AND status = 'cancelled' AND discount_code IS NULL AND owner_type = ? ORDER BY number LIMIT 1", [$owner]));
        $last = $this->text($connection->fetchOne('SELECT number FROM ordering_order ORDER BY CAST(substr(number, 3) AS bigint) DESC LIMIT 1'));
        $index = null === $index ? (int) substr($last, 2) + 1 : OrderNumber::FIRST + $index;
        while (null !== $remainder && ($index - OrderNumber::FIRST) % 10 !== $remainder) {
            ++$index;
        }
        $number = substr($last, 0, 2).$index;
        $id = $this->text($connection->fetchOne('SELECT gen_random_uuid()'));
        foreach (['ordering_order' => 'id', 'ordering_order_line' => 'order_id', 'ordering_order_status_change' => 'order_id', 'ordering_order_delivery_vat' => 'order_id'] as $table => $key) {
            $connection->executeStatement(\sprintf('CREATE TEMP TABLE clone AS SELECT * FROM %s WHERE %s = ?', $table, $key), [$source]);
            $connection->executeStatement(\sprintf('UPDATE clone SET %s = ?', $key), [$id]);
            if ('ordering_order' === $table) {
                $connection->executeStatement('UPDATE clone SET number = ?, idempotency_key = ?, email = ?', [$number, $id, $email]);
            }
            if ('ordering_order_line' === $table) {
                $connection->executeStatement('UPDATE clone SET id = gen_random_uuid()');
            }
            $connection->executeStatement(\sprintf('INSERT INTO %s SELECT * FROM clone', $table));
            $connection->executeStatement('DROP TABLE clone');
        }

        return $number;
    }

    /**
     * An unpaid order of the generator without a code (no payment, invoice or usage has to follow it) given a cart discount
     * of 1 zł on its first line, as Pricing gives one (taken from the gross and net of the line and of the totals), with
     * the copy of the promotion of the given amount on the order (R14 of docs/features/discount-codes/spec.md): 100 is
     * the discount of the lines. Returns its number.
     */
    private function orderWithCartDiscount(int $promotionGross): string
    {
        $connection = $this->connection();
        $number = $this->text($connection->fetchOne('SELECT number FROM ordering_order WHERE paid_at IS NULL AND discount_code IS NULL ORDER BY number LIMIT 1'));
        self::assertSame(1, $connection->executeStatement('UPDATE ordering_order_line SET discount_gross = discount_gross + 100, line_gross = line_gross - 100, line_net = line_net - 100
            WHERE id = (SELECT l.id FROM ordering_order_line l JOIN ordering_order o ON o.id = l.order_id WHERE o.number = ? ORDER BY l.position LIMIT 1)', [$number]));
        $connection->executeStatement("UPDATE ordering_order SET total_gross = total_gross - 100, total_net = total_net - 100, cart_promotion_id = gen_random_uuid(),
            cart_promotion_name = 'Rabat 1 zł', cart_promotion_kind = 'amount', cart_promotion_value = 100, cart_promotion_gross = ? WHERE number = ?", [$promotionGross, $number]);

        return $number;
    }

    /**
     * A second succeeded payment of the order (a copy of the one that paid it), with the given mark for a refund or none.
     */
    private function secondPayment(string $number, ?string $refundReason = null): void
    {
        $connection = $this->connection();
        $connection->executeStatement('CREATE TEMP TABLE clone AS SELECT p.* FROM payment_payment p JOIN ordering_order o ON o.payment_id = p.id WHERE o.number = ?', [$number]);
        self::assertSame(1, $this->int($connection->fetchOne('SELECT count(*) FROM clone')));
        $connection->executeStatement("UPDATE clone SET id = gen_random_uuid(), idempotency_key = 'second-'||id::text, provider_payment_id = 'second-'||id::text, refund_required_reason = CAST(? AS varchar), refund_required_at = CASE WHEN ? THEN executed_at END", [$refundReason, null !== $refundReason], [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::BOOLEAN]);
        $connection->executeStatement('INSERT INTO payment_payment SELECT * FROM clone');
        $connection->executeStatement('DROP TABLE clone');
    }

    /**
     * @param array<string, mixed> $input
     */
    private function assertViolation(string $expected, array $input = []): void
    {
        $tester = $this->verify($input);

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString($expected, preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }
}
