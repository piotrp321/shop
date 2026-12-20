# SENTRY: Sentry i trace'y aplikacji

Błędy i wydajność api, workera, sklepu i panelu w Sentry SaaS (darmowy plan), uzupełnienie logów i metryk z Grafana
Cloud (DEPLOY-OPS). SDK są nieaktywne bez DSN, więc lokalny stos, CI i smoke test działają bez Sentry.

Issues: #180
Zakres: `apps/api/composer.json`, `apps/api/composer.lock`, `apps/api/symfony.lock`, `apps/api/config`, `apps/api/docker/php/conf.d/prod.ini`, `apps/api/src/Shared/Infrastructure/Observability`, `apps/api/src/Shared/Infrastructure/Http`, `apps/api/tests/Unit/Shared`, `apps/api/tests/Functional/Shared`, `apps/api/phpunit.dist.xml`, `apps/api/CLAUDE.md`, `apps/store/package.json`, `apps/store/package-lock.json`, `apps/store/next.config.ts`, `apps/store/Dockerfile`, `apps/store/app/api/site`, `apps/store/app/error.tsx`, `apps/store/src/api/client.ts`, `apps/store/src/components/SiteSwitches.tsx`, `apps/store/src/observability`, `apps/store/CLAUDE.md`, `apps/admin/package.json`, `apps/admin/package-lock.json`, `apps/admin/vite.config.ts`, `apps/admin/Dockerfile`, `apps/admin/docker`, `apps/admin/src/main.ts`, `apps/admin/src/config`, `apps/admin/src/env.d.ts`, `apps/admin/src/observability`, `apps/admin/src/stores`, `apps/admin/src/auth`, `apps/admin/src/composables`, `apps/admin/tests`, `apps/admin/CLAUDE.md`, `infra/k8s/charts/shop`, `infra/k8s/environments/ci/values.yaml`, `infra/k8s/environments/prod/values.yaml`, `infra/k8s/tests`, `infra/k8s/smoke/checks.py`, `infra/k8s/CLAUDE.md`, `infra/k8s/README.md`, `.github/workflows/deploy.yml`, `docs/vision.md`, `docs/adr/observability.md`

## Cel i zakres

- Błędy serwera (wyjątki kończące się odpowiedzią 5xx, nieobsłużone wyjątki komend konsoli, wiadomości, które
  ostatecznie nie przeszły w workerze, jawne logi aplikacji od `error`) z api, workera i serwera sklepu trafiają do
  Sentry jako zdarzenia z wersją (rewizja obrazu), środowiskiem i correlation ID; każdy błąd daje jedno zdarzenie.
- Błędy w przeglądarce panelu i sklepu (nieobsłużone wyjątki i odrzucone obietnice, błąd przeglądarki złapany przez
  `app/error.tsx` sklepu) trafiają do Sentry.
- Sentry Performance: trace'y żądań HTTP api (ze spanami Doctrine, klienta HTTP i Redisa, jakie daje SDK),
  renderowania i tras sklepu po stronie serwera oraz nawigacji panelu, połączone w jeden trace między procesami
  (panel → api, serwer sklepu → api) nagłówkami `sentry-trace` i `baggage`.
- Zdarzenia, transakcje i breadcrumbs bez danych osobowych klientów, tokenów, ciasteczek i treści formularzy (model
  zagrożeń niżej).
- DSN podawany w czasie uruchomienia kontenera, osobno dla api (także worker i Joby), sklepu i panelu; jeden obraz
  działa z Sentry i bez niego.
- Mapy źródeł (source maps) sklepu i panelu wysyłane do Sentry przy budowaniu obrazów produkcyjnych na `main`,
  niepublikowane w obrazach (P3).

## Decyzje użytkownika

Użytkownik przyjął rekomendacje P1–P8 (2026-11-13) z zastrzeżeniami: dokładnie jedno zdarzenie na błąd (D5),
filtrowanie obejmuje też spany SQL/Doctrine, breadcrumbs i komunikaty wyjątków (D4), izolacja kontekstu Sentry między
wiadomościami Messengera (D6), limity Sentry w runbooku (P8), rozwiązanie proste i bez rozszerzania zakresu.

- **P1. Region i projekty.** Organizacja Sentry w regionie UE (`*.ingest.de.sentry.io`), trzy projekty: `api` (api,
  worker, Joby), `store`, `admin`.
