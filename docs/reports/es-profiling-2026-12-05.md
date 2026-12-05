# Profilowanie Elasticsearcha sklepu, 2026-12-05

Rewizja: kod wyszukiwania `9232782c` (wdrożony na worf.pl), równy w `apps/api/src/Catalog/Infrastructure/Search`
gałęzi `develop` `86fe32af`. Raport nie powtarza `es-listing-optimizations-2026-12-03.md`
i `es-listing-stage-2-2026-12-03.md` (koszt grupy tokenów całego katalogu, `total` w grupie faset, strona bez request
cache, remis `id_hi`/`id_lo`, 1 shard, `eager_global_ordinals`).

## Wnioski

- Na worf.pl ES jest nasycony od pierwszego kroku scenariusza capacity (2,5–2,7 rdzenia), a czas zapytań na serwerze
  (p50 faset działu 650–850 ms) to głównie kolejka: te same zapytania lokalnie trwają 20–50 ms.
- CPU idzie w agregacje faset i top-1 ceny (47% sumy `took` slowlogu), strony (24%, w tym głębokie 9,5%) i frazy
  (28%). Fasety kategorii są liczone od nowa średnio 16 razy w 15 minut, bo każda zmiana w odświeżeniu co 5 s
  unieważnia request cache. Pojemność request cache nie jest problemem (0 wyrzuceń).
- Gotowa zmiana bez wpływu na funkcje: podział listingu z frazą na stronę i fasety, lokalnie −45…−49% CPU częstych
  fraz i −25…−30% fraz z filtrami, ok. 8% CPU ES w mieszance worf.
- Największa pula (do 31%) wymaga decyzji: cache faset w aplikacji z TTL Varnisha albo inny kompromis z W16.
  Głębokie strony (do 9,5%) zależą od założenia scenariusza albo limitu stron.
- Hipotezy H1–H4 potwierdzone (H3 i H4 pośrednio). Mapping, analizatory, `doc_values`, segmenty i `refresh` nie są
  źródłem kosztu CPU zapytań sklepu.

## Środowiska i indeksy

| | Lokalnie (`perf-server`) | worf.pl |
|---|---|---|
| Dane | profil `server`, 9 800 130 opublikowanych + 200 061 szkiców | profil `server` |
| Indeks | `products_20261204092150068_b36a05` | `products_20261205084749416_905a00` |
| `_meta` | `definition_hash` `86ed0c42…c9a0bc`, `document_version` 2 | ta sama rewizja kodu |
| ES | 9.4.0, 1 shard, sterta 2 GB, kontener 8 GB / 16 rdzeni | 9.4.0, 1 shard, sterta 2 GiB, limit 8 GiB, żądanie CPU 1300m |
| Segmenty | 28, 27 830 usuniętych, 10,6 GB, 40 077 072 dokumenty Lucene (z `nested`) | – |
| `refresh_interval` | 5 s | 5 s |

Lokalny host był w czasie pomiarów obciążony innymi stosami (ok. 190 kontenerów, load 7–12), więc lokalne liczby są
**porównawcze**: porównuję tylko warianty mierzone w jednym przebiegu, naprzemiennie, z rozrzutem powtórzeń.
Bezwzględne CPU tego samego zapytania różni się między przebiegami o ±20%.

## Metoda

- **Zapytania:** 41 listingów odwzorowujących klasy mieszanki k6 (`load/lib/flows.js`, `load/lib/mix.js`): strona
  główna (bez kategorii), dział, środek i liść drzewa, strony 2–5 i głębokie, sorty, filtry (opcja, kilka wartości, dwie
  osie, cena, dostępne, cena z opcją), frazy częste (`rower`, `buty`), średnia, rzadka, dwa słowa, z literówką, bez
  trafień, z filtrami i sortem. Treść każdego `_msearch` zbudowana kodem API (`ProductSearchQuery::multiSearch` plus
  nagłówek z `ElasticsearchProductSearch::multiSearch`), bez ręcznego pisania zapytań; dla fraz także drugie `_msearch`
  ścieżki literówek.
