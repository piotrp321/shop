# PERF-3: eksperymenty izolacji i przeciążenia, 2026-11-30

Tanie eksperymenty przed decyzją o zakresie PERF-3 (`docs/features/overload-protection/spec.md`). Rozstrzygają, które
ryzyka z audytu nadal występują po PERF-1, PERF-2B, PERF-7 i ASYNC-INDEXING, oraz skąd pochodzą odczyty PostgreSQL
P4 przeciążeniowego PERF-7 (K9).

## Środowisko

- **Maszyna:** lokalny Mac M4, stos `perf-server` (profil `server`: 10 mln produktów).
- **Ograniczenia stosu:** wszystkie kontenery na rdzeniach 0–7, Elasticsearch 8 GiB (sterta 2 GiB), PostgreSQL 5 GiB.
- **API:** `APP_ENV=prod`, FrankenPHP 1.13.6 w trybie klasycznym, `num_threads 16`, bez `max_wait_time`.
- **Sklep:** w trybie `dev`, więc jego czasów nie mierzyłem; ruch szedł bezpośrednio do API.
- **Rewizja:** działający kod to `79f41136`. Kod API, sklepu i Varnisha jest w nim identyczny z `main` `ca64acce`.
- **Indeks:** `products_20261129173556540_f487e9`, 40 077 072 dokumentów, `document_version` 2, skrót definicji
  `e0c55aeb…` równy kodowi.
- **Okno:** 08:00–08:46, uzgodnione z sesjami PERF-2B, PERF-4 i ASH 2.0. Na hoście nie biegł żaden inny pomiar.
- **Szum:** co 5 s rejestrowałem CPU kontenerów spoza `perf-server`. Mediana wyniosła 9% rdzenia.
  - Wyjątek: 08:00–08:04, do 17 rdzeni, czyli cały przebieg E1 przy 15 listingach/s. Ten przebieg jest tylko
    porównawczy.
  - Pozostałe przebiegi miały szum poniżej 1 rdzenia.

**Narzędzia**

- `load/panel.sh` w trybach `shop` i `p4`: k6 ze `steady`, listingi i koszyki.
- `load/baseline.py urls`: zimne adresy. Ziarno 1301 (24 000 listingów) dla E1–E3, ziarno 1302 dla E4.
- Sonda co 0,25 s: `GET /health` i `GET` jednego koszyka gościa.
- `docker compose pause|stop elasticsearch` dla E2 i E3.
- `pg_stat_statements` z resetem przed przebiegiem.

Każdy wariant miał jeden przebieg, więc liczby są wskazówką co do kształtu zachowania, nie wynikiem budżetu.

## E1. Zimne listingi bezpośrednio do API przy 5 koszykach/s

Każdy przebieg trwał 120 s i używał zimnych adresów, osobnych dla każdego przebiegu.

| Tempo listingów | Listingi p50 / p95 / p99 | Błędy listingów | Koszyki p50 / p95 / p99 |
|---|---|---|---|
| 15/s (pod szumem) | 34,7 / 202,6 / 345,6 ms | 0 | 18,8 / 106,4 / 173,8 ms |
| 40/s | 23,8 / 97,9 / 220,6 ms | 0 | 20,1 / 29,3 / 38,5 ms |
| 80/s | 27 / 113,8 / 243,8 ms | 945 z 9601 (9,8%), wszystkie 503 | 22,7 / 34 / 47,9 ms |

- **40/s:** średnie CPU wynosiło: Elasticsearch 1,3 rdzenia, API 0,67, PostgreSQL 0,29.
- **80/s:** odrzucenia pochodzą z Elasticsearcha. Ten zwraca 429 `circuit_breaking_exception [parent]` (pamięć
  rzeczywista 1,9 GB przy limicie 1,8 GB, sterta 2 GiB), a API zamienia je na 503 w milisekundach.
  - Pula `search` nie odrzuciła żadnego zadania.
  - Elasticsearch zużywał średnio 2,5 rdzenia, najwyżej 4,2. API zużywało 1,15 rdzenia.
  - Koszyki i `/health` (sonda p99 22 ms) pozostały w normie.
