<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\Command\CheckKsefStatus;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Application\Command\SubmitToKsef;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Two copies of a KSeF message for one document at once, each in a process of its own (F18): the lock of the order makes
 * them run one after the other, and the second sees the state the first left, so the document is sent once and accepted
 * once. The order commits, so it and its documents are deleted after the test.
 */
final class KsefConcurrencyTest extends KernelTestCase
{
    private Connection $control;
    /** @var list<string> */
    private array $orders = [];

    protected function setUp(): void
    {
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

    public function testTwoCopiesOfEachMessageSendOnceAndAcceptOnce(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->control);
        $this->orders = [$orderId];
        self::assertSuccess(ConcurrentCommands::run($this->control, [new IssueInvoiceForOrder($orderId)]));
        $invoiceId = $this->control->fetchOne('SELECT id FROM invoicing_invoice WHERE order_id = ?', [$orderId]);
        self::assertIsString($invoiceId);
        self::assertSame(['ksef_status' => 'queued', 'version' => 1], $this->state($invoiceId));

        self::assertSuccess(ConcurrentCommands::run($this->control, [self::received(new SubmitToKsef($invoiceId)), self::received(new SubmitToKsef(strtoupper($invoiceId)))]));
        self::assertSame(['ksef_status' => 'pending', 'version' => 2], $this->state($invoiceId), 'sent once');
        $reference = $this->control->fetchOne('SELECT ksef_reference FROM invoicing_invoice WHERE id = ?', [$invoiceId]);
        self::assertIsString($reference);

        // The fake decides by the moment of the sending in the reference: moving it back ends the processing at once.
        $this->control->executeStatement("UPDATE invoicing_invoice SET ksef_reference = '20260101000000' || substr(ksef_reference, 15) WHERE id = ?", [$invoiceId]);
        self::assertSuccess(ConcurrentCommands::run($this->control, [self::received(new CheckKsefStatus($invoiceId)), self::received(new CheckKsefStatus($invoiceId))]));

        self::assertSame(['ksef_status' => 'accepted', 'version' => 3], $this->state($invoiceId), 'accepted once');
        $acceptedReference = $this->control->fetchOne('SELECT ksef_reference FROM invoicing_invoice WHERE id = ?', [$invoiceId]);
        self::assertIsString($acceptedReference);
        self::assertSame(substr($reference, 14), substr($acceptedReference, 14), 'the reference of the one sending');
    }

    /**
     * The messages of KSeF are routed to `scheduled`: each participant handles its copy at once, as a worker does.
     */
    private static function received(object $message): Envelope
    {
        return new Envelope($message, [new ReceivedStamp('scheduled')]);
    }

    /**
     * @param list<Outcome> $outcomes
     */
    private static function assertSuccess(array $outcomes): void
    {
        self::assertSame([], array_values(array_map(
            static fn (Outcome $outcome): string => $outcome->kind.' '.$outcome->message,
            array_filter($outcomes, static fn (Outcome $outcome): bool => Outcome::SUCCESS !== $outcome->kind),
        )));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $invoiceId): array
    {
        $row = $this->control->fetchAssociative('SELECT ksef_status, version FROM invoicing_invoice WHERE id = ?', [$invoiceId]);
        self::assertIsArray($row);

        return $row;
    }
}
