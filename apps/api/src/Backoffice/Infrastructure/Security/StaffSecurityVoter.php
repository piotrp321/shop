<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The staff accounts and the login settings (the TOTP of the staff) are for administrators only, whatever their own
 * TOTP, towards any account, also their own (docs/features/admin-totp/spec.md, T9, W4).
 *
 * @extends Voter<string, null>
 */
final class StaffSecurityVoter extends Voter
{
    public const string MANAGE_STAFF_SECURITY = 'MANAGE_STAFF_SECURITY';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE_STAFF_SECURITY === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof StaffUser && \in_array('admin', $user->staffRoles(), true);
    }
}
