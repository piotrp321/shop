# PERF-4: trwałe połączenia z PostgreSQL, eksperymenty przed specyfikacją (2026-11-30)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Rewizja: `ca64acce` (main, po PERF-1, PERF-7, ASYNC-INDEXING i usunięciu ASH 1.0). Cel: sprawdzić aktualność analizy
[`perf-4-api-runtime-mode-2026-11-28.md`](perf-4-api-runtime-mode-2026-11-28.md) i zasadność wariantu A (trwałe
połączenia PDO bez trybu worker FrankenPHP), zanim powstanie implementacja. Raport niczego nie zmienia w aplikacji:
prototyp działał poza repozytorium, a jego pliki i skrypty są w `perf-4-persistent-connections-2026-11-30/`.

Raport rozdziela **potwierdzone** (zmierzone albo odczytane z kodu i zależności) od **hipotez**.

## 1. Wynik w skrócie

- Zestawienie połączenia z PostgreSQL to nadal główny koszt żądania API: ok. 4,2 ms z 6–7 ms p50 strony produktu
  i 3,3–5,0 ms CPU PostgreSQL na każde żądanie (§5). Budowa jądra Symfony kosztuje ok. 0,9 ms.
- Wariant A z resetem sesji (`DISCARD ALL`) i jednym ponownym połączeniem na pełnym profilu `server`: strona produktu
  ×7,6, odczyt koszyka ×5,1, zapis koszyka ×3,1 średnio (×2,97 i ×3,20, na granicy kryterium), zamówienia ×2,7; trzyma dokładnie
  16 połączeń na pod; po zerwaniu połączeń 0 błędów; idempotencja i spójność zamówień w próbie zachowane (§5, §6).