- **CPU:** zużycie cgroup kontenera ES (`cpu.stat` `usage_usec`) przed i po N wykonaniach, `request_cache=false`, po
  rozgrzaniu. `took` nie mierzy kosztu: ES 9 przeszukuje segmenty równolegle, więc `took` to ok. 0,4× CPU. Wywołanie
  `curl` w kontenerze kosztuje ok. 15 ms CPU (zapytanie bez trafień), wliczone w liczby poniżej.
- **Profil:** Profile API każdej części `_msearch`, Hot Threads pod obciążeniem (3 zrzuty), `_disk_usage`,
  `_nodes/stats`, `_segments`, lokalny slowlog.
- **Benchmarki bez profilera:** `_msearch` listingów w 4 wątkach, mieszanka ruchu albo równa, z czyszczeniem request
  cache co 0, 5 i 1 s (symulacja odświeżeń z zapisem), CPU ES na listing.
- **worf.pl:** slowlog indeksu produktów (`make -C infra/k8s search-slowlog ON=1`, próg 20 ms) w czasie przebiegu
  capacity sesji PERF (`load/shop.js`, kroki 0,25/0,25/0,5/0,75/1 po 180 s), wpisy z Loki; metryki ES z Grafana Cloud.
  Bez własnego ruchu, bez czyszczenia cache, bez zapytań wprost do ES serwera.

## Koszt listingów (lokalnie, zimny request cache)

CPU ES na cały listing (`_msearch`: strona, grupy faset, dwa top-1 ceny; fraza: jedno wyszukiwanie), ms:

| Listing | CPU | Listing | CPU |
|---|---|---|---|
| strona główna, s. 1 | 620 | fraza częsta `rower` | 323 |
| strona główna, s. 200 | 751 | fraza częsta `buty` | 408 |
| strona główna + kolor | 829 | fraza średnia `kurtka` | 76 |
| strona główna + cena | 1552 | fraza rzadka `plecak` | 17 |
| strona główna + cena + rozmiar | 1035 | `buty` + kolor | 410 |
| dział, s. 1 | 141 | `buty` + cena | 417 |
| dział, s. 150 | 199 | `buty` + cena + rozmiar | 251 |
| dział + cena | 392 | środek drzewa / liść, s. 1 | 58 / 31 |

Najczęstsze zapytania worf.pl (te same kategorie istnieją lokalnie, ten sam generator) odtworzone lokalnie: dział
s. 1 to strona 21–40 ms `took` (39–148 ms CPU), grupa faset 31–53 ms `took` (88–185 ms CPU), top-1 ceny 2–22 ms `took`.

## Gdzie idzie CPU

- **Grupa faset tokenów całego katalogu** (strona główna): 225–241 ms `took`, ok. 547 ms CPU; strona po nazwie 41–47 ms
  `took` (57 ms CPU); top-1 ceny 3–9 ms. Fasety działu: 46 ms `took`, 120 ms CPU.
- **Grupa `nested` z ceną** (filtr ceny bez kategorii): 1512 ms CPU, z czego agregacja `axes` ok. 520 ms (34%),
  `categories` ok. 70 ms. To najdroższe pojedyncze wyszukiwanie korpusu.
- **Fraza bez filtrów** (`buty`, 408 ms CPU): agregacje ok. 180 ms (tokeny g0 ok. 125, `prices` ok. 42), liczenie
  `total` z ocenianiem (scoring) wszystkich 1,4 mln trafień ok. 138 ms, strona bez agregacji i bez `total` 89 ms.
  Komentarz w kodzie zakłada, że agregacje i tak odwiedzają każde trafienie; profil pokazuje, że osobnym kosztem jest
  ocenianie każdego trafienia, którego wyszukiwanie z `size: 0` w trybie filtra nie płaci.
- **Hot Threads pod obciążeniem:** wątki `search` 40–87% CPU; ramki: zbieranie agregacji (`MultiBucketCollector`,
  `BucketsAggregator`, `GlobalOrdinals`) ok. 30 z próbek, ocenianie (`ConjunctionBulkScorer`, `Disjunction*`,
  `TopFieldCollector`) ok. 20. GC, merge i refresh nie pojawiają się w gorących wątkach.

