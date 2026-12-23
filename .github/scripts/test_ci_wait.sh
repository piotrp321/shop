#!/bin/sh
# Tests of ci-wait.sh with a fake `gh` and a fake `sleep` on PATH: the answers of `gh run list` and `gh run view` come
# from numbered files (the last one repeats), so a run can show up late, never, stay in progress for some looks, or end
# red. Those files hold the text
# the query of the script would print, so the cases at the end give the fake the JSON of GitHub instead and run the
# query of the script on it with jq (`gh -q` is jq): they test the queries themselves.
set -u

script="$(cd "$(dirname "$0")" && pwd)/ci-wait.sh"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
failures=0
sha=0123456789abcdef0123456789abcdef01234567
sha_old=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
sha_fork=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb

mkdir -p "$tmp/bin"
cat > "$tmp/bin/gh" <<'GH'
#!/bin/sh
# Fake gh: logs the call; `run list`, `run view`, `pr list` and `pr view` print the next file of their sequence; the
# REST call for the runs of the commit (`gh api .../actions/.../runs?...`) is the kind run-list. A
# `run list --branch` (the runs to cancel) is its own kind, run-list-branch. A file `<kind>.fail` makes every call of
# that kind fail (`run cancel` too); a file `<kind>.failfirst` holding N makes only the first N calls of the kind fail
# (a failed call does not advance the sequence of answers).
echo "$*" >> "$CASE/calls"
kind="$1-$2"
case "$1 $2" in "api repos/{owner}/{repo}/actions/"*"runs?"*) kind=run-list ;; esac    # the runs of the commit (REST)
case " $* " in *" --branch "*) [ "$kind" = run-list ] && kind=run-list-branch ;; esac
if [ -f "$CASE/$kind.fail" ]; then echo "HTTP 500: fake failure" >&2; exit 1; fi
if [ -f "$CASE/$kind.failfirst" ]; then
    failed=$(cat "$CASE/$kind.failed" 2>/dev/null || echo 0)
    if [ "$failed" -lt "$(cat "$CASE/$kind.failfirst")" ]; then
        echo $((failed + 1)) > "$CASE/$kind.failed"
        echo "HTTP 500: fake failure" >&2
        exit 1
    fi
fi
if [ -f "$CASE/$kind.json" ]; then
    # the JSON as GitHub answers it: apply the query the script passed with -q
    filter=""
    prev=""
    for arg in "$@"; do
        [ "$prev" = "-q" ] && filter="$arg"
        prev="$arg"
    done
    exec jq -r "$filter" "$CASE/$kind.json"
fi
case "$kind" in
    run-list|run-list-branch|run-view|pr-list|pr-view)
        n=$(cat "$CASE/$kind.n" 2>/dev/null || echo 1)
        file="$CASE/$kind.$n"
        [ -f "$file" ] || file="$CASE/$kind.last"
        echo $((n + 1)) > "$CASE/$kind.n"
        [ -f "$file" ] && cat "$file"
        exit 0 ;;
esac
exit 0
GH
printf '#!/bin/sh\necho "$1" >> "$CASE/sleeps"\n' > "$tmp/bin/sleep"
chmod +x "$tmp/bin/gh" "$tmp/bin/sleep"

# new_case <name>: an empty case directory; the fake gh reads its answers from there.
new_case() {
    CASE="$tmp/$1"
    mkdir -p "$CASE"
    export CASE
}

# run_script <args...>: runs ci-wait.sh with the fakes first on PATH; sets $code, stdout in out, stderr in err.
run_script() {
    PATH="$tmp/bin:$PATH" sh "$script" "$@" > "$CASE/out" 2> "$CASE/err"
    code=$?
}

# expect <name> <expected code> <text expected in stdout+stderr>
expect() {
    if [ "$code" = "$2" ] && cat "$CASE/out" "$CASE/err" | grep -q -- "$3"; then
        echo "ok   $1"
    else
        echo "FAIL $1: code $code (expected $2), expected text '$3'; output: $(cat "$CASE/out" "$CASE/err" | tr '\n' ' ')"
        failures=$((failures + 1))
    fi
}

