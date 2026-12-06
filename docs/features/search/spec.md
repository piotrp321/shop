# SEARCH: wyszukiwarka i listing z filtrami

Punkt 4 „Zakresu MVP” z `docs/vision.md`: wyszukiwarka i listing kategorii z filtrami na Elasticsearch, mega menu
dla wielu działów, breadcrumby i SEO listingu.

Issues: #94. Model indeksu i zapytań: PERF-2 etap B programu wydajności
(`docs/features/performance-program/plan.md`, decyzje właściciela z 2026-11-26; pomiary modelu:
`docs/reports/perf-2-search-model-2026-11-25.md`), decyzje M1–M8.
Zakres: `apps/api/src/Catalog`, `infra/k8s/charts/shop`, `infra/k8s/environments`, `infra/k8s/README.md`, `load`, `apps/api/src/Cart/Infrastructure`, `apps/api/src/Pricing/Infrastructure`, `apps/api/src/Inventory/Infrastructure`, `apps/api/tests`, `apps/api/config`, `apps/api/fixtures/catalog.yaml`, `apps/api/openapi.json`, `apps/api/openapi-admin.json`, `apps/store/src/api/schema.d.ts`, `apps/admin/src/api/schema.d.ts`, `apps/store/src/catalog`, `apps/store/src/components/ui`, `apps/store/app`, `infra/docker-compose.yml`, `infra/elasticsearch`, `Makefile`, `.github/workflows/ci.yml`, `e2e/tests/catalog.spec.ts`, `e2e/tests/price-change.spec.ts`, `e2e/tests/stock-receipt.spec.ts`, `e2e/tests/cart-variants.spec.ts`, `e2e/tests/product-page.spec.ts`, `e2e/tests/search.spec.ts`, `e2e/tests/listing-filters.spec.ts`, `e2e/tests/site-header.spec.ts`, `e2e/support`, `docs/vision.md`, `apps/api/CLAUDE.md`, `apps/store/CLAUDE.md`, `docs/features/walking-skeleton/spec.md`, `docs/features/catalog-page-metadata/spec.md`, `docs/features/catalog-unknown-category/spec.md`, `docs/features/product-page/spec.md`, `docs/features/variants/spec.md`

Funkcja opiera się na stronie produktu (`docs/features/product-page/spec.md`): zdarzeniach `VariantPriceChanged`
i `StockLevelChanged`, Varnishu przed odczytami katalogu (`API_CATALOG_URL`), tagach `catalog` i `product-<id>`,
`storefront:cache:purge-all` na końcu `make seed` oraz stronie `/p/<slug>` z `breadcrumb`, do której prowadzi kafelek.

## Cel i zakres

- Wyszukiwanie pełnotekstowe produktów po polsku (odmiana, brak polskich znaków, literówki) na stronie `/szukaj`,
  z polem wyszukiwania w nagłówku każdej strony.
- Listing z filtrami i sortowaniem na `/` (wszystkie produkty), `/c/<ścieżka>` (kategoria) i `/szukaj`: podkategorie,
  wartości osi wariantów (np. Kolor, Rozmiar), zakres ceny, „Tylko dostępne”; liczby produktów przy wartościach.
- Indeks Elasticsearch zawiera ceny i dostępność wariantów, aktualizowane po zdarzeniach z Pricing i Inventory.
- Adresy kategorii `/c/<ścieżka slugów>` (slug kategorii w Catalog), przekierowanie starych `/?category=<id>`.
- Mega menu działów w nagłówku, breadcrumby na listingu (z JSON-LD `BreadcrumbList`), metadane, adresy kanoniczne
  i `noindex` dla kombinacji filtrów.

