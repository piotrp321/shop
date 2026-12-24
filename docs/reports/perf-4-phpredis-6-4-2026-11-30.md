# PERF-4 #992: połączenie limiterów z Redisem na phpredis 6.4.0RC1 (2026-11-30)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Obraz `prod` mierzony w §4–§6: `n992-api-prod:b4e4ff01`, zbudowany z gałęzi `claude/992-limiter-redis` przed
przebazowaniem na `main`. Kod API tej rewizji jest równy commitom `a828497e`–`1e8ef749` gałęzi; późniejsze commity
PR-a zmieniają tylko treść ostrzeżenia o braku połączenia, testy i dokumentację. Raport dotyczy
pierwszego PR-a PERF-4 (#992, D6 w [`docs/features/api-runtime/spec.md`](../features/api-runtime/spec.md)): jedno
połączenie limiterów z Redisem bez `lazy`, trwałe, jedno na wątek FrankenPHP. Skrypty i surowe wyniki są
w `perf-4-phpredis-6-4-2026-11-30/` (`experiment/`: eksperyment na izolowanym obrazie, `measurement/`: P9–P11 na
obrazie gałęzi). Raport rozdziela **obserwacje** (zmierzone albo odczytane z kodu) od **hipotez**.

## 1. Wynik w skrócie

- **phpredis 6.3.0** (dotychczasowa wersja obrazu, z `install-php-extensions`) w buildzie ZTS wyłącza połączenia
  trwałe (`redis.c` 6.3.0, wiersze 553–557: `#ifdef ZTS persistent = 0;`). FrankenPHP wymaga ZTS, więc
  `persistent=1` w DSN niczego nie zmieniał: każde żądanie z limitem otwierało nowe połączenie (28 232 nowych
  połączeń w przebiegu, czyli cały zakres portów efemerycznych, potem błędy).
- **phpredis 6.4.0RC1** (PECL, 2026-11-23) usuwa ten blok. Na izolowanym obrazie i na obrazie gałęzi: jeden klient
  Redisa na wątek przez całe życie procesu, 0 nowych połączeń na żądanie w stanie ustalonym (P9).
- **`zend_mm_heap corrupted` (Z11)**: ten sam skrypt kontrolny (leniwa para połączeń, odmowa połączenia, trwałe PDO)
  na 6.3.0 kończy proces kodem 133 po ok. 3,7 tys. żądań, na 6.4.0RC1 przechodzi 3 × 90 s (584–797 tys. żądań) bez
  awarii. Zmiana jednego czynnika (wersja rozszerzenia) usuwa awarię; **hipoteza**: przyczyna leżała w obsłudze
  nieudanego połączenia w phpredis 6.3.0 (zgłoszenie phpredis#2976 nie zostało przeczytane: bramka pochodzenia
  `github_trust.py` nie wpuszcza treści z obcego repozytorium). Niezależnie od przyczyny gałąź używa połączenia bez
  `lazy`, które nie padało także na 6.3.0.
- **P9, P10 (Redis) i P11 przechodzą** na obrazie gałęzi z trwałym PDO i w trybie klasycznym (§4–§6): 18 przebiegów
  P10 (odmowa, zatrzymany kontener, zawieszenie, timeout sieciowy) bez odpowiedzi innej niż 200 i bez awarii procesu,
  limiter liczy od pierwszych żądań po powrocie, 20 min ciągłego zapisu bez nowych połączeń i bez wzrostu pamięci.
- Przy zawieszonym Redisie albo timeoucie sieciowym każde żądanie z limitem trwa ok. 2 s, tak samo jak w trybie
  klasycznym tej rewizji; ogranicza to całe API do ok. 14 żądań/s na czas awarii (§6). Poza zakresem #992.
- Właściciel zaakceptował RC w ramach #992; aktualizacja do 6.4.0 stable: #1023.

## 2. Środowisko

- Host: Mac, Docker Desktop, 16 rdzeni. API `p4-api` na rdzeniach 0–7, `-m 2g`, k6 `grafana/k6:2.3.0` na 8–15,
  bezpośrednio do API (bez Varnisha), w sieci stosu `perf-server` (pełny profil `server`, jego Redis, PostgreSQL
  i Elasticsearch). Bez `tcp_tw_reuse` i bez zmiany zakresu portów (spec, R4).
- W czasie pomiarów host obciążały inne stosy (`perf1`: Keycloak ok. 5 rdzeni, Elasticsearch ok. 2,3) i testy innych
  sesji. **Przepustowości i czasy z tego raportu są porównawcze** i nie są wynikiem pomiaru wydajności (tym jest P1
  w PR wariantu A). Kryteria P9–P11 to liczby połączeń, kody odpowiedzi i stan procesu, na które obciążenie hosta nie
  wpływa.
- Warianty obrazu: `persistent` = obraz gałęzi z nakładką `doctrine.dbal.persistent: true` i prototypowym
  `TimeoutDriver` raportu 2026-11-30 (`measurement/Containerfile.n992`); `classic` = obraz gałęzi bez zmian.
  Połączenie z Redisem jest trwałe w obu (DSN w kodzie).
- Zgodność rozszerzenia: `php -m` obrazu gałęzi i obrazu `ca64acce` (6.3.0) identyczne; `php --ri redis` różni się
  tylko wersją i nowym ustawieniem `redis.session.lock_release_cmd`; serializatory `php, json`, kompresja
  `lzf, zstd, lz4` jak w 6.3.0 (`experiment/ri-*.txt`).

## 3. Eksperyment na izolowanym obrazie (przed zmianą zależności)

Obraz prototypu PERF-4 (`ca64acce`) z podmienionym `redis.so` (`experiment/Containerfile.phpredis-6.4.0RC1`), skrypty
z samymi zależnościami (`experiment/r3.php`–`r8.php`), FrankenPHP 16 wątków albo 1 wątek. 16:13–16:52.

| Przypadek | 6.3.0 | 6.4.0RC1 |
|---|---|---|
| `Redis::pconnect` i Symfony `persistent=1`, 1 wątek: `CLIENT ID` kolejnych żądań | inny przy każdym żądaniu | ten sam |
| zdrowy Redis, N=32, 60 s: nowe połączenia | 28 232 (koniec portów, potem błędy) | 17 (16 wątków + `redis-cli`) |
| kontrola Z11 (leniwa para, odmowa, trwałe PDO) | kod 133 po ok. 3,7 tys. żądań | 3 × 90 s, 584/719/797 tys., 0 awarii |
| odmowa, połączenie wspólne bez `lazy`, trwałe PDO | 3 × 752–816 tys. bez awarii | 3 × 687–791 tys. bez awarii |
| restart Redisa w trakcie (20 s) | – | 259 żądań bez limitu (fail open) z 377 tys., potem 17 klientów |
| `docker pause` Redisa 10 s | – | 149 bez limitu, 177 nowych połączeń, potem 17 klientów |
| timeout odczytu w trakcie `BLPOP` | – | następne żądanie dostaje nowe połączenie i poprawną wartość |

Obserwacja z eksperymentu: połączenie wzięte z puli phpredis zachowuje `read_timeout` DSN, który je otworzył
(drugi DSN z innym limitem dostał połączenie z limitem pierwszego). Dlatego limitery mają jeden DSN, a zasada jest
w `apps/api/CLAUDE.md`.

Build: `install-php-extensions redis-6.4.0RC1` pada (odpowiada „tak” na nowy serializator phpser, którego biblioteki
nie ma), a archiwum źródeł z GitHuba nie ma submodułu liblzf. Obraz buduje więc rozszerzenie z archiwum PECL
sprawdzanego skrótem SHA-256, z jawnymi opcjami `configure` (te same serializatory i kompresje co 6.3.0), a etap
`runtime` przerywa build, gdy załadowana wersja nie jest przypiętą (`apps/api/Dockerfile`). Narzędzia kompilacji
(`build-essential` z Debiana) nie są przypięte; wynik zależy od nich tylko przez kompilator, a źródło jest stałe.

## 4. P9: połączenia na żądanie (obraz gałęzi)

Zapis koszyka (`PUT /api/v1/guest-carts/{id}/items/{v}`), N=32, 60 s, każde żądanie z innego adresu klienta,
3 pary przebiegów na przemian (`measurement/p9.sh`, `p9.txt`), 17:05–17:12.

| Tryb | Przebieg | Żądania | Nie-200 | Nowe połączenia Redisa w przebiegu | Klienci Redisa z adresu API | TIME_WAIT do Redisa | Ostrzeżenia `cache` |
|---|---|---|---|---|---|---|---|
| persistent | 1 / 2 / 3 | 85 936 / 66 956 / 79 716 | 0 | 29 / 29 / 29 | 16 | 0 | 0 |
| classic | 1 / 2 / 3 | 22 397 / 28 976 / 28 393 | 0 | 29 / 29 / 29 | 16 | 0 | 0 |

29 nowych połączeń w przebiegu to 16 wątków API przy pierwszym żądaniu i ok. 13 na minutę spoza API (zmierzone
osobno: 13 w 60 s bez obciążenia; sondy stosu i `redis-cli` pomiaru). Przed #992 każdy zapis otwierał 2 połączenia.

Przebieg długotrwały (`measurement/long.sh`, `long.txt`), persistent, 20 min, 17:13–17:33: 1 193 862 zapisów,
0 nie-200, 0 ostrzeżeń, pamięć kontenera 118,7–120,9 MiB bez trendu, przez cały czas 16 klientów Redisa z adresu API,
których wiek rósł od 61 s do 1225 s (żadne połączenie nie zostało otwarte ponownie), proces bez restartu.

## 5. P11: błąd krytyczny w trakcie wywołania limitera (FrankenPHP)

Obraz gałęzi z trwałym PDO, 1 wątek PHP, `max_execution_time` 1 s, limit odczytu Redisa limiterów 5 s (nakładka
tylko do tego testu: `measurement/p11/`), `measurement/p11.sh`. Utworzenie koszyka ginie z błędem krytycznym, gdy
Redis nie odpowiada; potem 31 utworzeń z jednego nowego adresu w tym samym wątku (limit `guest_cart_create` = 30).

| Sposób wstrzymania Redisa | Gdzie padło żądanie | Połączenie po wznowieniu | Kolejne 31 utworzeń (×3 rundy) |
|---|---|---|---|
| `docker pause` | `Redis->pconnect()` (sprawdzenie połączenia z puli) | nowe (`CLIENT ID` inny) | 30 × 201, 1 × 429 |
| `CLIENT PAUSE 4000 WRITE` | `Redis->evalsha()` blokady `RedisStore`, odpowiedź Redisa w drodze | to samo (`CLIENT ID` bez zmian) | 30 × 201, 1 × 429 |

Żądanie przerwane błędem krytycznym nie zostawia następnemu nieodczytanej odpowiedzi: liczniki są dokładne,
proces działa, 0 × `zend_mm_heap`.

## 6. P10 dla Redisa

Zapis koszyka N=32 w trakcie awarii Redisa limiterów, potem 30 s obciążenia po powrocie, stan połączeń i 31 utworzeń
koszyka z nowego adresu (`measurement/p10.sh`, `p10all.sh`, `p10.txt`), 17:37–19:27. Każdy przebieg `persistent`
ma odniesienie `classic` zaraz po nim. Odmowa i timeout przez `iptables` w przestrzeni sieciowej kontenera Redisa
(obraz narzędziowy z `iptables`, `--network container:<redis>`). Między 18:40 a 19:05 host dodatkowo obciążał
`make seed` innej sesji (przebiegi `drop` 1–2): czasy z tych przebiegów są tym bardziej tylko porównawcze.

| Rodzaj (przebiegi × czas) | Tryb | Żądania w awarii | Nie-200 | Nieudane operacje Redisa w logu | errno z logu | Czas żądania w awarii p50 / p99 |
|---|---|---|---|---|---|---|
| odmowa (3 × 120 s) | persistent | 136 853 / 162 027 / 187 807 | 0 | równe liczbie żądań | `Connection refused` | 20–26 / 35–60 ms |
| | classic | 55 566 / 50 547 / 60 434 | 0 | równe liczbie żądań | `Connection refused` | 62–73 / 97–129 ms |
| zatrzymany kontener (1 × 180 s) | persistent | 98 378 | 0 | 98 378 | `getaddrinfo for redis failed` | 53 / 120 ms |
| | classic | 63 032 | 0 | 63 032 | jw. | 84 / 207 ms |
| zawieszony (`docker pause`, 1 × 300 s) | persistent | 4 828 | 0 | 4 828 | `read error on connection` | 2019 / 2083 ms |
| | classic | 4 786 | 0 | 4 786 | jw. | 2038 / 2062 ms |
| timeout sieciowy (DROP, 3 × 600 s) | persistent | 9 569 / 9 569 / 9 569 | 0 | równe liczbie żądań | `Connection timed out` | 2019–2021 / 2038–2042 ms |
| | classic | 9 445 / 9 481 / 9 461 | 0 | równe liczbie żądań | jw. | 2037–2041 / 2110–2190 ms |

We wszystkich 18 przebiegach: `/health` 200 w trakcie awarii, proces API działa bez restartu i bez OOM,
0 × `zend_mm_heap`.

Powrót (wszystkie przebiegi): 30 s obciążenia bez odpowiedzi innej niż 200; 16 połączeń API z Redisem po stronie
API (gniazda `ESTABLISHED` w `/proc/net/tcp` kontenera), wiek najstarszego równy czasowi od powrotu, czyli każdy
wątek otworzył jedno nowe połączenie i go nie zmieniał; 23–24 nowe połączenia Redisa w 30 s (16 wątków i ok. 7 spoza
API, jak w §4); 31 utworzeń koszyka: 30 × 201, 1 × 429. Po odmowie Redis pokazuje 32–48 klientów z adresu API, bo
`REJECT` zrywa połączenia tylko po stronie API, a Redis trzyma osierocone gniazda do ich wygaśnięcia; API ma ich 16.

Pierwsze żądania po powrocie (`measurement/p10first.sh`, `p10first.txt`), persistent, 19:27–19:47: awaria
20 s (DROP 120 s) pod zapisem koszyka N=32, a zaraz po jej końcu, bez obciążenia pomiędzy, 31 utworzeń koszyka z nowego
adresu, potem 30 s zapisu. Po 2 przebiegi na rodzaj (odmowa, zatrzymanie, zawieszenie, DROP): w każdym 30 × 201,
1 × 429 w ciągu 0,5 s od powrotu, 0 nie-200 w kolejnych 30 s, proces działa, 0 × `zend_mm_heap`. Limiter liczy
więc od pierwszych żądań po powrocie.

Ostrzeżenia „po powrocie”: `p10.sh` liczy je od znacznika czasu z dokładnością do sekundy, więc łapie też ostrzeżenia
z ostatniej sekundy awarii. Tak powstało 16 ostrzeżeń w `persistent drop 3` i w obu zawieszeniach `p10first`
(treść: `read error on connection`, czyli żądania jeszcze w trakcie awarii). Przebieg z dokładnym znacznikiem
(`measurement/p10first-ts.sh`, koniec `p10first.txt`): ostatnie ostrzeżenie 0,37 s przed wznowieniem Redisa,
0 po nim.

Obserwacje:

- **Odmowa:** wariant `persistent` przekracza kryterium 100 tys. nieudanych połączeń w każdym przebiegu (137–188 tys.).
  `classic` jest odniesieniem, wolniejszym przy zapisie bez trwałego PDO, i ma 51–60 tys.
- **Timeout sieciowy i zawieszony Redis:** każde żądanie z limitem trwa ok. 2 s, tak samo w `persistent` i `classic`
  (połączenie z Redisem jest trwałe w obu). **Hipoteza** o składzie (zmierzony w skrypcie syntetycznym
  weryfikatora tylko dla zawieszonego Redisa): 1 s `timeout` zestawienia albo `read_timeout` sprawdzenia połączenia
  wziętego z puli i 1 s `read_timeout` kolejnej próby (nowe `pconnect` i `SELECT`), potem fail open. Wymaganie
  „nie później niż `classic` w tym samym scenariuszu” jest spełnione. 16 wątków zajętych po 2 s daje 14 żądań/s:
  awaria Redisa ogranicza wtedy całe API, a nie tylko trasy z limitem. Przed #992 (połączenie leniwe, nietrwałe)
  żądanie czekało tyle samo: porównanie niżej.
- **Przed i po #992** (`measurement/cmp.sh`, `cmp.txt`, 20:38–21:09, host bez innych pomiarów): obraz `prod` z `main`
  `a29e291f` (phpredis 6.3.0, połączenia leniwe, nietrwałe) wobec obrazu gałęzi (`classic`), po 2 przebiegi 60 s na
  rodzaj awarii, na przemian. Zawieszenie i DROP: p50 2035–2040 ms przed, 2035–2045 ms po, 8 żądań/s w obu; p99
  2063–2070 ms przed, 3070–3111 ms po (pierwsze żądanie wątku sprawdza połączenie z puli: ok. 16 z ok. 1000 żądań).
  Odmowa: 453–507 i 473–523 żądań/s, p50 61–68 i 60–64 ms. Wszędzie 0 nie-200, proces bez restartu. Po powrocie
  limit działał w każdym przebiegu po zmianie; przed zmianą raz nie zadziałał (`main drop 1`: 31 × 201). Regresji
  czasu poza p99 pierwszego żądania wątku nie ma.
- **Po rebase na `9a3228d1` (PERF-3 #1024):** DSN limiterów ma limity 50 ms zamiast 1 s (spec PERF-3, R2a). Pomiary
  tego raportu powstały z limitami 1 s; przy 50 ms ten sam skład dawałby ok. 0,1 s na żądanie z limitem. To hipoteza,
  niezmierzona na obrazie po rebase.
- **Koszt na żądanie w stanie ustalonym:** połączenie z puli dodaje do każdego żądania z limitem `ECHO` (sprawdzenie
  połączenia przez phpredis) i `SELECT 0` (Symfony `RedisTrait`) obok poleceń blokady i licznika; nowych połączeń
  nie ma (weryfikator, `INFO commandstats`).

## 7. Pozostałe użycia phpredis w API

Aktualizacja rozszerzenia dotyczy całego obrazu API (HTTP, konsola, workery). `git grep` w `apps/api/src`
i `config`: phpredis używają tylko limitery (blokady `RedisStore` i pula `cache.rate_limiter` przez
`rate_limiter.redis_connection`) i komenda `rate-limit:check` (CronJob, to samo połączenie). `RedisProbe` (sonda
gotowości) używa zwykłego gniazda. Sesje PHP nie są w Redisie, workery Messengera nie używają Redisa. Sklep łączy się
z Redisem klientem Node i nie zależy od zmiany. Testy: pełne `make -C apps/api test` przechodzi na obrazie z 6.4.0RC1
(m.in. `RedisRateLimitTest`, `RateLimitLockTest`, `RateLimitCheckCommandRedisTest`).

Serializator phpser jest nowy w 6.4 i wyłączony; w 6.3.0 go nie było, a kod ani konfiguracja go nie wybierają
(`Redis::SERIALIZER_PHPSER` nieużywane), więc jego brak niczego nie zmienia.