# expect_calls <name> <pattern>: a call of the fake gh matches.
expect_calls() {
    if grep -q -- "$2" "$CASE/calls" 2>/dev/null; then
        echo "ok   $1"
    else
        echo "FAIL $1: no gh call matching '$2': $(cat "$CASE/calls" 2>/dev/null | tr '\n' '|')"
        failures=$((failures + 1))
    fi
}

new_case green
echo 111 > "$CASE/run-list.last"
echo "completed success $sha https://example.test/runs/111" > "$CASE/run-view.last"
run_script "$sha"
expect "a green run of the commit" 0 "success sha=$sha run=111 https://example.test/runs/111"
expect_calls "the run is looked up by the commit and the event" "api repos/{owner}/{repo}/actions/runs?head_sha=$sha&event=pull_request&"
expect_calls "the run that was found is the one looked at" "run view 111 "
if grep -q -- "actions/workflows/" "$CASE/calls"; then
    echo "FAIL a pull request is looked up in any workflow (quick.yml or ci.yml)"; failures=$((failures + 1)); else
    echo "ok   a pull request is looked up in any workflow (quick.yml or ci.yml)"; fi

new_case late
: > "$CASE/run-list.1"
: > "$CASE/run-list.2"
echo 222 > "$CASE/run-list.last"
echo "completed success $sha https://example.test/runs/222" > "$CASE/run-view.last"
run_script --interval 10 "$sha"
expect "a run registered after two empty answers" 0 "success sha=$sha run=222"
if [ "$(wc -l < "$CASE/sleeps" | tr -d ' ')" = 2 ]; then echo "ok   it waited twice before the run showed up"; else
    echo "FAIL it waited twice before the run showed up: $(cat "$CASE/sleeps" | tr '\n' ' ')"; failures=$((failures + 1)); fi

new_case never
: > "$CASE/run-list.last"
run_script --register-timeout 30 --interval 10 "$sha"
expect "no run within the time limit" 3 "no CI run .* for $sha within 30 s"
if grep -q "run view" "$CASE/calls"; then echo "FAIL no run is looked at without a run"; failures=$((failures + 1)); else
    echo "ok   no run is looked at without a run"; fi

new_case draft
echo 555 > "$CASE/run-list.last"
printf 'completed success %s https://example.test/runs/555\ndraft (no CI)\n' "$sha" > "$CASE/run-view.last"
run_script "$sha"
expect "a green run of a draft pull request is not a result" 1 "no CI ran"

new_case manual
echo 556 > "$CASE/run-list.last"
echo "completed success $sha https://example.test/runs/556" > "$CASE/run-view.last"
run_script --event workflow_dispatch "$sha"
expect "a manual run is waited for" 0 "success sha=$sha run=556"
expect_calls "the manual run is looked up by its event" "api .*runs?head_sha=$sha&event=workflow_dispatch&"
expect_calls "a run that is not of a pull request is looked up in ci.yml" "api repos/{owner}/{repo}/actions/workflows/ci.yml/runs?"

new_case red
echo 333 > "$CASE/run-list.last"
printf 'completed failure %s https://example.test/runs/333\ne2e shard 2 (failure)\nchecks part apps (failure)\n' "$sha" > "$CASE/run-view.last"
run_script "$sha"
expect "a red run" 1 "failure sha=$sha run=333"
expect "a red run names its failed jobs" 1 "failed job: e2e shard 2 (failure)"

new_case timed-out
echo 334 > "$CASE/run-list.last"
printf 'completed failure %s https://example.test/runs/334\ne2e shard 2 (timed_out)\nchecks part apps (failure)\nchecks (failure)\n' "$sha" > "$CASE/run-view.last"
run_script "$sha"
expect "a job that timed out is listed with its conclusion" 1 "failed job: e2e shard 2 (timed_out)"
expect "a failed job is listed with its conclusion" 1 "failed job: checks part apps (failure)"
if grep -q 'run view 334 .*timed_out' "$CASE/calls" && grep -q 'run view 334 .*startup_failure' "$CASE/calls" \
        && grep -q 'run view 334 .*cancelled' "$CASE/calls"; then
    echo "ok   the query asks for every conclusion that is not a success"; else
    echo "FAIL the query asks for every conclusion that is not a success: $(grep 'run view' "$CASE/calls" | head -1)"
    failures=$((failures + 1)); fi

