# PERF-3: eksperymenty izolacji i przeciążenia, 2026-11-30

Tanie eksperymenty przed decyzją o zakresie PERF-3 (`docs/features/overload-protection/spec.md`). Rozstrzygają, które
ryzyka z audytu nadal występują po PERF-1, PERF-2B, PERF-7 i ASYNC-INDEXING, oraz skąd pochodzą odczyty PostgreSQL
P4 przeciążeniowego PERF-7 (K9). Drugie okno (E5–E9 i plany licznika) porównuje mechanizmy ochrony wątków na
prototypie przed implementacją. Trzecie okno (E10) sprawdza reguły czekania na miejsce, częściową degradację
Elasticsearcha, opóźnienia Redisa limiterów i podział sklepu.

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

- **Wniosek:** około 94% odczytu daje ograniczony licznik pierwszej strony listy zamówień z frazą.
  - Jedno wywołanie czyta średnio 60 MB spoza `shared_buffers`. Na M4 większość z nich trafia w cache systemu plików.
  - Na serwerze z wolniejszym dyskiem ten sam odczyt kosztuje więcej. Tego nie mierzyłem.
  - Które frazy są drogie, pokazują plany w drugim oknie (niżej). Wcześniejsze przypisanie do klasy `orders_punct` było
    tylko częściowo trafne.

### Plany licznika (drugie okno, 11:40)

`EXPLAIN (ANALYZE, BUFFERS)` zapytania `BoundedCounter` (`SELECT count(*) FROM (SELECT 1 FROM ordering_order o WHERE …
LIMIT 10001)`) na `ordering_order` z 5 004 015 wierszami, `shared_buffers` 1280 MB, indeks trygramowy 563 MB. Fraza
przechodzi przez `FragmentRoute`: trygramy, gdy któreś słowo z dopełnieniem ma co najmniej 3 znaki, w przeciwnym razie
bigramy.

| Fraza | Plan | Czas | Bloki spoza `shared_buffers` |
|---|---|---|---|
| `#!#` ze statusem | indeks bigramów | 2 ms | 120 |
| `---` | indeks bigramów | 0,3 ms | 0 |
| `ab-cd` | indeks trygramów | 22 ms | 339 |
| `a.b` ze statusem | pełny odczyt tabeli | 186 ms | 18 463 (około 144 MB) |
| `a.b` | pełny odczyt tabeli | 161 ms | 16 223 |
| `a.b` wymuszony na bigramy | równoległa mapa bitowa | 1596 ms | – |
| `wojc` ze statusem | mapa bitowa trygramów | 124 ms | 9476 (około 74 MB) |
| `koko` ze statusem | mapa bitowa trygramów | 39 ms | 4368 |
| `gąsi` ze statusem | mapa bitowa trygramów | 73 ms | 9686 |
| `wojciechowski` | mapa bitowa trygramów | 226 ms | 9416 |
| `example` | pełny odczyt z wczesnym końcem | 6 ms | – |

- Strona listy dla `ab-cd`: 0,8 ms.
- **Obserwacja:** drogie są częste krótkie fragmenty i nazwiska z wieloma trafieniami. Żeby zebrać 10 001 pasujących
  wierszy, licznik czyta 70–75 MB stron tabeli rozproszonych po 5 mln zamówień. `a.b` nie daje trygramu użytecznego dla
  `LIKE '%a.b%'`, więc planer czyta całą tabelę; wymuszona ścieżka bigramów jest 9 razy wolniejsza.
- **Wniosek:** koszt wyznacza limit 10 001 wierszy, nie wybór indeksu. Tańszy licznik z tą samą liczbą widoczną dla
  operatora nie wynika z planów. Niższy limit albo brak licznika dla frazy zmniejsza odczyt proporcjonalnie, ale zmienia
  panel (D17 specyfikacji).

## Drugie okno: porównanie mechanizmów (E5–E9)

**Środowisko**

- Ten sam stos i indeks co w pierwszym oknie. Okno 10:09–12:00, uzgodnione z sesjami PERF-2B, PERF-4 i ASH 2.0. Przed
  każdą częścią `docker ps`: poza `perf-server` działały tylko stosy telemetrii i zatrzymane w pętli restartów
  workery innych sesji; CPU spoza `perf-server` rejestrowane co 5 s.
