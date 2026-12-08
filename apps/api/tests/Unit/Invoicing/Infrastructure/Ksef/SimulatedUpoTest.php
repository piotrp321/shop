<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Infrastructure\Ksef;

use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\KsefSubmission;
use App\Invoicing\Domain\KsefTransitionNotAllowed;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use App\Invoicing\Infrastructure\Ksef\Fa3Xml;
use App\Invoicing\Infrastructure\Ksef\SimulatedUpo;
use PHPUnit\Framework\TestCase;

final class SimulatedUpoTest extends TestCase
{
    public function testTheUpoOfAnAcceptedDocumentCarriesItsKsefDataAndTheHashOfItsXml(): void
    {
        $number = KsefNumber::of('1234563218', new \DateTimeImmutable('2026-11-06 10:00:02+00:00'), '0100001AF629');
        $invoice = self::invoice(KsefStatus::Accepted, KsefSubmission::sent('20261106100000-1234563218-0100001AF629')->accepted($number, new \DateTimeImmutable('2026-11-06 10:00:02+00:00')));

        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML((new SimulatedUpo(new Fa3Xml()))->of($invoice, null)));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('u', SimulatedUpo::NAMESPACE);

        self::assertSame($number->toString(), $xpath->evaluate('string(/u:Potwierdzenie/u:Dokument/u:NumerKSeFDokumentu)'));
        self::assertSame('20261106100000-1234563218-0100001AF629', $xpath->evaluate('string(/u:Potwierdzenie/u:NumerReferencyjny)'));
        self::assertSame('2026-11-06T10:00:02Z', $xpath->evaluate('string(/u:Potwierdzenie/u:Dokument/u:DataNadaniaNumeruKSeF)'));
        self::assertSame(base64_encode(hash('sha256', (new Fa3Xml())->of($invoice, null), true)), $xpath->evaluate('string(/u:Potwierdzenie/u:Dokument/u:SkrotDokumentu)'));
        $note = $xpath->evaluate('string(/u:Potwierdzenie/u:Uwaga)');
        self::assertIsString($note);
        self::assertStringContainsString('sklepu demonstracyjnego', $note);
    }

    public function testADocumentNotAcceptedHasNoUpo(): void
    {
        $this->expectException(KsefTransitionNotAllowed::class);

        (new SimulatedUpo(new Fa3Xml()))->of(self::invoice(KsefStatus::Pending, KsefSubmission::sent('ref')), null);
    }

    private static function invoice(KsefStatus $status, KsefSubmission $ksef): Invoice
    {
        return Invoice::reconstitute(
            InvoiceId::fromString('0192f0c4-7c1a-7c4e-9a6e-00000000f001'),
            InvoiceKind::Vat,
            InvoiceNumber::of('FV/2026/11', 7),
            new OrderReference('0192f0c4-7c1a-7c4e-9a6e-0000000000aa', 'R-100001', new \DateTimeImmutable('2026-11-01 08:00:00+00:00'), null, false, 1_230),
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'),
            null,
            [InvoiceLine::stored('Kubek', 1, 1_230, 2_300, 0, 1_230)],
            [new RateSummary(2_300, 1_230, 1_000, 230)],
            new \DateTimeImmutable('2026-11-06 10:00:00+00:00'),
            new \DateTimeImmutable('2026-11-05'),
            null,
            null,
            null,
            null,
            $status,
            2,
            $ksef,
        );
    }
}
