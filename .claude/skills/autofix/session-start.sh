#!/bin/sh
# Session-only start of the full stack in a Claude Code cloud session (no change to files tracked by git).
# The containers reach the internet through a transparent egress gateway that re-signs TLS with its own CA and answers
# HTTP/1.0 with 426. For every digest-pinned base image (FROM ...@sha256:...) of the services compose builds, this builds
# a local copy with the session CAs (system bundles, Java cacerts, NODE_EXTRA_CA_CERTS) and PEAR on HTTP/1.1, and swaps
# it in through build.additional_contexts of a compose override outside the repo. Images built here are never pushed.
# Only for the cloud environment `autofix` (docs/features/observability-autofix/spec.md, W9); on a Mac or in CI it is
# not needed. Usage from the repo root (a cold start takes about 6 minutes, a warm one under a minute):
#   sh .claude/skills/autofix/session-start.sh
# then every later command of the stack: export COMPOSE_FILE="$PWD/compose.yaml:/tmp/shop-ca/compose.ca.yaml"
set -eu
repo=$(pwd)
dir=/tmp/shop-ca
mkdir -p "$dir/ca-base"

# 1. Docker daemon (its log in $dir/dockerd.log).
if ! docker info >/dev/null 2>&1; then
  (dockerd > "$dir/dockerd.log" 2>&1 &)
  i=0; until docker info >/dev/null 2>&1; do i=$((i+1)); [ $i -lt 60 ] || { echo "dockerd did not start" >&2; exit 1; }; sleep 1; done
fi

# 2. Session CAs: the Anthropic certificates of the agent proxy bundle (agent proxy + egress gateway), one per file.
rm -f "$dir"/ca-base/zz-session-ca-*.crt
awk -v d="$dir/ca-base" '/BEGIN CERT/{n++; f=sprintf("%s/cert-%03d.pem", d, n)} f{print > f} /END CERT/{close(f); f=""}' /root/.ccr/ca-bundle.crt
i=0; for f in "$dir"/ca-base/cert-*.pem; do
  if openssl x509 -in "$f" -noout -subject | grep -q 'O *= *Anthropic'; then i=$((i+1)); mv "$f" "$dir/ca-base/zz-session-ca-$i.crt"; else rm -f "$f"; fi
done
[ "$i" -gt 0 ] || { echo "no session CA in /root/.ccr/ca-bundle.crt" >&2; exit 1; }

cat > "$dir/ca-base/Dockerfile" <<'EOF'
ARG BASE
FROM ${BASE}
ARG RESTORE_USER=root
USER root
COPY zz-session-ca-*.crt /usr/local/share/ca-certificates/
RUN set -e; d=/usr/local/share/ca-certificates; cat $d/zz-session-ca-*.crt > /usr/local/share/session-ca-bundle.pem; \
    for f in /etc/ssl/certs/ca-certificates.crt /etc/pki/ca-trust/extracted/pem/tls-ca-bundle.pem /etc/ssl/cert.pem; do \
      if [ -f "$f" ] && [ ! -L "$f" ]; then cat /usr/local/share/session-ca-bundle.pem >> "$f"; fi; done; \
    if [ -d /etc/pki/ca-trust/source/anchors ]; then cp $d/zz-session-ca-*.crt /etc/pki/ca-trust/source/anchors/; \
      if command -v update-ca-trust >/dev/null; then update-ca-trust extract || true; fi; fi; \
    for k in $(find / -xdev -path '*/lib/security/cacerts' 2>/dev/null); do \
      kt="$(dirname "$(dirname "$(dirname "$k")")")/bin/keytool"; [ -x "$kt" ] || continue; \
      for c in $d/zz-session-ca-*.crt; do "$kt" -importcert -noprompt -alias "$(basename "$c" .crt)" -file "$c" -keystore "$k" -storepass changeit >/dev/null 2>&1 || true; done; done; \
    p=/usr/local/lib/php/PEAR/Downloader.php; if [ -f "$p" ]; then sed -i 's#HTTP/1\.0\\r\\n#HTTP/1.1\\r\\n#' "$p"; fi
ENV NODE_EXTRA_CA_CERTS=/usr/local/share/session-ca-bundle.pem
USER ${RESTORE_USER}
EOF

# 3. .env.local (compose config needs it), CA copies of the base images and the override.
sh infra/scripts/init-env.sh
out="$dir/compose.ca.yaml"
COMPOSE_FILE="$repo/compose.yaml" docker compose config --format json > "$dir/config.json"
echo "services:" > "$out"
done_tags=" "
for svc in $(jq -r '.services|to_entries[]|select(.value.build.context!=null and .value.build.dockerfile_inline==null)|.key' "$dir/config.json"); do
  ctx=$(jq -r --arg s "$svc" '.services[$s].build.context' "$dir/config.json")
  df=$(jq -r --arg s "$svc" '.services[$s].build.dockerfile // "Dockerfile"' "$dir/config.json")
  refs=$(grep -hoE '^FROM[[:space:]]+[^[:space:]]+@sha256:[0-9a-f]{64}' "$ctx/$df" | awk '{print $2}' | sort -u)
  [ -n "$refs" ] || continue
  printf '  %s:\n    build:\n      additional_contexts:\n' "$svc" >> "$out"
  for ref in $refs; do
    tag="local/ca-$(echo "$ref" | sha256sum | cut -c1-12)"
    case "$done_tags" in *" $tag "*) ;; *)
      docker pull -q "$ref" >/dev/null
      user=$(docker image inspect -f '{{.Config.User}}' "$ref"); [ -n "$user" ] || user=root
      docker build -q --build-arg BASE="$ref" --build-arg RESTORE_USER="$user" -t "$tag" "$dir/ca-base" >/dev/null
      done_tags="$done_tags$tag " ;;
    esac
    printf '        "%s": docker-image://%s\n' "$ref" "$tag" >> "$out"
  done
done

# 4. The stack.
export COMPOSE_FILE="$repo/compose.yaml:$out"
make up
