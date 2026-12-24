# OPS-GUARDS: bezpieczniki operacyjne i sygnały bezpieczeństwa

Issues: #775 (pozycje #695, #696, #697, #560, #298, #558)

**Cel:** awaria albo nadużycie nie zatrzymuje sklepu po cichu: wywołania mają limity, zawieszony proces API albo sklepu
jest restartowany, a awarię widać w istniejących narzędziach (Grafana Cloud, Sentry). Projekt demo: tylko natywne
mechanizmy i istniejące komponenty, bez nowych usług, dashboardów i procedur.

**Źródła:** `docs/reports/app-audit-2026-11-18.md` (OPS-GUARDS, APP-OBSERVABILITY, PITR),
audyt wydajności z 2026-11-18 (R2, R8; tylko w historii gita, commit `b09594351`),
`docs/reports/security-audit-2026-11-18.md` (SA-19, SA-39).

**Stan:** zaimplementowane według decyzji właściciela z 2026-12-12 (D1–D19); D18 czeka na nowy serwer (runbook).

## Decyzje

| # | Pozycja | Decyzja |
|---|---|---|
| D1 | PostgreSQL | istniejące limity czasu (`docs/features/runtime-config/spec.md`) bez zmian. Natywny log wolnych zapytań: `log_min_duration_statement = 500ms`, `log_parameter_max_length = 0` (bez wartości parametrów zapytań przygotowanych) w `infra/postgres/postgresql.conf` (compose i chart). Alloy maskuje cały tekst zapytania protokołu prostego (psql: wartości mogą być liczbami) i literały w tekście zapytania przygotowanego (`'…'`, `E'…'`, `$$…$$`) |
| D2 | Redis | 512 MB i `noeviction` bez zmian; alert `RedisMemoryHigh` (warning) przy zajętości > 80% przez 10 min |
| D3 | Varnish | istniejący `grace` bez zmian |
| D4 | Migracje | alert `MigrationJobFailed` (critical) po ostatecznym niepowodzeniu Joba `migrate` (warunek `Failed`, po `backoffLimit`) |
| D5 | API 5xx | alert `ApiErrorRate` (critical): > 5% odpowiedzi 5xx API przez 5 min przy ruchu co najmniej 0,2 żądania/s |
| D6 | 401/403/429 | bez alertów; zostaje metryka Caddy z etykietą `code` |
| D7 | Keycloak | bez alertu nieudanych logowań i bez zmian monitoringu |
| D8 | Zwroty płatności | poza zakresem |
| D9 | BFF sklepu | limit 15 s na żądanie do API przez `API_INTERNAL_URL`, odczyty katalogu dalej 5 s; po przekroczeniu 503 (front pokazuje istniejący polski komunikat błędu); bez ponowień i nowych mechanizmów idempotencji |
| D10 | Sondy | `startupProbe` i `livenessProbe` dla `api` i sklepu, niezależne od usług zewnętrznych; `admin` i workery bez zmian |
| D11 | Log dostępu | natywny log Caddy w JSON (filtr Caddy usuwa nagłówki z tokenami, ciasteczka i query string); lokalnie wszystkie żądania, do Grafana Cloud tylko status ≥ 400; bez dodatkowego logu limitera w Symfony |
| D12 | Ślad audytowy (SA-20) | poza zakresem; osobny epik AUDIT-LOG (#1395) |
| D13 | Maskowanie | reguła `Failing row contains (…)` do ostatniego nawiasu w wierszu (#558) i cały query string w logach; korpus testu uzupełniony |
| D14 | Sentry | paczki map źródeł sklepu i panelu skojarzone z SHA commita (#696), dopasowanie dalej po Debug ID |
| D15 | Composer | wspólny wolumen `shop-composer-cache` (cache Composera) dla lokalnych stosów; `vendor` dalej osobny (#298) |
| D16 | Tunel Sentry | pominięty, #695 zamknięte; utrata zdarzeń przeglądarek z blokerem opisana w `docs/features/sentry/spec.md` |
| D17 | PITR i kopie | pominięte (demo, `docs/vision.md`) |
| D18 | Test syntetyczny | Grafana Cloud Synthetic Monitoring: sklep i `/health` API co 5 min z jednej lokalizacji UE, alert po dwóch kolejnych porażkach; konfiguracja po uruchomieniu nowego serwera, teraz tylko runbook |
| D19 | Nieaktualne | R15 (`reconcile-tax`, komenda usunięta w #1327) poza zakresem; #697 (krok 6 sekcji 9 runbooka przy nowym serwerze) i #560 (hipotezy UI sprzed przebudowy wyglądu) zamknięte |

## Wymagania i sprawdzenie

| Wymaganie | Gdzie | Sprawdzenie |
|---|---|---|
| Zapytanie dłuższe niż 500 ms jest w logu Postgresa, bez wartości parametrów i bez literałów w Grafana Cloud | `infra/postgres/postgresql.conf`, `monitoring.yaml` | `make postgres-config-test` (wolne zapytanie przygotowane z parametrem), wiersz w korpusie maskowania |
| Alerty D2, D4, D5 odpalają powyżej progu i milczą poniżej (D5 także przy małym ruchu) | `charts/shop/templates/00-alerts.yaml` | `promtool` (`tests/alerts/alerts.test.yml`) w `make -C infra/k8s check` |
| Wywołanie BFF po 15 s kończy się 503, nigdy 500 | `apps/store/src/api/client.ts` (`BFF_TIMEOUT_MS`), `auth/deps.ts`, `auth/me.ts` | test klienta z wiszącym `fetch` (`TimeoutError`), test trasy koszyka (`TimeoutError` → 503) |
| `api` i sklep mają sondy startup i liveness na ścieżce bez zależności | chart `api.yaml`, `store.yaml` | test chartu (`tests/test_workloads.py`) |
| Log dostępu bez `Authorization`, `Cookie`, `Order-Access-Token` i query stringu; do Grafana Cloud tylko ≥ 400 | Caddyfile API, `monitoring.yaml` | wiersze logu Caddy w korpusie maskowania; lokalnie `curl` z nagłówkiem i query |
| Maskowanie `Failing row contains` z nawiasem w wartości i query stringu w logu tras | `monitoring.yaml` | korpus maskowania |
| Wydanie paczek map źródeł równe SHA | `deploy.yml`, Dockerfile i konfiguracja buildu sklepu i panelu | konfiguracja buildu; skojarzenie w Sentry przy pierwszym wdrożeniu |
| Nowy stos instaluje paczki z cache | `infra/docker-compose.yml` | `make up` drugiego stosu |

Liveness API i sklepu jest łagodna (period 30 s, timeout 25 s, 4 porażki, czyli restart po ok. 2 min bez odpowiedzi
w czasie): pod przeciążeniem `/health` odpowiadał do 20 s (`docs/features/overload-protection/spec.md`, E2), a restart
podów pod obciążeniem pogorszyłby awarię. `startupProbe` (period 5 s, 60 porażek) daje 5 min na start. Sklep: sondy na
`/favicon.ico`. Wszystkie sondy API (readiness, startup, liveness) idą na osobny serwer Caddy `probes` (port 8081, tylko
`/health`, te same workery PHP): ich żądania nie wchodzą do metryk serwera `srv0` ani do logu dostępu. `ApiErrorRate`
liczy tylko `srv0` i jeden handler (`vars`), bo Caddy liczy żądanie raz na każdy handler, przez który przechodzi.

Zapis przerwany limitem BFF mógł się wykonać w API. Istniejące zabezpieczenia: kasa traktuje 503 jako niepewny wynik
i ponawia zamówienie z tym samym `Idempotency-Key` (`src/checkout/pending-order.ts`), start płatności idzie tym samym
kluczem, a zmiana ilości i usunięcie pozycji koszyka ustawiają stan (ponowienie daje ten sam koszyk). Dodanie do koszyka
zwiększa ilość (`Cart::add()`), więc nie jest idempotentne: przy niepewnym wyniku sklep prosi o sprawdzenie koszyka przed
ponowieniem. Nic nie ponawia się samo.
