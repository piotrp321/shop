<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Pdf;

use App\Invoicing\Application\InvoiceDocument;
use App\Invoicing\Application\Port\InvoicePdf;
use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\RateSummary;
use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

/**
 * The PDF of a document (D8): the one Twig template of invoices and corrections renders HTML, every text escaped, and
 * Dompdf turns it into a PDF in DejaVu Sans, which has the Polish letters. Dompdf reads no remote file and runs no PHP
 * of the page; the template has no image. Amounts and rates are formatted here, so the template only places texts.
 */
final readonly class DompdfInvoicePdf implements InvoicePdf
{
    public const string TEMPLATE = 'invoicing/invoice.html.twig';
    private const string TIME_ZONE = 'Europe/Warsaw';

    public function __construct(private Environment $twig)
    {
    }

    public function render(InvoiceDocument $document): string
    {
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot([\dirname(__DIR__, 4).'/templates']);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html($document), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * The HTML the PDF is made of.
     */
    public function html(InvoiceDocument $document): string
    {
        return $this->twig->render(self::TEMPLATE, self::context($document));
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(InvoiceDocument $document): array
    {
        $invoice = $document->invoice;
        $corrected = $document->corrected;
        $seller = $invoice->seller();

        return [
            'correction' => $document->isCorrection(),
            'number' => $invoice->number()->toString(),
            'orderNumber' => $invoice->order()->orderNumber,
            'issuedAt' => self::day($invoice->issuedAt()),
            'saleDate' => $invoice->saleDate()->format('Y-m-d'),
            'paidAt' => null === $invoice->paidAt() ? null : self::day($invoice->paidAt()),
            'seller' => ['name' => $seller->name, 'nip' => $seller->nip, 'address' => self::address($seller->street, $seller->postalCode, $seller->city, $seller->country)],
            'buyer' => self::buyer($invoice->buyer()),
            'lines' => array_map(static fn (InvoiceLine $line): array => [
                'name' => $line->name,
                'quantity' => $line->quantity,
                'unitGross' => self::money($line->unitGross),
                'discount' => self::money($line->discount),
                'gross' => self::money($line->gross),
                'rate' => self::rate($line->rateBp),
            ], $invoice->lines()),
            'rates' => array_map(static fn (RateSummary $rate): array => [
                'rate' => self::rate($rate->rateBp),
                'net' => self::money($rate->net),
                'vat' => self::money($rate->vat),
                'gross' => self::money($rate->gross),
            ], $invoice->rates()),
            'totalNet' => self::money($invoice->totalNet()),
            'totalVat' => self::money($invoice->totalVat()),
            'totalGross' => self::money($invoice->totalGross()),
            'corrected' => null === $corrected ? null : [
                'number' => $corrected->number()->toString(),
                'issuedAt' => self::day($corrected->issuedAt()),
                'buyer' => self::buyer($corrected->buyer()),
            ],
            'reason' => $invoice->correctionReason(),
            'buyerCorrection' => CorrectionKind::Buyer === $invoice->correctionKind(),
        ];
    }

    /**
     * @return array{removed: bool, name: string, nip: ?string, address: string}
     */
    private static function buyer(Buyer $buyer): array
    {
        return [
            'removed' => $buyer->isRemoved(),
            'name' => $buyer->name,
            'nip' => $buyer->nip,
            'address' => self::address($buyer->street, $buyer->postalCode, $buyer->city, $buyer->country),
        ];
    }

    private static function address(string $street, string $postalCode, string $city, string $country): string
    {
        return \sprintf('%s, %s %s, %s', $street, $postalCode, $city, $country);
    }

    private static function day(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m-d');
    }

    /**
     * Grosze as złote with a decimal comma and spaces between thousands, e.g. -1 234,50 zł; integers only.
     */
    public static function money(int $grosze): string
    {
        $absolute = abs($grosze);

        return \sprintf('%s%s,%02d zł', $grosze < 0 ? '-' : '', number_format(intdiv($absolute, 100), 0, ',', ' '), $absolute % 100);
    }

    /**
     * Basis points as a percentage, e.g. 23%, 8,5%.
     */
    public static function rate(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $fraction = rtrim(\sprintf('%02d', $basisPoints % 100), '0');

        return ('' === $fraction ? (string) $whole : $whole.','.$fraction).'%';
    }
}