- **Prototyp, poza repo:** obraz API z `main` z podmienioną klasą `ElasticsearchProductSearch`, która przed wywołaniem
  wyszukiwarki bierze jedno z S miejsc w jednym z magazynów: `flock` na plikach w katalogu tymczasowym poda, klucze
  Redisa (`SET NX PX`) albo `pg_try_advisory_xact_lock` w transakcji. Brak miejsca po czekaniu T (sprawdzanie co 10 ms)
  daje `SearchUnavailable`, czyli 503. Wariant `persistent` to obraz wariantu A PERF-4 (trwałe połączenia PDO).
- Prototyp zastępował kontener `api` w sieci stosu (`--network-alias api`), z tymi samymi zmiennymi środowiska,
  rdzeniami 0–7 i limitem 2 GiB. Po każdej części stos wracał do stanu wyjściowego.
- **Ruch:** k6 bezpośrednio do API (osobne zimne adresy na przebieg) i `load/steady.js` przez sklep produkcyjny
  (zamówienia i rozpoczęcie płatności, 4 VU kasy). Sonda co 0,25 s: `/health` i koszyk.
- **Kasa przez sklep:** w części 3 sklep nie miał `CLIENT_IP_HEADER`, więc limiter sklepu liczył cały ruch k6 jako jeden
  adres (429) i kasa tych przebiegów jest nieważna. W części 4 nagłówek był ustawiony jak w chartcie, a próbne
  zamówienie przeszło przed pomiarem.
- Jeden albo dwa przebiegi na wariant: wskazówka co do kształtu, nie wynik budżetu.

### E5. Sklep produkcyjny przy przepustowości i jej dwukrotności

`load/saturate.js`, potem `load/steady.js` z zamówieniami przez sklep `STORE_MODE=production` (limit pamięci 1 GiB jak
w chartcie), 120 s na przebieg.

- **Przepustowość:** `saturate.js` wyznaczył tempo stałe 118, czyli przepustowość około 169 iteracji/s.
- **CPU (średnio / najwyżej, rdzenie):** sklep 1,12 / 1,65 przy 169/s i 1,22 / 1,70 przy 338/s; API 0,63 i 0,71;
  Elasticsearch 1,52 i 1,73; PostgreSQL 0,42 i 0,46. Wąskim gardłem jest jedyny proces sklepu.

| Tempo | Zamówienia p50 / p95 | Strona główna i kategoria p50 | 5xx stron | Proces sklepu |
|---|---|---|---|---|
| 169/s | 1,39 / 2,51 s | 3,4 / 3,9 s, p99 60 s | 3,5–4,5% | żyje |
| 338/s, część 4 | 1,58 / 4,07 s | 3,5 / 4,1 s, p99 60 s | 6,2–7,1% | żyje |
| 338/s, część 3 (dwa przebiegi) | – | – | – | zabity przez limit pamięci 1 GiB, nie wstał do końca przebiegu |

- Przebiegi przy 169/s i pierwszy przy 338/s w części 3 miały nieważną kasę (429 limitera sklepu); liczę z nich tylko
  stan procesu.
- **Obserwacja:** przy przepustowości zamówienia przez BFF czekają sekundy w tej samej pętli zdarzeń co rendery (W6:
  p95 500 ms), a przy dwukrotności proces potrafi zginąć z braku pamięci, zabierając koszyk i kasę.
- **Wniosek:** mechanizmy w API nie izolują koszyka i kasy od przeciążenia renderów; potrzebny jest osobny proces dla
  BFF (D14) albo mniejszy koszt renderów (PERF-5).

### E6. Bezpiecznik a faza wykrycia (analiza danych E2 i E7)

- W E2 mediana sondy koszyka w pierwszym 10-sekundowym przedziale pauzy wynosiła 4,0 s, czyli wątki skończyły się po
  około 1 s (15 listingów/s × 3 s limitu wobec 16 wątków).
- Bezpiecznik może otworzyć się dopiero po pierwszych przekroczeniach limitu klienta, czyli najwcześniej po 3 s, a w tym
  czasie kolejka FrankenPHP już rośnie. Sam bezpiecznik nie spełnia więc K5 w fazie wykrycia; prototypu nie budowałem,
  bo E7 pokazało, że miejsca izolują bez niego.
