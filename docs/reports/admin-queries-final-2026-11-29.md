# PERF-7: pomiary końcowe przez API na profilu `server` (2026-11-29, 21:04–22:36)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Pomiar akceptacyjny epiku PERF-7 (`docs/features/admin-queries/spec.md`, P1, P2, P4, P5; zadanie PERF-7-7) po
zmianie: lista produktów panelu czyta wspólny indeks wyszukiwania (D11–D15), zamówienia i klienci zostają
w PostgreSQL z indeksami bigramów (Z1), granice mapy strony tnie komenda poza żądaniem (M0). Godziny w czasie polskim.

## 1. Warunki

- **Kod:** gałąź epiku `claude/perf-7-implementation-bc3101`. P2 przy `ce464bf2`, potem migracja `ANALYZE` z `79f41136`
  (sekcja 3), W7, P4 i ścieżka awaryjna przy `79f41136`. API `APP_ENV=prod`.
- **Stos `perf-server`** (lokalny wspólny profil `server`, D9):
  - dane: 10 000 191 produktów, 5 mln zamówień, 879 985 klientów;
  - zasoby jak w `admin-queries-server-2026-11-28/results/resources-es8-pg5/override.yml`: Elasticsearch 8 GiB ze
    stertą 2 GiB, PostgreSQL 5 GiB, cały stos na 8 vCPU (`cpuset 0-7`), 12 replik `worker-indexing`.
- **Indeks:** jeden wspólny indeks `products_20261129173556540_f487e9` z aliasami `products` i `products-published`.
  - 40 077 072 dokumenty z zagnieżdżonymi, 10,4 GB.
  - Zbudowany 18:35–19:12 (37 min, 4581 dokumentów/s) kodem `e6bbbda5`, który pisze dokumenty wersji 2. Mapowanie
    i budowa dokumentu są w nim takie same jak w kodzie pomiaru, a różni się tylko obsługa `_meta`.
  - Do `_meta` dopisano `document_version: 2` z tym samym `definition_hash`. Po tym `catalog:search-index:setup`
    uznaje indeks za bieżący, a lista panelu odpowiada z `degraded: false`.
- **Szum hosta** poza stosem (`scripts/host-noise.sh` z `admin-queries-server-2026-11-28`, procent jednego rdzenia co 5 s):

  | Pomiar | Mediana | p90 | Maks. |
  |---|---|---|---|
  | P2 | 1% | 4% | 20% |
  | W7 | 2% | 14% | 21% |
  | P4 nominalne | 3% | 14% | 37% |
  | P4 przeciążeniowe | 4% | 17% | 40% |

  Stos `perf710` tego epiku był zatrzymany. Na hoście w pętli restartów działały tylko workery zatrzymanych stosów
  innych sesji (`sp-epic`, `perf7`, `async-idx-m1`). Pomiar jest więc wynikiem, nie porównaniem spod obciążenia.
- **Różnice wobec worf.pl:** rdzenie M4 Max są szybsze od vCPU VPS, a lokalny NVMe szybszy od dysku VPS. Wyniki
  zależne od I/O będą na worf.pl gorsze. To jest pomiar lokalnego profilu `server`, nie serwera.

## 2. P2: każdy przypadek macierzy przez API (`p2/`)

- **Narzędzie i linia bazowa:** `p2-http.py run` z tymi samymi przypadkami (`admin-queries-server-2026-11-28/results/cases.json`).
  Linia bazowa to `p2-es8-pg5/results.json`: te same zasoby, kod sprzed zmiany, 15:05–15:38.
- **Przebieg:** 21:04–21:07, każdy przypadek 20 razy, strona 1 i 2. Pełne porównanie: `p2/p2-compare.txt`.

| Grupa | Pomiary | Ponad 2000 ms albo nie 200 (przed / po) | Ponad 500 ms (przed / po) | Maks. (przed / po) |
|---|---|---|---|---|
| listy | 4 | 0 / 0 | 0 / 0 | 51 / 416 ms |
| kategorie | 22 | 0 / 0 | 6 / 0 | 758 / 186 ms |
| fraza | 66 | 4 / 0 | 8 / 0 | 13 574 / 196 ms |
| kombinacje | 43 / 44 | 15 / 0 | 24 / 0 | 78 063 / 170 ms |
| zamówienia | 42 | 2 / 1 | 2 / 1 | 5 939 / 7 354 ms |
| klienci | 26 | 0 / 0 | 1 / 0 | 657 / 342 ms |
| inne (Ceny, Stany, pulpit, kody) | 12 | 0 / 0 | 0 / 0 | 126 / 122 ms |
| razem | 215 / 216 | **21 / 1** | 41 / 1 | – |

