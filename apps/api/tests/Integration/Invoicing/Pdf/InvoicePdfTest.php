<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing\Pdf;

use App\Invoicing\Application\InvoiceDocument;
use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use App\Invoicing\Infrastructure\Pdf\DompdfInvoicePdf;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The PDF of a document (docs/features/invoicing/spec.md, F12): the HTML of the one template carries every element of
 * an invoice and of each kind of correction, escapes the copied texts, and Dompdf turns it into a PDF with a font that
 * has the Polish letters.
 */
final class InvoicePdfTest extends KernelTestCase
{
    private const string AT = '2026-12-02 09:00:00+00:00';

    public function testTheInvoiceShowsItsElements(): void
    {
        $html = $this->pdf()->html(new InvoiceDocument(self::invoice(Buyer::company('Żółta Łódź sp. z o.o.', '5260250274', 'Długa 2', '00-951', 'Kraków', 'PL')), null));

        foreach ([
            'Dokument demonstracyjny – nie jest fakturą VAT',
            'FAKTURA nr FV/2026/11/000007',
            'Data wystawienia:</td><td>2026-11-06',
            'Data sprzedaży:</td><td>2026-11-06',
            'Data zapłaty:</td><td>2026-11-05',
            'R-100001',
            'Sklep Demo sp. z o.o.',
            'NIP: 1234563218',
            'Żółta Łódź sp. z o.o.',
            'Długa 2, 00-951 Kraków, PL',
            'NIP: 5260250274',
            'Kubek &amp; spodek',
            '2 szt.',
            '12,30 zł',
            '23%',
            '19,19 zł',
            '4,41 zł',
            'Należność: 23,60 zł (zapłacono)',
        ] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringNotContainsString('KORYGUJĄCA', $html);
    }

    public function testCopiedTextsAreEscaped(): void
    {
        $html = $this->pdf()->html(new InvoiceDocument(self::invoice(Buyer::person('<script>alert(1)</script><img src="http://example.com/x.png">', 'Długa 1', '00-950', 'Warszawa', 'PL')), null));

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;&lt;img src=&quot;http://example.com/x.png&quot;&gt;', $html);
    }

    public function testACorrectionOfAReturnShowsTheCorrectedInvoiceAndNegativeAmounts(): void
    {
        $invoice = self::invoice(Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'));
        $zero = $invoice->correctToZero(InvoiceId::fromString(self::id(2)), InvoiceNumber::of('KOR/2026/12', 1), $invoice->buyer(), new \DateTimeImmutable(self::AT), false);

        $html = $this->pdf()->html(new InvoiceDocument($zero, $invoice));

        self::assertStringContainsString('FAKTURA KORYGUJĄCA nr KOR/2026/12/000001', $html);
        self::assertStringContainsString('Faktura korygowana: nr FV/2026/11/000007 z dnia 2026-11-06', $html);
        self::assertStringContainsString('Przyczyna korekty: Zmiana NIP nabywcy', $html);
        self::assertStringContainsString('-2 szt.', $html);
        self::assertStringContainsString('-23,60 zł', $html);
        self::assertStringContainsString('Kwota korekty brutto: -23,60 zł', $html);
        self::assertStringNotContainsString('Należność', $html);
    }

    public function testACorrectionOfTheBuyerShowsTheDataBeforeAndAfter(): void
    {
        $invoice = self::invoice(Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'));
        $correction = $invoice->correctBuyer(InvoiceId::fromString(self::id(2)), InvoiceNumber::of('KOR/2026/12', 1), Buyer::person('Jan Nowak', 'Krótka 5', '00-950', 'Warszawa', 'PL'), new \DateTimeImmutable(self::AT), false);

        $html = $this->pdf()->html(new InvoiceDocument($correction, $invoice));

        self::assertMatchesRegularExpression('/dane przed korektą.*Jan Kowalski.*Długa 1.*dane po korekcie.*Jan Nowak.*Krótka 5/s', $html);
        self::assertStringContainsString('Przyczyna korekty: Korekta danych nabywcy', $html);
        self::assertStringContainsString('Kwota korekty brutto: 0,00 zł', $html);
    }

    public function testRemovedDataAreShownAsRemoved(): void
    {
        $html = $this->pdf()->html(new InvoiceDocument(self::invoice(Buyer::removed()), null));

        self::assertStringContainsString('Dane usunięte', $html);
        self::assertStringNotContainsString(', ,', $html);
    }

    public function testThePdfEmbedsAFontWithPolishLetters(): void
    {
        $pdf = $this->pdf()->render(new InvoiceDocument(self::invoice(Buyer::person('Zażółć Gęślą', 'Jaźń 1', '00-950', 'Łódź', 'PL')), null));

        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertStringContainsString('DejaVuSans', $pdf);
    }

    public function testMoneyAndRatesAreFormattedWithIntegers(): void
    {
        self::assertSame('0,05 zł', DompdfInvoicePdf::money(5));
        self::assertSame('-1 234 567,89 zł', DompdfInvoicePdf::money(-123_456_789));
        self::assertSame('-0,10 zł', DompdfInvoicePdf::money(-10));
        self::assertSame('23%', DompdfInvoicePdf::rate(2_300));
        self::assertSame('8,5%', DompdfInvoicePdf::rate(850));
        self::assertSame('0,25%', DompdfInvoicePdf::rate(25));
        self::assertSame('0%', DompdfInvoicePdf::rate(0));
    }

    private function pdf(): DompdfInvoicePdf
    {
        $pdf = self::getContainer()->get(DompdfInvoicePdf::class);
        \assert($pdf instanceof DompdfInvoicePdf);

        return $pdf;
    }

    private static function id(int $n): string
    {
        return \sprintf('0192f0c4-7c1a-7c4e-9a6e-00000000f%03d', $n);
    }

    private static function invoice(Buyer $buyer): Invoice
    {
        $invoice = Invoice::issue(
            InvoiceId::fromString(self::id(1)),
            InvoiceNumber::of('FV/2026/11', 7),
            new OrderReference('0192f0c4-7c1a-7c4e-9a6e-0000000000aa', 'R-100001', new \DateTimeImmutable('2026-11-05 12:00:00+00:00'), 'kc-1', false, 2_360),
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            $buyer,
            'jan@example.com',
            [InvoiceLine::of('Kubek & spodek', 2, 1_230, 2_300, 100, 2_360)],
            [new RateSummary(2_300, 2_360, 1_919, 441)],
            new \DateTimeImmutable('2026-11-05 23:30:00+00:00'),
            new \DateTimeImmutable('2026-11-05 12:10:00+00:00'),
            false,
            new \DateTimeImmutable('2026-11-06 10:00:00+00:00'),
        );
        $invoice->releaseEvents();

        return $invoice;
    }
}
