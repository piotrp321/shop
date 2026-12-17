<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Domain;

use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\BuyerNotCorrectable;
use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceIssued;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceModifiedConcurrently;
use App\Invoicing\Domain\InvoiceNotCurrent;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\OrderDocuments;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use PHPUnit\Framework\TestCase;

/**
 * The correction of the buyer (docs/features/invoicing/spec.md, D7 and "Reguły dokumentów zamówienia"): the same NIP
 * gives a correction of the data with no amounts, another NIP a correction to zero and a new invoice; only the current
 * invoice, at the version seen, with its data present, and another NIP only before a return.
 */
final class InvoiceBuyerCorrectionTest extends TestCase
{
    private const string INVOICE = '0192f0c4-7c1a-7c4e-9a6e-00000000f001';
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';
    private const string AT = '2026-12-02 09:00:00+00:00';

    public function testTheSameNipGivesACorrectionOfTheDataWithoutAmounts(): void
    {
        $invoice = self::invoice(Buyer::company('Firma', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL'));
        $corrected = Buyer::company('Firma Żółw sp. z o.o.', '5260250274', 'Krótka 3', '00-952', 'Kraków', 'PL');

        $correction = $invoice->correctBuyer(InvoiceId::fromString(self::id(2)), InvoiceNumber::of('KOR/2026/12', 1), $corrected, new \DateTimeImmutable(self::AT), true);

        self::assertSame(InvoiceKind::Correction, $correction->kind());
        self::assertSame(CorrectionKind::Buyer, $correction->correctionKind());
        self::assertSame(self::INVOICE, $correction->correctedInvoiceId()?->toString());
        self::assertSame('Korekta danych nabywcy', $correction->correctionReason());
        self::assertSame($corrected, $correction->buyer());
        self::assertSame('jan@example.com', $correction->buyerEmail());
        self::assertSame([], $correction->lines());
        self::assertSame([0, 0, 0], [$correction->totalGross(), $correction->totalNet(), $correction->totalVat()]);
        self::assertEquals($invoice->saleDate(), $correction->saleDate());
        self::assertSame(KsefStatus::Waiting, $correction->ksefStatus(), 'it waits for the KSeF number of the invoice');
        self::assertEquals([new InvoiceIssued(self::id(2), self::ORDER, new \DateTimeImmutable(self::AT))], $correction->releaseEvents());
        self::assertSame(2, $invoice->version(), 'the corrected invoice changed');
    }

    public function testAnotherNipGivesACorrectionToZeroAndANewInvoice(): void
    {
        $invoice = self::invoice(Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'), ksef: false);
        $company = Buyer::company('Firma', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL');

        $zero = $invoice->correctToZero(InvoiceId::fromString(self::id(2)), InvoiceNumber::of('KOR/2026/12', 1), $invoice->buyer(), new \DateTimeImmutable(self::AT), false);
        $new = $invoice->reissue(InvoiceId::fromString(self::id(3)), InvoiceNumber::of('FV/2026/12', 4), $company, new \DateTimeImmutable(self::AT), false);

        self::assertSame(CorrectionKind::Zero, $zero->correctionKind());
        self::assertSame('Zmiana NIP nabywcy', $zero->correctionReason());
        self::assertSame($invoice->buyer(), $zero->buyer());
        self::assertEquals([InvoiceLine::stored('Kubek', -2, 1_230, 2_300, -100, -2_360)], $zero->lines());
        self::assertEquals([new RateSummary(2_300, -2_360, -1_919, -441)], $zero->rates());
        self::assertSame(KsefStatus::Off, $zero->ksefStatus());

        self::assertSame(InvoiceKind::Vat, $new->kind());
        self::assertNull($new->correctedInvoiceId());
        self::assertSame($company, $new->buyer());
        self::assertSame('5260250274', $new->buyer()->nip);
        self::assertEquals($invoice->lines(), $new->lines());
        self::assertEquals($invoice->rates(), $new->rates());
        self::assertEquals($invoice->saleDate(), $new->saleDate());
        self::assertEquals($invoice->paidAt(), $new->paidAt());
        self::assertSame('jan@example.com', $new->buyerEmail());
        self::assertSame(2, $invoice->version());
    }

    public function testAnAcceptedInvoiceQueuesItsCorrectionForKsef(): void
    {
        $invoice = self::invoice(Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'), ksefStatus: KsefStatus::Accepted);

        $correction = $invoice->correctBuyer(InvoiceId::fromString(self::id(2)), InvoiceNumber::of('KOR/2026/12', 1), Buyer::person('Jan Nowak', 'Długa 1', '00-950', 'Warszawa', 'PL'), new \DateTimeImmutable(self::AT), true);

        self::assertSame(KsefStatus::Queued, $correction->ksefStatus());
    }

    public function testTheCurrentInvoiceAtTheVersionSeenIsCorrected(): void
    {
        $invoice = self::invoice(Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'));

        self::assertSame($invoice, (new OrderDocuments([$invoice]))->forBuyerCorrection(InvoiceId::fromString(self::INVOICE), 1, Buyer::person('Jan Nowak', 'Długa 1', '00-950', 'Warszawa', 'PL'), false));
    }

    public function testAnotherVersionThanTheStoredOneIsAConflict(): void
    {
        $this->expectException(InvoiceModifiedConcurrently::class);

        (new OrderDocuments([self::invoice(Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'))]))
            ->forBuyerCorrection(InvoiceId::fromString(self::INVOICE), 2, Buyer::person('Jan Nowak', 'Długa 1', '00-950', 'Warszawa', 'PL'), false);
    }

    public function testAZeroedInvoiceOrACorrectionIsNotCurrent(): void
    {
        $invoice = self::invoice(Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'));
        $company = Buyer::company('Firma', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL');
        $zero = $invoice->correctToZero(InvoiceId::fromString(self::id(2)), InvoiceNumber::of('KOR/2026/12', 1), $invoice->buyer(), new \DateTimeImmutable(self::AT), true);
        $new = $invoice->reissue(InvoiceId::fromString(self::id(3)), InvoiceNumber::of('FV/2026/12', 4), $company, new \DateTimeImmutable(self::AT), true);
        $documents = new OrderDocuments([$invoice, $zero, $new]);

        self::assertSame($new, $documents->current());
        foreach ([$invoice, $zero] as $document) {
            try {
                $documents->forBuyerCorrection($document->id(), $document->version(), $company, false);
                self::fail('Only the current invoice is corrected.');
            } catch (InvoiceNotCurrent) {
            }
        }
        self::assertSame($new, $documents->forBuyerCorrection($new->id(), 1, Buyer::company('Firma 2', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL'), false));
    }

    public function testTheCurrentBuyerUnchangedIsRefused(): void
    {
        $original = Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL');
        $invoice = self::invoice($original);
        $corrected = Buyer::person('Jan Nowak', 'Długa 1', '00-950', 'Warszawa', 'PL');

        try {
            (new OrderDocuments([$invoice]))->forBuyerCorrection($invoice->id(), 1, Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'), false);
            self::fail('The buyer of the invoice unchanged is no correction.');
        } catch (BuyerNotCorrectable $refused) {
            self::assertEquals(BuyerNotCorrectable::unchanged(), $refused);
        }

        $correction = $invoice->correctBuyer(InvoiceId::fromString(self::id(2)), InvoiceNumber::of('KOR/2026/12', 1), $corrected, new \DateTimeImmutable(self::AT), true);
        $documents = new OrderDocuments([$invoice, $correction]);
        self::assertSame($invoice, $documents->forBuyerCorrection($invoice->id(), 2, $original, false), 'the data before the last correction are a change');
        $this->expectExceptionObject(BuyerNotCorrectable::unchanged());
        $documents->forBuyerCorrection($invoice->id(), 2, $corrected, false);
    }

    public function testRemovedDataAreNotCorrected(): void
    {
        $this->expectExceptionObject(BuyerNotCorrectable::personalDataRemoved());

        (new OrderDocuments([self::invoice(Buyer::removed())]))
            ->forBuyerCorrection(InvoiceId::fromString(self::INVOICE), 1, Buyer::person('Jan Nowak', 'Długa 1', '00-950', 'Warszawa', 'PL'), false);
    }

    public function testAnotherNipAfterAReturnIsRefusedButTheSameNipIsCorrected(): void
    {
        $invoice = self::invoice(Buyer::company('Firma', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL'));
        $documents = new OrderDocuments([$invoice]);

        self::assertSame($invoice, $documents->forBuyerCorrection($invoice->id(), 1, Buyer::company('Firma 2', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL'), true));
        $this->expectExceptionObject(BuyerNotCorrectable::nipAfterReturn());
        $documents->forBuyerCorrection($invoice->id(), 1, Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'), true);
    }

    public function testTheSameTaxpayerIsTheSameNipOrTwoPersons(): void
    {
        $person = self::invoice(Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'));
        $company = self::invoice(Buyer::company('Firma', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL'));

        self::assertTrue($person->isTaxpayer(Buyer::person('Anna Nowak', 'Krótka 1', '00-950', 'Warszawa', 'PL')));
        self::assertFalse($person->isTaxpayer(Buyer::company('Firma', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL')));
        self::assertTrue($company->isTaxpayer(Buyer::company('Inna nazwa', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL')));
        self::assertFalse($company->isTaxpayer(Buyer::company('Firma', '1234563218', 'Długa 2', '00-951', 'Kraków', 'PL')));
    }

    private static function id(int $n): string
    {
        return \sprintf('0192f0c4-7c1a-7c4e-9a6e-00000000f%03d', $n);
    }

    private static function invoice(Buyer $buyer, bool $ksef = true, ?KsefStatus $ksefStatus = null): Invoice
    {
        $invoice = Invoice::issue(
            InvoiceId::fromString(self::INVOICE),
            InvoiceNumber::of('FV/2026/11', 7),
            new OrderReference(self::ORDER, 'R-100001', new \DateTimeImmutable('2026-11-05 12:00:00+00:00'), 'kc-1', false, 2_360),
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            $buyer,
            'jan@example.com',
            [InvoiceLine::of('Kubek', 2, 1_230, 2_300, 100, 2_360)],
            [new RateSummary(2_300, 2_360, 1_919, 441)],
            new \DateTimeImmutable('2026-11-05 23:30:00+00:00'),
            new \DateTimeImmutable('2026-11-05 12:10:00+00:00'),
            $ksef,
            new \DateTimeImmutable('2026-11-06 10:00:00+00:00'),
        );
        $invoice->releaseEvents();
        if (null === $ksefStatus) {
            return $invoice;
        }

        return Invoice::reconstitute($invoice->id(), $invoice->kind(), $invoice->number(), $invoice->order(), $invoice->seller(), $invoice->buyer(), $invoice->buyerEmail(), $invoice->lines(), $invoice->rates(), $invoice->issuedAt(), $invoice->saleDate(), $invoice->paidAt(), null, null, null, $ksefStatus, 1);
    }
}
