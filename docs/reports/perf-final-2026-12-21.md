# PERF – raport końcowy sesji 2026-12-20/21 (worf.pl)

Raport niezmienny. Zamyka sesję optymalizacji i pomiarów programu wydajności z 2026-12-20 i 2026-12-21; epik PERF
zostaje otwarty (decyzja właściciela 2026-12-21). Serwer: worf.pl, 8 współdzielonych vCPU (Ryzen 9 9900X, KVM),
32 GB RAM, k3s, profil danych `server` (10 mln produktów, ok. 40 mln dokumentów indeksu). Repliki: 4 `store`,
2 `store-checkout`, 1 `api`. Wymagania i metoda: `docs/features/performance-program/spec.md`. Godziny w czasie polskim.
Surowe dane leżą poza repozytorium (`~/perf-out/perf4-2026-12-20/`), bo zawierają tokeny i dane osobowe.

## 1. Wynik

**Poziom podstawowy nie jest spełniony, ambitny tym bardziej.** Wydanie `4449ed1f` utrzymuje na tym serwerze przez
30 minut bez błędów 40% poziomu podstawowego naraz: 20 stron/s, 6 zimnych listingów API/s, 2 zamówienia/s i 20 zmian
cen i stanów/s, przy 42% wolnego CPU i świeżości ceny p95 7,2 s. Dwa progi czasu są wtedy przekroczone (wyszukiwanie
z filtrem p95 613 ms wobec 500, mediana strony produktu 97 ms wobec 80). Przy 50% pojawiają się błędy (0,1–1% żądań
katalogu, przebieg porównawczy), a pełny poziom podstawowy zapełnia węzeł: 11,5% błędów odsłon i 33% zimnych listingów (sekcje 3.3 i 3.6).

- **Co dała sesja:** koszt odczytów spadł ze 129 do 86 ms CPU na odsłonę przy 22,5 strony/s (sekcja 3.1), zniknęły
  timeouty faset, zrywane połączenia koszyka i wypieranie obiektów z Varnisha (sekcje 2 i 3.7).
- **Gdzie jest luka:** w odczytach, nie w zapisach. Same odczyty poziomu podstawowego zajmują 4,8 rdzenia z 8 i już
  łamią progi; zapisy 50/s kosztują ok. 1,2 rdzenia i same przechodzą (sekcje 3.4 i 3.5). Brakuje ok. 30% CPU (szacunek: suma kosztów zmierzonych osobno to co
  najmniej 6,7–7 rdzeni, a progi czasu i zero błędów łamią się przy ok. 5 zajętych rdzeniach).
- **Czego nie zrobiono:** trzech przebiegów akceptacyjnych, W12 i W14, bo pojedynczy przebieg poziomu podstawowego
  nie przechodzi. Wymagania i progi zostają bez zmian; pozycje do decyzji właściciela są w sekcji 6.

## 2. Wdrożone zmiany

Wszystkie pozycje są na `main` i na worf.pl (wydanie `4449ed1f`, 2026-12-21 18:58).

