# PERF etap 3b: dane pomiarowe z worf.pl (2026-12-20)

Raport danych, bez analizy przyczyn i bez rekomendacji (analizę i backlog robi osobna sesja). Surowe dane i profile:
`~/perf-out/stage3b-2026-12-20/` (poza repo; zawierają tokeny i dane osobowe). Godziny w czasie polskim, o ile nie
podano UTC; pliki k6 i Varnisha są w UTC (CET = UTC+1).

## Zakres i co się nie udało

| Punkt zlecenia | Stan |
|---|---|
| 1. W10 przez Varnish, `realistic`, 0,25 / 0,5 / 0,75 | 0,25 i 0,5 zmierzone (0,5 dwa razy). **0,75 pominięty**: przy 0,25 węzeł ma 96% zajęcia CPU i 5xx, przy 0,5 k6 odrzuca 54% (`s05`) i 50% (`s05b`) iteracji browse |
| 2. Pętla zdarzeń Node, profil CPU `store` | p99 i max z metryk sklepu; p50 niedostępne (metryka go nie ma); dwa profile CPU po 60 s (`profiles/*.cpuprofile`) |
| 3. Pamięć przy 0,5 | Zebrane (Varnish, PostgreSQL, ES, page cache, working set), z zastrzeżeniami niżej |
| 4. SPX i Symfony Profiler | **Do uzupełnienia po naprawie `api-profiler`** (naprawia osobna sesja); w tym oknie nie wykonane: pod `api-profiler` (obraz z wdrożenia `profiler=true` z 17:35) nie przechodzi readiness (HTTP 500 na `/health`): `Unable to create the storage directory (%kernel.project_dir%/var/profiler)`, czyli ścieżka katalogu profili jest nieprzetworzonym wyrażeniem, a `PROFILER_DIR=/var/profiler/symfony` w środowisku poda jej nie nadpisuje. Zatrzymany (`profiler ON=0`), nic nie naprawiano (zakaz zmian charta) |
| 4. Sentry Tracing (`traces RATE=`) | **Nie wykonane**: brak dostępu do odczytu śladów Sentry z tej sesji, a `traces` restartuje pody. Zamiast tego liczba wywołań API na odsłonę wyliczona z logu Varnisha (`varnishncsa`): tabele niżej |
| 4. `pg_stat_statements`, `pg-activity` | Zebrane (reset przed 0,5, odczyt po) |
| 4. `search-slowlog` (próg 500 ms), `hot-threads` | Zebrane; slowlog wyłączony |
| W13 (spójność danych) | **Pominięty** na polecenie sesji nadrzędnej (osobna sesja). Pełną weryfikację uruchomioną na starcie zatrzymałem po ok. 2 min. Skrypt `measure` po każdym przebiegu uruchomił jeszcze W13 `scoped`, które zakończyło się kodem 1 (brak zapisu pełnej weryfikacji), więc wszystkie trzy przebiegi mają kod wyjścia 1 mimo kompletnych wyników k6 |

Przebieg zapisuje dane: zamówienia gości (`load-<n>@example.com`: 1476 + 3857 + 1945), ceny +1 gr i przyjęcia po 1 szt.
przez panel (konto `test-admin`). Konta testowe były włączone na czas okna (`test-accounts ON=1`), na końcu `ON=0`.

## Metoda

- Serwer: worf.pl, 8 współdzielonych vCPU, 32 GB, profil `server` (ok. 9,85 mln produktów), wdrożenie z obrazem profilera 17:35–17:40. `demo-traffic` wyłączony na czas okna (`ON=0`).
- Przebieg: `make -C infra/k8s measure MEASURE_STAGES=shop`, `MEASURE_SHOP_PROFILE=capacity`, `CAPACITY_SCALE=0,25 / 0,5`,
  `DISCOVER_PRODUCTS=600`, `LOAD_SEED` 11 / 12 / 13 (inna pula adresów w każdym przebiegu), `MEASURE_W13_WAIT=0`.
  Skala 1 = wymagana przepustowość (strony 150/s, listing API 30/s, zamówienia 20/s, zapisy panelu 50/s), więc
  0,25 = 37,5 strony/s, 0,5 = 75 stron/s. Strony idą Service'em `varnish` z `Host` publicznego adresu, trasy kasy do
  `store-checkout`, API bez Varnisha (`measure.sh`, etap `shop`). Model ruchu `realistic` (Zipf 0,9, boty 30%).
- Przebiegi: `s025` 17:01–17:08 UTC (300 s), `s05` 17:11–17:24 UTC (600 s), `s05b` 17:28–17:36 UTC (300 s, dla profilu CPU).
  Okno pomiarowe liczone od linii `setup: profile capacity` k6 (UTC) przez czas profilu.
- CPU węzła, `steal`, iowait, pamięć i CPU kontenerów: sampler co 15 s z node-exporter i cAdvisor (tylko odczyt przez API
  klastra), różnica liczników na początku i końcu okna.
- Trafienia Varnisha według rodzaju: `varnishncsa` (`%{Varnish:hitmiss}x`) w podzie `varnish`, klasyfikacja po ścieżce.
- Pętla zdarzeń: `nodejs_eventloop_*` z portu metryk 9464 każdego poda `store` i `store-checkout` co 15 s (okno metryki
  to czas od poprzedniego odczytu, więc odczyty Alloy skracają okna; p50 metryka nie podaje).
- Profil CPU: inspektor Node (`node-inspect`, sygnał USR1) jednej repliki `store` (`store-dc488b6c6-...`), CDP
  `Profiler.start`, próbkowanie 1 ms, 60 s, w trakcie `s05b`.
- Reset `pg_stat_statements` przed `s05` (18:11), odczyt po `s05` (ok. 18:27). Slowlog ES 500 ms włączony na czas `s05`.

## Zastrzeżenia (czytaj przed liczbami)

1. **Nasycenie.** Węzeł ma 96% zajęcia CPU przy 0,25 i 99% przy 0,5 (tabela CPU). Cel scenariusza browse to iteracje,
   nie odsłony: 90% iteracji to odsłona katalogu, 10% to koszyk (`load/shop.js`, `browse`). Przy 0,25 k6 wykonał
   11 110 z 11 250 iteracji (odrzucił 140), przy 0,5 20 741 z 45 000 (`s05`) i 11 267 z 22 500 (`s05b`). Odsłony
   udane (bez 5xx) to 31,8/s (0,25), 25,5/s (`s05`) i 27,3/s (`s05b`). Liczby 0,5 opisują sklep pod przeciążeniem.
