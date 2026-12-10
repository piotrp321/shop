<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Domain;

use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\InvalidInvoice;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceIssued;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\OrderDocuments;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use PHPUnit\Framework\TestCase;

/**
 * The correction of a return (D7, F9): the returned lines with the opposite sign, the sum minus the refund of Ordering
 * and the VAT of each rate as the difference of one computation from the gross after and before the return.
 */
final class InvoiceReturnCorrectionTest extends TestCase
{
    private const string INVOICE = '0192f0c4-7c1a-7c4e-9a6e-00000000f001';
    private const string CORRECTION = '0192f0c4-7c1a-7c4e-9a6e-00000000f002';
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';

    public function testAPartialReturnCorrectsTheReturnedPiecesAndTheVatOfTheirRate(): void
    {
        $invoice = self::invoice();
        // One of two discounted pieces at 23 % (2 × 12 300 − 500 = 24 100; 24 100 / 2 = 12 050) and no delivery.
        $returned = [InvoiceLine::of('Buty, 42', 1, 12_300, 2_300, 250, 12_050)];

        self::assertSame([2_300 => 14_100], $invoice->grossAfterReturn($returned));
        $correction = $invoice->correctReturn(
            InvoiceId::fromString(self::CORRECTION),
            InvoiceNumber::of('KOR/2026/11', 3),
            $invoice->buyer(),
            [],
            $returned,
            [new RateSummary(2_300, 14_100, 11_463, 2_637)],
            12_050,
            new \DateTimeImmutable('2026-11-20 08:00:00+00:00'),
            true,
        );

        self::assertSame(InvoiceKind::Correction, $correction->kind());
        self::assertSame(CorrectionKind::Return, $correction->correctionKind());
        self::assertSame('Zwrot towaru', $correction->correctionReason());
        self::assertTrue($invoice->id()->equals($correction->correctedInvoiceId() ?? throw new \LogicException()));
        self::assertSame('KOR/3/11/2026', $correction->number()->toString());
        self::assertEquals([InvoiceLine::stored('Buty, 42', -1, 12_300, 2_300, -250, -12_050)], $correction->lines());
        // Before: 26 150 at 23 % (VAT 4 890). After: 14 100 (VAT 2 637). The difference: −2 253.
        self::assertEquals([new RateSummary(2_300, -12_050, -9_797, -2_253)], $correction->rates());
        self::assertSame(-12_050, $correction->totalGross());
        self::assertSame($invoice->saleDate(), $correction->saleDate());
        self::assertSame('jan@example.com', $correction->buyerEmail());
        self::assertSame(2, $invoice->version(), 'the corrected invoice changes its version');
        $events = $correction->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(InvoiceIssued::class, $events[0]);
        self::assertSame(self::CORRECTION, $events[0]->invoiceId);
    }

    public function testASecondReturnIsComputedFromTheGrossThatStaysAfterTheFirst(): void
    {
        $invoice = self::invoice();
        $pair = [InvoiceLine::of('Buty, 42', 1, 12_300, 2_300, 250, 12_050)];
        $first = $invoice->correctReturn(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $invoice->buyer(), [], $pair, [new RateSummary(2_300, 14_100, 11_463, 2_637)], 12_050, new \DateTimeImmutable('2026-11-20 08:00:00+00:00'), true);

        // 14 100 stay at 23 % (a pair and the delivery); the other pair leaves 2 050 (VAT 383).
        self::assertSame([2_300 => 2_050], $invoice->grossAfterReturn($pair, [$first]));
        $second = $invoice->correctReturn(InvoiceId::fromString('0192f0c4-7c1a-7c4e-9a6e-00000000f003'), InvoiceNumber::of('KOR/2026/11', 2), $invoice->buyer(), [$first], $pair, [new RateSummary(2_300, 2_050, 1_667, 383)], 12_050, new \DateTimeImmutable('2026-11-21 08:00:00+00:00'), true);

        self::assertEquals([new RateSummary(2_300, -12_050, -9_796, -2_254)], $second->rates());
        self::assertSame(-12_050, $second->totalGross());
        // Together the invoice and both corrections are one computation from the gross that stays.
        self::assertSame(383 + 100, $invoice->totalVat() + $first->totalVat() + $second->totalVat());
    }

    public function testAnEarlierCorrectionThatIsNotOfAReturnOfTheInvoiceIsRefused(): void
    {
        $invoice = self::invoice();
        $buyerCorrection = $invoice->correctBuyer(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), Buyer::person('Jan Nowak', 'Krótka 3', '00-950', 'Warszawa', 'PL'), new \DateTimeImmutable(), true);

