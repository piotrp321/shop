<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering;

use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\ReturnRequestNotFound;
use App\Ordering\Domain\ReturnRequestRepository;

/**
 * Return and complaint requests by id, in memory (a unit test of a handler that only reads them).
 */
final class InMemoryReturnRequests implements ReturnRequestRepository
{
    /** @var array<string, ReturnRequest> */
    private array $requests = [];

    public function add(ReturnRequest $request): void
    {
        $this->requests[$request->id()->toString()] = $request;
    }

    public function save(ReturnRequest $request): void
    {
        $this->requests[$request->id()->toString()] = $request;
    }

    public function get(ReturnRequestId $id): ReturnRequest
    {
        return $this->requests[$id->toString()] ?? throw new ReturnRequestNotFound();
    }

    public function lock(ReturnRequestId $id): ReturnRequest
    {
        return $this->get($id);
    }

    public function ofOrder(OrderId $orderId): array
    {
        $requests = array_values(array_filter($this->requests, static fn (ReturnRequest $request): bool => $request->orderId()->equals($orderId)));
        usort($requests, static fn (ReturnRequest $left, ReturnRequest $right): int => $left->sequence() <=> $right->sequence());

        return $requests;
    }
}
