.PHONY: session-end

# The end of an agent session, run by the session before it is archived (tools/session/session_end.py): stops the
# stacks of this worktree, writes the session file of the telemetry and lists what is left (uncommitted files,
# commits outside the pull request, an open pull request). Runs on the host; the last line is `session-end: OK` or
# `session-end: BRAKI ...` (exit 1).
session-end:
	@python3 tools/session/session_end.py
