# Case study: building Shop with Claude Code agents

Shop is a demo e-commerce platform written mostly by Claude Code agents under one owner. This document gives the
numbers behind that sentence: how much was built, what it cost, what the independent review caught before merge and
what the process missed. The process itself is described in the [README](../README.md#how-ai-agents-build-this-project)
and decided in [`docs/adr/agentic-software-house.md`](adr/agentic-software-house.md).

Numbers are as of 2026-12-23. Every number names its source; "telemetry" means the owner's local
OpenTelemetry stack described in [`docs/features/telemetry/spec.md`](features/telemetry/spec.md). The dashboard
itself is private, so the figures are copied here. The commands, queries and per-epic tables behind them are in the
source data report [`ash-case-study-final-2026-12-23`](reports/ash-case-study-final-2026-12-23.md) (below: "source
data").

## Output

| What | Number | Source |
|---|---|---|
| Calendar time | 58 days, first commit 2026-10-27 | `git log origin/develop` |
| Commits on `develop` | 957 (squashed epics count as one) | `git rev-list --count origin/develop` |
| Pull requests | 1,188 opened, 1,112 merged: 404 into `develop` (3 by Dependabot), 411 into `main`, 297 into epic branches | GitHub, read through `tools/agent-security/github_trust.py prs --state all` |
| Epics | 87 `epic/*` branches with a PR; 58 merged into `develop` as one squashed PR each, 2026-12-07 to 2026-12-22 | same |
| Releases to production | 49 deploys since 2026-12-01: 47 `promote/*` merges into `main` and 2 hotfixes; every push to `main` deploys | same; `git log --first-parent origin/main` |
| Delivery (DORA-style), 2026-12-01 to 2026-12-22 | 49 production deploys in 22 days (47 promotions, 2 hotfixes); median 5 h from a merge into `develop` to production (p90 68 h). Failed deploys fixed by the next promotion are not counted, and git holds no restore times | `git log --first-parent origin/main`, method in [`ash-job-market-final-2026-12-23`](reports/ash-job-market-final-2026-12-23.md) |
| Issues | 438, of which 276 were filed by agents (label `agent`, triaged by the owner), 83 labelled `bug`, 25 `flaky`; 6 open on 2026-12-23 | `github_trust.py issues` |
| Tests in the repo | 842 PHPUnit files, 332 Vitest files, 47 Playwright specs | `git ls-files` |
| Tests run by one full CI run | 15,269 PHPUnit, 6,676 Vitest (store 2,681, admin 3,995), 153 Playwright; green | log of `ci.yml` run [51312039488](https://github.com/piotrp321/shop/actions/runs/51312039488) on `develop`, 2026-12-23 |
| Process versions | ASH 1.0 (2026-11-19) to ASH 2.6 (2026-12-26), ten tagged versions | `git tag 'ash-v*'` |
| Clean start from the README | clone 15 s, `make up` 47 s with a warm image cache, seed 21 s; the five demo paths pass | final audit [`final-audit-2026-12-23`](reports/final-audit-2026-12-23.md) |

## Cost and time

The cost in telemetry is the price of the tokens at Anthropic API list prices, computed by Claude Code. **It is not
the bill**: it shows the relative cost of the work, not what the owner paid. The cost counter has data from
2026-11-21, so sessions before that date have time and token data but no cost.

| What | Number | Source |
|---|---|---|
| Priced cost of Shop sessions, 2026-11-21 to 2026-12-23 | $9,636 over 358 sessions; a lower bound, sessions without a session file are not counted | telemetry, Prometheus `claude_code_cost_usage_USD_total` joined with `ash_session_epic{ash_project="shop"}`, built from the session files |
| By model | Opus 5.5 $6,800 · Fable 5.2 $1,630 · Sonnet 5.5 $1,166 · Haiku 5.5 $35 · Sonnet 5.6 $5 | same |
| By process version | ASH 1.0 $91 · 1.1 $550 · 1.2 $2,250 · 2.0 $3,145 · 2.1 $214 · 2.2 $218 · 2.3 $930 · 2.4 $1,321 · 2.5 $918 | same, version = the latest `ash-v*` tag when the session started |
| Epics merged into `develop` | 55 of 58 with session files: median $35 per epic, total $2,131; most expensive `admin-totp` $114, `promotions-2` $108, `staff-rbac` $105 | same, epic = session's git branch |
| All Shop sessions with session files (2026-10-27 to 2026-12-23) | 583 sessions, 863 h of activity summed over parallel sessions, 864 compactions | session files written by `tools/telemetry/telemetry.py session` |

Epics are less than a quarter of this priced cost. The rest went to performance work on the server (measurement
windows, profiling, root-cause audits), architecture, security and QA audits, infrastructure, and the process itself.
Activity time is the sum of gaps of up to 10 minutes between transcript entries, so it counts agent time, not the
owner's time; parallel sessions add up.

What changed the cost: the ASH 2.x versions and the process audit of 2026-12-09 removed a custom orchestrator, agent roles,
mandatory TDD and repeated review rounds after they cost more than they returned; routine work moved to Sonnet
subagents, and each session now states its model and effort in its first message. The reasoning is in the ADR,
section "Uzasadnienie".

## Delivery per epic

Medians over the 58 epic PRs merged into `develop` (55 with session files). An epic is one feature or audit
follow-up: specification, implementation in the API and the fronts, tests, review and fixes, delivered as one PR.

| What | Median | Source |
|---|---|---|
| Agent activity per epic | 1.9 h active, 5.3 h from the first to the last transcript entry | session files |
| Context compactions per epic | 4 | same |
| Output tokens written by subagents | 18% (`implementer`, reviewers, `verifier`) | same |
| Priced cost per epic | $35 at API prices, middle half $21 to $47 | telemetry |
| Size of the squashed epic | 74 files, +2,116 / −324 lines (56 PRs) | `git show --shortstat` of the squash commit |
| PR opened → merged | 1.45 h; by the rules the PR is opened after tests, review and fixes | GitHub |
| `quick` CI runs per PR | 2; the first completed run was green in 51 of 55 PRs | `gh run list --workflow quick.yml` (history from 2026-12-09) |

Activity time counts the agents' work, not the owner's; the owner's part is the scope decisions before the epic and
the merge after it, which the data do not measure. The numbers describe this project's epics; they are not a
comparison with a human team, and no time saving is derived from them.

**Process versions.** Only ASH 2.3 (21 epics) and 2.4 (20 epics) have samples large enough to compare: median
1.9 h vs 1.7 h of activity, $31 vs $37, 3 vs 4 compactions, i.e. no clear difference given that epics differ in scope.
ASH 2.5 has 9 epics and 2.0–2.2 together 5, too few for a median; ASH 2.6 is the final state of the process,
tagged after the last epic. The process changes listed above were judged by the owner's audit, not by these
medians.

An agent session can reproduce these per-epic numbers without Grafana: the MCP server
[`ash-metrics`](../tools/ash-mcp) has the tools `list_epics`, `epic_metrics` (with the priced cost) and
`compare_ash_versions` over the same session files and Prometheus counters
([spec](features/ash-mcp/spec.md)).

## What the review caught before merge

Each epic gets one `/code-review` of its whole diff by a subagent in a fresh context, which receives only the diff
range and the effort level. The PR descriptions of the 58 epics merged into `develop` (tally per PR in the source
data):

- A review is described in 56 of them; 45 state the number of findings: **228 findings**, median 6 per epic; 4 epics
  had none.
- In the 37 PRs that give all three numbers, **154 of 201 findings were fixed before merge**; the other 47 were
  rejected with a reason or left with the owner's consent and recorded in the PR.
- The review ran at `high` effort in 7 epics judged risky; the `verifier` agent checked the running stack in 24.
- In 10 epics an additional review by the owner or an external tool reported at least 43 more findings (see the next
  section).

Each finding is verified before it is fixed. In the audit that led to this rule, a fresh-context review found
confirmed bugs in two epics that two `high`-effort reviews by the authoring session had missed (ADR, "Uzasadnienie").

Examples, from the PR descriptions:

- **Money** ([#1369](https://github.com/piotrp321/shop/pull/1369), review at `high`): after changing a product's tax
  class the code did not re-read the class it had just saved (rated important), plus seven minor findings, all fixed.
- **Concurrency and security** ([#1301](https://github.com/piotrp321/shop/pull/1301), admin TOTP): a race when
  granting a staff member a TOTP exception, and a service account issue, found by the review and the `verifier`.
- **Cache correctness** ([#1346](https://github.com/piotrp321/shop/pull/1346),
  [#1347](https://github.com/piotrp321/shop/pull/1347)): a search phrase with an unnecessarily encoded character
  created a second Varnish object for the same page, and the phrases `.` and `..` were resolved by browsers as path
  segments.
- **Accessibility** ([#1367](https://github.com/piotrp321/shop/pull/1367),
  [#1379](https://github.com/piotrp321/shop/pull/1379)): "Try again" moved focus to the first menu item, and closing a
  dialog returned focus to `body`; both fixed with tests.
- **Data handling** ([#1535](https://github.com/piotrp321/shop/pull/1535), demo traffic simulator): the review and
  the `verifier` found four bugs, e.g. a rejected order left goods in the generated customer's cart, and a flag was
  written in a separate transaction after the command.

### Review quality evaluation

On 2026-12-23 `/code-review` (`medium`, Opus 5.5) was replayed on 25 cases from this repository's history: 17 with a
known bug (25 expected findings) and 8 healthy PRs, three reviews per case, 75 reviews in 58 minutes
([report](reports/review-eval-2026-12-23.md)). A finding counts as caught when it is raised as important in at least
2 of 3 reviews.

- **Recall about one third:** 8 of 25 findings caught and 5 more mostly only as a nit; the margin is 17% to 52%.
- **By origin:** of 6 bugs that escaped past merge, 4 were caught, 1 only as a nit and 1 missed; of 19 findings that
  the original pre-merge review had once found, 4 were caught, 4 only as a nit and 11 missed.
- **Noise:** 5.6 comments per review of a healthy PR, 0.9 of them important. Of the 23 important comments on healthy
  PRs (16 distinct issues), one issue was a real minor bug (a demo banner text, fixed in
  [#1628](https://github.com/piotrp321/shop/pull/1628)) and the other 22 comments were not worth raising. The labels
  come from two independent subagents in a fresh context, not from the owner.
- **Cost:** $100.01 for 75 reviews at API list prices (not the bill), about $1.33 per review.
- **Limits:** the set is small and unbalanced, there was one run, and the variance between runs is not measured.

The review is a useful but not a sufficient gate; tests and checks on the running application stay mandatory.

## What the process did not catch

- **A second review still found bugs.** In [#1535](https://github.com/piotrp321/shop/pull/1535) an additional external
  review, after the standard one, found six more problems, including one that could copy possibly real contact data
  from a demo order edited in the panel. All were fixed before merge, each with a regression test that failed on the
  old code. One review round is a deliberate cost trade-off, not a guarantee.
- **Bugs found after merge.** Examples: the product page overflowed horizontally at 375 px when related products were
  shown ([#1415](https://github.com/piotrp321/shop/issues/1415)); the storefront header's DOM order differed from its
  visual order after another change, caught only by a later full CI run, because the
  `quick` check of PRs to `develop` does not run E2E tests ([#1368](https://github.com/piotrp321/shop/issues/1368)); earlier, before ASH 2.0, the same idempotency key sent in
  parallel for two orders cancelled the payment session at the operator
  ([#805](https://github.com/piotrp321/shop/issues/805)).
- **Problems that appear only on data at scale.** Data verification on the 10-million-product server found 35 invoice
  messages rejected by the KSeF schema ([#1566](https://github.com/piotrp321/shop/issues/1566)) and 64 generated
  orders with a delivery inconsistent with their method and status
  ([#1567](https://github.com/piotrp321/shop/issues/1567)); both were closed on 2026-12-25, after the server data was
  regenerated by the fixed generator and the full data verification passed with an empty failed queue.
- **Final audits.** The functional audit before closing the project found three visible storefront bugs on the
  public demo, e.g. product counts without a thousands separator and a 401 in the console of every product page for
  guests; all three were fixed with tests ([report](reports/final-audit-2026-12-23.md)). An independent security
  audit of the agent tooling confirmed 3 findings (1 High, 2 Low), all fixed with tests, and rejected 16 hypotheses;
  its details stay outside this public repository.
- **Flaky tests.** 25 issues are labelled `flaky`. The rule is that "flaky" needs proof (the same commit red once and
  green once); without it a red test is treated as a regression.
- **Performance.** Review does not measure. The basic performance level is not met on the 8-vCPU demo server, which
  only load tests on the server showed ([report](reports/perf-final-2026-12-21.md),
  [root cause](reports/perf-root-cause-2026-12-22.md)). The final window put the stable capacity of the current
  release at 30% of the basic level (40% on a quiet host); the program ended on 2026-12-23 with the requirements
  unchanged and unmet.

The ADR's conclusion from these escapes: they came from deferred findings and from fixes applied at one spot instead
of across the whole class of the bug, not from too few review rounds. Hence two rules in `CLAUDE.md`: a confirmed
guarantee violation is fixed in the same change, and it is fixed everywhere `git grep` finds the same pattern.

## Limits of these numbers

- Telemetry has no integrity guarantee: it is a local stack on the owner's Mac, events sent while the Mac sleeps are
  lost (counters catch up), and sessions without telemetry are missing. Treat it as an approximation.
- Epic attribution comes from git branch names; work done outside an epic branch counts under its own branch.
- Finding counts come from PR descriptions written by the agents, not from a separate tally.
- Merge results, CI rounds and review rounds are not in telemetry; they are in the PR descriptions.
- Session files are written when a session ends; the figures cover sessions up to the evening of 2026-12-23, and
  three epics (`warehouses`, `invoicing`, `indexing-24-workers`) have no per-epic telemetry because no session file
  carries their branch.
- The sample is one project, one owner and 58 days; per-epic data cover only the 58 epics merged into `develop` from
  2026-12-07 (ASH 2.0 to 2.5). 874 older session files have no project block and are not counted; costs exist only
  from 2026-11-21.
- The finding tally was made by an agent from free-text PR descriptions and spot-checked; descriptions without an
  unambiguous number are left out, so the totals are lower bounds.
- Medians hide very different epics: active time per epic ranges from 0.6 h to 8.3 h.
