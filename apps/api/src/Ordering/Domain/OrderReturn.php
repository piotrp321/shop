<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * One return of an order (docs/features/post-sale/spec.md, D2): the pieces of its lines that came back with it, who
 * registered it, when and with which note, the refund it made due, and the goods of it put back on the stock, once.
 * The request of the customer it accepted, if it came from one. An order has any number of returns; their pieces add up
 * to at most the ordered ones.
 */
final readonly class OrderReturn
{
    /**
     * @param array<string, int> $quantities the returned pieces by variant id, of the lines that returned any, in the
     *                                       order of the lines
     */
    private function __construct(
        private OrderReturnId $id,
        private int $sequence,
        private \DateTimeImmutable $registeredAt,
        private StaffActor $staff,
        private string $note,
        private array $quantities,
        private Refund $refund,
        private ?ReturnRestock $restock,
        private ?string $requestId,
    ) {
    }

    /**
     * @param array<string, int> $quantities
     */
    public static function register(OrderReturnId $id, int $sequence, \DateTimeImmutable $registeredAt, StaffActor $staff, string $note, array $quantities, Refund $refund, ?string $requestId): self
    {
        return new self($id, $sequence, $registeredAt, $staff, $note, $quantities, $refund, null, $requestId);
    }

    /**
     * The return as stored.
     *
     * @param array<string, int> $quantities
     */
    public static function stored(OrderReturnId $id, int $sequence, \DateTimeImmutable $registeredAt, StaffActor $staff, string $note, array $quantities, Refund $refund, ?ReturnRestock $restock, ?string $requestId): self
    {
        return new self($id, $sequence, $registeredAt, $staff, $note, $quantities, $refund, $restock, $requestId);
    }

    public function withRefund(Refund $refund): self
    {
        return new self($this->id, $this->sequence, $this->registeredAt, $this->staff, $this->note, $this->quantities, $refund, $this->restock, $this->requestId);
    }

    public function withRestock(ReturnRestock $restock): self
    {
        return new self($this->id, $this->sequence, $this->registeredAt, $this->staff, $this->note, $this->quantities, $this->refund, $restock, $this->requestId);
    }

    public function id(): OrderReturnId
    {
        return $this->id;
    }

    /**
     * The position of the return in its order, from 1.
     */
    public function sequence(): int
    {
        return $this->sequence;
    }

    public function registeredAt(): \DateTimeImmutable
    {
        return $this->registeredAt;
    }

    public function staff(): StaffActor
    {
        return $this->staff;
    }

    public function note(): string
    {
        return $this->note;
    }

    /**
     * @return array<string, int> the returned pieces by variant id, only of the lines that returned any
     */
    public function quantities(): array
    {
        return $this->quantities;
    }

    public function quantityOf(VariantId $variantId): int
    {
        return $this->quantities[$variantId->toString()] ?? 0;
    }

    public function refund(): Refund
    {
        return $this->refund;
    }

    public function restock(): ?ReturnRestock
    {
        return $this->restock;
    }

    /**
     * The id of the request of the customer this return accepted; null for a return staff registered directly.
     */
    public function requestId(): ?string
    {
        return $this->requestId;
    }
}
