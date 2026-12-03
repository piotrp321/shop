#!/bin/sh
# E3b: after an exception that escaped the kernel with an open transaction, does the next request (a cart created) persist?
set -u
. "$(dirname "$0")/lib.sh"
curlx() { docker run --rm --network fpworker_default curlimages/curl:8.11.1 -s -m 20 "$@"; }
unlimit; echo "throw: $(curlx -o /dev/null -w '%{http_code}' -H 'X-E3: throw' -H 'CF-Connecting-IP: 10.5.0.1' http://fpw-api/api/v1/products/$SLUG)"
ID=$(curlx -X POST -H 'Content-Type: application/json' -H 'CF-Connecting-IP: 10.5.0.2' --data-binary '{}' http://fpw-api/api/v1/guest-carts | sed -E 's/.*"id":"([^"]+)".*/\1/')
sleep 1
echo "cart $ID created (201); rows in the database: $(P "select count(*) from cart_cart where id = '$ID'") locks=$(P "select count(*) from pg_locks where locktype = 'advisory' and objid = 7")"
