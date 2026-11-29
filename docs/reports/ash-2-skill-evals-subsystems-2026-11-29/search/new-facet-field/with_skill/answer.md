# Filtr i faseta marki: co zmienić w API i jak wdrożyć

Niczego nie uruchamiałem i nie zmieniłem żadnego pliku. Poniżej plan, który wynika z kodu (`src/Catalog/Application/Search`, `src/Catalog/Infrastructure/Search`) i z `docs/features/search/spec.md`.

## 0. Zanim powstanie kod: specyfikacja i decyzja właściciela

- Specyfikacja SEARCH wprost wyklucza tę funkcję. „Poza zakresem” mówi: „marka jako osobne pole i filtr marki (Catalog nie ma pola marki…)”, a decyzja S1 mówi: „Bez filtra marki”. To zdanie jest już nieaktualne, bo Catalog ma `ProductBrand` (0–60 znaków, reguła `Text`, kolumna `brand` w `catalog_product`), a generator danych demo uzupełnia markę.
- Ta zmiana zmienia decyzję S1 i kształt odpowiedzi `GET /api/v1/products`. Według `CLAUDE.md` jest więc większa niż drobna poprawka. Najpierw trzeba zaktualizować `docs/features/search/spec.md` (S1, „Cel i zakres”, „Zapytanie”, „Fasety”, „Testy”, kryteria akceptacji), potem napisać plan i dopiero po akceptacji zacząć implementację. Sklep (`apps/store`) też trzeba zmienić, bo samo API nie da użytkownikowi filtra.

### Otwarte decyzje do specyfikacji

1. **Model w indeksie.** Proponuję osobne pole `brand` (`keyword`) na poziomie produktu zamiast nowego rodzaju tokenu w `facets`/`buy_facets`.
   - Uzasadnienie: marka należy do produktu, nie do wariantu, więc nie dotyczy jej równoważność „ten sam wariant” (M1) ani `pair_*`.
   - Token w `facets` wymagałby nowego prefiksu w `ProductFacetTokens` (`read()`, wzorce `include`). Zwiększyłby też liczbę różnych tokenów, więc grupy częściej szłyby ścieżką przepełnienia.
   - Osobne pole przy jednym shardzie daje dokładne `terms` z małym `size` (top N) i nie dotyka ścieżki przepełnienia tokenów.
2. **Porównanie wartości.** Proponuję dokładną wartość tak, jak zapisuje ją `ProductBrand::of` (po `Text::normalize`, z zachowaniem wielkości liter, jak opcje wariantów). Wtedy „Salewa” i „SALEWA” to dwie wartości fasety.
   - Alternatywa to `normalizer` z `lowercase`/`asciifolding`. Wtedy klucz kubełka traci oryginalny zapis, więc etykietę trzeba by brać skądinąd.
   - Według listy jakości (zmiana reguły porównania) przypadki testów trzeba wyprowadzić z miejsc, gdzie te reguły się spotykają: wartość zapisana, parametr zapytania i klucz kubełka.
3. **Produkt bez marki** (pusty tekst). Proponuję pominąć pole w dokumencie: taki produkt nie występuje w fasecie i nie ma wartości „Bez marki”.
4. **Znaczenie liczby (zgodnie z S2).** Liczba przy marce M to `total` po dodaniu M do filtra. Kilka marek oznacza „lub”. Liczba jest liczona bez warunku własnego filtra marki, ze wszystkimi pozostałymi warunkami (kategoria, fraza, osie, cena, dostępność). Wybrana marka jest zawsze na liście, także z liczbą 0.
   - Do ustalenia: limit wyświetlanych marek (np. 30, jak wartości osi) i kolejność (liczba produktów malejąco, potem nazwa).
5. **Fraza.** Do ustalenia, czy `brand` wchodzi do `multi_match` (S8). Dziś marka działa w wyszukiwaniu tylko dlatego, że w danych demo jest częścią nazwy. Dodanie pola zmienia ranking „Trafność” i wymaga testów rankingu. Proponuję poza zakresem.
6. **Wpływ na wydajność.** Przy wybranej marce dochodzi jedna grupa `size: 0` w `_msearch`. Nie wolno twierdzić, że W8/W9 dalej są spełnione, bez pomiaru na danych w skali (skill `perf`).

## 1. Zmiany po stronie API

### Odczyt stanu i dokument

- `DbalProductSearchSource`: dodać `p.brand` do obu zapytań (pojedynczego i paczki przebudowy).
- `ProductSearchSnapshot`, `ProductDocument`, `ProductDocumentBuilder`: dodać pole `brand`.
- Wyzwalacze się nie zmieniają. Edycja marki to `EditProduct`, a `Product` zawsze zapisuje `ProductChanged`, więc `IndexProduct` → `ProductIndexing::reindex` przeindeksuje produkt. Zapis dalej idzie tylko przez `ProductIndexing::reindex` z wersją `external_gte` pobraną przed odczytem.

