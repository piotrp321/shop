<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\ComplaintAnswerDeadline;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderTransitionNotAllowed;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\StaffActor;

/**
 * A return or complaint request in the panel with its order: the requested lines (the pieces ordered, returned and
 * requested), the refund of every requested piece as the return would count it now (Order::returnRefund(); null once
 * decided or when the order allows no such return any more), the decision and its staff member, the return it made.
 * Amounts are in grosze.
 */
final readonly class BackofficeReturnRequestView
{
    /**
     * @param list<BackofficeReturnRequestLineView> $lines in the order of the lines of the order
     */
    public function __construct(
        public string $id,
        public string $number,
        public int $sequence,
        public int $version,
        public string $orderId,
        public string $orderNumber,
        public string $orderStatus,
        public string $kind,
        public ?string $reason,
        public ?string $description,
        public array $lines,
        public string $status,
        public \DateTimeImmutable $submittedAt,
        public ?\DateTimeImmutable $decidedAt,
        public ?StaffActor $decidedBy,
        public ?string $rejectionReason,
        public ?string $returnId,
        public ?int $quoteAmount,
        public string $currency,
        public bool $open,
        /** The last day to answer a complaint (ComplaintAnswerDeadline); null for a withdrawal. */
        public ?\DateTimeImmutable $answerDueOn = null,
        /** A complaint waiting past the term of its answer at the moment of the read. */
        public bool $answerOverdue = false,
    ) {
    }

    public static function of(Order $order, ReturnRequest $request, \DateTimeImmutable $now): self
    {
        $quantities = $request->quantities();
        $lines = [];
        foreach ($order->lines() as $line) {
            $variantId = $line->variantId()->toString();
            if (\array_key_exists($variantId, $quantities)) {
                $lines[] = new BackofficeReturnRequestLineView($variantId, $line->productName(), $line->variantLabel(), $line->quantity(), $order->returnedQuantityOf($line->variantId()), $quantities[$variantId]);
            }
        }
        $quote = null;
        if ($request->isOpen()) {
            try {
                $quote = $order->returnRefund($request->acceptedQuantities(null))->amount();
            } catch (OrderTransitionNotAllowed|InvalidReturnQuantities) {
                // A return of the order registered meanwhile left no room for these pieces: acceptance fails, rejection does not.
            }
        }
        $orderNumber = $order->number()->toString();

        return new self(
            $request->id()->toString(),
            ReturnRequestView::number($orderNumber, $request->sequence()),
            $request->sequence(),
            $request->version(),
            $order->id()->toString(),
            $orderNumber,
            $order->status()->value,
            $request->kind()->value,
            $request->reason()?->value,
            $request->description(),
            $lines,
            $request->status()->value,
            $request->submittedAt(),
            $request->decidedAt(),
            $request->decidedBy(),
            $request->rejectionReason(),
            $request->returnId()?->toString(),
            $quote,
            $order->totals()->currency()->value,
            $request->isOpen(),
            ComplaintAnswerDeadline::lastDayOf($request->kind(), $request->submittedAt()),
            ComplaintAnswerDeadline::isOverdue($request->kind(), $request->status(), $request->submittedAt(), $now),
        );
    }
}
