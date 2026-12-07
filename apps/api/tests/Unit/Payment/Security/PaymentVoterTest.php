<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment\Security;

use App\Backoffice\Infrastructure\Security\StaffUser;
use App\Payment\Infrastructure\Security\PaymentVoter;
use App\Payment\UI\Http\Backoffice\PaymentAttributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class PaymentVoterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>, int}>
     */
    public static function votes(): iterable
    {
        foreach ([PaymentAttributes::MANAGE_PAYMENT_REFUNDS, PaymentAttributes::EXPORT_PAYMENT_REFUNDS] as $refunds) {
            yield "$refunds: admin" => [$refunds, ['admin'], VoterInterface::ACCESS_GRANTED];
            yield "$refunds: support" => [$refunds, ['support'], VoterInterface::ACCESS_GRANTED];
            yield "$refunds: warehouse and marketing" => [$refunds, ['warehouse', 'marketing'], VoterInterface::ACCESS_DENIED];
            yield "$refunds: no staff role" => [$refunds, [], VoterInterface::ACCESS_DENIED];
        }
        yield 'the payments of an order: warehouse' => [PaymentAttributes::VIEW_ORDER_PAYMENTS, ['warehouse'], VoterInterface::ACCESS_GRANTED];
        yield 'the payments of an order: marketing' => [PaymentAttributes::VIEW_ORDER_PAYMENTS, ['marketing'], VoterInterface::ACCESS_DENIED];
        yield 'another attribute' => ['MANAGE_PROMOTIONS', ['admin'], VoterInterface::ACCESS_ABSTAIN];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('votes')]
    public function testTheRefundsAreOfAnAdministratorAndSupport(string $attribute, array $roles, int $expected): void
    {
        $user = new StaffUser('f05dcc92-3f9f-41ba-a905-5325ece4a239', 'staff', $roles);

        self::assertSame($expected, new PaymentVoter()->vote(new UsernamePasswordToken($user, 'main', $user->getRoles()), null, [$attribute]));
    }
}
