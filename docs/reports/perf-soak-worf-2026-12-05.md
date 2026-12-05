# Przebieg `soak` (W14) na worf.pl po promocji 2026-12-05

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
żaden inny próg nie padł. Przyczyny 0,08% błędów `api_listing` nie zbadano (brak logów API z tego okna w sesji),
więc nie wiadomo, czy to jedna fala, czy rozproszone błędy.

### Pamięć podów (`top.log`, średnie z sześciu równych części przebiegu, Mi)

| Pod | 1 | 2 | 3 | 4 | 5 | 6 |
|---|---|---|---|---|---|---|
| varnish | 107 | 137 | 162 | 166 | 172 | 185 |
| imgproxy | 27 | 38 | 49 | 49 | 60 | 98 |
| elasticsearch-0 | 4548 | 3407 | 5395 | 6142 | 5663 | 5144 |
| api, store, store-checkout, postgres-0, redis-cache, workery | bez trendu (zmiana poniżej 5% albo poniżej 40 Mi) | | | | | |

Restartów podów nie było (`make status` po przebiegu: żaden pod nie ma `RESTARTS` > 0).

- **Obserwacja:** Varnish i imgproxy rosną przez cały przebieg bez plateau; Elasticsearch waha się 3,4–6,1 GB
  (limit 8Gi).
- **Hipoteza:** to wypełnianie cache'ów (Varnish i imgproxy zaczęły od zimnych po wdrożeniu), a nie wyciek. Dwie
  godziny tego nie rozstrzygają.

## Ocena względem W14

| Wymaganie W14 | Wynik |
|---|---|
| brak trendu wzrostu p95 | **nieocenione**: wynik nie ma podziału na kroki (`steps` puste); dane są w Grafanie pod `testid=perf-measure-20261205194859-shop` |
| brak trendu wzrostu pamięci | **niespełnione dla Varnisha i imgproxy** (rosną do końca; przyczyna to hipoteza) |
| brak trendu zaległości i rozmiaru tabel kolejek | **niesprawdzone** (zaległości: `failed: 0`, `outbox` i pozostałe 0 po przebiegu; rozmiaru tabel nie mierzono) |
| 0 restartów i OOM | spełnione |
| próg k6 | **niespełnione**: `http_req_failed` |

W14 nie jest spełnione ani rozstrzygnięte. Przebieg nie wykazał błędów zamówień ani utraty zapisów (0 odrzuconych).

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

1. Przyczyna 0,08% błędów `api_listing` (logi API z 20:49–22:49 w Grafana Cloud).
2. Trend p95 w czasie (Grafana, `testid` wyżej).
3. Czy Varnish i imgproxy mają plateau: dłuższy przebieg albo pomiar po rozgrzaniu.
4. Zgodność danych z profilem `server` (5 vs 10 mln zamówień) przed kolejnym W13.
5. Pełne W14 wymaga tokenu panelu (zapisy i świeżość).
6. Weryfikacja metryk z #1192 (zgłoszenie #1194) po tym wdrożeniu: nie wykonana w tej sesji.
