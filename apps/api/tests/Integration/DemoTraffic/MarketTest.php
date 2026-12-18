<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoTraffic;

use App\DemoTraffic\Market;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A sample the demo data lacks is no text, never an empty one, and the texts the domain requires are still there (W4):
 * a complaint without a description and a rejection without a reason are refused, and would be refused for ever.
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

    public function testWithoutASampleOnlyTheRequiredTextsAreGiven(): void
    {
        $market = new Market($this->connection);
        $now = new \DateTimeImmutable();

        self::assertNull($market->requestDescription('changed_mind', $now), 'a withdrawal needs no description');
        self::assertGreaterThanOrEqual(10, mb_strlen((string) $market->requestDescription('damaged', $now)), 'a complaint needs one');
        self::assertNotSame('', trim($market->rejectionReason('withdrawal', $now)));
        self::assertNotSame('', trim($market->rejectionReason('complaint', $now)));
    }
}
