# Plan: produkty w panelu według Paces (lista, siatka, podgląd, dodawanie, edycja)

Plan zaakceptowany przez właściciela 2026-12-13 (decyzje D1–D11 z korektami), implementacja po merge'u #1404.
Wzorzec: Paces Tailwind, skórka Minimal, ekrany `apps-ecommerce-products`, `-products-grid`, `-product-details`,
`-product-add` (kopia lokalna: `docs/adr/ui-reference-templates.md`). Zrzuty „przed” (Paces po lewej, nasz po
prawej, 1280/768/375): `~/Development/claude/products-ui-agent/shots/before/`.

## Ustalenia właściciela (2026-12-13)

- Maksymalnie wierne odwzorowanie Paces Minimal w wyglądzie i UX listy, siatki, podglądu, dodawania i edycji, z
  zachowaniem naszych funkcji. Priorytet: dopracowany design, ergonomia, wydajność, wygodne zarządzanie produktami;
  standardowe rozwiązania dużych platform e-commerce; bez overengineeringu i bez rozbudowy backendu tylko pod szablon.
- Karty KPI dotyczą katalogu i korzystają tylko z istniejących statystyk: bez nowych endpointów, agregacji i cache,
  bez kart sprzedaży i przychodu, bez wymuszania pięciu kart.
- Filtry, sortowanie, wyszukiwarka i akcje na indeksie Elasticsearch v6 i mechanizmach SEARCH-FACETS, bez
  duplikowania; panel zarządza też produktami nieopublikowanymi.
- Dane produktów pobierane zbiorczo, bez N+1.
- Bez statystyk sprzedaży i przychodu per produkt. Trwałe usuwanie produktów: osobny epik.
- Paginacja kursorowa i fallback do PostgreSQL zostają, bez duplikowania mechanizmów filtrowania.
- Link do opinii w podglądzie prowadzi do opinii tego produktu (uzgodnienie z sesją Opinii, §3.4).
- Menu, topbar, sidenav i okruszki: poza zakresem (osobna sesja). Admin nie musi spełniać WCAG.

## 1. Decyzje (zaakceptowane)

| # | Decyzja |
|---|---------|
| D1 | Karty KPI katalogu z istniejącego `GET /admin/dashboard` (§3.1): Produkty, Bez zdjęć, Stany. Pobierane raz przy wejściu na listę, niezależnie od tabeli; karta bez danych dla roli się nie pokazuje (rząd ma tyle kolumn, ile kart); badge zmiany tylko tam, gdzie API podaje zmianę (dziś nigdzie). |
| D2 | Kolumny listy: Produkt (zdjęcie, nazwa, marka), Kod, Kategoria, Dostępność, Cena, Warianty, Ocena, Status, Opublikowano, Akcje. Bez kolumn „Orders” i „Stock” wzorca (brak danych bez nowych agregacji). |
| D3 | Nowe pola pozycji listy pobierane zbiorczo dla całej strony (§3.2): marka i data publikacji z jednego zapytania `summaries`, cena i dostępność z oferty Cart (`ProductOfferFacts`), ocena z `ProductRatingSource`; po jednym wywołaniu portu na stronę. Działa tak samo z indeksu i z fallbacku PostgreSQL; bez zmiany mappingu. |
| D4 | Nowe filtry: dostępność, cena od–do, marka (wiele) i sort po cenie, na polach v6 (`purchasable`, `from_gross`/`buy_prices`, `brand`) wspólnymi klauzulami z #1404, w zapytaniu panelu na pełnym aliasie (szkice i opublikowane), nigdy na aliasie `-published` ani z warunkiem `status: published` sklepu. Filtry dotychczasowe bez zmian. |
| D5 | Fallback PostgreSQL zostaje dla dotychczasowych filtrów; nowe filtry i sort po cenie działają tylko w indeksie. Gdy indeks nie odpowiada, a żądanie je ma, API zwraca 503 z polskim komunikatem, a panel pokazuje stan błędu z „Spróbuj ponownie” i „Wyczyść filtry”. |
| D6 | Siatka: ten sam endpoint i stan listy w adresie (`?view=grid`); lewy panel filtrów bez liczników przy pozycjach (jak adminy Shopify i BigCommerce); zdjęcie kafla w istniejącym rozmiarze `listing` (`imageSize=listing`). |
| D7 | Podgląd tylko do odczytu `/products/:id`, edycja na `/products/:id/edit`. Dane z istniejących odczytów (`GET /admin/products/{id}`, `/prices`, `/stock?productId=`); do odpowiedzi produktu dochodzą zdjęcia w rozmiarze `product` i ocena z portu. Opinie: średnia, liczba i link do opinii tego produktu. |
| D8 | Akcje: Zobacz, Edytuj, Opublikuj / Wycofaj z publikacji (istniejące endpointy, wycofanie przez `ConfirmDialog`), Podgląd w sklepie (opublikowany). Bez usuwania i bez akcji zbiorczych. |
| D9 | Czerwony „Dodaj produkt” (`danger`) obok przełącznika widoku, jak we wzorcu. |
| D10 | Start po merge'u #1404 (SEARCH-FACETS). |
| D11 | Odstępstwa od wzorca, zapisane z powodem w specyfikacji: paginacja kursorowa zamiast numerów stron (skala), liczby bez animacji countup (bez zależności), cena od–do dwoma polami zamiast suwaka (bez zależności), brak kolumn Orders/Stock i liczników siatki, brak zaznaczania wierszy, mniej niż 5 kart KPI. |