| PR | Zmiana | Zmierzony skutek na worf.pl |
|---|---|---|
| #1568, #1593 | cache Varnisha 1 GB, potem 2 GB z narzutem liczonym od liczby obiektów | po 80 min ruchu 1,05 z 2 GB, `n_lru_nuked` 0, 60 230 obiektów, kontener 1470 Mi z limitu 3840 Mi |
| #1569 | Elasticsearch: sterta 3 GiB, cache zapytań 20%, limit 12 GiB | w sumie z #1581 i #1600 (niżej) |
| #1571 | `/api/site` w Varnishu, drzewo kategorii w pamięci procesu | w sumie nocnej (sekcja 3.1) |
| #1572 | kategorie promocji czytane po produkcie dla ofert sklepu | w sumie nocnej |
| #1577 | limit starej przestrzeni V8 sklepu 2048 MiB | bez restartów i OOM w całej sesji |
| #1579 | `Accept-Encoding: identity` dla odczytów katalogu przez Varnish | w sumie nocnej |
| #1581 | tokeny, marki i parametry tych samych warunków w jednym wyszukiwaniu faset | w sumie nocnej |
| #1583 | indeksy pokrywające dla odczytów ofert produktu | w sumie nocnej |
| #1585 | autovacuum tabel stanów i cen po 0,1% martwych wierszy | martwe wiersze nie rosną między przebiegami |
| #1589, #1590 | bez żądań towarzyszących każdej odsłonie; listing liczy wyniki raz | ruch mieszany 3,65 → 3,40 rdzenia (−7%) przy `steal` 2,7% i 2,0% |
| #1591 | jeden odczyt dla strony produktu, węższy wybór wariantu | razem z #1594 i #1600: odczyty 2,09 → 1,93 rdzenia (−8%), 93 → 86 ms CPU na odsłonę |
| #1594 | koszyk z pierwszą pozycją w jednym żądaniu, powłoka `/cart` w Varnishu | dodanie do koszyka p50 32 → 25 ms, p95 51 → 39 ms |
| #1600 | fasety okna cen z tokenów produktów, `nested` tylko dla częściowych | błędy `search_filtered` w ruchu mieszanym 0,17% → 0; fasety powyżej 1 s: 40 → 2; czas ES na fasety bez zapisów 202 → 120 s |
| #1596 | krótki `grace` (2 s) dla wyszukiwania z filtrem albo sortem w Varnishu | sekcja 3.6 |
| #1603 | `keepAliveTimeout` serwerów Node 120 s (dłużej niż ich klienci) | sekcja 3.7 |
| #1586, #1597, #1604 | `RUN_SEED` i metoda pomiaru; dwa poziomy celów (`SHOP_LEVEL`); limity CPU i pamięci kontenera k6 w zmiennych | narzędzia pomiaru |

## 3. Pomiary

### 3.1 Koszt odsłony przed sesją i po niej

Diagnoza z 2026-12-20 (`docs/reports/perf-stage3c-diagnosis-2026-12-20.md`) dawała 126–149 ms CPU węzła na stronę bez
Varnisha i ok. 220 ms na odsłonę w ruchu mieszanym. Po zmianach z sekcji 2, przy 22,5 strony/s (skala 0,15 poziomu
ambitnego, te same ziarna w każdej parze):

