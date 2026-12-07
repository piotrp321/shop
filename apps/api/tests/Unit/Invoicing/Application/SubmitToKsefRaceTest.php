<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Application;

use App\Invoicing\Application\Command\SubmitToKsef;
use App\Invoicing\Application\Command\SubmitToKsefHandler;
use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Application\Port\KsefAnswer;
use App\Invoicing\Application\Port\KsefGateway;
use App\Invoicing\Application\Port\KsefQueue;
use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use App\Invoicing\Infrastructure\Ksef\Fa3Xml;
use PHPUnit\Framework\TestCase;

/**
 * SubmitToKsef, the race of two copies of the message for one document: the copy B finds the document, the copy A then
 * sends it and commits before B takes the lock of the order. B reads the document anew under the lock, finds it pending
 * and sends nothing: KSeF gets the document once, which no rollback could undo.
 */
final class SubmitToKsefRaceTest extends TestCase
{
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';
    private const string INVOICE = '0192f0c4-7c1a-7c4e-9a6e-00000000f001';

    public function testACopyCommittedBetweenTheLookupAndTheLockIsNotSentAgain(): void
    {
        $invoices = new class([self::invoice()]) implements InvoiceRepository {
            /** @param list<Invoice> $stored */
            public function __construct(private array $stored)
            {
            }

            public function add(Invoice $invoice): void
            {
                $this->stored[] = $invoice;
            }

            public function orderOf(InvoiceId $id): string
            {
                return SubmitToKsefRaceTest::orderId();
            }

            public function forDisplay(InvoiceId $id): ?Invoice
            {
                throw new \LogicException('Not read here.');
            }

            public function forOrder(string $orderId): array
            {
                throw new \LogicException('Not read here.');
            }

            public function save(Invoice $invoice): void
            {
                $this->stored = array_map(static fn (Invoice $stored): Invoice => $stored->id()->equals($invoice->id()) ? clone $invoice : $stored, $this->stored);
            }

            public function ofOrder(string $orderId): array
            {
                return array_map(static fn (Invoice $stored): Invoice => clone $stored, $this->stored);
            }

            public function nextSequence(string $series): int
            {
                return 1;
            }
        };
        $gateway = new class implements KsefGateway {
            /** @var list<string> */
            public array $sent = [];

            public function submit(string $sellerNip, string $xml): string
            {
                $this->sent[] = $xml;

                return '20261106100000-1234563218-0100001AF62'.\count($this->sent);
            }

            public function status(string $reference): KsefAnswer
            {
                return KsefAnswer::processing();
            }
        };
        $queue = new class implements KsefQueue {
            public int $checks = 0;

            public function submit(InvoiceId $id): void
            {
            }

            public function checkStatus(InvoiceId $id): void
            {
                ++$this->checks;
            }
        };
        $handlerA = new SubmitToKsefHandler($invoices, self::locks(static function (): void {}), new Fa3Xml(), $gateway, $queue);
        // The copy A runs to its commit after the lookup of B and before the lock of B.
        $handlerB = new SubmitToKsefHandler($invoices, self::locks(static fn () => $handlerA(new SubmitToKsef(self::INVOICE))), new Fa3Xml(), $gateway, $queue);

        $handlerB(new SubmitToKsef(self::INVOICE));

        self::assertCount(1, $gateway->sent, 'sent once');
        self::assertSame(1, $queue->checks);
        self::assertSame(KsefStatus::Pending, $invoices->ofOrder(self::ORDER)[0]->ksefStatus());
        self::assertSame(2, $invoices->ofOrder(self::ORDER)[0]->version());
    }

    public static function orderId(): string
    {
        return self::ORDER;
    }

    /**
     * @param \Closure(): void $beforeTheFirstLock
     */
    private static function locks(\Closure $beforeTheFirstLock): InvoiceLocks
    {
        return new class($beforeTheFirstLock) implements InvoiceLocks {
            private bool $done = false;

            public function __construct(private readonly \Closure $beforeTheFirstLock)
            {
            }

            public function lockOrder(string $orderId): void
            {
                if (!$this->done) {
                    $this->done = true;
                    ($this->beforeTheFirstLock)();
                }
            }

            public function lockSeries(array $series): void
            {
            }
        };
    }

    private static function invoice(): Invoice
    {
        return Invoice::reconstitute(
            InvoiceId::fromString(self::INVOICE),
            InvoiceKind::Vat,
            InvoiceNumber::of('FV/2026/11', 7),
            new OrderReference(self::ORDER, 'R-100001', new \DateTimeImmutable('2026-11-01 08:00:00+00:00'), null, false, 1_230),
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'),
            null,
            [InvoiceLine::stored('Kubek', 1, 1_230, 2_300, 0, 1_230)],
            [new RateSummary(2_300, 1_230, 1_000, 230)],
            new \DateTimeImmutable('2026-11-06 10:00:00+00:00'),
            new \DateTimeImmutable('2026-11-05'),
            null,
            null,
            null,
            null,
            KsefStatus::Queued,
            1,
        );
    }
}
