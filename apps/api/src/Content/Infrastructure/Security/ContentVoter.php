<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Administrators and marketing change the banners, the sections, the featured categories and the information pages of
 * the store (docs/features/content/spec.md), the roles that change products. Decided on the staff roles of the
 * backoffice token, through the security contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class ContentVoter extends Voter
{
    public const string MANAGE_CONTENT = 'MANAGE_CONTENT';

    private const array MANAGERS = ['admin', 'marketing'];

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE_CONTENT === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof AuthenticatedStaffMember && [] !== array_intersect(self::MANAGERS, $user->staffRoles());
    }
}