Poza zakresem:
- docelowy wygląd listingu i menu (wygląd sklepu: `docs/features/visual-design/spec.md`);
- podpowiedzi przy wpisywaniu (autocomplete), „czy chodziło ci o”, historia wyszukiwań, wyszukiwanie po kodach;
- sortowanie po popularności (brak danych);
- `sitemap.xml`, `robots.txt`, JSON-LD `ItemList` listingu;
- edycja kategorii i przekierowania po zmianie sluga kategorii (kategorie powstają tylko w danych demo; CATALOG-ADMIN #95);
- treść marketingowa strony głównej poza hero i kafelkami działów (hero i kafelki działów w stanie domyślnym `/`: `docs/features/visual-design/spec.md`, „Strona główna”).

## Decyzje

| # | Decyzja |
|---|---|
| S1 | Filtry: podkategorie, wartości osi wariantów (każda oś z wyników osobno), marka, parametry produktu (każda nazwa parametru z wyników osobno), zakres ceny brutto (od–do, pełne złote), „Tylko dostępne”. |
| S2 | Wartości różnych osi muszą należeć do jednego wariantu („czarne” i „42” = jest wariant czarny w rozmiarze 42); kilka wartości jednej osi to „lub”. „Tylko dostępne” i zakres ceny dotyczą tego samego wariantu i tylko wariantów możliwych do kupienia (cena, jaką pokazuje wybór wariantu na kafelku). Liczba przy wartości filtra to liczba wyników po jej dodaniu (przy osi z wyborem: po wybraniu tylko tej wartości tej osi). |
| S3 | Sortowanie: „Trafność” (domyślne przy wyszukiwaniu), „Nazwa A–Z” (domyślne na listingu), „Cena rosnąco”, „Cena malejąco” (po cenie „od” z kafelka, bez względu na filtry; produkty bez ceny na końcu), „Najnowsze” (po chwili pierwszej publikacji produktu malejąco). |
| S4 | HTML listy `/`, wyszukiwarki `/szukaj` i strony kategorii `/c/<ścieżka>` jest w cache ISR pod kluczem z adresu i wszystkich parametrów (filtry w parametrach URL), najwyżej 6 s; stary adres kategorii (przekierowanie) i nieznany (404) renderują się przy żądaniu; bez danych klienta; render czyta API przez Varnisha („Cache HTML listingów”). |
| S5 | SEO: indeksowane są tylko `/`, `/c/<ścieżka>` i ich kolejne strony bez filtrów, sortowania i frazy; każda inna kombinacja i cała `/szukaj` ma `noindex, follow` i kanoniczny adres listingu bez filtrów. |
| S6 | Adres kategorii to ścieżka slugów od korzenia: `/c/turystyka/biwak/namioty`. Slug jest unikalny wśród rodzeństwa, nie globalnie. `/?category=<id>` przekierowuje trwale na `/c/<ścieżka>`. |
| S7 | Mega menu: na szerokim ekranie pasek działów (kategorie główne), panel działu z kategoriami 2. poziomu i ich dziećmi (3. poziom) oraz linkiem „Wszystko z działu”; na wąskim ekranie przycisk „Menu” z rozwijaną listą trzech poziomów. Linki działów są w HTML każdej strony; poziomy 2 i 3 ładują się przy pierwszym otwarciu menu (`GET /api/menu`), więc nie ma ich w HTML. Głębsze poziomy przez podkategorie na stronie kategorii. |
| S8 | Wyszukiwanie: fraza 2–100 znaków; szuka w nazwie (z marką), nazwach kategorii produktu i krótkim opisie; wszystkie słowa muszą pasować poza polskimi słowami pomijanymi (`polish_stop`: „do”, „na”, „dla”, „z” itd.), więc „buty do biegania” znajduje buty z kategorii „Bieganie”; fraza z samych słów pomijanych nie znajduje niczego; tolerancja literówek; fraza krótsza niż 2 znaki: komunikat bez wyników. |
| S9 | Pola wyboru (osie, „Tylko dostępne”) i sortowanie działają od razu po zmianie; cena po Enter albo opuszczeniu pola; aktywne filtry jako lista do usunięcia pojedynczo i „Wyczyść filtry”; bez JavaScriptu formularz z przyciskiem „Pokaż wyniki”. |
| S10 | Drzewo kategorii do menu nie daje się pobrać: nagłówek bez menu (logo, wyszukiwarka, koszyk, konto), wpis w logu serwera, reszta strony działa (koszyk nie zależy od katalogu). Strona produktu w ISR może zostać zapisana bez menu do następnej rewalidacji. |
| S12 | Marka i parametry to warunki produktu, nie wariantu: kilka marek to „lub”; parametr działa jak oś (kilka wartości jednej nazwy to „lub”, różne nazwy „i”). Faseta „Marka” i faseta każdej nazwy parametru liczą jak oś: liczba przy wartości to `total` po jej dodaniu (przy marce i nazwie z wyborem: po wybraniu tylko tej wartości). Wartości porównywane dokładnie, z wielkością liter. Parametr o nazwie z `:` nie ma fasety (format filtra dzieli wpis na pierwszym `:`). |
| S11 | Świeżość list: nowy produkt w wynikach albo zmiana kolejności i przynależności do filtrów po zmianie ceny lub stanu jest widoczna najpóźniej po 60 s (TTL odpowiedzi listy w Varnishu), bez szerokiego tagu list czyszczonego po każdej aktualizacji indeksu. Strona produktu jest świeża od razu (PRODUCT-PAGE). |
| A1 | Ceny i dostępność w indeksie: Catalog dostaje port `ProductOfferFacts`, którego adapter jest w `Cart_Infrastructure` i woła Cart `GetProductOffers` (ta sama reguła „możliwy do kupienia” i cena „od” co na kafelku). Catalog nie zależy od Pricing, Inventory ani Cart. |
| A2 | Polska analiza tekstu przez oficjalną wtyczkę Elasticsearch `analysis-stempel`: własny obraz `infra/elasticsearch/Dockerfile` (`FROM` oficjalnego obrazu + instalacja wtyczki). |
| A3 | Kategoria dostaje slug w domenie Catalog (`CategorySlug`, unikalny wśród rodzeństwa); ścieżkę slugów liczy odczyt drzewa, bez kolumny w bazie. Nazwa osi wariantu nie może zawierać `:` (reguła `VariantAxes`, potrzebna formatowi filtra). |
| M1 | Model R: warunki i fasety liczone z pól produktu (tokeny), `nested` jednego poziomu tylko tam, gdzie cena musi należeć do tego samego wariantu co opcja. Równoważność z warunkiem „ten sam wariant” (S2) wynika z dwóch reguł domeny: wariant ma najwyżej 2 osie (`VariantAxes::MAX_AXES`), a krotki opcji wariantów jednego produktu są unikalne (`ProductVariants`, `DuplicateVariantValues`). Budowa dokumentu odrzuca produkt, który ich nie spełnia (`SearchIndexError`), zamiast liczyć go błędnie. |
| M2 | Listing to jedno żądanie `_msearch`: wyniki strony oraz grupy agregacji pogrupowane według zestawu warunków (każda grupa `size: 0` z warunkami w `query`), zakres cen bez warunków opcji dwoma wyszukiwaniami „top 1”. Listing z frazą to strona i jedno wyszukiwanie faset `size: 0` z grupami jako agregacjami (jedno żądanie); fraza bez dokładnego trafienia daje drugie takie żądanie z literówkami („Zapytanie”). Błąd którejkolwiek części `_msearch` to błąd całej odpowiedzi (jak dziś: 503 albo 500), nigdy częściowe fasety. Odpowiedź `GET /api/v1/products` i sklep bez zmian. |
| M3 | Indeks ma zawsze 1 shard: niezmiennik, nie ustawienie (stała `ProductIndexDefinition::SHARDS`, bez wartości chartu i bez zmiennej; uzasadnienie i warunki zmiany w „Ryzyka i ograniczenia”). Indeks jest posortowany po `sort_path` (ścieżka głównej kategorii), więc produkty jednej kategorii leżą obok siebie. |
| M4 | `refresh_interval` z parametru `SEARCH_REFRESH_INTERVAL` (domyślnie `1s`; w `prod` `5s` warunkowo, do potwierdzenia pomiarem W16 razem z PERF-6). Ustawienie dynamiczne: `catalog:search-index:setup` nadaje je istniejącemu indeksowi, bez przebudowy. Nie wchodzi do skrótu definicji. |
| M5 | Przebudowa nie gubi zapisów (W19a): na czas przebudowy nowy indeks ma drugi alias `<alias>-rebuild`, a każdy pojedynczy zapis idzie jednym `_bulk` do obu aliasów z wersją `external_gte`. |
| M6 | Wyszukiwania faset i zakresu cen listingu korzystają z natywnego request cache Elasticsearcha (`request_cache: true` w nagłówku wyszukiwania `_msearch`; unieważniany przy odświeżeniu); strona z trafieniami ma `request_cache: false` (wpis głębokiej strony ma setki KB i wypycha fasety, a powtórzenie tej samej strony przed odświeżeniem obsługuje Varnish); bez cache aplikacyjnego i bez materializowanych liczników faset (decyzja o licznikach po PERF-0). |
| M7 | Zmiana definicji indeksu nie blokuje wdrożenia: `catalog:search-index:setup` przy innym `definition_hash`, innej wersji formatu dokumentu (`_meta.document_version`) albo indeksie aliasu z więcej niż jednym shardem wypisuje ostrzeżenie z instrukcją `catalog:reindex` i kończy się powodzeniem. Pozostałe odmowy `setup` bez zmian; przy aktywnym przebiegu przebudowy, którego indeks ma definicję i wersję formatu tego kodu, i aliasie na jednym indeksie `setup` kończy się powodzeniem bez zmian, a przy indeksie przebiegu innej wersji (wdrożenie niezgodne w trakcie przebudowy) odmawia (`docs/features/async-indexing/spec.md`). Na etapie demo przejście na nową definicję to okno serwisowe: wdrożenie, potem przebudowa; do jej końca listing nie działa poprawnie. Bez zgodności starej i nowej wersji i bez mechanizmu migracji. |
| M8 | Wymagania W8 i W9 bez zmian. Etap B nie buduje materializowanych faset; gdy pomiar na worf.pl pokaże, że model ich nie spełnia, etap kończy się raportem z wariantami i decyzją właściciela. |
| M9 | Sklep czyta wyłącznie przez alias `<alias>-published` (filtr `term` `status: published`, ten sam indeks co `<alias>`) i tylko wyszukiwaniem (`_msearch`, `_search`, `_count`): Elasticsearch nakłada filtr aliasu na każde wyszukiwanie, a odczyt po identyfikatorze (GET, `mget`) by go ominął. Nowy indeks aliasu ma oba aliasy od początku, `setup` dodaje brakujący alias opublikowany do indeksu aliasu, a przebudowa (synchroniczna i `--async`) przepina oba w jednym żądaniu `_aliases`. Czytelnicy, którzy muszą widzieć szkice (przebudowa poddrzewa kategorii, liczba dokumentów, zapisy), zostają na `<alias>`. Warunek `status: published` w zapytaniu zostaje. Test `ElasticsearchClientUsersTest` wymienia klasy z klientem Elasticsearcha (`docs/features/admin-queries/spec.md`, D13). |

## Przepływ danych

```
sklep (ISR /, /szukaj, /c/<ścieżka>) → Varnish (API_CATALOG_URL) → GET /api/v1/categories, GET /api/v1/products
                                                                    (q, filtry, sort, fasety) → Elasticsearch
ProductCreated, ProductChanged ─────────────→ Catalog IndexProduct ──┐
VariantPriceChanged → Pricing_Infrastructure ┬→ Catalog ProductIndexing::reindex ─→ dokument: Catalog (DBAL)
StockLevelChanged  → Inventory_Infrastructure┘                        + ProductOfferFacts (adapter Cart → GetProductOffers)
make seed: catalog → pricing → ordering → inventory → catalog:reindex → storefront:cache:purge-all
```

## Catalog: slug kategorii (A3, S6)

- `CategorySlug` (`Catalog_Domain`): format jak `Slug` produktu (małe litery `a-z`, cyfry, pojedyncze myślniki, bez
  myślnika na początku i końcu), 1–60 znaków. `Category::createRoot`, `createChild` i `reconstitute` przyjmują slug.
- Unikalność wśród rodzeństwa pilnuje handler `CreateCategory` (`CategorySlugTaken`, `Conflict`) i unikalne indeksy
  w bazie: `(parent_id, slug)` oraz częściowy `(slug) WHERE parent_id IS NULL`. Unikalność ścieżki wynika z nich.
- Kolumna `catalog_category.slug` jest `NOT NULL`; migracja wypełnia istniejące wiersze identyfikatorem kategorii
  (UUID spełnia format i jest unikalny). Dane demo (`fixtures/catalog.yaml`) mają `slug` w każdym węźle, a loader
  demo przekazuje go do `CreateCategory`.
- `CategoryNode` ma `slug` i `path` (slugi od korzenia połączone `/`, liczone w rekursji `GetCategoryTreeHandler`).
  Ten sam schemat zwracają `GET /api/v1/categories` (sklep, `openapi.json`) i `GET /api/v1/admin/categories`
  (panel, `openapi-admin.json`).
- `GET /api/v1/products/{slug}` (PRODUCT-PAGE): każdy element `breadcrumb` ma `path` (z `CategoryPath` i slugów
  przodków).
- Sklep rozwiązuje `/c/<ścieżka>` po drzewie z `GET /api/v1/categories`.

## Catalog: nazwa osi bez dwukropka (A3)

- `VariantAxes::fromList` odrzuca nazwę zawierającą `:` (`InvalidVariantAxes`), bo filtr osi w API ma format
  `<oś>:<wartość>`. Dane demo nie mają takich nazw.

## Catalog: indeks wyszukiwania

### Dokument

Pola dokumentu istotne dla wyszukiwania i filtrów (`ProductIndexDefinition`, `dynamic: strict`):

| Pole | Typ | Treść |
|---|---|---|
| `name` | `text` z analizatorem `polish_text`, podpola `name.sort` (`keyword` z normalizerem: małe litery, `asciifolding`), `name.folded` i `name.ng` (`text`, `norms: false`, analizator `name_ngram`: tokenizer `ngram` 2–3 znaki z `token_chars: []`, filtr `lowercase`; fraza listy panelu jako `match_phrase`, `docs/features/admin-queries/spec.md`, D15) | nazwa |
| `category_names` | `text` z `polish_text`, podpole `folded` | nazwy kategorii produktu i ich przodków |
| `short_description` | `text` z `polish_text`, podpole `folded` | krótki opis |
| `variants` | `nested` (jeden poziom) | jeden obiekt na wariant: `gross` (`long`, brak przy braku ceny), `purchasable` (`boolean`), `options` (`keyword`, pary `<oś>␟<wartość>`, separator U+001F), `axes` (`keyword`, `index: false`, osie wariantu). Czytane tylko przez warunki i agregacje, w których cena musi należeć do tego samego wariantu co opcja, i przez fasetę osi z kilkoma wartościami jednej osi |
| `facets` | `keyword` | tokeny produktu do warunków i faset jednym przejściem: `#<id>` każdej kategorii z `category_ancestor_ids`, `@<oś>` każdej osi wariantów, `<oś>␟<wartość>` każdej opcji wariantów, `$`, gdy produkt ma wariant możliwy do kupienia |
| `buy_facets` | `keyword` | to samo z samych wariantów możliwych do kupienia (bez `$`); pusta lista bez takiego wariantu |
| `pair_any`, `pair_buy` | `keyword` | dla wariantu z opcjami x i y (dwie osie) tokeny `x␞y`, `y␞x`, `x␞@<oś y>`, `y␞@<oś x>` (separator U+001E); `pair_buy` tylko z wariantów możliwych do kupienia |
| `purchasable` | `boolean` | produkt ma wariant możliwy do kupienia |
| `buy_prices` | `long`, bez `doc_values` | różne ceny wariantów możliwych do kupienia; tylko filtr zakresu ceny |
| `from_gross` | `long` | cena „od” (najniższa cena wariantów możliwych do kupienia); brak, gdy produkt nie ma takiego wariantu |
| `max_gross` | `long` | najwyższa cena wariantów możliwych do kupienia; brak jak wyżej |
| `sort_path` | `keyword`, nieindeksowane (`index: false`) | identyfikatory ścieżki głównej kategorii od korzenia połączone `/`; klucz sortowania indeksu (M3) |
| `status` | `keyword` | `published` albo `draft`; każde zapytanie sklepu dopasowuje tylko `published` |
| `brand` | `keyword` | marka produktu (`catalog_product.brand`, wartość jak zapisana); brak pola, gdy produkt nie ma marki |
| `parameters` | `keyword` | tokeny parametrów produktu tą samą składnią co osie (`ProductFacetTokens`): `@<nazwa>` i `<nazwa>␟<wartość>` każdego parametru; nazwa i wartość jak zapisane (wielkość liter zostaje) |
| `published_at` | `long` (mikrosekundy) | chwila pierwszej publikacji (`catalog_product.first_published_at`); sortowanie „Najnowsze”; brak, gdy produkt nigdy nie był opublikowany |
| `id_hi`, `id_lo` | `long` (`index: false`, doc values, wykluczone z `_source`) | 16 bajtów `id` jako dwie liczby ze znakiem z odwróconym bitem znaku, więc kolejność par jest kolejnością `id`: klucz remisu sortowania listingu (porównanie dwóch liczb zamiast tekstu UUID) |
| `name_order`, `updated_at`, `has_images`, `product_version` | `keyword` (`index: false`, doc values), `long` (mikrosekundy), `boolean`, `long` (`index: false`) | pola listy produktów panelu: klucz sortu nazwy (`ProductNameOrder`, tylko doc values: wykluczony z `_source`), chwila zmiany, lista zdjęć niepusta, wersja produktu z bazy (`docs/features/admin-queries/spec.md`, „Lista produktów z indeksu wyszukiwania”); sklep ich nie czyta |

Pozostałe pola (`id`, `version`, `slug`, `main_category_id`, `category_ids`, `category_ancestor_ids` z filtrem
kategorii, `main_image`) służą do filtra kategorii i do wyświetlenia listy.

- Tokeny i ich składnię buduje jedna klasa w `Catalog_Infrastructure` (`ProductFacetTokens`), z której korzystają
  zapis dokumentu (`ProductIndexDefinition::source`) i zapytania; `ProductDocument` dostaje ścieżkę głównej kategorii
  (`mainCategoryPath`) z migawki. Odczyt tokenu: zawiera U+001F → opcja; inaczej `#` → kategoria, `@` → oś, `$` →
  dostępność. Oś i wartość nie zawierają znaków sterujących (reguła tekstów `Text::hasForbiddenCharacters`, w tym
  U+001E i U+001F), więc separatory są jednoznaczne; `#`, `@`, `$` i znaki wyrażeń regularnych w nazwach osi
  i wartościach są dozwolone, a zapytania z prefiksem (`include` w `terms`) ucieczkują każdy znak poza literą i cyfrą.
- Budowa dokumentu kończy się `SearchIndexError` z identyfikatorem produktu (przebudowa kończy się błędem, alias
  zostaje na starym indeksie; wiadomość reindeksacji trafia do `failed`), gdy wariant ma więcej niż 2 opcje, dwa warianty produktu mają tę samą krotkę opcji albo oś lub wartość
  zawiera U+001E lub U+001F (dane zapisane przed regułą tekstów); to samo dotyczy nazwy i wartości parametru.

- Analizator `polish_text`: tokenizer standardowy, `lowercase`, `polish_stem` (wtyczka `analysis-stempel`, A2),
  `asciifolding`. Podpola `folded`: tokenizer standardowy, `lowercase`, `asciifolding` (bez stemmera):
  łapie frazy bez polskich znaków i formy, których stemmer nie sprowadza. Fraza jest analizowana analizatorami
  wyszukiwania (`search_analyzer`) z filtrem `polish_stop` przed stemmerem i przed `asciifolding`
  (`polish_search`, `folded_search`); indeks zostaje bez zmian, więc słowo pomijane w opisie dalej jest w indeksie,
  ale fraza go nie wymaga. Pomiar przed zmianą: na danych `make seed` „buty do biegania” dawało 0 wyników, a „buty
  biegania” 12 (`operator: and` wymagał słowa „do”).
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
  `GetProductOffers::MAX_PRODUCTS` (48). Deptrac: `Cart_Infrastructure`, `Pricing_Infrastructure`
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
  (`failed-retry`) zapisuje aktualny stan do indeksu aktywnego.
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
  unieważnienie produktów wsadu w cache sklepu (PRODUCT-PAGE, `invalidateTags` częściami po 100 tagów). Unieważnienie
  idzie także po błędzie indeksu (strony nie pochodzą z indeksu), a błąd jest rzucany po nim. Wariant nieznany
  Catalogowi albo „brak produktu”: zdarzenie obsłużone. Błąd przejściowy (ES, oferta) → ponowienie całego wsadu,
  trwały → do `failed` tylko zdarzenia zawodzącego produktu. `ReindexProductOnPromotionChange` na `PromotionPricesChanged` (transport `events`) tak
  samo, ale `productId` jest w zdarzeniu, bez `GetVariant`, a unieważnia osobny konsument.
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
| `brand` | powtarzany, do 20 wpisów, każdy 1–60 znaków; forma `brand[]` jest odrzucana | marki (S12), dokładnie |
| `parameter` | powtarzany `<nazwa>:<wartość>` (podział na pierwszym `:`), do 50 wpisów, do 5 różnych nazw; nazwa 1–60, wartość 1–200 znaków; forma `parameter[]` jest odrzucana | wartości parametrów (S12), dokładnie |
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
  ceny i `total` (warunki strony) to jego agregacje `filter`; zapas z literówkami to drugie takie `_msearch`. Warunek
  wariantu jest w `filter`, więc nie zmienia oceny trafności ani kolejności strony. Powód podziału: wyszukiwanie
  z agregacjami i stroną naraz ocenia każde trafienie frazy, a wyszukiwanie `size: 0` tylko je filtruje; strona bez
  liczenia ocenia tylko trafienia, które mogą wejść na stronę, a wyszukiwanie faset nie zależy od strony ani sortu,
  więc kolejne strony i sorty biorą je z request cache (pomiar: opis PR podziału, linia bazowa
  `docs/reports/es-profiling-2026-12-05.md`).
- Marka i parametry (S12) to warunki na polach produktu: `terms` na `brand` z wybranymi markami i dla każdej wybranej
  nazwy parametru `terms` na `parameters` z tokenami `<nazwa>␟<wartość>` jej wybranych wartości. Są w warunkach strony,
  każdej grupy faset, zakresu ceny i `total`, ale nie w `query` z frazą: o zapasie z literówkami decyduje dalej sama
  fraza w kategorii, a fasety marki i parametrów mogą liczyć się bez własnego warunku w tym samym wyszukiwaniu faset
  frazy.
- Produkt bez wariantu możliwego do kupienia (`from_gross` brak) jest w wynikach bez `priceMin`, `priceMax`
  i `available`; którykolwiek z nich go wyklucza. Nie wchodzi do `facets.price`.
- Sortowanie: `relevance` → `_score`, potem `name.sort`, `id`; `name` → `name.sort`, `id`; `price_asc`/`price_desc` →
  `from_gross` (brakujące na końcu), potem `name.sort`, `id`; `newest` → `published_at` malejąco (brakujące na końcu),
  potem `name.sort`, `id`. Remis rozstrzyga para `id_hi`, `id_lo` (ta sama kolejność
  co `id`, a porównanie liczb zamiast tekstu jest tańsze; raport
  `docs/reports/es-listing-stage-2-2026-12-03.md`). Indeks poprzedniej definicji (bez tych pól, do przebudowy po
  wdrożeniu) sortuje je jako brakujące (`unmapped_type: long`), więc remis rozstrzyga numer dokumentu w shardzie: przy
  jednym shardzie, bez replik i bez zapisów (stary indeks `strict` odrzuca każdy dokument z nowymi polami) kolejność
  jest stała między stronami. Kolejność remisów zmienia się raz przy wdrożeniu i raz przy przepięciu aliasu. Klucz `id`
  za parą tego nie zmienia, a kosztuje: Lucene kopiuje wartość każdego klucza dla każdego kandydata (pomiar w raporcie).
- Okno wyników to 10 000 (`index.max_result_window`): strona zaczynająca się za oknem jest pusta z prawdziwym `total`.
  `ProductPage` ma `pageCount`, liczbę stron osiągalnych w oknie (`ceil(min(total, okno) / perPage)`, 0 bez wyników);
  okno zna tylko adapter wyszukiwarki (`maxResultWindow`). Sklep nie liczy stron z `total`: pokazuje „Strona X
  z `pageCount`”, „Następna” tylko przed stroną `pageCount`, „Poprzednia” ze strony za końcem prowadzi do `pageCount`,
  a licznik produktów pokazuje `total`. Odpowiedź bez liczbowego `pageCount` daje listing bez paginacji.
  `total` jest dokładny i uwzględnia warunek wariantu. Listing bez frazy liczy go w grupie faset z warunkami strony
  (wyszukiwanie `size: 0`, `track_total_hits: true`; gdy żadna faseta nie ma tych warunków, osobne wyszukiwanie
  `size: 0` bez agregacji), a strona ma `track_total_hits: false`, więc sortowanie pomija segmenty bez lepszych
  trafień; listing z frazą liczy go w wyszukiwaniu faset (agregacja `filter` z warunkami strony, bez warunków
  wariantu jego trafienia).

### Fasety

Odpowiedź `ProductPage` ma pole `facets`, liczone w tym samym `_msearch` co wyniki (M2). Każda faseta widzi status,
frazę i kategorię oraz warunek wariantu bez swojego warunku. Faseta z tym samym zestawem warunków należy do jednej
grupy, czyli jednego wyszukiwania `size: 0` z tymi warunkami w `query` (z frazą: agregacji `filter` z tymi warunkami
w jednym wyszukiwaniu faset). Wyszukiwania faset nie zależą od strony ani
sortowania, więc trafiają do natywnego request cache (M6) także między stronami i sortowaniami listingu; listing bez frazy liczy fasety bez dopasowania tekstu:

| Warunki faset | Jak liczone |
|---|---|
| bez osi i ceny (z dostępnością albo bez) | jedno `terms` po `facets` (z dostępnością: `buy_facets`): kategorie (`#`), osie (`@`), wartości i `availableCount` (`$`) naraz |
| jedna wartość jednej osi, bez ceny | `terms` po `pair_any` (`pair_buy`) z prefiksem `x␞`: osie (`@`) i wartości innych osi wariantów z tą wartością |
| dwie osie bez ceny | wartości osi wybranych z `pair_*`; innych osi nie ma (wariant ma najwyżej 2) |
| oś wybrana bez ceny i bez innej osi | to samo wyszukiwanie co faseta listingu bez osi (ten sam wpis cache) |
| cena, kilka wartości jednej osi przy osiach bez wyboru | `nested` na `variants` zawężone polami produktu, `terms` na `variants.axes` i `variants.options` z `reverse_nested` (produkt raz) |
| `categories` przy warunkach osi albo ceny | `filters` po `category_ancestor_ids` (jeden `term` na kategorię fasety) w grupie z pełnym warunkiem wariantu |
| `availableCount` przy warunkach osi albo ceny | liczba trafień wyszukiwania z warunkiem wariantu i dostępnością (`size: 0`, dokładny `total`); przy `available` albo cenie równa `total` |
| `price` bez warunków osi | dwa wyszukiwania „top 1” sortowane po `from_gross` rosnąco i `max_gross` malejąco wśród produktów z `purchasable` |
| `price` z warunkami osi | `nested` (cena i opcja w tym samym wariancie), `min` i `max` z `variants.gross` |

- `terms` po polach tokenów i po `variants.axes` i `variants.options` zwracają wszystkie kubełki, gdy jest ich do
  10 000 (`size` 10 000 daje każdemu shardowi `shard_size` większy od liczby tokenów, więc liczby są dokładne). Limity 10 osi i 30 wartości stosuje API przy budowie odpowiedzi,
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
- `brands`: `[{value, count}]`, 30 marek z największą liczbą produktów (przy równej po nazwie), liczone ze wszystkimi
  warunkami poza marką; wybrana marka jest zawsze w liście, także z 0, a ucięta limitem dochodzi na końcu.
- `parameters`: `[{name, values: [{value, count}]}]`, jak `options` (S12): 10 nazw bez wyboru z największą liczbą
  produktów, każda z 30 wartościami; nazwa wybrana (z `parameter`) zawsze w liście, z wartościami liczonymi bez jej
  warunku i wybranymi wartościami także z 0; kolejność nazw jak osi (nazwa wybrana ma `total`). Nazwa z `:` się nie
  pojawia. Kategorie, osie, `price` i `availableCount` uwzględniają warunki marki i parametrów.

#### Marka i parametry: jak liczone

Każda faseta marki i parametrów ma własny zestaw warunków (wszystkie warunki strony poza swoim), więc jest osobną
częścią pierwszego `_msearch` z jedną agregacją `terms` o `size` 10 000 (z frazą: agregacją `filter` z tymi warunkami
w wyszukiwaniu faset frazy):

| Część | Warunki | Agregacja |
|---|---|---|
| marka | warunek wariantu strony, parametry | `terms` po `brand` |
| parametry bez wyboru | warunek wariantu strony, marka, parametry | `terms` po `parameters`: nazwy (`@`) i wartości naraz |
| nazwa wybrana N (do 5) | warunek wariantu strony, marka, parametry poza N | `terms` po `parameters` z `include` wartości N |

- Przepełnienie (`sum_other_doc_count` > 0) jak w grupach osi: dalsze wyszukiwania z tymi samymi warunkami: nazwy
  (`include` tokenów `@`, rozmiar 10 plus liczba nazw wybranych), potem 30 wartości każdej nazwy; marka i nazwa
  wybrana: 30 wartości oraz wybrane wartości przez `include` z listą dokładnych wartości.
- Jedna agregacja na wyszukiwanie z samymi filtrami w `query` pozwala Elasticsearchowi policzyć `terms` z list
  dokumentów termów zamiast dokument po dokumencie; ta sama agregacja z drugą obok albo `size` 30 (`shard_size`
  mniejszy niż liczba marek) traci tę ścieżkę.
- Pomiar przed implementacją (szczebel 2 skilla `perf`; 10 000 191 produktów profilu `server` lokalnie, pola `brand`
  i `parameters` w indeksie tymczasowym, host obciążony innymi stosami, więc wynik porównawczy; mediany `took` z 5
  powtórzeń bez request cache, katalog / kategoria 2,07 mln / 646 tys. / 84 tys.): dzisiejsza agregacja `facets`
  226 / 45 / 18 / 4 ms; `parameters` 89 / 19 / 6 / 3 ms; `brand` (`size` 10 000) 15 / 4 ms, a `size` 30 70 / 15 ms;
  obie w jednym wyszukiwaniu jako agregacje `filter` (listing z frazą) 114 / 29 ms; `parameters` z wybraną marką
  albo nazwą 3–38 ms. Listing bez frazy i filtrów kosztuje więc w Elasticsearchu około połowę więcej niż grupa
  `facets` (jest w request cache do odświeżenia indeksu). W danych demo jest 1857 różnych tokenów parametrów
  i 312 marek (średnio 4,5 parametru na produkt), więc przepełnienie nie występuje.

Nagłówki: `Cache-Control` i `xkey` jak w PRODUCT-PAGE (`public, max-age=60`, bez `s-maxage`; `catalog`
i `product-<id>` produktów strony). Varnish trzyma odpowiedź listy po pełnym URL najwyżej 60 s. Unieważnianie (S11):
- purge `product-<id>` z PRODUCT-PAGE usuwa listy, na których produkt już jest (nowa cena i dostępność na kafelku
  przychodzą z oferty);
- listy, na których produktu nie było (nowy produkt, nowe dopasowanie filtra), i kolejność po zmianie ceny odświeża
  TTL: najpóźniej 60 s plus czas reindeksacji; bez tagu list czyszczonego po zapisie w ES;
- `catalog` (pełne unieważnienie po `make seed`) obejmuje wszystkie listy.

OpenAPI (`openapi.json`) opisuje parametry, `facets` i błędy; klient sklepu jest z niego wygenerowany. Test
funkcjonalny składa adres w formacie tego klienta (powtarzany `option`).

## Sklep (`apps/store`)

### Trasy i dane

- `/` (wszystkie produkty), `/c/[...path]` (kategoria), `/szukaj` (wyniki dla `q`): jeden komponent listingu, HTML
  w cache ISR (S4, „Cache HTML listingów”), odczyty przez `API_CATALOG_URL`.
- Kolejność odczytów: drzewo kategorii (jeden odczyt na żądanie, `React.cache`, wspólny dla layoutu z mega menu,
  `generateMetadata` i strony), potem `GET /api/v1/products` (na `/c/` z id kategorii z drzewa; na `/` równolegle
  z drzewem), potem oferty (`GET /api/v1/product-offers`). Jedno wejście to jedno żądanie na endpoint.
- Odczyty listingu nie trafiają do data cache Next.js (`cache: "no-store"`, bez `next.revalidate` i tagów); pod renderem
  listę cache'uje Varnish. Odczyt drzewa w layoucie na stronie produktu (ISR) ma tag `catalog` jak inne odczyty tej
  strony.
- `/c/[...path]`: kategoria wskazana ścieżką w drzewie; brak → `notFound()` (404, `noindex`).
- `/?category=<id>`: istniejąca kategoria → trwałe przekierowanie (`permanentRedirect`, 308) na `/c/<ścieżka>`
  z pozostałymi parametrami; nieznana kategoria → 404, niepoprawny id (400 API) → „Nieprawidłowy filtr”.
- `/szukaj` bez `q` albo z frazą krótszą niż 2 znaki po przycięciu: „Wpisz co najmniej 2 znaki.” bez wywołania listy
  produktów; fraza dłuższa niż 100 znaków jest przycinana do 100. Parametr `kategoria=<ścieżka>` zawęża wyniki do
  kategorii (sklep zamienia ścieżkę na `category` API); nieznana ścieżka → „Nieprawidłowy filtr”.
- `q` na `/` i `/c/` jest pomijany (nie trafia do API ani do adresów linków).
- Parametry URL sklepu: `q`, `sort` (`trafnosc`, `nazwa`, `cena-rosnaco`, `cena-malejaco`, `najnowsze`), `cena-od`,
  `cena-do` (pełne złote; sklep przekazuje `<liczba>00` jako grosze tylko dla napisu z samych cyfr, każdą inną wartość
  bez zmian, więc API odpowiada 400), `dostepne=1`, `o=<oś>:<wartość>` (powtarzany, jak w API), `marka=<marka>`
  (powtarzany, `brand` API), `p=<nazwa>:<wartość>` (powtarzany, `parameter` API), `kategoria` (tylko `/szukaj`),
  `page`. Kategoria na `/` i `/c/` wyłącznie w ścieżce. Nieznana wartość `sort` albo `dostepne` →
  „Nieprawidłowy filtr”; 400 API → „Nieprawidłowy filtr”. Każda zmiana filtra lub sortowania usuwa `page`.
- „Nieprawidłowy filtr” ma link „Zobacz cały katalog” (`/`) i link powrotu do tego samego listingu. Cena, która nie
  jest napisem z samych cyfr, to jedyna przyczyna widoczna dla sklepu: gdy reszta parametrów przechodzi sprawdzenie
  sklepu (znany `sort`, `dostepne=1`), link „Pokaż wyniki bez błędnej ceny” usuwa tylko tę cenę (pozostałe filtry,
  sortowanie i fraza zostają). W każdym innym przypadku „Pokaż wyniki bez filtrów” prowadzi do listingu bez filtrów
  i sortowania (na `/szukaj` z frazą); na `/` tego linku nie ma, bo jest nim „Zobacz cały katalog”.

### Cache HTML listingów

- `proxy.ts` przepisuje `/`, `/szukaj` i `/c/<ścieżka>` na wewnętrzną trasę `/listing-cache/q<parametry>[/szukaj|/c/<ścieżka>]` (`src/catalog/listing-cache.ts`). Adres z parametrem, którego jego strona nie czyta
  (`utm_*`, `gclid`, dowolny inny, a na `/` i `/c/` także `q` i `kategoria`), nie jest przepisywany i renderuje się przy żądaniu bez cache, żeby takie adresy
  nie zapełniały Redisa cache; tak samo stary adres `/?category=<id>`. Next.js (16.4–16.6) wysyła nagłówek `Location`
  przekierowania renderowanego dla wpisu ISR dwa razy (vercel/next.js#95913), więc przekierowanie nigdy nie trafia do
  wpisu: proxy przepisuje adres kategorii tylko wtedy, gdy ścieżka slugów jest w bieżącym drzewie, które proces trzyma
  w pamięci tyle, ile żyje wpis listingu (4 s; odczyt przez Varnisha, poza data cache Next; na pierwszy odczyt czeka
  tylko pierwsze żądanie procesu, kolejne w czasie odświeżania odpowiadają z poprzedniego drzewa). Stary adres przemianowanej
  kategorii (przekierowanie 308) i nieznany (404) renderują się przy żądaniu jak dotąd, a po błędzie odczytu drzewa
  każdy adres kategorii przez te same 4 s. Trasa wewnętrzna kategorii sprawdza ścieżkę w drzewie swojego renderu
  i dla ścieżki, której w nim nie ma (kategoria przemianowana po odczycie drzewa w proxy), rzuca błąd zamiast
  przekierować: błąd nie trafia do wpisu, a w ciągu 4 s proxy kieruje adres do przekierowania. Segment `q…` to wszystkie
  parametry adresu poza `_rsc` (parametr żądań routera klienta), posortowane po nazwie (kolejność wartości
  powtórzonego parametru zostaje), w base64url: ten sam listing z parametrami w innej kolejności ma jeden wpis,
  a adresy, które mogą wyrenderować się inaczej, nigdy nie dzielą wpisu. Wejście wprost na `/listing-cache/...` daje 404.
  Przeglądarka widzi tylko adres publiczny.
- Trasy wewnętrzne są ISR (`dynamic = "force-static"`, `revalidate = 4`, pusta `generateStaticParams`) i oddają stronę
  publiczną z parametrami odczytanymi z segmentu. HTML i RSC trafiają do wspólnego cache ISR w Redisie cache
  (`cache-handler.mjs`, „Cache ISR” w `docs/features/product-page/spec.md`). Handler usuwa wpis po 1,5 × `revalidate`,
  a do tego czasu podaje stary i renderuje go w tle, więc HTML listingu ma najwyżej 6 s; tyle samo żyje wpis z błędem
  katalogu.
- Świeżość tylko czasem, bez tagów produktów: rewalidacja tagu przegląda cały hasz tagów Redisa cache, więc wpisy
  listingów z tagami produktów podrożyłyby każdą z 50 rewalidacji na sekundę, a 6 s mieści się w W16
  (`docs/features/performance-program/plan.md`) razem z purge Varnisha pod spodem. Wpis dziedziczy tylko tag
  `catalog` odczytu drzewa w layoucie, więc pełne unieważnienie katalogu usuwa też listingi.
- Wpis nie zawiera danych klienta: `force-static` daje stronie puste `cookies()` i `headers()`, a to, co zależy od
  zalogowania, ładuje Client Component.
- Redis cache niedostępny: każde wejście renderuje się jak bez cache, bez błędu.

### Widok listingu (komponenty shadcn/ui; wygląd: `docs/features/visual-design/spec.md`)

- Breadcrumby: „Wszystkie produkty” › kategorie ścieżki (linki `/c/<ścieżka>`; ostatni element bez linku); na
  `/szukaj`: „Wszystkie produkty” › „Wyniki wyszukiwania” (z `kategoria` ten element jest linkiem, po nim ścieżka
  kategorii). Na `/` breadcrumbów nie ma.
- `h1`: nazwa kategorii, „Wszystkie produkty” albo `Wyniki dla „<fraza>”`; obok liczba produktów z odmianą
  („1 produkt”, „2–4 produkty” i 22–24 itd., pozostałe „produktów”). Wyjątek: `/` w stanie domyślnym (bez filtrów,
  z domyślnym sortowaniem, `sort` brak albo `nazwa`, i `page` brak albo 1) ma nad listą hero z `h1` i kafelki działów; „Wszystkie produkty” jest wtedy `h2`,
  a nazwy produktów `h3` (`docs/features/visual-design/spec.md`, „Strona główna”).
- Panel filtrów (po lewej na szerokim ekranie, rozwijany przyciskiem „Filtry” na wąskim): „Kategorie” (faseta
  `categories` jako linki z liczbą, zachowujące filtry: na `/` i `/c/` do `/c/<ścieżka>`, na `/szukaj` z `kategoria`),
  każda oś z `options` (pola wyboru z liczbą), „Marka” z `brands` i każda nazwa z `parameters` (pola wyboru z liczbą,
  jak osie), „Cena (zł)” (pola „Cena od” i „Cena do” z klawiaturą numeryczną,
  pod nimi „Ceny od … do …” z `facets.price`), „Tylko dostępne (<liczba>)” (pole wyboru z `availableCount`).
- Nad wynikami: aktywne filtry jako linki usuwające pojedynczy filtr (na `/szukaj` także „Kategoria: …”) i „Wyczyść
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
  `type="search"`, przycisk „Szukaj”), na `/szukaj` wypełnione bieżącą frazą (w HTML z serwera, także bez JavaScriptu). Od szerokości `sm` logo, pole, koszyk i konto
  są w jednym wierszu; poniżej pole ma własny wiersz na pełną szerokość pod logo, koszykiem i kontem (nagłówek ma
  `flex-wrap`), żeby strona nie przewijała się w poziomie (`e2e/tests/site-header.spec.ts`).
- Mega menu (`nav` „Działy”) z drzewa kategorii (`GET /api/v1/categories` przez `API_CATALOG_URL`; na stronie
  produktu odczyt ma tag `catalog`, więc ISR rewaliduje się z resztą katalogu):
  - szeroki ekran (od `md`): przyciski działów; panel działu (link „Wszystko z działu” i kategorie poziomów 2–3)
    otwiera się po kliknięciu, Enter/Spacja i najechaniu myszą, zamyka Escape, kliknięcie poza menu, wyjście fokusu
    z menu, kliknięcie linku i przejście na inny dział; `aria-expanded`, fokus wraca na przycisk po Escape;
  - wąski ekran: przycisk „Menu” z rozwijaną listą działów i ich podkategorii (poziomy 2–3);
  - linki działów są w HTML także przy zamkniętym menu; poziomy 2–3 przeglądarka wczytuje raz, przy pierwszym
    otwarciu menu (`GET /api/menu`, data cache z tagiem `catalog`), ze stanem wczytywania, błędem i „Spróbuj ponownie”.
- Błąd odczytu drzewa w layoucie (S10): nagłówek bez menu, `console.error` na serwerze, strona renderuje się dalej.
  Strona, która i tak potrzebuje drzewa (`/c/…`, `/szukaj` z `kategoria`, `/?category=`), kończy się wtedy stroną błędu
  (`app/error.tsx`).

### Metadane i SEO (S5)

- `/c/<ścieżka>`: tytuł `<nazwa kategorii>[ – strona n] | Worf`, opis „Produkty z kategorii <nazwa> w sklepie Worf.”,
  kanoniczny `<STORE_URL>/c/<ścieżka>` (`?page=n` przy n > 1). `/`: tytuł `Wszystkie produkty[ – strona n] | Worf`,
  kanoniczny `<STORE_URL>/` (`?page=n` przy n > 1).
- Którykolwiek z parametrów `sort`, `cena-od`, `cena-do`, `dostepne`, `o`, `marka`, `p` → `robots: noindex, follow` i kanoniczny
  listingu bez nich i bez `page`.
- `/szukaj`: `noindex, follow`, bez adresu kanonicznego, tytuł `Wyniki dla „<fraza>”[ – strona n] | Worf` (bez frazy
  albo z za krótką `Wyszukiwanie | Worf`). Wyjątek: „Nieprawidłowy filtr” ma samo `noindex`.
- Pusta strona poza zakresem (`page` większe niż liczba stron): pusta lista z prawdziwym `total`,
  `noindex`. Niepoprawny numer strony (`0`, `abc`, ujemny): API 400 → „Nieprawidłowy filtr” z `noindex`.
- JSON-LD `BreadcrumbList` na `/c/<ścieżka>` (bezwzględne adresy; `<` zakodowane jak na stronie produktu).
- Strona produktu (PRODUCT-PAGE): linki ścieżki i `BreadcrumbList` wskazują `/c/<ścieżka>`.

## Infrastruktura

- `infra/elasticsearch/Dockerfile`: `FROM docker.elastic.co/elasticsearch/elasticsearch:9.4.10` i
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
- Liczba shardów nie jest konfiguracją (M3): każdy nowy indeks ma jeden, z stałej `ProductIndexDefinition::SHARDS`. Compose
  i chart nie mają zmiennej ani wartości na shardy (schemat chartu odrzuca `elasticsearch.shards`).
  Indeks, który istnieje, zachowuje swoją liczbę shardów (hash definicji jej nie obejmuje). `catalog:search-index:setup` nie
  zmienia ani nie przepina aliasu na inny indeks, ale indeks aliasu z więcej niż jednym shardem (np. 4 shardy na worf.pl
  przed przebudową) zgłasza tak samo jak indeks innej definicji: ostrzeżenie z instrukcją `catalog:reindex` i powodzenie
  komendy, więc nie blokuje wdrożenia (M7). Nowy indeks z przebudowy ma zawsze jeden shard, więc przebudowa jest jedyną
  drogą, którą alias przechodzi na indeks o innej liczbie shardów, i zawsze na jeden; `make -C infra/k8s reindex` uznaje
  przebieg za udany tylko przy nowym indeksie o jednym shardzie. Równoległe przeszukiwanie segmentów jednego shardu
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
- Przebudowa indeksu na klastrze: `make -C infra/k8s reindex KUBE_DIR=<katalog>`, tylko po zgodzie użytkownika
  w rozmowie, która nazywa operację i host. Cel odmawia bez zmian, gdy w przestrzeni nazw działa Job (poza Jobami
  CronJobów `rate-limit-check`, `queue-check` i `order-expiry`) albo gdy nie da się odczytać indeksu aliasu `products`;
  wypisuje bieżący indeks (z jego shardami) i jeden shard nowego i pyta o słowo `tak`. Po nim
  sprawdza Joby jeszcze raz (Job, który wystartował w czasie oczekiwania na odpowiedź, to odmowa), tworzy
  Job z zawieszonego CronJoba `reindex` (`catalog:reindex --async --wait` z obrazem, środowiskiem i sekretami wdrożonej
  rewizji; paczki obsługuje `worker-indexing`),
  czeka na niego i sprawdza, że alias wskazuje nowy indeks o jednym shardzie. Sklep działa w trakcie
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
  przebudowa (10 mln: ok. 7,3 h jednym procesem, krócej z `indexing-scale`). Mechanizm nie ma drogi bez tego okna:
  przebudowa buduje definicję kodu, który ją uruchamia, więc nowej definicji nie da się zbudować przed wdrożeniem,
  a wdrożenie niezgodne w trakcie przebudowy `setup` odrzuca. Koszyk i kasa liczą z bazy, więc okno nie dotyczy kwot
  zamówień. Po przebudowie: `make -C infra/k8s failed-retry`, kontrola `smoke`. Stara i nowa wersja nie są ze
  sobą zgodne i nie muszą być. Wycofanie: revert zmiany na `main`, wdrożenie i znów `reindex` (ta sama procedura
  w drugą stronę). Działa, bo `setup` każdej wersji od M7 ostrzega zamiast odmawiać. Kroki są w runbooku.

## Scenariusze błędów

| Sytuacja | Wynik |
|---|---|
| Nieznana ścieżka `/c/…` | 404 z `noindex` |
| Niepoprawny filtr, `relevance` bez frazy, `priceMin > priceMax`, `option` albo `parameter` bez `:` | API 400; sklep „Nieprawidłowy filtr” z `noindex` |
| Nieznana ścieżka w `kategoria` na `/szukaj` | „Nieprawidłowy filtr” z `noindex` |
| Fraza < 2 znaki na `/szukaj` | komunikat, bez wywołania listy |
| Elasticsearch niedostępny | API 503; sklep strona błędu (`app/error.tsx`) |
| Drzewo kategorii niedostępne | nagłówek bez menu (S10); listing: strona błędu; koszyk działa |
| Błąd oferty przy reindeksacji (`GetProductOffers`) | wyjątek, ponowienie wiadomości; przy przebudowie przerwanie przebudowy |
| Wariant ze zdarzenia nieznany Catalogowi | wiadomość obsłużona bez reindeksacji |
| Zdarzenie ze źródła `seed` | obsłużone bez reindeksacji (indeks przebudowuje `make seed`) |
| Wybrana wartość osi, marki albo parametru bez wyników | lista pusta, wartość widoczna z liczbą 0, „Wyczyść filtry” |
| Błąd jednej części `_msearch` (przejściowy albo trwały) | cała odpowiedź 503 albo 500, bez częściowych faset |
| Więcej różnych tokenów w listingu niż rozmiar `terms` | dalsze wyszukiwania liczą grupę dokładnie, z regułami osi i wartości wybranych; nigdy ucięte fasety ani błąd |
| Indeks starej definicji po wdrożeniu (M7) | `setup` ostrzega; do przebudowy listing niepoprawny albo ze stanem z chwili wdrożenia, zapisy reindeksacji w `failed` |
| Produkt łamiący regułę modelu (ponad 2 opcje w wariancie, powtórzona krotka, U+001E/U+001F w osi albo wartości) | `SearchIndexError` z identyfikatorem produktu: przebudowa kończy się błędem, wiadomość reindeksacji w `failed` |
| Zapis do aliasu przebudowy nieudany | przejściowo: wiadomość ponawiana, po wyczerpaniu prób w `failed`; trwale: wiadomość od razu w `failed` (jak błąd trwały pozycji głównej) |

## Kryteria akceptacji

1. Fraza z nagłówka prowadzi do `/szukaj` z wynikami; „asfalt” znajduje „Buty szosowe Tarvik Asfalt 200”, a kliknięcie
   kafelka otwiera `/p/<slug>`, skąd wariant trafia do koszyka; „kurtki” znajduje kurtki (odmiana), „spiwor” śpiwory
   (bez polskich znaków), „plecal” plecaki (literówka); dwa słowa, z których jedno nigdzie nie pasuje, nie dają wyników.
2. `/c/bieganie/buty` pokazuje produkty kategorii i podkategorii, breadcrumby i fasety; nieznana ścieżka daje 404;
   `/?category=<id>` przekierowuje trwale na `/c/<ścieżka>`.
3. Filtr „Kolor: czarny” + „Rozmiar: 42” zwraca tylko produkty z wariantem czarnym w rozmiarze 42; liczba przy każdej
   wartości równa się `total` po jej dodaniu (w osi z wyborem: po wybraniu tylko tej wartości); zakres ceny
   i „Tylko dostępne” dotyczą tego samego wariantu.
4. Sortowanie po cenie rosnąco daje kafelki w kolejności ceny „od”, produkty bez ceny na końcu.
5. Zmiana ceny w panelu zmienia przynależność produktu do filtra ceny w ciągu 90 s.
6. Mega menu otwiera się myszą i klawiaturą, zamyka Escape; linki działów są w HTML, poziomy 2–3 wczytują się
   przy pierwszym otwarciu;
   niedostępne drzewo kategorii nie psuje koszyka.
7. Listing bez filtrów ma kanoniczny `/c/<ścieżka>` i jest indeksowany; z filtrem albo sortem ma `noindex, follow`
   i kanoniczny bez parametrów; `/szukaj` zawsze `noindex, follow`, bez kanonicznego; `/c/` ma JSON-LD `BreadcrumbList`.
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
12. Zmiana `SEARCH_REFRESH_INTERVAL` działa na istniejącym indeksie po `setup`, bez przebudowy; indeks ma 1 shard
    i sortowanie po `sort_path`.
13. Kryteria pomiarowe etapu B z `docs/features/performance-program/plan.md` („Kryteria dodatkowe”, model wyszukiwania)
    zmierzone na worf.pl przy 10 mln produktów, wartościach pamięci z PERF-1 i `refresh_interval` 5 s; wynik w raporcie
    w `docs/reports/` z porównaniem do linii bazowej PERF-0. Niespełnione W8 albo W9 kończą etap raportem z wariantami
    i decyzją właściciela, bez obniżania wymagań i bez liczników faset (M8).
14. „buty do biegania” znajduje buty z kategorii „Bieganie”; fraza z samych słów pomijanych nie znajduje niczego.
15. Faseta „Marka” i fasety parametrów są na listingu i w wynikach wyszukiwania; wybór marki zawęża wyniki do jej
    produktów, dwie marki to „lub”, dwie nazwy parametru to „i”; liczba przy wartości równa się `total` po jej dodaniu
    (przy marce i nazwie z wyborem: po wybraniu tylko tej wartości), a kategorie, osie, cena i dostępność uwzględniają
    markę i parametry; także przy przepełnieniu `terms`.
16. Sortowanie „Najnowsze” daje produkty od ostatnio po raz pierwszy opublikowanego.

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
  `Text` znaki U+001E i U+001F; budowa dokumentu odrzuca dane łamiące te reguły. Katalog wyroczni ma marki
  i parametry (produkt bez marki i bez parametrów, nazwa parametru będąca prefiksem innej, ta sama wartość w dwóch
  nazwach, znaki wyrażeń regularnych), a zestaw kryteriów obejmuje markę (jedna, dwie) i parametry (jedna i dwie
  nazwy, dwie wartości jednej nazwy) razem z warunkami wariantu.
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
  niepoprawny parametr, `relevance` bez `q`), `facets` w odpowiedzi, nagłówki `Cache-Control` i `xkey`; `GET /api/v1/categories`
  i `GET /api/v1/admin/categories` ze `slug` i `path`; `breadcrumb` z `path` w szczegółach produktu.