- **Listy domyślne:** maksimum 416 ms to pierwsze, zimne zapytanie do indeksu po restarcie API. Następne zapytania
  trwają kilkadziesiąt ms. Mieści się to w maksimum W7.
- **Jedyne przekroczenie:** zamówienia z fragmentem `---`, kolejne przebiegi 7354, 3837 i 1653 ms. Przyczyna i
  poprawka są w sekcji 3. Po poprawce wszystkie 21 pomiarów zamówień z fragmentem mieści się w 418 ms (`p2-after-analyze/`),
  a `---` trwa 21–23 ms.
- **P2 na `server`: spełnione** po poprawce z sekcji 3.

## 3. Znaleziony błąd: indeksy bigramów bez statystyk po migracji

- **Obserwacja:** `---` (fragment bez trygramu) szedł w planie przejściem indeksu sortowania `ordering_order_placed_at_id_idx`
  przez całą tabelę (5 mln wierszy, 1,8 s na ciepło, 7,4 s na zimno). Indeksu `ordering_order_search_bigrams_idx` planer nie używał.
- **Przyczyna:** `pg_stats` nie miało żadnych statystyk wyrażeń trzech indeksów bigramów.
  - PostgreSQL zbiera je tylko przy `ANALYZE` tabeli wykonanym po zbudowaniu indeksu.
  - Ostatnia analiza `ordering_order` była z 2026-11-28, a indeksy powstały 2026-11-29 (migracje PERF-7-5).
  - Autoanaliza rusza dopiero po zmianie 10% wierszy, więc na worf.pl po wdrożeniu byłoby tak samo.
- **Potwierdzenie przez zmianę jednego czynnika:** po samym `ANALYZE ordering_order` i `ANALYZE ordering_customer`
  (3,8 s razem) ten sam przypadek przez API trwa 21 ms, a plan czyta indeks bigramów.
- **Poprawka:** migracja `Version20261129220000AnalyzeOrderingSearchBigrams`, test `OrderSearchBigramStatisticsTest`.
  - Test odtwarza stan po wdrożeniu: indeksy zbudowane po `ANALYZE` tabel nie mają statystyk.
  - RED: brak migracji, a warunek wstępny „indeks bez statystyk” przechodzi.
  - GREEN: po migracji wszystkie trzy indeksy mają `most_common_elems`.
  - Testy planów robią `ANALYZE` same, więc tego błędu nie wykryły. Zasada wykonania trafiła do skilla `persistence`.

## 4. W7 / P1: mieszanka panelu pod obciążeniem (`w7/`)

- **Polecenie:** `PANEL_MIX=<mix.json> sh load/panel.sh w7`, 21:15–21:32.
- **Mieszanka:** ta sama co w P4 przed zmianą (`resources-es8-pg5/mix.json`). Tempo 5 żądań/s (D4), 3 przebiegi po 300 s.

| | p50 | p95 | p99 | maks. | błędy |
|---|---|---|---|---|---|
| mieszanka (mediana przebiegów, najniższy–najwyższy) | 30 ms (29–31) | 162 ms (161–203) | 185 ms (182–238) | 237 ms (230–304) | 0 z 1600 |

- **Najwolniejsze klasy** (maks.):
  - `orders_punct` 237 ms;
  - `stock`, `prices`, `products_default`, `products_deep` 172–304 ms.

  Żadna klasa nie przekracza 2000 ms. Pełna tabela: `w7/report.txt`.
- **Przed zmianą (PERF-7-1, `medium`, nie `server`):** p95 2,29 s, maksimum 5,8 s, siedem klas ponad 2 s.
- **W7 / P1 na `server`: spełnione.**

## 5. P4 nominalne: sklep przy pracy panelu (`p4-nominal/`)

- **Polecenie:** `load/panel.sh p4`, 21:33–22:01.
- **Sklep:** 15 zimnych listingów/s i 5 koszyków/s przez API (W1, W5), adresy `baseline.py urls --seed 1201`.
- **Panel:** mieszanka W7 5/s i cięcie mapy strony co 30 s, bez wątków najgorszych przypadków.
- **Przebiegi:** rozgrzewka 120 s, potem 3 przebiegi bez panelu i 3 z panelem na przemian, po 180 s.

