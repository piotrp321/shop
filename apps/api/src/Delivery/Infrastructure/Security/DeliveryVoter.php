<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The staff who see the orders (administrator, support, warehouse) read the list of the delivery methods, the filter
 * of the order list (docs/features/order-management/spec.md); only an administrator changes and exports them (P7, W1; CSV export: docs/features/csv-transfer/spec.md, U2). Decided on the staff roles of the backoffice
 * token, through the security contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class DeliveryVoter extends Voter
{
    public const string MANAGE_DELIVERY_METHODS = 'MANAGE_DELIVERY_METHODS';
    public const string EXPORT_DELIVERY_METHODS = 'EXPORT_DELIVERY_METHODS';
    public const string LIST_DELIVERY_METHODS = 'LIST_DELIVERY_METHODS';

    private const string MANAGER = 'admin';
    private const array READERS = ['admin', 'support', 'warehouse'];

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::MANAGE_DELIVERY_METHODS, self::EXPORT_DELIVERY_METHODS, self::LIST_DELIVERY_METHODS], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof AuthenticatedStaffMember) {
            return false;
        }
        $roles = self::LIST_DELIVERY_METHODS === $attribute ? self::READERS : [self::MANAGER];

        return [] !== array_intersect($roles, $user->staffRoles());
    }
}
