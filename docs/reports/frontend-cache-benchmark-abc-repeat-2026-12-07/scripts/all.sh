#!/bin/sh
# all.sh: run 2 (B, C, A) and run 3 (C, A, B), then the stack down (volumes kept) and the worktree back on 9b4bd85f.
S=/Users/pp/shop-load/cache-abc-repeat/scripts; L=/Users/pp/shop-load/cache-abc-repeat
for rv in ${RUNS:-R2:B R2:C R2:A R3:C R3:A R3:B}; do
  r=${rv%%:*}; v=${rv#*:}; echo "$(date '+%H:%M') start $r $v"
  sh $S/variant.sh $r $v > $L/$r-$v.log 2>&1; tail -1 $L/$r-$v.log
done
cd /Users/pp/Development/claude/shop/.claude/worktrees/perf-server && COMPOSE_PROFILES=replicas2,replicas4,checkout docker compose down > /dev/null 2>&1
git checkout -q --detach 9b4bd85f; echo "$(date '+%H:%M') ALL DONE"
