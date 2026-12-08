<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The payments in the panel (docs/features/payment/spec.md, „Zwroty płatności w panelu”): the refunds of payments, their
 * list and their completion, for administrators and support; the payments of an order for whoever sees orders
 * (administrators, support, warehouse). Decided on the staff roles of the backoffice token, through the security
 * contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class PaymentVoter extends Voter
{
    public const string MANAGE_PAYMENT_REFUNDS = 'MANAGE_PAYMENT_REFUNDS';
    public const string VIEW_ORDER_PAYMENTS = 'VIEW_ORDER_PAYMENTS';
    public const string EXPORT_PAYMENT_REFUNDS = 'EXPORT_PAYMENT_REFUNDS';

    private const array ROLES = [
        self::MANAGE_PAYMENT_REFUNDS => ['admin', 'support'],
        self::VIEW_ORDER_PAYMENTS => ['admin', 'support', 'warehouse'],
        self::EXPORT_PAYMENT_REFUNDS => ['admin', 'support'],
    ];

    protected function supports(string $attribute, mixed $subject): bool
    {
        return isset(self::ROLES[$attribute]);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof AuthenticatedStaffMember && [] !== array_intersect(self::ROLES[$attribute], $user->staffRoles());
    }
}
