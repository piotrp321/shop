# WAREHOUSES: wiele magazynów w Inventory

Issue: #684. Punkt 5 „Zakresu po MVP” w `docs/vision.md`. Sumy stanu, rezerwacja, historia i ich odczyty:
`docs/features/inventory/spec.md`; ten dokument opisuje magazyny, stan w każdym z nich, plan pobrania i wysyłkę.

Decyzje D1–D7 przyjął właściciel 2026-12-06 (D3: wariant B), z uwagami: rezerwacja i zwolnienie bez dodatkowych
zapytań, jasne miejsce, w którym pracownik widzi magazyny wysyłki, przesunięcia poza zakresem, prostsza i bezpieczna
migracja, pomiar narzutu na rezerwację i zatwierdzenie na danych `server`.

Migracja (2026-12-07): właściciel zdecydował, że migracja zmienia tylko schemat, a dane demo są po wdrożeniu odtwarzane
generatorem (D4, zasada etapu demo w `docs/vision.md`).

Plan kompletacji (2026-12-07, wariant B): wysyłka niesie plan pobrania, który widział pracownik, a zatwierdzenie
zdejmuje sztuki dokładnie według niego albo odmawia (R6). Właściciel: bez dalszego komplikowania modelu kompletacji
i rezerwacji.

## Cel

Stan wariantu jest prowadzony w więcej niż jednym magazynie.

- Pracownik zakłada magazyny, przyjmuje i koryguje stan w wybranym magazynie i widzi, ile sztuk wariantu jest w którym.
- Rezerwacja zamówienia nie sprzedaje ponad stan wszystkich magazynów.
- Przed wysyłką pracownik widzi w zamówieniu, z których magazynów pobrać towar; przy wysyłce sztuki schodzą z tych
  magazynów według tej samej reguły.
- Sklep pokazuje dostępność jako sumę magazynów, tak jak dziś.
- Generator danych demo tworzy 100 magazynów ze stanami rozłożonymi między nie.

Poza zakresem (dopiero osobna potrzeba):
- lokalizacje w magazynie;
- dostawa i czas dostawy zależne od magazynu;
- dostępność per magazyn w sklepie;
- filtr listy stanów i kolejek pulpitu po magazynie;
- usuwanie i wyłączanie magazynu;

## Kontekst w kodzie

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
  - pomiar (`infra/k8s/scripts/load.sh`, `UPDATE` sumy i wiersza magazynu, X4);
  - fikstury testów: `tests/Integration/Inventory/StockFixture.php` (używa jej ok. 40 plików, także testy Ordering
    i Cart) i `UPDATE inventory_stock_item` w testach Cart i `WriteProductEndpointsTest`.
- **Rezerwacja.** `inventory_reservation_line` ma PK `(reservation_key, variant_id)`, bez magazynu. Port Ordering
  (`ReserveStock`, `ReleaseReservation`) przekazuje tylko wariant i ilość, `CommitReservation` także plan pobrania
  (R6). Przejścia rezerwacji
  blokują najpierw wiersz rezerwacji, potem stany (`ReservationTransitionHandler`).
