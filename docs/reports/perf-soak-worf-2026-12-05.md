# Przebieg `soak` (W14) na worf.pl po promocji 2026-12-05

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Wdrożona rewizja: `main` 795f9af2 (promocja #1197: Next 16.5.0 i P3–P5 sklepu, podział zapytania listingu frazy #1185,
nowe metryki #1192, limit pamięci Elasticsearcha 8Gi). Narzędzia pomiaru: rewizja d401c297 (`dirty_tools=0`; `load/`
i `infra/k8s/scripts` takie jak w 795f9af2). Dane: profil `server` (10 mln produktów, 5 025 861 zamówień). Przebieg
na prośbę właściciela, mimo że CPU worf.pl jest znanym ograniczeniem (`perf-cpu-benchmark-2026-12-05.md`). Godziny w czasie
polskim. Przebieg jest pojedynczy, więc liczby są obserwacjami, a nie wynikiem akceptacyjnym. Wyniki surowe:
`perf-soak-worf-2026-12-05/`.

## Przebieg

| Godzina | Cel | Parametry |
|---|---|---|
| 20:36–20:48 | `measure` etap `w13` (pełny) | `MEASURE_DEMO_PROFILE=server`, `MEASURE_W13_WAIT=0` |
| 20:49–22:49 | `measure` etap `shop`, profil `soak` | `CAPACITY_SCALE=0.18`, `SHOP_SCENARIOS=browse,api_listing,checkout`, `SHOP_SECONDS=7200`, `MEASURE_W13_WAIT=900` |
| 22:50 | W13 po przebiegu (zawężony) | odmowa: brak zapisu pełnej weryfikacji |

**Tempo.** Profil `soak` mnoży `CAPACITY_SCALE` przez 0,7 (`load/shop.js`: „CAPACITY_SCALE × 0.7”). `CAPACITY_SCALE=0.18` oznaczał
zmierzoną przepustowość 0,18 wymaganego tempa (szacunek sesji z raportu `perf-shop-worf-2026-12-05.md`, gdzie już krok 0,25
miał 16% błędów), więc rzeczywiste tempo przebiegu wyniosło **0,126 wymaganego**: browse 18,9, api_listing 3,78, checkout
2,52 iteracji/s (`plan` w `shop.jsonl`). To mniej, niż zakładał szacunek „70% przepustowości”, i **nie jest zmierzone
70% przepustowości worf.pl**. Scenariusze `writes` i `freshness` pominięto: wymagają tokenu sesji panelu (`load/README.md`,
„Token”), którego sesja nie ma.

## Wyniki

| Scenariusz | żądania | req/s | p50 ms | p95 ms | p99 ms | 5xx i sieć |
|---|---|---|---|---|---|---|
| browse | 408 237 | 56,7 | 5,9 | 164 | 382 | 0% |
| api_listing | 27 360 | 3,8 | 54,2 | 279 | 675 | 0,08% (ok. 22) |
| checkout | 47 980 | 6,66 | 30,7 | 83,7 | 113 | 0% |

Złożono 11 980 zamówień, 0 odrzuconych zapisów, 0 × 429. Próg k6 `http_req_failed: rate==0` przekroczony (k6 kod 99);
żaden inny próg nie padł. Przyczyna 0,08% błędów `api_listing`: sekcja „Błędy 503 na starcie”.

### Pamięć podów (`top.log`, średnie z sześciu równych części przebiegu, Mi)

| Pod | 1 | 2 | 3 | 4 | 5 | 6 |
|---|---|---|---|---|---|---|
| varnish | 107 | 137 | 162 | 166 | 172 | 185 |
| imgproxy | 27 | 38 | 49 | 49 | 60 | 98 |
| elasticsearch-0 | 4548 | 3407 | 5395 | 6142 | 5663 | 5144 |
| api, store, store-checkout, postgres-0, redis-cache, workery | bez trendu (zmiana poniżej 5% albo poniżej 40 Mi) | | | | | |

Restartów podów nie było (`make status` po przebiegu: żaden pod nie ma `RESTARTS` > 0).

- **Obserwacja:** Varnish i imgproxy rosną przez cały przebieg; Elasticsearch waha się 3,4–6,1 GB (limit 8Gi).
  Rozbicie wzrostu: sekcja „Wzrost pamięci Varnisha i imgproxy”.

## Analiza z danych Grafana Cloud (2026-12-06)

Źródła: Prometheus i Loki stosu Grafana Cloud, okno 20:49–22:49, `testid=perf-measure-20261205194859-shop`. Nic nie
uruchamiano na serwerze ani nie zmieniano.

### Błędy 503 na starcie

- **Obserwacja:** wszystkie 22 odpowiedzi 503 `api_listing` padły w pierwszej minucie przebiegu (20:50); później k6 nie
  zarejestrowało ani jednej (`k6_http_reqs_total{status="503"}`).