2. **Restarty Varnisha (OOMKilled).** Kontener `varnish` (limit 768 Mi, storage `malloc` 512M) został zabity przez OOM
   dwa razy: 17:14:54 UTC (w `s05`, ok. 2 min po starcie) i 17:31:50 UTC (w `s05b`); working set dochodził do 780–790 MB
   w każdym przebiegu. Każdy restart zerował cache (`MAIN.uptime` 755 s po `s05`, 383 s po `s05b`), więc liczniki
   `varnishstat` przed i po `s05` oraz `s05b` się nie zgadzają (skrypt: „hits unknown”) i trafienia 0,5 pochodzą
   z k6 (kolumna `cache hit`), a nie z `varnishstat`. Log `varnishncsa` `s05` urywa się przy restarcie 17:14:54 UTC
   (15 831 żądań); w `s05b` go nie zbierano.
3. **Szum i `steal`.** `steal` 1,7–1,9% (współdzielone vCPU); węzeł jest bez luzu, więc wszystkie czasy zawierają
   kolejkowanie na CPU. Pomiar jest porównawczy względem tego samego węzła, nie bezwzględny.
4. **W13 i zapisy.** Po każdym przebiegu skrypt uruchomił W13 `scoped`, czytające tabele zamówień, płatności i stanów
   (ok. 10 GB, sekwencyjnie). Migawki „po” (PostgreSQL, ES, page cache) i odczyt `pg_stat_statements` powstały po tym
   odczycie, więc zawierają jego I/O: w `pg-top` widać zapytania `demo_verify_*` (nie ścieżka sklepu).
5. **Log Varnisha obejmuje także setup k6** (pula adresów, odkrywanie produktów, 1 wywołanie na pulę) i ruch
   `s025` od początku, więc liczba stron w logu jest wyższa niż w tabeli k6.
6. Prowadzone równolegle: przebieg `s05b` wykonał też dwa profile CPU 60 s i `hot-threads`/`pg-activity` w `s05`;
   profil CPU dokłada narzut (rzędu kilkunastu %) do jednej repliki.
7. Tunel SSH do API k3s (cudzy proces) padł w trakcie `s05`; sampler i kolektory wróciły po postawieniu własnego
   tunelu (luka kilku minut w `s05`, widoczna jako mniejsza liczba próbek: 31 z ok. 40 możliwych).

## 1. W10 przez Varnish (`realistic`)

Przebiegi tabel: `0,25` = `s025`, `0,5` = `s05` i `s05b`.

| Rodzaj | Przebieg | żąd. | /s | p50 ms | p95 ms | p99 ms | 5xx % | trafienia Varnisha |
|---|---|---|---|---|---|---|---|---|
| browse | 0,25 (s025, 300 s) | 33330 | 111.1 | 47.7 | 1738 | 3015.2 | 1.37 | 27.7% |
| browse | 0,5 (s05, 600 s) | 62223 | 103.7 | 355.3 | 6595.1 | 11913.3 | 5.47 | 32.6% |
| browse | 0,5 (s05b, 300 s) | 33801 | 112.67 | 326.2 | 6004.6 | 9143 | 5.87 | 31.8% |
| category | 0,25 (s025, 300 s) | 2842 | 9.47 | 357.1 | 2612.4 | 3553.5 | 7 | 45.8% |
| category | 0,5 (s05, 600 s) | 5451 | 9.09 | 2042.9 | 7627.3 | 10440.4 | 24.23 | 52.7% |
| category | 0,5 (s05b, 300 s) | 2986 | 9.95 | 2004.3 | 7099 | 9535.6 | 25.82 | 53% |
| category_filtered | 0,25 (s025, 300 s) | 454 | 1.51 | 704.4 | 2837.2 | 3681.3 | 10.79 | 6.2% |
| category_filtered | 0,5 (s05, 600 s) | 813 | 1.35 | 3068.5 | 7766.8 | 10092.1 | 45.14 | 4.7% |
| category_filtered | 0,5 (s05b, 300 s) | 456 | 1.52 | 3041.7 | 6857.2 | 9117.6 | 48.68 | 6.8% |
| search | 0,25 (s025, 300 s) | 2726 | 9.09 | 324.2 | 2257.1 | 3274.9 | 4.11 | 40.4% |
| search | 0,5 (s05, 600 s) | 5058 | 8.43 | 1856 | 6393.4 | 10513.1 | 20.05 | 51.8% |
| search | 0,5 (s05b, 300 s) | 2783 | 9.28 | 1939.3 | 6052.1 | 8867.9 | 21.16 | 51.4% |
| search_filtered | 0,25 (s025, 300 s) | 651 | 2.17 | 923 | 2722.5 | 3858.6 | 14.9 | 2.5% |
| search_filtered | 0,5 (s05, 600 s) | 1160 | 1.93 | 2789.6 | 6910.9 | 9357.4 | 51.38 | 3.7% |
| search_filtered | 0,5 (s05b, 300 s) | 630 | 2.1 | 2876.6 | 6654.8 | 8149.8 | 52.86 | 6.4% |
| product | 0,25 (s025, 300 s) | 3333 | 11.11 | 658.9 | 2726.5 | 4135.6 | 0 | 10.1% |
| product | 0,5 (s05, 600 s) | 6194 | 10.32 | 3784.3 | 8657.6 | 10733.9 | 1.66 | 10.8% |
| product | 0,5 (s05b, 300 s) | 3310 | 11.03 | 4130.9 | 8351.4 | 10147.5 | 2.11 | 8.1% |
| cart_add | 0,25 (s025, 300 s) | 1104 | 3.68 | 198.1 | 1313.3 | 3051.7 | 0 | - |
| cart_add | 0,5 (s05, 600 s) | 2065 | 3.44 | 1154.4 | 2609.9 | 3462.7 | 0 | - |
| cart_add | 0,5 (s05b, 300 s) | 1102 | 3.67 | 1135.8 | 2351.6 | 2952.7 | 0 | - |
| cart_read | 0,25 (s025, 300 s) | 1104 | 3.68 | 75.4 | 784 | 1604.2 | 0 | - |
| cart_read | 0,5 (s05, 600 s) | 2065 | 3.44 | 657.9 | 1840.7 | 2583.2 | 0 | - |
| cart_read | 0,5 (s05b, 300 s) | 1102 | 3.67 | 650.3 | 1753.6 | 2410.2 | 0 | - |
| cart_page | 0,25 (s025, 300 s) | 1104 | 3.68 | 184.7 | 2226.7 | 3745.8 | 0 | - |
| cart_page | 0,5 (s05, 600 s) | 2065 | 3.44 | 1867.4 | 4258.9 | 5583.5 | 0 | - |
| cart_page | 0,5 (s05b, 300 s) | 1102 | 3.67 | 1752.4 | 4357.1 | 5069.9 | 0 | - |
| page_site | 0,25 (s025, 300 s) | 10006 | 33.35 | 17.6 | 285.8 | 595.4 | 0 | - |
| page_site | 0,5 (s05, 600 s) | 18676 | 31.13 | 177.6 | 2833.8 | 10876.4 | 0 | - |
| page_site | 0,5 (s05b, 300 s) | 10165 | 33.88 | 166.9 | 1913.2 | 7081.5 | 0 | - |
| page_cart_summary | 0,25 (s025, 300 s) | 10006 | 33.35 | 19.4 | 264.3 | 578.6 | 0 | - |
| page_cart_summary | 0,5 (s05, 600 s) | 18676 | 31.13 | 186.2 | 5905.5 | 14793.6 | 0 | - |
| page_cart_summary | 0,5 (s05b, 300 s) | 10165 | 33.88 | 170.3 | 3881.1 | 9663.6 | 0 | - |
| api_listing | 0,25 (s025, 300 s) | 2250 | 7.5 | 75.3 | 304.6 | 549 | 6.18 | - |
| api_listing | 0,5 (s05, 600 s) | 8993 | 14.99 | 157.5 | 667.9 | 1179 | 25.55 | - |
| api_listing | 0,5 (s05b, 300 s) | 4493 | 14.98 | 153.2 | 648.1 | 1427.3 | 26.49 | - |
| checkout | 0,25 (s025, 300 s) | 1480 | 4.93 | 222.4 | 1028.4 | 2108.8 | 0.27 | - |
| checkout | 0,5 (s05, 600 s) | 3860 | 6.43 | 1026.7 | 2405.1 | 3212.8 | 0.05 | - |
| checkout | 0,5 (s05b, 300 s) | 1945 | 6.48 | 1036.4 | 2448.5 | 3261.3 | 0 | - |
| writes | 0,25 (s025, 300 s) | 5703 | 19.01 | 26.4 | 89.1 | 203 | 0 | - |
| writes | 0,5 (s05, 600 s) | 22575 | 37.63 | 56.1 | 409.9 | 876.2 | 0 | - |
| writes | 0,5 (s05b, 300 s) | 11309 | 37.7 | 55.1 | 410.3 | 1131.3 | 0 | - |

