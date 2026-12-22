# Tryb worker FrankenPHP dla całego API: eksperymenty E1–E5 (2026-12-03)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Raport do R7 i D5, D9 w [`docs/features/api-runtime/spec.md`](../features/api-runtime/spec.md). Rewizja: `develop`
`480b3f61` ze zmianami gałęzi `claude/frankenphp-worker-mode` (pliki trybów, `CloseConnectionBetweenRequests`);
obraz `prod` API zbudowany z tej rewizji (`4986e8e6d224`), do próby kontrolnej obraz `prod` tej samej bazy bez zmian
gałęzi uruchomiony z konfiguracją workera. FrankenPHP 1.13.6, PHP 8.5.13 ZTS, Symfony Runtime 8, phpredis 6.4.0RC1.

Środowisko: lokalny stos compose (`fpworker`) z danymi `seed`; jeden kontener API `prod` z limitem pamięci 2 GiB
w sieci stosu, 16 wątków żądań. Host był w tym czasie obciążony innymi stosami (load 10–17), więc **czasy
i przepustowość są wyłącznie porównawcze**; wnioski dotyczą poprawności, stabilności procesu, pamięci i połączeń.
Przyrost wydajności trybu worker opisują lokalne pomiary sesji PERF (CPU żądania: lista 6,5 → 3,7 ms, produkt
2,6 → 1,4 ms, drzewo kategorii 3,1 → 1,5 ms); ten raport ich nie powtarza. Pomiar na serwerze należy do PERF-9.

Skrypty i surowe wyniki: `frankenphp-worker-mode-2026-12-03/` (`scripts/`, `results/`). Skrypty czytają `api.env`
obok siebie (środowisko kontenera API stosu z `APP_ENV=prod`, `APP_DEBUG=0` i `CLIENT_IP_HEADER`, poza repo, bo zawiera
sekrety) i katalog `b/` z `bench.js`, `sum.py` i listami danych z `perf-4-variant-a-2026-12-01/measurement/`. Ruch generuje `bench.js` z raportu PERF-4
(`perf-4-variant-a-2026-12-01/`), awarie wywołuje się jak w P10 (`iptables` w przestrzeni sieciowej zależności,
`docker stop`, `docker pause`).

## 1. Wynik w skrócie

- **Symfony Runtime i `kernel.reset` wystarczają do izolacji stanu żądań** (§2, §3): test na jednym jądrze z
  przeplatanymi żądaniami dwóch klientów, gościa i panelu przechodzi, a po wyłączeniu resetu usług pada (token
  poprzedniego klienta przechodzi do żądania anonimowego).
- **Trwałe połączenia z #1065 nie działają w trybie worker bez zmiany** (§4): obiekt połączenia DBAL żyje w jądrze,
  więc reset sesji i ponowne połączenie z R2 nie biegną; po zerwaniu połączeń 16 × 500 na 64 żądania. Zamknięcie
  połączenia między żądaniami (`CloseConnectionBetweenRequests`) przywraca zachowanie trybu klasycznego: 0 błędów,
  reset sesji przy każdym żądaniu, 16 połączeń.
- **Wyjątek, który ucieka z jądra, zostawiał transakcję następnemu żądaniu wątku** (§5): zapis koszyka dostawał 201,
  a w bazie nie było wiersza. Zamknięcie połączenia na początku głównego żądania naprawia to (zapis zachowany).
- **Awarie PostgreSQL, Elasticsearcha i Redisa** (§6): proces żyje, 0 × `zend_mm_heap`, w trakcie te same kody co
  w trybie klasycznym, po powrocie 0 błędów.
- **Długi przebieg** (§7): 20 min mieszanego ruchu, 7,2 mln żądań i 14 338 restartów skryptu workera: pamięć
  kontenera 169–202 MiB bez trendu (classic: 124 MiB), 16 połączeń z PostgreSQL, stała liczba klientów Redisa, 0 awarii.
- **E2E** (§8): 483 testy na stosie z API w `worker-dev`: 480 przechodzi, 3 pominięte (tylko sklep produkcyjny), 0 nieoczekiwanych zakończeń workera. Po drodze wyszły dwa problemy trybu `worker-dev`, oba poprawione: ostrzeżenie o `post_max_size` wypisywane do odpowiedzi i dwa wyścigi w testach panelu.

## 2. Symfony Runtime w trybie worker

