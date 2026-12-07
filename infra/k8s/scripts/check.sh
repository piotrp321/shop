#!/bin/sh
# Static checks of the chart, without a cluster and without a server. Every step runs in a container (tools.sh).
#
#   check.sh            all steps
#   check.sh <step>...  only the given steps: lint, render, schema, images, kubeconform, shellcheck, actionlint, tests, alerts,
#                       bootstrap, gitignore
#
# CHECK_TESTS_FILTER=<pattern> runs only the tests whose name contains the pattern (unittest -k) in the step tests; the
# self-test (selftest.sh) uses it to run the one test a case must break. A pattern that matches no test fails the step.
# Without it the step runs the test files side by side (tests/run_parallel.py), CHECK_TESTS_JOBS at a time (default:
# the CPUs that the container sees).
#
# The first failing step stops the script. REPO_ROOT (default: this repository) selects the tree to check; the
# self-test (selftest.sh) points it at a copy with an injected error.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

all_steps="lint render schema images kubeconform shellcheck actionlint tests alerts bootstrap gitignore"
steps="${*:-$all_steps}"
for name in $steps; do
  case " $all_steps " in
    *" $name "*) ;;
    *) echo "check: unknown step '$name' (steps: $all_steps)" >&2; exit 2 ;;
  esac
done

rev=0123456789abcdef0123456789abcdef01234567
# The digests of the images built by us, which the profile prod requires.
digest=sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef
digests="--set image.digests.api=$digest --set image.digests.store=$digest --set image.digests.admin=$digest --set image.digests.elasticsearch=$digest --set image.digests.profiler=$digest"
work="$TOOLS_CACHE/render-$$"
mkdir -p "$TOOLS_CACHE"
rm -rf "$work"
mkdir -p "$work"
trap 'rm -rf "$work"' EXIT

step() { printf '\n== %s\n' "$1"; }

do_lint() {
  step "helm lint (prod, ci, load)"
  # shellcheck disable=SC2086 # $digests is a list of arguments
  helm lint charts/shop --strict --kube-version "$KUBERNETES_VERSION" -f environments/prod/values.yaml --set image.tag=$rev $digests
  helm lint charts/shop --strict --kube-version "$KUBERNETES_VERSION" -f environments/ci/values.yaml --set image.tag=$rev
  helm lint charts/shop --strict --kube-version "$KUBERNETES_VERSION" -f environments/ci/values.yaml -f environments/load/values.yaml \
    --set image.tag=$rev
}

do_render() {
  step "helm template: all cases"
  sh "$here/render.sh" "$work"
}

# A render that must fail names the value that is wrong or missing in the message of helm. The Kubernetes version is
# that of the cluster of the smoke test unless the arguments give another one (the last --kube-version wins).
expect_failure() {
  description="$1" expected="$2"
  shift 2
  if output="$(helm template shop charts/shop --namespace shop --kube-version "$KUBERNETES_VERSION" "$@" 2>&1)"; then
    echo "schema: $description: the render succeeded, it must fail" >&2
    return 1
  fi
  case "$output" in
    *"$expected"*) echo "ok: $description" ;;
    *) echo "schema: $description: the error does not name '$expected':" >&2; echo "$output" >&2; return 1 ;;
  esac
}

