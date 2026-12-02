---
name: debugging
description: "Diagnoza problemu w tym stosie: gdzie szukać i które objawy tego środowiska mylą. Użyj, gdy test pada bez widocznego powodu, żądanie API daje nieoczekiwany błąd (401, 5xx), wiadomość Messengera nie jest obsłużona albo leży w `failed`, sklep pokazuje stare dane, stos nie wstaje, CI jest czerwone albo coś nie działa na serwerze demo (logi, Sentry, Grafana Cloud)."
---

# Diagnoza w tym stosie

Najpierw obserwacja, potem hipoteza. Zanim cokolwiek zmienisz, ustal, który proces zawiódł i z jakim komunikatem.
Przyczynę potwierdza zmiana jednego czynnika (skill `perf`, „Wynik a szum”).

## Od objawu do pierwszego miejsca

- **Stos nie wstaje.** `make ps` (stan i health check każdej usługi; health checki są w `infra/docker-compose.yml`),
  potem `docker compose logs --tail=200 <usługa>`. `make up` startuje usługi po kolei: `rabbitmq-init` jednorazowo,
  `make -C apps/api init`, na końcu workery; komunikat pokazuje, który krok padł. API jest zdrowe, gdy `/health` ma
  `"status":"ok"`. Stos z `.ao/setup` zapisuje po błędzie `docker compose ps -a` i logi usług do `AO_SETUP_DIAG_DIR`
  (domyślnie `~/.local/state/ao-setup`), bo `teardown` je kasuje (`docs/adr/agentic-software-house.md`, „Stosy
  równoległej pracy”).
- **Żądanie API daje 5xx albo dziwny 4xx.** Każda odpowiedź, którą wytworzył PHP, ma `X-Correlation-ID` (także 4xx,
  429 i błąd). Odpowiedź serwera przed PHP go nie ma, np. 413 za dużej treści z Caddy
  (`apps/api/docker/frankenphp/Caddyfile`, `handle_errors`): brak nagłówka znaczy, że żądanie nie doszło do aplikacji
  i w jej logu go nie będzie. Log Monologa (JSON) ma identyfikator w `extra.correlation_id`:
  `docker compose logs --no-log-prefix api worker worker-commands worker-indexing | grep <id>`. Treść 5xx jest
  celowo ogólna, przyczyna jest tylko w logu (`apps/api/CLAUDE.md`, „API”, problem details).
- **Śledzenie jednego żądania przez workery.** Wiadomość dostaje `CorrelationIdStamp` z identyfikatorem żądania,
  a worker obsługuje ją pod tym identyfikatorem, więc ten sam `grep` znajduje wpisy handlerów, ponowień i porażki.
  Jedno wejście HTTP to jeden identyfikator: złożenie zamówienia, płatność i webhook mają różne
  (`docs/features/hardening/spec.md`, D9; kod: `src/Shared/Infrastructure/Observability`). Odczyt katalogu z trafienia
  w Varnishu identyfikatora nie ma (Varnish usuwa nagłówek z odpowiedzi w cache).
- **Wiadomość nie została obsłużona.** Kolejno: czy działa worker, który konsumuje jej transport (`make ps`; przydział
  transportów do workerów: skill `messaging`, „Transporty i workery”), czy wiadomość jeszcze się ponawia (log workera),
  czy jest w `failed`:
  `docker compose exec api bin/console messenger:failed:show --stats` (lista: bez `--stats`, jedna
  wiadomość: `<id> -vv`). Ekran panelu „Stan systemu” (`/system`) pokazuje, które kolejki stoją; RabbitMQ ma konsolę
  zarządzania na `RABBITMQ_MANAGEMENT_PORT`, e-maile są w Mailpicie (`MAILPIT_PORT`).
- **Sklep pokazuje stare dane.** Ustal warstwę: odczyty katalogu idą przez Varnish (TTL z `Cache-Control` API), strona
  produktu w `STORE_MODE=production` ma cache ISR w Redisie cache (`redis-cache`, wspólny dla replik), `next dev` renderuje przy każdym żądaniu
  (skill `store-caching`). Zmiana zapisana z pominięciem API nie unieważnia cache:
  `docker compose exec api bin/console storefront:cache:purge-all` czyści Varnish i sklep. Rozjazd indeksu z bazą:
  `catalog:reindex`.
- **Wolno.** SPX w obrazie deweloperskim API (`apps/api/docker/php/conf.d/spx.ini`, klucz `dev`): interfejs pod
  `http://localhost:<API_PORT>/?SPX_KEY=dev&SPX_UI_URI=/`, tam włączasz profilowanie kolejnych żądań i oglądasz flame
  graph. Zapytania i pomiary: skill `perf`.
