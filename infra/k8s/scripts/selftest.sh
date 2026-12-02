#!/bin/sh
# The self-test of the checks: each case copies infra/ to a temporary tree, injects one error and runs the check of the
# copy, which must fail and say why. The unbroken copy must pass the whole check (a check that always fails proves nothing).
# A case runs only the steps of check.sh that must catch its error, and in the step tests only the tests it must break:
# the error makes the whole check fail as well, since the whole check runs these steps and these tests too.
#
# Usage: selftest.sh        (make -C infra/k8s selftest; on demand: CI does not run it, `gh workflow run k8s-selftest.yml` does)
#        SELFTEST_ONLY='<regex>' selftest.sh   only the cases whose name matches the regular expression (grep -E, case
#                                              insensitive); the unbroken copy is then not run. For working on a case.
#        SELFTEST_FULL=1 selftest.sh           every case runs the whole check (all steps, all tests).
#        SELFTEST_JOBS=<n> selftest.sh         n cases at a time (default: the CPUs of the Docker daemon, which run the tools;
#                                              1 runs them one after another). Every case has a tree of its own and the
#                                              unbroken copy runs next to the cases; the output of a case is printed whole,
#                                              when the case ends. The cases already fill the CPUs, so the step tests of
#                                              each check.sh runs its files one at a time (CHECK_TESTS_JOBS, default 1).
# What the cases share is the cache of the tools (TOOLS_CACHE): check.sh and render.sh write their files to directories named
# by their process, and a chart archive enters the cache of monitoring-render.sh only after its digest is checked. kubeconform
# writes the schemas it downloads to its cache in place, not atomically: on a cold cache two cases that run it at the same time
# (with SELFTEST_FULL=1 all of them do) could read a half-written file, so run `make -C infra/k8s check` once before such a run.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

parallel="${SELFTEST_JOBS:-}"
if [ -z "$parallel" ]; then
  # The containers of the tools run in the Docker daemon, which on a laptop has fewer CPUs than the host.
  parallel="$(docker info --format '{{.NCPU}}' 2>/dev/null || true)"
  case "$parallel" in ''|*[!0-9]*|0) parallel="$(getconf _NPROCESSORS_ONLN 2>/dev/null || true)" ;; esac
  case "$parallel" in ''|*[!0-9]*|0) parallel=1 ;; esac
fi
case "$parallel" in
  ''|*[!0-9]*) echo "selftest: SELFTEST_JOBS='$parallel' is not a positive integer" >&2; exit 2 ;;
esac
# Leading zeros are dropped (00 is 0, and 08 is no octal number). More jobs than cases are of no use, and every slot is a byte in
# a fifo of 64 KiB: the number is capped.
given="$parallel"
parallel="${parallel#"${parallel%%[!0]*}"}"
case "$parallel" in
  '') echo "selftest: SELFTEST_JOBS='$given' is not a positive integer" >&2; exit 2 ;;
esac
[ "${#parallel}" -le 3 ] && [ "$parallel" -le 256 ] || parallel=256

mkdir -p "$TOOLS_CACHE"
base="$(mktemp -d "$TOOLS_CACHE/selftest-XXXXXX")"
case_no=0
child_pids=""
job_stopped=""
# An interrupted run stops its jobs and the check.sh they run (the containers started by the steps finish on their own) and
# removes every tree.
cleanup() {
  # shellcheck disable=SC2086 # a list of process numbers
  [ -z "$child_pids" ] || kill $child_pids 2>/dev/null || true
  rm -rf "$base"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Two fifos work as semaphores, so that a waiting job blocks and does not poll: slots holds a token for every job that may run
# at once (the parent takes one before it starts a job, the job gives it back), printing holds one token that a job takes while
# it prints its output. Descriptors 5 and 6 are the real output, as the output of a job goes to files.
mkfifo "$base/slots" "$base/printing"
exec 3<> "$base/slots" 4<> "$base/printing" 5>&1 6>&2
slot=0
while [ "$slot" -lt "$parallel" ]; do
  printf '\n' >&3
  slot=$((slot + 1))
done
printf '\n' >&4

# job_done <id> <label> <status of the job>: the EXIT trap of a job. A job that stopped without saying FAIL (a case whose setup
# exited because it is out of date, a command that failed) fails the run too. Nothing in it may stop it half way (a closed
# output, a failed cat): the print token goes back and the marker of the end is the last thing it writes. Without the marker
# the run reports the job as lost (a job killed by the system never gets here).
job_done() {
  # A job that is stopped (an interrupted run) prints nothing: the run is over.
  [ -z "$job_stopped" ] || return 0
  set +e
  if [ "$3" -ne 0 ]; then
    : > "$base/failed-$1"
    grep -q '^selftest: FAIL' "$base/$1.err" || echo "selftest: FAIL $2: it stopped with the status $3" >> "$base/$1.err"
  fi
  read -r _ <&4
  cat "$base/$1.out" >&5
  cat "$base/$1.err" >&6
  printf '\n' >&4
  rm -rf "$base/tree-$1"
  : > "$base/done-$1"
  return 0
}

# start_job <id> <label> <command...>: runs the command in the background as soon as a slot is free, its output in files. The
# job is a subshell of a subshell: the outer one gives the slot back when the job is over, however it ended.
start_job() {
  job_id="$1" job_label="$2"
  shift 2
  printf '%s' "$job_label" > "$base/name-$job_id"
  read -r _ <&3
  (
    set +e
    (
      set -e
      job_stopped=""
      check_pid=""
      # A stopped job stops its check.sh (run_check). A background job ignores SIGINT, so the run sends SIGTERM.
      trap 'job_stopped=1; [ -z "$check_pid" ] || kill "$check_pid" 2>/dev/null; exit 143' TERM
      trap 'job_done "$job_id" "$job_label" "$?"' EXIT
      "$@"
    ) > "$base/$job_id.out" 2> "$base/$job_id.err" &
    job_pid=$!
    trap 'kill "$job_pid" 2>/dev/null; exit 143' TERM
    wait "$job_pid"
    printf '\n' >&3
  ) &
  child_pids="$child_pids $!"
}

# fresh_copy <id>: the tree of the job with that id.
fresh_copy() {
  tree="$base/tree-$1"
  rm -rf "$tree"
  mkdir -p "$tree"
  # cp -R keeps the symlinks of charts/shop/files as they are; they stay relative and so point into the copy.
  cp -R "$TOOLS_REPO/infra" "$tree/infra"
  # The tests compare the browser image of the smoke test with the image of the E2E tests.
  mkdir -p "$tree/e2e"
  cp "$TOOLS_REPO/e2e/Dockerfile" "$tree/e2e/Dockerfile"
  # The tests of the panel run the hook that writes its /config.js at container start.
  mkdir -p "$tree/apps/admin/docker"
  cp "$TOOLS_REPO/apps/admin/docker/40-admin-config.sh" "$tree/apps/admin/docker/40-admin-config.sh"
  # The tests of the workers read the transports of Messenger (every transport but failed has a consumer).
  mkdir -p "$tree/apps/api/config/packages"
  cp "$TOOLS_REPO/apps/api/config/packages/messenger.yaml" "$tree/apps/api/config/packages/messenger.yaml"
  # The step shellcheck reads the scripts of the load measurement (load/k6.sh and load/smoke.sh are sourced by the scripts of infra/k8s).
  cp -R "$TOOLS_REPO/load" "$tree/load"
  # The tests of the load files read the Makefile and its fragments.
  cp "$TOOLS_REPO/Makefile" "$tree/Makefile"
  cp -R "$TOOLS_REPO/make" "$tree/make"
  # actionlint checks the workflows.
  mkdir -p "$tree/.github"
  cp -R "$TOOLS_REPO/.github/workflows" "$tree/.github/workflows"
  # The deployment script is shellchecked and its push is tested.
  mkdir -p "$tree/.github/scripts"
  cp "$TOOLS_REPO/.github/scripts/deploy-ref.sh" "$tree/.github/scripts/deploy-ref.sh"
  # The step gitignore asks git about the rules of .gitignore, so the copy is a (fresh, empty) repository with the same rules.
  cp "$TOOLS_REPO/.gitignore" "$tree/.gitignore"
  git init -q "$tree"
}

# replace <file of the copy> <from> <to>: literal replacement of the first occurrence; fails if the text is not there.
replace() {
  file="$tree/$1"
  grep -qF -- "$2" "$file" || { echo "selftest: '$2' is not in $1: the case is out of date" >&2; exit 1; }
  # ENVIRON (not -v): the text may contain newlines and backslashes.
  REPLACE_FROM="$2" REPLACE_TO="$3" awk 'BEGIN { done = 0; from = ENVIRON["REPLACE_FROM"]; to = ENVIRON["REPLACE_TO"] } {
    if (!done && (i = index($0, from)) > 0) { $0 = substr($0, 1, i - 1) to substr($0, i + length(from)); done = 1 }
    print }' "$file" > "$file.new"
  mv "$file.new" "$file"
}

