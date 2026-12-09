<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Security;

use App\Backoffice\Infrastructure\Security\StaffUser;
use App\Customer\Infrastructure\Security\CustomerUser;
use App\Inventory\Infrastructure\Security\StockVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class StockVoterTest extends TestCase
{
    private const string STAFF_ID = 'f05dcc92-3f9f-41ba-a905-5325ece4a239';

    /**
     * @return iterable<string, array{list<string>, int, int}> roles, manage, export
     */
    public static function staffRoles(): iterable
    {
        yield 'admin' => [['admin'], VoterInterface::ACCESS_GRANTED, VoterInterface::ACCESS_GRANTED];
        yield 'warehouse' => [['warehouse'], VoterInterface::ACCESS_GRANTED, VoterInterface::ACCESS_GRANTED];
        yield 'support' => [['support'], VoterInterface::ACCESS_DENIED, VoterInterface::ACCESS_GRANTED];
        yield 'marketing' => [['marketing'], VoterInterface::ACCESS_DENIED, VoterInterface::ACCESS_GRANTED];
        yield 'no staff role' => [[], VoterInterface::ACCESS_DENIED, VoterInterface::ACCESS_DENIED];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('staffRoles')]
    public function testAdminAndWarehouseManageAndImportAndEveryStaffRoleExports(array $roles, int $manage, int $export): void
    {
        $user = new StaffUser(self::STAFF_ID, 'staff', $roles);

        self::assertSame($manage, $this->vote($user, StockVoter::MANAGE_STOCK));
        self::assertSame($manage, $this->vote($user, StockVoter::IMPORT_STOCK));
        self::assertSame($export, $this->vote($user, StockVoter::EXPORT_STOCK));
        self::assertSame($export, $this->vote($user, StockVoter::EXPORT_WAREHOUSES));
    }

    public function testACustomerAndAnonymousAreDenied(): void
    {
        $customer = new CustomerUser('58276b79-2248-4817-8b28-5dbbb4f343ab', 'jan@example.com', 'Jan');

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($customer, StockVoter::EXPORT_STOCK));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($customer, StockVoter::EXPORT_WAREHOUSES));
        self::assertSame(VoterInterface::ACCESS_DENIED, (new StockVoter())->vote(new NullToken(), null, [StockVoter::EXPORT_STOCK]));
    }

    public function testOtherAttributesAreNotVotedOn(): void
    {
        $token = new UsernamePasswordToken(new StaffUser(self::STAFF_ID, 'admin', ['admin']), 'admin', ['ROLE_STAFF']);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, (new StockVoter())->vote($token, null, ['CHANGE_PRICE']));
    }

    private function vote(UserInterface $user, string $attribute): int
    {
        return (new StockVoter())->vote(new UsernamePasswordToken($user, 'admin', $user->getRoles()), null, [$attribute]);
    }
}
