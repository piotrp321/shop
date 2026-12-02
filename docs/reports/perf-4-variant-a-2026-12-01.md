# PERF-4 wariant A: trwałe połączenia PostgreSQL, P1–P3, W13 i P10 (2026-11-30 – 2026-12-02)

Specyfikacja: [`docs/features/api-runtime/spec.md`](../features/api-runtime/spec.md) (R1–R5, P1–P11). Surowe wyniki
i skrypty: [`perf-4-variant-a-2026-12-01/measurement/`](perf-4-variant-a-2026-12-01/measurement/).

Raport rozdziela **obserwacje** od **hipotez**. Wszystkie przebiegi szły na hoście deweloperskim (Apple M4 Max,
Docker 16 CPU), na którym w tym samym czasie działały stosy innych sesji (load average 13–25): czasy i przepustowości
są **porównawcze** między trybem A i classic tej samej rewizji w tym samym scenariuszu, nie są wynikiem pomiaru
wydajności. Dowodem zmiany są kody odpowiedzi, stan procesu i liczba połączeń.

## 1. Wynik w skrócie

- P1, P2, W13, P3 (b), P10 PostgreSQL (odmowa, stop, pause) na stosie `server` (noc 2026-11-30, obraz
  `pa-api:a`/`pa-api:classic` z gałęzi przed rebase): §3.
- P10 PostgreSQL DROP ×3 i Elasticsearch (odmowa ×3, stop, pause, DROP ×3) na własnym stosie `pconn` (dane `make seed`,
  2026-12-02, rewizja `06df0897`, obraz `prod` i jego wariant classic): §4.
  - We wszystkich przebiegach: proces API żyje, 0 restartów, 0 × `zend_mm_heap`/`SIGSEGV`, kody w trakcie awarii jak
    w classic.
  - PostgreSQL DROP: A nie trzyma wątków dłużej niż classic w oknie 10 min; po powrocie 0 × 5xx w A i classic.
  - Elasticsearch przed R6: po powrocie A ma 5xx (17–42% odpowiedzi), classic 0. Przyczyna nie jest awaria ani
    trwałe PDO: A obsługuje listę 2–3 razy szybciej i **wyczerpuje porty efemeryczne do Elasticsearcha** (każde
    żądanie otwiera nowe połączenie HTTP; 28 231 gniazd `TIME_WAIT` = cały zakres portów); to samo bez żadnej awarii
    (§4.3).
  - Elasticsearch po R6 (trwałe połączenie HTTP na wątek, w tym samym PR, §4.4): bez awarii 0 gniazd `TIME_WAIT`,
    16 połączeń, 0 × 5xx przy 1 376 odpowiedziach listy/s (przed: 42 317 × 503 przy 1 044/s); P10 odmowa, stop
    i DROP: po powrocie 0 × 5xx.

## 2. Warunki

- Noc 2026-11-30 (§3): stos `perf-server` (profil `server`), API na rdzeniach 0–7, k6 na 8–15, skrypt `pa.sh`,
  wynik `pa-2026-11-30-night.txt`.
- 2026-12-02 (§4): stos `pconn` (`.ao/setup`, dane `make seed`), kontener API `prod` z rewizji `06df0897` (A) i ten
  sam obraz z `app.database.persistent_connections: false` (classic), bez `cpuset`, `SEARCH_SLOTS=32` w obu trybach
  (przy domyślnych 8 lista przy N=32 dostaje 503 `no_slot` także bez awarii, co zasłaniałoby wynik), skrypt
  `p10-pconn.sh` (na wzór `pa.sh`, z sondą `/health` co 15 s w trakcie awarii), wynik `p10-2026-12-02.txt`.
  Awarie: `iptables` w przestrzeni sieciowej zależności (obraz `n992-ipt`), `docker stop`, `docker pause`. Commit
  `eaa830fe` (kolejność wpisu w logu po wymianie połączenia) powstał po pomiarze i nie zmienia zachowania połączenia.
- 2026-12-02 wieczorem (§4.4): ten sam stos i dane po ponownym `.ao/setup`, obraz `prod` rewizji `07241439` (przed
  R6) i ten sam obraz z R6 (`1282e4ab`), oba w trybie A, `SEARCH_SLOTS=32`, load average hosta 11–20; wyniki
  `es-r6-2026-12-02.txt` (nagłówek P10 podaje identyfikator obrazu przed R6, przebiegi `b` szły na obrazie z R6).

