#!/bin/sh
# shellcheck disable=SC2154 # usage is defined by the script that sources this file
# Sourced by generate.sh, open.sh, close.sh, reindex.sh, accounts.sh, measure.sh and smoke.sh after tools.sh (docs/features/demo-scale/spec.md): what
# they read before the cluster, the cluster through kubectl (KUBECONFIG, KUBE_NETWORK) in the namespace $namespace, the state of the
# shop (open or closed) and the probe of the public addresses. The caller defines usage <message> (exit 2).
#
#   read_environment            KUBECONFIG, KUBE_NETWORK, KUBE_NAMESPACE and the seconds of GENERATE_CLOSE_WAIT (120), GENERATE_OPEN_WAIT
#                               (300), GENERATE_POLL (30), GENERATE_PROBE_POLL (5)
#   read_probe_environment      GENERATE_PROBE_URL and GENERATE_PROBE_HOST (open.sh and close.sh; generate.sh never touches the shop)
#   kc <arguments>              kubectl in the namespace
#   active_jobs [all]           the Jobs of the namespace that run (neither Complete nor Failed), separated by spaces; without all, a
#                               Job owned by one of the CronJobs of the short checks (check_cronjobs: order-expiry, every 5 minutes for
#                               at most 600 s, and sitemap-generate, every hour) is not counted. The owner decides, not
#                               the name: a Job made by hand counts. They may run while the data is replaced: order-expiry changes only
#                               new orders past their deadline and pending payments, which the generator never writes
#                               (docs/features/demo-data/spec.md, P8), and sitemap-generate only reads the keys of the products and writes the
#                               sitemap files to Garage, which the generator writes again at its end
#   probe <closed|open> <s>     0 once every address says <state> in one round, 1 when <s> seconds passed first (probe_report: the
#                               last round). 502, 503 and 504 are closed, a code below 500 is open; any other code and no answer are
#                               a failed reading, tried again, never closed or open.
#
# The state of the shop is the podSelector of the NetworkPolicy public-entry (charts/shop/templates/network-policies.yaml): the only
# row that lets Traefik reach the API, Varnish and the store. Open: it equals the JSON of its annotation shop/open-selector. Closed:
# {"matchLabels":{"shop/closed":"true"}}, which selects no pod, so those addresses answer 502 while Keycloak, the panel, imgproxy
# and the files of Garage stay reachable through their own rows. NetworkPolicies only add permissions, so there is no rule to make
# or delete. Argo CD ignores /spec/podSelector of public-entry and syncs with RespectIgnoreDifferences, so a sync keeps the
# switched selector; a policy that was recreated (deleted by hand) comes back open.
#
#   shop_state                  prints open or closed; fails when public-entry cannot be read or matches neither
#   close_shop, open_shop       replace /spec/podSelector of public-entry (open_shop from the annotation) and delete a legacy
#                               NetworkPolicy shop-closed that an older make close left
#
# shellcheck disable=SC2034 # close_wait, open_wait and poll are read by the scripts that source this file
read_environment() {
  require_kubeconfig "${0##*/}"
  namespace="${KUBE_NAMESPACE:-shop}"
  for setting in GENERATE_CLOSE_WAIT GENERATE_OPEN_WAIT GENERATE_POLL GENERATE_PROBE_POLL; do
    case "$(printenv "$setting" || true)" in
      *[!0-9]*) usage "$setting must be a whole number of seconds" ;;
    esac
  done
  close_wait="${GENERATE_CLOSE_WAIT:-120}" open_wait="${GENERATE_OPEN_WAIT:-300}"
  poll="${GENERATE_POLL:-30}" probe_poll="${GENERATE_PROBE_POLL:-5}"
}

