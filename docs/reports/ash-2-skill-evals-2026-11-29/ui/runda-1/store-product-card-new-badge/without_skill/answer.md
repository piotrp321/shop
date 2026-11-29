# Plakietka „Nowość” na kafelku listingu: jak to zrobić i jak sprawdzić

Najważniejsze na start: to nie jest zmiana tylko w sklepie. „Dodany w ostatnich 14 dniach” to reguła biznesowa liczona
względem bieżącego czasu. Według zasad repo liczy ją API, a front ją tylko wyświetla (`CLAUDE.md`, „Czego nie robić”;
`apps/store/CLAUDE.md`, „Dane i API”). Listing czyta dane z Elasticsearcha, a w indeksie nie ma dziś żadnej daty
produktu. Zmiana obejmie więc API, indeks, kontrakt OpenAPI i sklep, więc jest większa niż drobna poprawka.

## Jak to zrobić

1. **Najpierw specyfikacja i plan, potem kod.** Przeczytaj `docs/vision.md`. Dopisz zachowanie do specyfikacji, np.
   `docs/features/search/spec.md` (listing) albo do nowego katalogu `docs/features/<funkcja>/`. Zaproponuj plan
   i poczekaj na akceptację. Decyzje do rozstrzygnięcia z właścicielem są w ostatniej sekcji.

2. **Źródło daty to `first_published_at`.** Produkt nie ma kolumny `created_at`. Agregat ma
   `Product::firstPublishedAt()` (`apps/api/src/Catalog/Domain/Product/Product.php`). Datę ustawia pierwsza publikacja
   (`??=`), więc ponowna publikacja jej nie zmienia, a szkic ma `null`. Dla klienta „dodany” najpewniej znaczy
   „pierwszy raz opublikowany”: utworzony szkic nie jest jeszcze w sklepie widoczny.

3. **Data trafia do dokumentu wyszukiwania, a nie gotowa flaga.** Listing idzie ścieżką `ListProductsHandler` →
   `ProductSearch` → `ProductDocument`
   (`apps/api/src/Catalog/Application/Search/ProductDocument.php`). Do tej ścieżki trzeba dodać:
   - pole `firstPublishedAt` w `ProductDocument` i odczyt kolumny w `ProductDocumentBuilder` / źródle DBAL,
   - pole w `ProductIndexDefinition` (`mappings()`, `source()`, `document()`). Mapowanie ma `dynamic: strict`, więc
     pole musi być w mapowaniu,
   - samej flagi `isNew` nie zapisuj w indeksie. Po 14 dniach zestarzałaby się bez żadnego zdarzenia, które by ją
     przeindeksowało. W indeksie trzymamy datę, a wynik liczymy przy odczycie.

4. **Regułę liczy API przy odczycie, z portu `Clock`.** Port `App\Catalog\Application\Port\Clock` już istnieje, używa
   go np. `CreateProductHandler`. Rozwiązanie wygląda tak:
   - `ListProductsHandler` (warstwa Application) wylicza `isNew`, gdy `now - firstPublishedAt < 14 dni`,
   - 14 dni to jedna stała, w jednym miejscu,
   - `ProductListItem` (Application) i odpowiedź HTTP dostają pole `isNew: bool`.
   Gdzie dokładnie umieścić regułę (metoda domeny czy polityka w warstwie Application) to decyzja DDD. Zgodnie
   z `CLAUDE.md` przedstaw ją przed implementacją.

5. **Zmiana definicji indeksu oznacza przebudowę.** Nowe pole zmienia `definition_hash`. Po wdrożeniu
   `catalog:search-index:setup` tylko ostrzega, a listing do końca `catalog:reindex` nie działa poprawnie
   (`docs/features/search/spec.md`, M7: na etapie demo to okno serwisowe). Konsekwencje:
   - lokalnie wystarczy `make seed` albo reindex na stosie worktree,
   - na worf.pl (10M produktów) przebudowa trwa godzinami. Cel `reindex` z `infra/k8s/Makefile` wymaga zgody
     właściciela w rozmowie (nazwana operacja i host). Wdrożenie też wymaga jego polecenia. Zapisz to w planie.

