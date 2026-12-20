# syntax=docker/dockerfile:1

# Pinned: Node 26.15.0 (npm 11.21.3; the stage prod removes npm) on Alpine, by the digest of the multi-arch index of
# the tag (`docker buildx imagetools inspect node:26.15.0-alpine`, line "Digest"); change the tag and the digest together.
FROM node:26.15.0-alpine@sha256:df75aada7d777a1df91caffb68473c444bd6c9704280d878e6d66b4f638a58d3 AS node

ENV NEXT_TELEMETRY_DISABLED=1

WORKDIR /app

# Production build: dependencies of the lock file and `next build` with output "standalone", switched on by
# STORE_STANDALONE only here (next.config.ts), so `STORE_MODE=production` in Compose builds as before. The build calls
# no service: API_CATALOG_URL is a placeholder that refuses connections at once (port 9 of the loopback), set for
# `next build` only (not an ENV of any stage, so the stage prod has no such variable). Every page is rendered at the
# request (`dynamic = "force-dynamic"` in the root layout), so the build renders no catalog page.
#
# NEXT_DEPLOYMENT_ID (the revision; deploy.yml passes the commit SHA) is the `deploymentId` of Next.js: a browser
# with the code of an older deployment reloads the page on its next navigation instead of mixing two versions
# (docs/features/frontend-cache/spec.md, F13). Empty outside the deployment.
#
# Source maps (next.config.ts): the deploy workflow builds with SENTRY_UPLOAD=true when it has the Sentry token, which
# it passes as the build secret `sentry_auth_token` (a secret mount: never an argument, never in a layer or the log).
# Without the flag the build needs no secret. The arguments are declared right before the build, so their values are
# part of its cache key: a layer built without an upload is never reused for one. Whatever the flag, no .map file stays
# in the image.
FROM node AS build

# The plugin uploads through the Sentry CLI used as a library, which has telemetry of its own (on by default, not covered by
# `telemetry: false` of the plugin). This variable switches it off, so the build sends nothing but the maps.
ENV SENTRY_CLI_NO_TELEMETRY=1

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY . .
ARG NEXT_DEPLOYMENT_ID=
ARG SENTRY_UPLOAD=false
ARG SENTRY_ORG=
ARG SENTRY_PROJECT=
# The release of the uploaded maps: the revision, equal to SENTRY_RELEASE of the running image (docs/features/sentry/spec.md, D10).
ARG SENTRY_RELEASE=
# The store has no public/ directory yet; the runtime stage copies it.
RUN --mount=type=secret,id=sentry_auth_token \
    mkdir -p public \
    && if [ "$SENTRY_UPLOAD" = true ]; then \
      SENTRY_AUTH_TOKEN="$(cat /run/secrets/sentry_auth_token)" && export SENTRY_AUTH_TOKEN || exit 1; \
    fi; \
    API_CATALOG_URL=http://127.0.0.1:9 STORE_STANDALONE=1 npm run build && find .next -name '*.map' -delete

# Production image: the standalone server only (traced dependencies, no npm, no sources), run by the unprivileged user.
FROM node AS prod

# A larger young generation (the default semi-space is 16 MB): the objects of a render die young, so a scavenge that
# runs less often copies fewer survivors (GC was 14-15% of the CPU profile, docs/reports/perf-stage3c-diagnosis-2026-12-20.md, P7).
# The same value is in infra/docker-compose.yml (`store`, run from the dev stage).
ENV NODE_ENV=production \
    NODE_OPTIONS=--max-semi-space-size=32 \
    HOSTNAME=0.0.0.0 \
    PORT=3000

# The server runs `node server.js` and needs no package manager: npm of the base image (and its bundled dependencies,
# e.g. tar with known vulnerabilities) is removed from the production image.
RUN rm -rf /usr/local/lib/node_modules/npm /usr/local/bin/npm /usr/local/bin/npx

COPY --from=build --chown=node:node /app/.next/standalone ./
COPY --from=build --chown=node:node /app/.next/static ./.next/static
COPY --from=build --chown=node:node /app/public ./public

USER node
EXPOSE 3000
CMD ["node", "server.js"]

# Development image (Compose builds the last stage): the source is bind-mounted and node_modules lives in a named
# volume.
FROM node AS dev

# Dependencies of the lock file as of the build. Docker copies them into the node_modules volume when it is created
# empty, so a fresh stack (CI) starts without `npm ci`. The container command still runs `npm ci` when
# package-lock.json is newer than the install, and an existing volume keeps its own content.
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
