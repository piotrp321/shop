# Case study: building Shop with Claude Code agents

Shop is a demo e-commerce platform written mostly by Claude Code agents under one owner. This document gives the
numbers behind that sentence: how much was built, what it cost, what the independent review caught before merge and
what the process missed. The process itself is described in the [README](../README.md#how-ai-agents-build-this-project)
and decided in [`docs/adr/agentic-software-house.md`](adr/agentic-software-house.md).

Numbers are as of 2026-12-22. Every number names its source; "telemetry" means the owner's local
OpenTelemetry stack described in [`docs/features/telemetry/spec.md`](features/telemetry/spec.md). The dashboard
itself is private, so the figures are copied here.

## Output

| What | Number | Source |
|---|---|---|
| Calendar time | 57 days, first commit 2026-10-27 | `git log origin/develop` |
| Commits on `develop` | 946 (squashed epics count as one) | `git rev-list --count origin/develop` |
| Pull requests | 1,174 opened, 1,101 merged: 390 into `develop`, 411 into `main`, 297 into epic branches | GitHub, read through `tools/agent-security/github_trust.py prs` |
| Epics | 85 `epic/*` branches; 55 merged into `develop` as one squashed PR each since the `develop` workflow began on 2026-11-30 | same |
| Releases to production | 47 `promote/*` merges into `main`, each one deployed | same |
| Issues | 438, of which 276 were filed by agents (label `agent`, triaged by the owner), 83 labelled `bug`, 25 `flaky` | `github_trust.py issues` |
| Tests in the repo | about 840 PHPUnit files, 330 Vitest files, 47 Playwright specs | `git ls-files` |
| Process versions | ASH 1.0 (2026-11-19) to ASH 2.5 (2026-12-18), nine tagged versions | `git tag 'ash-v*'` |

## Cost and time

The cost in telemetry is the price of the tokens at Anthropic API list prices, computed by Claude Code. **It is not
the bill**: it shows the relative cost of the work, not what the owner paid. Cost counters exist from 2026-11-24, so
sessions before that date have time and token data but no cost.

| What | Number | Source |
|---|---|---|
| Priced cost of all Shop sessions, 2026-11-24 to 2026-12-22 | $9,506 over 349 sessions | telemetry, Prometheus `claude_code_cost_usage_USD_total` joined with the Shop session list |
| By model | Opus 5.5 $6,673 · Fable 5.2 $1,630 · Sonnet 5.5 $1,166 · Haiku 5.5 $35 | same |
| By process version | ASH 1.1 $550 · 1.2 $2,250 · 2.0 $3,144 · 2.1 $213 · 2.2 $218 · 2.3 $930 · 2.4 $1,321 · 2.5 $784 (plus $91 under 1.0) | same, version = the latest `ash-v*` tag when the session started |
| Feature epics merged into `develop` | 52 with telemetry: median $36 per epic, total $2,053; most expensive `admin-totp` $114, `promotions-2` $108, `staff-rbac` $104 | same, epic = session's git branch |
| Session activity per epic | median 1.9 h and 4 context compactions | session files written by `tools/telemetry/telemetry.py session` |
| All Shop sessions with session files (2026-10-27 to 2026-12-21) | 572 sessions, 851 h of activity summed over parallel sessions, 849 compactions | same |

Feature epics are only about a fifth of the priced cost. The rest went to performance work on the server (measurement
windows, profiling, root-cause audits), architecture, security and QA audits, infrastructure, and the process itself.
Activity time is the sum of gaps of up to 10 minutes between transcript entries, so it counts agent time, not the
owner's time; parallel sessions add up.

What changed the cost: the ASH 2.x versions and the process audit of 2026-12-09 removed a custom orchestrator, agent roles,
mandatory TDD and repeated review rounds after they cost more than they returned; routine work moved to Sonnet
subagents, and each session now states its model and effort in its first message. The reasoning is in the ADR,
section "Uzasadnienie".

An agent session can reproduce these per-epic numbers without Grafana: the MCP server
[`ash-metrics`](../tools/ash-mcp) has the tools `list_epics`, `epic_metrics` (with the priced cost) and
`compare_ash_versions` over the same session files and Prometheus counters
([spec](features/ash-mcp/spec.md)).

## What the review caught before merge

Each epic gets one `/code-review` of its whole diff by a subagent in a fresh context, which receives only the diff
range and the effort level. In the 19 epic PRs whose description gives a count, that review reported at least 114
findings; each was verified first, and most were fixed in the same PR, the rest rejected with a reason. In the
audit that led to this rule, a fresh-context review found confirmed bugs in two epics that two `high`-effort reviews
by the authoring session had missed (ADR, "Uzasadnienie").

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
  ([#1567](https://github.com/piotrp321/shop/issues/1567)); both are open.
- **Flaky tests.** 25 issues are labelled `flaky`. The rule is that "flaky" needs proof (the same commit red once and
  green once); without it a red test is treated as a regression.
- **Performance.** Review does not measure. The basic performance level is not met on the 8-vCPU demo server, which
  only load tests on the server showed ([report](reports/perf-final-2026-12-21.md),
  [root cause](reports/perf-root-cause-2026-12-22.md)).

The ADR's conclusion from these escapes: they came from deferred findings and from fixes applied at one spot instead
of across the whole class of the bug, not from too few review rounds. Hence two rules in `CLAUDE.md`: a confirmed
guarantee violation is fixed in the same change, and it is fixed everywhere `git grep` finds the same pattern.

## Limits of these numbers

- Telemetry has no integrity guarantee: it is a local stack on the owner's Mac, events sent while the Mac sleeps are
  lost (counters catch up), and sessions without telemetry are missing. Treat it as an approximation.
- Epic attribution comes from git branch names; work done outside an epic branch counts under its own branch.
- Finding counts come from PR descriptions written by the agents, not from a separate tally.
- Merge results, CI rounds and review rounds are not in telemetry; they are in the PR descriptions.
