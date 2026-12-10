# syntax=docker/dockerfile:1

# Pinned: Node 24.22.3 (npm 11.19.1) on Alpine, by the digest of the multi-arch index of the tag
# (`docker buildx imagetools inspect node:24.22.3-alpine`, line "Digest"); change the tag and the digest together.
FROM node:26.14.0-alpine@sha256:454d0b047f8c94058fee4e5c4c05c6ff84eb61989321c334cbb6f343f295a9eb AS node

WORKDIR /app

# Production build: `vue-tsc` and `vite build`. The URLs are not built in: the panel reads them at run time from
# /config.js (window.__ADMIN_CONFIG__), so one image serves every environment.
#
# Source maps (vite.config.ts): the deploy workflow builds with SENTRY_UPLOAD=true when it has the Sentry token, which
# it passes as the build secret `sentry_auth_token` (a secret mount: never an argument, never in a layer or the log).
# The arguments are declared right before the build, so their values are part of its cache key: a layer built without
# an upload is never reused for one. Whatever the flag, no .map file stays in the image.
FROM node AS build

# The plugin uploads through the Sentry CLI used as a library, which has telemetry of its own (on by default, not covered by
# `telemetry: false` of the plugin). This variable switches it off, so the build sends nothing but the maps.
ENV SENTRY_CLI_NO_TELEMETRY=1

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY . .
ARG SENTRY_UPLOAD=false
ARG SENTRY_ORG=
ARG SENTRY_PROJECT=
RUN --mount=type=secret,id=sentry_auth_token \
    if [ "$SENTRY_UPLOAD" = true ]; then \
      SENTRY_AUTH_TOKEN="$(cat /run/secrets/sentry_auth_token)" && export SENTRY_AUTH_TOKEN || exit 1; \
    fi; \
    npm run build && find dist -name '*.map' -delete

# Production image: nginx (unprivileged, port 8080) serving dist. /config.js is generated at container start from
# VITE_API_URL, VITE_KEYCLOAK_URL, VITE_ADMIN_URL and VITE_STORE_URL; a missing variable stops the start with its name.
# Pinned: nginx 1.30.6 (unprivileged) on Alpine, by the digest of the multi-arch index of the tag
# (`docker buildx imagetools inspect nginxinc/nginx-unprivileged:1.30.6-alpine`, line "Digest").
FROM nginxinc/nginx-unprivileged:1.31.7-alpine@sha256:b5047b9b76845eac124358373c6852377c52e4b05834a47647e955dd91cb8f1e AS prod

# The tag is the newest of the 1.30 line, but its Alpine layer is older than the fixes of brotli, libxml2, libxslt, expat,
# curl, OpenSSL, musl, zlib and busybox. `apk upgrade` brings them to the current Alpine 3.24. nginx itself stays
# 1.30.6-r1 (the package is pinned by the image to its own repository, whose 1.30.7 is not published yet); the CVEs
# Trivy reports for it are in HTTP/2, TLS and the resolver, which the panel does not use (`listen 8080;` over
# plain HTTP/1.1, TLS ends at Cloudflare and Traefik). Drop the upgrade when a tag of the line carries the fixes.
USER root
RUN apk upgrade --no-cache
USER nginx

COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY docker/security-headers.conf /etc/nginx/security-headers.conf
COPY --chmod=755 docker/40-admin-config.sh /docker-entrypoint.d/40-admin-config.sh
COPY --from=build /app/dist /usr/share/nginx/html

# Development image (Compose builds the last stage): the source is bind-mounted and node_modules lives in a named
# volume.
FROM node AS dev

# Dependencies of the lock file as of the build. Docker copies them into the node_modules volume when it is created
# empty, so a fresh stack (CI) starts without `npm ci`. The container command still runs `npm ci` when
# package-lock.json is newer than the install, and an existing volume keeps its own content.
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
