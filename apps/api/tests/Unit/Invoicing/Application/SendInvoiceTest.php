<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Application;

use App\Invoicing\Application\EventHandler\SendInvoice;
use App\Invoicing\Application\InvoiceDocument;
use App\Invoicing\Application\InvoiceDocuments;
use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\InvoicePdf;
use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceIssued;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use App\Tests\Support\InMemoryNotificationLedger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * SendInvoice (docs/features/invoicing/spec.md, F11): the branches the flow on RabbitMQ and Mailpit does not force
 * cheaply. A document without an address claims and sends nothing, an unknown one is not retried, and a document is
 * emailed once with the PDF of that document.
 */
final class SendInvoiceTest extends TestCase
{
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-00000000f001';
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';

    private InMemoryNotificationLedger $ledger;
    private SpyInvoiceMailer $mailer;

    protected function setUp(): void
    {
        $this->ledger = new InMemoryNotificationLedger();
        $this->mailer = new SpyInvoiceMailer();
    }

    public function testADocumentIsEmailedOnceWithItsPdf(): void
    {
        $handler = $this->handler(self::invoice('jan@example.com'));

        $handler(self::event());
        $handler(self::event());

        self::assertSame([['FV/2026/11/000007', 'jan@example.com', 'PDF FV-2026-11-000007.pdf']], $this->mailer->sent);
        self::assertNotNull($this->ledger->sentAt(self::ID, SendInvoice::KIND));
    }

    public function testADocumentWithoutAnAddressClaimsAndSendsNothing(): void
    {
        ($this->handler(self::invoice(null)))(self::event());

        self::assertSame([], $this->mailer->sent);
        self::assertFalse($this->ledger->touched(self::ID));
    }

    public function testAnUnknownDocumentIsNotRetried(): void
    {
        $this->expectException(UnrecoverableMessageHandlingException::class);

        ($this->handler(null))(self::event());
    }

    private function handler(?Invoice $invoice): SendInvoice
    {
        return new SendInvoice(
            new InvoiceDocuments(new class($invoice) implements InvoiceRepository {
                public function __construct(private readonly ?Invoice $invoice)
                {
                }

                public function add(Invoice $invoice): void
                {
                }

                public function orderOf(InvoiceId $id): ?string
                {
                    return $this->invoice?->order()->orderId;
                }

                public function forDisplay(InvoiceId $id): ?Invoice
                {
                    return $this->invoice?->id()->equals($id) ? $this->invoice : null;
                }

                public function forCustomerOrder(string $customerId, string $orderId): array
                {
                    return [];
                }

                public function save(Invoice $invoice): void
                {
                }

                public function ofOrder(string $orderId): array
                {
                    return null === $this->invoice ? [] : [$this->invoice];
                }

                public function nextSequence(string $series): int
                {
                    return 1;
                }
            }),
            new class implements InvoicePdf {
                public function render(InvoiceDocument $document): string
                {
                    return 'PDF '.$document->fileName();
                }
            },
            $this->mailer,
            $this->ledger,
            new class implements Clock {
                public function now(): \DateTimeImmutable
                {
                    return new \DateTimeImmutable('2026-11-06 10:00:00+00:00');
                }
            },
        );
    }

    private static function event(): InvoiceIssued
    {
        return new InvoiceIssued(self::ID, self::ORDER, new \DateTimeImmutable('2026-11-06 10:00:00+00:00'));
    }

    private static function invoice(?string $email): Invoice
    {
        $invoice = Invoice::issue(
            InvoiceId::fromString(self::ID),
            InvoiceNumber::of('FV/2026/11', 7),
            new OrderReference(self::ORDER, 'R-100001', new \DateTimeImmutable('2026-11-05 12:00:00+00:00'), 'kc-1', false, 2_360),
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'),
            $email,
            [InvoiceLine::of('Kubek', 2, 1_230, 2_300, 100, 2_360)],
            [new RateSummary(2_300, 2_360, 1_919, 441)],
            new \DateTimeImmutable('2026-11-05 23:30:00+00:00'),
            null,
            false,
            new \DateTimeImmutable('2026-11-06 10:00:00+00:00'),
        );
        $invoice->releaseEvents();

        return $invoice;
    }
}
