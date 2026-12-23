#!/bin/sh
# Waits for the CI run of one commit and ends with it: first until GitHub has registered the run of the workflow for
# exactly this commit and event (a run of an older commit never counts), then until that run is over. For a session
# that pushed and waits for the result: run it in the background, it ends when the result is known.
#
# Usage: ci-wait.sh [--event pull_request|push|workflow_dispatch] [--workflow FILE] [--register-timeout S] [--interval S] <commit>
#   <commit>             the full SHA (40 hex): the head of the pull request, or the merge commit on main with
#                        --event push
#   --event              pull_request (default), push, or workflow_dispatch (a manual run, `gh workflow run ci.yml --ref <branch>`)
#   --workflow           the workflow file. Default: for pull_request any workflow (a pull request runs quick.yml
#                        when its base is develop and ci.yml when it is main, never both), otherwise ci.yml
#   --register-timeout   seconds to wait for the run to show up (default 300)
#   --interval           seconds between two looks (default 10)
# Prints one line `ci-wait: <conclusion> sha=<commit> run=<id> <url>` and, for a run that is not green, a line
# `failed job: <name> (<conclusion>)` for every job that ended red: failure, timed_out, startup_failure,
# action_required, or cancelled (a job cancelled by fail-fast or by its own timeout is part of the picture).
# At every look (event pull_request only), before the run is registered and while it runs, it also asks GitHub whether
# the open pull request whose head is this commit conflicts with its base: GitHub starts no run for such a pull
# request, and a run that started before the base moved tests a merge that no longer exists. Then it cancels the runs
# of this pull request that are not over (found by the commits of the pull request, not by the branch name alone) and
# ends with 5. An unknown answer, no open pull request or a failing gh call of this check change nothing: the script
# keeps waiting.
# Exit status: 0 the run succeeded, 1 it ended otherwise (failure, cancelled, a draft pull request whose run is green
# but ran no tests: a job named `draft (no CI)`), 2 wrong usage, 3 no run of this
# commit showed up in time (GitHub lost the event, or for a pull request its mergeability stayed unknown; a merge
# commit on main cannot be pushed again: report it), 4 gh failed or its answer is not the run of this commit,
# 5 the pull request conflicts with its base (no run will start and a running one was cancelled: merge the base into
# the branch, finish the fixes, push, then wait once for the new commit).
set -u

usage() {
    echo "usage: ci-wait.sh [--event pull_request|push|workflow_dispatch] [--workflow FILE] [--register-timeout S] [--interval S] <commit>" >&2
    [ $# -gt 0 ] && echo "ci-wait: $1" >&2
    exit 2
}

event=pull_request
workflow=""
timeout=300
interval=10
sha=""
while [ $# -gt 0 ]; do
    case "$1" in
        --event|--workflow|--register-timeout|--interval)
            [ $# -ge 2 ] || usage "$1 needs a value"
            case "$1" in
                --event) event="$2" ;;
                --workflow) workflow="$2" ;;
                --register-timeout) timeout="$2" ;;
                --interval) interval="$2" ;;
            esac
            shift 2 ;;
        -*) usage "unknown option $1" ;;
        *)
            [ -z "$sha" ] || usage "one commit only"
            sha="$1"
            shift ;;
    esac
done
[ -n "$sha" ] || usage "no commit given"
case "$sha" in
    *[!0-9a-f]*) usage "the commit must be the full SHA, 40 hex characters: $sha" ;;
esac
[ "${#sha}" -eq 40 ] || usage "the commit must be the full SHA, 40 hex characters: $sha"
case "$event" in
    pull_request|push|workflow_dispatch) ;;
    *) usage "--event is pull_request, push or workflow_dispatch, not $event" ;;
esac
for number in "$timeout" "$interval"; do
    case "$number" in
        ''|*[!0-9]*) usage "--register-timeout and --interval take a whole number of seconds, not '$number'" ;;
    esac
done

[ -n "$workflow" ] || [ "$event" = pull_request ] || workflow=ci.yml

# Mergeability of the open pull request whose head is this commit. Sets pr_state to MERGEABLE, CONFLICTING, UNKNOWN, or
# "" (no such pull request or gh failed: the answer is unknown, errors of this check are never reported) and, with a
# pull request, pr_number and pr_branch.
pr_state=""
pr_number=""
pr_branch=""
check_pull_request() {
    pr_state=""
    # Only a pull request of this repository: a fork can open one with the same head commit and choose its branch name
    # and base, which would print a name of its choice and stop the wait on a conflict of its own.
    line="$(gh pr list --state open --search "$sha" --limit 10 \
        --json number,mergeable,headRefOid,headRefName,isCrossRepository \
        -q '.[] | select(.headRefOid == "'"$sha"'" and .isCrossRepository == false)
            | "\(.number) \(.mergeable) \(.headRefName)"' 2>/dev/null | head -n 1)" || return 0
    [ -n "$line" ] || return 0
    pr_number="${line%% *}"
    line="${line#* }"
    pr_state="${line%% *}"
    pr_branch="${line#* }"
    case "$pr_number" in ''|*[!0-9]*) pr_state="" ;; esac
    return 0
}

