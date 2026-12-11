<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Ordering\Application\PersonalDataRetention;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalOrderPersonalData;
use App\Ordering\Infrastructure\SystemClock;
use App\Ordering\UI\Console\AnonymizeExpiredPersonalDataCommand;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * ordering:anonymize-expired (docs/features/privacy/spec.md, P1, P6) on shop_test, rolled back after each test: with
 * the system time, a real order placed 31 days ago loses its personal data, one placed 29 days ago keeps them, and a
 * second run finds nothing. A wrong batch size changes nothing; an unavailable database ends with 2.
 */
final class AnonymizeExpiredPersonalDataCommandTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->db = $connection;
    }

    public function testARealOrderOlderThanThirtyDaysIsAnonymizedOnceAndAYoungerOneIsNot(): void
    {
        $old = OrderingFixture::order($this->db, email: 'stary@example.com', placedAt: '-31 days');
        $young = OrderingFixture::order($this->db, email: 'mlody@example.com', placedAt: '-29 days');
        $tester = $this->tester();

        self::assertSame(0, $tester->execute(['--batch-size' => '1']), $tester->getDisplay());
        self::assertStringContainsString('Anonymized 1 order, cleared the descriptions of 0 return requests.', $tester->getDisplay());
        self::assertSame('', $this->db->fetchOne('SELECT email FROM ordering_order WHERE id = ?', [$old]));
        self::assertSame('mlody@example.com', $this->db->fetchOne('SELECT email FROM ordering_order WHERE id = ?', [$young]));

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('No personal data past the retention.', $tester->getDisplay());
    }

    public function testABatchSizeThatIsNoPositiveIntegerIsRefusedWithoutChanges(): void
    {
        $old = OrderingFixture::order($this->db, placedAt: '-31 days');
        $tester = $this->tester();

        foreach (['0', '-5', 'many', '1.5', '', '1000000'] as $size) {
            self::assertSame(1, $tester->execute(['--batch-size' => $size]), $size);
            self::assertStringContainsString('The batch size must be a positive integer', $tester->getDisplay());
        }
        self::assertSame('jan@example.com', $this->db->fetchOne('SELECT email FROM ordering_order WHERE id = ?', [$old]));
    }

    public function testAnUnavailableDatabaseStopsWithTwo(): void
    {
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->db->getParams();
        // Nothing listens there: every statement fails to connect, as when PostgreSQL is down.
        $unreachable = DriverManager::getConnection(['host' => '127.0.0.1', 'port' => 1] + $params, new DbalConfiguration());
        $application = new ConsoleApplication();
        $application->addCommand(new AnonymizeExpiredPersonalDataCommand(new PersonalDataRetention(new DbalOrderPersonalData($unreachable), new SystemClock())));
        $application->setAutoExit(false);
        $application->setCatchExceptions(true);
        $tester = new ApplicationTester($application);

        self::assertSame(2, $tester->run(['command' => 'ordering:anonymize-expired']), $tester->getDisplay());
        self::assertStringContainsString('The retention stopped:', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester((new Application(self::$kernel))->find('ordering:anonymize-expired'));
    }
}