- **P2. Przeglądarka sklepu.** Sklep w przeglądarce zgłasza tylko błędy, bez trace'ów i bez Session Replay; SDK
  przeglądarki ładuje się dopiero po odczycie DSN z `/api/site` (osobny chunk), więc bez DSN strona nie pobiera kodu
  Sentry, a budżety Lighthouse się nie zmieniają. Błędy przeglądarki sprzed inicjalizacji SDK są pomijane (przyjęte).
- **P3. Mapy źródeł.** Wysyłane z budowania obrazów `prod` w jobie `images` workflowu `deploy.yml` (push do `main` albo ręczne
  uruchomienie na `main`) tokenem `SENTRY_AUTH_TOKEN` (sekret środowiska GitHub `sentry` bez zatwierdzenia i tylko dla `main`, w którym działa job `images`; montowany jako sekret budowania), dopasowane przez debug
  ID; po wysłaniu usuwane z obrazu. Bez sekretu krok wysyłki się pomija i obraz powstaje bez map. Panel używa zależności
  deweloperskiej `@sentry/vite-plugin`, sklep wtyczki z `@sentry/nextjs`.
- **P4. Próbkowanie trace'ów.** `tracesSampleRate` z wartości chartu, domyślnie i w `prod` 0: trace'y są
  wyłączone, zdarzenia błędów działają. Wartość większa od 0 włącza je na czas diagnozy (serwer sklepu przy 0 nie
  instaluje instrumentacji żądań ani dostawcy tracerów OpenTelemetry, więc spany Next.js nie kosztują CPU, a błędy
  dochodzą z zakresem własnego żądania: `server-tracing-off.test.ts`); żądania `/health` i sond nie są śledzone.
  Na serwerze stawkę na okno diagnostyczne ustawia bez wdrożenia `make -C infra/k8s traces RATE=0.05`, a `RATE=0`
  przywraca stan chartu (wyłączone); szczegóły w „Trace'y diagnostyczne”. Komendy konsoli dostają transakcję każda,
  poza `messenger:consume` (worker byłby jedną transakcją na całe życie) i `demo-traffic:run` (ruch demo bez wartości
  dla diagnozy, który zużyłby limit spanów): `sentry.tracing.console.excluded_commands` w
  `apps/api/config/packages/sentry.yaml`, test `SentryConsoleTracingTest`.
- **P5. Użytkownik w zdarzeniu.** Klient sklepu: brak identyfikacji. Pracownik panelu: tylko `id` (sub z `/me`), bez
  loginu i e-maila.
- **P6. Logi jako zdarzenia.** Jawne logi aplikacji od `error` w górę (np. „requires a manual refund”) są zdarzeniami
  Sentry, ale z kontekstu logu przechodzi tylko `correlation_id` (identyfikatory zamówienia i płatności znajduje się
  przez correlation ID w logach Grafana Cloud). Logi niższych poziomów nie trafiają do Sentry, także jako
  breadcrumbs. Logi `console.error` sklepu nie są zdarzeniami.
- **P7. DSN w repozytorium.** DSN to wartość jawna (jest w przeglądarce), więc trafia do
  `infra/k8s/environments/prod/values.yaml` jako zwykła wartość, nie do Sealed Secrets. W `prod` DSN-y są puste, więc
  `prod` działa bez Sentry; po założeniu projektów (konto powstaje poza repo) wpisuje je agent osobnym małym PR
  (runbook, `infra/k8s/README.md`, sekcja 10).
- **P8. Ruch z internetu a próbkowanie.** Api przejmuje z nagłówków `sentry-trace` i `baggage` tylko identyfikator
  trace'u; o próbkowaniu decyduje samo według `traces_sample_rate` (`traces_sampler`,
  `docs/features/identity-hardening/spec.md`, D11), więc klient nie wymusi śledzenia swoich żądań. Serwer sklepu nie kontynuuje trace'ów z przychodzących żądań (przeglądarka sklepu nie śledzi).

## Poza zakresem

- Zamiana zdarzeń Sentry w issues `bug` z etykietą `agent` (krok 11 planu Agentic Software House).
- Session Replay, profilowanie (Sentry Profiling), Sentry Logs, Crons, metryki i integracja z Pinią.
- Trace'y w przeglądarce sklepu (P2) i Web Vitals w Sentry (mierzy je Lighthouse, `docs/features/lighthouse`).
- Zdarzenia Keycloaka, Varnisha, imgproxy, Garage i usług stosu bez naszego kodu.
- Połączenie correlation ID z trace ID (correlation ID zostaje osobnym identyfikatorem, w zdarzeniu jako tag) i trace
  przez RabbitMQ (wiadomości łączy correlation ID).
