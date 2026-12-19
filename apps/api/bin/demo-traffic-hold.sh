# The lock of the demo traffic runs while a script changes the demo data (docs/features/demo-traffic/spec.md, W10),
# sourced by bin/generate-demo and bin/seed-demo, which set $console. demo-traffic:hold waits for a running run to end,
# takes its advisory lock and keeps it while its connection answers; every run meanwhile does nothing. The script takes
# the lock before its first change, checks between its steps that the holder still runs (a holder that ended means the
# lock is gone, so the script stops), and releases it last, after its own processes have ended.

# bin/seed-demo --generator checks the holder of bin/generate-demo, which passes its pid in DEMO_TRAFFIC_HOLD_PID.
hold_pid="${DEMO_TRAFFIC_HOLD_PID:-}"

# Whether the holder runs: a holder that ended but is not yet reaped (a zombie, state Z in /proc; the builtin kill of
# the shell reaps nothing) counts as ended.
demo_traffic_holder_runs() {
  kill -0 "$hold_pid" 2>/dev/null || return 1
  holder_line=""
  read -r holder_line 2>/dev/null <"/proc/$hold_pid/stat" || return 0
  case "${holder_line##*) }" in Z*) return 1 ;; esac
}

# Takes the lock; the holder writes `held` to the file once it has it. Fails when the holder ends before that.
hold_demo_traffic() {
  # shellcheck disable=SC2154 # $console is set by the sourcing script
  "$console" demo-traffic:hold >"$1" &
  hold_pid=$!
  until grep -qx held "$1"; do
    if ! demo_traffic_holder_runs; then
      hold_pid=""
      echo "The lock of the demo traffic runs could not be taken." >&2
      return 1
    fi
    sleep 1
  done
  export DEMO_TRAFFIC_HOLD_PID="$hold_pid"
}

# Fails when the lock was taken and its holder has ended.
check_demo_traffic_hold() {
  if [ -n "$hold_pid" ] && ! demo_traffic_holder_runs; then
    echo "The lock of the demo traffic runs is lost (demo-traffic:hold ended); stopping." >&2
    return 1
  fi
}

release_demo_traffic() {
  if [ -n "$hold_pid" ]; then
    kill "$hold_pid" 2>/dev/null || true
    wait "$hold_pid" 2>/dev/null || true
    hold_pid=""
  fi
}