Zamówienia złożone: 1476 (0,25), 3857 (0,5, 600 s), 1945 (0,5, 300 s); odmowy zapisu 0, 429 0. Świeżość ceny:
p50 6,2 s (0,25), 6,0 s (0,5, `s05`); „undecided” 23 / 116 / 59 sond.

### Przepustowość: iteracje, odsłony wykonane i udane

Scenariusz browse ma cel w iteracjach na sekundę (37,5 przy 0,25, 75 przy 0,5). Iteracja to odsłona katalogu
(kategoria, wyszukiwarka, produkt po 30%) albo koszyk (10%: dodanie, odczyt `/api/cart`, strona `/cart`). Odsłona
wykonana to żądanie strony, na które k6 dostał odpowiedź; udana to wykonana bez 5xx ani błędu sieci
(`server_error_rate` z `shop.jsonl`, liczba 5xx = żądania × udział, zaokrąglona). Odrzucone iteracje to
`dropped_iterations` k6 (brak wolnego VU w chwili startu). Wykonane + odrzucone = cel × czas.

| Przebieg | cel iteracji browse | wykonane iteracje | odrzucone (k6) | odsłony katalogu wykonane | w tym 5xx | odsłony udane | koszyk (iteracje) | koszyk 5xx |
|---|---|---|---|---|---|---|---|---|
| s025 (300 s) | 37.5/s (11250) | 11110 (37.03/s) | 140 | 10006 (33.35/s) | 457 | 9549 (31.83/s) | 1104 (3.68/s) | 0 |
| s05 (600 s) | 75/s (45000) | 20741 (34.57/s) | 24258 | 18676 (31.13/s) | 3401 | 15275 (25.46/s) | 2065 (3.44/s) | 0 |
| s05b (300 s) | 75/s (22500) | 11267 (37.56/s) | 11232 | 10165 (33.88/s) | 1985 | 8180 (27.27/s) | 1102 (3.67/s) | 0 |

| Przebieg | rodzaj | wykonane | 5xx | udane | udane/s |
|---|---|---|---|---|---|
| s025 | category | 2842 | 199 | 2643 | 8.81 |
| s025 | category_filtered | 454 | 49 | 405 | 1.35 |
| s025 | search | 2726 | 112 | 2614 | 8.71 |
| s025 | search_filtered | 651 | 97 | 554 | 1.85 |
| s025 | product | 3333 | 0 | 3333 | 11.11 |
| s05 | category | 5451 | 1321 | 4130 | 6.88 |
| s05 | category_filtered | 813 | 367 | 446 | 0.74 |
| s05 | search | 5058 | 1014 | 4044 | 6.74 |
| s05 | search_filtered | 1160 | 596 | 564 | 0.94 |
| s05 | product | 6194 | 103 | 6091 | 10.15 |
| s05b | category | 2986 | 771 | 2215 | 7.38 |
| s05b | category_filtered | 456 | 222 | 234 | 0.78 |
| s05b | search | 2783 | 589 | 2194 | 7.31 |
| s05b | search_filtered | 630 | 333 | 297 | 0.99 |
| s05b | product | 3310 | 70 | 3240 | 10.80 |