new_case cancelled
echo 444 > "$CASE/run-list.last"
echo "completed cancelled $sha https://example.test/runs/444" > "$CASE/run-view.last"
run_script "$sha"
expect "a cancelled run is no success" 1 "cancelled sha=$sha run=444"

new_case other-commit
echo 555 > "$CASE/run-list.last"
echo "completed success ffffffffffffffffffffffffffffffffffffffff https://example.test/runs/555" > "$CASE/run-view.last"
run_script "$sha"
expect "a run of another commit never confirms this one" 4 "run 555 is of commit ffffffffffffffffffffffffffffffffffffffff"

new_case push
echo 666 > "$CASE/run-list.last"
echo "completed success $sha https://example.test/runs/666" > "$CASE/run-view.last"
run_script --event push "$sha"
expect "a push run (the merge commit on main)" 0 "success sha=$sha run=666"
expect_calls "the push run is looked up by its event" "api .*runs?head_sha=$sha&event=push&"

new_case list-error
: > "$CASE/run-list.fail"
run_script --register-timeout 20 --interval 10 "$sha"
expect "gh failing while the run is looked up" 4 "gh api for the runs of the commit failed"

new_case view-error
echo 777 > "$CASE/run-list.last"
: > "$CASE/run-view.fail"
run_script "$sha"
expect "gh failing when the result is read" 4 "gh run view failed"
if [ "$(grep -c '^run view 777 ' "$CASE/calls")" = 3 ]; then echo "ok   gh failing always is given up after three looks"; else
    echo "FAIL gh failing always is given up after three looks: $(cat "$CASE/calls" | tr '\n' '|')"; failures=$((failures + 1)); fi

new_case view-error-twice
echo 778 > "$CASE/run-list.last"
echo 2 > "$CASE/run-view.failfirst"
echo "completed success $sha https://example.test/runs/778" > "$CASE/run-view.last"
run_script --interval 10 "$sha"
expect "gh failing twice and then answering is tolerated" 0 "success sha=$sha run=778"
if [ "$(wc -l < "$CASE/sleeps" | tr -d ' ')" = 2 ]; then echo "ok   it waited after each failed look"; else
    echo "FAIL it waited after each failed look: $(cat "$CASE/sleeps" 2>/dev/null | tr '\n' ' ')"; failures=$((failures + 1)); fi

new_case in-progress-then-done
echo 999 > "$CASE/run-list.last"
echo "in_progress - $sha https://example.test/runs/999" > "$CASE/run-view.1"
echo "in_progress - $sha https://example.test/runs/999" > "$CASE/run-view.2"
echo "completed success $sha https://example.test/runs/999" > "$CASE/run-view.last"
run_script --interval 10 "$sha"
expect "a run in progress is looked at until it is over" 0 "success sha=$sha run=999"
if [ "$(wc -l < "$CASE/sleeps" | tr -d ' ')" = 2 ]; then echo "ok   it slept between the looks"; else
    echo "FAIL it slept between the looks: $(cat "$CASE/sleeps" 2>/dev/null | tr '\n' ' ')"; failures=$((failures + 1)); fi
if [ "$(grep -c '^run view 999 ' "$CASE/calls")" -ge 3 ]; then echo "ok   the run was looked at again and again"; else
    echo "FAIL the run was looked at again and again: $(cat "$CASE/calls" | tr '\n' '|')"; failures=$((failures + 1)); fi

new_case never-push
: > "$CASE/run-list.last"
run_script --event push --register-timeout 10 --interval 10 "$sha"
expect "no push run: the commit cannot be pushed again" 3 "report it"

new_case never-pr
: > "$CASE/run-list.last"
run_script --register-timeout 10 --interval 10 "$sha"
expect "no pull request run and no pull request found: the event may be lost" 3 "event may be lost"
expect "no pull request found: the hint says a conflicting pull request gets no run" 3 "pull request of this commit was not found.*in conflict with its base gets no run"
expect_calls "a pull request is asked for its mergeability by the commit" "pr list --state open --search $sha "

