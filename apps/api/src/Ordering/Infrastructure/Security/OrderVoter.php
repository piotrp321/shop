<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\StaffTransition;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * A status change of an order by a staff member, decided for its transition (the subject, a StaffTransition):
 * shipping and delivering need `orders.fulfil`, cancelling `orders.cancel`, a return `orders.return`
 * (docs/features/staff-rbac/spec.md, "Wymuszanie w API"). Without a transition the voter abstains, which denies;
 * PermissionVoter abstains on a subject, so no other permission grants a transition. The correction of the details of
 * an order (the subject, a BackofficeOrderView) needs `orders.edit` and an order whose details may be changed now
 * (docs/features/order-edit/spec.md, E3); the endpoint asks the permission alone, and the order answers with a 409.
 * Everything else about orders is a permission of the catalog without a subject.
 *
 * @extends Voter<string, StaffTransition|BackofficeOrderView>
 */
final class OrderVoter extends Voter
{
    public const string CHANGE_ORDER_STATUS = 'CHANGE_ORDER_STATUS';
    public const string EDIT_ORDER_DETAILS = 'EDIT_ORDER_DETAILS';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (self::CHANGE_ORDER_STATUS === $attribute && $subject instanceof StaffTransition)
            || (self::EDIT_ORDER_DETAILS === $attribute && $subject instanceof BackofficeOrderView);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof AuthenticatedStaffMember) {
            return false;
        }

        if ($subject instanceof BackofficeOrderView) {
            return $subject->detailsChangeable && $user->hasPermission(PermissionCatalog::ORDERS_EDIT);
        }

        return $user->hasPermission(match ($subject) {
            StaffTransition::Ship, StaffTransition::Deliver => PermissionCatalog::ORDERS_FULFIL,
            StaffTransition::Cancel => PermissionCatalog::ORDERS_CANCEL,
            StaffTransition::Return => PermissionCatalog::ORDERS_RETURN,
        });
    }
}
