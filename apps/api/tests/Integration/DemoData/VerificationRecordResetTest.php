<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\Inventory\Infrastructure\Demo\DbalInventoryReset;
use App\Ordering\Infrastructure\Demo\DbalOrderingReset;
use App\Payment\Infrastructure\Demo\DbalPaymentReset;
use App\Pricing\Infrastructure\Demo\DbalPricingReset;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The record of a full verification (demo_data_verification) says the orders and the stock were consistent: every reset
 * that wipes the data a verification reads (stock, orders, payments, prices; the catalog: DbalCatalogResetTest) forgets
 * it, so the scoped check never relies on a verification of data that is gone.
 */
final class VerificationRecordResetTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{class-string<DbalOrderingReset|DbalInventoryReset|DbalPaymentReset|DbalPricingReset>}>
     */
    public static function resets(): iterable
    {
        yield 'orders' => [DbalOrderingReset::class];
        yield 'stock' => [DbalInventoryReset::class];
        yield 'payments' => [DbalPaymentReset::class];
        yield 'prices' => [DbalPricingReset::class];
    }

    /**
     * @param class-string<DbalOrderingReset|DbalInventoryReset|DbalPaymentReset|DbalPricingReset> $reset
     */
    #[DataProvider('resets')]
    public function testAResetForgetsTheRecord(string $reset): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('INSERT INTO demo_data_verification (id, full_at, through_at) VALUES (1, now(), now())');

        new $reset($connection)->reset();

        self::assertFalse($connection->fetchOne('SELECT 1 FROM demo_data_verification'));
    }
}
