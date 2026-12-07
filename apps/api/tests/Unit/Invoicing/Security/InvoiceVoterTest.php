<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Security;

use App\Backoffice\Infrastructure\Security\StaffUser;
use App\Customer\Infrastructure\Security\CustomerUser;
use App\Invoicing\Infrastructure\Security\InvoiceVoter;
use App\Invoicing\UI\Http\Backoffice\InvoiceAttributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * F16 of docs/features/invoicing/spec.md: the invoices are for administrators and support only.
 */
final class InvoiceVoterTest extends TestCase
{
    private const string STAFF_ID = 'f05dcc92-3f9f-41ba-a905-5325ece4a239';

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function staffRoles(): iterable
    {
        yield 'admin' => [['admin'], VoterInterface::ACCESS_GRANTED];
        yield 'support' => [['support'], VoterInterface::ACCESS_GRANTED];
        yield 'support among others' => [['warehouse', 'support'], VoterInterface::ACCESS_GRANTED];
        yield 'warehouse' => [['warehouse'], VoterInterface::ACCESS_DENIED];
        yield 'marketing' => [['marketing'], VoterInterface::ACCESS_DENIED];
        yield 'warehouse and marketing' => [['warehouse', 'marketing'], VoterInterface::ACCESS_DENIED];
        yield 'support in another case' => [['Support'], VoterInterface::ACCESS_DENIED];
        yield 'no staff role' => [[], VoterInterface::ACCESS_DENIED];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('staffRoles')]
    public function testOnlyAdministratorsAndSupportManageInvoices(array $roles, int $expected): void
    {
        self::assertSame($expected, $this->vote(new StaffUser(self::STAFF_ID, 'staff', $roles)));
    }

    public function testACustomerIsDenied(): void
    {
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(new CustomerUser('58276b79-2248-4817-8b28-5dbbb4f343ab', 'jan@example.com', 'Jan')));
    }

    public function testAnonymousIsDenied(): void
    {
        self::assertSame(VoterInterface::ACCESS_DENIED, new InvoiceVoter()->vote(new NullToken(), null, [InvoiceAttributes::MANAGE_INVOICES]));
    }

    public function testOtherAttributesAreNotVotedOn(): void
    {
        $token = new UsernamePasswordToken(new StaffUser(self::STAFF_ID, 'admin', ['admin']), 'admin', ['ROLE_STAFF']);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, new InvoiceVoter()->vote($token, null, ['MANAGE_PAYMENT_REFUNDS']));
    }

    private function vote(UserInterface $user): int
    {
        return new InvoiceVoter()->vote(new UsernamePasswordToken($user, 'main', $user->getRoles()), null, [InvoiceAttributes::MANAGE_INVOICES]);
    }
}
