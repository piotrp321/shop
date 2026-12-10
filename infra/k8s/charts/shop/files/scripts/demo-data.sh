#!/bin/sh
# The Job of the CronJob demo-data (docs/features/demo-scale/spec.md, "Job generatora na serwerze (chart)"): replaces the data of the
# shop with the demo data of a profile (bin/generate-demo) or with the seed (bin/seed-demo), and stops that run when it gets TERM (the
# time limit of the Job, a deleted pod). It runs in the image of the api (working directory /app; Debian: dash, util-linux setsid) as PID 1
# of its container, so the processes it leaves end with it.
#
# Usage: demo-data.sh [--anchor=<date or UTC moment>]   (the CronJob passes demoData.anchor when it is set)
#
# Environment (the profile comes from the one who creates the Job, never from the chart):
#   DEMO_DATA_CONFIRM          the action: `generate` (bin/generate-demo --profile=$DEMO_DATA_PROFILE [--anchor=<anchor>] --force-reset),
#                              `seed` (bin/seed-demo) or `accounts` (bin/console demo-data:accounts --demo-profile=$DEMO_DATA_PROFILE, the
#                              accounts in Keycloak only, no data of the shop). Only make -C infra/k8s generate, accounts and load and the
#                              smoke test set it when they create the Job (scripts/kube-jobs.sh, cronjob_job), so a Job created from the CronJob by
#                              hand or by Argo CD refuses and deletes nothing.
#   DEMO_DATA_PROFILE          the name of a profile of apps/api/fixtures/demo-data/profiles.yaml (generate and accounts)
#   DEMO_DATA_STOP_GRACE=30    seconds between TERM and KILL to the process group of the generator
#   DEMO_DATA_TERMINATION_LOG  the file of the line of the reason (/dev/termination-log; the tests point it elsewhere)
#
# Exit codes: 0 done; 64 refused before anything ran (DEMO_DATA_CONFIRM, DEMO_DATA_PROFILE or the arguments); 75 stopped by TERM, the
# whole process group of the generator stopped (the data is incomplete); any other: the exit code of the generator. Every path writes one
# line "exit <code>: <reason>" to the termination log. The room on the disk is checked by make generate before anything is deleted; the
# Job does not watch it. The run: docs/features/demo-scale/spec.md, "Job generatora na serwerze (chart)".
set -u

grace="${DEMO_DATA_STOP_GRACE:-30}"
termination_log="${DEMO_DATA_TERMINATION_LOG:-/dev/termination-log}"

work="" command_line="none" generator_status="not started" gen_pid=""
generator_done="" term_seen="" trapped="" self_pgid=""

say() { printf 'demo-data: %s\n' "$*"; }

# A pause that a trapped signal interrupts at once (the trap runs, the caller goes on).
nap() {
  sleep "$1" &
  nap_pid=$!
  wait "$nap_pid" 2> /dev/null || :
}

# report <code> <reason>: the line of the reason in the termination log and at the end of the log; returns <code>, which the last
# command of the script passes on as its exit code. finish: report, then exit with <code> (the paths that end early).
report() {
  finish_reason="$(printf '%s' "$2" | tr '\n\r' '  ')"
  printf 'exit %s: %s\n' "$1" "$finish_reason" > "$termination_log" 2> /dev/null \
    || say "the reason could not be written to $termination_log"
  say "exit $1: $finish_reason"
  [ -z "$work" ] || rm -rf "$work"
  return "$1"
}
finish() {
  report "$@"
  exit "$1"
}

# The first cause of a stop wins.
stop_reason() {
  [ -s "$work/reason" ] || printf '%s\n' "$1" > "$work/reason"
}

