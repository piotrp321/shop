# Produkty w panelu: lista, siatka, podgląd, dodawanie i edycja

Wzorzec: Paces Tailwind, skórka Minimal, ekrany `apps-ecommerce-products`, `-products-grid`, `-product-details`,
`-product-add` (kopia lokalna: `docs/adr/ui-reference-templates.md`). Ekrany odtwarzają wygląd i zachowanie wzorca
na komponentach i tokenach panelu; odstępstwa są niżej, z powodem.

## Trasy

| Trasa | Nazwa | Ekran |
|-------|-------|-------|
| `/products` | `products` | lista (tabela), `?view=grid` siatka |
| `/products/new` | `product-new` | dodawanie (tylko z `catalog.products.manage`) |
| `/products/:id` | `product` | podgląd tylko do odczytu |
| `/products/:id/edit` | `product-edit` | edycja |

## Lista i siatka

- **Karty KPI** (tylko w widoku tabeli, jak wzorzec) z istniejącego `GET /admin/dashboard`, pobierane raz przy
  wejściu, z własnym stanem ładowania i błędu (tabela na nie nie czeka); karta bez danych dla uprawnień pracownika się nie pokazuje.
  - „Produkty”: szacunek ze statystyk bazy, oznaczony „≈” i „szacunek”; dół: liczba kategorii.
  - „Bez zdjęć” (admin, marketing): dół „Pokaż na liście” (`?images=none`).
  - „Warianty bez stanu” (admin, magazyn): liczy warianty, nie produkty; dół: warianty z niskim stanem.
- **Kolumny tabeli:** Produkt (zdjęcie, nazwa, marka), Kod, Kategoria, Dostępność, Cena, Warianty, Ocena, Status,
  Opublikowano, Ostatnia zmiana, Akcje (Zobacz, Edytuj, Podgląd w sklepie). Sortowalne nagłówki: nazwa, cena,
  ostatnia zmiana.
- **Siatka:** kafle (zdjęcie w rozmiarze `listing`, nazwa, ocena, cena, status, „Edytuj”) i lewy panel filtrów,
  poniżej `lg` w szufladzie.
- **Filtry** (stan w adresie): fraza, kategoria, status, zdjęcia, oraz dostępność (`availability`), cena od–do
  w groszach (`priceMin`, `priceMax`), marka (`brand`, do 20) i sort `price`/`-price`.
- **Dane pozycji** pochodzą w całości z dokumentu indeksu (wersja 7: kod, nazwa kategorii głównej, liczba wariantów
  obok marki, daty publikacji, zdjęcia, ceny „od”–„do”, dostępności i oceny), więc strona to jedno zapytanie ES
  i żadnego odczytu danych produktu z PostgreSQL; fraza szuka też dokładnego kodu produktu i SKU wariantu w indeksie.
  Lista pokazuje więc stan indeksu: zmiana produktu, ceny, stanu albo oceny pojawia się po zapisie dokumentu (cel p95
  do 10 s, przy masowej promocji do kilkunastu minut), także produkt zapisany przed chwilą znajduje się po kodzie i SKU
  dopiero wtedy; własny zapis panel potwierdza przez `search-status`. Podgląd i edycja czytają bazę. W fallbacku
  PostgreSQL dane pozycji dokłada API po jednym odczycie na stronę: `summaries`, oferta Cart (`ProductOfferFacts`,
  z wariantami szkiców), `ProductRatingSource`, a kod i SKU znajduje `ProductByCode`.
- **Cena** to zakres cen wariantów, które można kupić (reguła sklepu i pól indeksu `from_gross`, `max_gross`,
  `buy_prices`); produkt bez takiego wariantu ma „—”, jest „Niedostępny” i przy sorcie po cenie stoi na końcu.
  Filtr ceny i sort używają tej samej reguły, więc lista, filtr i sort są zgodne.
- **Nowe filtry działają tylko w indeksie**, na pełnym aliasie (szkice i opublikowane), klauzulami wspólnymi
  z listingiem sklepu (`ProductOfferClauses`). Gdy indeks nie odpowiada, a żądanie ma nowy filtr albo sort po cenie,
  API zwraca 503 z polskim komunikatem i `Retry-After`; panel pokazuje błąd z „Spróbuj ponownie” i „Wyczyść
  filtry”. Bez nich lista spada do PostgreSQL jak dotąd (`degraded`).
