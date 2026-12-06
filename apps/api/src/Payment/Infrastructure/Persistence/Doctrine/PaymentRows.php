<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Persistence\Doctrine;

use App\Payment\Application\Query\RefundCompletionView;
use App\Payment\Application\Query\RefundView;

/**
 * The columns of a row of payment_payment read with DBAL, for the read handlers of the panel.
 */
final class PaymentRows
{
    /**
     * @param array<string, mixed> $row
     */
    public static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!\is_string($value)) {
            throw new \LogicException(\sprintf('The column %s is a text.', $column));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function integer(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (!\is_int($value) && !(\is_string($value) && is_numeric($value))) {
            throw new \LogicException(\sprintf('The column %s is a number.', $column));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function moment(array $row, string $column): ?\DateTimeImmutable
    {
        $value = $row[$column] ?? null;

        return null === $value ? null : new \DateTimeImmutable(self::text($row, $column));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function optionalText(array $row, string $column): ?string
    {
        return null === ($row[$column] ?? null) ? null : self::text($row, $column);
    }

    /**
     * The refund of the payment of the row, null when it needs none.
     *
     * @param array<string, mixed> $row
     */
    public static function refund(array $row): ?RefundView
    {
        $reason = self::optionalText($row, 'refund_required_reason');
        if (null === $reason) {
            return null;
        }
        $completedAt = self::moment($row, 'refund_completed_at');

        return new RefundView(
            $reason,
            self::moment($row, 'refund_required_at') ?? throw new \LogicException('A required refund has its moment.'),
            null === $completedAt ? null : new RefundCompletionView($completedAt, self::text($row, 'refund_completed_by_username'), self::optionalText($row, 'refund_note')),
        );
    }
}
