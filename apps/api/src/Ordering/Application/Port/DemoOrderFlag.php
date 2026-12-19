<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The `demo` flag of an order (docs/features/demo-data/spec.md, "Flaga `demo`"): only the generator and the traffic
 * simulator set it (docs/features/demo-traffic/spec.md, D3), never an HTTP API. The aggregate does not know it.
 */
interface DemoOrderFlag
{
    /**
     * Marks the order as demo data; an unknown order or one marked already is left as it is.
     *
     * @param string $orderId a UUID
     */
    public function mark(string $orderId): void;

    /**
     * Marks the return request as demo data, so the retention keeps its description like the ones of the generator;
     * only the request the simulator submitted, never another request of the same order.
     *
     * @param string $requestId a UUID
     */
    public function markReturnRequest(string $requestId): void;
}
