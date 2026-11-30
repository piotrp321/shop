# Filtr i faseta „Marka” w wyszukiwarce: co zmienić w API i jak to wdrożyć

Wszystko poniżej pochodzi z czytania kodu i dokumentacji. Niczego nie uruchamiałem i nie zmieniałem żadnego pliku.

## Stan dzisiaj

- Marka jest już w domenie. `ProductBrand` (`apps/api/src/Catalog/Domain/Product/ProductBrand.php`) to tekst o długości 0–60 znaków po `Text::normalize`. Pusty tekst oznacza brak marki. Wielkość liter zostaje taka, jak ją wpisano. Kolumna `catalog_product.brand` ma domyślną wartość `''` (migracja `Version20261125100000AddProductContent`).
- Edycja marki już uruchamia reindeksację: `Product::edit` → `recordChange` → `ProductChanged` → `IndexProduct`. Nowego wyzwalacza nie trzeba.
- Indeks wyszukiwarki w ogóle nie zna marki. Nie ma jej w `ProductSearchSnapshot`, `ProductDocument`, `ProductIndexDefinition` ani w `ProductSearchQuery`.

## Zasady repo przed kodem

- To nie jest drobna poprawka. Najpierw idzie aktualizacja `docs/features/search/spec.md`: tabela „Dokument”, parametry `GET /api/v1/products`, „Zapytanie”, „Fasety”, „Znaczenie liczb”, „Ryzyka”. Potem plan i akceptacja.
- Logika zapytania i faset podlega TDD. Faza RED ma być uruchomiona przed implementacją, a raport podaje wyniki obu przebiegów.

## Zmiany po stronie API (`apps/api`)

### 1. Odczyt danych do indeksu

- `DbalProductSearchSource::PAGE_SQL`: dodać `brand` do CTE `page` i do zewnętrznego `SELECT`. To jedna kolumna z tego samego wiersza, więc plan zapytania się nie zmienia. Test, który przypina plan (`pageSql`), powinien to potwierdzić.
- `toSnapshot`: przekazać markę dalej.
- `ProductSearchSnapshot`: nowe pole `string $brand`.
- `InMemoryProductSearchSource` w testach jednostkowych: to samo pole.

### 2. Dokument

- `ProductDocument`: nowe pole `string $brand`.
- `ProductDocumentBuilder::build`: kopiuje markę z migawki.
- `ProductIndexDefinition`:
  - `mappings()`: nowe pole `brand` typu `keyword`. Indeks ma `dynamic: strict`, więc bez tego zapis się nie uda.
  - `source()`: pustą markę zapisywać jako brak pola, tak jak `from_gross`, żeby nie liczyć kubełka `""`.
  - `document()`: odczyt i walidacja kształtu.
  - Zmiana mapowania zmienia `definition_hash`. Konsekwencje opisuje sekcja „Wdrożenie”.
- Decyzja do podjęcia: osobne pole `brand` czy token w `facets`, `buy_facets` i `pair_*`?
  - Rekomenduję osobne pole. Marka jest cechą produktu, nie wariantu, tak jak kategoria. Nie wymaga warunku „ten sam wariant”, więc nie musi być w `pair_*` ani w `nested`.
  - Token w polach faset wymagałby nowego prefiksu w `ProductFacetTokens::read()`, które dziś rozróżnia `#`, `@`, `$` i U+001F. Dokładałby też tokeny do limitu 10 000 i do ścieżki przepełnienia.
  - Pole `brand` liczy zwykłe `terms` w każdej grupie, w której jest liczone.
- Druga decyzja: czy marka ma też trafiać do wyszukiwania frazą, czyli podpole `text` z `polish_text` i `folded` w `multi_match`?
  - To zmienia ranking i wagi pól, więc jest to osobna decyzja produktowa.
  - Na razie proponuję: nie.

### 3. Kryteria i walidacja wejścia

- `ProductSearchCriteria`: nowe pole `list<string> $brands`. Kilka marek oznacza „dowolna z nich”, a marka razem z innymi warunkami oznacza „i”.
- `ListProductsQuery`, `ListProductsController` i atrybuty OpenAPI: nowy parametr `brand`, powtarzany tak jak `option` (`style: form`, `explode: true`; forma `brand[]` odrzucana).
- Walidacja według reguły tekstów (`docs/features/api-input-contract/spec.md`):
  - każda wartość 1–60 znaków po przycięciu,
  - znaki sterujące i U+2028 dają 400 z `violations` i polskim komunikatem,
  - limit liczby wpisów, np. 20, do ustalenia.