## worf.pl

Przebieg diagnostyczny sesji PERF 14:08:56–ok. 14:27 (czas polski), scenariusz capacity `load/shop.js` (`testid`
`perf-measure-20261205130834-shop`), rewizja `9232782c`, limit pamięci ES 8 GiB. Slowlog włączony od 14:08:22,
wyłączony o 14:27:35. Wyniki k6 tego przebiegu przepadły po stronie sesji PERF (reset aplikacji o 14:17); ruch na
serwerze przeszedł cały.

### Metryki ES (Grafana Cloud, okna 3 min)

| Krok | CPU ES (rdzenie) | Zapytania shardu/s | Czas zapytania (ms) | CPU na zapytanie (ms) | Wyrzucenia query cache/s | Request cache (MB) | Indeksowanie (dok./s) |
|---|---|---|---|---|---|---|---|
| przed | 0,03 | 0,3 | – | – | 0,3 | 0,1 | 0 |
| 0,25 (rozgrzewka) | 2,50 | 47,3 | 127 | 52,8 | 7,9 | 0,1 | 0,16 |
| 0,25 | 2,50 | 44,9 | 150 | 55,7 | 9,0 | 0,3 | 0,72 |
| 0,5 | 2,67 | 57,1 | 130 | 46,9 | 15,8 | 0,2 | 0,37 |
| 0,75 | 2,60 | 61,4 | 130 | 42,4 | 19,2 | 0,5 | 0,17 |
| 1,0 | 2,48 | 66,8 | 116 | 37,2 | 18,8 | 0,6 | 0,14 |

- ES jest nasycony od pierwszego kroku: CPU stoi na 2,5–2,7 rdzenia, a liczba zapytań rośnie tylko z 45 do 67/s
  (sesja PERF: węzeł 97–98% od kroku 0,25). Wzrost zapytań przy stałym CPU to głównie trafienia request cache
  (ten sam listing częściej w tym samym oknie odświeżenia), stąd spadek CPU na zapytanie z 56 do 37 ms.
- Query cache stale ok. 213 MB (pełny), wyrzucenia rosną z ruchem do 19/s; request cache 0,1–0,6 MB, 0 wyrzuceń.

### Slowlog (próg 20 ms, faza query, 30 420 wpisów, suma `took` 6333 s)

| Klasa | Wpisy | Udział `took` | p50 (ms) | p95 (ms) | Wykonań na unikalną treść |
|---|---|---|---|---|---|
| fasety tokenów kategorii (bez filtrów) | 5582 | 26,6% | 178 | 1038 | 15,7 |
| strona kategorii (s. 1–5) | 4561 | 11,8% | 110 | 500 | 2,9 |
| fraza + warunki wariantu, bez kategorii | 1793 | 11,5% | 258 | 1296 | 1,1 |
| głęboka strona kategorii (od s. 20) | 653 | 8,0% | 642 | 1748 | 1,0 |
| fasety `nested` wariantów, kategoria + filtr | 1898 | 7,7% | 118 | 1015 | 1,2 |
| fraza bez kategorii | 1284 | 7,0% | 189 | 1249 | 1,7 |
| top-1 ceny kategorii | 5799 | 6,5% | 46 | 202 | 16,8 |
| fasety kategorii + `nested`, kategoria + filtr | 600 | 4,4% | 239 | 1585 | 1,4 |
| strona kategorii z filtrem | 1582 | 3,0% | 77 | 375 | 1,1 |
| pozostałe frazy (z kategorią, ścieżka literówek) | 5212 | 9,0% | 43–81 | 210–753 | 1,0 |
| pozostałe | 1456 | 4,1% | – | – | – |

- Razem: fasety i top-1 ceny 47%, strony 24%, frazy 28% (w krokach 0,5–1,0 fasety i top-1 50–54%, frazy 21–26%).
  Faza fetch to 262 s (4% sumy), bez znaczenia.