new_case never-pr-mergeable
: > "$CASE/run-list.last"
echo "1405 MERGEABLE epic/x" > "$CASE/pr-list.last"
run_script --register-timeout 30 --interval 10 "$sha"
expect "a mergeable pull request without a run: the old result after the time limit" 3 "no CI run .* for $sha within 30 s"
if grep -q "was not found" "$CASE/err"; then echo "FAIL a mergeable pull request keeps the old hint"; failures=$((failures + 1)); else
    echo "ok   a mergeable pull request keeps the old hint"; fi

new_case pr-unknown-late
: > "$CASE/run-list.1"
: > "$CASE/run-list.2"
echo 333 > "$CASE/run-list.last"
echo "1405 UNKNOWN epic/x" > "$CASE/pr-list.last"
echo "completed success $sha https://example.test/runs/333" > "$CASE/run-view.last"
run_script --interval 10 "$sha"
expect "unknown mergeability first, then the run appears" 0 "success sha=$sha run=333"
expect_calls "the run is looked at" "run view 333 "

new_case pr-unknown-never
: > "$CASE/run-list.last"
echo "1405 UNKNOWN epic/x" > "$CASE/pr-list.last"
run_script --register-timeout 20 --interval 10 "$sha"
expect "unknown mergeability to the end: exit 3 and the hint says so" 3 "could not tell whether the pull request conflicts"

new_case pr-error
: > "$CASE/run-list.last"
: > "$CASE/pr-list.fail"
run_script --register-timeout 20 --interval 10 "$sha"
expect "a failing mergeability call changes nothing" 3 "no CI run .* for $sha within 20 s"

new_case pr-error-late
: > "$CASE/run-list.1"
echo 334 > "$CASE/run-list.last"
: > "$CASE/pr-list.fail"
echo "completed success $sha https://example.test/runs/334" > "$CASE/run-view.last"
run_script --interval 10 "$sha"
expect "a failing mergeability call does not hide the run" 0 "success sha=$sha run=334"

new_case pr-conflict
: > "$CASE/run-list.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
printf '%s\n%s\n' "$sha_old" "$sha" > "$CASE/pr-view.last"
printf '71:%s\n72:%s\n' "$sha_old" "$sha" > "$CASE/run-list-branch.last"
run_script --register-timeout 300 --interval 10 "$sha"
expect "a conflicting pull request ends at once" 5 "pull request #1405 conflicts with its base, 2 run(s) cancelled"
expect_calls "the runs of the branch are looked up" "run list --branch epic/x .*--event pull_request"
expect_calls "a run that is not over is cancelled" "run cancel 71"
expect_calls "every run that is not over is cancelled" "run cancel 72"
expect_calls "the commits of the pull request are asked for once" "pr view 1405 --json commits"
if [ "$(grep -c '^pr view' "$CASE/calls")" = 1 ]; then echo "ok   the commits of the pull request are fetched once"; else
    echo "FAIL the commits of the pull request are fetched once: $(cat "$CASE/calls" | tr '\n' '|')"; failures=$((failures + 1)); fi
if [ ! -s "$CASE/sleeps" ]; then echo "ok   a conflict is not waited for"; else
    echo "FAIL a conflict is not waited for: $(cat "$CASE/sleeps" | tr '\n' ' ')"; failures=$((failures + 1)); fi

new_case pr-conflict-late
: > "$CASE/run-list.last"
echo "1405 UNKNOWN epic/x" > "$CASE/pr-list.1"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
run_script --register-timeout 300 --interval 10 "$sha"
expect "a conflict found in a later look" 5 "pull request #1405 conflicts with its base, 0 run(s) cancelled"
if [ "$(wc -l < "$CASE/sleeps" | tr -d ' ')" = 1 ]; then echo "ok   it waited once before the conflict showed"; else
    echo "FAIL it waited once before the conflict showed: $(cat "$CASE/sleeps" 2>/dev/null | tr '\n' ' ')"; failures=$((failures + 1)); fi

new_case pr-conflict-cancel-error
: > "$CASE/run-list.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
echo "$sha" > "$CASE/pr-view.last"
echo "71:$sha" > "$CASE/run-list-branch.last"
: > "$CASE/run-cancel.fail"
run_script "$sha"
expect "a failing cancel keeps the exit code" 5 "pull request #1405 conflicts with its base, 0 run(s) cancelled"
expect "a failing cancel is reported" 5 "gh run cancel 71 failed"

