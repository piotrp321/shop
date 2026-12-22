#!/bin/sh
# Functions of measure.sh that are tested alone (tests/test_measure.py); also copied into the Jobs (k6_outcome, baseline_outcome,
# need_file, hold_results).
# POSIX sh, no side effects on sourcing.

# k6_runs_valid "<runs>": every run is name:kind:share[,kind:share...] with a name of [a-z0-9-], a kind that only reads
# (home, category, product, search; cart and anything else write or are unknown) and a share that is a positive number.
# Prints the reason to stderr and returns 1 on the first problem; creates nothing.
k6_runs_valid() {
  [ -n "$1" ] || { echo "measure: MEASURE_K6_RUNS is empty" >&2; return 1; }
  for run in $1; do
    name="${run%%:*}"
    mix="${run#*:}"
    case "$name" in "" | *[!a-z0-9-]*) echo "measure: a k6 run needs a name of a-z, 0-9 and -: '$run'" >&2; return 1 ;; esac
    [ "$mix" != "$run" ] && [ -n "$mix" ] || { echo "measure: a k6 run looks like name:kind:share,kind:share, got '$run'" >&2; return 1; }
    old_ifs="$IFS"
    IFS=,
    # shellcheck disable=SC2086 # splitting on commas is the point
    set -- $mix
    IFS="$old_ifs"
    for part in "$@"; do
      kind="${part%%:*}"
      share="${part#*:}"
      case "$kind" in
        home | category | product | search) ;;
        *) echo "measure: the kind '$kind' is not allowed in MEASURE_K6_RUNS (read only: home, category, product, search): '$run'" >&2; return 1 ;;
      esac
      case "$share" in "" | *[!0-9]* | 0*) echo "measure: the share of '$kind' is not a positive number: '$run'" >&2; return 1 ;; esac
    done
  done
}

# The settings of load/shop.js and its libraries a run may give (its header); the stage sets the addresses, the token, the profile and
# the result itself, and no variable of the process of the Job (PATH, K6_* and the like) is a setting.
SHOP_SETTINGS="BOT_SHARE CAPACITY_SCALE CAPACITY_SCALES CAPACITY_STEP_SECONDS DISCOVER_CHUNKS DISCOVER_CHUNK_COUNT DISCOVER_PRODUCTS FRESHNESS_POLL_MS \
FRESHNESS_RATE FRESHNESS_TIMEOUT_SECONDS FRESHNESS_VARIANTS POOL_CHUNKS POOL_PHRASES POOL_PRODUCTS RUN_SEED SHOP_LEVEL SHOP_SCENARIOS SHOP_SECONDS SHOP_VUS_PER_RATE \
SPIKE_AT TRAFFIC WRITE_PRICE_SHARE WRITE_VARIANTS ZIPF_S"
# The ramp between two parts of a profile in load/shop.js (RAMP_SECONDS): a step of the capacity is longer.
SHOP_RAMP_SECONDS=10

# shop_env_valid "<settings>": the settings of load/shop.js for the stage shop, NAME=value separated by spaces: a name of SHOP_SETTINGS
# (the stage sets the addresses, the panel session, the profile and the result itself), a non-empty value of A-Z, a-z, 0-9 and . , : _ -
# (several values in one: commas, e.g. CAPACITY_SCALES=0.5,1); SHOP_SECONDS whole seconds above 0, CAPACITY_STEP_SECONDS whole seconds
# above the ramp, RUN_SEED a whole number (0 included), SHOP_LEVEL ambitious or basic. Prints the reason to stderr and returns 1 on the first problem; creates nothing.
shop_env_valid() {
  for setting in $1; do
    name="${setting%%=*}"
    value="${setting#*=}"
    [ "$name" != "$setting" ] || { echo "measure: a setting of MEASURE_SHOP_ENV looks like NAME=value, got '$setting'" >&2; return 1; }
    case "$name" in "" | [!A-Z]* | *[!A-Z0-9_]*) echo "measure: not a name of a setting in MEASURE_SHOP_ENV: '$setting'" >&2; return 1 ;; esac
    case "$name" in
      STORE_URL | CHECKOUT_URL | API_URL | KEYCLOAK_URL | STORE_ORIGIN | PANEL_TOKEN | STAFF_PASSWORD | SHOP_PROFILE | SHOP_RESULT | HOME | LOAD_SEED | POOL_FILE | K6_*)
        echo "measure: $name is set by the stage shop itself (MEASURE_SHOP_PROFILE for the profile, LOAD_SEED from the environment, the panel session by its own login): '$setting'" >&2
        return 1
        ;;
    esac
    case " $SHOP_SETTINGS " in
      *" $name "*) ;;
      *) echo "measure: $name is not a setting of load/shop.js (MEASURE_SHOP_ENV takes: $SHOP_SETTINGS)" >&2; return 1 ;;
    esac
    case "$value" in "" | *[!A-Za-z0-9.,:_-]*) echo "measure: the value of $name in MEASURE_SHOP_ENV is empty or has a character other than A-Z a-z 0-9 . , : _ -" >&2; return 1 ;; esac
    case "$name" in
      SHOP_LEVEL) case "$value" in ambitious | basic) ;; *) echo "measure: SHOP_LEVEL is ambitious or basic, got '$value'" >&2; return 1 ;; esac ;;
      RUN_SEED) case "$value" in *[!0-9]*) echo "measure: RUN_SEED is a whole number, got '$value'" >&2; return 1 ;; esac ;;
      SHOP_SECONDS | CAPACITY_STEP_SECONDS)
        case "$value" in *[!0-9]* | 0*) echo "measure: $name is whole seconds above 0, got '$value'" >&2; return 1 ;; esac
        if [ "$name" = CAPACITY_STEP_SECONDS ] && [ "$value" -le "$SHOP_RAMP_SECONDS" ]; then
          echo "measure: CAPACITY_STEP_SECONDS is longer than the ramp of $SHOP_RAMP_SECONDS s between two steps, got $value" >&2
          return 1
        fi
        ;;
    esac
  done
}

