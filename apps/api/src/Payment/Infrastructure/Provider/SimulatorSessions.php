<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Provider;

use App\Payment\Application\PaymentProviderUnavailable;
use App\Payment\Application\SessionCancellation;
use App\Payment\Domain\ProviderPaymentId;
use App\PaymentSimulator\CancelOutcome;
use App\PaymentSimulator\CancelResult;
use App\PaymentSimulator\CancelTransaction;
use App\PaymentSimulator\Provider;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The cancellation of a session by the two demo adapters, which call the simulator in the process (spec: "Port PaymentProvider i adaptery"), in the
 * transaction of the command that starts or closes a payment: no HTTP, so no second thread of the API waits for them.
 */
final class SimulatorSessions
{
    /**
     * CancelTransaction of the simulator as a nested dispatch on command.bus (a savepoint of the caller's transaction).
     *
     * @throws PaymentProviderUnavailable the simulator has no such session
     */
    public static function cancel(MessageBusInterface $commandBus, ProviderPaymentId $session, Provider $provider): SessionCancellation
    {
        $outcome = $commandBus->dispatch(new CancelTransaction($session->toString(), $provider))->last(HandledStamp::class)?->getResult();
        \assert($outcome instanceof CancelOutcome);

        return match ($outcome->found ? $outcome->result : null) {
            CancelResult::Cancelled => SessionCancellation::Cancelled,
            CancelResult::Paid => SessionCancellation::AlreadyPaid,
            CancelResult::Rejected => SessionCancellation::AlreadyRejected,
            null => throw new PaymentProviderUnavailable(\sprintf('%s has no session %s.', $provider->value, $session->toString())),
        };
    }
}