### Definicja indeksu (`ProductIndexDefinition`)

- `mappings()`: dodać `'brand' => ['type' => 'keyword']`. Indeks ma `dynamic: strict`, więc bez tego każdy zapis z nowym polem kończy się trwałym błędem i trafia do `failed`.
- `source()`: dodać pole, gdy marka nie jest pusta.
- `document()`: odczytywać markę jako opcjonalną. Hity listingu przechodzą przez `document()`, więc wymagane pole wysypałoby listing (500) na dokumentach starego indeksu w oknie między wdrożeniem a przebudową.
- Zmiana mappingu zmienia `definition_hash`. `catalog:search-index:setup` tylko ostrzeże (M7), a przejście na nową definicję wymaga przebudowy (punkt 3).

### Kryteria i parametr HTTP

- `ProductSearchCriteria` i `ListProducts`: dodać `brands: list<string>`.
- `ListProductsController` i walidacja: powtarzany klucz `brand` (`?brand=A&brand=B`), parsowany z `QUERY_STRING` tak jak `OptionFilter`, bo `MapQueryString` nie obsługuje powtórzeń. Najlepiej jako osobna klasa `BrandFilter` albo rozszerzenie wspólnego parsera.
- Reguły walidacji (lista jakości):
  - wartość według reguły `Text` (`hasForbiddenCharacters`, potem `normalize`), długość 1–60 jak `ProductBrand::MAX_LENGTH`;
  - limit liczby wpisów, np. 20 (do ustalenia);
  - pusty wpis, NBSP-only, NUL i U+2028, za długi tekst oraz forma `brand[]` dają 400 z `violations` i polskim komunikatem, nigdy 500;
  - duplikaty usuwane;
  - komunikat bez przesłanej wartości.
- Atrybut OpenAPI parametru w kontrolerze (`style: form`, `explode: true`) i opis w `description`.

### Zapytanie (`ProductSearchQuery`, `FacetGroup`)

- Filtr marki to warunek produktu (`terms` po `brand`), jak kategoria. Trafia do `productFilters()`/`query()` wyników strony i każdej grupy faset, z wyjątkiem grupy fasety marki. Dzięki temu `categories`, `options`, `price` i `availableCount` uwzględniają markę zgodnie z S2.
- `FacetGroup`:
  - dodać flagę „liczy marki” (`brands`) oraz to, czy grupa ma warunek marki;
  - `need()` musi brać obecność warunku marki do klucza grupy, inaczej scali grupę z marką i bez niej;
  - `with()` musi łączyć nową flagę.
- `plan()`:
  - bez wybranej marki faseta marki dołącza do grupy pełnych warunków;
  - z wybraną marką powstaje grupa „pełne warunki wariantu bez marki” z `brands: true`.
  - Uwaga: przy dwóch osiach i bez fasety kategorii grupa pełnych warunków dziś nie powstaje, więc `plan()` musi ją dodać.
  - Przy trzech osiach wynik jest pusty (`match_none`), a marki mają liczby 0, z wybranymi na liście.
- Agregacje fasety marki:
  - `terms` po `brand` z `size` równym limitowi wyświetlania;
  - wybrane marki osobnym `terms` z `include` jako lista dokładnych wartości (bez wyrażeń regularnych, więc bez ucieczek);
  - w grupach `nested` agregacja leży na poziomie produktu, poza `nested`, więc liczy produkty bez `reverse_nested`;
  - przy listingu z frazą to `filter` agregacja tej grupy, jak dziś (M2).
- Request cache (M6): grupa `TOKENS` bez warunków to dziś zawsze to samo żądanie, wspólny wpis cache dla wszystkich listingów. Agregację marek trzeba dodawać do niej zawsze albo wcale, żeby tej właściwości nie zepsuć.
- `ElasticsearchProductSearch::facets()`:
  - czyta kubełki marek i stosuje limit i kolejność;
  - dokłada wybrane marki z 0;
  - błąd części `_msearch` dalej oznacza błąd całej odpowiedzi.
- `SearchFacets` i `ProductFacets`: nowe pole `brands: list<{value, count}>` (osobny DTO albo `OptionValue`).

### Kontrakt i wołający