read_probe_environment() {
  probe_urls="${GENERATE_PROBE_URL:-}" probe_hosts="${GENERATE_PROBE_HOST:-}"
  url_count=0 host_count=0
  for probe_url in $probe_urls; do
    printf '%s\n' "$probe_url" | grep -Eqx 'https?://[A-Za-z0-9.:-]+(/[^[:space:]]*)?' ||
      usage "GENERATE_PROBE_URL: '$probe_url' is not an http or https address"
    url_count=$((url_count + 1))
  done
  [ "$url_count" -gt 0 ] ||
    usage "set GENERATE_PROBE_URL to the public addresses of the shop, separated by spaces (on the server 'https://api.worf.pl/ https://store.worf.pl/')"
  for probe_host in $probe_hosts; do
    printf '%s\n' "$probe_host" | grep -Eqx '[A-Za-z0-9.:-]+' || usage "GENERATE_PROBE_HOST: '$probe_host' is not a host name"
    host_count=$((host_count + 1))
  done
  [ "$host_count" -eq 0 ] || [ "$host_count" -eq "$url_count" ] ||
    usage "GENERATE_PROBE_HOST has $host_count host(s) for $url_count address(es) of GENERATE_PROBE_URL: one per address, in the same order"
}

kc() { kubectl -n "$namespace" "$@"; }

# The CronJobs of the short checks: the expiry of the orders, and the files of the sitemap (its Job only reads the keys of the
# products and writes the files to Garage, and the generator writes them again).
check_cronjobs="order-expiry sitemap-generate"

active_jobs() {
  kc get jobs -o json | py -c '
import json, sys
checks = set() if sys.argv[2] == "all" else set(sys.argv[1].split())
print(" ".join(j["metadata"]["name"] for j in json.load(sys.stdin)["items"]
    if not {c.get("type") for c in (j.get("status", {}).get("conditions") or []) if c.get("status") == "True"} & {"Complete", "Failed"}
    and not any(o.get("kind") == "CronJob" and o.get("name") in checks for o in j["metadata"].get("ownerReferences") or [])))' "$check_cronjobs" "${1:-}"
}

closed_selector='{"matchLabels":{"shop/closed":"true"}}'

shop_state() {
  kc get networkpolicy public-entry -o json | py -c '
import json, sys
policy = json.load(sys.stdin)
current = policy["spec"]["podSelector"]
if current == {"matchLabels": {"shop/closed": "true"}}:
    print("closed")
elif current == json.loads(policy["metadata"]["annotations"]["shop/open-selector"]):
    print("open")
else:
    sys.exit(1)'
}

# switch_shop <closed|open>
switch_shop() {
  if [ "$1" = closed ]; then
    switch_selector="$closed_selector"
  else
    # The annotation is the JSON of the selector.
    switch_selector="$(kc get networkpolicy public-entry -o json | py -c '
import json, sys
print(json.dumps(json.loads(json.load(sys.stdin)["metadata"]["annotations"]["shop/open-selector"])))')" || return 1
  fi
  kc patch networkpolicy public-entry --type=json -p "[{\"op\":\"replace\",\"path\":\"/spec/podSelector\",\"value\":$switch_selector}]" > /dev/null &&
    kc delete networkpolicy shop-closed --ignore-not-found > /dev/null
}

close_shop() { switch_shop closed; }
open_shop() { switch_shop open; }

probe_round() {
  probe_want="$1" probe_agree=1 probe_report="" probe_index=0
  for probe_url in $probe_urls; do
    probe_index=$((probe_index + 1))
    # shellcheck disable=SC2086 # the hosts, one word each
    probe_host="$(printf '%s\n' $probe_hosts | sed -n "${probe_index}p")"
    set -- -sS -o /dev/null -w '%{http_code}' --max-time 10
    [ -z "$probe_host" ] || set -- "$@" -H "Host: $probe_host"
    probe_code="$(docker run --rm --network "$KUBE_NETWORK" "$CURL_IMAGE" "$@" "$probe_url" 2>/dev/null)" || true
    case "$probe_code" in
      502 | 503 | 504) probe_seen=closed ;;
      [1-4][0-9][0-9]) probe_seen=open ;;
      *) probe_seen="not read" ;;
    esac
    [ "$probe_seen" = "$probe_want" ] || probe_agree=0
    probe_report="$probe_report${probe_report:+, }$probe_url${probe_host:+ (Host $probe_host)}: $probe_seen (${probe_code:-no answer})"
  done
  [ "$probe_agree" = 1 ]
}

probe() {
  probe_until=$(($(date +%s) + $2))
  while :; do
    probe_round "$1" && return 0
    [ "$(date +%s)" -lt "$probe_until" ] || return 1
    sleep "$probe_poll"
  done
}