Odczytane z `vendor/symfony/runtime/Runner/FrankenPhpWorkerRunner.php` i `SymfonyRuntime.php`:

- pętla `frankenphp_handle_request`, w każdym obrocie `handle()`, `send()`, `terminate()`; `Kernel::boot()` przy
  następnym żądaniu woła `services_resetter` (usługi z tagiem `kernel.reset`);
- po 500 żądaniach (`FRANKENPHP_LOOP_MAX`) skrypt się kończy, a FrankenPHP uruchamia go od nowa w tym samym wątku
  (metryka `frankenphp_worker_restarts`);
- wyjątek z `handle()` ucieka z wywołania zwrotnego przed `send()` i `terminate()`: FrankenPHP go raportuje, a wątek
  obsługuje dalej to samo jądro; wyjątek z `terminate()` kończy skrypt (restart wątku);
- przy `handle_all_throwables: true` jądro zamienia wyjątki kontrolerów i słuchaczy na odpowiedź, więc z `handle()`
  ucieka tylko wyjątek obsługi błędu albo spoza jądra.

## 3. Izolacja stanu (P13)

`apps/api/tests/Functional/Shared/RequestIsolationInOneKernelTest.php`: klient testowy bez restartu jądra
(`disableReboot`), czyli cykl wątku workera: reset usług na początku następnego żądania i `terminate`. Przeplatane
żądania: koszyki dwóch klientów (`/api/v1/me/cart`), anonim (401), panel z tokenem personelu (200), z tokenem klienta
(401) i bez tokenu (401), zamówienie gościa (z `accessToken`), potem zamówienie klienta (bez `accessToken`, dane
kontaktowe tego żądania), lista i szczegół zamówień drugiego klienta (pusta, 404), koszyk drugiego klienta bez zmian.

- Wynik: 1 test, 38 asercji, OK.
- Próba mutacyjna: wyłączony `services_resetter->reset()` w `Kernel::boot()` (kopia `vendor` w kontenerze, potem
  przywrócona): test pada na „Response status code is 401”, dostał 200 (token klienta z poprzedniego żądania).

Istniejące testy koszyka i zamówień (`CartEndpointTestTrait`) też używają jądra bez restartu, więc cały zestaw
funkcjonalny tych modułów biegnie w cyklu workera.

## 4. Połączenia z PostgreSQL (E1, E2; P14)

E1 (`e1.sh`): 64 równoległe żądania strony produktu rozgrzewają 16 wątków, `pg_terminate_backend` wszystkich połączeń
API, 2 × 64 żądania; restart PostgreSQL, 2 × 64 żądania.

| Obraz | po `pg_terminate_backend` | po restarcie PostgreSQL | połączenia API po |
|---|---|---|---|
| bez zmian gałęzi, tryb worker (kontrola) | 48 × 200, 16 × 500; potem 64 × 200 | 48 × 200, 16 × 500; potem 64 × 200 | 16 |
| gałąź, tryb worker | 64 × 200, 64 × 200 | 64 × 200, 64 × 200 | 16 `idle` |
| gałąź, tryb `classic` | 64 × 200, 64 × 200 | 64 × 200, 64 × 200 | 16 `idle` |

Na gałęzi każde zastąpione połączenie daje ostrzeżenie „A dead persistent database connection was replaced.” (32 na
dwa scenariusze, po jednym na wątek). W kontroli pierwsze żądanie każdego wątku pada na martwym połączeniu, bo
obiekt połączenia DBAL nie przechodzi przez `connect()`.

E2 (`e2.sh`, `pg_stat_statements` z `track_utility`): żądania produktu, drzewa kategorii i tworzenia koszyka,
16 równolegle. Gałąź: `DISCARD ALL` i `SET NAMES` po 173 na 173 żądania z bazą (144 na 144 w pierwszym przebiegu).
Kontrola: po 16, raz na wątek, czyli stan sesji jednego żądania przechodziłby do następnych.

## 5. Transakcja pozostawiona przez żądanie (E3)

`e3.sh` z nakładką `e3/index.php` na `public/index.php` (prawdziwe jądro; z nagłówkiem `X-E3` żądanie najpierw
otwiera transakcję na połączeniu aplikacji i bierze `pg_advisory_xact_lock(7)`), jeden wątek workera (`e3/php-e3.caddy`).

