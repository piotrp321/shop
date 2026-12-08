<?php

declare(strict_types=1);

namespace App\Tests\Functional\Invoicing;

use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * invoicing:anonymize-expired (docs/features/invoicing/spec.md, F19) on shop_test, rolled back after each test: with
 * the system time, the document of a real order placed 31 days ago loses the buyer, one of an order placed 29 days ago
 * keeps it, a second run finds nothing, and a wrong batch size changes nothing. The batch size and the exit code 2 are
 * those of ordering:anonymize-expired (BatchSize, AnonymizeExpiredPersonalDataCommandTest).
 */
final class AnonymizeExpiredInvoicesCommandTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->db = $connection;
    }

    public function testTheDocumentOfARealOrderOlderThanThirtyDaysIsAnonymizedOnceAndAYoungerOneIsNot(): void
    {
        $old = $this->invoiced('-31 days');
        $young = $this->invoiced('-29 days');
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('invoicing:anonymize-expired'));

        self::assertSame(1, $tester->execute(['--batch-size' => '0']));
        self::assertFalse($this->removed($old), 'a wrong batch size changes nothing');

        self::assertSame(0, $tester->execute(['--batch-size' => '1']), $tester->getDisplay());
        self::assertStringContainsString('Anonymized 1 document.', $tester->getDisplay());
        self::assertTrue($this->removed($old));
        self::assertFalse($this->removed($young));

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('No documents past the retention.', $tester->getDisplay());
    }

    private function invoiced(string $placedAgo): string
    {
        $orderId = InvoicingFixture::shippedOrder($this->db);
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new IssueInvoiceForOrder($orderId));
        $this->db->executeStatement('UPDATE invoicing_invoice SET order_placed_at = ? WHERE order_id = ?', [new \DateTimeImmutable($placedAgo)->format(\DATE_ATOM), $orderId]);

        return $orderId;
    }

    private function removed(string $orderId): mixed
    {
        return $this->db->fetchOne('SELECT personal_data_removed FROM invoicing_invoice WHERE order_id = ?', [$orderId]);
    }
}