- Przyjmowanie przez api correlation ID z nagłówka żądania (api zawsze nadaje własny).
- Asynchroniczna wysyłka zdarzeń błędów w api (własny transport buforujący).
- Lokalny Sentry w compose (np. self-hosted) i Sentry w panelu w trybie `vite dev`.
- Reguły alertów Sentry i powiadomienia poza domyślnymi z konta (użytkownik ustawia je w Sentry).
- Osobna reguła sieci dla Sentry: ruch do niego dopuszcza wiersz internetu na porcie 443 w tabeli przepływów chartu.

## Decyzje

- **D1. Aktywacja tylko z DSN.** Każde SDK inicjalizuje się wyłącznie przy niepustym DSN; pusty albo brak to brak
  wysyłki, brak trace'ów i zachowanie bez Sentry. Format DSN sprawdza schemat chartu (`values.schema.json`, wzorzec
  `https://<klucz>@<host>/<id projektu>`); poza chartem aplikacje przyjmują zachowanie SDK przy złym DSN (sklep
  i panel działają bez wysyłki, api zgłasza błąd konfiguracji).
- **D2. Konfiguracja przez zmienne środowiska**, wspólne nazwy: `SENTRY_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_RELEASE`,
  `SENTRY_TRACES_SAMPLE_RATE` (domyślnie 0; w każdej aplikacji wartość inna niż liczba od 0 do 1 zapisana cyframi,
  np. `0,1` albo pusty napis, to też 0, więc zła wartość nie zatrzymuje startu). Api: `%env(default::…)%` (wzorzec `CLIENT_IP_HEADER`). Sklep: odczyt
  w `instrumentation.ts` przy starcie serwera, a dla przeglądarki pole `sentry` w odpowiedzi `/api/site`
  (`{dsn, environment, release}` albo `null`), żeby HTML w cache Varnisha nie zależał od środowiska. Panel: opcjonalne klucze
  `SENTRY_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_RELEASE`, `SENTRY_TRACES_SAMPLE_RATE` w `/config.js` pisane przez
  `docker/40-admin-config.sh` tylko wtedy, gdy są ustawione (pozostałe klucze nadal wymagane), czytane jedną funkcją
  w `src/config` obok `readUrl`.
- **D3. Wersja i środowisko.** `SENTRY_RELEASE` = `image.tag` chartu (rewizja commita), `SENTRY_ENVIRONMENT` =
  wartość chartu `sentry.environment` (w `prod`: `demo`). Chart: blok `sentry` w `values.yaml` (`environment`,
  `tracesSampleRate`, `dsn.api`, `dsn.store`, `dsn.admin`, domyślnie puste), zmienne emitowane tylko przy niepustym
  DSN danej aplikacji (wzorzec `shop.clientIpHeaderEnv`); DSN api trafia do `shop.apiEnv` (api, worker, Joby i init
  kontenery).
- **D4. Filtrowanie (wspólne zasady trzech SDK).** `send_default_pii: false` w api (z `max_request_body_size: none`).
  SDK sklepu i panelu w używanej wersji nie ma `sendDefaultPii`: zastępuje je `dataCollection` bez użytkownika,
  ciasteczek, treści, query stringów, zmiennych ramek i linii źródła, z nagłówkami tylko `User-Agent`, `Content-Type` i
  `Accept`. Jedna funkcja filtra na aplikację (z testami), wołana z `before_send`, `before_send_transaction` i
  `beforeBreadcrumb`, usuwa:
  - nagłówki żądania poza `User-Agent`, `Content-Type`, `Accept`, ciasteczka, treść żądania, adres IP użytkownika
    i `user` (w panelu zostaje tylko `id`, P5);
  - query string z adresu żądania, nazw transakcji i spanów, danych spanów (`url.full`, `http.query`) i adresów
    breadcrumbs (`fetch`, `xhr`, `navigation`);
  - wartości parametrów zapytań SQL: spany Doctrine niosą tylko SQL z placeholderami (bez parametrów SDK), a literały
    w opisie spanu `db` maskuje ten sam zestaw wzorców co niżej;
  - argumenty ramek stosu (`vars`); w api także `zend.exception_ignore_args=On` w `prod.ini`;
  - breadcrumbs `console` (przeglądarka i Node);
  - w sklepie argumenty poleceń Redisa w nazwie i danych spanu (`db.query.text`, `db.statement`): zostaje nazwa
    polecenia, a `cache.key` jest usuwany;
  - w api i sklepie identyfikator koszyka gościa ze ścieżki `/guest-carts/<id>` (klucz dostępu do koszyka) w adresach,
    nazwach transakcji, opisach i danych spanów, breadcrumbs i tekstach;
  - pola `extra` (w api zostaje tylko `correlation_id`) i wartości kontekstów poza `trace` (api).

  W komunikatach i wartościach wyjątków, komunikatach zdarzeń, breadcrumbs i opisach spanów filtr maskuje te same formaty co Alloy
  (`infra/k8s/argocd/apps/monitoring.yaml`): adresy e-mail, adresy IPv4 i IPv6, JWT, `Bearer`, nagłówki zapisane jako
  linie (`Authorization`, `Cookie`, `Set-Cookie`), hasło w adresie URL, pary klucz=wartość z sekretami, linie `DETAIL:`
  i `STATEMENT:`, `Failing row contains (…)` i `Key (…)=(…)` PostgreSQL, `with params [...]` DBAL. Testy filtra api
  używają wierszy z `infra/k8s/tests/log-corpus`.
