<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\OrderReference;

/**
 * An order as Invoicing copies it: its reference, its dates, the buyer of its contact and address (a person, or
 * removed after the retention), the other billing details if given, the email (null after the retention) and its lines
 * with a line per share of the delivery. After a return: the returned pieces as lines (their part of the refund as the
 * gross, the rest of their units as the discount), with the delivery lines when it came back too, and the refund.
 */
final readonly class InvoicedOrder
{
    /**
     * @param list<InvoiceLine> $lines
     * @param list<InvoiceLine> $returnedLines empty for an order without a return
     */
    public function __construct(
        public OrderReference $reference,
        public ?\DateTimeImmutable $paidAt,
        public ?\DateTimeImmutable $shippedAt,
        public ?\DateTimeImmutable $returnedAt,
        public Buyer $contact,
        public ?Buyer $billing,
        public ?string $email,
        public array $lines,
        public array $returnedLines,
        public ?int $refundGross,
    ) {
    }

    /**
     * The buyer of the documents (D2): the other billing details if given, else the person of the contact.
     */
    public function buyer(): Buyer
    {
        return $this->billing ?? $this->contact;
    }
}