| Zestaw (wydanie) | Odczyty: rdzenie, ms CPU/odsłonę, `steal` | Ruch mieszany: rdzenie, ms CPU/odsłonę, `steal` |
|---|---|---|
| przed (wydanie sprzed #1589 i #1590) | 2,89; 129; 7,2% | 3,65; 162; 2,7% |
| po pierwszym wdrożeniu (`1866edf7`) | 2,09; 93; 1,2% | 3,40; 151; 2,0% |
| po drugim wdrożeniu (`f71a3054`) | 1,93; 86; 1,7% | 3,80; 169; 6,3% |

Porównywać wolno tylko przebiegi o zbliżonym `steal`: para „przed” i „po” odczytów różni się `steal` 7,2% i 1,2%, więc
jej różnica 2,89 → 2,09 zawyża zysk; porównywalne są ruch mieszany pierwszego wdrożenia (−7%) i odczyty drugiego (−8%).
Ruch mieszany po drugim wdrożeniu miał `steal` 6,3% i nie jest porównywalny z poprzednim.

Czasy stron w tych samych parach (odczyty, drugie ziarno):

| Ścieżka | przed: p50 / p95 / p99 ms | po drugim wdrożeniu: p50 / p95 / p99 ms |
|---|---|---|
| strona produktu | 120 / 232 / 319 | 78 / 128 / 167 |
| kategoria z filtrem | 125 / 503 / 1288 | 84 / 312 / 532 |
| wyszukiwanie z filtrem | 197 / 1070 / 1717 | 125 / 522 / 733 |
| dodanie do koszyka | 50 / 90 / 118 | 25 / 39 / 50 |

### 3.2 Seria kontrolowana (2026-12-21, 09:09–10:12)

Skala 0,15 (22,5 strony/s), 600 s na krok, to samo ziarno adresów, Varnish nierestartowany, `steal` 2–5%.

| Krok | CPU razem | ES | store | store-checkout | api | PG | workery i inne | trafienia kategorii |
|---|---|---|---|---|---|---|---|---|
| bezczynność (ogon anulowań zamówień) | 0,34 | – | – | – | – | 0,11 | 0,18 | – |
| odsłony | 2,31 | 0,87 | 0,49 | 0,18 | 0,15 | 0,17 | 0,24 | 63,2% |
| odsłony bez Varnisha | 3,37 | 0,91 | 1,20 | 0,19 | 0,34 | 0,25 | 0,29 | – |
| odsłony + zapisy (7,5/s) | 2,47 | 1,00 | 0,52 | 0,18 | 0,24 | 0,13 | 0,18 | 50,2% |
| odsłony + zamówienia (3/s) | 2,36 | 0,83 | 0,45 | 0,25 | 0,25 | 0,16 | 0,21 | 69,1% |
| odsłony + zimne listingi API (4,5/s) | 2,03 | 0,73 | 0,45 | 0,20 | 0,17 | 0,07 | 0,17 | 89,0% |

Varnish oszczędza ok. 1,1 rdzenia przy tej skali (głównie render sklepu). Odświeżenie indeksu po zmianie cen czyści
cache zapytań ES: trafienia request cache 4175 bez zapisów wobec 414 z zapisami.

### 3.3 Poziom podstawowy, wszystkie scenariusze naraz (wydanie `f71a3054`)

Przebieg `capacity` 900 s, skala 1 poziomu podstawowego (50 odsłon/s, 15 zimnych listingów/s, 5 zamówień/s, 50 zmian
cen i stanów/s, sonda świeżości), 2026-12-21 17:27–17:42, bez restartu Varnisha. **Nie przechodzi.**

| Miara | Wynik |
|---|---|
| CPU węzła | 6,72 rdzenia przypisane usługom (ES 2,13; api 1,35; store 1,29; PostgreSQL 0,88; workery i inne 0,34; Varnish 0,26; k6 0,24; store-checkout 0,23); wolne 0,8%, `steal` 3,9% |
| odsłony | p50 / p95 / p99: 911 / 5422 / 7660 ms; 11,5% błędów |
| zimne listingi API | 185 / 948 / 1374 ms; 33,4% błędów |
| kategoria; kategoria z filtrem | 31,2% błędów; 54,6% błędów |
| wyszukiwanie; wyszukiwanie z filtrem | 7,0% błędów; 51,6% błędów |
| strona produktu | 2687 / 6397 / 8317 ms; 0,02% błędów |
| dodanie do koszyka | 224 / 987 / 1343 ms |
| zapisy (50/s utrzymane) | 93 / 819 / 1213 ms |
| zamówienia | 4393 złożone (4,9/s) |
| świeżość ceny (W16) | p50 6,2 s, p95 20,5 s, p99 23,3 s; 176 sond nierozstrzygniętych |

Błędy to odpowiedzi 503 `search_unavailable` z przyczyną `no_slot`: 16 miejsc wyszukiwania poda API
(`docs/features/overload-protection/spec.md`) jest zajętych, bo zapytania ES trwają długo na węźle bez wolnego CPU
(fasety 231 ms na zapytanie wobec 17–33 ms przy 22,5 strony/s). Pula `search` ES nie odrzuciła żadnego zapytania.
Ochrona przed przeciążeniem działa zgodnie z projektem: odmawia od razu, zamiast kolejkować.

### 3.4 Rozkład kosztu na poziomie podstawowym (wydanie `f71a3054`)

Przebiegi po 300 s, skala 1 poziomu podstawowego, każdy z innym zestawem scenariuszy, 2026-12-21 17:43–18:16.

| Scenariusze | Rdzenie razem | Wolne CPU | `steal` | Wynik |
|---|---|---|---|---|
| odczyty (50 odsłon/s + 15 listingów/s) | 4,83 | 26,5% | 2,8% | nie przechodzi: odsłony 37 / 623 / 2371 ms, 0,8% błędów; listingi z filtrem 3,8–4,2% błędów |
| zapisy (50/s) | 1,19 | 72,7% | 2,6% | przechodzi: zmiana ceny 11 / 19 / 25 ms, przyjęcie stanu 12 / 18 / 25 ms |
| odczyty + zamówienia (5/s) | 6,82 | 1,0% | 9,3% | nie przechodzi: odsłony 536 / 5204 / 7127 ms, 8,4% błędów |
| odczyty + zapisy | 6,62 | 1,2% | 12,8% | nie przechodzi: odsłony 1117 / 7058 / 10 048 ms, 10,9% błędów |

Rozkład na usługi:

| Scenariusze | ES | store | api | PostgreSQL | workery i inne | Varnish | store-checkout | k6 |
|---|---|---|---|---|---|---|---|---|
| odczyty | 1,93 | 1,12 | 0,62 | 0,37 | 0,21 | 0,29 | 0,12 | 0,17 |
| zapisy | 0,03 | – | 0,43 | 0,33 | 0,14 | 0,01 | – | 0,10 |
| odczyty + zamówienia | 2,38 | 1,47 | 1,01 | 0,74 | 0,44 | 0,32 | 0,27 | 0,20 |
| odczyty + zapisy | 2,22 | 1,28 | 1,33 | 0,79 | 0,37 | 0,28 | 0,11 | 0,24 |

Wnioski z rozkładu:

- Same odczyty zajmują 60% węzła i już wtedy łamią progi (W1, W3 i zero błędów). W czasie ES fasety to 59%
  (7013 zapytań, 531 s, 76 ms na zapytanie), strona wyników 32%, podobne produkty 6%, liczniki 4%.
- Varnish przepuszcza do backendu 46% odsłon: 23,3 renderu strony i 55,3 żądania API na sekundę przy 50 odsłonach/s
  i 15 listingach/s. Udział trafień: kategoria 63%, wyszukiwanie 44%, strona produktu 24% (długi ogon 10 mln
  produktów), listingi z filtrem 3–14%. Strony wyszukiwania samej frazy (TTL 30 s) to jedna trzecia bajtów pobranych
  z backendu.
- Każdy drugi scenariusz nasyca węzeł. Przy nasyceniu rośnie też koszt jednostkowy: fasety 76 → 223–239 ms na
  zapytanie, a `steal` w tych przebiegach wynosił 9–13% (ok. jednego rdzenia). Suma kosztów zmierzonych osobno
  (odczyty 4,7, zapisy 1,0, k6 ok. 0,25 rdzenia, do tego zamówienia) to co najmniej 6,7–7 rdzeni z 8.

### 3.5 Koszt równoczesnych aktualizacji katalogu

Scenariusz `writes`: 50 zapisów/s, czyli ok. 75 żądań API/s (podniesienie ceny: `GET /api/v1/admin/prices`
i `PUT /api/v1/admin/variants/{id}/price`; przyjęcie stanu: `POST /api/v1/admin/variants/{id}/stock/receipts`).

| Składnik | Rdzenie | Źródło |
|---|---|---|
| API | 0,43 | przebieg samych zapisów |
| PostgreSQL | 0,33 | przebieg samych zapisów |
| worker, relay, RabbitMQ | 0,14 | przebieg samych zapisów |
| Elasticsearch (indeksowanie) | 0,03 | przebieg samych zapisów: 7285 dokumentów w 300 s |
| purge Varnisha, ponowne rendery, wolniejsze fasety | najwyżej ok. 0,6 | odczyty z zapisami minus suma obu przebiegów osobno |

- Koszt bezpośredni: ok. 1,0 rdzenia, 21 ms CPU na zapis; 73% to obsługa żądania (API i PostgreSQL), ok. 17 zapytań
  SQL na zapis.
- Część asynchroniczna jest tania, bo jest grupowana: 7454 zmiany cen przeszły przez 285 paczek odświeżenia (średnio
  26 zdarzeń na paczkę, jeden `_bulk` i jeden PURGE produktów na paczkę), listingi są unieważniane raz na okno 30 s.
  Przyjęcie stanu, które nie zmienia poziomu dostępności, nie publikuje zdarzenia.
- Część pośrednia nie jest zmierzona czysto: przebieg odczytów z zapisami był nasycony i dostarczył 43 z 50 odsłon/s,
  więc 0,6 rdzenia to górna granica razem ze skutkiem nasycenia (ES +0,26, API +0,28, store +0,16). Udział trafień
  cache przy zapisach nie spadł (kategoria 63% bez zapisów i 68% z zapisami, strona produktu 24% i 25%); żądań PURGE
  było 68 na 2 minuty wobec 10 bez zapisów. Przy 22,5 strony/s i 7,5 zapisu/s (sekcja 3.2) trafienia kategorii spadały
  z 63% do 50%.
- Zbędna praca znaleziona w kodzie ścieżki zapisu: ten sam wariant czytany trzy razy przy zmianie ceny, dwa zapytania
  do etykiety audytu pod blokadą wiersza stanu, `INSERT ... ON CONFLICT` przed każdą blokadą wiersza stanu, zagnieżdżone
  savepointy przy zapisie ceny, osobny odczyt uzgodnienia klasy podatkowej dla każdej zmiany ceny. Razem ok. 5 z 17
  zapytań na zapis; szacowany zysk 0,1–0,2 rdzenia (szacunek z liczby zapytań, bez pomiaru).

Wniosek: aktualizacje katalogu nie mają ukrytego dużego kosztu. Kosztują ok. 1 rdzenia i przepełniają węzeł, który same
odczyty zajmują w 60%.

### 3.6 Stabilna przepustowość (wydanie `4449ed1f`)

Po wdrożeniu (18:58, restart Varnisha, pusty cache) wykonano pięć przebiegów poziomu podstawowego ze wszystkimi
scenariuszami naraz, bez restartu Varnisha między nimi. Skala 1,0 to 50 stron/s, 15 listingów API/s, 5 zamówień/s
i 50 zmian cen i stanów/s.

**Rozgrzewka i pierwsze schodki (19:00–19:30), tylko porównawczo.** Cache był zimny, `steal` wynosił 4–23%, a od 19:20
działał `sitemap-generate`. Rozgrzewka 10 min na skali 0,6: 6,10 rdzenia, wolne 7,5%, `steal` 10,2%, błędy `browse`
2,22% i listingów API 4,83%, świeżość ceny p95 15,4 s. Schodki po 3 min:

| Skala | Żądania/s | p50 / p95 / p99 wszystkich żądań | Błędy | CPU węzła | Wolne | `steal` |
|---|---|---|---|---|---|---|
| 0,4 | 68 | 60 / 717 / 1401 ms | 0,45% | 5,44 rdzenia | 10,7% | 23,5% |
| 0,5 | 85 | 38 / 497 / 1008 ms | 0,06% | 5,45 | 14,4% | 10,7% |
| 0,6 | 102 | 42 / 615 / 1200 ms | 0,37% | 6,18 | 7,3% | 7,0% |
| 0,7 | 119 | 76 / 2105 / 4256 ms | 4,24% | 6,68 | 2,2% | 7,7% |
| 0,8 | 136 | 70 / 1886 / 3594 ms | 4,62% | 6,69 | 1,6% | 3,9% |

Od skali 0,7 węzeł jest pełny (16 miejsc wyszukiwania zajętych, odmowy `no_slot`), jak na wydaniu `f71a3054`.

**Drugie schodki (19:32–19:49), cache rozgrzany, po 4 min na stopień.**

| Skala | Strony/s | Żądania/s | p50 / p95 / p99 wszystkich żądań | Błędy | CPU węzła | Wolne | `steal` |
|---|---|---|---|---|---|---|---|
| 0,2 | 10 | 34 | 20 / 191 / 356 ms | 0 | 2,17 rdzenia | 59,6% | 4,0% |
| 0,3 | 15 | 51 | 19 / 193 / 334 ms | 0 | 2,84 | 51,3% | 4,1% |
| 0,4 | 20 | 68 | 25 / 253 / 448 ms | 0 | 4,07 | 32,0% | 8,7% |
| 0,5 | 25 | 85 | 27 / 303 / 572 ms | 0 | 4,65 | 26,2% | 8,2% |

W całym przebiegu (skale 0,2–0,5 łącznie): 0 błędów, 0 odrzuconych iteracji, świeżość ceny p95 7,2 s i p99 8,1 s
(193 próby, próg 10 s i 60 s). W progach: kategoria 109 / 452 / 665 ms, wyszukiwanie 97 / 415 / 643 ms, listing API
30 / 93 / 163 ms, dodanie do koszyka 39 / 87 / 138 ms, zamówienie 95 / 187 / 258 ms, zmiana ceny 22 / 48 / 69 ms. Poza
progami: wyszukiwanie z filtrem 232 / 704 / 1131 ms (próg 200 / 500 / 1000), kategoria z filtrem p95 580 ms (próg 500),
strona produktu 131 / 311 / 473 ms (próg 80 / 250). Schodki nie rozdzielają ścieżek na stopnie.

**Przebieg 30 minut na skali 0,5 (19:52–20:22, z progami): nie przechodzi; porównawczy (`steal` 8–12%).** 25 stron/s, 7,5 listingu API/s,
2,5 zamówienia/s i 25 zmian/s utrzymane bez odrzuconych iteracji; węzeł 5,1–5,5 rdzenia, wolne 17–24% (9% w ostatnich
3 minutach, gdy działał `sitemap-generate`), `steal` 8–12%.

| Ścieżka | p50 / p95 / p99 | Błędy | Próg |
|---|---|---|---|
| kategoria | 147 / 773 / 1477 ms | 0,49% | 200 / 500 / 1000 |
| kategoria z filtrem | 227 / 871 / 1627 ms | 0,51% | 200 / 500 / 1000 |
| wyszukiwanie | 129 / 703 / 1423 ms | 0,08% | 200 / 500 / 1000 |
| wyszukiwanie z filtrem | 340 / 1265 / 2069 ms | 0,97% | 200 / 500 / 1000 |
| listing API | 40 / 147 / 289 ms | 0,35% | 200 / 500 / 1000 |
| strona produktu | 178 / 617 / 1307 ms | 0 | 80 / 250 / 500 |
| dodanie do koszyka | 56 / 144 / 229 ms | 0 | 50 / 150 / 300 |
| zamówienie | 129 / 306 / 485 ms | 0 | 150 / 500 / 1000 |
| zmiana ceny | 29 / 74 / 126 ms | 0 | – |

Świeżość ceny p95 13,9 s i p99 23,6 s (351 prób, 9 nierozstrzygniętych; próg 10 s i 60 s). 4465 zamówień, 0 odmów
zapisu. Fasety ES 92 ms na zapytanie (17 ms przy samych odczytach 22,5 strony/s). Varnish: 38% trafień, 79 186
obiektów, 1,20 z 2 GB, `n_lru_nuked` 0, kontener 1700 Mi z 3840 Mi. Błędy to odmowy `no_slot` w krótkich seriach
(początek przebiegu i minuty pracy `sitemap-generate`). Kontroli W13 po tym przebiegu nie wykonano (restart sesji
pomiarowej w jego trakcie; wynik k6 zebrano z poda).

**Przebieg 30 minut na skali 0,4 (20:25–20:55, z progami): bez błędów, dwa progi czasu przekroczone.** 20 stron/s,
6 listingów API/s, 2 zamówienia/s i 20 zmian cen i stanów/s; 3,48 rdzenia (ES 1,09; store 0,71; api 0,57; PostgreSQL
0,42; workery i inne 0,33; Varnish 0,14; k6 0,12; store-checkout 0,10), wolne 41,9%, `steal` 4,0%.

| Ścieżka | p50 / p95 / p99 | Błędy | Próg |
|---|---|---|---|
| kategoria | 91 / 362 / 558 ms | 0 | 200 / 500 / 1000 |
| kategoria z filtrem | 129 / 478 / 726 ms | 0 | 200 / 500 / 1000 |
| wyszukiwanie | 80 / 348 / 545 ms | 0 | 200 / 500 / 1000 |
| **wyszukiwanie z filtrem** | 184 / **613** / 986 ms | 0 | 200 / 500 / 1000 |
| listing API | 23 / 73 / 129 ms | 0 | 200 / 500 / 1000 |
| **strona produktu** | **97** / 238 / 392 ms | 0 | 80 / 250 / 500 |
| dodanie do koszyka | 31 / 72 / 110 ms | 0 | 50 / 150 / 300 |
| zamówienie | 72 / 151 / 228 ms | 0 | 150 / 500 / 1000 |
| zmiana ceny | 18 / 39 / 58 ms | 0 | – |

Świeżość ceny p95 7,2 s i p99 8,1 s (361 prób, 0 nierozstrzygniętych). 3595 zamówień, 0 odmów zapisu, 0 odrzuconych
iteracji. Fasety ES 55 ms na zapytanie. Varnish: 38% trafień, 72 379 obiektów, 1,41 z 2 GB, `n_lru_nuked` 0, kontener
1910 Mi z 3840 Mi, bez restartu. Werdykt k6: niezaliczony wyłącznie przez p95 wyszukiwania z filtrem (613 ms wobec 500)
i medianę strony produktu (97 ms wobec 80).

Kontrola W13 po tym przebiegu nie dała wyniku: `demo-data:verify --scoped` wyczerpał limit pamięci PHP 256 MB przy
86 605 zamówieniach scenariuszy obciążenia od ostatniej pełnej weryfikacji (#1607); w `failed` leży 35 wiadomości
`SubmitToKsef` (#1566).

**Wniosek.** Na tym serwerze wydanie `4449ed1f` utrzymuje przez 30 minut bez błędów 40% poziomu podstawowego: 20 stron/s,
6 zimnych listingów API/s, 2 zamówienia/s i 20 zmian cen i stanów/s naraz, przy 42% wolnego CPU. Przy 50% pojawiają
się odmowy `no_slot` (0,1–1% żądań katalogu, przebieg porównawczy), a czasy stron wychodzą poza progi; od 70% węzeł jest pełny. Żadna
zmierzona skala nie mieści wszystkich progów czasu: p95 wyszukiwania z filtrem przekracza 500 ms już przy samych
odczytach 22,5 strony/s (sekcja 3.1).

### 3.7 Wady znalezione w trakcie pomiarów

- **Zrywane połączenia przy dodaniu do koszyka.** Na wydaniu `f71a3054` po jednym błędzie `POST /api/cart/items`
  (`EOF`, `connection reset by peer`) w 2 z 5 przebiegów; 0 w 20 przebiegach wcześniejszych wydań. Przyczyna:
  domyślny `keepAliveTimeout` Node 5 s w `store-checkout` przy klientach trzymających połączenie 60–90 s; po #1594
  połączenia do `store-checkout` częściej stoją bezczynnie. Poprawka #1603 (120 s). Na wydaniu `4449ed1f` w pięciu przebiegach
  sekcji 3.6 nie było żadnego zerwanego połączenia (14 210 dodań do koszyka, 0 błędów sieci).
- **k6 zabity przez OOM.** Na poziomie podstawowym ok. 240 VU po co najmniej 13 MB (`DISCOVER_PRODUCTS=1200`)
  przekracza limit 3 Gi kontenera k6. Przebiegi tego raportu używają `DISCOVER_PRODUCTS=600` (ok. 9 MB na VU, plateau
  ok. 2,2 GB); #1604 pozwala podnieść limity (`MEASURE_SHOP_K6_CPU`, `MEASURE_SHOP_K6_MEMORY`), czego wymaga W12 przy
  dwukrotności poziomu podstawowego.
- **Timeouty faset** (0,17–0,4% błędów `search_filtered` przy 22,5 strony/s): usunięte przez #1600.

## 4. Metoda i ograniczenia

- `steal` węzła zmienia się w ciągu dnia od 1% do 23% i zawyża CPU kontenerów; każdy wynik podaje `steal` swojego
  okna, a porównania przed i po dotyczą tylko przebiegów o zbliżonym `steal`. Powyżej 8% przebieg jest tylko
  porównawczy (dotyczy przebiegów „odczyty + zamówienia” i „odczyty + zapisy” z sekcji 3.4 oraz rozgrzewki, pierwszych
  schodków i przebiegu na skali 0,5 z sekcji 3.6; przebieg na skali 0,4 miał `steal` 4,0%).
- Każdy przebieg ma własne ziarno (`RUN_SEED`), a pary przed i po to samo ziarno; Varnish nie jest restartowany między
  przebiegami zestawu.
- Zamówienia modelu k6 zostają nieopłacone i są anulowane po 30–35 minutach, więc krótki przebieg niesie ogon anulowań
  poprzedniego. CronJob `sitemap-generate` (co godzinę o :20, ok. 3 min) czyta ok. 13 GB z PostgreSQL.
- Przebiegi z sekcji 3.3–3.5 są pojedyncze. Reguła „trzy przebiegi, środkowy jest wynikiem” dotyczy przebiegów
  akceptacyjnych, których nie wykonano, bo pojedynczy przebieg poziomu podstawowego nie przechodzi.
- CPU usług pochodzi z cAdvisora (różnica liczników w oknie obciążenia bez rozbiegu), tryby CPU węzła z `/proc/stat`,
  czasy ES z grup statystyk wyszukiwań, zapytania SQL z `pg_stat_statements` zerowanego przed przebiegiem.

## 5. Stan wymagań

| Wymaganie | Stan na worf.pl (wydanie `4449ed1f`) |
|---|---|
| W9, W10, W11 | niespełnione na obu poziomach; utrzymane bez błędów 40% poziomu podstawowego (sekcja 3.6). Same zapisy 50/s przechodzą (sekcja 3.4) |
| W1 | niespełnione pod obciążeniem: wyszukiwanie z filtrem p95 613 ms przy 40% poziomu podstawowego i 522 ms przy samych odczytach 22,5 strony/s (próg 500). Kategoria, kategoria z filtrem, wyszukiwanie i listing API w progach przy 40% |
| W3 | mediana strony produktu 97 ms przy 40% poziomu podstawowego (próg 80); 78 / 128 / 167 ms przy samych odczytach 22,5 strony/s |
| W5, W6 | w progach przy 40% poziomu podstawowego; dodanie do koszyka poza progiem mediany przy 50% (56 ms) |
| W16 | p95 7,2 s i p99 8,1 s przy 40%; p95 13,9 s przy 50%; p95 20,5 s przy pełnym węźle |
| W15 | bez pomiaru profilu `nominal` na tym wydaniu; poziom podstawowy zajmuje cały węzeł; `steal` 1–23% w ciągu dnia |
| W13 | bez wyniku: weryfikator wyczerpuje pamięć (#1607); na danych serwera otwarte #1566 i #1567 |
| W12, W14 | bez przebiegu |
| W2, W4, W7, W8, W17–W20 | bez pomiaru w tej sesji; ostatnie wyniki w `docs/features/performance-program/plan.md` i wcześniejszych raportach |

## 6. Otwarte pozycje epiku

Epik zostaje otwarty z wymaganiami bez zmian. Pozycje poniżej czekają na decyzję właściciela o kierunku; żadna nie jest
rozpoczęta.

| Pozycja | Stan | Co wiadomo z pomiarów |
|---|---|---|
| Odczyty katalogu: chybienia cache stron i API | bez decyzji | 46% odsłon renderuje się w sklepie; strony wyszukiwania (TTL 30 s) to jedna trzecia bajtów pobieranych z backendu; trafienia stron z filtrem 1–14%. Zmiana TTL albo sposobu unieważniania dotyka świeżości (W16) i wymaga decyzji właściciela |
| Projekt cache listingów i wyszukiwania | wstrzymany decyzją właściciela (2026-12-21) | zmiana architektury; potencjał niezmierzony |
| Fasety Elasticsearch | dwa szkice zapytań poza repozytorium, bez pomiaru | fasety to 59% czasu ES w odczytach (76 ms na zapytanie, 223–239 ms przy pełnym węźle). Rozdzielenie faset cen blokuje reguła jednego wyszukiwania (#1581): osobna pozycja `_msearch` liczy frazę drugi raz przy zimnym cache |
| P10: mniej unieważnień listingów | odłożone decyzją właściciela | udział trafień nie spada przy 50 zapisach/s (sekcja 3.5) |
| Zbędne zapytania ścieżki zapisu | niezaczęte | szacunek 0,1–0,2 rdzenia przy 50 zapisach/s (sekcja 3.5), bez pomiaru |
| Przebiegi akceptacyjne, W12, W14 | niewykonane | pojedynczy przebieg poziomu podstawowego nie przechodzi |
| W13 | #1607 (weryfikator bez pamięci), #1566, #1567 (dane serwera) | niezależne od wydajności |
| Niestabilne testy | #1573, #1578 | zgłoszone w trakcie sesji |
| Zamówienia modelu k6 zostają nieopłacone | niezaczęte | ogon anulowań po 30–35 min obciąża następny przebieg |

Obserwacje przy pełnym węźle bez osobnej diagnozy: aktualizacje `OFFLINE_CLIENT_SESSION` Keycloaka po ok. 207 ms
i błędy odczytu z Redisa w API.