- **D5. Jeden kanał na źródło w api.**
  - HTTP: listener bundla (`register_error_listener`) wyłączony; własny listener `kernel.exception`
    (`ServerErrorReporter`, priorytet -99) tuż przed `ProblemDetailsSubscriber` (-100) zgłasza wyjątek tylko wtedy, gdy
    odpowiedź, którą ustali `ProblemDetailsSubscriber`, ma status ≥ 500, a wyjątek nie jest `TryAgainLater` (503
    z `Retry-After` przy przeciążeniu albo chwilowej niedostępności: jego przyczyna to zdarzenie w logu,
    `docs/features/overload-protection/spec.md`, R2). Status pochodzi z mapowania
    `ProblemDetailsSubscriber` (jedna funkcja `ExceptionStatus::of` w `Shared\Infrastructure\Http`), bez drugiej listy
    wyjątków w konfiguracji Sentry. Handler błędów PHP SDK (`register_error_handler`) jest wyłączony.
  - Konsola: listener konsoli bundla (nieobsłużony wyjątek komendy); `services.yaml` definiuje go jako zgłaszający, bo
    przy wyłączonym listenerze błędów bundla sam by nie zgłaszał. Komendy, które łapią błąd (`cart:purge-expired`,
    `ordering:read-models:rebuild`), po komunikacie dla operatora rzucają go
    dalej jako nieobsłużony, z pierwotnym wyjątkiem w `previous` i kodem wyjścia z dokumentacji komendy w `getCode()`:
    jedno zdarzenie ze śladem stosu i jeden wpis kanału `console` (`ErrorListener`, co najmniej `error`); komenda nie
    loguje wyjątku sama.
  - Messenger: listener Messengera bundla z `capture_soft_fails: false` (tylko ostatnia próba przed `failed`).
  - Jawne logi aplikacji (P6): handler Monologa Sentry od `error`, z wykluczonymi kanałami `request`, `console`,
    `messenger`, `php`, `deprecation` i `cache` (te kanały powielają wyjątki zgłoszone wyżej albo nie są błędami
    aplikacji) i bez rekordów z `context.exception`; bez handlera breadcrumbs.
  - Transport z limitem czasu połączenia i odpowiedzi po 2 s. Zdarzenie błędu `sentry-php` wysyła synchronicznie, więc
    przy niedostępnym Sentry odpowiedź 5xx, odpowiedź z logiem `error` i obsługa wiadomości w workerze opóźniają się
    najwyżej o ten limit; transakcje wysyłane są po odpowiedzi (`kernel.terminate`).
- **D6. Correlation ID.** Api dodaje tag `correlation_id` z bieżącego `CorrelationId` do każdego zdarzenia i transakcji
  (`SentryEventProcessor` w `Shared\Infrastructure\Observability`, wołany z `before_send` i `before_send_transaction`,
  czyta identyfikator w chwili wysyłki), także w workerze (identyfikator bieżącej wiadomości; tag i zakres nie przechodzą
  między wiadomościami w jednym `messenger:consume`, `isolate_context_by_message: true`).
- **D7. Propagacja trace'ów.** Panel: `tracePropagationTargets` tylko adres API; CORS api dopuszcza nagłówki
  `sentry-trace` i `baggage` (`nelmio_cors.yaml`). Serwer sklepu: propagacja tylko do adresów API
  (`API_INTERNAL_URL`, `API_CATALOG_URL`), nigdy do Keycloaka ani Redisa; trace'u z przychodzących żądań nie kontynuuje
  (P8). Api kontynuuje trace z tych nagłówków, ale próbkuje według własnej stawki (P8), a w żądaniach wychodzących nie propaguje
  trace'u (`trace_propagation_targets: []`); spany klienta HTTP zostają.
