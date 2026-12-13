<?php

declare(strict_types=1);

namespace App\Inventory\Application\Demo;

use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Warehouse\InvalidWarehouse;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Inventory\Domain\Warehouse\WarehouseContact;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseName;

/**
 * Demo stock (physical units) by pattern of variant keys (`<product slug>/<label slug>`, `<product slug>/standard` for
 * the default variant). Patterns are checked in order and the first that matches the whole key wins; `*` matches any
 * run of characters (also none, also `/`).
 *
 * A quantity is the stock of the main warehouse, or a mapping of warehouse codes (any case) to units: the code of the
 * main warehouse (GLOWNY) or of a warehouse the list declares (docs/features/warehouses/spec.md, X1).
 */
final readonly class DemoStockList
{
    private const string MAIN_CODE = 'GLOWNY';

    /** @var list<array{regex: string, units: array<string, int>}> */
    private array $rules;

    /**
     * @param list<array{pattern: string, quantity: int|array<string, int>}> $rules      in order
     * @param list<DemoWarehouse>                                            $warehouses besides the main one
     *
     * @throws \InvalidArgumentException on an empty list, a malformed pattern, a quantity a receipt cannot bring, an
     *                                   invalid warehouse or a code no warehouse has
     */
    public function __construct(array $rules, private array $warehouses = [])
    {
        if ([] === $rules) {
            throw new \InvalidArgumentException('The demo stock must name at least one variant key pattern.');
        }

        $ids = [self::MAIN_CODE => Warehouse::MAIN_ID];
        foreach ($warehouses as $warehouse) {
            $code = self::checked($warehouse);
            if (\array_key_exists($code, $ids) || \in_array(strtolower($warehouse->id), $ids, true)) {
                throw new \InvalidArgumentException(\sprintf('The demo warehouse "%s" (%s) repeats the code or the id of another warehouse.', $warehouse->code, $warehouse->id));
            }
            $ids[$code] = strtolower($warehouse->id);
        }

        $compiled = [];
        foreach ($rules as ['pattern' => $pattern, 'quantity' => $quantity]) {
            if (1 !== preg_match('/[a-z0-9]/', $pattern)) {
                throw new \InvalidArgumentException(\sprintf('The demo stock pattern "%s" must contain a letter or digit.', $pattern));
            }
            if (1 !== preg_match('~^[a-z0-9*/-]+$~D', $pattern)) {
                throw new \InvalidArgumentException(\sprintf('The demo stock pattern "%s" may only contain a-z, 0-9, "-", "/" and the wildcard "*".', $pattern));
            }
            if ([] === $quantity) {
                throw new \InvalidArgumentException(\sprintf('The demo stock of "%s" must name at least one warehouse.', $pattern));
            }

            $units = [];
            foreach (\is_int($quantity) ? [self::MAIN_CODE => $quantity] : $quantity as $code => $count) {
                $id = $ids[strtoupper((string) $code)] ?? throw new \InvalidArgumentException(\sprintf('The demo stock of "%s" names the warehouse "%s" the file does not declare.', $pattern, $code));
                if ($count < 0 || $count > StockItem::MAX_RECEIPT) {
                    throw new \InvalidArgumentException(\sprintf('The demo stock of "%s" must be between 0 and %d units in a warehouse.', $pattern, StockItem::MAX_RECEIPT));
                }
                $units[$id] = $count;
            }

            $compiled[] = ['regex' => '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/D', 'units' => $units];
        }
        $this->rules = $compiled;
    }

    /**
     * @return int|null the physical stock in all warehouses, null when no pattern matches (0 is a stock: nothing on the shelf)
     */
    public function quantityFor(string $key): ?int
    {
        $units = $this->unitsFor($key);

        return null === $units ? null : array_sum($units);
    }

    /**
     * @return array<string, int>|null the units by warehouse id, in the order of the file, null when no pattern matches
     */
    public function unitsFor(string $key): ?array
    {
        foreach ($this->rules as ['regex' => $regex, 'units' => $units]) {
            if (1 === preg_match($regex, $key)) {
                return $units;
            }
        }

        return null;
    }

    /**
     * @return list<DemoWarehouse> the warehouses besides the main one, as declared
     */
    public function warehouses(): array
    {
        return $this->warehouses;
    }

    /**
     * @return string the code in capitals
     */
    private static function checked(DemoWarehouse $warehouse): string
    {
        try {
            $created = Warehouse::create(WarehouseId::fromString($warehouse->id), WarehouseCode::fromString($warehouse->code), WarehouseName::fromString($warehouse->name), $warehouse->priority, WarehouseContact::of($warehouse->street, $warehouse->postalCode, $warehouse->city, $warehouse->contactPerson, $warehouse->email, $warehouse->phone));
        } catch (InvalidWarehouse|\InvalidArgumentException $invalid) {
            throw new \InvalidArgumentException(\sprintf('The demo warehouse "%s" (%s) is invalid: %s', $warehouse->code, $warehouse->id, $invalid->getMessage()), 0, $invalid);
        }
        $code = $created->code()->toString();
        if (self::MAIN_CODE === $code || $created->id()->equals(WarehouseId::fromString(Warehouse::MAIN_ID))) {
            throw new \InvalidArgumentException(\sprintf('The demo warehouse "%s" (%s) takes the code or the id of the main warehouse, which the schema creates.', $warehouse->code, $warehouse->id));
        }

        return $code;
    }
}
