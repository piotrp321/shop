# ES-INDEX: kontrakt docelowego indeksu produktów

Jeden docelowy indeks produktów w Elasticsearchu dla wszystkich znanych epików, zamiast zmiany mappingu i strojenia
wydajności w każdym epiku osobno. Mapping jest `dynamic: strict`, więc każda zmiana pola to nowa wersja dokumentu, pełna
przebudowa i ponowny pomiar.

Dokument w wersji 7 z tego pliku to mapping `ProductIndexDefinition`. Program wydajności (#781) zakończył się
2026-12-23 bez zmiany mappingu, z indeksem na 4 shardach (`docs/features/performance-program/spec.md`, „Wynik
programu”). Tabela pól jest opisem dokumentu; działanie dzisiejszych zapytań opisuje `docs/features/search/spec.md`,
a zapytania Z5–Z9 epiku #1213 `docs/features/search-completeness/spec.md`.

Issues: #1388 ES-INDEX (epik tego kontraktu), #1213 SEARCH-COMPLETENESS, #1363 PROMOTIONS-2, #781 PERFORMANCE,
#773 CLUSTER-ISOLATION.

## Podział na epiki (decyzja właściciela, 2026-12-12)

Kroki 0–4 są zakończone. Krok 5 skończył się razem z programem wydajności (2026-12-23) bez ostatecznego baseline'u:
wymagania W1–W20 nie są spełnione (`docs/features/performance-program/spec.md`, „Stan wymagań”).

| Krok | Epik | Zakres |
|---|---|---|
| 0 | – | ten kontrakt, zakresy epików, decyzje projektowe |
| 1 | ES-INDEX | wdrożenie wspólnego mappingu; pola przyszłych epików wypełnia generator danych demo; warianty struktury wstępnie na małej próbie, zwycięzca potwierdzony lokalnie na 10 mln na limitach ES z chartu (sterta 1 GB, limit 2 GiB); wstępny baseline w `docs/reports/`; mapping zamrożony wstępnie |
| 2 | #1213 z SEARCH-FACETS | tylko warstwa zapytań, API i interfejs na gotowym indeksie; na koniec ten sam profil pomiarowy |
| 3 | #1363 | na gotowym indeksie; pomiar świeżości indeksu przy masowej zmianie cen i wydajności równoczesnego wyszukiwania |
| 4 | #773 | niezależnie od indeksu |
| 5 | #781 | końcowe strojenie ustawień indeksu i konfiguracji ES na pełnych 10 mln; baseline wymagań lokalnie na M4 Max, na serwerze demo przebieg kontrolny i dobór konfiguracji ES; ostateczny baseline i zamrożenie |

Zasady podziału:

- Zmiana mappingu w krokach 2–3 jest dopuszczalna z uzasadnieniem: jedna przebudowa i powtórka tego samego profilu.
- Pomiary wyłącznie istniejącymi narzędziami: `load/` (k6, `baseline.py`), `SearchFacetsPerformanceTest`
  z `SEARCH_PERF=1`, slowlog i Profile API Elasticsearcha. Bez nowych frameworków, bramek CI i rozbudowy procedur.
- Podział strojenia: struktura mappingu (tokeny czy `nested`, zapis ceny z promocją, analizatory i pola pod literówki
  i podpowiedzi) rozstrzyga się w ES-INDEX, bo jej zmiana na końcu oznacza przepisywanie zapytań. Ustawienia indeksu
  bez wpływu na zapytania i konfiguracja ES idą do #781 („Podział strojenia”).

## Decyzje właściciela

Brzmienie decyzji pochodzi z rozmowy z 2026-12-12.

| Nr | Decyzja | Brzmienie właściciela |
|---|---|---|
| D1 | Model ceny: w dokumencie jest wyłącznie cena skuteczna (z aktywną promocją), bez pól ceny promocyjnej i okna czasu; zapytania po cenie się nie zmieniają. Listing może być czasowo niespójny w trakcie propagacji promocji. 1 mln produktów w 15 minut to cel wydajnościowy do zweryfikowania pomiarem, nie gwarantowany limit. Unieważnianie cache idzie istniejącym mechanizmem Varnisha. Wariantu z dwiema cenami i oknem czasu nie bada się, dopóki pierwszy nie okaże się niewystarczający. | „Tak, zostaje wyłącznie cena skuteczna w indeksie. Akceptuję czasową niespójność listingu podczas propagacji promocji. Przyjmij 1 mln produktów w 15 minut jako cel wydajnościowy do zweryfikowania, a nie gwarantowany limit. Uwzględnij istniejący mechanizm unieważniania cache Varnish. Nie badaj drugiego wariantu, dopóki pierwszy nie okaże się niewystarczający. Bez nowych mechanizmów na zapas.” |
| D2 | Marka i parametry: tokeny produktu w polach `keyword`, marka w osobnym polu `brand`, parametry w `attrs`, bez `nested`. Fasety liczy osobne zapytanie. Pomiaru `nested` się nie powtarza (wyniki są w pomiarze modelu R). Cache faset to natywny cache Elasticsearcha, bez nowego mechanizmu cache. Filtrowanie parametrów po zakresach liczbowych nie należy do wymagań #1213 (sprawdzone 2026-12-12: #1213, #1227, roadmapa z 2026-12-10, PRODUCT-DATA D4), więc kontrakt nie ma pól liczbowych parametrów. | „Tak, tokeny. Marka w osobnym polu brand, parametry w attrs jako keyword, bez nested. Fasety w osobnym zapytaniu. Nie powtarzaj benchmarku nested, skoro mamy już wyniki. Wykorzystaj natywny cache Elasticsearch, bez dokładania nowego mechanizmu cache. Sprawdź jedynie, czy wymagania #1213 obejmują filtrowanie parametrów po zakresach liczbowych.” |
| D3 | Parametry filtrowalne: Catalog trzyma jedną globalną listę nazw parametrów filtrowalnych, zarządzaną w panelu; token w `attrs` dostaje każdy parametr produktu z tej listy. Bez dodatkowego limitu długości wartości tokenu: obowiązuje istniejący limit wartości parametru (200 znaków). Filtry dostępne w kategorii wynikają z agregacji wyników. Bez typów produktów i bez ręcznego przypisywania parametrów do kategorii. | „Tak, globalna lista parametrów filtrowalnych w Catalog, zarządzana w panelu. Dostępność filtrów w kategoriach wynika automatycznie z agregacji. Bez dodatkowego limitu 40 znaków – zachowujemy istniejący limit wartości parametru. Bez typów produktów i ręcznego przypisywania parametrów do kategorii.” |
| D4 | Literówki: zostaje obecny mechanizm (`fuzziness` w zapytaniu, zapas tylko przy zerze dokładnych trafień) z dodanym podpolem `brand.folded`. Pole łączone (wariant L) ES-INDEX testuje i stosuje tylko wtedy, gdy daje realną poprawę wyszukiwania przy akceptowalnym koszcie zapytań, indeksowania i rozmiaru indeksu. Bez fonetyki, dodatkowych analizatorów i mechanizmu „czy chodziło o…”. | „Tak, obecny mechanizm literówek z dodanym `brand.folded`. Pole łączone przetestuj i zastosuj tylko wtedy, gdy daje realną poprawę wyszukiwania przy akceptowalnym koszcie zapytań, indeksowania i rozmiaru indeksu. Bez fonetyki, dodatkowych analizatorów i mechanizmu „czy chodziło o…”.” |
| D5 | Podpowiedzi: produkty po nazwie i marce (wszystkie słowa, ostatnie jako przedrostek, polskie znaki opcjonalne, tylko opublikowane, najwyżej 8, od 2 znaków), bez tolerancji literówek; kategorie z drzewa kategorii w API, bez indeksu. Budżet odpowiedzi API: p50 30 ms, p95 100 ms, p99 200 ms, weryfikowany także bez trafienia w Varnish. Sklep stosuje debounce 250–300 ms. Mechanizm przedrostka w Elasticsearchu (wariant P) wybiera benchmark z uwzględnieniem rozmiaru indeksu i wydajności indeksowania. Bez dodatkowych mechanizmów cache i bez rozszerzania funkcjonalności (bez podpowiedzi popularnych fraz). | „Tak, przyjmuję proponowany zakres podpowiedzi i budżet wydajnościowy. Zastosuj debounce 250–300 ms po stronie sklepu. Wydajność podpowiedzi zweryfikuj również bez trafienia w Varnish. Wybór mechanizmu Elasticsearch na podstawie benchmarku, z uwzględnieniem rozmiaru indeksu i wydajności indeksowania. Bez dodatkowych mechanizmów cache i bez rozszerzania funkcjonalności.” |
| D6 | Produkty podobne: opublikowane, możliwe do kupienia, z tej samej kategorii głównej, z ceną „od” w paśmie 50–200% ceny produktu, ranking po wspólnej marce i liczbie wspólnych parametrów filtrowalnych, najwyżej 8 wyników. Wynik żyje w cache strony produktu w Varnishu istniejącym mechanizmem; lista może być nieaktualna do 24 h. Bez dodatkowych pól, zapytań uzupełniających (mniej pasujących to krótsza lista) i mechanizmów unieważniania cache. | „Tak, przyjmuję proponowany mechanizm produktów podobnych, pasmo ceny 50–200%, ranking po marce i wspólnych parametrach oraz maksymalnie 8 wyników. Akceptuję aktualny mechanizm cache Varnisha i możliwość nieaktualności rekomendacji do 24 h. Bez dodatkowych pól, zapytań uzupełniających i mechanizmów unieważniania cache.” |

## Dokument (wersja 7)

`ProductIndexDefinition`, `dynamic: strict`, 4 shardy (niezmiennik M3 z `docs/features/search/spec.md`), indeks
posortowany po `sort_path`. Kolumna „Epik” podaje, kto pola potrzebuje; „jest” oznacza pole dokumentu w wersji 5,
które zostaje bez zmian.

### Pola bez zmian

| Pole | Typ i analiza | Treść i kto czyta | Epik |
|---|---|---|---|
| `id` | `keyword` | identyfikator produktu; filtr `ids`, klucz remisu list panelu i odczytu poddrzewa | jest |
| `id_hi`, `id_lo` | `long`, `index: false`, poza `_source` | 16 bajtów `id` jako dwie liczby w kolejności `id`; klucz remisu sortowania listingu sklepu | jest |
| `version` | `long` | wersja dokumentu (czas odczytu, `external_gte`) | jest |
| `name` | `text`, `polish_text` / `polish_search` | nazwa; fraza dokładna | jest |
| `name.folded` | `text`, `folded_text` / `folded_search` | nazwa bez odmiany; fraza dokładna i z literówkami | jest |
| `name.sort` | `keyword`, normalizer `sort_normalizer` | sortowanie „Nazwa A–Z” sklepu i drugi klucz pozostałych sortowań | jest |
| `name.ng` | `text`, `name_ngram` (2–3 znaki), `norms: false` | podciąg nazwy na liście produktów panelu (`match_phrase`) | jest |
| `name_order` | `keyword`, poza `_source` | klucz sortu nazwy listy panelu (ICU); indeksowany, bo sort pomija wtedy dokumenty, które nie wejdą na stronę (wariant N2, B18) | jest, ES-INDEX |
| `updated_at` | `long` | chwila zmiany produktu; sort listy panelu | jest |
| `has_images` | `boolean` | filtr „bez zdjęć” listy panelu | jest |
| `product_version` | `long`, `index: false` | wersja produktu z bazy, czytana z doc values przez listę panelu | jest |
| `public_id` | `long`, `index: false` | numer produktu w adresie strony, z `_source` | jest |
| `short_description`, `.folded` | `text`, jak `name` | krótki opis; fraza | jest |
| `main_category_id` | `keyword` | kategoria główna; kafelek, a od #1213 filtr produktów podobnych | jest, #1213 |
| `sort_path` | `keyword`, `index: false` | ścieżka kategorii głównej; klucz sortowania indeksu | jest |
| `category_ids` | `keyword` | kategorie produktu, główna pierwsza | jest |
| `category_ancestor_ids` | `keyword` | kategorie produktu z przodkami; filtr kategorii, odczyt poddrzewa (reindeks kategorii, produkty promocji na kategorię) | jest |
| `main_image` | `object`, `enabled: false` | `{key, alt}` do kafelka i podpowiedzi | jest, #1213 |
| `category_names`, `.folded` | `text`, jak `name` | nazwy kategorii produktu i przodków; fraza | jest |
| `variants` | `nested`: `gross` (`long`), `purchasable` (`boolean`), `options` (`keyword`), `axes` (`keyword`, `index: false`) | jeden obiekt na wariant; warunki i agregacje, w których cena musi należeć do tego samego wariantu co opcja | jest |
| `facets`, `buy_facets` | `keyword`, poza `_source` | tokeny produktu: kategorie `#<id>`, osie `@<oś>`, opcje `<oś>␟<wartość>`, dostępność `$`; `buy_facets` tylko z wariantów możliwych do kupienia | jest |
| `pair_any`, `pair_buy` | `keyword`, poza `_source` | pary opcji jednego wariantu (dwie osie) | jest |
| `purchasable` | `boolean` | produkt ma wariant możliwy do kupienia; filtr „Tylko dostępne”, od #1213 filtr produktów podobnych | jest, #1213 |
| `buy_prices` | `long`, bez `doc_values`, poza `_source` | różne ceny wariantów możliwych do kupienia; filtr zakresu ceny | jest, #1363 |
| `from_gross`, `max_gross` | `long` | najniższa i najwyższa cena wariantów możliwych do kupienia; sort po cenie, zakres cen, od #1213 pasmo ceny produktów podobnych | jest, #1213, #1363 |
| `status` | `keyword` | `published` albo `draft` (tombstone); każde zapytanie sklepu filtruje `published` | jest |
| `published_at` | `long` | pierwsza publikacja; sort „Najnowsze” | jest |
| `rating` | `object`, `enabled: false` | `{average_tenths, count}` opublikowanych ocen, tylko do kafelka (REVIEWS, #1380) | jest |

Ceny w dokumencie (`variants.gross`, `buy_prices`, `from_gross`, `max_gross`) to ceny skuteczne z oferty Cart
(`ProductOfferFacts`), czyli z promocją aktywną w chwili odczytu („Zapis dokumentu i model ceny”).

Wiersz listy produktów panelu powstaje w całości z trafienia (`_source` i doc values `updated_at`, `from_gross`), bez
odczytu bazy; wyszukiwanie po kodzie produktu i SKU wariantu też idzie przez indeks (Z11). Fallback PostgreSQL listy
zostaje przy odczytach z bazy (`ProductByCode`, `summaries`, oferty Cart, oceny).

### Pola nowe

| Pole | Typ i analiza | Treść i kto czyta | Epik |
|---|---|---|---|
| `brand` | `keyword`; `copy_to`: `suggest`, `typo` | marka dokładnie jak w Catalog (wielkość liter zachowana); bez pola przy pustej marce. Filtr i faseta marki, ranking produktów podobnych | #1213 |
| `brand.folded` | `text`, `folded_text` / `folded_search` | marka we frazie (dokładnie i z literówkami): marka nie musi być częścią nazwy | #1213 |
| `attrs` | `keyword`, poza `_source` | tokeny `<nazwa>␟<wartość>` (U+001F, jak opcje) parametrów produktu, których nazwa jest na globalnej liście parametrów filtrowalnych Catalog (D3); parametr spoza listy nie ma tokenu. Wartość do 200 znaków (limit parametru), bez osobnego limitu tokenu. Filtr i fasety parametrów, ranking produktów podobnych | #1213 |
| `suggest` | `text`, analiza `folded_text`, `index_prefixes` 2–5 znaków (wariant P1); cel `copy_to` z `name` i `brand`, poza `_source` | podpowiedzi produktów przy wpisywaniu (Z8) | #1213 |
| `typo` | `text`, `folded_text` / `folded_search` (wariant L2); cel `copy_to` z `name`, `category_names`, `short_description` i `brand`, poza `_source` | fraza z literówkami, której słowa leżą w różnych polach (Z5) | #1213 |
| `code` | `keyword`, bez `doc_values` | kod produktu jak w bazie, a produktu bez kodu kod jego id (CSV-TRANSFER, K3), więc zawsze obecny; wyszukiwanie listy panelu (`term` po regule `ProductCode`) i kolumna kodu | ADMIN-PRODUCTS |
| `skus` | `keyword`, bez `doc_values`, poza `_source` | SKU wariantów, które je mają, jak w bazie; płasko, nie w `variants`, bo żaden warunek nie łączy SKU z innym polem tego samego wariantu; wyszukiwanie listy panelu (`term` po regule `Sku`) | ADMIN-PRODUCTS |
| `main_category_name` | `keyword`, `index: false`, bez `doc_values` | nazwa kategorii głównej, tylko do wyświetlenia na liście panelu (z `_source`); zmianę nazwy przenosi istniejący reindeks poddrzewa kategorii | ADMIN-PRODUCTS |
| `variant_count` | `integer`, `index: false`, bez `doc_values` | liczba wariantów, tylko do wyświetlenia na liście panelu | ADMIN-PRODUCTS |

Tokeny `attrs` buduje `ProductFacetTokens` (jedno miejsce składni tokenów, te same reguły ucieczki przedrostków co dla
osi). Nazwa i wartość parametru nie zawierają znaków sterujących (reguła tekstów), więc separator jest jednoznaczny.
Parametry są na poziomie produktu, więc nie potrzebują `nested` ani odpowiednika `buy_facets`: dostępność i warunki
wariantu nakładają się na nie zwykłym `filter`.

### Analiza

Bez zmian: `polish_text`, `folded_text`, `polish_search`, `folded_search`, `name_ngram`, `sort_normalizer`
(`docs/features/search/spec.md`, „Dokument”). Wybrane warianty P1 i L2 nie dodają analizatora.

`_source` nie zawiera pól, których odczyt dokumentu (`ProductIndexDefinition::document`) nie używa: klucze sortu
(`name_order`, `id_hi`, `id_lo`), tokeny (`facets`, `buy_facets`, `pair_*`, `attrs`) i `buy_prices` (wariant S2), a także
cele `copy_to`. Indeks przebudowuje się zawsze z bazy, więc dokumentu nie odtwarza się z `_source` (`_reindex`, `_update`).

## Zapytania

Każde zapytanie sklepu idzie przez alias `<alias>-published` i ma filtr `status: published` w `query` (M9). Kształty
Kolumna „Epik” podaje epik, który kształt dodał albo zmienił; „od #1213” oznacza część dodaną w #1213.

| # | Zapytanie | Kształt i pola | Epik |
|---|---|---|---|
| Z1 | strona listingu | `bool.filter`: `status`, `category_ancestor_ids`, warunek wariantu (`facets`/`buy_facets`, `pair_any`/`pair_buy`, `purchasable`, `range` `buy_prices`, przy cenie z osią `nested` `variants`); od #1213 także `terms` `brand` i `terms` `attrs` (Z6). Sort: `_score`, `name.sort`, `from_gross`, `published_at`, remis `id_hi`, `id_lo`. `track_total_hits: false`, okno 10 000, `request_cache: false` | jest, #1213 |
| Z2 | fasety listingu | grupy `size: 0` według zestawu warunków: `terms` po `facets`/`buy_facets`/`pair_*` (rozmiar 10 000), `filters` po `category_ancestor_ids`, `nested` z `reverse_nested` po `variants.axes` i `variants.options`; z frazą jedno wyszukiwanie z agregacjami `filter`; `request_cache: true`. Od #1213 osobne żądanie API (SEARCH-FACETS), niezależne od strony i sortu; wynik trzyma natywny request cache Elasticsearcha, bez nowego mechanizmu cache (D2) | jest, #1213 |
| Z3 | przepełnienie faset | dalsze `_msearch` z `terms` o rozmiarze 10 i 30, `include` przedrostkiem albo listą tokenów | jest |
| Z4 | zakres cen | bez osi dwa wyszukiwania „top 1” po `from_gross` i `max_gross` wśród `purchasable`; z osią `nested` `min`/`max` `variants.gross` | jest |
| Z5 | fraza | dokładnie: `multi_match` `cross_fields`, `operator: and` na `name^3`, `name.folded^3`, `category_names^2`, `category_names.folded^2`, `short_description`, `short_description.folded`, od #1213 także `brand.folded`. Z literówkami tylko przy 0 dokładnych trafień: dziś `most_fields` na podpolach `folded`, od #1213 jedno `match` na `typo` (wariant L2) z `operator: and`; oba z `fuzziness: AUTO`, `prefix_length: 1`, `max_expansions: 20` | jest, #1213 |
| Z6 | filtr marki i parametrów | `terms` na `brand` (kilka marek to „lub”); na każdy wybrany parametr osobne `terms` na `attrs` z tokenami wybranych wartości („lub” w parametrze, „i” między parametrami); w `filter`, obok warunku wariantu | #1213 |
| Z7 | fasety marki i parametrów | `terms` po `brand` i `terms` po `attrs` w osobnym wyszukiwaniu `size: 0` grupy bez własnego warunku (marka bez warunku marki, parametr bez warunku tego parametru), w tym samym `_msearch` co Z2, nigdy w wyszukiwaniu tokenów; liczby to liczby produktów; przepełnienie jak Z3 | #1213 |
| Z8 | podpowiedzi produktów | jedno `_search`: `filter` `status`, dopasowanie na `suggest` (wszystkie słowa, ostatnie jako przedrostek), `size` do 8, `_source` tylko `id`, `public_id`, `name`, `main_image`, `brand`; `track_total_hits: false`, fraza od 2 znaków, bez `fuzziness`. Podpowiedzi kategorii nie czytają indeksu: API dopasowuje je w drzewie kategorii. Budżet odpowiedzi API p50 30 ms, p95 100 ms, p99 200 ms, także bez trafienia w Varnish; sklep wysyła żądanie po 250–300 ms bez wpisywania (D5) | #1213 |
| Z9 | produkty podobne | jedno `_search`: `filter` `status`, `purchasable: true`, `main_category_id` produktu, `range` `from_gross` w paśmie 50–200% jego ceny „od”, `must_not` `ids` produktu; `should`: `term` `brand` i po jednym `term` `attrs` na każdy token produktu (wynik rośnie z liczbą wspólnych cech); `size` 8, sort `_score`, `id_hi`, `id_lo`. Jedno zapytanie: mniej pasujących to krótsza lista. Wynik żyje w cache strony produktu (Varnish, do 24 h) bez własnego unieważniania (D6) | #1213 |
| Z10 | zapytanie wariantu pomiaru świeżości | Z1 z kategorią, opcjami wariantu i `priceMin` = `priceMax` (`docs/features/search/spec.md`, „Weryfikacja wydajności”); w #1363 także po masowej zmianie cen | jest, #1363 |
| Z11 | lista produktów panelu | `filter`: `match_phrase` `name.ng` albo (`bool.should`, `minimum_should_match: 1`) `term` `code` i `term` `skus` z frazą po regułach `ProductCode` i `Sku` (fraza łamiąca regułę szuka tylko w nazwie), `category_ancestor_ids`, `status`, `has_images`; sort `name_order` albo `updated_at`, potem `id`; `search_after` w punkcie w czasie; licznik ograniczony; eksport sortowany po `id`, `_shard_doc` | jest |
| Z12 | identyfikatory poddrzewa | `filter` `category_ancestor_ids`, sort `id`, `search_after`; reindeks kategorii i produkty promocji na kategorię | jest |
| Z13 | stan dokumentu produktu | `ids` jednego produktu, `product_version` z doc values (panel: czy indeks zawiera zapis) | jest |

Parametry API, limity (liczba marek, parametrów i wartości w odpowiedzi), kolejność faset i format adresów to warstwa
zapytań #1213; kontrakt ustala tylko, na jakich polach i jakim kształtem liczy je indeks.

## Zapis dokumentu i model ceny

Obserwacje z kodu (`develop`, 2026-12-12):

- Każdy zapis to cały dokument z bieżącego stanu: migawka Catalog (DBAL), fakty oferty z Cart (`GetProductOffers`,
  paczki po 48: cena skuteczna z promocją i dostępność) i oceny. Ten sam tor mają przebudowa (`ProductBatchIndexer`),
  zmiana ceny i stanu (`ProductIndexing::reindexEach`, wsad do 100 zdarzeń), reindeks kategorii (`reindexMany`, paczki
  po 500 z kroków po 5000 produktów, zapisywane równolegle przez `worker-indexing`), zmiana promocji wariantów (`reindex`, jedno zdarzenie `PromotionPricesChanged` na
  produkt, bez wsadu, z osobnym unieważnieniem cache na produkt) i zmiana promocji kategorii (przebieg `price_refresh`
  przebudowy kategorii: kroki na `jobs` czytają z indeksu po 5000 id poddrzewa i rozsyłają je paczkami po 500 jako
  `IndexDocuments` typu `product-refresh` na transport `indexing`; konsument woła `reindexMany` i `invalidateProducts`).
- Wersja dokumentu to `external_gte`. API `_update` Elasticsearcha nie przyjmuje wersji zewnętrznej, więc częściowa
  aktualizacja samych cen nie zachowuje gwarancji „nowszy odczyt wygrywa”; ES i tak zapisuje przy niej cały dokument
  z obiektami `nested` od nowa.
- Granica promocji wariantów publikuje zdarzenia wszystkich produktów promocji w jednej transakcji (najwyżej 1000 wariantów); granica promocji kategorii publikuje jedno zdarzenie `CategoryPromotionPricesChanged`, a produkty poddrzewa przepisuje przebieg `price_refresh` (`docs/features/promotions/spec.md`, R9).
- Cache sklepu (`docs/features/frontend-cache/spec.md`, F8–F11): ścieżki zmiany produktu wołają po zapisie do indeksu
  `StorefrontCatalogCache::invalidateProducts()`, które od razu unieważnia stronę produktu (drugi PURGE po 30 s),
  a kategorie produktu i ich przodków dopisuje do okna `ListingPurges` (jeden PURGE listingów na 30 s, drugi po
  kolejnych 30 s). Reindeks kategorii nie unieważnia po produkcie: kończy się jednym `invalidateCatalog()`
  (cały cache API i HTML). Wyszukiwarka i `/` nie mają unieważniania zdarzeniem (TTL 30 s i `max-age=60` listy API).
  Strona produktu i listing kategorii żyją w Varnishu 24 h.

Obserwacje z pomiarów:

- Budowa dokumentu to 358–367 dokumentów/s na proces przy 4 replikach i 390 dokumentów/s jednym procesem (worf.pl,
  10 mln, `docs/reports/async-indexing-server-2026-11-29.md`); pełna przebudowa 63 min przy 8 replikach, 333 dokumenty/s
  na replikę. Procesy zużywały ok. 0,11 rdzenia i czekały głównie na PostgreSQL.
- Indeks 10 mln produktów w wersji 4: 10,6 GB, 40 mln dokumentów Lucene z `nested`
  (`docs/reports/es-profiling-2026-12-05.md`).

Wniosek liczbowy: zmiana ceny 1 mln produktów (start albo koniec promocji na kategorię) torem budowy dokumentu to
ok. 46–50 minut jednym procesem i ok. 12 minut czterema, jeśli tempo skaluje się jak przy przebudowie. To
ekstrapolacja z przebudowy pustego indeksu: zapis do indeksu pod ruchem (odświeżanie co 1 s, równoległe wyszukiwanie)
nie był mierzony.

Model ceny (D1):

- Dokument niesie wyłącznie cenę skuteczną: `variants.gross`, `buy_prices`, `from_gross`, `max_gross` liczone jak dziś
  z `ProductOfferFacts`. Bez pól ceny promocyjnej, okna czasu i flagi promocji; zapytania Z1–Z4 się nie zmieniają.
- Start i koniec promocji (także na kategorię) przepisuje dokumenty objętych produktów tym samym torem budowy
  dokumentu, partiami i równolegle. Do czasu zapisu dokumentu filtr, sort i fasety ceny listingu pokazują stan sprzed
  zmiany (przyjęta czasowa niespójność). Koszyk i kasa liczą cenę przy odczycie i są poprawne od razu. API strony
  produktu też liczy cenę przy odczycie, ale jej zapis w Varnishu znika dopiero przy unieważnieniu, czyli po zapisie
  dokumentu tego produktu: strona z cache może pokazywać poprzednią cenę przez czas propagacji.
- Cel wydajnościowy do zweryfikowania, nie gwarantowany limit: indeks zgodny z cenami 1 mln produktów w 15 minut
  (tempo W18: 20% katalogu w 30 minut). ES-INDEX mierzy tempo zapisu na indeksie pod ruchem (wariant C); wynik poniżej
  celu wraca do właściciela z liczbą.
- Unieważnianie idzie istniejącymi klockami (`invalidateProducts()` z oknem `ListingPurges`, `invalidateCatalog()`),
  bez nowego mechanizmu. Przy propagacji trwającej minuty listingi objętych kategorii i ich przodków są unieważniane
  w każdym oknie 30 s, więc przez ten czas trafiają do Elasticsearcha częściej niż zwykle: pomiar C zapisuje
  trafienia Varnisha i p95 listingów z tego okna. Na granicy promocji na kategorię każda paczka
  `product-refresh` unieważnia strony swoich produktów (`invalidateProducts`) po zapisie dokumentów; katalogu jako całości nie unieważnia.
- Wariantu z dwiema cenami i oknem czasu rozstrzyganym w zapytaniu nie projektuje się ani nie mierzy, dopóki pomiar
  nie pokaże, że model z samą ceną skuteczną nie mieści się w celu.

## Warianty i wybór (ES-INDEX)

Pomiar: `docs/reports/es-index-2026-12-12.md`. Szczebel 2 skilla `perf` (sam Elasticsearch, dane generatora profilu
`server`, 10 mln produktów) na limitach ES z chartu (sterta 1 GB, limit 2 GiB, 8 CPU). Warianty to kopie `_reindex`
jednego indeksu, każda scalona do 1 segmentu, mierzone na zmianę. Linia bazowa to kopia w wersji 5. Listingi to
mieszanka z #1227 (cały katalog, kategorie 2,0 mln, 685 tys. i 101 tys., fraza) z zimnym i ciepłym request cache, CPU
ES z cgroup kontenera, mediana z powtórzeń. Różnica mniejsza niż rozrzut powtórzeń nie jest wynikiem.
Wstępny baseline wersji 6 z wybranymi wariantami (indeks w stanie po `catalog:reindex`, bez ręcznego scalania) jest
w tym samym raporcie.

| # | Pytanie | Wybór | Wynik |
|---|---|---|---|
| F | koszt marki i parametrów (struktura z D2) | bez wariantów | listingi bez nowych filtrów bez regresji wobec wersji 5 (różnice w rozrzucie powtórzeń). Fasety z marką i parametrami (Z7) zwiększają koszt żądania faset na zimno o ok. 70–80% (cały katalog 0,54 → 0,96 s, kategoria 2,0 mln 0,11 → 0,20 s); na ciepło 1–2 ms z request cache |
| P | przedrostek w `suggest` (D5) | P1 `index_prefixes` | Z8 w ES 1–2 ms (mediana) dla przedrostków od 2 znaków, najwyżej 19 ms na zimno, w P2 tyle samo, w P3 wolniej przy kilku słowach (do 13 ms). P1 nie dodaje analizatora; P3 ma indeks o 1,4 GB większy i budował się dwa razy dłużej |
| L | literówki między polami (D4) | L2 pole `typo` | L2 znajduje frazy z literówką rozłożone między marką, kategorią i nazwą, dla których L1 daje 0 trafień, a przy literówce w jednym polu zwraca te same trafienia w 7–14 ms zamiast 13–24 ms. Koszt: indeks +4,7% (0,56 GB) |
| N | sort listy panelu po nazwie (B18) | N2 `index: true` | pierwsza strona bez filtra 108 → 68 ms (mediana), indeks +1,6% |
| S | pola pochodne w `_source` | S2 | indeks −18,8% (11,7 → 9,5 GB), czasy listingów w rozrzucie powtórzeń |
| C | zapis ceny przy masowej zmianie (D1) | nie mierzone w ES-INDEX | nie ma tu wariantu mappingu do wyboru, a wynik zależy od liczby workerów i rozmiaru paczki (#781) oraz od masowej zmiany cen, którą wnosi #1363; mierzy go krok 3 podziału na epiki („pomiar świeżości indeksu przy masowej zmianie cen”) |

Warianty rozstrzygnięte wcześniejszym pomiarem (nie wracają): marka i parametry jako dodatkowe tokeny pola `facets`
(pomiar na 10 mln produktów, stos `perf-server`, request cache wyczyszczony: każdy listing 2,2–3,5 raza droższy, bo
`terms` liczy wszystkie tokeny pola, wobec +50–120% dla osobnych pól) oraz parametry
jako obiekty `nested` (pola produktu zużyły 2,3 razy mniej CPU niż model z `nested` wariantów i par,
`docs/reports/perf-2-search-model-2026-11-25.md`; D2).

## Podział strojenia

| ES-INDEX (krok 1) | #781 (krok 5) |
|---|---|
| pola, typy, analizatory, `copy_to`, `_source`, sortowanie indeksu, `DOCUMENT_VERSION` | `refresh_interval`, rozmiar request cache i query cache, ustawienia scalania segmentów i translogu |
| warianty F, P, L, N, S, C | sterta i limit pamięci ES, pule wątków, liczba replik `worker-indexing`, rozmiar paczki |
| wstępny baseline na 10 mln na limitach ES z chartu | pomiary na serwerze demo i wybór konfiguracji |

Wynik #781 (`docs/reports/es-tuning-2026-12-19.md`, serwer demo, ES z uwierzytelnianiem z #773): konfiguracja chartu
został bez zmian. Wartości po #781 i PERF P4: sterta 3 GiB, limit 12 GiB, cache zapytań 20% sterty, `refresh_interval` 5 s, paczka 500, 24 repliki przy przebudowie,
domyślne pule wątków, cache i scalanie. Żadna inna wartość nie dała zysku ponad rozrzut powtórzeń przy spełnionych
kryteriach. Ograniczeniem serwera jest CPU węzła, nie ES:
- pełna przebudowa zajmuje cały procesor (W19 60–86 min zależnie od `steal`);
- masowa promocja przy 12 replikach `worker-indexing` spowalnia odczyty ponad W1; przy 4 replikach W1 trzyma;
- zmiana nazwy działu z 20% katalogu (W18) trwa 43 min przy 2 replikach i 26 min przy 4, ograniczona odczytami
  PostgreSQL z dysku; liczba replik w zwykłej pracy (dziś 2) jest decyzją właściciela.

Wąskie gardła programu PERF a kontrakt: sort list panelu po nazwie to wariant N; głębokie strony i fasety oraz koszt
listingu w ES nie wymagają pól, rozstrzyga je warstwa zapytań #1213 (fasety w osobnym żądaniu na natywnym request
cache) i strojenie #781.

## Dane demo

ES-INDEX wypełnia nowe pola danymi generatora i seeda, bez funkcji sklepu: marka i parametry produktów istnieją od
PRODUCT-DATA (`docs/features/product-data/spec.md`), a globalną listę parametrów filtrowalnych Catalog (D3) ES-INDEX
dodaje jako dane (migracja schematu) i wypełnia generatorem i seedem. Interfejs, API filtrów i zarządzanie listą
w panelu powstają w #1213. Promocje na kategorię tworzy generator.

Lista parametrów filtrowalnych to tabela `catalog_filterable_parameter`: klucz nazwy (`ProductParameter::keyOfName`,
małe litery po normalizacji tekstu) i nazwa w formie listy. Parametr produktu jest na liście, gdy jego klucz jest
kluczem wpisu, więc „zapach” produktu pasuje do wpisu „Zapach”, a token `attrs` niesie nazwę z listy: jedna wartość
fasety na parametr bez względu na wielkość liter w produktach. Wartość tokenu jest wartością parametru produktu.
Do czasu panelu (#1213) listę piszą tylko seed i generator (port `FilterableParameters`, DBAL `INSERT … ON CONFLICT
DO NOTHING`); w danych demo każdy parametr jest filtrowalny (`docs/features/demo-data/spec.md`, „Parametry
filtrowalne”). Indeks czyta listę raz na paczkę dokumentów, więc zmiana listy działa od następnego zapisu produktu;
tokeny istniejących dokumentów zmienia reindeks („Ryzyka”).

## Poza kontraktem

Kontrakt nie dodaje pól, których nie wymaga żaden przyjęty epik (D1: „Bez nowych mechanizmów na zapas”). Poza
kontraktem:

- pola ceny promocyjnej, okno czasu promocji i flaga „w promocji” (D1); filtr „w promocji”;
- pola liczbowe parametrów i filtrowanie parametrów po zakresach (D2); typy produktów i przypisanie parametrów do
  kategorii (D3);
- fonetyka, dodatkowe analizatory i „czy chodziło o…” (D4); podpowiedzi popularnych fraz i historia wyszukiwań (D5);
- wektory, ML i historia zakupów w produktach podobnych (D6);
- wyszukiwanie w sklepie po kodzie produktu, SKU i EAN (kod i SKU szuka tylko lista panelu, Z11); EAN i klasa
  podatkowa w dokumencie; sortowanie i filtr po ocenie
  (`rating` służy tylko do wyświetlania);
- aplikacyjny cache wyników i każdy nowy mechanizm cache albo unieważniania: zostają request cache Elasticsearcha
  i Varnish (D2, D5, D6).

## Ryzyka

- Limit 2 GiB przy stercie 1 GB zostawia najwyżej ok. 1 GiB na cache plików, a indeks 10 mln ma ponad 10 GB (gorące
  dane modelu według etapu A ok. 4,5 GB). Pomiar na limitach chartu będzie więc zależał od odczytów z dysku; raport
  podaje stan cache plików i odczyty, a warianty porównuje się w tych samych warunkach. Dobór sterty i limitu to #781.
- Wartości parametrów są wolnym tekstem (bez słownika, D4 PRODUCT-DATA): różne formy tej samej wartości tworzą osobne
  wartości fasety, a parametr o wartościach unikalnych dla produktu (np. waga) oznaczony jako filtrowalny mnoży tokeny
  i uruchamia ścieżkę przepełnienia (ponad 10 000 tokenów). Marka ma to samo ograniczenie co wartości osi.
- Zmiana zbioru parametrów filtrowalnych zmienia tokeny `attrs` wielu produktów: wymaga reindeksu produktów, które
  parametr mają.
- Nowe pola podnoszą rozmiar indeksu i czas przebudowy; W19 (60 min) po zmianie mierzy ES-INDEX.
- Wersja 6 zmienia definicję indeksu, więc wdrożenie na klaster to okno serwisowe M7 (`docs/features/search/spec.md`).
  Stary indeks (`dynamic: strict`) odrzuca dokumenty z `brand` i `attrs`, a wiadomości reindeksacji z tego czasu trafiają
  do `failed`. Kolejność: wdrożenie (migracja zakłada pustą listę parametrów filtrowalnych), potem `generate` albo seed,
  które wypełniają listę i kończą się przebudową indeksu, na końcu ponowienie `failed`. Sam `reindex` bez wypełnionej
  listy buduje dokumenty bez `attrs`.
