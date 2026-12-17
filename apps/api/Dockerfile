# syntax=docker/dockerfile:1

# The pinned phpredis (stage phpredis below); a global argument, so the runtime stage checks the version it loads.
ARG PHPREDIS_VERSION=6.4.0RC1

# Stages: php (FrankenPHP and the PECL extensions) -> phpredis (the pinned phpredis, built) -> runtime (php + phpredis and
# the PHP configuration) -> base (+ Composer and the dependency-installing entrypoint) ->
# build (production dependencies and a warmed `prod` cache) -> prod (runtime + the built application). `dev` is the last
# stage, so the Compose build (`target: dev`, and CI) is unchanged; production images are built with `--target prod`.

# Pinned: FrankenPHP 1.14.1 on PHP 8.5.13 (ZTS build, Debian trixie), by the digest of the multi-arch index of the tag
# (`docker buildx imagetools inspect dunglas/frankenphp:1.14.1-php8.5.13-trixie`, line "Digest"); change the tag and
# the digest together.
FROM dunglas/frankenphp:1.14.1-php8.5.13-trixie@sha256:94e4b93b374810913d093166f516a04622bb93129808e6fa7ebbe1f20a2e6a7b AS php

# The tag is the newest one, but its Debian layer is older than the security fixes of glibc, openssl, zstd, shadow and
# others (make -C infra/k8s scan-images). `apt-get upgrade` brings them to the current Debian trixie. Drop the upgrade
# when `apt-get -s upgrade` in the tag has nothing to upgrade.
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && rm -rf /var/lib/apt/lists/*

# gmp: web-token converts every RSA JWK to PEM with brick/math before openssl signs or verifies; without gmp the
# conversion runs in pure PHP (about 0.2 s per access token verification, 0.6 s per signature).
# mbstring: native, so Symfony's polyfill-mbstring is replaced in composer.json (the image has it already; listed here
# so that the image guarantees it).
RUN install-php-extensions pdo_pgsql amqp intl opcache pcntl gmp mbstring

# phpredis, pinned to the release candidate 6.4.0RC1: the first release with persistent connections in a ZTS build
# (FrankenPHP), which the one connection per thread of the rate limiters needs; the heap corruption reproduced on 6.3.0
# after a failed lazy connection does not occur on it (docs/features/api-runtime/spec.md, R4 and D6; report
# docs/reports/perf-4-phpredis-6-4-2026-11-30.md). Update to 6.4.0 when it is released (#1023). Built
# from the PECL archive checked by its SHA-256, with the options of the build of install-php-extensions it replaces
# (serializers php and json; compression lzf, zstd and lz4 on the libraries of the image): install-php-extensions
# 2.13.2 answers yes to the phpser serializer that 6.4 added, and its build fails without the phpser library. The
# extension links liblz4, libzstd and libxxhash, which the FrankenPHP image has.
FROM php AS phpredis

ARG PHPREDIS_VERSION
ARG PHPREDIS_SHA256=876434dff29603c83e33cb69bbcfdcff1f7846d968a396436b6c026cc15fc492

RUN apt-get update \
    && apt-get install -y --no-install-recommends build-essential autoconf liblz4-dev libzstd-dev curl ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && curl -fsSL -o /tmp/redis.tgz "https://pecl.php.net/get/redis-${PHPREDIS_VERSION}.tgz" \
    && echo "${PHPREDIS_SHA256}  /tmp/redis.tgz" | sha256sum -c - \
    && mkdir /tmp/redis && tar -xzf /tmp/redis.tgz -C /tmp/redis --strip-components 1 \
    && cd /tmp/redis \
    && phpize \
    && ./configure --enable-redis-igbinary=no --enable-redis-msgpack=no --enable-redis-phpser=no \
        --enable-redis-lzf --enable-redis-zstd --with-libzstd --enable-redis-lz4 --with-liblz4 \
    && make -j"$(nproc)" \
    && cp modules/redis.so /redis.so

FROM php AS runtime

ARG PHPREDIS_VERSION
COPY --from=phpredis /redis.so /tmp/redis.so
# Fails the build when the extension loaded is not the pinned one.
RUN mv /tmp/redis.so "$(php-config --extension-dir)/redis.so" \
    && docker-php-ext-enable redis \
    && test "$(php -r 'echo phpversion("redis");')" = "$PHPREDIS_VERSION"

COPY docker/php/conf.d/app.ini $PHP_INI_DIR/conf.d/zz-app.ini
COPY docker/frankenphp/Caddyfile docker/frankenphp/php-worker.caddy docker/frankenphp/php-worker-dev.caddy docker/frankenphp/php-classic.caddy /etc/frankenphp/

# The images prod and profiler run as www-data with no capabilities (docs/features/cluster-isolation/spec.md, SA-33): the file
# capability of frankenphp would make its exec fail under capabilities drop ALL, so it is removed. Port 80 needs none: Docker and
# containerd 2 (k3s) start containers with net.ipv4.ip_unprivileged_port_start=0. Caddy keeps its data and config in /data and
# /config, writable by www-data.
RUN setcap -r /usr/local/bin/frankenphp \
    && chown www-data:www-data /data/caddy /config/caddy

WORKDIR /app
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]

# Composer is a tool here, not a project dependency. It is a FROM stage (not COPY --from=image) because Dependabot
# updates only FROM lines. Pinned: Composer 2.11.3, digest of the multi-arch index
# (`docker buildx imagetools inspect composer:2.11.3`, line "Digest"); change the tag and the digest together.
FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer

# Tools for installing dependencies: the development image and the build stage. Never in production.
FROM runtime AS base

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer

COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

# Setting ENTRYPOINT resets the CMD inherited from runtime, so CMD is repeated.
ENTRYPOINT ["app-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]

# Production dependencies (no dev packages, optimized classmap) and the application with a warmed `prod` cache.
# No secrets and no services are needed: the container reads its configuration from the environment at run time, and
# the cache holds only references to the environment variables, which a bogus value here would not change.
FROM base AS build

ENV APP_ENV=prod \
    APP_DEBUG=0

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist

COPY . .
# The warmup builds the Doctrine entity managers, which read the connection parameters; it does not connect. The
# values below exist only for this command (not in the image environment) and are not stored in the cache.
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
    && SHOP_DB_HOST=warmup SHOP_DB_NAME=warmup SHOP_DB_USER=warmup SHOP_DB_PASSWORD=warmup \
        bin/console cache:warmup --env=prod \
    && rm -rf var/log docker

# Production image: FrankenPHP with the built application and without Composer, git, SPX and dev packages. The
# container starts FrankenPHP directly (no entrypoint installing dependencies). Opcache never checks file timestamps:
# the code in the image does not change.
FROM runtime AS prod

ENV APP_ENV=prod \
    APP_DEBUG=0

COPY docker/php/conf.d/prod.ini $PHP_INI_DIR/conf.d/zz-prod.ini
COPY --from=build /app /app
# The cache warmed at build time stays writable for the pools of the cache at run time.
RUN chown -R www-data:www-data /app/var
USER www-data

# The SPX profiler, built from a pinned release tag (ZTS-aware), for the images dev and profiler.
FROM base AS spx

ARG SPX_VERSION=v0.4.22

RUN apt-get update \
    && apt-get install -y --no-install-recommends zlib1g-dev \
    && rm -rf /var/lib/apt/lists/* \
    && git clone --depth 1 --branch "$SPX_VERSION" https://github.com/NoiseByNorthwest/php-spx.git /tmp/php-spx \
    && cd /tmp/php-spx \
    && phpize \
    && ./configure \
    && make -j"$(nproc)" \
    && make install \
    && mkdir -p /spx \
    && cp "$(php-config --extension-dir)/spx.so" /spx/ \
    && cp -r "$(php-config --prefix)/share/misc/php-spx" /spx/assets \
    && rm -rf /tmp/php-spx

# The application of the image profiler: the dependencies with the dev packages (the Symfony Profiler) and a warmed cache
# of the environment profiler, which is the configuration of prod with the profiler (config/packages/web_profiler.yaml).
FROM base AS profiler-build

ENV APP_ENV=profiler \
    APP_DEBUG=1

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN composer dump-autoload --classmap-authoritative --no-interaction \
    && SHOP_DB_HOST=warmup SHOP_DB_NAME=warmup SHOP_DB_USER=warmup SHOP_DB_PASSWORD=warmup \
        bin/console cache:warmup --env=profiler \
    && rm -rf var/log docker

# Diagnostic image of the Deployment api-profiler (docs/features/performance-program/plan.md, "Proces"): the code of the
# same revision as prod, with the Symfony Profiler and SPX, for single requests on demand. Never serves the shop and is
# reached only through kubectl port-forward (infra/k8s/CLAUDE.md). APP_DEBUG=1 is what the collectors of the events and
# the timeline need, so its times are those of a debug kernel: for the shape of a request, not for the budgets.
FROM runtime AS profiler

ENV APP_ENV=profiler \
    APP_DEBUG=1

COPY docker/php/conf.d/prod.ini $PHP_INI_DIR/conf.d/zz-prod.ini
COPY docker/php/conf.d/spx-profiler.ini $PHP_INI_DIR/conf.d/zz-spx.ini
COPY --from=spx /spx/spx.so /tmp/spx.so
COPY --from=spx /spx/assets /usr/local/share/misc/php-spx
RUN mv /tmp/spx.so "$(php-config --extension-dir)/spx.so"
COPY --from=profiler-build /app /app
RUN chown -R www-data:www-data /app/var
USER www-data

# Development image: adds the SPX profiler.
FROM base AS dev

COPY --from=spx /spx/spx.so /tmp/spx.so
COPY --from=spx /spx/assets /usr/local/share/misc/php-spx
RUN mv /tmp/spx.so "$(php-config --extension-dir)/spx.so"
COPY docker/php/conf.d/spx.ini $PHP_INI_DIR/conf.d/zz-spx.ini
# The key of the SPX UI is random per build of the image (identity-hardening D12); read it with
# docker compose exec api php -r 'echo ini_get("spx.http_key"), "\n";'
RUN printf 'spx.http_key = "%s"\n' "$(php -r 'echo bin2hex(random_bytes(16));')" >> "$PHP_INI_DIR/conf.d/zz-spx.ini"
