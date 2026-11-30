#!/bin/sh
# w13.sh <out-file>: consistency of the variants of the scenario (variants.txt) on perf-server: per variant physical,
# reserved, the sum of the lines of active reservations, and the orders placed since the start mark of the order scenario
# with their lines. Run before and after the scenario and compare: reserved - active must not change, 0 <= reserved <= physical.
set -eu
S=$(cd "$(dirname "$0")" && pwd)
IDS=$(tr ',\n' '  ' <"$S/variants.txt" | xargs -n1 | sed "s/.*/'&'/" | paste -sd, -)
docker exec perf-server-postgres-1 psql -U shop -d shop -At -F '	' -c "
select si.variant_id, si.physical, si.reserved,
       coalesce((select sum(l.quantity) from inventory_reservation_line l join inventory_reservation r using (reservation_key)
                 where l.variant_id = si.variant_id and r.status = 'active'), 0) as active
from inventory_stock_item si where si.variant_id in ($IDS) order by 1" >"$1"
docker exec perf-server-postgres-1 psql -U shop -d shop -At -c "
select 'orders_since_mark='||count(*),
       'orders_total_mismatch='||count(*) filter (where o.total_gross <> coalesce((select sum(line_gross) from ordering_order_line l where l.order_id=o.id),0) - coalesce(o.discount_gross,0) + coalesce(o.delivery_gross,0)),
       'orders_without_lines='||count(*) filter (where not exists (select 1 from ordering_order_line l where l.order_id=o.id))
from ordering_order o where o.placed_at >= coalesce((select to_timestamp(nullif('${MARK:-}','')::double precision)), now())"