| Przebieg | scenariusz | cel/s | wykonane | odrzucone | 5xx % |
|---|---|---|---|---|---|
| s025 | api_listing | 7.5 | 2250 żąd. | 0 | 6.18 |
| s025 | checkout | 5 | 4464 żąd. | 8 | 0.09 |
| s025 | writes | 12.5 | 5703 żąd. | 0 | 0.00 |
| s05 | api_listing | 15 | 8993 żąd. | 7 | 25.55 |
| s05 | checkout | 10 | 11860 żąd. | 1999 | 0.02 |
| s05 | writes | 25 | 22575 żąd. | 30 | 0.00 |
| s05b | api_listing | 15 | 4493 żąd. | 6 | 26.49 |
| s05b | checkout | 10 | 5941 żąd. | 1002 | 0.00 |
| s05b | writes | 25 | 11309 żąd. | 30 | 0.00 |

Każda odsłona katalogu ma też `page_site` i `page_cart_summary` (żądania przeglądarki po HTML), stąd ich liczba równa
sumie odsłon katalogu; obie bez 5xx. `checkout` i `writes` liczą żądania, nie iteracje (kilka żądań na iterację).


### Skąd 503 (Varnish a backendy)

- `varnishstat` (liczniki przed/po): `backend_fail` 2 → 2 (`s025`; przyrost 0), 0 → 0 (`s05`, `s05b`; liczniki po restarcie),
  `backend_busy` 0, `backend_unhealthy` 0, `sess_dropped` 0, `fetch_failed` 2 → 2 (`s025`). Varnish nie odrzucał
  żądań ani nie raportował błędów połączeń z backendami.
- Log `varnishncsa`: 503 to odpowiedzi backendów przekazane przez Varnisha ze średnim czasem 250 ms
  (1106 z 1183 w `s05` poniżej 1 s; 55 w 1–3 s), czyli szybkie odmowy, nie timeouty. `s025`: 2813 z 64 640 żądań
  (4,4%); `s05` do restartu: 1183 z 15 832 (7,5%).
- Podział 503 po ścieżce (log Varnisha): `s025`: API `/api/v1/products` 869, `/api/v1/product-facets` 818,
  `/api/v1/products/<id>/similar` 374; strony `szukaj` 345 i strony kategorii 407 (`rower` 77, `turystyka` 61,
  `sporty-wodne` 60 itd.); strony produktu 0. `s05` (do restartu): `products` 378, `product-facets` 327, `similar` 183,
  strony `szukaj` 136, kategorie 20–28 na slug. `product-offers`, `reviews`, `categories` i `products/<id>`: 0.
  Strony produktu nie miały 503 w logu `s025` mimo 374 odpowiedzi 503 z `similar` w tym samym przebiegu; w k6
  produkt ma 5xx 0% (0,25) i 1,66–2,11% (0,5).
- Źródło w API (`api-log-tail.txt`: ogon logu poda `api`, tylko 17:32:56–17:34:48 UTC, czyli 112 s w `s05b`):
  2257 odpowiedzi 503, każda z wpisem `search_unavailable` o tym samym `correlation_id`, wszystkie z
  `surface: listing`: `products` 1193 (`no_slot`), `product-facets` 616 (`no_slot`) i 74 (`timeout`), `similar` 374
  (`no_slot`, „No search place of this pod is free”). Odpowiedzi 503 mają `Retry-After: 5` i `Cache-Control: no-store`.
  W tym samym logu są też błędy limitera Redis („read error on connection to redis:6379”); ich związku z 503
  nie sprawdzano. Inne okna (`s025`, `s05`) nie mają zachowanego logu API.

### CPU węzła i podów, `steal`, iowait

