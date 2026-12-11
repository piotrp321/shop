<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Administrators and marketing read the reviews in the panel and approve or reject them (docs/features/reviews/spec.md,
 * D5). Decided on the staff roles of the backoffice token, through the security contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class ReviewVoter extends Voter
{
    public const string MODERATE_REVIEWS = 'MODERATE_REVIEWS';

    private const array MODERATORS = ['admin', 'marketing'];

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MODERATE_REVIEWS === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof AuthenticatedStaffMember && [] !== array_intersect(self::MODERATORS, $user->staffRoles());
    }
}
