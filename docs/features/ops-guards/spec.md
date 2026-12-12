# OPS-GUARDS: bezpieczniki operacyjne i sygnały bezpieczeństwa

Issues: #775 (pozycje #695, #696, #697, #560, #298, #558)

**Cel:** awaria albo nadużycie nie zatrzymuje sklepu po cichu: zapytania i wywołania mają limity, zawieszony proces
jest restartowany, a incydent widać w istniejących narzędziach (Grafana Cloud, Sentry).

**Źródła:** `docs/reports/app-audit-2026-11-18.md` (OPS-GUARDS, APP-OBSERVABILITY, PITR, R15),
`docs/reports/performance-audit-2026-11-18.md` (R2, R8; plik usunięty z drzewa w #1325, czytany z `b09594351`),
`docs/reports/security-audit-2026-11-18.md` (SA-19, SA-20, SA-39).

**Stan:** propozycja zakresu do akceptacji właściciela. Twierdzenia o kodzie dotyczą `develop` `58eac503`.

**Środowisko weryfikacji:** serwer worf.pl nie działa (VPS OVH nieprzedłużony od 2026-12-11), więc nic z tego epiku
nie jest sprawdzane na serwerze. Reguły alertów sprawdza `promtool` (`infra/k8s/tests/alerts/alerts.test.yml`),
maskowanie prawdziwy Alloy (`test_log_masking.py`), chart testy `make -C infra/k8s check` i klaster k3d
(`make -C infra/k8s smoke`), zachowanie aplikacji lokalny stos compose. Działanie w Grafana Cloud sprawdza krok runbooka
przy uruchomieniu nowego serwera.

## Już zrobione (bez pracy w epiku)

| Pozycja | Gdzie | Stan |
|---|---|---|
| `statement_timeout`, `idle_in_transaction_session_timeout`, `lock_timeout` (R2) | `apps/api/config/services.yaml` (`app.database_timeouts`), middleware `Shared\Infrastructure\Persistence\Timeout` | HTTP 3 s / 60 s, trasy długie panelu 90 s, workery 60 s / 60 s, migracje `lock_timeout` 5 s (bez limitu dla `CONCURRENTLY`), konsola 0. Przyjęte 2026-11-27 (`docs/features/runtime-config/spec.md`) |
| Pozostała część R2 (`pg_stat_statements`, `shared_buffers`, `max_connections`, autovacuum) | `infra/postgres/postgresql.conf`, chart | wdrożone w PERF-1 |
| Redis `maxmemory` (R8) | compose `infra/docker-compose.yml:52`, chart `redis.maxmemory` | 512 MB, `noeviction` (świadomie: klucz to sesja albo licznik limitera i nie może zniknąć; test w `infra/k8s/tests/budget.py`). R8 proponował `volatile-*`; zostaje `noeviction`, dochodzi alert (A4) |
| `grace` w Varnishu (R8) | `infra/varnish/default.vcl` | `beresp.grace` 1 h (24 h dla stałych), `req.grace` 2–10 s, stara kopia przy błędzie backendu |
| Limit czasu klienta API dla odczytów katalogu | `apps/store/src/api/client.ts` | `CATALOG_READ_TIMEOUT_MS` 5 s |
| Maskowanie id koszyka gościa, `cartId` i `discountCode` (SA-39) | `infra/k8s/argocd/apps/monitoring.yaml:208-221`, korpus `api.log` | zrobione; zostaje fraza wyszukiwania (M2) |
| Poziom logu wyjątków 4xx (SA-19 p. 5) | `apps/api/config/packages/framework.yaml` (`exceptions`) | `ProblemException` i `TryAgainLater` na `info` |

## Proponuję wyciąć

| Pozycja | Powód |
|---|---|
| PITR (archiwizacja WAL) | zależy od kopii zapasowych, których w projekcie nie ma z decyzji (`docs/vision.md`, „Kopie zapasowe: brak”); #690 zamknięte bez backupu w repo. Wraca razem z decyzją o kopiach |
| `reconcile-tax` jako krok wdrożenia (R15) | komendy już nie ma (#1327); przeliczenie cen biegnie przy zmianie klasy podatkowej |
| #697 limity Grafana Cloud po trialu | wymaga działającego serwera; pokrywa go krok 6 sekcji 9 runbooka przy uruchomieniu nowego serwera. Zamknąć ze wskazaniem runbooka |
| #560 hipotezy `/sweep sentry` | to nie bezpieczniki, tylko hipotezy UI sprzed przebudowy wyglądu (Framo, Paces): kafelki, strona produktu i tabela cen są przepisane. Zamknąć jako nieaktualne; nowe rozbieżności wyłapie QA wyglądu |
| #695 tunel Sentry | rekomendacja: przyjąć utratę zdarzeń przeglądarek z blokerem i opisać to w `docs/features/sentry/spec.md`. Tunel to nowa publiczna trasa przyjmująca dowolne koperty (zalew Sentry, limit, CSP, przejście przez Cloudflare Access panelu) dla demo bez użytkowników; panel w Brave wystarczy wyłączyć Shields dla domeny panelu (instrukcja w runbooku). Zostaje tylko zmiana dokumentacji (G3) |

## Wymagania

### A. Alerty (`infra/k8s/charts/shop/templates/00-alerts.yaml`, test `alerts.test.yml`)

Wszystkie metryki A1–A3 są już na liście dozwolonych w `monitoring.yaml`; A5 i A6 dodają po jednej serii (limit
darmowego planu: 10 tys. serii).

| # | Alert | Wyrażenie (skrót) | Próg | Poziom |
|---|---|---|---|---|
| A1 | `ReleaseJobFailed` | `kube_job_status_condition{namespace="shop",condition="Failed",job_name=~"migrate.*"} == 1` | natychmiast (`for: 0m`) | critical |
| A2 | `ApiErrorRate` | udział `caddy_http_request_duration_seconds_count{code=~"5.."}` w całości, okno 5 min, tylko gdy ruch ≥ 0,2 żądania/s | > 5% przez 10 min | critical |
| A3 | `ApiAuthRefusals` | `rate(...{code=~"401\|403"}[5m])` | > 1/s przez 10 min | warning |
| A3 | `ApiRateLimited` | `rate(...{code="429"}[5m])` | > 0,5/s przez 10 min | warning |
| A4 | `RedisMemoryHigh` | `redis_memory_used_bytes / redis_memory_max_bytes` | > 0,8 przez 10 min | warning |
| A5 | `LoginFailures` | `increase(keycloak_user_events_total{event="login",error!=""}[10m])` per realm | > 30 | warning |
| A6 | `PaymentRefundOverdue` | wiek najstarszej płatności do zwrotu (`refund_required_at`, `refund_completed_at IS NULL`) | > 24 h | warning |

- Progi A2–A5 to kandydaci dla ruchu demo: alarm ma znaczyć nadużycie albo awarię, nie pojedynczy błąd. Test promtool
  ma przypadek poniżej i powyżej progu oraz (A2) przypadek małego ruchu bez alarmu.
- A1: Job `migrate` ma `backoffLimit` 3; alert po ostatecznym niepowodzeniu. Sprawdzenie dodatkowe: w k3d celowo
  zepsuta migracja daje warunek `Failed` (wymaganie audytu „alert po celowo zepsutej migracji”, część klastrowa).
- A5: źródło to natywne metryki zdarzeń Keycloaka 26 (`metrics-enabled`, `event-metrics-user-enabled`,
  zdarzenie `login_error`), scrape portu zarządzania 9000 przez Alloy i wpis w `network-policies.yaml`; dokładne
  nazwy opcji i serii implementacja potwierdza w dokumentacji 26.8 i na lokalnym Keycloaku. Alert z treści logów
  (Loki) odrzucam: DEPLOY-OPS wyłączył alerty z logów.
- A6: zapytanie własne eksportera Postgresa w Alloy (`prometheus.exporter.postgres`, zapytania użytkownika) na
  częściowym indeksie `refund_required_reason IS NOT NULL AND refund_completed_at IS NULL`; roli eksportera
  `SELECT` tylko na potrzebnych kolumnach `payment_payment`. Nie używa `stat_statements`.
- Runbook (`infra/k8s/README.md`, sekcja 9): lista alertów i co robić przy każdym.

### B. Limit czasu wywołań API ze sklepu (`apps/store/src/api/client.ts`, `auth/deps.ts`)

- B1. Klient BFF (`API_INTERNAL_URL`: koszyk, kasa, płatność, konto) dostaje limit 15 s na żądanie; odczyty katalogu
  zostają 5 s. 15 s: kilka instrukcji po 3 s `statement_timeout` z zapasem, poniżej 100 s Cloudflare.
- B2. Przekroczony limit daje w BFF odpowiedź 503 z komunikatem po polsku („Serwer nie odpowiedział na czas. Spróbuj
  ponownie.”) w istniejącym formacie błędów BFF, nigdy 500. Zapis przerwany po stronie sklepu mógł się wykonać w API:
  złożenie zamówienia i start płatności mają już klucz idempotencji, więc ponowienie użytkownika jest bezpieczne;
  zapisy koszyka są idempotentne co do stanu (ustawienie ilości). Implementacja sprawdza to dla każdego zapisu BFF.
- Test: jednostkowy BFF z fałszywym zegarem i wiszącym fetch (jeden wspólny mechanizm klienta, testowany raz).

### C. Sondy liveness i startup (chart; compose dla workerów)

| Workload | Sonda | Wartości |
|---|---|---|
| `api` (i `api-profiler`) | `startupProbe` `GET /health` | period 5 s, failureThreshold 60 (5 min na rozgrzanie) |
| `api` | `livenessProbe` `GET /health` | period 15 s, timeout 10 s, failureThreshold 8 (restart po ok. 2 min bez odpowiedzi) |
| `store`, `store-checkout` | `livenessProbe` `GET /favicon.ico` | period 15 s, timeout 5 s, failureThreshold 8 |
| workery Messengera | `livenessProbe` exec: plik bicia serca młodszy niż próg | period 30 s, failureThreshold 3; próg `workers.<nazwa>.livenessSeconds`, domyślnie 600 s |
| `admin` (nginx) | bez liveness | statyczny serwer, gotowość wystarcza |

- Liveness API jest celowo łagodna: przy zawieszonym Elasticsearchu `/health` odpowiadał do 20 s
  (`docs/features/overload-protection/spec.md`, E2), a restart wszystkich podów pod przeciążeniem pogarsza awarię.
  `/health` nie sprawdza zależności, więc awaria Postgresa czy Redisa nie restartuje API.
- Bicie serca workera: subskrybent `WorkerRunningEvent` Messengera (zdarzenie co obieg pętli, także bezczynnej) zapisuje
  czas do pliku w `/tmp` najwyżej raz na 10 s. Handler dłuższy niż próg restartuje workera: implementacja mierzy
  najdłuższy handler transportów `jobs` i `indexing` (eksport CSV, paczka reindeksu) i ustawia dla nich próg
  z zapasem ×3. Gotowość workera (grep `cmdline`) zostaje. Compose dostaje to samo sprawdzenie w `healthcheck`
  workerów (compose nie restartuje, ale `docker ps` pokazuje `unhealthy`; lokalna weryfikacja).
- Test: chart (`tests/test_workloads.py`: każdy Deployment poza `admin` ma liveness, API i sklep mają startup albo
  `initialDelay` zgodny z gotowością), test jednostkowy subskrybenta, ręcznie w k3d zatrzymany proces workera
  (`kill -STOP`) jest restartowany po progu.

### D. Log dostępu i sygnały bezpieczeństwa (SA-19)

- D1. Log dostępu API w jednym miejscu: dyrektywa `log` Caddy (`apps/api/docker/frankenphp/Caddyfile`) w JSON na
  stdout; filtr usuwa nagłówki `Authorization`, `Cookie`, `Order-Access-Token` i cały query string. Alloy wysyła do
  Grafana Cloud tylko wpisy ze statusem ≥ 400 (`stage.drop` dla 1xx–3xx), więc ruch normalny i testy obciążeniowe nie
  zjadają limitu logów; lokalnie `docker compose logs api` ma wszystkie. Adres klienta w Grafana Cloud zostaje
  zamaskowany istniejącą regułą IPv4/IPv6 (decyzja DEPLOY-OPS); w logu lokalnym jest.
- D2. `RateLimitSubscriber` przy odmowie zapisuje `warning` w kanale `security` (nazwa limitera, trasa, bez adresu
  i identyfikatorów); kanał `security` jest już zawsze zapisywany.
- D3. Liczniki 401, 403 i 429 to istniejąca metryka Caddy z etykietą `code` (bez nowej serii); alerty A3.
- Test: wiersz logu Caddy i odmowy limitera w `tests/log-corpus/api.log` (maskowanie i odrzucanie 2xx), test
  funkcjonalny API dla linii odmowy, lokalnie `curl` z nagłówkiem `Authorization` i query: wpis bez nich.

### E. Ślad audytowy operacji personelu (SA-20) — istotna decyzja architektury

- E1. Tabela tylko dopisywana `backoffice_audit_log`: `id`, `occurred_at`, `staff_id`, `staff_username`, `action`
  (nazwa komendy albo odczytu), `subject_type`, `subject_id`, `payload` (JSONB), `correlation_id`. Indeks
  `(subject_type, subject_id, occurred_at)`.
- E2. Zapis w transakcji komendy przez middleware `command.bus` (po `CorrelationIdMiddleware`, wewnątrz
  `doctrine_transaction`) dla komend oznaczonych atrybutem `#[Audited]`: tworzenie, zmiana i usunięcie promocji, kodu
  rabatowego, kategorii. `payload` to wartości komendy (nowe wartości); poprzednie wartości wynikają z wcześniejszych
  wpisów, bo tworzenie też jest zapisane. Komenda odrzucona nie zostawia wpisu (rollback).
- E3. Wgląd w dane klientów: odczyt karty klienta i szczegółów zamówienia w panelu zapisuje wpis `view` (kto, kogo,
  kiedy) synchronicznie w kontrolerze przez ten sam port; listy bez wpisu (koszt i szum).
- E4. Generator danych demo nie przechodzi przez `command.bus` z atrybutem (implementacja to sprawdza), więc nie
  pisze milionów wpisów.
- E5. Bez endpointu ani ekranu odczytu w tym epiku (odczyt SQL-em); bez osobnej roli bazy bez `UPDATE`/`DELETE`
  (API ma jednego użytkownika bazy; osobna rola to zmiana budżetu połączeń i sekretów). Retencja: bez usuwania.
- Test: integracyjny middleware (wpis w tej samej transakcji, brak wpisu po rollbacku), funkcjonalny dla każdej
  oznaczonej komendy i obu odczytów, test kompletności: każda komenda panelu modułów Pricing (promocje, kody) i
  Catalog (kategorie) ma `#[Audited]`.

### F. Maskowanie logów (#558, SA-39)

- M1 (#558). Reguła `Failing row contains (…)` maskuje do ostatniego `)` w wierszu (`\((.*)\)` zamiast `\(([^)]*)\)`);
  nadmiarowe maskowanie reszty wiersza jest akceptowalne. Korpus: wiersz z issue
  `Failing row contains (1, ul. A (lok. 2), jan@example.com).` i wariant `Key (…)=(…)` z nawiasem w wartości.
- M2 (SA-39, reszta). Query string w `request_uri` logu tras API maskowany w całości (fraza wyszukiwania panelu
  i sklepu, e-mail w filtrze); korpus z prawdziwym wpisem `Matched route`.
- Test: `make -C infra/k8s check` (`test_log_masking.py`).

### G. Drobne pozycje

- G1 (#696). Build obrazu sklepu i panelu dostaje `SENTRY_RELEASE` (SHA z `deploy.yml`) jako argument i przekazuje go
  wtyczce Sentry jako `release.name` (bez tworzenia wydania, dopasowanie dalej po debug ID). Sprawdzenie: test
  konfiguracji buildu; skojarzenie paczek z SHA w Sentry sprawdza pierwsze wdrożenie na nowym serwerze (runbook).
- G2 (#298). Compose: wspólny dla wszystkich stosów wolumen cache Composera (`name: shop-composer-cache`, montowany jako
  `COMPOSER_CACHE_DIR` w `api`). Nowy stos z niezmienionym `composer.lock` instaluje paczki z cache bez sieci.
  Sprawdzenie: drugi worktree, `make up` z odciętą siecią kontenera przy instalacji (albo `composer install --no-network`
  odpowiednik `COMPOSER_DISABLE_NETWORK=1`) kończy się sukcesem.
- G3 (#695). `docs/features/sentry/spec.md`: zdarzenia przeglądarek z blokerem reklam nie docierają (przyjęte),
  runbook: Shields wyłączone dla domeny panelu.

### H. Zewnętrzny test syntetyczny

- Grafana Cloud Synthetic Monitoring (w darmowym planie): sprawdzenie HTTP `https://worf.pl/` i
  `https://worf.pl/api/v1/health` co 5 min z jednej lokalizacji UE (ok. 17 tys. wykonań miesięcznie z limitu 100 tys.),
  alert przy 2 kolejnych porażkach. Konto i konfiguracja to krok runbooka „użytkownik” (nowy serwer); repo dostaje
  tylko opis w runbooku. Bez własnego narzędzia.

## Decyzje do akceptacji

1. Zakres i wycięcia z tabel wyżej (PITR, R15, #697, #560 zamknięte; #695 jako dokumentacja).
2. Progi alertów A1–A6 i limit BFF 15 s.
3. Ślad audytowy E1–E5 (nowa tabela, middleware, bez roli bazy i bez ekranu).
4. Nowe źródło metryk: scrape Keycloaka (A5) i zapytanie własne eksportera Postgresa (A6).
5. `noeviction` w Redisie zostaje (odstępstwo od R8), z alertem A4.

## Założenia do sprawdzenia przy implementacji

- Nazwy opcji i serii metryk zdarzeń Keycloaka 26.8 (A5).
- Obsługa zapytań użytkownika w `prometheus.exporter.postgres` wersji Alloy z chartu `k8s-monitoring` (A6).
- Idempotencja każdego zapisu BFF przy przerwaniu po stronie sklepu (B2).
- Najdłuższy czas handlera w transportach `jobs` i `indexing` (C).
- Filtry `log` Caddy w wersji FrankenPHP z obrazu (usuwanie nagłówków i query).
