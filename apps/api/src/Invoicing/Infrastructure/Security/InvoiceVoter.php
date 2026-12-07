<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Security;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The invoices in the panel (docs/features/invoicing/spec.md, F16): the list, the card, the files and the actions of a
 * document, and the documents of an order, for administrators and support only. Decided on the staff roles of the
 * backoffice token, through the security contract of Backoffice.
 *
 * @extends Voter<string, null>
 */
final class InvoiceVoter extends Voter
{
    public const string MANAGE_INVOICES = 'MANAGE_INVOICES';

    private const array ROLES = ['admin', 'support'];

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE_INVOICES === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof AuthenticatedStaffMember && [] !== array_intersect(self::ROLES, $user->staffRoles());
    }
}