## 3. Noc 2026-11-30 (profil `server`)

| Wymaganie | Wynik |
|---|---|
| P1 (a) i (b) | ×3,2–7,5 w (a), ×3,3–7,3 w (b) (produkt, odczyt i zapis koszyka, 3 sparowane powtórzenia) |
| P2 | p95 przy N=1 w A nie gorszy niż classic |
| W13 | A: 13 385 zamówień z podwójnym `Idempotency-Key`, 0 rozbieżności sum, linii i rezerwacji; classic: 5 602, 0 |
| P3 (b) | po `pg_terminate_backend` wszystkich 16 połączeń A: 129 tys. żądań, 0 błędów, 16 połączeń |
| P10 PG odmowa ×3 | 325–344 tys. nieudanych połączeń na przebieg, kody jak classic, `/health` 200, proces żyje |
| P10 PG stop, pause | proces żyje, kody jak classic; przy `pause` wątki czekają w A i classic (dopuszczone w P10) |

## 4. P10 2026-12-02 (stos `pconn`)

### 4.1 PostgreSQL DROP (3 × 600 s, strona produktu, N=32)

| Przebieg | w trakcie (A / classic) | `/health` w trakcie | po powrocie (A / classic) |
|---|---|---|---|
| #1 | 316 timeoutów klienta 60 s + 4 × 5xx / 304 + 16 × 5xx | brak odpowiedzi w 20 s od 2. sondy do zdjęcia reguły w obu | 0 × 5xx / 0 × 5xx, pierwsze `/health` po 1–2 s |
| #2 | 315 + 5 / 304 + 16 | jw. | 0 / 0 |
| #3 | 315 + 5 / 304 + 16 | jw. | 0 / 0 |

Obserwacje: w obu trybach wszystkie 16 wątków czeka na PostgreSQL przez całą awarię i zwalnia się w ciągu 1–2 s po
zdjęciu reguły; A nie trzyma wątków dłużej niż classic. W A połączenie trwałe przeżywa awarię (retransmisje TCP
trwają dłużej niż 10 min), więc po powrocie nie ma ostrzeżenia o wymianie połączenia; classic kończy zestawienia
błędem po limicie SYN (16 × 5xx), A tylko dla wątków bez połączenia trwałego (4–5 × 5xx).
Hipoteza (niezmierzona): przy awarii dłuższej niż `tcp_retries2` (ok. 15 min) połączenie trwałe A zostanie uznane
za martwe, a wymiana doda jedną próbę zestawienia z limitem SYN, czyli do ok. 2 min więcej niż w classic.
Ani A, ani classic nie mają klienckiego limitu czasu PostgreSQL (`connect_timeout`, `tcp_user_timeout`); należy
do PERF-1.

### 4.2 Elasticsearch (lista sklepu, N=32)

| Rodzaj | w trakcie: 5xx A / classic | `/health` w trakcie | po powrocie: 5xx A / classic |
|---|---|---|---|
| odmowa ×3 (120 s) | 201–294 tys. / 61–63 tys. (wszystkie odpowiedzi, `cause=connection`, ponad 100 tys. nieudanych połączeń na przebieg w A) | 200 | 3 333, 7 067, 17 223 / 0 |
| stop (180 s) | 140 tys. / 89 tys. (`Could not resolve host`) | 200 | 23 656 / 0 |
| pause (300 s) | 2 384 / 2 368 (limit odczytu 4 s) | 200 | 26 460 / 0 |
| DROP ×3 (600 s) | 9 453–9 520 / 9 395–9 440 (limit połączenia 2 s) | 200 w 1–2 s | 17 073, 21 157, 21 118 / 0 |

We wszystkich przebiegach: proces żyje, 0 restartów, 0 × `zend_mm_heap`/`SIGSEGV`, 16 połączeń PostgreSQL w A,
0 w classic. Kody w trakcie awarii są w obu trybach te same (503 `search_unavailable`), trasa bez Elasticsearcha
odpowiada.

### 4.3 Przyczyna 5xx po powrocie Elasticsearcha

- Powtórzenie odmowy 30 s i 120 s z następnym 30 s ruchem przy niższej przepustowości hosta (670–844 odpowiedzi/s):
  0 × 5xx po powrocie. 5xx wracają, gdy A przekracza ok. 900 odpowiedzi listy/s.