- **Obserwacja:** po modelu R z PERF-2B przeciążenie wyszukiwarki objawia się szybkim odrzuceniem przez bezpiecznik
  pamięci Elasticsearcha, a nie trzymaniem wątków PHP. Na worf.pl sterta Elasticsearcha ma 1 GiB
  (`infra/k8s/charts/shop/values.yaml`), więc próg bezpiecznika będzie niższy. Nie mierzyłem go.

## E2. Zawieszony Elasticsearch (`docker pause` na 60 s) przy 15 listingach/s i 5 koszykach/s

Czasy sondy w 10-sekundowych przedziałach, mediana i maksimum w sekundach. Pauza zaczęła się w 50. sekundzie.

| Przedział | 0–40 s | 50 s | 60 s | 70 s | 80 s | 90 s | 100 s | 110 s | od 120 s |
|---|---|---|---|---|---|---|---|---|---|
| koszyk, mediana / maks. | 0,015 / 0,05 | 4,0 / 6,9 | 8,8 / 11,4 | 13,3 / 15,8 | 18,0 / 20,2 | 15,6 / 19,9 | 6,4 / 11,0 | 0,015 / 1,5 | 0,014 / 0,03 |
| `/health`, mediana / maks. | 0,008 / 0,03 | 4,0 / 6,8 | 8,8 / 11,4 | 13,3 / 15,7 | 18,0 / 20,2 | 15,6 / 19,9 | 6,4 / 11,0 | 0,008 / 1,5 | 0,007 / 0,02 |

- **k6 za cały przebieg:**
  - Koszyki: p95 13,8 s, p99 18,9 s, 101 niewysłanych żądań.
  - Listingi: 579 z 2505 nieudanych, 196 niewysłanych.
- **Powrót:** około 10 s po wznowieniu Elasticsearcha wszystko wróciło do normy.
- **Wniosek:** gdy wyszukiwarka nie odpowiada, a połączenie nie jest odrzucane, każdy listing trzyma wątek PHP do
  limitu klienta (połączenie 1 s i żądanie 2 s, razem do 3 s). Przy 15/s to 30–45 potrzebnych wątków wobec 16 dostępnych.
  - Kolejka FrankenPHP rośnie bez limitu, a koszyk i `/health` czekają w niej razem z listingami.
  - Sonda gotowości API w chartcie (co 5 s, limit 5 s, `failureThreshold` 20) odłącza pod dopiero po około 100 s, więc
    przez taką pauzę pod zostaje w ruchu, a użytkownicy czekają.
  - Ten przypadek obejmuje długą pauzę GC, zawieszony węzeł i utratę pakietów w sieci.

## E3. Zatrzymany Elasticsearch (`docker stop`)

- **API:** `GET /api/v1/products` daje 503 w 21–58 ms (połączenie odrzucone) i nie trzyma wątku.
- **Varnish:** trzy kolejne żądania o ten sam adres listy przez Varnish dały trzy razy 503. Odpowiedź z
  `private, no-store` nie jest cache'owana.
- **Niezmierzone w tym oknie:**
  - Strony sklepu w tym przebiegu były trafieniami Varnisha z żądań sprzed 15 s, więc HTTP 500 sklepu nie zostało
    tu ponownie sprawdzone. Opiera się na kodzie (`loadCatalog`) i na eksperymencie 5 specyfikacji.
  - Czas powrotu po starcie Elasticsearcha: pętla sprawdzająca miała błąd w adresie.

## E4. Przypisanie odczytów PostgreSQL P4 przeciążeniowego PERF-7 (K9)

- **Przebieg:** `load/panel.sh p4` z mieszanką z `docs/reports/admin-queries-server-2026-11-28/results/resources-es8-pg5/mix.json`.
  - `PANEL_WORST_VUS=8`, `PANEL_SECONDS=120`, bez rozgrzewki, jeden przebieg bez panelu i jeden z panelem.
  - Sklep: 15 listingów/s i 5 koszyków/s.
  - Przebieg był krótszy niż w raporcie PERF-7 (`admin-queries-final-2026-11-29.md`, §6), więc liczby nie są wprost
    porównywalne.