- Normalizacja musi być ta sama co w zapisie (`Text::normalize`). Inaczej `brand=%20Nike` nie trafi w zapisane `Nike`.
- Lista jakości („zmiana reguły porównania”) wymaga ustalenia, czy porównanie jest dokładne (`keyword` bez normalizera).
  - Dokładne porównanie oznacza, że „Nike” i „NIKE” to dwie wartości fasety, tak jak dziś wartości osi („Ryzyka”).
  - Normalizer z `lowercase` scaliłby je, ale wtedy faseta musi pokazywać którąś zapisaną formę.
  - Rekomenduję zostać przy dokładnym porównaniu i zapisać to w „Ryzykach”.
  - Testy: wartość z białymi znakami na końcach, polskie znaki, NBSP, wartość różniąca się tylko wielkością liter.

### 4. Zapytanie (`ProductSearchQuery`)

- Filtr `terms` na `brand` dochodzi tam, gdzie dziś są warunki na polach produktu:
  - do `query` wyszukiwania wyników,
  - do `post_filter` przy frazie,
  - do `query` każdej grupy faset (osie, ceny, kategorie, `availableCount`, zakres ceny).
- Wyjątek: liczenie samej fasety marki. Musi ono widzieć wszystkie warunki oprócz własnego. To ta sama reguła, którą spec stosuje do osi wybranej.
- Wybrane marki są zawsze na liście, także z liczbą 0, tak jak wybrana wartość osi. Przy fasecie z limitem (np. 30 marek) wybrane dochodzą przez `include` z listą dokładnych wartości.
- Status `published` zostaje w każdym zapytaniu, także w nowym wyszukiwaniu grupy marki.

### 5. Fasety: nowa grupa w planie `ProductSearchQuery::plan()`

- Bez wybranej marki: `terms` po `brand` można dołożyć do istniejącej grupy z pełnym warunkiem wariantu. W listingu bez osi to grupa `TOKENS`, w pozostałych ta, która liczy `categories`. Liczba wyszukiwań w `_msearch` się wtedy nie zmienia.
- Z wybraną marką trzeba osobnej grupy: pełny warunek wariantu bez warunku marki. To jedno wyszukiwanie `size: 0` więcej w `_msearch`, a przy frazie jedna agregacja `filter` więcej.
- `FacetGroup` dostaje:
  - flagę `brands` (liczona tutaj),
  - informację, czy grupa ma warunek marki.
  - `with()` scala grupy tylko wtedy, gdy zestaw warunków jest naprawdę ten sam. To miejsce łatwo zepsuć: grupa „bez marki” nie może się scalić z grupą „z marką”.
- Kolejność kubełków: liczba produktów malejąco, potem `_key`, tak jak w `BY_COUNT`. Limit liczby marek w odpowiedzi stosuje API.
- Ścieżka przepełnienia (`axesSearches` i `valuesSearches`) nie jest dotknięta, jeśli marka jest osobnym polem. To kolejny argument za osobnym polem.

### 6. Odpowiedź

- `SearchFacets`, `ProductFacets` i schemat `ProductPage` w OpenAPI dostają `brands: [{value, count}]`. Znaczenie: `total` po dodaniu tej marki do filtru, przy wybranej marce liczone bez warunku marki.
- `SearchFacets::empty()`, `FakeProductSearch`, `SwitchableProductSearch` i `ElasticsearchProductSearch` (mapowanie agregacji na odpowiedź) również się zmieniają.

### 7. Kontrakt i wołający

- `make -C apps/api openapi`, potem `make api-client`. Commit `openapi.json` i `apps/store/src/api/schema.d.ts` idzie razem ze zmianą API.
- Nowy parametr jest opcjonalny, a pole odpowiedzi jest nowe. Według reguły z `CLAUDE.md` trzeba mimo to przejrzeć wołających spoza klienta: `git grep` po `/api/v1/products` i `facets` pokazuje `load/lib/flows.js`, `load/lib/data.js`, `load/baseline.py` i testy sklepu. Nie powinny się zepsuć, ale trzeba to sprawdzić.
- UI sklepu to osobny krok: `ListingFilters.tsx`, `listing-query.ts`, adres listingu i SEO parametrów.

### 8. Testy

- Jednostkowe:
  - `ProductDocumentBuilderTest`,
  - `ProductIndexSourceTest` (pole w `source` i `document`, pusta marka bez pola),
  - `ProductSearchCriteriaTest`,
  - `ProductIndexSettingsTest`: hash się zmienia, ale nadal nie zależy od replik ani `refresh_interval`.
- Integracyjne (ES):
  - `ProductSearchFacetsTest` i `ProductSearchQueryTest`: faseta bez wyboru, z wyborem, z wyborem i osią, z ceną, z frazą; wybrana marka z liczbą 0; brak szkiców w liczbach.
  - `ListingOracle` i `ListingEquivalenceTest`: wyrocznia musi znać markę, inaczej test równoważności niczego nie pilnuje.
  - `ListingRequestTest` i `ProductSearchTest`.
