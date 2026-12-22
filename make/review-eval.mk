.PHONY: review-eval review-eval-show

# The eval of `/code-review` on known bugs of this repository (docs/features/review-eval/spec.md). The cases and the
# settings are in .claude/code-review/eval; the CLI of Claude Code reviews every case and a judge matches the comments
# to the expected findings. Runs on the host and needs a saved sign-in of Claude Code (`claude auth login`). Each review
# is a paid model run: `review-eval-show` prints the estimate first. SAMPLE=<n> reviews n cases (6 or more, half of
# them healthy), MAX_COST=<dollars> caps the run, CONTINUE=1 finishes a run that stopped early. CLAUDE points at the
# claude binary, MODEL at the model of the review and the judge.
CLAUDE ?= claude
MODEL ?= claude-opus-5-5

review-eval:
	$(CLAUDE) code-review eval run --model $(MODEL) --prs $(if $(SAMPLE),--sample $(SAMPLE)) $(if $(MAX_COST),--max-cost $(MAX_COST)) $(if $(CONTINUE),--continue)

review-eval-show:
	$(CLAUDE) code-review eval show --model $(MODEL) --prs