new_case pr-conflict-fork
: > "$CASE/run-list.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
printf '%s\n%s\n' "$sha_old" "$sha" > "$CASE/pr-view.last"
printf '71:%s\n73:%s\n72:%s\n' "$sha_old" "$sha_fork" "$sha" > "$CASE/run-list-branch.last"
run_script "$sha"
expect "a run of a same-named branch from a fork is not cancelled, the count is right" 5 "pull request #1405 conflicts with its base, 2 run(s) cancelled"
expect_calls "the run of the pull request is cancelled" "run cancel 71"
if grep -q "run cancel 73" "$CASE/calls"; then echo "FAIL a run whose head is not a commit of the pull request is not cancelled"; failures=$((failures + 1)); else
    echo "ok   a run whose head is not a commit of the pull request is not cancelled"; fi

new_case pr-conflict-view-error
: > "$CASE/run-list.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
echo "71:$sha" > "$CASE/run-list-branch.last"
: > "$CASE/pr-view.fail"
run_script "$sha"
expect "commits of the pull request unknown: still a conflict, nothing cancelled" 5 "pull request #1405 conflicts with its base, 0 run(s) cancelled"
expect "the failed commit lookup is reported" 5 "gh pr view .*no run cancelled"
if grep -q "run cancel" "$CASE/calls"; then echo "FAIL nothing is cancelled when the commits are unknown"; failures=$((failures + 1)); else
    echo "ok   nothing is cancelled when the commits are unknown"; fi

new_case pr-conflict-view-empty
: > "$CASE/run-list.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
echo "71:$sha" > "$CASE/run-list-branch.last"
run_script "$sha"
expect "an empty list of commits cancels nothing" 5 "pull request #1405 conflicts with its base, 0 run(s) cancelled"
if grep -q "run cancel" "$CASE/calls"; then echo "FAIL nothing is cancelled with an empty list of commits"; failures=$((failures + 1)); else
    echo "ok   nothing is cancelled with an empty list of commits"; fi

new_case pr-conflict-list-error
: > "$CASE/run-list.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
echo "$sha" > "$CASE/pr-view.last"
: > "$CASE/run-list-branch.fail"
run_script "$sha"
expect "runs of the branch cannot be listed: still a conflict" 5 "pull request #1405 conflicts with its base, 0 run(s) cancelled"
expect "the failed list is reported" 5 "no run cancelled"

new_case pr-conflict-running
echo 555 > "$CASE/run-list.last"
echo "in_progress - $sha https://example.test/runs/555" > "$CASE/run-view.last"
echo "1405 MERGEABLE epic/x" > "$CASE/pr-list.1"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
printf '%s\n%s\n' "$sha_old" "$sha" > "$CASE/pr-view.last"
printf '54:%s\n55:%s\n' "$sha_old" "$sha" > "$CASE/run-list-branch.last"
run_script --interval 10 "$sha"
expect "a conflict that appears while the run is in progress" 5 "pull request #1405 conflicts with its base, 2 run(s) cancelled"
expect_calls "the unfinished run of this commit is cancelled" "run cancel 55"
expect_calls "an unfinished run of an older commit of the pull request is cancelled" "run cancel 54"
if [ "$(wc -l < "$CASE/sleeps" | tr -d ' ')" = 1 ]; then echo "ok   it waited once before the conflict showed"; else
    echo "FAIL it waited once before the conflict showed: $(cat "$CASE/sleeps" 2>/dev/null | tr '\n' ' ')"; failures=$((failures + 1)); fi
if [ "$(grep -c '^pr list' "$CASE/calls")" = 2 ]; then echo "ok   the pull request is asked for at every look of the running run"; else
    echo "FAIL the pull request is asked for at every look of the running run: $(cat "$CASE/calls" | tr '\n' '|')"; failures=$((failures + 1)); fi