## s025: window 17:02:20-17:07:20 UTC, 38 samples
node CPU shares of 8 vCPU (%): user=77.0 system=13.4 softirq=2.0 iowait=1.6 steal=1.7 idle=4.3 nice=0.0
node busy (non-idle) 95.7% = 7.66 vCPU; dt=292s
node_memory_Cached_bytes start 17.9 GB end 17.9 GB
node_memory_MemAvailable_bytes start 19.2 GB end 17.9 GB
node_memory_MemFree_bytes start 1.9 GB end 0.6 GB
node_vmstat_pgmajfault delta/s 4.8
node_vmstat_pgpgin delta/s 57548.0
container            cores(avg)  ws_max_MB  cache_MB  throttled_s
elasticsearch-0                        elasticsearch    2.18      7797     4975      0.0
api-df54c7484-vn425                    api              1.01       392       72      0.0
postgres-0                             postgres         0.78      1699    10194      0.0
store-dc488b6c6-qg298                  store            0.42       202        0      0.0
store-dc488b6c6-5gfd2                  store            0.40       200        4      0.0
store-dc488b6c6-278tq                  store            0.39       206        4      0.0
store-dc488b6c6-pndsn                  store            0.35       195        0      0.0
store-checkout-69b6865675-l9pvk        store-checkout   0.25       133        6      0.0
varnish-7c95454789-jsnfv               varnish          0.25       558       86      0.0
store-checkout-69b6865675-jbpcx        store-checkout   0.25       130        0      0.0
perf-measure-20261220170057-shop-77xd4 k6               0.19      1414       47      0.0
worker-868d6b5f64-rwgtn                worker           0.05        59        1      0.0
worker-relay-9bdd79d67-cntpg           worker-relay     0.05        40        0      0.0
rabbitmq-0                             rabbitmq         0.04       231       36      0.0
redis-0                                redis            0.03        16       17      0.0
mailpit-cf7989f99-m7vd8                mailpit          0.02        37       25      0.0
by workload (cores): elasticsearch=2.18, store=1.57, api=1.01, postgres=0.78, store-checkout=0.50, varnish=0.25, perf-measure-20261220170057-shop-77xd4=0.19, worker-notifications=0.06, worker=0.05, worker-relay=0.05, rabbitmq=0.04, worker-indexing=0.03
## s05: window 17:13:07-17:23:07 UTC, 31 samples
node CPU shares of 8 vCPU (%): user=81.2 system=13.7 softirq=2.1 iowait=0.3 steal=1.9 idle=0.8 nice=0.0
node busy (non-idle) 99.2% = 7.94 vCPU; dt=584s
node_memory_Cached_bytes start 18.5 GB end 17.2 GB
node_memory_MemAvailable_bytes start 18.3 GB end 16.8 GB
node_memory_MemFree_bytes start 0.3 GB end 0.3 GB
node_vmstat_pgmajfault delta/s 50.5
node_vmstat_pgpgin delta/s 69114.8
container            cores(avg)  ws_max_MB  cache_MB  throttled_s
elasticsearch-0                        elasticsearch    2.12      7830     4911      0.0
api-df54c7484-vn425                    api              1.19       381       78      0.0
postgres-0                             postgres         0.90      2134    10156      0.0
store-dc488b6c6-qg298                  store            0.38       217        3      0.0
store-dc488b6c6-pndsn                  store            0.38       227        4      0.0
store-dc488b6c6-278tq                  store            0.37       219        3      0.0
store-dc488b6c6-5gfd2                  store            0.34       207       12      0.0
store-checkout-69b6865675-jbpcx        store-checkout   0.27       146        4      0.0
store-checkout-69b6865675-l9pvk        store-checkout   0.26       144        6      0.0
perf-measure-20261220171138-shop-qkzq4 k6               0.23      2374        7      0.0
worker-868d6b5f64-rwgtn                worker           0.05        73        1      0.0
worker-relay-9bdd79d67-cntpg           worker-relay     0.04        40        0      0.0
rabbitmq-0                             rabbitmq         0.03       236       34      0.0
redis-0                                redis            0.03        25       15      0.0
imgproxy-ff69b6695-bk7dj               imgproxy         0.02        42       39      0.0
mailpit-cf7989f99-m7vd8                mailpit          0.02        36       22      0.0
by workload (cores): elasticsearch=2.12, store=1.47, api=1.19, postgres=0.90, store-checkout=0.53, perf-measure-20261220171138-shop-qkzq4=0.23, worker-notifications=0.05, worker=0.05, worker-relay=0.04, rabbitmq=0.03, worker-indexing=0.03, redis=0.03
## s05b: window 17:29:47-17:34:47 UTC, 18 samples
node CPU shares of 8 vCPU (%): user=81.9 system=13.3 softirq=2.1 iowait=0.2 steal=1.8 idle=0.6 nice=0.0
node busy (non-idle) 99.4% = 7.95 vCPU; dt=281s
node_memory_Cached_bytes start 17.2 GB end 17.3 GB
node_memory_MemAvailable_bytes start 18.0 GB end 17.0 GB
node_memory_MemFree_bytes start 1.5 GB end 0.3 GB
node_vmstat_pgmajfault delta/s 10.2
node_vmstat_pgpgin delta/s 43657.6
container            cores(avg)  ws_max_MB  cache_MB  throttled_s
elasticsearch-0                        elasticsearch    2.23      6285     4964      0.0
api-df54c7484-vn425                    api              1.27       399       73      0.0
postgres-0                             postgres         0.89      1766    10131      0.0
store-dc488b6c6-278tq                  store            0.41       259       15      0.0
store-dc488b6c6-qg298                  store            0.39       215        3      0.0
store-dc488b6c6-pndsn                  store            0.39       216        4      0.0
store-dc488b6c6-5gfd2                  store            0.38       224       14      0.0
store-checkout-69b6865675-l9pvk        store-checkout   0.28       159       14      0.0
store-checkout-69b6865675-jbpcx        store-checkout   0.27       138        4      0.0
perf-measure-20261220172813-shop-pwx8b k6               0.24      2336       51      0.0
worker-868d6b5f64-rwgtn                worker           0.04        73        1      0.0
worker-relay-9bdd79d67-cntpg           worker-relay     0.04        40        0      0.0
rabbitmq-0                             rabbitmq         0.03       232       35      0.0
redis-0                                redis            0.03        26       15      0.0
imgproxy-ff69b6695-bk7dj               imgproxy         0.02        46       46      0.0
mailpit-cf7989f99-m7vd8                mailpit          0.02        37       26      0.0
by workload (cores): elasticsearch=2.23, store=1.58, api=1.27, postgres=0.89, store-checkout=0.55, perf-measure-20261220172813-shop-pwx8b=0.24, worker-notifications=0.06, worker=0.04, worker-relay=0.04, rabbitmq=0.03, worker-indexing=0.03, redis=0.03

Suma CPU kontenerów (ok. 6,2–6,6 rdzenia) jest mniejsza niż zajęcie węzła (7,66–7,95 vCPU): reszta to jądro, kubelet,
containerd, sieć (softirq) i procesy poza cgroupami podów.

### Trafienia Varnisha według rodzaju strony (z `varnishncsa`)

`s025` (cały przebieg razem z setupem, 64 639 żądań):

```
## s025/ncsa.txt: 64639 requests
kind                                            n   hit%   5xx hit p50ms miss p50ms miss p95ms
api:/api/v1/product-offers                  13127   19.2     0       0.1      129.7      558.6
api:/api/v1/categories                      11853  100.0     0       0.1       14.3       14.3
api:/api/v1/products                         6858   11.3   869       0.2      157.6      704.3
api:/api/v1/product-facets                   6850   32.0   818       0.1      230.6     1562.3
page:search                                  4366   32.9   345      10.4      801.2     4721.7
page:product                                 4322    9.0     0       2.4     1141.6     6437.0
page:listing                                 4277   37.9   407       5.5      920.9     5911.7
api:/api/v1/products/ID/reviews              3967    0.0     0       nan       25.4      295.6
api:/api/v1/products/ID/similar              3947    0.0   374       nan       99.9      497.8
page:home                                     677    0.0     0       nan        0.2       39.2
static/other                                  410   38.0     0       3.8       10.3       16.1
pages: {'page:search': 4366, 'page:product': 4322, 'page:listing': 4277, 'page:home': 677}
```

`s05` (do restartu OOM 17:14:54 UTC, 15 831 żądań):