# Cancels the runs of the waited workflow for the pull request branch that are not over and belong to this pull request
# (their head commit is one of its commits: a pull request from a fork may have the same branch name), prints the
# one-line advice.
report_conflict() {
    cancelled=0
    if ! commits="$(gh pr view "$pr_number" --json commits -q '.commits[].oid' 2>&1)" || [ -z "$commits" ]; then
        echo "ci-wait: gh pr view for the commits of pull request #$pr_number failed or answered nothing, no run cancelled: $commits" >&2
    elif ids="$(gh run list --branch "$pr_branch" ${workflow:+--workflow} ${workflow:+"$workflow"} --event pull_request --limit 50 \
            --json databaseId,status,headSha -q '.[] | select(.status != "completed") | "\(.databaseId):\(.headSha)"' 2>&1)"; then
        commits=" $(printf '%s' "$commits" | tr '\n' ' ') "
        for entry in $ids; do
            id="${entry%%:*}"
            head="${entry#*:}"
            case "$id" in ''|*[!0-9]*) continue ;; esac
            case "$commits" in *" $head "*) ;; *) continue ;; esac
            if cancel_error="$(gh run cancel "$id" 2>&1)"; then
                cancelled=$((cancelled + 1))
            else
                echo "ci-wait: gh run cancel $id failed: $cancel_error" >&2
            fi
        done
    else
        echo "ci-wait: gh run list for branch $pr_branch failed, no run cancelled: $ids" >&2
    fi
    echo "ci-wait: pull request #$pr_number conflicts with its base, $cancelled run(s) cancelled: resolve the conflict on the same branch (merge the base into it), finish the fixes, push, then wait once for the new commit" >&2
}

# Ends the wait with 5 when the pull request of this commit conflicts with its base.
stop_on_conflict() {
    [ "$event" = pull_request ] || return 0
    check_pull_request
    [ "$pr_state" = CONFLICTING ] || return 0
    report_conflict
    exit 5
}

# The newest run of the workflow for this commit and event, or nothing. Only a run whose head is in this repository
# counts: a pull request of a fork can have the same head commit, and its run (waiting for approval, or red on a base of
# its choice) would stand for ours. `gh run list` does not tell the head repository, so the runs come from the REST API,
# the largest page of them (the filter runs after the page: more fork runs of the commit than a page only lose the run).
# The waited time is counted in intervals, not read from the clock, so the limit does not depend on how long gh takes.
waited=0
run=""
error=""
while :; do
    if answer="$(gh api "repos/{owner}/{repo}/actions/${workflow:+workflows/$workflow/}runs?head_sha=$sha&event=$event&per_page=100" \
            -q '[.workflow_runs[] | select(.head_repository.full_name == .repository.full_name)]
                | sort_by(.created_at) | last | .id // empty' 2>&1)"; then
        error=""
        run="$answer"
        [ -n "$run" ] && break
        stop_on_conflict
    else
        error="$answer"
    fi
    [ "$waited" -ge "$timeout" ] && break
    sleep "$interval"
    waited=$((waited + (interval > 0 ? interval : 1)))
done
if [ -z "$run" ]; then
    if [ -n "$error" ]; then
        echo "ci-wait: gh api for the runs of the commit failed: $error" >&2
        exit 4
    fi
    if [ "$event" = workflow_dispatch ]; then
        hint="the manual run was not started (gh workflow run ci.yml --ref <branch>) or is not of this commit"
    elif [ "$event" = push ]; then
        hint="the event may be lost and this commit cannot be pushed again: report it, the result of CI stays unknown"
    else
        hint="the event may be lost (push again)"
        [ -n "$pr_state" ] || hint="$hint, or the open pull request of this commit was not found (or the lookup failed) and a pull request in conflict with its base gets no run (see 'gh pr view')"
        [ "$pr_state" = UNKNOWN ] && hint="$hint, or GitHub could not tell whether the pull request conflicts with its base (no run starts while it does; see 'gh pr view')"
    fi
    echo "ci-wait: no CI run of $event for $sha within $timeout s: $hint; check 'gh run list --commit $sha'" >&2
    exit 3
fi
case "$run" in
    *[!0-9]*)
        echo "ci-wait: gh api for the runs answered '$run', not a run id" >&2
        exit 4 ;;
esac

# The run is looked at every interval until it is over; between two looks the pull request is checked for a conflict.
# gh failing three times in a row ends the wait.
view_failures=0
while :; do
    if state="$(gh run view "$run" --json status,conclusion,headSha,url,jobs -q \
            '"\(.status) \(if (.conclusion // "") == "" then "-" else .conclusion end) \(.headSha) \(.url)", (.jobs[] | select(.conclusion == "failure" or .conclusion == "timed_out" or .conclusion == "startup_failure" or .conclusion == "action_required" or .conclusion == "cancelled") | "\(.name) (\(.conclusion))")' 2>&1)"; then
        view_failures=0
        first="$(printf '%s\n' "$state" | head -n 1)"
        [ "${first%% *}" = completed ] && break
        stop_on_conflict
    else
        view_failures=$((view_failures + 1))
        if [ "$view_failures" -ge 3 ]; then
            echo "ci-wait: gh run view failed: $state" >&2
            exit 4
        fi
    fi
    sleep "$interval"
done
rest="${first#* }"
conclusion="${rest%% *}"
rest="${rest#* }"
head="${rest%% *}"
url="${rest#* }"
if [ "$head" != "$sha" ]; then
    echo "ci-wait: run $run is of commit $head, not of $sha" >&2
    exit 4
fi
echo "ci-wait: $conclusion sha=$sha run=$run $url"
if [ "$conclusion" = success ]; then
    # A draft pull request into develop gets a green run that tested nothing (job `draft (no CI)`): not a result.
    if ! names="$(gh run view "$run" --json jobs -q '.jobs[].name' 2>&1)"; then
        echo "ci-wait: gh run view failed: $names" >&2
        exit 4
    fi
    case "$names" in
        *"draft (no CI)"*)
            echo "ci-wait: this run is of a draft pull request: no CI ran (mark it ready with 'gh pr ready' to start quick)" >&2
            exit 1 ;;
    esac
    exit 0
fi
printf '%s\n' "$state" | tail -n +2 | while IFS= read -r job; do
    [ -n "$job" ] && echo "failed job: $job"
done
exit 1