for state in MERGEABLE UNKNOWN; do
    new_case "pr-running-$state"
    echo 556 > "$CASE/run-list.last"
    echo "in_progress - $sha https://example.test/runs/556" > "$CASE/run-view.1"
    echo "in_progress - $sha https://example.test/runs/556" > "$CASE/run-view.2"
    echo "completed success $sha https://example.test/runs/556" > "$CASE/run-view.last"
    echo "1405 $state epic/x" > "$CASE/pr-list.last"
    run_script --interval 10 "$sha"
    expect "a $state pull request while the run is in progress changes nothing" 0 "success sha=$sha run=556"
    expect_calls "a $state pull request is asked for while the run is in progress" "pr list --state open --search $sha "
    if grep -q "run cancel" "$CASE/calls"; then echo "FAIL a $state pull request cancels nothing"; failures=$((failures + 1)); else
        echo "ok   a $state pull request cancels nothing"; fi
done

new_case push-running
echo 666 > "$CASE/run-list.last"
echo "in_progress - $sha https://example.test/runs/666" > "$CASE/run-view.1"
echo "completed failure $sha https://example.test/runs/666" > "$CASE/run-view.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
run_script --event push --interval 10 "$sha"
expect "a push run in progress is waited for, its result is reported" 1 "failure sha=$sha run=666"
if grep -q "^pr " "$CASE/calls"; then echo "FAIL a push event makes no pull request call while the run is in progress"; failures=$((failures + 1)); else
    echo "ok   a push event makes no pull request call while the run is in progress"; fi

new_case completed-at-first-look
echo 557 > "$CASE/run-list.last"
echo "completed success $sha https://example.test/runs/557" > "$CASE/run-view.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
run_script "$sha"
expect "a run that is already over at the first look is reported" 0 "success sha=$sha run=557"
if grep -q "^pr " "$CASE/calls"; then echo "FAIL a completed run makes no pull request call"; failures=$((failures + 1)); else
    echo "ok   a completed run makes no pull request call"; fi

new_case push-no-pr
: > "$CASE/run-list.last"
echo "1405 CONFLICTING epic/x" > "$CASE/pr-list.last"
run_script --event push --register-timeout 10 --interval 10 "$sha"
expect "a push event ignores the pull request" 3 "report it"
if grep -q "^pr " "$CASE/calls"; then echo "FAIL a push event makes no pull request call"; failures=$((failures + 1)); else
    echo "ok   a push event makes no pull request call"; fi

new_case manual-no-pr
: > "$CASE/run-list.last"
run_script --event workflow_dispatch --register-timeout 10 --interval 10 "$sha"
expect "no manual run" 3 "manual run was not started"
if grep -q "^pr " "$CASE/calls"; then echo "FAIL a manual run makes no pull request call"; failures=$((failures + 1)); else
    echo "ok   a manual run makes no pull request call"; fi

new_case no-sha
run_script
expect "no commit given" 2 "usage"

new_case short-sha
run_script 0123abc
expect "an abbreviated commit" 2 "40 hex"

new_case bad-event
run_script --event schedule "$sha"
expect "an unknown event" 2 "pull_request, push or workflow_dispatch"

new_case bad-number
run_script --interval x "$sha"
expect "an interval that is no number" 2 "whole number"

# The queries of the script on the JSON of GitHub. jq is on the CI runner; without it the cases are skipped on a
# developer machine and fail in CI, so the queries never go untested there.
if command -v jq > /dev/null 2>&1; then
    # expect_line / expect_no_line <name> <text>: a line of the output of the last run of the script
    expect_line() {
        if grep -q -x -F -- "$2" "$CASE/out"; then echo "ok   $1"; else
            echo "FAIL $1: no line '$2' in: $(tr '\n' '|' < "$CASE/out")"; failures=$((failures + 1)); fi
    }
    expect_no_line() {
        if grep -q -F -- "$2" "$CASE/out"; then
            echo "FAIL $1: unexpected '$2' in: $(tr '\n' '|' < "$CASE/out")"; failures=$((failures + 1))
        else echo "ok   $1"; fi
    }

    new_case jq-red
    cat > "$CASE/run-list.json" <<'JSON'
{"workflow_runs": [{"id": 10, "created_at": "2026-01-01T10:00:00Z", "head_repository": {"full_name": "o/shop"}, "repository": {"full_name": "o/shop"}},
 {"id": 20, "created_at": "2026-01-01T11:00:00Z", "head_repository": {"full_name": "o/shop"}, "repository": {"full_name": "o/shop"}},
 {"id": 15, "created_at": "2026-01-01T10:30:00Z", "head_repository": {"full_name": "o/shop"}, "repository": {"full_name": "o/shop"}}]}
