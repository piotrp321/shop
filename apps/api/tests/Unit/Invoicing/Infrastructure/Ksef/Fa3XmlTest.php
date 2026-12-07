<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Infrastructure\Ksef;

use App\Invoicing\Application\Port\InvalidKsefXml;
use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\KsefSubmission;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use App\Invoicing\Infrastructure\Ksef\Fa3Xml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * F17 (docs/features/invoicing/spec.md): the XML of every kind of document passes the official XSD from the repository,
 * without the network, and carries the sums of the document.
 */
final class Fa3XmlTest extends TestCase
{
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';
    private const string SELLER_NIP = '1234563218';
    private const string BUYER_NIP = '5260250274';

    /**
     * @return iterable<string, array{\Closure(): array{Invoice, Invoice|null}}>
     */
    public static function documents(): iterable
    {
        yield 'invoice of a company' => [static fn (): array => [self::invoice(self::company()), null]];
        yield 'invoice of a person' => [static fn (): array => [self::invoice(self::person()), null]];
        yield 'invoice without the data of the buyer' => [static fn (): array => [self::invoice(Buyer::removed()), null]];
        yield 'full return' => [static function (): array {
            $invoice = self::invoice(self::company(), accepted: true);

            return [self::correction($invoice, CorrectionKind::Return, 'Zwrot towaru', $invoice->buyer(), array_map(static fn (InvoiceLine $line): InvoiceLine => $line->negated(), $invoice->lines()), [new RateSummary(2_300, -24_600, -20_000, -4_600), new RateSummary(800, -1_080, -1_000, -80), new RateSummary(500, -4_200, -4_000, -200)]), $invoice];
        }];
        yield 'partial return' => [static function (): array {
            $invoice = self::invoice(self::person(), accepted: true);

            return [self::correction($invoice, CorrectionKind::Return, 'Zwrot towaru', $invoice->buyer(), [InvoiceLine::stored('Buty Asfalt, 42', -1, 12_300, 2_300, -500, -11_800)], [new RateSummary(2_300, -11_800, -9_593, -2_207)]), $invoice];
        }];
        yield 'correction of the data of the buyer' => [static function (): array {
            $invoice = self::invoice(self::company(), accepted: true);

            return [self::correction($invoice, CorrectionKind::Buyer, 'Korekta danych nabywcy', Buyer::company('Firma Nowa sp. z o.o.', self::BUYER_NIP, 'Nowa 5', '30-001', 'Kraków', 'PL'), [], []), $invoice];
        }];
        yield 'correction to zero of an invoice outside KSeF' => [static function (): array {
            $invoice = self::invoice(self::company());

            return [self::correction($invoice, CorrectionKind::Zero, 'Zmiana NIP nabywcy', $invoice->buyer(), array_map(static fn (InvoiceLine $line): InvoiceLine => $line->negated(), $invoice->lines()), array_map(static fn (RateSummary $rate): RateSummary => new RateSummary($rate->rateBp, -$rate->gross, -$rate->net, -$rate->vat), $invoice->rates())), $invoice];
        }];
    }

    /**
     * @param \Closure(): array{Invoice, Invoice|null} $documents
     */
    #[DataProvider('documents')]
    public function testTheXmlPassesTheSchemaAndCarriesTheSumsOfTheDocument(\Closure $documents): void
    {
        [$document, $corrected] = $documents();

        $xpath = self::xpath((new Fa3Xml())->of($document, $corrected));

        $fields = [2_300 => ['P_13_1', 'P_14_1'], 800 => ['P_13_2', 'P_14_2'], 500 => ['P_13_3', 'P_14_3']];
        $expected = [];
        foreach ($document->rates() as $rate) {
            $expected[$fields[$rate->rateBp][0]] = self::amount($rate->net);
            $expected[$fields[$rate->rateBp][1]] = self::amount($rate->vat);
        }
        $actual = [];
        $nodes = $xpath->query('/f:Faktura/f:Fa/*[starts-with(local-name(), "P_13_") or starts-with(local-name(), "P_14_")]');
        self::assertNotFalse($nodes);
        foreach ($nodes as $node) {
            $actual[(string) $node->localName] = (string) $node->nodeValue;
        }
        self::assertSame($expected, $actual);
        self::assertSame(self::amount($document->totalGross()), self::text($xpath, '/f:Faktura/f:Fa/f:P_15'));
        self::assertSame(\count($document->lines()), self::nodes($xpath, '/f:Faktura/f:Fa/f:FaWiersz'));
        self::assertSame($document->number()->toString(), self::text($xpath, '/f:Faktura/f:Fa/f:P_2'));
        self::assertStringContainsString('Dokument demonstracyjny', self::text($xpath, '/f:Faktura/f:Stopka/f:Informacje/f:StopkaFaktury'));
        self::assertSame(null === $corrected ? 'VAT' : 'KOR', self::text($xpath, '/f:Faktura/f:Fa/f:RodzajFaktury'));
    }