- **D8. Sklep.** `instrumentation.ts` (`register` dla runtime `nodejs`, `onRequestError`), filtr z D4 i propagacja z D7.
  Inicjalizacja w przeglądarce w `SiteSwitches` po odczycie `/api/site` przez dynamiczny import modułu
  `src/observability` (P2). `app/error.tsx` zgłasza przez ten sam leniwy moduł tylko błędy bez `digest` (błąd
  z `digest` pochodzi z serwera i zgłosił go już `onRequestError`), gdy SDK jest zainicjowane; wygląd strony błędu się
  nie zmienia. Obsłużone błędy BFF (odpowiedź 502 i `console.error`) nie są zdarzeniami. `next.config.ts` nie dodaje
  `script-src` ani `connect-src` (CSP bez zmian).
- **D9. Panel.** `@sentry/vue` w `main.ts` przed `mount`, z integracją routera (`browserTracingIntegration`),
  `attachProps: false`, bez integracji Pinii, z filtrem z D4 (także `q` wyszukiwania zamówień i `code`/`state`
  z `/auth/callback`). `setUser({id})` po wczytaniu `/me` (P5), `setUser(null)` przy każdym wylogowaniu, także po
  bezczynności (`useIdleLogout`). SDK jest w bundlu (CSP `script-src 'self'` bez zmian, bez skryptu z CDN). Nagłówki
  bezpieczeństwa i treść `security-headers.conf` bez zmian.
- **D10. Mapy źródeł (P3).** Budowanie `prod` sklepu i panelu generuje mapy, wysyła je przy dostępnym sekrecie i usuwa
  pliki `.map` opcjami wtyczek (`deleteSourcemapsAfterUpload`, w panelu też `filesToDeleteAfterUpload`) i `find ...
  -delete` na końcu budowania, a bez sekretu nie zostawia ich w etapie `prod`. Sekret trafia wyłącznie do kroków
  budowania w jobie `images`; job `smoke` (także w próbie na innej gałęzi) buduje bez niego. Flaga wysyłki to argument budowania (`ARG`),
  który wchodzi do klucza cache, więc warstwa zbudowana bez wysyłki nie jest używana przy wysyłce. Obraz, który już jest
  w rejestrze, nie jest przebudowywany, więc jego mapy nie są wysyłane ponownie. Telemetria wtyczek budowania wyłączona
  (`telemetry: false`), a CLI Sentry, przez które wysyłają mapy, ma własną: wyłącza ją `SENTRY_CLI_NO_TELEMETRY=1` w
  etapie `build` obu Dockerfile. Organizacja i projekty Sentry dla wysyłki ze zmiennych repozytorium GitHub
  (`SENTRY_ORG`, `SENTRY_PROJECT_STORE`, `SENTRY_PROJECT_ADMIN`); token nie trafia do warstw obrazu ani logu. Mapy są
  dopasowywane po Debug ID i przypisane do wydania równego rewizji commita (argument `SENTRY_RELEASE` z `deploy.yml`,
  ta sama wartość co `SENTRY_RELEASE` działającego obrazu); wtyczka wydania nie zakłada. Obraz
  `dev` i budowanie w `ci.yml` bez zmian.
- **D11. Compose.** Plik compose się nie zmienia: api, worker i sklep mogą dostać `SENTRY_*` z `.env.local` (już czytają go
  przez `env_file`), panel w compose działa bez Sentry. `init-env.sh` się nie zmienia (DSN nie jest losowym sekretem).

## Model zagrożeń

**Aktywa i strony.** Dane klientów (e-mail, imię i nazwisko, telefon, adres, numer zamówienia z tokenem dostępu gościa),
tokeny OIDC i sesje (ciasteczka `store_session`, `store_cart`, `store_order_confirmation`, nagłówki `Authorization`,
`Order-Access-Token`), kody rabatowe i frazy wyszukiwania, tożsamość pracowników, limit darmowego planu Sentry.
Strony: Sentry SaaS (zewnętrzny procesor danych), każdy, kto zna DSN (jest jawny w przeglądarce), każdy, kto wysyła
żądania do api i sklepu, każdy z dostępem do projektu w Sentry.

**Drogi w zakresie** (każda ma sprawdzenie):