- **Obserwacja (logi API, 20:49:23–20:49:24):** ostrzeżenia `search_unavailable` z przyczyną `no_slot` („No search place of
  this pod is free”) i `timeout` („Elasticsearch is unreachable (search): Idle timeout reached … _msearch”) oraz
  `RedisException … went away` / `read error on connection to redis:6379` (limity zapisów koszyka i płatności przechodziły
  bez limitu). W oknie 5 min: 67 × `no_slot`, 30 × timeout Elasticsearcha, 4 × Redis; do końca przebiegu po jednym
  zdarzeniu timeoutu (22:10) i Redisa (21:50, 22:25). Sklep zalogował `catalog_degraded … status_503` 75 razy w tym samym
  oknie i raz o 22:10.
- **Wniosek (z obserwacji):** 503 to odrzucenie listingu przez brak wolnego miejsca wyszukiwania w jedynym podzie API
  (zamierzone ograniczanie obciążenia, `SEARCH_SLOTS`) i timeouty Elasticsearcha przy gwałtownym starcie: setup k6 i
  pierwsze iteracje uderzyły w zimne cache'e zaraz po wdrożeniu. **Hipoteza:** zerwane połączenia Redisa w tej samej
  sekundzie mają tę samą przyczynę (przeciążenie serwera na starcie); przyczyny po stronie Redisa nie badano.
- To nie jest błąd stanu ustalonego: przez następne 1 h 59 min `api_listing` miał 0 błędów. Próg `rate==0` padł więc przez
  start, a nie przez trend.

### Trend p95

p95 w ms w kolejnych oknach 10-minutowych (`k6_http_req_duration_p95`, odpowiedzi 2xx; pierwsze okno zawiera start):

| Ścieżka | okna 1–12 |
|---|---|
| category | 455, 396, 388, 378, 376, 378, 376, 378, 376, 381, 378, 374 |
| search | 336, 264, 254, 252, 250, 247, 246, 245, 245, 250, 247, 244 |
| search_filtered | 582, 502, 488, 491, 483, 477, 472, 476, 475, 480, 476, 472 |
| product | 130, 104, 97, 93, 90, 88, 86, 87, 88, 89, 88, 87 |
| api_listing | 307, 256, 265, 265, 265, 266, 265, 269, 273, 278, 280, 278 |
| checkout | 124, 108, 107, 107, 106, 106, 106, 106, 106, 108, 108, 107 |
| cart_add | 77, 64, 63, 62, 63, 62, 61, 62, 61, 62, 62, 61 |
| page_site | 12, 10, 9, 9, 9, 9, 9, 9, 9, 9, 9, 9 |

