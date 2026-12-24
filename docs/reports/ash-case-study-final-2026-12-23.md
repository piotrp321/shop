# ASH case study: final source data, 2026-12-23

Source data and commands behind the numbers in [`docs/ash-case-study.md`](../ash-case-study.md). Revision:
`origin/develop` at `88e029378`; GitHub, telemetry and CI read on 2026-12-23 at about 19:40 CET, after the
performance program closed. Written in English like the case study it supports. It replaces the earlier
[`ash-case-study-metrics-2026-12-23`](ash-case-study-metrics-2026-12-23.md), whose telemetry ended on 2026-12-21 and
whose cost query started its range at the current time of day on 2026-11-23 (see "How to reproduce"), which cut off
the November cost. Every table below can be regenerated with the commands in "How to reproduce".

## Scope

- **Epic** = a pull request from an `epic/*` branch merged into `develop` (58 PRs, merged 2026-12-07 to 2026-12-22).
  Work outside epics (performance windows, audits, process changes, hotfixes) is not in the per-epic tables.
- **Session files** = `~/.local/state/shop-metrics/sessions/*.json` written by `tools/telemetry/telemetry.py session`
  ([spec](../features/telemetry/spec.md)), read with `tools/ash-mcp/metrics.py` (the logic of the MCP server
  `ash-metrics`, [spec](../features/ash-mcp/spec.md)). On 2026-12-23: 1,501 files, 583 of project `shop`, 44 of other
  projects, 874 without the `ash` block (sessions from before the block existed or from other folders; not counted).
  The last Shop file covers a session that ended on 2026-12-23 19:38 CET.
  The epic of a session is its work branch, so 3 of the 58 epics have no session file: the sessions of `warehouses`
  and `invoicing` worked on stage and `claude/*` branches and count under those, and no session file has the branch
  of `indexing-24-workers`.
- **USD** = tokens × Anthropic API list price, as computed by the Claude Code client (`claude_code_cost_usage_USD_total`).
  It is not the bill: the owner pays a subscription.
- **Active hours** = sum of gaps of up to 10 minutes between transcript entries of the epic's sessions, subagents
  included in their parent session. **Lead hours** = first to last transcript entry of the epic.

## How to reproduce

Run from the repository root; the local telemetry stack (Grafana on `127.0.0.1:3030`) must be up for the USD figures.

```sh
# epic PRs (only through the trust gate)
python3 tools/agent-security/github_trust.py prs --state merged --base develop --limit 2000 \
    --json number,headRefName,createdAt,mergedAt > /tmp/prs.json
# runs of the `quick` workflow (history from 2026-12-09)
gh run list --workflow quick.yml --limit 3000 --json conclusion,headBranch,createdAt > /tmp/quick.json
python3 /tmp/gen.py /tmp/prs.json /tmp/quick.json   # the script below, saved as /tmp/gen.py
```

<details>
<summary><code>gen.py</code>: per-epic table and medians</summary>

