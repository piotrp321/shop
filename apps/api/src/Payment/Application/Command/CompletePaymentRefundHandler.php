<?php

declare(strict_types=1);

namespace App\Payment\Application\Command;

use App\Payment\Application\Audit\PaymentAudit;
use App\Payment\Application\PaymentNotFound;
use App\Payment\Application\Port\Clock;
use App\Payment\Application\Query\RefundCompletionView;
use App\Payment\Domain\PaymentId;
use App\Payment\Domain\PaymentRefundNotPending;
use App\Payment\Domain\PaymentRepository;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The payment is read anew under the lock of its row, so of two completions at once the second sees the first and is
 * refused; the clock is read under the lock.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CompletePaymentRefundHandler
{
    public function __construct(
        private PaymentRepository $payments,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws PaymentNotFound         no payment of the id, also an id that is no id
     * @throws PaymentRefundNotPending the payment needs no refund, or it is done already
     */
    public function __invoke(CompletePaymentRefund $command): RefundCompletionView
    {
        try {
            $id = PaymentId::fromString($command->paymentId);
        } catch (\InvalidArgumentException) {
            throw new PaymentNotFound();
        }
        $payment = $this->payments->lock($id) ?? throw new PaymentNotFound();
        $before = PaymentAudit::refundValues($payment);
        $payment->completeRefund($command->staffId, $command->staffUsername, $command->note, $this->clock->now());
        $this->payments->save($payment);
        $this->audit->record(AuditChange::action(PaymentAudit::refund(), $payment->id()->toString(), $payment->orderId()->toString(), PaymentAudit::REFUND_COMPLETED, $before, PaymentAudit::refundValues($payment)));

        $completion = $payment->refundCompletion() ?? throw new \LogicException('A completed refund has its completion.');

        return new RefundCompletionView($completion->completedAt, $completion->staffUsername, $completion->note);
    }
}
