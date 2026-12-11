<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

use App\Shared\Domain\Event\DomainEvent;

/**
 * A document of an order (docs/features/invoicing/spec.md, D5): an invoice or a correction, numbered in its series,
 * with copies of the seller, the buyer, the lines and the sums by rate. The content never changes after the issue; only
 * the retention removes the buyer (D10) and KSeF moves its own state.
 *
 * The sums by rate cover exactly the rates of the lines, each with the gross of its lines, and the invoice equals the
 * total of its order to the grosz (D6).
 */
final class Invoice
{
    private const string TIME_ZONE = 'Europe/Warsaw';
    private const string BUYER_REASON = 'Korekta danych nabywcy';
    private const string ZERO_REASON = 'Zmiana NIP nabywcy';
    private const string RETURN_REASON = 'Zwrot towaru';

    /** @var list<DomainEvent> */
    private array $events = [];

    /**
     * @param list<InvoiceLine> $lines
     * @param list<RateSummary> $rates
     */
    private function __construct(
        private readonly InvoiceId $id,
        private readonly InvoiceKind $kind,
        private readonly InvoiceNumber $number,
        private readonly OrderReference $order,
        private readonly Seller $seller,
        private Buyer $buyer,
        private ?string $buyerEmail,
        private readonly array $lines,
        private readonly array $rates,
        private readonly \DateTimeImmutable $issuedAt,
        private readonly \DateTimeImmutable $saleDate,
        private readonly ?\DateTimeImmutable $paidAt,
        private readonly ?InvoiceId $correctedInvoiceId,
        private readonly ?CorrectionKind $correctionKind,
        private readonly ?string $correctionReason,
        private KsefStatus $ksefStatus,
        private int $version,
        private ?KsefSubmission $ksef = null,
    ) {
    }

    /**
     * The invoice of a shipped order (D3): the sale is the day of the shipment in Warsaw, the payment the one of the
     * order. Without personal data the buyer is removed and there is no address to email it to. KSeF on at the issue
     * queues it for KSeF.
     *
     * @param list<InvoiceLine> $lines
     * @param list<RateSummary> $rates
     *
     * @throws InvalidInvoice when the lines and the sums break a rule of the documents
     */
    public static function issue(
        InvoiceId $id,
        InvoiceNumber $number,
        OrderReference $order,
        Seller $seller,
        Buyer $buyer,
        ?string $buyerEmail,
        array $lines,
        array $rates,
        \DateTimeImmutable $shippedAt,
        ?\DateTimeImmutable $paidAt,
        bool $ksef,
        \DateTimeImmutable $issuedAt,
    ): self {
        if (!str_starts_with($number->series(), InvoiceKind::Vat->prefix().'/')) {
            throw new InvalidInvoice('An invoice is numbered in a series of invoices.');
        }
        if ([] === $lines) {
            throw new InvalidInvoice('An invoice has lines.');
        }
        self::assertSummed($lines, $rates);
        if (self::sum($rates, 'gross') !== $order->totalGross) {
            throw new InvalidInvoice('An invoice equals the total of its order.');
        }
        $invoice = new self(
            $id,
            InvoiceKind::Vat,
            $number,
            $order,
            $seller,
            $buyer,
            $buyer->isRemoved() ? null : $buyerEmail,
            $lines,
            $rates,
            $issuedAt,
            self::dayInWarsaw($shippedAt),
            $paidAt,
            null,
            null,
            null,
            $ksef ? KsefStatus::Queued : KsefStatus::Off,
            1,
        );
        $invoice->events[] = new InvoiceIssued($id->toString(), $order->orderId, $issuedAt);

        return $invoice;
    }

