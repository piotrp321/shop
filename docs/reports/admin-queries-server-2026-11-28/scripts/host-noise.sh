#!/bin/sh
# CPU% of the containers outside perf-server, every 5 s, until the stop file exists.
while [ ! -e "$2" ]; do
  printf '%s %s\n' "$(date +%H:%M:%S)" "$(docker stats --no-stream --format '{{.Name}} {{.CPUPerc}}' | grep -v '^perf-server' | awk '{gsub("%","",$2); s+=$2; if ($2+0>50) top=top" "$1"="$2} END {printf "%.0f%s", s, top}')" >> "$1"
  sleep 5
done
