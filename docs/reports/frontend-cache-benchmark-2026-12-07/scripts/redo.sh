#!/bin/sh
# redo.sh <A|C>: the stack of the variant again (down without volumes, up), 90 s pause, drained scheduled queue, warm-up,
# a third steady and the invalidation run (after the mapping of published_at was added).
v=$1; S=/private/tmp/claude-501/s/426937647106/scratchpad/abc; L=/Users/pp/shop-load/cache-abc
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
cd "$wt" || exit 1
docker compose down > /dev/null 2>&1 || exit 1
case $v in A) c=8c2aa218 ;; *) c=f53ffad7 ;; esac
git checkout -q --detach $c || exit 1
STORE_MODE=production make up > $L/up-$v-redo.log 2>&1 || { echo "up failed"; tail -20 $L/up-$v-redo.log; exit 1; }
sleep 90
i=0; while [ $i -lt 40 ]; do
  n=$(docker compose exec -T postgres psql -U postgres -d shop -Atc "select count(*) from messenger_messages where queue_name='scheduled' and available_at < now() and delivered_at is null")
  [ "$n" -lt 50 ] && break; i=$((i+1)); sleep 15
done
sh $S/measure.sh $v warmup-redo warmup.js -e WARMUP_RATE=10 -e WARMUP_SECONDS=120 -e WARMUP_CHECKOUTS=1 -e RSC_NAVIGATION_SHARE=0.6 > /dev/null 2>&1
sh $S/measure.sh $v steady-rsc06-3 steady.js -e STEADY_RATE=25 -e STEADY_SECONDS=300 -e CHECKOUT_VUS=1 -e RSC_NAVIGATION_SHARE=0.6 > $L/$v-steady3.log 2>&1
sh $S/inval.sh $v > $L/inval-$v.log 2>&1
echo "REDO $v DONE"
