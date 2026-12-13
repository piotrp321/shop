<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Warehouse;

/**
 * A place stock is kept in (docs/features/warehouses/spec.md, D2). Its code is unique and never changes; the name, the priority and
 * the optional address and contact data (WarehouseContact) do. The priority orders the warehouses a shipment takes units from (lower first, then the code);
 * several warehouses may share it. A warehouse is never deleted nor switched off.
 *
 * The version is the one the warehouse will have once saved; an edit from a view checks the version it is based on
 * (the handler does).
 */
final class Warehouse
{
    public const int MAX_PRIORITY = 10_000;
    /** The most warehouses there may be, so the list is one page and a dialog lists them all. */
    public const int LIMIT = 500;

    /** The main warehouse the migration creates and puts all stock in (docs/features/warehouses/spec.md, G1). */
    public const string MAIN_ID = '0193a000-0000-7000-8000-000000000001';

    private function __construct(
        private readonly WarehouseId $id,
        private readonly WarehouseCode $code,
        private WarehouseName $name,
        private int $priority,
        private WarehouseContact $contact,
        private int $version,
    ) {
        self::guardPriority($priority);
    }

    /**
     * @throws InvalidWarehouse
     */
    public static function create(WarehouseId $id, WarehouseCode $code, WarehouseName $name, int $priority, WarehouseContact $contact): self
    {
        return new self($id, $code, $name, $priority, $contact, 1);
    }

    public static function reconstitute(WarehouseId $id, WarehouseCode $code, WarehouseName $name, int $priority, WarehouseContact $contact, int $version): self
    {
        return new self($id, $code, $name, $priority, $contact, $version);
    }

    /**
     * @return bool whether anything changed (an edit that changes nothing keeps the version)
     *
     * @throws InvalidWarehouse
     */
    public function change(WarehouseName $name, int $priority, WarehouseContact $contact): bool
    {
        self::guardPriority($priority);
        if ($name->toString() === $this->name->toString() && $priority === $this->priority && $contact->equals($this->contact)) {
            return false;
        }
        $this->name = $name;
        $this->priority = $priority;
        $this->contact = $contact;
        ++$this->version;

        return true;
    }

    public function id(): WarehouseId
    {
        return $this->id;
    }

    public function code(): WarehouseCode
    {
        return $this->code;
    }

    public function name(): WarehouseName
    {
        return $this->name;
    }

    public function priority(): int
    {
        return $this->priority;
    }

    public function contact(): WarehouseContact
    {
        return $this->contact;
    }

    public function version(): int
    {
        return $this->version;
    }

    private static function guardPriority(int $priority): void
    {
        if ($priority < 1 || $priority > self::MAX_PRIORITY) {
            throw InvalidWarehouse::priority();
        }
    }
}
