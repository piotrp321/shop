# Plan: obszar magazynu w panelu według Paces (magazyny, stany, przesunięcia)

Analiza i plan z decyzjami właściciela z 2026-12-13 (§5a); implementacja na gałęzi epiku. Wzorzec: Paces Tailwind, skórka Minimal, sekcja
Ecommerce › Inventory: `apps-ecommerce-warehouse`, `apps-ecommerce-product-stocks`, `apps-ecommerce-purchased-orders`
(kopia lokalna i podgląd: `docs/adr/ui-reference-templates.md`). Działanie obszaru opisują
`docs/features/inventory/spec.md`, `docs/features/warehouses/spec.md` i `docs/features/stock-transfers/spec.md`;
ten plan zmienia tylko panel, a nowe funkcje biznesowe przedstawia jako osobne decyzje (§5).

Zrzuty „przed” (Paces po lewej, nasz ekran po prawej; 1440, 1280, 1024, 768 i 375 px; stan domyślny, po najechaniu
na akcję wiersza i po kliknięciu w pierwszy filtr) leżą poza repo, bo licencja szablonu zabrania rozpowszechniania
jego plików: `~/Development/claude/inventory-ui-agent/shots/before/`, skrypt
`~/Development/claude/inventory-ui-agent/tests/compare.spec.ts`. Podgląd online wzorca renderuje się z jasnym sidenavem (parametr `?minimal` nie przełącza skórki w Playwright); treść stron się nie różni, a sidenav jest poza zakresem.

Poza zakresem (robi przegląd całego panelu w osobnej sesji): logowanie, topbar, sidenav ze strukturą menu, `PageHeader`
i okruszki. Propozycję miejsca w menu zawiera D1. Admin nie musi spełniać WCAG (decyzja właściciela), więc kolory
i rozmiary bierzemy z wzorca bez odstępstw „dla kontrastu”; obsługa z klawiatury i etykiety zostają (lista jakości).

## 1. Wzorzec: sekcja Inventory w Paces

Menu: Apps › Ecommerce › Inventory › Warehouse, Product Stocks, Purchased Orders. Wszystkie trzy ekrany to ten sam
układ listy w jednej karcie, bez widoku szczegółów, bez kart KPI i bez okien:

- **Nagłówek karty:** po lewej szukajka z ikoną (`input-icon-group`) i ukryty czerwony „Delete” zaznaczonych wierszy;
  dalej „Filter By:” i 2–3 selecty z ikoną po lewej, select „na stronie” (5, 10, 15, 20) i po prawej czerwony przycisk
  dodawania z ikoną plusa (`bg-danger`).
- **Tabela:** `table-custom table-select table-hover`, nagłówek `thead-sm` na `bg-light/25`, `text-2xs` wielkimi
  literami, kolumna pól wyboru, sortowanie w nagłówkach (`data-table-sort`), etykiety statusu
  `badge text-2xs font-semibold bg-<kolor>/15 text-<kolor>`, data z godziną w drugim, mniejszym i szarym kroju,
  akcje: trzy przyciski ikon 30×30 z ramką (`btn-icon btn-sm border-default-300`, najechanie `border-default-400`):
  podgląd, edycja, kosz.
- **Stopka:** „Showing x to y of z” i numery stron (generuje skrypt `data-table`).

| Ekran Paces | Szukajka | Filtry | Kolumny | Przycisk |
|---|---|---|---|---|
| Warehouse | „Search...” | Warehouse Status, Location | ID (`#WH-001`), Name, Location, Manager, Contact (e-mail + telefon), Capacity (sq.ft), Avai. Stock, Stock Shipping, Revenue, Status (Operational, Maintenance, Closed), Actions | Add New |
| Product Stocks („Stocks”) | „Search product name or SKU...” | Category, Stock Status, Price Range | Product (zdjęcie 36 px, nazwa, „Supplier: …”), SKU, Category, Available Stock (zielone), Low Stock (czerwone, próg), Unit Price, Stock Status (In Stock, Low Stock, Out of Stock), Last Updated, Actions | Add Product |
| Purchased Orders | „Search...” | Payment Status, Order Status | PO Number, Supplier (nazwa + e-mail), Items, Order Date, Delivery Date (Expected/Delivered), Total Amount, Payment Status, Order Status (Received, Processing, Partially Received, Pending Delivery, Cancelled…), Actions | Add New |