| Mediana przebiegów | Bez panelu (rozrzut) | Z panelem | Różnica | Próg D7 |
|---|---|---|---|---|
| listingi p50 / p95 / p99 | 30,2 (2,1) / 173 (13,6) / 331,6 (18,4) ms | 31,5 / 171,3 / 311,3 ms | +1,3 / −1,7 / −20,3 ms | 5 / 27,2 / 36,8 ms |
| koszyki p50 / p95 / p99 | 20,8 (1) / 29,8 (0,5) / 45 (2,2) ms | 20,3 / 31,3 / 47 ms | −0,5 / +1,5 / +2 ms | 5 / 10 / 10 ms |

- **Błędy sklepu:** 0 niepowodzeń i 0 niewysłanych żądań w obu wariantach (2701 listingów i ok. 3600 koszyków na przebieg).
- **W1 i W5:** spełnione w obu wariantach.
- **Kryterium D7: spełnione.** Kryterium „różnica w rozrzucie bez panelu” przekraczają dwie miary, ale o mniej, niż
  wynosi próg D7, a jedna z nich to poprawa (p99 listingów −20 ms).
- **PostgreSQL z panelem** (na przebieg):
  - 3,1–4,2 GB odczytu spoza `shared_buffers` (bez panelu 0,25 GB);
  - CPU 0,37–0,38 rdzenia (bez panelu 0,21);
  - aktywne sesje średnio 1,2–1,3, najwyżej 2;
  - 0 bajtów tymczasowych.
- **Przed zmianą** (`resources-es8-pg5/`, te same zasoby i tempo, ale z 8 wątkami najgorszych przypadków):
  - listingi z panelem p50 17,7–40,3 s;
  - 292–887 niewysłanych listingów na przebieg;
  - 74–115 GB odczytu z dysku.
- **P4 nominalne na `server`: spełnione.**

## 6. P4 przeciążeniowe: plus 8 wątków najgorszych przypadków (`p4-overload/`)

- **Przebieg:** jak sekcja 5, z `PANEL_WORST_VUS=8`, adresy `--seed 1202`, 22:01–22:29.
- **Wątki:** powtarzają bez przerwy klasy `products_category_small`, `products_phrase_type`, `products_phrase_twochar`,
  `products_phrase_punct`, `orders_punct`, `customers_punct` i `products_combo`.

| Mediana przebiegów | Bez panelu (rozrzut) | Z panelem | Różnica | Próg D7 |
|---|---|---|---|---|
| listingi p50 / p95 / p99 | 31,8 (1,9) / 198,8 (9,7) / 360,2 (34,4) ms | 77,3 / 377,8 / 692,8 ms | +45,5 / +179 / +332,6 ms | 5 / 19,9 / 68,8 ms |
| koszyki p50 / p95 / p99 | 21 (1,2) / 29,9 (3,2) / 43,7 (8,3) ms | 41,3 / 86,1 / 150,1 ms | +20,3 / +56,2 / +106,4 ms | 5 / 10 / 16,6 ms |

- **Błędy sklepu:** 0 niepowodzeń i 0 niewysłanych żądań w obu wariantach.
- **W1 i W5:** listingi i koszyki z panelem są w normie W1 (p95 ≤ 500 ms, p99 ≤ 1000 ms).
- **Kryterium D7: niespełnione** na wszystkich sześciu miarach.
- **Obciążenie z panelem:**
  - wątki wykonują 110 zapytań/s (p95 204 ms, maks. 1030 ms, 0 błędów), mieszanka 5,3/s (p95 382 ms, maks. 1073 ms);
  - CPU (średnio): API 2,2–2,3, Elasticsearch 2,2–2,3, PostgreSQL 2,4–2,6 rdzenia;
  - PostgreSQL: ok. 55 GB odczytu spoza `shared_buffers` na przebieg, aktywne sesje średnio 3,4, najwyżej 6.
- **Najwolniejsza klasa wątków:** `orders_punct`, p95 474 ms, maks. 1030 ms.
- **Niezbadane:** których zapytań dotyczy odczyt 55 GB. W tym przebiegu nie zerowałem `pg_stat_statements`.
- **Przed zmianą** (ten sam test, `resources-es8-pg5/`): sklep p50 17–40 s i setki niewysłanych żądań. Teraz sklep
  działa w normie, ale wolniej niż bez panelu.
- **P4 przeciążeniowe: niespełnione (D7).** Liczby do izolacji z PERF-3 (D9, `docs/features/overload-protection/spec.md`,
  „Budżet współbieżności”) są wyżej. Decyzja należy do właściciela.