```
## s05/ncsa.txt: 15831 requests
kind                                            n   hit%   5xx hit p50ms miss p50ms miss p95ms
api:/api/v1/product-offers                   3074   26.3     0       0.2      255.3      992.8
api:/api/v1/categories                       2991  100.0     0       0.2       14.3       14.3
api:/api/v1/products                         1829   14.1   378       0.2      309.6     1011.9
api:/api/v1/product-facets                   1821   33.0   327       0.2      410.4     2067.5
page:search                                   989   36.9   136      45.4     2889.9     7336.4
page:product                                  989    5.4     0       4.0     4000.0     9600.9
page:listing                                  981   39.2   159      29.8     3205.5     9211.2
api:/api/v1/products/ID/reviews               972    0.0     0       nan       86.2      576.1
api:/api/v1/products/ID/similar               952    0.0   183       nan      227.3      746.7
page:home                                     133    0.0     0       nan        0.4      330.5
static/other                                  110   43.6     0       3.9       12.0       19.0
pages: {'page:search': 989, 'page:product': 989, 'page:listing': 981, 'page:home': 133}
```

Liczby w tabelach `api:` to **sumy wywołań w logu Varnisha** w całym oknie (SSR sklepu i setup k6 razem), nie
wywołania jednej odsłony. Log nie ma identyfikatora odsłony, więc wywołań nie przypisano do pojedynczych stron i nie
wyliczono średniej na odsłonę; strony z trafieniem w Varnishu nie wywołują SSR, a setup k6 i scenariusz kasy wołają
część tych samych tras. Liczba wywołań API na odsłonę zostaje do zmierzenia (profiler albo Sentry Tracing).
Pełny log: `s025/ncsa.txt` (kolumny: hit/miss, status, czas µs, Host, URL).

## 2. Pętla zdarzeń Node

## s025 event loop (15 s windows from the process metrics, 17:02:20-17:07:20 UTC)
store-checkout  p99 of window (ms)   n=36 median=121.4 p90=262.9 max=708.8
store-checkout  max of window (ms)   n=36 median=217.8 p90=478.4 max=877.1
store-checkout  ELU                  n=36 median=0.7 p90=0.9 max=1.0
store           p99 of window (ms)   n=72 median=85.5 p90=224.9 max=518.0
store           max of window (ms)   n=72 median=154.5 p90=400.6 max=788.5
store           ELU                  n=72 median=0.8 p90=1.0 max=1.0
## s05 event loop (15 s windows from the process metrics, 17:13:07-17:23:07 UTC)
store-checkout  p99 of window (ms)   n=56 median=331.7 p90=780.7 max=1096.8
store-checkout  max of window (ms)   n=56 median=516.7 p90=861.4 max=1096.8
store-checkout  ELU                  n=56 median=1.0 p90=1.0 max=1.0
store           p99 of window (ms)   n=112 median=328.6 p90=771.8 max=1648.4
store           max of window (ms)   n=112 median=498.5 p90=838.3 max=1648.4
store           ELU                  n=112 median=1.0 p90=1.0 max=1.0
## s05b event loop (15 s windows from the process metrics, 17:29:47-17:34:47 UTC)
store-checkout  p99 of window (ms)   n=34 median=263.9 p90=685.8 max=753.4
store-checkout  max of window (ms)   n=34 median=453.8 p90=736.1 max=1113.6
store-checkout  ELU                  n=34 median=1.0 p90=1.0 max=1.0
store           p99 of window (ms)   n=68 median=351.4 p90=618.1 max=1034.4
store           max of window (ms)   n=68 median=443.8 p90=791.2 max=1034.4
store           ELU                  n=68 median=1.0 p90=1.0 max=1.0

Okna 15 s (`p99 of window` i `max of window` to wartości metryki z jednego odczytu). ELU 1,0 oznacza pętlę zajętą
przez cały odczyt; przy tym `store` zużywał średnio ok. 0,35–0,42 rdzenia na replikę (tabela CPU), `store-checkout`
ok. 0,25–0,28.

### Profil CPU repliki `store` (0,5, `s05b`), 60 s każdy

`profiles/store-0.5.cpuprofile` (18:29:24–18:30:24; początek pokrywa się z końcówką setupu k6) i
`profiles/store-0.5-b.cpuprofile` (18:31:35–18:32:35, w pełnym obciążeniu). Samoczas według kategorii:

```
=== profiles/store-0.5.cpuprofile
window 60.2s busy 36.83s (61.1%)
    13113 ms  35.6%  next:compiled/next-server
     7135 ms  19.4%  node-core:internal
     5221 ms  14.2%  gc
     3097 ms   8.4%  nm:file:
     1215 ms   3.3%  app:chunks/_0gk7c3vl4gcp-._.js
      680 ms   1.8%  program(native)
      497 ms   1.4%  native/builtin:runMicrotasks
      434 ms   1.2%  app:chunks/ssr/src_1z-qlcv2n9dwv._.js
      357 ms   1.0%  node-core:events
      351 ms   1.0%  app:chunks/ssr/src_api_client_ts_1_n5dq9dzr9hq._.js
      311 ms   0.8%  native/builtin:write
      282 ms   0.8%  next:server/lib
      262 ms   0.7%  app:chunks/ssr/[turbopack]_runtime.js
      245 ms   0.7%  native/builtin:parse
      242 ms   0.7%  native/builtin:writeLatin1String
      203 ms   0.6%  native/builtin:encodeInto
      175 ms   0.5%  native/builtin:writev
      173 ms   0.5%  app:chunks/ssr/src_catalog_0r5hybs3mf65z._.js
      165 ms   0.4%  app:chunks/ssr/_1dlkcshj15a14._.js
      120 ms   0.3%  node-core:net
      115 ms   0.3%  app:chunks/ssr/_12phzd9u9k_-g._.js
      108 ms   0.3%  next:shared/lib
      100 ms   0.3%  native/builtin:writeUtf8String
       99 ms   0.3%  next:server/base-server.js
       97 ms   0.3%  native/builtin:set MIMEParams
       97 ms   0.3%  native/builtin:indexOfBuffer
       94 ms   0.3%  native/builtin:
=== profiles/store-0.5-b.cpuprofile
window 60.7s busy 51.73s (85.3%)
    17489 ms  33.8%  next:compiled/next-server
    10146 ms  19.6%  node-core:internal
     7656 ms  14.8%  gc
     4257 ms   8.2%  nm:file:
     2231 ms   4.3%  app:chunks/_0gk7c3vl4gcp-._.js
      721 ms   1.4%  native/builtin:runMicrotasks
      713 ms   1.4%  node-core:events
      569 ms   1.1%  native/builtin:write
      545 ms   1.1%  program(native)
      534 ms   1.0%  next:server/lib
      530 ms   1.0%  app:chunks/ssr/src_1z-qlcv2n9dwv._.js
      434 ms   0.8%  app:chunks/ssr/src_api_client_ts_1_n5dq9dzr9hq._.js
      389 ms   0.8%  native/builtin:writeLatin1String
      366 ms   0.7%  native/builtin:parse
      284 ms   0.5%  native/builtin:writev
      283 ms   0.5%  app:chunks/ssr/[turbopack]_runtime.js
      273 ms   0.5%  app:chunks/ssr/_1dlkcshj15a14._.js
      237 ms   0.5%  native/builtin:encodeInto
      190 ms   0.4%  app:chunks/ssr/src_catalog_0r5hybs3mf65z._.js
      189 ms   0.4%  node-core:net
      188 ms   0.4%  native/builtin:
      173 ms   0.3%  app:chunks/ssr/_0i2hgas4qno5o._.js
      172 ms   0.3%  native/builtin:writeUtf8String
      162 ms   0.3%  next:shared/lib
      150 ms   0.3%  node-core:zlib
      149 ms   0.3%  next:server/node-environment-extensions
      136 ms   0.3%  next:server/base-server.js
```