- **`took` na worf to głównie czekanie.** Te same zapytania lokalnie (te same kategorie, ten sam generator): fasety
  działu 31–53 ms `took`, strona 21–40 ms. Na worf p50 faset tych działów 650–846 ms, strony 253–329 ms, a minimum
  20–103 ms, czyli tyle co lokalnie. Koszt zapytania jest podobny; opóźnienie na serwerze to kolejka do nasyconego CPU.
  Udziały `took` są więc przybliżeniem udziałów CPU (kolejka wydłuża wszystkie klasy).
- **Powtórne liczenie tych samych faset:** każda grupa faset kategorii bez filtrów (jedna treść dla wszystkich stron
  i sortów kategorii) była liczona średnio 15,7 razy w 15 minut, top-1 ceny 16,8 razy. Odstęp między kolejnymi
  obliczeniami tej samej treści: p10 5,5 s, p50 24,6 s, p90 91 s; tylko 9% poniżej 5 s i 3% poniżej 1 s (czekanie na
  równoległe obliczenie tego samego klucza jest więc rzadkie). Indeksowanie 0,14–0,72 dok./s oznacza zmianę
  w praktycznie każdym 5-sekundowym odświeżeniu, a każda zmiana unieważnia cały request cache shardu: wpis faset żyje
  najwyżej ok. 5 s, a ta sama kategoria wraca średnio co ok. 25 s.

## Cache i odświeżanie

- **Request cache:** domyślnie 1% sterty (ok. 20 MB). Na worf zajmuje 0,3–7 MB przy 0 wyrzuceń: nie brakuje mu
  pojemności, wpisy giną przez unieważnienie. Klucz zawiera wersję czytnika shardu, więc każde odświeżenie, które
  niesie choć jedną zmianę dokumentu, unieważnia cały cache indeksu (1 shard: każdy zapis dotyczy wszystkich kategorii).
- **Ile kosztuje unieważnianie (lokalnie, 28 listingów kategorii, 4 wątki):** bez czyszczenia 54 ms CPU na listing,
  czyszczenie co 5 s 62–68 ms, co 1 s 114–120 ms. Przy ruchu k6 część faset trafia w cache tylko dzięki temu, że ten
  sam listing wraca w ciągu kilku sekund.
- **Query cache:** domyślnie 10 000 wpisów i 10% sterty (ok. 204 MB). Na worf ok. 212 MB i 5–31 wyrzuceń/s, czyli
  pełny. `TermQuery` (tokeny, `status`, kategoria) i tak nie jest cache'owane, więc pełny cache dotyczy głównie
  zakresów i warunków `bool`; trafień i chybień nie da się ocenić, bo Grafana nie dostaje tych metryk (luka niżej).
- **`refresh_interval` 5 s:** w gorących wątkach refresh i merge nie mają znaczenia. Dłuższy interwał zmniejszyłby
  liczbę unieważnień, ale ogranicza go W16 (zmiana ceny widoczna w p95 ≤ 10 s); interwał wchodzi w ten budżet w całości.

## Indeks (10 mln produktów)

- `_disk_usage` (10,5 GB): `_source` 4,99 GB, pola przechowywane 4,9 GB, indeks odwrócony 3 GB, doc values 2 GB,
  punkty 424 MB. Największe pola: `name.ng` 1,09 GB (n-gramy tylko dla wyszukiwania w panelu), `id` 646 MB, `_id`
  453 MB, `slug` 345 MB, `short_description` i `.folded` po 285 MB, `_recovery_source` 273 MB; tokeny faset: `facets`
  236 MB, `buy_facets` 207 MB, `pair_any` 187 MB, `pair_buy` 173 MB; sort: `name_order` 235 MB, `name.sort` 191 MB.
- Rozmiar wpływa na dysk i page cache, nie na CPU listingu: profil nie pokazuje kosztu odczytu `_source` ani
  `name.ng` na ścieżkach sklepu. Mapping (`keyword` dla tokenów, `nested` tylko dla ceny z opcją, sortowanie indeksu
  po `sort_path`, 1 shard) jest zgodny z tym, co mierzy profil; nie znalazłem typu ani analizatora, który kosztowałby
  CPU zapytań sklepu bez powodu.