- Vitest: parametry URL ↔ zapytanie API (złote → grosze, wartości niecyfrowe bez zmian, usuwanie `page`, `q` pomijane
  na `/` i `/c/`), metadane i `noindex`/kanoniczne dla każdej kombinacji, `BreadcrumbList`, rozwiązywanie ścieżki
  `/c/` i `kategoria`, przekierowanie `/?category=`, odmiana „produkt”, panel filtrów (pola wyboru nawigują od razu,
  cena po Enter/opuszczeniu, chipy, „Wyczyść filtry”), mega menu (klawiatura, Escape, `aria-expanded`, błąd drzewa:
  nagłówek bez menu), `/szukaj` z krótką frazą bez wywołania API, liczba żądań na wejście (`page.requests.test.tsx`).
- E2E: `search.spec.ts` (fraza z nagłówka → wyniki → strona produktu → dodanie do koszyka; przypadki z kryterium 1),
  `listing-filters.spec.ts` (mega menu → kategoria, breadcrumby, para filtrów, cena, „Tylko dostępne”, sortowanie,
  czyszczenie, `noindex` i kanoniczny w HTML, zmiana ceny w panelu zmienia wynik filtra ceny w ciągu 90 s);
  `site-header.spec.ts` (nagłówek mieści się na ekranie 375 px, także na `/szukaj`); nawigacja przez mega menu albo
  `/c/` w `catalog.spec.ts`, `price-change.spec.ts`, `stock-receipt.spec.ts`, `cart-variants.spec.ts`,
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
  - Po kontroli liczbę wiadomości w `failed` sprawdza istniejący cel `make -C infra/k8s failed`, a lokalnie
    `messenger:failed:show` w kontenerze API.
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
- Cena „od” na kafelku i sortowanie po cenie dotyczą całego produktu, a filtr i podpowiedzi ceny wariantów
  spełniających filtry: przy „Cena 100–150 zł” kafelek może pokazać „od 90 zł” (tańszy wariant poza filtrem osi).
