# lib.sh: helpers for the experiments on fpw-api (stack fpworker).
SLUG=buty-szosowe-tarvik-asfalt-200
P() { docker exec fpworker-postgres-1 psql -U postgres -d shop -Atc "$1"; }
IP() { docker inspect fpw-api --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}'; }
# burst <n> <path>: n parallel GETs, counts of status codes
burst() { docker run --rm --network fpworker_default --entrypoint sh curlimages/curl:8.11.1 -c "for i in \$(seq 1 $1); do curl -s -o /dev/null -m 30 -w '%{http_code}\n' -H \"CF-Connecting-IP: 10.9.\$((i%250)).\$((i%250+1))\" http://fpw-api$2 & done; wait" | sort | uniq -c | tr -s ' \n' ' '; }
backends() { P "select coalesce(string_agg(state||':'||n, ' '), 'none') from (select state, count(*) n from pg_stat_activity where client_addr = '$(IP)' group by state) s"; }
metric() { docker run --rm --network fpworker_default curlimages/curl:8.11.1 -s http://fpw-api:9180/metrics | grep -E "^frankenphp_$1" | tr '\n' ' '; }
CAT=19b465a8-8132-5a41-abb4-b81c90a69103
# unlimit: drop the counters of the rate limiter (the Redis of the stack fpworker holds nothing else)
unlimit() { docker exec -e REDISCLI_AUTH="$(grep '^REDIS_PASSWORD=' $(dirname "$0")/api.env | cut -d= -f2-)" fpworker-redis-1 redis-cli flushdb >/dev/null; }
