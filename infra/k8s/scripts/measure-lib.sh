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

# The kinds of listing of load/baseline.py (build_urls, the list kinds; tests/test_measure.py keeps the two lists equal).
LISTING_KINDS="home home_deep department department_deep leaf leaf_filter phrase phrase_deep phrase_filter"

# listing_kinds_valid "<k1,k2,...>" listing|any: every kind is a kind of listing (listing) or a kind of listing or product (any), at
# least one, no repeat. Prints the reason to stderr and returns 1 on the first problem.
listing_kinds_valid() {
  [ -n "$1" ] || { echo "measure: an empty list of kinds" >&2; return 1; }
  case "$1" in *[!a-z_,]* | ,* | *, | *,,*) echo "measure: kinds are names of a-z and _ separated by commas, got '$1'" >&2; return 1 ;; esac
  lk_seen=" "
  old_ifs="$IFS"
  IFS=,
  for lk_kind in $1; do
    case " $LISTING_KINDS " in
      *" $lk_kind "*) ;;
      *) if [ "$2" != any ] || [ "$lk_kind" != product ]; then IFS="$old_ifs"; echo "measure: '$lk_kind' is not a kind of $2 of load/baseline.py: '$1'" >&2; return 1; fi ;;
    esac
    case "$lk_seen" in *" $lk_kind "*) IFS="$old_ifs"; echo "measure: the kind '$lk_kind' is given twice: '$1'" >&2; return 1 ;; esac
    lk_seen="$lk_seen$lk_kind "
  done
  IFS="$old_ifs"
}

# listing_weights_kinds "<k1:w1,k2:w2,...>": every kind a kind of listing, once, with a positive decimal weight (digits, an optional
# fraction: 34.4, 0.4); prints the kinds comma separated, or the reason to stderr and returns 1.
listing_weights_kinds() {
  [ -n "$1" ] || { echo "measure: an empty list of weights" >&2; return 1; }
  case "$1" in *[!a-z_,:.0-9]* | ,* | *, | *,,*) echo "measure: weights are kind:weight separated by commas, got '$1'" >&2; return 1 ;; esac
  lw_kinds=
  old_ifs="$IFS"
  IFS=,
  for lw_part in $1; do
    lw_kind="${lw_part%%:*}"
    lw_weight="${lw_part#*:}"
    case "$lw_part" in *:*) ;; *) IFS="$old_ifs"; echo "measure: '$lw_part' has no weight (kind:weight): '$1'" >&2; return 1 ;; esac
    case "$lw_weight" in
      "" | *[!0-9.]* | .* | *. | *.*.* | *:*) IFS="$old_ifs"; echo "measure: the weight of '$lw_kind' is not a decimal number: '$1'" >&2; return 1 ;;
    esac
    case "$lw_weight" in *[1-9]*) ;; *) IFS="$old_ifs"; echo "measure: the weight of '$lw_kind' is not positive: '$1'" >&2; return 1 ;; esac
    lw_kinds="$lw_kinds${lw_kinds:+,}$lw_kind"
  done
  IFS="$old_ifs"
  listing_kinds_valid "$lw_kinds" listing || return 1
  printf %s "$lw_kinds"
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
