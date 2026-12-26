# Shop ("Worf")

A sports and outdoor e-commerce platform in one monorepo: a Symfony API, a Next.js storefront and a Vue admin panel,
deployed to a single-node Kubernetes cluster with a catalog of about 10 million products. It is a **demo**, not a real
shop: payments, shipping and order e-mails are simulated. It exists to show two things:

1. a system built the way production systems are built: domain model, consistency under concurrency, caching, search,
   observability, CI/CD, load testing at scale;
2. a repeatable way of building software with AI agents. Most of the code is written by Claude Code agents working
   from specifications, project rules, an independent review and CI. The agent setup lives in this repository and is
   as much a deliverable as the code ([how it works](#how-ai-agents-build-this-project),
   [case study with numbers](docs/ash-case-study.md)).

**Live demo:** [store.worf.pl](https://store.worf.pl) (the admin panel is not public).
[Po polsku](#po-polsku) · [Running locally](#quick-start)

| Storefront | Admin panel |
|---|---|
| ![Storefront home page](docs/assets/store-home.jpg) | ![Admin panel: product list](docs/assets/admin-products.jpg) |
| ![Category listing with facets over 2 million products](docs/assets/store-category.jpg) | Storefront screenshots come from the live demo, the admin panel from a local stack with demo data. |

The admin panel is not public, so here are its main screens (a local stack with the generated demo data, profile
`small`: 2,000 products, 5,000 orders):

| | | |
|---|---|---|
| [![Admin panel: dashboard](docs/assets/admin-dashboard.jpg)](docs/assets/admin-dashboard.jpg) Dashboard | [![Admin panel: order list](docs/assets/admin-orders.jpg)](docs/assets/admin-orders.jpg) Orders | [![Admin panel: order details](docs/assets/admin-order.jpg)](docs/assets/admin-order.jpg) Order details |
| [![Admin panel: stock levels](docs/assets/admin-inventory.jpg)](docs/assets/admin-inventory.jpg) Stock across warehouses | [![Admin panel: sales report](docs/assets/admin-sales-report.jpg)](docs/assets/admin-sales-report.jpg) Sales report | [![Admin panel: roles and permissions](docs/assets/admin-roles.jpg)](docs/assets/admin-roles.jpg) Staff roles and permissions |

## What is inside

| Part | Technology | Notes |
|---|---|---|
| [`apps/api`](apps/api) | PHP 8.5, Symfony 8, Doctrine, PostgreSQL, FrankenPHP (worker mode) | DDD and hexagonal architecture, 13 bounded contexts (catalog, pricing, inventory, cart, ordering, payment, delivery, invoicing, …) communicating through domain events and explicit ports, boundaries enforced by Deptrac; transactional outbox to RabbitMQ; hand-written OpenAPI contracts |
| [`apps/store`](apps/store) | Next.js (App Router), React, TypeScript, Tailwind CSS 4, shadcn/ui | server-rendered catalog for SEO, BFF route handlers for cart, checkout and login (OIDC, server-side session in Redis), WCAG 2.2 AA |
| [`apps/admin`](apps/admin) | Vue 3, Vite, TypeScript, Pinia, Tailwind CSS 4, shadcn-vue | back office: catalog, stock across warehouses, orders and returns, invoices, promotions, staff roles with TOTP, audit log |
| [`infra`](infra) | Docker Compose | the whole stack runs locally in containers, nothing installed on the host |
| [`infra/k8s`](infra/k8s) | k3s, Helm chart, Argo CD, Sealed Secrets | the demo server; the chart mirrors Compose |
| [`e2e`](e2e), [`load`](load) | Playwright, Lighthouse CI, k6 | end-to-end tests and load tests against production images |

842 PHPUnit test files, 332 Vitest files and 47 Playwright specs (`git ls-files`, 2026-12-23); one full CI run
executes 15,269 PHPUnit, 6,676 Vitest and 153 Playwright tests.

## Architecture

```mermaid
flowchart TB
    user([Customer]) --> cf[Cloudflare]
    staff([Staff]) --> cf
    cf --> traefik[Traefik ingress]

    subgraph k3s["k3s single node (Helm chart, Argo CD)"]
        traefik --> varnish[Varnish<br/>HTML and catalog cache, xkey purge]
        varnish --> store[Storefront<br/>Next.js SSR]
        traefik --> checkout[store-checkout<br/>Next.js BFF: cart, checkout, login]
        traefik --> admin[Admin panel<br/>Vue SPA on nginx]
        store -->|catalog reads| varnish
        checkout --> api
        admin --> api
        varnish --> api[API<br/>Symfony, DDD/hexagonal]
        api --> pg[(PostgreSQL<br/>source of truth)]
        api --> es[(Elasticsearch<br/>read model, 4 shards)]
        api --> redis[(Redis<br/>sessions, rate limits)]
        api -->|transactional outbox| mq[[RabbitMQ]]
        mq --> workers[Messenger workers<br/>indexing, e-mails, payments,<br/>scheduled jobs, cache purge]
        workers --> es
        workers --> varnish
        api --> garage[(Garage S3<br/>private originals)]
        imgproxy[imgproxy<br/>signed URLs] --> garage
        traefik --> imgproxy
        keycloak[Keycloak<br/>realms: shop, backoffice]
    end

    checkout -.->|OIDC| keycloak
    admin -.->|OIDC + TOTP| keycloak
    api -.->|JWT validation| keycloak

    gh[GitHub Actions] -->|images by digest| ghcr[(GHCR)]
    gh -->|deploy-images branch| argo[Argo CD]
    argo --> k3s
    k3s -.-> sentry[Sentry<br/>errors, traces]
    k3s -.-> grafana[Grafana Cloud<br/>metrics, logs, alerts via Alloy]
```

Key decisions, each with its reasoning in [`docs/adr/`](docs/adr):

- PostgreSQL is the only source of truth; Elasticsearch is a read model rebuilt from it and updated through domain
  events ([vision](docs/vision.md)).
- Storefront HTML is cached only in Varnish, invalidated precisely by tags
  ([storefront framework](docs/adr/storefront-framework.md)).
- Concurrency: optimistic locking for edits from a view, short row locks in id order for stock operations
  ([persistence model](docs/adr/persistence-model.md)).
- One server, k3s and GitOps instead of managed services ([k3s and Argo CD](docs/adr/k3s-argo-cd.md),
  [observability](docs/adr/observability.md)).
- Under overload the API refuses search requests at once (`503`) instead of queueing them
  ([overload protection](docs/features/overload-protection/spec.md)).

## Scale and performance, honestly

The demo server is one VPS with 8 shared vCPUs and 32 GB RAM, running everything above on one k3s node with the
`server` data profile: 10 million products, about 40 million search index documents. Load is generated with k6 at two
target levels; the **basic level** is 50 page views/s, 15 uncached API listings/s, 5 orders/s and 50 price or stock
updates/s at the same time, for 30 minutes, with per-path latency thresholds
([requirements](docs/features/performance-program/spec.md)).

**The basic level is not met on this server.** The performance program ended on 2026-12-23 without meeting it.
The requirements were not lowered; the state of each one and the infrastructure limits are in the
[program result](docs/features/performance-program/spec.md#wynik-programu). What was measured:

| Measurement | Result | Source |
|---|---|---|
| Stable capacity of the current release (`19d36a196`, search index on 4 shards), all scenarios at once | 30% of the basic level (3 of 3 runs pass, node 47% busy); 40% only on a quiet host, and it fails as soon as host steal rises | [perf-root-cause-2026-12-22](docs/reports/perf-root-cause-2026-12-22.md), §9.3, §10 |
| 60% of the basic level | fails on the current release (node 77–91% busy; 2.5% browse errors in the final-window run Q06-1); one run of the previous release passed on a very quiet host (node 53% busy) | perf-root-cause, §9.3, §10 |
| 1 vs 4 index shards on one release, one window | 1 shard saves 0.4–0.6 Elasticsearch cores, but node CPU is equal and pages are slower; the index stays on 4 shards | perf-root-cause, §10 |
| All scenarios at 40% of the basic level, 30 min (daytime, previous release) | 0 errors, 42% idle CPU; two latency thresholds missed: filtered search p95 613 ms (limit 500), product page median 97 ms (limit 80) | [perf-final-2026-12-21](docs/reports/perf-final-2026-12-21.md), §3.6 |
| Full basic level | node saturated (about 7 of 8 vCPUs); 0.4–11.5% of catalog reads refused with `503` depending on the run | both reports |
| 50 catalog updates/s alone | pass; cost about 1 CPU core (21 ms CPU per write) | perf-final, §3.4–3.5 |
| Optimisation session 2026-12-20/21 | CPU per page view down from 129 to 86 ms | perf-final, §3.1 |

The root-cause audit explains why: facet aggregations over broad search phrases cost 250–900 ms even on an idle node,
most catalog reads miss the cache because of the 10-million-product long tail, server-side rendering costs 42–45 ms CPU per
rendered page under load (63 ms if every page missed the cache), and noisy neighbours on the shared host change the cost of
the same work by 25–40% within one night. The measurements describe this server and this data, not the target scale
of 60,000 concurrent users from the [vision](docs/vision.md). Every measurement is an immutable report in
[`docs/reports/`](docs/reports/README.md).

## How AI agents build this project

The process is called ASH ("Agentic Software House"). It is plain Claude Code configuration, with no custom
orchestrator: [decision record](docs/adr/agentic-software-house.md), [case study with numbers](docs/ash-case-study.md).
In 58 days: 957 commits, 1,188 pull requests opened and 1,112 merged, 49 production deploys (47 promotions, 2
hotfixes). 58 epics went into `develop` as one PR each, with a median per epic of 1.9 h of agent activity and $35 at
API list prices (not the bill); their independent reviews reported 228 findings in 45 PRs, and in the PRs that give
the full split 154 of 201 were fixed before merge. All priced sessions came to $9,636 at API list prices.
Replayed on 25 cases from the repository's history, `/code-review` caught about a third of the known bugs (8 of 25
findings; 4 of 6 bugs that had escaped past merge) and raised 0.9 important comments per review of a healthy PR, almost
all not worth raising ([evaluation](docs/reports/review-eval-2026-12-23.md)).

- **Rules in the repo.** The root [`CLAUDE.md`](CLAUDE.md) holds universal working rules and project rules; every app
  and area has its own `CLAUDE.md` with what the code does not show.
- **Skills** ([`.claude/skills/`](.claude/skills)): 16 packages of project knowledge loaded before work in their area,
  e.g. `search`, `persistence`, `messaging`, `security`, `perf`, `qa`, `store-caching`, `night`.
- **Subagents** ([`.claude/agents/`](.claude/agents)): `implementer` (Sonnet) for routine, well-scoped work checked by
  the delegating session, and `verifier` (Sonnet) for independent QA on a running stack when a change touches money,
  orders, stock, permissions, concurrency or data.
- **Specification first.** A feature has one spec in [`docs/features/`](docs/features); decisions from the
  conversation go there or into the PR description.
- **One epic, one PR.** Implementation first, then the full test suite and `make check` once, then one
  `/code-review` of the whole epic by a subagent in a fresh context that gets only the diff range and the effort level,
  not the author's reasoning. Confirmed findings are fixed across the whole class of the bug (`git grep`), not only at
  the reported spot.
- **"Red and skipped" first.** Every PR description starts with failing tests, red checks and confirmed findings left
  unfixed; each one blocks the merge until the owner accepts it.
- **CI and rulesets.** A fast `quick` check gates PRs to `develop`; the full pipeline (static analysis, all tests,
  E2E on a full stack, k3d smoke test of production images) gates `main`, and a merge to `main` deploys. GitHub
  rulesets ([`tools/rulesets/`](tools/rulesets)) forbid force-pushes and merges without required checks; agents never
  use the admin bypass, also enforced by a `deny` rule in [`.claude/settings.json`](.claude/settings.json).
- **Content provenance gate.** The repository is public, so issue and PR text is untrusted input.
  [`tools/agent-security/github_trust.py`](tools/agent-security) is the only path from GitHub to an agent: content
  from authors without write access is reduced to number, author and link, and any API error fails closed
  ([threat model](docs/adr/agent-security.md)).
- **Hooks**, only two: a `SessionStart` hook fast-forwards the main checkout so every session reads current rules, and
  a `PreToolUse` hook on session archiving refuses while the session's Docker stack is running and asks the owner about any other loose end (open PR, uncommitted files).
- **Model and effort per task.** Each session picks its model and effort at the start and says why in its first
  message: `medium` by default, `high` for guarantees, concurrency or diagnosis without a known cause; routine work
  goes to Sonnet.
- **Owner keeps the hard decisions.** Agents ask only about product, architecture and scope; merge and deploy stay
  with the owner, except an explicit night mode (23:00–10:00) in which a session may merge and deploy its own work
  within listed limits ([spec](docs/features/night-mode/spec.md)).
- **Telemetry.** Claude Code sends OpenTelemetry metrics (no prompts or code) to a local Prometheus, Loki and Grafana
  stack; sessions are attributed to epics by git branch, so cost, time and context compactions are visible per epic
  ([spec](docs/features/telemetry/spec.md)). Agents read the same numbers through a read-only MCP server,
  [`ash-metrics`](tools/ash-mcp), built on the official Python SDK in a pinned, unprivileged container: epics with
  time, tokens per model and subagent share, priced cost, and a comparison of ASH versions
  ([spec](docs/features/ash-mcp/spec.md)).

## Documentation

- [Vision](docs/vision.md): goals, architecture, domain rules, non-functional requirements.
- [Architecture decisions](docs/adr): framework, persistence, Kubernetes, observability, UI references, agents.
- [Feature specifications](docs/features): one per feature, describing current behaviour.
- [Reports](docs/reports/README.md): immutable measurement and audit reports.
- [Technology and profiling map](docs/stack.md), [server and deployment](infra/k8s/README.md).

## Quick start

Requirements: Docker with Compose (at least 5 GB of memory for Docker, 7 GB recommended), `make` and `openssl`. PHP
and Node run only in containers.

```bash
make up     # builds images, generates local secrets into .env.local, waits until services are healthy
make seed   # loads demo categories and products with images
make down   # stops the stack, data stays in volumes
```

Storefront at http://localhost:3000, admin panel at http://localhost:5173. Demo accounts, ports, several stacks side
by side, tests and all `make` targets: [`docs/development.md`](docs/development.md). In the final audit a clean
start took 15 s to clone, 47 s for `make up` with images already in the build cache and 21 s to seed
([report](docs/reports/final-audit-2026-12-23.md)).

## Copyright

Copyright (c) 2026 Piotr Pluta. **All rights reserved.** The repository is public for viewing; it is not open source and
no licence to use, copy, modify or distribute it is granted ([`LICENSE`](LICENSE)). Third-party components keep their own
licences ([admin](apps/admin/THIRD_PARTY_NOTICES.md), [store](apps/store/THIRD_PARTY_NOTICES.md)).

## Po polsku

Shop („Worf”) to demonstracyjna platforma e-commerce z branży sport i outdoor: API w Symfony (DDD, architektura
heksagonalna), sklep w Next.js i panel w Vue, wdrożone na jednowęzłowym k3s z katalogiem ok. 10 mln produktów.
Publiczne demo: [store.worf.pl](https://store.worf.pl). Płatności, wysyłka i poczta zamówień są symulowane.

Większość kodu piszą agenci Claude Code według specyfikacji, zasad w `CLAUDE.md`, niezależnego przeglądu i CI; opis
procesu jest wyżej („How AI agents build this project”), decyzja w
[`docs/adr/agentic-software-house.md`](docs/adr/agentic-software-house.md), liczby w
[`docs/ash-case-study.md`](docs/ash-case-study.md). Wydajność opisują uczciwie raporty w `docs/reports/`: na
serwerze 8 vCPU poziom podstawowy celów nie jest spełniony, a audyt przyczyn wyjaśnia dlaczego. Dokumentacja projektu
jest po polsku; uruchomienie lokalne: [`docs/development.md`](docs/development.md).

Wszelkie prawa zastrzeżone: repozytorium jest publiczne do wglądu, bez licencji open source ([`LICENSE`](LICENSE)).
Komponenty zewnętrzne zachowują własne licencje.