    public function testAPersonHasNoIdentifierAndACompanyItsNip(): void
    {
        $person = self::xpath((new Fa3Xml())->of(self::invoice(self::person()), null));
        $company = self::xpath((new Fa3Xml())->of(self::invoice(self::company()), null));
        $removed = self::xpath((new Fa3Xml())->of(self::invoice(Buyer::removed()), null));

        self::assertSame('1', self::text($person, '/f:Faktura/f:Podmiot2/f:DaneIdentyfikacyjne/f:BrakID'));
        self::assertSame('Jan Kowalski', self::text($person, '/f:Faktura/f:Podmiot2/f:DaneIdentyfikacyjne/f:Nazwa'));
        self::assertSame(self::BUYER_NIP, self::text($company, '/f:Faktura/f:Podmiot2/f:DaneIdentyfikacyjne/f:NIP'));
        self::assertSame(0, self::nodes($removed, '/f:Faktura/f:Podmiot2/f:DaneIdentyfikacyjne/f:Nazwa | /f:Faktura/f:Podmiot2/f:Adres'));
    }

    public function testACorrectionRefersToTheKsefNumberOfTheInvoiceAndKeepsTheBuyerBeforeIt(): void
    {
        $invoice = self::invoice(self::company(), accepted: true);
        $buyer = Buyer::company('Firma Nowa sp. z o.o.', self::BUYER_NIP, 'Nowa 5', '30-001', 'Kraków', 'PL');

        $xpath = self::xpath((new Fa3Xml())->of(self::correction($invoice, CorrectionKind::Buyer, 'Korekta danych nabywcy', $buyer, [], []), $invoice));

        self::assertSame($invoice->ksef()?->number?->toString(), self::text($xpath, '/f:Faktura/f:Fa/f:DaneFaKorygowanej/f:NrKSeFFaKorygowanej'));
        self::assertSame('FV/2026/11/000007', self::text($xpath, '/f:Faktura/f:Fa/f:DaneFaKorygowanej/f:NrFaKorygowanej'));
        self::assertSame('2026-11-06', self::text($xpath, '/f:Faktura/f:Fa/f:DaneFaKorygowanej/f:DataWystFaKorygowanej'));
        self::assertSame('Firma Testowa sp. z o.o.', self::text($xpath, '/f:Faktura/f:Fa/f:Podmiot2K/f:DaneIdentyfikacyjne/f:Nazwa'));
        self::assertSame('Firma Nowa sp. z o.o.', self::text($xpath, '/f:Faktura/f:Podmiot2/f:DaneIdentyfikacyjne/f:Nazwa'));
    }

    public function testTheTextOfTheDocumentIsEscaped(): void
    {
        $xml = (new Fa3Xml())->of(self::invoice(Buyer::person('Jan <script>&amp; "Kowalski"', 'Długa 1', '00-950', 'Warszawa', 'PL')), null);

        self::assertSame('Jan <script>&amp; "Kowalski"', self::text(self::xpath($xml), '/f:Faktura/f:Podmiot2/f:DaneIdentyfikacyjne/f:Nazwa'));
    }

    public function testARateWithoutAFieldInTheSchemaIsAFaultOfTheMapping(): void
    {
        $invoice = Invoice::reconstitute(InvoiceId::fromString('0192f0c4-7c1a-7c4e-9a6e-00000000f001'), InvoiceKind::Vat, InvoiceNumber::of('FV/2026/11', 7), self::order(1_070), self::seller(), self::person(), null, [InvoiceLine::stored('Kubek', 1, 1_070, 700, 0, 1_070)], [new RateSummary(700, 1_070, 1_000, 70)], new \DateTimeImmutable('2026-11-06 10:00:00+00:00'), new \DateTimeImmutable('2026-11-05'), null, null, null, null, KsefStatus::Queued, 1);

        $this->expectException(InvalidKsefXml::class);

        (new Fa3Xml())->of($invoice, null);
    }