| Przypadek | W trakcie / po żądaniu | Następne żądania wątku |
|---|---|---|
| `hold` (2 s z blokadą) | blokada widoczna w `pg_locks` | — |
| `leave` (żądanie kończy się, transakcja nie) | po żądaniu 0 blokad, połączenie `idle` | 200 |
| `throw` (wyjątek ucieka z `handle()`) | 500; blokada i `idle in transaction` do następnego żądania wątku | 10 × 200, potem 0 blokad |
| `fatal` (brak pamięci) | awaria wątku i restart, 0 blokad | 200 |
| `exit` | restart wątku, 0 blokad | 200 |

E3b (`e3b.sh`): po `throw` następne żądanie wątku tworzy koszyk gościa. Kontrola bez zamknięcia na początku żądania:
201, w bazie 0 wierszy (żądanie wykonało się w transakcji poprzedniego i zostało z nią cofnięte). Gałąź: 201, 1 wiersz.
Tryb `classic`: 1 wiersz. Okno, w którym transakcja `throw` trzyma blokady, kończy następne żądanie wątku albo
`idle_in_transaction_session_timeout` (60 s, PERF-1).

## 6. Awarie zależności (E4; P15)

`e4.sh`: tryb worker, ruch k6 (PostgreSQL: strona produktu, Elasticsearch: lista, Redis: zapis koszyka) w trakcie
awarii, pierwsze `/health` po powrocie, 30 s ruchu po powrocie, połączenia API z PostgreSQL, metryki wątków, log
procesu. Odniesienie `classic` dla odmowy PostgreSQL i Redisa oraz `DROP` PostgreSQL.

| Zależność, awaria | W trakcie (worker) | Pierwsze `/health` | Po powrocie (30 s) |
|---|---|---|---|
| PostgreSQL odmowa 30 s | wszystkie 500 (classic: 500) | 200 od razu | 0 błędów |
| PostgreSQL `docker stop` 30 s | wszystkie 500 | 200 od razu | 0 błędów |
| PostgreSQL `pause` 30 s | 32 żądania bez odpowiedzi do limitu k6 (20 s) | 200 od razu | 0 błędów |
| PostgreSQL `DROP` 60 s | wszystkie bez odpowiedzi; 16 wątków kończy `max_execution_time` (30 s) i startuje od nowa | 200 po 44,8 s (classic: 45,4 s, wszystkie żądania bez odpowiedzi) | 0 błędów |
| Elasticsearch odmowa / stop 30 s | 503 `search_unavailable` | 200 od razu | 0 błędów |
| Elasticsearch `pause` / `DROP` | 503 po limicie czasu (1–2 s) | 200 od razu | 0 błędów |
| Redis odmowa / stop / `pause` / `DROP` | 0 błędów (fail open; `pause` i `DROP`: p50 8,5 i 108 ms) | 200 od razu | 0 błędów |

We wszystkich przebiegach: kontener działa, 0 restartów kontenera, 0 × `zend_mm_heap` i `SIGSEGV`; jedyne awarie
wątków to 16 z `DROP` PostgreSQL (`frankenphp_worker_crashes`). Po każdym przebiegu 16 połączeń API.

Obserwacja wspólna dla obu trybów: po odmowie PostgreSQL przez `iptables` (RST tylko do klienta) zostaje 16
osieroconych procesów PostgreSQL (32 połączenia zamiast 16; classic tak samo), bo PostgreSQL ma
`tcp_keepalives_idle` 0, czyli systemowe 2 h. Dotyczy połączeń trwałych, nie trybu worker (spec, „Założenia do
sprawdzenia”).

## 7. Długi przebieg (E5)

`e5.sh`: jeden kontener API, równolegle przez 20 min (worker) i 8 min (classic) cztery przebiegi k6: strona produktu
(8 VU), lista (4 VU, mniej niż 8 miejsc wyszukiwarki), zmiana ilości w koszyku (8 VU), zamówienie gościa (2 VU, każde
wysłane dwa razy naraz z tym samym `Idempotency-Key`). Co minutę pamięć kontenera (`docker stats`), połączenia API
z PostgreSQL, klienci Redisa, restarty i awarie wątków.

| | worker | classic |
|---|---|---|
| pamięć w spoczynku | 191 MiB | 84 MiB |
| pamięć pod ruchem | 169–202 MiB, bez trendu (min. 20: 169 MiB) | 123–126 MiB |
| połączenia z PostgreSQL | 16 | 16 |
| klienci Redisa (cały Redis stosu) | 18–19, stale | 18 |
| restarty skryptu (`LOOP_MAX` 500) | 14 338, ok. 700 na minutę | — |
| awarie wątków, `zend_mm_heap`, restarty kontenera | 0 | 0 |
| zamówienia | 1662, każde powtórzone z tym samym id, 0 rozbieżnych | — |