## 2. Organizacja pracy

- Gałąź `epic/admin-products-paces` od `develop` (po #1404), jeden PR do `develop` (squash). Specyfikacja
  `docs/features/admin-products/spec.md` (działanie, decyzje, odstępstwa z powodem); ten plan usuwa się po ukończeniu.
- Kolejność: API → `make -C apps/api openapi` i `make api-client` w tym samym commicie → komponenty i ekrany →
  testy → `make check` → zrzuty i QA → `/code-review medium` przez niezależnego subagenta → poprawki → PR, `quick`.
- Bez `verifier`: zmiana nie dotyka pieniędzy, zamówień, stanów ani uprawnień (akcje publikacji już istnieją).
- Skille przed pracą: `admin-patterns`, `qa`, `search`, `perf`.
- Modele i effort (polecenie właściciela: oszczędzać limity bez utraty jakości): API (§3), wspólne klauzule z #1404
  i decyzje w trakcie na obecnym modelu; odtwarzanie wyglądu z computed styles według tego planu, zrzuty
  porównawcze, poprawki lintera i testów oraz specyfikację zlecać subagentom na Sonnecie (Haiku do zrzutów)
  z niższym effortem, z wąskim zleceniem i listą plików; przegląd na `medium`. Subagent tylko z konkretną korzyścią.

## 3. API (`apps/api`), tylko niezbędne

### 3.1 KPI bez zmian w API (D1)

`GET /admin/dashboard` już zwraca dane katalogu; panel czyta go raz przy montowaniu listy, nie przy zmianie filtrów
i stron. Karty w kolejności i kolorach kart wzorca (primary, secondary, success). Etykiety mówią, co jest liczone:
liczba wariantów nigdy nie udaje liczby produktów, a liczba szacunkowa jest oznaczona.

| Karta | Liczba | Dolny wiersz | Pole `/dashboard` | Widzi | Ikona „link” |
|-------|--------|--------------|-------------------|-------|--------------|
| Produkty | szacowana liczba z „≈” i podpisem „szacunek” (podpowiedź: statystyki bazy) | Kategorie: N | `catalog.productCount`, `catalog.categoryCount` | każdy | `/categories` |
| Bez zdjęć | N (do 1000, „1000+”) | Pokaż na liście | `queues.productsWithoutImages` | admin, marketing | `?images=none` |
| Warianty bez stanu | warianty (nie produkty) bez dostępnych sztuk, do 1000 | Warianty z niskim stanem: N | `queues.outOfStockVariants`, `lowStockVariants` | admin, magazyn | `/inventory?level=out_of_stock` |

Koszt: dla admina `/dashboard` liczy też sprzedaż i stan usług (do 1 s przy awarii usługi), więc karty mają własny
stan ładowania i błędu, a tabela na nie nie czeka. Lżejsza wersja odczytu nie powstaje (ustalenie: bez nowych
endpointów).

### 3.2 Lista `GET /admin/products` (D3–D6)

- `ProductListItemResponse` dostaje `brand`, `publishedAt`, `price` (`{from, to}` w groszach albo `null`: cena
  skuteczna, z promocją, jak w sklepie), `purchasable`,
  `rating` (`{averageTenths, count}` albo `null`).
- Zbiorczo, bez N+1: `ListBackofficeProductsHandler` po stronie identyfikatorów robi jedno zapytanie `summaries`
  (rozszerzone o `brand`, `published_at`; rebase na zmianę `summaries` z epiku Opinii), jedno wywołanie
  `ProductOfferFacts::of(ids)` (Cart dzieli na paczki po `GetProductOffers::MAX_PRODUCTS`, każda to jedno zapytanie
  do Catalog, Pricing i Inventory) i jedno `ProductRatingSource` dla wszystkich identyfikatorów. Do sprawdzenia
  w implementacji: port oceny przyjmuje listę (jeśli nie, dostaje wariant zbiorczy, bez pętli po wierszach); oferta
  zwraca warianty szkiców (filtr statusu w `variantsOf`).
- Parametry: `availability=available|unavailable`, `priceFrom`, `priceTo` (grosze, od ≤ do; 4xx z polem
  naruszenia), `brand` (do 20 wartości), `sort=price|-price` (klucz `from_gross`, produkty bez ceny na końcu,
  kursor jak `updatedAt`), `imageSize=listing` (siatka).
- `ElasticsearchBackofficeProductSource` (Z11) dokłada klauzule tymi samymi funkcjami co listing sklepu z #1404
  (wydzielone do wspólnej klasy, jeśli są prywatne w `ElasticsearchProductSearch`); zapytanie zostaje na pełnym
  aliasie, z filtrem statusu tylko wtedy, gdy pracownik go wybrał.
- `IndexFirstBackofficeProductSource`: przy `SearchUnavailable` i nowym filtrze albo sorcie po cenie wyjątek
  mapowany na 503 (D5); bez nich fallback jak dziś. `DbalBackofficeProductSource` bez nowych filtrów.
- Eksport CSV: te same filtry, jeśli jego źródło to ten sam port; inaczej przycisk eksportu przy nowych filtrach
  wyłączony z wyjaśnieniem (bez drugiej ścieżki filtrów).
- Testy: zgodność wejścia, zapytanie na indeksie testowym (filtry na szkicach i opublikowanych, sort ceny z kursorem),
  503 fallbacku z nowym filtrem, wzbogacenie pozycji przy fallbacku, liczba zapytań na stronę stała (bez N+1),
  plan zapytania listy bez zmian.

### 3.3 Podgląd (D7)

`GET /admin/products/{id}`: zdjęcia dodatkowo w rozmiarze `product` (galeria) i `rating` z portu; bez nowego
endpointu. Stany i ceny z istniejących `/stock?productId=` i `/prices` (dwa żądania na podgląd, równolegle).

### 3.4 Opinie produktu (ostatni krok epiku; epik Opinii go nie bierze)

Link „(N opinii)” w podglądzie prowadzi do `/reviews?product=<id>`. Robione po merge'u epiku Opinii
(`epic/admin-reviews-paces`), w jego kodzie, bez drugiego mechanizmu list:
- API: `GET /admin/reviews?productId=<uuid>` (łączony ze `status`, ten sam kursor); 4xx z polem naruszenia dla
  złego UUID.
- Persystencja: indeks `(product_id, submitted_at DESC, id DESC)` na tabeli opinii, migracja `CONCURRENTLY`
  (skill `persistence`), test planu zapytania; istniejące indeksy nie obsługują filtra po produkcie dla wszystkich
  statusów.
- Panel: `product` w `useReviewList` (`useListUrlState`), czip z nazwą z `GetProductLabels`, `ListToolbar`
  z `filtered` z composable („Wyczyść filtry”).

## 4. Panel (`apps/admin`)

Wartości z computed styles wzorca przy 1280/768/375, przed i po najechaniu albo kliknięciu (zmierzone przykładowo:
karta r 10 bez cienia; tytuł karty KPI 16 px/600; liczba 20 px/500; ikona okrągła 36 px na tle koloru /15%;
przełącznik 37×37 r 10, aktywny primary, nieaktywny primary/10, najechanie primary z białą ikoną; pola h 37 r 10
z ikoną, `padding-left` 40; nagłówki tabeli 11 px/700 wielkie litery). Brakujące kolory jako tokeny w `tokens.css`
z parą w `tests/tokens.test.ts`.

### 4.1 Komponenty

- Nowe: `StatCard`, `ViewToggle` (siatka/lista, `aria-pressed`, stan w adresie), `ProductTile`,
  `ProductFilterPanel` (lewy panel siatki; poniżej `lg` w `Sheet` z shadcn-vue, jak offcanvas wzorca),
  `PriceRangeFilter` (popover z polami od–do, `parseGross`), `Rating` (gwiazdki z dziesiątych części, tylko
  wyświetlanie), `ProductGallery` (zdjęcie główne, miniatury, strzałki, klawiatura).
- Wspólne listy: `ListToolbar` dostaje układ wzorca (szukaj po lewej, „Filtruj:” z polami, akcje po prawej) jako
  wariant, bez zmiany innych ekranów; nagłówki `DataTable` sortowalne ze strzałkami. Przyciski akcji 30×30 z ramką
  (`RowActions`) i nagłówki tabeli już odpowiadają Paces; `ListMenuButton` i wariant `menu` w `CsvExportButton`
  („Eksport ▾”) dodaje epik Opinii, ten epik bierze je z `develop`.

### 4.2 Lista `/products`

- Rząd `StatCard` (1 / 2 / N kolumn), pod nim karta: pasek (szukaj „Szukaj po nazwie, kodzie albo SKU”, „Filtruj:”
  kategoria, status, dostępność, cena, marka, zdjęcia, na stronie; po prawej przełącznik, eksport CSV i „Dodaj
  produkt”), tabela z kolumnami D2, stopka „Pokazano 1–25 z N produktów” z poprzednią/następną.
- Komórki: cena z API („X zł” albo „X–Y zł”), dostępność jako badge (Dostępny /
  Niedostępny), ocena gwiazdkami z liczbą „(N)”, opublikowano jako data i godzina, „—” dla braku wartości.
- `useProductList`: nowe filtry, sort i `view` w `useListUrlState`; `useIndexingConfirmation` i `DegradedNotice` bez
  zmian; „Wyczyść filtry” obejmuje nowe filtry. Bez żądań na wiersz.

### 4.3 Siatka `/products?view=grid`

- Karta nagłówka „N produktów” + przełącznik + „Dodaj produkt”; lewa kolumna (`lg`: 1/4) z panelem filtrów:
  szukaj, kategorie (drzewo, pojedynczy wybór), marki, cena od–do, dostępność, status; prawa 3/4: kafle 1 / 2 / 4
  kolumny (zdjęcie `listing`, nazwa, gwiazdki z liczbą, cena, badge statusu, przycisk „Edytuj” w miejscu koszyka
  wzorca); stopka z ostatnią zmianą i paginacją.
- Stany: szkielety kafli, pusto, błąd, 503 nowego filtra (D5), `degraded`, czekanie na indeksowanie.

### 4.4 Podgląd `/products/:id` (nowy `ProductDetailView`)

- Karta 1/3 + 2/3 jak wzorzec. Lewa przyklejona `ProductGallery` i przyciski „Edytuj”, „Wycofaj z publikacji” /
  „Opublikuj”, „Podgląd w sklepie”.
- Prawa: badge dostępności, gwiazdki z „(N opinii)” jako link do opinii produktu, nazwa, siatka faktów (Kod,
  Kategoria, Marka, Dostępne sztuki z sumy `/stock`, Opublikowano, Warianty), cena od–do, krótki opis i opis z „Pokaż więcej”, parametry jako lista „Szczegóły”, tabela wariantów (opcje, SKU,
  EAN, cena, dostępne).
- Trasy: `product` → podgląd, nowa `product-edit` → `ProductFormView`; linki do edycji przez `git grep`
  (`name: "product"`: lista, kafel, toasty, przekierowanie po utworzeniu, pulpit, e2e, testy).

### 4.5 Dodawanie i edycja `ProductFormView`

- Układ `product-add`: lewa 2/3 karty z nagłówkiem (tytuł i podtytuł): „Dane produktu”, „Zdjęcia”, „Warianty”,
  „Ceny i stany”, „Parametry”; prawa 1/3 „Organizacja” (kategorie, klasa podatkowa, marka) i „Status”.
- Stopka akcji jak wzorzec: „Odrzuć zmiany” (danger), „Zapisz szkic” (secondary), „Opublikuj” (success), na
  `SaveBar` i istniejących akcjach; `useFormSafety`, blokada pól i ochrona szkicu bez zmian.

## 5. Testy (jeden poziom na przypadek)

- API: §3.2 i §3.3.
- Panel (Vitest): `StatCard` (karta bez danych ukryta), `ViewToggle` i `view` w adresie, `PriceRangeFilter`
  (grosze z `parseGross`, od ≤ do), stan błędu 503 nowego filtra, `ProductDetailView` (akcje według roli i statusu,
  link do opinii produktu), `ProductGallery` (klawiatura), trasy podglądu i edycji.
- E2E: scenariusze produktu na nowe trasy; jeden scenariusz siatki z filtrem.

## 6. Weryfikacja i zrzuty

- `make check`, testy zmienionych obszarów API, `make -C apps/admin test`, `quick` na PR.
- `~/Development/claude/products-ui-agent/tests/compare.spec.ts` (`PHASE=after`, `EDIT_SUFFIX=/edit`): pary Paces |
  nasz dla listy, siatki, podglądu, edycji i nowego produktu w 1280/768/375 i reflow 320; po najechaniu
  (przełącznik, akcje wiersza, kafel, nazwa produktu, karta KPI) i po kliknięciu (rozwinięty filtr, popover ceny,
  panel filtrów 375, okno wycofania, zmiana zdjęcia w galerii). Wyniki: `shots/after/`.
- Klawiatura i fokus, brak poziomego przewijania, stany loading/empty/error; liczba żądań na wejście na listę
  (lista + `/dashboard` + drzewo kategorii) w zakładce sieci.

## 7. Ryzyka

- Wspólne komponenty listy zmieniają inne ekrany: zmiany przez wariant; wspólne klocki z epiku Opinii.
- Zależność od #1404: przed startem sprawdzić, że klauzule filtrów da się użyć z listy panelu bez kopiowania.
- Kolejność z epikiem Opinii: najpierw jego PR (`GetProductLabels`, `ListMenuButton`), potem rebase tego epiku.