    /**
     * The correction of the data of the buyer of this invoice (D7, the same NIP or a person): no amounts and the new
     * copy of the buyer. The invoice changes its version, so a second correction from the same view is a conflict.
     *
     * @throws InvalidInvoice when this is no invoice, its data are removed, or the buyer is another taxpayer
     */
    public function correctBuyer(InvoiceId $id, InvoiceNumber $number, Buyer $buyer, \DateTimeImmutable $issuedAt, bool $ksef): self
    {
        $this->assertCorrectable($number, $buyer);
        if (!$this->isTaxpayer($buyer)) {
            throw new InvalidInvoice('A correction of the data keeps the NIP; another NIP needs a correction to zero.');
        }

        return $this->correction($id, $number, CorrectionKind::Buyer, self::BUYER_REASON, $buyer, [], [], $issuedAt, $ksef);
    }

    /**
     * The correction of this invoice down to zero before a new invoice to another NIP (D7): every line and sum with
     * the opposite sign, to the buyer it is currently issued to (the one of its last correction of the data, else its own:
     * OrderDocuments::currentBuyer()).
     *
     * @throws InvalidInvoice when this is no invoice or its data are removed
     */
    public function correctToZero(InvoiceId $id, InvoiceNumber $number, Buyer $buyer, \DateTimeImmutable $issuedAt, bool $ksef): self
    {
        $this->assertCorrectable($number, $this->buyer);

        return $this->correction(
            $id,
            $number,
            CorrectionKind::Zero,
            self::ZERO_REASON,
            $buyer,
            array_map(static fn (InvoiceLine $line): InvoiceLine => $line->negated(), $this->lines),
            array_map(static fn (RateSummary $rate): RateSummary => new RateSummary($rate->rateBp, -$rate->gross, -$rate->net, -$rate->vat), $this->rates),
            $issuedAt,
            $ksef,
        );
    }

    /**
     * The gross of each rate of the returned lines that stays on this invoice after the return and the earlier returns
     * corrected before it: what the VAT after the return is computed from (D7).
     *
     * @param list<InvoiceLine> $returned    the returned pieces as positive lines, with the delivery when it comes back
     * @param list<self>        $corrections the corrections of the earlier returns of this invoice
     *
     * @return array<int, int> gross by rate, in the order the rates first appear in the returned lines
     *
     * @throws InvalidInvoice when a rate is not on this invoice, more of it comes back than stays, or a correction is
     *                        not of a return of this invoice
     */
    public function grossAfterReturn(array $returned, array $corrections = []): array
    {
        $before = [];
        foreach ($this->ratesAfter($corrections) as $rate) {
            $before[$rate->rateBp] = $rate->gross;
        }
        $after = [];
        foreach (InvoiceLine::grossByRate($returned) as $rateBp => $gross) {
            if (!isset($before[$rateBp]) || $gross > $before[$rateBp]) {
                throw new InvalidInvoice('A return takes back at most the gross of a rate of the invoice.');
            }
            $after[$rateBp] = $before[$rateBp] - $gross;
        }

        return $after;
    }