- Połączenie obu: miejsca ograniczają wątki od pierwszej sekundy, a bezpiecznik zmieniłby tylko czas odpowiedzi 503
  listingu w czasie awarii (z około 2 s do milisekund).

### E7. Zawieszony Elasticsearch z miejscami

Scenariusz E2 (`docker pause` na 60 s, 15 listingów/s i 5 koszyków/s bezpośrednio do API) z miejscami `flock`, S = 8.

| Wariant | Koszyki bezpośrednio p95 / p99 / maks. | Listingi |
|---|---|---|
| bez miejsc | 16,4 s / 20,0 s / 20,9 s | 542 × 503, 290 niewysłanych |
| bez miejsc, część 4 | 17,5 s / 20,5 s / 21,3 s | 483 × 503 |
| bez czekania | 15 / 17 / 33 ms | 897 × 503, najwolniejszy 2,0 s |
| bez czekania, część 4 | 17,7 / 22,7 / 84 ms | 896 × 503 |
| czekanie 500 ms | 136 / 214 / 325 ms | 889 × 503 |
| bez czekania, klient listingów rozłącza się po 1 s | 15 ms p95, 70 ms maks. | 213 przerwanych przez klienta |

Kasa przez sklep produkcyjny w części 4 (4 VU, zamówienie i rozpoczęcie płatności, przez cały przebieg z pauzą):

| Wariant | Złożone zamówienia | Rozpoczęte płatności | Zamówienie maks. | Koszyk kasy maks. | 5xx |
|---|---|---|---|---|---|
| bez miejsc | 3426 | 3425 | 17,6 s | 31,0 s | 0 |
| miejsca, bez czekania | 4549 | 4549 | 190 ms | 136 ms | 0 |

- Percentyle kasy w zamkniętym modelu 4 VU ukrywają czekanie: VU czeka, więc nie wysyła nowych żądań. Dlatego tabela
  podaje maksimum i liczbę zamówień.
- W obu wariantach koszyk kasy dostał 409 (2125 i 5700 razy), bez wpływu na złożone zamówienia; przyczyny nie
  badałem.
- Sklep z miejscami: 46% stron kategorii z 5xx, czyli 500 sklepu dla 503 listy (P3 audytu, R3 specyfikacji).
- Powrót po wznowieniu Elasticsearcha wyglądał normalnie we wszystkich wariantach.
- **Obserwacja:** z S = 8 koszyk i kasa zostają w W5 i W6 przez całą pauzę, od pierwszej sekundy. Czekanie 500 ms
  dodaje czekających do zajętych wątków (p99 214 ms, w W5), bo czekający też trzymają wątki.

### E8. Skok W8 z miejscami

100 jednoczesnych zimnych listingów bezpośrednio do API, dwa przebiegi na wariant:

| Wariant | Przebieg 1 | Przebieg 2 |
|---|---|---|
| bez miejsc | 100 pełnych, najwolniejszy 1,68 s | 99 pełnych i jedno 503, najwolniejszy 2,6 s |
| S = 8, bez czekania | 58 odrzuconych | 65 odrzuconych |
| S = 12, bez czekania | 40 odrzuconych | 23 odrzuconych |
| S = 8, czekanie 500 ms | 100 pełnych, najwolniejszy 0,85 s | 100 pełnych, najwolniejszy 0,97 s |
| S = 8, czekanie 1500 ms | 100 pełnych, najwolniejszy 0,98 s | 26 odrzuconych, najwolniejszy 0,54 s |

- Sonda koszyka w czasie skoków: mediana 10 ms, najwolniej 0,42 s.
- **Obserwacja:** miejsca bez czekania łamią W8. Krótkie czekanie wygładza skok i skraca najwolniejszą odpowiedź, bo
  Elasticsearch dostaje mniej równoczesnych zapytań.
- **Niewyjaśnione:** 26 odrzuceń przy 1500 ms w drugim przebiegu. Najwolniejsza odpowiedź 0,54 s wyklucza upływ
  czekania, więc to raczej 429 Elasticsearcha niż brak miejsca; logi prototypu nie przetrwały.

### E9. Koszt magazynu miejsc

