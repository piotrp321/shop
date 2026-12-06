<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Payment\Application\Query\PaymentRefundCursor;
use App\Payment\Application\Query\PaymentRefundState;
use Symfony\Component\Uid\Uuid;

/**
 * Rows of the input contract of the operations of Payment.
 */
final class PaymentCases
{
    private const string BODY = '{"provider":"demo-transfer"}';
    private const string REFUNDS = 'GET /api/v1/admin/payment-refunds';
    private const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';

    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        // The guest reaches the order with its access token; without it the start is the 404 of an unknown order.
        yield from IdempotencyKeyRows::of('POST /api/v1/orders/{orderId}/payments', null, 'guestOrder', self::BODY, ['Order-Access-Token' => '{accessToken}']);
        yield from IdempotencyKeyRows::of('POST /api/v1/me/orders/{orderId}/payments', InputCase::CUSTOMER, 'customerOrder', self::BODY);

        $staff = InputCase::STAFF;
        $none = InputContractFixtures::NONE;
        $cursor = new PaymentRefundCursor(PaymentRefundState::Pending, new \DateTimeImmutable(), Uuid::v7()->toRfc4122())->encode();
        yield from ValidatorRows::perPage(self::REFUNDS, $staff, $none, 100);
        yield from ValidatorRows::after(self::REFUNDS, $staff, $none, $cursor);
        yield InputCase::query(self::REFUNDS, $staff, $none, 'after', 'after=abc', 'after='.$cursor, 'after=abc', [['after', self::BAD_CURSOR]]);
        yield ValidatorRows::ofAnotherKind(self::REFUNDS, $staff, $none, 'state', 'state=completed', 'Stan zwrotów może mieć tylko wartość pending albo completed.');
        yield InputCase::query(self::REFUNDS, $staff, $none, 'state', 'state=unknown', 'state=completed', 'state=unknown', [['state', 'Stan zwrotów może mieć tylko wartość pending albo completed.']]);
    }
}
