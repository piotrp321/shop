<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Only an administrator and marketing read, create, change and export discount codes (D1; CSV export: docs/features/csv-transfer/spec.md, U2): the codes are not data of the other
 * staff roles (SA-32). Decided on the staff roles of the backoffice token, through the security contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class DiscountCodeVoter extends Voter
{
    public const string MANAGE_DISCOUNT_CODES = 'MANAGE_DISCOUNT_CODES';
    public const string EXPORT_DISCOUNT_CODES = 'EXPORT_DISCOUNT_CODES';

    private const array MANAGERS = ['admin', 'marketing'];

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE_DISCOUNT_CODES === $attribute || self::EXPORT_DISCOUNT_CODES === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof AuthenticatedStaffMember && [] !== array_intersect(self::MANAGERS, $user->staffRoles());
    }
}
