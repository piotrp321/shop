<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\Command\CheckKsefStatus;
use App\Invoicing\Application\Command\CorrectInvoiceBuyer;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Application\Command\RetryKsefSubmission;
use App\Invoicing\Application\Command\SubmitToKsef;
use App\Invoicing\Application\Port\KsefXml;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefTransitionNotAllowed;
use App\Invoicing\Infrastructure\Ksef\FakeKsefGateway;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * F18 (docs/features/invoicing/spec.md, "KSeF") through command.bus on shop_test, rolled back after each test: the
 * states of a document in the fake KSeF, the messages each state change writes to `scheduled` (in memory here) and the
 * messages that do not fit the state doing nothing.
 */
final class KsefSubmissionTest extends KernelTestCase
{
    public function testAQueuedInvoiceIsSentProcessedAndAccepted(): void
    {
        $invoiceId = $this->issuedInvoice();

        $this->dispatch(new SubmitToKsef($invoiceId));

        $pending = $this->document($invoiceId);
        self::assertSame(['pending', 2], [$pending['ksef_status'], $pending['version']]);
        self::assertIsString($pending['ksef_reference']);
        self::assertSame([[CheckKsefStatus::class, $invoiceId, 3_000]], $this->scheduled());

        $this->dispatch(new CheckKsefStatus($invoiceId));

        self::assertSame(['pending', 2], [$this->document($invoiceId)['ksef_status'], $this->document($invoiceId)['version']], 'still processed');
        self::assertCount(2, $this->scheduled(), 'checked again later');

        $this->processingEnded($invoiceId);
        $this->dispatch(new CheckKsefStatus($invoiceId));

        $accepted = $this->document($invoiceId);
        self::assertSame(['accepted', 3], [$accepted['ksef_status'], $accepted['version']]);
        self::assertIsString($accepted['ksef_number']);
        self::assertTrue(KsefNumber::isValid($accepted['ksef_number']));
        self::assertStringStartsWith('1234563218-', $accepted['ksef_number']);
        self::assertNotNull($accepted['ksef_accepted_at']);
        self::assertNull($accepted['ksef_error']);
    }

    public function testMessagesThatDoNotFitTheStateDoNothing(): void
    {
        $invoiceId = $this->issuedInvoice();
        $this->dispatch(new CheckKsefStatus($invoiceId));
        self::assertSame(['queued', 1], [$this->document($invoiceId)['ksef_status'], $this->document($invoiceId)['version']]);

        $this->dispatch(new SubmitToKsef($invoiceId));
        $this->dispatch(new SubmitToKsef($invoiceId));
        $this->processingEnded($invoiceId);
        $this->dispatch(new CheckKsefStatus($invoiceId));
        $this->dispatch(new CheckKsefStatus($invoiceId));
        $this->dispatch(new SubmitToKsef($invoiceId));
        $this->dispatch(new SubmitToKsef('0192f0c4-7c1a-7c4e-9a6e-00000000dead'));
        $this->dispatch(new CheckKsefStatus('nie-uuid'));

        self::assertSame(['accepted', 3], [$this->document($invoiceId)['ksef_status'], $this->document($invoiceId)['version']]);
        self::assertCount(1, $this->scheduled(), 'one check after the one sending');
    }

    public function testKsefOffLeavesTheDocumentOff(): void
    {
        $this->connection()->executeStatement('UPDATE configuration_shop_settings SET ksef_enabled = false');
        $invoiceId = $this->issuedInvoice();

        $this->dispatch(new SubmitToKsef($invoiceId));

        self::assertSame(['off', 1, null], [$this->document($invoiceId)['ksef_status'], $this->document($invoiceId)['version'], $this->document($invoiceId)['ksef_reference']]);
        self::assertSame([], $this->scheduled());
    }

    public function testSimulatedRejectionsRejectWithACodeAndARetryProcessesTheDocumentAgain(): void
    {
        $this->connection()->executeStatement('UPDATE configuration_shop_settings SET ksef_simulate_rejections = true');
        $invoiceId = $this->issuedInvoice();
        $this->dispatch(new SubmitToKsef($invoiceId));
        $this->processingEnded($invoiceId);

        $this->dispatch(new CheckKsefStatus($invoiceId));

        $rejected = $this->document($invoiceId);
        self::assertSame(['rejected', 3, null], [$rejected['ksef_status'], $rejected['version'], $rejected['ksef_number']]);
        self::assertSame(FakeKsefGateway::REJECTION_CODE.' '.FakeKsefGateway::REJECTION, $rejected['ksef_error']);

        $this->connection()->executeStatement('UPDATE configuration_shop_settings SET ksef_simulate_rejections = false');
        $this->dispatch(new RetryKsefSubmission($invoiceId));

        $queued = $this->document($invoiceId);
        self::assertSame(['queued', 4, null, null], [$queued['ksef_status'], $queued['version'], $queued['ksef_reference'], $queued['ksef_error']]);
        self::assertSame([SubmitToKsef::class, $invoiceId, null], $this->scheduled()[1]);
        $this->expectInner(KsefTransitionNotAllowed::class, fn () => $this->dispatch(new RetryKsefSubmission($invoiceId)));

        $this->dispatch(new SubmitToKsef($invoiceId));
        $this->processingEnded($invoiceId);
        $this->dispatch(new CheckKsefStatus($invoiceId));

        self::assertSame('accepted', $this->document($invoiceId)['ksef_status']);
    }