JSON
    cat > "$CASE/run-view.json" <<JSON
{"status": "completed", "conclusion": "failure", "headSha": "$sha", "url": "https://example.test/runs/20",
 "jobs": [{"name": "scope", "conclusion": "success"}, {"name": "e2e shard 1", "conclusion": "timed_out"},
          {"name": "e2e shard 2", "conclusion": "failure"}, {"name": "e2e shard 3", "conclusion": "cancelled"},
          {"name": "docs", "conclusion": "skipped"}, {"name": "setup", "conclusion": "startup_failure"},
          {"name": "gate", "conclusion": "action_required"}, {"name": "note", "conclusion": "neutral"},
          {"name": "late", "conclusion": null}, {"name": "checks", "conclusion": "failure"}]}
JSON
    run_script "$sha"
    expect "the queries on the JSON of a red run" 1 "failure sha=$sha run=20 https://example.test/runs/20"
    expect_calls "the newest of the runs of the commit is the one looked at" "run view 20 "
    expect_line "a job that timed out is listed" "failed job: e2e shard 1 (timed_out)"
    expect_line "a failed job is listed" "failed job: e2e shard 2 (failure)"
    expect_line "a cancelled job is listed" "failed job: e2e shard 3 (cancelled)"
    expect_line "a job that did not start is listed" "failed job: setup (startup_failure)"
    expect_line "a job that waits for an action is listed" "failed job: gate (action_required)"
    expect_line "the aggregate job is listed" "failed job: checks (failure)"
    for job in scope docs note late; do
        expect_no_line "the job '$job' did not end red and is not listed" "failed job: $job"
    done

    new_case jq-green
    echo '{"workflow_runs": [{"id": 30, "created_at": "2026-01-01T10:00:00Z", "head_repository": {"full_name": "o/shop"}, "repository": {"full_name": "o/shop"}}]}' > "$CASE/run-list.json"
    cat > "$CASE/run-view.json" <<JSON
{"status": "completed", "conclusion": "success", "headSha": "$sha", "url": "https://example.test/runs/30",
 "jobs": [{"name": "checks", "conclusion": "success"}, {"name": "docs", "conclusion": "skipped"}]}
JSON
    run_script "$sha"
    expect "the queries on the JSON of a green run" 0 "success sha=$sha run=30 https://example.test/runs/30"
    expect_no_line "a green run lists no job" "failed job"

    new_case jq-fork-run
    cat > "$CASE/run-list.json" <<'JSON'
{"workflow_runs": [{"id": 30, "created_at": "2026-01-01T10:00:00Z", "head_repository": {"full_name": "o/shop"}, "repository": {"full_name": "o/shop"}},
 {"id": 31, "created_at": "2026-01-01T11:00:00Z", "head_repository": {"full_name": "fork/shop"}, "repository": {"full_name": "o/shop"}}]}
JSON
    cat > "$CASE/run-view.json" <<JSON
{"status": "completed", "conclusion": "success", "headSha": "$sha", "url": "https://example.test/runs/30",
 "jobs": [{"name": "checks", "conclusion": "success"}]}
JSON
    run_script "$sha"
    expect "a newer run of a fork pull request with the same commit is not the run" 0 "success sha=$sha run=30"
    expect_calls "the run of this repository is the one looked at" "run view 30 "

    new_case jq-none
    echo '{"workflow_runs": []}' > "$CASE/run-list.json"
    run_script --register-timeout 10 --interval 10 "$sha"
    expect "the query on an empty list of runs" 3 "no CI run"

    new_case jq-conflict
    echo '{"workflow_runs": []}' > "$CASE/run-list.json"
    cat > "$CASE/pr-list.json" <<JSON
[{"number": 1400, "mergeable": "MERGEABLE", "headRefOid": "ffffffffffffffffffffffffffffffffffffffff", "headRefName": "other", "isCrossRepository": false},
 {"number": 1405, "mergeable": "CONFLICTING", "headRefOid": "$sha", "headRefName": "epic/admin-x", "isCrossRepository": false}]
JSON
    cat > "$CASE/run-list-branch.json" <<JSON