Po pierwszym oknie p95 jest płaskie. Jedyny ruch w górę ma `api_listing` (265 → 278 ms, +5% w drugiej połowie): na tej
próbie nie da się go odróżnić od szumu. p95 po stronie API z histogramu Caddy (nowa metryka z #1192, okno 5 min):
204, 207, 200, 195 ms (co 30 min), p99 ok. 425–440 ms. Sklep (proces Node): wykorzystanie pętli zdarzeń 0,26–0,29, sterta
ok. 95–112 MB, bez trendu. Zastrzeżenie: k6 wysyła percentyle za interwał wysyłki, a nie kroczące od początku, więc
okno nie zawiera zmian niższych niż interwał.

### Wzrost pamięci Varnisha i imgproxy

Źródło: `container_memory_*` (cAdvisor), próbki co 20 min, Mi.

| | zestaw roboczy | RSS | cache plików |
|---|---|---|---|
| Varnish | 17 → 176 | 9 → 124 | 24 → 82 |
| imgproxy | 25 → 99 | 24 → 24 (płaskie) | 51 → 108 |

- **imgproxy (obserwacja):** RSS stoi w miejscu; rośnie tylko cache plików jądra, czyli pamięć do odzyskania. To nie jest
  wyciek procesu.
- **Varnish (obserwacja):** rośnie RSS, nie cache plików. Magazyn to `malloc` 256M (`varnish.size`), limit kontenera 384Mi,
  a RSS po 2 h ma 124 Mi, czyli jest poniżej limitu magazynu. **Wniosek:** wzrost jest zgodny z wypełnianiem ograniczonego
  magazynu (zimny start po wdrożeniu). Że kończy się na ok. 256M plus narzut, wynika z konfiguracji, nie z tego przebiegu;
  plateau nie zostało zaobserwowane, bo nie wypełniono magazynu.
- Elasticsearch: 3,4–6,1 GB, bez trendu wzrostu (część to cache plików; nie rozbijano).

### Weryfikacja metryk z #1192 (issue #1194)

| Metryka | Stan | Dowód |
|---|---|---|
| API: histogram Caddy (p95/p99) | **działa** | `caddy_http_request_duration_seconds_bucket`, `histogram_quantile` zwraca wartości |
| Sklep: metryki procesu Node (job `shop/store`) | **działa** | `nodejs_eventloop_*`, `nodejs_heap_*`, `process_*`; 79 serii |
| Varnish: `varnish-otel` (job `shop/varnish`) | **nie działa** | `up{job="shop/varnish"}` = 0 w całym oknie; w Prometheusie są tylko 3 serie jobu (`up` i serie alertów), żadnego `varnish_*` |
| imgproxy | brak (nie należał do #1192) | w Prometheusie brak metryk `imgproxy_*` |

- **Obserwacja:** cel Varnisha jest odkrywany (ma serię `up` z podem), kontener `metrics` startuje (log „starting Varnish
  OTEL” 19:56), ale scrape kończy się porażką; w Loki brak błędów Alloy dotyczących Varnisha. W konfiguracji chartu
  (`varnish.yaml`) sidecar nasłuchuje na 9464, a Alloy odkrywa go po porcie o nazwie `metrics`; Varnish nie ma wpisu w
  `network-policies.yaml`.
- **Nie wiadomo**, dlaczego scrape pada (nie badano na serwerze, nie wolno bez zgody poza celami Makefile). Hipotezy do
  sprawdzenia: sidecar nasłuchuje na innym adresie niż pod IP, albo inny port eksportera niż 9464.
- Skutek: liczniki trafień i chybień Varnisha nie trafiają do Grafany, więc skuteczności tej warstwy cache nie da się z
  niej odczytać (`k6_cache_hits_rate` mierzy tylko po stronie klienta).
- Liczba serii stosu w oknie: 6 705 aktywnych (limit planu darmowego 10 000); na joby sklepu przypada 79 (store), 72 (api),
  30 (rabbitmq) i 3 (varnish).

## Ocena względem W14

| Wymaganie W14 | Wynik |
|---|---|
| brak trendu wzrostu p95 | spełnione w tym przebiegu: p95 po rozgrzaniu płaskie we wszystkich ścieżkach (sekcja „Trend p95”) |
| brak trendu wzrostu pamięci | **niespełnione formalnie** dla Varnisha (RSS 9 → 124 Mi do końca) i imgproxy (zestaw roboczy 25 → 99 Mi, RSS płaski); wzrost ma wyjaśnienie (sekcja „Wzrost pamięci”), ale 2 h nie pokazało plateau Varnisha |
| brak trendu zaległości i rozmiaru tabel kolejek | **niesprawdzone** (zaległości: `failed: 0`, `outbox` i pozostałe 0 po przebiegu; rozmiaru tabel nie mierzono) |
| 0 restartów i OOM | spełnione |
| próg k6 | **niespełnione**: `http_req_failed` |

W14 nie jest spełnione: próg k6 padł (błędy tylko na starcie), a pamięć Varnisha nie osiągnęła plateau. Przebieg nie
wykazał błędów zamówień ani utraty zapisów (0 odrzuconych). Przebieg przy tempie 0,126 wymaganego nie jest też
przebiegiem przy 70% przepustowości, więc nie rozstrzyga W14 dla serwera.

## W13

- **Przed przebiegiem (pełny):** jedno naruszenie: `The profile server has 10000000 orders of the generator, 5025861 of them
  exist`. Specyfikacja zmieniła profil `server` z 5 na 10 mln zamówień (`docs/features/demo-data/spec.md`, D4), a dane
  na worf.pl powstały z poprzedniego profilu. Pozostałe sprawdzenia przeszły, `app:messaging:check`: `failed: 0`.
- **Po przebiegu (zawężony):** odmowa („no full verification is recorded”). Obserwacja: pełna weryfikacja, która się skończyła
  naruszeniem, nie zostawiła punktu odniesienia (kodu zapisu nie czytano), więc zamówień z przebiegu (11 980) **nie zweryfikowano**.
  `app:messaging:check`: `failed: 0`, `scheduled: ready 2`.
- **Wniosek:** dopóki dane nie mają 10 mln zamówień (regeneracja `generate` kasuje dane i wymaga zgody właściciela)
  albo profil nie zostanie zgodny z danymi, W13 na worf.pl nie przejdzie.

## Otwarte

1. Dlaczego scrape `shop/varnish` ma `up=0` (zgłoszenie #1217; nowe serie Varnisha są potrzebne do oceny jego cache).
   Weryfikacja #1194 jest więc częściowa: Caddy i Node działają, Varnish nie.
2. Plateau pamięci Varnisha (magazyn 256M niewypełniony po 2 h) i `api_listing` +5% p95: oba wymagają dłuższego albo
   powtórzonego przebiegu.
3. Błędy 503 na starcie: przy kolejnym pomiarze po wdrożeniu rozgrzać cache'e albo traktować pierwsze minuty osobno
   (próg `rate==0` obejmuje start). Zmiany w kodzie ani konfiguracji nie proponuję bez powtórzonego pomiaru.
4. Zgodność danych z profilem `server` (5 vs 10 mln zamówień) przed kolejnym W13.
5. Pełne W13 i W14 (zapisy panelu i świeżość wymagają tokenu panelu) po zmianie VPS-a (decyzja właściciela 2026-12-06).
