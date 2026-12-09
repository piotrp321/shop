<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Only an administrator or the warehouse receives, corrects and imports stock; reading and exporting (stock and
 * warehouses) need any staff role (the firewall of the panel). Decided on the staff roles of the backoffice token, through
 * the security contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class StockVoter extends Voter
{
    public const string MANAGE_STOCK = 'MANAGE_STOCK';
    public const string EXPORT_STOCK = 'EXPORT_STOCK';
    public const string EXPORT_WAREHOUSES = 'EXPORT_WAREHOUSES';
    public const string IMPORT_STOCK = 'IMPORT_STOCK';

    private const array ROLES = ['admin', 'warehouse'];

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::MANAGE_STOCK, self::EXPORT_STOCK, self::EXPORT_WAREHOUSES, self::IMPORT_STOCK], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof AuthenticatedStaffMember) {
            return false;
        }

        return \in_array($attribute, [self::EXPORT_STOCK, self::EXPORT_WAREHOUSES], true)
            ? [] !== $user->staffRoles()
            : [] !== array_intersect(self::ROLES, $user->staffRoles());
    }
}