# A process of the group of the generator still runs (a zombie runs nothing). /proc/<pid>/stat: "<pid> (<name>) <state> <ppid> <pgrp>".
group_alive() {
  for group_stat in /proc/[0-9]*/stat; do
    group_line=""
    read -r group_line 2> /dev/null < "$group_stat" || continue
    # shellcheck disable=SC2086 # the fields after the name, split on purpose
    set -- ${group_line##*) }
    [ "${3:-}" = "$gen_pid" ] && [ "${1:-}" != Z ] && return 0
  done
  return 1
}

# The state (R, S, Z, ...) and the process group of <pid> into proc_state and proc_group (both empty when it is gone).
read_proc() {
  proc_state="" proc_group="" proc_line=""
  read -r proc_line 2> /dev/null < "/proc/$1/stat" || return 0
  # shellcheck disable=SC2086 # the fields after the name, split on purpose
  set -- ${proc_line##*) }
  proc_state="${1:-}" proc_group="${3:-}"
}

# Stops the process group of the generator, and only it: TERM, then KILL to what is left after DEMO_DATA_STOP_GRACE seconds. The group
# is the one setsid made (its number is the pid of the generator); it is never the group of this script.
stop_group() {
  case "$gen_pid" in "" | 0 | 1 | *[!0-9]*) return 0 ;; esac
  if [ "$gen_pid" = "$self_pgid" ]; then
    say "the generator is in the process group of this script; only it is stopped" >&2
    kill -TERM "$gen_pid" 2> /dev/null || :
    return 0
  fi
  group_alive || return 0
  say "stopping the process group $gen_pid of the generator (TERM, KILL after $grace s)"
  kill -TERM "-$gen_pid" 2> /dev/null || :
  stop_deadline=$(($(date +%s) + grace))
  while group_alive && [ "$(date +%s)" -lt "$stop_deadline" ]; do nap 1; done
  group_alive || return 0
  say "the process group $gen_pid of the generator still runs after TERM: KILL"
  kill -KILL "-$gen_pid" 2> /dev/null || :
  stop_deadline=$(($(date +%s) + 10))
  while group_alive && [ "$(date +%s)" -lt "$stop_deadline" ]; do nap 1; done
  group_alive || return 0
  say "processes of the group $gen_pid still run after KILL; they end with the container" >&2
}

on_term() {
  trapped=1
  [ -z "$term_seen" ] || return 0
  term_seen=1
  if [ -z "$gen_pid" ]; then
    finish 75 "the container got TERM before the generator started; nothing was started"
  fi
  [ -z "$generator_done" ] || return 0
  say "TERM: stopping the generator"
  stop_reason "the container got TERM (the time limit of the Job, or the pod was deleted); the generator was stopped"
  stop_group
}
trap 'on_term' TERM INT

# 1. The arguments and the confirmation.
anchor="" bad_argument=""
for argument in "$@"; do
  case "$argument" in
    --anchor=*) anchor="${argument#--anchor=}" ;;
    *) bad_argument="$argument" ;;
  esac
done
[ -z "$bad_argument" ] || finish 64 "unknown argument '$bad_argument'; nothing was started"
profile="${DEMO_DATA_PROFILE:-}"
case "$grace" in
  "" | *[!0-9]*) finish 64 "DEMO_DATA_STOP_GRACE must be a whole number of seconds, got '$grace'; nothing was started" ;;
esac
confirm="${DEMO_DATA_CONFIRM:-}"
if [ -z "$confirm" ]; then
  finish 64 "DEMO_DATA_CONFIRM is empty: a Job of the CronJob demo-data runs only when make -C infra/k8s generate creates it; nothing was started"
fi
case "$confirm" in
  seed) set -- bin/seed-demo --force-reset ;;
  accounts | generate)
    case "$profile" in
      "" | *[!a-z0-9_-]*) finish 64 "DEMO_DATA_PROFILE must be the name of a profile, got '$profile'; nothing was started" ;;
    esac
    if [ "$confirm" = accounts ]; then
      set -- bin/console demo-data:accounts "--demo-profile=$profile"
    else
      set -- bin/generate-demo "--profile=$profile"
      [ -z "$anchor" ] || set -- "$@" "--anchor=$anchor"
      set -- "$@" --force-reset
    fi ;;
  *) finish 64 "DEMO_DATA_CONFIRM '$confirm' is not generate, seed or accounts; nothing was started" ;;
esac
command_line="$*"

# 2. The work directory (the reason of a stop is written there).
work="$(mktemp -d "${TMPDIR:-/tmp}/demo-data.XXXXXX")" || { work=""; finish 74 "no work directory (mktemp -d failed); nothing was started"; }

# 3. The run, in a process group of its own; its output goes to the log of the container.
read_proc $$
self_pgid="$proc_group"
say "running $command_line (a process group of its own)"
setsid "$@" < /dev/null &
gen_pid=$!
# setsid makes the group a moment after the start: until then a stop would find no group.
# A generator that is already gone (a zombie keeps its group) or never made its group (setsid failed) is waited for below.
setsid_deadline=$(($(date +%s) + 10))
while :; do
  read_proc "$gen_pid"
  [ "$proc_group" != "$gen_pid" ] || break
  case "$proc_state" in "" | Z) break ;; esac
  [ "$(date +%s)" -lt "$setsid_deadline" ] || break
  nap 1
done
if [ -n "$term_seen" ]; then
  # TERM came between the start and the group: stop it now that it is there.
  stop_reason "the container got TERM (the time limit of the Job, or the pod was deleted); the generator was stopped"
  stop_group
fi

# 4. and 5. Waiting for the generator: a TERM interrupts the wait, its trap stops the group, and the wait goes on.
while :; do
  trapped=""
  wait_status=0
  wait "$gen_pid" || wait_status=$?
  [ -n "$trapped" ] && continue
  generator_status="$wait_status"
  break
done
generator_done=1
# The rest of the group (a process the generator left) is stopped as well.
stop_group

# 6. The exit code.
if [ -s "$work/reason" ]; then
  final_code=75 final_reason="$(cat "$work/reason")"
elif [ "$generator_status" = 0 ]; then
  final_code=0 final_reason="$command_line ended with 0"
else
  final_code="$generator_status" final_reason="$command_line ended with $generator_status (the last finished step is in the log)"
fi
report "$final_code" "$final_reason"
