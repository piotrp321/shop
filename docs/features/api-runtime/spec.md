# PERF-4: trwałe połączenia API z PostgreSQL

Epik PERF-4 programu wydajności (`docs/features/performance-program/spec.md`). Ma usunąć koszt zestawiania połączenia
z PostgreSQL przy każdym żądaniu HTTP API (P7 audytu) bez zmiany modelu żądania: FrankenPHP zostaje w trybie
klasycznym, jądro Symfony powstaje przy każdym żądaniu, a połączenie z bazą przechodzi między żądaniami jednego wątku
(wariant A, wybrany przez właściciela po analizie [`perf-4-api-runtime-mode-2026-11-28.md`](../../reports/perf-4-api-runtime-mode-2026-11-28.md)).

Podstawa: analiza z 2026-11-28 i eksperymenty z 2026-11-30
[`perf-4-persistent-connections-2026-11-30.md`](../../reports/perf-4-persistent-connections-2026-11-30.md) (pełny
profil `server`, rewizja `ca64acce`). Twierdzenia o kodzie dotyczą `main` `ca64acce`.

Kryterium programu: przepustowość strony produktu i koszyka w API co najmniej 3 razy większa niż na linii bazowej;
W13 i W14 spełnione.

Etap 2 (R7): tryb worker FrankenPHP dla całego API, z przełącznikiem w konfiguracji, na podstawie eksperymentów
z 2026-12-03 [`frankenphp-worker-mode-2026-12-03.md`](../../reports/frankenphp-worker-mode-2026-12-03.md).

Zakres: `apps/api/src/Shared/Infrastructure/Persistence`, `apps/api/docker/frankenphp` (R7), `apps/api/config/packages/doctrine.yaml`,
`apps/api/src/Catalog/Infrastructure/Persistence/Doctrine/PostgresFallbackSlots.php`,
`apps/api/src/Catalog/Infrastructure/Search/ElasticsearchClientFactory.php` (R6), `apps/api/tests`, komentarz
budżetu połączeń w `infra/k8s/charts/shop/values.yaml`, `apps/api/CLAUDE.md` (zasada stanu sesji), `docs/reports/`.

## Granice z innymi epikami

| Poza PERF-4 | Epik |
|---|---|
| pomiar trybu worker na serwerze (przepustowość, W13, W14) | poza epikiem; program wydajności zakończył się bez tego pomiaru (`docs/features/performance-program/spec.md`, „Stan wymagań”) |
| `max_wait_time`, limity współbieżności Varnisha i Traefika, budżet `V × (S + C) + T_r × I ≤ N − Z` przy N = 16; PERF-4 zmienia czas zajęcia wątku przez żądanie (dane dla S, C, I w raporcie, §5) | PERF-3 |
| limity czasu bazy (`statement_timeout`, profile tras), `max_connections`, pamięć Postgresa | PERF-1 (PERF-4 ich nie zmienia, zachowuje działanie) |
| repliki API (każda replika to stałe +32 połączenia) | PERF-5 |
| czas blokad w zamówieniu, indeksy zapisu | PERF-8 |

Liczba wątków API należy do PERF-4 (zgodnie z granicami PERF-3): przy trwałych połączeniach każdy wątek to stałe połączenie
z PostgreSQL. API ma 32 wątki żądań w trybach `worker` i `classic` (R7) bez `max_threads`; zwiększenie N to osobna decyzja
po pomiarze, razem z budżetem połączeń (R5, P6).

## Stan wyjściowy

- Każde żądanie HTTP, które dotyka bazy, otwiera nowe połączenie (`pdo_pgsql`, SCRAM-SHA-256, nowy proces
  PostgreSQL) i zamyka je na końcu żądania. Połączenie DBAL jest leniwe: trasy bez bazy (`/health`) go nie otwierają.
- Middleware `Shared\Infrastructure\Persistence\Timeout` (PERF-1) ustawia limity sesji (`statement_timeout`,
  `idle_in_transaction_session_timeout`, `lock_timeout`) przed pierwszą instrukcją żądania, według profilu trasy.
- Stan sesji ustawiany w ścieżkach HTTP (`git grep` 2026-11-30): limity z middleware (ustawiane w każdym żądaniu)
  i sesyjne blokady doradcze `PostgresFallbackSlots` (lista panelu przy awarii Elasticsearcha, 2 miejsca na całe API,
  zwalniane w `finally`). Sesyjne blokady przebudowy indeksu (`PostgresSearchIndexRebuildLock::tryAcquire`), tabele
  tymczasowe i `SET synchronous_commit` są wyłącznie w komendach konsoli i workerach. Pozostałe blokady HTTP są
  transakcyjne (`pg_advisory_xact_lock`, `FOR UPDATE`).
- API ma jedno połączenie DBAL (`default`); transporty Messengera w HTTP (outbox) używają tego samego.

## Założenia zweryfikowane

Eksperymenty z raportu (§ w nawiasie). „Prywatny Postgres”: PostgreSQL 18.6 w osobnym kontenerze, obraz `prod` API.