[{"databaseId": 81, "status": "completed", "headSha": "$sha_old"}, {"databaseId": 82, "status": "in_progress", "headSha": "$sha_old"},
 {"databaseId": 83, "status": "queued", "headSha": "$sha"}, {"databaseId": 84, "status": "completed", "headSha": "$sha"},
 {"databaseId": 85, "status": "in_progress", "headSha": "$sha_fork"}]
JSON
    cat > "$CASE/pr-view.json" <<JSON
{"commits": [{"oid": "$sha_old", "messageHeadline": "first"}, {"oid": "$sha", "messageHeadline": "second"}]}
JSON
    run_script --register-timeout 300 "$sha"
    expect "the queries on the JSON of a conflicting pull request" 5 "pull request #1405 conflicts with its base, 2 run(s) cancelled"
    expect_calls "the branch of the pull request of the commit is used" "run list --branch epic/admin-x "
    expect_calls "a run in progress is cancelled" "run cancel 82"
    expect_calls "a queued run is cancelled" "run cancel 83"
    if grep -q -e "run cancel 81" -e "run cancel 84" "$CASE/calls"; then
        echo "FAIL a completed run is not cancelled"; failures=$((failures + 1)); else
        echo "ok   a completed run is not cancelled"; fi
    if grep -q "run cancel 85" "$CASE/calls"; then
        echo "FAIL a run of another head commit (a fork) is not cancelled"; failures=$((failures + 1)); else
        echo "ok   a run of another head commit (a fork) is not cancelled"; fi

    new_case jq-other-pr
    echo '{"workflow_runs": []}' > "$CASE/run-list.json"
    cat > "$CASE/pr-list.json" <<'JSON'
[{"number": 1400, "mergeable": "CONFLICTING", "headRefOid": "ffffffffffffffffffffffffffffffffffffffff", "headRefName": "other", "isCrossRepository": false}]
JSON
    run_script --register-timeout 10 --interval 10 "$sha"
    expect "a conflicting pull request of another commit is no reason to stop" 3 "no CI run"

    new_case jq-fork-pr
    echo '{"workflow_runs": []}' > "$CASE/run-list.json"
    cat > "$CASE/pr-list.json" <<JSON
[{"number": 1401, "mergeable": "CONFLICTING", "headRefOid": "$sha", "headRefName": "fork-chosen-name", "isCrossRepository": true}]
JSON
    run_script --register-timeout 10 --interval 10 "$sha"
    expect "a conflicting pull request of a fork with the same commit is no reason to stop" 3 "no CI run"
    expect_no_line "the branch name of a fork is not printed" "fork-chosen-name"

    # The run never completes here: the wait ends only because the pull request of the commit conflicts, so the answer of
    # the run view is read as "not over" whatever its conclusion field says.
    for conclusion in null '""'; do
        new_case "jq-progress-$conclusion"
        echo '{"workflow_runs": [{"id": 40, "created_at": "2026-01-01T10:00:00Z", "head_repository": {"full_name": "o/shop"}, "repository": {"full_name": "o/shop"}}]}' > "$CASE/run-list.json"
        cat > "$CASE/run-view.json" <<JSON
{"status": "in_progress", "conclusion": $conclusion, "headSha": "$sha", "url": "https://example.test/runs/40",
 "jobs": [{"name": "checks", "conclusion": null}]}
JSON
        cat > "$CASE/pr-list.json" <<JSON
[{"number": 1405, "mergeable": "CONFLICTING", "headRefOid": "$sha", "headRefName": "epic/x", "isCrossRepository": false}]
JSON
        run_script "$sha"
        expect "a run in progress with the conclusion $conclusion is not a result" 5 "pull request #1405 conflicts with its base"
        expect_calls "the run with the conclusion $conclusion was looked at before the conflict" "run view 40 "
    done
elif [ -n "${CI:-}" ]; then
    echo "FAIL jq is missing in CI: the queries of ci-wait.sh are not tested"
    failures=$((failures + 1))
else
    echo "skip the queries on the JSON of GitHub: jq is not installed"
fi

if [ "$failures" -gt 0 ]; then
    echo "test_ci_wait: $failures failure(s)" >&2
    exit 1
fi
echo "test_ci_wait: all passed"
