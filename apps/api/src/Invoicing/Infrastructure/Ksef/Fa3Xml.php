<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Ksef;

use App\Invoicing\Application\Port\InvalidKsefXml;
use App\Invoicing\Application\Port\KsefXml;
use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\RateSummary;

/**
 * The XML FA(3) of a document through `XMLWriter` (docs/features/invoicing/spec.md, D9): the subset of the schema the
 * shop uses, checked with the official XSD in `Schema/` before it leaves this class. Amounts are gross, as on the
 * documents: `P_9B` and `P_11A` per line, and per rate the net in `P_13_x`, the VAT in `P_14_x`, the total in `P_15`.
 * A correction carries the differences, refers to the invoice it corrects (`DaneFaKorygowanej`) and, for the data of the
 * buyer, the buyer before the correction (`Podmiot2K`).
 */
final readonly class Fa3Xml implements KsefXml
{
    public const string NAMESPACE = 'http://crd.gov.pl/wzor/2025/06/25/13775/';
    public const string SCHEMA = __DIR__.'/Schema/FA3.xsd';
    private const string TIME_ZONE = 'Europe/Warsaw';
    private const string DEMO = 'Dokument demonstracyjny – nie jest fakturą VAT i nie ma skutków prawnych. Wystawił go sklep demonstracyjny dla fikcyjnego sprzedawcy.';
    private const string SYSTEM = 'Sklep demonstracyjny';
    private const string UNIT = 'szt.';

    /**
     * The fields of the sums by rate: the net, then the VAT where the schema has it.
     */
    private const array RATE_FIELDS = [
        2_300 => ['P_13_1', 'P_14_1', '23'],
        800 => ['P_13_2', 'P_14_2', '8'],
        500 => ['P_13_3', 'P_14_3', '5'],
        0 => ['P_13_6_1', null, '0 KR'],
    ];

    public function of(Invoice $document, ?Invoice $corrected): string
    {
        if ((InvoiceKind::Correction === $document->kind()) !== (null !== $corrected)) {
            throw new \InvalidArgumentException('A correction comes with the invoice it corrects, an invoice without one.');
        }
        $xml = $this->write($document, $corrected);
        $this->validate($xml);

        return $xml;
    }

    private function write(Invoice $document, ?Invoice $corrected): string
    {
        $w = new \XMLWriter();
        $w->openMemory();
        $w->startDocument('1.0', 'UTF-8');
        $w->startElementNs(null, 'Faktura', self::NAMESPACE);

        $w->startElement('Naglowek');
        $w->startElement('KodFormularza');
        $w->writeAttribute('kodSystemowy', 'FA (3)');
        $w->writeAttribute('wersjaSchemy', '1-0E');
        $w->text('FA');
        $w->endElement();
        $w->writeElement('WariantFormularza', '3');
        $w->writeElement('DataWytworzeniaFa', $document->issuedAt()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
        $w->writeElement('SystemInfo', self::SYSTEM);
        $w->endElement();

        $seller = $document->seller();
        $w->startElement('Podmiot1');
        $w->startElement('DaneIdentyfikacyjne');
        $w->writeElement('NIP', $seller->nip);
        $w->writeElement('Nazwa', $seller->name);
        $w->endElement();
        $this->address($w, $seller->street, $seller->postalCode, $seller->city, $seller->country);
        $w->endElement();

        $w->startElement('Podmiot2');
        $this->buyer($w, $document->buyer());
        $w->writeElement('JST', '2');
        $w->writeElement('GV', '2');
        $w->endElement();

        $w->startElement('Fa');
        $w->writeElement('KodWaluty', 'PLN');
        $w->writeElement('P_1', self::day($document->issuedAt()));
        $w->writeElement('P_2', $document->number()->toString());
        $w->writeElement('P_6', $document->saleDate()->format('Y-m-d'));
        foreach ($this->rates($document->rates()) as $rate) {
            [$net, $vat] = self::RATE_FIELDS[$rate->rateBp];
            $w->writeElement($net, self::amount($rate->net));
            if (null !== $vat) {
                $w->writeElement($vat, self::amount($rate->vat));
            }
        }
        $w->writeElement('P_15', self::amount($document->totalGross()));
        $this->annotations($w);
        if (null === $corrected) {
            $w->writeElement('RodzajFaktury', 'VAT');
        } else {
            $this->correction($w, $document, $corrected);
        }
        foreach ($document->lines() as $i => $line) {
            $this->line($w, $i + 1, $line);
        }
        if (null === $corrected && null !== $document->paidAt()) {
            $w->startElement('Platnosc');
            $w->writeElement('Zaplacono', '1');
            $w->writeElement('DataZaplaty', self::day($document->paidAt()));
            $w->endElement();
        }
        $w->endElement();

        $w->startElement('Stopka');
        $w->startElement('Informacje');
        $w->writeElement('StopkaFaktury', self::DEMO);
        $w->endElement();
        $w->endElement();

        $w->endElement();
        $w->endDocument();

        return $w->outputMemory();
    }

    private function buyer(\XMLWriter $w, Buyer $buyer): void
    {
        $w->startElement('DaneIdentyfikacyjne');
        if (null !== $buyer->nip) {
            $w->writeElement('NIP', $buyer->nip);
        } else {
            $w->writeElement('BrakID', '1');
        }
        if (!$buyer->isRemoved()) {
            $w->writeElement('Nazwa', $buyer->name);
        }
        $w->endElement();
        if (!$buyer->isRemoved()) {
            $this->address($w, $buyer->street, $buyer->postalCode, $buyer->city, $buyer->country);
        }
    }

    private function address(\XMLWriter $w, string $street, string $postalCode, string $city, string $country): void
    {
        $w->startElement('Adres');
        $w->writeElement('KodKraju', $country);
        $w->writeElement('AdresL1', $street);
        $w->writeElement('AdresL2', $postalCode.' '.$city);
        $w->endElement();
    }

    /**
     * The annotations every document of the shop has: none of the special procedures applies.
     */
    private function annotations(\XMLWriter $w): void
    {
        $w->startElement('Adnotacje');
        $w->writeElement('P_16', '2');
        $w->writeElement('P_17', '2');
        $w->writeElement('P_18', '2');
        $w->writeElement('P_18A', '2');
        $w->startElement('Zwolnienie');
        $w->writeElement('P_19N', '1');
        $w->endElement();
        $w->startElement('NoweSrodkiTransportu');
        $w->writeElement('P_22N', '1');
        $w->endElement();
        $w->writeElement('P_23', '2');
        $w->startElement('PMarzy');
        $w->writeElement('P_PMarzyN', '1');
        $w->endElement();
        $w->endElement();
    }

    /**
     * A return takes effect on the day of the correction (type 2); a correction to zero and of the data of the buyer
     * mend the invoice itself (type 1).
     */
    private function correction(\XMLWriter $w, Invoice $document, Invoice $corrected): void
    {
        $w->writeElement('RodzajFaktury', 'KOR');
        $w->writeElement('PrzyczynaKorekty', (string) $document->correctionReason());
        $w->writeElement('TypKorekty', CorrectionKind::Return === $document->correctionKind() ? '2' : '1');
        $w->startElement('DaneFaKorygowanej');
        $w->writeElement('DataWystFaKorygowanej', self::day($corrected->issuedAt()));
        $w->writeElement('NrFaKorygowanej', $corrected->number()->toString());
        $number = $corrected->ksef()?->number;
        if (null !== $number) {
            $w->writeElement('NrKSeF', '1');
            $w->writeElement('NrKSeFFaKorygowanej', $number->toString());
        } else {
            $w->writeElement('NrKSeFN', '1');
        }
        $w->endElement();
        if (CorrectionKind::Buyer === $document->correctionKind()) {
            $w->startElement('Podmiot2K');
            $this->buyer($w, $corrected->buyer());
            $w->endElement();
        }
    }

    private function line(\XMLWriter $w, int $number, InvoiceLine $line): void
    {
        $w->startElement('FaWiersz');
        $w->writeElement('NrWierszaFa', (string) $number);
        $w->writeElement('P_7', $line->name);
        $w->writeElement('P_8A', self::UNIT);
        $w->writeElement('P_8B', (string) $line->quantity);
        $w->writeElement('P_9B', self::amount($line->unitGross));
        if (0 !== $line->discount) {
            $w->writeElement('P_10', self::amount($line->discount));
        }
        $w->writeElement('P_11A', self::amount($line->gross));
        $w->writeElement('P_12', self::rateField($line->rateBp)[2]);
        $w->endElement();
    }

    /**
     * The sums in the order of the fields of the schema.
     *
     * @param list<RateSummary> $rates
     *
     * @return list<RateSummary>
     */
    private function rates(array $rates): array
    {
        $order = array_flip(array_keys(self::RATE_FIELDS));
        foreach ($rates as $rate) {
            self::rateField($rate->rateBp);
        }
        usort($rates, static fn (RateSummary $a, RateSummary $b): int => $order[$a->rateBp] <=> $order[$b->rateBp]);

        return $rates;
    }

    /**
     * @return array{string, string|null, string}
     */
    private static function rateField(int $rateBp): array
    {
        return self::RATE_FIELDS[$rateBp] ?? throw new InvalidKsefXml(\sprintf('The rate %d bp has no field in FA(3).', $rateBp));
    }

    private function validate(string $xml): void
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            // LIBXML_NONET: the schema and its imports are read from the repository, never from the network.
            $valid = $dom->loadXML($xml, \LIBXML_NONET) && $dom->schemaValidate(self::SCHEMA, \LIBXML_NONET);
            $errors = array_map(static fn (\LibXMLError $error): string => trim($error->message), libxml_get_errors());
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }
        if (!$valid) {
            throw new InvalidKsefXml('The XML FA(3) breaks the schema: '.implode('; ', $errors));
        }
    }

    private static function day(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y-m-d');
    }

    /**
     * Grosze as złote with two decimals, e.g. -1205 → "-12.05".
     */
    private static function amount(int $grosze): string
    {
        return \sprintf('%s%d.%02d', $grosze < 0 ? '-' : '', intdiv(abs($grosze), 100), abs($grosze) % 100);
    }
}
