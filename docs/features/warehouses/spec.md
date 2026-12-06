# WAREHOUSES: wiele magazynów w Inventory

Issue: #684. Punkt 5 „Zakresu po MVP” w `docs/vision.md`. Obecny model stanów: `docs/features/inventory/spec.md`.
Ta specyfikacja opisuje tylko to, co się zmienia. Po wdrożeniu zostaje scalona z `inventory/spec.md`.

> **Status:** to projekt. Decyzje D1–D7 czekają na właściciela.
> Wymagania niżej zakładają rekomendację każdej decyzji. Implementacja zaczyna się po odpowiedzi.

## Cel

Stan wariantu jest prowadzony w więcej niż jednym magazynie.

- Pracownik zakłada magazyny, przyjmuje i koryguje stan w wybranym magazynie i widzi, ile sztuk wariantu jest w którym.
- Rezerwacja zamówienia nie sprzedaje ponad stan wszystkich magazynów.
- Przy wysyłce sztuki schodzą z magazynów wybranych przez API.
- Sklep pokazuje dostępność jako sumę magazynów, tak jak dziś.
- Generator danych demo tworzy 100 magazynów ze stanami rozłożonymi między nie.

Poza zakresem (dopiero osobna potrzeba):
- lokalizacje w magazynie;
- osobna operacja przesunięcia (da się je zrobić dwiema korektami, D3);
- dostawa i czas dostawy zależne od magazynu;
- dostępność per magazyn w sklepie;
- filtr listy stanów i kolejek pulpitu po magazynie;
- usuwanie i wyłączanie magazynu;
- import CSV stanów (drugi etap #772: dostanie kolumnę magazynu, gdy powstanie).

## Stan obecny (sprawdzony w kodzie)

- **Agregat.** `StockItem` jest per wariant (`inventory_stock_item`, PK `variant_id`), z polami `physical`, `reserved`
  i `version`. Blokada wiersza `lockMany`, rosnąco po `variant_id`, szereguje przyjęcie, korektę, rezerwację,
  zwolnienie i zatwierdzenie. Każdy wariant katalogu ma rekord (`SyncStockRecords`); na worf.pl (profil `server`)
  to ok. 30 mln rekordów.
- **Kto czyta ten wiersz:**
  - `GetStockLevels`: oferta produktów i koszyk w Cart, a przez ofertę indeks wyszukiwania (`QueryBusProductOfferFacts`);
  - `QueryBusVariantStockFacts` (blokada usunięcia wariantu);
  - lista stanów panelu i eksport CSV stanów (#772, `ExportStockController`);
  - filtr poziomu i kolejki pulpitu (indeksy częściowe na `physical - reserved`);
  - `StockLevelChanged` (unieważnienie cache i indeksu).
- **Kto pisze stan z pominięciem agregatu:**
  - generator danych demo (`DemoData/Orders/StockLoader`, sprawdza go `OrdersVerifier`);
  - pomiar (`infra/k8s/scripts/load.sh`, `UPDATE` stanu);
  - fikstury testów: `tests/Integration/Inventory/StockFixture.php` (używa jej ok. 40 plików, także testy Ordering
    i Cart) i `UPDATE inventory_stock_item` w testach Cart i `WriteProductEndpointsTest`.
- **Rezerwacja.** `inventory_reservation_line` ma PK `(reservation_key, variant_id)`, bez magazynu. Port Ordering
  (`ReserveStock`, `ReleaseReservation`, `CommitReservation`) przekazuje tylko wariant i ilość. Przejścia rezerwacji
  blokują najpierw wiersz rezerwacji, potem stany (`ReservationTransitionHandler`).
- **Przyjęcie zwrotu na stan (#1212).** Działa przez `ReceiveStock::byStaff` z kluczem `return:<orderId>:<variantId>`
  (`CommandBusReturnedStock`; `docs/features/order-management/spec.md`, P4).
- **Przyjęcie przez API panelu** wołają też `load/shop.js`, `load/writes.js` i `e2e/tests/product-data.spec.ts`.

## Decyzje (czekają na właściciela)

**D1. Agregat stanu**
- *Rekomendacja:* `StockItem` zostaje agregatem i jednostką blokady per wariant. Ilości fizyczne per magazyn są jego
  częścią. Wiersz `inventory_stock_item` trzyma sumy, zapisywane w tej samej transakcji.
- *Uzasadnienie:* niezmiennik „bez sprzedaży ponad stan” i dostępność są per wariant. Odczyty (Cart, indeks, panel,
  kolejki, CSV, zdarzenie) zostają bez zmian.
- *Odrzucone:* agregat per (wariant, magazyn) bez sum. Każdy odczyt liczyłby `SUM … GROUP BY`, a indeksów częściowych
  poziomów nie da się wyrazić na sumie. Kolejki i filtr poziomu potrzebowałyby nowego modelu odczytu.

**D2. Magazyn jako byt i granica modułu**
- *Rekomendacja:* nowy agregat `Warehouse` w module Inventory, bez nowego modułu. Pola: `WarehouseId`, kod (unikalny
  bez względu na wielkość liter, niezmienny), nazwa, priorytet, wersja.
- Magazynu nie da się usunąć ani wyłączyć. Limit: 500 magazynów.
- Zakładają i edytują `admin` i `warehouse` (istniejące `MANAGE_STOCK`). Listę widzi każdy pracownik.
- *Odrzucone:* osobny moduł. Magazyn nie ma innych konsumentów niż stany.

**D3. Gdzie jest rezerwacja i kiedy wybierany jest magazyn**
- *Rekomendacja (wariant B):* rezerwacja zostaje per wariant, jak dziś. Magazyny trzymają tylko stan fizyczny.
  Magazyn wybiera zatwierdzenie (wysyłka): sztuki schodzą z magazynów w kolejności `(priority, code)`, z podziałem.
  - Niezmiennik: `0 ≤ reserved ≤ Σ physical`, `physical` magazynu `≥ 0`.
  - Rezerwacja udaje się dokładnie wtedy, gdy sklep pokazuje dostępność.
  - Korekta i przesunięcie (dwie korekty) w dowolnym magazynie są możliwe, dopóki suma nie spada poniżej
    zarezerwowanych.
  - Port Ordering, rezerwacja, jej tabela i przejścia pozostają bez zmian.
- *Alternatywa (wariant A, dosłownie z #684: „rezerwacja na wariant × magazyn, wybór magazynu przy rezerwacji”):*
  przydział magazynów przy rezerwacji, zachłannie według priorytetu, z podziałem linii. Koszty:
  - aktywne rezerwacje opłaconych zamówień (nie wygasają) skupiają się w magazynie o najwyższym priorytecie;
  - korekta tego magazynu poniżej zarezerwowanego daje 409 aż do wysyłki albo anulowania, np. inwentaryzacja
    znajduje 0 sztuk przy 2 zarezerwowanych, a commit zdejmie sztuki, których tam nie ma;
  - przeniesienie rezerwacji przy korekcie wymagałoby blokady w kolejności odwrotnej do przejść rezerwacji
    (ryzyko zakleszczenia);
  - dochodzą przydziały w agregacie `Reservation` (dziś odrzuca powtórzony wariant, a odcisk idempotencji nie sumuje
    ilości), zmiana PK linii rezerwacji i migracja linii.
- *Zmiana wymagania:* B zmienia brzmienie #684 i wizji („stany i rezerwacje w więcej niż jednym magazynie”). Wybór
  magazynu przesuwa się z rezerwacji na wysyłkę, więc decyduje właściciel.
- *Odrzucone dla obu wariantów:* jeden magazyn na linię albo na zamówienie. Sklep pokazywałby sumę, której nie da
  się kupić, np. 2 + 2 sztuki w dwóch magazynach przy zamówieniu 4.

**D4. Persystencja i migracja 30 mln stanów**
- *Rekomendacja:* nowa tabela `inventory_warehouse_stock (variant_id, warehouse_id, physical)` z PK
  `(variant_id, warehouse_id)` i `warehouse_id` (null) w ruchu historii.
- Migracja zakłada magazyn „Magazyn główny” (stały UUID, kod `GLOWNY`, priorytet 1). Kopiuje do niego każdy stan
  z `physical > 0`: ok. 28 mln wierszy, ok. 3,7 GB.
- Wdrożenie idzie przy zamkniętym sklepie i bez pracy w panelu (G2). Krok `app:backfill` po rolloucie wyrównuje
  różnicę, którą stara wersja mogła zostawić w trakcie rolloutu.
- Odtworzenie danych serwera z generatorem 100 magazynów to osobna operacja za zgodą (D7).
- *Odrzucone:* odtworzenie danych zamiast migracji. To godziny generowania, a wymagałoby zgody i zamkniętego sklepu
  przy każdym wdrożeniu.

**D5. Dostępność w API i sklepie**
- *Rekomendacja:* sklep i API sklepu bez zmian. Oferta, koszyk i indeks czytają sumy (`GetStockLevels`). Liczba sztuk
  ani magazyny nie są zwracane.
- Panel: lista stanów pokazuje sumy jak dziś. Nowe okno „Magazyny” wariantu pokazuje stan fizyczny w każdym
  magazynie. Eksport CSV stanów zostaje przy sumach.
- *Odrzucone:* kolumny per magazyn na liście albo w CSV. Przy 100 magazynach są nieczytelne, a odczyt rośnie
  100-krotnie.

**D6. Magazyn przyjęcia zwrotu**
- *Rekomendacja:* pracownik wybiera magazyn w oknie przyjęcia zwrotu, domyślnie pierwszy według priorytetu.
  `return-restock` dostaje wymagane `warehouseId`, a port `ReturnedStock` przekazuje je do `ReceiveStock`.
- *Odrzucone:* automatycznie do magazynu, z którego wysłano. Zamówienia sprzed okna 90 dni generatora nie mają
  ruchów zatwierdzenia, więc potrzebna byłaby reguła awaryjna. Towar fizycznie wraca tam, gdzie przyjął go pracownik.

**D7. Dane demo**
- *Rekomendacja, generator:* 100 magazynów (`MAG-001`…`MAG-100`, nazwy miast, priorytety 1–100). Wariant ze stanem
  leży w 1 (60%), 2 (30%) albo 3 (10%) magazynach. Na profilu `server` to ok. 42 mln wierszy i ok. 5,6 GB.
- *Rekomendacja, seed (`make seed`):* 3 magazyny, kilka produktów w dwóch.
- Generowanie na worf.pl tylko po osobnej zgodzie (`make -C infra/k8s generate`).
- *Odrzucone:* każdy wariant we wszystkich 100 magazynach. To ok. 3 mld wierszy i nie mieści się na serwerze.

## Model domenowy (rekomendacje D1–D3)

### Agregat `Warehouse`

- **Pola:**
  - `WarehouseId` (UUID v7);
  - `WarehouseCode`: 1–20 znaków `[A-Z0-9-]` po zamianie na wielkie litery, unikalny;
  - `WarehouseName`: reguła tekstu `App\Shared\Domain\Text`, jednowierszowa, 1–100 znaków po przycięciu;
  - `priority`: liczba całkowita 1–10 000, niekoniecznie unikalna;
  - `version`.
- **Operacje:** `create(code, name, priority)`, `rename(name)`, `reprioritize(priority)`. Edycja z widoku sprawdza
  wersję (409).
- **Kod jest niezmienny:** identyfikuje magazyn w rozmowie i w przyszłym CSV, a #684 nie potrzebuje jego zmiany.

### Agregat `StockItem` (per wariant)

- **Pola:** `physical` (suma), `reserved`, `version`, mapa `WarehouseId → physical` wczytana pod blokadą wariantu,
  niezapisane ruchy.
- **Niezmienniki:**
  - `physical` magazynu `≥ 0`;
  - `physical` = suma magazynów;
  - `0 ≤ reserved ≤ physical ≤ 1 000 000` (dzisiejszy limit wariantu).
- **Strażnik:** `reconstitute` porównuje zapisaną sumę z sumą wczytanych wierszy magazynów. Przy różnicy rzuca
  `StockInvariantViolation`, czyli 500 i zdarzenie w Sentry. Nigdy nie „leczy” po cichu (S1).
- **Operacje:**

| Operacja | Działanie | Błąd |
|---|---|---|
| `receive(warehouseId, quantity, receiptKey, note, origin)` | Jak dziś, w jednym magazynie. | |
| `correct(warehouseId, counted, reason, note, origin): bool` | Ustawia `physical` magazynu na `counted`. | Nowa suma poniżej `reserved`: `CorrectionBelowReserved` (409, „Stan fizyczny we wszystkich magazynach nie może być niższy niż zarezerwowany (N szt.).”). |
| `reserve`, `release` | Bez zmian, na poziomie wariantu. Ruch bez magazynu. | |
| `commit(quantity, key, warehousesByPriority)` | `reserved −= quantity`. Sztuki schodzą z kolejnych magazynów listy: `min(physical magazynu, pozostało)`. Lista to magazyny z wierszem stanu wariantu w kolejności `(priority, code)`, czytane tym samym zapytaniem co wiersze. | Zawsze się udaje, bo `reserved ≤ Σ physical`. |

- **Ruchy historii:** każda zmiana fizyczna w magazynie dopisuje jeden `StockMovement` z `warehouseId`, więc
  zatwierdzenie podzielone na dwa magazyny daje dwa ruchy. `reservation` i `release` mają `warehouseId = null`.
- `physicalAfter` i `reservedAfter` ruchu to jak dziś sumy wariantu, więc `physical` = suma `physical_delta`
  historii zostaje prawdą. Stan magazynu pokazuje okno „Magazyny” (S5).
- `StockLevelChanged` bez zmian: liczony z sum, więc korekty przesuwające sztuki bez zmiany sumy nie publikują nic.

## Wymagania

Każde wymaganie ma test albo sprawdzenie. Nazwy testów są robocze.

### Magazyny

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| M1 | `GET /api/v1/admin/warehouses` zwraca wszystkie magazyny `{warehouseId, code, name, priority, version}` posortowane po `(priority, code)`, bez stronicowania (limit M3). Dostęp ma każdy pracownik z rolą personelu; bez roli 403, token `shop` 401. | `WarehousesEndpointTest` |
| M2 | `POST /api/v1/admin/warehouses {code, name, priority}` (`admin`, `warehouse`) daje 201. Błędy: kod zajęty, także inną wielkością liter, to 409 „Magazyn o tym kodzie już istnieje.”; zły kod, nazwa albo priorytet to 422 z polem; `support` i `marketing` dostają 403. Równoległe założenie tego samego kodu daje jedno 201, reszta to 409 (unikalny indeks `upper(code)`). | `WarehousesEndpointTest`, `InputContractTest`, `TextContractTest`, test współbieżności |
| M3 | Założenie 501. magazynu daje 422 „Osiągnięto limit 500 magazynów.”. Liczenie idzie pod blokadą doradczą, więc równoległe założenia nie przekroczą limitu. | test aplikacji |
| M4 | `PUT /api/v1/admin/warehouses/{id} {name, priority, version}` daje 200. Nieaktualna wersja to 409, nieznany magazyn 404. Kodu nie da się zmienić: `code` w treści daje 400, jak każdy nieznany klucz. | `WarehousesEndpointTest` |

### Stan per magazyn

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| S1 | Suma `physical` magazynów wariantu jest zawsze równa `physical` w `inventory_stock_item`: po każdej operacji, po seedzie, generatorze, `load.sh` i fiksturach testów. Różnicę wykrywa strażnik agregatu. | testy domeny; niezmiennik po każdej rundzie C1–C8; `demo-data:verify`; test strażnika |
| S2 | `POST …/variants/{variantId}/stock/receipts` i `…/stock/corrections` mają wymagane `warehouseId`. Nieznany magazyn: 422 przy `warehouseId`, „Magazyn nie istnieje.”. Odpowiedź: stan wariantu (sumy, jak dziś) i `warehouse {warehouseId, physical}`. | `ReceiveStockEndpointTest`, `CorrectStockEndpointTest` |
| S3 | Ponowione przyjęcie z tym samym kluczem i treścią w tym samym magazynie daje 200 bez zmiany. Ten sam klucz w innym magazynie daje 409, jak inna treść. | test handlera, C4 |
| S4 | Korekta, po której suma byłaby poniżej zarezerwowanego, daje 409. Korekta jednego magazynu do 0 przy wystarczającym stanie innych magazynów przechodzi. Wersja wariantu działa jak dziś (`expectedVersion`). | testy domeny i endpointu |
| S5 | `GET /api/v1/admin/variants/{variantId}/stock/warehouses` zwraca magazyny z wierszem stanu wariantu `{warehouseId, code, name, physical}` po `(priority, code)`. Nieznany wariant: 404. Wariant bez stanu: pusta lista. | `VariantWarehouseStockEndpointTest` |
| S6 | Historia (`…/stock-history`) ma przy każdym wpisie `warehouse {warehouseId, code, name} \| null`. `null` mają rezerwacje, zwolnienia i ruchy sprzed migracji. | `StockHistoryEndpointTest`, test migracji |
| S7 | Usunięcie wariantu (`SyncStockRecords`) usuwa jego wiersze magazynów z `physical = 0` razem z pustym rekordem sumy. Wiersz magazynu ze stanem blokuje usunięcie jak dziś (fakty z sum). | `SyncStockRecordsTest` |

### Zatwierdzenie (D3)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| R1 | Zatwierdzenie zdejmuje sztuki z magazynów w kolejności `(priority, code)`, z podziałem. Przykład: A (prio 1) = 2, B (prio 2) = 5, zatwierdzenie 4 daje A = 0, B = 3. | test domeny |
| R2 | Rezerwacja, zwolnienie, idempotencja rezerwacji i `InsufficientStock` działają jak dziś (dostępne = suma). | istniejące testy rezerwacji |
| R3 | Kolejność blokad bez zmian: wiersze sum rosnąco po `variant_id`. Wiersze magazynów zmienia tylko transakcja, która trzyma blokadę wariantu, więc nie ma nowej blokady ani zakleszczeń. | C2, C8 |
| R4 | Kod Ordering (port, `PlaceOrder`, `ExpireUnpaidOrder`, komendy pracownika) się nie zmienia. Zmieniają się tylko fikstury stanów używane w jego testach. | testy Ordering przechodzą |

### Zwrot (D6)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| Z1 | `POST /api/v1/admin/orders/{id}/return-restock` ma wymagane `warehouseId`. Nieznany magazyn daje 422 przy `warehouseId`, zanim powstanie jakiekolwiek przyjęcie (adapter pyta Inventory `GetWarehouse`, jak dziś `GetVariant`). Przyjęcia trafiają do wybranego magazynu, z kluczami `return:<orderId>:<variantId>`. | `RestockReturnEndpointTest`, test adaptera |

### Migracja i wdrożenie (D4)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| G1 | Po migracji jest jeden magazyn „Magazyn główny” (`GLOWNY`, priorytet 1, stały UUID). Każdy rekord stanu z `physical > 0` ma w nim wiersz z tą samą liczbą. Rekordy z `physical = 0` nie dostają wiersza, bo brak wiersza oznacza 0. Ruchy dostają kolumnę `warehouse_id` (null, bez przepisywania tabeli). | `WarehouseMigrationTest` na danych sprzed migracji |
| G2 | Migracja w jednej transakcji najpierw bierze `LOCK inventory_stock_item IN SHARE MODE`, potem kopiuje. Starsza wersja nie zmieni stanu w trakcie kopii, a zapisy czekają do `lock_timeout` i dostają 503. Wdrożenie idzie przy zamkniętym sklepie (`make -C infra/k8s close` i `open`, polecenie właściciela) i bez pracy w panelu. | przegląd migracji, test migracji |
| G3 | Krok `app:backfill` `inventory:warehouse-stock:reconcile` po rolloucie dopisuje do „Magazynu głównego” różnicę `physical − Σ magazynów` każdego wariantu, w którym stara wersja zmieniła stan w trakcie rolloutu. Krok jest idempotentny (drugi przebieg niczego nie zmienia) i raportuje liczbę wariantów. Różnicy ujemnej nie zapisuje: zgłasza ją i kończy się błędem. | test kroku |
| G4 | Czas migracji na danych `server` jest zmierzony lokalnie przed wdrożeniem (kopia 28 mln wierszy i budowa PK) i podany w opisie PR. Przed wdrożeniem wolne miejsce na worf.pl jest sprawdzone w Grafanie: zapas ≥ 10 GB na tabelę, indeks i WAL. | opis PR, kontrola przed wdrożeniem |

### Panel

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| P1 | Ekran „Magazyny” (`/warehouses`, menu Katalog obok „Stany magazynowe”): tabela z kodem, nazwą i priorytetem. „Dodaj magazyn” i „Edytuj” (okna) tylko dla `admin` i `warehouse`. Stany loading, empty i error; 375 px; standard list i okien panelu (skill `admin-patterns`). | Vitest widoku i okien, E2E |
| P2 | Okna „Przyjęcie” i „Korekta” (lista stanów i karta „Ceny i stany” produktu, wspólne `StockDialogs`) mają wymagany combobox „Magazyn” z szukaniem po kodzie i nazwie. Przy jednym magazynie jest on wybrany od razu. Korekta pokazuje stan wybranego magazynu. Toast zawiera kod magazynu. | Vitest okien |
| P3 | Wiersz wariantu ma akcję „Magazyny”, która otwiera okno ze stanem w każdym magazynie (S5). Historia ma kolumnę „Magazyn” („—” przy `null`). | Vitest |
| P4 | Okno przyjęcia zwrotu (#1212) ma wymagany combobox „Magazyn”, domyślnie pierwszy według priorytetu. | Vitest okna zwrotu |

### Dane demo (D7)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| X1 | `make seed` zakłada 3 magazyny. `fixtures/stock.yaml` przypisuje stan do magazynów (domyślnie główny), a co najmniej jeden produkt ma wariant w dwóch magazynach. Dzisiejsze warunki E2E stanów zostają. | testy seeda, E2E |
| X2 | Generator zakłada 100 magazynów. Wariant ze stanem trafia do 1, 2 albo 3 magazynów w proporcji 60/30/10, deterministycznie z ziarna. Bilans otwarcia każdego magazynu wariantu to przyjęcie `seed`. Zatwierdzenia w oknie 90 dni schodzą z pierwszego według priorytetu magazynu wariantu, a jego bilans otwarcia pokrywa wszystkie zatwierdzenia w oknie, więc podział jest taki, jaki dałaby reguła R1. | testy kroków generatora (`small`) |
| X3 | `demo-data:verify` sprawdza S1 i `physical ≥ 0` w magazynach. | test weryfikatora |
| X4 | `infra/k8s/scripts/load.sh` podnosi stan w „pierwszym” magazynie wariantu i w sumie jedną transakcją (S1 po pomiarze). `demo-data-lib.sh`, `DbalInventoryReset`, `TEST_TABLES` w `apps/api/Makefile` i `demo-data:analyze` (`AnalyzeCommand`) obejmują nowe tabele. | `test_load_script.py`, testy resetu i generatora |

### Bez zmian (pilnują istniejące testy)

- `GetStockLevels`, oferta produktów i koszyk;
- indeks wyszukiwania i `RefreshProductOnStockLevelChange`;
- `StockLevelChanged`;
- rezerwacja i jej tabele;
- lista stanów i jej filtr poziomu, kolejki pulpitu;
- eksport CSV stanów;
- API sklepu i sklep.

## Współbieżność

- **Blokada wariantu.** Każda operacja na stanie wariantu bierze jak dziś blokadę wiersza sumy (`lockMany`, rosnąco
  po `variant_id`).
- **Wiersze magazynów.** Operacja czyta je po uzyskaniu blokady, bez osobnej blokady, razem z kolejnością magazynów:
  `JOIN inventory_warehouse … ORDER BY variant_id, priority, code`. Zmienia je tylko transakcja trzymająca blokadę
  wariantu. W READ COMMITTED odczyt po blokadzie widzi zmiany poprzedniego posiadacza.
- **Wiersz nowego magazynu.** Przyjęcie i korekta w magazynie bez wiersza zakładają go
  `INSERT … ON CONFLICT DO NOTHING` pod blokadą wariantu.
- **Magazyny.** `Warehouse` zmienia się z widoku z wersją. Zmiana priorytetu w trakcie zatwierdzenia wpływa tylko na
  wybór magazynu, nie na poprawność.
- **Ograniczenia w bazie.** `CHECK (physical >= 0)` w `inventory_warehouse_stock`; dzisiejszy `CHECK` sumy zostaje.
  Równości sum (S1) baza nie pilnuje: pilnuje jej agregat ze strażnikiem przy odczycie, a sprawdzają testy
  i `demo-data:verify`. Wyzwalacz na gorącej ścieżce byłby drugim zapisem reguły i dodatkowym kosztem.
- **Nowe scenariusze** (C1–C6 zostają):

| ID | Scenariusz | Oczekiwany wynik |
|---|---|---|
| C7 | Korekty różnych magazynów tego samego wariantu (na wersji z widoku) równolegle z rezerwacjami. | Co najwyżej jedna korekta na wersję. Suma nigdy poniżej `reserved`. Pozostałe: `StockModifiedConcurrently` albo `CorrectionBelowReserved`. S1 po każdej rundzie. |
| C8 | Przyjęcia w różnych magazynach równolegle z zatwierdzeniami i zwolnieniami rezerwacji tego samego wariantu. | Brak zakleszczeń. S1 i `physical ≥ 0` w magazynach po każdej rundzie. `physical` = suma `physical_delta` historii. |

## Persystencja

- **`inventory_warehouse`:** `id uuid` PK, `code varchar(20)`, `name varchar(100)`, `priority int`, `version int`,
  `created_at`, `updated_at`; unikalny indeks `upper(code)`.
- **`inventory_warehouse_stock`:** `variant_id uuid`, `warehouse_id uuid` (FK do `inventory_warehouse`),
  `physical int`; PK `(variant_id, warehouse_id)`; `CHECK`.
- **`inventory_stock_movement`:** dochodzi `warehouse_id uuid` (null). Indeks historii bez zmian.
- **Zapis i odczyt** idą przez DBAL, jak reszta Inventory (jawny wyjątek w `apps/api/CLAUDE.md`). `Warehouse` też, z
  rekordem tylko jako definicją schematu, żeby moduł miał jeden sposób zapisu.
- **Fikstury testów** (`StockFixture` i bezpośrednie `UPDATE` stanu w testach) zapisują wiersz magazynu razem z sumą
  jednym pomocnikiem, więc S1 obowiązuje też w testach.

### Rozmiar (eksperyment 2026-12-06)

- **Warunki:** PostgreSQL 18.7 (obraz projektu), 1 mln wierszy z dwoma losowymi UUID i dwiema kolumnami `int`. Zmierzony
  układ: wariant A z D3, czyli z `reserved`.
- **Wynik:** 65 MB tabela + 63 MB PK = **134 MB na 1 mln wierszy**. Wariant B (bez `reserved`) jest najwyżej taki sam.
- **`smallint` zamiast UUID magazynu:** 113 MB. Oszczędność 16% nie jest warta innego typu identyfikatora niż w całym
  projekcie.
- Wynik rośnie liniowo z liczbą wierszy:

| Dane | Wiersze magazynów | Rozmiar |
|---|---|---|
| worf.pl po migracji (ok. 92% z 30 mln wariantów ma stan, `StockLoader::EMPTY_PERCENT` = 8) | ok. 28 mln | ok. 3,7 GB |
| generator `server` z D7 (średnio 1,5 magazynu na wariant ze stanem) | ok. 42 mln | ok. 5,6 GB |

Do sprawdzenia (G4): czas migracji na danych `server`. Pomiar lokalny na kopii stosu `perf-server`, po uzgodnieniu okna
z innymi sesjami. Host obciążony innymi stosami daje tylko wynik porównawczy.

### Gorące ścieżki

- **Odczyty sklepu** (`GetStockLevels`, oferta, indeks) i rezerwacja w `PlaceOrder`: bez zmian, te same zapytania.
- **Zatwierdzenie (wysyłka), przyjęcie i korekta:** o jedno zapytanie więcej (wiersze magazynów wariantów po PK
  z kolejnością) i o `UPDATE` na każdy zmieniony magazyn.
- **Sprawdzenie:** `EXPLAIN` odczytu wierszy magazynów na 42 mln wierszy (Index Scan po PK).

## Zmiany kontraktu i wołający

Zmiana dodaje wymagane pole do żądań API panelu, więc w tym samym zadaniu zmieniają się wołający spoza klientów:
- `load/shop.js`, `load/writes.js`, `load/README.md`;
- `e2e/tests/product-data.spec.ts`;
- okna stanów w `apps/admin/src/inventory`;
- okno zwrotu zamówienia.

Eksport OpenAPI i klienci TS (`make -C apps/api openapi`, `make api-client`) idą w tym samym commicie co zmiana API.

## Testy

- **Domena i aplikacja (TDD):** `Warehouse`; zatwierdzenie z podziałem (R1); korekta magazynu względem sumy
  zarezerwowanych (S4); strażnik sum; idempotencja przyjęcia w innym magazynie (S3).
- **Integracyjne:** repozytoria DBAL; C7–C8; migracja (G1); krok wyrównania (G3); `SyncStockRecords` (S7); seed (X1);
  kroki generatora i weryfikator (X2–X3).
- **Funkcjonalne:** endpointy M1–M4, S2, S5, S6, Z1 z przypadkami 400, 401, 403, 404, 409, 415 i 422.
- **Vitest panelu:** P1–P4.
- **E2E:** pracownik zakłada magazyn i przyjmuje w nim towar dla wariantu ze stanem 0, a sklep pokazuje „Dostępny”.
  Istniejące E2E stanów i zwrotu przechodzą z wyborem magazynu.

## Ryzyka

- **Popularny wariant** nadal szereguje operacje na jednym wierszu, tak jak dziś.
- **Zatwierdzenie podzielone na kilka magazynów** daje kilka ruchów historii.
- **Dane worf.pl po migracji** mają jeden magazyn. 100 magazynów pojawi się dopiero po odtworzeniu danych (D7, zgoda).
- **Wariant A z D3:** jeśli właściciel go wybierze, dochodzą przydziały w `Reservation`, zmiana PK
  `inventory_reservation_line` z migracją linii, blokada korekty magazynu z rezerwacjami i wymaganie, że kolejność
  zapisu linii rezerwacji idzie po `lockMany`. Specyfikacja i plan zmienią się wtedy przed implementacją.
