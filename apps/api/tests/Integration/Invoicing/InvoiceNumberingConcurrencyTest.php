<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\Command\CorrectInvoiceBuyer;
use App\Invoicing\Application\Command\CorrectInvoiceForReturn;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceModifiedConcurrently;
use App\Invoicing\Domain\InvoiceNotCurrent;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Infrastructure\Persistence\Doctrine\DbalInvoicePersonalData;
use App\Invoicing\Infrastructure\Persistence\Doctrine\DoctrineInvoiceRepository;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Issues of many orders at the same moment, each participant a process of its own dispatching on command.bus (F7): the
 * lock of the series makes them number one after the other, so the series gets the next numbers without gaps or
 * duplicates. Every order also gets its issue twice at once, which the lock of the order turns into one invoice, and
 * two corrections of one buyer at once give one result and a conflict (F10); the shipment and two copies of the
 * return of an order at once give one invoice and one correction, with both series numbered without gaps (F9); the
 * retention skips the documents a command
 * on their order holds (D10). The orders commit, so they and their documents are deleted after the test.
 */
final class InvoiceNumberingConcurrencyTest extends KernelTestCase
{
    private const int ORDERS = 12;

    private Connection $control;
    /** @var list<string> */
    private array $orders = [];

    protected function setUp(): void
    {
        // Boots the kernel, so its cache is warm before the participants boot theirs.
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");
    }

    protected function tearDown(): void
    {
        InvoicingFixture::deleteOrders($this->control, $this->orders);
        $this->control->close();
        parent::tearDown();
    }

    public function testParallelIssuesNumberTheSeriesWithoutGapsOrDuplicates(): void
    {
        $series = InvoiceNumber::seriesOf(InvoiceKind::Vat, new \DateTimeImmutable());
        $before = OrderingFixture::count($this->control, 'SELECT COALESCE(MAX(sequence), 0) FROM invoicing_invoice WHERE series = ?', [$series]);
        for ($i = 0; $i < self::ORDERS; ++$i) {
            $this->orders[] = InvoicingFixture::shippedOrder($this->control);
        }

        // Two issues of each order, the second with the id in upper case (the same order): 24 participants.
        $outcomes = ConcurrentCommands::run($this->control, array_map(
            static fn (string $orderId): IssueInvoiceForOrder => new IssueInvoiceForOrder($orderId),
            [...$this->orders, ...array_map(strtoupper(...), $this->orders)],
        ));

        $failures = array_filter($outcomes, static fn (Outcome $outcome): bool => Outcome::SUCCESS !== $outcome->kind);
        self::assertSame([], array_map(static fn (Outcome $outcome): string => $outcome->kind.' '.$outcome->message, $failures));
        self::assertSame(
            self::ORDERS,
            \count($this->control->fetchFirstColumn('SELECT DISTINCT order_id FROM invoicing_invoice WHERE order_id IN (?)', [$this->orders], [ArrayParameterType::STRING])),
        );
        $sequences = array_map(static fn (mixed $sequence): int => \is_int($sequence) ? $sequence : throw new \UnexpectedValueException('sequence'), $this->control->fetchFirstColumn('SELECT sequence FROM invoicing_invoice WHERE order_id IN (?) ORDER BY sequence', [$this->orders], [ArrayParameterType::STRING]));
        self::assertSame(range($before + 1, $before + self::ORDERS), $sequences, 'one invoice per order, numbered without gaps or duplicates');
    }

