<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * The return and complaint requests, written in the transaction of the command that changes them, always under the
 * lock of their order (OrderRepository::lock()), which serialises the requests of one order. Requests are kept for
 * ever (their descriptions of real orders are cleared by the retention of personal data).
 */
interface ReturnRequestRepository
{
    public function add(ReturnRequest $request): void;

    /**
     * Stores the decision of a request got from get() or lock(), if the stored version is still the one it was read at.
     *
     * @throws ReturnRequestModifiedConcurrently
     */
    public function save(ReturnRequest $request): void;

    /**
     * @throws ReturnRequestNotFound
     */
    public function get(ReturnRequestId $id): ReturnRequest;

    /**
     * Locks the request for the rest of the transaction and reads it under the lock (as committed by others). Lock its
     * order first.
     *
     * @throws ReturnRequestNotFound
     */
    public function lock(ReturnRequestId $id): ReturnRequest;

    /**
     * Every request of the order, by their sequence, read from the database.
     *
     * @return list<ReturnRequest>
     */
    public function ofOrder(OrderId $orderId): array;
}