- Filtr `polish_stop` frazy pomija też przeczenia i przyimki („bez”, „nie”, „dla”): „kurtka bez kaptura” szuka
  kurtek ze słowem „kaptur”, więc znajduje też kurtki z kapturem. Lista słów jest listą wtyczki, bez własnych wyjątków.
- Fraza łącząca słowo bez polskich znaków z formą odmienioną innego słowa może nie dać wyniku (`cross_fields` grupuje
  pola po analizatorze); typowe przypadki są w testach.
- Reindeksacja po każdej zmianie ceny i poziomu dostępności to jedno zapytanie oferty i jeden zapis ES na produkt;
  przy dużym ruchu rezerwacji (CHECKOUT) to obciążenie workera. Bez kolejkowania i łączenia zmian.
- Przynależność do filtrów ceny i dostępności jest ewentualnie spójna (reindeksacja + do 60 s TTL Varnisha).
- Dokumenty szkiców zostają w indeksie (tombstone): indeks rośnie o szkice, a każde nowe zapytanie sklepu musi mieć
  filtr `published` (bez niego pokazałoby szkice; pilnują tego testy listy i faset oraz filtr aliasu `<alias>-published`, M9).
- Wersja dokumentu z zegara: przy kilku workerach na różnych hostach przesunięcie zegarów może przepuścić starszy
  odczyt; skutek naprawia następna zmiana albo przebudowa.