- **Eksport CSV** bierze wszystkie filtry listy, także dostępność, cenę i marki (`docs/features/csv-transfer/spec.md`);
  sort listy przyjmuje bez wpływu na plik (E6).
- **Sortowanie:** nagłówki tabeli oraz „Sortuj” w rzędzie filtrów (tabela) i w panelu filtrów (siatka).
- Dokument szkicu ma cenę i dostępność (wersja dokumentu 7, `ProductIndexDefinition::DOCUMENT_VERSION`), więc indeks
  starszej wersji jest nieaktualny i wymaga przebudowy (`docs/features/async-indexing/spec.md`, „Wersja formatu
  dokumentu”).

## Podgląd

- Galeria (zdjęcia w rozmiarze `product`, miniatury, strzałki i klawiatura), akcje: Edytuj, Opublikuj / Wycofaj
  z publikacji (wycofanie przez `ConfirmDialog`; tylko z `catalog.products.manage`), Podgląd w sklepie (opublikowany).
- Dostępność i cena od–do z API (`purchasable`, `price` w `GET /admin/products/{id}`, ta sama reguła co na liście),
  ocena z „(N opinii)”, dla moderujących opinie (`canModerateReviews`) jako link do opublikowanych opinii tego produktu
  (`/reviews?product=<id>&status=approved`), dla pozostałych bez linku, fakty (kod, kategoria, marka, opublikowano, warianty), opisy z „Pokaż więcej”, parametry i tabela wariantów.
- Dane z `GET /admin/products/{id}` (z `rating`, `price`, `purchasable` i zdjęciem `large`); ceny i stany wariantów
  w tabeli z `/prices` i `/stock?productId=`, z ładowaniem i błędem z ponowieniem tabeli panelu (`DataTable`).

## Dodawanie i edycja

Układ `product-add`: lewa kolumna z kartami „Dane produktu”, „Zdjęcia”, „Warianty”, „Ceny i stany”, „Parametry”,
prawa z „Organizacja” (kategorie, klasa podatkowa, marka) i „Status”. Logika zapisu, blokada pól i ochrona szkicu
bez zmian. Pole „Opis” ma wysokość edytora wzorca (192 px), a „Zdjęcia” to strefa upuszczania jak we wzorcu:
przerywana ramka z ikoną, wezwaniem i przyciskiem „Dodaj zdjęcia”; pliki upuszczone na strefę trafiają tą samą drogą
co wybrane (przy limicie zdjęć nic).
Kolumny „Warianty” i „Opublikowano” listy są kolumnami od 1280 px, „Ostatnia zmiana” od 1536 px (tabela przewija się
w swoim regionie), poniżej wierszami komórki produktu. Kolumna „Akcje” jest przyklejona do prawej krawędzi regionu, więc
akcje wiersza są widoczne bez przewijania w bok (odstępstwo od wzorca zaakceptowane przez właściciela: jedenaście
kolumn nie mieści się w 1280 px).

## Opinie produktu

`GET /admin/reviews?productId=<uuid>` (łączony ze `status`, ten sam kursor) czyta indeks
`(product_id, submitted_at, id)`. Panel: parametr adresu `product` z czipem nazwy, „Wyczyść filtry” go czyści,
eksport opinii bierze go jako filtr `productId`.

## Odstępstwa od wzorca

| Odstępstwo | Powód |
|------------|-------|
| Paginacja kursorowa (poprzednia/następna) zamiast numerów stron | skala 10 mln produktów |
| Mniej niż 5 kart KPI, bez sprzedaży i przychodu, bez animacji liczb | tylko istniejące statystyki katalogu; bez nowej zależności |
| Brak kolumn Orders i Stock, liczników przy filtrach siatki i zaznaczania wierszy | wymagałyby nowych agregacji; brak akcji zbiorczych |
| Cena od–do dwoma polami zamiast suwaka | bez nowej zależności, kwoty dokładne do grosza |
| Kafle siatki 4 kolumny od `xl`, nie od `lg` | obok sidenava kafle przy `lg` miałyby ok. 140 px |
| Brak faktu „Stock” (suma sztuk) w podglądzie | panel nie liczy sum; sztuki każdego wariantu są w tabeli wariantów |
| Kolumna „Ostatnia zmiana” | sort po ostatniej zmianie potrzebuje nagłówka |
| „Opublikuj” formularza w karcie „Status”, nie w stopce | stopka (`SaveBar`) pokazuje się tylko przy niezapisanych zmianach, a wtedy publikacja jest zablokowana |