- Ten sam ruch bez żadnej awarii (`es-time-wait.sh`, 90 s): A 921 odpowiedzi/s, 39 117 × 503 `search_unavailable`
  `cause=connection` („Failed to connect to elasticsearch port 9200 after 0 ms”), gniazd `TIME_WAIT` API do
  `elasticsearch:9200` 28 231, czyli cały `ip_local_port_range` (32768–60999); Elasticsearch nie odrzucił ani jednego
  zapytania (`thread_pool.search.rejected` 0). Classic przy 322 odpowiedziach/s: 22 805 `TIME_WAIT`, 0 × 5xx.
- Wniosek (potwierdzony zmianą jednego czynnika, przepustowości): każde żądanie listy otwiera nowe połączenie HTTP
  do Elasticsearcha, a gniazdo po nim zostaje 60 s w `TIME_WAIT`, więc jeden pod API obsłuży najwyżej ok. 470 żądań
  z wyszukiwarką na sekundę w każdym trybie. Classic tej granicy w tym teście nie osiągał; A ją przekracza. To ten sam
  mechanizm co #992 dla Redisa, dla Elasticsearcha.

### 4.4 Po R6: trwałe połączenie HTTP z Elasticsearchem

Zmiana (`ElasticsearchClientFactory`, specyfikacja R6): w trybie web klienci Elasticsearcha używają trwałej pamięci
połączeń cURL wątku (`extra.use_persistent_connections` klienta `symfony/http-client`, `curl_share_init_persistent`
z PHP 8.5), bez nowej zależności; konsola, workery i środowiska testowe bez zmian.

Lista bez awarii, N=32, 90 s (`es-time-wait.sh`), oba obrazy w trybie A, jeden po drugim:

| Obraz | odpowiedzi/s | 5xx | `TIME_WAIT` do Elasticsearcha (co 15 s) | połączenia z Elasticsearchem |
|---|---|---|---|---|
| przed R6 (`07241439`) | 1 044 | 42 317 × 503 `cause=connection` | 16 583, potem 28 231 (cały zakres 32768–60999) | 0–6 |
| R6 (`1282e4ab`) | 1 376 | 0 | 0 | 16 (po jednym na wątek) |

P10 Elasticsearcha na obrazie z R6 (lista, N=32, tryb A, po jednym przebiegu):

| Rodzaj | w trakcie | `/health` w trakcie | po powrocie |
|---|---|---|---|
| odmowa (120 s) | 236 834 × 503 (wszystkie, ponad 100 tys. nieudanych połączeń) | 200 | 0 × 5xx z 36 146 (1 203/s) |
| stop (180 s) | 208 219 × 503 (`Could not resolve host`) | 200 | 0 × 5xx z 37 051 (1 234/s); stare połączenia po restarcie Elasticsearcha wymienione bez błędu |
| DROP (600 s) | 9 542 × 503, p50 2,01 s (jak przed R6: 2,02 s, classic 2,03 s) | 200 w 1–2 s | 0 × 5xx z 49 752 (1 658/s) |

We wszystkich: proces żyje, 0 restartów, 0 × `zend_mm_heap`/`SIGSEGV`, 16 połączeń PostgreSQL. Przed R6 te same
rodzaje dawały po powrocie 3 333–26 460 × 5xx (§4.2). Kryterium P10 „0 × 5xx po powrocie” dla Elasticsearcha jest
spełnione w tych przebiegach.

## 5. Decyzja

Granicę z §4.3 usuwa R6 w tym samym PR co A (2026-12-02: A nie wchodzi bez tej zmiany, oba w jednym wdrożeniu;
specyfikacja D8). Odrzucone: `tcp_tw_reuse` w podzie API (R4: ukrywa przyczynę) i wstrzymanie A. Na worf.pl lista
idzie najpierw przez cache sklepu i Varnisha; kody po powrocie pod ruchem potwierdza profil `overload` (B8).

## 6. Niezmierzone

- W14 (2 h przy 70%) i kody po powrocie z profilu `overload` na worf.pl (B8).
- PostgreSQL DROP dłuższy niż `tcp_retries2` (hipoteza z §4.1).
- P10 Elasticsearcha po R6 dla `pause` i powtórzeń odmowy i DROP (×3) oraz odniesienie classic po R6: zmierzone po
  jednym przebiegu odmowy, stopu i DROP w A.
