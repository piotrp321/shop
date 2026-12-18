.PHONY: session-end

# The end of an agent session (tools/session/session_end.py). With an open pull request of the branch it stops and
# writes nothing: the session waits for the review and the merge. MERGE=1 is the owner's command `/session-end`: the
# ready pull request to develop is merged first. Then: stops the stacks of this worktree, writes the session file of
# the telemetry, fast-forwards the main checkout and lists what is left (uncommitted files, commits outside the pull
# request). Runs on the host; the last line is `session-end: OK` or `session-end: BRAKI ...` (exit 1).
session-end:
	@python3 tools/session/session_end.py $(if $(MERGE),--merge)
