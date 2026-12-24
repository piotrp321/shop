#!/bin/sh
# Starts the MCP server ash-metrics over stdio for Claude Code (.mcp.json). stdout belongs to the protocol: everything
# else goes to stderr. Builds the image on first use and after a change of its files (tag = hash of the files).
# The container: read-only root, no capabilities, the uid and gid of the host user (the session files are 0600, written
# by telemetry.py; Docker on Linux does not remap owners), the session files mounted read-only. Network: the one
# of the local telemetry stack when it exists (valuation in USD from its Prometheus), otherwise none.
set -eu
dir="$(cd "$(dirname "$0")" && pwd)"
tag="shop-ash-mcp:$(cat "$dir/Dockerfile" "$dir/requirements.txt" "$dir"/*.py | cksum | cut -d' ' -f1)"
if ! docker image inspect "$tag" >/dev/null 2>&1; then
    docker build -q -t "$tag" "$dir" >&2
fi

state="${SHOP_METRICS_STATE:-$HOME/.local/state/shop-metrics}"
mkdir -p "$state/sessions"
network="${ASH_MCP_NETWORK:-agent-observability_default}"
if docker network inspect "$network" >/dev/null 2>&1; then
    set -- --network "$network" -e "PROMETHEUS_URL=${ASH_MCP_PROMETHEUS_URL:-http://prometheus:9090}"
else
    set -- --network none
fi
exec docker run --rm -i --read-only --cap-drop ALL --security-opt no-new-privileges --user "$(id -u):$(id -g)" \
    -v "$state/sessions:/data/sessions:ro" -e SHOP_METRICS_SESSIONS=/data/sessions "$@" "$tag"
