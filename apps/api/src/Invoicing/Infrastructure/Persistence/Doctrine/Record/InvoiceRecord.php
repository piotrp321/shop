<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A document of an order (docs/features/invoicing/spec.md, "Dane"): the copies of the seller, the buyer, the lines and
 * the sums by rate as JSONB (a document is always read whole), the columns the lists search and sort by, and the state
 * of KSeF. Amounts in grosze, rates in basis points. An order has one invoice (the lock of the order keeps it, the
 * partial unique key guards it); corrections are further documents of the order.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invoicing_invoice')]
#[ORM\UniqueConstraint(name: 'invoicing_invoice_series_sequence_key', columns: ['series', 'sequence'])]
#[ORM\UniqueConstraint(name: 'invoicing_invoice_number_key', columns: ['number'])]
#[ORM\UniqueConstraint(name: 'invoicing_invoice_one_invoice_key', columns: ['order_id'], options: ['where' => "((kind)::text = 'VAT'::text)"])]
#[ORM\Index(name: 'invoicing_invoice_order_idx', columns: ['order_id'])]
#[ORM\Index(name: 'invoicing_invoice_customer_order_idx', columns: ['customer_id', 'order_id'])]
#[ORM\Index(name: 'invoicing_invoice_issued_at_id_idx', columns: ['issued_at', 'id'])]
#[ORM\Index(name: 'invoicing_invoice_total_gross_id_idx', columns: ['total_gross', 'id'])]
#[ORM\Index(name: 'invoicing_invoice_buyer_nip_idx', columns: ['buyer_nip'], options: ['where' => '(buyer_nip IS NOT NULL)'])]
#[ORM\Index(name: 'invoicing_invoice_retention_idx', columns: ['order_placed_at', 'id'], options: ['where' => '((NOT demo) AND (NOT personal_data_removed))'])]
class InvoiceRecord
{
    #[ORM\Column(length: 3)]
    public string $kind;

    #[ORM\Column(length: 10, nullable: true)]
    public ?string $correctionKind = null;

    #[ORM\Column(length: 12)]
    public string $series;

    #[ORM\Column(type: Types::INTEGER)]
    public int $sequence;

    #[ORM\Column(length: 19)]
    public string $number;

    #[ORM\Column(type: Types::GUID)]
    public string $orderId;

    #[ORM\Column(length: 20)]
    public string $orderNumber;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $orderPlacedAt;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $customerId = null;

    #[ORM\Column]
    public bool $demo;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $issuedAt;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $saleDate;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $paidAt = null;

    /**
     * @var array{name: string, nip: string, street: string, postalCode: string, city: string, country: string}
     */
    #[ORM\Column(type: Types::JSONB)]
    public array $seller;

    /**
     * @var array{type: string, name: string, nip: ?string, street: string, postalCode: string, city: string, country: string}
     */
    #[ORM\Column(type: Types::JSONB)]
    public array $buyer;

    /**
     * @var list<array{name: string, quantity: int, unitGross: int, rateBp: int, discount: int, gross: int}>
     */
    #[ORM\Column(type: Types::JSONB)]
    public array $lines;

    /**
     * @var list<array{rateBp: int, gross: int, net: int, vat: int}>
     */
    #[ORM\Column(type: Types::JSONB)]
    public array $rates;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    public ?string $correctedInvoiceId = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $correctionReason = null;

    #[ORM\Column(type: Types::BIGINT)]
    public int $totalGross;

    #[ORM\Column(type: Types::BIGINT)]
    public int $totalNet;

    #[ORM\Column(type: Types::BIGINT)]
    public int $totalVat;

    #[ORM\Column(length: 10, nullable: true)]
    public ?string $buyerNip = null;

    #[ORM\Column(length: 254, nullable: true)]
    public ?string $buyerEmail = null;

    #[ORM\Column]
    public bool $personalDataRemoved;

    #[ORM\Column(length: 10)]
    public string $ksefStatus;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $ksefReference = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $ksefNumber = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $ksefAcceptedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $ksefError = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    public int $version = 1;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public string $id,
    ) {
    }
}
