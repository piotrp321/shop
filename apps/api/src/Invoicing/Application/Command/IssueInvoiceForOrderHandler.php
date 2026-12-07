<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\InvoiceIssuance;
use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\InvoicedOrders;
use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Application\Port\InvoicingSettings;
use App\Invoicing\Domain\InvoiceRepository;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * One transaction of command.bus (docs/features/invoicing/spec.md, "Wystawienie i korekty"): the lock of the order,
 * the order and the settings read under it, the lock of the series, the number, the document and InvoiceIssued in the
 * outbox. Idempotent from the state: an order that has a document, or is not shipped, gets nothing.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class IssueInvoiceForOrderHandler
{
    public function __construct(
        private InvoiceLocks $locks,
        private InvoicedOrders $orders,
        private InvoiceRepository $invoices,
        private InvoicingSettings $settings,
        private InvoiceIssuance $issuance,
        private DomainEventPublisher $events,
        private Clock $clock,
    ) {
    }

    public function __invoke(IssueInvoiceForOrder $command): void
    {
        if (!Uuid::isValid($command->orderId)) {
            return;
        }
        // One spelling of the id for the lock: the same order in upper case would take another lock.
        $orderId = Uuid::fromString($command->orderId)->toRfc4122();
        $this->locks->lockOrder($orderId);
        $order = $this->orders->get($orderId);
        if (null === $order || null === $order->shippedAt || [] !== $this->invoices->ofOrder($orderId)) {
            return;
        }

        $invoice = $this->issuance->issue($order, $order->shippedAt, $this->settings->forIssue(), $this->clock->now());
        $this->events->publish(...$invoice->releaseEvents());
    }
}
