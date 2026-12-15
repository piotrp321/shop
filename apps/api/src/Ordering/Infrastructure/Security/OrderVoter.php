<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Domain\StaffTransition;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * A status change of an order by a staff member, decided for its transition (the subject, a StaffTransition):
 * shipping and delivering need `orders.fulfil`, cancelling `orders.cancel`, a return `orders.return`
 * (docs/features/staff-rbac/spec.md, "Wymuszanie w API"). Without a transition the voter abstains, which denies;
 * PermissionVoter abstains on a subject, so no other permission grants a transition. Everything else about orders is a
 * permission of the catalog without a subject.
 *
 * @extends Voter<string, StaffTransition>
 */
final class OrderVoter extends Voter
{
    public const string CHANGE_ORDER_STATUS = 'CHANGE_ORDER_STATUS';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::CHANGE_ORDER_STATUS === $attribute && $subject instanceof StaffTransition;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof AuthenticatedStaffMember) {
            return false;
        }

        return $user->hasPermission(match ($subject) {
            StaffTransition::Ship, StaffTransition::Deliver => PermissionCatalog::ORDERS_FULFIL,
            StaffTransition::Cancel => PermissionCatalog::ORDERS_CANCEL,
            StaffTransition::Return => PermissionCatalog::ORDERS_RETURN,
        });
    }
}
