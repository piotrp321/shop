# SEARCH: wyszukiwarka i listing z filtrami

Punkt 4 „Zakresu MVP” z `docs/vision.md`: wyszukiwarka i listing kategorii z filtrami na Elasticsearch, mega menu
dla wielu działów, breadcrumby i SEO listingu.

Issues: #94. Model indeksu i zapytań: PERF-2 etap B programu wydajności
(`docs/features/performance-program/spec.md`, decyzje właściciela z 2026-11-26; pomiary modelu:
`docs/reports/perf-2-search-model-2026-11-25.md`), decyzje M1–M8.
Zakres: `apps/api/src/Catalog`, `infra/k8s/charts/shop`, `infra/k8s/environments`, `infra/k8s/README.md`, `load`, `apps/api/src/Cart/Infrastructure`, `apps/api/src/Pricing/Infrastructure`, `apps/api/src/Inventory/Infrastructure`, `apps/api/tests`, `apps/api/config`, `apps/api/fixtures/catalog.yaml`, `apps/api/openapi.json`, `apps/api/openapi-admin.json`, `apps/store/src/api/schema.d.ts`, `apps/admin/src/api/schema.d.ts`, `apps/store/src/catalog`, `apps/store/src/components/ui`, `apps/store/app`, `infra/docker-compose.yml`, `infra/elasticsearch`, `Makefile`, `.github/workflows/ci.yml`, `e2e/tests/catalog.spec.ts`, `e2e/tests/price-change.spec.ts`, `e2e/tests/stock-receipt.spec.ts`, `e2e/tests/cart-variants.spec.ts`, `e2e/tests/product-page.spec.ts`, `e2e/tests/search.spec.ts`, `e2e/tests/listing-filters.spec.ts`, `e2e/tests/site-header.spec.ts`, `e2e/support`, `docs/vision.md`, `apps/api/CLAUDE.md`, `apps/store/CLAUDE.md`, `docs/features/walking-skeleton/spec.md`, `docs/features/catalog-page-metadata/spec.md`, `docs/features/catalog-unknown-category/spec.md`, `docs/features/product-page/spec.md`, `docs/features/variants/spec.md`

Funkcja opiera się na stronie produktu (`docs/features/product-page/spec.md`): zdarzeniach `VariantPriceChanged`
i `StockLevelChanged`, Varnishu przed odczytami katalogu (`API_CATALOG_URL`), tagach `catalog` i `product-<id>`,
`storefront:cache:purge-all` na końcu `make seed` oraz stronie `/p<id>-<slug>` z `breadcrumb`, do której prowadzi kafelek.

## Cel i zakres

- Wyszukiwanie pełnotekstowe produktów po polsku (odmiana, brak polskich znaków, literówki) na stronie `/szukaj/<fraza>`,
  z polem wyszukiwania w nagłówku każdej strony.
- Listing z filtrami i sortowaniem na `/` (wszystkie produkty), `/<ścieżka>` (kategoria) i `/szukaj/<fraza>`: podkategorie,
  wartości osi wariantów (np. Kolor, Rozmiar), zakres ceny, „Tylko dostępne”; liczby produktów przy wartościach.
- Indeks Elasticsearch zawiera ceny i dostępność wariantów, aktualizowane po zdarzeniach z Pricing i Inventory.
- Adresy kategorii `/<ścieżka slugów>` (slug kategorii w Catalog), przekierowanie starych adresów po zmianie sluga albo
  przeniesieniu (`docs/features/storefront-urls/spec.md`).
- Mega menu działów w nagłówku, breadcrumby na listingu (z JSON-LD `BreadcrumbList`), metadane, adresy kanoniczne
  i `noindex` dla kombinacji filtrów.

Poza zakresem:
- docelowy wygląd listingu i menu (wygląd sklepu: `docs/features/store-design/spec.md`);
- „czy chodziło ci o”, historia wyszukiwań, wyszukiwanie po kodach;
- fasety i filtry marki oraz parametrów, podpowiedzi przy wpisywaniu i produkty podobne opisuje
  `docs/features/search-completeness/spec.md`;
