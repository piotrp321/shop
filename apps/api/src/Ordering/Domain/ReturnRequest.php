<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Text;

/**
 * A request of a customer or a guest to return pieces of a delivered order (a withdrawal) or a complaint about them
 * (docs/features/post-sale/spec.md). Submitted by the customer within ReturnRequestWindow for the pieces still free
 * (ordered, minus returned, minus those in the other open requests of the order), then accepted by staff (a return of
 * the order, Order::registerReturn()) or rejected with a reason; the decision is final. An aggregate of its own, written
 * under the lock of its order (the order first, then the request), with optimistic locking of the decision.
 */
final class ReturnRequest
{
    public const int DESCRIPTION_MAX_LENGTH = 2000;
    public const int COMPLAINT_DESCRIPTION_MIN_LENGTH = 10;
    /** The characters of the forbidden ones of Text that a description of several lines allows. */
    public const string DESCRIPTION_ALLOWED = "\n";

    /** @var list<DomainEvent> */
    private array $events = [];

    /**
     * @param array<string, int> $quantities the requested pieces by variant id, in the order of the lines of the order
     */
    private function __construct(
        private readonly ReturnRequestId $id,
        private readonly OrderId $orderId,
        private readonly int $sequence,
        private readonly ReturnRequestKind $kind,
        private readonly ?ReturnRequestReason $reason,
        private readonly ?string $description,
        private readonly array $quantities,
        private ReturnRequestStatus $status,
        private readonly \DateTimeImmutable $submittedAt,
        private ?\DateTimeImmutable $decidedAt,
        private ?StaffActor $decidedBy,
        private ?string $rejectionReason,
        private ?OrderReturnId $returnId,
        private readonly IdempotencyKey $idempotencyKey,
        private readonly string $fingerprint,
        private readonly int $version,
    ) {
    }

    /**
     * A customer submits a request for the order they reached (the caller checked the access): the order is delivered
     * and the window of the kind is open, the reason belongs to the kind (required for a complaint), the description
     * follows the rule of texts with its lines kept (required, at least 10 characters, for a complaint), and every
     * line is a variant of the order at most once with 1 to its free pieces. Records ReturnRequestSubmitted.
     *
     * @param list<self>             $requestsOfTheOrder every request of the order, read under its lock
     * @param list<ReturnedQuantity> $lines
     * @param string                 $fingerprint        fingerprintOf() the request as it came
     *
     * @throws ReturnRequestWindowClosed
     * @throws InvalidOrderInput
     * @throws InvalidReturnQuantities
     */
    public static function submit(ReturnRequestId $id, Order $order, array $requestsOfTheOrder, string $kind, ?string $reason, ?string $description, array $lines, IdempotencyKey $key, string $fingerprint, \DateTimeImmutable $now): self
    {
        $theKind = ReturnRequestKind::tryFrom($kind) ?? throw InvalidOrderInput::returnRequestKind();
        $window = ReturnRequestWindow::of($order) ?? throw ReturnRequestWindowClosed::notDelivered();
        if (!$window->allows($theKind, $now)) {
            throw ReturnRequestWindowClosed::over($theKind);
        }
        $theReason = self::reasonOf($theKind, $reason);
        $theDescription = self::descriptionOf($theKind, $description);
        $quantities = self::requested($order, $requestsOfTheOrder, $lines);

        $request = new self($id, $order->id(), \count($requestsOfTheOrder) + 1, $theKind, $theReason, $theDescription, $quantities, ReturnRequestStatus::Submitted, $now, null, null, null, null, $key, $fingerprint, 1);
        $request->events[] = new ReturnRequestSubmitted($order->id()->toString(), $id->toString(), $now);

        return $request;
    }

    /**
     * The request as stored, without events.
     *
     * @param array<string, int> $quantities
     */
    public static function reconstitute(ReturnRequestId $id, OrderId $orderId, int $sequence, ReturnRequestKind $kind, ?ReturnRequestReason $reason, ?string $description, array $quantities, ReturnRequestStatus $status, \DateTimeImmutable $submittedAt, ?\DateTimeImmutable $decidedAt, ?StaffActor $decidedBy, ?string $rejectionReason, ?OrderReturnId $returnId, IdempotencyKey $idempotencyKey, string $fingerprint, int $version): self
    {
        return new self($id, $orderId, $sequence, $kind, $reason, $description, $quantities, $status, $submittedAt, $decidedAt, $decidedBy, $rejectionReason, $returnId, $idempotencyKey, $fingerprint, $version);
    }