```python
import collections, datetime as dt, json, statistics as st, sys
sys.path.insert(0, 'tools/ash-mcp')
import metrics

prs = [p for p in json.load(open(sys.argv[1])) if p.get('headRefName', '').startswith('epic/')]
quick = collections.defaultdict(list)
for run in json.load(open(sys.argv[2])):
    quick[run['headBranch']].append(run)
sessions, _ = metrics.load_sessions()
groups = metrics._by_epic(sessions)
cost = metrics.prometheus_cost('http://127.0.0.1:3030/api/datasources/proxy/uid/prometheus', timeout=20)
when = lambda text: dt.datetime.fromisoformat(text.replace('Z', '+00:00'))
rows = []
for p in sorted(prs, key=lambda p: p['number']):
    name = p['headRefName'][5:]
    runs = sorted(quick.get(p['headRefName'], []), key=lambda r: r['createdAt'])
    done = [r['conclusion'] for r in runs if r['conclusion'] != 'cancelled']
    row = {'pr': p['number'], 'epic': name, 'merged': p['mergedAt'][:10],
           'pr_h': round((when(p['mergedAt']) - when(p['createdAt'])).total_seconds() / 3600, 1),
           'quick_runs': len(runs) or None, 'quick_first': done[0] if done else None}
    if name in groups:
        m = metrics.epic_metrics(sessions, name, cost)
        row.update(version=min(groups[name], key=lambda s: s['first'])['ash_version'], sessions=m['sessions'],
                   active_h=m['active_hours'], lead_h=m['lead_time_hours'], compactions=m['compactions'],
                   output=m['tokens']['output'], sub_share=m['subagent_output_share'], usd=m.get('cost_usd'))
    rows.append(row)

def median(key, subset=rows):
    values = [r[key] for r in subset if r.get(key) is not None]
    return len(values), round(st.median(values), 2) if values else None

print('epic PRs', len(rows), min(r['merged'] for r in rows), max(r['merged'] for r in rows))
for key in ('pr_h', 'sessions', 'active_h', 'lead_h', 'compactions', 'output', 'sub_share', 'usd', 'quick_runs'):
    print(key, *median(key))
priced = [r['usd'] for r in rows if r.get('usd') is not None]
print('usd total', round(sum(priced)), 'top 3', sorted(((r['usd'], r['epic']) for r in rows if r.get('usd')), reverse=True)[:3])
print('first quick', collections.Counter(r['quick_first'] for r in rows))
for version in sorted({r.get('version') for r in rows if r.get('version')}):
    subset = [r for r in rows if r.get('version') == version]
    print(version, len(subset), *(median(k, subset)[1] for k in ('active_h', 'lead_h', 'compactions', 'usd', 'sub_share', 'pr_h')))
print('| PR | Epic | Merged | ASH | PR open→merge h | Active h | Lead h | Compactions | Output tokens | Subagent share | USD (API prices) | `quick` runs | First `quick` |')
print('|---|---|---|---|---|---|---|---|---|---|---|---|---|')
for r in rows:
    cell = lambda key: '–' if r.get(key) is None else str(r[key])
    print('| #%d | %s | %s | %s |' % (r['pr'], r['epic'], r['merged'], (r.get('version') or '–').replace('ash-v', '')),
          ' | '.join(cell(k) for k in ('pr_h', 'active_h', 'lead_h', 'compactions', 'output', 'sub_share', 'usd',
                                       'quick_runs', 'quick_first')), '|')
```

</details>

Priced cost of the Shop sessions that have a session file (Prometheus through the Grafana proxy, evaluated on
2026-12-23 19:41 CET). The first sample of the cost counter is from 2026-11-21 14:57 CET, so the range starts at
midnight on 2026-11-01, safely before it. The earlier report computed the start with `date -j -f %Y-%m-%d`, which on
macOS keeps the current time of day; at 10:30 the range began on 2026-11-23 10:30 and missed the earliest sessions,
so its $9,156 was too low. The join is with the
series `ash_session_epic`, which the stack's exporter builds from the session files, so sessions without a file are
not counted and the total is a lower bound:

```sh
P=http://127.0.0.1:3030/api/datasources/proxy/uid/prometheus/api/v1/query
SPAN=$(( $(date +%s) - $(date -j -f '%Y-%m-%d %H:%M:%S' '2026-11-01 00:00:00' +%s) ))   # GNU: date -d 2026-11-01 +%s
for BY in '' 'by (model)' 'by (ash_version)'; do
  curl -s "$P" --data-urlencode "query=sum $BY (increase(claude_code_cost_usage_USD_total[${SPAN}s] anchored)
    * on(session_id) group_left(ash_version) max by (session_id, ash_version) (ash_session_epic{ash_project=\"shop\"}))"
done
# priced sessions: count(count by (session_id) (<the same product> > 0))
```

Totals of all Shop session files:

```sh
python3 -c "import sys; sys.path.insert(0, 'tools/ash-mcp'); import metrics
s, _ = metrics.load_sessions(); print(metrics.summarize(s))"
```

Tests executed: the log of the full CI run [51312039488](https://github.com/piotrp321/shop/actions/runs/51312039488)
(`ci.yml` on `develop` at `80bea83f2`, 2026-12-23, green; later commits to `develop` change documentation only),
`gh run view 51312039488 --log`, lines `OK (… tests`,
`Tests: …` (PHPUnit), `Tests  … passed` (Vitest) and `… passed (…m)` (Playwright). Test files: `git ls-files
'apps/api/tests/*Test.php' | wc -l`, `git ls-files 'apps/store/*.test.ts*' 'apps/admin/*.test.ts' | wc -l`,
`git ls-files 'e2e/*.spec.ts' | wc -l`.

Size of the epics: `git show --shortstat` of each epic's squash commit on `origin/develop` (subject ending in
`(#<PR>)`, found for 56 of the 58 PRs).

