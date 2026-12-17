<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\Command\CorrectInvoiceBuyer;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Domain\BuyerNotCorrectable;
use App\Invoicing\Domain\InvoiceIssued;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceModifiedConcurrently;
use App\Invoicing\Domain\InvoiceNotCurrent;
use App\Invoicing\Domain\InvoiceNotFound;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Infrastructure\Persistence\Doctrine\Record\InvoiceRecord;
use App\Ordering\Domain\InvalidBillingDetails;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The correction of the buyer through command.bus on shop_test, rolled back after each test (F10): the same NIP
 * gives a correction of the data, another one a correction to zero and a new invoice, by the rules of the documents of
 * an order.
 */
final class CorrectInvoiceBuyerTest extends KernelTestCase
{
    private const string COMPANY = '{"type":"company","name":"Firma Żółw sp. z o.o.","nip":"5260250274","street":"Długa 2","postalCode":"00-951","city":"Kraków"}';

    public function testTheSameNipGivesACorrectionOfTheDataAndANewVersionOfTheInvoice(): void
    {
        $orderId = $this->invoicedOrder(self::COMPANY);
        $invoice = $this->documents($orderId)[0];

        $this->correct($invoice['id'], 1, 'company', 'Firma Żółw S.A.', '526-025-02-74', 'Krótka 3', '00-952', 'Kraków');

        [$corrected, $correction] = $this->documents($orderId);
        self::assertSame(2, $corrected['version']);
        self::assertSame('KOR', $correction['kind']);
        self::assertSame('buyer', $correction['correction_kind']);
        self::assertSame($invoice['id'], $correction['corrected_invoice_id']);
        self::assertIsInt($correction['sequence']);
        self::assertSame(InvoiceNumber::of(InvoiceNumber::seriesOf(InvoiceKind::Correction, new \DateTimeImmutable()), $correction['sequence'])->toString(), $correction['number']);
        self::assertEquals(['type' => 'company', 'name' => 'Firma Żółw S.A.', 'nip' => '5260250274', 'street' => 'Krótka 3', 'postalCode' => '00-952', 'city' => 'Kraków', 'country' => 'PL'], $correction['buyer']);
        self::assertSame([[], [], 0], [$correction['lines'], $correction['rates'], $correction['total_gross']]);
        self::assertSame('waiting', $correction['ksef_status']);
        self::assertSame([$correction['id']], $this->issuedEvents($orderId, skip: 1));
    }

    public function testAnotherNipGivesACorrectionToZeroAndANewInvoice(): void
    {
        $orderId = $this->invoicedOrder();
        $invoice = $this->documents($orderId)[0];

        $this->correct($invoice['id'], 1, 'company', 'Firma Żółw sp. z o.o.', '5260250274', 'Długa 2', '00-951', 'Kraków');

        [$corrected, $zero, $new] = $this->documents($orderId);
        self::assertSame(2, $corrected['version']);
        self::assertSame(['KOR', 'zero', $invoice['id']], [$zero['kind'], $zero['correction_kind'], $zero['corrected_invoice_id']]);
        self::assertIsInt($invoice['total_gross']);
        self::assertSame(-$invoice['total_gross'], $zero['total_gross']);
        self::assertSame($invoice['buyer'], $zero['buyer']);
        self::assertSame(['VAT', null], [$new['kind'], $new['corrected_invoice_id']]);
        self::assertSame('5260250274', $new['buyer_nip']);
        self::assertSame($invoice['total_gross'], $new['total_gross']);
        self::assertEquals($invoice['lines'], $new['lines']);
        self::assertSame($invoice['sale_date'], $new['sale_date']);
        self::assertSame([$zero['id'], $new['id']], $this->issuedEvents($orderId, skip: 1));

        $this->expectInner(InvoiceNotCurrent::class, fn () => $this->correct($invoice['id'], 2, 'person', 'Jan Kowalski', null, 'Długa 1', '00-950', 'Warszawa'));
        $this->correct($new['id'], 1, 'person', 'Jan Kowalski', null, 'Długa 1', '00-950', 'Warszawa');
        self::assertCount(5, $this->documents($orderId), 'the new invoice is the current one');
    }

    public function testTheCorrectionToZeroCarriesTheBuyerOfTheLastCorrectionOfTheData(): void
    {
        $orderId = $this->invoicedOrder(self::COMPANY);
        $invoice = $this->documents($orderId)[0];

        $this->correct($invoice['id'], 1, 'company', 'Firma Żółw S.A.', '5260250274', 'Krótka 3', '00-952', 'Kraków');
        $this->correct($invoice['id'], 2, 'company', 'Inna Firma sp. z o.o.', '1234563218', 'Prosta 5', '00-953', 'Gdańsk');

        [, $dataCorrection, $zero] = $this->documents($orderId);
        self::assertSame(['buyer', 'zero'], [$dataCorrection['correction_kind'], $zero['correction_kind']]);
        self::assertSame($dataCorrection['buyer'], $zero['buyer'], 'the zero correction cancels the invoice as the buyer was corrected last');
    }