do_schema() {
  step "values.schema.json and Chart.yaml: wrong values and clusters fail the render and say why"
  prod="-f environments/prod/values.yaml"
  # shellcheck disable=SC2086 # $prod and $digests are lists of arguments
  {
    expect_failure "no revision" "/image/tag" $prod $digests
    expect_failure "revision latest" "/image/tag" $prod $digests --set image.tag=latest
    expect_failure "revision latest without digests (ci)" "/image/tag" -f environments/ci/values.yaml --set image.tag=latest
    expect_failure "prod without digests" "/image/digests/api" $prod --set image.tag=$rev
    expect_failure "prod without the digest of elasticsearch" "/image/digests/elasticsearch" $prod --set image.tag=$rev $digests \
      --set image.digests.elasticsearch=
    expect_failure "digest that is a tag" "/image/digests/store" $prod --set image.tag=$rev $digests --set image.digests.store=latest
    expect_failure "malformed digest without requireDigests (ci)" "/image/digests/admin" -f environments/ci/values.yaml \
      --set image.tag=$rev --set image.digests.admin=sha256:abc
    expect_failure "digest of an unknown image" "'apy' not allowed" $prod --set image.tag=$rev $digests --set image.digests.apy=$digest
    expect_failure "image without a digest" "/images/redis" $prod --set image.tag=$rev $digests --set images.redis=redis:8.10.3
    expect_failure "no domain" "/global/domain" $prod --set image.tag=$rev $digests --set global.domain=
    expect_failure "bad scheme" "/global/scheme" $prod --set image.tag=$rev $digests --set global.scheme=ftp
    expect_failure "ipAllowList without ranges" "/ipAllowList" $prod --set image.tag=$rev $digests --set 'ipAllowList.sourceRange=null'
    # A Job of make reindex scales worker-indexing up to rebuildReplicas and back to replicas, never above maxReplicas (the budget).
    expect_failure "rebuildReplicas above maxReplicas" "replicas <= rebuildReplicas <= maxReplicas" $prod --set image.tag=$rev $digests \
      --set workers.indexing.rebuildReplicas=10
    expect_failure "replicas above rebuildReplicas" "replicas <= rebuildReplicas <= maxReplicas" $prod --set image.tag=$rev $digests \
      --set workers.indexing.replicas=3 --set workers.indexing.rebuildReplicas=2
    expect_failure "more than 12 replicas of worker-indexing" "/workers/indexing/maxReplicas" $prod --set image.tag=$rev $digests \
      --set workers.indexing.maxReplicas=13
    # garage-init mounts the binary of Garage from its image (a volume of type image): stable since Kubernetes 1.36.
    expect_failure "Kubernetes 1.35" "kubeVersion" $prod --set image.tag=$rev $digests --kube-version 1.35.9
    expect_failure "secret created without values" "/secrets" -f environments/ci/values.yaml --set image.tag=$rev \
      --set secrets.values=null
    expect_failure "secret created without one key" "/secrets/values/STORE_SESSION_SECRET" -f environments/ci/values.yaml \
      --set image.tag=$rev --set secrets.values.STORE_SESSION_SECRET=
    # A value that selects Brevo needs the Secret with the Brevo SMTP login and key.
    expect_failure "orderMail brevo without the Brevo secret" "/brevo/secretName" -f environments/ci/values.yaml \
      --set image.tag=$rev --set orderMail=brevo
    expect_failure "Keycloak mail through Brevo without the Brevo secret" "/brevo/secretName" -f environments/ci/values.yaml \
      --set image.tag=$rev --set keycloak.mail=brevo
    expect_failure "prod (Keycloak mail through Brevo) without the Brevo secret" "/brevo/secretName" $prod --set image.tag=$rev \
      $digests --set brevo.secretName=
    expect_failure "unknown orderMail" "/orderMail" $prod --set image.tag=$rev $digests --set orderMail=sendgrid
    expect_failure "unknown mail of Keycloak" "/keycloak/mail" $prod --set image.tag=$rev $digests --set keycloak.mail=sendgrid
    # The explicit settings of the services (docs/features/runtime-config/spec.md): a size without a unit, a count that is not a count.
    expect_failure "maxmemory of Redis without a unit" "/redis/maxmemory" $prod --set image.tag=$rev $digests --set redis.maxmemory=128
    expect_failure "no workers of imgproxy" "/imgproxy/workers" $prod --set image.tag=$rev $digests --set imgproxy.workers=0
    expect_failure "size of the cache of Varnish without a unit" "/varnish/size" $prod --set image.tag=$rev $digests --set varnish.size=256
    expect_failure "customerAccounts that is not a boolean" "/customerAccounts" $prod --set image.tag=$rev $digests \
      --set-string customerAccounts=false
    expect_failure "demoNotice that is not a boolean" "/demoNotice" $prod --set image.tag=$rev $digests --set-string demoNotice=true
    # The backup (docs/features/deploy-ops/spec.md, O2): enabled, it needs the repository and the name of the Secret with its keys
    # (prod has it off until both exist, so its cases switch it on).
    expect_failure "backup without the repository" "/backup/repository" $prod --set image.tag=$rev $digests --set backup.enabled=true --set backup.repository=
    expect_failure "backup without the name of its secret" "/backup/secretName" $prod --set image.tag=$rev $digests --set backup.enabled=true --set backup.secretName=
    expect_failure "backup without the repository (ci)" "/backup/repository" -f environments/ci/values.yaml --set image.tag=$rev \
      --set backup.repository=
    expect_failure "backup secret created without one key" "backup.secretValues.RESTIC_PASSWORD" -f environments/ci/values.yaml \
      --set image.tag=$rev --set backup.secretValues.RESTIC_PASSWORD=
    expect_failure "backup retention that restic does not read" "/backup/retention" $prod --set image.tag=$rev $digests --set backup.enabled=true \
      --set backup.retention=week
    expect_failure "verification that reads neither a subset nor all of the data" "/backup/verifyReadData" $prod --set image.tag=$rev $digests --set backup.enabled=true \
      --set backup.verifyReadData=most
    expect_failure "backup that is not a boolean" "/backup/enabled" $prod --set image.tag=$rev $digests --set-string backup.enabled=true
    expect_failure "alerts that are not a boolean" "/alerts/enabled" $prod --set image.tag=$rev $digests --set-string alerts.enabled=true
    # The CronJob rate-limit-check (docs/features/abuse-limits/spec.md, L12): its schedule is a required value, like that of cartPurge.
    expect_failure "rate-limit-check without a schedule" "/rateLimitCheck/schedule" $prod --set image.tag=$rev $digests --set rateLimitCheck.schedule=
    expect_failure "rate-limit-check values missing" "missing property 'rateLimitCheck'" $prod --set image.tag=$rev $digests --set rateLimitCheck=null
    # alerts.workloads is the registry that the templates fill while rendering (after the schema is validated), not a value to set.
    expect_failure "a value of alerts that does not exist" "'workloads' not allowed" $prod --set image.tag=$rev $digests --set alerts.workloads.foo=Deployment
    # D3 (docs/features/hardening/spec.md): the header of the client address is trusted only behind the allow list,
    # and going without it is a confirmed choice that no deployment with the images of a release may make.
    expect_failure "clientIpHeader without ipAllowList and without the confirmation" "/clientIpHeaderWithoutAllowList" \
      -f environments/ci/values.yaml --set image.tag=$rev --set clientIpHeader=CF-Connecting-IP
    expect_failure "prod with clientIpHeaderWithoutAllowList" "/clientIpHeaderWithoutAllowList" $prod --set image.tag=$rev $digests \
      --set clientIpHeaderWithoutAllowList=true
    expect_failure "clientIpHeaderWithoutAllowList with requireDigests" "/clientIpHeaderWithoutAllowList" -f environments/ci/values.yaml \
      --set image.tag=$rev $digests --set image.requireDigests=true --set clientIpHeader=CF-Connecting-IP \
      --set clientIpHeaderWithoutAllowList=true
    expect_failure "clientIpHeader that is no header name" "/clientIpHeader" $prod --set image.tag=$rev $digests \
      --set 'clientIpHeader=CF Connecting IP'
    expect_failure "clientIpHeaderWithoutAllowList that is not a boolean" "/clientIpHeaderWithoutAllowList" \
      -f environments/ci/values.yaml --set image.tag=$rev --set-string clientIpHeaderWithoutAllowList=true
    # The CronJob demo-data (docs/features/demo-scale/spec.md, "Job generatora na serwerze (chart)"): with the images of a release (the
    # server) it runs only the steps of the server, medium or server, with a fixed anchor, the Secret of the photo pool and a floor of at
    # least 10 GB; ci with the images of a release (requireDigests) gets the same checks. Its profile, anchor and Secret are checked values.
    expect_failure "prod without an anchor of the generator" "/demoData/anchor" $prod --set image.tag=$rev $digests --set demoData.anchor=
    expect_failure "prod without the Secret of the photo pool" "/demoData/photosSecretName" $prod --set image.tag=$rev $digests \
      --set demoData.photosSecretName=
    expect_failure "prod with the profile small" "/demoData/profile" $prod --set image.tag=$rev $digests --set demoData.profile=small
    expect_failure "prod with the profile full" "/demoData/profile" $prod --set image.tag=$rev $digests --set demoData.profile=full
    expect_failure "prod with a floor of the free space below 10 GB" "/demoData/minFreeGb" $prod --set image.tag=$rev $digests \
      --set demoData.minFreeGb=9
    expect_failure "demoData of ci with requireDigests" "/demoData" -f environments/ci/values.yaml --set image.tag=$rev $digests \
      --set image.requireDigests=true
    expect_failure "a floor of the free space that is not a whole number" "/demoData/minFreeGb" -f environments/ci/values.yaml \
      --set image.tag=$rev --set-string demoData.minFreeGb=2G
    expect_failure "a grace period shorter than the stop of the generator" "/demoData/terminationGracePeriodSeconds" \
      -f environments/ci/values.yaml --set image.tag=$rev --set demoData.terminationGracePeriodSeconds=30
    expect_failure "demoData.enabled that is not a boolean" "/demoData/enabled" -f environments/ci/values.yaml --set image.tag=$rev \
      --set-string demoData.enabled=true
    # The shards of the search index are not a value (docs/features/search/spec.md, M3 and "Infrastruktura"): the index has one, set in
    # the code of the API, so the chart refuses elasticsearch.shards whatever its value (1, more than one, 0, a text).
    for shards in 1 2 4 0; do
      expect_failure "elasticsearch.shards $shards, the search index has one shard that no value changes" "'shards' not allowed" \
        -f environments/ci/values.yaml --set image.tag=$rev --set elasticsearch.shards=$shards
    done
    expect_failure "shards of the search index that are a text" "'shards' not allowed" -f environments/ci/values.yaml \
      --set image.tag=$rev --set-string elasticsearch.shards=4
    # The refresh interval of the search index: a whole number with ms or s, which the API would refuse only at its start.
    for interval in "" 5 -1 1m 1.5s 0s 1S often; do
      expect_failure "refresh interval of the search index '$interval'" "/elasticsearch/refreshInterval" -f environments/ci/values.yaml \
        --set image.tag=$rev --set-string "elasticsearch.refreshInterval=$interval"
    done
    expect_failure "refresh interval of the search index that is a number" "/elasticsearch/refreshInterval" -f environments/ci/values.yaml \
      --set image.tag=$rev --set elasticsearch.refreshInterval=5
    expect_failure "search index values without the refresh interval" "missing property 'refreshInterval'" -f environments/ci/values.yaml \
      --set image.tag=$rev --set elasticsearch.refreshInterval=null
    # The memory settings of Postgres go to -c arguments: a number with a unit of Postgres (kB, MB, GB, TB), never a text or zero.
    expect_failure "shared_buffers of Postgres without a unit" "/postgres/sharedBuffers" -f environments/ci/values.yaml --set image.tag=$rev \
      --set postgres.sharedBuffers=1024
    expect_failure "shared_buffers of Postgres in a unit it does not know" "/postgres/sharedBuffers" -f environments/ci/values.yaml \
      --set image.tag=$rev --set postgres.sharedBuffers=1GiB
    expect_failure "effective_cache_size of Postgres that is zero" "/postgres/effectiveCacheSize" -f environments/ci/values.yaml \
      --set image.tag=$rev --set postgres.effectiveCacheSize=0MB
    expect_failure "memory settings of Postgres that are missing" "missing property 'sharedBuffers'" -f environments/ci/values.yaml \
      --set image.tag=$rev --set postgres.sharedBuffers=null
    expect_failure "a time limit of the rebuild that is not a number" "/reindex/activeDeadlineSeconds" -f environments/ci/values.yaml \
      --set image.tag=$rev --set-string reindex.activeDeadlineSeconds=1h
    expect_failure "a value of reindex that does not exist" "'schedule' not allowed" -f environments/ci/values.yaml --set image.tag=$rev \
      --set reindex.schedule=daily
    expect_failure "a profile of the generator that does not exist" "/demoData/profile" -f environments/ci/values.yaml --set image.tag=$rev \
      --set demoData.profile=huge
    expect_failure "an anchor that is not a date" "/demoData/anchor" -f environments/ci/values.yaml --set image.tag=$rev \
      --set 'demoData.anchor=2026-11-01 --profile=full'
    expect_failure "a Secret of the photo pool that is no name" "/demoData/photosSecretName" -f environments/ci/values.yaml --set image.tag=$rev \
      --set 'demoData.photosSecretName=Photo Pool'
    expect_failure "a time limit that is not a number" "/demoData/activeDeadlineSeconds/small" -f environments/ci/values.yaml \
      --set image.tag=$rev --set-string demoData.activeDeadlineSeconds.small=soon
    # Sentry (docs/features/sentry/spec.md, D1 and D3): the sample rate is a fraction, a DSN has the shape https://<key>@<host>/<project>.
    expect_failure "sentry.tracesSampleRate above 1" "maximum: got 1.5, want 1" $prod --set image.tag=$rev $digests \
      --set-json sentry.tracesSampleRate=1.5
    expect_failure "sentry.tracesSampleRate below 0" "minimum: got -0.1, want 0" $prod --set image.tag=$rev $digests \
      --set-json sentry.tracesSampleRate=-0.1
    expect_failure "sentry.tracesSampleRate that is a string" "/sentry/tracesSampleRate" $prod --set image.tag=$rev $digests \
      --set-string sentry.tracesSampleRate=0.1
    expect_failure "a value of sentry that does not exist" "'tracing' not allowed" $prod --set image.tag=$rev $digests \
      --set sentry.tracing=true
    expect_failure "a DSN of an application that does not exist" "'worker' not allowed" $prod --set image.tag=$rev $digests \
      --set sentry.dsn.worker=https://key@o1.ingest.de.sentry.io/1
    for app in api store admin; do
      expect_failure "sentry.dsn.$app with http" "/sentry/dsn/$app" $prod --set image.tag=$rev $digests \
        --set "sentry.dsn.$app=http://key@o1.ingest.de.sentry.io/1"
      expect_failure "sentry.dsn.$app without the key" "/sentry/dsn/$app" $prod --set image.tag=$rev $digests \
        --set "sentry.dsn.$app=https://o1.ingest.de.sentry.io/1"
      expect_failure "sentry.dsn.$app without the project" "/sentry/dsn/$app" $prod --set image.tag=$rev $digests \
        --set "sentry.dsn.$app=https://key@o1.ingest.de.sentry.io"
      expect_failure "sentry.dsn.$app with a project that is no number" "/sentry/dsn/$app" $prod --set image.tag=$rev $digests \
        --set "sentry.dsn.$app=https://key@o1.ingest.de.sentry.io/api"
      expect_failure "sentry.dsn.$app with whitespace" "/sentry/dsn/$app" $prod --set image.tag=$rev $digests \
        --set "sentry.dsn.$app=https://key@o1.ingest.de.sentry.io/1 "
    done
  }
}

