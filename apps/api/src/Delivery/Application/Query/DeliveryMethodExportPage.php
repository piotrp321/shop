<?php

declare(strict_types=1);

namespace App\Delivery\Application\Query;

/**
 * A page of the export of the delivery methods: its methods as the panel shows them, the cursor after them (the cursor it
 * was read after when it is empty) and whether the methods ended.
 */
final readonly class DeliveryMethodExportPage
{
    /**
     * @param list<DeliveryMethodView> $items
     * @param array<string, mixed>     $cursor
     */
    public function __construct(
        public array $items,
        public array $cursor,
        public bool $ended,
    ) {
    }
}
