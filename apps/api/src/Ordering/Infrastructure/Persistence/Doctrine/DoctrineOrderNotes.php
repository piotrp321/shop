<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Application\Port\OrderNotes;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNote;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderNoteRecord;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderRecord;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The internal notes of orders through their record, in the transaction of AddOrderNote
 * (docs/features/admin-tools/spec.md, "Zapis"). The lock is a transaction-level advisory lock (the exception of
 * apps/api/CLAUDE.md): the first key is the namespace of the notes, the second a hash of the id of the order, so the
 * lock does not touch the row of the order. Only the check of the foreign key of a new note (FOR KEY SHARE) and the
 * lock of the row by a command of the staff (FOR UPDATE) wait for each other, for the time of the other transaction;
 * there is no deadlock, as a change of the status never takes the lock of the notes. Two orders with the same hash
 * share the lock, which only makes their notes wait for each other.
 */
final readonly class DoctrineOrderNotes implements OrderNotes
{
    /**
     * The first key of the two-key advisory lock of the notes (the limit of unpaid orders: 0x4F41, 0x4F49).
     */
    public const int NAMESPACE = 0x4F4E; // "ON"

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
    ) {
    }

    public function lock(OrderId $orderId): void
    {
        // Outside a transaction the lock would end with its own statement and guard nothing.
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The lock of the notes of an order needs the transaction of the command.');
        }
        $hash = crc32($orderId->toString());
        $this->connection->executeStatement(
            'SELECT pg_advisory_xact_lock(CAST(? AS int), CAST(? AS int))',
            [self::NAMESPACE, $hash > 0x7FFFFFFF ? $hash - 0x100000000 : $hash],
        );
    }

    public function count(OrderId $orderId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(OrderNoteRecord::class, 'n')
            ->where('IDENTITY(n.order) = :order')
            ->setParameter('order', $orderId->toString())
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function add(OrderNote $note): void
    {
        // The order was read just before (AddOrderNote): a reference is enough for the foreign key.
        $order = $this->entityManager->getReference(OrderRecord::class, $note->orderId->toString()) ?? throw new \LogicException('No reference to the order.');
        $this->entityManager->persist(new OrderNoteRecord($note->id, $order, $note->text, $note->staffId, $note->staffUsername, $note->createdAt));
        $this->entityManager->flush();
    }
}