Najbliższe ekrany wzorca dla szczegółu i formularza (Paces ich w Inventory nie ma): `apps-ecommerce-order-details`
(pozycje, przebieg, podsumowanie w kartach) i `apps-ecommerce-order-add`.

## 2. Obecny stan u nas (gałąź `develop`)

Wszystko poniżej działa i jest przetestowane; zrzuty z lokalnego stosu z danymi `seed` (3 magazyny, ok. 1000 wariantów).

| Ekran | Trasa, menu | Co robi |
|---|---|---|
| Stany magazynowe | `/inventory`, Sklep › Katalog | Lista po produktach z wierszem na wariant: fizycznie, zarezerwowane, dostępne, poziom (Dostępny, Ostatnie sztuki, Niedostępny). Szukanie po nazwie, kategoria, filtr poziomu (wyłącza szukanie i kategorię: indeksy częściowe), sortowanie, kursor. Akcje wiersza wariantu: Przyjęcie, Korekta (do magazynu, z powodem i wersją), Historia ruchów (okno, 11 kolumn, z magazynem), Magazyny (stan w każdym). |
| Magazyny | `/warehouses`, Katalog | Tabela: kod, nazwa, priorytet; „Dodaj magazyn” i „Edytuj” w oknach (`admin`, `warehouse`). Bez usuwania i wyłączania (poza zakresem WAREHOUSES). |
| Przesunięcia | `/stock-transfers`, `/new`, `/:id`, Katalog | Lista (numer `MM-…`, trasa, pozycje i sztuki, status, data; filtr statusu i magazynu), formularz z wyszukiwaniem wariantu, szczegół z przebiegiem i akcjami Wydaj, Przyjmij, Anuluj. Towar w drodze nie jest dostępny. |
| Inne miejsca | produkt, zamówienie, pulpit | Karta „Ceny i stany” produktu (te same okna), sekcja „Kompletacja” zamówienia (plan pobrania z magazynów), kolejki pulpitu (brak i niski stan). |

Rozbieżności zauważone przy okazji (dla sesji przeglądu powłoki): okruszki są niespójne („Sklep › Katalog ›
Magazyny” wobec „Katalog › Przesunięcia”).

Wobec wzorca nasze ekrany różnią się układem, nie funkcją: brak karty z paskiem „Filter By:” i selectami z ikonami,
filtry w osobnych polach z etykietami, przyciski akcji bez ramki, brak zdjęcia produktu i SKU w liście stanów, brak
daty z godziną, przycisk dodawania w innym kolorze, inne etykiety statusu. Szczegóły na zrzutach.

## 3. Jak to robią duże platformy

Źródła: pomoc Shopify (inventory states, viewing inventory, adjustment history, transfers, purchase orders, changelog
2026-06-22), Adobe Commerce Experience League (MSI: sources, stocks, reservations), BigCommerce (Multi-Location,
Inventory Adjustments), dokumentacja Odoo 19. Amazona, Allegro i ATUM nie sprawdzono.

| Element | Shopify | Adobe Commerce (MSI) | BigCommerce |
|---|---|---|---|
| Lokalizacje (magazyny) | Settings › Locations (niezweryfikowane) | Stores › Inventory › Sources (+ Stocks: agregat źródeł na kanał) | lokalizacje |
| Lista stanów | Products › Inventory, wiersz = wariant w lokalizacji; Unavailable, Committed, Available, On hand, Incoming | brak osobnej listy: kolumny „Quantity per Source” i „Salable Quantity” w siatce produktów | stan per wariant i lokalizacja w liście produktów |
| Rezerwacje | kolumna Committed | rezerwacje odejmowane od salable qty, bez ekranu | brak ekranu |
| Historia ruchów | per produkt/wariant, 180 dni, powody (Count, Received, Damaged, Theft or loss…) | brak ekranu | brak ekranu (webhook) |
| Przesunięcia | Products › Transfers: Draft, Ready to ship, In progress, Transferred, Canceled; częściowe przyjęcie | tylko akcja masowa „Transfer inventory to source” | aplikacje |
| Zamówienia zakupowe | wbudowane od 2025: dostawcy, koszt pozycji, Draft/Ordered, przyjęcie przez transfer (Incoming) | rozszerzenia | aplikacje |