## 3. Pamięć przy 0,5 i w pozostałych przebiegach

Limity z klastra: Varnish 768 Mi (storage `VARNISH_SIZE=512M`), PostgreSQL 10 Gi (`shared_buffers` 1 GB,
`effective_cache_size` 8 GB, `work_mem` 4 MB), Elasticsearch 8 Gi (heap 2 GB), `store` 1 Gi x 4, `store-checkout`
512 Mi x 2, `api` 2 Gi x 1. Page cache węzła ok. 17–18 GB z 33,6 GB (`MemFree` 0,3–1,9 GB, `MemAvailable` 17–19 GB);
`pgpgin` ok. 44–69 tys. stron/s w oknie, `pgmajfault` 5–50/s.

```
## s025
snap-before ES heap used 1.16 GB of 2.15 GB (54%) | query_cache mem 214 MB hits 526571 misses 9969668 evictions 268133 cache_count 272846 | request_cache mem 0.0 MB hits 71098 misses 316244 evictions 0 | fielddata 0 MB ev 0 | segments mem 0 MB | search query_total 1429238 query_time_ms 30264839
   store size 13.5 GB, os mem 8589934592
snap-after ES heap used 1.28 GB of 2.15 GB (59%) | query_cache mem 211 MB hits 552582 misses 10541122 evictions 288436 cache_count 288952 | request_cache mem 0.0 MB hits 72909 misses 332514 evictions 0 | fielddata 0 MB ev 0 | segments mem 0 MB | search query_total 1462061 query_time_ms 31884258
   store size 13.5 GB, os mem 8589934592
snap-before PG db shop blks_read 1593287433 blks_hit 11869147784 hit% 88.16 temp_bytes 148058138872 blk_read_time_ms 372668565.881
snap-after PG db shop blks_read 1599797559 blks_hit 11894295458 hit% 88.14 temp_bytes 148142606584 blk_read_time_ms 373549650.587
snap-before varnish storage used 70 MB, free 466 MB, objects 304, n_lru_nuked 0, uptime 179498 s
snap-after varnish storage used 308 MB, free 229 MB, objects 19657, n_lru_nuked 0, uptime 180132 s
## s05
snap-before ES heap used 1.30 GB of 2.15 GB (60%) | query_cache mem 211 MB hits 552582 misses 10541122 evictions 288436 cache_count 288952 | request_cache mem 0.0 MB hits 72909 misses 332514 evictions 0 | fielddata 0 MB ev 0 | segments mem 0 MB | search query_total 1462061 query_time_ms 31884258
   store size 13.5 GB, os mem 8589934592
snap-after ES heap used 0.99 GB of 2.15 GB (46%) | query_cache mem 212 MB hits 592235 misses 11546514 evictions 314354 cache_count 315046 | request_cache mem 0.0 MB hits 75309 misses 362057 evictions 0 | fielddata 0 MB ev 0 | segments mem 0 MB | search query_total 1519367 query_time_ms 36523302
   store size 13.5 GB, os mem 8589934592
snap-before PG db shop blks_read 1599797727 blks_hit 11894305781 hit% 88.14 temp_bytes 148142606584 blk_read_time_ms 373549683.852
snap-after PG db shop blks_read 1608856643 blks_hit 11987356317 hit% 88.17 temp_bytes 149166704888 blk_read_time_ms 375517463.801
snap-before varnish storage used 308 MB, free 229 MB, objects 19657, n_lru_nuked 0, uptime 180170 s
snap-after varnish storage used 238 MB, free 299 MB, objects 25940, n_lru_nuked 0, uptime 755 s
## s05b
snap-before ES heap used 1.00 GB of 2.15 GB (46%) | query_cache mem 212 MB hits 592235 misses 11546514 evictions 314354 cache_count 315046 | request_cache mem 0.0 MB hits 75309 misses 362057 evictions 0 | fielddata 0 MB ev 0 | segments mem 0 MB | search query_total 1519367 query_time_ms 36523302
   store size 13.5 GB, os mem 8589934592
snap-after ES heap used 1.21 GB of 2.15 GB (56%) | query_cache mem 214 MB hits 615382 misses 12125123 evictions 328119 cache_count 328819 | request_cache mem 0.0 MB hits 76781 misses 379022 evictions 0 | fielddata 0 MB ev 0 | segments mem 0 MB | search query_total 1551703 query_time_ms 38901466
   store size 13.5 GB, os mem 8589934592
snap-before PG db shop blks_read 1608856762 blks_hit 11987367061 hit% 88.17 temp_bytes 149166704888 blk_read_time_ms 375517496.095
snap-after PG db shop blks_read 1615147750 blks_hit 12014081877 hit% 88.15 temp_bytes 149252368632 blk_read_time_ms 376614782.721
snap-before varnish storage used 238 MB, free 299 MB, objects 25940, n_lru_nuked 0, uptime 789 s
snap-after varnish storage used 101 MB, free 436 MB, objects 10648, n_lru_nuked 0, uptime 383 s
```

