<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\OrderAccess;

/**
 * A customer or a guest submits a return or complaint request of their order (docs/features/post-sale/spec.md) with
 * the Idempotency-Key of the request as it came (checked by the handler) and the fields as they came.
 */
final readonly class SubmitReturnRequest
{
    /**
     * @param list<ReturnLine> $lines
     */
    public function __construct(
        public string $orderId,
        public OrderAccess $access,
        public string $idempotencyKey,
        public string $kind,
        public ?string $reason,
        public ?string $description,
        public array $lines,
    ) {
    }
}