Wnioski:

- Wspólny rdzeń to lokalizacje, stan wariantu w podziale fizyczny/zarezerwowany/dostępny, korekta z powodem, historia
  i (u Shopify jako ekran) przesunięcia. Ten rdzeń już mamy, a w historii i rezerwacjach jesteśmy dalej niż MSI
  i BigCommerce.
- Trzy widoki Paces mają sens jako szkielet, ale nie pokrywają rdzenia: nie ma w nich przesunięć, historii ani
  podziału na zarezerwowane. Kolumny Paces „Capacity”, „Revenue” i „Supplier” to dane, których żadna z platform nie
  pokazuje na liście magazynów ani stanów.
- Zamówienia zakupowe są rdzeniem tylko w Shopify, i to jako nakładka na przesunięcia (przyjęcie dostawy jest
  przesunięciem z kolumną Incoming). U nas byłby to nowy moduł (dostawcy, koszty, cykl dokumentu, częściowe
  przyjęcia), więc to osobna decyzja (D8), nie część zmiany wyglądu.

## 4. Rekomendacja: docelowe ekrany i mapowanie na Paces

Menu (do wykonania przez sesję powłoki, D1): nowa grupa **„Magazyn”** w sekcji „Sklep”, obok „Katalog”, jak
Ecommerce › Inventory we wzorcu, z pozycjami w kolejności wzorca:

| Pozycja | Ekran Paces | Nasz ekran | Zmiana |
|---|---|---|---|
| Magazyny | Warehouse | `/warehouses` | wygląd; nowe pola tylko po D6, D7 |
| Stany magazynowe | Product Stocks | `/inventory` | wygląd + zdjęcie i SKU (D3), „W drodze” (D4) |
| Przesunięcia | Purchased Orders (układ listy) | `/stock-transfers` | wygląd; numer jak PO Number, trasa w miejscu dostawcy, pozycje, daty utworzenia i przyjęcia, sztuki w miejscu kwoty, status |
| szczegół przesunięcia | Order Details | `/stock-transfers/:id` | wygląd |
| nowe przesunięcie | Add/Edit Order | `/stock-transfers/new` | wygląd |
| (tylko po D8) Zamówienia zakupowe | Purchased Orders | nowy moduł | nowa funkcja |

Zmiana samego wyglądu, na każdym z ekranów (bez nowych danych z API):

- jedna karta z paskiem jak we wzorcu: szukajka z ikoną po lewej, „Filtruj:” i selecty z ikonami, „na stronie”,
  przycisk dodawania po prawej (kolor według decyzji wspólnej z listą produktów, plan sesji produktów D9);
- tabela według wzorca: nagłówek `text-2xs` wielkimi literami na tle, etykiety statusu `bg-<kolor>/15`, liczby stanu
  w kolorach wzorca (dostępne zielone, brak czerwony), data z godziną w dwóch krojach, przyciski ikon 30×30 z ramką
  i zmianą ramki po najechaniu;
- stopka „Pokazano x–y z z” i nawigacja stron w miejscu i stylu wzorca (paginacja zostaje kursorowa: skok do strony N
  przy 10 mln produktów nie wchodzi w grę);
- szczegół przesunięcia według Order Details: karta nagłówka z numerem, datą, etykietą statusu i akcjami po prawej
  (Wydaj, Przyjmij, Anuluj w miejscu Modify i Delete), pod nią tabela pozycji ze zdjęciem produktu, niżej oś czasu
  przebiegu jak „Shipping Activity”; w prawej kolumnie karty magazynu źródłowego i docelowego w miejscu kart klienta
  i adresu; formularz nowego przesunięcia w układzie Add/Edit Order;