## 7. Ścieżka awaryjna: lista produktów z bazy przy zatrzymanym Elasticsearchu (`fallback/`)

- **Przebieg:** `docker compose stop elasticsearch`, potem `p2-http.py run --only P- --repeats 3`. Były to przypadki
  produktów P2 na zapytaniach PostgreSQL, które zostały po PERF-7-12. Czas 22:30–22:36, potem `start` i powrót do
  `degraded: false`.

| Grupa | 200 (maks.) | 503 po limicie bazy 3 s (maks.) |
|---|---|---|
| listy | 4 (63 ms) | 0 |
| kategorie | 18 (1965 ms) | 3 (3051 ms) |
| fraza | 44 (2427 ms) | 15, w tym 1 na zmianę z 200 (3082 ms) |
| kombinacje | 24 (2707 ms) | 14, w tym 2 na zmianę z 200 (3081 ms) |

- **Zgodność z D14:** żadnego 500, żadne żądanie nie trwa dłużej niż ok. 3,1 s. Ciężkie przypadki kończy
  `statement_timeout` (3 s) jako 503, a lista domyślna, kategorie i większość fraz działają.
- **Poza W7 w trybie awaryjnym:** 3 odpowiedzi 200 przekraczają 2000 ms. To tryb awaryjny, W7 go nie obejmuje (D14).

## 8. P5: czas cięcia granic mapy strony na `server`

`catalog:sitemap:cut` co 30 s w P4 (1000 granic, 10 000 191 produktów):

| Pomiar | Cięcia | Czas |
|---|---|---|
| nominalne | 18 | mediana 2,6 s, 2,2–6,7 s |
| przeciążeniowe | 15 | mediana 10,5 s, 4,9–14,0 s |

Cięcie biegnie poza żądaniem. Endpointy czytają opublikowaną wersję, więc czas cięcia nie wpływa na czas odpowiedzi
mapy strony.

## 9. Czego ten raport nie potwierdza

- **P3** (`EXPLAIN (ANALYZE, BUFFERS)` macierzy na `server`) i **P8** (WAL i czas zapisu przed i po, W6, W11, W20):
  niezmierzone w tym przebiegu. Pomiary z PERF-7-1 i wcześniejsze są w `admin-queries-baseline-2026-11-27.md`
  i `admin-queries-server-2026-11-28/`.
- **Przypisanie 55 GB odczytu PostgreSQL** w P4 przeciążeniowym do konkretnych zapytań: niezmierzone.
- **Wynik na worf.pl:** brak. Ten pomiar to lokalny profil `server`. Dysk i CPU VPS są wolniejsze.
- **Czas przebudowy indeksu na worf.pl:** niezmierzony. Lokalnie 37 min. Wdrożenie wymaga przebudowy, bo zmieniły się
  mapowanie i wersja dokumentu.

## 10. Powtórzenie

Z worktree stosu (`.env` z `COMPOSE_PROJECT_NAME=perf-server`), token z `load/panel_token.py`:

```sh
python3 -I docs/reports/admin-queries-server-2026-11-28/scripts/p2-http.py run --cases docs/reports/admin-queries-server-2026-11-28/results/cases.json --token-file <token.json> --api http://localhost:<API_PORT> --out <katalog>
python3 -I docs/reports/admin-queries-final-2026-11-29/scripts/p2-compare.py <przed>/results.json <po>/results.json
PANEL_MIX=docs/reports/admin-queries-server-2026-11-28/results/resources-es8-pg5/mix.json sh load/panel.sh w7
python3 -I load/baseline.py urls http://localhost:<API_PORT> http://localhost:<STORE_PORT> <adresy.json> --listings 20000 --seed 1201
PANEL_MIX=<mix.json> SHOP_URLS_FILE=<adresy.json> SHOP_LISTING_RATE=15 SHOP_CART_RATE=5 PANEL_SECONDS=180 PANEL_WARMUP_SECONDS=120 PANEL_WORST_VUS=0 sh load/panel.sh p4
# P4 przeciążeniowe: to samo z PANEL_WORST_VUS=8 i adresami --seed 1202
```

Wyniki surowe są w katalogu `admin-queries-final-2026-11-29/`: `p2/`, `p2-after-analyze/`, `w7/`, `p4-nominal/`,
`p4-overload/`, `fallback/`. Godziny w plikach `cuts.txt` są w UTC.
