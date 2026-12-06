<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Query\ListOrderNotes;
use App\Ordering\Application\View\OrderNoteView;
use App\Ordering\Domain\OrderId;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One read of the notes of an order along the index (order_id, created_at, id). The text is read as stored, without
 * the rule of texts (apps/api/CLAUDE.md, "Architektura").
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListOrderNotesHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<OrderNoteView>
     */
    public function __invoke(ListOrderNotes $query): array
    {
        try {
            // Anything but a UUID would fail the cast to uuid.
            $orderId = OrderId::fromString($query->orderId)->toString();
        } catch (\InvalidArgumentException) {
            return [];
        }
        /** @var list<array{id: string, text: string, staff_id: string, staff_username: string, created_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, text, staff_id, staff_username, created_at FROM ordering_order_note WHERE order_id = ? ORDER BY created_at, id',
            [$orderId],
        );

        return array_map(static fn (array $row): OrderNoteView => new OrderNoteView(
            $row['id'],
            $row['text'],
            new \DateTimeImmutable($row['created_at']),
            $row['staff_id'],
            $row['staff_username'],
        ), $rows);
    }
}
