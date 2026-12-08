<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing\Demo;

use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Application\Port\InvoicingReset;
use App\Invoicing\Infrastructure\Demo\DbalInvoicingReset;
use App\Invoicing\UI\Console\SeedDemoInvoicesCommand;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * invoicing:seed-demo on shop_test (rolled back after the test): the documents go, and prod refuses without
 * --force-reset (docs/features/invoicing/spec.md, F20).
 */
final class SeedDemoInvoicesTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new IssueInvoiceForOrder(InvoicingFixture::shippedOrder($this->connection)));
    }

    public function testProdRefusesWithoutForceResetAndRemovesTheDocumentsWithIt(): void
    {
        $tester = $this->tester('prod');

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('--force-reset', $tester->getDisplay());
        self::assertGreaterThan(0, $this->documents());

        self::assertSame(Command::SUCCESS, $tester->execute(['--force-reset' => true]), $tester->getDisplay());
        self::assertStringContainsString('invoices removed', $tester->getDisplay());
        self::assertSame(0, $this->documents());
    }

    private function tester(string $environment): CommandTester
    {
        $reset = self::getContainer()->get(DbalInvoicingReset::class);
        self::assertInstanceOf(InvoicingReset::class, $reset);
        $application = new Application();
        $application->addCommand(new SeedDemoInvoicesCommand($reset, $environment));

        return new CommandTester($application->find('invoicing:seed-demo'));
    }

    private function documents(): int
    {
        return OrderingFixture::count($this->connection, 'SELECT count(*) FROM invoicing_invoice');
    }
}