| | Listingi p50 / p95 / p99 | Koszyki p50 / p95 / p99 | Błędy | Odczyt PostgreSQL |
|---|---|---|---|---|
| bez panelu | 25,9 / 180,3 / 275 ms | 15,7 / 21,9 / 29,5 ms | 0 | 0,24 GB |
| z panelem | 46,4 / 213,5 / 316,4 ms | 25,2 / 43,1 / 57,5 ms | 0 | 53,2 GB (6,5 mln bloków spoza `shared_buffers`) |

- **Z panelem, średnie CPU:** API 2,3 rdzenia, Elasticsearch 1,9, PostgreSQL 2,6. Aktywne sesje PostgreSQL średnio
  2,7, najwyżej 5.
- **Kryterium D7 PERF-7:** niespełnione na wszystkich sześciu miarach. W1 i W5 są w normie.

Zapytania według `shared_blks_read`, odczyt 49,9 GB w `pg_stat_statements` za przebieg z panelem:

| Zapytanie | Wywołania | Odczyt | Średnio / maks. |
|---|---|---|---|
| licznik pierwszej strony listy zamówień (`BoundedCounter`), `count(*)` z `ordering_order`, filtr statusu i fraza `lower(o.number \|\| … \|\| o.email \|\| … \|\| o.full_name) LIKE …`, `LIMIT` 10 001 | 418 | 25,6 GB | 213 / 704 ms |
| ten sam licznik bez filtru statusu | 437 | 21,2 GB | 200 ms średnio |
| cięcie mapy strony (`row_number()`) | 4 | 1,5 GB | 5,2 s średnio |
| pozostałe | – | 1,6 GB | – |

- **Wniosek:** około 94% odczytu daje licznik pierwszej strony listy zamówień z frazą, czyli klasa `orders_punct`.
  - Jest to ograniczony licznik przez indeks GIN, który zgodnie z zasadą 2 i 4 `docs/features/admin-queries/spec.md`
    płaci pełny koszt listy pozycji n-gramów, bez względu na limit 10 001.
  - Jedno wywołanie czyta średnio 60 MB spoza `shared_buffers`. Na M4 większość z nich trafia w cache systemu plików.
  - Na serwerze z wolniejszym dyskiem ten sam odczyt kosztuje więcej. Tego nie mierzyłem.
- **Niezbadane:** planów (`EXPLAIN (ANALYZE, BUFFERS)`) w tym oknie nie zbierałem. Host przejęła sesja PERF-4.

## Ograniczenia

- Jeden przebieg na wariant.
- Lokalny M4, a nie serwer. CPU serwera jest około 3 razy wolniejsze, a sterta Elasticsearcha 1 GiB zamiast 2 GiB.
- Sklep w trybie `dev`, ruch bezpośrednio do API, bez Varnisha i bez Traefika.
- E1 przy 15/s przebiegał pod szumem.

## Powtórzenie

Skrypty okna sterują istniejącymi narzędziami:

1. `python3 -I load/baseline.py urls <API> <STORE> urls.json --listings 24000 --seed 1301`
2. Dla każdego tempa uruchom `PANEL_OUT=… PANEL_RUNS=1 PANEL_SECONDS=120 SHOP_LISTING_RATE=<tempo> SHOP_CART_RATE=5
   SHOP_URLS_FILE=urls.json SHOP_URL_OFFSET=<przesunięcie> sh load/panel.sh shop`.
3. E2: ten sam przebieg z `PANEL_SECONDS=180` i `SHOP_LISTING_RATE=15`. W 50. sekundzie
   `docker compose pause elasticsearch`, po 60 s `unpause`.
4. E4:
   - Przygotuj `PANEL_MIX=<mix.json z PERF-7>` i wyzeruj statystyki: `select pg_stat_statements_reset()`.
   - Uruchom `PANEL_WORST_VUS=8 PANEL_SECONDS=120 PANEL_WARMUP_SECONDS=0 PANEL_PAUSE=10 SHOP_LISTING_RATE=15
     SHOP_CART_RATE=5 SHOP_URLS_FILE=urls-e4.json SHOP_URL_OFFSET=2400 sh load/panel.sh p4`.
   - Odczytaj `pg_stat_statements` posortowane po `shared_blks_read`.
