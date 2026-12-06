<?php

declare(strict_types=1);

namespace App\Payment\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The payment has no refund to complete: it was never marked for one, or the refund is completed already.
 */
final class PaymentRefundNotPending extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/payment-refund-not-pending';

    public function __construct()
    {
        parent::__construct('Ta płatność nie ma zwrotu do wykonania.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