    /**
     * The correction of a return of an order (D7): the returned lines with the opposite sign, the sum minus the refund
     * of the return to the grosz, and per rate the VAT after the return less the VAT before it (this invoice with the
     * corrections of the earlier returns), so this invoice and its corrections together are one computation from the
     * gross that stays. Also for an invoice whose personal data are removed: every return gets its correction.
     *
     * @param list<self>        $corrections the corrections of the earlier returns of this invoice
     * @param list<InvoiceLine> $returned    the returned pieces as positive lines, with the delivery when it comes back
     * @param list<RateSummary> $after       the sums of the rates of the returned lines after the return (grossAfterReturn())
     *
     * @throws InvalidInvoice when this is no invoice, nothing comes back, the sums after do not follow the returned
     *                        lines, the correction is not minus the refund or an earlier one is not of a return of this
     *                        invoice
     */
    public function correctReturn(InvoiceId $id, InvoiceNumber $number, Buyer $buyer, array $corrections, array $returned, array $after, int $refund, \DateTimeImmutable $issuedAt, bool $ksef): self
    {
        if (InvoiceKind::Vat !== $this->kind) {
            throw new InvalidInvoice('Only an invoice is corrected.');
        }
        if (!str_starts_with($number->series(), InvoiceKind::Correction->prefix().'/')) {
            throw new InvalidInvoice('A correction is numbered in a series of corrections.');
        }
        if ([] === $returned) {
            throw new InvalidInvoice('A correction of a return has the returned lines.');
        }
        $grossAfter = $this->grossAfterReturn($returned, $corrections);
        $given = [];
        foreach ($after as $rate) {
            $given[$rate->rateBp] = $rate;
        }
        if (array_map(static fn (RateSummary $rate): int => $rate->gross, $given) != $grossAfter || \count($given) !== \count($after)) {
            throw new InvalidInvoice('The sums after a return are the gross that stays of each returned rate.');
        }
        $vatBefore = [];
        foreach ($this->ratesAfter($corrections) as $rate) {
            $vatBefore[$rate->rateBp] = $rate->vat;
        }
        $rates = [];
        foreach (InvoiceLine::grossByRate($returned) as $rateBp => $gross) {
            $vat = $given[$rateBp]->vat - $vatBefore[$rateBp];
            $rates[] = new RateSummary($rateBp, -$gross, -$gross - $vat, $vat);
        }
        if (self::sum($rates, 'gross') !== -$refund) {
            throw new InvalidInvoice('A correction of a return is minus its refund.');
        }

        return $this->correction(
            $id,
            $number,
            CorrectionKind::Return,
            self::RETURN_REASON,
            $buyer,
            array_map(static fn (InvoiceLine $line): InvoiceLine => $line->negated(), $returned),
            $rates,
            $issuedAt,
            $ksef,
        );
    }

    /**
     * The new invoice of the order after the correction to zero of this one: the same lines, sums and dates, to
     * another buyer.
     *
     * @throws InvalidInvoice when the number is not of a series of invoices or the buyer is removed
     */
    public function reissue(InvoiceId $id, InvoiceNumber $number, Buyer $buyer, \DateTimeImmutable $issuedAt, bool $ksef): self
    {
        if (!str_starts_with($number->series(), InvoiceKind::Vat->prefix().'/') || $buyer->isRemoved()) {
            throw new InvalidInvoice('A new invoice is numbered in a series of invoices, to a buyer with data.');
        }
        $invoice = new self($id, InvoiceKind::Vat, $number, $this->order, $this->seller, $buyer, $this->buyerEmail, $this->lines, $this->rates, $issuedAt, $this->saleDate, $this->paidAt, null, null, null, $ksef ? KsefStatus::Queued : KsefStatus::Off, 1);
        $invoice->events[] = new InvoiceIssued($id->toString(), $this->order->orderId, $issuedAt);

        return $invoice;
    }

    /**
     * Whether the buyer is the taxpayer of this invoice: the same NIP, or a person again.
     */
    public function isTaxpayer(Buyer $buyer): bool
    {
        return $this->buyer->nip === $buyer->nip;
    }

    /**
     * A document as stored; records no event.
     *
     * @param list<InvoiceLine> $lines
     * @param list<RateSummary> $rates
     */
    public static function reconstitute(
        InvoiceId $id,
        InvoiceKind $kind,
        InvoiceNumber $number,
        OrderReference $order,
        Seller $seller,
        Buyer $buyer,
        ?string $buyerEmail,
        array $lines,
        array $rates,
        \DateTimeImmutable $issuedAt,
        \DateTimeImmutable $saleDate,
        ?\DateTimeImmutable $paidAt,
        ?InvoiceId $correctedInvoiceId,
        ?CorrectionKind $correctionKind,
        ?string $correctionReason,
        KsefStatus $ksefStatus,
        int $version,
        ?KsefSubmission $ksef = null,
    ): self {
        return new self($id, $kind, $number, $order, $seller, $buyer, $buyerEmail, $lines, $rates, $issuedAt, $saleDate, $paidAt, $correctedInvoiceId, $correctionKind, $correctionReason, $ksefStatus, $version, $ksef);
    }

    /**
     * The document went to KSeF under the reference of the sending (docs/features/invoicing/spec.md, "KSeF").
     *
     * @throws KsefTransitionNotAllowed when the document is not queued
     */
    public function sentToKsef(string $reference): void
    {
        $this->assertKsef(KsefStatus::Queued);
        $this->moveKsef(KsefStatus::Pending, KsefSubmission::sent($reference));
    }