- Indeks ma jeden shard (M3) i jest to niezmiennik, który pilnuje kod (stała w definicji), nie konfiguracja. Pierwszy przebieg
  faset (`terms` z `size` 10 000) jest dokładny także przy kilku shardach, dopóki różnych tokenów jest mniej niż 10 000
  (każdy shard oddaje wszystkie kubełki). Dokładność tracą ścieżka przepełnienia, której `terms` o rozmiarze 10 i 30 oddają
  z każdego shardu tylko `shard_size` kubełków (przybliżenie liczb i wyboru osi i wartości), oraz kolejność „Trafność”,
  która zależy od statystyk słów każdego shardu. Do tego shardy na jednym węźle kosztowały w etapie A 1,6–1,75 razy
  więcej CPU niż jeden, a na modelu R (10 mln, 83 listingi) 2 i 4 shardy kosztowały 8–14% i 17–29% więcej CPU bez
  wyższej przepustowości przy 8 żądaniach naraz (`docs/reports/es-listing-stage-2-2026-12-03.md`). Przejście worf.pl z 4 shardów na 1 może więc zmienić kolejność wyników frazy; liczby trafień
  i fasety się nie zmieniają.
- Powrót do wielu shardów to nowa decyzja właściciela, nie zmiana wartości. Jej warunki: więcej niż jeden węzeł
  Elasticsearch i zmierzona potrzeba równoległości ponad równoległe przeszukiwanie segmentów jednego shardu; wtedy
  trzeba też zapewnić dokładne fasety w ścieżce przepełnienia (`shard_size` nie mniejszy od liczby tokenów w tej ścieżce
  albo inne dokładne liczenie), porównać ranking „Trafność” z jednym shardem i wykonać nowy pomiar (kryteria 10 i 13).
- Produkt ma najwyżej 100 wariantów, czyli do 100 obiektów zagnieżdżonych, daleko od limitu
  `index.mapping.nested_objects.limit` (10 000).
- Obraz Elasticsearch budowany lokalnie pobiera wtyczkę z sieci przy pierwszym buildzie.
