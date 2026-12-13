# SEARCH-COMPLETENESS: pomiar na 10 mln produktów (2026-12-13)

Pomiar epiku #1213 (filtry i fasety marki i parametrów, osobne żądanie faset, podpowiedzi, literówki, produkty podobne)
na indeksie w wersji 6. Porównanie z kodem `develop` na tych samych danych, maszynie i limitach, tą samą metodą co
`docs/reports/es-index-2026-12-12.md` („Wstępny baseline”). Szczebel 2 skilla `perf` dla listingów (API bez Varnisha),
dla podpowiedzi także ścieżka sklepu przez Varnish.

## Środowisko

- Lokalny Mac: Apple M4 Max, 16 rdzeni, 128 GB RAM, Docker Desktop. Elasticsearch 9.6.0.
- Host był obciążony: działało ok. 120 kontenerów stosów innych sesji (`shop`, `totp`, `invpanel`, `invret`, `aic3`
  i inne). Czasy są więc tylko porównawcze. Gałąź i `develop` mierzono w tych samych warunkach, tego samego dnia,
  a rozrzut powtórzeń podano przy wynikach. Pomiar akceptacyjny na hoście bez innych stosów wymaga okna uzgodnionego
  z właścicielem.
- ES z limitami serwera z raportu ES-INDEX: sterta 1 GB, limit 2 GiB bez swapu, 8 CPU
  (`COMPOSE_FILE=compose.yaml:docs/reports/es-index-2026-12-12/measure.override.yaml`). Pozostałe usługi stosu `esidx`
  z ustawieniami compose, sklep w trybie `dev`.
- Rewizje: gałąź `epic/search-completeness` `54dad85df`, porównanie z kodem API `develop` `cbd11df78` (podmienionym
  na czas pomiaru w `apps/api/src` i `apps/api/config`, ten sam indeks).

## Dane

Dane z raportu ES-INDEX, bez ponownego generowania: indeks `products_20261212170504955_63e614`, wersja dokumentu 6,
`definition_hash` zgodny z kodem (`catalog:search-index:setup` bez ostrzeżenia), 10 000 191 dokumentów, 14 segmentów,
bez ręcznego scalania. Lista parametrów filtrowalnych: 343 nazwy (wszystkie parametry typów danych demo, tak jak
zapisuje ją generator).

## Metoda

- Listing tak, jak czyta go sklep: lista (`GET /api/v1/products?…&perPage=24`) i fasety (`GET /api/v1/product-facets?…`)
  równocześnie, przez port API, bez Varnisha. W `develop` jedno żądanie listy z fasetami. Przed każdym listingiem
  `_cache/clear?request=true`, potem żądanie zimne i ciepłe (`load/baseline.py run --mode single`). CPU ES to różnica
  `usage_usec` z `cpu.stat` kontenera dla całej pary zimne + ciepłe. Pełny czas listingu to dłuższe z dwóch równoległych
  żądań. 5 przebiegów, w tabeli mediana przebiegów 2–5 (pierwszy po restarcie ES ma zimny dysk) i zakres.
- Podział kosztu faset: slowlog indeksu (próg 0 ms) na czas jednego żądania zimnego, poza przebiegami pomiarowymi.
- Podpowiedzi: 300 przedrostków (1–7 liter jednego słowa albo słowo i początek drugiego) losowanych (ziarno 1213)
  ze słów nazw produktów 40 kategorii. Przez API bez Varnisha (300) i przez trasę sklepu `/api/search-suggestions`
  (sklep, Varnish, API; 150 innych przedrostków, pierwsze żądanie chybia Varnisha, drugie trafia).
- Literówki: 12 fraz z sekcji L raportu ES-INDEX, lista i fasety. Produkty podobne: pierwszy produkt 40 losowych
  kategorii.
- Przepustowość: mieszanka 400 listingów API z `baseline.py urls` (ziarno 1213: działy i ich głębokie strony, liście,
  frazy, filtry opcji, ceny i dostępności, sortowanie). Model otwarty (`--mode open`) o stałym tempie 10, 20 i 40
  listingów/s, każdy listing raz, bez Varnisha, request cache wyczyszczony przed przebiegiem. Gałąź: lista i fasety
  każdego listingu (fasety bez strony, `perPage` i sortu, jak klucz Varnisha), `develop`: sama lista.

## Wyniki

### Listingi bez nowych filtrów (profil ES-INDEX)