## Results

| Metric (58 epic PRs into `develop`) | Value |
|---|---|
| PR opened → merged | median 1.45 h (58 PRs) |
| Active hours per epic | median 1.86 h (55 epics with session files) |
| Lead hours per epic | median 5.34 h |
| Context compactions per epic | median 4 |
| Output tokens per epic | median 293,596; subagent share of output median 0.18 |
| USD per epic (API prices) | median $34.98 (middle half $21.23 to $47.18), total $2,131 (55 epics); highest `admin-totp` $113.59, `promotions-2` $108.42, `staff-rbac` $104.50 |
| `quick` runs per epic PR | median 2 (55 PRs with runs in the history); first non-cancelled run green in 51, red in 4 |
| Size of the squashed epic | median 73.5 files, +2,115.5 / −324 lines (56 PRs) |

By the ASH version of the epic's first session (only versions with at least 20 epics are comparable):

| ASH | Epics | Active h | Lead h | Compactions | USD | Subagent share | PR → merge h |
|---|---|---|---|---|---|---|---|
| 2.3 | 21 | 1.92 | 5.69 | 3 | 31.17 | 0.17 | 1.4 |
| 2.4 | 20 | 1.69 | 5.14 | 4 | 37.37 | 0.18 | 1.7 |
| 2.5 | 9 | 1.81 | 10.78 | 2 | 31.61 | 0.15 | 0.6 |
| 2.0–2.2 | 5 | – | – | – | – | – | – |

All Shop sessions:

| Metric | Value |
|---|---|
| Session files of project `shop` | 583, 2026-10-27 to 2026-12-23; 862.7 active hours summed over parallel sessions, 864 compactions; subagent share of output tokens 0.478 |
| Priced cost, sessions with a session file and cost data (2026-11-21 to 2026-12-23) | $9,636 over 358 sessions (lower bound) |
| By model | Opus 5.5 $6,800 · Fable 5.2 $1,630 · Sonnet 5.5 $1,166 · Haiku 5.5 $35 · Sonnet 5.6 $5 |
| By ASH version of the session | 1.0 $91 · 1.1 $550 · 1.2 $2,250 · 2.0 $3,145 · 2.1 $214 · 2.2 $218 · 2.3 $930 · 2.4 $1,321 · 2.5 $918 |
| Tests executed in one full CI run | PHPUnit 15,269 (unit 6,663, integration 2,282 with 1 skipped, functional 6,316, demo-data smoke 8); Vitest 6,676 (store 2,681 in 163 files, admin 3,995 in 169 files); Playwright 153 (two shards: 63 + 90) |
| Test files in the repository | 842 PHPUnit, 332 Vitest, 47 Playwright specs |

## Per epic

