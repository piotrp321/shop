<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

/**
 * Rows of the input contract of the operations of Delivery.
 */
final class DeliveryCases
{
    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        yield from IdempotencyKeyRows::of('POST /api/v1/admin/delivery-methods', InputCase::STAFF, InputContractFixtures::NONE,
            '{"name":"Kurier standardowy","description":null,"priceGross":1999,"freeFromGross":null,"active":true,"position":10,"trackingUrlTemplate":null,"kind":"courier"}');
    }
}