- 28 segmentów i 0,3% usuniętych dokumentów: równoległe przeszukiwanie segmentów nie zmienia CPU (4731 wobec 4735 ms
  na zestawie z wyłączoną równoległością), wpływa tylko na `took`.

## Hipotezy zlecenia

- **H1, api_listing: 1,13 rdzenia przy 65,8 zapytań/s, ok. 17 ms CPU na zapytanie: potwierdzona.** Lokalnie listing
  kategorii (strona, fasety, dwa top-1, czyli 4 wyszukiwania) kosztuje 62–68 ms CPU przy unieważnianiu request cache co
  5 s, czyli 16–17 ms na wyszukiwanie. Zimny listing działu to ok. 35 ms na wyszukiwanie (141 ms na 4). Koszt na
  zapytanie zależy więc głównie od tego, ile faset trafia w cache między odświeżeniami.
- **H2, ruch mieszany 0,25: 2,76 rdzenia przy 52,5 zapytań/s, ok. 53 ms: potwierdzona.** Dziś 2,50 rdzenia przy
  45–47 zapytaniach/s, 53–56 ms. Różnicę wobec H1 robią frazy (zimne 250–410 ms CPU na częstych frazach), głębokie
  strony i grupy `nested` z filtrem; listingi kategorii bez filtrów są tanie, dopóki ich fasety trafiają w cache.
- **H3, query cache pełny, ok. 23 wyrzuceń/s: potwierdzona jako obserwacja.** 213 MB (limit 10% sterty), 8–19
  wyrzuceń/s. Wpływu na CPU nie da się ocenić: Grafana nie dostaje trafień ani chybień, a najczęstsze warunki
  (`term` na tokenach, kategorii, `status`) i tak nie trafiają do query cache. Nie widzę podstaw do zmiany jego
  rozmiaru bez tych metryk.
- **H4, zapisy i odświeżanie co 5 s unieważniają request cache faset: potwierdzona pośrednio.** Request cache jest
  mały i bez wyrzuceń, a ta sama grupa faset jest liczona średnio 15,7 razy w 15 minut, w odstępach rzadko krótszych
  niż 5 s; indeksowanie 0,14–0,72 dok./s daje zmianę w niemal każdym odświeżeniu. Uściślenie: zmiana stanu reindeksuje
  produkt tylko wtedy, gdy zmienia to, czy da się go kupić (`RefreshProductOnStockLevelChange`), więc nie każde
  zamówienie; źródeł zapisów scenariusza (zamówienia, zmiany cen i przyjęcia w panelu, sondy świeżości) nie
  rozdzielałem. Dla wniosku to bez znaczenia: wystarczy jedna zmiana na 5 s (0,2 dok./s), a W16 i scenariusz zapisów
  zakładają ich znacznie więcej.

## Propozycje według szacowanego zysku CPU

Zysk podaję jako część sumy `took` ze slowlogu worf (przybliżenie udziału CPU, patrz wyżej) pomnożoną przez zmianę
CPU zmierzoną lokalnie.

### 1. Fasety kategorii liczone od nowa po każdym odświeżeniu: do ok. 31%, decyzja właściciela

- **Dowód:** fasety tokenów kategorii (26,6%) i top-1 ceny (6,5%) to te same treści liczone 15,7 i 16,8 razy; gdyby
  każda była liczona raz na kwadrans, odpadłoby 26,6% × (1 − 1/15,7) + 6,5% × (1 − 1/16,8) ≈ 31%. To górna granica
  dla tego scenariusza (k6 losuje kategorie z drzewa; prawdziwy ruch może mieć inny rozkład).
- **Dlaczego nie da się tego zrobić w ES:** request cache unieważnia każde odświeżenie ze zmianą, a przy jednym shardzie
  każda zmiana dotyczy wszystkich kategorii. Dłuższy `refresh_interval` zjada budżet W16 (zmiana ceny widoczna w p95
  ≤ 10 s; interwał wchodzi w niego w całości razem z kolejką indeksowania), więc 10 s go łamie, a 6–8 s daje niewiele.