- **Przyjęcie zwrotu na stan (#1212).** Działa przez `ReceiveStock::byStaff` z magazynem (Z1) i kluczem `return:<returnId>:<variantId>`
  (`CommandBusReturnedStock`; `docs/features/order-management/spec.md`, P4).
- **Przyjęcie przez API panelu** wołają też `load/shop.js`, `load/writes.js` i `e2e/tests/product-data.spec.ts`.

## Decyzje (przyjęte 2026-12-06)

**D1. Agregat stanu**
- *Rekomendacja:* `StockItem` zostaje agregatem i jednostką blokady per wariant. Ilości fizyczne per magazyn są jego
  częścią. Wiersz `inventory_stock_item` trzyma sumy, zapisywane w tej samej transakcji.
- *Uzasadnienie:* niezmiennik „bez sprzedaży ponad stan” i dostępność są per wariant. Odczyty (Cart, indeks, panel,
  kolejki, CSV, zdarzenie) zostają bez zmian.
- *Odrzucone:* agregat per (wariant, magazyn) bez sum. Każdy odczyt liczyłby `SUM … GROUP BY`, a indeksów częściowych
  poziomów nie da się wyrazić na sumie. Kolejki i filtr poziomu potrzebowałyby nowego modelu odczytu.

**D2. Magazyn jako byt i granica modułu**
- *Rekomendacja:* nowy agregat `Warehouse` w module Inventory, bez nowego modułu. Pola: `WarehouseId`, kod (unikalny
  bez względu na wielkość liter, niezmienny), nazwa, priorytet, opcjonalne dane adresowe i kontaktowe (D8), wersja.
- Magazynu nie da się usunąć ani wyłączyć. Limit: 500 magazynów.
- Zakładają i edytują pracownicy z uprawnieniem `inventory.warehouses.manage`. Listę widzi każdy z `inventory.stock.view`.
- *Odrzucone:* osobny moduł. Magazyn nie ma innych konsumentów niż stany.

**D3. Gdzie jest rezerwacja i kiedy wybierany jest magazyn**
- *Rekomendacja (wariant B):* rezerwacja zostaje per wariant, jak dziś. Magazyny trzymają tylko stan fizyczny.
  Magazyny wybiera wysyłka: plan pobrania dzieli sztuki między magazyny w kolejności `(priority, code)`, z podziałem
  (R5), a zatwierdzenie zdejmuje je dokładnie według planu (R6).
  - Niezmiennik: `0 ≤ reserved ≤ Σ physical`, `physical` magazynu `≥ 0`.
  - Rezerwacja udaje się dokładnie wtedy, gdy sklep pokazuje dostępność.
  - Korekta w dowolnym magazynie jest możliwa, dopóki suma nie spada poniżej zarezerwowanych.
  - Rezerwacja, jej tabela i przejścia pozostają bez zmian; port Ordering zmienia tylko zatwierdzenie (plan, R6).
  - Rezerwacja i zwolnienie nie czytają wierszy magazynów: te same zapytania co dziś (S8).
  - Pracownik widzi plan pobrania w szczegółach zamówienia przed wysyłką (R5) i wysyła z nim zamówienie; zatwierdzenie
    zdejmuje sztuki według tego planu (R6).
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

**D4. Persystencja i migracja**
- *Decyzja:* nowa tabela `inventory_warehouse_stock (variant_id, warehouse_id, physical)` z PK
  `(variant_id, warehouse_id)` i `warehouse_id` (null) w ruchu historii.
- Migracja zmienia tylko schemat i zakłada „Magazyn główny” (stały UUID, kod `GLOWNY`, priorytet 1), na który wskazują
  seed i testy. Istniejących stanów nie kopiuje i nie ma kroku, który by je naprawiał.
- Po wdrożeniu dane demo są odtwarzane: generator od razu zapisuje stany w wielu magazynach (D7, X2), `make seed`
  w trzech (X1). Odtworzenie na serwerze to osobna operacja za zgodą.
- *Odrzucone:* kopia stanów do magazynu głównego z krokiem wyrównania po rolloucie. Etap demo pozwala odtworzyć dane
  (`docs/vision.md`), a kopia i wyrównanie były kodem utrzymywanym tylko dla jednego wdrożenia.

**D5. Dostępność w API i sklepie**
- *Rekomendacja:* sklep i API sklepu bez zmian. Oferta, koszyk i indeks czytają sumy (`GetStockLevels`). Liczba sztuk
  ani magazyny nie są zwracane.
- Panel: lista stanów pokazuje sumy jak dziś. Nowe okno „Magazyny” wariantu pokazuje stan fizyczny w każdym
  magazynie. Eksport CSV stanów ma wiersz na SKU i magazyn w formacie importu stanów (decyzja właściciela
  2026-12-09, `csv-transfer/spec.md`), więc plik wraca do importu; liczba wierszy rośnie z liczbą magazynów.
- *Odrzucone:* kolumny per magazyn na liście albo w CSV. Przy 100 magazynach są nieczytelne.

**D6. Magazyn przyjęcia zwrotu**
- *Rekomendacja:* pracownik wybiera magazyn w oknie przyjęcia zwrotu, domyślnie pierwszy według priorytetu.
  `return-restock` dostaje wymagane `warehouseId`, a port `ReturnedStock` przekazuje je do `ReceiveStock`.
- *Odrzucone:* automatycznie do magazynu, z którego wysłano. Zamówienia sprzed okna 90 dni generatora nie mają
  ruchów zatwierdzenia, więc potrzebna byłaby reguła awaryjna. Towar fizycznie wraca tam, gdzie przyjął go pracownik.

**D7. Dane demo**
- *Rekomendacja, generator:* 100 magazynów (`MAG-001`…`MAG-100`, nazwy miast, priorytety 1–100). Wariant ze stanem
  leży w 1 (60%), 2 (30%) albo 3 (10%) magazynach. Na profilu `server` to ok. 42 mln wierszy i ok. 6,2 GB z indeksami; przyrost szczytu dysku generatora
  od magazynów to ok. 18,4 GB (`docs/features/demo-data/spec.md`, „Przyrost od magazynów”).
- *Rekomendacja, seed (`make seed`):* 3 magazyny, kilka produktów w dwóch.
- Generowanie na worf.pl tylko po osobnej zgodzie (`make -C infra/k8s generate`).
- *Odrzucone:* każdy wariant we wszystkich 100 magazynach. To ok. 3 mld wierszy i nie mieści się na serwerze.

**D8. Adres i kontakt magazynu**
- Magazyn ma opcjonalne: ulicę z numerem, kod pocztowy, miejscowość, osobę kontaktową, e-mail i telefon (limity w
  `WarehouseContact`). Wszystkie są nullable w bazie; seed (`fixtures/stock.yaml`) podaje je dla Krakowa i Gdańska,
  generator dla swoich 100 magazynów nie (null). Eksport CSV magazynów ma te kolumny.

## Model domenowy (rekomendacje D1–D3)

### Agregat `Warehouse`

- **Pola:**
  - `WarehouseId` (UUID v7);
  - `WarehouseCode`: 1–20 znaków `[A-Z0-9-]` po zamianie na wielkie litery, unikalny;
  - `WarehouseName`: reguła tekstu `App\Shared\Domain\Text`, jednowierszowa, 1–100 znaków po przycięciu;
  - `priority`: liczba całkowita 1–10 000, niekoniecznie unikalna;
  - `WarehouseContact`: sześć opcjonalnych pól adresu i kontaktu (D8), każde tekst według reguły `Text` albo brak:
    ulica z numerem (do 200 znaków), kod pocztowy (do 20), miejscowość (do 100), osoba kontaktowa (do 100), e-mail
    (do 254, poprawny adres bez IDN, wielkość liter zachowana) i telefon (do 30: cyfry, spacje, `+`, `-`, nawiasy).
    Tekst pusty albo złożony z białych znaków to brak (null). Kod pocztowy nie ma formatu, bo magazyn może stać poza
    Polską;
  - `version`.
- **Operacje:** `create(code, name, priority, contact)`, `change(name, priority, contact)` (zwraca, czy coś się zmieniło;
  zmiana niczego nie podnosi wersji). Edycja z widoku sprawdza wersję (409).
- **Kod jest niezmienny:** identyfikuje magazyn w rozmowie i w przyszłym CSV, a #684 nie potrzebuje jego zmiany.

### Agregat `StockItem` (per wariant)

- **Pola:** `physical` (suma), `reserved`, `version`, niezapisane ruchy i, tylko gdy operacja zmienia stan fizyczny,
  lista stanów magazynów wariantu w kolejności `(priority, code)`.
- **Dwa odczyty pod blokadą wariantu:**
  - `lockMany(ids)`: same sumy, jak dziś. Używają go rezerwacja i zwolnienie, więc ich zapytania się nie zmieniają (S8).
  - `lockManyWithWarehouses(ids)`: ta sama blokada sum i jedno zapytanie więcej o wiersze magazynów. Używają go
    przyjęcie, korekta i zatwierdzenie.
  - `receive`, `correct` i `commit` na agregacie bez wczytanych magazynów to błąd programisty (`LogicException`).
- **Niezmienniki:**
  - `physical` magazynu `≥ 0`;
  - `physical` = suma magazynów;
  - `0 ≤ reserved ≤ physical ≤ 1 000 000` (dzisiejszy limit wariantu).
- **Strażnik:** odczyt z magazynami porównuje zapisaną sumę z sumą wierszy magazynów. Przy różnicy rzuca
  `StockInvariantViolation`, czyli 500 i zdarzenie w Sentry, i nic nie zapisuje. Nigdy nie „leczy” po cichu (S1).
  Rezerwacja i zwolnienie strażnika nie uruchamiają, bo nie zmieniają stanu fizycznego, więc nie mogą naruszyć S1;
  różnicę zostawioną przez inny zapis wykryje najbliższe przyjęcie, korekta albo zatwierdzenie wariantu.
- **Operacje:**

| Operacja | Działanie | Błąd |
|---|---|---|
| `receive(warehouseId, quantity, receiptKey, note, origin)` | Jak dziś, w jednym magazynie. | |
| `correct(warehouseId, counted, reason, note, origin): bool` | Ustawia `physical` magazynu na `counted`. | Nowa suma poniżej `reserved`: `CorrectionBelowReserved` (409, „Stan fizyczny we wszystkich magazynach nie może być niższy niż zarezerwowany (N szt.).”). |
| `reserve`, `release` | Bez zmian, na poziomie wariantu. Ruch bez magazynu. | |
| `commit(quantity, key, plan)` | `reserved −= quantity`. Sztuki schodzą z magazynów dokładnie według planu (`list<WarehouseStock>`, R6), który panel dostał z planu pobrania R5 (reguła `WarehouseAllocation`). | Plan, którego suma nie równa się `quantity` albo który bierze z magazynu więcej, niż on ma: `PickingPlanChanged` (409, R6). |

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
| M1 | `GET /api/v1/admin/warehouses` zwraca wszystkie magazyny `{warehouseId, code, name, priority, street, postalCode, city, contactPerson, email, phone, version}` (sześć pól adresu i kontaktu to tekst albo null) posortowane po `(priority, code)`, bez stronicowania (limit M3). Dostęp ma każdy pracownik z rolą personelu; bez roli 403, token `shop` 401. | `WarehousesEndpointTest` |
| M2 | `POST /api/v1/admin/warehouses {code, name, priority, street, postalCode, city, contactPerson, email, phone}` (uprawnienie `inventory.warehouses.manage`) daje 201; sześć ostatnich kluczy jest wymaganych, ale może mieć wartość null (brak klucza to 422). Błędy: kod zajęty, także inną wielkością liter, to 409 „Magazyn o tym kodzie już istnieje.”; zły kod, nazwa, priorytet, za długi albo ze znakiem sterującym tekst adresu, zły e-mail albo telefon to 422 z polem; pracownik bez tego uprawnienia dostaje 403. Równoległe założenie tego samego kodu daje jedno 201, reszta to 409 (unikalny indeks `upper(code)`). | `WarehousesEndpointTest`, `InputContractTest`, `TextContractTest`, test współbieżności |
| M3 | Założenie 501. magazynu daje 422 „Osiągnięto limit 500 magazynów.”. Liczenie idzie pod blokadą doradczą, więc równoległe założenia nie przekroczą limitu. | test aplikacji |
| M4 | `PUT /api/v1/admin/warehouses/{id} {name, priority, street, postalCode, city, contactPerson, email, phone, version}` daje 200 (klucze adresu jak w M2; pusty tekst czyści pole). Nieaktualna wersja to 409, nieznany magazyn 404. Kodu nie da się zmienić: `code` w treści jest pomijany, jak każdy nieznany klucz treści panelu. | `WarehousesEndpointTest` |

### Stan per magazyn

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| S1 | Suma `physical` magazynów wariantu jest zawsze równa `physical` w `inventory_stock_item`: po każdej operacji, po seedzie, generatorze, `load.sh` i fiksturach testów. Różnicę wykrywa strażnik agregatu. | testy domeny; niezmiennik po każdej rundzie C1–C8; `demo-data:verify`; test strażnika |
| S2 | `POST …/variants/{variantId}/stock/receipts` i `…/stock/corrections` mają wymagane `warehouseId`. Nieznany magazyn: 422 przy `warehouseId`, „Magazyn nie istnieje.”. Odpowiedź: stan wariantu (sumy, jak dziś) i `warehouse {warehouseId, physical}`. | `ReceiveStockEndpointTest`, `CorrectStockEndpointTest` |
| S3 | Ponowione przyjęcie z tym samym kluczem i treścią w tym samym magazynie daje 200 bez zmiany. Ten sam klucz w innym magazynie daje 409, jak inna treść. | test handlera, C4 |
| S4 | Korekta, po której suma byłaby poniżej zarezerwowanego, daje 409. Korekta jednego magazynu do 0 przy wystarczającym stanie innych magazynów przechodzi. Wersja wariantu działa jak dziś (`expectedVersion`). | testy domeny i endpointu |
| S5 | `GET /api/v1/admin/variants/{variantId}/stock/warehouses` zwraca magazyny z wierszem stanu wariantu `{warehouseId, code, name, physical}` po `(priority, code)`. Nieznany wariant: 404. Wariant bez stanu: pusta lista. | `VariantWarehouseStockEndpointTest` |
| S6 | Historia (`…/stock-history`) ma przy każdym wpisie `warehouse {warehouseId, code, name} \| null`. `null` mają rezerwacje i zwolnienia. | `StockHistoryEndpointTest` |
| S8 | Rezerwacja (`ReserveStock`) i zwolnienie (`ReleaseReservation`) wysyłają do bazy dokładnie te same instrukcje co przed zmianą: nie czytają ani nie piszą wierszy magazynów. | test listy zapytań obu handlerów (`RecordingConnection`) |
| S7 | Usunięcie wariantu (`SyncStockRecords`) usuwa jego wiersze magazynów z `physical = 0` razem z pustym rekordem sumy. Wiersz magazynu ze stanem blokuje usunięcie jak dziś (fakty z sum). | `StockRecordsOfProductsTest` |

### Zatwierdzenie (D3)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| R1 | Plan pobrania (R5) dzieli sztuki między magazyny w kolejności `(priority, code)`, z podziałem. Przykład: A (prio 1) = 2, B (prio 2) = 5, plan 4 sztuk to A = 2, B = 2, a wysyłka z nim daje A = 0, B = 3. | test reguły `WarehouseAllocation` |
| R2 | Rezerwacja, zwolnienie, idempotencja rezerwacji i `InsufficientStock` działają jak dziś (dostępne = suma). | istniejące testy rezerwacji |
| R3 | Kolejność blokad bez zmian: wiersze sum rosnąco po `variant_id`. Wiersze magazynów zmienia tylko transakcja, która trzyma blokadę wariantu, więc nie ma nowej blokady ani zakleszczeń. | C2, C8 |
| R5 | `GET /api/v1/admin/reservations/{reservationKey}/picking-plan` zwraca dla aktywnej rezerwacji (klucz rezerwacji zamówienia to jego id) plan pobrania: przy każdej linii `{variantId, quantity, warehouses: [{warehouseId, code, name, quantity}]}`, policzony regułą R1 (`WarehouseAllocation`) z bieżących stanów magazynów, bez blokady. Rezerwacja zwolniona, zatwierdzona albo nieznana: 404. Dostęp: uprawnienie `inventory.stock.view`. Plan nie odejmuje rezerwacji innych zamówień, więc dwa zamówienia mogą dostać ten sam magazyn; wysyłka sprawdza plan pod blokadą (R6). Faktyczny podział zapisuje historia wariantu (S6). | `PickingPlanEndpointTest`, test reguły |
| R6 | Wysyłka (`POST /api/v1/admin/orders/{id}/status-changes`, `transition: ship`) ma wymagany klucz `picking`: lista `{variantId, warehouseId, quantity}` z planu R5 (dla innych przejść `null`, jak `trackingNumber`). Zatwierdzenie pod blokadą wierszy stanów zdejmuje sztuki dokładnie według planu, z ruchem historii na każdy magazyn. Plan, który nie pokrywa dokładnie linii rezerwacji (inny zestaw wariantów albo inna suma sztuk wariantu) albo bierze z magazynu więcej, niż on ma (także magazyn bez stanu wariantu albo nieznany), daje 409 „Plan kompletacji się zmienił. Odśwież zamówienie.” i niczego nie zmienia. Zły kształt listy (brak pola, zły typ, ilość poniżej 1, powtórzona para wariant i magazyn) to 422 przy `picking`. Powtórzona wysyłka już wysłanego zamówienia odpowiada jak dziś (konflikt statusu). | `ChangeOrderStatusEndpointTest`, test domeny `StockItem::commit` |
| R4 | Kod Ordering (`PlaceOrder`, `ExpireUnpaidOrder`, port rezerwacji przy złożeniu i anulowaniu) się nie zmienia. Zmieniają się: wysyłka (R6: pole `picking`, port `StockReservations::commit` z planem), zwrot (Z1: `warehouseId`, port `ReturnedStock`) i fikstury stanów w testach. | testy Ordering przechodzą |

### Zwrot (D6)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| Z1 | `POST /api/v1/admin/orders/{id}/return-restock` ma wymagane `warehouseId`. Nieznany magazyn daje 422 przy `warehouseId`, zanim powstanie jakiekolwiek przyjęcie (adapter pyta Inventory `GetWarehouse`, jak o warianty `GetVariants`). Przyjęcia trafiają do wybranego magazynu, z kluczami `return:<returnId>:<variantId>`. | `RestockReturnEndpointTest`, test adaptera |

### Migracja i wdrożenie (D4)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| G1 | Migracja `Version20261206150000AddWarehouses` zakłada tabele magazynów i wierszy stanu, „Magazyn główny” (`GLOWNY`, priorytet 1, stały UUID) i kolumnę `warehouse_id` (null) w ruchach, bez przepisywania tabeli. Istniejących stanów nie przenosi. | testy na bazie po migracjach (`WarehousesEndpointTest`) |
| G2 | Po wdrożeniu dane są odtwarzane (`generate` na serwerze, `make seed` lokalnie). Do tego czasu warianty ze stanem sprzed migracji nie mają wierszy magazynów, więc ich przyjęcie, korekta i wysyłka dają 500 strażnika (S1), a rezerwacja i zwolnienie działają (S8). Mechanizmu naprawy starych danych nie ma. | opis wdrożenia w PR |
| G3 | `diskPeakGb` profili generatora obejmuje przyrost od magazynów (`server` +18,4 GB, razem z dokumentami zamówień 171 GB), więc `generate` odmawia startu przy wolnym miejscu (z tym, co zwalnia reset) poniżej 1,1 × `diskPeakGb` (`server` 188,1 GB). Przed odtworzeniem wolne miejsce na worf.pl jest sprawdzone w Grafanie. | `ProfilesTest`, kontrola przed odtworzeniem |

### Panel

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| P1 | Ekran „Magazyny” (`/warehouses`, pierwsza pozycja grupy „Magazyn”): tabela z kodem, nazwą i priorytetem. „Dodaj magazyn” i „Edytuj” (okna, z sześcioma opcjonalnymi polami adresu i kontaktu; błąd pola z API stoi przy polu) tylko dla `admin` i `warehouse`. Stany loading, empty i error; 375 px; standard list i okien panelu (skill `admin-patterns`). | Vitest widoku i okien, E2E |
| P2 | Okna „Przyjęcie” i „Korekta” (lista stanów i karta „Ceny i stany” produktu, wspólne `StockDialogs`) mają wymagany combobox „Magazyn” z szukaniem po kodzie i nazwie. Przy jednym magazynie jest on wybrany od razu. Korekta pokazuje stan wybranego magazynu. Toast zawiera kod magazynu. | Vitest okien |
| P3 | Wiersz wariantu ma akcję „Magazyny”, która otwiera okno ze stanem w każdym magazynie (S5). Historia ma kolumnę „Magazyn” („—” przy `null`). | Vitest |
| P5 | Szczegóły zamówienia z aktywną rezerwacją (opłacone, przed wysyłką) mają sekcję „Kompletacja” z planem pobrania R5: przy każdej pozycji magazyny i liczba sztuk. Stany loading i error; pozycja bez stanu w żadnym magazynie (nie powinna wystąpić) pokazuje „brak w magazynach”. Wysyłka wysyła plan widoczny w tej sekcji (R6); bez wczytanego planu przycisk wysyłki jest zablokowany. Odmowa 409 planu pokazuje komunikat i wczytuje zamówienie i plan od nowa. | Vitest widoku zamówienia |
| P4 | Okno przyjęcia zwrotu (#1212) ma wymagany combobox „Magazyn”, domyślnie pierwszy według priorytetu. | Vitest okna zwrotu |

### Dane demo (D7)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| X1 | `make seed` zakłada 3 magazyny. `fixtures/stock.yaml` przypisuje stan do magazynów (domyślnie główny), a co najmniej jeden produkt ma wariant w dwóch magazynach. Dzisiejsze warunki E2E stanów zostają. | testy seeda, E2E |
| X2 | Generator zakłada 100 magazynów `MAG-001`…`MAG-100` (nazwy miast, priorytety 1–100, stałe identyfikatory, więc drugi przebieg je zastaje; „Magazyn główny” zostaje pusty). Wariant ze stanem trafia do 1, 2 albo 3 magazynów w proporcji 60/30/10, deterministycznie z ziarna. Pierwszy według priorytetu dostaje resztę stanu, pozostałe równe części (część 0 pomija magazyn). Bilans otwarcia każdego magazynu wariantu to przyjęcie `seed` (`opening:<wariant>` w pierwszym, `opening:<wariant>:<kod>` w pozostałych). Zatwierdzenia w oknie 90 dni schodzą z pierwszego według priorytetu magazynu wariantu, a jego bilans otwarcia pokrywa wszystkie zatwierdzenia w oknie, więc podział jest taki, jaki dałaby reguła R1. | testy kroków generatora (`small`): każdy magazyn wariantu ma sumę swoich ruchów, udziały 60/30/10 ±4 pkt |
| X3 | `demo-data:verify` sprawdza S1; `physical ≥ 0` w magazynach trzyma ograniczenie CHECK tabeli. | test weryfikatora |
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
- **Wynik:** 65 MB tabela + 63 MB PK = **134 MB na 1 mln wierszy**. Wariant B (bez `reserved`) jest najwyżej taki sam;
  z indeksem `warehouse_id` 147 MB (pomiar 2026-12-07, `docs/features/demo-data/spec.md`, „Przyrost od magazynów”).
- **`smallint` zamiast UUID magazynu:** 113 MB. Oszczędność 16% nie jest warta innego typu identyfikatora niż w całym
  projekcie.
- Wynik rośnie liniowo z liczbą wierszy:

| Dane | Wiersze magazynów | Rozmiar |
|---|---|---|
| generator `server` z D7 (średnio 1,5 magazynu na wariant ze stanem) | ok. 42 mln | ok. 6,2 GB |

### Pomiary

**Narzut na rezerwację i zatwierdzenie, 2026-12-06.** Rezerwacja i zwolnienie wykonują te same instrukcje co przed
zmianą (S8, test listy zapytań), więc nie mają narzutu z konstrukcji. Zatwierdzenie robi jedno zapytanie więcej na
całe zatwierdzenie (wiersze magazynów jego wariantów, jeden indeks PK) i jeden zapis na każdy zmieniony magazyn.

Pomiar na lokalnym stosie `perf-server` (profil `server`, 30 mln rekordów stanu), w jednej transakcji wycofanej na
końcu. Najpierw wiersze magazynów: każdy wariant ze stanem w jednym magazynie, 27,76 mln wierszy. Potem 3000 losowych wariantów ze stanem, rozgrzanych w buforach. Pętla PL/pgSQL wykonuje część
zatwierdzenia dotyczącą stanu, bez podróży do klienta, w 10 przebiegach. „Przed”: blokada wiersza sumy, `UPDATE`
i wpis historii. „Po”: dodatkowo odczyt wierszy magazynów i zapis wiersza magazynu. Kolejność wariantów zmienia się
na przemian.

| Wariant | Mediana na wariant | Rozrzut przebiegów |
|---|---|---|
| przed | 31 µs | 26–33 µs |
| po | 47 µs | 42–57 µs |

Narzut wynosi ok. 16 µs czasu bazy na wariant zatwierdzenia. `EXPLAIN (ANALYZE)` odczytu wierszy magazynów dla
3 wariantów pokazuje `Index Scan` po PK, 0,17 ms na zimnych stronach. W aplikacji dochodzą dwie podróże do bazy na
zatwierdzenie z jednym magazynem: odczyt i zapis. Lokalnie to ułamek milisekundy przy kilku milisekundach całego
żądania zmiany statusu zamówienia.

Host był obciążony innymi stosami (średnie obciążenie 5–7), więc wynik jest porównawczy: rząd wielkości narzutu, nie
budżet. Zatwierdzenie nie jest gorącą ścieżką sklepu: wykonuje je pracownik przy wysyłce.

**Odczyty wierszy magazynów przy 3 magazynach na wariant, 2026-12-07.** Ten sam stos `perf-server`, w transakcji
wycofanej na końcu: schemat migracji, 101 magazynów i najgorszy przypadek generatora, czyli każdy wariant ze stanem
w 3 magazynach (83,28 mln wierszy), potem `ANALYZE` i 10 losowych wariantów ze stanem. `EXPLAIN (ANALYZE, BUFFERS)`:

| Odczyt | Plan | Czas |
|---|---|---|
| wiersze magazynów 10 wariantów (zatwierdzenie pod blokadą i plan pobrania R5) | `Index Scan` po PK `inventory_warehouse_stock`, 10 wyszukiwań, 30 wierszy | 1,0 ms (35 stron z dysku) |
| magazyny jednego wariantu (S5) | `Index Scan` po PK, 3 wiersze | 0,02 ms |
| strona historii z magazynem (S6) | `Index Scan` indeksu ruchów wariantu, złączenie ze 101 magazynami | 0,3 ms |

Żaden odczyt nie skanuje tabeli wierszy magazynów, a koszt rośnie z liczbą wierszy wariantu (najwyżej 3 w danych demo),
nie z rozmiarem tabeli. Wynik porównawczy (obciążony host).

### Gorące ścieżki

- **Odczyty sklepu** (`GetStockLevels`, oferta, indeks), rezerwacja w `PlaceOrder` i zwolnienie (anulowanie,
  wygaśnięcie): bez zmian, te same zapytania (S8).
- **Zatwierdzenie (wysyłka), przyjęcie i korekta:** o jedno zapytanie więcej (wiersze magazynów wariantów po PK
  z kolejnością) i o jeden zapis na każdy zmieniony magazyn (`INSERT … ON CONFLICT DO UPDATE`).
- Wiersz magazynu, w którym stan spadł do 0, zostaje (okno „Magazyny” pokazuje 0); brak wiersza też oznacza 0.
- **Sprawdzenie:** pomiar narzutu („Pomiary”) i `EXPLAIN` odczytu wierszy magazynów na danych `server`.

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
- **Integracyjne:** repozytoria DBAL; C7–C8; `SyncStockRecords` (S7); seed (X1);
  kroki generatora i weryfikator (X2–X3).
- **Funkcjonalne:** endpointy M1–M4, S2, S5, S6, Z1 z przypadkami 400, 401, 403, 404, 409, 415 i 422.
- **Vitest panelu:** P1–P4.
- **E2E:** pracownik zakłada magazyn i przyjmuje w nim towar dla wariantu ze stanem 0, a sklep pokazuje „Dostępny”.
  Istniejące E2E stanów i zwrotu przechodzą z wyborem magazynu.

## Ryzyka

- **Popularny wariant** nadal szereguje operacje na jednym wierszu, tak jak dziś.
- **Zatwierdzenie podzielone na kilka magazynów** daje kilka ruchów historii.
- **Między wdrożeniem a odtworzeniem danych** stany worf.pl nie przyjmują zmian (G2); odtworzenie wymaga zgody.