# The images values file of the branch deploy-images (what Argo CD reads next to the profile prod): the generator writes
# it, the render with it has exactly the images of the file, and a file with a digest missing or wrong does not render.
do_images() {
  step "images values file (scripts/images-values.sh): the prod render with it, and without a digest or with a wrong one"
  digest_of() { printf 'sha256:%064d' 0 | tr 0 "$1"; }
  mkdir -p "$work"
  DIGEST_API="$(digest_of 1)" DIGEST_STORE="$(digest_of 2)" DIGEST_ADMIN="$(digest_of 3)" DIGEST_ELASTICSEARCH="$(digest_of 4)" DIGEST_PROFILER="$(digest_of 5)" \
    sh "$here/images-values.sh" "$rev" "$work/values-images.yaml"
  sh "$here/verify-images.sh" "$work/values-images.yaml" "$rev"
  # The generator refuses what the chart would refuse, and the chart refuses a file that lacks an image.
  if DIGEST_API=latest DIGEST_STORE="$(digest_of 2)" DIGEST_ADMIN="$(digest_of 3)" DIGEST_ELASTICSEARCH="$(digest_of 4)" DIGEST_PROFILER="$(digest_of 5)" \
    sh "$here/images-values.sh" "$rev" "$work/bad.yaml" 2> /dev/null || [ -e "$work/bad.yaml" ]; then
    echo "images: the generator accepted a digest that is a tag" >&2
    return 1
  fi
  echo "ok: the generator refuses a malformed digest and writes nothing"
  in_cache="/cache/${work##*/}"
  grep -v '^    elasticsearch:' "$work/values-images.yaml" > "$work/no-elasticsearch.yaml"
  expect_failure "images file without the digest of elasticsearch" "/image/digests/elasticsearch" \
    -f environments/prod/values.yaml -f "$in_cache/no-elasticsearch.yaml"
  sed 's/^    store: .*/    store: latest/' "$work/values-images.yaml" > "$work/bad-store.yaml"
  expect_failure "images file with a digest that is a tag" "/image/digests/store" \
    -f environments/prod/values.yaml -f "$in_cache/bad-store.yaml"
  sed 's/^  tag: .*/  tag: latest/' "$work/values-images.yaml" > "$work/latest.yaml"
  expect_failure "images file with the revision latest" "/image/tag" -f environments/prod/values.yaml -f "$in_cache/latest.yaml"
  if sh "$here/verify-images.sh" "$work/values-images.yaml" 89abcdef0123456789abcdef0123456789abcdef > "$work/verify-wrong.log" 2>&1; then
    echo "images: verify-images.sh accepted a render for another commit" >&2
    return 1
  fi
  grep -q 'are not the ones in' "$work/verify-wrong.log" || { cat "$work/verify-wrong.log" >&2; return 1; }
  echo "ok: verify-images.sh refuses a render that is not for the given commit"
  if sh "$here/verify-images.sh" "$work/does-not-exist.yaml" "$rev" > /dev/null 2>&1; then
    echo "images: verify-images.sh accepted a missing file" >&2
    return 1
  fi
  echo "ok: verify-images.sh refuses a missing file"
}