- wspólne komponenty listy (`ListToolbar`, `DataTable`, `ListPager`, `RowActions`) bierzemy z sesji listy produktów,
  gdy je przestylizuje; ten epik ich nie forkuje.

Świadome odstępstwa od wzorca (do zapisania w `docs/features/admin-design/spec.md`), wszystkie z powodu funkcji:

- lista stanów ma wiersz wariantu pod wierszem produktu (stan jest per wariant; płaski wiersz produktu ukryłby
  warianty) i kolumny Fizycznie, Zarezerwowane, Dostępne zamiast jednej „Available Stock” (rdzeń każdej platformy);
- bez pól wyboru i „Delete” zaznaczonych (standard listy panelu: zaznaczania nie ma, usuwania magazynów i stanów nie
  ma w domenie);
- filtr poziomu dalej wyłącza szukanie i kategorię (skala: indeksy częściowe braków);
- historia, przyjęcie, korekta i stan w magazynach zostają w oknach (wzorzec nie ma tych funkcji), w stylu okien Paces.

## 5. Decyzje do zatwierdzenia (rekomendacja pierwsza)

| # | Decyzja | Rekomendacja | Alternatywa |
|---|---|---|---|
| D1 | Miejsce w menu | grupa „Magazyn” (Magazyny, Stany magazynowe, Przesunięcia) w sekcji „Sklep”; wykonuje sesja powłoki | zostaje w „Katalog” |
| D2 | Ziarno listy stanów | wiersz produktu + wiersze wariantów (jak dziś), w stylu Paces | płaski wiersz produktu z sumą, jak Paces |
| D3 | Dane listy stanów | dodać zdjęcie produktu i SKU wariantu (zmiana odpowiedzi `GET /admin/stock`); bez ceny, dostawcy i kategorii w wierszu | dodatkowo cena jednostkowa z Pricing (łączenie modułów na liście) |
| D4 | „W drodze” na liście stanów | kolumna „W drodze” = sztuki wariantu w przesunięciach `in_transit` (odpowiednik Incoming z Shopify) | bez tej kolumny |
| D5 | Próg niskiego stanu per wariant (kolumna „Low Stock” Paces) | nie: zostaje wspólny próg 5 szt. | nowa funkcja: próg ustawiany per wariant, kolejki i filtr według niego |
| D6 | Nowe dane magazynu (Location, Manager, Contact) | adres (miasto, kraj) i kontakt (osoba, e-mail, telefon) jako zwykłe pola tekstowe edytowane w oknie; bez pojemności i przychodu | zostają kod, nazwa, priorytet |
| D7 | Stan magazynu jako całość (Avai. Stock, Stock Shipping, filtr) | filtr „Magazyn” na liście stanów (stan w wybranym magazynie); sum na liście magazynów nie liczymy (pełny przegląd ok. 42 mln wierszy `inventory_warehouse_stock` na każde wejście); wymaga projektu indeksu i pomiaru (`perf`) przed implementacją | sumy na liście magazynów z migawki liczonej w tle (nowy mechanizm) |
| D8 | Zamówienia zakupowe (Purchased Orders) | nie w tym epiku; jeśli właściciel chce, osobny epik ze specyfikacją: dostawcy, dokument Szkic → Zamówione → Przyjęte częściowo → Przyjęte/Anulowane, przyjęcie tworzy przyjęcia stanu z kluczami, „W drodze” z dostaw | moduł zakupów w tym epiku |
| D9 | Status magazynu (Operational, Maintenance, Closed) i usuwanie | nie: wyłączanie i usuwanie magazynu były poza zakresem WAREHOUSES (wpływ na przydział i historię) | nowa funkcja: status „zamknięty” wyklucza magazyn z przyjęć i planu pobrania |