Współczynnik trafień bufora PostgreSQL: licznik życia bazy 88,1–88,2%; różnice w oknach: `s025` 79,4% (6,5 mln
odczytów z dysku wobec 25,1 mln trafień), `s05` 91,1% (9,06 mln wobec 93,05 mln), `s05b` 80,9% (6,29 wobec 26,7 mln),
wszystkie z I/O W13 (zastrzeżenie 4). Największe odczyty z dysku według tabel (licznik życia, `s05` po):
`inventory_stock_item` 253 mln bloków sterty + 191 mln indeksu, `catalog_product_variant` 112 + 255 mln,
`pricing_variant_price` 75 + 206 mln, `catalog_product` 179 + 22 mln, `ordering_order` 62 + 18 mln (pełna tabela:
`s05/snap-after/pg-statio-tables.txt`). Cache zapytań ES: 211–214 MB, trafienia 5,0% (592 235 / 12,1 mln w `s05b`), eksmisje
rosną o 13–26 tys. na przebieg; request cache 0 MB. Varnish `n_lru_nuked` 0 w każdym odczycie, zajęte storage 308 MB przed
restartem (`s025`), ok. 100–240 MB po restartach.

## 4. Profile operacji

### PostgreSQL (`s05`: reset 18:11, odczyt ok. 18:27; pełne wyjście `s05/pg-top.txt`)

Zapytania ścieżki sklepu (pominięto `demo_verify_*` z W13), według łącznego czasu:

| Zapytanie (skrót) | wywołań | łącznie ms | średnio ms | max ms | bloki z dysku |
|---|---|---|---|---|---|
| `SELECT variant_id, physical, reserved ... FROM inventory_stock_item WHERE variant_id = ANY(...)` | 25 590 | 481 106 | 18,8 | 1469 | 732 137 |
| `SELECT p.id AS product_id, p.name, p.variant_axes ... p.images` (dane produktu) | 28 735 | 476 501 | 16,6 | 827 | 456 422 |
| `WITH v AS (... catalog_product_variant WHERE id = ANY(...)) SELECT v.id ...` | 42 915 | 432 458 | 10,1 | 649 | 423 504 |
| `SELECT variant_id, currency, gross_amount ... FROM pricing_variant_price` | 42 857 | 422 104 | 9,9 | 595 | 478 570 |
| `SELECT id, parent_id, name, slug, path ... FROM catalog_category ORDER BY path` | 32 115 | 116 416 | 3,6 | 258 | 0 |
| `SELECT m.* FROM messenger_messages ...` (kolejka) | 24 614 | 54 090 | 2,2 | 230 | 3 379 |
| `SELECT pv.variant_id, p.id, p.name, p.benefit_kind ...` (promocje) | 35 331 | 25 424 | 0,7 | 256 | 121 |
| `INSERT INTO ordering_order ...` | 3 857 | 24 153 | 6,3 | 2704 | 11 675 |
| `SELECT p.id, p.public_id, p.name, p.short_description ...` (produkt) | 6 087 | 22 129 | 3,6 | 123 | 12 294 |
| `SELECT id, option_values, sku, ean FROM catalog_product_variant WHERE product_id = ...` | 6 087 | 19 356 | 3,2 | 73 | 14 290 |
| `INSERT INTO inventory_stock_movement ...` | 11 429 | 18 013 | 1,6 | 101 | 11 120 |
| `WITH page AS (... listing ...)` | 453 | 4 397 | 9,7 | 179 | 1 542 |

Według liczby wywołań: ten sam zestaw (`catalog_product_variant`/`pricing_variant_price` 42,9 tys., promocje 35,3 tys.
razy dwa zapytania, kategorie 32,1 tys.), zapytania o zamówienie (`ordering_order`, linie, historia) po 23,5 tys.
`pg-activity` w trakcie `s05`: sesje „active” w `DataFileRead` na `inventory_stock_item`, `pricing_variant_price`,
`catalog_product_variant`; 150 maksymalnie połączeń, 20–37 aktywnych.

### Elasticsearch

Slowlog 500 ms w `s05` (2037 wpisów, grupy wyszukiwania):

```
slowlog entries (>=500 ms, query phase, 17:12-17:27Z incl. 15-min window of log): 2037
('-', 'facets(aggs)') 1460 p50=864 p95=1733 max=1997
('-', 'listing-hits') 541 p50=684 p95=1279 max=1923
('-', 'other') 36 p50=723 p95=1462 max=1488
```

`hot-threads` (2 próbki po 5 wątków, 500 ms, `s05/hot-threads-*.txt`): wątki `search` mają `cpu` 13–27% i `other`
73–86% z 500 ms okna, stos: agregacja terms (`GlobalOrdinalsStringTermsAggregator$LowCardinality`,
`BucketsAggregator.collectBucket`, `FiltersAggregator`) na `FixedBitSet.forEach`; pojedyncze wątki w `pread`
(`FileChannelImpl.readInternal`).

### SPX, Symfony Profiler, Sentry Tracing

Nie wykonane (tabela „Zakres”). Liczba zapytań SQL i ES na żądanie API nie została zmierzona tym narzędziem; dostępne
zamiast niej: `pg_stat_statements` powyżej, slowlog ES i liczba wywołań API na stronę z logu Varnisha.

## Stan serwera po oknie

`search-slowlog` wyłączony (`ON=0`), `api-profiler` 0 replik (woluminy profili puste, nic nie zebrano), `traces`
nietknięte (zmienna `SENTRY_TRACES_SAMPLE_RATE` nieustawiona jak przed oknem), `test-accounts ON=0`,
`demo-traffic ON=1` (następny przebieg wg harmonogramu), Argo CD: `shop`, `root`, `monitoring`, `secrets`,
`sealed-secrets`, `prometheus-crds` `Synced`/`Healthy`. Pod `demo-traffic-29962879-x7swp` nadal w `Error`
(stał tak przed pracą, nie naprawiany). Pod `varnish` ma 2 restarty (OOMKilled, wyżej). Obraz profilera zniknie przy
następnym zwykłym wdrożeniu.
