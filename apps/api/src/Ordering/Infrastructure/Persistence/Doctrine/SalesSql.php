<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

/**
 * The SQL expressions of the sales read models (ordering_sales_hour, ordering_sales_product_day), the only definition of
 * each: the addition of a payment or a refund and the rebuild from the orders use them, so they always agree. The sales
 * are the goods after the discounts without the delivery (docs/features/delivery/spec.md, P14); a refund counts its
 * goods part (docs/features/sales-reports/spec.md, "Definicje").
 */
final class SalesSql
{
    /** The time zone of the days of the sales. */
    public const string TIME_ZONE = 'Europe/Warsaw';

    /** The first key of the advisory lock of a day of ordering_sales_product_day; the second is the day (DAY_LOCK). */
    public const int DAY_LOCK_CLASS = 1_360;

    /**
     * The start of the hour (UTC) of a moment: whole hours of UTC are whole hours of the Polish clock too.
     */
    public static function hourOf(string $moment): string
    {
        return \sprintf("date_bin('1 hour', %s, TIMESTAMPTZ '2000-01-01 00:00:00+00')", $moment);
    }

    /**
     * The day of the Polish calendar of a moment.
     */
    public static function dayOf(string $moment): string
    {
        return \sprintf("CAST((%s) AT TIME ZONE '%s' AS date)", $moment, self::TIME_ZONE);
    }

    /**
     * The second key of the advisory lock of a day (an int4: the days since 2000-01-01).
     */
    public static function dayLock(string $day): string
    {
        return \sprintf("(%s - DATE '2000-01-01')", $day);
    }

    /**
     * One of the 16 shards of an order id (uuid): the low four bits of its last byte, random in a UUID v7.
     */
    public static function shardOf(string $orderId): string
    {
        return \sprintf('(get_byte(uuid_send(%s), 15) & 15)', $orderId);
    }

    /** The gross of the goods of the order aliased $o. */
    public static function goodsGross(string $o): string
    {
        return \sprintf('(%1$s.total_gross - %1$s.delivery_gross)', $o);
    }

    /** The net of the goods of the order aliased $o. */
    public static function goodsNet(string $o): string
    {
        return \sprintf('(%1$s.total_net - %1$s.delivery_net)', $o);
    }

    /** The pieces of the order aliased $o. */
    public static function pieces(string $o): string
    {
        return \sprintf('(SELECT COALESCE(SUM(l.quantity), 0) FROM ordering_order_line l WHERE l.order_id = %s.id)', $o);
    }

    /**
     * The goods part of the refund of the cancellation of the order aliased $o: the refund is its gross with the
     * delivery (Order::cancelByStaff).
     */
    public static function cancellationRefundGross(string $o): string
    {
        return \sprintf('GREATEST(%1$s.refund_amount - %1$s.delivery_gross, 0)', $o);
    }

    /**
     * The goods part of the refund of the return aliased $r of the order aliased $o: the delivery is refunded with the
     * return after which every piece came back (Order::returnRefund), the last return of a returned order.
     */
    public static function returnRefundGross(string $r, string $o): string
    {
        return \sprintf(
            'GREATEST(%1$s.refund_amount - CASE WHEN %2$s.returned_at IS NOT NULL AND %1$s.sequence = (SELECT MAX(x.sequence) FROM ordering_order_return x WHERE x.order_id = %2$s.id) THEN %2$s.delivery_gross ELSE 0 END, 0)',
            $r,
            $o,
        );
    }

    /**
     * The net of the goods part of the refund of the cancellation of the order aliased $o: the cancellation refunds
     * every line, so it is the net of its goods.
     */
    public static function cancellationRefundNet(string $o): string
    {
        return \sprintf('CASE WHEN %s > 0 THEN %s ELSE 0 END', self::cancellationRefundGross($o), self::goodsNet($o));
    }

    /**
     * The net of the goods of the return aliased $r of the order aliased $o: for every line it returns, the net of the
     * line × pieces returned up to it / ordered less the same before it, rounded half up, as Order::returnRefund takes
     * the gross (so each line keeps its own VAT rate).
     */
    public static function returnRefundNet(string $r, string $o): string
    {
        return \sprintf(
            "(SELECT COALESCE(SUM((2 * l.line_net * (b.pieces + CAST(e->>'quantity' AS int)) + l.quantity) / (2 * l.quantity) - (2 * l.line_net * b.pieces + l.quantity) / (2 * l.quantity)), 0)
              FROM jsonb_array_elements(%1\$s.lines) AS e
              JOIN ordering_order_line l ON l.order_id = %2\$s.id AND l.variant_id = CAST(e->>'variantId' AS uuid)
              CROSS JOIN LATERAL (
                  SELECT COALESCE(SUM(CAST(x_e->>'quantity' AS int)), 0) AS pieces
                  FROM ordering_order_return x CROSS JOIN jsonb_array_elements(x.lines) AS x_e
                  WHERE x.order_id = %2\$s.id AND x.sequence < %1\$s.sequence AND x_e->>'variantId' = e->>'variantId'
              ) AS b)",
            $r,
            $o,
        );
    }
}