- `make -C apps/api openapi` i `make api-client`, commitowane razem ze zmianą API.
- Nowe wymagane pole odpowiedzi i nowy parametr oznaczają zmianę wołających spoza generowanych klientów w tym samym zadaniu. Trzeba je znaleźć przez `git grep` ścieżki `/api/v1/products` i pól `facets`/`availableCount`: fikstury sklepu (`apps/store/src/catalog/fixtures.ts`, testy `ListingFilters`, `listing-context`), `e2e/`, `load/`, `infra/k8s/smoke/`.
- `docs/features/search/spec.md` aktualizuje się w tym samym commicie co kod.

## 2. Testy (TDD: najpierw RED, potem kod)

- **Jednostkowe:**
  - budowa dokumentu z marką i bez niej;
  - `source()`/`document()`, także dokument bez pola;
  - `ProductSearchQuery::plan()`: grupa bez marki przy wybranej marce, klucz `need()` rozróżnia grupy z marką i bez, dwie osie bez kategorii;
  - walidacja parametru (każdy błędny przypadek z listy jakości oraz próby obejścia: `brand[]`, kodowanie procentowe znaków sterujących, spacje na końcach).
- **Integracyjne na prawdziwym ES (alias `test_products`, `make -C apps/api init-test`):**
  - filtr marki;
  - kilka marek jako „lub”;
  - liczba przy marce = `total` po jej dodaniu;
  - wybrana marka z 0;
  - marka razem z osią, ceną i dostępnością;
  - wpływ marki na pozostałe fasety;
  - polskie znaki, wielkość liter i znaki `#`, `@`, `$`, `.` i `*` w nazwie marki.
- **Wyrocznia modelu faset w PHP:**
  - rozszerzyć definicję S2 o markę;
  - dopisać przypadki do ręcznego katalogu przypadków brzegowych (nie do generatora demo): produkt bez marki, ta sama marka w różnej wielkości liter, marka równa wartości osi;
  - wyczerpujący zestaw kryteriów z podzbiorami marek;
  - drugi przebieg ze zmniejszonym `terms` (ścieżka przepełnienia) z tym samym wynikiem.
- **Funkcjonalny `GET /api/v1/products`:** adres w formacie klienta (powtarzany `brand`), 400, `facets.brands`, nagłówki `Cache-Control`/`xkey` bez zmian.
- **Zamknięcie zadania:** `make -C apps/api check` i testy API. Przy zmianie sklepu także `check` i testy `apps/store`. Raport zawiera komendy i wyniki RED i GREEN.

## 3. Wdrożenie

### Lokalnie

1. `make up`, potem migracje i `setup` zwykłą ścieżką. `setup` wypisze ostrzeżenie o innym `definition_hash` i zakończy się powodzeniem (M7).
2. Jednorazowo `catalog:reindex` (przez Makefile API) albo `make seed`, który kończy się `catalog:reindex`. Do tego czasu listing jest niepoprawny, a zapisy do starego indeksu trafiają do `failed`. Po przebudowie sprawdzić `failed` i ponowić wiadomości.
3. Testowy indeks odtwarza się sam (`make -C apps/api init-test` przed testami).

### Na serwerze (worf.pl): okno serwisowe za zgodą właściciela na każdy krok

1. Merge do `main` po zielonym CI, potem wdrożenie `gh workflow run deploy.yml --ref main`, tylko na wyraźne polecenie właściciela. Job `migrate` wykona `setup`, który ostrzeże o nieaktualnym indeksie, a wdrożenie przejdzie. Od tej chwili do przepięcia aliasu listing i fasety są niepoprawne, a reindeksacje po edycjach, cenach i stanach trafiają do `failed`; zapisy z tego czasu i tak dochodzą do nowego indeksu przez alias `-rebuild`.
2. `make -C infra/k8s reindex KUBE_DIR=<katalog>`, tylko po zgodzie właściciela w rozmowie, która nazywa operację i host. Cel pyta o `tak` i trzyma blokadę `demo-data-lock`.
   - Zmierzone dotąd czasy: przebudowa synchroniczna 10 mln na worf.pl trwała ok. 7,3 h (runbook), a tempo asynchroniczne z replikami `worker-indexing` jest niezmierzone. Limit Joba to 12 h.
   - W trakcie nie wolno wdrażać, bo `migrate` odmówi i trzeba go potem ponowić przez `rerun`.
   - Dodawanie produktów w panelu daje w tym czasie 409 `search-rebuild-running`.
3. Po przebudowie `make -C infra/k8s failed-retry` i kontrola `smoke`.
4. Wycofanie: revert na `main`, wdrożenie i ponowny `reindex` (ta sama procedura w drugą stronę).
5. Pomiar W8/W9 z nowym polem i dodatkową grupą: osobno, w uzgodnionym oknie bez innych obciążeń (skill `perf`). Do tego czasu nie twierdzimy, że wymagania są spełnione.