    /**
     * @throws KsefTransitionNotAllowed when the document is not waiting for the answer of KSeF
     */
    public function acceptedInKsef(KsefNumber $number, \DateTimeImmutable $acceptedAt): void
    {
        $this->assertKsef(KsefStatus::Pending);
        \assert(null !== $this->ksef);
        $this->moveKsef(KsefStatus::Accepted, $this->ksef->accepted($number, $acceptedAt));
    }

    /**
     * @throws KsefTransitionNotAllowed when the document is not waiting for the answer of KSeF
     */
    public function rejectedInKsef(KsefRejection $rejection): void
    {
        $this->assertKsef(KsefStatus::Pending);
        \assert(null !== $this->ksef);
        $this->moveKsef(KsefStatus::Rejected, $this->ksef->rejected($rejection));
    }

    /**
     * A rejected document goes to the queue again, without the answer to its former sending.
     *
     * @throws KsefTransitionNotAllowed when the document is not rejected
     */
    public function retryInKsef(): void
    {
        $this->assertKsef(KsefStatus::Rejected);
        $this->moveKsef(KsefStatus::Queued, null);
    }

    /**
     * A correction waiting for the KSeF number of the invoice it corrects goes to the queue once that invoice is
     * accepted; whether it moved.
     */
    public function queueAfter(self $corrected): bool
    {
        if (KsefStatus::Waiting !== $this->ksefStatus
            || null === $this->correctedInvoiceId
            || !$this->correctedInvoiceId->equals($corrected->id)
            || KsefStatus::Accepted !== $corrected->ksefStatus) {
            return false;
        }
        $this->moveKsef(KsefStatus::Queued, null);

        return true;
    }

    public function ksef(): ?KsefSubmission
    {
        return $this->ksef;
    }

    /**
     * @return list<DomainEvent>
     */
    public function releaseEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    public function id(): InvoiceId
    {
        return $this->id;
    }

    public function kind(): InvoiceKind
    {
        return $this->kind;
    }

    public function number(): InvoiceNumber
    {
        return $this->number;
    }

    public function order(): OrderReference
    {
        return $this->order;
    }

    public function seller(): Seller
    {
        return $this->seller;
    }

    public function buyer(): Buyer
    {
        return $this->buyer;
    }

    public function buyerEmail(): ?string
    {
        return $this->buyerEmail;
    }

    public function personalDataRemoved(): bool
    {
        return $this->buyer->isRemoved();
    }

    /**
     * @return list<InvoiceLine>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    /**
     * @return list<RateSummary>
     */
    public function rates(): array
    {
        return $this->rates;
    }

    public function totalGross(): int
    {
        return self::sum($this->rates, 'gross');
    }

    public function totalNet(): int
    {
        return self::sum($this->rates, 'net');
    }

    public function totalVat(): int
    {
        return self::sum($this->rates, 'vat');
    }

    public function issuedAt(): \DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function saleDate(): \DateTimeImmutable
    {
        return $this->saleDate;
    }

    public function paidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function correctedInvoiceId(): ?InvoiceId
    {
        return $this->correctedInvoiceId;
    }

    public function correctionKind(): ?CorrectionKind
    {
        return $this->correctionKind;
    }

    public function correctionReason(): ?string
    {
        return $this->correctionReason;
    }

    public function ksefStatus(): KsefStatus
    {
        return $this->ksefStatus;
    }

    public function version(): int
    {
        return $this->version;
    }

    /**
     * @throws KsefTransitionNotAllowed
     */
    private function assertKsef(KsefStatus $from): void
    {
        if ($from !== $this->ksefStatus) {
            throw new KsefTransitionNotAllowed();
        }
    }

    private function moveKsef(KsefStatus $status, ?KsefSubmission $ksef): void
    {
        $this->ksefStatus = $status;
        $this->ksef = $ksef;
        ++$this->version;
    }

