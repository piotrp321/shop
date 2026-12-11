<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\ReturnRequestModifiedConcurrently;
use App\Ordering\Domain\ReturnRequestNotFound;
use App\Ordering\Domain\ReturnRequestRepository;

/**
 * The first step of a decision of staff on a request: the lock of its order (the order of locks of every command on
 * the order), then of the request, and the version the staff member saw compared with the one read under the lock. A
 * repeated decision with the same version is therefore a conflict too.
 */
final class ReturnRequestLock
{
    /**
     * @return array{Order, ReturnRequest}
     *
     * @throws ReturnRequestNotFound             also for an id that is no UUID
     * @throws ReturnRequestModifiedConcurrently
     */
    public static function lock(OrderRepository $orders, ReturnRequestRepository $requests, string $requestId, int $expectedVersion): array
    {
        try {
            $id = ReturnRequestId::fromString($requestId);
        } catch (\InvalidArgumentException) {
            throw new ReturnRequestNotFound();
        }
        $order = $orders->lock($requests->get($id)->orderId());
        $request = $requests->lock($id);
        if ($request->version() !== $expectedVersion) {
            throw new ReturnRequestModifiedConcurrently();
        }

        return [$order, $request];
    }
}