| Listing | `develop` zimny ms | `develop` ciepły ms | `develop` CPU ES ms | gałąź: lista zimna ms | gałąź: fasety zimne ms | gałąź: pełny zimny ms (zakres) | gałąź: pełny ciepły ms | gałąź: CPU ES ms |
|---|---|---|---|---|---|---|---|---|
| cały katalog | 244,9 | 31,9 | 645 | 31,7 | 466,4 | 466,4 (462–490) | 30,8 | 1189 |
| kategoria 2,0 mln | 59,1 | 12,9 | 161 | 13,8 | 106,8 | 106,8 (105–114) | 13,7 | 355 |
| kategoria 685 tys. | 28,5 | 21,2 | 115 | 22,9 | 44,5 | 44,5 (43–46) | 22,3 | 254 |
| kategoria 101 tys. | 14,1 | 11,8 | 49 | 13,5 | 16,6 | 16,6 (16–33) | 13,3 | 121 |
| fraza `kurtka` | 23,9 | 13,8 | 96 | 17,1 | 48,2 | 48,2 (47–96) | 15,3 | 193 |

Fasety ciepłe (request cache ES): 7–11 ms. Lista ciepła jak w `develop`.

**Regresja pełnego czasu zimnego listingu.** Cały katalog 245 → 466 ms (+90%), kategoria 2,0 mln 59 → 107 ms (+81%),
kategoria 685 tys. 29 → 45 ms (+56%), kategoria 101 tys. 14 → 17 ms (+18%), fraza 24 → 48 ms (+102%). CPU ES na
zimny listing rośnie 1,8–2,5 raza. Pełny czas ciepły się nie zmienia. Sama lista zimna jest szybsza niż w `develop`
(cały katalog 245 → 32 ms), bo nie liczy już faset.

Przyczyna: wyszukiwanie faset marki i parametrów, nowa funkcja. Slowlog jednego zimnego żądania faset: cały katalog
to wyszukiwanie tokenów 243 ms (Z2 w ES-INDEX 235 ms, bez zmian) i równoległe wyszukiwanie marek i parametrów 462 ms.
Kategoria 2,0 mln: tokeny 51 ms (ES-INDEX 50 ms), marki i parametry 99 ms. Oba wyszukiwania idą jednym `_msearch`,
więc czas żądania to dłuższe z nich.

Wariant odrzucony, sprawdzony zmianą jednego czynnika: marki i parametry jako agregacje wewnątrz wyszukiwania tokenów
(jedna grupa zamiast dwóch). Zimne fasety całego katalogu 951–1288 ms, kategorii 2,0 mln 204–212 ms, czyli dwa razy
wolniej niż przyjęte osobne wyszukiwanie.

### Nowe filtry (kategoria 2,0 mln)

| Listing | Lista zimna ms | Fasety zimne ms | Pełny zimny ms (zakres) | Pełny ciepły ms | CPU ES ms |
|---|---|---|---|---|---|
| marka Valladar | 14,1 | 43,7 | 43,7 (43–44) | 13,1 | 181 |
| parametr `Materiał: poliamid` | 13,2 | 193,3 | 193,3 (190–195) | 11,6 | 323 |
| marka i parametr | 11,8 | 17,1 | 17,1 (16–18) | 10,6 | 87 |

Przy wybranym parametrze najdroższe jest wyszukiwanie wartości tej samej nazwy bez jej filtra (190 ms w slowlogu).

### Podpowiedzi (budżet D5: p50 30, p95 100, p99 200 ms)

| Ścieżka | n | p50 ms | p95 ms | p99 ms | max ms |
|---|---|---|---|---|---|
| API bez Varnisha, pierwsze żądanie | 300 | 14 | 26 | 33 | 65 |
| API bez Varnisha, powtórzone | 300 | 13 | 22 | 29 | 319 |
| sklep i Varnish, chybienie | 150 | 20 | 30 | 42 | 372 |
| sklep i Varnish, trafienie | 150 | 8 | 11 | 13 | 13 |

Budżet D5 spełniony na obu ścieżkach w tych warunkach. Pojedyncze maksima 0,3–0,4 s są poza p99.

### Literówki, produkty podobne

| Ścieżka | n | zimne p50 / p95 / max ms | ciepłe p50 / p95 ms |
|---|---|---|---|
| literówki: lista | 12 | 55 / 97 / 110 | 24 / 30 |
| literówki: fasety | 12 | 45 / 64 / 118 | 13 / 14 |
| produkty podobne | 40 | 18 / 53 / 79 | 11 / 15 |

### Przepustowość pod obciążeniem (zimne listingi, bez Varnisha)

