<?php

declare(strict_types=1);

namespace App\Configuration\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The only place of the rule of the roles for the shop settings (docs/features/invoicing/spec.md, D11): only an
 * administrator reads and changes them, like the delivery methods. Decided on the staff roles of the backoffice
 * token, through the security contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class ConfigurationVoter extends Voter
{
    public const string MANAGE_SHOP_SETTINGS = 'MANAGE_SHOP_SETTINGS';

    private const string MANAGER = 'admin';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE_SHOP_SETTINGS === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof AuthenticatedStaffMember && \in_array(self::MANAGER, $user->staffRoles(), true);
    }
}