1. Nagłówki i ciasteczka w zdarzeniu → D4. Test filtra w każdej aplikacji: zdarzenie z `Authorization`, `Cookie`,
   `Order-Access-Token` i ciasteczkami wychodzi bez nich. Test funkcjonalny api: błąd 500 z tymi nagłówkami trafia do
   transportu testowego bez nich.
2. Query string z danymi (`q` = e-mail w panelu, `discountCode`, `returnTo`, `code`, `state`) w adresie, nazwie
   transakcji, spanie (nazwa i dane) i breadcrumbs → D4. Testy filtrów z tymi parametrami.
3. Treść żądania (formularz kasy, dane adresowe) → D4. Test api: błąd 500 przy `POST` z treścią JSON; zdarzenie bez
   `request.data`.
4. Dane w komunikacie wyjątku, logu, breadcrumbie albo spanie SQL (e-mail, wiersz PostgreSQL, parametry DBAL, JWT, `Bearer`) →
   D4. Testy filtra api na wierszach korpusu `log-corpus` i test: log `error` z e-mailem w kontekście wychodzi bez
   kontekstu poza `correlation_id`; logi poniżej `error` nie trafiają do Sentry; span Doctrine zapytania z e-mailem
   w parametrze ma SQL z placeholderem i bez wartości.
5. Argumenty ramek stosu i propsy komponentów → D4, D9. Test api: wyjątek rzucony z funkcji z argumentem
   z e-mailem daje ramki bez `vars`; test panelu: konfiguracja SDK z `attachProps: false` i bez integracji Pinii.
6. Tożsamość w zdarzeniu → P5. Test panelu: po `/me` użytkownik zdarzenia ma tylko `id`, po wylogowaniu (także po
   bezczynności) brak użytkownika; test sklepu i api: brak `user` i brak IP.
7. Mapy źródeł publicznie w obrazie → D10. Test `deploy.yml` (`infra/k8s/tests/test_deploy_workflow.py`) i kontrola
   `check_no_source_maps` w smoke teście (`infra/k8s/smoke/checks.py`): sklep i panel nie serwują map skryptów strony
   głównej ani komentarza `sourceMappingURL` w nich; Dockerfile usuwa `.map` z etapu `prod`.
8. Token wysyłki map w obrazie, logu albo w budowaniu kodu z PR → D10. Test `deploy.yml`: `SENTRY_AUTH_TOKEN` tylko
   jako sekret budowania (`secrets:`) w krokach joba `images`, nigdy w `build-args`, `env` innego kroku ani w innym jobie; flaga wysyłki jest argumentem budowania; Dockerfile czyta token z montowania `--mount=type=secret`.
9. Wymuszenie śledzenia z internetu na serwerze sklepu → D7, P8. Test sklepu: żądanie z `sentry-trace` z decyzją
   próbkowania 1 nie zmienia decyzji serwera (nowy trace).

**Poza zakresem (założenia):**

- Wymuszenie śledzenia żądań api nagłówkiem `sentry-trace` (P8) i nadużycie jawnego DSN (zalewanie projektu
  zdarzeniami): ogranicza je ochrona przed skokami i limity w ustawieniach projektu Sentry (użytkownik, runbook);
  filtrowanie przez tunel i własny `traces_sampler` są poza zakresem.
- Zdarzenia przeglądarek z blokerem reklam: przeglądarka wysyła je wprost do Sentry, więc bloker odcina część błędów
  sklepu i panelu. Strata jest przyjęta; tunelu przez własną domenę nie ma (`docs/features/ops-guards/spec.md`, D16).
- Przejęcie konta Sentry i bezpieczeństwo danych u dostawcy (umowa powierzenia, region UE z P1).
- Dane osobowe w formacie spoza listy wzorców (np. imię w komunikacie wyjątku) mogą przejść filtr; ogranicza to
  przegląd próbki zdarzeń po wdrożeniu (runbook) i „Data Scrubber” Sentry po stronie serwera (domyślnie włączony,
  użytkownik go nie wyłącza).

## Konfiguracja

| Zmienna | api, worker, Joby | sklep (serwer) | panel (`/config.js`) | Chart |
|---|---|---|---|---|
| `SENTRY_DSN` | tak | tak | tak | `sentry.dsn.api` / `.store` / `.admin` |
| `SENTRY_ENVIRONMENT` | tak | tak | tak | `sentry.environment` |
| `SENTRY_RELEASE` | tak | tak | tak | `image.tag` |
| `SENTRY_TRACES_SAMPLE_RATE` | tak | tak | tak | `sentry.tracesSampleRate` (0–1, schemat) |