Zmiany kontraktu (D3, D4, D6, D7) i każda nowa funkcja (D5, D8, D9) wymagają zgody według `CLAUDE.md`. Nowa zależność
nie jest potrzebna.

## 5a. Decyzje właściciela (2026-12-13)

- **D1** grupa „Magazyn”: Magazyny, Stany magazynowe, Przesunięcia; zmianę menu i okruszków przekazano sesji powłoki.
- **D2** zostaje model listy produktów z wierszami wariantów.
- **D3** zdjęcie produktu i SKU wariantu oraz wyszukiwanie po SKU. SKU w odpowiedzi i wyszukiwanie po dokładnym SKU
  już były (`stock-transfers` A6); dochodzi miniatura produktu (`image`), czytana tym samym zapytaniem Catalog co
  warianty (`ListProductVariants`, `withImages`).
- **D4** kolumna „W drodze”: sztuki wariantu w przesunięciach `in_transit`; w zakresie magazynu tylko te, które jadą do
  niego. Nie są dostępne do sprzedaży.
- **D5** zostaje wspólny próg niskiego stanu.
- **D6** opcjonalne dane adresowe i kontaktowe magazynu (ulica, kod, miasto, osoba, e-mail, telefon).
- **D7** filtr „Magazyn”, wariant B: rezerwacje zostają na poziomie wariantu (jak w obecnym modelu i Adobe Commerce).
  Po wybraniu magazynu lista pokazuje stan fizyczny w nim i towar w drodze do niego. Kolumny Zarezerwowane i Dostępne
  są ukryte, a poziom nazywa się „Stan fizyczny”. Bez wirtualnego przydziału rezerwacji, nowych tabel i logiki
  biznesowej. Filtr poziomu jest niedostępny po wybraniu magazynu.
- **D8** zamówienia zakupowe poza zakresem (ewentualny osobny epik). **D9** wyłączanie i usuwanie magazynów poza
  zakresem.

Pomiar D4 i D7 na danych docelowych (stos `esidx`: 10 mln produktów, 30 mln stanów, 41,3 mln wierszy
`inventory_warehouse_stock`, 103 magazyny, 1000 przesunięć), strona 100 wariantów, zimny cache:

- wiersze magazynów wariantów strony (`variant_id = ANY(...)`): indeks PK, 127 wierszy, 41 ms. Magazyn wybiera się
  w PHP, bo warunek `warehouse_id = :w` skłaniał planer do indeksu po samym magazynie, czyli skanu całego magazynu;
- „W drodze” (`JOIN` przesunięć `in_transit`, opcjonalnie magazyn docelowy, `GROUP BY variant_id`): ok. 2 ms przez
  `inventory_stock_transfer_line_variant_idx`.

Oba odczyty są po kluczu wariantów strony: bez N+1, agregacji całych tabel, cache i nowych tabel.

## 6. Organizacja pracy po zatwierdzeniu

- Jeden epik `epic/admin-inventory-paces` od `develop`, jeden finalny PR do `develop` (squash). Po ukończeniu decyzje
  i działanie trafiają do specyfikacji `inventory`, `warehouses`, `stock-transfers` i `admin-design`, a ten plan się
  usuwa.
- Kolejność: wygląd trzech list, szczegółu i formularza (bez zmian API) → zatwierdzone zmiany API
  (`make -C apps/api openapi`, `make api-client`) → ekrany → testy Vitest widoków, które się zmieniają → `make check`
  → zrzuty „po” w tym samym katalogu (wszystkie szerokości, najechanie, kliknięcie) → `/code-review medium` przez
  niezależnego subagenta → poprawki → PR.
- `verifier` tylko, jeśli zatwierdzone zostaną D7 albo D9 (zapytania na dużej tabeli stanów albo reguły przydziału).
- Zależność od sesji równoległych: wspólne komponenty listy i kolor przycisku dodawania z planu listy produktów,
  menu i okruszki z sesji powłoki. Do tego czasu robimy części niezależne (komórki, etykiety, akcje, szczegół,
  formularz).