- **Blokada:** z trwałymi połączeniami PDO (i tak samo w trybie worker) proces FrankenPHP pada z `zend_mm_heap
  corrupted`, gdy nie udaje się leniwe połączenie Symfony z Redisem (awaria Redisa albo wyczerpanie portów przez #992);
  odtworzone skryptem z samych zależności, bez leniwości awaria nie występuje; tryb klasyczny nie pada (§6.2).
  A nie może wejść przed usunięciem tego wyzwalacza i #992.
- Tryb worker daje kolejne ok. ×2, ale do kryterium PERF-4 nie jest potrzebny i ma tę samą awarię.

## 2. Warunki

- Host: Apple M4 Max (16 rdzeni), Docker z 16 CPU i 63 GiB. Pomiary w oknie 08:50–10:10 uzgodnionym z sesjami
  PERF-3, PERF-2B i ASH 2.0; przed oknem `docker ps`: poza stosem `perf-server` działały tylko bezczynne stosy innych
  sesji (CPU poniżej 2%), stos obserwowalności agentów i dwa kontenery workerów innych worktree w pętli restartów
  (`sp-epic`, `async-idx-m1`) oraz `perf-server-rabbitmq-1` na ok. 44% jednego rdzenia. Wyniki są porównawcze
  między wariantami tego samego okna; liczby bezwzględne opisują ten host, nie worf.pl.
- Indeks wyszukiwania: alias `products` → `products_20261129173556540_f487e9` (40 077 072 dokumentów, 10,4 GB),
  `_meta.document_version` 2 i `definition_hash` `e0c55aeb…de36`, zgodne z `ProductIndexDefinition` rewizji
  `ca64acce` (`isCurrent()` = true).
- Prototyp: obraz `prod` API z rewizji `ca64acce` (`perf4b-api-prod:ca64acce`) i trzy obrazy pochodne (`proto/Containerfile`):
  - **classic**: obraz bez zmian (dziś);
  - **persistent** (wariant A): `doctrine.dbal.persistent: true` i middleware sterownika z resetem sesji
    (`proto/TimeoutDriver.php`, §4);
  - **persistent-redis**: jak persistent, z `persistent=1` w DSN Redisa (#992, §6);
  - **worker**: obraz classic z blokiem `worker` w `Caddyfile` (`proto/Caddyfile.worker`, `num 16`) jako punkt
    odniesienia kosztu jądra Symfony, nie kandydat.
- Eksperymenty poprawności (§3, §4): PostgreSQL 18.6 w osobnym kontenerze (`perf4b-pg`, schemat z migracji, bez danych),
  FrankenPHP z `num_threads 1`, żeby każde żądanie trafiało na ten sam wątek i to samo połączenie trwałe; skrypt `t.php`
  na czystym PDO i prototyp API.
- Pomiary przepustowości i odporności (§5, §6): pełny profil `server` (stos `perf-server`, 10 mln produktów; dane bez
  ponownego generowania), kontener `p4-api` w sieci stosu, `--cpuset-cpus 0-7`, `-m 2g`, `num_threads 16`; k6
  `grafana/k6:2.3.0` na rdzeniach 8–15, bezpośrednio do API, bez Varnisha (`b/bench.js`, `b/run.sh`).

## 3. Stan sesji PostgreSQL przy trwałym połączeniu (prywatny Postgres, `t.php`)

| Stan pozostawiony przez żądanie | Następne żądanie wątku (trwałe PDO, bez resetu) | Po `DISCARD ALL` |
|---|---|---|
| otwarta transakcja (`beginTransaction`, surowe `BEGIN`) | cofnięta przez PDO na końcu żądania, połączenie `idle` | – |
| transakcja przy błędzie krytycznym PHP (pamięć) | cofnięta, blokada transakcyjna zwolniona | – |
| `SET statement_timeout` bez `LOCAL` | **widoczne** | domyślne |
| `pg_advisory_lock` (sesyjna) | **trzymana** | zwolniona |
| tabela tymczasowa | **istnieje** | usunięta |
| 50 przygotowanych instrukcji PDO | zwolnione przez PDO | – |
| `pg_try_advisory_lock` + `finally { unlock }`, błąd krytyczny (pamięć) w środku | **`finally` się nie wykonał, blokada trzymana** | zwolniona |
| to samo z `max_execution_time` | **`finally` się nie wykonał, blokada trzymana** | zwolniona |

- **Potwierdzone:** w trybie klasycznym te same przypadki kończy zamknięcie połączenia: nic nie przechodzi.
- **Potwierdzone (kod, `git grep` na `ca64acce`):** jedynym stanem sesji ustawianym w ścieżkach HTTP poza limitami
  czasu PERF-1 są blokady `PostgresFallbackSlots` (lista panelu przy awarii Elasticsearcha, 2 miejsca na całe API).
  Limity czasu middleware ustawia w każdym żądaniu przed pierwszą instrukcją, więc ich wartość z poprzedniego żądania
  i tak jest nadpisywana. Sesyjna blokada przebudowy (`PostgresSearchIndexRebuildLock::tryAcquire`), tabele tymczasowe
  i `SET synchronous_commit` są tylko w konsoli i workerach (`DemoData`, komendy indeksu).
- **Wniosek:** bez resetu sesji trwałe połączenie wnosi do HTTP jedno nowe ryzyko dziś (miejsce ścieżki awaryjnej
  zajęte po błędzie krytycznym aż do następnego żądania tego wątku, które otworzy połączenie) i jedno na przyszłość
  (każdy przyszły `SET` sesji, blokada sesyjna albo tabela tymczasowa w HTTP przejdzie do żądania innego klienta).

## 4. Koszt połączenia i reset sesji (prywatny Postgres)

| Operacja | Czas ścienny ms | CPU |
|---|---|---|
| nowe połączenie (`new PDO` + `SELECT 1`, SCRAM-SHA-256) | 4,2–4,3 | PHP ok. 2,9 ms, PostgreSQL ok. 2,6 ms |
| ponowne użycie trwałego (`new PDO` + `SELECT 1`) | 0,17 | – |
| `SELECT 1` na otwartym połączeniu | ok. 0,17 | – |
| `DISCARD ALL` | 0,06 | – |
| limity czasu PERF-1 (trzy `SET` w jednej instrukcji) | 0,05 | – |

- **Potwierdzone:** reset sesji kosztuje ok. 1,5% nowego połączenia.
- **Potwierdzone:** trwałe PDO nie sprawdza połączenia przed użyciem: po `pg_terminate_backend` pierwsza instrukcja
  pada (`SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly`), a ponowne `new PDO` w tym samym
  żądaniu zestawia nowe połączenie.
- **Potwierdzone:** sterownik DBAL `PDO\PgSQL\Driver::connect()` wysyła `SET NAMES` zaraz po połączeniu, przed kodem
  middleware. Pierwsza wersja prototypu robiła reset w middleware po `parent::connect()`, więc martwe połączenie
  wykrywał `SET NAMES` sterownika poza obsługą błędu i pierwsze żądanie po zerwaniu kończyło się 500. Prototyp
  przekazuje sterownikowi parametry bez `charset` i wysyła `SET NAMES` sam po resecie
  (`proto/TimeoutDriver.php`); kolejność instrukcji na nowym połączeniu z logu PostgreSQL: `DISCARD ALL`,
  `SET NAMES 'utf8'`, limity czasu, zapytanie żądania.
- **Potwierdzone:** prototyp po 3 × `pg_terminate_backend` i po restarcie kontenera PostgreSQL: 0 odpowiedzi 500
  (`GET /api/v1/products/nie-ma`, 404 po zapytaniu do bazy), 4 ostrzeżenia „dead persistent connection replaced”;
  tryb classic 0 × 500.

## 5. Przepustowość i opóźnienie na profilu `server`

Okno 09:41–10:04 (`b/window1.sh`), dwa powtórzenia w rotacji wariantów (classic, persistent, worker), w każdym N=1
przez 20 s i N=32 (listing N=16) przez 30 s. Kontener API z `tcp_tw_reuse=1` i szerszym zakresem portów, żeby
wyczerpanie portów do Redisa (#992, §6.2) nie zaburzało porównania; to ustawienie nie zmienia kosztu żądania.
Wartości: przebieg 1 / przebieg 2; krotność to średnia względem classic.

| Ścieżka | Wariant | N | żądań/s | × | p50 ms | p95 ms | CPU API ms/żądanie | CPU PostgreSQL ms/żądanie |
|---|---|---|---|---|---|---|---|---|
| strona produktu | classic | 1 | 155 / 130 | 1,0 | 6,0 / 7,4 | 8,5 / 9,6 | 3,8 / 4,4 | 3,6 / 4,4 |
| | persistent | 1 | 501 / 534 | 3,6 | 1,8 / 1,8 | 2,7 / 2,3 | 1,6 / 1,5 | 0,4 / 0,4 |
| | worker | 1 | 910 / 1111 | 7,1 | 1,0 / 0,8 | 1,5 / 1,1 | 0,8 / 0,6 | 0,3 / 0,3 |
| | classic | 32 | 618 / 595 | 1,0 | 51 / 53 | 65 / 68 | 9,0 / 9,1 | 3,7 / 4,0 |
| | persistent | 32 | 4532 / 4703 | **7,6** | 6,7 / 6,6 | 10,9 / 10,2 | 1,5 / 1,4 | 0,3 / 0,3 |
| | worker | 32 | 8473 / 9693 | 15,0 | 3,5 / 3,1 | 6,2 / 5,0 | 0,6 / 0,5 | 0,3 / 0,2 |
| koszyk, odczyt | classic | 1 | 123 / 108 | 1,0 | 7,5 / 8,9 | 10,9 / 11,5 | 4,7 / 5,3 | 4,4 / 5,1 |
| | persistent | 1 | 316 / 337 | 2,8 | 2,9 / 2,8 | 4,3 / 3,6 | 2,4 / 2,2 | 0,7 / 0,7 |
| | worker | 1 | 517 / 637 | 5,0 | 1,7 / 1,4 | 2,7 / 1,9 | 1,2 / 1,0 | 0,7 / 0,5 |
| | classic | 32 | 592 / 564 | 1,0 | 52 / 55 | 67 / 70 | 8,7 / 9,0 | 4,4 / 4,8 |
| | persistent | 32 | 2892 / 3012 | **5,1** | 10,5 / 10,2 | 15,9 / 15,2 | 2,2 / 2,1 | 0,5 / 0,5 |
| | worker | 32 | 5355 / 6336 | 10,1 | 5,5 / 4,8 | 9,4 / 7,4 | 0,9 / 0,8 | 0,5 / 0,4 |
| koszyk, zapis | classic | 1 | 103 / 95 | 1,0 | 8,9 / 10,2 | 13,8 / 13,2 | 5,7 / 6,2 | 4,6 / 5,1 |
| | persistent | 1 | 201 / 211 | 2,1 | 4,6 / 4,5 | 7,0 / 5,9 | 3,5 / 3,4 | 1,0 / 0,9 |
| | worker | 1 | 331 / 390 | 3,7 | 2,7 / 2,4 | 4,5 / 3,3 | 1,8 / 1,5 | 0,9 / 0,8 |
| | classic | 32 | 527 / 524 | 1,0 | 59 / 59 | 75 / 74 | 9,3 / 9,3 | 5,0 / 5,0 |
| | persistent | 32 | 1563 / 1675 | **3,1** | 19,6 / 18,6 | 27,1 / 23,5 | 3,7 / 3,6 | 0,9 / 0,8 |
| | worker | 32 | 3107 / 3233 | 6,0 | 9,7 / 9,1 | 14,3 / 16,4 | 1,5 / 1,5 | 0,8 / 0,8 |
| listing działu | classic | 1 | 66 / 62 | 1,0 | 14,9 / 16,3 | 19,0 / 19,3 | 8,1 / 8,8 | 3,8 / 4,2 |
| | persistent | 1 | 92 / 94 | 1,5 | 10,8 / 10,7 | 14,2 / 13,6 | 5,8 / 5,6 | 0,9 / 0,9 |
| | worker | 1 | 115 / 118 | 1,8 | 8,8 / 8,4 | 11,8 / 11,8 | 3,8 / 3,7 | 0,8 / 0,7 |
| | classic | 16 | 352 / 360 | 1,0 | 44 / 43 | 70 / 68 | 10,0 / 10,0 | 3,6 / 3,6 |
| | persistent | 16 | 476 / 544 | 1,4 | 32 / 29 | 55 / 45 | 6,4 / 5,8 | 0,7 / 0,7 |
| | worker | 16 | 595 / 307 | – | 26 / 50 | 44 / 84 | 4,0 / 7,7 | 0,7 / 1,3 |

- 0 nieudanych żądań we wszystkich przebiegach tabeli. Rozrzut powtórzeń do 15% (worker do 20%); listing workera
  w przebiegu 2 odbiega dwukrotnie (CPU API ×2 na żądanie przy tym samym kodzie) i nie jest wynikiem.
- **Potwierdzone, rozkład kosztu żądania (N=1, strona produktu):** zestawienie połączenia to ok. 4,2 ms z 6,0–7,4 ms
  p50 (classic − persistent) i ok. 2,5 ms CPU PHP + 3,3–4,0 ms CPU PostgreSQL; budowa jądra Symfony to ok. 0,9 ms
  p50 i 0,8–0,9 ms CPU (persistent − worker); reszta żądania (routing, zapytanie, serializacja) to ok. 1 ms. Wynik
  zgadza się z pomiarem na prywatnym Postgresie (§4: 4,2–4,3 ms).
- **Potwierdzone:** przy N=32 tryb classic jest ograniczony CPU: koszt API na żądanie rośnie z 3,8 do 9 ms (SCRAM
  po stronie PHP i rywalizacja 16 wątków o 8 rdzeni), a PostgreSQL zużywa 3,6–5,0 ms CPU na każde żądanie na samo
  zestawienie połączenia. Wariant A zbija CPU PostgreSQL na żądanie 5–14 razy.
- **Potwierdzone** dla strony produktu (×7,6) i odczytu koszyka (×5,1): wariant A spełnia kryterium ×3 z zapasem.
  Zapis koszyka jest na granicy: ×2,97 i ×3,20 w powtórzeniach (średnio ×3,08), przy `tcp_tw_reuse` i przed naprawą
  #992. Łączny CPU API i PostgreSQL na zapis spada ×3,1 przy N=32, ale tylko ×2,3 przy N=1 (10,3 wobec 4,5 ms), więc
  część zysku przy N=32 to rywalizacja 16 wątków trybu klasycznego o 8 rdzeni API na tej topologii (PostgreSQL liczył
  poza nimi; na worf.pl wszystkie usługi dzielą 8 vCPU). Bez `tcp_tw_reuse` zapis koszyka w wariancie A łamie się na
  Redisie (§6.2).
- **Potwierdzone:** API w wariancie A trzyma dokładnie 16 połączeń z PostgreSQL (`pg_stat_activity` po każdym
  przebiegu: persistent 16, worker 16, classic 0), wszystkie `idle` między żądaniami.
- Czasy zajęcia wątku (p50 przy N=1) dla budżetu PERF-3: classic produkt 6,0–7,4 ms, odczyt koszyka 7,5–8,9 ms,
  zapis 8,9–10,2 ms, listing 15–16 ms; wariant A 1,8 / 2,8–2,9 / 4,5–4,6 / 10,7–10,8 ms.

## 6. Odporność, Redis (#992) i zamówienia na profilu `server`

### 6.1 Zerwanie połączeń z PostgreSQL (`b/resilience.sh`, 10:04)

| Wariant | połączeń API przed | zakończonych | 64 żądania zaraz po | kolejne 64 | połączeń po |
|---|---|---|---|---|---|
| classic | 0 | 0 | 64 × 200 | 64 × 200 | 0 |
| persistent (z resetem sesji i ponownym połączeniem) | 16 | 16 | **64 × 200** | 64 × 200 | 16 |

- **Potwierdzone:** ochrona z §4 usuwa błąd z raportu 2026-11-28 (wtedy 8 × 500 na 64).

### 6.2 Redis: wyczerpanie portów i awaria procesu API

Pierwszy przebieg okna (08:50–08:57, bez `tcp_tw_reuse`, `out/window1-first.tsv`) i przebiegi celowane (09:00–09:40).

| Przebieg | Wariant | Redis | zapisów/s | nowych połączeń z Redisem na żądanie | nieudanych połączeń z Redisem | proces API |
|---|---|---|---|---|---|---|
| zapis koszyka N=32, 30 s | classic | zdrowy | 466 | 1,74 | 1869 | działa |
| zapis koszyka N=32, 60 s × 2 | classic | zdrowy | 468 / 489 | 0,95–0,99 | 14 423 / 15 644 | działa |
| zapis koszyka N=32 (pierwszy przebieg) | persistent | zdrowy | – | – | ok. 15 000 | **padł** (`zend_mm_heap corrupted`, kod 133) |
| zapis koszyka N=32, 60 s × 3 | persistent | zdrowy | 1141 / 1186 / – | 0,39–0,41 | 55 189 / 57 655 / – | działa / działa / **padł** |
| zapis koszyka N=32, 60 s | persistent-redis (`persistent=1` w DSN Redisa) | zdrowy | – | – | 32 176 | **padł** |
| zapis koszyka N=32, 60 s | persistent | odmowa połączenia (`REDIS_HOST` wskazuje host bez Redisa) | – | – | 59 626 | **padł** |
| zapis koszyka N=32, 180 s | classic | odmowa połączenia | 547 | – | 98 962 | działa |
| zapis koszyka N=32, 90 s × 2 | trwałe PDO bez żadnej zmiany kodu (`persistent: true` w `doctrine.yaml`) | odmowa połączenia | 549 / 96 | – | 49 089 / 7 267 | **padł** / **padł** |
| zapis koszyka N=32, 120 s | trwałe PDO bez zmiany kodu, `tcp_tw_reuse` | zdrowy | 1599 | 2,0 | 0 | działa |

- **Potwierdzone (#992):** limiter otwiera dwa nowe połączenia z Redisem na każdy zapis koszyka (blokada limitu
  `rate_limiter.lock_connection` i pula `cache.rate_limiter`; worker: 0,00). Przy ok. 470 zapisach/s w trybie
  classic porty efemeryczne się kończą (`Cannot assign requested address`), a blokada limitu przepuszcza żądania bez
  limitu (fail open z ABUSE-LIMITS). `persistent=1` w DSN Redisa tego nie usuwa (32 176 nieudanych połączeń).
- **Potwierdzone:** proces FrankenPHP z trwałymi połączeniami PDO pada z `zend_mm_heap corrupted` (cała instancja,
  wszystkie żądania w toku) po kilku do kilkudziesięciu tysięcy nieudanych połączeń phpredis 6.3.0, także bez kodu
  prototypu (sam `persistent: true`). Tryb classic przy 130 tys. nieudanych połączeń w 4 przebiegach nie padł ani
  razu. Bez nieudanych połączeń trwałe PDO przeszło 192 tys. zapisów bez awarii.
- **Odtworzenie (okno 12:01–12:14, `b/window3.sh`, `r/r2.php`).** Skrypt bez aplikacji, tylko z jej zależności:
  połączenie PDO z PostgreSQL i dwa połączenia z Redisem tak jak limiter koszyka (`RedisAdapter::createConnection`
  z `lazy: true` dla blokady `RedisStore` i dla puli `RedisAdapter`), Redis z odmową połączenia, 16 wątków, N=32, 90 s:

  | Przebieg | żądań | proces |
  |---|---|---|
  | PDO trwałe, Redis leniwy (blokada i pula) | 9 365 | **padł** (`zend_mm_heap corrupted`, 133) |
  | to samo, powtórzenie | 4 128 | **padł** (133) |
  | PDO trwałe, Redis bez `lazy` (`createConnection` od razu łączy i rzuca wyjątek) | 856 955 | działa |
  | PDO zwykłe, Redis leniwy (blokada i pula) | 98 428 | działa |
  | tryb worker całej aplikacji (bez trwałego PDO), zapis koszyka, Redis z odmową, 180 s | ok. 102 tys. błędów Redisa | **padł** (139, `SIGSEGV`) |
  | to samo, powtórzenie | ok. 121 tys. błędów Redisa | **padł** (`zend_mm_heap corrupted`, 133) |

- **Potwierdzone:** awarię wywołuje nieudane połączenie przez **leniwe** połączenie Symfony z Redisem
  (`lazy: true`), gdy proces zachowuje stan między żądaniami wątku: trwałe PDO albo tryb worker. Bez leniwości
  (856 tys. nieudanych połączeń) i bez stanu między żądaniami (tryb klasyczny 130 tys., zwykłe PDO 98 tys. żądań)
  proces nie padł. Tryb worker nie jest więc obejściem.
- **Hipoteza:** błąd w ZTS na ścieżce wyjątku z inicjalizacji leniwego obiektu opakowującego wewnętrzną klasę `Redis`
  (PHP 8.5, phpredis 6.3.0, FrankenPHP 1.13.6), ujawniany przez stan zachowany między żądaniami; przyczyny w kodzie
  PHP ani phpredis nie ustalono. Do sprawdzenia w PR z D6: połączenia limitera bez `lazy` (albo jedno trwałe
  połączenie na wątek, co naprawia też #992) i P10 na całej aplikacji.
- **Skutek dla wariantu A:** w obecnej postaci niedostępność Redisa albo wyczerpanie portów przy ruchu zapisu kładzie
  API zamiast przepuścić żądania bez limitu. To blokuje wdrożenie A (i trybu worker) do czasu usunięcia wyzwalacza
  (spec, D6).

### 6.3 Zamówienia z podwójnym kluczem idempotencji i spójność (10:04–10:06)

`bench.js` (`KIND=order`, N=8, 20 s): każda iteracja zakłada koszyk gościa, czyta koszyk z opcją dostawy i wysyła
równocześnie dwa `POST /api/v1/orders` z tym samym `Idempotency-Key`. Kontrola przed i po (`b/w13.sh`) dla 300
wariantów scenariusza i zamówień od początku przebiegu.

| Wariant | zamówień/s | zamówień | obie odpowiedzi z tym samym id | p95 ms | zamówień bez linii / z sumą ≠ linie | `reserved − aktywne rezerwacje` zmienione / `0 ≤ reserved ≤ physical` złamane | `failed` |
|---|---|---|---|---|---|---|---|
| persistent | 143,8 | 2923 | 2923 | 34,4 | 0 / 0 | 0 / 0 (reserved +2923) | 0 |
| classic | 54,1 | 1087 | 1087 | 69,9 | 0 / 0 | 0 / 0 (reserved +1087) | 0 |

- **Potwierdzone:** przy równoległych żądaniach z trwałymi połączeniami idempotencja zamówienia i spójność
  rezerwacji są zachowane (próba, nie pełne W13); zamówienia ×2,7.
- Przebieg zostawił w danych `server` 4010 nieopłaconych zamówień gościa i rezerwacje na tych 300 wariantach.

## 7. Wnioski dla specyfikacji

1. Wariant A jest zasadny: spełnia kryterium ×3 dla strony produktu (×7,6) i odczytu koszyka (×5,1), zapis koszyka
   jest na granicy (×2,97 i ×3,20) i wymaga potwierdzenia po #992,
   zachowuje idempotencję i spójność zamówień w próbie i po ochronie z §4 nie daje błędów po zerwaniu połączeń.
2. Warunek konieczny: przyczyna awarii z §6.2 usunięta albo wykluczona, a #992 naprawione (bez nowego połączenia
   z Redisem na każde żądanie). Bez tego A pogarsza stabilność (awaria procesu zamiast limitu, który przepuszcza).
3. Reset sesji (`DISCARD ALL`) z jednym ponownym połączeniem przed pierwszą instrukcją żądania; blokady
   `PostgresFallbackSlots` transakcyjne.
4. Tryb worker daje dalsze ×2 (produkt ×15, zapis koszyka ×6), ale nie jest potrzebny do kryterium PERF-4, ma tę
   samą awarię przy niedostępnym Redisie i niesie koszty z raportu 2026-11-28 §4; decyzja tylko po pomiarze W10 po A.