# replace_after <file of the copy> <anchor> <from> <to>: like replace, for the first <from> on a line after the first line with
# <anchor> (a <from> that is on several lines of the file, e.g. "create: false").
replace_after() {
  file="$tree/$1"
  REPLACE_ANCHOR="$2" REPLACE_FROM="$3" REPLACE_TO="$4" awk 'BEGIN { seen = 0; done = 0; anchor = ENVIRON["REPLACE_ANCHOR"]
      from = ENVIRON["REPLACE_FROM"]; to = ENVIRON["REPLACE_TO"] } {
    if (seen && !done && (i = index($0, from)) > 0) { $0 = substr($0, 1, i - 1) to substr($0, i + length(from)); done = 1 }
    if (index($0, anchor) > 0) seen = 1
    print } END { if (!done) exit 3 }' "$file" > "$file.new" \
    || { echo "selftest: '$3' is not after '$2' in $1: the case is out of date" >&2; exit 1; }
  mv "$file.new" "$file"
}

# drop_extra_object <kind> <name>: removes from the extraObjects of the manifest monitoring of the copy the entry of that kind
# and name (its lines from "- apiVersion:" to the next line that is not deeper); fails if there is no such entry.
drop_extra_object() {
  file="$tree/infra/k8s/argocd/apps/monitoring.yaml"
  DROP_KIND="$1" DROP_NAME="$2" awk '
    { line[NR] = $0 }
    END {
      for (i = 2; i <= NR - 2; i++) {
        if (line[i] ~ ("^ *kind: " ENVIRON["DROP_KIND"] "$") && line[i + 2] ~ ("^ *name: " ENVIRON["DROP_NAME"] "$") && line[i - 1] ~ /^ *- apiVersion:/) {
          start = i - 1
          break
        }
      }
      if (!start) exit 3
      match(line[start], /^ */)
      depth = RLENGTH
      for (end = start + 1; end <= NR; end++) {
        match(line[end], /^ */)
        if (line[end] != "" && RLENGTH <= depth) break
      }
      for (i = 1; i <= NR; i++) if (i < start || i >= end) print line[i]
    }' "$file" > "$file.new" \
    || { echo "selftest: no $1 $2 in the extraObjects of monitoring.yaml: the case is out of date" >&2; exit 1; }
  mv "$file.new" "$file"
}

# run_case <name> <expected text in the output> <steps> <command that injects the error>
# <steps> are the steps of check.sh that must catch the error. In it, tests=<pattern> runs only the tests whose name
# contains the pattern; a bare tests runs only the test named by the expected text when it is a test name (test_...),
# else all tests. The case runs as a job, in a tree of its own: the command that injects the error exits when the case is
# out of date, and that counts as a failure of the case.
run_case() {
  name="$1" expected="$2" case_steps="$3"
  shift 3
  if [ -n "${SELFTEST_ONLY:-}" ] && ! printf '%s' "$name" | grep -Eqi "$SELFTEST_ONLY"; then
    return 0
  fi
  [ -n "$case_steps" ] || { echo "selftest: the case '$name' names no step of check.sh" >&2; exit 1; }
  check_steps="" tests_filter=""
  for case_step in $case_steps; do
    case "$case_step" in
      tests=*) tests_filter="${case_step#tests=}"; check_steps="$check_steps tests" ;;
      tests) case "$expected" in test_*) tests_filter="$expected" ;; esac; check_steps="$check_steps tests" ;;
      *) check_steps="$check_steps $case_step" ;;
    esac
  done
  if [ -n "${SELFTEST_FULL:-}" ]; then
    check_steps="" tests_filter=""
  fi
  case_no=$((case_no + 1))
  start_job "$case_no" "$name" run_injected_case "$case_no" "$name" "$expected" "$check_steps" "$tests_filter" "$@"
}

# run_check <id> <tests filter> [<step>...]: check.sh of the tree of the job (all steps without arguments), its output in
# $base/<id>.check, the status that of check.sh. It runs in the background, so that a stopped job can stop it.
run_check() {
  check_id="$1" check_filter="$2"
  shift 2
  CHECK_TESTS_FILTER="$check_filter" CHECK_TESTS_JOBS="${CHECK_TESTS_JOBS:-1}" \
    sh "$tree/infra/k8s/scripts/check.sh" "$@" > "$base/$check_id.check" 2>&1 &
  check_pid=$!
  check_status=0
  wait "$check_pid" || check_status=$?
  check_pid=""
  return "$check_status"
}

# run_injected_case <id> <name> <expected> <check steps> <tests filter> <command that injects the error>: the body of the job of
# a case; the status is 1 when the case fails.
run_injected_case() {
  id="$1" name="$2" expected="$3" check_steps="$4" tests_filter="$5"
  shift 5
  fresh_copy "$id"
  "$@"
  # shellcheck disable=SC2086 # $check_steps is a list of steps
  if run_check "$id" "$tests_filter" $check_steps; then
    echo "selftest: FAIL $name: the check passed with the injected error" >&2
    return 1
  elif output="$(cat "$base/$id.check")" && printf '%s' "$output" | grep -qF -- "$expected"; then
    echo "selftest: ok   $name (the check failed: $expected)"
  else
    echo "selftest: FAIL $name: the check failed, but not with '$expected':" >&2
    printf '%s\n' "$output" | tail -n 15 >&2
    return 1
  fi
}

# The unbroken copy passes the whole check.
run_unbroken_copy() {
  fresh_copy unbroken
  if run_check unbroken ''; then
    echo "selftest: ok   the unbroken copy passes the whole check"
  else
    echo "selftest: FAIL the unbroken copy does not pass the check" >&2
    return 1
  fi
}