| # | Założenie | Wynik | Źródło |
|---|---|---|---|
| Z1 | zestawienie połączenia jest istotnym kosztem żądania | tak: na `server` ok. 4,2 ms z 6,0–7,4 ms p50 strony produktu przy N=1 i 3,3–4,0 ms CPU PostgreSQL na żądanie; prywatny Postgres: 4,2–4,3 ms, ponowne użycie trwałego 0,17 ms (jak `SELECT 1`). Budowa jądra Symfony to ok. 0,9 ms (persistent − worker) | §4, §5 |
| Z2 | trwałe PDO cofa transakcję pozostawioną przez żądanie | tak, także surowe `BEGIN` i błąd krytyczny PHP (połączenie wraca `idle`) | §3, raport 2026-11-28 §3.3 |
| Z3 | stan sesji przechodzi do następnego żądania wątku | tak: `SET` bez `LOCAL`, sesyjne blokady doradcze, tabele tymczasowe; przygotowane instrukcje PDO są zwalniane | §3 |
| Z4 | `finally` zwalnia blokadę sesyjną zawsze | nie: błąd krytyczny (pamięć, `max_execution_time`) pomija `finally`, w trybie klasycznym blokadę zwalnia koniec połączenia, przy trwałym zostaje na wątku | §3 |
| Z5 | `DISCARD ALL` czyści stan Z3 | tak: ustawienia, blokady sesyjne, tabele tymczasowe, przygotowane instrukcje, `LISTEN`; koszt 0,06 ms; nie działa w transakcji (przy zestawieniu jej nie ma) | §3, §4, dokumentacja PostgreSQL 18 `DISCARD` |
| Z6 | trwałe PDO wykrywa martwe połączenie przed użyciem | nie: pierwsza instrukcja pada (`HY000/7`, „server closed the connection unexpectedly”), ponowne `new PDO` w tym samym żądaniu łączy się na nowo | §4 |
| Z7 | reset sesji z jednym ponownym połączeniem usuwa błędy po zerwaniu | tak, gdy reset idzie przed `SET NAMES` sterownika (sterownik PDO PgSQL DBAL wysyła `SET NAMES` w `connect()`, czyli przed kodem middleware): 0 × 500 po `pg_terminate_backend` i po restarcie PostgreSQL; na `server` 128 × 200 po zakończeniu 16 połączeń API (raport 2026-11-28: 8 × 500 na 64) | §4, §6.1, `vendor/doctrine/dbal/src/Driver/PDO/PgSQL/Driver.php` |
| Z8 | API trzyma najwyżej jedno połączenie na wątek | tak: 16 połączeń przy `num_threads 16` w pomiarze z czasu PERF-4 (dziś 32 wątki, więc do 32 połączeń), wszystkie `idle` między żądaniami | §5 |
| Z9 | przepustowość strony produktu i koszyka rośnie co najmniej 3 razy | produkt i odczyt koszyka tak (N=32: ×7,6 i ×5,1); zapis koszyka na granicy: ×2,97 i ×3,20 w powtórzeniach, z `tcp_tw_reuse` i przed #992; łączny CPU API i PostgreSQL na zapis spada ×3,1 przy N=32, ale ×2,3 przy N=1; przy N=1 ×3,6 / ×2,8 / ×2,1; zamówienia ×2,7; listing ×1,4 | §5, §6.3 |
| Z10 | trwałe połączenia nie psują idempotencji zamówień ani spójności rezerwacji przy równoległych żądaniach | tak w próbie: 2923 zamówienia z podwójnym `Idempotency-Key`, 0 rozbieżności sum, linii i rezerwacji, 0 `failed` | §6.3 |
| Z11 | trwałe PDO nie zmienia stabilności procesu FrankenPHP | **nie**: przy nieudanych połączeniach z Redisem (odmowa albo wyczerpanie portów) proces pada z `zend_mm_heap corrupted` (6 z 8 przebiegów, także sam `persistent: true` bez innej zmiany); tryb klasyczny 0 z 4 przy 130 tys. nieudanych połączeń; bez nieudanych połączeń 0 awarii w 192 tys. zapisów. Odtworzone skryptem z samych zależności: wyzwalaczem jest nieudane **leniwe** połączenie Symfony z Redisem (`lazy: true`) w procesie ze stanem między żądaniami; bez `lazy` 0 awarii w 857 tys. żądań; tryb worker pada tak samo (2 z 2). Ten sam skrypt na phpredis 6.4.0RC1: 0 awarii w 3 przebiegach (584–797 tys. żądań) | §6.2, [raport phpredis](../../reports/perf-4-phpredis-6-4-2026-11-30.md) §3 |
| Z12 | limiter koszyka nie otwiera nowego połączenia z Redisem na żądanie (#992) | tak: jedno trwałe połączenie bez `lazy` na wątek (phpredis 6.4.0RC1), 16 klientów Redisa przez całe życie procesu, 0 nowych połączeń na żądanie przy N=32 i w 20 min ciągłego zapisu; phpredis 6.3.0 w buildzie ZTS wyłącza połączenia trwałe, więc otwierał nowe połączenie przy każdym żądaniu z limitem, aż do wyczerpania portów efemerycznych | §6.2, [raport phpredis](../../reports/perf-4-phpredis-6-4-2026-11-30.md) §3–§4 |

Założenia trybu worker (R7), eksperymenty E1–E5 z 2026-12-03 na obrazie `prod`, FrankenPHP 1.13.6, PHP 8.5, lokalny
stos z danymi `seed` (raport worker, § w nawiasie). Czasy z hosta obciążonego innymi stosami są porównawcze.

| # | Założenie | Wynik | Źródło |
|---|---|---|---|
| Z13 | Symfony Runtime obsługuje tryb worker bez własnego kodu | tak: `FrankenPhpWorkerRunner` (`symfony/runtime`) obsługuje żądania w pętli, resetuje usługi `kernel.reset` przy starcie następnego żądania i kończy skrypt po 500 żądaniach (`FRANKENPHP_LOOP_MAX`), a FrankenPHP uruchamia go od nowa w tym samym wątku. Wyjątek, który ucieka z `handle()`, pomija `send()` i `terminate()`, a wątek obsługuje dalej | `vendor/symfony/runtime/Runner/FrankenPhpWorkerRunner.php`, §2 |
| Z14 | stan żądania nie przechodzi do następnego żądania tego samego jądra (klient, token, koszyk, panel, zamówienie) | tak przy resecie usług; po wyłączeniu resetu test izolacji pada (token poprzedniego klienta przechodzi do żądania anonimowego: 200 zamiast 401) | `RequestIsolationInOneKernelTest`, §3 |
| Z15 | trwałe połączenie z #1065 odnawia się po zerwaniu w trybie worker | nie bez R7: obiekt połączenia DBAL żyje w jądrze między żądaniami, więc `connect()` z resetem i ponownym połączeniem nie biegnie; po `pg_terminate_backend` i po restarcie PostgreSQL 16 × 500 na 64. Z zamknięciem połączenia między żądaniami (R7): 0 × 500 w obu scenariuszach, 16 połączeń, ostrzeżenie o zastąpionym połączeniu na każdy wątek | §4 (E1) |
| Z16 | reset sesji (R2) biegnie przy każdym żądaniu z bazą | tak z R7: liczba `DISCARD ALL` i `SET NAMES` równa liczbie żądań z bazą (173 na 173); bez R7 raz na wątek (16) | §4 (E2) |
| Z17 | transakcja pozostawiona przez żądanie nie przechodzi do następnego żądania wątku | tak przy normalnym końcu żądania, błędzie krytycznym i `exit` (wątek startuje od nowa, PDO cofa transakcję). Wyjątek, który ucieka z `handle()`, zostawia transakcję i jej blokady do następnego żądania wątku (najdłużej `idle_in_transaction_session_timeout`, 60 s); bez zamknięcia na początku żądania następne żądanie wykonywało się w tej transakcji: 201 przy zapisie koszyka, 0 wierszy w bazie. Z R7: zapis zachowany | §5 (E3) |
| Z18 | awaria zależności nie kładzie procesu w trybie worker | tak: PostgreSQL, Elasticsearch i Redis w czterech rodzajach awarii (odmowa, zatrzymany kontener, `pause`, `DROP`): proces żyje, 0 × `zend_mm_heap`, po powrocie 0 błędów; w trakcie kody jak w classic (PostgreSQL 500, wyszukiwarka 503, Redis fail open). `DROP` PostgreSQL 60 s: wątki kończą się na `max_execution_time` i startują od nowa, pierwsze żądanie po powrocie czeka na retransmisję TCP (ok. 45 s) | §6 (E4) |
| Z19 | pamięć i połączenia trybu worker są stałe w długim przebiegu | tak: 20 min mieszanego ruchu (produkt, lista, koszyk, zamówienia), 14 338 restartów skryptu: pamięć 169–202 MiB bez trendu (classic 124 MiB, limit 2 GiB), 16 połączeń z PostgreSQL, stała liczba klientów Redisa, 0 awarii; zamówienia z podwójnym `Idempotency-Key` bez rozbieżności | §7 (E5) |

## Rozwiązanie

### R1. Trwałe połączenie tylko w FrankenPHP (D1, D2)

- DBAL `persistent: true` dla żądań HTTP. Konsola i workery Messengera (`PHP_SAPI === 'cli'`) zostają przy połączeniu
  zwykłym: trzymają sesyjne blokady przebudowy i tabele tymczasowe, są długimi procesami z jednym połączeniem, więc
  trwałe PDO nic im nie daje.
- Wybór według parametru frameworka `%kernel.runtime_mode.web%` (liczony z `PHP_SAPI`, nadpisywalny w teście)
  wstrzykiwanego do middleware sterownika, nie zmienną środowiska: komendy uruchamiane `exec` w kontenerze API
  (migracje, `catalog:reindex`) mają to samo środowisko co serwer HTTP, a muszą dostać połączenie zwykłe. Parametr
  `app.database.persistent_connections` w `services.yaml` przyjmuje tę wartość, a w środowisku `test` jest `false`:
  klient `WebTestCase` ustawia tryb web w procesie CLI, którego połączenie jest jedyną transakcją DAMA, a reset by ją
  zakończył. Trwałe połączenie testują testy middleware i test na prawdziwym FrankenPHP.

### R2. Reset sesji przy zestawieniu połączenia (D3)

- Middleware sterownika (pod middleware limitów czasu) przy każdym `connect()` żądania: najpierw `DISCARD ALL`, potem
  `SET NAMES` i limity PERF-1. `charset` nie idzie do sterownika PDO, bo ten wysyła `SET NAMES` przed resetem (Z7).
- Błąd utraty połączenia (SQLSTATE klasy `08`, `57P0x`, komunikat libpq o zamkniętym, zresetowanym albo zerwanym gnieździe) przy resecie:
  jedno ponowne zestawienie, ostrzeżenie w logu (kanał `database`, w `prod` zapisywany zawsze, poza buforem
  `fingers_crossed`, bo żądanie potem się udaje), reset na nowym połączeniu. Żadna instrukcja żądania jeszcze się nie
  wykonała, więc nic nie jest powtarzane. Każdy inny błąd i drugi błąd z rzędu kończą żądanie błędem.
- Inaczej niż dziś połączenie po takim błędzie nie znika z końcem żądania: jeśli libpq nie uzna go za martwe, wraca
  do następnego żądania wątku. Dlatego reset idzie przy każdym zestawieniu, a nie tylko po błędzie, i jest pierwszą
  instrukcją; sesja z transakcją otwartą surowym `BEGIN`, o której PDO nie wie, dostaje `ROLLBACK` przed `DISCARD ALL`
  (`DISCARD ALL` w transakcji kończy się błędem; Z2 pokazuje, że PDO cofa ją sam, test P4 to potwierdza).
- Instrukcji biznesowej, transakcji ani komendy nie ponawia się nigdy (błąd w trakcie transakcji albo przy `COMMIT`
  kończy żądanie błędem; powtórzenie należy do klienta z kluczem idempotencji).

### R3. Miejsca ścieżki awaryjnej listy panelu (D4)

- `PostgresFallbackSlots` bierze miejsce `pg_try_advisory_xact_lock` w transakcji obejmującej zapytanie listy
  (uzgodnione z PERF-3, która tego pliku nie zmienia). Blokada znika z końcem transakcji, także przy błędzie
  krytycznym i przy cofnięciu przez PDO; `DISCARD ALL` jest wtedy drugą linią obrony, nie jedyną.

### R4. Redis i stabilność procesu (#992, D6)

- Warunek wejścia A: zapis koszyka nie otwiera nowego połączenia z Redisem na żądanie (#992) i przyczyna awarii
  `zend_mm_heap corrupted` z Z11 jest ustalona i usunięta albo wykluczona testem, który ją odtwarza (P10).
- Wyzwalacz jest odtworzony (Z11): nieudane leniwe połączenie z Redisem limitera na phpredis 6.3.0; na 6.4.0RC1 ten
  sam skrypt nie pada. Limitery mają jedno połączenie bez `lazy`, trwałe, wspólne dla blokady i licznika
  (`rate_limiter.redis_connection`, `config/packages/lock.yaml` i `rate_limiter.yaml`), jedno na wątek FrankenPHP:
  w trybie klasycznym obiekt połączenia ginie z końcem żądania, a połączenie przeżywa w puli trwałych połączeń
  phpredis. phpredis 6.3.0 w buildzie ZTS wyłącza połączenia trwałe, więc obraz API ma phpredis 6.4.0 przypięte
  wersją i skrótem archiwum PECL (`apps/api/Dockerfile`; P9, odmowa połączenia i P11 na tej wersji:
  [raport](../../reports/phpredis-6-4-0-2026-12-27.md)). Połączenie wzięte z puli dostaje limit odczytu DSN, który je
  bierze; limitery mają jeden DSN, żeby wątek miał jedno połączenie z Redisem.
  Przyczyna awarii w phpredis 6.3.0 nie jest potwierdzona w kodzie, więc warunek P10 obejmuje każdą nieudaną próbę
  połączenia pod ruchem: także PostgreSQL niedostępny dłużej niż jedno zerwanie i Elasticsearch.
- Zmiana połączenia limitera (D6) zachowuje to, co dziś gwarantują `config/packages/rate_limiter.yaml`, `lock.yaml`
  i `RateLimitGate` (bramka limiterów tras, którą woła `RateLimitSubscriber`; P11):
  - semantykę limitera: te same limity, okna, klucze (`guest:<adres>`, `customer:<sub>`), blokada klucza z czekaniem
    najwyżej 300 ms, 429 z `Retry-After` przy przekroczeniu i przy zajętym kluczu;
  - fail open (HARDENING D7, ABUSE-LIMITS D1): błąd Redisa na każdym etapie (zestawienie połączenia, blokada, licznik,
    zwolnienie blokady) przepuszcza żądanie bez limitu z ostrzeżeniem w kanale `cache`, nigdy 5xx. Połączenie
    zestawiane od razu rzuca błąd przy tworzeniu usługi z lokatora limiterów (`RateLimitRedis`), więc
    `RateLimitGate` pobiera limiter w tym samym `try` co blokadę i obsługuje go tak samo;
  - brak połączenia z Redisem na trasach bez limitu: połączenie powstaje dopiero przy pierwszym użyciu limitera
    w żądaniu (lokator usług `RateLimitGate`), nie przy budowie jądra ani w innym subskrybencie. Wyjątek:
    wznowienie połączenia, które padło w tym wątku (`ReopeningRedis`, niżej).
- Limity wracają razem z Redisem. phpredis 6.4.0 nie wznawia połączenia, którego polecenie się nie powiodło: każde
  następne polecenie tego obiektu kończy się od razu błędem, a w trybie worker i w workerach Messengera obiekt żyje
  dłużej niż jedno żądanie albo wiadomość. Dlatego połączenie to `ReopeningRedis`, a reset usług (tag `kernel.reset`,
  przed następnym żądaniem i po wiadomości) łączy je ponownie; działające połączenie zostaje bez zmian. W czasie
  awarii wątek, który miał połączenie, próbuje je wznowić także przed żądaniem trasy bez limitu, najwyżej przez limity
  czasu DSN (50 ms na połączenie i 50 ms na odczyt).
- Połączenie trwałe z Redisem przenosi stan między żądaniami wątku tak jak PDO: żądanie przerwane błędem
  krytycznym między wysłaniem polecenia a odczytem odpowiedzi nie może zostawić następnemu żądaniu nieodczytanej
  odpowiedzi (P11).
- Jeśli P10 nie przejdzie po tej zmianie, A się nie wdraża, a decyzja wraca do właściciela. Tryb worker nie jest
  obejściem: pada tak samo.
- `tcp_tw_reuse` i zakres portów w podzie API nie są rozwiązaniem: ukrywają #992 i nie chronią przed odmową
  połączenia (awaria Redisa).

### R5. Budżet połączeń

- API trzyma stale do 32 połączeń na pod (po jednym na wątek), nie tylko w trakcie żądań. Budżet połączeń (API 32,
  workery 7, `worker-indexing` do 8, Keycloak 20, joby i rezerwa: razem 79 ze 150) jest w komentarzu `postgres` w
  `values.yaml`; `max_connections` to 150 (`infra/postgres/postgresql.conf`). W trakcie wdrożenia API, gdy stary i nowy
  pod działają naraz, połączeń jest 2 × 32, razem 111 ze 150 (zapas 39).

### R6. Połączenia HTTP z Elasticsearchem (D8)

- Każde żądanie HTTP API buduje klientów Elasticsearcha od nowa (jądro Symfony powstaje przy każdym żądaniu), więc
  bez R6 każde żądanie listy otwiera nowe połączenie TCP, a gniazdo po nim zostaje 60 s w `TIME_WAIT` po stronie API.
  Przy ok. 470 żądaniach z wyszukiwarką na sekundę na pod wyczerpuje to porty efemeryczne (`ip_local_port_range`)
  i kolejne listy dostają 503 `search_unavailable` `cause=connection`, w obu trybach (raport wariantu A, §4.3).
- W trybie web (`app.search.persistent_connections: '%kernel.runtime_mode.web%'`) klienci z
  `ElasticsearchClientFactory` używają trwałej pamięci połączeń cURL (`extra.use_persistent_connections` klienta
  `symfony/http-client`, czyli `curl_share_init_persistent` z PHP 8.5): jedno połączenie na wątek FrankenPHP przez
  życie procesu, bez resetu na żądanie. Martwe połączenie (restart Elasticsearcha) cURL wykrywa przed ponownym
  użyciem i zestawia nowe; limity czasu (`app.search.connect_timeout`, limit odczytu) i brak ponowień klienta
  się nie zmieniają.
- Konsola i workery nie używają trwałych połączeń: trzymają swoich klientów przez całe życie procesu, a proces
  rozwidlony (`pcntl_fork` w testach współbieżności) dzieliłby gniazdo z rodzicem. Z tego samego powodu środowiska
  `test` i `test_oidc` mają je wyłączone, a trwałe połączenie sprawdza test fabryki.

### R7. Tryb worker FrankenPHP (D5, D9)

- API działa w trybie worker FrankenPHP: `public/index.php` przez Symfony Runtime (`FrankenPhpWorkerRunner`), jądro
  i kontener usług żyją przez 500 żądań wątku, potem skrypt startuje od nowa (Z13). Obejmuje całe API, odczyty i zapisy.
- Tryb wybiera zmienna `API_PHP_MODE`, czytana przez Caddyfile przy starcie serwera: `worker` (domyślny w obrazie
  i chartcie, `api.phpMode` w `values.yaml`), `worker-dev` (compose: obserwuje kod i konfigurację i restartuje wątki po
  zmianie) i `classic` (tryb klasyczny, jądro na każde żądanie). Każdy tryb to plik
  `apps/api/docker/frankenphp/php-<tryb>.caddy`; nieznana wartość zatrzymuje start serwera. Wyłączenie trybu worker to
  `api.phpMode: classic` (albo `API_PHP_MODE=classic` w compose) i restart, bez zmiany obrazu.
- `worker-dev` uruchamia Symfony Runtime z `APP_RUNTIME_OPTIONS={"error_handler":false}`. Obsługa błędów Runtime przy
  `APP_DEBUG` ustawia `display_errors = 1` raz na skrypt workera, a ostrzeżenie PHP o ciele ponad `post_max_size`
  powstaje w trybie worker przy odczycie następnego żądania (w `classic` przed startem aplikacji). Wypisane do
  odpowiedzi wysłałoby 200 przed 422 uploadu i zakończyło skrypt. Bez tej obsługi zostaje `display_errors = Off`
  z `app.ini`, a jądro rejestruje własną obsługę błędów. `worker` (`APP_DEBUG=0`) ma `display_errors = 0` bez zmian.
- `api-profiler` działa zawsze w `classic`: SPX w trybie worker profilowałby cały skrypt workera, nie żądanie.
- Tryby `worker`, `worker-dev` i `classic` mają 32 wątki żądań (`num` workera albo `num_threads`), które wyznaczają udział API
  w budżecie połączeń (R5, P6).
  FrankenPHP dodaje do workera jeden wątek klasyczny (`num_threads 1`) dla skryptów spoza workera; API ich nie ma.
- Stan żądania czyści reset usług Symfony (`kernel.reset`, Z14). Usługa, która trzyma stan żądania, implementuje
  `ResetInterface` albo ma tag `kernel.reset` (`apps/api/CLAUDE.md`).
- Encje: reset obejmuje tylko usługi już utworzone w jądrze wątku, a `EntityManager` czyści rejestr Doctrine (usługa
  `doctrine`). `CloseConnectionBetweenRequests` bierze połączenie z `ManagerRegistry`, więc rejestr istnieje od
  pierwszego żądania wątku, także zakończonego w routerze, i każde następne żądanie zaczyna z pustym `EntityManagerem`.
- Połączenie z PostgreSQL: `CloseConnectionBetweenRequests` zamyka połączenie DBAL ostatnim słuchaczem
  `kernel.terminate` i pierwszym słuchaczem każdego głównego żądania. Następne użycie bazy wywołuje `connect()`, więc
  trwałe PDO wraca z puli wątku z resetem sesji i jednym ponownym połączeniem z R2 jak w trybie klasycznym (Z15, Z16).
  Zamknięcie na początku żądania obsługuje wyjątek, który ucieka z `handle()` bez `terminate` (Z13): jego transakcję
  cofa PDO przy zamknięciu, zamiast przejąć instrukcje następnego żądania (Z17). Do tego czasu transakcja i jej blokady
  czekają na następne żądanie wątku, najdłużej `idle_in_transaction_session_timeout` (60 s, PERF-1). Profil limitów
  czasu takiego żądania (`DatabaseTimeouts`) kończy reset usług, więc nie przechodzi na następne żądanie, które odpada
  w routerze przed ustawieniem własnego.
- Tylko w trybie web (`app.database.persistent_connections`): konsola i workery Messengera resetują usługi po każdej
  wiadomości i trzymają zwykłe połączenie, którego zamknięcie kosztowałoby nowe zestawienie przy każdej wiadomości.
- Redis (R4) i Elasticsearch (R6) mają już połączenia trwałe na wątek, które przeżywają koniec żądania; tryb worker ich
  nie zmienia.

## Wymagania

| # | Wymaganie | Sprawdzenie |
|---|---|---|
| P1 | przepustowość API strony produktu i koszyka (odczyt i zapis) co najmniej ×3 względem trybu klasycznego (linia bazowa: D7) w każdym z 3 sparowanych powtórzeń w konfiguracji (a); konfiguracja (b) zmierzona tak samo, a wynik poniżej ×3 w (b) przy spełnionym (a) przechodzi do decyzji właściciela (D7) | k6 z raportu na `server`, N=32, po PR #992 i bez `tcp_tw_reuse`; przebiegi classic i A na przemian w jednym oknie; classic z tego samego obrazu przez nakładkę konfiguracji montowaną w kontenerze (wzór `proto/zz_persistent.yaml` raportu), bez przełącznika w kodzie; raport podaje rewizję, `cpuset` każdego kontenera i łączny CPU API i PostgreSQL na żądanie |
| P2 | p95 przy N=1 nie gorsze niż w trybie klasycznym | jak P1 |
| P3 | PostgreSQL: (a) **w trakcie niedostępności** (odmowa połączenia i zatrzymany kontener, P10) żądania wymagające bazy dostają te same kody odpowiedzi co tryb klasyczny tej samej rewizji w tym samym scenariuszu, trasy bez bazy (`/health`) 200, proces API działa; (b) **po przywróceniu**, gdy PostgreSQL przyjmuje połączenia: 0 odpowiedzi 5xx od pierwszego żądania, także po zerwaniu wszystkich połączeń API bez restartu (`pg_terminate_backend`), i najwyżej `num_threads` połączeń API | (a) i (b): `resilience.sh` z przebiegiem classic jako odniesieniem, raport podaje rozkład kodów obu trybów w trakcie i po; test integracyjny middleware z `pg_terminate_backend`; restart poda Postgresa na k3d (b) |
| P4 | stan sesji (ustawienie, blokada sesyjna, tabela tymczasowa, transakcja otwarta surowym `BEGIN`) pozostawiony przez żądanie nie jest widoczny w następnym | test integracyjny middleware z trybem web wymuszonym w teście: dwa zestawienia trwałego połączenia w jednym procesie |
| P5 | blokada ścieżki awaryjnej nie przeżywa żądania przerwanego błędem krytycznym | test HTTP na FrankenPHP (błąd krytyczny w procesie PHPUnit kończy cały przebieg): żądanie przerwane po wzięciu miejsca, potem `pg_locks` bez blokady doradczej |
| P6 | API ma najwyżej tyle połączeń z PostgreSQL na pod, ile wątków żądań, a ta liczba zgadza się z budżetem połączeń w każdym trybie (R7) | `pg_stat_activity` w pomiarze i na k3d; test w `make -C infra/k8s check`: każdy plik trybu `php-*.caddy` ma tę samą liczbę wątków żądań (`num` workera albo `num_threads`), równą udziałowi API w komentarzu budżetu `values.yaml`, bez `max_threads`; tryb domyślny Caddyfile, compose, API i `api-profiler` w renderach chartu to pliki obrazu, a `api-profiler` ma `classic` |
| P7 | konsola i workery nie używają trwałych połączeń | test jednostkowy middleware dla obu wartości trybu web |
| P8 | W13 po pomiarach z zapisami, W14 (2 h przy 70% przepustowości) | skrypty programu na `server` |
| P9 | 0 nowych połączeń z Redisem na żądanie w stanie ustalonym i 0 błędów połączenia z Redisem przy przepustowości zapisu koszyka z P1, bez `tcp_tw_reuse` | licznik `total_connections_received` Redisa i log API w pomiarze |
| P10 | awaria zależności ścieżki HTTP przy N=32 (Redis przy zapisie koszyka, PostgreSQL, Elasticsearch przy liście) w trzech rodzajach: **odmowa połączenia**, **timeout sieciowy** (pakiety bez odpowiedzi) i **powrót zależności**; we wszystkich: 0 × `zend_mm_heap` i `SIGSEGV`, kontener API nie kończy się ani nie restartuje, odpowiedzi jak w trybie klasycznym tej samej rewizji (Redis: fail open, P11) | kryteria w tabeli P10 niżej; każdy przebieg ma odniesienie classic w tym samym scenariuszu |
| P11 | zmiana połączenia limitera (D6) zachowuje semantykę limitera, fail open i brak połączenia z Redisem na trasach bez limitu, poza wznowieniem połączenia, które padło (R4) | testy semantyki limiterów (`RedisRateLimitTest`, `RateLimitLockTest`, testy 429) bez zmian asercji; asercje konfiguracji `RateLimitConfigurationTest`: jedno połączenie bez `lazy` dla blokady i puli, tworzone tylko przez lokator limiterów; komentarze `rate_limiter.yaml` i `lock.yaml` opisują nowe połączenie; test fail open dla błędu zestawienia połączenia (Redis niedostępny przed pierwszym użyciem limitera); test, że żądanie trasy bez limitu nie tworzy usługi połączenia limitera; pomiar na FrankenPHP: żądanie przerwane błędem krytycznym w trakcie wywołania limitera, potem następne żądanie tego wątku liczy poprawnie; P10 dla Redisa |
| P12 | w trybie web klienci kolejnych żądań jednego wątku nie otwierają nowego połączenia z Elasticsearchem, a lista przy N=32 bez awarii daje 0 × 503 `cause=connection` przy przepustowości A bez `tcp_tw_reuse`; konsola i workery bez trwałych połączeń | test integracyjny `ElasticsearchConnectionReuseTest` (licznik `http.total_opened` węzła, obie wartości opcji); `es-time-wait.sh` z raportu wariantu A na obrazie `prod`: gniazda `TIME_WAIT` API do Elasticsearcha i przyczyny 503 |
| P13 | w trybie worker kolejne żądania jednego jądra nie widzą stanu poprzednich: tożsamości i tokenu, koszyka, odpowiedzi panelu, zamówienia | `RequestIsolationInOneKernelTest` (jedno jądro bez restartu, jak wątek workera: koszyki dwóch klientów, anonim, panel, token klienta w panelu, zamówienie gościa i klienta); E2E na stosie z trybem worker |
| P14 | w trybie worker połączenie z PostgreSQL przechodzi przez reset sesji (R2) przy każdym żądaniu z bazą, po zerwaniu i restarcie PostgreSQL 0 × 5xx, a transakcja pozostawiona przez żądanie (także po wyjątku spoza jądra) nie przechodzi do następnego | test jednostkowy `CloseConnectionBetweenRequests` (zamknięcie przy `terminate` i na początku głównego żądania, nie w pod-żądaniu, nie poza trybem web); E1–E3 raportu worker |
| P15 | tryb worker: P3 (b) i kryteria P10 jak tryb klasyczny tej samej rewizji, proces żyje; pamięć i połączenia (PostgreSQL, Redis) stałe w długim przebiegu z restartami skryptu | E4 i E5 raportu worker; na serwerze bez pomiaru |
| P16 | tryb wyłącza się konfiguracją bez zmiany obrazu | `api.phpMode: classic` / `API_PHP_MODE=classic`; test P6 sprawdza, że każdy tryb z konfiguracji ma plik w obrazie |
| P17 | w trybie worker encja odczytana w jednym żądaniu nie przechodzi do następnego, bez względu na to, jakich usług użyło pierwsze | `EntityManagerClearedBetweenRequestsTest` (jedno jądro bez debug, żądania zakończone w routerze) |

Kryteria P10 według rodzaju awarii. Odmowa połączenia kończy się od razu, więc liczy się liczba nieudanych prób;
timeout trwa tyle, ile limit czasu, więc liczy się czas trwania i zajęcie wątków; powrót sprawdza stan po awarii.

| Rodzaj | Jak wywołać (bez nowej infrastruktury) | Kryterium |
|---|---|---|
| odmowa połączenia | `ECONNREFUSED`: adres działającego kontenera bez tej usługi (jak w odtworzeniu Z11) albo `iptables -j REJECT --reject-with tcp-reset` w przestrzeni sieciowej zależności (kontener narzędziowy `--network container:<zależność>`); raport podaje errno z logu API | 3 przebiegi na zależność, każdy co najmniej 100 tys. nieudanych połączeń (awaria Z11 wystąpiła po 4 tys., a raz nie wystąpiła po 55 tys.); Redis: zapisy koszyka 2xx bez limitu; PostgreSQL i Elasticsearch: kody jak classic |
| zatrzymany kontener | `docker stop` zależności: nazwa znika z DNS Dockera, więc to błąd `getaddrinfo`, inna ścieżka niż odmowa | 1 przebieg na zależność po 3 min; proces żyje, kody jak classic |
| timeout sieciowy | `iptables -j DROP` w przestrzeni sieciowej zależności (jak wyżej): brak zestawienia i brak potwierdzeń danych | 3 przebiegi na zależność po 10 min; Redis i Elasticsearch: każde żądanie kończy się nie później niż w classic w tym samym scenariuszu (Redis: limity DSN 50 ms, Elasticsearch: `app.search.connect_timeout` i limit odczytu); PostgreSQL: zob. niżej; trasy bez tej zależności odpowiadają, gdy są wolne wątki; raport podaje liczbę prób zakończonych timeoutem |
| zawieszona zależność | `docker pause`: jądro przyjmuje połączenie i potwierdza dane, proces nie odpowiada; limity TCP i keepalive nie działają | 1 przebieg na zależność po 5 min; proces API żyje (wątki mogą czekać do wznowienia, w classic tak samo przy PostgreSQL, który nie ma limitu czasu połączenia), po wznowieniu kryteria wiersza „powrót” |
| powrót zależności | wznowienie po każdym z powyższych | Redis: od pierwszej sekundy po powrocie limiter liczy (licznik w Redisie rośnie, 429 po przekroczeniu w teście z niskim limitem), połączeń API z Redisem najwyżej `num_threads` i 0 nowych na żądanie (P9); PostgreSQL: P3 (b); Elasticsearch: lista wraca na ścieżkę wyszukiwarki; we wszystkich 0 × 5xx po powrocie |

PostgreSQL przy timeoucie sieciowym: główne połączenie nie ma `connect_timeout` ani limitu TCP (`git grep`
2026-11-30), więc w trybie klasycznym zestawienie czeka na limit SYN jądra (ok. 2 min). Połączenie trwałe jest już
zestawione, a jego pierwsza instrukcja (reset sesji) czeka na retransmisje TCP, domyślnie do kilkunastu minut
(`tcp_retries2`). Parametrów libpq `tcp_user_timeout` i `keepalives` nie da się ustawić przez `doctrine.yaml`:
sterownik PDO PgSQL DBAL 4.5 przekazuje do DSN tylko `host`, `port`, `dbname`, `ssl*`, `application_name`
i `gssencmode` (`Driver/PDO/PgSQL/Driver.php::constructPdoDsn`). Kryterium PostgreSQL w tym wierszu: proces API żyje,
po przywróceniu sieci P3 (b), a raport podaje czas oczekiwania wątków w classic i A. Gdy A trzyma wątki istotnie
dłużej niż classic, decyzja wraca do właściciela; limity czasu bazy należą do PERF-1, a PERF-4 ich nie zmienia
(granice).

## Decyzje

Właściciel przyjął D1–D7 i podział na dwa PR-y 2026-11-30, a 2026-12-03 skierował do wdrożenia tryb worker całego API
z przełącznikiem w konfiguracji (D5 w obecnym brzmieniu, R7); D9 to decyzja techniczna sesji.

| # | Decyzja | Rekomendacja | Odrzucona alternatywa |
|---|---|---|---|
| D1 | jak włączyć trwałe połączenia tylko w serwerze HTTP | `%kernel.runtime_mode.web%` wstrzykiwany do middleware sterownika (R1) | zmienna środowiska: komendy `exec` w kontenerze API dostałyby trwałe połączenie |
| D2 | czy PERF-4 kontynuować wariantem A | tak, warunkowo (D6): produkt ×7,6, odczyt koszyka ×5,1; zapis koszyka ×3,1 średnio, ale ×2,97 i ×3,20 w powtórzeniach, czyli na granicy, do potwierdzenia po #992 (P1); poprawność zamówień zachowana w próbie | rezygnacja z PERF-4: koszt połączenia to 60–70% czasu żądania i 3–5 ms CPU PostgreSQL na żądanie |
| D3 | reset sesji | `DISCARD ALL` przy każdym zestawieniu żądania z jednym ponownym połączeniem (R2); 0,06 ms | reset tylko wybranych ustawień: każde nowe `SET` albo blokada sesyjna w kodzie stałaby się ukrytym wyciekiem między żądaniami |
| D4 | blokady `PostgresFallbackSlots` | transakcyjne, w PR PERF-4 (R3) | sesyjne z `finally`: błąd krytyczny zostawia blokadę na wątku do jego końca |
| D5 | tryb worker | po wdrożeniu A i D6 (phpredis 6.4.0RC1 usunął awarię z Z11, Z18): tryb worker dla całego API, domyślny, z przełącznikiem (R7). Lokalnie CPU żądania spada ok. ×1,8–2 (lista 6,5 → 3,7 ms, produkt 2,6 → 1,4 ms, drzewo kategorii 3,1 → 1,5 ms, pomiary sesji PERF) | zostanie przy A: zostawia ok. połowę CPU żądania na budowę jądra przy każdym żądaniu |
| D9 | połączenie z PostgreSQL w trybie worker | zamknięcie połączenia DBAL przy `terminate` i na początku głównego żądania (R7), żeby każde żądanie przeszło przez `connect()` z resetem i ponownym połączeniem z R2 | sam `kernel.reset` (np. `doctrine.dbal.connection` jako usługa resetowana): Messenger resetuje usługi po każdej wiadomości, a reset nie działa przy wyjątku spoza jądra (Z13, Z17); `FRANKENPHP_RESET_KERNEL` (nowe jądro na każde żądanie): przywraca budowę kontenera na żądanie, którą tryb worker usuwa (nie mierzone) |
| D6 | kolejność | najpierw osobny PR (#992): połączenia limitera z Redisem bez `lazy`, jedno na wątek, z odtworzeniem awarii z Z11 i P9, P10 (Redis), P11 na trybie z trwałym PDO; zachowuje semantykę limitera, fail open i brak połączeń z Redisem na trasach bez limitu (R4). Dopiero potem PR wariantu A. Gdy P10 nie przejdzie, A się nie wdraża i decyzja wraca do właściciela | A bez tego: niedostępność Redisa kładzie cały proces API zamiast przepuścić żądania bez limitu |
| D7 | linia bazowa kryterium ×3 | tryb klasyczny na tym samym stosie `server`, po naprawie #992, przy identycznej rewizji (obraz PR wariantu A, w linii bazowej jedyną różnicą jest `persistent: false`) i identycznej konfiguracji zasobów obu trybów, w dwóch konfiguracjach: (a) API na 8 rdzeniach na wyłączność, pozostałe usługi poza nimi (topologia raportu); (b) wspólny budżet 8 vCPU jak na worf.pl: API, PostgreSQL, Redis i Elasticsearch na tych samych 8 rdzeniach (`cpuset` kontenerów), k6 poza nimi. Kryterium ×3 rozstrzyga (a) (P1); (b) mierzy się i ocenia tak samo, a wynik (b) poniżej ×3 przy spełnionym (a) wraca do właściciela. Przewidywanie z danych raportu (§5): łączny CPU API i PostgreSQL na zapis koszyka spada ×3,1 przy N=32 i ×2,3–2,5 przy N=1, więc w (b), gdzie wszystkie usługi dzielą rdzenie, zapis koszyka wypadnie przy ×3 albo poniżej. PERF-0 nie mierzył zapisu koszyka ani nie nasycił API, więc nie daje linii bazowej przepustowości. Kryterium w planie programu odsyła do tej decyzji | linia bazowa PERF-0 z worf.pl: nie ma w niej przepustowości zapisu, a jej uzupełnienie wymaga pomiaru na serwerze |
| D8 | połączenia HTTP z Elasticsearchem w A (2026-12-02: A nie wchodzi bez tej zmiany, obie w jednym PR i jednym wdrożeniu) | trwała pamięć połączeń cURL z PHP 8.5 przez opcję `symfony/http-client`, tylko w trybie web (R6), bez nowej zależności | `tcp_tw_reuse` albo szerszy zakres portów w podzie (ukrywają przyczynę, R4); własna pula połączeń albo inny klient HTTP (nowy kod albo zależność) |

## Założenia bez potwierdzenia

- Restart poda PostgreSQL na k3d (inny adres IP poda, DNS Service): P3 na klastrze.
- W14 na `server`: bez pomiaru.
- Topologia: w pomiarach przygotowania API miało 8 rdzeni na wyłączność, a PostgreSQL liczył poza nimi; na worf.pl
  wszystkie usługi dzielą 8 vCPU. Zysk przy N=32 częściowo wynika z rywalizacji wątków w trybie klasycznym na tej
  topologii, dlatego P1 mierzy też konfigurację (b) z D7; potwierdzenia na serwerze nie było.
- Kryterium ×3 nie jest jednoznacznie spełnione: zapis koszyka ×2,97 i ×3,20 zmierzono przed #992,
  z `tcp_tw_reuse` i tylko w konfiguracji (a). Raportu z pomiaru P1 po #992 nie ma w `docs/reports/`.
- worf.pl: bez pomiaru akceptacyjnego, także trybu worker (przepustowość, W13, W14, pamięć poda); program wydajności
  zakończył się 2026-12-23 (`docs/features/performance-program/spec.md`, „Stan wymagań”).
- Osierocone procesy PostgreSQL po zerwaniu połączenia tylko po stronie API (E4, odmowa przez `iptables`): PostgreSQL
  ma `tcp_keepalives_idle` 0 (systemowe 2 h), więc proces drugiej strony zostaje do tego czasu; dotyczy połączeń
  trwałych w obu trybach. Należy do PERF-1 (`max_connections`, parametry PostgreSQL).