    /**
     * @throws InvalidInvoice
     */
    private function assertCorrectable(InvoiceNumber $number, Buyer $buyer): void
    {
        if (InvoiceKind::Vat !== $this->kind) {
            throw new InvalidInvoice('Only an invoice is corrected.');
        }
        if (!str_starts_with($number->series(), InvoiceKind::Correction->prefix().'/')) {
            throw new InvalidInvoice('A correction is numbered in a series of corrections.');
        }
        if ($this->buyer->isRemoved() || $buyer->isRemoved()) {
            throw new InvalidInvoice('The data of a removed buyer are not corrected.');
        }
    }

    /**
     * The sums of the rates of this invoice with the corrections of its earlier returns.
     *
     * @param list<self> $corrections
     *
     * @return list<RateSummary>
     *
     * @throws InvalidInvoice when a correction is not of a return of this invoice or has a rate it does not have
     */
    private function ratesAfter(array $corrections): array
    {
        $rates = [];
        foreach ($this->rates as $rate) {
            $rates[$rate->rateBp] = $rate;
        }
        foreach ($corrections as $correction) {
            if (CorrectionKind::Return !== $correction->correctionKind || null === $correction->correctedInvoiceId || !$correction->correctedInvoiceId->equals($this->id)) {
                throw new InvalidInvoice('Only the corrections of the returns of this invoice come before a return.');
            }
            foreach ($correction->rates as $rate) {
                $sum = $rates[$rate->rateBp] ?? throw new InvalidInvoice('A correction of a return has the rates of its invoice.');
                $rates[$rate->rateBp] = new RateSummary($rate->rateBp, $sum->gross + $rate->gross, $sum->net + $rate->net, $sum->vat + $rate->vat);
            }
        }

        return array_values($rates);
    }

    /**
     * A correction of this invoice; a correction in KSeF waits for the KSeF number of the invoice it corrects, and
     * a correction of an invoice that never went to KSeF does not go there either.
     *
     * @param list<InvoiceLine> $lines
     * @param list<RateSummary> $rates
     */
    private function correction(InvoiceId $id, InvoiceNumber $number, CorrectionKind $kind, string $reason, Buyer $buyer, array $lines, array $rates, \DateTimeImmutable $issuedAt, bool $ksef): self
    {
        $status = match (true) {
            !$ksef, KsefStatus::Off === $this->ksefStatus => KsefStatus::Off,
            KsefStatus::Accepted === $this->ksefStatus => KsefStatus::Queued,
            default => KsefStatus::Waiting,
        };
        $correction = new self($id, InvoiceKind::Correction, $number, $this->order, $this->seller, $buyer, $this->buyerEmail, $lines, $rates, $issuedAt, $this->saleDate, $this->paidAt, $this->id, $kind, $reason, $status, 1);
        $correction->events[] = new InvoiceIssued($id->toString(), $this->order->orderId, $issuedAt);
        ++$this->version;

        return $correction;
    }

    /**
     * @param list<InvoiceLine> $lines
     * @param list<RateSummary> $rates
     *
     * @throws InvalidInvoice
     */
    private static function assertSummed(array $lines, array $rates): void
    {
        $expected = InvoiceLine::grossByRate($lines);
        $given = [];
        foreach ($rates as $rate) {
            if (isset($given[$rate->rateBp])) {
                throw new InvalidInvoice('A rate has one sum.');
            }
            $given[$rate->rateBp] = $rate->gross;
        }
        ksort($expected);
        ksort($given);
        if ($expected !== $given) {
            throw new InvalidInvoice('The sums by rate are the gross of the lines of each rate.');
        }
    }

    /**
     * @param list<RateSummary>   $rates
     * @param 'gross'|'net'|'vat' $part
     */
    private static function sum(array $rates, string $part): int
    {
        return array_sum(array_map(static fn (RateSummary $rate): int => $rate->{$part}, $rates));
    }

    private static function dayInWarsaw(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        $zone = new \DateTimeZone(self::TIME_ZONE);

        return new \DateTimeImmutable($moment->setTimezone($zone)->format('Y-m-d'), $zone);
    }
}
