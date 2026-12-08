#!/bin/sh
# variant.sh <B|C>: the stack of f53ffad7 for the variant (down without volumes, up), 90 s pause and the drained scheduled queue,
# then the reads (warm-up, steady, ramp), a second steady and the invalidation run.
v=$1; S=/private/tmp/claude-501/s/426937647106/scratchpad/abc; L=/Users/pp/shop-load/cache-abc
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
cd "$wt" || exit 1
docker compose down || exit 1
git checkout -q --detach f53ffad7 || exit 1
if [ "$v" = B ]; then export STORE_ISR_CACHE=off VARNISH_SIZE=512M; fi
STORE_MODE=production make up > $L/up-$v.log 2>&1 || { echo "up failed"; tail -20 $L/up-$v.log; exit 1; }
[ "$v" = B ] && docker compose stop redis-cache
docker compose exec -T store printenv STORE_ISR_CACHE; docker compose exec -T varnish printenv VARNISH_SIZE
sleep 90
i=0; while [ $i -lt 40 ]; do
  n=$(docker compose exec -T postgres psql -U postgres -d shop -Atc "select count(*) from messenger_messages where queue_name='scheduled' and available_at < now() and delivered_at is null")
  [ "$n" -lt 50 ] && break; i=$((i+1)); sleep 15
done
echo "scheduled due before the runs: $n"
sh $S/reads.sh $v > $L/reads-$v.log 2>&1
sh $S/measure.sh $v steady-rsc06-2 steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 > $L/$v-steady2.log 2>&1
sh $S/inval.sh $v > $L/inval-$v.log 2>&1
echo "VARIANT $v DONE"