    public function testTheRulesOfTheDocumentsRefuseTheCorrection(): void
    {
        $orderId = $this->invoicedOrder();
        $invoice = $this->documents($orderId)[0];

        $this->expectInner(InvoiceModifiedConcurrently::class, fn () => $this->correct($invoice['id'], 2, 'person', 'Jan Nowak', null, 'Długa 1', '00-950', 'Warszawa'));
        $this->expectInner(InvoiceNotFound::class, fn () => $this->correct('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', 1, 'person', 'Jan Nowak', null, 'Długa 1', '00-950', 'Warszawa'));
        $this->expectInner(InvoiceNotFound::class, fn () => $this->correct('not-an-id', 1, 'person', 'Jan Nowak', null, 'Długa 1', '00-950', 'Warszawa'));
        $this->expectInner(InvalidBillingDetails::class, fn () => $this->correct($invoice['id'], 1, 'company', 'Firma', '5260250275', 'Długa 2', '00-951', 'Kraków'));

        $this->connection()->executeStatement("UPDATE ordering_order SET status = 'returned', delivered_at = shipped_at, returned_at = shipped_at WHERE id = ?", [$orderId]);
        $this->connection()->executeStatement(
            "INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at) SELECT gen_random_uuid(), o.id, 1, now(), 'kc-staff-1', 'anna', 'Zwrot', jsonb_build_array(jsonb_build_object('variantId', l.variant_id, 'quantity', l.quantity)), o.total_gross, now() FROM ordering_order o JOIN ordering_order_line l ON l.order_id = o.id AND l.position = 0 WHERE o.id = ?",
            [$orderId],
        );
        $this->expectInner(BuyerNotCorrectable::class, fn () => $this->correct($invoice['id'], 1, 'company', 'Firma', '5260250274', 'Długa 2', '00-951', 'Kraków'));
        $this->correct($invoice['id'], 1, 'person', 'Jan Nowak', null, 'Długa 1', '00-950', 'Warszawa');
        self::assertCount(2, $this->documents($orderId), 'the same taxpayer is corrected after the return');
        self::assertCount(0, array_filter($this->documents($orderId), static fn (array $document): bool => 'zero' === $document['correction_kind']));
    }

    public function testTheDataOfTheInvoiceAfterTheRulesOfTheCheckoutAreRefusedWithoutADocument(): void
    {
        $orderId = $this->invoicedOrder(self::COMPANY);
        $invoice = $this->documents($orderId)[0];

        $this->expectInner(BuyerNotCorrectable::class, fn () => $this->correct($invoice['id'], 1, 'company', ' Firma Żółw sp. z o.o. ', '526-025-02-74', 'Długa 2 ', '00-951', ' Kraków'));
        self::assertCount(1, $this->documents($orderId));
        self::assertSame(1, $this->documents($orderId)[0]['version']);
    }

    public function testTheDocumentsAreReadFromTheDatabaseUnderTheLock(): void
    {
        $orderId = $this->invoicedOrder();
        $invoice = $this->documents($orderId)[0];
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertIsString($invoice['id']);
        $entityManager->find(InvoiceRecord::class, $invoice['id']); // loaded earlier in the same unit of work
        $this->connection()->executeStatement('UPDATE invoicing_invoice SET version = 2 WHERE order_id = ?', [$orderId]);

        $this->expectInner(InvoiceModifiedConcurrently::class, fn () => $this->correct($invoice['id'], 1, 'person', 'Jan Nowak', null, 'Długa 1', '00-950', 'Warszawa'));
    }

    private function invoicedOrder(?string $billingDetails = null): string
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection(), billingDetails: $billingDetails);
        $this->bus()->dispatch(new IssueInvoiceForOrder($orderId));

        return $orderId;
    }

    private function correct(mixed $invoiceId, int $version, string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): void
    {
        self::assertIsString($invoiceId);
        $this->bus()->dispatch(new CorrectInvoiceBuyer($invoiceId, $version, $type, $name, $nip, $street, $postalCode, $city));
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

    /**
     * @return list<array<string, mixed>>
     */
    private function documents(string $orderId): array
    {
        return InvoicingFixture::invoices($this->connection(), $orderId);
    }

    /**
     * The ids of the documents InvoiceIssued announced for the order, after the first $skip of them.
     *
     * @return list<string>
     */
    private function issuedEvents(string $orderId, int $skip): array
    {
        $outbox = self::getContainer()->get('messenger.transport.outbox');
        \assert($outbox instanceof InMemoryTransport);
        $ids = [];
        foreach ($outbox->getSent() as $envelope) {
            $event = $envelope->getMessage();
            if ($event instanceof InvoiceIssued && $event->orderId === $orderId) {
                $ids[$event->invoiceId] = $event->invoiceId;
            }
        }

        // Each event is stored once for `events` and once for `notifications`.
        return \array_slice(array_values($ids), $skip);
    }

    private function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
