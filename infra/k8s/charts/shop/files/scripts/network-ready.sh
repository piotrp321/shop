#!/bin/sh
# network-ready <host:port>...: waits until a TCP connection from this pod to each target succeeds (issue #1081), every 0.2 s,
# at most 180 s from the start for all targets together; then exits 1 with the target it could not reach. 180 s covers a restart
# of a service the pod uses (Elasticsearch and Keycloak take about 30 s to start, Postgres has 30 s to stop), not only the ~200 ms
# of the NetworkPolicy controller. The one source of the initContainer network-ready of the chart (shop.networkReady) and of the
# Jobs of scripts/measure.sh; busybox nc.
deadline=$(($(date +%s) + 180))
for target in "$@"; do
  tries=1
  until nc -z -w 1 "${target%:*}" "${target#*:}"; do
    if [ "$(date +%s)" -ge "$deadline" ]; then
      echo "network-ready: $target did not accept a connection from this pod within 180 s ($tries tries)" >&2
      exit 1
    fi
    tries=$((tries + 1))
    sleep 0.2
  done
  echo "network-ready: $target accepts connections from this pod (try $tries)"
done