do_kubeconform() {
  step "kubeconform (Kubernetes $KUBERNETES_VERSION)"
  for case_name in prod ci load argocd monitoring; do
    # The CRDs of Traefik (Middleware), of Argo CD (Application), of the Helm controller of k3s (HelmChart) and of Alloy (kind Alloy of
    # the render of the application monitoring) are validated against the schemas of the CRDs catalog, pinned to a commit.
    if ! output="$(kubeconform -strict -summary -kubernetes-version "$KUBERNETES_VERSION" \
      -schema-location default \
      -schema-location 'https://raw.githubusercontent.com/datreeio/CRDs-catalog/c86448cbf1a840ca62d119259864863897c8748a/{{.Group}}/{{.ResourceKind}}_{{.ResourceAPIVersion}}.json' \
      "/cache/render-$$/$case_name.yaml" 2>&1)"; then
      echo "$output" | sed "s/^/$case_name: /" >&2
      return 1
    fi
    echo "$output" | sed "s/^/$case_name: /"
  done
}

do_shellcheck() {
  step "shellcheck"
  # shellcheck disable=SC2046 # the file names have no spaces
  shellcheck -x -P SCRIPTDIR $(cd "$TOOLS_REPO/infra/k8s" && ls scripts/*.sh charts/shop/files/scripts/*.sh tests/bootstrap/*.sh) \
    ../../.github/scripts/deploy-ref.sh ../../load/k6.sh ../../load/smoke.sh ../../load/test/cookies.sh \
    ../../infra/postgres/init/10-create-databases.sh ../../infra/postgres/init/20-monitoring.sh ../../infra/postgres/test-config.sh \
    ../../load/writes.sh ../../load/test/write-state.sh ../../load/test/traffic.sh
}

# The workflows of the repository (deploy.yml among them), with shellcheck on their run: scripts.
do_actionlint() {
  step "actionlint"
  [ -f "$TOOLS_REPO/.github/workflows/deploy.yml" ] || { echo "actionlint: .github/workflows/deploy.yml is missing" >&2; return 1; }
  # shellcheck disable=SC2046 # the file names have no spaces
  actionlint $(cd "$TOOLS_REPO" && ls .github/workflows/*.yml)
}

do_tests() {
  [ -f "$work/prod.ndjson" ] || do_render
  if [ -n "${CHECK_TESTS_FILTER:-}" ]; then
    step "tests of the rendered chart and of the scripts matching '$CHECK_TESTS_FILTER'"
    # unittest exits 5 when no test matches: a filter that selects nothing fails instead of passing. The pattern of the
    # files is that of run_parallel.py, so both runs see the same tests.
    tools_run -e RENDER_DIR="/cache/render-$$" "$PYTHON_IMAGE" python -I -m unittest discover -s tests -p 'test_*.py' \
      -k "$CHECK_TESTS_FILTER"
  else
    step "tests of the rendered chart and of the scripts"
    tools_run -e RENDER_DIR="/cache/render-$$" "$PYTHON_IMAGE" python -I tests/run_parallel.py \
      ${CHECK_TESTS_JOBS:+--jobs "$CHECK_TESTS_JOBS"} tests
  fi
}

# The alert rules (docs/features/deploy-ops/spec.md, O6): promtool checks and tests the groups of the PrometheusRule of the render of
# prod with the backup switched on (prod-backup: all twelve alerts), which tests/alerts/prepare.py takes from the render (no copy of the
# rules) and puts next to the scenarios of tests/alerts/alerts.test.yml.
do_alerts() {
  [ -f "$work/prod-backup.ndjson" ] || do_render
  step "promtool check rules and promtool test rules on the alert rules of the prod render with the backup"
  in_cache="/cache/${work##*/}"
  py tests/alerts/prepare.py "$in_cache/prod-backup.ndjson" "$in_cache/alerts"
  promtool check rules "$in_cache/alerts/rules.yaml"
  promtool test rules "$in_cache/alerts/alerts.test.yml"
}

