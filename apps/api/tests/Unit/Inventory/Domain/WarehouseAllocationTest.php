<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Domain;

use App\Inventory\Domain\Stock\WarehouseAllocation;
use App\Inventory\Domain\Stock\WarehouseStock;
use App\Inventory\Domain\Warehouse\WarehouseId;
use PHPUnit\Framework\TestCase;

final class WarehouseAllocationTest extends TestCase
{
    private const string A = '0193a000-0000-7000-8000-00000000000a';
    private const string B = '0193a000-0000-7000-8000-00000000000b';
    private const string C = '0193a000-0000-7000-8000-00000000000c';

    public function testTakesFromTheWarehousesInTheirOrderAndSplitsTheRest(): void
    {
        $taken = WarehouseAllocation::take(4, [$this->stock(self::A, 2), $this->stock(self::B, 5), $this->stock(self::C, 9)]);

        self::assertSame([[self::A, 2], [self::B, 2]], $this->pairs($taken));
    }

    public function testSkipsAnEmptyWarehouseAndStopsWhenTheQuantityIsTaken(): void
    {
        $taken = WarehouseAllocation::take(3, [$this->stock(self::A, 0), $this->stock(self::B, 3), $this->stock(self::C, 9)]);

        self::assertSame([[self::B, 3]], $this->pairs($taken));
    }

    public function testRefusesMoreThanTheWarehousesHold(): void
    {
        $this->expectException(\LogicException::class);

        WarehouseAllocation::take(6, [$this->stock(self::A, 2), $this->stock(self::B, 3)]);
    }

    public function testRefusesANonPositiveQuantity(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        WarehouseAllocation::take(0, [$this->stock(self::A, 2)]);
    }

    private function stock(string $warehouseId, int $physical): WarehouseStock
    {
        return new WarehouseStock(WarehouseId::fromString($warehouseId), $physical);
    }

    /**
     * @param list<WarehouseStock> $taken
     *
     * @return list<array{string, int}>
     */
    private function pairs(array $taken): array
    {
        return array_map(static fn (WarehouseStock $stock): array => [$stock->warehouseId->toString(), $stock->physical], $taken);
    }
}
