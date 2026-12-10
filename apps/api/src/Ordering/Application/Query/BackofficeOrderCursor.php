<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\ListedOrder;
use App\Shared\Domain\CursorText;

/**
 * The position after an order in a sort of the order list of the panel: (placed_at, id) in either direction,
 * (total_gross, id) in either direction, or (pending_refund_due_at, id) nearest first for the pending refunds. Handed out as
 * opaque text (CursorText) of a JSON object `{"s": the key of the sort, "v": moment in microseconds or amount, "i": id}`;
 * a cursor of one sort is no cursor of another. The history of a customer pages by placement, newest first, with the
 * same cursor.
 */
final readonly class BackofficeOrderCursor
{
    /**
     * @param \DateTimeImmutable|int $value the moment of placement or of the refund due date, or the amount in grosze
     */
    private function __construct(
        public BackofficeOrderSort $sort,
        public \DateTimeImmutable|int $value,
        public string $id,
    ) {
    }

    /**
     * @throws \LogicException the order has no refund to sort by
     */
    public static function after(ListedOrder $order, BackofficeOrderSort $sort): self
    {
        $value = match ($sort) {
            BackofficeOrderSort::RefundDueDate => $order->pendingRefundDueAt ?? throw new \LogicException('A pending refund has a due date.'),
            BackofficeOrderSort::TotalDescending, BackofficeOrderSort::TotalAscending => $order->totalGross,
            BackofficeOrderSort::PlacedDescending, BackofficeOrderSort::PlacedAscending => $order->placedAt,
        };

        return new self($sort, $value, $order->orderId);
    }

    /**
     * The position after an order in the sort by placement, newest first, which the history of a customer shares with
     * the list of the panel.
     */
    public static function placedAfter(\DateTimeImmutable $placedAt, string $orderId): self
    {
        return new self(BackofficeOrderSort::PlacedDescending, $placedAt, $orderId);
    }

    /**
     * @throws InvalidBackofficeOrderCursor also for a cursor of another sort
     */
    public static function decode(string $text, BackofficeOrderSort $sort): self
    {
        $data = CursorText::decode($text, ['s', 'v', 'i']) ?? throw new InvalidBackofficeOrderCursor();
        if ($sort->value !== $data['s'] || !CursorText::isUuid($data['i'])) {
            throw new InvalidBackofficeOrderCursor();
        }
        $value = $sort->byTotal()
            // An amount of grosze is a whole, non-negative number of a JSON number (a text or a fraction is no amount).
            ? (\is_int($data['v']) && $data['v'] >= 0 ? $data['v'] : null)
            : CursorText::decodeMoment($data['v'], CursorText::MICROSECONDS);

        return new self($sort, $value ?? throw new InvalidBackofficeOrderCursor(), $data['i']);
    }

    public function encode(): string
    {
        $data = [
            's' => $this->sort->value,
            'v' => $this->value instanceof \DateTimeImmutable ? CursorText::moment($this->value, CursorText::MICROSECONDS) : $this->value,
            'i' => $this->id,
        ];

        return CursorText::encode($data);
    }
}
