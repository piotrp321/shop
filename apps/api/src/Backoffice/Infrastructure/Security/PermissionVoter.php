<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Decides a permission of the catalog without a subject: granted when it is among the effective permissions of the
 * staff member of the request (docs/features/staff-rbac/spec.md, "Wymuszanie w API"). With a subject it abstains, so
 * under the `affirmative` strategy it never grants what depends on an object or a state: such a decision has its own
 * attribute and the voter of its module (e.g. CHANGE_ORDER_STATUS of OrderVoter).
 *
 * @extends Voter<string, null>
 */
final class PermissionVoter extends Voter
{
    public function supportsAttribute(string $attribute): bool
    {
        return PermissionCatalog::has($attribute);
    }

    public function supportsType(string $subjectType): bool
    {
        return 'null' === $subjectType;
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return null === $subject && PermissionCatalog::has($attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof AuthenticatedStaffMember && $user->hasPermission($attribute);
    }
}
