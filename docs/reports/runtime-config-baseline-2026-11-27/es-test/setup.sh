#!/bin/sh
# Loader container on the perf-server network and the saved address lists (generated once, reused by every variant).
set -eu
D=$(cd "$(dirname "$0")" && pwd); R=/Users/pp/Development/claude/shop/.claude/worktrees/api-input-contract-stage-2-8d56e4
docker rm -f perf1-loader >/dev/null 2>&1 || true
docker run -d --name perf1-loader --network perf-server_default -v "$R/load:/m:ro" -v "$D:/u" -v "$D:/o" python:3.13-alpine sleep infinity >/dev/null
docker exec perf1-loader apk add --no-cache curl >/dev/null
B="docker exec perf1-loader python3 /m/baseline.py urls http://api http://store:3000"
$B /u/warm-urls.json --listings 960 --products 0 --seed 11
$B /u/meas-urls.json --listings 300 --products 0 --seed 1795892929
$B /u/open-urls.json --listings 960 --products 0 --seed 22
$B /u/burst-urls.json --listings 300 --products 0 --seed 33
$B /u/burst2-urls.json --listings 300 --products 0 --seed 44
ls -la "$D"/*-urls.json
