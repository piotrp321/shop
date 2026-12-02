#!/bin/sh
# Like run3.sh, with an action on perf4b-redis during the load: restart | pause10 (docker pause for 10 s).
set -u
S=$(cd "$(dirname "$0")/.." && pwd); E=$S/e992
( sleep "$4"; case "$5" in restart) docker restart -t 0 perf4b-redis >/dev/null;; pause10) docker pause perf4b-redis >/dev/null; sleep 10; docker unpause perf4b-redis >/dev/null;; esac ) &
"$E/run3.sh" "$1" "$2" "$3"
wait