        $this->expectException(InvalidInvoice::class);
        $invoice->grossAfterReturn([InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100)], [$buyerCorrection]);
    }

    public function testAReturnOfMoreThanStaysAfterAnEarlierReturnIsRefused(): void
    {
        $invoice = self::invoice();
        $first = $invoice->correctReturn(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $invoice->buyer(), [], [InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100)], [new RateSummary(500, 0, 0, 0)], 2_100, new \DateTimeImmutable(), true);

        $this->expectException(InvalidInvoice::class);
        $invoice->grossAfterReturn([InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100)], [$first]);
    }

    public function testAFullReturnBringsEveryRateToZero(): void
    {
        $invoice = self::invoice();
        $returned = [
            InvoiceLine::of('Buty, 42', 2, 12_300, 2_300, 500, 24_100),
            InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100),
            InvoiceLine::delivery('Kurier', 2_300, 2_050),
        ];

        self::assertSame([2_300 => 0, 500 => 0], $invoice->grossAfterReturn($returned));
        $correction = $invoice->correctReturn(
            InvoiceId::fromString(self::CORRECTION),
            InvoiceNumber::of('KOR/2026/11', 1),
            $invoice->buyer(),
            [],
            $returned,
            [new RateSummary(2_300, 0, 0, 0), new RateSummary(500, 0, 0, 0)],
            28_250,
            new \DateTimeImmutable('2026-11-20 08:00:00+00:00'),
            false,
        );

        self::assertEquals([new RateSummary(2_300, -26_150, -21_260, -4_890), new RateSummary(500, -2_100, -2_000, -100)], $correction->rates());
        self::assertSame(-$invoice->totalGross(), $correction->totalGross());
        self::assertSame(-$invoice->totalVat(), $correction->totalVat());
        self::assertSame(KsefStatus::Off, $correction->ksefStatus());
    }

    public function testACorrectionWhoseSumIsNotMinusTheRefundIsRefused(): void
    {
        $invoice = self::invoice();

        $this->expectException(InvalidInvoice::class);
        $invoice->correctReturn(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $invoice->buyer(), [], [InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100)], [new RateSummary(500, 0, 0, 0)], 2_101, new \DateTimeImmutable(), true);
    }

    public function testAReturnOfARateOrMoreThanTheInvoiceHasIsRefused(): void
    {
        $invoice = self::invoice();

        try {
            $invoice->grossAfterReturn([InvoiceLine::of('Inna', 1, 100, 800, 0, 100)]);
            self::fail('a rate the invoice does not have');
        } catch (InvalidInvoice) {
        }
        $this->expectException(InvalidInvoice::class);
        $invoice->grossAfterReturn([InvoiceLine::of('Książka', 2, 2_100, 500, 0, 4_200)]);
    }

    public function testSumsAfterTheReturnThatDoNotMatchTheReturnedLinesAreRefused(): void
    {
        $invoice = self::invoice();

        $this->expectException(InvalidInvoice::class);
        $invoice->correctReturn(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $invoice->buyer(), [], [InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100)], [new RateSummary(500, 1, 1, 0)], 2_100, new \DateTimeImmutable(), true);
    }

    public function testNothingReturnedIsRefusedAndACorrectionIsNumberedInItsSeries(): void
    {
        $invoice = self::invoice();

        try {
            $invoice->correctReturn(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $invoice->buyer(), [], [], [], 0, new \DateTimeImmutable(), true);
            self::fail('nothing returned');
        } catch (InvalidInvoice) {
        }
        $this->expectException(InvalidInvoice::class);
        $invoice->correctReturn(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('FV/2026/11', 1), $invoice->buyer(), [], [InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100)], [new RateSummary(500, 0, 0, 0)], 2_100, new \DateTimeImmutable(), true);
    }

    public function testAnInvoiceWithRemovedDataIsCorrectedToARemovedBuyer(): void
    {
        $invoice = self::invoice(Buyer::removed(), null);

        $correction = $invoice->correctReturn(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $invoice->buyer(), [], [InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100)], [new RateSummary(500, 0, 0, 0)], 2_100, new \DateTimeImmutable(), true);

        self::assertTrue($correction->personalDataRemoved());
        self::assertNull($correction->buyerEmail());
    }

    public function testTheBuyerOfTheCurrentInvoiceIsTheOneOfItsLastCorrectionOfTheData(): void
    {
        $invoice = self::invoice();
        $documents = new OrderDocuments([$invoice]);
        self::assertSame($invoice->buyer(), $documents->currentBuyer());

        $corrected = Buyer::person('Jan Nowak', 'Krótka 3', '00-950', 'Warszawa', 'PL');
        $buyerCorrection = $invoice->correctBuyer(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $corrected, new \DateTimeImmutable(), true);

        self::assertSame($corrected, (new OrderDocuments([$invoice, $buyerCorrection]))->currentBuyer());
        self::assertNull((new OrderDocuments([]))->currentBuyer());
    }

    private static function invoice(?Buyer $buyer = null, ?string $email = 'jan@example.com'): Invoice
    {
        $invoice = Invoice::issue(
            InvoiceId::fromString(self::INVOICE),
            InvoiceNumber::of('FV/2026/11', 7),
            new OrderReference(self::ORDER, 'R-100001', new \DateTimeImmutable('2026-11-05 12:00:00+00:00'), 'kc-1', false, 28_250),
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            $buyer ?? Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'),
            $email,
            [
                InvoiceLine::of('Buty, 42', 2, 12_300, 2_300, 500, 24_100),
                InvoiceLine::of('Książka', 1, 2_100, 500, 0, 2_100),
                InvoiceLine::delivery('Kurier', 2_300, 2_050),
            ],
            [new RateSummary(2_300, 26_150, 21_260, 4_890), new RateSummary(500, 2_100, 2_000, 100)],
            new \DateTimeImmutable('2026-11-05 23:30:00+00:00'),
            new \DateTimeImmutable('2026-11-05 12:10:00+00:00'),
            true,
            new \DateTimeImmutable('2026-11-06 10:00:00+00:00'),
        );
        $invoice->releaseEvents();

        return $invoice;
    }
}