- **Możliwa zmiana:** cache wyników grup faset i top-1 w aplikacji (Redis jest w stosie) z czasem życia nie dłuższym
  niż TTL Varnisha dla list (60 s), z kluczem z treści wyszukiwania grupy i nazwy indeksu. Przynależność do filtrów
  ceny i dostępności jest już dziś ewentualnie spójna do 60 s (spec wyszukiwania), więc zakres nieświeżości się nie
  zmienia. Zmienia się spójność w obrębie jednej odpowiedzi: `total` i fasety mogą być do 60 s starsze niż strona
  wyników (dziś pochodzą z tego samego stanu indeksu). To nowy mechanizm, bliski odłożonym licznikom
  zmaterializowanym, więc to decyzja właściciela, nie zmiana do zrobienia od ręki. Rekomendacja: najpierw propozycja 2
  i pomiar, ten cache tylko jeśli ES dalej ogranicza przepustowość.

### 2. Podział listingu z frazą na stronę i wyszukiwanie faset: ok. 8% (6–10%), bez zmiany funkcji

- **Dowód z profilu:** w jednym wyszukiwaniu z frazą `track_total_hits: true` i agregacje wymuszają ocenianie
  (scoring) każdego trafienia: `buty` 408 ms CPU, z tego `total` z ocenianiem ok. 138 ms, agregacje ok. 180 ms, a sama
  strona bez agregacji i `total` 89 ms. Ten sam zestaw agregacji w wyszukiwaniu `size: 0` w trybie filtra (bez
  oceniania) kosztuje ok. 165 ms.
- **Zmiana:** w tym samym `_msearch` strona (`size` N, bez agregacji, `track_total_hits: false`, warunki wariantu
  scalone z `filter`, `request_cache: false`) i wyszukiwanie faset (`size: 0`, bez sortu i `post_filter`,
  `request_cache: true`). `matched` to `hits.total` wyszukiwania faset, a `total` (po warunkach wariantu) dodatkowa
  agregacja `filter` z warunkami wariantu w tym samym wyszukiwaniu. Kod frazy przechodzi wtedy na tę samą ścieżkę co
  listing bez frazy (grupy faset w osobnych wyszukiwaniach), więc dochodzi wspólny cache faset dla wszystkich stron
  i sortów frazy.
- **Pomiar lokalny (zimny cache, 2 przebiegi naprzemiennie, CPU ES na listing, ms):**

  | Listing | Obecnie | Podział |
  |---|---|---|
  | `rower` | 326–373 | 167–173 |
  | `buty` | 410–435 | 237–248 |
  | `buty`, s. 4 | 433–440 | 241–265 |
  | `buty` + kolor | 426–451 | 319–349 |
  | `buty` + cena | 415–451 | 305–310 |
  | `buty` + cena + rozmiar | 259–289 | 196–206 |
  | `kurtka` | 75–81 | 53–57 |
  | `kurtka` + dostępne | 79–91 | 60–61 |
  | `plecak` (16 trafień) | ok. 18 | 19–21 |

  Ścieżka literówek zyskuje 0–10%. Zestaw fraz w 4 wątkach (150 listingów): 166–186 → 116–126 ms CPU na listing.
  Strona wyników identyczna (te same identyfikatory w tej samej kolejności) w 15 z 15 listingów, `total` równy.
- **Szacunek dla worf:** frazy bez warunków wariantu 8,1% × ok. 45% + frazy z warunkami wariantu 14,2% × ok. 28% +
  ścieżka literówek 5,2% × ok. 5% ≈ 8%.
- **Wpływ na funkcjonalność:** brak; zmiana budowy zapytania. Wymaga testu równości `total` i `matched` ze starą
  ścieżką (także `matched` = 0, który uruchamia literówki) i wyroczni faset dla fraz.

### 3. Głębokie strony kategorii: do ok. 9,5%, zależnie od założenia scenariusza