    public function testTheShipmentAndTwoCopiesOfTheReturnAtOnceGiveOneInvoiceAndOneCorrectionPerOrder(): void
    {
        $now = new \DateTimeImmutable();
        $invoiceSeries = InvoiceNumber::seriesOf(InvoiceKind::Vat, $now);
        $correctionSeries = InvoiceNumber::seriesOf(InvoiceKind::Correction, $now);
        $last = fn (string $series): int => OrderingFixture::count($this->control, 'SELECT COALESCE(MAX(sequence), 0) FROM invoicing_invoice WHERE series = ?', [$series]);
        [$invoicesBefore, $correctionsBefore] = [$last($invoiceSeries), $last($correctionSeries)];
        $orders = 6;
        for ($i = 0; $i < $orders; ++$i) {
            $this->orders[] = InvoicingFixture::shippedOrder($this->control, [['quantity' => 2, 'unitGross' => 1_230, 'rateBp' => 2_300]]);
        }
        // The returns commit (one piece of each order), as Ordering's command does before its event is handled.
        $returns = ConcurrentCommands::run($this->control, array_map(fn (string $orderId): object => InvoicingFixture::returnOf($this->control, $orderId, [0 => 1]), $this->orders));
        self::assertSame([], array_filter($returns, static fn (Outcome $outcome): bool => Outcome::SUCCESS !== $outcome->kind));

        // The shipment's handler and two copies of the return per order, one with the id in upper case: 18 participants.
        $outcomes = ConcurrentCommands::run($this->control, [
            ...array_map(static fn (string $orderId): IssueInvoiceForOrder => new IssueInvoiceForOrder($orderId), $this->orders),
            ...array_map(static fn (string $orderId): CorrectInvoiceForReturn => new CorrectInvoiceForReturn($orderId), $this->orders),
            ...array_map(static fn (string $orderId): CorrectInvoiceForReturn => new CorrectInvoiceForReturn(strtoupper($orderId)), $this->orders),
        ]);

        $failures = array_filter($outcomes, static fn (Outcome $outcome): bool => Outcome::SUCCESS !== $outcome->kind);
        self::assertSame([], array_map(static fn (Outcome $outcome): string => $outcome->kind.' '.$outcome->message, $failures));
        foreach ($this->orders as $orderId) {
            $documents = InvoicingFixture::invoices($this->control, $orderId);
            self::assertSame(['VAT', 'KOR'], array_column($documents, 'kind'));
            self::assertSame($documents[0]['id'], $documents[1]['corrected_invoice_id']);
            self::assertSame(-1_230, $documents[1]['total_gross']);
        }
        $sequences = fn (string $series): array => array_map(static fn (mixed $sequence): int => \is_int($sequence) ? $sequence : throw new \UnexpectedValueException('sequence'), $this->control->fetchFirstColumn('SELECT sequence FROM invoicing_invoice WHERE series = ? AND order_id IN (?) ORDER BY sequence', [$series, $this->orders], [ParameterType::STRING, ArrayParameterType::STRING]));
        self::assertSame(range($invoicesBefore + 1, $invoicesBefore + $orders), $sequences($invoiceSeries));
        self::assertSame(range($correctionsBefore + 1, $correctionsBefore + $orders), $sequences($correctionSeries));
    }

    public function testTwoCorrectionsOfOneBuyerAtOnceGiveOneResultAndAConflict(): void
    {
        $sameNip = InvoicingFixture::shippedOrder($this->control);
        $otherNip = InvoicingFixture::shippedOrder($this->control);
        $this->orders = [$sameNip, $otherNip];
        ConcurrentCommands::run($this->control, [new IssueInvoiceForOrder($sameNip), new IssueInvoiceForOrder($otherNip)]);
        $invoiceOf = function (string $orderId): string {
            $id = $this->control->fetchOne('SELECT id FROM invoicing_invoice WHERE order_id = ?', [$orderId]);
            self::assertIsString($id);

            return $id;
        };
        $person = static fn (string $invoiceId): CorrectInvoiceBuyer => new CorrectInvoiceBuyer($invoiceId, 1, 'person', 'Jan Nowak', null, 'Długa 1', '00-950', 'Warszawa');
        $company = static fn (string $invoiceId): CorrectInvoiceBuyer => new CorrectInvoiceBuyer($invoiceId, 1, 'company', 'Firma', '5260250274', 'Długa 2', '00-951', 'Kraków');

        $outcomes = ConcurrentCommands::run($this->control, [$person($invoiceOf($sameNip)), $person($invoiceOf($sameNip)), $company($invoiceOf($otherNip)), $company($invoiceOf($otherNip))]);

        $kinds = array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes);
        sort($kinds);
        $expected = [InvoiceModifiedConcurrently::class, InvoiceNotCurrent::class, Outcome::SUCCESS, Outcome::SUCCESS];
        sort($expected);
        self::assertSame($expected, $kinds);
        self::assertSame(2, OrderingFixture::count($this->control, 'SELECT COUNT(*) FROM invoicing_invoice WHERE order_id = ?', [$sameNip]), 'the invoice and one correction of the data');
        self::assertSame(3, OrderingFixture::count($this->control, 'SELECT COUNT(*) FROM invoicing_invoice WHERE order_id = ?', [$otherNip]), 'the invoice, one correction to zero and one new invoice');
    }

    public function testTheRetentionSkipsTheDocumentsACommandOnTheirOrderHolds(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->control);
        $this->orders = [$orderId];
        ConcurrentCommands::run($this->control, [new IssueInvoiceForOrder($orderId)]);
        $this->control->executeStatement("UPDATE invoicing_invoice SET order_placed_at = timestamptz '2025-01-01 10:00:00+00' WHERE order_id = ?", [$orderId]);
        $removed = fn (): mixed => $this->control->fetchOne('SELECT personal_data_removed FROM invoicing_invoice WHERE order_id = ?', [$orderId]);
        $kernelManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $kernelManager);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->control->getParams();
        $command = DriverManager::getConnection($params, new DbalConfiguration());
        $retention = new DbalInvoicePersonalData($this->control);
        $boundary = new \DateTimeImmutable('2025-01-01 10:00:01+00:00');

        $command->beginTransaction();
        new DoctrineInvoiceRepository(new EntityManager($command, $kernelManager->getConfiguration()))->ofOrder($orderId);
        $retention->anonymizePlacedBefore($boundary, 100);
        self::assertFalse($removed(), 'held by the command: left for the next run');
        $command->rollBack();
        $command->close();

        $retention->anonymizePlacedBefore($boundary, 100);
        self::assertTrue($removed());
    }
}