6. **Cache.** Odpowiedź listy ma `max-age=60` w Varnishu (`ListProductsController`), więc granica 14 dni przesunie się
   najwyżej o minutę. To akceptowalne. Listing w sklepie jest SSR bez ISR, więc w Next nic się nie zmienia. Gdyby
   plakietka miała trafić też na stronę produktu (ISR `revalidate = 3600`), opóźnienie sięgnęłoby godziny. To osobna
   decyzja i nie należy do tego zakresu.

7. **Kontrakt.**
   - Dodaj `isNew` jako pole wymagane do schematu `ProductListItem` w `apps/api/openapi.json`, z atrybutami OA
     i polskim opisem w atrybucie.
   - Wyeksportuj specyfikację `make -C apps/api openapi` i wygeneruj klienta `make api-client`. Zmianę w API,
     `openapi.json` i `apps/store/src/api/schema.d.ts` commituj razem.
   - Wołających spoza wygenerowanego klienta znajdziesz przez `git grep "/api/v1/products"` i `git grep ProductListItem`.
     Mieszczą się w `apps/store/src/catalog/fixtures.ts` (`makeProduct` musi dostać `isNew`), `e2e/tests/listing-filters.spec.ts`,
     `infra/k8s/smoke/checks.py` i `load/`.
   - Nowe pole w odpowiedzi ich nie psuje, ale sprawdź każdego.

8. **Sklep (`apps/store/src/catalog/ProductTile.tsx`).**
   - Kafelek zostaje Server Componentem i pokazuje plakietkę tylko według `product.isNew`. Front nie porównuje dat.
   - Użyj istniejącego `Badge` z `src/components/ui/` i kolorów z `src/styles/tokens.css`. Nowy kolor dopisz do tokenów,
     nie wpisuj go w komponencie.
   - Napis „Nowość” jest tekstem w DOM, nie samym kolorem ani obrazkiem. Powinien stać przy nazwie albo nad nią,
     w kolejności dokumentu zgodnej z kolejnością wizualną (bez `order` i bez absolutnego przestawiania).
   - Plakietka nie może zasłaniać zdjęcia ani kolidować z „Promocja” (`PromotionNotice`) i etykietą dostępności.
     Ma działać na 375 px.
   - Zaktualizuj komentarz JSDoc komponentu.

9. **Dokumentacja w tym samym PR.**
   - Specyfikacja opisuje regułę: 14 dni od pierwszej publikacji, liczy API, opóźnienie cache do 60 s.
   - `apps/store/CLAUDE.md` zmieniasz tylko wtedy, gdy powstaje nowa zasada, np. „plakietka »Nowość« wyłącznie według
     `isNew` z API”, analogicznie do zdania o `level`.

10. **Praca i PR.**
    - Epik albo zadanie prowadzi się według `docs/adr/agentic-software-house.md`, „Przebieg epiku”: gałąź z draft PR do
      `main`, implementacja przez `developer` w osobnym worktree, przegląd `code-reviewer`. Przy zmianie widocznej dla
      klienta dochodzi przegląd UX.
    - Conventional Commits, jedna logiczna zmiana na commit, merge tylko squashem i na polecenie właściciela.

## Jak sprawdzić

1. **TDD w API (najpierw RED, potem GREEN).** Raport ma zawierać komendy i wyniki obu uruchomień. Testy jednostkowe
   reguły ze sztucznym `Clock` obejmują:
   - 0 dni → `true`,
   - 13 dni 23:59:59 → `true`,
   - dokładnie 14 dni → wynik zgodny z decyzją o granicy,
   - 15 dni → `false`,
   - `firstPublishedAt = null` → `false`,
   - data w przyszłości (przesunięty zegar) → zgodnie z decyzją,
   - ponowna publikacja starego produktu → `false`, bo data się nie zmienia.
