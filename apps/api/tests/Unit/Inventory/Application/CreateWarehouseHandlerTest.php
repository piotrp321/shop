<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Application;

use App\Inventory\Application\Command\CreateWarehouse;
use App\Inventory\Application\Command\CreateWarehouseHandler;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Inventory\Domain\Warehouse\WarehouseContact;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseLimitReached;
use App\Inventory\Domain\Warehouse\WarehouseName;
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Unit\Inventory\InMemoryWarehouseRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The limit of warehouses (docs/features/warehouses/spec.md, M3): the count is taken under the lock of creations, so the
 * 500th warehouse is created and the 501st is refused.
 */
final class CreateWarehouseHandlerTest extends TestCase
{
    public function testTheLastWarehouseUnderTheLimitIsCreatedAndTheNextOneIsRefused(): void
    {
        $warehouses = new InMemoryWarehouseRepository();
        for ($i = \count($warehouses->warehouses); $i < Warehouse::LIMIT - 1; ++$i) {
            $warehouses->add(Warehouse::create(WarehouseId::fromString((string) Uuid::v7()), WarehouseCode::fromString('T-'.$i), WarehouseName::fromString('Magazyn '.$i), 10, WarehouseContact::none()));
        }
        $handler = new CreateWarehouseHandler($warehouses, new RecordingAuditTrail());

        $handler(new CreateWarehouse((string) Uuid::v7(), 'OSTATNI', 'Ostatni', 10, null, null, null, null, null, null));
        self::assertCount(Warehouse::LIMIT, $warehouses->warehouses);

        $this->expectExceptionObject(new WarehouseLimitReached());
        try {
            $handler(new CreateWarehouse((string) Uuid::v7(), 'NADMIAR', 'Nadmiar', 10, null, null, null, null, null, null));
        } finally {
            self::assertCount(Warehouse::LIMIT, $warehouses->warehouses);
        }
    }
}