| PR | Epic | Merged | ASH | PR open→merge h | Active h | Lead h | Compactions | Output tokens | Subagent share | USD (API prices) | `quick` runs | First `quick` |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| #1270 | warehouses | 2026-12-07 | – | 5.2 | – | – | – | – | – | – | – | – |
| #1301 | admin-totp | 2026-12-07 | 2.0 | 2.6 | 8.33 | 31.79 | 19 | 1175715 | 0.139 | 113.59 | – | – |
| #1306 | invoicing | 2026-12-08 | – | 17.5 | – | – | – | – | – | – | – | – |
| #1346 | storefront-urls | 2026-12-10 | 2.1 | 0.5 | 1.57 | 3.86 | 3 | 519255 | 0.6 | 48.13 | 2 | success |
| #1367 | store-design-1 | 2026-12-10 | 2.2 | 2.9 | 3.28 | 4.3 | 11 | 746114 | 0.194 | 76.66 | 7 | success |
| #1369 | api-input-contract-3 | 2026-12-10 | 2.2 | 0.1 | 0.82 | 1.54 | 2 | 214101 | 0.301 | 22.91 | 1 | success |
| #1370 | post-sale | 2026-12-10 | 2.2 | 0.6 | 3.35 | 4.43 | 13 | 946086 | 0.299 | 94.89 | 3 | success |
| #1377 | store-design-2 | 2026-12-11 | 2.3 | 1.7 | 1.86 | 4.24 | 5 | 253786 | 0.055 | 34.79 | 3 | success |
| #1378 | sales-reports | 2026-12-11 | 2.3 | 2.0 | 1.92 | 3.17 | 4 | 246454 | 0.084 | 28.22 | 3 | success |
| #1379 | post-sale-store | 2026-12-11 | 2.3 | 0.8 | 0.85 | 1.9 | 2 | 153521 | 0.231 | 17.23 | 3 | success |
| #1380 | reviews | 2026-12-11 | 2.3 | 0.8 | 2.64 | 5.34 | 10 | 464420 | 0.122 | 65.48 | 3 | failure |
| #1382 | checkout-delivery | 2026-12-11 | 2.3 | 0.7 | 2.15 | 3.14 | 5 | 366140 | 0.173 | 42.91 | 3 | success |
| #1383 | stock-transfers | 2026-12-12 | 2.3 | 9.5 | 2.18 | 17.45 | 4 | 369380 | 0.338 | 44.21 | 2 | success |
| #1387 | content | 2026-12-12 | 2.3 | 0.5 | 2.53 | 15.41 | 1 | 609916 | 0.875 | 31.17 | 2 | success |
| #1390 | wishlist | 2026-12-12 | 2.3 | 1.3 | 1.78 | 5.69 | 3 | 193085 | 0.052 | 12.76 | 3 | success |
| #1393 | api-input-contract | 2026-12-12 | 2.3 | 0.3 | 0.67 | 1.2 | 0 | 14468 | 0.142 | 1.42 | 1 | success |
| #1394 | test-stability | 2026-12-12 | 2.3 | 0.4 | 1.47 | 7.68 | 1 | 101937 | 0.139 | 16.38 | 2 | success |
| #1396 | identity-hardening | 2026-12-12 | 2.3 | 0.5 | 1.63 | 3.46 | 2 | 197677 | 0.193 | 25.96 | 2 | success |
| #1398 | ops-guards | 2026-12-13 | 2.3 | 15.8 | 2.01 | 17.84 | 2 | 219716 | 0.346 | 25.24 | 3 | success |
| #1401 | es-index | 2026-12-13 | 2.3 | 14.8 | 2.77 | 21.49 | 4 | 299552 | 0.075 | 38.86 | 2 | success |
| #1403 | kasa-fixes | 2026-12-13 | 2.3 | 2.0 | 1.67 | 18.59 | 3 | 273915 | 0.158 | 31.41 | 4 | failure |
| #1404 | search-completeness | 2026-12-13 | 2.3 | 1.5 | 2.95 | 79.06 | 6 | 676053 | 0.457 | 58.39 | 3 | success |
| #1405 | admin-inventory-paces | 2026-12-13 | 2.3 | 2.2 | 1.89 | 2.35 | 2 | 248239 | 0.33 | 26.31 | 4 | success |
| #1406 | admin-categories-paces | 2026-12-13 | 2.3 | 1.1 | 1.22 | 2.05 | 3 | 191530 | 0.053 | 21.23 | 2 | success |
| #1407 | admin-reviews-paces | 2026-12-13 | 2.3 | 0.6 | 0.87 | 1.56 | 2 | 128847 | 0.083 | 17.0 | 1 | success |
| #1409 | admin-shell-paces | 2026-12-13 | 2.3 | 1.7 | 3.96 | 8.17 | 4 | 359865 | 0.348 | 39.73 | 4 | success |
| #1424 | staff-profile | 2026-12-13 | 2.4 | 2.1 | 3.42 | 3.65 | 4 | 333407 | 0.108 | 38.03 | 5 | success |
| #1425 | admin-products-paces | 2026-12-13 | 2.3 | 1.4 | 3.01 | 6.75 | 6 | 594575 | 0.356 | 57.4 | 4 | success |
| #1426 | cluster-isolation | 2026-12-13 | 2.4 | 0.8 | 4.81 | 5.43 | 3 | 445431 | 0.489 | 37.01 | 1 | success |
| #1431 | promotions-2 | 2026-12-13 | 2.3 | 2.7 | 5.35 | 8.15 | 11 | 1148622 | 0.45 | 108.42 | 2 | success |
| #1442 | orders-admin | 2026-12-14 | 2.4 | 6.2 | 3.18 | 19.43 | 9 | 664693 | 0.278 | 67.77 | 3 | success |
| #1443 | invoices-admin | 2026-12-15 | 2.4 | 14.1 | 1.57 | 24.87 | 5 | 384157 | 0.285 | 41.09 | 2 | success |
| #1444 | post-sale-admin | 2026-12-15 | 2.4 | 1.5 | 2.45 | 4.74 | 9 | 609112 | 0.175 | 63.29 | 3 | success |
| #1445 | delivery-admin | 2026-12-15 | 2.4 | 1.4 | 1.08 | 5.28 | 2 | 135641 | 0.184 | 18.53 | 1 | success |
| #1446 | customers-admin | 2026-12-15 | 2.4 | 3.2 | 1.33 | 8.66 | 4 | 292605 | 0.179 | 37.16 | 2 | success |
| #1447 | marketing-admin | 2026-12-15 | 2.4 | 1.1 | 1.17 | 5.55 | 3 | 205079 | 0.167 | 20.19 | 2 | success |
| #1448 | settings-admin | 2026-12-15 | 2.4 | 0.7 | 1.46 | 1.89 | 2 | 143623 | 0.103 | 12.04 | 2 | success |
| #1449 | admin-transfers | 2026-12-15 | 2.4 | 0.9 | 1.34 | 3.05 | 3 | 293596 | 0.274 | 29.61 | 2 | success |
| #1450 | staff-rbac | 2026-12-15 | 2.4 | 1.6 | 4.4 | 4.96 | 13 | 1035770 | 0.208 | 104.5 | 3 | success |
| #1458 | order-edit | 2026-12-16 | 2.4 | 1.0 | 1.84 | 2.21 | 5 | 324098 | 0.218 | 37.19 | 3 | success |
| #1469 | staff-admin | 2026-12-16 | 2.4 | 2.7 | 2.22 | 8.56 | 7 | 442764 | 0.142 | 49.39 | 4 | failure |
| #1472 | audit-log | 2026-12-16 | 2.4 | 1.9 | 2.36 | 5.0 | 7 | 592420 | 0.34 | 57.97 | 3 | failure |
| #1495 | closure | 2026-12-17 | 2.4 | 8.2 | 0.83 | 8.89 | 1 | 83322 | 0.054 | 12.06 | 1 | success |
| #1508 | security-final | 2026-12-17 | 2.4 | 0.5 | 1.23 | 2.44 | 4 | 239016 | 0.223 | 37.55 | 2 | success |
| #1518 | ux-final | 2026-12-17 | 2.4 | 4.3 | 2.1 | 6.0 | 5 | 293264 | 0.176 | 41.86 | 4 | success |
| #1519 | security-final-2 | 2026-12-17 | 2.4 | 1.8 | 0.89 | 4.39 | 2 | 148544 | 0.274 | 26.81 | 2 | success |
| #1521 | qa-final | 2026-12-17 | 2.4 | 0.2 | 0.62 | 1.1 | 1 | 73300 | 0.049 | 4.87 | 2 | success |
| #1524 | ash-v2-5 | 2026-12-17 | 2.4 | 2.9 | 1.8 | 14.79 | 5 | 361250 | 0.089 | 47.71 | 3 | success |
| #1531 | indexing-24-workers | 2026-12-18 | – | 0.2 | – | – | – | – | – | – | 1 | success |
| #1533 | generate-scales-indexing | 2026-12-18 | 2.5 | 0.1 | 1.3 | 5.36 | 0 | 50892 | 0.0 | 4.39 | 1 | success |
| #1535 | demo-traffic | 2026-12-19 | 2.5 | 16.1 | 2.59 | 18.42 | 5 | 416601 | 0.183 | 47.18 | 5 | success |
| #1539 | indexing-performance | 2026-12-19 | 2.5 | 0.9 | 1.06 | 2.36 | 2 | 146253 | 0.13 | 17.4 | 2 | success |
| #1540 | observability-autofix | 2026-12-22 | 2.5 | 74.4 | 1.96 | 10.78 | 4 | 348508 | 0.155 | 37.65 | 2 | success |
| #1544 | postgres-performance | 2026-12-20 | 2.5 | 0.6 | 2.04 | 11.6 | 4 | 321841 | 0.273 | 34.98 | 3 | success |
| #1545 | es-tuning | 2026-12-20 | 2.5 | 0.5 | 4.86 | 36.19 | 5 | 365370 | 0.038 | 34.64 | 1 | success |
| #1563 | openapi-spec-first | 2026-12-20 | 2.5 | 2.9 | 1.31 | 4.34 | 2 | 276574 | 0.299 | 31.61 | 2 | success |
| #1615 | ash-gaps | 2026-12-22 | 2.5 | 0.1 | 1.81 | 21.34 | 2 | 207254 | 0.173 | 24.22 | 1 | success |
| #1616 | backlog-zero | 2026-12-22 | 2.5 | 0.1 | 0.64 | 1.1 | 1 | 101989 | 0.12 | 13.61 | 1 | success |

