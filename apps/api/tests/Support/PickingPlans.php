<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Inventory\Application\Query\GetPickingPlan;
use App\Inventory\Application\Query\PickingPlanLine;
use App\Ordering\Application\Port\PickedQuantity;
use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The picking plan of an order as the panel shows it before a shipment (docs/features/warehouses/spec.md, R5), in the
 * shape a shipment sends it back (R6): what a test that ships an order sends, like a staff member would.
 */
final class PickingPlans
{
    /**
     * @return list<PickedQuantity>
     */
    public static function of(ContainerInterface $container, string $orderId): array
    {
        $bus = $container->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $lines = $bus->dispatch(new GetPickingPlan($orderId))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($lines));

        $picking = [];
        foreach ($lines as $line) {
            \assert($line instanceof PickingPlanLine);
            foreach ($line->warehouses as $part) {
                $picking[] = new PickedQuantity($line->variantId, $part->warehouse->id, $part->quantity);
            }
        }

        return $picking;
    }

    /**
     * The plan as the body of a shipment carries it.
     *
     * @return list<array{variantId: string, warehouseId: string, quantity: int}>
     */
    public static function body(ContainerInterface $container, string $orderId): array
    {
        return array_map(
            static fn (PickedQuantity $picked): array => ['variantId' => $picked->variantId, 'warehouseId' => $picked->warehouseId, 'quantity' => $picked->quantity],
            self::of($container, $orderId),
        );
    }
}