    public function testAnXmlThatBreaksTheSchemaIsRefused(): void
    {
        $invoice = self::invoice(self::person());
        $invoice = Invoice::reconstitute($invoice->id(), $invoice->kind(), $invoice->number(), $invoice->order(), new Seller('Sklep', '0123456789', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'), $invoice->buyer(), null, $invoice->lines(), $invoice->rates(), $invoice->issuedAt(), $invoice->saleDate(), $invoice->paidAt(), null, null, null, KsefStatus::Queued, 1);

        $this->expectException(InvalidKsefXml::class);
        $this->expectExceptionMessage('NIP');

        (new Fa3Xml())->of($invoice, null);
    }

    public function testTheSchemaImportsOnlyFilesFromTheRepository(): void
    {
        foreach (glob(\dirname(Fa3Xml::SCHEMA).'/*.xsd') ?: [] as $file) {
            preg_match_all('#schemaLocation="([^"]+)"#', (string) file_get_contents($file), $locations);
            foreach ($locations[1] as $location) {
                self::assertFileExists(\dirname($file).'/'.$location, basename($file));
            }
        }
    }

    private static function invoice(Buyer $buyer, bool $accepted = false): Invoice
    {
        $lines = [
            InvoiceLine::stored('Buty Asfalt, 42', 2, 12_300, 2_300, 0, 24_600),
            InvoiceLine::stored('Książka „Ścieżki”', 1, 4_200, 500, 0, 4_200),
            InvoiceLine::stored('Kurier', 1, 1_080, 800, 0, 1_080),
        ];
        $rates = [new RateSummary(2_300, 24_600, 20_000, 4_600), new RateSummary(800, 1_080, 1_000, 80), new RateSummary(500, 4_200, 4_000, 200)];
        $ksef = $accepted
            ? KsefSubmission::sent('ref-1')->accepted(KsefNumber::of(self::SELLER_NIP, new \DateTimeImmutable('2026-11-06 10:00:02+00:00'), '0100001AF629'), new \DateTimeImmutable('2026-11-06 10:00:02+00:00'))
            : null;

        return Invoice::reconstitute(InvoiceId::fromString('0192f0c4-7c1a-7c4e-9a6e-00000000f001'), InvoiceKind::Vat, InvoiceNumber::of('FV/2026/11', 7), self::order(29_880), self::seller(), $buyer, null, $lines, $rates, new \DateTimeImmutable('2026-11-05 23:30:00+00:00'), new \DateTimeImmutable('2026-11-05', new \DateTimeZone('Europe/Warsaw')), new \DateTimeImmutable('2026-11-01 09:00:00+00:00'), null, null, null, $accepted ? KsefStatus::Accepted : KsefStatus::Queued, 1, $ksef);
    }

    /**
     * @param list<InvoiceLine> $lines
     * @param list<RateSummary> $rates
     */
    private static function correction(Invoice $invoice, CorrectionKind $kind, string $reason, Buyer $buyer, array $lines, array $rates): Invoice
    {
        return Invoice::reconstitute(InvoiceId::fromString('0192f0c4-7c1a-7c4e-9a6e-00000000f002'), InvoiceKind::Correction, InvoiceNumber::of('KOR/2026/11', 1), $invoice->order(), $invoice->seller(), $buyer, null, $lines, $rates, new \DateTimeImmutable('2026-11-20 08:00:00+00:00'), $invoice->saleDate(), $invoice->paidAt(), $invoice->id(), $kind, $reason, KsefStatus::Queued, 1);
    }

    private static function company(): Buyer
    {
        return Buyer::company('Firma Testowa sp. z o.o.', self::BUYER_NIP, 'Długa 2', '00-951', 'Kraków', 'PL');
    }

    private static function person(): Buyer
    {
        return Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL');
    }

    private static function seller(): Seller
    {
        return new Seller('Sklep Demo sp. z o.o.', self::SELLER_NIP, 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL');
    }

    private static function order(int $total): OrderReference
    {
        return new OrderReference(self::ORDER, 'R-100001', new \DateTimeImmutable('2026-11-01 08:00:00+00:00'), 'kc-1', false, $total);
    }

    private static function xpath(string $xml): \DOMXPath
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($xml));
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('f', Fa3Xml::NAMESPACE);

        return $xpath;
    }

    private static function text(\DOMXPath $xpath, string $path): string
    {
        $nodes = $xpath->query($path);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, $path);

        return (string) $nodes->item(0)?->nodeValue;
    }

    private static function nodes(\DOMXPath $xpath, string $path): int
    {
        $nodes = $xpath->query($path);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    private static function amount(int $grosze): string
    {
        return \sprintf('%s%d.%02d', $grosze < 0 ? '-' : '', intdiv(abs($grosze), 100), abs($grosze) % 100);
    }
}
