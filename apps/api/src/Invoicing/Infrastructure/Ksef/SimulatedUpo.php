<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Ksef;

use App\Invoicing\Application\Port\KsefUpo;
use App\Invoicing\Application\Port\KsefXml;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\KsefTransitionNotAllowed;

/**
 * A UPO of the fake KSeF: the reference of the sending, the KSeF number, the moment of the acceptance and the SHA-256
 * of the XML FA(3) of the document, in a namespace of the shop (not the one of the Ministry), marked as demo. Nothing is
 * stored: the same document gives the same UPO.
 */
final readonly class SimulatedUpo implements KsefUpo
{
    public const string NAMESPACE = 'urn:shop:demo:ksef:upo';
    private const string DEMO = 'Symulowane UPO sklepu demonstracyjnego – nie pochodzi z KSeF Ministerstwa Finansów i nie ma skutków prawnych.';

    public function __construct(private KsefXml $xml)
    {
    }

    public function of(Invoice $document, ?Invoice $corrected): string
    {
        $ksef = $document->ksef();
        if (KsefStatus::Accepted !== $document->ksefStatus() || null === $ksef?->number || null === $ksef->acceptedAt) {
            throw new KsefTransitionNotAllowed();
        }
        $hash = base64_encode(hash('sha256', $this->xml->of($document, $corrected), true));

        $w = new \XMLWriter();
        $w->openMemory();
        $w->setIndent(true);
        $w->startDocument('1.0', 'UTF-8');
        $w->startElementNs(null, 'Potwierdzenie', self::NAMESPACE);
        $w->writeElement('Uwaga', self::DEMO);
        $w->writeElement('NazwaPodmiotuPrzyjmujacego', 'Atrapa KSeF sklepu demonstracyjnego');
        $w->writeElement('NumerReferencyjny', $ksef->reference);
        $w->startElement('Dokument');
        $w->writeElement('NipSprzedawcy', $document->seller()->nip);
        $w->writeElement('NumerKSeFDokumentu', $ksef->number->toString());
        $w->writeElement('NumerFaktury', $document->number()->toString());
        $w->writeElement('DataWystawieniaFaktury', $document->issuedAt()->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d'));
        $w->writeElement('DataNadaniaNumeruKSeF', $ksef->acceptedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
        $w->writeElement('SkrotDokumentu', $hash);
        $w->endElement();
        $w->endElement();
        $w->endDocument();

        return $w->outputMemory();
    }
}
