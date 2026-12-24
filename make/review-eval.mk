.PHONY: review-eval review-eval-show review-eval-version

# The eval of `/code-review` on known bugs of this repository (docs/features/review-eval/spec.md). The cases and the
# settings are in .claude/code-review/eval; the CLI of Claude Code reviews every case and a judge matches the comments
# to the expected findings. Runs on the host and needs a saved sign-in of Claude Code (`claude auth login`). Each review
# is a paid model run: `review-eval-show` prints the estimate first. SAMPLE=<n> reviews n cases (6 or more, half of
# them healthy), MAX_COST=<dollars> caps the run, CONTINUE=1 finishes a run that stopped early. CLAUDE points at the
# claude binary, MODEL at the model of the review and the judge. `--model` of `code-review eval` needs Claude Code
# 2.1.355 or later: review-eval-version stops an older binary with a readable message instead of an unknown option.
CLAUDE ?= claude
MODEL ?= claude-opus-5-5
REVIEW_EVAL_MIN_CLAUDE := 2.1.355

review-eval-version:
	@v=$$("$(CLAUDE)" --version | cut -d' ' -f1); \
	low=$$(printf '%s\n%s\n' "$(REVIEW_EVAL_MIN_CLAUDE)" "$$v" | sort -V | head -n1); \
	if [ "$$low" != "$(REVIEW_EVAL_MIN_CLAUDE)" ]; then \
		echo "review-eval: Claude Code $$v is older than $(REVIEW_EVAL_MIN_CLAUDE); set CLAUDE=<path to a newer claude>" >&2; \
		exit 1; \
	fi

review-eval: review-eval-version
	"$(CLAUDE)" code-review eval run --model $(MODEL) --prs $(if $(SAMPLE),--sample $(SAMPLE)) $(if $(MAX_COST),--max-cost $(MAX_COST)) $(if $(CONTINUE),--continue)

review-eval-show: review-eval-version
	"$(CLAUDE)" code-review eval show --model $(MODEL) --prs