- Funkcjonalne: `ProductsEndpointTest` (powtarzany `brand`, 400 z `violations` dla złych wartości, odrzucenie `brand[]`), do tego wiersze w zestawie testów zgodności wejścia (`CatalogTextRows` albo odpowiednik dla parametrów zapytania).
- `SearchFacetsPerformanceTest`: pilnuje liczby wyszukiwań w `_msearch`, więc dodatkowa grupa przy wybranej marce musi zostać w nim uwzględniona.
- `FacetFixtures` i `EdgeCaseCatalog`: produkty z marką, bez marki i z markami różniącymi się wielkością liter.
- `DemoCatalogLoader` już ustawia markę z szablonu, więc dane demo będą miały fasetę od razu.

## Wdrożenie

Kluczowe: zmiana mapowania zmienia `definition_hash`, więc trzeba przebudować indeks. Decyzja M7 w spec search: `catalog:search-index:setup` przy innym hashu tylko ostrzega i kończy się powodzeniem, a listing działa niepoprawnie do czasu przebudowy.

### Lokalnie (Docker, worktree)

1. `make up` (z `STORE_MODE` jak zwykle). `make -C apps/api init` robi migrację i `setup`; przy starym indeksie wypisze ostrzeżenie z instrukcją `catalog:reindex`. Migracji bazy nie ma, bo kolumna `brand` już istnieje.
2. Przebudowa indeksu na stosie dev: `docker compose exec api bin/console catalog:reindex`, zgodnie z „Ryzykami” w spec search. Albo `make seed`, który kończy się `catalog:reindex` i `storefront:cache:purge-all`, ale odtwarza dane demo.
3. Testy przechodzą bez ręcznych kroków: `init-test` robi `setup --recreate` na indeksie `test_products`. CI startuje ze świeżym stosem, więc go to nie dotyczy.
4. Koniec zadania: `make -C apps/api check` i testy API. Przy zmianie sklepu dodatkowo `check` i testy `apps/store`, a na końcu `make check`.

### Na serwerze (worf.pl, k3s)

To okno serwisowe. Każdy krok wymaga zgody właściciela w rozmowie, która nazywa operację i host. Sesja ani agent nie robią tego z własnej inicjatywy.

1. Merge do `main` (po zielonym `checks` i `e2e`, squash).
2. Wdrożenie: `gh workflow run deploy.yml --ref main`, tylko na wyraźne polecenie. Zatwierdzenie w środowisku `production` wykonuje użytkownik.
   - Job `migrate` uruchamia `catalog:search-index:setup`, który ostrzega o indeksie starej definicji, ale wdrożenie przechodzi.
   - Od tej chwili do przepięcia aliasu listing nie pokazuje poprawnych wyników ani faset.
   - Zapisy dokumentów nowej definicji do starego indeksu są trwale odrzucane (`dynamic: strict`), więc wiadomości reindeksacji trafiają do `failed`.
3. Przebudowa: `make -C infra/k8s reindex KUBE_DIR=<katalog>`, za osobną zgodą. Cel:
   - pokazuje bieżący indeks,
   - pyta o `tak`,
   - trzyma blokadę `demo-data-lock`,
   - uruchamia Job z CronJoba `reindex` (`catalog:reindex --async --wait`).
   W trakcie sklep działa na starym indeksie, a dodawanie produktów w panelu zwraca 409 `search-rebuild-running`. **Nie wdrażać w trakcie przebudowy.**
4. Czas przebudowy: przy 10 mln produktów ok. 7,3 h według pomiaru sprzed przebudowy asynchronicznej. Limit Joba to 12 h (`reindex` w `values.yaml`). Tempa z replikami `worker-indexing` jeszcze nie zmierzono. Okno trzeba zaplanować z właścicielem; od wdrożenia do końca przebudowy listing jest niepoprawny.
5. Po przebudowie:
   - `make -C infra/k8s failed-retry` (wiadomości z okna między wdrożeniem a przepięciem),
   - kontrola `smoke`,
   - status kolejek.
6. Wycofanie: revert na `main`, wdrożenie i ponowny `reindex`, czyli ta sama procedura w drugą stronę (runbook `infra/k8s/README.md`, „Zmiana definicji indeksu wyszukiwarki”).
7. Chart i compose: zmiana nie dodaje usług, zmiennych ani sekretów, więc `infra/k8s/charts/shop` nie wymaga zmian.

## Decyzje do podjęcia przed planem

1. Osobne pole `brand` typu `keyword` (rekomendacja) czy token w `facets`.
2. Porównanie dokładne (rekomendacja, spójne z osiami) czy bez wielkości liter.
3. Czy marka wchodzi do wyszukiwania frazą (rekomendacja: nie w tym zadaniu).
4. Limity: liczba wartości `brand` w żądaniu i liczba marek w fasecie (np. 20 i 30).
5. Termin okna serwisowego na worf.pl: ok. 7–8 h niepoprawnego listingu przy 10 mln produktów, chyba że wcześniej zostanie zmierzone szybsze tempo z replikami.
6. Koszt wydajności: dodatkowe wyszukiwanie w `_msearch` przy wybranej marce. Nie twierdzimy, że spełnia W8 i W9, dopóki nie pokaże tego pomiar na nieobciążonym hoście.