| Tempo | `develop`: CPU ES (rdzenie) | `develop`: lista p50 / p95 / p99 ms | gałąź: CPU ES (rdzenie) | gałąź: lista p50 / p95 / p99 ms | gałąź: fasety p50 / p95 / p99 ms |
|---|---|---|---|---|---|
| 10 listingów/s | 0,73 | 42 / 165 / 187 | 0,98 | 39 / 168 / 218 | 12 / 94 / 395 |
| 20 listingów/s | 1,47 | 47 / 174 / 249 | 1,72 | 35 / 169 / 196 | 12 / 87 / 304 |
| 40 listingów/s | 2,95 | 56 / 196 / 662 | 3,64 | 61 / 249 / 1209 | 19 / 193 / 1095 |

Przy 40 listingach/s `develop` obsłużył wszystkie 400, gałąź 396 (4 próbki ponad 100 ms opóźnienia generatora
albo błąd). CPU ES na zimny listing tej mieszanki: 74 ms w `develop`, 91 ms na gałęzi (+23%). Przy limicie 8 CPU
oznacza to ok. 19% mniej zimnych listingów na sekundę, zanim ES się nasyci. Mieszanka ma mniej dużych listingów niż
profil ES-INDEX, dlatego wzrost jest mniejszy niż w tabeli listingów.

### Skuteczność cache

- W mieszance 400 listingów jest 198 różnych kluczy faset: strona i sortowanie nie wchodzą do klucza, więc Varnish
  może podać z cache ok. połowę żądań faset, które jako lista są chybieniami (każda lista ma inny adres). Zmierzone
  tempa to więc górne ograniczenie kosztu.
- Podpowiedzi przez Varnish: 150 chybień i 150 trafień w przebiegu, liczniki `MAIN.cache_hit` 302 i `MAIN.cache_miss` 301
  po pomiarze (od restartu Varnisha, z próbą ręczną). Trafienie skraca p50 z 20 do 8 ms.
- Ruchu ze stron sklepu z realnym udziałem trafień nie mierzono: sklep działał w trybie `dev`, a pomiar całej ścieżki
  (szczebel 3, `make -C infra/k8s load` albo `perf-server`) wymaga hosta bez innych stosów.

## Wnioski

- Listingi bez nowych filtrów: lista bez regresji (zimna szybsza, ciepła jak w `develop`). Pełny czas zimnego listingu
  rośnie o 18–102% (cały katalog do 466 ms), a CPU ES na zimny listing 1,8–2,5 raza. Przyczyna to fasety marki
  i parametrów (nowa funkcja). Koszt tokenów jest bez zmian. D1 dopuszcza uzasadniony wzrost kosztu zimnych faset;
  regresję podaje się tu wprost.
- Nowe ścieżki mieszczą się w czasie podpowiedzi D5. Najdroższy zmierzony zimny przypadek nowej funkcji to filtr
  parametru w dużej kategorii (193 ms faset).
- Tańsze warianty bez zmiany mappingu, do decyzji właściciela: fasety marki i parametrów dopiero od kategorii albo
  frazy (fasety całego katalogu kosztowałyby wtedy tyle co tokeny, 243 ms w slowlogu), albo przybliżone liczności (`sampler`). Oba zmieniają działanie,
  więc nie zostały wprowadzone.

## Polecenia

Skrypty pomocnicze leżały poza repo (`/tmp`) i składały wyłącznie wywołania istniejących narzędzi: `baseline.py`,
API Elasticsearcha i `cpu.stat`.

```sh
# limity pomiarowe ES
COMPOSE_FILE=compose.yaml:docs/reports/es-index-2026-12-12/measure.override.yaml docker compose up -d elasticsearch

# listing: czyszczenie request cache, lista i fasety równocześnie, zimne i ciepłe
POST /products-published/_cache/clear?request=true
python3 load/baseline.py run <listingi.json> <lista.jsonl> --mode single --kinds p_<listing> &
python3 load/baseline.py run <listingi.json> <fasety.jsonl> --mode single --kinds f_<listing> &
docker exec <es> cat /sys/fs/cgroup/cpu.stat   # usage_usec przed i po

# podział kosztu faset (poza przebiegami)
PUT /<indeks>/_settings {"index.search.slowlog.threshold.query.trace": "0ms"}   # na czas jednego żądania, potem null

# podpowiedzi, literówki, produkty podobne
python3 load/baseline.py run <adresy.json> <wynik.jsonl> --mode single && python3 load/baseline.py report <wynik.jsonl>

# przepustowość
python3 load/baseline.py urls http://localhost:<api> http://localhost:<sklep> <mieszanka.json> --listings 400 --products 0 --seed 1213
python3 load/baseline.py run <lista-i-fasety.json> <wynik.jsonl> --mode open --rate <2 × tempo> --duration <400 / tempo>
```
