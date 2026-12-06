<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Payments written straight into payment_payment for the tests that read them (the refunds of the panel, the
 * payments of an order, the queue of the dashboard).
 */
final class StoredPaymentFixture
{
    public static function noPayments(Connection $connection): void
    {
        $connection->executeStatement('DELETE FROM payment_webhook_event');
        $connection->executeStatement('DELETE FROM payment_payment');
    }

    /**
     * A payment of the order of 1 230 grosze with one minute between its execution and its completion; a succeeded
     * one was executed 10 minutes after its creation.
     *
     * @param array{string, string}|null              $refund     the reason and the moment it became required
     * @param array{string, string, string|null}|null $completion the moment, the username and the note
     *
     * @return string the payment id
     */
    public static function payment(Connection $connection, string $orderId, string $status = 'succeeded', string $createdAt = '2026-11-05 12:00:00+00:00', ?array $refund = null, ?array $completion = null): string
    {
        $id = Uuid::v7()->toRfc4122();
        $created = new \DateTimeImmutable($createdAt);
        $connection->insert('payment_payment', [
            'id' => $id,
            'order_id' => $orderId,
            'provider' => 'demo-transfer',
            'amount' => 1_230,
            'currency' => 'PLN',
            'status' => $status,
            'provider_payment_id' => 'tx_'.$id,
            'redirect_url' => 'http://localhost/pay/'.$id,
            'idempotency_key' => 'refunds-'.$id,
            'request_fingerprint' => str_repeat('a', 64),
            'created_at' => $created->format('Y-m-d H:i:sP'),
            'completed_at' => 'pending' === $status ? null : $created->modify('+11 minutes')->format('Y-m-d H:i:sP'),
            'executed_at' => 'succeeded' === $status ? $created->modify('+10 minutes')->format('Y-m-d H:i:sP') : null,
            'refund_required_reason' => $refund[0] ?? null,
            'refund_required_at' => $refund[1] ?? null,
            'refund_completed_at' => $completion[0] ?? null,
            'refund_completed_by_staff_id' => null === $completion ? null : 'kc-staff-1',
            'refund_completed_by_username' => $completion[1] ?? null,
            'refund_note' => $completion[2] ?? null,
        ]);

        return $id;
    }
}
