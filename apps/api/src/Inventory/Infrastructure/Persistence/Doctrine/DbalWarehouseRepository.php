<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Inventory\Domain\Warehouse\WarehouseCodeTaken;
use App\Inventory\Domain\Warehouse\WarehouseContact;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseModifiedConcurrently;
use App\Inventory\Domain\Warehouse\WarehouseName;
use App\Inventory\Domain\Warehouse\WarehouseRepository;
use App\Inventory\Infrastructure\Persistence\Doctrine\Record\WarehouseRecord;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Maps the Warehouse aggregate to and from its row (see Record\WarehouseRecord) with plain statements on the
 * connection of the entity manager, like the stock of this module (apps/api/CLAUDE.md, the exceptions of Inventory).
 */
final readonly class DbalWarehouseRepository implements WarehouseRepository
{
    /** The key of the advisory lock that serialises the creation of warehouses (an arbitrary constant of this module). */
    private const int CREATION_LOCK = 684_001;

    public function __construct(private Connection $connection)
    {
    }

    public function add(Warehouse $warehouse): void
    {
        try {
            $this->connection->insert('inventory_warehouse', [
                'id' => $warehouse->id()->toString(),
                'code' => $warehouse->code()->toString(),
                'name' => $warehouse->name()->toString(),
                'priority' => $warehouse->priority(),
                ...self::contactColumns($warehouse->contact()),
                'version' => $warehouse->version(),
            ]);
        } catch (UniqueConstraintViolationException $violation) {
            if (str_contains($violation->getMessage(), WarehouseRecord::CODE_KEY)) {
                throw new WarehouseCodeTaken();
            }

            throw $violation;
        }
    }

    public function lock(WarehouseId $id): ?Warehouse
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, code, name, priority, street, postal_code, city, contact_person, email, phone, version FROM inventory_warehouse WHERE id = :id FOR UPDATE',
            ['id' => $id->toString()],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['id']) && \is_string($row['code']) && \is_string($row['name']) && \is_int($row['priority']) && \is_int($row['version']));
        $text = static fn (string $column): ?string => \is_string($row[$column]) ? $row[$column] : null;

        return Warehouse::reconstitute(
            WarehouseId::fromString($row['id']),
            WarehouseCode::fromString($row['code']),
            WarehouseName::fromString($row['name']),
            $row['priority'],
            WarehouseContact::of($text('street'), $text('postal_code'), $text('city'), $text('contact_person'), $text('email'), $text('phone')),
            $row['version'],
        );
    }

    /**
     * The warehouse was read at version() − 1 under its lock; the version in the condition only guards that.
     */
    public function save(Warehouse $warehouse): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE inventory_warehouse SET name = :name, priority = :priority, street = :street, postal_code = :postal_code, city = :city, contact_person = :contact_person, email = :email, phone = :phone, version = :version WHERE id = :id AND version = :read_version',
            [
                'name' => $warehouse->name()->toString(),
                'priority' => $warehouse->priority(),
                ...self::contactColumns($warehouse->contact()),
                'version' => $warehouse->version(),
                'id' => $warehouse->id()->toString(),
                'read_version' => $warehouse->version() - 1,
            ],
        );
        if (1 !== $updated) {
            throw new WarehouseModifiedConcurrently();
        }
    }

    public function exists(WarehouseId $id): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM inventory_warehouse WHERE id = :id', ['id' => $id->toString()]);
    }

    public function lockAndCount(): int
    {
        $this->connection->executeQuery('SELECT pg_advisory_xact_lock(:key)', ['key' => self::CREATION_LOCK]);
        $count = $this->connection->fetchOne('SELECT count(*) FROM inventory_warehouse');
        \assert(\is_int($count));

        return $count;
    }

    /**
     * @return array<string, string|null>
     */
    private static function contactColumns(WarehouseContact $contact): array
    {
        return [
            'street' => $contact->street(),
            'postal_code' => $contact->postalCode(),
            'city' => $contact->city(),
            'contact_person' => $contact->contactPerson(),
            'email' => $contact->email(),
            'phone' => $contact->phone(),
        ];
    }
}
