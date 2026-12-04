# Optymalizacje listingu Elasticsearch, etap 2, 2026-12-03

Rewizja: gałąź `claude/es-numeric-tiebreak`, kod `cf3a5897` (`6fe64a64` i `cf3a5897` na etapie 1, `078be601`, PR #1121).
Etap 1 i jego metoda: `docs/reports/es-listing-optimizations-2026-12-03.md`. Dane: lokalny stos `perf-server`, profil
`server` (10 mln produktów), ES 9.4, sterta 2 GB, kontener 8 GB / 16 rdzeni.

## Indeksy pomiaru

- Kopie indeksu `products_20261129173556540_f487e9` (`document_version` 2) przez `_reindex` ze skryptem Painless, który
  liczy `id_hi`, `id_lo` tak jak `ProductIndexDefinition::source()`
  (`Long.parseUnsignedLong(połowa, 16) ^ Long.MIN_VALUE`). Mapping, analiza, sortowanie indeksu i 1 shard równe
  definicji tej rewizji (porównane z `ProductIndexDefinition::body()`; różni się tylko `_meta`, skopiowane ze źródła).
- `exp-k1`: scalony do 1 segmentu (porównanie klucza remisu i shardów bez szumu segmentów); `exp-k2`, `exp-k4`: `_split`
  z `exp-k1`, po 1 segmencie na shard. `exp-m`: naturalne segmenty po przebudowie (26, jak 30 w indeksie źródłowym)
  i ok. 12 tys. zaktualizowanych produktów (usunięte dokumenty jak w indeksie po zapisach), do pomiaru zbiorczego.
- Treść zapytań: 83 listingi z etapu 1, budowane kodem trzech rewizji: przed zmianami (`51c503a8`), po etapie 1
  (`078be601`) i po etapie 2. CPU z cgroup kontenera ES, przebiegi naprzemiennie, rozrzut podany zakresem.

## Klucz remisu z dwóch pól `long` (wdrożone)

Sortowanie listingu rozstrzyga remis nazwy (i ceny) parą `id_hi`, `id_lo` zamiast `id` (keyword UUID).

| `exp-k1`, 83 listingi | `id` (etap 1) | `id_hi`, `id_lo` | Zmiana |
|---|---|---|---|
| Sekwencyjnie, CPU ES (3 przebiegi) | 9,08–9,18 s | 8,38–8,44 s | −8% |
| Sekwencyjnie, czas | 8,13–8,27 s | 7,52–7,65 s | −8% |
| 3× zestaw, 8 naraz, CPU ES (2 przebiegi) | 17,6–17,7 s | 15,3–15,6 s | −12…−13% |
| 3× zestaw, 8 naraz, czas | 3,13–3,26 s | 2,80–2,96 s | −10% |

- Poprawność: wyniki `id` i nowej pary identyczne dla wszystkich 83 listingów (4102 trafienia w tej samej kolejności,
  `total` i fasety równe, 0 błędów), więc kolejność jest ta sama co dotąd i stabilna. Test integracyjny sprawdza
  rozstrzyganie remisu we wszystkich sortach dla identyfikatorów różniących się bitem znaku obu połówek.
- Koszt: `id_hi` i `id_lo` po 81 MB doc values (bez indeksu odwróconego, poza `_source`), `id` zostaje (618 MB, potrzebne
  do wyszukiwania po id i list panelu); indeks +1,6%.
- Wdrożenie wymaga przebudowy indeksu (zmienia się `definition_hash`, `DOCUMENT_VERSION` bez zmian). Do przepięcia
  aliasu stary indeks sortuje bez nowych pól (`unmapped_type: long`), a remis rozstrzyga numer dokumentu: 1 shard,
  0 replik i brak zapisów (`dynamic: strict` odrzuca każdy nowy dokument, który trafia do `failed`; zapis w trakcie
  przebudowy trafia do nowego indeksu przez alias przebudowy), więc kolejność jest stała między stronami, a remisy
  zmieniają kolejność raz przy wdrożeniu i raz przy przepięciu.
- `id` jako czwarty klucz (ta sama kolejność na starym indeksie co na nowym) sprawdzony na `exp-k1` w wersji
  z naturalnymi segmentami (105), przebiegi naprzemiennie, host spokojny (21:45–21:50), wyniki identyczne. Kosztuje we
  wszystkich parach: sekwencyjnie CPU 9,21–9,93 s → 9,98–10,49 s (+5%), czas 4,39–4,52 s → 5,00–5,06 s (+13%);
  8 naraz CPU 17,33–17,35 s → 19,19–19,53 s (+11…+13%). Lucene kopiuje wartość każdego klucza sortu dla każdego
  kandydata do kolejki wyników, nie tylko przy remisie, a kopia keyword to odczyt doc values i kopia bajtów. Zjadłby
  większość zysku klucza liczbowego, więc nie jest wdrożony.

## 1, 2 i 4 shardy na tym samym węźle (niewdrożone)

| 83 listingi, ten sam kod | 1 shard | 2 shardy | 4 shardy |
|---|---|---|---|
| Sekwencyjnie, CPU ES | 8,26–8,39 s | 9,04–9,31 s (+8…+11%) | 9,79–9,90 s (+17…+18%) |
| Sekwencyjnie, czas | 7,54–7,71 s | 4,30–4,48 s | 2,61–2,68 s |
| 3× zestaw, 8 naraz, CPU ES | 15,5–16,6 s | 17,7–18,8 s (+13…+14%) | 20,0–20,8 s (+25…+29%) |
| 3× zestaw, 8 naraz, czas | 2,96–3,13 s | 2,52–2,83 s | 2,70–2,90 s |

- Więcej shardów skraca czas pojedynczego żądania na bezczynnym węźle (równoległość), ale kosztuje więcej CPU na
  żądanie, a przy 8 żądaniach naraz przepustowość jest w granicach rozrzutu. Przy limicie CPU serwera (W1–W20 padają na
  CPU, raport z 2026-12-03 programu PERF) liczy się CPU na żądanie, więc 1 shard zostaje (M3).
- Indeks scalony do 1 segmentu nie korzysta z równoległego przeszukiwania segmentów, więc czas sekwencyjny 1 shardu jest
  tu zawyżony: na indeksie z naturalnymi segmentami grupa tokenów całego katalogu trwa 330 ms wobec 725 ms na 1 segmencie
  przy tym samym CPU.
- Poprawność: `total` i fasety równe na 1, 2 i 4 shardach; kolejność stron różna tylko w 6 listingach „Trafność”
  (statystyki słów każdego shardu), jak opisuje specyfikacja.

## Fasety (niewdrożone)

- Profile API grupy tokenów całego katalogu (`terms` po `facets`, 410 tokenów): `GlobalOrdinalsStringTermsAggregator`
  z gęstą tablicą liczników, ok. 100% czasu agregacji to `collect` (przejście doc values każdego dokumentu); budowa
  wyniku i globalne ordinale poniżej 1 ms. Pierwsze zapytanie po wyczyszczeniu globalnych ordinali: 466 ms wobec 330 ms
  kolejnych (raz na odświeżenie ze zmianą segmentów).
- Koszt rośnie z liczbą pasujących dokumentów i tokenów na dokument; tokenów osi nie da się wyliczyć z tokenów wartości
  (produkt liczy się raz na oś), a `buy_facets` liczy inny zbiór. Dokładnej tańszej metody bez materializowanych
  liczników (odłożonych decyzją właściciela) nie ma. `eager_global_ordinals` przeniosłoby 130 ms z pierwszego zapytania
  na odświeżenie bez oszczędności CPU, więc bez zmian.

## Pomiar zbiorczy: przed zmianami, etap 1, etap 2

Ten sam indeks, ten sam zestaw 83 listingów, zapytania kodu trzech rewizji, przebiegi naprzemiennie. Przebieg
sekwencyjny zaczyna od wyczyszczenia request cache (każde zapytanie zimne), przebieg „8 naraz” wysyła cały zestaw trzy
razy (powtórki identycznych stron i faset).

`exp-m` (26 segmentów, 53 tys. usuniętych dokumentów jak w indeksie po zapisach), 20:38–20:39; inne kontenery hosta
zajmowały w tym czasie 1,5–3,5 rdzenia z 16, więc wynik jest porównawczy, a jego proporcje potwierdza przebieg na
spokojnym hoście niżej:

| 83 listingi | Przed zmianami | Etap 1 | Etap 2 | Etap 2 wobec przed |
|---|---|---|---|---|
| Sekwencyjnie, CPU ES (3 przebiegi) | 10,01–10,27 s | 8,74–8,96 s | 8,31–8,46 s | −17…−18% |
| Sekwencyjnie, czas | 5,72–6,04 s | 4,63–4,71 s | 4,18–4,33 s | −27% |
| 3× zestaw, 8 naraz, CPU ES (2 przebiegi) | 10,67–11,47 s | 15,90–16,97 s | 14,66–15,67 s | +37% |
| 3× zestaw, 8 naraz, czas | 1,73–1,94 s | 2,45–3,06 s | 2,21–2,54 s | +28% |

`exp-k1` (1 segment, bez usuniętych dokumentów), spokojny host: sekwencyjnie CPU 8,89–9,49 s przed zmianami wobec
8,25–8,46 s po etapie 2 (−7…−11%), 8 naraz 10,08–10,16 s wobec 15,88–15,98 s.

- Zimne zapytania (każde inne, jak crawl i długi ogon filtrów) są tańsze o 17% CPU na indeksie z usuniętymi
  dokumentami: etap 1 (`total` w grupie faset, które przy usuniętych dokumentach liczy się pełnym przejściem) i etap 2
  (klucz remisu). Na indeksie bez usuniętych dokumentów zostaje sam zysk etapu 2.
- Powtórki identycznych stron w czasie życia request cache są droższe: strona wyników od etapu 1 nie trafia do request
  cache (`request_cache: false`), a jej wynik przed zmianami tam trafiał. Etap 2 zmniejsza ten koszt o 7–8%. Kompromis
  i jego uzasadnienie (wyparcie faset z cache przez strony, popularne listingi po crawlu 2× szybsze): raport etapu 1.
- Ten przebieg wysyła powtórki prosto do Elasticsearcha, z pominięciem Varnisha, więc +37% to górna granica, nie koszt
  ruchu sklepu. Bilans przy cache sklepu (z konfiguracji, bez osobnego pomiaru):
  - Varnish trzyma odpowiedź listy 60 s (`public, max-age=60`, tagi `catalog` i `product-<id>`), a odczyty list Next
    (`/c/` bez cache Next, `/` i `/szukaj` z ISR 4 s) idą przez niego. Ta sama strona trafia do Elasticsearcha tylko
    przy chybieniu Varnisha: pierwsze żądanie adresu, wygaśnięcie po 60 s albo purge.
  - Purge wywołuje zmiana produktu (ceny, stanu, treści), a ta sama zmiana po odświeżeniu indeksu (1 s) unieważnia
    cały request cache shardu. Przy ruchu z zapisami (zamówienia zmieniają stany) strona w request cache prawie nigdy
    nie trafia; trafia tylko w sklepie bez zapisów, najwyżej raz na adres na 60 s.
  - Fasety, które zostały w request cache, są wspólne dla stron, sortów i kolejności filtrów tej samej listy, czyli
    dla różnych adresów Varnisha, więc trafiają mimo niego. Zysk etapu 1 dotyczy ruchu, który Varnish przepuszcza:
    zimne zapytania −15…−18% CPU, popularne listingi po crawlu −54%.
  - Bilans dodatni: strona poza request cache zostaje.
- Odpowiedzi wszystkich 249 żądań każdego przebiegu: 200.

## Do weryfikacji na worf.pl

Bilans request cache przy Varnishu i Next.js wynika z konfiguracji, nie z pomiaru. Regresja CPU powtórek strony
wyników (+37% w przebiegu z pominięciem Varnisha, strona poza request cache od etapu 1) wymaga weryfikacji pomiarem
całej ścieżki na worf.pl, z Varnishem i Next.js, przy ruchu z zapisami. Przeprowadzi ją główna sesja programu PERF
po wdrożeniu etapów 1 i 2 i przebudowie indeksu. Do tego czasu „bilans dodatni” jest hipotezą. Wynik, który pokaże
wyższe CPU Elasticsearcha na żądanie listingu niż przed etapem 1, przywraca rozważenie strony w request cache.

## Zasoby

- RAM: sterta i limity bez zmian; kontener ES 3,2–5,7 GB z 8 GB w czasie pomiarów (sterta 2 GB i page cache kopii).
  Indeks +162 MB doc values (`id_hi`, `id_lo`), +1,6%. CPU throttling 0 we wszystkich przebiegach.
- Fasety, shardy i liczba segmentów bez zmian w kodzie; jedyna zmiana etapu 2 to klucz remisu.