# shop_seconds <profile> "<settings>": the length of the run of load/shop.js in seconds (its header: the parts of the profile), for
# valid settings (shop_env_valid).
shop_seconds() {
  seconds='' step=180 scales=6 scale=
  for setting in $2; do
    case "$setting" in
      SHOP_SECONDS=*) seconds="${setting#*=}" ;;
      CAPACITY_STEP_SECONDS=*) step="${setting#*=}" ;;
      CAPACITY_SCALE=*) scale="${setting#*=}" ;;
      CAPACITY_SCALES=*) scales="$(printf '%s' "${setting#*=}" | tr ',' '\n' | grep -c .)" ;;
    esac
  done
  case "$1" in
    capacity)
      if [ -n "$scale" ]; then echo "${seconds:-1800}"; else echo $((scales * step)); fi
      ;;
    overload) echo 720 ;;
    soak) echo "${seconds:-7200}" ;;
    *) echo "${seconds:-600}" ;;
  esac
}

# shop_writes_panel "<settings>": returns 0 when the run writes through the panel (the scenario writes or freshness is on: all are by
# default, SHOP_SCENARIOS=<a,b> of the settings picks), so it needs a panel session (the login of the test account test-admin).
shop_writes_panel() {
  scenarios="browse api_listing checkout writes freshness"
  for setting in $1; do
    case "$setting" in SHOP_SCENARIOS=*) scenarios="$(printf '%s' "${setting#SHOP_SCENARIOS=}" | tr ',' ' ')" ;; esac
  done
  case " $scenarios " in *" writes "* | *" freshness "*) return 0 ;; *) return 1 ;; esac
}

# k6_outcome <name> <exit code of k6> <ramp.json>: the line the Job writes after a k6 run. Exit 0 (no threshold crossed) and 99
# (a threshold crossed: the expected end of a ramp at saturation) with a non-empty ramp.json are a measurement; every other
# exit code, or no result file, is a failure of the tool and the measurement is incomplete.
k6_outcome() {
  case "$2" in
    0 | 99)
      if [ -s "$3" ]; then
        echo "##K6 $1 exit=$2"
      else
        echo "##FAILED k6-$1 exit=$2 without $3"
      fi
      ;;
    *) echo "##FAILED k6-$1 exit=$2" ;;
  esac
}

# baseline_outcome <stage> <exit code of baseline.py> <meta file>: baseline.py exits 1 on failed requests or an aborted run and
# writes its meta file first (a result); without the file, or with any other code, it is a crash of the tool.
baseline_outcome() {
  if [ -s "$3" ] && { [ "$2" = 0 ] || [ "$2" = 1 ]; }; then
    echo "##RC $1 exit=$2"
  else
    echo "##FAILED $1 exit=$2 without $3"
  fi
}

# need_file <stage> <file>: the stage cannot go on without the file (the list of addresses).
need_file() {
  [ -s "$2" ] || echo "##FAILED $1 no $2"
}

# log_problem <log of the Job>: prints why the log is not a complete measurement and returns 1; returns 0 when it is complete.
# Complete = the closing marker ##DONE, written after all the stages, and no ##FAILED line (a single ##END of one stage is not enough).
log_problem() {
  [ -s "$1" ] || { echo "no log"; return 1; }
  failed="$(grep '^##FAILED ' "$1" || true)"
  if [ -n "$failed" ]; then
    printf '%s\n' "$failed"
    return 1
  fi
  grep -q '^##DONE$' "$1" || { echo "no ##DONE: the Job stopped before the last stage"; return 1; }
  return 0
}

# stages_problem <log> <directory> "<stages>": prints the ordered stages without a whole result and returns 1; returns 0 when every
# one has it. A whole result = the lines ##BEGIN <stage> and ##END <stage> in the log and a non-empty <directory>/<stage>.jsonl. A log
# cut to its end (the rotation of the kubelet keeps only the end of a long log in kubectl logs) loses the first stages.
stages_problem() {
  sp_missing=""
  for sp_stage in $3; do
    if ! grep -qx "##BEGIN $sp_stage" "$1" 2> /dev/null || ! grep -qx "##END $sp_stage" "$1" 2> /dev/null || [ ! -s "$2/$sp_stage.jsonl" ]; then
      sp_missing="$sp_missing $sp_stage"
    fi
  done
  [ -z "$sp_missing" ] || { echo "no whole result of the stage(s):$sp_missing"; return 1; }
}

# hold_results <directory> <seconds>: the end of a Job. Marks <directory>/ready and keeps the pod running until wait_job has
# copied the whole log (<directory>/measure.log, by kubectl exec) and made <directory>/fetched, at most <seconds>.
hold_results() {
  : > "$1/ready"
  hr_waited=0
  while [ ! -e "$1/fetched" ] && [ "$hr_waited" -lt "$2" ]; do
    sleep 1
    hr_waited=$((hr_waited + 1))
  done
}