broken_template() { printf '\n{{ if .Values.noindex }}\n' >> "$tree/infra/k8s/charts/shop/templates/mailpit.yaml"; }
secret_key_missing() { replace infra/scripts/init-env.sh "STORE_REVALIDATE_SECRET - 32'" "STORE_REVALIDATE_SECRET - 32
SELFTEST_NEW_SECRET - 16'"; }
secret_key_dropped_from_template() { grep -v 'VARNISH_PURGE_SECRET' "$tree/infra/k8s/charts/shop/templates/secret.yaml" > "$tree/s.new" && mv "$tree/s.new" "$tree/infra/k8s/charts/shop/templates/secret.yaml"; }
invalid_manifest() { replace infra/k8s/charts/shop/templates/_helpers.tpl "revisionHistoryLimit: 2" 'revisionHistoryLimit: "two"'; }
auth_exposes_master() { replace infra/k8s/charts/shop/templates/ingress.yaml '"/realms/backoffice/" "/resources/"' '"/realms/backoffice/" "/realms/master/" "/resources/"'; }
job_before_dependency() { replace infra/k8s/charts/shop/templates/jobs.yaml '(dict "root" . "name" "migrate" "wave" "0"' '(dict "root" . "name" "migrate" "wave" "-2"'; }
image_without_digest() { replace infra/k8s/charts/shop/values.yaml "  redis: redis:8.10.3@" "  redis: redis:8.10.3 # @"; }
kube_version_lowered() { replace infra/k8s/charts/shop/Chart.yaml 'kubeVersion: ">=1.36.0-0"' 'kubeVersion: ">=1.31.0-0"'; }
brevo_without_secret_allowed() { replace infra/k8s/charts/shop/values.schema.json '"const": "brevo"' '"const": "never"'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
keycloak_config_prints_a_secret() { replace infra/k8s/charts/shop/files/scripts/keycloak-config.sh 'echo "keycloak-config: done"' 'echo "keycloak-config: done $STORE_CLIENT_SECRET"'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
create_admin_without_confirmation() { replace infra/k8s/scripts/create-admin.sh 'if [ "$answer" != tak ]; then' 'if [ "$answer" = never ]; then'; }
deploy_needs_a_missing_job() { replace .github/workflows/deploy.yml 'needs: [images, smoke, k8s-check]' 'needs: [images, smok, k8s-check]'; }
# shellcheck disable=SC2016 # the texts are lines of the workflow, with their variables
deploy_script_unquoted() { replace .github/workflows/deploy.yml '-u "$GITHUB_ACTOR" --password-stdin' '-u $GITHUB_ACTOR --password-stdin'; }
deploy_without_the_smoke_test() { replace .github/workflows/deploy.yml 'needs: [images, smoke, k8s-check]' 'needs: [images, k8s-check]'; }
deploy_without_the_k8s_check() { replace .github/workflows/deploy.yml 'needs: [images, smoke, k8s-check]' 'needs: [images, smoke]'; }
deploy_images_pushed_for_every_event() { replace .github/workflows/deploy.yml "    if: github.event_name == 'workflow_dispatch' && github.ref == 'refs/heads/main'" "    if: github.event_name != 'schedule'"; }
deploy_on_every_push() { replace .github/workflows/deploy.yml '  pull_request:' '  push:
    branches: [main]
  pull_request:'; }
# shellcheck disable=SC2016 # the texts are lines of the workflow, with their expressions
deploy_for_a_dispatch_on_any_branch() { replace .github/workflows/deploy.yml "DEPLOY: \${{ github.event_name == 'workflow_dispatch' && github.ref == 'refs/heads/main' }}" "DEPLOY: \${{ github.event_name == 'workflow_dispatch' }}"; }
# shellcheck disable=SC2016 # the texts are lines of the workflow, with their expressions
runs_for_main_cancelled() { replace .github/workflows/deploy.yml "cancel-in-progress: \${{ github.ref != 'refs/heads/main' }}" 'cancel-in-progress: true'; }
# bash -e {0} is what GitHub runs without `shell:`: no pipefail, so `make smoke | tee log` hides a red smoke test
deploy_without_pipefail() { replace .github/workflows/deploy.yml '    shell: bash' '    shell: bash -e {0}'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
deploy_push_not_atomic() { replace .github/scripts/deploy-ref.sh 'git push --atomic "$remote"' 'git push "$remote"'; }
# shellcheck disable=SC2016 # the texts are lines of the workflow, with their variables
deploy_without_the_render_check() { replace .github/workflows/deploy.yml 'run: sh infra/k8s/scripts/verify-images.sh "$RUNNER_TEMP/values-images.yaml" "$GITHUB_SHA"' 'run: "true"'; }
deploy_without_the_environment() { replace .github/workflows/deploy.yml '    environment: production' '    # no environment'; }
images_without_the_environment() { replace .github/workflows/deploy.yml '    environment: sentry' '    # no environment'; }
images_in_the_environment_production() { replace .github/workflows/deploy.yml '    environment: sentry' '    environment: production'; }
# shellcheck disable=SC2016 # the text is a line of the workflow, with an expression
workflow_env_with_a_secret() { replace .github/workflows/deploy.yml '  COMPOSE_PROJECT_NAME: deploy' '  COMPOSE_PROJECT_NAME: deploy
  LEAK: ${{ secrets.OTHER }}'; }
# shellcheck disable=SC2016 # the texts are lines of the workflow, with their variables
smoke_values_for_every_event() { replace .github/workflows/deploy.yml 'if [ "$DEPLOY" = true ]; then' 'if true; then'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
generator_accepts_short_digests() { replace infra/k8s/scripts/images-values.sh '[ "${#2}" -eq 71 ] || fail' 'true || fail'; }
package_cleanup_added() {
  cat > "$tree/.github/workflows/cleanup.yml" <<'YAML'
name: Cleanup
on:
  workflow_dispatch:
jobs:
  cleanup:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/delete-package-versions@e5bc658cc4c965c472efe991f8beea3981499c55 # v5.0.0
        with:
          package-name: shop/api
          package-type: container
          min-versions-to-keep: 3
YAML
}
argocd_shop_on_another_branch() { replace infra/k8s/argocd/apps/shop.yaml 'targetRevision: deploy-images' 'targetRevision: deploy'; }
argocd_shop_ignores_missing_images_file() { replace infra/k8s/argocd/apps/shop.yaml '      releaseName: shop' '      ignoreMissingValueFiles: true
      releaseName: shop'; }
# A (made-up) certificate of the controller in the repository: every key of init-env.sh must then be sealed.
add_certificate() { printf -- '-----BEGIN CERTIFICATE-----\nMIIDselftest\n-----END CERTIFICATE-----\n' > "$tree/infra/k8s/environments/prod/sealed-secrets.pem"; }
# The repository has the sealed secrets of production: the case removes them.
certificate_without_sealed_secrets() { add_certificate; rm "$tree/infra/k8s/environments/prod/secrets/shop-secrets.yaml"; }
# shellcheck disable=SC2016 # awk program
certificate_with_a_key_unsealed() {
  add_certificate
  {
    printf 'apiVersion: bitnami.com/v1alpha1\nkind: SealedSecret\nmetadata:\n  name: shop-secrets\n  namespace: shop\nspec:\n  encryptedData:\n'
    awk -v q="'" '/^(secrets|appendable)=/ { inblock = 1; sub(/^[a-z]+=/, "") }
      inblock { line = $0; sub("^" q, "", line); ended = (line ~ (q "$")); sub(q "$", "", line); if (line != "") { split(line, parts, " "); print parts[1] }; if (ended) inblock = 0 }' \
      "$tree/infra/scripts/init-env.sh" | grep -v '^PAYMENT_DEMO_CARD_API_KEY$' | sed 's/^\(.*\)$/    \1: AgBselftest/'
    printf '  template:\n    type: Opaque\n'
  } > "$tree/infra/k8s/environments/prod/secrets/shop-secrets.yaml"
}
plain_secret_committed() {
  printf 'apiVersion: v1\nkind: Secret\nmetadata:\n  name: shop-secrets\n  namespace: shop\nstringData:\n  POSTGRES_PASSWORD: plain\n' \
    > "$tree/infra/k8s/environments/prod/secrets/shop-secrets.yaml"
}
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
bootstrap_without_the_root_check() { replace infra/k8s/scripts/server-bootstrap.sh '[ "$(id -u)" -eq 0 ] || fail "must run as root' 'true || fail "must run as root'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
bootstrap_sets_sysctl_every_time() { replace infra/k8s/scripts/server-bootstrap.sh 'if [ "$(sysctl -n vm.max_map_count)" != 262144 ]; then' 'if true; then'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
reinitialize_without_confirmation() { replace infra/k8s/scripts/reinitialize.sh 'if [ "$answer" != tak ]; then' 'if [ "$answer" = never ]; then'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
seal_secrets_replaces_existing_keys() { replace infra/k8s/scripts/seal-secrets.sh 'grep -q "^$key$tab" "$work/$name.pairs" && continue' 'false && continue'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
smoke_pull_args_never_pull() { replace infra/k8s/scripts/tools.sh '--set image.pullPolicy=IfNotPresent' '--set image.pullPolicy=Never'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
smoke_installs_without_pull_args() { replace infra/k8s/scripts/smoke.sh '-f /kube/values-images.yaml $(smoke_pull_args)' '-f /kube/values-images.yaml'; }
secrets_application_includes_everything() { replace infra/k8s/argocd/apps/secrets.yaml 'include: "*.yaml"' 'include: "*"'; }
secret_in_a_yml_file() {
  printf 'apiVersion: v1\nkind: Secret\nmetadata:\n  name: x\n  namespace: shop\nstringData:\n  A: plain\n' > "$tree/infra/k8s/environments/prod/secrets/x.yml"
}
sealed_secrets_key_rotates() { replace infra/k8s/argocd/apps/sealed-secrets.yaml 'keyrenewperiod: "0"' 'keyrenewperiod: "720h"'; }
argocd_without_application_health() { replace infra/k8s/argocd/install/argocd.yaml 'resource.customizations.health.argoproj.io_Application' 'resource.customizations.health.argoproj.io_Other'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts
bootstrap_never_restarts_k3s() { replace infra/k8s/scripts/server-bootstrap.sh '    systemctl restart k3s' '    true'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts
bootstrap_accepts_only_a_secret_backup() { replace infra/k8s/scripts/server-bootstrap.sh "grep -Eq '^[[:space:]-]*kind: Secret\$'" "grep -q '^kind: Secret'"; }
# shellcheck disable=SC2016 # the texts are lines of the scripts
bootstrap_applies_root_whatever_the_certificate() { replace infra/k8s/scripts/server-bootstrap.sh 'if [ -f "$payload/sealed-secrets.pem" ] && ! cmp' 'if false && ! cmp'; }
# The rule *.pem without the exception for the certificate: it could not be committed.
certificate_ignored_by_git() { replace .gitignore '!infra/k8s/environments/prod/sealed-secrets.pem' '# no exception'; }
# The backup (docs/features/deploy-ops/spec.md): a repository without its password, a CronJob that may run twice at once, a
# script that goes on after an error, an access error taken for a missing repository, the backup password asked for twice.
backup_repository_without_password() { replace infra/k8s/charts/shop/templates/_helpers.tpl '- name: RESTIC_PASSWORD' '- name: RESTIC_PASSWORD_UNUSED'; }
backup_cronjob_without_forbid() { replace infra/k8s/charts/shop/templates/backup.yaml 'concurrencyPolicy: Forbid' 'concurrencyPolicy: Allow'; }
backup_script_ignores_errors() { replace infra/k8s/charts/shop/files/scripts/backup.sh 'set -eu' 'set -u'; }
backup_inits_after_any_error() { replace infra/k8s/charts/shop/files/scripts/backup.sh '    10)' '    10 | 1)'; }
# The verification of the backups (spec O3): a script that goes on after an error, a script that takes a stale snapshot for good,
# a temporary Postgres that is not a sidecar (the Job would never complete), a verification that reads the production Postgres, restic without CA certificates (https).
backup_verify_script_ignores_errors() { replace infra/k8s/charts/shop/files/scripts/backup-verify.sh 'set -eu' 'set -u'; }
backup_verify_accepts_any_age() { replace infra/k8s/charts/shop/files/scripts/backup-verify.sh 'max_age_hours=26' 'max_age_hours=99999'; }
backup_verify_postgres_not_a_sidecar() { replace infra/k8s/charts/shop/templates/backup-verify.yaml 'restartPolicy: Always' 'imagePullPolicy: IfNotPresent'; }
backup_verify_without_the_ca_certificates() { replace infra/k8s/charts/shop/templates/backup-verify.yaml '- name: SSL_CERT_FILE' '- name: SSL_CERT_FILE_UNUSED'; }
backup_verify_reads_the_production_postgres() { replace infra/k8s/charts/shop/templates/backup-verify.yaml 'value: 127.0.0.1' 'value: postgres'; }
# The monitoring (spec O5, O7): the stage that masks e-mail addresses made to match nothing, the ClusterRole of Alloy with the Secrets
# of the cluster, the Role of the token with no name of a Secret, the events without the stages, a rule that no longer drops Mailpit;
# the operator with the RBAC of its chart (a ClusterRole with all Secrets, bind and escalate), the operator with a Role that changes
# RBAC objects, the operator watching the whole cluster, the Alloy resource making its own RBAC.
monitoring_without_the_email_rule() { replace infra/k8s/argocd/apps/monitoring.yaml ']+@[' ']+Q['; }
monitoring_alloy_rules_with_secrets() { replace infra/k8s/argocd/apps/monitoring.yaml 'resources: [nodes, services, endpoints, pods, namespaces, events]' 'resources: [nodes, services, endpoints, pods, namespaces, events, secrets]'; }
monitoring_operator_with_the_rbac_of_its_chart() { replace_after infra/k8s/argocd/apps/monitoring.yaml 'ownNamespaceOnly: true' 'create: false' 'create: true'; }
monitoring_operator_changing_rbac() { replace_after infra/k8s/argocd/apps/monitoring.yaml 'resources: [serviceaccounts, services]' 'verbs: [get, list, watch, create]' 'verbs: [get, list, watch, create]
              - apiGroups: [rbac.authorization.k8s.io]
                resources: [roles, rolebindings]
                verbs: [get, list, watch, create]'; }
monitoring_operator_on_the_whole_cluster() { replace infra/k8s/argocd/apps/monitoring.yaml 'ownNamespaceOnly: true' 'ownNamespaceOnly: false'; }
monitoring_alloy_making_its_own_rbac() { replace_after infra/k8s/argocd/apps/monitoring.yaml 'presets: [deployment]' 'create: false' 'create: true'; }
monitoring_role_on_all_secrets_of_the_shop() { replace infra/k8s/argocd/apps/monitoring.yaml 'resourceNames: [grafana-cloud, shop-exporter]' 'resourceNames: []'; }
monitoring_events_without_the_stages() { replace infra/k8s/argocd/apps/monitoring.yaml 'extraLogProcessingStages: *logStages' 'extraLogProcessingStages: ""'; }
monitoring_collecting_mailpit() { replace infra/k8s/argocd/apps/monitoring.yaml 'regex         = "shop;mailpit"' 'regex         = "shop;mailpit-other"'; }
# The render of the monitoring: a chart version that has no digest in monitoring-render.sh, an archive with another digest, stages
# that Alloy does not accept.
monitoring_chart_version_without_a_digest() { replace infra/k8s/argocd/apps/monitoring.yaml 'targetRevision: 4.6.0' 'targetRevision: 4.5.0'; }
monitoring_chart_digest_differs() { replace infra/k8s/scripts/monitoring-render.sh 'k8s-monitoring-4.6.0) echo 082ecdce' 'k8s-monitoring-4.6.0) echo 082ecdcf'; }
# The admission policies of monitoring (spec O5): the policy on the access to the host or the binding of the policy on the tokens
# removed, a policy that only warns or lets a request pass when it fails, the policies in the same wave as the workloads, the
# exception of node-exporter by its labels; the operator with a Role on DaemonSets or changing every Deployment; Alloy with the
# proxy of the nodes; the Secret of the token given to a group of service accounts; the policy on Services removed, letting a
# NodePort through or not looking at the external IPs; the policy on pods not looking at the priority class.
monitoring_without_the_host_policy() { drop_extra_object ValidatingAdmissionPolicy monitoring-no-host-access; }
monitoring_without_the_token_binding() { drop_extra_object ValidatingAdmissionPolicyBinding monitoring-no-service-account-tokens; }
monitoring_policy_that_warns() { replace infra/k8s/argocd/apps/monitoring.yaml 'validationActions: [Deny]' 'validationActions: [Warn]'; }
monitoring_policy_that_fails_open() { replace infra/k8s/argocd/apps/monitoring.yaml 'failurePolicy: Fail' 'failurePolicy: Ignore'; }
monitoring_policy_with_the_workloads() { replace infra/k8s/argocd/apps/monitoring.yaml 'argocd.argoproj.io/sync-wave: "-1"' 'argocd.argoproj.io/sync-wave: "0"'; }
monitoring_node_exporter_by_its_labels() { replace infra/k8s/argocd/apps/monitoring.yaml "request.userInfo.username == 'system:serviceaccount:kube-system:daemon-set-controller'" "object.metadata.labels['app.kubernetes.io/name'] == 'node-exporter'"; }
monitoring_operator_with_daemon_sets() { replace infra/k8s/argocd/apps/monitoring.yaml 'resources: [deployments]' 'resources: [deployments, daemonsets]'; }
monitoring_operator_changing_every_deployment() { replace_after infra/k8s/argocd/apps/monitoring.yaml 'resources: [deployments]' 'resourceNames: [monitoring-alloy]' 'resourceNames: [monitoring-alloy, monitoring-kube-state-metrics]'; }
monitoring_alloy_with_the_proxy_of_the_nodes() { replace infra/k8s/argocd/apps/monitoring.yaml 'resources: [nodes/metrics, pods/log]' 'resources: [nodes/metrics, nodes/proxy, pods/log]'; }
monitoring_token_for_a_group() { replace_after infra/k8s/argocd/apps/monitoring.yaml 'name: alloy-grafana-cloud' '- kind: ServiceAccount' '- kind: Group
                name: system:serviceaccounts:monitoring
                apiGroup: rbac.authorization.k8s.io
              - kind: ServiceAccount'; }
monitoring_without_the_service_policy() { drop_extra_object ValidatingAdmissionPolicy monitoring-cluster-ip-services; }
monitoring_service_policy_with_node_ports() { replace infra/k8s/argocd/apps/monitoring.yaml "object.spec.type == 'ClusterIP')" "object.spec.type in ['ClusterIP', 'NodePort'])"; }
monitoring_service_policy_without_external_ips() { replace infra/k8s/argocd/apps/monitoring.yaml '&& (!has(object.spec.externalIPs) || object.spec.externalIPs.size() == 0)' '&& true'; }
monitoring_pods_with_priority_classes_of_the_system() { replace infra/k8s/argocd/apps/monitoring.yaml "!variables.podSpec.priorityClassName.startsWith('system-')" "variables.podSpec.priorityClassName != ''"; }
# The exporters of the databases (spec RUNTIME-CONFIG, D7): the statements of Postgres among the collectors, the DSN written in the config,
# a label that carries the text of a query allowed through, and the rule that masks the values in the message of an error of Postgres
# that matches no line.
monitoring_exporter_with_the_statements() { replace infra/k8s/argocd/apps/monitoring.yaml '"wal", "long_running_transactions"]' '"wal", "long_running_transactions", "stat_statements"]'; }
monitoring_exporter_with_the_dsn_in_the_config() { replace infra/k8s/argocd/apps/monitoring.yaml '.data["POSTGRES_EXPORTER_DSN"]]' '.data["POSTGRES_EXPORTER_DSN"], "postgresql://exporter:pw@postgres.shop.svc.cluster.local:5432/postgres?sslmode=disable"]'; }
monitoring_exporter_with_the_query_label() { replace infra/k8s/argocd/apps/monitoring.yaml '|wait_event_type|wait_event"' '|wait_event_type|wait_event|query"'; }
monitoring_postgres_labels_cut_to_the_database_and_the_state() { replace infra/k8s/argocd/apps/monitoring.yaml 'regex  = "__name__|job|instance|datname|state|usename|application_name|backend_type|wait_event_type|wait_event"' 'regex  = "__name__|job|instance|datname|state"'; }
# The rules shop-closed (scripts/shop-closed.sh): Alloy on every port, and every namespace; Traefik of make closed-rule on every port, and
# Traefik in the rule of make generate.
generate_rule_for_alloy_on_all_ports() { replace infra/k8s/scripts/shop-closed.sh '"ports":[{"protocol":"TCP","port":5432},{"protocol":"TCP","port":9200},{"protocol":"TCP","port":6379},{"protocol":"TCP","port":15692},{"protocol":"TCP","port":9180}]' '"ports":[]'; }
generate_rule_for_alloy_of_every_namespace() { replace infra/k8s/scripts/shop-closed.sh '"namespaceSelector":{"matchLabels":{"kubernetes.io/metadata.name":"monitoring"}}' '"namespaceSelector":{}'; }
closed_rule_for_traefik_on_every_port() { replace_after infra/k8s/scripts/shop-closed.sh "closed_rule_manifest='" '"ports":[{"protocol":"TCP","port":8080}]' '"ports":[]'; }
# shellcheck disable=SC2016 # the texts are lines of the script
generate_rule_with_traefik() { replace infra/k8s/scripts/generate.sh '"$generate_rule_manifest" | kc create' '"$closed_rule_manifest" | kc create'; }
monitoring_without_the_rule_of_the_values_of_postgres() { replace infra/k8s/argocd/apps/monitoring.yaml '(?:ERROR|FATAL|PANIC|WARNING):' '(?:ERRORS|FATALS):'; }
monitoring_stages_alloy_rejects() { replace infra/k8s/argocd/apps/monitoring.yaml 'drop_counter_reason = "postgres_detail_statement"' 'drop_counter_reason ='; }
seal_secrets_looks_for_the_backup_in_another_file() { replace infra/k8s/scripts/seal-secrets.sh '  name=shop-backup' '  name=shop-backup-other'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts, with their variables
restore_without_confirmation() { replace infra/k8s/scripts/restore.sh '[ "$answer" = tak ] || refuse' '[ "$answer" = never ] && refuse'; }
# The CronJob demo-data (docs/features/demo-data/spec.md, docs/features/demo-scale/spec.md): its Jobs delete the data of every module,
# so a CronJob that is not suspended (everywhere, or only with the images of a release, the server) would run on its schedule. Its
# script runs the generator only with DEMO_DATA_CONFIRM (here: without either check), stops it with a guard of the free space (here: no
# guard) and stops its whole process group, also the command it runs in the foreground (here: only the generator).
demo_data_not_suspended() { replace_after infra/k8s/charts/shop/templates/demo-data.yaml 'schedule: "0 0 1 1 *"' 'suspend: true' 'suspend: false'; }
# shellcheck disable=SC2016 # the texts are lines of the template
demo_data_not_suspended_in_prod() {
  replace_after infra/k8s/charts/shop/templates/demo-data.yaml 'schedule: "0 0 1 1 *"' 'suspend: true' 'suspend: {{ not .Values.image.requireDigests }}'
}
# shellcheck disable=SC2016 # the texts are lines of the script
demo_data_script_without_the_confirmation() {
  replace infra/k8s/charts/shop/files/scripts/demo-data.sh 'if [ -z "$confirm" ]; then' 'if false; then'
  replace infra/k8s/charts/shop/files/scripts/demo-data.sh 'elif [ "$confirm" = "$profile" ]; then' 'elif :; then'
}
demo_data_script_without_the_guard() { replace infra/k8s/charts/shop/files/scripts/demo-data.sh 'guard &' ': guard &'; }
# shellcheck disable=SC2016 # the texts are lines of the script
demo_data_script_stops_only_the_generator() {
  replace infra/k8s/charts/shop/files/scripts/demo-data.sh 'kill -TERM "-$gen_pid"' 'kill -TERM "$gen_pid"'
  replace infra/k8s/charts/shop/files/scripts/demo-data.sh 'kill -KILL "-$gen_pid"' 'kill -KILL "$gen_pid"'
}
# make generate deletes the Job demo-data-run of the run before right before the new one (here: it keeps it), and make open refuses without a
# Job demo-data-run that completed (here: it opens after any Job): either way make open could take an earlier success.
# shellcheck disable=SC2016 # the texts are lines of the scripts
generate_keeps_the_previous_run() { replace infra/k8s/scripts/generate.sh 'kc delete job "$job" --cascade' ': kc delete job "$job" --cascade'; }
# shellcheck disable=SC2016 # the texts are lines of the scripts
open_without_the_check_of_the_run() { replace infra/k8s/scripts/open.sh '[ "${run_state%% *}" = Complete ] ||' ': ||'; }
# make open run by hand takes the lock demo-data-lock (here: it takes none), so a make generate started meanwhile cannot replace the Job
# that make open checked before it deletes the rule shop-closed.
# shellcheck disable=SC2016 # the texts are lines of the scripts
open_without_the_lock() { replace infra/k8s/scripts/open.sh 'lock_take open || refuse "$lock_error"' ':'; }
# The CronJob load (docs/features/demo-scale/spec.md): a Job of it checkouts an order in the data, so a CronJob that is not suspended
# would run on its schedule; the k6 image of the chart is the one of load/k6.sh (a new k6 is changed in both places).
load_not_suspended() { replace_after infra/k8s/charts/shop/templates/load.yaml 'schedule: "0 0 1 1 *"' 'suspend: true' 'suspend: false'; }
# The CronJob reindex (docs/features/search/spec.md, "Infrastruktura"): not suspended it would rebuild the index on its schedule, and
# make reindex that goes on without the word tak would rebuild it without the confirmation.
reindex_not_suspended() { replace_after infra/k8s/charts/shop/templates/reindex.yaml 'schedule: "0 0 1 1 *"' 'suspend: true' 'suspend: false'; }
# Every transport of messenger.yaml but failed has a consumer in compose and in the chart (docs/features/async-indexing/spec.md): a
# transport that no worker consumes, and worker-indexing that stops consuming the queue of the batches, are found.
transport_without_consumer() { replace apps/api/config/packages/messenger.yaml '            indexing_finalize:' '            orphan_transport:
                dsn: "in-memory://"
            indexing_finalize:'; }
indexing_worker_without_its_queue() { replace infra/k8s/charts/shop/templates/api.yaml '(list "indexing_finalize" "indexing")' '(list "indexing_finalize")'; }
# shellcheck disable=SC2016 # the text is a line of the script, with its variables
reindex_without_confirmation() { replace infra/k8s/scripts/reindex.sh '[ "$answer" = tak ] || refuse' '[ "$answer" = never ] && refuse'; }
load_k6_digest_differs() { replace infra/k8s/charts/shop/values.yaml '@sha256:2dd4756ec6e1' '@sha256:2dd4756ec6e0'; }
deploy_workflow_missing() { rm "$tree/.github/workflows/deploy.yml"; }
postgres_conf_link_missing() { rm "$tree/infra/k8s/charts/shop/files/postgresql.conf"; }
# A request of a service in prod that takes the node over its memory: the check names the service and the sums (tests/budget.py).
prod_requests_over_the_node() {
  replace "infra/k8s/environments/prod/values.yaml" "elasticsearch: { requests: { cpu: 1500m, memory: 4Gi }, limits: { memory: 8Gi } }" \
    "elasticsearch: { requests: { cpu: 1500m, memory: 16Gi }, limits: { memory: 16Gi } }"
}
postgres_command_reads_another_file() { replace infra/k8s/charts/shop/templates/postgres.yaml '  - config_file=/etc/postgresql/postgresql.conf' '  - config_file=/etc/postgresql/another.conf'; }
# The alert rules (docs/features/deploy-ops/spec.md, O6): the render test sees the rule without its absent, promtool sees an
# expression that does what the scenarios do not allow.
backup_missing_without_absent() { replace infra/k8s/charts/shop/templates/00-alerts.yaml 'absent_over_time(kube_cronjob_status_last_successful_time{namespace="{{ .ns }}", cronjob="{{ .cronjob }}"}[30m])' 'vector(0) > 1'; }
# RateLimitsOff (docs/features/abuse-limits/spec.md, L12) without the branch for a metric that is gone: a deleted CronJob or a silent
# server would be no alert (the render test sees the expression without its absent).
# shellcheck disable=SC2016 # the texts are lines of the template, with their variables
rate_limits_off_without_absent() { replace infra/k8s/charts/shop/templates/00-alerts.yaml '{{- include "shop.alerts.cronjobMissing" (dict "ns" $ns "cronjob" "rate-limit-check" "threshold" "17 * 60") | nindent 12 }}' 'time() - max by (namespace, cronjob) (kube_cronjob_status_last_successful_time{namespace="{{ $ns }}", cronjob="rate-limit-check"}) > 17 * 60'; }
node_disk_full_at_exactly_85_percent() { replace infra/k8s/charts/shop/templates/00-alerts.yaml '< 0.15' '<= 0.15'; }
alert_rule_with_a_syntax_error() { replace infra/k8s/charts/shop/templates/00-alerts.yaml 'expr: absent(kube_node_info)' 'expr: absent(kube_node_info) and'; }
nothing_broken() { :; }

# The slowest job starts first.
if [ -z "${SELFTEST_ONLY:-}" ]; then
  start_job unbroken "the unbroken copy" run_unbroken_copy
fi

run_case "broken template" "unexpected EOF" "lint" broken_template
run_case "init-env.sh key missing from the secret template" "keys of infra/scripts/init-env.sh missing from the secret template" "tests=test_secrets." secret_key_missing
run_case "key dropped from the secret template" "VARNISH_PURGE_SECRET" "tests=test_secrets." secret_key_dropped_from_template
run_case "invalid manifest" "is invalid" "render kubeconform" invalid_manifest
run_case "auth ingress exposing the master realm" "test_auth_exposes_only_the_realms_of_the_shop_and_the_resources" "tests" auth_exposes_master
run_case "job in a wave before its dependency" "waits for postgres" "tests=test_waves." job_before_dependency
run_case "third-party image without a digest" "/images/redis" "lint" image_without_digest
run_case "chart allowed on Kubernetes without stable image volumes" "Kubernetes 1.35: the render succeeded, it must fail" "schema" kube_version_lowered
run_case "orderMail brevo allowed without the Brevo secret" "orderMail brevo without the Brevo secret: the render succeeded" "schema" brevo_without_secret_allowed
run_case "keycloak-config printing a secret" "test_no_secret_is_in_the_arguments_or_in_the_output" "tests" keycloak_config_prints_a_secret
run_case "create-admin going on without tak" "test_without_the_word_tak_nothing_runs" "tests" create_admin_without_confirmation
run_case "deploy.yml needing a job that does not exist" "needs job \"smok\"" "actionlint" deploy_needs_a_missing_job
run_case "unquoted variable in a run script of deploy.yml (shellcheck)" "SC2086" "actionlint" deploy_script_unquoted
run_case "deploy without waiting for the smoke test" "test_it_needs_a_green_smoke_test_and_the_images" "tests" deploy_without_the_smoke_test
run_case "deploy without waiting for make -C infra/k8s check" "test_deploy_waits_for_the_check" "tests" deploy_without_the_k8s_check
run_case "images pushed for every event" "test_images_are_pushed_and_deploy_moves_only_for_a_dispatch_on_main" "tests" deploy_images_pushed_for_every_event
run_case "deploy.yml triggered by a push to main" "test_there_is_no_push_trigger" "tests" deploy_on_every_push
run_case "deployment for a dispatch on any branch" "test_images_are_pushed_and_deploy_moves_only_for_a_dispatch_on_main" "tests" deploy_for_a_dispatch_on_any_branch
run_case "runs for main cancelled" "test_runs_for_main_are_never_cancelled_and_other_runs_are" "tests" runs_for_main_cancelled
run_case "deploy.yml steps without pipefail (smoke test piped to tee)" "test_every_run_step_has_pipefail" "tests" deploy_without_pipefail
run_case "deploy pushing the two branches without --atomic" "test_the_script_pushes_both_branches_in_one_atomic_push" "tests" deploy_push_not_atomic
run_case "deploy without the check of the render of prod" "test_the_render_of_prod_is_checked_before_anything_is_published" "tests" deploy_without_the_render_check
run_case "deploy job without the environment production" "test_no_workflow_uses_a_secret_outside_a_main_only_environment" "tests" deploy_without_the_environment
run_case "images job without the environment sentry" "test_no_workflow_uses_a_secret_outside_a_main_only_environment" "tests" images_without_the_environment
run_case "images job in the environment production" "test_only_the_deploy_job_has_the_environment_production" "tests=test_only_the_deploy_job" images_in_the_environment_production
run_case "a secret in the env of the workflow" "env/LEAK: a secret at the level of the workflow" "tests=test_no_workflow_uses_a_secret" workflow_env_with_a_secret
run_case "smoke test on the registry images for every event" "test_on_a_deployment_the_first_install_uses_the_values_file_and_the_registry" "tests" smoke_values_for_every_event
run_case "images values generator accepting a short digest" "test_a_missing_or_malformed_digest_fails_and_writes_nothing" "tests" generator_accepts_short_digests
run_case "a workflow that deletes package versions (retention)" "test_no_workflow_deletes_package_versions" "tests" package_cleanup_added
run_case "Argo CD shop application on another branch than the rest" "test_everything_from_git_tracks_the_same_branch_of_the_same_repository" "tests" argocd_shop_on_another_branch
run_case "Argo CD shop application ignoring a missing images file" "test_the_values_are_the_profile_and_the_images_file_in_this_order_and_nothing_else" "tests" argocd_shop_ignores_missing_images_file
run_case "certificate of Sealed Secrets ignored by git" "is ignored by git" "gitignore" certificate_ignored_by_git
run_case "certificate in the repository and no sealed secrets" "keys of infra/scripts/init-env.sh without a sealed value" "tests=test_sealed_secrets." certificate_without_sealed_secrets
run_case "certificate in the repository and one key unsealed" "PAYMENT_DEMO_CARD_API_KEY" "tests=test_sealed_secrets." certificate_with_a_key_unsealed
run_case "plain secret committed to environments/prod/secrets" "not a SealedSecret" "tests=test_sealed_secrets." plain_secret_committed
run_case "bootstrap without the check for root" "FAIL no root" "bootstrap" bootstrap_without_the_root_check
run_case "bootstrap setting vm.max_map_count on every run" "FAIL sysctl again" "bootstrap" bootstrap_sets_sysctl_every_time
run_case "reinitialize going on without tak" "test_without_the_word_tak_nothing_runs" "tests" reinitialize_without_confirmation
run_case "seal-secrets.sh sealing keys that are already there" "test_the_second_run_changes_nothing_and_does_not_call_kubeseal" "tests" seal_secrets_replaces_existing_keys
run_case "smoke pull arguments that never pull" "test_the_images_are_those_of_the_registry_by_digest_and_may_be_pulled" "tests" smoke_pull_args_never_pull
run_case "smoke installing without the pull arguments" "test_smoke_sh_uses_the_values_file_and_checks_the_digests_of_the_pods" "tests" smoke_installs_without_pull_args
run_case "secrets application including every file" "test_the_application_includes_only_yaml" "tests" secrets_application_includes_everything
run_case "secret in a yml file of the secrets directory" "test_the_directory_of_the_repository_has_only_yaml_files_and_the_two_documents" "tests" secret_in_a_yml_file
run_case "sealed secrets key that rotates" "test_the_key_of_the_controller_is_not_rotated" "tests" sealed_secrets_key_rotates
run_case "Argo CD without the health of applications" "test_the_root_waits_for_the_health_of_the_applications_of_the_waves" "tests" argocd_without_application_health
run_case "bootstrap never restarting k3s" "FAIL restart" "bootstrap" bootstrap_never_restarts_k3s
run_case "bootstrap accepting only a plain Secret backup" "FAIL list backup" "bootstrap" bootstrap_accepts_only_a_secret_backup
run_case "bootstrap applying root whatever the certificate" "FAIL other cert" "bootstrap" bootstrap_applies_root_whatever_the_certificate
run_case "backup repository without its password" "test_the_repository_always_comes_with_its_password" "tests" backup_repository_without_password
run_case "backup CronJob without concurrencyPolicy Forbid" "test_it_runs_every_night_at_three_in_warsaw_and_never_twice_at_once" "tests" backup_cronjob_without_forbid
run_case "backup script that goes on after an error" "test_the_script_is_posix_sh_and_stops_at_the_first_error" "tests" backup_script_ignores_errors
run_case "backup initializing a repository after any error" "test_another_error_of_access_is_an_error_and_not_an_init" "tests" backup_inits_after_any_error
run_case "verification script that goes on after an error" "test_the_script_is_posix_sh_and_stops_at_the_first_error" "tests" backup_verify_script_ignores_errors
run_case "verification accepting a snapshot of any age" "test_a_snapshot_older_than_26_hours_is_an_error_that_says_so" "tests" backup_verify_accepts_any_age
run_case "verification with the temporary Postgres that is not a sidecar" "test_the_postgres_is_a_sidecar_that_the_end_of_the_verification_stops" "tests" backup_verify_postgres_not_a_sidecar
run_case "verify without the CA certificates of restic" "test_restic_trusts_the_certificates_of_its_own_image" "tests" backup_verify_without_the_ca_certificates
run_case "verification that reads the production Postgres" "test_nothing_of_the_production_database_is_reachable" "tests" backup_verify_reads_the_production_postgres
run_case "seal-secrets looking for the existing backup secret in another file (it asks for the password again)" "test_the_backup_is_created_once_then_nothing_is_asked" "tests" seal_secrets_looks_for_the_backup_in_another_file
run_case "monitoring masking no e-mail address" "e-mail 'jan.kowalski' came out of Alloy" "tests=test_log_masking." monitoring_without_the_email_rule
run_case "Alloy with a ClusterRole that reads all Secrets" "with access to Secrets outside monitoring" "tests=test_monitoring." monitoring_alloy_rules_with_secrets
run_case "Alloy Operator with the RBAC of its chart" "gives the operator rights outside the namespace monitoring" "tests=test_monitoring." monitoring_operator_with_the_rbac_of_its_chart
run_case "Alloy Operator with a Role that changes RBAC objects" "can bind, escalate, impersonate, change RBAC objects or reach into pods, tokens and nodes" "tests=test_monitoring." monitoring_operator_changing_rbac
run_case "Alloy Operator watching the whole cluster" "test_the_operator_watches_only_its_own_namespace" "tests" monitoring_operator_on_the_whole_cluster
run_case "Alloy resource making its own RBAC" "the Alloy resource makes its own RBAC" "tests=test_monitoring." monitoring_alloy_making_its_own_rbac
run_case "Role of Alloy on all Secrets of the shop" "the Role does not name exactly the Secrets of Alloy" "tests=test_monitoring." monitoring_role_on_all_secrets_of_the_shop
run_case "cluster events without the stages that mask" "do not get the same stages" "tests=test_log_masking." monitoring_events_without_the_stages
run_case "monitoring collecting Mailpit" "test_the_rules_drop_exactly_the_disabled_sources_of_the_shop" "tests" monitoring_collecting_mailpit
run_case "monitoring chart version without a pinned digest" "has no sha256 in scripts/monitoring-render.sh" "render" monitoring_chart_version_without_a_digest
run_case "monitoring chart archive with another digest" "of scripts/monitoring-render.sh" "render" monitoring_chart_digest_differs
run_case "monitoring stages that Alloy rejects" "Alloy rejects the rendered configuration" "render" monitoring_stages_alloy_rejects
run_case "exporter of Postgres with the collector of the statements" "the list replaces the default list of collectors" "tests=test_monitoring." monitoring_exporter_with_the_statements
run_case "exporter of Postgres with the DSN in the configuration" "test_the_dsn_is_a_secret_value_of_a_secret_of_the_cluster_and_nowhere_in_text" "tests" monitoring_exporter_with_the_dsn_in_the_config
run_case "exporter of Postgres with a label of the text of a query" "test_only_the_named_labels_leave_and_none_is_the_text_of_a_query" "tests" monitoring_exporter_with_the_query_label
run_case "exporter of Postgres with the labels cut to the database and the state" "test_the_sessions_of_every_group_arrive_and_add_up_to_the_sessions_of_postgres" "tests" monitoring_postgres_labels_cut_to_the_database_and_the_state
run_case "rule shop-closed that lets Alloy through on every port" "test_nothing_else_of_monitoring_and_nothing_else_of_alloy_gets_in" "tests" generate_rule_for_alloy_on_all_ports
run_case "rule shop-closed that lets Alloy through from every namespace" "test_nothing_else_of_monitoring_and_nothing_else_of_alloy_gets_in" "tests" generate_rule_for_alloy_of_every_namespace
run_case "rule of make closed-rule that lets Traefik through on every port" "test_the_rule_of_a_closed_shop_is_replaced_with_the_current_one_and_the_shop_stays_closed" "tests" closed_rule_for_traefik_on_every_port
run_case "rule of make generate that lets Traefik through" "test_the_pods_of_the_shop_still_reach_each_other_and_the_public_is_still_shut_out" "tests" generate_rule_with_traefik
run_case "monitoring without the rule that masks the values of the errors of Postgres" "came out of Alloy" "tests=test_log_masking." monitoring_without_the_rule_of_the_values_of_postgres
run_case "monitoring without the policy on the access to the host" "test_three_policies_each_bound_to_the_namespace_monitoring_that_deny_and_fail_closed" "tests" monitoring_without_the_host_policy
run_case "monitoring without the binding of the policy on the tokens" "test_three_policies_each_bound_to_the_namespace_monitoring_that_deny_and_fail_closed" "tests" monitoring_without_the_token_binding
run_case "monitoring admission policy that only warns" "test_three_policies_each_bound_to_the_namespace_monitoring_that_deny_and_fail_closed" "tests" monitoring_policy_that_warns
run_case "monitoring admission policy that fails open" "test_three_policies_each_bound_to_the_namespace_monitoring_that_deny_and_fail_closed" "tests" monitoring_policy_that_fails_open
run_case "monitoring admission policy in the wave of the workloads" "test_the_policies_and_their_bindings_come_before_everything_else_of_the_application" "tests" monitoring_policy_with_the_workloads
run_case "monitoring admission policy that knows node-exporter by its labels" "test_the_only_exception_is_node_exporter_which_the_operator_cannot_forge" "tests" monitoring_node_exporter_by_its_labels
run_case "Alloy Operator with a Role on DaemonSets" "test_the_operator_changes_only_its_alloy_and_makes_only_deployments" "tests" monitoring_operator_with_daemon_sets
run_case "Alloy Operator changing the Deployment of kube-state-metrics" "test_the_operator_changes_only_its_alloy_and_makes_only_deployments" "tests" monitoring_operator_changing_every_deployment
run_case "Alloy with the proxy of the nodes" "can bind, escalate, impersonate, change RBAC objects or reach into pods, tokens and nodes" "tests=test_monitoring." monitoring_alloy_with_the_proxy_of_the_nodes
run_case "the token of Alloy given to a group of service accounts" "not to Alloy only" "tests=test_monitoring." monitoring_token_for_a_group
run_case "monitoring without the policy on Services" "test_three_policies_each_bound_to_the_namespace_monitoring_that_deny_and_fail_closed" "tests" monitoring_without_the_service_policy
run_case "monitoring Service policy letting NodePort through" "test_the_service_policy_lets_only_cluster_ips_without_external_addresses_through" "tests" monitoring_service_policy_with_node_ports
run_case "monitoring Service policy without the external IPs" "test_the_service_policy_lets_only_cluster_ips_without_external_addresses_through" "tests" monitoring_service_policy_without_external_ips
run_case "monitoring pod policy without the priority classes of the system" "test_no_pod_and_no_template_of_a_pod_gets_a_priority_class_of_the_system" "tests" monitoring_pods_with_priority_classes_of_the_system
run_case "restore going on without tak" "test_without_the_word_tak_nothing_changes" "tests" restore_without_confirmation
run_case "demo-data CronJob that is not suspended" "test_the_cronjob_is_suspended_so_that_it_never_runs_by_itself" "tests" demo_data_not_suspended
run_case "demo-data CronJob that is not suspended in prod" "test_the_cronjob_is_suspended_so_that_it_never_runs_by_itself" "tests" \
  demo_data_not_suspended_in_prod
run_case "demo-data script without the check of DEMO_DATA_CONFIRM" "test_without_the_confirmation_nothing_starts_and_the_code_is_64" "tests" \
  demo_data_script_without_the_confirmation
run_case "demo-data script without the space guard" \
  "test_the_space_falling_below_the_floor_stops_the_whole_group_with_the_command_in_the_foreground" "tests" demo_data_script_without_the_guard
run_case "demo-data script that stops only the generator and not its process group" "test_term_stops_the_group_with_the_command_in_the_foreground" \
  "tests" demo_data_script_stops_only_the_generator
run_case "make generate that keeps the Job demo-data-run of the run before" "test_the_previous_run_is_deleted_right_before_the_new_job_after_the_closing_and_the_secret" \
  "tests" generate_keeps_the_previous_run
run_case "make open after a Job demo-data-run that did not complete" "test_without_a_job_demo_data_run_that_completed_it_refuses" "tests" \
  open_without_the_check_of_the_run
run_case "make open without the lock of make generate and make open" "test_make_open_keeps_the_rule_while_another_make_generate_would_replace_the_job" \
  "tests" open_without_the_lock
run_case "load CronJob that is not suspended" "test_the_load_cronjob_is_suspended_so_that_it_never_runs_by_itself" "tests" load_not_suspended
run_case "reindex CronJob that is not suspended" "test_the_reindex_cronjob_is_suspended_so_that_it_never_runs_by_itself" "tests" reindex_not_suspended
run_case "make reindex going on without tak" "test_reindex_without_the_word_tak_creates_no_job" "tests" reindex_without_confirmation
run_case "a transport of messenger.yaml that no worker consumes" "test_the_workers_consume_every_transport_but_failed" "tests" transport_without_consumer
run_case "worker-indexing that does not consume the queue indexing" "test_the_workers_consume_every_transport_but_failed" "tests" indexing_worker_without_its_queue
run_case "k6 image of the chart with another digest than load/k6.sh" "test_the_values_pin_the_image_of_the_runner_of_the_scripts" "tests" load_k6_digest_differs
run_case "BackupMissing without the absent for a metric that is gone" "test_the_alerts_of_missing_data_have_an_absent" "tests" backup_missing_without_absent
run_case "RateLimitsOff without the absent for a metric that is gone" "test_the_alerts_of_missing_data_have_an_absent" "tests" rate_limits_off_without_absent
run_case "NodeDiskFull firing at exactly 85 percent (promtool)" "alertname: NodeDiskFull" "alerts" node_disk_full_at_exactly_85_percent
run_case "alert rule with a PromQL syntax error" "parse error" "alerts" alert_rule_with_a_syntax_error
run_case "deploy.yml missing" "deploy.yml is missing" "actionlint" deploy_workflow_missing
run_case "link of postgresql.conf missing from the chart" "postgres-config/postgresql.conf" "tests=test_files." postgres_conf_link_missing
run_case "request of a service in prod over the memory of the node" "elasticsearch 16.00 GiB" "tests=test_prod_fits_the_server" prod_requests_over_the_node
run_case "command of Postgres that reads another file than the mounted one" "test_the_command_reads_the_file_and_takes_the_memory_from_the_values_of_the_environment" "tests" postgres_command_reads_another_file

wait
# Every job is over: nothing is left for cleanup to stop (and no process number to be reused by another process).
child_pids=""
failures=0
for name_file in "$base"/name-*; do
  [ -e "$name_file" ] || continue
  id="${name_file##*/name-}"
  if [ ! -e "$base/done-$id" ]; then
    # The job was killed (by the system, for lack of memory) before it could report.
    echo "selftest: FAIL $(cat "$name_file"): it did not report a result" >&2
    failures=$((failures + 1))
  elif [ -e "$base/failed-$id" ]; then
    failures=$((failures + 1))
  fi
done
if [ "$failures" -ne 0 ]; then
  echo "selftest: $failures case(s) failed" >&2
  exit 1
fi
echo "selftest: ok"