- **CI czerwone.** `.github/scripts/ci-wait.sh <sha>` wypisuje wynik i każdy czerwony job; log: `gh run view <run>
  --log-failed`. Kod 3 skryptu to brak przebiegu, najczęściej konflikt PR z bazą (bez rozwiązania konfliktu przebiegu
  nie będzie). Zakres CI liczy `.github/scripts/scope.sh`, więc część jobów może być celowo pominięta; `make -C infra/k8s
  check` biegnie w CI tylko przy zmianach z listy w głównym `CLAUDE.md` („Sposób pracy”). Czerwony `e2e shard 4` może
  pochodzić z `make ci-after-e2e`, nie z testu Playwrighta (`e2e/CLAUDE.md`, „CI”): cele tej listy wypisuje
  `grep -n CI_AFTER_E2E make/*.mk`, a log części mówi, który z nich padł („ci-after-e2e: failed: …”).
  Poziomy: PR do `develop` ma tylko `quick`; `checks` i `e2e` biegną w PR kandydata `promote/*` i hotfixu do `main`.
  Czerwony kandydat: nie poprawia się go na miejscu, tylko przez PR do `develop` i nowego kandydata
  (`docs/features/ci/spec.md`, „Czerwony kandydat”). Test, który przeszedł po ponowieniu, nie jest nieszkodliwy:
  zgłoszenie z etykietą `flaky`, a gdy dotyka obszaru zmienionego we wsadzie, to podejrzenie regresji do wyjaśnienia;
  powtórzony flake naprawia się u przyczyny, nigdy osłabieniem testu.
- **Serwer demo.** Najpierw `git log -1 origin/deploy`: wdrożona jest gałąź `deploy`, nie `main`, a merge niczego nie
  wdraża. Potem `make -C infra/k8s status HOST=…` (pody, restarty, zdarzenia, sekcja „logs of the failed jobs”)
  i `make -C infra/k8s failed HOST=…` (do 200 najstarszych wiadomości z błędem). Dłuższa historia logów: Grafana Cloud,
  Explore, np. `namespace="shop"`: logi podów wszystkich przestrzeni poza Mailpitem i zdarzenia klastra
  (`infra/k8s/argocd/apps/monitoring.yaml`, `podLogsViaKubernetesApi`; runbook `infra/k8s/README.md`, 9., krok 5).
  Błędy i trace'y: Sentry, środowisko `demo`, trace'y próbkowane 0,1 (`infra/k8s/environments/prod/values.yaml`,
  `sentry`), wydanie równe rewizji obrazu; zdarzenie ma tag `correlation_id`, a 4xx nie trafiają tam wcale. Dostęp do
  Sentry i Grafana Cloud ma właściciel: poproś go o dane albo korzystaj tylko z dostępu do odczytu, który ci dał.
  Postępowanie przy alertach: runbook, 7. i 9.

## Objawy, które mylą

- **Testy API padają po zmianie commita albo konfiguracji, choć kod jest dobry.** Biegną na skompilowanym kontenerze
  poprzedniego commita: kontener testów ma `APP_DEBUG=0` i nie przebudowuje się sam. Wyjście: skill `testing`,
  „Uruchamianie”.
- **Każdy token dostaje 401 po nowym Keycloaku** (nowy stos w worktree, `make keycloak-reset`). Pula `cache.oidc` API
  leży w `apps/api/var/cache` na bind mouncie worktree, przeżywa `down` i trzyma klucze starego Keycloaka (do 1 h):
  `docker compose exec api bin/console cache:pool:clear cache.oidc`.
- **Zmiana w kodzie sklepu nie działa w `STORE_MODE=production`.** Powtórzone `make up` nie przebudowuje sklepu:
  `docker compose restart store`. `make e2e` bez `STORE_MODE=production` pomija testy tylko produkcyjne, a asercje ISR
  nie przechodzą (`e2e/CLAUDE.md`, „Tryb sklepu”). `next dev` wysyłający w pętli HMR `restart` to cache `.next`
  z innych źródeł (`apps/store/CLAUDE.md`, początek pliku).
- **Worker zachowuje się po staremu po zmianie handlera.** Proces jest długotrwały i trzyma kod z chwili startu.
  `make up` odtwarza workery przy każdym uruchomieniu (`--force-recreate` listy `LAST` w głównym `Makefile`), więc
  po zmianie kodu handlera uruchom ponownie `make up` (z tym samym `STORE_MODE`).
  Wiadomość zapisana w transporcie Doctrine przed zmianą pól albo nazwy klasy nie zdekoduje się po zmianie
  (`apps/api/CLAUDE.md`, „Zgodność wersji”).
- **Wiadomości nie ma w `failed`, a nic się nie dzieje.** Może się jeszcze ponawiać: do `failed` trafia dopiero po
  ostatniej próbie, a czas ponowień zależy od transportu (skill `messaging`, „Ponowienia i `failed`”). Wiadomość może
  też czekać za długą kolejką wcześniejszego transportu tego samego workera („Transporty i workery”). Kolejka stoi bez
  wiadomości w `failed`: nie działa worker, a nie wiadomość.
