#!/bin/bash
# Listing without a fault, N=32 for DUR: 5xx causes and TIME_WAIT sockets of the API towards ES (9200 = 23F0).
P=$(cd "$(dirname "$0")" && pwd)
docker rm -f pconn-p4 >/dev/null 2>&1
docker run -d --name pconn-p4 --network pconn_default -m 2g --env-file $P/api.env pconn-api-prod:${1:-a} >/dev/null; sleep 8
docker run --rm --network pconn_default -v $P/b:/b:ro -v $P/out:/out -u $(id -u):$(id -g) -e HOME=/tmp -e BASE=http://pconn-p4 -e KIND=${KIND:-listing} -e VUS=${VUS:-32} -e DUR=${DUR:-90s} grafana/k6:2.3.0@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8 run --quiet --summary-export=/out/tw.json /b/bench.js >/dev/null 2>&1 &
for i in 1 2 3 4 5 6; do sleep 15; echo "t=$((i*15))s tw_to_es=$(docker exec pconn-p4 sh -c "cat /proc/net/tcp" | awk '$3 ~ /:23F0$/ && $4=="06"' | wc -l) all_tw=$(docker exec pconn-p4 sh -c "cat /proc/net/tcp" | awk '$4=="06"' | wc -l) est_es=$(docker exec pconn-p4 sh -c "cat /proc/net/tcp" | awk '$3 ~ /:23F0$/ && $4=="01"' | wc -l)"; done
wait
echo "$(python3 $P/sum.py $P/out/tw.json)"
docker exec pconn-p4 cat /proc/sys/net/ipv4/ip_local_port_range
docker logs pconn-p4 2>&1 | grep -oE '"cause":"[a-z_]+"' | sort | uniq -c
docker logs pconn-p4 2>&1 | grep search_unavailable | head -1 | cut -c1-900
