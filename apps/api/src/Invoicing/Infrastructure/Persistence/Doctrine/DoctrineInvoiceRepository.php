<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Persistence\Doctrine;

use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefRejection;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\KsefSubmission;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use App\Invoicing\Infrastructure\Persistence\Doctrine\Record\InvoiceRecord;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/**
 * Maps the documents to their records. The next number of a series is the highest stored one plus one, read under the
 * lock of the series (InvoiceLocks), so a rolled back issue leaves no gap (F7).
 */
final readonly class DoctrineInvoiceRepository implements InvoiceRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(Invoice $invoice): void
    {
        $record = new InvoiceRecord($invoice->id()->toString());
        $record->kind = $invoice->kind()->value;
        $record->correctionKind = $invoice->correctionKind()?->value;
        $record->series = $invoice->number()->series();
        $record->sequence = $invoice->number()->sequence();
        $record->number = $invoice->number()->toString();
        $order = $invoice->order();
        $record->orderId = $order->orderId;
        $record->orderNumber = $order->orderNumber;
        $record->orderPlacedAt = $order->placedAt;
        $record->customerId = $order->customerId;
        $record->demo = $order->demo;
        $record->issuedAt = $invoice->issuedAt();
        $record->saleDate = $invoice->saleDate();
        $record->paidAt = $invoice->paidAt();
        $seller = $invoice->seller();
        $record->seller = ['name' => $seller->name, 'nip' => $seller->nip, 'street' => $seller->street, 'postalCode' => $seller->postalCode, 'city' => $seller->city, 'country' => $seller->country];
        $buyer = $invoice->buyer();
        $record->buyer = ['type' => $buyer->type, 'name' => $buyer->name, 'nip' => $buyer->nip, 'street' => $buyer->street, 'postalCode' => $buyer->postalCode, 'city' => $buyer->city, 'country' => $buyer->country];
        $record->lines = array_map(static fn (InvoiceLine $line): array => ['name' => $line->name, 'quantity' => $line->quantity, 'unitGross' => $line->unitGross, 'rateBp' => $line->rateBp, 'discount' => $line->discount, 'gross' => $line->gross], $invoice->lines());
        $record->rates = array_map(static fn (RateSummary $rate): array => ['rateBp' => $rate->rateBp, 'gross' => $rate->gross, 'net' => $rate->net, 'vat' => $rate->vat], $invoice->rates());
        $record->correctedInvoiceId = $invoice->correctedInvoiceId()?->toString();
        $record->correctionReason = $invoice->correctionReason();
        $record->totalGross = $invoice->totalGross();
        $record->totalNet = $invoice->totalNet();
        $record->totalVat = $invoice->totalVat();
        $record->buyerNip = $buyer->nip;
        $record->buyerEmail = $invoice->buyerEmail();
        $record->personalDataRemoved = $invoice->personalDataRemoved();
        $record->ksefStatus = $invoice->ksefStatus()->value;
        $record->version = $invoice->version();

        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    public function orderOf(InvoiceId $id): ?string
    {
        $orderId = $this->entityManager->getConnection()->fetchOne('SELECT order_id FROM invoicing_invoice WHERE id = ?', [$id->toString()]);

        return \is_string($orderId) ? $orderId : null;
    }

    public function forDisplay(InvoiceId $id): ?Invoice
    {
        // Refreshed: a document loaded earlier in this unit of work shows the stored state.
        $record = $this->entityManager->createQueryBuilder()
            ->select('invoice')
            ->from(InvoiceRecord::class, 'invoice')
            ->where('invoice.id = :id')
            ->setParameter('id', $id->toString())
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
        \assert(null === $record || $record instanceof InvoiceRecord);

        return null === $record ? null : self::toDomain($record);
    }

    public function forCustomerOrder(string $customerId, string $orderId): array
    {
        // Refreshed, as forDisplay; invoicing_invoice_customer_order_idx.
        /** @var list<InvoiceRecord> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('invoice')
            ->from(InvoiceRecord::class, 'invoice')
            ->where('invoice.customerId = :customerId')
            ->andWhere('invoice.orderId = :orderId')
            ->setParameter('customerId', $customerId)
            ->setParameter('orderId', $orderId)
            ->orderBy('invoice.issuedAt', 'ASC')
            ->addOrderBy('invoice.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_map(self::toDomain(...), $records);
    }

    public function save(Invoice $invoice): void
    {
        $record = $this->entityManager->find(InvoiceRecord::class, $invoice->id()->toString()) ?? throw new \LogicException('Only a stored document is saved.');
        $record->version = $invoice->version();
        $record->ksefStatus = $invoice->ksefStatus()->value;
        $ksef = $invoice->ksef();
        $record->ksefReference = $ksef?->reference;
        $record->ksefNumber = $ksef?->number?->toString();
        $record->ksefAcceptedAt = $ksef?->acceptedAt;
        $record->ksefError = $ksef?->rejection?->toString();
        $this->entityManager->flush();
    }

    public function ofOrder(string $orderId): array
    {
        // Read under the lock of the order: a document loaded earlier in this unit of work takes the stored state, and
        // the rows stay locked to the end of the command, so the retention (DbalInvoicePersonalData) skips them.
        /** @var list<InvoiceRecord> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('invoice')
            ->from(InvoiceRecord::class, 'invoice')
            ->where('invoice.orderId = :orderId')
            ->setParameter('orderId', $orderId)
            ->orderBy('invoice.issuedAt', 'ASC')
            ->addOrderBy('invoice.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();

        return array_map(self::toDomain(...), $records);
    }

    public function nextSequence(string $series): int
    {
        $last = $this->entityManager->createQueryBuilder()
            ->select('MAX(invoice.sequence)')
            ->from(InvoiceRecord::class, 'invoice')
            ->where('invoice.series = :series')
            ->setParameter('series', $series)
            ->getQuery()
            ->getSingleScalarResult();

        return (null === $last ? 0 : (int) $last) + 1;
    }

    private static function toDomain(InvoiceRecord $record): Invoice
    {
        // The total of the order is checked only at the issue; a stored document carries its own total.
        $seller = $record->seller;
        $buyer = $record->buyer;

        return Invoice::reconstitute(
            InvoiceId::fromString($record->id),
            InvoiceKind::from($record->kind),
            InvoiceNumber::of($record->series, $record->sequence),
            new OrderReference($record->orderId, $record->orderNumber, $record->orderPlacedAt, $record->customerId, $record->demo, $record->totalGross),
            new Seller($seller['name'], $seller['nip'], $seller['street'], $seller['postalCode'], $seller['city'], $seller['country']),
            Buyer::stored($buyer['type'], $buyer['name'], $buyer['nip'], $buyer['street'], $buyer['postalCode'], $buyer['city'], $buyer['country']),
            $record->buyerEmail,
            array_map(static fn (array $line): InvoiceLine => InvoiceLine::stored($line['name'], $line['quantity'], $line['unitGross'], $line['rateBp'], $line['discount'], $line['gross']), $record->lines),
            array_map(static fn (array $rate): RateSummary => new RateSummary($rate['rateBp'], $rate['gross'], $rate['net'], $rate['vat']), $record->rates),
            $record->issuedAt,
            $record->saleDate,
            $record->paidAt,
            null === $record->correctedInvoiceId ? null : InvoiceId::fromString($record->correctedInvoiceId),
            null === $record->correctionKind ? null : CorrectionKind::from($record->correctionKind),
            $record->correctionReason,
            KsefStatus::from($record->ksefStatus),
            $record->version,
            null === $record->ksefReference ? null : KsefSubmission::stored(
                $record->ksefReference,
                null === $record->ksefNumber ? null : KsefNumber::stored($record->ksefNumber),
                $record->ksefAcceptedAt,
                null === $record->ksefError ? null : KsefRejection::stored($record->ksefError),
            ),
        );
    }
}