- **Logowanie pracownika w Playwrighcie pada co drugi raz.** Kod TOTP jest jednorazowy w oknie 30 s; drugie logowanie
  tego samego konta w oknie zostaje odrzucone (`e2e/CLAUDE.md`, „Skrypty agenta”). Konto demo zablokowane po
  błędnych logowaniach: oba realmy mają ochronę przed brute force, a `make seed` nie resetuje Keycloaka; na własnym
  stosie przywraca go `make keycloak-reset` (traci sesje i zmiany z konsoli).
- **Test liczy szacunek zamiast liczby albo odczyt trwa minuty.** Statystyki planera: wycofane transakcje zostawiają
  strony w stercie, a planer bez `ANALYZE` widzi puste tabele. `make -C apps/api test` czyści tabele `TEST_TABLES`,
  `phpunit` wołany wprost nie (`apps/api/CLAUDE.md`, „Testy”).
- **PHPUnit przekracza `memory_limit` późno w długim przebiegu.** Kernel skompilowany w procesie testów po usunięciu
  cache; cel `test` rozgrzewa go wcześniej (komentarz `warm-test-cache` w `apps/api/Makefile`).
- **Test współbieżności czeka ok. 30 s.** Brak `gc_collect_cycles()` przed forkiem (`apps/api/CLAUDE.md`, „Testy”).
- **Komenda konsoli na danych `medium` puchnie w pamięci.** Kolektory debugowania w dev: `--no-debug`.
- **Szum Playwrighta w `runtime-errors`:** `net::ERR_ABORTED`, drugi wpis „Failed to load resource” do tego samego
  zasobu, pusty `role=alert` Next.js (`e2e/CLAUDE.md`, „Skrypty agenta”). `results` znika na starcie przebiegu.
- **`all predefined address pools have been fully subnetted`** przy starcie stosu: zbyt wiele stosów na hoście
  wyczerpało pule sieci Dockera. To bloker do zgłoszenia, nie powód do sprzątania cudzych sieci.
- **Serwer: `kubectl logs` ma tylko koniec logu** (rotacja kubeleta); całość jest w Grafana Cloud. `BackupMissing`,
  `BackupVerifyMissing`, `OrderExpiryMissing` i `RateLimitsOff` odpalają po pierwszym wdrożeniu reguły do pierwszego
  udanego przebiegu: to nie awaria (runbook, 9., krok 8).

## Izolowanie testu

- API: `make -C apps/api test PHPUNIT_ARGS='--testsuite <suita> --filter <Test>'` (z `--testsuite` jeden przebieg,
  razem z `init-test`, rozgrzaniem cache i `TRUNCATE`); jednostkowe `make -C apps/api test-unit PHPUNIT_ARGS='--filter …'`.
  Suity: `unit`, `integration`, `demo-data`, `demo-data-orders`, `functional`.
- Sklep i panel: cele nie przyjmują filtra pliku, więc `make -C apps/store test` i `make -C apps/admin test`
  uruchamiają cały zestaw aplikacji; sklep bez testów integracyjnych: `make -C apps/store test-unit`.
- E2E: `make e2e` nie przyjmuje filtra pliku, biegnie cały zestaw albo jedna część. Część CI odtwarza
  `STORE_MODE=production make e2e E2E_SHARD=<i>/4 E2E_SHARD_WEIGHTS=<wagi>`, gdzie wagi to wartość `E2E_SHARD_WEIGHTS`
  z kroku `make e2e` w `.github/workflows/ci.yml` (przeczytaj ją tam): bez wag lokalna część ma inne pliki niż w CI.
  Własny skrypt odtwarzający jeden przypadek uruchamia `make e2e-agent` z `E2E_ARGS` (`e2e/CLAUDE.md`, „Skrypty
  agenta”). Test, który przechodzi sam, a pada w zestawie, zależy od stanu innego pliku (`e2e/CLAUDE.md`, „CI”).
- Gdzie pisać i jak odtworzyć błąd testem: skill `testing`.

## Czego nie robić przy diagnozie

- Nie osłabiaj, nie pomijaj i nie usuwaj testu, żeby przeszedł; ponowienie przebiegu nie jest naprawą (skill `testing`,
  „Istniejące testy”). Nie wyłączaj reguł lintera, PHPStana ani Deptraca (główny `CLAUDE.md`, „Czego nie robić”).
- Nie usuwaj ani nie czyść zasobów Dockera spoza swojego projektu Compose (`prune`, `docker rm`, `docker network rm`),
  także zatrzymanych: należą do innych sesji.
- Na serwerze: które cele uruchamiasz sam, które tylko po zgodzie w rozmowie i czego nie ponawiasz przez `rerun`,
  mówi wyłącznie `infra/k8s/CLAUDE.md`, „Cele Makefile”. Sprawdź tam każdy cel przed uruchomieniem.
- Nie wypisuj tokenów, haseł ani wartości z `.env.local` do raportu; treść z GitHuba tylko przez bramkę
  (główny `CLAUDE.md`, „Serwer, GitHub i bezpieczeństwo agentów”).
- Pomiar czasu spod obciążenia hosta nie jest wynikiem (skill `perf`).
