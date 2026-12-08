<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\Command\CorrectInvoiceForReturn;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The sums of an invoice (F6, D6): the gross equals the order's to the grosz for any rates, discounts and delivery, and
 * net and VAT are computed once per rate from its gross by Pricing (half up), never summed from the lines. The
 * correction of a return (F9, D7) is minus the refund to the grosz, and its VAT of each rate is the difference of that
 * one computation after and before the return, so the invoice and the correction together are the computation of the
 * gross that stays.
 */
final class InvoiceAmountsTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{list<array{quantity: int, unitGross: int, rateBp: int, discount?: int}>, list<array{rateBp: int, gross: int}>, array<int, array{int, int, int}>}>
     */
    public static function orders(): iterable
    {
        yield 'one grosz' => [[['quantity' => 1, 'unitGross' => 1, 'rateBp' => 2_300]], [], [2_300 => [1, 1, 0]]];
        yield 'a line discounted to zero' => [
            [['quantity' => 1, 'unitGross' => 1_000, 'rateBp' => 2_300, 'discount' => 1_000], ['quantity' => 1, 'unitGross' => 500, 'rateBp' => 800]],
            [],
            [2_300 => [0, 0, 0], 800 => [500, 463, 37]],
        ];
        yield 'the grosz remainder of a rate, not of its lines' => [
            [['quantity' => 1, 'unitGross' => 1, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 1, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 1, 'rateBp' => 2_300]],
            [],
            [2_300 => [3, 2, 1]],
        ];
        yield 'two rates with the delivery split between them' => [
            [['quantity' => 2, 'unitGross' => 999, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 1_999, 'rateBp' => 500]],
            [['rateBp' => 2_300, 'gross' => 1_001], ['rateBp' => 500, 'gross' => 999]],
            [2_300 => [2_999, 2_438, 561], 500 => [2_998, 2_855, 143]],
        ];
        yield 'a zero rate' => [[['quantity' => 1, 'unitGross' => 1_000, 'rateBp' => 0]], [], [0 => [1_000, 1_000, 0]]];
        yield 'promotions and a code on several units' => [
            [['quantity' => 3, 'unitGross' => 3_333, 'rateBp' => 2_300, 'discount' => 1], ['quantity' => 7, 'unitGross' => 101, 'rateBp' => 800, 'discount' => 6]],
            [['rateBp' => 2_300, 'gross' => 1_499]],
            [2_300 => [11_497, 9_347, 2_150], 800 => [701, 649, 52]],
        ];
    }

    /**
     * @param list<array{quantity: int, unitGross: int, rateBp: int, discount?: int}> $lines
     * @param list<array{rateBp: int, gross: int}>                                    $delivery
     * @param array<int, array{int, int, int}>                                        $expected gross, net and VAT by rate
     */
    #[DataProvider('orders')]
    public function testTheInvoiceEqualsTheOrderAndSplitsEachRateOnce(array $lines, array $delivery, array $expected): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection, $lines, $delivery);

        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new IssueInvoiceForOrder($orderId));

        $invoice = InvoicingFixture::invoices($connection, $orderId)[0];
        /** @var list<array{rateBp: int, gross: int, net: int, vat: int}> $stored */
        $stored = $invoice['rates'];
        $rates = [];
        foreach ($stored as $rate) {
            $rates[$rate['rateBp']] = [$rate['gross'], $rate['net'], $rate['vat']];
        }
        ksort($rates);
        ksort($expected);
        self::assertSame($expected, $rates);
        self::assertSame(OrderingFixture::count($connection, 'SELECT total_gross FROM ordering_order WHERE id = ?', [$orderId]), $invoice['total_gross']);
        self::assertIsInt($invoice['total_net']);
        self::assertIsInt($invoice['total_vat']);
        self::assertSame($invoice['total_gross'], $invoice['total_net'] + $invoice['total_vat']);
    }

    /**
     * @return iterable<string, array{list<array{quantity: int, unitGross: int, rateBp: int, discount?: int}>, list<array{rateBp: int, gross: int}>, array<int, int>|null, array<int, array{int, int, int}>}>
     */
    public static function returns(): iterable
    {
        // Line by line the returned grosz would be all net; from the gross that stays (2 → net 2, VAT 0) it is VAT.
        yield 'the grosz remainder of a rate' => [
            [['quantity' => 1, 'unitGross' => 1, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 1, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 1, 'rateBp' => 2_300]],
            [],
            [0 => 1],
            [2_300 => [-1, 0, -1]],
        ];
        yield 'one piece of a rate shared with the delivery that stays' => [
            [['quantity' => 2, 'unitGross' => 999, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 1_999, 'rateBp' => 500]],
            [['rateBp' => 2_300, 'gross' => 1_001], ['rateBp' => 500, 'gross' => 999]],
            [0 => 1],
            [2_300 => [-999, -812, -187]],
        ];
        // 9 998 / 3 = 3 332.67 → 3 333; 707 − 6 = 701, 701 × 2 / 7 = 200.29 → 200.
        yield 'pieces of discounted lines, half up' => [
            [['quantity' => 3, 'unitGross' => 3_333, 'rateBp' => 2_300, 'discount' => 1], ['quantity' => 7, 'unitGross' => 101, 'rateBp' => 800, 'discount' => 6]],
            [['rateBp' => 2_300, 'gross' => 1_499]],
            [0 => 1, 1 => 2],
            [2_300 => [-3_333, -2_710, -623], 800 => [-200, -185, -15]],
        ];
        yield 'everything with the delivery' => [
            [['quantity' => 2, 'unitGross' => 999, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 1_999, 'rateBp' => 500]],
            [['rateBp' => 2_300, 'gross' => 1_001], ['rateBp' => 500, 'gross' => 999]],
            null,
            [2_300 => [-2_999, -2_438, -561], 500 => [-2_998, -2_855, -143]],
        ];
    }

    /**
     * @param list<array{quantity: int, unitGross: int, rateBp: int, discount?: int}> $lines
     * @param list<array{rateBp: int, gross: int}>                                    $delivery
     * @param array<int, int>|null                                                    $pieces   returned pieces by position, null for everything
     * @param array<int, array{int, int, int}>                                        $expected gross, net and VAT of the correction by rate
     */
    #[DataProvider('returns')]
    public function testTheCorrectionIsMinusTheRefundAndTheVatDifferenceOfEachRate(array $lines, array $delivery, ?array $pieces, array $expected): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection, $lines, $delivery);
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new IssueInvoiceForOrder($orderId));
        $bus->dispatch(InvoicingFixture::returnOf($connection, $orderId, $pieces));

        $bus->dispatch(new CorrectInvoiceForReturn($orderId));

        $correction = InvoicingFixture::invoices($connection, $orderId)[1];
        /** @var list<array{rateBp: int, gross: int, net: int, vat: int}> $stored */
        $stored = $correction['rates'];
        $rates = [];
        foreach ($stored as $rate) {
            $rates[$rate['rateBp']] = [$rate['gross'], $rate['net'], $rate['vat']];
        }
        ksort($rates);
        ksort($expected);
        self::assertSame($expected, $rates);
        self::assertSame(-OrderingFixture::count($connection, 'SELECT refund_amount FROM ordering_order WHERE id = ?', [$orderId]), $correction['total_gross']);
        self::assertIsInt($correction['total_net']);
        self::assertIsInt($correction['total_vat']);
        self::assertSame($correction['total_gross'], $correction['total_net'] + $correction['total_vat']);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