    public function testACorrectionWaitsForTheKsefNumberOfItsInvoiceAndRefersToIt(): void
    {
        $invoiceId = $this->issuedInvoice('{"type":"company","name":"Firma Żółw sp. z o.o.","nip":"5260250274","street":"Długa 2","postalCode":"00-951","city":"Kraków"}');
        $this->dispatch(new SubmitToKsef($invoiceId));
        $this->dispatch(new CorrectInvoiceBuyer($invoiceId, 2, 'company', 'Firma Żółw S.A.', '5260250274', 'Krótka 3', '00-952', 'Kraków'));
        $correctionId = $this->documents()[1]['id'];
        self::assertIsString($correctionId);
        self::assertSame('waiting', $this->document($correctionId)['ksef_status']);

        $this->dispatch(new SubmitToKsef($correctionId));
        self::assertSame('waiting', $this->document($correctionId)['ksef_status'], 'not sent before the invoice is accepted');

        $this->processingEnded($invoiceId);
        $this->dispatch(new CheckKsefStatus($invoiceId));

        self::assertSame(['queued', 2], [$this->document($correctionId)['ksef_status'], $this->document($correctionId)['version']]);
        self::assertContains([SubmitToKsef::class, $correctionId, null], $this->scheduled());

        $this->dispatch(new SubmitToKsef($correctionId));

        self::assertSame('pending', $this->document($correctionId)['ksef_status']);
        $number = $this->document($invoiceId)['ksef_number'];
        self::assertIsString($number);
        self::assertStringContainsString('<NrKSeFFaKorygowanej>'.$number.'</NrKSeFFaKorygowanej>', $this->xml($correctionId, $invoiceId));
    }

    private function issuedInvoice(?string $billingDetails = null): string
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection(), billingDetails: $billingDetails);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        $this->orderId = $orderId;
        $id = InvoicingFixture::invoices($this->connection(), $orderId)[0]['id'];
        self::assertIsString($id);

        return $id;
    }

    private string $orderId = '';

    /**
     * The fake decides by the moment of the sending in the reference: moving it back ends the processing at once.
     */
    private function processingEnded(string $invoiceId): void
    {
        $this->connection()->executeStatement("UPDATE invoicing_invoice SET ksef_reference = '20260101000000' || substr(ksef_reference, 15) WHERE id = ?", [$invoiceId]);
    }

    private function xml(string $documentId, string $correctedId): string
    {
        $documents = self::getContainer()->get(InvoiceRepository::class);
        \assert($documents instanceof InvoiceRepository);
        $byId = [];
        // ofOrder reads under FOR UPDATE: the test transaction (DAMA) is the one it needs.
        $this->connection()->beginTransaction();
        $read = $documents->ofOrder($this->orderId);
        $this->connection()->commit();
        foreach ($read as $document) {
            $byId[$document->id()->toString()] = $document;
        }
        $xml = self::getContainer()->get(KsefXml::class);
        \assert($xml instanceof KsefXml);

        return $xml->of($byId[$documentId], $byId[$correctedId]);
    }

    private function dispatch(object $command): void
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        // The messages of KSeF are routed to `scheduled`: handled at once here, as a worker does.
        $bus->dispatch($command instanceof SubmitToKsef || $command instanceof CheckKsefStatus ? new Envelope($command, [new ReceivedStamp('scheduled')]) : $command);
    }

    /**
     * @return list<array{class-string, string, int|null}> the messages of KSeF on `scheduled`: class, document, delay
     */
    private function scheduled(): array
    {
        $transport = self::getContainer()->get('messenger.transport.scheduled');
        \assert($transport instanceof InMemoryTransport);

        $messages = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SubmitToKsef || $message instanceof CheckKsefStatus) {
                $messages[] = [$message::class, $message->invoiceId, $envelope->last(DelayStamp::class)?->getDelay()];
            }
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $id): array
    {
        foreach ($this->documents() as $document) {
            if ($document['id'] === $id) {
                return $document;
            }
        }
        self::fail('No document '.$id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function documents(): array
    {
        return InvoicingFixture::invoices($this->connection(), $this->orderId);
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function expectInner(string $expected, \Closure $action): void
    {
        try {
            $action();
        } catch (\Throwable $failed) {
            self::assertInstanceOf($expected, $failed instanceof HandlerFailedException ? $failed->getPrevious() : $failed);

            return;
        }
        self::fail(\sprintf('Expected %s.', $expected));
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
