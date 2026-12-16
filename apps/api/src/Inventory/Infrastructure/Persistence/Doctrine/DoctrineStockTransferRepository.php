<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine;

use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Transfer\StockTransfer;
use App\Inventory\Domain\Transfer\StockTransferRepository;
use App\Inventory\Domain\Transfer\TransferLine;
use App\Inventory\Domain\Transfer\TransferStatus;
use App\Inventory\Domain\Transfer\TransferStep;
use App\Inventory\Domain\Warehouse\WarehouseId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Maps the StockTransfer aggregate to and from its rows (see Record\StockTransferRecord and
 * Record\StockTransferLineRecord) with plain statements on the connection of the entity manager, so they join the
 * transaction of command.bus, like DoctrineReservationRepository.
 */
final readonly class DoctrineStockTransferRepository implements StockTransferRepository
{
    private const string COLUMNS = 'id, number, idempotency_key, status, source_warehouse_id, destination_warehouse_id, note, version, created_at, created_by, dispatched_at, dispatched_by, received_at, received_by, cancelled_at, cancelled_by';
    private const array STEP_COLUMNS = ['created' => 'created', 'in_transit' => 'dispatched', 'received' => 'received', 'cancelled' => 'cancelled'];
    /** Rows of lines in one INSERT: 7 parameters each, far below the 65535 of PostgreSQL for 1000 lines. */
    private const int LINES_PER_INSERT = 1000;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * INSERT … ON CONFLICT (idempotency_key) DO NOTHING RETURNING number: PostgreSQL makes a transaction inserting a
     * key that another, uncommitted transaction inserted wait for it, then skips the row if it committed. The lines
     * follow in one statement.
     */
    public function add(StockTransfer $transfer): ?int
    {
        $created = $transfer->step(TransferStatus::Created) ?? throw new \LogicException('A new transfer has its creation step.');
        $number = $this->connection->fetchOne(
            'INSERT INTO inventory_stock_transfer (id, idempotency_key, status, source_warehouse_id, destination_warehouse_id, note, line_count, total_quantity, version, created_at, created_by)
             VALUES (:id, :key, :status, :source, :destination, :note, :line_count, :total_quantity, :version, :created_at, :created_by)
             ON CONFLICT (idempotency_key) DO NOTHING RETURNING number',
            [
                'id' => $transfer->id(),
                'key' => $transfer->idempotencyKey(),
                'status' => $transfer->status()->value,
                'source' => $transfer->source()->toString(),
                'destination' => $transfer->destination()->toString(),
                'note' => $transfer->note()->toNullableString(),
                'line_count' => \count($transfer->lines()),
                'total_quantity' => $transfer->totalQuantity(),
                'version' => $transfer->version(),
                'created_at' => $created->at,
                'created_by' => $created->actorName,
            ],
            ['created_at' => Types::DATETIMETZ_IMMUTABLE],
        );
        if (false === $number) {
            return null;
        }

        foreach (array_chunk($transfer->lines(), self::LINES_PER_INSERT) as $chunk) {
            $values = [];
            $parameters = [];
            foreach ($chunk as $line) {
                $values[] = '(?, ?, ?, ?, ?, ?, ?)';
                array_push($parameters, $transfer->id(), $line->variantId->toString(), $line->quantity, $line->sku, $line->productId, $line->productName, $line->variantLabel);
            }
            $this->connection->executeStatement(
                'INSERT INTO inventory_stock_transfer_line (transfer_id, variant_id, quantity, sku, product_id, product_name, variant_label) VALUES '.implode(', ', $values),
                $parameters,
            );
        }

        \assert(\is_int($number));

        return $number;
    }

    public function findByKey(string $idempotencyKey): ?StockTransfer
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM inventory_stock_transfer WHERE idempotency_key = :key', ['key' => $idempotencyKey]);

        return false === $row ? null : $this->fromRow($row);
    }

    /**
     * SELECT … FOR UPDATE of the transfer. Under READ COMMITTED a transfer whose status was changed by the transaction
     * that held the lock is returned as that transaction committed it. The lines never change, so they are read
     * without a lock.
     */
    public function lock(string $id): ?StockTransfer
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM inventory_stock_transfer WHERE id = :id FOR UPDATE', ['id' => $id]);

        return false === $row ? null : $this->fromRow($row);
    }

    public function save(StockTransfer $transfer): void
    {
        $set = ['status = :status', 'version = :version'];
        $parameters = ['status' => $transfer->status()->value, 'version' => $transfer->version(), 'id' => $transfer->id(), 'read_version' => $transfer->version() - 1];
        $types = [];
        foreach ([TransferStatus::InTransit, TransferStatus::Received, TransferStatus::Cancelled] as $status) {
            $step = $transfer->step($status);
            if (null !== $step) {
                $column = self::STEP_COLUMNS[$status->value];
                $set[] = "{$column}_at = :{$column}_at, {$column}_by = :{$column}_by";
                $parameters[$column.'_at'] = $step->at;
                $parameters[$column.'_by'] = $step->actorName;
                $types[$column.'_at'] = Types::DATETIMETZ_IMMUTABLE;
            }
        }

        $updated = $this->connection->executeStatement(
            'UPDATE inventory_stock_transfer SET '.implode(', ', $set).' WHERE id = :id AND version = :read_version',
            $parameters,
            $types,
        );
        if (1 !== $updated) {
            throw new \LogicException('The transfer is not stored at the version it was read with: it was changed without holding its lock.');
        }
    }

    public function variantsInOpenTransfers(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_map(static function (mixed $id): string {
            \assert(\is_string($id));

            return $id;
        }, $this->connection->fetchFirstColumn(
            "SELECT DISTINCT l.variant_id FROM inventory_stock_transfer_line l JOIN inventory_stock_transfer t ON t.id = l.transfer_id
             WHERE l.variant_id = ANY(CAST(:ids AS uuid[])) AND t.status IN ('created', 'in_transit')",
            ['ids' => '{'.implode(',', array_map(static fn (VariantId $id): string => $id->toString(), $ids)).'}'],
        ));
    }

    /**
     * @param array<string, mixed> $row the columns of self::COLUMNS
     */
    private function fromRow(array $row): StockTransfer
    {
        \assert(\is_string($row['id']) && \is_int($row['number']) && \is_string($row['idempotency_key']) && \is_string($row['status']));
        \assert(\is_string($row['source_warehouse_id']) && \is_string($row['destination_warehouse_id']) && \is_int($row['version']));
        \assert(null === $row['note'] || \is_string($row['note']));

        $steps = [];
        foreach (self::STEP_COLUMNS as $status => $column) {
            $at = $row[$column.'_at'];
            $by = $row[$column.'_by'];
            \assert(null === $at || \is_string($at));
            \assert(null === $by || \is_string($by));
            $steps[$status] = null === $at ? null : new TransferStep(new \DateTimeImmutable($at), $by);
        }

        $lines = array_map(static function (array $line): TransferLine {
            \assert(\is_string($line['variant_id']) && \is_int($line['quantity']) && \is_string($line['sku']) && \is_string($line['product_id']));
            \assert(\is_string($line['product_name']) && \is_string($line['variant_label']));

            return new TransferLine(VariantId::fromString($line['variant_id']), $line['quantity'], $line['sku'], $line['product_id'], $line['product_name'], $line['variant_label']);
        }, $this->connection->fetchAllAssociative(
            'SELECT variant_id, quantity, sku, product_id, product_name, variant_label FROM inventory_stock_transfer_line WHERE transfer_id = :id',
            ['id' => $row['id']],
        ));

        return StockTransfer::reconstitute(
            $row['id'],
            $row['number'],
            $row['idempotency_key'],
            WarehouseId::fromString($row['source_warehouse_id']),
            WarehouseId::fromString($row['destination_warehouse_id']),
            $lines,
            StockNote::fromNullable($row['note']),
            TransferStatus::from($row['status']),
            $row['version'],
            $steps,
        );
    }
}