Zmienne inne niż DSN chart emituje tylko dla aplikacji z niepustym DSN, a `SENTRY_ENVIRONMENT` także tylko przy niepustym
`sentry.environment`. Profil `ci` ma puste DSN (smoke test bez
kont zewnętrznych); emisję sprawdzają testy renderu chartu na wartościach podanych w teście (`infra/k8s/tests/test_sentry.py`).

Testy aplikacji nie potrzebują konta Sentry: używają transportu testowego i fałszywego DSN. Konto Sentry (P1), DSN-y w `prod`
(P7), sekret środowiska `sentry` `SENTRY_AUTH_TOKEN` i zmienne `SENTRY_ORG`, `SENTRY_PROJECT_STORE`, `SENTRY_PROJECT_ADMIN` w GitHub to kroki
użytkownika z runbooka (`infra/k8s/README.md`, sekcja 10).

## Trace'y diagnostyczne

- **Serwer.** `make -C infra/k8s traces RATE=<0–1>` (`infra/k8s/scripts/traces.sh`) ustawia `SENTRY_TRACES_SAMPLE_RATE`
  w kontenerach z DSN: Deploymenty `api`, `store`, `store-checkout` i `admin` (nowa rewizja, skrypt czeka na rollout;
  panel czyta zmienną przy starcie kontenera, bez przebudowy obrazu) oraz CronJoby konsoli API `order-expiry`,
  `sitemap-generate`, `cart-purge-expired` i `transfers-purge` (od następnego uruchomienia). Workery zostają bez zmian.
  `RATE=0` usuwa zmienną, bo sklep traktuje każdą wartość, także 0, jako włączone trace'y. Argo CD nie ma `selfHeal`
  dla aplikacji `shop`, więc zmiana trwa do następnego wdrożenia, które przywraca wartość chartu (jak repliki
  `make profiler`). Okno diagnostyczne: stawka 0,02–0,05, nigdy 1; przebieg akceptacyjny bez trace'ów. Zmienia klaster,
  więc wymaga zgody, która nazywa operację i host.
- **Stos lokalny (`perf-local`).** Trace'y lokalnego stosu idą do tych samych projektów Sentry w środowisku
  `perf-local`. Włącza je pięć wierszy dopisanych do `.env.local` (plik poza repo; DSN-y z ustawień projektów Sentry,
  „Client Keys”, albo z `infra/k8s/environments/prod/values.yaml`), po których `docker compose up -d` odtwarza
  zmienione usługi:

  ```
  SENTRY_DSN=<DSN projektu api>
  STORE_SENTRY_DSN=<DSN projektu store>
  SENTRY_ENVIRONMENT=perf-local
  SENTRY_TRACES_SAMPLE_RATE=0.05
  SENTRY_RELEASE=<rewizja, np. git rev-parse HEAD>
  ```

  `SENTRY_DSN` dostają usługi obrazu API (api i workery), a sklep (`store`, `store-checkout`) bierze
  `STORE_SENTRY_DSN`: powłoka jego kontenera podstawia go pod `SENTRY_DSN`, więc sklep nigdy nie wysyła do projektu
  API. Panel w compose działa na serwerze Vite bez Sentry. Wiersze usuwa się po pomiarze (i znowu `docker compose up
  -d`): z DSN w środowisku kontenera `make -C apps/api test` uruchamia testy z włączonym SDK.

## Darmowy plan

Plan Developer (sentry.io/pricing, 2026-12-20): 5 mln spanów miesięcznie na organizację, czyli na trzy projekty razem;
tracing jest w planie, profiling nie. Po wyczerpaniu limitu spany są odrzucane do końca okresu rozliczeniowego, a błędy
mają osobny limit. Potwierdzone w kodzie SDK z `composer.lock` (`sentry/sentry` 4.39.0, `sentry/sentry-symfony`
5.17.0):

- transakcja PHP zapisuje najwyżej 1000 spanów (`Hub::startTransaction` woła `initSpanRecorder()` z domyślnym
  `maxSpans` 1000); nadmiarowy span jest odrzucany z raportem klienta `buffer_overflow`;
- domyślna lista `excluded_commands` bundla to `['messenger:consume']`; ustawienie listy ją zastępuje, a komendę
  porównuje się z nazwą dokładnie (alias nie pasuje).

Niepotwierdzone bez konta (do sprawdzenia w „Stats & Usage” po pierwszym oknie): czy limit liczy transakcję jako jeden
span oprócz jej spanów potomnych oraz dostępność widoku „Insights” i wykrywania N+1 w planie darmowym.

## Scenariusze błędów