Przez pierwsze 8 min liczba połączeń wyglądała na 23–31: 16 z nich to osierocone procesy PostgreSQL poprzedniego
kontenera z tym samym adresem IP (po odmowie z E4, §6, start 20:02); po ich zakończeniu (`pg_terminate_backend`) do
końca przebiegu 16. Stan magazynowy danych `seed` wyczerpał się po 1662 zamówieniach: dalsze iteracje zamówień
kończyły się na dodaniu pozycji, a połowa zmian ilości koszyka (ilość 2) dostała 4xx; w classic, uruchomionym po
workerze, przebieg koszyka nie wystartował z tego powodu. Przepustowości obu przebiegów nie porównuje się (inny
zestaw ruchu, host obciążony).

## 8. E2E na trybie worker

Pełny zestaw E2E (`make seed`, `storefront:cache:purge-all`, `make e2e`) na stosie compose z API w `worker-dev`
(16 wątków workera, obraz dev) i sklepem w trybie `dev`, rewizja z poprawkami z tej sekcji: **480 przechodzi,
3 pominięte** (testy tylko dla `STORE_MODE=production`), 25,7 min. W logu API 0 × `unexpected termination`,
0 × `zend_mm_heap`. Sklep w trybie produkcyjnym (tryb E2E w CI) nie był uruchamiany lokalnie.

Wcześniejsze przebiegi pokazały:

- **Ostrzeżenie o ciele ponad `post_max_size` w odpowiedzi (`worker-dev`).** Upload 70 MiB + 1 B dostawał 200
  z ostrzeżeniem PHP w treści zamiast 422, a skrypt workera kończył się błędem krytycznym (`Cannot modify header
  information`). Przyczyna: przy `APP_DEBUG` obsługa błędów Symfony Runtime ustawia `display_errors = 1` raz na skrypt
  workera, a w trybie worker PHP zgłasza to ostrzeżenie przy odczycie następnego żądania w `frankenphp_handle_request()`
  (w `classic` przed startem aplikacji, gdy obowiązuje `display_errors = Off` z `app.ini`). Obraz produkcyjny
  (`APP_DEBUG=0`) w obu trybach: ostrzeżenie w logu, żądanie dochodzi do aplikacji (401 bez logowania). Poprawka:
  `worker-dev` uruchamia Runtime z `APP_RUNTIME_OPTIONS={"error_handler":false}` (spec R7); potem 7 takich żądań
  z rzędu: 401, bez restartu workera, i oba testy limitu uploadu przechodzą.
- **Dwa wyścigi w testach panelu**, które szybsze API zamieniło w błędy: test metod dostawy liczył wiersze innych testów
  pliku przed wczytaniem listy (w `classic` dev ta sama odpowiedź API, identyczna treść, przychodziła po asercji), a test
  adresu listy zamówień mógł złapać żądanie ostatnich zamówień strony startowej (`perPage=5`) zamiast listy (przyczyna
  wywnioskowana z kodu, ślad przebiegu nie zachował się). Po poprawce testów: 3 + 9 powtórzeń bez błędu.
- **503 sklepu po odtworzeniu kontenera `api`** w trakcie pierwszego przebiegu: Varnish rozwiązuje nazwę `api` tylko
  przy starcie, więc po zmianie adresu IP kontenera zwracał 503. Środowisko compose, nie tryb worker; po restarcie
  Varnisha przebieg powtórzony.

## 9. Ryzyka i odstępstwa

- Wyjątek spoza jądra trzyma swoją transakcję i blokady do następnego żądania wątku, najdłużej 60 s (§5). W trybie
  klasycznym zwalnia je koniec żądania. Przy `handle_all_throwables` dotyczy tylko błędu obsługi błędu.
- Pierwsze żądanie po `DROP` PostgreSQL czeka na retransmisję TCP (ok. 45 s w obu trybach, §6); połączenie nie ma
  `connect_timeout` ani `tcp_user_timeout` (spec, tabela P10, PERF-1).
- Pomiar na serwerze (przepustowość, W13, W14, pamięć poda przy 2 GiB): PERF-9.
