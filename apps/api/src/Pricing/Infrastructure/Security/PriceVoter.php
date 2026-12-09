<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Only an administrator changes and imports prices; reading and exporting them needs any staff role. Decided on the staff roles of the
 * backoffice token, through the security contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class PriceVoter extends Voter
{
    public const string CHANGE_PRICE = 'CHANGE_PRICE';
    public const string EXPORT_PRICES = 'EXPORT_PRICES';
    public const string IMPORT_PRICES = 'IMPORT_PRICES';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::CHANGE_PRICE, self::EXPORT_PRICES, self::IMPORT_PRICES], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof AuthenticatedStaffMember) {
            return false;
        }

        return self::EXPORT_PRICES === $attribute
            ? [] !== $user->staffRoles()
            : \in_array('admin', $user->staffRoles(), true);
    }
}