Pobranie i zwolnienie jednego miejsca w jednym procesie PHP, 2000 powtórzeń (PostgreSQL z nowym połączeniem 500):

| Magazyn | Mediana | p99 |
|---|---|---|
| `flock` | 2,0 µs | 2,6 µs |
| Redis, nowe połączenie | 203 µs | 348 µs |
| Redis, otwarte połączenie | 103 µs | 228 µs |
| PostgreSQL, nowe połączenie | 3,3 ms | 5,0 ms |
| PostgreSQL, otwarte połączenie | 0,2 ms | 0,33 ms |

Zdrowa ścieżka, 40 zimnych listingów/s i 5 koszyków/s przez 120 s, S = 8 bez czekania:

| Wariant | Listingi p50 / p95 / p99 | Koszyki p95 |
|---|---|---|
| bez miejsc | 18,4 / 120 / 354 ms | 12,3 ms |
| bez miejsc, powtórzenie | 18,9 / 102 / 224 ms | 12,9 ms |
| `flock` | 19,6 / 110 / 273 ms | 14,1 ms |
| Redis | 20,7 / 116 / 249 ms | 15,8 ms |
| PostgreSQL | 19,8 / 105 / 240 ms | 13,7 ms |
| trwałe PDO, bez miejsc | 13,2 / 97 / 206 ms | 5,7 ms |
| trwałe PDO, PostgreSQL | 13,9 / 103 / 235 ms | 5,8 ms |

- Żaden wariant nie odrzucił listingu przy 40/s (Redis: jedno 503). Różnice mieszczą się w rozrzucie dwóch przebiegów
  bez miejsc.

Zawieszony Redis (`docker pause` na 45 s) przy 15 listingach/s i 5 koszykach/s:

| Magazyn miejsc | Listingi p95 | Koszyki p95 / maks. | Niewysłane |
|---|---|---|---|
| `flock` | 100 ms | 1012 / 1042 ms | 0 |
| Redis | 7,3 s | 6,9 / 8,1 s | 76 |

- **Obserwacja:** z `flock` listingi nie zależą od Redisa, ale koszyk czeka przez limit 1 s istniejących limiterów
  (`rate_limiter.yaml`, `timeout=1&read_timeout=1`). To dotyczy dzisiejszego `main`, niezależnie od PERF-3.
- **Wniosek:** Redis odpada jako magazyn miejsc. `flock` jest najtańszy i nie ma zależności.

## Trzecie okno: reguła czekania, częściowa degradacja, Redis i podział sklepu (E10)

**Okno i warunki**

- 15:02–16:13, uzgodnione z PERF-4 i PERF-2B (PERF-2B mierzył tylko na worf.pl). Ten sam stos, indeks i prototyp
  co w E5–E9, rozszerzony o reguły czekania opisane niżej.
- Szum spoza `perf-server`: tylko zapętlone restarty dwóch nieaktywnych projektów.
- Część przebiegów z 15:18–15:36 odrzuciłem. `docker update --cpus 0` nie zdejmuje limitu CPU, więc po pierwszym
  dławieniu Elasticsearch został na 0,5 i 0,2 rdzenia także w kolejnych przebiegach. Powtórzyłem je w 15:38–16:04 ze
  zdejmowaniem limitu przez `--cpus 16` (wszystkie CPU maszyny wirtualnej przy przypiętych rdzeniach 0–7).
- Przebiegi awarii trwają 170 s: 50 s zdrowo, 60 s awarii, 60 s po niej.
  - Ruch bezpośrednio do API: listingi 15 albo 40/s, koszyki 5/s.
  - Sonda co 0,25 s.
  - Kasa przez sklep produkcyjny: `steady.js`, 4 VU, zamówienie z rozpoczęciem płatności.
- Każdy wariant to jeden przebieg. Maksimum koszyka w 5-sekundowych przedziałach pochodzi z sondy.

**Reguły czekania na miejsce (S = 8, T = 500 ms)**

- **M:** czekanie tylko wtedy, gdy najmłodsze zajęte miejsce wzięto mniej niż 1 s temu.
- **H:** czekanie tylko wtedy, gdy ostatnie udane wyszukiwanie skończyło się mniej niż 1 s temu i trwało krócej niż
  500 ms.
