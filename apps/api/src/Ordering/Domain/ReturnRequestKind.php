<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

/**
 * What a customer asks for: the withdrawal from the contract (a return within 14 days of the delivery) or a complaint
 * about a defect (within 24 months). An accepted request of either kind ends in a return of the order with its refund.
 */
enum ReturnRequestKind: string
{
    case Withdrawal = 'withdrawal';
    case Complaint = 'complaint';

    /**
     * The name in the emails, in the nominative.
     */
    public function label(): string
    {
        return match ($this) {
            self::Withdrawal => 'zwrot',
            self::Complaint => 'reklamacja',
        };
    }
}
