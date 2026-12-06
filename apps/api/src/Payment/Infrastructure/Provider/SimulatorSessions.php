<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Provider;

use App\Payment\Application\PaymentProviderUnavailable;
use App\Payment\Application\SessionCancellation;
use App\Payment\Domain\ProviderPaymentId;
use App\PaymentSimulator\CancelResult;
use App\PaymentSimulator\Provider;
use App\PaymentSimulator\Sessions;

/**
 * The cancellation of a session by the two demo adapters, which call the simulator in the process (spec: "Port PaymentProvider i adaptery"), in the
 * transaction of the command that starts or closes a payment: no HTTP, so no second thread of the API waits for them.
 */
final class SimulatorSessions
{
    /**
     * @throws PaymentProviderUnavailable the simulator has no such session
     */
    public static function cancel(Sessions $simulator, ProviderPaymentId $session, Provider $provider): SessionCancellation
    {
        return match ($simulator->cancel($session->toString(), $provider)) {
            CancelResult::Cancelled => SessionCancellation::Cancelled,
            CancelResult::Paid => SessionCancellation::AlreadyPaid,
            CancelResult::Rejected => SessionCancellation::AlreadyRejected,
            null => throw new PaymentProviderUnavailable(\sprintf('%s has no session %s.', $provider->value, $session->toString())),
        };
    }
}
