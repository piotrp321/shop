<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Concurrency;

use App\Ordering\Application\Port\BackofficeCustomerReader;
use App\Ordering\Application\Port\CustomerSummary;
use App\Ordering\Application\Query\BackofficeCustomerCursor;
use App\Ordering\Application\Query\BackofficeCustomerSort;
use App\Shared\Domain\BoundedCount;

/**
 * The customer list of the panel with a search phrase reads its page and its counter in a panel place of the pod
 * (docs/features/overload-protection/spec.md, R4), and so does a page of its export with a phrase; the list without a
 * phrase and the card of a customer have no limit.
 */
final readonly class SlottedBackofficeCustomerReader implements BackofficeCustomerReader
{
    public function __construct(private BackofficeCustomerReader $inner, private PanelQuerySlots $places)
    {
    }

    public function page(?string $fragment, BackofficeCustomerSort $sort, ?BackofficeCustomerCursor $after, int $limit): array
    {
        $read = fn (): array => $this->inner->page($fragment, $sort, $after, $limit);

        return null === $fragment ? $read() : $this->places->run('customers', $read);
    }

    public function exportPage(?string $fragment, ?string $afterCustomerId, \DateTimeImmutable $firstOrderUntil, int $limit): array
    {
        $read = fn (): array => $this->inner->exportPage($fragment, $afterCustomerId, $firstOrderUntil, $limit);

        return null === $fragment ? $read() : $this->places->run('customers', $read);
    }

    public function count(?string $fragment, int $limit = 10_000): BoundedCount
    {
        $count = fn (): BoundedCount => $this->inner->count($fragment, $limit);

        return null === $fragment ? $count() : $this->places->run('customers', $count);
    }

    public function find(string $customerId): ?CustomerSummary
    {
        return $this->inner->find($customerId);
    }

    public function addresses(string $customerId, int $orders, int $limit): array
    {
        return $this->inner->addresses($customerId, $orders, $limit);
    }
}