# scripts/server-bootstrap.sh in a container with Ubuntu 26.04 (root, no k3s, no systemd): the refusals before any change, then
# two runs; see tests/bootstrap/test.sh for what is real and what is stubbed.
do_bootstrap() {
  step "server-bootstrap.sh in Ubuntu 26.04 without k3s: refusals and two runs"
  docker run --rm -v "$TOOLS_REPO:/repo:ro" "$UBUNTU_IMAGE" sh /repo/infra/k8s/tests/bootstrap/test.sh
}

# The certificate of the Sealed Secrets controller is committed (the runbook says so), so git must not ignore it. This is the
# only step that runs git, on the host (the containers of the other steps have no .git); --no-index asks the rules alone,
# so the answer stays the same once the file is tracked.
do_gitignore() {
  step "git does not ignore the certificate of Sealed Secrets"
  cert=infra/k8s/environments/prod/sealed-secrets.pem
  command -v git > /dev/null || { echo "gitignore: git is not installed" >&2; return 1; }
  status=0
  git -C "$TOOLS_REPO" check-ignore --no-index -q "$cert" || status=$?
  case "$status" in
    1) echo "ok: $cert is not ignored" ;;
    0) echo "gitignore: $cert is ignored by git (an exception after the rule that matches it is missing in .gitignore): the certificate could not be committed:" >&2
       git -C "$TOOLS_REPO" check-ignore --no-index -v "$cert" >&2 || true
       return 1 ;;
    *) echo "gitignore: git check-ignore failed (exit $status): is $TOOLS_REPO a git repository?" >&2; return 1 ;;
  esac
}

for name in $steps; do
  "do_$name"
done
printf '\ncheck: ok (%s)\n' "$steps"
