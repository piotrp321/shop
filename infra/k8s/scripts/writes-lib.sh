#!/bin/sh
# Functions of writes.sh that are tested alone (tests/test_writes.py): what the logs of its Jobs say. POSIX sh, no side effects on
# sourcing.

# verify_state <log>: the result of demo-data:verify in the log of its Job (the line ##VERIFY exit=<code> of writes_check.py
# verify-job): consistent (exit 0 and the line of success), violations (exit 1 and the list) or error (anything else: a bad
# option, a crash, a Job cut short; the reason on stderr). Violations are a result, not an error of the check.
verify_state() {
  vs_exit="$(sed -n 's/^##VERIFY exit=\([0-9]*\)$/\1/p' "$1" 2> /dev/null | tail -n 1)"
  if [ "$vs_exit" = 0 ] && grep -q 'the generated data is consistent' "$1"; then
    echo consistent
  elif [ "$vs_exit" = 1 ] && grep -q 'violation(s):' "$1"; then
    echo violations
  else
    echo "writes: demo-data:verify did not end with a result (exit '${vs_exit:-none}'): $1" >&2
    echo error
  fi
}

# violations_of <log>: the violations listed by demo-data:verify (SymfonyStyle listing, ` * <violation>`), sorted, each once.
violations_of() {
  sed -n 's/^ \* //p' "$1" | LC_ALL=C sort -u
}

# new_violations <before log> <after log>: the violations of the second log that are not in the first, exactly as written. A
# violation whose numbers changed is new: a run changes the counts it is about, and the report says which they are.
new_violations() {
  nv_before="$(violations_of "$1")"
  violations_of "$2" | while IFS= read -r nv_line; do
    printf '%s\n' "$nv_before" | grep -qxF -- "$nv_line" || printf '%s\n' "$nv_line"
  done
}

# ordered_products <k6 log>: the products of the orders of steady.js with LOG_ORDERED=1 (`ordered-product <productId> <slug>`,
# load/lib/flows.js) as the lines `<productId> <slug>` of index-check.js, each once.
ordered_products() {
  grep -oE 'ordered-product [0-9a-f-]+ [a-z0-9-]+' "$1" | sed 's/^ordered-product //' | LC_ALL=C sort -u
}

# marker_exit <log> <NAME>: the exit code of the line ##<NAME> exit=<code> of a Job, empty when there is none.
marker_exit() {
  sed -n "s/^##$2 exit=\\([0-9]*\\)\$/\\1/p" "$1" 2> /dev/null | tail -n 1
}
