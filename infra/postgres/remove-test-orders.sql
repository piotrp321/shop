-- Removes test orders by number (infra/k8s/scripts/orders-remove.sh): psql -v numbers='R-1 R-2' -v apply=off|on.
-- Only a cancelled guest order with an address of example.com, example.org or example.net, never paid, without a discount code
-- and whose payments all failed or were cancelled is removed (a pending one may still be paid: payment:close-abandoned closes it first); any other number, or a number that does not exist, stops it without changes.
-- Goes: the order with its lines, delivery VAT, history, notifications and claim; its payments with their webhook events;
-- its released reservation with the lines. The stock and its movements stay: the reservation and its release are a part of
-- the history of the stock (their deltas cancel out), and the stock items match their last movement either way. With apply
-- off every statement runs and the transaction is rolled back, so the counts printed are what apply on would remove.
\set ON_ERROR_STOP on
BEGIN;
SELECT set_config('orders_remove.numbers', :'numbers', true) \gset
CREATE TEMP TABLE orders_remove_target ON COMMIT DROP AS
  SELECT o.id, o.number FROM ordering_order o
  WHERE o.number = ANY (string_to_array(current_setting('orders_remove.numbers'), ' '));
SELECT o.number, o.status, o.owner_type, o.cancellation_reason, to_char(o.placed_at AT TIME ZONE 'Europe/Warsaw', 'YYYY-MM-DD HH24:MI') AS placed_warsaw,
       split_part(o.email, '@', 2) AS domain, o.total_gross
  FROM ordering_order o JOIN orders_remove_target t ON t.id = o.id ORDER BY o.number;
DO $$
DECLARE
  requested int := cardinality(array_remove(string_to_array(current_setting('orders_remove.numbers'), ' '), ''));
  found int;
  refused text;
BEGIN
  SELECT count(*) INTO found FROM orders_remove_target;
  IF requested = 0 OR found <> requested THEN
    RAISE EXCEPTION 'orders-remove: % numbers given, % orders found: nothing changed', requested, found;
  END IF;
  SELECT string_agg(o.number, ', ') INTO refused FROM ordering_order o JOIN orders_remove_target t ON t.id = o.id
   WHERE o.status <> 'cancelled' OR o.owner_type <> 'guest' OR o.paid_at IS NOT NULL OR o.discount_code IS NOT NULL
      OR lower(split_part(o.email, '@', 2)) NOT IN ('example.com', 'example.org', 'example.net')
      OR EXISTS (SELECT 1 FROM payment_payment p WHERE p.order_id = o.id AND p.status NOT IN ('failed', 'cancelled'))
      OR EXISTS (SELECT 1 FROM inventory_reservation r WHERE r.reservation_key = o.id::text AND r.status <> 'released');
  IF refused IS NOT NULL THEN
    RAISE EXCEPTION 'orders-remove: not a cancelled, unpaid test order of a guest: %; nothing changed', refused;
  END IF;
END $$;
DELETE FROM payment_webhook_event WHERE payment_id IN (SELECT p.id FROM payment_payment p JOIN orders_remove_target t ON t.id = p.order_id);
DELETE FROM payment_payment WHERE order_id IN (SELECT id FROM orders_remove_target);
DELETE FROM inventory_reservation_line WHERE reservation_key IN (SELECT id::text FROM orders_remove_target);
DELETE FROM inventory_reservation WHERE reservation_key IN (SELECT id::text FROM orders_remove_target);
DELETE FROM ordering_order_notification WHERE order_id IN (SELECT id FROM orders_remove_target);
DELETE FROM ordering_order_status_change WHERE order_id IN (SELECT id FROM orders_remove_target);
DELETE FROM ordering_order_line WHERE order_id IN (SELECT id FROM orders_remove_target);
DELETE FROM ordering_order_delivery_vat WHERE order_id IN (SELECT id FROM orders_remove_target);
DELETE FROM ordering_order WHERE id IN (SELECT id FROM orders_remove_target);
\if :apply
COMMIT;
\else
ROLLBACK;
\endif