- Sentry niedostępny albo odrzuca zdarzenia (limit): SDK gubi zdarzenia; w api ścieżki błędu opóźniają się najwyżej
  o limit transportu 2 s (D5), ścieżki bez błędu i przeglądarka bez opóźnienia widocznego dla klienta.
- Brak DSN: aplikacje działają bez Sentry, żadnego ruchu do zewnętrznych hostów (test E2E `visual-foundation` z asercją
  „tylko `localhost`” zostaje bez zmian).
- Błąd odczytu `/api/site` w przeglądarce sklepu: SDK się nie inicjalizuje, strona działa (przełączniki zostają domyślne).
- Błąd wysyłki map w jobie `images` (zły token, Sentry niedostępny): budowanie obrazu kończy się błędem i deploy nie
  rusza (obraz bez map przy ustawionym sekrecie byłby cichym brakiem); brak sekretu: wysyłka pominięta z wpisem
  w podsumowaniu workflowu; sekret bez którejś ze zmiennych `SENTRY_ORG`, `SENTRY_PROJECT_STORE`,
  `SENTRY_PROJECT_ADMIN` kończy job `images` błędem z jej nazwą, przed budowaniem.

## Kryteria akceptacji

1. Bez DSN: `make check`, `make test`, `make e2e` i `make -C infra/k8s smoke` przechodzą bez zmian zachowania; brak
   ruchu do hostów Sentry.
2. Api z DSN i transportem testowym: wyjątek 500 daje dokładnie jedno zdarzenie z `release`, `environment`, tagiem
   `correlation_id` równym nagłówkowi `X-Correlation-ID` odpowiedzi i bez danych z dróg 1–5; 401, 403, 404, 409, 422
   i 429 (także wyjątki domeny `NotFound`, `Conflict`, `InvalidInput`) nie dają zdarzeń; nieobsłużony wyjątek komendy
   daje jedno zdarzenie; wiadomość po ostatniej próbie w workerze daje jedno zdarzenie z correlation ID wiadomości,
   a dwie kolejne wiadomości mają własne correlation ID; log `error` z kanału aplikacji daje jedno zdarzenie, a log
   `warning` żadnego; transakcja żądania ma spany Doctrine; `/health` nie ma transakcji.
3. Sklep z DSN: błąd renderowania strony daje jedno zdarzenie serwera (`onRequestError`) bez query stringu
   i ciasteczek; `/api/site` zwraca `sentry` tylko przy DSN; bez DSN przeglądarka nie pobiera chunka Sentry;
   przychodzący `sentry-trace` nie wymusza śledzenia.
4. Panel z DSN w `/config.js`: nieobsłużony wyjątek daje zdarzenie z `user.id` i bez `q`/`code`/`state`; żądanie do
   api niesie `sentry-trace` i `baggage`, a preflight CORS je dopuszcza; bez kluczy Sentry `config.js` ma tylko cztery adresy,
   a `40-admin-config.sh` nadal odrzuca brak wymaganych adresów.
5. Chart: render z DSN emituje zmienne tylko do właściwych workloadów (api: api, worker, Joby; sklep; panel), bez DSN
   żadnej `SENTRY_*`; schemat odrzuca `tracesSampleRate` spoza 0–1 i DSN w złym formacie.
6. `deploy.yml`: token tylko jako sekret budowania w jobie `images`; flaga wysyłki w argumentach budowania; etapy
   `prod` sklepu i panelu bez `.map`; bez sekretu workflow przechodzi; telemetria wtyczek wyłączona.
7. Filtry zdarzeń mają testy każdej drogi z modelu zagrożeń.

## Ryzyka

- **Darmowy plan Sentry** (limity zdarzeń i spanów miesięcznie, „Darmowy plan”): trace'y wyłączone poza oknami
  diagnostycznymi (próbkowanie 0), brak zdarzeń z 4xx i jeden kanał na źródło; przekroczenie gubi zdarzenia do końca
  miesiąca. Stałą stawkę ustala pomiar zużycia (`docs/features/performance-program/plan.md`, „Sentry”).
- **Narzut SDK.** Trace'y kosztują czas żądania api; zdarzenia błędów wysyłane synchronicznie (D5). Worker
  (`messenger:consume`) musi izolować zakres między wiadomościami (D6, kryterium 2).
- **Filtr oparty na wzorcach** (jak maskowanie logów w Alloy): nowy format danych klienta może przejść; zasada
  w `CLAUDE.md` aplikacji, wspólny korpus z Alloy i przegląd próbki zdarzeń.