`–`: no session file for the epic, or no `quick` run in the workflow history (it starts on 2026-12-09).

## Review findings per epic

Tallied by hand (by a Sonnet subagent, spot-checked by the authoring session) from the PR descriptions, read through
`github_trust.py prs --json number,headRefName,body`. Only the standard `/code-review` of the whole epic counts here:
not reviews of the fix diff, not the `verifier`, not the owner's or external reviews. `–` means the description gives
no unambiguous number. The phrase column quotes the description it was taken from.

Summary: a review is described in 56 of 58 PRs (none in #1531 and #1533). 45 PRs state a count: 228 findings,
median 6 per PR; 4 PRs report zero. In the 37 PRs that state all three numbers, 154 of 201 findings were fixed before
merge and 47 were left, each rejected with a reason or kept with the owner's consent. The review ran at `high` in 7
PRs; the `verifier` ran in 24. Owner's or external reviews with an explicit count: 10 PRs, at least 43 further
findings.

| PR | Epic | Level | Findings | Fixed | Left (reason or owner consent) | `verifier` | Phrase in the PR description |
|---|---|---|---|---|---|---|---|
| #1270 | warehouses | high | 7 | 3 | 4 | yes | poprawione: … bez zmiany: trzy uwagi … odłożona: jedna uwaga |
| #1301 | admin-totp | not stated | – | – | – | yes | znaleziska naprawione w epiku (m.in. konto serwisowe |
| #1306 | invoicing | not stated | 5 | 5 | – | yes | Potwierdzone i naprawione: korekta do zera na nabywcę ostatniej korekty danych |
| #1346 | storefront-urls | medium | 3 | 3 | 0 | no | dał 3 znaleziska, wszystkie poprawione |
| #1367 | store-design-1 | medium | 5 | 5 | 0 | no | 2 istotne … i 3 drobne … Wszystkie poprawione |
| #1369 | api-input-contract-3 | high | 8 | – | – | yes | 1 ważne + 7 drobnych |
| #1370 | post-sale | high | – | – | – | yes |  |
| #1377 | store-design-2 | medium | – | – | – | no |  |
| #1378 | sales-reports | medium | 3 | 2 | 1 | no | Trzy znaleziska |
| #1379 | post-sale-store | medium | 6 | 6 | 0 | yes | 6 znalezisk. Wszystkie zweryfikowane i naprawione |
| #1380 | reviews | medium | 6 | 4 | 2 | yes | 6 znalezisk, 4 naprawione |
| #1382 | checkout-delivery | medium | 9 | 9 | 0 | yes | 2 ważne znaleziska i 7 drobnych |
| #1383 | stock-transfers | medium | 9 | 6 | 3 | yes | Poprawione znaleziska: … Dwa znaleziska opisałem … Odrzucone znalezisko |
| #1387 | content | medium | 6 | 6 | 0 | yes | 6 uwag, wszystkie naprawione |
| #1390 | wishlist | medium | 6 | 4 | 2 | no | Naprawione: … Świadomie pominięte: przepustowość … mignięcie serca |
| #1393 | api-input-contract | medium | 0 | – | – | no | bez potwierdzonych błędów |
| #1394 | test-stability | medium | 5 | 3 | 2 | no | 5 znalezisk |
| #1396 | identity-hardening | medium | – | – | – | yes |  |
| #1398 | ops-guards | medium | 7 | 5 | 2 | no | dał 7 znalezisk |
| #1401 | es-index | medium | 5 | 3 | 2 | no | Poprawione w tej zmianie: … Bez zmian w kodzie |
| #1403 | kasa-fixes | medium | – | – | – | yes |  |
| #1404 | search-completeness | medium | 7 | 7 | 0 | no | Zgłosił 7 znalezisk |
| #1405 | admin-inventory-paces | medium | 7 | 7 | 0 | no | Wszystkie 7 uwag poprawiłem |
| #1406 | admin-categories-paces | medium | 5 | 5 | 0 | no | 5 uwag drobnych, wszystkie naprawione |
| #1407 | admin-reviews-paces | medium | – | – | 3 | no |  |
| #1409 | admin-shell-paces | medium | 5 | 4 | 1 | no | dał 5 drobnych uwag |
| #1424 | staff-profile | medium | 10 | 8 | 2 | no | 10 znalezisk |
| #1425 | admin-products-paces | medium | 7 | 7 | 0 | no | 7 potwierdzonych znalezisk, wszystkie poprawione |
| #1426 | cluster-isolation | high | 6 | 4 | 2 | no | Sześć znalezisk |
| #1431 | promotions-2 | high | – | – | – | yes |  |
| #1442 | orders-admin | medium | 7 | 5 | 2 | yes | 1. Brak indeksu … 7. Kafle mogą być nieaktualne |
| #1443 | invoices-admin | medium | – | – | – | no |  |
| #1444 | post-sale-admin | medium | 4 | 3 | 1 | yes | 4 znaleziska |
| #1445 | delivery-admin | medium | 3 | 2 | 1 | no | Dwa nieaktualne komentarze poprawione … Bez zmian zostaje helper E2E |
| #1446 | customers-admin | medium | 7 | 4 | 3 | no | Naprawione: kolejność importów, … Bez zmian z powodem: test planu |
| #1447 | marketing-admin | medium | 4 | 3 | 1 | no | 4 uwagi drobne. Naprawione 3 |
| #1448 | settings-admin | medium | 4 | 1 | – | no | 1 błąd (e2e outbox, poprawiony) i 3 uwagi |
| #1449 | admin-transfers | medium | 10 | – | – | yes | 10 uwag, wszystkie drobne |
| #1450 | staff-rbac | high | – | – | – | yes |  |
| #1458 | order-edit | medium | 6 | 3 | 3 | yes | 6 uwag `nit` |
| #1469 | staff-admin | medium | – | – | – | yes |  |
| #1472 | audit-log | medium | 6 | 5 | 1 | yes | Dał 6 znalezisk |
| #1495 | closure | medium | 2 | 0 | 2 | no | zgłosił dwa nity, oba niepotwierdzone |
| #1508 | security-final | medium | 6 | 5 | 1 | yes | 6 uwag |
| #1518 | ux-final | medium | 9 | 7 | 2 | no | Poprawione: … Zostawione z powodem |
| #1519 | security-final-2 | medium | 6 | 3 | 3 | yes | 6 znalezisk |
| #1521 | qa-final | medium | 0 | – | – | no | bez potwierdzonego błędu |
| #1524 | ash-v2-5 | medium | 8 | 4 | 4 | no | 8 znalezisk |
| #1531 | indexing-24-workers | no review described | – | – | – | no |  |
| #1533 | generate-scales-indexing | no review described | – | – | – | no |  |
| #1535 | demo-traffic | medium | – | – | – | yes |  |
| #1539 | indexing-performance | medium | 1 | 1 | 0 | no | zgłosił jedno znalezisko, potwierdzone i naprawione |
| #1540 | observability-autofix | medium | 5 | 5 | 0 | no | dał 5 znalezisk. Wszystkie potwierdzone i naprawione |
| #1544 | postgres-performance | high | 0 | – | – | yes | brak znalezisk |
| #1545 | es-tuning | medium | 1 | 1 | 0 | no | jedno potwierdzone znalezisko … Naprawione |
| #1563 | openapi-spec-first | medium | 1 | 1 | 0 | no | jedno potwierdzone znalezisko |
| #1615 | ash-gaps | medium | 1 | 1 | 0 | no | jedno znalezisko … Naprawione |
| #1616 | backlog-zero | medium | 0 | – | – | no | brak potwierdzonych znalezisk |
