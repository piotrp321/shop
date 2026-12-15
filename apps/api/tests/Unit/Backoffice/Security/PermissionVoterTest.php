<?php

declare(strict_types=1);

namespace App\Tests\Unit\Backoffice\Security;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Infrastructure\Security\PermissionVoter;
use App\Backoffice\Infrastructure\Security\StaffUser;
use App\Ordering\Domain\StaffTransition;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * A permission of the catalog without a subject is granted exactly when the staff member has it; with a subject the
 * voter abstains, so what depends on an object or a state is never granted by a permission alone.
 */
final class PermissionVoterTest extends TestCase
{
    public function testGrantsAPermissionOfTheMemberAndDeniesAnother(): void
    {
        $member = new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'anna', false, [PermissionCatalog::ORDERS_VIEW]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($member, PermissionCatalog::ORDERS_VIEW, null));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($member, PermissionCatalog::ORDERS_CANCEL, null));
    }

    public function testAbstainsWithASubjectAndOnAttributesOutsideTheCatalog(): void
    {
        $superadmin = new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'anna', true, []);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($superadmin, PermissionCatalog::ORDERS_CANCEL, StaffTransition::Cancel));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($superadmin, 'CHANGE_ORDER_STATUS', null));
    }

    private function vote(StaffUser $user, string $attribute, mixed $subject): int
    {
        return new PermissionVoter()->vote(new UsernamePasswordToken($user, 'admin', $user->getRoles()), $subject, [$attribute]);
    }
}