2. **Indeks.** Test, że `ProductDocument` → `source()` → `document()` zachowuje datę, z uwzględnieniem strefy czasowej
   i formatu RFC 3339. Test integracyjny na Elasticsearchu: dokument z nowym mapowaniem się zapisuje, listing zwraca
   `isNew`. Do tego test, że zmieniona definicja zmienia `definition_hash`.
3. **Kontroler i kontrakt.** Test funkcjonalny `GET /api/v1/products`: pole `isNew` ma właściwy typ i jest w schemacie
   OpenAPI. `git diff` pokazuje, że `openapi.json` i `schema.d.ts` są zgodne z kodem.
4. **Sklep.** Testy w `ProductTile.test.tsx`: `isNew: true` pokazuje „Nowość”, `false` jej nie pokazuje. Test nie
   psuje „Promocja”, ceny ani etykiety dostępności, także w kafelku bez oferty.
5. **Komendy jakości.** `make -C apps/api check`, `make -C apps/api test`, `make -C apps/store check`,
   `make -C apps/store test`. Na koniec `make check`, bo zmieniają się dwie aplikacje. Pokaż wyniki, nie same
   deklaracje.
6. **E2E na pełnym stosie** (`STORE_MODE=production make up`, `STORE_MODE=production make e2e`).
   - Dane demo nie zawierają nowości: `ProductGenerator` publikuje produkty w oknie kończącym się 16 dni przed
     kotwicą.
   - Test E2E musi więc sam opublikować produkt przez API panelu i sprawdzić plakietkę na listingu, a na starym
     produkcie jej brak. Lokatory zawężaj do `data-testid="product-grid"` (`gridTiles` w `e2e/support/listing.ts`).
7. **UX i dostępność.** `make e2e-agent` na desktopie (1280) i mobile (375): zrzuty kafelka z plakietką i bez niej,
   razem z „Promocja”. Do tego axe (kontrast plakietki WCAG AA), brak poziomego przewijania przy 375 px i kolejność
   czytania (nazwa i plakietka w drzewie dostępności).
8. **CI.** Zielone `checks` i `e2e` na PR. Po wdrożeniu (tylko na polecenie właściciela) listing wymaga
   `catalog:reindex`, cel `reindex` za zgodą. Sprawdzenie na worf.pl po przebudowie.

## Otwarte decyzje (dla właściciela)

- **Co znaczy „dodany”:** pierwsza publikacja (`first_published_at`, moja rekomendacja) czy utworzenie szkicu (tej
  daty dziś nie ma, wymagałaby migracji).
- **Granica:** `< 14 dni` czy `≤ 14 dni`, liczone w czasie absolutnym (rekomendacja: 14 × 24 h, bez dni
  kalendarzowych w Europe/Warsaw).
- **Miejsce reguły w DDD:** metoda w domenie Catalog czy polityka w warstwie Application liczona z dokumentu
  wyszukiwania.
- **Okno przebudowy indeksu na worf.pl:** termin i zgoda na `reindex` (godziny niedziałającego poprawnie listingu na
  10M produktów).
- **Zasięg:** czy plakietka ma być też na stronie produktu (ISR do 1 h opóźnienia) i czy dodać filtr albo sortowanie
  „nowości”. Specyfikacja wyszukiwania ma dziś sortowanie po nowościach poza zakresem („brak danych”). Ta zmiana
  dostarcza te dane, ale sortowanie to osobne zadanie.
- **Dane demo:** czy zmienić generator, żeby część produktów była „nowa”. To zmienia deterministyczne dane demo
  i wymaga ponownego seeda albo przebudowy. Alternatywa: zostawić dane bez zmian i tworzyć nowy produkt w teście E2E.
