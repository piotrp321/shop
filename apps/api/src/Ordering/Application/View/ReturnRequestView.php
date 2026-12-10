<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\ReturnRequest;

/**
 * A return or complaint request as its customer sees it: no data of staff. `number` is the number of the order with
 * the sequence of the request (`R-100001/2`).
 */
final readonly class ReturnRequestView
{
    /**
     * @param array<string, int> $quantities the requested pieces by variant id, in the order of the lines
     */
    public function __construct(
        public string $id,
        public string $orderId,
        public string $number,
        public int $sequence,
        public string $kind,
        public ?string $reason,
        public ?string $description,
        public array $quantities,
        public string $status,
        public \DateTimeImmutable $submittedAt,
        public ?\DateTimeImmutable $decidedAt,
        public ?string $rejectionReason,
    ) {
    }

    public static function of(ReturnRequest $request, string $orderNumber): self
    {
        return new self(
            $request->id()->toString(),
            $request->orderId()->toString(),
            self::number($orderNumber, $request->sequence()),
            $request->sequence(),
            $request->kind()->value,
            $request->reason()?->value,
            $request->description(),
            $request->quantities(),
            $request->status()->value,
            $request->submittedAt(),
            $request->decidedAt(),
            $request->rejectionReason(),
        );
    }

    public static function number(string $orderNumber, int $sequence): string
    {
        return $orderNumber.'/'.$sequence;
    }
}
