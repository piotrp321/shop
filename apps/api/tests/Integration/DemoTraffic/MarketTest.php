<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoTraffic;

use App\DemoTraffic\Market;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A sample the demo data lacks is no text, never an empty one, and a rejection still gets a reason (W4): the domain
 * refuses a rejection without one, and the request would stay undecided for ever.
 */
final class MarketTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->connection->executeStatement('DELETE FROM ordering_return_request WHERE demo');
    }

    public function testWithoutASampleThereIsNoTextButARejectionHasAReason(): void
    {
        $market = new Market($this->connection);
        $now = new \DateTimeImmutable();

        self::assertNull($market->requestDescription('damaged', $now));
        self::assertNotSame('', trim($market->rejectionReason('withdrawal', $now)));
        self::assertNotSame('', trim($market->rejectionReason('complaint', $now)));
    }
}
