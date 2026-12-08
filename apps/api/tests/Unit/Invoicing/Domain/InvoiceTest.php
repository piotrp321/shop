<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Domain;

use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\InvalidInvoice;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceIssued;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvoiceTest extends TestCase
{
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-00000000f001';
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';

    /**
     * @return iterable<string, array{InvoiceKind, string, string}>
     */
    public static function series(): iterable
    {
        yield 'an invoice in the month of Warsaw' => [InvoiceKind::Vat, '2026-11-30 22:59:59+00:00', 'FV/2026/11'];
        yield 'midnight in Warsaw is the next month' => [InvoiceKind::Vat, '2026-11-30 23:00:00+00:00', 'FV/2026/12'];
        yield 'a correction in summer time' => [InvoiceKind::Correction, '2026-07-31 22:30:00+00:00', 'KOR/2026/08'];
    }

    #[DataProvider('series')]
    public function testTheSeriesIsTheKindAndTheMonthOfTheIssueInWarsaw(InvoiceKind $kind, string $issuedAt, string $series): void
    {
        self::assertSame($series, InvoiceNumber::seriesOf($kind, new \DateTimeImmutable($issuedAt)));
    }

    public function testTheNumberIsThePrefixTheSequenceTheMonthAndTheYearWithoutLeadingZeros(): void
    {
        self::assertSame('FV/42/11/2026', InvoiceNumber::of('FV/2026/11', 42)->toString());
        self::assertSame('KOR/1/01/2026', InvoiceNumber::of('KOR/2026/01', 1)->toString());
        self::assertSame('FV/1000000/11/2026', InvoiceNumber::of('FV/2026/11', 1_000_000)->toString(), 'no limit of six digits');
        self::assertSame('FV/9223372036854775807/11/2026', InvoiceNumber::of('FV/2026/11', \PHP_INT_MAX)->toString());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function invalidNumbers(): iterable
    {
        yield 'sequence 0' => ['FV/2026/11', 0];
        yield 'unknown series' => ['XX/2026/11', 1];
    }

    #[DataProvider('invalidNumbers')]
    public function testANumberOutOfItsRuleIsRefused(string $series, int $sequence): void
    {
        $this->expectException(\InvalidArgumentException::class);

        InvoiceNumber::of($series, $sequence);
    }

    public function testAnIssuedInvoiceCopiesItsPartiesLinesAndSumsAndRecordsTheEvent(): void
    {
        $invoice = self::issue([
            InvoiceLine::of('Buty Asfalt, 42', 2, 12_300, 2_300, 1_000, 23_600),
            InvoiceLine::of('Książka', 1, 4_200, 500, 0, 4_200),
            InvoiceLine::delivery('Kurier', 2_300, 1_500),
            InvoiceLine::delivery('Kurier', 500, 499),
        ], [new RateSummary(2_300, 25_100, 20_407, 4_693), new RateSummary(500, 4_699, 4_475, 224)]);

        self::assertSame(InvoiceKind::Vat, $invoice->kind());
        self::assertSame('FV/7/11/2026', $invoice->number()->toString());
        self::assertSame(self::ORDER, $invoice->order()->orderId);
        self::assertSame(29_799, $invoice->totalGross());
        self::assertSame(20_407 + 4_475, $invoice->totalNet());
        self::assertSame(4_693 + 224, $invoice->totalVat());
        self::assertSame('2026-11-06', $invoice->saleDate()->format('Y-m-d'), 'the day of the shipment in Warsaw');
        self::assertSame('Dostawa: Kurier', $invoice->lines()[2]->name);
        self::assertSame(KsefStatus::Queued, $invoice->ksefStatus());
        self::assertSame('jan@example.com', $invoice->buyerEmail());
        self::assertFalse($invoice->personalDataRemoved());
        self::assertEquals([new InvoiceIssued(self::ID, self::ORDER, new \DateTimeImmutable('2026-11-06 10:00:00+00:00'))], $invoice->releaseEvents());
        self::assertSame([], $invoice->releaseEvents());
    }

    public function testAnInvoiceWithoutKsefIsOff(): void
    {
        self::assertSame(KsefStatus::Off, self::issue(ksef: false)->ksefStatus());
    }

    public function testABuyerWithoutPersonalDataHasNoEmail(): void
    {
        $invoice = self::issue(buyer: Buyer::removed(), email: 'jan@example.com');

        self::assertTrue($invoice->personalDataRemoved());
        self::assertNull($invoice->buyerEmail());
        self::assertTrue($invoice->buyer()->isRemoved());
    }

    /**
     * @return iterable<string, array{list<RateSummary>}>
     */
    public static function inconsistentSummaries(): iterable
    {
        yield 'a rate without its summary' => [[]];
        yield 'a summary of another gross' => [[new RateSummary(2_300, 1_231, 1_001, 230)]];
        yield 'a summary of a rate without lines' => [[new RateSummary(2_300, 1_230, 1_000, 230), new RateSummary(800, 0, 0, 0)]];
    }

    /**
     * @param list<RateSummary> $summaries
     */
    #[DataProvider('inconsistentSummaries')]
    public function testSummariesThatDoNotSumUpTheLinesAreRefused(array $summaries): void
    {
        $this->expectException(InvalidInvoice::class);

        self::issue([InvoiceLine::of('Kubek', 1, 1_230, 2_300, 0, 1_230)], $summaries);
    }

    public function testAnInvoiceWithoutLinesIsRefused(): void
    {
        $this->expectException(InvalidInvoice::class);

        self::issue([], []);
    }

    public function testAnInvoiceOfAnotherTotalThanTheOrderIsRefused(): void
    {
        $this->expectException(InvalidInvoice::class);

        self::issue(orderTotal: 1_231);
    }

    public function testALineWhoseGrossIsNotItsUnitsLessTheDiscountIsRefused(): void
    {
        $this->expectException(InvalidInvoice::class);

        InvoiceLine::of('Kubek', 2, 1_230, 2_300, 100, 2_400);
    }

    public function testASummaryWhoseNetAndVatDoNotAddUpIsRefused(): void
    {
        $this->expectException(InvalidInvoice::class);

        new RateSummary(2_300, 1_230, 1_000, 231);
    }

    public function testTheLinesAreSummedUpByRate(): void
    {
        self::assertSame([2_300 => 2_730, 500 => 4_200], InvoiceLine::grossByRate([
            InvoiceLine::of('Kubek', 1, 1_230, 2_300, 0, 1_230),
            InvoiceLine::of('Książka', 1, 4_200, 500, 0, 4_200),
            InvoiceLine::delivery('Kurier', 2_300, 1_500),
        ]));
    }

    /**
     * @param list<InvoiceLine>|null $lines
     * @param list<RateSummary>|null $summaries
     */
    private static function issue(?array $lines = null, ?array $summaries = null, ?Buyer $buyer = null, ?string $email = 'jan@example.com', bool $ksef = true, ?int $orderTotal = null): Invoice
    {
        $lines ??= [InvoiceLine::of('Kubek', 1, 1_230, 2_300, 0, 1_230)];
        $summaries ??= [new RateSummary(2_300, 1_230, 1_000, 230)];

        return Invoice::issue(
            InvoiceId::fromString(self::ID),
            InvoiceNumber::of('FV/2026/11', 7),
            new OrderReference(self::ORDER, 'R-100001', new \DateTimeImmutable('2026-11-05 12:00:00+00:00'), 'kc-1', false, $orderTotal ?? array_sum(array_map(static fn (InvoiceLine $line): int => $line->gross, $lines))),
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            $buyer ?? Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'),
            $email,
            $lines,
            $summaries,
            new \DateTimeImmutable('2026-11-05 23:30:00+00:00'),
            new \DateTimeImmutable('2026-11-05 12:10:00+00:00'),
            $ksef,
            new \DateTimeImmutable('2026-11-06 10:00:00+00:00'),
        );
    }
}