- **Dowód:** strony od 20. to 9,5% sumy `took` na worf przy p50 642 ms (strona 1–5: 110 ms). Indeks jest posortowany
  po `sort_path`, a strona po nazwie, więc ES zbiera `from + size` najlepszych dokumentów kategorii bez wczesnego
  przerwania; koszt rośnie z numerem strony.
- **Założenie scenariusza:** `load/lib/mix.js` wysyła 10% wizyt kategorii na strony 20–416 z rozkładem równomiernym.
  Ten udział nie pochodzi z pomiaru ruchu.
- **Możliwe decyzje:** potwierdzić albo zmniejszyć udział głębokich stron w scenariuszu, jeśli nie odpowiada
  oczekiwanemu ruchowi; albo ograniczyć liczbę stron listingu (np. do 100), co jest zmianą funkcjonalną i decyzją
  produktową. Bez decyzji nie proponuję zmiany kodu.

### 4. Agregacja `axes` w grupie `nested` wariantów: ok. 4%, zmienia funkcję

- **Dowód:** grupy `nested` z filtrem to 12,1% sumy `took` na worf; lokalnie `axes` to ok. 34% kosztu takiej grupy
  (filtr ceny na stronie głównej: 520 z 1512 ms CPU).
- **Wpływ na funkcjonalność:** `axes` liczy produkty na oś i wybiera 10 osi pokazywanych w fasetach. Z liczników
  wartości tego nie odtworzymy (produkt z kilkoma wartościami jednej osi liczy się przy każdej), więc rezygnacja zmienia
  wybór i kolejność osi. Nie rekomenduję przy obecnym udziale.

### 5. Luka diagnostyczna na worf.pl: decyzja właściciela

Na serwerze nie ma celu do odczytu `_nodes/stats`, `_nodes/hot_threads` ani Profile API, a lista dozwolonych metryk
w `argocd/apps/monitoring.yaml` nie ma trafień i chybień request cache i query cache. Przez to H3 i część H4 są ocenione
pośrednio. Najtańsze uzupełnienie: 4 serie eksportera ES (trafienia i chybienia request cache i query cache) na liście
dozwolonych i w tabeli serii
`infra/k8s/tests/test_monitoring.py`, albo cel tylko do odczytu `_nodes/stats` w `infra/k8s/Makefile`.

## Sprawdzone i odrzucone

- **`status` jako `must_not draft` albo bez aliasu `products-published`:** bez zmiany CPU (w granicach rozrzutu).
- **Wyłączenie równoległego przeszukiwania segmentów:** CPU bez zmian, rośnie tylko `took`.
- **Zakres cen agregacjami `min`/`max` zamiast dwóch top-1:** droższe niż top-1 po posortowanym polu.
- **Inna kolejność kubełków agregacji tokenów:** bez zysku.
- **Usunięcie podpól `folded`:** oszczędza dysk (2 × 285 MB dla `short_description`), nie CPU, i zmienia dopasowanie fraz
  bez polskich znaków.
- Nie proponuję ponownie: request cache strony (M6), `eager_global_ordinals`, zmiany liczby shardów (M3), liczników
  zmaterializowanych; nowe dane ich nie zmieniają.

## Ograniczenia

- Lokalne liczby powstały na obciążonym hoście (inne stosy, load 7–12) i są porównawcze; wnioski opieram na różnicach
  wariantów mierzonych naprzemiennie w jednym przebiegu, nie na wartościach bezwzględnych. Odtworzenie zapytań worf
  odbyło się po restarcie Dockera na hoście (14:17), na świeżo uruchomionym ES po jednym przebiegu rozgrzewającym.
- Slowlog worf obejmuje tylko wywołania fazy query dłuższe niż 20 ms, a jego `took` zawiera czekanie w kolejce, więc
  udziały klas są przybliżeniem udziałów CPU. Trafień request cache slowlog nie pokazuje.
- Wyniki k6 tego przebiegu (opóźnienia stron, błędy) nie zachowały się po stronie sesji PERF; raport opiera się na
  metrykach ES i slowlogu, nie na wynikach scenariusza.
- Na worf nie było zapytań wprost do ES, Profile API ani hot threads (brak celu, punkt 5 propozycji).
