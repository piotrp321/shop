#!/bin/sh
# Tests of ci-budget.py on small job files (the JSON lines of `gh api .../jobs --jq '.jobs[]'`) written here.
set -u

script="$(cd "$(dirname "$0")" && pwd)/ci-budget.py"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
failures=0

check() {
    if [ "$4" -eq "$2" ] && { [ -z "$3" ] || printf '%s' "$5" | grep -qF -- "$3"; }; then
        echo "ok   $1"
    else
        echo "FAIL $1: expected status $2 and output matching '$3', got status $4 and output:"
        printf '%s\n' "$5" | sed 's/^/     /'
        failures=$((failures + 1))
    fi
}

check_absent() {
    if printf '%s' "$3" | grep -qF -- "$2"; then
        echo "FAIL $1: the output matches '$2':"
        printf '%s\n' "$3" | sed 's/^/     /'
        failures=$((failures + 1))
    else
        echo "ok   $1"
    fi
}

budget() {
    out="$(python3 "$script" "$@" 2>&1)"
    status=$?
}

# job <name> <created> <started> <completed> <conclusion> <step name> <step start> <step end>: one job with one step.
job() {
    printf '{"name":"%s","created_at":"%s","started_at":"%s","completed_at":"%s","conclusion":"%s","steps":[{"name":"%s","started_at":"%s","completed_at":"%s","conclusion":"success"}]}\n' "$@"
}

# A run: scope 10 s; api 60 s (waited 5 s for a runner); e2e 120 s, the last to end. Wall 140 s, runner time 190 s.
{
    job scope 2026-01-01T10:00:00Z 2026-01-01T10:00:00Z 2026-01-01T10:00:10Z success checkout 2026-01-01T10:00:00Z 2026-01-01T10:00:05Z
    job "checks part api" 2026-01-01T10:00:10Z 2026-01-01T10:00:15Z 2026-01-01T10:01:15Z success "api tests" 2026-01-01T10:00:20Z 2026-01-01T10:01:15Z
    job "e2e shard 1" 2026-01-01T10:00:10Z 2026-01-01T10:00:10Z 2026-01-01T10:02:10Z success "make e2e" 2026-01-01T10:00:50Z 2026-01-01T10:02:10Z
    job "ci-report" 2026-01-01T10:02:10Z 2026-01-01T10:02:11Z "" "" x 2026-01-01T10:02:11Z ""
} > "$tmp/run.jsonl"
# A history run, 3 min wall.
{
    job scope 2026-01-01T09:00:00Z 2026-01-01T09:00:00Z 2026-01-01T09:00:10Z success checkout 2026-01-01T09:00:00Z 2026-01-01T09:00:05Z
    job "e2e shard 1" 2026-01-01T09:00:10Z 2026-01-01T09:00:10Z 2026-01-01T09:03:10Z success "make e2e" 2026-01-01T09:00:50Z 2026-01-01T09:03:10Z
} > "$tmp/h1.jsonl"
# A finished ci-report job (the report of a past run) must not count: it would stretch the wall time by its own run.
{
    cat "$tmp/h1.jsonl"
    job "ci-report" 2026-01-01T09:03:10Z 2026-01-01T09:03:11Z 2026-01-01T09:13:11Z success x 2026-01-01T09:03:11Z 2026-01-01T09:13:11Z
} > "$tmp/h2.jsonl"
echo '{"mode":"report","wall_minutes":2,"runner_minutes":2,"history_runs":10}' > "$tmp/config.json"
echo '{"mode":"enforce","wall_minutes":2,"runner_minutes":2,"history_runs":10}' > "$tmp/enforce.json"
echo '{"mode":"enforce","wall_minutes":9,"runner_minutes":9,"history_runs":10}' > "$tmp/roomy.json"

budget --config "$tmp/config.json" "$tmp/run.jsonl"
check "wall time of the run" 0 "2m 10s" "$status" "$out"
check "runner time is the sum of the jobs (the unfinished one counts nothing)" 0 "3m 10s" "$status" "$out"
check "critical job is the last to end" 0 "e2e shard 1" "$status" "$out"
check "critical job lists its longest step" 0 "make e2e" "$status" "$out"
check "capacity model for 1, 2 and 3 runs" 0 "| 3 |" "$status" "$out"
check "unfinished jobs are left out" 0 "" "$status" "$out"
check_absent "unfinished job is not a row" "ci-report" "$out"

budget --config "$tmp/config.json" "$tmp/run.jsonl"
check "report mode over budget warns" 0 "::warning::" "$status" "$out"

budget --config "$tmp/enforce.json" "$tmp/run.jsonl"
check "enforce mode over budget fails" 1 "::error::" "$status" "$out"

budget --config "$tmp/roomy.json" "$tmp/run.jsonl"
check "enforce mode within budget passes" 0 "" "$status" "$out"
check_absent "within budget no warning" "::" "$out"

budget --config "$tmp/config.json" --history "$tmp/h1.jsonl" "$tmp/run.jsonl"
check "history median is shown" 0 "median of 1" "$status" "$out"

budget --config "$tmp/config.json" --history "$tmp/h2.jsonl" "$tmp/run.jsonl"
check "ci-report of a past run is not counted in the median (3m 10s, not 13m 11s)" 0 "| wall time | 2m 10s | 2m 00s | 3m 10s |" "$status" "$out"
{
    cat "$tmp/run.jsonl"
    job "ci-report" 2026-01-01T10:02:10Z 2026-01-01T10:02:11Z 2026-01-01T10:12:11Z success x 2026-01-01T10:02:11Z 2026-01-01T10:12:11Z
} > "$tmp/run2.jsonl"
budget --config "$tmp/config.json" "$tmp/run2.jsonl"
check "ci-report of the current run is not counted" 0 "| wall time | 2m 10s |" "$status" "$out"

# Error paths: a missing file, an empty file, a broken config, a broken line. In report mode none of them fails the job.
budget --config "$tmp/config.json" "$tmp/missing.jsonl"
check "missing jobs file" 0 "no job data" "$status" "$out"
: > "$tmp/empty.jsonl"
budget --config "$tmp/config.json" "$tmp/empty.jsonl"
check "empty jobs file" 0 "no job data" "$status" "$out"
echo '{' > "$tmp/broken.json"
budget --config "$tmp/broken.json" "$tmp/run.jsonl"
check "broken config" 2 "config" "$status" "$out"
echo 'not json' > "$tmp/bad.jsonl"
budget --config "$tmp/config.json" "$tmp/bad.jsonl"
check "broken jobs line" 0 "no job data" "$status" "$out"
budget --config "$tmp/config.json" --history "$tmp/missing.jsonl" "$tmp/run.jsonl"
check "missing history file is only a note" 0 "median of 0" "$status" "$out"
budget
check "usage" 2 "usage" "$status" "$out"

# Enforce mode without data does not block: GitHub API trouble must not stop the work.
budget --config "$tmp/enforce.json" "$tmp/missing.jsonl"
check "enforce mode without data passes" 0 "no job data" "$status" "$out"

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed" >&2; exit 1; }
echo "all checks passed"