- **Bez czekania:** T = 0, odmowa od razu.

### W8 (100 jednoczesnych zimnych listingów)

| Reguła | Przebiegi | Pełne odpowiedzi | Najwolniejsza | Sonda koszyka maks. |
|---|---|---|---|---|
| M | 3 | 300 / 300 | 0,77–0,99 s | 0,54–0,67 s |
| H | 2 | 199 / 200 | 0,63–0,90 s | 0,39–0,41 s |
| bez czekania (E8) | 2 | 77 / 200 | 0,44–0,63 s | 0,06–0,43 s |
| bez miejsc (E8) | 2 | 199 / 200 | 1,68–2,6 s | 0,42–1,64 s |

W czasie skoku koszyk ma pojedyncze żądania powyżej 300 ms w każdym wariancie, także bez miejsc: skok zajmuje
kolejkę FrankenPHP, przed którą stoi też koszyk.

### Zawieszony Elasticsearch

| Wariant | Koszyki bezpośrednio p95 / p99 / maks. | Maks. koszyka w przedziałach pauzy | Kasa: zamówienia, maks. zamówienia |
|---|---|---|---|
| M, 15/s | 103 / 211 / 336 ms | 128–320 ms w każdym | 4502, 410 ms |
| M, 40/s | 435 / 663 / 793 ms | 640–779 ms w każdym | 3721, 934 ms |
| M, 40/s, S = 12 | 598 / 905 / 1107 ms | 833–1054 ms w każdym | 3339, 1174 ms |
| H, 40/s | 18 / 30 / 675 ms | 699 ms w pierwszym, potem 13–28 ms | 7183, 94 ms |
| bez czekania, 40/s, S = 12 | 21 / 29 / 77 ms | 18–27 ms | 5592, 102 ms |
| bez czekania, 15/s, S = 12 | 21 / 30 / 722 ms | 766 i 520 ms w jednej sekundzie (16:11:09), poza nią do 83 ms | 6601, 90 ms |
| bez czekania, 15/s, S = 8 (E7) | 18 / 23 / 84 ms | do 84 ms | 4549, 190 ms |

- **Reguła M nie izoluje przy 40/s.** Po 3 s limit klienta zwalnia zawieszone miejsca, nowe żądania je biorą i reguła
  widzi „obrót”. Co 3 s czekanie otwiera się na nowo, a 40/s × 0,5 s czekających zajmuje wątki.
- **Reguła H** zamyka czekanie po pierwszej sekundzie bez udanego wyszukiwania. W tej sekundzie czekający zajmują
  wątki (koszyk do 0,7 s).
- **S = 12 bez czekania** to najgorszy przypadek budżetu wątków: S + A + F = 8 + 2 + 2, czyli miejsca wyszukiwania,
  miejsca panelu i miejsca awaryjnej listy produktów panelu, trzymane jednocześnie. Przy 40/s koszyk i kasa zostają
  w normie przez całą pauzę.
- **Niewyjaśnione:** jedno opóźnienie 0,77 s w przebiegu 15/s dotknęło w tej samej sekundzie także `/health`. Przebieg
  40/s z tym samym S tego nie miał. Rozstrzygną to trzy przebiegi K5.

### Częściowa degradacja (limit CPU Elasticsearcha na 60 s)

| Wariant | Koszyki bezpośrednio p95 / p99 / maks. | Maks. koszyka w przedziałach degradacji | Listingi 503 |
|---|---|---|---|
| M, 0,5 rdzenia, 15/s | 109 / 186 / 307 ms | 14–231 ms | 634 |
| H, 0,2 rdzenia, 15/s | 17 / 41 / 216 ms | 12–243 ms | 623 |
| bez czekania, 0,2 rdzenia, 15/s | 16 / 19 / 29 ms | 13–20 ms | 671 |
| H, 0,5 rdzenia, 40/s | 186 / 389 / 584 ms | 207–532 ms w każdym | 1783 |
| bez czekania, 0,5 rdzenia, 40/s | 16 / 24 / 39 ms | 12–19 ms | 1760 |

- Przy spowolnionym Elasticsearchu część wyszukiwań nadal kończy się szybko i z sukcesem. Wtedy reguła H otwiera
  czekanie, a przy 40/s czekający zajmują wątki przez całą degradację.
