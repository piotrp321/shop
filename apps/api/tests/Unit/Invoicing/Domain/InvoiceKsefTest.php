<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Domain;

use App\Invoicing\Domain\Buyer;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefRejection;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\KsefTransitionNotAllowed;
use App\Invoicing\Domain\OrderReference;
use App\Invoicing\Domain\RateSummary;
use App\Invoicing\Domain\Seller;
use PHPUnit\Framework\TestCase;

final class InvoiceKsefTest extends TestCase
{
    private const string INVOICE = '0192f0c4-7c1a-7c4e-9a6e-00000000f001';
    private const string CORRECTION = '0192f0c4-7c1a-7c4e-9a6e-00000000f002';
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';

    public function testAQueuedDocumentIsSentThenAccepted(): void
    {
        $invoice = self::invoice();

        $invoice->sentToKsef('20261106100000-1234563218-0100001AF629');

        self::assertSame(KsefStatus::Pending, $invoice->ksefStatus());
        self::assertSame('20261106100000-1234563218-0100001AF629', $invoice->ksef()?->reference);
        self::assertSame(2, $invoice->version());

        $invoice->acceptedInKsef(self::number(), new \DateTimeImmutable('2026-11-06 10:00:02+00:00'));

        self::assertSame(KsefStatus::Accepted, $invoice->ksefStatus());
        self::assertSame(self::number()->toString(), $invoice->ksef()?->number?->toString());
        self::assertEquals(new \DateTimeImmutable('2026-11-06 10:00:02+00:00'), $invoice->ksef()->acceptedAt);
        self::assertSame('20261106100000-1234563218-0100001AF629', $invoice->ksef()->reference);
        self::assertSame(3, $invoice->version());
    }

    public function testARejectedDocumentKeepsTheReasonAndIsQueuedAgainOnRetry(): void
    {
        $invoice = self::invoice();
        $invoice->sentToKsef('ref-1');

        $invoice->rejectedInKsef(KsefRejection::of(450, 'Błąd weryfikacji semantyki dokumentu'));

        self::assertSame(KsefStatus::Rejected, $invoice->ksefStatus());
        self::assertSame(450, $invoice->ksef()?->rejection?->code);
        self::assertSame(3, $invoice->version());

        $invoice->retryInKsef();

        self::assertSame(KsefStatus::Queued, $invoice->ksefStatus());
        self::assertNull($invoice->ksef());
        self::assertSame(4, $invoice->version());
    }

    /**
     * @return iterable<string, array{KsefStatus, \Closure(Invoice): void}>
     */
    public static function transitionsOutOfState(): iterable
    {
        $send = static fn (Invoice $invoice) => $invoice->sentToKsef('ref-2');
        $accept = static fn (Invoice $invoice) => $invoice->acceptedInKsef(self::number(), new \DateTimeImmutable());
        $reject = static fn (Invoice $invoice) => $invoice->rejectedInKsef(KsefRejection::of(450, 'Błąd'));
        $retry = static fn (Invoice $invoice) => $invoice->retryInKsef();

        foreach ([KsefStatus::Off, KsefStatus::Waiting, KsefStatus::Pending, KsefStatus::Accepted, KsefStatus::Rejected] as $status) {
            yield 'send '.$status->value => [$status, $send];
        }
        foreach ([KsefStatus::Off, KsefStatus::Queued, KsefStatus::Waiting, KsefStatus::Accepted, KsefStatus::Rejected] as $status) {
            yield 'accept '.$status->value => [$status, $accept];
            yield 'reject '.$status->value => [$status, $reject];
        }
        foreach ([KsefStatus::Off, KsefStatus::Queued, KsefStatus::Waiting, KsefStatus::Pending, KsefStatus::Accepted] as $status) {
            yield 'retry '.$status->value => [$status, $retry];
        }
    }

    /**
     * @param \Closure(Invoice): void $transition
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('transitionsOutOfState')]
    public function testATransitionOutOfItsStateIsRefusedWithoutAChange(KsefStatus $status, \Closure $transition): void
    {
        $invoice = self::invoice($status);

        try {
            $transition($invoice);
            self::fail('The transition was allowed.');
        } catch (KsefTransitionNotAllowed) {
        }

        self::assertSame($status, $invoice->ksefStatus());
        self::assertSame(1, $invoice->version());
    }

    public function testAWaitingCorrectionIsQueuedOnceTheInvoiceItCorrectsIsAccepted(): void
    {
        $invoice = self::invoice();
        $correction = $invoice->correctToZero(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $invoice->buyer(), new \DateTimeImmutable('2026-11-06 11:00:00+00:00'), true);
        self::assertSame(KsefStatus::Waiting, $correction->ksefStatus());
        self::assertFalse($correction->queueAfter($invoice));
        $invoice->sentToKsef('ref-1');
        self::assertFalse($correction->queueAfter($invoice));

        $invoice->acceptedInKsef(self::number(), new \DateTimeImmutable('2026-11-06 10:00:02+00:00'));

        self::assertTrue($correction->queueAfter($invoice));
        self::assertSame(KsefStatus::Queued, $correction->ksefStatus());
        self::assertSame(2, $correction->version());
        self::assertFalse($correction->queueAfter($invoice), 'A queued correction is not queued twice.');
        self::assertSame(2, $correction->version());
    }

    public function testACorrectionIsNotQueuedAfterAnotherInvoice(): void
    {
        $invoice = self::invoice();
        $correction = $invoice->correctToZero(InvoiceId::fromString(self::CORRECTION), InvoiceNumber::of('KOR/2026/11', 1), $invoice->buyer(), new \DateTimeImmutable('2026-11-06 11:00:00+00:00'), true);
        $other = self::invoice(KsefStatus::Accepted, '0192f0c4-7c1a-7c4e-9a6e-00000000f009');

        self::assertFalse($correction->queueAfter($other));
        self::assertSame(KsefStatus::Waiting, $correction->ksefStatus());
    }

    private static function number(): KsefNumber
    {
        return KsefNumber::of('1234563218', new \DateTimeImmutable('2026-11-06 10:00:02+00:00'), '0100001AF629');
    }

    private static function invoice(?KsefStatus $status = null, string $id = self::INVOICE): Invoice
    {
        $invoice = Invoice::issue(
            InvoiceId::fromString($id),
            InvoiceNumber::of('FV/2026/11', 7),
            new OrderReference(self::ORDER, 'R-100001', new \DateTimeImmutable('2026-11-05 12:00:00+00:00'), 'kc-1', false, 2_360),
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            Buyer::person('Jan Kowalski', 'Długa 1', '00-950', 'Warszawa', 'PL'),
            'jan@example.com',
            [InvoiceLine::of('Kubek', 2, 1_230, 2_300, 100, 2_360)],
            [new RateSummary(2_300, 2_360, 1_919, 441)],
            new \DateTimeImmutable('2026-11-05 23:30:00+00:00'),
            new \DateTimeImmutable('2026-11-05 12:10:00+00:00'),
            true,
            new \DateTimeImmutable('2026-11-06 10:00:00+00:00'),
        );
        $invoice->releaseEvents();
        if (null === $status) {
            return $invoice;
        }

        return Invoice::reconstitute($invoice->id(), $invoice->kind(), $invoice->number(), $invoice->order(), $invoice->seller(), $invoice->buyer(), $invoice->buyerEmail(), $invoice->lines(), $invoice->rates(), $invoice->issuedAt(), $invoice->saleDate(), $invoice->paidAt(), null, null, null, $status, 1);
    }
}