    /**
     * What tells a repeated request from another one with the same Idempotency-Key of the order: SHA-256 of its fields
     * as they came (the variants in lower case).
     *
     * @param list<ReturnedQuantity> $lines
     */
    public static function fingerprintOf(string $kind, ?string $reason, ?string $description, array $lines): string
    {
        $fields = [$kind, $reason, $description, array_map(static fn (ReturnedQuantity $line): array => [$line->variantId->toString(), $line->quantity], $lines)];

        return hash('sha256', json_encode($fields, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * The pieces of a variant a customer may still request: ordered, minus returned, minus those in open requests.
     *
     * @param list<self> $requestsOfTheOrder
     */
    public static function freeQuantityOf(Order $order, array $requestsOfTheOrder, VariantId $variantId): int
    {
        $pieces = $order->returnableQuantityOf($variantId);
        foreach ($requestsOfTheOrder as $request) {
            if ($request->isOpen()) {
                $pieces -= $request->quantities[$variantId->toString()] ?? 0;
            }
        }

        return max(0, $pieces);
    }

    /**
     * The same content as the request that used the key first.
     */
    public function isRepeatedBy(string $fingerprint): bool
    {
        return hash_equals($this->fingerprint, $fingerprint);
    }

    /**
     * The quantities a staff member accepts: the given pieces of the requested lines (0 to the requested ones; a line
     * left out or of 0 keeps none), or every requested piece without $lines; at least one piece in all.
     *
     * @param list<ReturnedQuantity>|null $lines
     *
     * @return list<ReturnedQuantity>
     *
     * @throws InvalidReturnQuantities
     */
    public function acceptedQuantities(?array $lines): array
    {
        if (null === $lines) {
            return array_map(static fn (string $variantId, int $quantity): ReturnedQuantity => new ReturnedQuantity(VariantId::fromString($variantId), $quantity), array_keys($this->quantities), array_values($this->quantities));
        }
        $given = [];
        foreach ($lines as $index => $line) {
            $variantId = $line->variantId->toString();
            if (!\array_key_exists($variantId, $this->quantities)) {
                throw InvalidReturnQuantities::unknownVariant($index);
            }
            if (\array_key_exists($variantId, $given)) {
                throw InvalidReturnQuantities::repeatedVariant($index);
            }
            if ($line->quantity < 0 || $line->quantity > $this->quantities[$variantId]) {
                throw InvalidReturnQuantities::overRequested($index);
            }
            $given[$variantId] = $line->quantity;
        }
        if ([] === array_filter($given)) {
            throw InvalidReturnQuantities::nothingReturned();
        }

        // The lines as given, those of 0 too (the return keeps none of them), so an error of the return names the line
        // of the staff member.
        return $lines;
    }

    /**
     * A return registered in the panel takes no piece of an open request: those come back by the acceptance of their
     * request (or stay with the customer by its rejection). The errors of the order (a status without a return, pieces
     * beyond the returnable ones) are left to the order, which tells them.
     *
     * @param list<self>                  $requestsOfTheOrder
     * @param list<ReturnedQuantity>|null $quantities         null for every piece still to return
     *
     * @throws InvalidReturnQuantities
     */
    public static function assertNotRequested(Order $order, array $requestsOfTheOrder, ?array $quantities): void
    {
        if (!$order->status()->allowsStaff(StaffTransition::Return)) {
            return;
        }
        $pieces = null === $quantities
            ? array_map(static fn (OrderLine $line): ReturnedQuantity => new ReturnedQuantity($line->variantId(), $order->returnableQuantityOf($line->variantId())), $order->lines())
            : $quantities;
        foreach ($pieces as $index => $quantity) {
            if ($quantity->quantity <= $order->returnableQuantityOf($quantity->variantId) && $quantity->quantity > self::freeQuantityOf($order, $requestsOfTheOrder, $quantity->variantId)) {
                throw InvalidReturnQuantities::inOpenRequest(null === $quantities ? null : $index);
            }
        }
    }

    /**
     * A staff member accepted the request with the return of the order it made.
     *
     * @throws ReturnRequestAlreadyDecided
     */
    public function accept(StaffActor $staff, OrderReturnId $returnId, \DateTimeImmutable $now): void
    {
        $this->assertSubmitted();
        $this->status = ReturnRequestStatus::Accepted;
        $this->decidedAt = $now;
        $this->decidedBy = $staff;
        $this->returnId = $returnId;
    }

    /**
     * A staff member rejected the request with a reason the customer reads: one line, 1 to 500 characters once trimmed
     * (the rule of StaffNote). Records ReturnRequestRejected.
     *
     * @throws ReturnRequestAlreadyDecided
     * @throws InvalidOrderInput
     */
    public function reject(StaffActor $staff, ?string $reason, \DateTimeImmutable $now): void
    {
        $this->assertSubmitted();
        $this->rejectionReason = self::rejectionReasonOf($reason);
        $this->status = ReturnRequestStatus::Rejected;
        $this->decidedAt = $now;
        $this->decidedBy = $staff;
        $this->events[] = new ReturnRequestRejected($this->orderId->toString(), $this->id->toString(), $now);
    }

    /**
     * @return list<DomainEvent>
     */
    public function pullEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    public function id(): ReturnRequestId
    {
        return $this->id;
    }

    public function orderId(): OrderId
    {
        return $this->orderId;
    }

    /**
     * The position of the request among the requests of its order, from 1 (`R-100001/2`).
     */
    public function sequence(): int
    {
        return $this->sequence;
    }

    public function kind(): ReturnRequestKind
    {
        return $this->kind;
    }

    public function reason(): ?ReturnRequestReason
    {
        return $this->reason;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /**
     * @return array<string, int> the requested pieces by variant id
     */
    public function quantities(): array
    {
        return $this->quantities;
    }

    public function status(): ReturnRequestStatus
    {
        return $this->status;
    }

    public function isOpen(): bool
    {
        return ReturnRequestStatus::Submitted === $this->status;
    }

    public function submittedAt(): \DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function decidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function decidedBy(): ?StaffActor
    {
        return $this->decidedBy;
    }

    public function rejectionReason(): ?string
    {
        return $this->rejectionReason;
    }

    public function returnId(): ?OrderReturnId
    {
        return $this->returnId;
    }

    public function idempotencyKey(): IdempotencyKey
    {
        return $this->idempotencyKey;
    }

    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    /**
     * The version the request was read at (1 for a new one).
     */
    public function version(): int
    {
        return $this->version;
    }

    /**
     * @throws ReturnRequestAlreadyDecided
     */
    private function assertSubmitted(): void
    {
        if (ReturnRequestStatus::Submitted !== $this->status) {
            throw new ReturnRequestAlreadyDecided();
        }
    }

    /**
     * @throws InvalidOrderInput
     */
    private static function reasonOf(ReturnRequestKind $kind, ?string $reason): ?ReturnRequestReason
    {
        if (null === $reason) {
            return ReturnRequestKind::Complaint === $kind ? throw InvalidOrderInput::complaintReasonMissing() : null;
        }
        $theReason = ReturnRequestReason::tryFrom($reason);
        if (null === $theReason || !$theReason->belongsTo($kind)) {
            throw InvalidOrderInput::returnRequestReason();
        }

        return $theReason;
    }

    /**
     * @throws InvalidOrderInput
     */
    private static function descriptionOf(ReturnRequestKind $kind, ?string $description): ?string
    {
        if (null !== $description && Text::hasForbiddenCharacters($description, self::DESCRIPTION_ALLOWED)) {
            throw InvalidOrderInput::returnRequestDescriptionCharacters();
        }
        $trimmed = null === $description ? '' : Text::normalize($description);
        if (ReturnRequestKind::Complaint === $kind && Text::length($trimmed) < self::COMPLAINT_DESCRIPTION_MIN_LENGTH) {
            throw InvalidOrderInput::complaintDescriptionTooShort();
        }
        if (Text::length($trimmed) > self::DESCRIPTION_MAX_LENGTH) {
            throw InvalidOrderInput::returnRequestDescriptionTooLong();
        }

        return '' === $trimmed ? null : $trimmed;
    }

    /**
     * @throws InvalidOrderInput
     */
    private static function rejectionReasonOf(?string $reason): string
    {
        if (null !== $reason && Text::hasForbiddenCharacters($reason)) {
            throw InvalidOrderInput::rejectionReasonCharacters();
        }
        $trimmed = null === $reason ? '' : Text::normalize($reason);
        if ('' === $trimmed) {
            throw InvalidOrderInput::rejectionReasonMissing();
        }
        if (Text::length($trimmed) > StaffNote::MAX_LENGTH) {
            throw InvalidOrderInput::rejectionReasonTooLong();
        }

        return $trimmed;
    }

    /**
     * The requested pieces by variant id in the order of the lines of the order.
     *
     * @param list<self>             $requestsOfTheOrder
     * @param list<ReturnedQuantity> $lines
     *
     * @return array<string, int>
     *
     * @throws InvalidReturnQuantities
     */
    private static function requested(Order $order, array $requestsOfTheOrder, array $lines): array
    {
        $free = [];
        foreach ($order->lines() as $line) {
            $free[$line->variantId()->toString()] = self::freeQuantityOf($order, $requestsOfTheOrder, $line->variantId());
        }
        $given = [];
        foreach ($lines as $index => $line) {
            $variantId = $line->variantId->toString();
            if (!\array_key_exists($variantId, $free)) {
                throw InvalidReturnQuantities::unknownVariant($index);
            }
            if (\array_key_exists($variantId, $given)) {
                throw InvalidReturnQuantities::repeatedVariant($index);
            }
            if ($line->quantity < 1 || $line->quantity > $free[$variantId]) {
                throw InvalidReturnQuantities::requestedQuantity($index);
            }
            $given[$variantId] = $line->quantity;
        }
        if ([] === $given) {
            throw InvalidReturnQuantities::nothingRequested();
        }
        $requested = [];
        foreach (array_keys($free) as $variantId) {
            if (\array_key_exists($variantId, $given)) {
                $requested[$variantId] = $given[$variantId];
            }
        }

        return $requested;
    }
}