- sortowanie po popularności (brak danych);
- `sitemap.xml`, `robots.txt`, JSON-LD `ItemList` listingu;
- edycja kategorii i przekierowania po zmianie sluga kategorii (kategorie powstają tylko w danych demo; CATALOG-ADMIN #95);
- treść marketingowa strony głównej poza hero i kafelkami działów (hero i kafelki działów w stanie domyślnym `/`: `docs/features/store-design/spec.md`, „Strona główna”).

## Decyzje

| # | Decyzja |
|---|---|
| S1 | Filtry: podkategorie, wartości osi wariantów (każda oś z wyników osobno), zakres ceny brutto (od–do, pełne złote), „Tylko dostępne”. Bez filtra marki. |
| S2 | Wartości różnych osi muszą należeć do jednego wariantu („czarne” i „42” = jest wariant czarny w rozmiarze 42); kilka wartości jednej osi to „lub”. „Tylko dostępne” i zakres ceny dotyczą tego samego wariantu i tylko wariantów możliwych do kupienia (cena, jaką pokazuje wybór wariantu na kafelku). Liczba przy wartości filtra to liczba wyników po jej dodaniu (przy osi z wyborem: po wybraniu tylko tej wartości tej osi). |
| S3 | Sortowanie: „Trafność” (domyślne przy wyszukiwaniu), „Nazwa A–Z” (domyślne na listingu), „Cena rosnąco”, „Cena malejąco” (po cenie „od” z kafelka, bez względu na filtry; produkty bez ceny na końcu), „Najnowsze” (po chwili pierwszej publikacji produktu malejąco, produkty nigdy nieopublikowane na końcu). |
| S4 | HTML listy `/`, wyszukiwarki `/szukaj/<fraza>` i strony kategorii `/<ścieżka>` (oraz ich kolejnych stron) jest w cache Varnisha pod kluczem ze znormalizowanego adresu (filtry w parametrach URL): `/` i `/szukaj/<fraza>` 30 s, kategoria 24 h z unieważnieniem zdarzeniem (`docs/features/frontend-cache/spec.md`); stary adres kategorii (przekierowanie) i nieznany (404) nie są zapisywane; bez danych klienta; render czyta API przez Varnisha. |
| S5 | SEO: indeksowane są tylko `/`, `/<ścieżka>` i ich kolejne strony bez filtrów, sortowania i frazy; każda inna kombinacja i cała wyszukiwarka ma `noindex, follow` i kanoniczny adres listingu bez filtrów. |
| S6 | Adres kategorii to ścieżka slugów od korzenia: `/turystyka/biwak/namioty`. Slug jest unikalny wśród rodzeństwa, nie globalnie. Stary adres kategorii (po zmianie sluga albo przeniesieniu) przekierowuje trwale na bieżący. |
| S7 | Mega menu: na szerokim ekranie pasek działów (kategorie główne), panel działu z kategoriami 2. poziomu i ich dziećmi (3. poziom) oraz linkiem „Wszystko z działu”; na wąskim ekranie przycisk „Menu” z rozwijaną listą trzech poziomów. Linki działów są w HTML każdej strony; poziomy 2 i 3 ładują się przy pierwszym otwarciu menu (`GET /api/menu`), więc nie ma ich w HTML. Głębsze poziomy przez podkategorie na stronie kategorii. |
| S8 | Wyszukiwanie: fraza 2–100 znaków; szuka w nazwie (z marką), nazwach kategorii produktu i krótkim opisie; wszystkie słowa muszą pasować poza polskimi słowami pomijanymi (`polish_stop`: „do”, „na”, „dla”, „z” itd.), więc „buty do biegania” znajduje buty z kategorii „Bieganie”; fraza z samych słów pomijanych nie znajduje niczego; tolerancja literówek; fraza krótsza niż 2 znaki: komunikat bez wyników. |
| S9 | Pola wyboru (osie, „Tylko dostępne”) i sortowanie działają od razu po zmianie; cena po Enter albo opuszczeniu pola; aktywne filtry jako lista do usunięcia pojedynczo i „Wyczyść filtry”; bez JavaScriptu formularz z przyciskiem „Pokaż wyniki”. |
| S10 | Drzewo kategorii do menu nie daje się pobrać: render strony katalogu kończy się wyjątkiem (500), którego Varnish nie zapisuje; podaje stary obiekt strony (grace do 1 h) albo 503 (`docs/features/frontend-cache/spec.md`, F4, F6). Strony poza katalogiem (koszyk, kasa, konto) renderują się według własnych zasad. |
| S11 | Świeżość list: nowy produkt w wynikach albo zmiana kolejności i przynależności do filtrów po zmianie ceny lub stanu jest widoczna najpóźniej po 60 s (TTL odpowiedzi listy w Varnishu), bez szerokiego tagu list czyszczonego po każdej aktualizacji indeksu. Strona produktu jest świeża od razu (PRODUCT-PAGE). |
| A1 | Ceny i dostępność w indeksie: Catalog dostaje port `ProductOfferFacts`, którego adapter jest w `Cart_Infrastructure` i woła Cart `GetProductOffers` (ta sama reguła „możliwy do kupienia” i cena „od” co na kafelku). Catalog nie zależy od Pricing, Inventory ani Cart. |
| A2 | Polska analiza tekstu przez oficjalną wtyczkę Elasticsearch `analysis-stempel`: własny obraz `infra/elasticsearch/Dockerfile` (`FROM` oficjalnego obrazu + instalacja wtyczki). |
| A3 | Kategoria dostaje slug w domenie Catalog (`CategorySlug`, unikalny wśród rodzeństwa); ścieżkę slugów liczy odczyt drzewa, bez kolumny w bazie. Nazwa osi wariantu nie może zawierać `:` (reguła `VariantAxes`, potrzebna formatowi filtra). |
| M1 | Model R: warunki i fasety liczone z pól produktu (tokeny), `nested` jednego poziomu tylko tam, gdzie cena musi należeć do tego samego wariantu co opcja. Równoważność z warunkiem „ten sam wariant” (S2) wynika z dwóch reguł domeny: wariant ma najwyżej 2 osie (`VariantAxes::MAX_AXES`), a krotki opcji wariantów jednego produktu są unikalne (`ProductVariants`, `DuplicateVariantValues`). Budowa dokumentu odrzuca produkt, który ich nie spełnia (`SearchIndexError`), zamiast liczyć go błędnie. Fasety osi i wartości przy oknie ceny z tokenów produktu (tabela „Jak liczone”) wymagają jeszcze dwóch niezmienników: wszystkie warianty produktu mają te same osie (`ProductDocumentBuilder` zapisuje każdemu jedną listę osi produktu) i wariant bez ceny nie jest kupowalny (tokeny `buy_*`, `buy_prices` i `variants.gross` widzą te same warianty: `ProductFacetTokens` nie liczy wariantu bez ceny jako kupowalnego). |
| M2 | Listing to dwa żądania API pobierane przez sklep równolegle (`docs/features/search-completeness/spec.md`, D1): strona (`GET /api/v1/products`: jedno `_msearch` z wyszukiwaniem strony i wyszukiwaniem liczby wyników `size: 0`) i fasety (`GET /api/v1/product-facets`: jedno `_msearch` z grupami agregacji pogrupowanymi według zestawu warunków, każda grupa `size: 0` z warunkami w `query`, i zakresem cen bez warunków opcji dwoma wyszukiwaniami „top 1”; z frazą jedno wyszukiwanie faset `size: 0` z grupami jako agregacjami). Fraza bez dokładnego trafienia daje w każdym z nich drugie takie żądanie z literówkami („Zapytanie”), tą samą regułą. Błąd którejkolwiek części `_msearch` to błąd całej odpowiedzi (503 albo 500), nigdy częściowe fasety. |
| M3 | Indeks ma zawsze 4 shardy: niezmiennik, nie ustawienie (stała `ProductIndexDefinition::SHARDS`, bez wartości chartu i bez zmiennej). Zapytania dają na nich wynik jednego indeksu: dokładne fasety i marki (`shard_size` 10 000 każdego `terms`) i ranking „Trafność” z globalnych statystyk słów (`dfs_query_then_fetch`); uzasadnienie i pomiar w „Ryzyka i ograniczenia”. Indeks jest posortowany po `sort_path` (ścieżka głównej kategorii), więc produkty jednej kategorii leżą obok siebie. |
| M4 | `refresh_interval` z parametru `SEARCH_REFRESH_INTERVAL` (domyślnie `1s`; w `prod` `5s` warunkowo, do potwierdzenia pomiarem W16 razem z PERF-6). Ustawienie dynamiczne: `catalog:search-index:setup` nadaje je istniejącemu indeksowi, bez przebudowy. Nie wchodzi do skrótu definicji. |
| M5 | Przebudowa nie gubi zapisów (W19a): na czas przebudowy nowy indeks ma drugi alias `<alias>-rebuild`, a każdy pojedynczy zapis idzie jednym `_bulk` do obu aliasów z wersją `external_gte`. |
| M6 | Wyszukiwania faset i zakresu cen listingu korzystają z natywnego request cache Elasticsearcha (`request_cache: true` w nagłówku wyszukiwania `_msearch`; unieważniany przy odświeżeniu); strona z trafieniami ma `request_cache: false` (wpis głębokiej strony ma setki KB i wypycha fasety, a powtórzenie tej samej strony przed odświeżeniem obsługuje Varnish); bez cache aplikacyjnego i bez materializowanych liczników faset (decyzja o licznikach po PERF-0). |
| M7 | Zmiana definicji indeksu nie blokuje wdrożenia: `catalog:search-index:setup` przy innym `definition_hash`, innej wersji formatu dokumentu (`_meta.document_version`) albo indeksie aliasu z inną liczbą shardów niż definicja wypisuje ostrzeżenie z instrukcją `catalog:reindex` i kończy się powodzeniem. Pozostałe odmowy `setup` bez zmian; przy aktywnym przebiegu przebudowy, którego indeks ma definicję i wersję formatu tego kodu, i aliasie na jednym indeksie `setup` kończy się powodzeniem bez zmian, a przy indeksie przebiegu innej wersji (wdrożenie niezgodne w trakcie przebudowy) odmawia (`docs/features/async-indexing/spec.md`). Na etapie demo przejście na nową definicję to okno serwisowe: wdrożenie, potem przebudowa; do jej końca listing nie działa poprawnie. Bez zgodności starej i nowej wersji i bez mechanizmu migracji. |
| M8 | Wymagania W8 i W9 bez zmian. Etap B nie buduje materializowanych faset; gdy pomiar na worf.pl pokaże, że model ich nie spełnia, etap kończy się raportem z wariantami i decyzją właściciela. |
| M9 | Sklep czyta wyłącznie przez alias `<alias>-published` (filtr `term` `status: published`, ten sam indeks co `<alias>`) i tylko wyszukiwaniem (`_msearch`, `_search`, `_count`): Elasticsearch nakłada filtr aliasu na każde wyszukiwanie, a odczyt po identyfikatorze (GET, `mget`) by go ominął. Nowy indeks aliasu ma oba aliasy od początku, `setup` dodaje brakujący alias opublikowany do indeksu aliasu, a przebudowa (synchroniczna i `--async`) przepina oba w jednym żądaniu `_aliases`. Czytelnicy, którzy muszą widzieć szkice (przebudowa poddrzewa kategorii, liczba dokumentów, zapisy), zostają na `<alias>`. Warunek `status: published` w zapytaniu zostaje. Test `ElasticsearchClientUsersTest` wymienia klasy z klientem Elasticsearcha (`docs/features/admin-queries/spec.md`, D13). |

## Przepływ danych

```
Varnish (HTML) → sklep (/, /szukaj/<fraza>, /<ścieżka>) → Varnish (API_CATALOG_URL) → GET /api/v1/categories, GET /api/v1/products
                                                                    (q, filtry, sort, fasety) → Elasticsearch
ProductCreated, ProductChanged ─────────────→ Catalog IndexProduct ──┐
VariantPriceChanged → Pricing_Infrastructure ┬→ Catalog ProductIndexing::reindex ─→ dokument: Catalog (DBAL)
StockLevelChanged  → Inventory_Infrastructure┘                        + ProductOfferFacts (adapter Cart → GetProductOffers)
make seed: catalog → pricing → ordering → inventory → catalog:reindex → storefront:cache:purge-all
```

## Catalog: slug kategorii (A3, S6)

- `CategorySlug` (`Catalog_Domain`): format: małe litery `a-z`, cyfry, pojedyncze myślniki, bez
  myślnika na początku i końcu, 1–60 znaków. `Category::createRoot`, `createChild` i `reconstitute` przyjmują slug.
- Unikalność wśród rodzeństwa pilnuje handler `CreateCategory` (`CategorySlugTaken`, `Conflict`) i unikalne indeksy
  w bazie: `(parent_id, slug)` oraz częściowy `(slug) WHERE parent_id IS NULL`. Unikalność ścieżki wynika z nich.
- Kolumna `catalog_category.slug` jest `NOT NULL`; migracja wypełnia istniejące wiersze identyfikatorem kategorii
  (UUID spełnia format i jest unikalny). Dane demo (`fixtures/catalog.yaml`) mają `slug` w każdym węźle, a loader
  demo przekazuje go do `CreateCategory`.
- `CategoryNode` ma `slug` i `path` (slugi od korzenia połączone `/`, liczone w rekursji `GetCategoryTreeHandler`).
  Ten sam schemat zwracają `GET /api/v1/categories` (sklep, `openapi.json`) i `GET /api/v1/admin/categories`
  (panel, `openapi-admin.json`).
- `GET /api/v1/products/{publicId}` (PRODUCT-PAGE): każdy element `breadcrumb` ma `path` (z `CategoryPath` i slugów
  przodków).
- Sklep rozwiązuje `/<ścieżka>` po drzewie z `GET /api/v1/categories`.

## Catalog: nazwa osi bez dwukropka (A3)

- `VariantAxes::fromList` odrzuca nazwę zawierającą `:` (`InvalidVariantAxes`), bo filtr osi w API ma format
  `<oś>:<wartość>`. Dane demo nie mają takich nazw.

## Catalog: indeks wyszukiwania

### Dokument

Pola dokumentu istotne dla obecnych zapytań (`ProductIndexDefinition`, `dynamic: strict`). Wszystkie pola dokumentu
w wersji 6, także `brand`, `attrs`, `suggest` i `typo` dla #1213, opisuje `docs/features/es-index/spec.md`, „Dokument”.
Z `_source` są wykluczone pola, których odczyt dokumentu nie używa: klucze sortu, tokeny i ceny do filtra (indeks
przebudowuje się zawsze z bazy):

| Pole | Typ | Treść |
|---|---|---|
| `name` | `text` z analizatorem `polish_text`, podpola `name.sort` (`keyword` z normalizerem: małe litery, `asciifolding`), `name.folded` i `name.ng` (`text`, `norms: false`, analizator `name_ngram`: tokenizer `ngram` 2–3 znaki z `token_chars: []`, filtr `lowercase`; fraza listy panelu jako `match_phrase`, `docs/features/admin-queries/spec.md`, D15) | nazwa |
| `category_names` | `text` z `polish_text`, podpole `folded` | nazwy kategorii produktu i ich przodków |
| `short_description` | `text` z `polish_text`, podpole `folded` | krótki opis |
| `variants` | `nested` (jeden poziom) | jeden obiekt na wariant: `gross` (`long`, brak przy braku ceny), `purchasable` (`boolean`), `options` (`keyword`, pary `<oś>␟<wartość>`, separator U+001F), `axes` (`keyword`, `index: false`, osie wariantu). Czytane tylko przez warunki i agregacje, w których cena musi należeć do tego samego wariantu co opcja, i przez fasetę osi z kilkoma wartościami jednej osi |
| `facets` | `keyword`, poza `_source` | tokeny produktu do warunków i faset jednym przejściem: `#<id>` każdej kategorii z `category_ancestor_ids`, `@<oś>` każdej osi wariantów, `<oś>␟<wartość>` każdej opcji wariantów, `$`, gdy produkt ma wariant możliwy do kupienia |
| `buy_facets` | `keyword`, poza `_source` | to samo z samych wariantów możliwych do kupienia (bez `$`); pusta lista bez takiego wariantu |
| `pair_any`, `pair_buy` | `keyword`, poza `_source` | dla wariantu z opcjami x i y (dwie osie) tokeny `x␞y`, `y␞x`, `x␞@<oś y>`, `y␞@<oś x>` (separator U+001E); `pair_buy` tylko z wariantów możliwych do kupienia |
| `purchasable` | `boolean` | produkt ma wariant możliwy do kupienia |
| `buy_prices` | `long`, bez `doc_values`, poza `_source` | różne ceny wariantów możliwych do kupienia; tylko filtr zakresu ceny |
| `from_gross` | `long` | cena „od” (najniższa cena wariantów możliwych do kupienia); brak, gdy produkt nie ma takiego wariantu |
| `max_gross` | `long` | najwyższa cena wariantów możliwych do kupienia; brak jak wyżej |
| `sort_path` | `keyword`, nieindeksowane (`index: false`) | identyfikatory ścieżki głównej kategorii od korzenia połączone `/`; klucz sortowania indeksu (M3) |
| `status` | `keyword` | `published` albo `draft`; każde zapytanie sklepu dopasowuje tylko `published` |
| `published_at` | `long` (mikrosekundy) | chwila pierwszej publikacji (`catalog_product.first_published_at`); sortowanie „Najnowsze”; brak, gdy produkt nigdy nie był opublikowany |
| `id_hi`, `id_lo` | `long` (`index: false`, doc values, wykluczone z `_source`) | 16 bajtów `id` jako dwie liczby ze znakiem z odwróconym bitem znaku, więc kolejność par jest kolejnością `id`: klucz remisu sortowania listingu (porównanie dwóch liczb zamiast tekstu UUID) |
| `name_order`, `updated_at`, `has_images`, `product_version` | `keyword` (indeksowane, doc values), `long` (mikrosekundy), `boolean`, `long` (`index: false`) | pola listy produktów panelu: klucz sortu nazwy (`ProductNameOrder`, wykluczony z `_source`), chwila zmiany, lista zdjęć niepusta, wersja produktu z bazy (`docs/features/admin-queries/spec.md`, „Lista produktów z indeksu wyszukiwania”); sklep ich nie czyta |

Pozostałe pola (`id`, `version`, `public_id`, `main_category_id`, `category_ids`, `category_ancestor_ids` z filtrem
kategorii, `main_image`) służą do filtra kategorii i do wyświetlenia listy.

- Tokeny i ich składnię buduje jedna klasa w `Catalog_Infrastructure` (`ProductFacetTokens`), z której korzystają
  zapis dokumentu (`ProductIndexDefinition::source`) i zapytania; `ProductDocument` dostaje ścieżkę głównej kategorii
  (`mainCategoryPath`) z migawki. Odczyt tokenu: zawiera U+001F → opcja; inaczej `#` → kategoria, `@` → oś, `$` →
  dostępność. Oś i wartość nie zawierają znaków sterujących (reguła tekstów `Text::hasForbiddenCharacters`, w tym
  U+001E i U+001F), więc separatory są jednoznaczne; `#`, `@`, `$` i znaki wyrażeń regularnych w nazwach osi
  i wartościach są dozwolone, a zapytania z prefiksem (`include` w `terms`) ucieczkują każdy znak poza literą i cyfrą.
- Budowa dokumentu kończy się `SearchIndexError` z identyfikatorem produktu (przebudowa kończy się błędem, alias
  zostaje na starym indeksie; wiadomość reindeksacji trafia do `failed`), gdy wariant ma więcej niż 2 opcje, dwa warianty produktu mają tę samą krotkę opcji albo oś, wartość albo
  parametr z listy parametrów filtrowalnych zawiera U+001E lub U+001F (dane zapisane przed regułą tekstów).

- Analizator `polish_text`: tokenizer standardowy, `lowercase`, `polish_stem` (wtyczka `analysis-stempel`, A2),
  `asciifolding`. Podpola `folded`: tokenizer standardowy, `lowercase`, `asciifolding` (bez stemmera):
  łapie frazy bez polskich znaków i formy, których stemmer nie sprowadza. Fraza jest analizowana analizatorami
  wyszukiwania (`search_analyzer`) z filtrem `polish_stop` przed stemmerem i przed `asciifolding`
  (`polish_search`, `folded_search`); indeks zostaje bez zmian, więc słowo pomijane w opisie dalej jest w indeksie,
  ale fraza go nie wymaga. Na danych `make seed` „buty do biegania” dawało przed zmianą 0 wyników, a „buty biegania”
  12 (`operator: and` wymagał słowa „do”).
- `options`, `axes` i tokeny: te same pary oś–wartość, dokładnie jak w Catalog (bez zmiany wielkości liter); osie
  i wartości nie mają identyfikatorów, więc indeks używa ich nazw. Wariant domyślny (produkt bez osi) ma puste
  `options` i `axes`, a produkt bez osi nie ma tokenów `@` ani opcji. Pola pochodne (`axes`, tokeny, `purchasable`,
  `buy_prices`, `max_gross`) są zapisywane przy zapisie dokumentu, nie są czytane z powrotem. `sort_path` nie wynika
  z innych pól, więc `ProductDocument` go nosi (`mainCategoryPath`) i odczyt go zwraca.
- `gross`, `purchasable` i `from_gross` pochodzą z portu `ProductOfferFacts` (A1). Reguła „możliwy do kupienia”
  (`VariantOffer::isPurchasable`: cena istnieje i `available > 0`) i cena „od” (`ProductOfferSummary`) są tylko w Cart,
  więc indeks liczy je tak samo jak kafelek.
- Szkic (CATALOG-ADMIN) ma w indeksie dokument jak każdy produkt, ze statusem `draft` i wersją: trwały tombstone.
  Dokumentów się nie usuwa, więc wersja szkicu chroni przed spóźnionym zapisem starszego stanu bez limitu czasu (bez
  zależności od `index.gc_deletes`), a liczba dokumentów zostaje równa liczbie produktów (statystyki panelu). Fakty
  oferty szkicu są puste (Catalog ukrywa jego warianty przed ofertą sklepu), więc jego dokument nie ma cen.
- Zmiana definicji zmienia `definition_hash`, a zmiana formatu dokumentu `DOCUMENT_VERSION`
  (`docs/features/async-indexing/spec.md`, „Wersja formatu dokumentu”), więc `catalog:search-index:setup` na istniejącym indeksie ostrzega
  i podaje instrukcję `catalog:reindex` (M7, „Ryzyka”).

### Port `ProductOfferFacts` (A1)

- `Catalog_Application`: `ProductOfferFacts::of(list<productId>): array<productId, ProductFacts>`,
  `ProductFacts {fromGross: ?int, variants: array<variantId, VariantFacts {gross: ?int, purchasable: bool}>}`. Produkt nieobecny
  w wyniku: brak cen i nic do kupienia; wariant Catalog nieobecny w faktach: bez ceny, niemożliwy do kupienia.
- Adapter w `Cart_Infrastructure` woła Cart `GetProductOffers` na `query.bus` paczkami po
  `GetProductOffers::MAX_BATCH_PRODUCTS` (1000), więc paczka indeksu to jedno zapytanie. Deptrac: `Cart_Infrastructure`, `Pricing_Infrastructure`
  i `Inventory_Infrastructure` mogą zależeć od `Catalog_Application`; Catalog nie importuje Cart, Pricing ani Inventory
  w żadnej warstwie. W czasie działania powstaje cykl wywołań
  Catalog → Cart → Catalog przez szyny (świadomie przyjęty kompromis).

### Zapis i kolejność

- Usługa `ProductIndexing` (`Catalog_Application`): `reindex(productId)` czyta aktualny stan (DBAL Catalog +
  `ProductOfferFacts`) i zapisuje dokument każdego produktu, szkic ze statusem `draft`; produkt, którego nie ma
  w bazie, daje wynik „brak produktu”. Nie idzie
  przez `command.bus` (tylko czyta bazę, więc bez transakcji `doctrine_transaction`).
- Wersja dokumentu: znacznik czasu w mikrosekundach pobrany przed odczytem stanu, `version_type=external_gte`.
  Odczyt rozpoczęty później widzi co najmniej te same zatwierdzone dane, więc przy dwóch równoległych obsługach
  wygrywa nowszy odczyt; starszy zapis to wynik „przestarzały”. Dotyczy to też statusu: spóźniony zapis odczytu
  opublikowanego produktu po nowszym zapisie szkicu (i odwrotnie) jest przestarzały, a dokument zostaje w nowszym
  stanie; powtórzony zapis tej samej wersji jest przyjęty.
- `ProductSearchSource` czyta migawkę produktu, w tym status, warianty (`variantId`, wartości osi) i nazwy kategorii.
- Przebudowa (`catalog:reindex`) indeksuje wszystkie produkty, także szkice, i pobiera fakty ofert dla każdej paczki
  produktów; błąd faktów przerywa przebudowę.
- Przebudowa wypełnia nowy indeks z wyłączonym odświeżaniem (`refresh_interval` `-1`): indeks jest tworzony z tym
  ustawieniem, a `verify` ustawia interwał z `SEARCH_REFRESH_INTERVAL` (M4) przed jawnym `refresh`, sprawdzeniem
  zdrowia, liczby dokumentów i skrótu definicji, czyli przed przepięciem aliasu. Skrót definicji obejmuje mapping,
  analizę i sortowanie indeksu (ustawienie statyczne: zmiana wymaga przebudowy), a nie obejmuje shardów, replik ani
  interwału odświeżania. Indeks z
  `catalog:search-index:setup` dostaje interwał z parametru, a `setup` na istniejącym indeksie ustawia go, gdy jest
  inny.

#### Zapisy w trakcie przebudowy (W19a, M5)

- Przebudowa tworzy nowy indeks razem z aliasem `<alias>-rebuild` (jedno żądanie, przed odczytem pierwszej paczki)
  i zdejmuje go w tym samym żądaniu `_aliases`, które przepina `<alias>` i `<alias>-published` (M9). Nieudana przebudowa usuwa nowy indeks razem
  z aliasem. Po awarii procesu alias zostaje na osieroconym indeksie (wypisuje go `setup`), więc zapisy trafiają tam
  bez szkody; `setup` (pod blokadą, więc gdy żadna przebudowa nie trwa) i kolejna przebudowa najpierw zdejmują
  `<alias>-rebuild` z każdego indeksu (najwyżej jedna przebudowa naraz: blokada przebudowy).
- `ProductIndexer` zapisuje dokument jednym `_bulk` z dwiema pozycjami `index` (`require_alias: true`, ta sama wersja
  `external_gte`): najpierw do `<alias>-rebuild`, potem do `<alias>`. Pozycja do `<alias>` ma dzisiejsze znaczenie (zapisany,
  przestarzały, błąd przejściowy albo trwały). Pozycja do `<alias>-rebuild`: 404 `index_not_found_exception` (aliasu
  nie ma, bo nie trwa przebudowa) i 409 (w nowym indeksie jest nowsza wersja) są pomijane; każdy inny błąd tej pozycji
  kończy zapis błędem przejściowym albo trwałym jak pozycja główna: przejściowy ponawia wiadomość (powtórzenie obu
  pozycji jest nieszkodliwe dzięki wersji), trwały kieruje ją od razu do `failed`. Zachowanie `_bulk` z `require_alias` w pozycji i brakującym aliasem (404 tylko tej
  pozycji, bez tworzenia indeksu) sprawdzone na Elasticsearch 9.4.0.
- Dlaczego nic nie ginie: alias powstaje przed odczytem pierwszej paczki, a `ProductIndexing` czyta bazę przed
  zapisem. Zmiana zatwierdzona, zanim alias powstał, jest w odczycie przebudowy; zmiana zatwierdzona później wywołuje
  reindeksację (zdarzenie po zatwierdzeniu), której zapis trafia do obu indeksów. Kolejność zapisu paczki i zapisu
  pojedynczego rozstrzyga wersja (jak w „Zapis i kolejność”), więc nowszy odczyt wygrywa w obu indeksach.
- Tworzenie produktu w trakcie przebudowy jest odrzucane (409 `search-rebuild-running`, `SearchIndexRebuildRunning`):
  produkt utworzony po odczycie swojej paczki byłby w nowym indeksie dokumentem, którego paczki nie policzyły, a
  weryfikacja wymaga dokładnej równości. `CreateProduct` przed czymkolwiek bierze współdzieloną blokadę doradczą
  transakcji na kluczu blokady przebudowy (`pg_try_advisory_xact_lock_shared`), a przebudowa i `setup` biorą ten klucz
  na wyłączność (`pg_try_advisory_lock`), więc wykluczają się bez okna wyścigu: tworzenie trwające w chwili startu
  przebudowy kończy się przed nim (przebudowa albo `setup` odmawia jak przy innej przebudowie i ponawia się je), a
  rozpoczęte w trakcie przebudowy jest odrzucane. Przebudowa asynchroniczna trzyma blokadę tylko przy starcie, więc
  obie metody `PostgresSearchIndexRebuildLock` odmawiają też przy aktywnym przebiegu (`catalog_search_rebuild_run`
  bez `finished_at`), czytanym osobnym zapytaniem po wzięciu blokady. Zmiana, publikacja i wycofanie produktu nie dodają dokumentu, więc
  zostają dozwolone. Tworzenie produktów w trakcie przebudowy bez odmowy: #979.
- Zapis pojedynczy w chwili przepięcia aliasu. Przepięcie (`_aliases`) jest atomowe, a `_bulk` rozwiązuje aliasy
  wszystkich pozycji w jednym stanie klastra, przed zapisem na shardach. Źródło (Elasticsearch 9.4.0, tag `v9.4.0`):
  `server/src/main/java/org/elasticsearch/action/bulk/BulkOperation.java`, `doRun()` (l. 189–196) pobiera stan klastra
  raz i przekazuje go do `groupRequestsByShards` (l. 293–322), które z jednego `ProjectMetadata` sprawdza
  `require_alias` (l. 316, 766–776) i rozwiązuje alias każdej pozycji; ponowienie przy blokadzie klastra (l. 723–764)
  przelicza całe żądanie od nowa. Pozycja z `require_alias` nigdy nie tworzy indeksu (`TransportBulkAction.java`,
  l. 323–330). Indeks usunięty po rozwiązaniu aliasu daje 404 `index_not_found_exception` z nazwą tego indeksu
  (`TransportReplicationAction.java`, l. 900–924), a brak aliasu z `require_alias` ten sam typ z nazwą aliasu, więc
  pozycja główna odróżnia błąd przejściowy od trwałego po nazwie w błędzie. Oba aliasy są więc zawsze rozwiązane
  w tym samym stanie, a kolejność pozycji w żądaniu nie ma wpływu na rozwiązanie aliasów (pozycja przebudowy jest
  pierwsza, ale poprawność od tego nie zależy). Przypadki:
  - Oba aliasy rozwiązane przed przepięciem: dokument trafia do nowego indeksu po jego nazwie, a do starego tylko
    przez pozycję główną.
  - Oba po przepięciu: pozycja przebudowy dostaje 404 i jest pominięta, a główna trafia do nowego indeksu.

  Przebudowa usuwa stary indeks po przepięciu. Pozycja główna rozwiązana do starego indeksu, który zniknął przed
  zapisem (`index_not_found_exception`), jest więc błędem przejściowym: wiadomość jest ponawiana i zapisuje aktualny
  stan przez `<alias>`. Nie trafia do `failed`.
- Paczki przebudowy zapisują do nowego indeksu po jego nazwie fizycznej, nie przez alias. Alias przebudowy służy
  tylko zapisom pojedynczym (`ProductIndexer`).
- Paczka przebudowy z pozycją przestarzałą (409: zapis pojedynczy był nowszy) jest poprawna; pozycje przejściowe są
  ponawiane jak dziś, a pozycja trwale odrzucona kończy przebudowę błędem (nowy indeks usunięty, alias bez zmian;
  ponowienie to kolejne uruchomienie przebudowy od początku).
- Wiadomość, która wyczerpała ponowienia w trakcie przebudowy, jest w `failed` (W13 wymaga 0); jej ponowienie
  (`app:messaging:failed-retry`) zapisuje aktualny stan do indeksu aktywnego.
- Katalog nie usuwa produktów (szkic to dokument `draft`), więc przebudowa nie ma usunięć do przeniesienia. Te same
  zasady obejmują reindeksację kategorii (paczki `ProductIndexing`).
- Zapis paczki (`ElasticsearchSearchIndexMaintenance::write`) ponawia to, co zawiodło przejściowo: pozycje odrzucone
  jako przejściowe (429, `es_rejected_execution_exception`, 502, 503, 504, czyli to, co `ElasticsearchErrorClassifier`
  uznaje za `SearchUnavailable`) oraz całe żądanie, które zakończyło się takim błędem albo przekroczeniem czasu.
  Prób jest najwyżej 5 (łącznie z pierwszą), a odstęp rośnie dwukrotnie: 1, 2, 4 i 8 s (`retryBaseDelayMs`, w testach
  podmieniany `sleeper`). Ponowienie obejmuje tylko pozycje, które jeszcze nie zostały zaindeksowane, a wersja
  `external_gte` sprawia, że powtórzenie dokumentu, który przekroczone żądanie zdążyło zapisać, jest nieszkodliwe.
  Pozycja przestarzała (409: zapis pojedynczy przez alias przebudowy był nowszy) jest poprawna i nie jest ponawiana.
  Pozycja trwale odrzucona nie jest ponawiana: przebudowa kończy się jak przy każdym innym błędzie. Po wyczerpaniu prób wynik zawiera pozycje przejściowe
  z informacją o liczbie prób (albo żądanie kończy się `SearchUnavailable`), a przebudowa kończy się porażką: nowy
  indeks jest usuwany, a alias zostaje na poprzednim. Każde ponowienie trafia do logu (`warning`). Zapis przez
  `ProductIndexer` (pojedyncze dokumenty) tego nie dotyczy.
- Każda zapisana paczka przebudowy loguje (`info`, „Search index rebuild progress.”) indeks, liczbę dokumentów
  zapisanych do tej pory i ich tempo (`documents_per_second`, średnie od początku wypełniania; `null`, gdy minęło
  0 s). Oba logi (postęp i ponowienia) idą kanałem Monologa `search_rebuild`, który w `prod` trafia na stderr jako JSON od
  `info`, poza buforem `fingers_crossed` (ten zachowuje tylko logi żądań zakończonych błędem, a `catalog:reindex` nie loguje
  błędu), więc są widoczne także przy udanej przebudowie.

### Wyzwalacze

- `ProductCreated` i integracyjne `ProductChanged` (edycja, publikacja, wycofanie, CATALOG-ADMIN) → `IndexProduct`
  (handler deleguje do `ProductIndexing`; „brak produktu” kończy się `failed`: katalog nie ma usuwania, więc to
  niespójność, a nie powód do ponowienia). Produkt utworzony jako szkic ma od `ProductCreated` dokument `draft`, po
  publikacji dokument `published`.
- `Pricing_Infrastructure`: `RefreshProductOnPriceChange` na `VariantPriceChanged` (transport `events`) to handler
  wsadowy (do 100 zdarzeń, najstarsze czeka najwyżej ok. 1 s od pierwszej wiadomości wsadu, `BoundedWaitBatch`):
  `productId` z Catalog `GetVariants` (jedno zapytanie na wsad), `ProductIndexing::reindexEach` (jeden `_bulk`
  produktów bez powtórzeń; przy błędzie trwałym zapis po jednym, żeby wskazać zawodzące produkty), potem jedno
  unieważnienie produktów wsadu w cache sklepu (`StorefrontCatalogCache::invalidateProducts`: strony produktów po id
  i slugu, kategorie do okna listingów; PURGE częściami do 4 KB nagłówka, frontend-cache F12). Unieważnienie
  idzie także po błędzie indeksu (strony nie pochodzą z indeksu), a błąd jest rzucany po nim. Wariant nieznany
  Catalogowi albo „brak produktu”: zdarzenie obsłużone. Błąd przejściowy (ES, oferta) → ponowienie całego wsadu,
  trwały → do `failed` tylko zdarzenia zawodzącego produktu. `ReindexProductOnPromotionChange` na `PromotionPricesChanged` (transport `events`) tak
  samo, ale `productId` jest w zdarzeniu, bez `GetVariants` (zdarzenie z niepoprawnym id idzie samo do `failed`).
- `Review_Infrastructure`: `RefreshProductOnRatingChange` na `ProductRatingChanged` tak samo wsadowo, z `productId`
  ze zdarzenia.
- `Inventory_Infrastructure`: `RefreshProductOnStockLevelChange` na `StockLevelChanged`, tak samo wsadowo, ale
  reindeksuje tylko produkty z wariantem, który przeszedł z albo do `out_of_stock` (unieważnia wszystkie dotknięte): dokument niesie tylko to, czy wariant można kupić, więc przejście
  `in_stock`↔`low_stock` tylko unieważnia cache. Zdarzenie bez `previousLevel` (poprzednia wersja kodu) reindeksuje.
- Zdarzenia ze źródła `seed` te handlery potwierdzają bez reindeksacji: `make seed` po seedach katalogu, cen, zamówień
  i stanów uruchamia `catalog:reindex` (synchronicznie), a dopiero potem `storefront:cache:purge-all`. Indeks jest pełny przed końcem
  `make seed`, a ok. 2 tys. zdarzeń seeda nie zajmuje workera.
- Handler reindeksacji i konsument unieważniania są niezależne. Lista sklepu może przez kilka sekund po purge pokazać
  produkt w starym zestawie wyników filtra (indeks jeszcze nie zaktualizowany); cena i dostępność na kafelku pochodzą
  z oferty, nie z indeksu.

## Catalog: `GET /api/v1/products` (wyszukiwanie, filtry, fasety)

Operacja `listProducts` (ścieżka objęta Varnishem i tagami z PRODUCT-PAGE). Wszystkie parametry opcjonalne,
w formacie, który wygenerowany klient (`openapi-fetch`, domyślny serializer: tablica jako powtarzany parametr,
jak `productId` w `/api/v1/product-offers`) wysyła bez zmian:

| Parametr | Walidacja (400 z `violations`) | Znaczenie |
|---|---|---|
| `category` | UUID w dowolnej wielkości liter (handler używa postaci kanonicznej, małymi literami, do sprawdzenia, faset i zapytania); nieznana kategoria: 404 | kategoria z podkategoriami |
| `q` | reguła tekstów (`docs/features/api-input-contract/spec.md`, T1–T4): 2–100 znaków po przycięciu białych znaków i znaków niewidocznych z końców; znak sterujący albo separator linii to „Szukana fraza zawiera niedozwolone znaki.” | fraza (S8), szukana po przycięciu |
| `option` | powtarzany `<oś>:<wartość>` (podział na pierwszym `:`), do 50 wpisów, do 5 różnych osi; oś 1–30, wartość 1–40 znaków; forma `option[]` jest odrzucana | wartości osi (S2) |
| `priceMin`, `priceMax` | napis z samych cyfr (do 12), grosze, `priceMin ≤ priceMax` | zakres ceny brutto (S2) |
| `available` | `true` | tylko produkty z wariantem możliwym do kupienia (S2) |
| `sort` | `relevance` (tylko z `q`), `name`, `price_asc`, `price_desc`, `newest` | domyślnie `relevance` z `q`, inaczej `name` |
| `page`, `perPage` | `page` ≥ 1, `perPage` 1–48 (domyślnie 24) | strona wyników |

### Zapytanie

- `query`: status (filtr `term` `status: published`, zawsze), `category` (filtr `term` na `category_ancestor_ids`)
  i fraza. Status jest w `query`, więc wyniki, `total` i każda agregacja (fasety, `availableCount`, `price`) widzą
  tylko produkty opublikowane. Bez frazy same filtry. Fraza najpierw dokładnie, a z literówkami tylko wtedy, gdy
  dokładnie nie pasuje do żadnego produktu; w obu wszystkie słowa muszą pasować:
  - dokładnie: `multi_match` typu `cross_fields`, `operator: and` na `name^3`, `name.folded^3`, `category_names^2`,
    `category_names.folded^2`, `short_description`, `short_description.folded` (słowa także w różnych polach);
  - z literówkami (zapas): typ `cross_fields` nie przyjmuje `fuzziness`, więc `multi_match` typu `most_fields` na
    podpolach `folded` z tymi samymi wagami, `operator: and`, `fuzziness: AUTO`, `prefix_length: 1`,
    `max_expansions: 20`; tu `operator: and` działa w obrębie jednego pola, więc fraza z literówką trafia, gdy
    wszystkie jej słowa są w jednym polu.
- O zapasie decyduje liczba produktów, do których fraza pasuje dokładnie w zakresie `query` (status, kategoria), bez
  warunków wariantu (trafienia wyszukiwania faset; bez warunków wariantu to `total`). Przy 0 cały listing
  (strona, `total`, fasety, zakres ceny i dalsze wyszukiwania przepełnienia) liczy się drugi raz z literówkami, więc
  odpowiedź pochodzi w całości z zapytania, które dało wyniki. Warunki wariantu (osie, cena, dostępność) nie przełączają
  trybu, więc liczba przy wartości fasety zostaje `total` po jej wybraniu (S2): fraza z dokładnymi trafieniami, które
  odpadają przez warunki, daje pustą listę, nie produkty z literówką. Fraza z dokładnymi trafieniami nie pokazuje
  produktów pasujących tylko z literówką. Powód: gałąź literówek na częstym słowie trafia prawie te same produkty co
  dokładna, a kosztuje 16–45% czasu wyszukiwania (mediany `took` na 10 mln produktów, B15 programu wydajności); fraza
  bez dokładnego trafienia kosztuje dodatkowo puste wyszukiwanie dokładne.
- Ranking: nazwa > kategoria > opis (wagi pól).
- Koszt zapytania ograniczają: fraza do 100 znaków, `prefix_length` i `max_expansions` gałęzi literówek, limity
  `option` i okno wyników.
- Warunek wariantu (S2: wszystkie warunki dotyczą tego samego wariantu) to zapytanie na polach produktu (M1), „kup.”
  = przy `available` albo cenie:
  - bez osi: brak warunku, a z „kup.” `term` `purchasable`;
  - jedna oś (jedna albo kilka wartości): `terms` na `facets` (z „kup.”: `buy_facets`) z tokenami `<oś>␟<wartość>`;
  - dwie osie: `terms` na `pair_any` (z „kup.”: `pair_buy`) z tokenami `x␞y` każdej pary wybranych wartości;
  - trzy i więcej osi: brak wyników (wariant ma najwyżej 2 osie);
  - cena: `range` na `buy_prices`; razem z osią dodatkowo zapytanie `nested` na `variants` (opcje, `purchasable`
    i `gross` w zakresie w jednym wariancie), zawężone już warunkami na polach produktu.
- Warunek wariantu jest w `query` żądania wyników (bez agregacji w tym żądaniu), więc `post_filter` nie jest
  potrzebny. Listing bez frazy: każda grupa faset ma własny zestaw warunków w swoim `query` (M2). Listing z frazą:
  po stronie jedno wyszukiwanie faset `size: 0` z samą frazą (i kategorią) w `query`, a każda grupa faset, zakres
  ceny i `total` (warunki strony) to jego agregacje `filter` (`total` to liczba produktów grupy faset o warunkach strony, gdy taka jest); zapas z literówkami to drugie takie `_msearch`. Warunek
  wariantu jest w `filter`, więc nie zmienia oceny trafności ani kolejności strony. Powód podziału: wyszukiwanie
  z agregacjami i stroną naraz ocenia każde trafienie frazy, a wyszukiwanie `size: 0` tylko je filtruje; strona bez
  liczenia ocenia tylko trafienia, które mogą wejść na stronę, a wyszukiwanie faset nie zależy od strony ani sortu,
  więc kolejne strony i sorty biorą je z request cache (pomiar: opis PR podziału, linia bazowa
  `docs/reports/es-profiling-2026-12-05.md`).
- Produkt bez wariantu możliwego do kupienia (`from_gross` brak) jest w wynikach bez `priceMin`, `priceMax`
  i `available`; którykolwiek z nich go wyklucza. Nie wchodzi do `facets.price`.
- Sortowanie: `relevance` → `_score`, potem `name.sort`, `id`; `name` → `name.sort`, `id`; `price_asc`/`price_desc` →
  `from_gross` (brakujące na końcu), potem `name.sort`, `id`; `newest` → `published_at` malejąco (brakujące na końcu),
  potem `name.sort`, `id`. Remis rozstrzyga para `id_hi`, `id_lo` (ta sama kolejność
  co `id`, a porównanie liczb zamiast tekstu jest tańsze; raport
  `docs/reports/es-listing-stage-2-2026-12-03.md`). Indeks poprzedniej definicji (bez tych pól, do przebudowy po
  wdrożeniu) sortuje je jako brakujące (`unmapped_type: long`), więc remis rozstrzyga shard i numer dokumentu w shardzie: przy
  stałych shardach, bez replik i bez zapisów (stary indeks `strict` odrzuca każdy dokument z nowymi polami) kolejność
  jest stała między stronami. Kolejność remisów zmienia się raz przy wdrożeniu i raz przy przepięciu aliasu. Klucz `id`
  za parą tego nie zmienia, a kosztuje: Lucene kopiuje wartość każdego klucza dla każdego kandydata (pomiar w raporcie).
- Okno wyników to 10 000 (`index.max_result_window`): strona zaczynająca się za oknem jest pusta z prawdziwym `total`.
  `ProductPage` ma `pageCount`, liczbę stron osiągalnych w oknie (`ceil(min(total, okno) / perPage)`, 0 bez wyników);
  okno zna tylko adapter wyszukiwarki (`maxResultWindow`). Sklep czyta listę bez liczby wyników (`count=false`,
  `total` i `pageCount` to `null`) i bierze `total` oraz `reachable` z faset tego samego listingu, a liczbę stron
  dzieli z `reachable` przez `perPage` (zaokrąglenie w górę, jak w API); pokazuje „Strona X
  z liczby stron”, „Następna” tylko przed stroną `pageCount`, „Poprzednia” ze strony za końcem prowadzi do `pageCount`,
  a licznik produktów pokazuje `total`. Odpowiedź bez liczbowego `pageCount` daje listing bez paginacji.
  `total` jest dokładny i uwzględnia warunek wariantu. Listing bez frazy liczy go w grupie faset z warunkami strony
  (wyszukiwanie `size: 0`, `track_total_hits: true`; gdy żadna faseta nie ma tych warunków, osobne wyszukiwanie
  `size: 0` bez agregacji), a strona ma `track_total_hits: false`, więc sortowanie pomija segmenty bez lepszych
  trafień; listing z frazą liczy go w wyszukiwaniu faset (agregacja `filter` z warunkami strony, bez warunków
  wariantu jego trafienia).

### Fasety

Fasety zwraca `GET /api/v1/product-facets` (`ProductFacets`, M2; marka i parametry:
`docs/features/search-completeness/spec.md`). Każda faseta widzi status,
frazę i kategorię oraz warunek wariantu bez swojego warunku. Faseta z tym samym zestawem warunków należy do jednej
grupy, czyli jednego wyszukiwania `size: 0` z tymi warunkami w `query` (z frazą: agregacji `filter` z tymi warunkami
w jednym wyszukiwaniu faset). Wyszukiwania faset nie zależą od strony ani
sortowania, więc trafiają do natywnego request cache (M6) także między stronami i sortowaniami listingu; listing bez frazy liczy fasety bez dopasowania tekstu:

| Warunki faset | Jak liczone |
|---|---|
| bez osi i ceny (z dostępnością albo bez) | jedno `terms` po `facets` (z dostępnością: `buy_facets`): kategorie (`#`), osie (`@`), wartości i `availableCount` (`$`) naraz |
| jedna wartość jednej osi, bez ceny | `terms` po `pair_any` (`pair_buy`) z prefiksem `x␞`: osie (`@`) i wartości innych osi wariantów z tą wartością |
| dwie osie bez ceny | wartości osi wybranych z `pair_*`; innych osi nie ma (wariant ma najwyżej 2) |
| oś wybrana bez ceny i bez innej osi | `terms` po `facets` bez marek i parametrów (te liczy grupa z pełnymi warunkami strony) |
| cena bez osi wybranej, osie bez wyboru | jedno `terms` po `buy_facets` (wzorzec osi i opcji naraz) w grupie `range` na `buy_prices`, bez korekty dla produktów, których każda cena kupowalna mieści się w oknie; dla produktów z ceną kupowalną poza oknem („partial”: `buy_prices` poniżej minimum albo powyżej maksimum) tokeny opcji tych produktów (`terms` po `buy_facets`) odejmuje, a opcje ich wariantów w oknie dolicza `nested` z `reverse_nested`. Liczby są te, które daje samo `nested` (wzór: model w testach); koszt `nested` rośnie z liczbą wariantów trafień i dominował czas wyszukiwania na dużym zbiorze (1,4 mln trafień: ok. 70% czasu żądania), więc dotyczy tylko „partial” |
| kilka wartości jednej osi przy osiach bez wyboru, cena z osią wybraną | `nested` na `variants` zawężone polami produktu, `terms` na `variants.axes` i `variants.options` z `reverse_nested` (produkt raz) |
| `categories` przy warunkach osi albo ceny | `filters` po `category_ancestor_ids` (jeden `term` na kategorię fasety) w grupie z pełnym warunkiem wariantu |
| `availableCount` przy warunkach osi albo ceny | liczba trafień wyszukiwania z warunkiem wariantu i dostępnością (`size: 0`, dokładny `total`); przy `available` albo cenie równa `total` |
| `price` bez warunków osi | dwa wyszukiwania „top 1” sortowane po `from_gross` rosnąco i `max_gross` malejąco wśród produktów z `purchasable` |
| `price` z warunkami osi | `nested` (cena i opcja w tym samym wariancie), `min` i `max` z `variants.gross` |

- `terms` po polach tokenów i po `variants.axes` i `variants.options` zwracają wszystkie kubełki, gdy jest ich do
  10 000 (`size` 10 000 daje każdemu shardowi `shard_size` większy od liczby tokenów, więc liczby są dokładne). Każdy `terms` o mniejszym `size` (marki, przepełnienie faset) ma `shard_size` 10 000, więc każdy shard oddaje wszystkie swoje kubełki, dopóki różnych tokenów jest mniej (na danych demo 312 marek i 1514 tokenów `attrs`). Limity 10 osi i 30 wartości stosuje API przy budowie odpowiedzi,
  z tą samą kolejnością: liczba produktów malejąco, potem nazwa.
- Grupa z większą liczbą różnych tokenów (`sum_other_doc_count` > 0) nie kończy się błędem ani uciętymi fasetami.
  API liczy ją dokładnie dalszymi wyszukiwaniami z warunkami tej grupy, tymi samymi regułami co pierwszy przebieg
  (`ProductSearchQuery`: 10 osi, 30 wartości, bez limitu różnych wartości) i znaczeniem liczb niżej:
  - osie bez wyboru: `terms` po tokenach osi (`@`, w `pair_*` z prefiksem pary `x␞@`) o rozmiarze 10, z `exclude`
    osi wybranych, więc oś wybrana nie zajmuje miejsca osi bez wyboru;
  - wartości każdej zwróconej osi: `terms` po tokenach z prefiksem `<oś>␟` (w `pair_*`: `x␞<oś>␟`) o rozmiarze 30;
  - oś wybrana: w swojej grupie (bez warunku tej osi) wartości z prefiksem o rozmiarze 30 oraz wybrane wartości
    przez `include` z listą dokładnych tokenów; wybrana wartość bez kubełka ma liczbę 0;
  - kategorie fasety i `$`: `include` z listą dokładnych tokenów;
  - grupy `nested` (cena): każda liczba i kolejność kubełków to liczba produktów z `reverse_nested`
    (`order` po niej, jak `BY_PRODUCTS`), nigdy liczba wariantów.

  Prefiks i lista dokładnych tokenów nie interpretują nazw osi ani wartości: prefiks to wyrażenie regularne
  Lucene z każdym znakiem nazwy zapisanym dosłownie (ucieczka) i separatorem `␟` na końcu, więc oś „Kolor” nie łapie
  „Kolor ramy”. Kolejność `terms` jest ta sama co wyżej (liczba produktów malejąco, potem `_key`), więc odpowiedź
  jest taka sama jak przy jednym kroku. Liczba żądań wynika z poprawności, nie odwrotnie: wartości osi zależą od
  zwróconych osi, więc osie (z kategoriami i `$`) i wartości to dwa kolejne `_msearch` po pierwszym; każde łączy
  wszystkie grupy z przepełnieniem. Dodatkowe żądania są tylko w listingach z przepełnieniem. Rozmiar 10 000 jest
  parametrem budowy zapytania, który testy zmniejszają, żeby przejść tę ścieżkę.
- Liczby kubełków tokenów to liczby produktów (token jest raz w dokumencie produktu), więc `reverse_nested` jest
  potrzebny tylko w agregacjach `nested`.

Znaczenie liczb (bez zmian względem S2):

- `categories`: dzieci kategorii z filtra (bez filtra: kategorie główne), które mają pasujące produkty: `{id, name,
  slug, path, count}`, w kolejności drzewa. Liczone z pełnym warunkiem wariantu.
- `options`: osie występujące w wynikach, `{axis, values: [{value, count}]}`. Liczba przy wartości v osi X to liczba
  produktów, które mają wariant z wartością v spełniający wszystkie pozostałe warunki wariantu (inne osie, cena,
  dostępność), czyli `total` po dodaniu v do filtra (dla osi z wyborem: po wybraniu tylko v tej osi, bo liczba jest
  liczona bez warunku własnej osi). Bez globalnego limitu par oś–wartość; limity dotyczą tylko
  wyniku: 10 osi bez wyboru i 30 wartości na oś. Warunki i wartość należą do tego samego wariantu (nie ma kombinacji
  z różnych wariantów).
  - Osie bez wyboru: 10 osi z największą liczbą produktów, każda z 30 wartościami o największej liczbie produktów,
    przy równej liczbie po nazwie.
  - Oś wybrana (z `option`): wartości liczone bez warunku tej osi. Wybrana wartość jest zawsze w liście, także
    z liczbą 0; ucięta limitem dochodzi po pozostałych, więc lista może przekroczyć 30.
  - Kolejność osi: liczba produktów w wynikach (z wszystkimi warunkami) malejąco, potem nazwa; oś wybrana ma ich
    `total`. Oś wybrana jest zawsze w liście (także przy `total` = 0), ponad limit 10 osi bez wyboru; oś bez wartości
    się nie pojawia.
- `price`: `{min, max}` z `gross` wariantów możliwych do kupienia, które spełniają warunki osi (bez warunku ceny);
  `null`, gdy takich nie ma.
- `availableCount`: liczba produktów z wariantem możliwym do kupienia spełniającym warunki osi i ceny, czyli `total`
  po dodaniu `available=true`.

Nagłówki: `Cache-Control` i `xkey` jak w PRODUCT-PAGE (`public, max-age=60`, bez `s-maxage`; `catalog`
i `product-<id>` produktów strony). Varnish trzyma odpowiedź listy po pełnym URL najwyżej 60 s. Unieważnianie (S11):
- purge `product-<id>` z PRODUCT-PAGE usuwa listy, na których produkt już jest (nowa cena i dostępność na kafelku
  przychodzą z oferty);
- listy, na których produktu nie było (nowy produkt, nowe dopasowanie filtra), i kolejność po zmianie ceny odświeża
  TTL: najpóźniej 60 s plus czas reindeksacji; bez tagu list czyszczonego po zapisie w ES;
- `catalog` (pełne unieważnienie po `make seed`) obejmuje wszystkie listy.

OpenAPI (`openapi.json`) opisuje parametry, fasety i błędy; klient sklepu jest z niego wygenerowany. Test
funkcjonalny składa adres w formacie tego klienta (powtarzany `option`).

### Grupy statystyk

Każde wyszukiwanie API w Elasticsearchu (`_search` i każda część `_msearch`) ma w treści pole `stats` z jedną nazwą grupy, więc
natywne `GET products*/_stats/search?groups=*` podaje liczbę i czas zapytań według rodzaju. Nazwy są stałym, małym zbiorem
w jednym miejscu (`SearchStatsGroup`), bez wartości zależnych od danych (frazy, kategorii, identyfikatorów), bo każda nowa
nazwa to nowy wpis statystyk węzła na zawsze.

| Grupa | Zapytania |
|---|---|
| `store-page` | strona listingu: trafienia (`GET /api/v1/products`) |
| `store-count` | wyszukiwanie liczące wyniki strony listingu (bez `count=false`; z frazą także rozstrzygnięcie literówek pustej strony) |
| `store-facets` | fasety listingu z zakresem cen i ich dodatkowe przebiegi dla osi z nadmiarem wartości (`GET /api/v1/product-facets`) |
| `store-suggestions` | podpowiedzi wyszukiwarki |
| `store-similar` | podobne produkty strony produktu (odczyt produktu i wyszukiwanie podobnych) |
| `panel-products` | lista produktów panelu |
| `panel-export` | odczyt punktu w czasie przy eksporcie produktów |
| `index-status` | odczyt wersji produktu w indeksie (stan indeksowania) |
| `subtree` | identyfikatory produktów poddrzewa kategorii (przebudowa poddrzewa) |

`_count` i zapis dokumentów nie mają grupy (`_stats/search` ich nie liczy). Test `SearchStatsGroupTest` na indeksie testowym
sprawdza, że każda operacja trafia tylko do swojej grupy. Czyta je koszt jednostkowy programu wydajności
(`load/README.md`, „Koszt jednostkowy”).

## Sklep (`apps/store`)

### Trasy i dane

- `/` (wszystkie produkty), `/<ścieżka>` (kategoria; `app/[...path]`, także kolejne strony `/<n>` i `/<ścieżka>/<n>`),
  `/szukaj/<fraza>` (wyniki wyszukiwania, `app/szukaj/[phrase]/[[...page]]`): jeden komponent listingu, HTML
  w cache Varnisha (S4, „Cache HTML listingów”), odczyty przez `API_CATALOG_URL`.
- Kolejność odczytów: drzewo kategorii (jeden odczyt na żądanie, `React.cache`, wspólny dla layoutu z mega menu,
  `generateMetadata` i strony), potem równolegle `GET /api/v1/products` i `GET /api/v1/product-facets` (na kategorii z id kategorii z drzewa; na `/` równolegle
  z drzewem), potem oferty (`GET /api/v1/product-offers`). Jedno wejście to jedno żądanie na endpoint.
- Odczyty listingu nie trafiają do data cache Next.js (`cache: "no-store"`); pod renderem listę cache'uje Varnish
  (tagi API: `docs/features/product-page/spec.md`).
- `/<ścieżka>`: kategoria wskazana ścieżką w drzewie; brak ścieżki w drzewie i we wpisach historii → `notFound()` (404,
  `noindex`); stary adres kategorii → 308 na bieżący (z numerem strony i parametrami). Strona za ostatnią → 404,
  `/…/1` → 308 na adres bez numeru.
- `/szukaj/<fraza>`: fraza krótsza niż 2 znaki po przycięciu: „Wpisz co najmniej 2 znaki.” bez wywołania listy
  produktów; fraza dłuższa niż 100 znaków jest przycinana do 100. Parametr `kategoria=<ścieżka>` w query zawęża wyniki
  do kategorii (sklep zamienia ścieżkę na `category` API); nieznana ścieżka → „Nieprawidłowy filtr”. Formularz bez
  JavaScriptu wysyła `GET /szukaj?q=…` i dostaje 307 na `/szukaj/<fraza>` (`docs/features/storefront-urls/spec.md`).
- Parametry URL sklepu (query): `sort` (`trafnosc`, `nazwa`, `cena-rosnaco`, `cena-malejaco`, `najnowsze`), `cena-od`, `cena-do`
  (pełne złote; sklep przekazuje `<liczba>00` jako grosze tylko dla napisu z samych cyfr, każdą inną wartość
  bez zmian, więc API odpowiada 400), `dostepne=1`, `o=<oś>:<wartość>` (powtarzany, jak w API), `kategoria` (tylko
  w wyszukiwarce). Numer strony jest w ścieżce, nie w query. Kategoria na `/` i w kategorii wyłącznie w ścieżce. Nieznana wartość `sort` albo `dostepne` →
  „Nieprawidłowy filtr”; 400 API → „Nieprawidłowy filtr”. Każda zmiana filtra lub sortowania wraca na pierwszą stronę (adres bez numeru).
- „Nieprawidłowy filtr” ma link „Zobacz cały katalog” (`/`) i link powrotu do tego samego listingu. Cena, która nie
  jest napisem z samych cyfr, to jedyna przyczyna widoczna dla sklepu: gdy reszta parametrów przechodzi sprawdzenie
  sklepu (znany `sort`, `dostepne=1`), link „Pokaż wyniki bez błędnej ceny” usuwa tylko tę cenę (pozostałe filtry,
  sortowanie i fraza zostają). W każdym innym przypadku „Pokaż wyniki bez filtrów” prowadzi do listingu bez filtrów
  i sortowania (w wyszukiwarce z frazą); na `/` tego linku nie ma, bo jest nim „Zobacz cały katalog”.

### Cache HTML listingów

- Cały cache HTML listingów jest w Varnishu (`docs/features/frontend-cache/spec.md`): VCL normalizuje adres (F2),
  wylicza tagi (F7) i zapisuje tylko odpowiedź 200 `text/html` bez `Set-Cookie` (F4). Sklep nie ma własnego cache stron:
  każda strona listingu jest renderowana przy żądaniu (`dynamic = "force-dynamic"`), z danymi z API przez Varnisha.
- Adres z parametrem spoza listy, z parametrem powtórzonym (poza `o`), przekierowanie
  przemianowanej kategorii i 404 idą do sklepu bez zapisu, więc nie mnożą obiektów.
- Świeżość: kategoria jest unieważniana po zapisie zmiany produktu do indeksu w oknie 30 s (F9), `/` i `/szukaj/<fraza>`
  wygasają po 30 s (F5, F10). Pełne unieważnienie katalogu (`catalog`) usuwa też listingi.
- Strona nie zawiera danych klienta: to, co zależy od zalogowania, ładuje Client Component.
- Render, któremu nie powiodły się odczyty (lista, oferty, drzewo kategorii), kończy się wyjątkiem, a Varnish podaje
  stary obiekt albo 503 (F6; `docs/features/overload-protection/spec.md`, R3).

### Widok listingu (komponenty shadcn/ui; wygląd: `docs/features/store-design/spec.md`)

- Breadcrumby: „Wszystkie produkty” › kategorie ścieżki (linki `/<ścieżka>`; ostatni element bez linku); w
  wyszukiwarce: „Wszystkie produkty” › „Wyniki wyszukiwania” (z `kategoria` ten element jest linkiem, po nim ścieżka
  kategorii). Na `/` breadcrumbów nie ma.
- `h1`: nazwa kategorii, „Wszystkie produkty” albo `Wyniki dla „<fraza>”`; obok liczba produktów z odmianą
  („1 produkt”, „2–4 produkty” i 22–24 itd., pozostałe „produktów”). Wyjątek: `/` w stanie domyślnym (bez filtrów,
  z domyślnym sortowaniem, `sort` brak albo `nazwa`, i bez numeru strony) ma nad listą hero z `h1` i kafelki działów; „Wszystkie produkty” jest wtedy `h2`,
  a nazwy produktów `h3` (`docs/features/store-design/spec.md`, „Strona główna”).
- Panel filtrów (po lewej na szerokim ekranie, rozwijany przyciskiem „Filtry” na wąskim): „Kategorie” (faseta
  `categories` jako linki z liczbą, zachowujące filtry: na `/` i w kategorii do `/<ścieżka>`, w wyszukiwarce z `kategoria`),
  każda oś z `options` (pola wyboru z liczbą), „Cena (zł)” (pola „Cena od” i „Cena do” z klawiaturą numeryczną,
  pod nimi „Ceny od … do …” z `facets.price`), „Tylko dostępne (<liczba>)” (pole wyboru z `availableCount`).
- Nad wynikami: aktywne filtry jako linki usuwające pojedynczy filtr (w wyszukiwarce także „Kategoria: …”) i „Wyczyść
  filtry” (zostawia frazę i sortowanie); lista „Sortuj” („Trafność” tylko przy frazie; domyślne sortowanie nie trafia do
  adresu).
- Zmiana nawiguje do nowego adresu według S9 (Client Component); bez JavaScriptu formularz `GET` z przyciskiem
  „Pokaż wyniki” (w `noscript`, razem z panelem rozwiniętym na każdej szerokości).
- Siatka kafelków i paginacja; paginacja zachowuje wszystkie parametry.
- Brak wyników: „Nie znaleźliśmy produktów.” i, gdy są filtry, przycisk „Wyczyść filtry”, a przy frazie link
  „Zobacz wszystkie produkty”.
- Front niczego nie liczy poza zamianą złotych na grosze w parametrze ceny: liczby, zakresy i dostępność z API.

### Nagłówek: wyszukiwarka i mega menu (S7, S10)

- Pole wyszukiwania w nagłówku każdej strony: formularz `GET /szukaj` z polem `q` (etykieta „Szukaj produktów”,
  `type="search"`, przycisk „Szukaj”; z JavaScriptem przejście od razu na `/szukaj/<fraza>`, bez niego 307 na ten adres), w wyszukiwarce wypełnione bieżącą frazą (w HTML z serwera, także bez JavaScriptu). Od szerokości `sm` logo, pole, koszyk i konto
  są w jednym wierszu; poniżej pole ma własny wiersz na pełną szerokość pod logo, koszykiem i kontem (nagłówek ma
  `flex-wrap`), żeby strona nie przewijała się w poziomie (`e2e/tests/site-header.spec.ts`).
- Mega menu (`nav` „Działy”) z drzewa kategorii (`GET /api/v1/categories` przez `API_CATALOG_URL`; na stronie
  produktu odczyt idzie przez Varnisha z tagiem `catalog`, więc pełne unieważnienie katalogu usuwa też jego odpowiedź):
  - szeroki ekran (od `md`): przyciski działów; panel działu (link „Wszystko z działu” i kategorie poziomów 2–3)
    otwiera się po kliknięciu, Enter/Spacja i najechaniu myszą, zamyka Escape, kliknięcie poza menu, wyjście fokusu
    z menu, kliknięcie linku i przejście na inny dział; `aria-expanded`, fokus wraca na przycisk po Escape;
  - wąski ekran: przycisk „Menu” z rozwijaną listą działów i ich podkategorii (poziomy 2–3);
  - linki działów są w HTML także przy zamkniętym menu; poziomy 2–3 przeglądarka wczytuje raz, przy pierwszym
    otwarciu menu (`GET /api/menu`, odpowiedź trzymana w przeglądarce 60 s), ze stanem wczytywania, błędem i „Spróbuj ponownie”.
- Błąd odczytu drzewa w layoucie strony katalogu (S10): render kończy się wyjątkiem (500), Varnish podaje stary obiekt albo 503.
  Strona, która i tak potrzebuje drzewa (kategoria, wyszukiwarka z `kategoria`), kończy się wtedy stroną błędu
  (`app/error.tsx`).

### Metadane i SEO (S5)

- `/<ścieżka>`: tytuł `<nazwa kategorii>[ – strona n] | Worf`, opis „Produkty z kategorii <nazwa> w sklepie Worf.”,
  kanoniczny `<STORE_URL>/<ścieżka>[/n]` (numer przy n > 1). `/`: tytuł `Wszystkie produkty[ – strona n] | Worf`,
  kanoniczny `<STORE_URL>/[n]`.
- Którykolwiek z parametrów `sort`, `cena-od`, `cena-do`, `dostepne`, `o` → `robots: noindex, follow` i kanoniczny
  listingu bez nich i bez numeru strony.
- `/szukaj/<fraza>`: `noindex, follow`, bez adresu kanonicznego, tytuł `Wyniki dla „<fraza>”[ – strona n] | Worf` (bez
  frazy albo z za krótką `Wyszukiwanie | Worf`). Wyjątek: „Nieprawidłowy filtr” ma samo `noindex`.
- Strona za ostatnią (numer większy niż `pageCount`): 404. Zły numer strony w adresie (`0`, wiodące zera): 404.
- JSON-LD `BreadcrumbList` na `/<ścieżka>` (bezwzględne adresy; `<` zakodowane jak na stronie produktu).
- Strona produktu (PRODUCT-PAGE): linki ścieżki i `BreadcrumbList` wskazują `/<ścieżka>`.

## Infrastruktura

- `infra/elasticsearch/Dockerfile`: `FROM docker.elastic.co/elasticsearch/elasticsearch:9.6.0` i
  `elasticsearch-plugin install --batch analysis-stempel`. Usługa `elasticsearch` jest budowana z tego pliku (`build`),
  w CI też. Wtyczkę pokazuje `elasticsearch-plugin list` w kontenerze, a `_analyze` z `polish_stem` daje ten sam token
  dla „kurtki” i „kurtka” (`ProductIndexDefinitionTest`).
- `make seed`: `catalog:seed-demo`, `pricing:seed-demo`, `ordering:seed-demo`, `inventory:seed-demo`,
  `catalog:reindex`, `storefront:cache:purge-all`.
- Przebudowa asynchroniczna (`catalog:reindex --async [--wait] [--batch-size N]`, `catalog:reindex:abort [--force]`):
  paczki na transporcie AMQP `indexing`, finalizacja na transporcie Doctrine `indexing_finalize`, obie obsługuje
  `worker-indexing`; rozmiar paczki `SEARCH_INDEX_BATCH_SIZE` (domyślnie 500, `1..5000`) dla obu trybów. Działanie,
  przebieg i błędy: `docs/features/async-indexing/spec.md`. `make seed` zostaje synchroniczny; `bin/generate-demo`
  i `make -C infra/k8s reindex` wołają `--async --wait`.
- Liczba shardów nie jest konfiguracją (M3): każdy nowy indeks ma 4, z stałej `ProductIndexDefinition::SHARDS`. Compose
  i chart nie mają zmiennej ani wartości na shardy (schemat chartu odrzuca `elasticsearch.shards`).
  Indeks, który istnieje, zachowuje swoją liczbę shardów (hash definicji jej nie obejmuje). `catalog:search-index:setup` nie
  zmienia ani nie przepina aliasu na inny indeks, ale indeks aliasu z inną liczbą shardów (np. 1 shard na worf.pl
  przed przebudową) zgłasza tak samo jak indeks innej definicji: ostrzeżenie z instrukcją `catalog:reindex` i powodzenie
  komendy, więc nie blokuje wdrożenia (M7). Nowy indeks z przebudowy ma zawsze 4 shardy, więc przebudowa jest jedyną
  drogą, którą alias przechodzi na indeks o innej liczbie shardów, i zawsze na 4; `make -C infra/k8s reindex` uznaje
  przebieg za udany tylko przy nowym indeksie o 4 shardach. Równoległe przeszukiwanie segmentów shardu
  (domyślne w ES 9) zostaje włączone.
- `SEARCH_REFRESH_INTERVAL` (parametr `app.search.refresh_interval`, M4): w compose z `.env` worktree (bez niej `1s`),
  w chartcie z `elasticsearch.refreshInterval` (domyślnie `1s`, w `prod` `5s` z komentarzem o warunkowej decyzji
  i PERF-6). Zmiana wartości działa po wdrożeniu (`setup` w Jobie `migrate`), bez przebudowy. Dozwolony format to
  liczba z jednostką `ms` albo `s`; inną wartość odrzuca kontener (i schemat chartu).
- Request cache: ustawienia domyślne Elasticsearcha (włączony dla `size: 0`, rozmiar 1% sterty). Pomiar akceptacyjny
  podaje trafienia i wyrugowania (`_nodes/stats/indices/request_cache`; na serwerze w Grafana Cloud trafienia
  `elasticsearch_indices_request_cache_count`, chybienia `elasticsearch_indices_request_miss_count`, wyrugowania
  `elasticsearch_indices_request_cache_evictions`, a query cache `elasticsearch_indices_query_cache_count`
  i `elasticsearch_indices_query_miss_count`); rozmiar zmienia się tylko po wykazanych wyrugowaniach.
- Pamięć: etap B nie zmienia sterty ani limitów. Gorące dane modelu R przy 10 mln to ok. 4,5 GB (etap A, górna
  granica), a `prod` ma limit 4 GiB przy stercie 2 GiB, czyli 1–1,5 GiB na cache plików; docelowe wartości ustala
  PERF-1 (D2, D3: według szacunku ok. 8 GiB limitu przy stercie 2 GiB). Pomiar akceptacyjny etapu B biegnie przy
  wartościach PERF-1 wdrożonych na worf.pl i podaje limit, stertę, rozmiar indeksu i odczyty z dysku w stanie
  ustalonym.
- Przebudowa indeksu na klastrze: `make -C infra/k8s reindex`, tylko po zgodzie użytkownika
  w rozmowie, która nazywa operację i host. Cel odmawia bez zmian, gdy w przestrzeni nazw działa Job (poza Jobami
  CronJobów `order-expiry` i `sitemap-generate`) albo gdy nie da się odczytać indeksu aliasu `products`;
  wypisuje bieżący indeks (z jego shardami) i 4 shardy nowego. Potem
  sprawdza Joby jeszcze raz (Job, który wystartował w czasie oczekiwania na odpowiedź, to odmowa), tworzy
  Job z zawieszonego CronJoba `reindex` (`catalog:reindex --async --wait` z obrazem, środowiskiem i sekretami wdrożonej
  rewizji; paczki obsługuje `worker-indexing`),
  czeka na niego i sprawdza, że alias wskazuje nowy indeks o 4 shardach. Sklep działa w trakcie
  na starym indeksie; nieudany przebieg zostawia alias bez zmian. Wdrożenie zgodne w trakcie przebudowy przechodzi: Job `migrate`
  (`catalog:search-index:setup`) przy przebiegu na indeksie tej samej definicji i wersji formatu i aliasie na jednym indeksie
  kończy się sukcesem bez zmian; wdrożenie niezgodne odmawia (`docs/features/async-indexing/spec.md`, kryterium 9). Zmiany zapisane w trakcie przebudowy trafiają do nowego indeksu („Zapisy
  w trakcie przebudowy”), więc przebudowa pod normalnym ruchem jest dopuszczalna; dodawanie produktów w panelu jest
  w jej trakcie wstrzymane (409 `search-rebuild-running`). Nieudaną przebudowę ponawia się
  kolejnym uruchomieniem celu (zaczyna od początku, alias do tego czasu na starym indeksie).
- Zmiana definicji indeksu na klastrze (M7) to okno serwisowe, za zgodą użytkownika na każdy krok: wdrożenie
  (`setup` w Jobie `migrate` ostrzega o nieaktualnym indeksie i wdrożenie przechodzi), potem
  `make -C infra/k8s reindex`. Między wdrożeniem a przepięciem aliasu nowa wersja czyta indeks starej definicji: listing
  nie pokazuje poprawnych wyników ani faset, a zapis dokumentu nowej definicji do starego indeksu (`dynamic: strict`)
  jest trwale odrzucany, więc wiadomości reindeksacji z tego czasu trafiają do `failed`; do nowego indeksu trafiają przez
  alias przebudowy. Nawet gdy stary indeks obsługuje zapytania nowej wersji (np. nowe pole tylko z `unmapped_type`),
  listing pokazuje ceny, dostępność i treść produktów z chwili wdrożenia aż do przepięcia aliasu, więc okno trwa tyle co
  przebudowa (10 mln: ok. 7,3 h jednym procesem, krócej z replikami `worker-indexing`, które Job przebudowy skaluje). Mechanizm nie ma drogi bez tego okna:
  przebudowa buduje definicję kodu, który ją uruchamia, więc nowej definicji nie da się zbudować przed wdrożeniem,
  a wdrożenie niezgodne w trakcie przebudowy `setup` odrzuca. Koszyk i kasa liczą z bazy, więc okno nie dotyczy kwot
  zamówień. Po przebudowie: ponowienie wiadomości z `failed` (ekran „Stan systemu” albo `messenger:failed:retry` w `worker-scheduled`). Stara i nowa wersja nie są ze
  sobą zgodne i nie muszą być. Wycofanie: revert zmiany na `main`, wdrożenie i znów `reindex` (ta sama procedura
  w drugą stronę). Działa, bo `setup` każdej wersji od M7 ostrzega zamiast odmawiać. Kroki są w runbooku.

## Scenariusze błędów

| Sytuacja | Wynik |
|---|---|
| Nieznana ścieżka kategorii bez wpisu w historii | 404 z `noindex` |
| Niepoprawny filtr, `relevance` bez frazy, `priceMin > priceMax`, `option` bez `:` | API 400; sklep „Nieprawidłowy filtr” z `noindex` |
| Nieznana ścieżka w `kategoria` w wyszukiwarce | „Nieprawidłowy filtr” z `noindex` |
| Fraza < 2 znaki w wyszukiwarce | komunikat, bez wywołania listy |
| Elasticsearch niedostępny | API 503; render listingu kończy się wyjątkiem, Varnish podaje stary obiekt albo 503 |
| Drzewo kategorii niedostępne | render strony katalogu kończy się wyjątkiem (S10), Varnish podaje stary obiekt albo 503 |
| Błąd oferty przy reindeksacji (`GetProductOffers`) | wyjątek, ponowienie wiadomości; przy przebudowie przerwanie przebudowy |
| Wariant ze zdarzenia nieznany Catalogowi | wiadomość obsłużona bez reindeksacji |
| Zdarzenie ze źródła `seed` | obsłużone bez reindeksacji (indeks przebudowuje `make seed`) |
| Wybrana wartość osi bez wyników | lista pusta, wartość widoczna z liczbą 0, „Wyczyść filtry” |
| Błąd jednej części `_msearch` (przejściowy albo trwały) | cała odpowiedź 503 albo 500, bez częściowych faset |
| Więcej różnych tokenów w listingu niż rozmiar `terms` | dalsze wyszukiwania liczą grupę dokładnie, z regułami osi i wartości wybranych; nigdy ucięte fasety ani błąd |
| Indeks starej definicji po wdrożeniu (M7) | `setup` ostrzega; do przebudowy listing niepoprawny albo ze stanem z chwili wdrożenia, zapisy reindeksacji w `failed` |
| Produkt łamiący regułę modelu (ponad 2 opcje w wariancie, powtórzona krotka, U+001E/U+001F w osi albo wartości) | `SearchIndexError` z identyfikatorem produktu: przebudowa kończy się błędem, wiadomość reindeksacji w `failed` |
| Zapis do aliasu przebudowy nieudany | przejściowo: wiadomość ponawiana, po wyczerpaniu prób w `failed`; trwale: wiadomość od razu w `failed` (jak błąd trwały pozycji głównej) |

## Kryteria akceptacji

1. Fraza z nagłówka prowadzi do `/szukaj/<fraza>` z wynikami; „asfalt” znajduje „Buty szosowe Tarvik Asfalt 200”, a kliknięcie
   kafelka otwiera `/p<id>-<slug>`, skąd wariant trafia do koszyka; „kurtki” znajduje kurtki (odmiana), „spiwor” śpiwory
   (bez polskich znaków), „plecal” plecaki (literówka); dwa słowa, z których jedno nigdzie nie pasuje, nie dają wyników.
2. `/bieganie/buty` pokazuje produkty kategorii i podkategorii, breadcrumby i fasety; nieznana ścieżka daje 404;
   stary adres kategorii przekierowuje trwale na bieżący.
3. Filtr „Kolor: czarny” + „Rozmiar: 42” zwraca tylko produkty z wariantem czarnym w rozmiarze 42; liczba przy każdej
   wartości równa się `total` po jej dodaniu (w osi z wyborem: po wybraniu tylko tej wartości); zakres ceny
   i „Tylko dostępne” dotyczą tego samego wariantu.
4. Sortowanie po cenie rosnąco daje kafelki w kolejności ceny „od”, produkty bez ceny na końcu.
5. Zmiana ceny w panelu zmienia przynależność produktu do filtra ceny w ciągu 90 s.
6. Mega menu otwiera się myszą i klawiaturą, zamyka Escape; linki działów są w HTML, poziomy 2–3 wczytują się
   przy pierwszym otwarciu;
   niedostępne drzewo kategorii nie psuje koszyka.
7. Listing bez filtrów ma kanoniczny `/<ścieżka>` i jest indeksowany; z filtrem albo sortem ma `noindex, follow`
   i kanoniczny bez parametrów; wyszukiwarka zawsze `noindex, follow`, bez kanonicznego; kategoria ma JSON-LD `BreadcrumbList`.
8. Catalog nie zależy od Pricing, Inventory ani Cart (Deptrac).
9. Obraz Elasticsearch ma wtyczkę `analysis-stempel` (`elasticsearch-plugin list` w kontenerze).
10. Wynik listingu (liczba trafień, fasety z liczbami, zakres cen, pierwsza strona) równa się wyroczni w PHP liczonej
    wprost z S2 (`Testy`) na ręcznie zbudowanym katalogu przypadków brzegowych modelu wariantów; zgodność z poprzednim
    modelem zapytań potwierdza porównanie odpowiedzi `GET /api/v1/products` na `medium` dla mieszanki adresów PERF-0
    (0 różnic, `docs/reports/perf-2b-medium-2026-11-27.md`).
    Także przy przepełnieniu `terms` (ścieżka przepełnienia faset), bez błędu i bez ucięcia.
11. Zapis wykonany w trakcie przebudowy jest w nowym indeksie po przepięciu aliasu (W19a), także gdy paczka
    przebudowy dostaje pozycję przestarzałą albo przejściowo odrzuconą i gdy przepięcie z usunięciem starego indeksu
    wypada między odczytem bazy a `_bulk`; źródło rozwiązywania aliasów w `_bulk` jest wpisane w specyfikacji.
12. Zmiana `SEARCH_REFRESH_INTERVAL` działa na istniejącym indeksie po `setup`, bez przebudowy; indeks ma 4 shardy
    i sortowanie po `sort_path`.
13. Kryteria pomiarowe etapu B z `docs/features/performance-program/spec.md` („Kryteria dodatkowe”, model wyszukiwania)
    zmierzone na worf.pl przy 10 mln produktów, wartościach pamięci z PERF-1 i `refresh_interval` 5 s; wynik w raporcie
    w `docs/reports/` z porównaniem do linii bazowej PERF-0. Niespełnione W8 albo W9 kończą etap raportem z wariantami
    i decyzją właściciela, bez obniżania wymagań i bez liczników faset (M8).
14. „buty do biegania” znajduje buty z kategorii „Bieganie”; fraza z samych słów pomijanych nie znajduje niczego.
15. Sortowanie „Najnowsze” daje produkty od ostatnio po raz pierwszy opublikowanego, nigdy nieopublikowane na końcu.

## Testy

- Jednostkowe: `CategorySlug` (format, granice), `Category` ze slugiem, `CreateCategory` z zajętym slugiem (rodzeństwo
  i korzenie), `VariantAxes` z `:`; budowa dokumentu (warianty, `options`, `from_gross`, nazwy kategorii,
  produkt i wariant bez faktów ofert); `ProductIndexing` („brak produktu”, błędy); handlery w Pricing/Inventory
  (wariant nieznany, źródło `seed`, błąd przejściowy); walidacja parametrów listy; `path` w `GetCategoryTreeHandler`.
- Integracyjne: migracja slugów i unikalne indeksy (rodzeństwo, korzenie); adapter `ProductOfferFacts` (paczki po 48,
  produkt bez wariantów); ES: analizator (`_analyze`), fraza (odmiana, bez znaków, literówka, dwa słowa z jednym
  niepasującym także przy literówce, słowo bez polskich znaków razem ze słowem tylko w opisie,
  ranking: trafienie w nazwie przed trafieniem w opisie; fraza z dokładnym trafieniem bez produktów z literówką,
  zapas z literówkami jako cały listing z `total` i fasetami, warunki wariantu bez przełączenia na literówki, błąd
  wyszukiwania z literówkami jako błąd listingu), filtr wariantu (para
  wartości na jednym wariancie, nie na dwóch), cena i dostępność na tym samym wariancie, sortowania, fasety (liczba
  przy wartości = `total` po jej dodaniu, kilka wartości jednej osi, wybrana wartość z 0, `price`, `availableCount`,
  kategorie; ponad 10 osi i 30 wartości z rzadkimi wartościami na osi z pierwszej dziesiątki, kilka wybranych osi
  z ceną i dostępnością, brak kombinacji z różnych wariantów, porównanie całej odpowiedzi faset z modelem policzonym
  w PHP na wygenerowanym zbiorze setek produktów; pomiar `took` agregacji pod `SEARCH_PERF=1`, poza zwykłym
  `make test`), wersja `external_gte` (starszy odczyt przestarzały), przebudowa z faktami ofert, ponawianie zapisów
  przebudowy (transport wstrzykujący 429 pozycji, 503 i przekroczenia czasu do prawdziwego Elasticsearcha: sukces po
  kilku błędach, wyczerpanie 5 prób i błąd trwały kończą przebudowę z nowym indeksem usuniętym i aliasem bez zmian),
  `refresh_interval` `-1` w trakcie wypełniania i z `SEARCH_REFRESH_INTERVAL` po udanej przebudowie, log postępu (test
  jednostkowy).
- Zgodność modelu R (kryterium 10). Wyrocznia: istniejący model faset liczony w PHP wprost z definicji S2 (bez
  Elasticsearcha), rozszerzony o liczbę trafień, zakres cen i pierwszą stronę. Katalog testowy budowany ręcznie,
  a nie z generatora danych demo, z każdym przypadkiem brzegowym modelu wariantów: produkt bez osi (wariant
  domyślny), jedna i dwie osie, dwie opcje w tym samym wariancie wobec tych samych opcji w różnych wariantach, kilka
  wartości jednej osi z wartością drugiej, opcja łączona z dostępnością (wariant z opcją niedostępny, inny dostępny),
  cena łączona z opcją i dostępnością (także cena w zakresie tylko w wariancie bez opcji), wariant bez ceny, ta sama
  wartość na różnych osiach, wartości i osie ze znakami `#`, `@`, `$`, `␟`-podobnymi znakami Unicode i znakami
  wyrażeń regularnych (`.`, `*`, `(`, `\`), polskie znaki i wielkość liter, szkic, produkt w kilku kategoriach, oraz
  zmiana opcji, ceny i dostępności istniejącego produktu (ponowny zapis i porównanie). Zestaw kryteriów wyliczany
  wyczerpująco na tym katalogu: każdy podzbiór osi (0–3) z jedną i dwiema wartościami, z ceną i bez, z dostępnością
  i bez, z kategorią i bez, z frazą i bez; porównanie całej odpowiedzi. Cały zestaw biegnie drugi raz z rozmiarem
  `terms` zmniejszonym tak, że każda grupa faset przechodzi ścieżkę przepełnienia, z tym samym wynikiem wyroczni.
  Katalog ma do tego: więcej niż 10 osi i 30 wartości na osi; remisy liczby produktów na granicy 10. osi
  i 30. wartości (kolejność po nazwie); oś wybraną z liczbą, która mieści ją w pierwszej dziesiątce (nie zabiera
  miejsca osi bez wyboru), i oś wybraną spoza dziesiątki; wybraną wartość spoza 30 i wybraną wartość z liczbą 0;
  grupę z ceną, w której jeden produkt ma wiele wariantów z tą samą wartością, a inna wartość jest w większej liczbie
  produktów po jednym wariancie (kolejność po wariantach różni się od kolejności po produktach); oś będącą prefiksem
  innej osi („Kolor”, „Kolor ramy”) i znaki wyrażeń regularnych w nazwach osi i wartości przy przepełnieniu; grupę
  jednej wartości jednej osi (tokeny `pair_*`) z przepełnieniem. Dodatkowo test reguł domeny, na których stoi
  model: `VariantAxes` odrzuca trzecią oś, `ProductVariants` powtórzoną krotkę (także różniącą się wielkością liter),
  `Text` znaki U+001E i U+001F; budowa dokumentu odrzuca dane łamiące te reguły. Produkty katalogu mają chwile
  pierwszej publikacji z remisami i bez publikacji, a kryteria obejmują sortowanie „Najnowsze”, także z frazą.
- Porównanie przed i po na `medium` (kryterium 10, druga część): odpowiedzi API dla mieszanki adresów PERF-0 zapisane
  na rewizji sprzed zmiany i porównane z odpowiedziami po przebudowie na tych samych danych (skrypt w katalogu raportu
  etapu B, bez nowego narzędzia w `load/`).
- W19a (kryterium 11), integracyjne na prawdziwym Elasticsearchu: zapis pojedynczy w trakcie wypełniania (przed
  i po paczce z tym produktem) jest w nowym indeksie po przepięciu; pozycja przestarzała w paczce nie przerywa
  przebudowy; zapis bez trwającej przebudowy (404 aliasu przebudowy pominięty); błąd przejściowy i trwały pozycji
  aliasu przebudowy kończy zapis błędem; nieudana przebudowa usuwa nowy indeks z aliasem, a kolejna zdejmuje alias
  osierocony. Przepięcie w trakcie zapisu: zapis z odczytem bazy przed przepięciem i `_bulk` po nim (przepięcie
  i usunięcie starego indeksu wstrzyknięte między odczyt a zapis) jest w nowym indeksie, a 404 pozycji głównej
  ponawia wiadomość bez `failed`. Próba współbieżna: zapisy pojedyncze w pętli równolegle z kilkoma przebudowami
  małego indeksu, po każdej każdy zapisany produkt ma w aktywnym indeksie swoją ostatnią wersję; `setup` przy innym skrócie definicji ostrzega i kończy się kodem 0.
- Funkcjonalne API: `GET /api/v1/products` z każdym parametrem (adres w formacie klienta) i błędami 400 (każdy
  niepoprawny parametr, `relevance` bez `q`), `GET /api/v1/product-facets`, nagłówki `Cache-Control` i `xkey`; `GET /api/v1/categories`
  i `GET /api/v1/admin/categories` ze `slug` i `path`; `breadcrumb` z `path` w szczegółach produktu.
- Vitest: parametry URL ↔ zapytanie API (złote → grosze, wartości niecyfrowe bez zmian, numer strony w ścieżce), metadane i `noindex`/kanoniczne dla każdej kombinacji, `BreadcrumbList`, rozwiązywanie ścieżki
  kategorii i `kategoria`, przekierowania starych adresów, odmiana „produkt”, panel filtrów (pola wyboru nawigują od razu,
  cena po Enter/opuszczeniu, chipy, „Wyczyść filtry”), mega menu (klawiatura, Escape, `aria-expanded`, błąd drzewa:
  nagłówek bez menu), `/szukaj` z krótką frazą bez wywołania API, liczba żądań na wejście (`page.requests.test.tsx`).
- E2E: `search.spec.ts` (fraza z nagłówka → wyniki → strona produktu → dodanie do koszyka; przypadki z kryterium 1),
  `listing-filters.spec.ts` (mega menu → kategoria, para filtrów, `noindex` i kanoniczny w HTML, zmiana ceny w panelu zmienia wynik filtra ceny w ciągu 90 s);
  `site-header.spec.ts` (nagłówek mieści się na ekranie 375 px, także w wyszukiwarce); nawigacja przez mega menu albo
  kategorię w `catalog.spec.ts`, `price-change.spec.ts`, `stock-receipt.spec.ts`, `cart-variants.spec.ts`,
  `product-page.spec.ts` i pomocnikach `e2e/support`.

## Weryfikacja wydajności (PERF-2 etap B)

Kryteria pomiarowe są w planie programu (PERF-2, „Kryteria etapu B”); tu narzędzia i zasady pomiaru.

- Odczyty: narzędzie PERF-0 (`load/baseline.py`: tryby `single`, `open`, `burst`) z mieszanką adresów zapisaną
  z wynikiem, ta sama przed i po. Zasoby i CPU usług z Grafana Cloud (metryki kontenerów), request cache z
  `_nodes/stats`. Bez nowego narzędzia pomiaru odczytów.
- Zapisy (kryterium 3): scenariusz k6 w `load/` (rozszerzenie istniejącej biblioteki `load/lib`), uruchamiany jak
  pozostałe scenariusze przez `load/k6.sh` (lokalnie i wobec worf.pl), bez zmian w `make -C infra/k8s load`. Wysyła w modelu otwartym zadaną liczbę zmian
  na sekundę przez API panelu (`PUT /api/v1/admin/variants/{variantId}/price`, `POST …/stock/receipts`), więc przechodzi
  pełną ścieżkę: transakcja, historia, zdarzenie, reindeksacja. Uwierzytelnienie: token odświeżania sesji panelu
  (publiczny klient `admin`) podany w zmiennej środowiska, odświeżany przez skrypt; bez nowego konta i klienta
  Keycloaka. Świeżość (W16) mierzy próbka zmian ceny i zmian dostępności: czas od odpowiedzi zapisu do chwili, gdy
  zapytanie wariantu (niżej) widzi nowy stan.
  - Zmiana ceny: wariant z nową ceną jest w wynikach. Próbka ceny to osobne warianty próby, na których kolejna zmiana
    rusza dopiero po zobaczeniu poprzedniej. Ceny ±1 gr się powtarzają, więc bez tego wcześniejsza, jeszcze widoczna
    cena dałaby fałszywie krótki czas.
  - Zmiana dostępności: pierwsze przyjęcie u wariantu bez stanu, po którym wariant z ceną początkową jest
    w wynikach.
- Zapytanie wariantu: `GET /api/v1/products` z pominięciem Varnisha, z kategorią produktu, wartością każdej osi
  wariantu (`option=<oś>:<wartość>`) i `priceMin` = `priceMax` = sprawdzana cena, przeglądane do ostatniej strony.
  Produkt jest w wynikach wtedy i tylko wtedy, gdy ten konkretny wariant jest w indeksie możliwy do kupienia za tę
  cenę: warunki wariantu dotyczą jednego wariantu, zakres ceny tylko wariantów możliwych do kupienia (S2), a kombinacja
  wartości osi jest w produkcie unikalna (`ProductVariants`; produkt bez osi ma jeden wariant). Okno wyników to
  10 000. Do próby wchodzą więc tylko warianty, których zapytanie przy każdej możliwej cenie (początkowa, ±1 gr) ma
  `total` w oknie, a produkt nieznaleziony przy `total` ponad oknem to błąd przebiegu, nigdy zgodność ani niezgodność.
  Warianty, których osi nie da się podać w `option` (dwukropek w nazwie osi), nie wchodzą do próby.
- Skutki zapisów są trwałe i scenariusz ich nie cofa: każda zmiana zostaje w historii cen i ruchów magazynowych,
  w zdarzeniach, w wersjach agregatów i dokumentów indeksu. Ograniczenie skutków zamiast kompensacji: zmiany tylko na
  wybranej na początku przebiegu próbie wariantów z ceną w opublikowanych produktach (lista zapisana z wynikiem), cena
  w granicach ±1 gr od wartości z początku przebiegu, stan tylko przyjęciami (nigdy nie odbiera dostępności ani nie
  dotyka rezerwacji zamówień). Część próby (udział z parametru scenariusza) to warianty bez dostępnego stanu na
  początku przebiegu: indeks przechowuje tylko, czy wariant można kupić, więc tylko przyjęcie u takiego wariantu
  zmienia dokument i daje się sprawdzić; brak takich wariantów przy udziale większym od zera kończy przebieg błędem.
  Zmiany ceny dotyczą tylko wariantów możliwych do kupienia na początku przebiegu, przyjęcia wszystkich wariantów próby.
  Przerwany przebieg zostawia warianty próby z ceną różną od początkowej o najwyżej 1 gr i ze stanem wyższym,
  a warianty bez stanu, które dostały przyjęcie, możliwe do kupienia; wynik przebiegu podaje listę wariantów i liczbę
  wykonanych zmian. Na worf.pl wyłącznie za zgodą właściciela na konkretny przebieg; najpierw lokalnie.
- Po każdym pomiarze z zapisami: zgodność indeksu z bazą dla zmienionych wariantów i 0 wiadomości w `failed` (W13).
  Zgodność sprawdza koniec scenariusza zapytaniami wariantu, bez nowego polecenia i celu. Oczekiwany stan każdego
  wariantu próby scenariusz liczy z własnych potwierdzonych zapisów: cena ostatnia zapisana albo początkowa,
  dostępność początkowa albo „tak” po przyjęciu. Po ustaniu zapisów kontrola powtarza zapytania wariantów, aż każde
  zgadza się z oczekiwanym stanem, najdłużej do limitu czasu z parametru scenariusza. Wariant niezgodny po limicie
  to błąd przebiegu. Zapytanie wariantu z oczekiwaną ceną ma znaleźć produkt wtedy i tylko wtedy, gdy wariant ma być
  możliwy do kupienia.
  - Samo odczekanie `refresh_interval` nie wystarcza, bo kolejka reindeksacji może mieć zaległość. Pusta kolejka nie
    jest jednak potrzebna: reindeksacja czyta bazę w chwili przetwarzania, a wersja `external_gte` odrzuca starszy
    odczyt. Gdy indeks pokazuje końcowy stan wariantu, wiadomości jeszcze w kolejce zapiszą ten sam albo nowszy stan
    i go nie cofną.
  - Po kontroli liczbę wiadomości w `failed` sprawdza ekran „Stan systemu” albo `messenger:failed:show` w kontenerze API.
  - Wariant z próby cen sprawdza ostatnią cenę, a wariant bez stanu na początku to, czy przyjęcie uczyniło go
    dostępnym.
  - Kontrola zakłada, że w trakcie przebiegu nikt poza scenariuszem nie zmienia wariantów próby. Zamówienie klienta
    może dać fałszywą niezgodność.
  - Wariant, którego zapis nie dostał odpowiedzi, jest sprawdzany względem każdego stanu, jaki ten zapis mógł
    zostawić; wynik podaje liczbę takich wariantów.
  - Każda niezgodność (wariant, stan oczekiwany i znaleziony) to błąd przebiegu.
  - Zapisy zmieniają tylko cenę i stan wariantu, a indeks przechowuje z nich cenę i to, czy wariant można kupić,
    więc tylko te pola dokumentu mogą się rozjechać.
- Zimny request cache: request cache Elasticsearcha opróżniany przed przebiegiem. Model R liczy fasety żądaniami
  `size: 0`, które ES buforuje domyślnie, a obecny model ich nie buforuje. Na worf.pl robi to nowy cel `infra/k8s`,
  który dodaje etap B: tylko `POST /<alias indeksu produktów>/_cache/clear?request=true`, wyłącznie dla indeksu
  produktów, bez zmiany danych i bez innych pamięci podręcznych. Lista adresów pochodzi z `load/baseline.py urls`,
  wraca z wynikiem, a trafienia cache HTTP wyklucza `report`. Poza tym celem etap B nie dodaje infrastruktury
  pomiarowej.
- Raport rozróżnia dwa stany: zimny request cache (opróżniony celem powyżej, cache plików systemu ciepły) i zimny
  cache plików systemu (pierwszy przebieg po starcie Elasticsearcha albo po przebudowie indeksu). Cache plików nie
  jest opróżniany żadnym narzędziem; jego stan raport podaje z tego, co poprzedziło przebieg, a wynik bez znanego stanu
  oznacza jako taki. Wyniki obu stanów nie są łączone w jedną wartość.

## Ryzyka i ograniczenia

- Zmiana definicji indeksu (M7): lokalny stos z indeksem z poprzedniej definicji startuje z ostrzeżeniem `setup`,
  a listing nie działa poprawnie do `catalog:reindex` (jednorazowo `docker compose exec api bin/console
  catalog:reindex`). Świeże stosy (CI) nie są dotknięte. Na worf.pl to okno serwisowe („Infrastruktura”).
- Model R opiera się na regułach domeny (najwyżej 2 osie, unikalne krotki opcji); ich zmiana, np. trzecia oś
  wariantu, wymaga zmiany modelu indeksu. Pilnują tego testy reguł i odmowa budowy dokumentu (M1).
- Dokładne fasety liczone przy każdym żądaniu kosztują liniowo w liczbie pasujących produktów (cały katalog 10 mln:
  ok. 2 s CPU serwera według etapu A); etap A szacuje, że sam model nie spełni W8 i W9 (M8). Listingi z filtrem ceny
  i opcją na całym katalogu zostają złączeniem `nested`.
- Listing z ponad 10 000 różnych tokenów (kategorie, osie i wartości razem) liczy fasety w trzech kolejnych
  `_msearch`, czyli wolniej. Dane `server` mają ok. 400 tokenów (180 kategorii, 21 osi, 208 wartości).
- Fasety w request cache są ważne do odświeżenia indeksu; przy ciągłych zapisach żyją tyle co `refresh_interval`
  (M4, warunkowo 5 s).
- Strona wyników poza request cache (M6) kosztuje CPU tylko przy powtórzeniu tej samej strony, którego nie obsłużył
  Varnish i przed którym indeks się nie zmienił: Varnish trzyma odpowiedź listy 60 s i każde żądanie po jego chybieniu
  przychodzi do ES po wygaśnięciu albo po purge, a zmiana produktu purguje Varnish i przez odświeżenie unieważnia cały
  request cache shardu. Takie trafienie strony zdarza się więc tylko w sklepie bez zapisów, przy najwyżej jednym
  żądaniu na adres na 60 s. Pomiar powtórek wysłanych prosto do ES (+37% CPU, raport etapu 2) omija Varnish i jest
  górną granicą, nie kosztem ruchu sklepu.
- Części jednego `_msearch` (i kolejne `_msearch` przepełnienia) mogą zobaczyć różne odświeżenia indeksu, więc przy
  ciągłych zapisach liczby faset mogą chwilowo różnić się od `total` o produkty zmienione w jednym odświeżeniu (do
  TTL Varnisha); wspólnego punktu w czasie dla wszystkich części nie ma, bo dodałby koszt każdemu listingowi.
- Wartości osi są wolnym tekstem: różne formy („czarne”, „czarna”) i różna wielkość liter tworzą osobne wartości fasety.
  Dane demo mają jedną formę koloru (`docs/features/demo-data/spec.md`, „Realizm”); w katalogu sklepu spójność form
  zależy od wprowadzających produkty.
- Filtr `polish_stop` frazy pomija też przeczenia i przyimki („bez”, „nie”, „dla”): „kurtka bez kaptura” szuka
  kurtek ze słowem „kaptur”, więc znajduje też kurtki z kapturem. Lista słów jest listą wtyczki, bez własnych wyjątków.
- Cena „od” na kafelku i sortowanie po cenie dotyczą całego produktu, a filtr i podpowiedzi ceny wariantów
  spełniających filtry: przy „Cena 100–150 zł” kafelek może pokazać „od 90 zł” (tańszy wariant poza filtrem osi).
- Fraza łącząca słowo bez polskich znaków z formą odmienioną innego słowa może nie dać wyniku (`cross_fields` grupuje
  pola po analizatorze); typowe przypadki są w testach.
- Reindeksacja po każdej zmianie ceny i poziomu dostępności to jedno zapytanie oferty i jeden zapis ES na produkt;
  przy dużym ruchu rezerwacji (CHECKOUT) to obciążenie workera. Bez kolejkowania i łączenia zmian.
- Przynależność do filtrów ceny i dostępności jest ewentualnie spójna (reindeksacja + do 60 s TTL Varnisha).
- Dokumenty szkiców zostają w indeksie (tombstone): indeks rośnie o szkice, a każde nowe zapytanie sklepu musi mieć
  filtr `published` (bez niego pokazałoby szkice; pilnują tego testy listy i faset oraz filtr aliasu `<alias>-published`, M9).
- Wersja dokumentu z zegara: przy kilku workerach na różnych hostach przesunięcie zegarów może przepuścić starszy
  odczyt; skutek naprawia następna zmiana albo przebudowa.
- Indeks ma 4 shardy (M3) i jest to niezmiennik, który pilnuje kod (stała w definicji), nie konfiguracja. Cztery
  shardy przeszukują jeden indeks równolegle na węźle 8 vCPU worf.pl: przy nasyconym węźle dały wyższą przepustowość
  i niższe mediany niż jeden shard we wszystkich parach pomiaru (raport `docs/reports/perf-root-cause-2026-12-22.md`). Wynik jednego indeksu zachowują dwa
  ustawienia zapytań: `shard_size` 10 000 każdego `terms` o mniejszym `size` (bez niego liczby i wybór marek różniły
  się w 3 z 6 ciężkich zapytań, z nim są równe jednemu shardowi) i `search_type: dfs_query_then_fetch` stron
  i podpowiedzi sortowanych `_score` (bez niego statystyki słów każdego shardu zmieniały ranking: na 889 frazach
  z modelu ruchu średnio tylko 24,5% wspólnych pozycji top 24 z jednym shardem; z nim ranking jest identyczny).
  Koszt na worf.pl (889 fraz, 3 rundy, 4 i 8 żądań naraz): `dfs` dodaje 2–4% CPU Elasticsearcha na zapytanie wobec
  zwykłego rankingu 4 shardów, a przy 8 żądaniach naraz 4 shardy z `dfs` mają o 8% wyższą przepustowość i niższą
  medianę niż jeden shard. `shard_size` marek na najcięższej grupie faset (1,4 mln trafień) to do +10–16% czasu,
  na pozostałych w granicach szumu. Fraza bez `_score` (inne sortowanie) i lista podobnych (`constant_score`) idą
  bez `dfs`. Nowy `terms` albo nowe zapytanie punktowane `_score` dostaje te same ustawienia; testy porównują wynik
  z modelem jednego indeksu.
- Granica tej równości: wyszukiwanie z literówkami (`fuzziness` `AUTO`, `max_expansions` 20) wybiera rozwinięcia słowa
  w każdym shardzie osobno, a `dfs` wyrównuje tylko statystyki. Zbiór trafień jest równy jednemu indeksowi, dopóki
  słowo ma najwyżej 20 kandydatów w odległości edycyjnej; przy większej liczbie każdy shard bierze swoje 20, więc trafień
  może być więcej. Na danych demo 481 słów z fraz z literówką modelu ruchu ma najwyżej 5 kandydatów (mediana 1).
  Podpowiedzi tej granicy nie mają: ostatnie słowo to jeden term pola prefiksów (`index_prefixes`), bez rozwijania.
- Request cache jest per shard: odpowiedź listingu zajmuje 4 wpisy, a trafienie liczy się na każdym shardzie.
- Produkt ma najwyżej 100 wariantów, czyli do 100 obiektów zagnieżdżonych, daleko od limitu
  `index.mapping.nested_objects.limit` (10 000).
- Obraz Elasticsearch budowany lokalnie pobiera wtyczkę z sieci przy pierwszym buildzie.
