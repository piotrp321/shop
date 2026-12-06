# WAREHOUSES: wiele magazynów w Inventory

Issue: #684. Punkt 5 „Zakresu po MVP” w `docs/vision.md`. Obecny model stanów: `docs/features/inventory/spec.md`
(ta specyfikacja opisuje tylko to, co się zmienia; po wdrożeniu obie zostają scalone w `inventory/spec.md`).

> **Status: projekt, decyzje D1–D7 czekają na właściciela.** Wymagania niżej zakładają rekomendację każdej decyzji.
> Implementacja zaczyna się po odpowiedzi.

## Cel

Stan i rezerwacja wariantu są prowadzone w więcej niż jednym magazynie. Pracownik zakłada magazyny, przyjmuje
i koryguje stan w wybranym magazynie i widzi, ile sztuk wariantu jest w którym. Rezerwacja zamówienia sama wybiera
magazyny. Sklep pokazuje dostępność jako sumę wszystkich magazynów, tak jak dziś. Generator danych demo tworzy 100
magazynów ze stanami rozłożonymi między nie.

Poza zakresem: lokalizacje w magazynie, przesunięcia między magazynami (da się je zrobić korektą w dwóch magazynach),
dostawa i czas dostawy zależne od magazynu, dostępność per magazyn w sklepie, filtr listy stanów i kolejek pulpitu po
magazynie, usuwanie i wyłączanie magazynu, import CSV stanów (drugi etap #772: dostanie kolumnę magazynu, gdy powstanie).

## Stan obecny (sprawdzony w kodzie)

- Agregat `StockItem` per wariant (`inventory_stock_item`, PK `variant_id`): `physical`, `reserved`, `version`;
  blokada wiersza `lockMany` rosnąco po `variant_id` szereguje przyjęcie, korektę, rezerwację, zwolnienie
  i zatwierdzenie. Każdy wariant katalogu ma rekord (`SyncStockRecords`), ok. 30 mln na worf.pl (profil `server`).
- Z tego wiersza czytają: `GetStockLevels` (oferta produktów i koszyk w Cart, a przez ofertę indeks wyszukiwania:
  `QueryBusProductOfferFacts`), `QueryBusVariantStockFacts` (blokada usunięcia wariantu), lista stanów panelu
  i eksport CSV stanów (#772, `ExportStockController`), filtr poziomu i kolejki pulpitu (indeksy częściowe na
  `physical - reserved`), `StockLevelChanged` (unieważnienie cache i indeksu), generator danych demo
  (`DemoData/Orders/StockLoader`, `OrdersVerifier`) i pomiar (`infra/k8s/scripts/load.sh`: `UPDATE` stanu).
- Rezerwacja (`inventory_reservation_line`, PK `(reservation_key, variant_id)`) nie ma magazynu; port Ordering
  (`ReserveStock`, `ReleaseReservation`, `CommitReservation`) przekazuje tylko wariant i ilość.
- Przyjęcie zwrotu na stan (#1212) to `ReceiveStock::byStaff` z kluczem `return:<orderId>:<variantId>`
  (`CommandBusReturnedStock`, `docs/features/order-management/spec.md`, P4).
- Przyjęcie przez API panelu wołają też `load/shop.js`, `load/writes.js` i `e2e/tests/product-data.spec.ts`.

## Decyzje (czekają na właściciela)

| # | Decyzja | Rekomendacja | Odrzucona alternatywa |
|---|---|---|---|
| D1 | Agregat stanu | `StockItem` zostaje agregatem i jednostką blokady **per wariant**; ilości per magazyn są jego częścią (encja `WarehouseStock` wewnątrz agregatu). Wiersz `inventory_stock_item` trzyma sumy wszystkich magazynów, zapisywane w tej samej transakcji. Uzasadnienie: niezmiennik „bez sprzedaży ponad stan” i dostępność są per wariant, a wszystkie odczyty (Cart, indeks, panel, kolejki, CSV, zdarzenie) zostają bez zmian. | Agregat per (wariant, magazyn) bez sum: każdy odczyt liczyłby `SUM … GROUP BY`, indeksów częściowych poziomów nie da się wyrazić na sumie, więc kolejki pulpitu i filtr poziomu wymagałyby nowego modelu odczytu; rezerwacja i tak musiałaby zablokować wszystkie wiersze wariantu. |
| D2 | Magazyn jako byt i granica modułu | Nowy agregat `Warehouse` w module Inventory (bez nowego modułu): `WarehouseId` (UUID), kod (unikalny bez względu na wielkość liter, niezmienny), nazwa, priorytet, wersja. Bez usuwania i wyłączania; najwyżej 500 magazynów. Zakłada i edytuje `admin` i `warehouse` (istniejące `MANAGE_STOCK`), lista dla każdego pracownika. | Osobny moduł Warehouse: magazyn nie ma innych konsumentów niż stany, granica dodałaby porty bez korzyści. |
| D3 | Wybór magazynu przy rezerwacji | Automatyczny, zachłanny według priorytetu: linia bierze sztuki z magazynów w kolejności `(priority, code)` i **może się podzielić** między magazyny. Rezerwacja udaje się wtedy i tylko wtedy, gdy suma dostępnych ≥ ilość, czyli dokładnie wtedy, gdy sklep pokazuje dostępność. Port Ordering bez zmian. | Jeden magazyn na linię albo na zamówienie: sklep pokazywałby sumę, której nie da się kupić (fałszywe odmowy przy 2 + 2 sztukach w dwóch magazynach). Wybór „magazyn z największym stanem”: niedeterministyczny dla pracownika, bez przewagi. |
| D4 | Persystencja i migracja 30 mln stanów | Nowa tabela `inventory_warehouse_stock (variant_id, warehouse_id, physical, reserved)` z PK `(variant_id, warehouse_id)`; `warehouse_id` w linii rezerwacji (w PK) i w ruchu historii. Migracja zakłada magazyn „Magazyn główny” (stały UUID, kod `GLOWNY`, priorytet 1) i kopiuje do niego każdy niepusty stan (ok. 28 mln wierszy, ok. 3,7 GB) oraz wpisuje go w istniejące linie rezerwacji i ruchy (`ADD COLUMN … DEFAULT`, bez przepisywania tabel). Odtworzenie danych serwera z generatorem 100 magazynów to osobna operacja za zgodą (D7). | Odtworzenie danych zamiast migracji: godziny generowania, wymaga zgody i zamkniętego sklepu przy każdym wdrożeniu; migracja jest prosta i niezależna od profilu danych. |
| D5 | Dostępność w API i sklepie | Sklep i API sklepu bez zmian: oferta, koszyk i indeks czytają sumy (`GetStockLevels`), liczba sztuk ani magazyny nie są zwracane. Panel: lista stanów pokazuje sumy jak dziś, nowe okno „Magazyny” wariantu pokazuje stan w każdym magazynie; eksport CSV stanów zostaje przy sumach. | Kolumny per magazyn na liście albo w CSV: przy 100 magazynach nieczytelne, a lista i eksport musiałyby czytać 100× więcej wierszy. |
| D6 | Magazyn przyjęcia zwrotu | Pracownik wybiera magazyn w oknie przyjęcia zwrotu (domyślnie pierwszy według priorytetu); `return-restock` dostaje wymagane `warehouseId`, port `ReturnedStock` przekazuje je do `ReceiveStock`. | Automatycznie do magazynu, z którego wysłano linię: zamówienia sprzed okna 90 dni generatora nie mają rezerwacji, więc potrzebna byłaby druga reguła awaryjna, a towar fizycznie wraca tam, gdzie przyjął go pracownik. |
| D7 | Dane demo | Generator: 100 magazynów (`MAG-001`…`MAG-100`, nazwy miast, priorytety 1–100); wariant ze stanem leży w 1 (60%), 2 (30%) albo 3 (10%) magazynach, ok. 42 mln wierszy i ok. 5,6 GB na profilu `server`. Seed (`make seed`): 3 magazyny, kilka produktów w dwóch. Generowanie na worf.pl tylko po osobnej zgodzie (`make -C infra/k8s generate`). | Każdy wariant we wszystkich 100 magazynach: ok. 3 mld wierszy, nie mieści się na serwerze. |

## Model domenowy

### Agregat `Warehouse`

- `WarehouseId` (UUID v7), `WarehouseCode` (1–20 znaków `[A-Z0-9-]` po zamianie na wielkie litery; unikalny),
  `WarehouseName` (reguła tekstu `App\Shared\Domain\Text`, jednowierszowy, 1–100 znaków po przycięciu), `priority`
  (liczba całkowita 1–10 000, niekoniecznie unikalna), `version`.
- `create(code, name, priority)`, `rename(name)`, `reprioritize(priority)`; edycja z widoku sprawdza wersję (409).
- Kod jest niezmienny: identyfikuje magazyn w CSV i rozmowie z ludźmi, a zmiana nie jest potrzebna w #684.

### Agregat `StockItem` (per wariant, D1)

- Pola: `physical` i `reserved` (sumy), `version`, mapa `WarehouseId → WarehouseStock {physical, reserved}`
  wczytana pod blokadą wariantu, niezapisane ruchy.
- Niezmienniki: w każdym magazynie `0 ≤ reserved ≤ physical`; suma `physical` ≤ 1 000 000 (dzisiejszy limit wariantu);
  `physical` i `reserved` agregatu = sumy magazynów (liczone w agregacie, nie przez wywołującego).
- `receive(warehouseId, quantity, receiptKey, note, origin)`: jak dziś, w jednym magazynie.
- `correct(warehouseId, counted, reason, note, origin): bool`: `physical` magazynu = `counted`; poniżej
  `reserved` tego magazynu: `CorrectionBelowReserved` (409, liczba zarezerwowanych w magazynie).
- `reserve(quantity, reservationKey, warehousesByPriority): list<Allocation>` (D3): bierze `min(available magazynu,
  pozostało)` z kolejnych magazynów listy, aż zbierze `quantity`; zbyt mało w sumie: niedobór jak dziś (`available` =
  suma). Lista kolejności pochodzi z repozytorium magazynów (`(priority, code)`), magazyny bez wiersza stanu wariantu
  są pomijane.
- `release(allocations, key)` i `commit(allocations, key)`: dokładnie te magazyny i ilości, które zapisała
  rezerwacja (nie liczy podziału od nowa).
- Każda zmiana w magazynie dopisuje jeden `StockMovement` z `warehouseId`; linia rezerwacji podzielona na dwa
  magazyny daje dwa ruchy. `physicalAfter` i `reservedAfter` ruchu to stan **magazynu** po operacji.
- `StockLevelChanged` bez zmian: liczony z sum, więc ruch między magazynami bez zmiany sumy nie publikuje nic.

### Agregat `Reservation`

- Linie przechowują przydziały `{variantId, warehouseId, quantity}`. Linie żądane (`{variantId, quantity}`, limity
  jak dziś: 1–100 wariantów, ilość 1–1000) to suma przydziałów wariantu; porównanie idempotencji (`ReservationKeyReused`)
  porównuje linie żądane, więc ponowienie z tymi samymi liniami zwraca aktualny status niezależnie od podziału.
- `ReservationView` dla Ordering bez zmian (linie żądane).

## Wymagania

Każde wymaganie ma test albo sprawdzenie; nazwy testów są robocze.

### Magazyny

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| M1 | `GET /api/v1/admin/warehouses` zwraca wszystkie magazyny `{warehouseId, code, name, priority, version}` posortowane po `(priority, code)`, bez stronicowania (limit M3). Każdy pracownik z rolą personelu; bez roli 403, token `shop` 401. | `WarehousesEndpointTest` |
| M2 | `POST /api/v1/admin/warehouses {code, name, priority}` (admin, warehouse): 201; kod zajęty, także inną wielkością liter: 409 „Magazyn o tym kodzie już istnieje.”; zły kod, nazwa, priorytet: 422 z polem; `support`, `marketing`: 403. Równoległe założenie tego samego kodu: jedno 201, reszta 409 (unikalny indeks na `upper(code)`). | `WarehousesEndpointTest`, `InputContractTest`, `TextContractTest`, test współbieżności |
| M3 | Założenie 501. magazynu: 422 „Osiągnięto limit 500 magazynów.” (liczenie pod blokadą doradczą, żeby równoległe założenia nie przekroczyły limitu). | test aplikacji |
| M4 | `PUT /api/v1/admin/warehouses/{id} {name, priority, version}`: 200; nieaktualna wersja 409; nieznany 404; kodu nie da się zmienić (pole spoza treści: 400 jak inne nieznane klucze). | `WarehousesEndpointTest` |

### Stan per magazyn

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| S1 | Suma `physical` i `reserved` magazynów wariantu jest zawsze równa `inventory_stock_item` po każdej operacji (przyjęcie, korekta, rezerwacja, zwolnienie, zatwierdzenie, synchronizacja rekordów). | testy domeny; niezmiennik po każdej rundzie testów współbieżności; `demo-data:verify` |
| S2 | `POST …/variants/{variantId}/stock/receipts` i `…/stock/corrections` mają wymagane `warehouseId`; nieznany magazyn: 422 przy `warehouseId` „Magazyn nie istnieje.”. Odpowiedź: stan wariantu (sumy, jak dziś) i stan magazynu `{warehouseId, physical, reserved, available}`. | `ReceiveStockEndpointTest`, `CorrectStockEndpointTest` |
| S3 | Ponowione przyjęcie z tym samym kluczem i treścią w tym samym magazynie: 200 bez zmiany; ten sam klucz w innym magazynie: 409 (jak inna treść). | test handlera, C4 |
| S4 | Korekta poniżej zarezerwowanego w danym magazynie: 409 z liczbą zarezerwowanych w tym magazynie; korekta wersji wariantu jak dziś (`expectedVersion`). | testy domeny i endpointu |
| S5 | `GET /api/v1/admin/variants/{variantId}/stock/warehouses`: magazyny z wierszem stanu wariantu `{warehouseId, code, name, physical, reserved, available}` po `(priority, code)`; nieznany wariant 404; wariant bez stanu: pusta lista. | `VariantWarehouseStockEndpointTest` |
| S6 | Historia (`…/stock-history`) ma przy każdym wpisie `warehouse {warehouseId, code, name}`; wpisy sprzed migracji pokazują „Magazyn główny”. | `StockHistoryEndpointTest`, test migracji |
| S7 | Usunięcie wariantu (`SyncStockRecords`) usuwa jego puste wiersze magazynów razem z pustym rekordem sumy; wiersz magazynu ze stanem blokuje usunięcie jak dziś (fakty z sum). | `SyncStockRecordsTest` |

### Rezerwacja (D3)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| R1 | Linia bierze sztuki z magazynów w kolejności `(priority, code)`, z podziałem; przykład: A(prio 1)=2, B(prio 2)=5, linia 4 → A:2, B:2. | test domeny |
| R2 | Rezerwacja udaje się wtedy i tylko wtedy, gdy dla każdej linii suma dostępnych ≥ ilość; niedobór: `InsufficientStock` z `available` = suma, nic nie zarezerwowane. | test handlera |
| R3 | Zwolnienie i zatwierdzenie zmieniają dokładnie przydziały zapisane w rezerwacji, także po zmianie priorytetów i stanów między rezerwacją a zatwierdzeniem. | test handlera |
| R4 | Kolejność blokad bez zmian: wiersze sum rosnąco po `variant_id` (wiersze magazynów zmienia tylko transakcja, która trzyma blokadę wariantu), więc bez zakleszczeń i bez nowej blokady w `PlaceOrder`. | C2, C7 |
| R5 | Port Ordering, `PlaceOrder`, `ExpireUnpaidOrder` i komendy pracownika na zamówieniu bez zmian w Ordering. | istniejące testy Ordering bez zmian |

### Zwrot (D6)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| Z1 | `POST /api/v1/admin/orders/{id}/return-restock` ma wymagane `warehouseId`; nieznany magazyn: 422 przy `warehouseId` przed jakimkolwiek przyjęciem (adapter pyta Inventory `GetWarehouse`, jak dziś `GetVariant`). Przyjęcia idą do wybranego magazynu z kluczami `return:<orderId>:<variantId>`. | `RestockReturnEndpointTest`, test adaptera |

### Migracja (D4)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| G1 | Po migracji: jeden magazyn „Magazyn główny” (`GLOWNY`, priorytet 1, stały UUID); każdy rekord stanu z `physical > 0 OR reserved > 0` ma wiersz w nim z tymi samymi liczbami; każda linia rezerwacji i każdy ruch mają ten magazyn. Rekordy 0/0 nie dostają wiersza (brak wiersza = 0). | `WarehouseMigrationTest` na danych sprzed migracji |
| G2 | Kolumny `warehouse_id` w `inventory_reservation_line` i `inventory_stock_movement` dochodzą przez `ADD COLUMN … NOT NULL DEFAULT '<uuid>'` i `DROP DEFAULT` (bez przepisywania tabel); zmiana PK linii rezerwacji przebudowuje tylko jej indeks. | przegląd migracji, test migracji |
| G3 | Czas migracji na danych `server` zmierzony lokalnie przed wdrożeniem (kopia 28 mln wierszy i budowa PK) i podany w opisie PR; przed wdrożeniem wolne miejsce na worf.pl sprawdzone w Grafanie (zapas ≥ 10 GB: tabela, indeks, WAL). | raport w opisie PR, kontrola przed wdrożeniem |

### Panel

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| P1 | Ekran „Magazyny” (`/warehouses`, menu Katalog obok „Stany magazynowe”): tabela kod, nazwa, priorytet; „Dodaj magazyn” i „Edytuj” (okna) tylko dla `admin` i `warehouse`; stany loading, empty, error; 375 px; standard list i okien panelu (skill `admin-patterns`). | Vitest widoku i okien, E2E |
| P2 | Okna „Przyjęcie” i „Korekta” mają wymagany combobox „Magazyn” (szukanie po kodzie i nazwie); przy jednym magazynie jest wybrany od razu. Korekta pokazuje stan wybranego magazynu. Toast zawiera kod magazynu. | Vitest okien |
| P3 | Wiersz wariantu ma akcję „Magazyny” (okno ze stanem w każdym magazynie, S5); historia ma kolumnę „Magazyn”. | Vitest |
| P4 | Okno przyjęcia zwrotu (#1212) ma wymagany combobox „Magazyn”, domyślnie pierwszy według priorytetu. | Vitest okna zwrotu |

### Dane demo (D7)

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| X1 | `make seed`: 3 magazyny; `fixtures/stock.yaml` przypisuje stan do magazynów (domyślnie główny), co najmniej jeden produkt ma wariant w dwóch magazynach; dzisiejsze warunki E2E stanów zostają. | testy seeda, E2E |
| X2 | Generator: 100 magazynów; wariant ze stanem w 1/2/3 magazynach w proporcji 60/30/10 (deterministycznie z ziarna); rezerwacje i ruchy w oknie 90 dni są w pierwszym według priorytetu magazynie wariantu, a jego `physical` jest nie mniejszy niż największa suma rezerwacji jednocześnie aktywnych (więc podział jest taki, jaki dałaby reguła R1); pozostałe magazyny wariantu mają tylko bilans otwarcia. | testy kroków generatora (`small`) |
| X3 | `demo-data:verify` sprawdza S1 (sumy = magazyny), niezmiennik per magazyn i zgodność ostatniego ruchu magazynu z jego stanem. | test weryfikatora |
| X4 | `infra/k8s/scripts/load.sh` podnosi stan w wierszach magazynów i w sumach jedną transakcją (S1 po pomiarze); `demo-data-lib.sh` czyści nowe tabele. | `test_load_script.py` |

### Bez zmian (pilnują istniejące testy)

`GetStockLevels`, oferta produktów i koszyk, indeks wyszukiwania i `RefreshProductOnStockLevelChange`,
`StockLevelChanged`, lista stanów i jej filtr poziomu, kolejki pulpitu, eksport CSV stanów, API sklepu i sklep.

## Współbieżność

- Wszystkie operacje na stanie wariantu biorą jak dziś blokadę wiersza sumy (`lockMany` rosnąco po `variant_id`),
  potem czytają wiersze magazynów wariantu (`WHERE variant_id = ANY(:ids)`, bez osobnej blokady: zmienia je tylko
  transakcja trzymająca blokadę wariantu). Przyjęcie i korekta w magazynie bez wiersza zakładają go
  `INSERT … ON CONFLICT DO NOTHING` pod blokadą wariantu.
- Magazyny (`Warehouse`) zmieniają się z widoku z wersją; rezerwacja czyta ich kolejność bez blokady (zmiana
  priorytetu w trakcie rezerwacji nie wpływa na poprawność, tylko na podział).
- `CHECK` w bazie: `inventory_warehouse_stock (reserved >= 0 AND physical >= reserved)`; dzisiejszy `CHECK` sumy zostaje.
  Równości sum (S1) baza nie pilnuje: pilnuje jej agregat, a sprawdzają testy i `demo-data:verify` (wyzwalacz na
  gorącej ścieżce rezerwacji odrzucony jako zbędny koszt i drugi zapis reguły).
- Nowe scenariusze (obok C1–C6, które zostają):

| ID | Scenariusz | Oczekiwany wynik |
|---|---|---|
| C7 | 20 rezerwacji po 1 szt. wariantu w trzech magazynach A=2, B=3, C=2 | dokładnie 7 sukcesów, 13 `InsufficientStock`; każdy magazyn `reserved = physical`; S1 |
| C8 | przyjęcia w różnych magazynach równolegle z rezerwacjami i zwolnieniami tego samego wariantu | brak zakleszczeń; S1 i niezmiennik per magazyn po każdej rundzie; `physical` = suma `physical_delta` historii |

## Persystencja

- `inventory_warehouse`: `id uuid` PK, `code varchar(20)`, `name varchar(100)`, `priority int`, `version int`,
  `created_at`, `updated_at`; unikalny indeks `upper(code)`.
- `inventory_warehouse_stock`: `variant_id uuid`, `warehouse_id uuid` (FK do `inventory_warehouse`), `physical int`,
  `reserved int`; PK `(variant_id, warehouse_id)`; `CHECK`. Bez FK do `inventory_stock_item` (zapis kolejności
  i usuwania pustych rekordów pilnuje repozytorium).
- `inventory_reservation_line`: `+ warehouse_id`, PK `(reservation_key, variant_id, warehouse_id)`.
- `inventory_stock_movement`: `+ warehouse_id`; indeks historii bez zmian.
- Zapis i odczyt przez DBAL jak reszta Inventory (`apps/api/CLAUDE.md`, jawny wyjątek); `Warehouse` też przez DBAL
  i rekord tylko jako definicję schematu, żeby moduł miał jeden sposób zapisu i jedno połączenie w transakcji
  rezerwacji.
- `DbalInventoryReset` (`inventory:seed-demo`) czyści nowe tabele razem z czterema dzisiejszymi.

### Rozmiar (eksperyment 2026-12-06)

PostgreSQL 18.7 (obraz projektu), 1 mln wierszy `inventory_warehouse_stock` z losowymi UUID: 65 MB tabela + 63 MB PK
= **134 MB na 1 mln wierszy** (wariant z `smallint` zamiast UUID magazynu: 113 MB, oszczędność 16% nie jest warta
innego typu identyfikatora niż w całym projekcie). Wynik liniowy względem liczby wierszy:

| Dane | Wiersze magazynów | Rozmiar |
|---|---|---|
| worf.pl po migracji (ok. 92% z 30 mln wariantów ze stanem) | ok. 28 mln | ok. 3,7 GB |
| generator `server` z D7 (średnio 1,5 magazynu na wariant ze stanem) | ok. 42 mln | ok. 5,6 GB |

Do sprawdzenia (G3): czas migracji na danych `server`; lokalny pomiar na kopii stosu `perf-server`
po uzgodnieniu okna z innymi sesjami (host obciążony innymi stosami daje wynik porównawczy).

### Gorące ścieżki

- Odczyty sklepu (`GetStockLevels`, oferta, indeks): bez zmian, te same zapytania.
- Rezerwacja w `PlaceOrder`: o jedno zapytanie więcej (wiersze magazynów wariantów zamówienia po PK) i o jeden
  `UPDATE` więcej na przydział; blokowany wiersz i kolejność blokad bez zmian. Kolejność magazynów (≤ 500 wierszy)
  czytana raz na transakcję. Ryzyko wydajności niskie; sprawdzenie: `EXPLAIN` odczytu wierszy magazynów na 42 mln
  wierszy (Index Scan po PK) i istniejące `load/` checkoutu bez regresji na k3d (porównawczo).

## Zmiany kontraktu i wołający

Zmiana dodaje wymagane pole do żądań API panelu, więc w tym samym zadaniu zmieniają się wołający spoza klientów:
`load/shop.js`, `load/writes.js`, `load/README.md`, `e2e/tests/product-data.spec.ts`, `apps/admin/src/inventory`
(okna) i okno zwrotu zamówienia. Eksport OpenAPI i klienci TS (`make -C apps/api openapi`, `make api-client`) w tym
samym commicie co zmiana API.

## Testy

Domena i aplikacja (TDD): `Warehouse`, podział rezerwacji (R1–R3), niezmienniki per magazyn i sum, idempotencja
przyjęcia w innym magazynie, korekta poniżej zarezerwowanego w magazynie. Integracyjne: repozytoria DBAL, C7–C8,
migracja (G1), `SyncStockRecords` (S7), seed (X1), kroki generatora i weryfikator (X2–X3). Funkcjonalne: endpointy M1–M4,
S2, S5, S6, Z1 z przypadkami 400/401/403/404/409/415/422. Vitest panelu (P1–P4). E2E: pracownik zakłada magazyn,
przyjmuje towar w nim dla wariantu ze stanem 0, sklep pokazuje „Dostępny”; istniejące E2E stanów i zwrotu
z wyborem magazynu.

## Ryzyka

- Popularny wariant nadal szereguje rezerwacje na jednym wierszu (bez zmian względem dziś).
- Historia rośnie o ruch na każdy przydział, więc linia podzielona na dwa magazyny daje dwa ruchy.
- Dane worf.pl po migracji mają jeden magazyn; 100 magazynów pojawi się dopiero po odtworzeniu danych (D7, zgoda).