- Bez czekania liczba odrzuconych listingów jest prawie taka sama jak z czekaniem (1760 wobec 1783). Czekanie przy
  degradacji nie ratuje listingów, a zabiera wątki koszykowi.

### Redis limiterów przy zdrowym ruchu

- W kontenerze API przez 150 s działał skrypt z tymi samymi czterema wywołaniami Redisa co limiter: `SET NX PX`
  blokady, `GET` i `SET` licznika, `DEL` blokady. Jedna runda co 5 ms, połączenie z limitami jak w DSN.
- Ruch w tym czasie: 40 listingów/s i 5 koszyków/s bezpośrednio do API oraz kasa przez sklep (6595 zamówień). W 75. s
  `BGSAVE`.

| Operacje | p50 | p99 | p99,9 | maks. | > 10 ms | > 50 ms | błędy |
|---|---|---|---|---|---|---|---|
| 106 008 | 0,045 ms | 1,4 ms | 3,3 ms | 8,6 ms | 0 | 0 | 0 |

- Runda czterech wywołań: p99 3,9 ms, maksimum 17 ms.
- Przy limicie 50 ms na wywołanie żadne wywołanie nie zostałoby przepuszczone bez limitu.
- Pomiar lokalny w sieci Dockera. Sieć klastra (Redis w osobnym podzie) i obciążony dysk serwera mierzy K9.

### Sklep rozdzielony na `store` i `store-checkout`

- Drugi kontener tego samego obrazu i tej samej budowy (`next start`, limit 1 GiB) obsługiwał tylko kasę.
- Na `store` szły jednocześnie `steady.js` (odczyty i koszyk przeglądania) przy 169 i 338 iteracjach/s oraz 1 VU kasy.

| Tempo `store` | Kasa na `store-checkout`: zamówienia, p95 / p99 | `store` | Pamięć `store-checkout` |
|---|---|---|---|
| 169/s | 3314, 134 / 232 ms, 0% błędów | zabity przez limit pamięci (peak 1015 MiB) | 201 MiB |
| 338/s | 5827, 64 / 76 ms, 0% błędów | zabity przez limit pamięci, 100% błędów odczytów | 218 MiB |

- Przed przebiegami `store` zajmował 748 MiB w spoczynku (pamięć ISR po poprzednich przebiegach), a `store-checkout`
  109 MiB.
- **Wynik:** kasa na osobnym procesie przeżyła śmierć procesu renderów. Przy wspólnym procesie (E5) zamówienia miały
  p95 2,5 s przy 169/s i 4,1 s przy 338/s.
- `store` przy 169/s padł tu, a w E5 nie. **Hipoteza, niesprawdzona:** tutaj startował z 748 MiB pamięci ISR, a w E5
  z pustą. Przepustowość i pamięć renderów należą do PERF-5 (D16).

## Ograniczenia

- Jeden przebieg na wariant (w drugim i trzecim oknie jeden do trzech).
- Lokalny M4, a nie serwer. CPU serwera jest około 3 razy wolniejsze, a sterta Elasticsearcha 1 GiB zamiast 2 GiB.
- Pierwsze okno: sklep w trybie `dev`, ruch bezpośrednio do API, bez Varnisha i bez Traefika. Drugie okno: sklep
  produkcyjny bez Traefika; prototyp miejsc poza repo.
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
5. Drugie okno: prototyp i skrypt okna nie są w repo (eksperyment przed decyzją). Kroki do powtórzenia: obraz API z
   dekoratorem miejsc według R1 specyfikacji, ruch `load/steady.js` przez sklep z `CLIENT_IP_HEADER`, ruch bezpośredni
   z nagłówkiem `CF-Connecting-IP` różnym dla żądań, `docker compose pause elasticsearch|redis` w 50. sekundzie.
6. Trzecie okno (E10): jak krok 5, a do tego:
   - częściowa degradacja przez `docker update --cpus 0.5|0.2` Elasticsearcha w 50. sekundzie, zdjęta po 60 s przez
     `--cpus <liczba CPU maszyny>`, bo `--cpus 0` nie zdejmuje limitu;
   - drugi kontener sklepu z `--volumes-from` kontenera `store` i `npm run start`.
