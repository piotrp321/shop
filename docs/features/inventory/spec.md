# Inventory: stany magazynowe (MVP)

Punkt 9 MVP z `docs/vision.md`. Rezerwację przy złożeniu zamówienia opisuje `docs/features/checkout/spec.md`.

## Cel i zakres

Stan magazynowy wariantu produktu w całych sztukach: fizyczny, zarezerwowany i dostępny (fizyczny − zarezerwowany),
liczony jako suma magazynów. Magazyny, stan fizyczny w każdym z nich, plan pobrania i wysyłka według niego:
`docs/features/warehouses/spec.md`; ten dokument opisuje sumy, rezerwację, historię i ich odczyty. Kluczem stanu, rezerwacji i historii jest wariant (`variantId` z Catalog,
`docs/features/variants/spec.md`); produkt bez osi wariantów ma jeden wariant domyślny. Przyjęcia i korekty w panelu, historia każdej operacji, rezerwacja, zwolnienie
i zatwierdzenie z kluczem idempotencji przez port aplikacyjny dla Ordering, poziom dostępności w sklepie.
Sprzedaż ponad stan jest niemożliwa także przy równoległych operacjach.

Poza zakresem: lokalizacje w magazynie. Przesunięcia między magazynami: `docs/features/stock-transfers/spec.md`. Nie powstają endpointy ani ekrany rezerwacji: port jest testowany na poziomie aplikacji.

## Bounded contexty i zależności

| Context | Odpowiada za |
|---|---|
| Inventory | stany, przyjęcia, korekty, rezerwacje i historia wariantu, poziom dostępności |
| Catalog | warianty produktów, zapytania dla Inventory: `GetVariant`, `ListVariantIdentities`, `ListProductVariants`, `SearchBackofficeProducts`; port `VariantStockFacts` (blokada usunięcia wariantu ze stanem); integracyjne zdarzenia `ProductCreated` i `ProductChanged` (rekordy stanów wariantów) |
| Ordering | rezerwacja stanów zamówienia przez `ReserveStock` w transakcji `PlaceOrder` |
| Sklep, panel | wyświetlanie wartości z API; żadnego liczenia dostępności ani poziomów |

- `Inventory_Infrastructure → Catalog_Application`: adaptery portów Inventory wołają zapytania Catalog przez
  `query.bus`, jak `Pricing\Infrastructure\Catalog\QueryBusProductDirectory`.
- `Inventory_Infrastructure → Backoffice_Application` (`StockVoter`) i `Inventory_UI → Backoffice_Application`
  (aktor operacji): wyłącznie kontrakt `AuthenticatedStaffMember`. `Inventory_Domain` i `Inventory_Application`
  nie zależą od Backoffice.
- `QueryBusVariantStockFacts` (`Inventory_Infrastructure`) to adapter portu Catalog `VariantStockFacts`: Inventory
  `GetStockLevels` na `query.bus`, odczyt bez blokady; wariant ze stanem fizycznym > 0 albo zarezerwowanym > 0 jest
  „w użyciu”, a jego usunięcie w panelu Catalog odrzuca (`VariantInUse`). Wariant bez rekordu stanu nie jest w użyciu.
- `SyncStockRecordsOnProductChange` (`Inventory_Infrastructure`, transport `events`) subskrybuje integracyjne
  `ProductCreated` i `ProductChanged` Catalog (sekcja „Rekord stanu każdego wariantu”).
- Catalog i Pricing nie zależą od Inventory w żadnej warstwie. Inventory nie zależy od Pricing ani od Ordering.
- `Ordering_Infrastructure → Inventory_Application`: adapter portu `StockReservations` Ordering
  (`CommandBusStockReservations`) wysyła `ReserveStock` przez `command.bus`; Ordering zna tylko warstwę Application
  Inventory.
- Domena Inventory ma własne value objecty (`VariantId` itd.; `ProductId` tylko w liście stanów panelu) i nie importuje kodu innych contextów.
- Operacja, która zmienia poziom dostępności wariantu (`AvailabilityLevel::of(available)`), publikuje
  `StockLevelChanged {variantId, level, source, occurredAt, previousLevel}` (`level` po zmianie, `previousLevel` zapisany
  przed nią; kilka operacji przed zapisem to jedno zdarzenie od poziomu zapisanego, a powrót do niego nie publikuje nic); operacja bez zmiany poziomu nie
  publikuje nic. `DoctrineStockItemRepository::save` wpisuje zdarzenie do outboxu na tym samym połączeniu w transakcji
  `command.bus`, więc rollback (także do savepointu) wycofuje je ze zmianą stanu. Jedyny konsument
  (`Inventory_Infrastructure`) unieważnia cache sklepu produktu wariantu (`docs/features/product-page/spec.md`,
  „Unieważnianie”); zdarzenie ze źródła `seed` potwierdza bez unieważnienia.

Zapytania Catalog dla Inventory (`query.bus`, DBAL; opisuje je `docs/features/variants/spec.md`):
- `GetVariant(variantId)`: wariant albo `null` (port `VariantCatalog`, istnienie wariantu).
- `ListVariantIdentities(after, limit)`: `{variantId, key}` partiami po `variantId`, dla seeda Inventory (port
  `VariantsForInventory`).
- `ListProductVariants(productIds, includeDrafts: true)`: warianty produktów z etykietami w kolejności pozycji, także
  szkiców (port `ProductDirectory`, lista panelu; stan szkicu ustawia się przed publikacją).
- `SearchBackofficeProducts`: strona produktów listy panelu (port `ProductDirectory`).

## Model domenowy

### Agregat `StockItem`

Identyfikator = `VariantId`. Pola: `physical`, `reserved`, `version`, niezapisane wpisy historii (`StockMovement`).
`available() = physical − reserved` jest liczone, nie przechowywane.

Niezmiennik: `0 ≤ reserved ≤ physical ≤ 1 000 000`, `physical` = suma stanów magazynów (S1 w `docs/features/warehouses/spec.md`).

| Metoda | Działanie | Błędy |
|---|---|---|
| `receive(warehouse, quantity, receiptKey, note, origin)` | `physical += quantity` (i w magazynie), quantity 1–100 000 | quantity poza zakresem: `InvalidStockQuantity` (422); wynik ponad 1 000 000: `PhysicalStockLimitExceeded` (422) |
| `correct(warehouse, counted, reason, note, origin): bool` | stan magazynu `= counted`, suma `physical` zmienia się o różnicę, counted 0–1 000 000 | poniżej `reserved`: `CorrectionBelowReserved` (409, komunikat „Stan fizyczny we wszystkich magazynach nie może być niższy niż zarezerwowany (N szt.).”); poza zakresem: 422 |
| `reserve(quantity, reservationKey)` | `reserved += quantity` | `available < quantity`: niedobór (zbierany przez handler do `InsufficientStock`) |
| `release(quantity, reservationKey)` | `reserved −= quantity` | |
| `commit(quantity, reservationKey, plan)` | `physical −= quantity`, `reserved −= quantity`, sztuki schodzą z magazynów według planu pobrania | plan niezgodny ze stanem: `PickingPlanChanged` (409, `docs/features/warehouses/spec.md`, R6) | |

- `correct` z wartością równą bieżącemu `physical` zwraca `false`: bez wpisu historii i bez zmiany wersji.
- Każda faktyczna zmiana dopisuje jeden `StockMovement` ze stanem po operacji i podnosi `version` przy zapisie.
- Wariant bez rekordu stanu ma `physical = reserved = 0`. Rekord powstaje przy pierwszym przyjęciu, przy korekcie
  zmieniającej stan (korekta do 0 nie zapisuje rekordu), jako pusty rekord danych demo (wersja 0, bez wpisu
  historii) albo jako pusty rekord wariantu po zdarzeniu Catalog (niżej). Do czasu obsłużenia zdarzenia wariant może
  nie mieć rekordu.

### Rekord stanu każdego wariantu

Każdy wariant Catalog ma rekord `inventory_stock_item` z `product_id` (decyzja A9 w
`docs/features/admin-features/spec.md`), więc listy i liczniki poziomów stanu liczą się w Inventory bez złączeń
z tabelami Catalog.

- `SyncStockRecordsOnProductChange` (integracyjne `ProductCreated` i `ProductChanged`) woła
  `StockRecordSync::ofProducts([productId])`, czyli komendę `SyncStockRecords(productIds)` (`command.bus`, jedna
  transakcja na partię do 100 produktów, port `StockRecords`, adapter `DbalStockRecords`). W tej transakcji handler
  najpierw bierze blokadę każdego produktu (`pg_advisory_xact_lock` z kluczem z id produktu, rosnąco po kluczu, więc
  partie o wspólnych produktach się nie zakleszczają), potem czyta warianty z portu `ProductDirectory::variantsOf`
  (Catalog `ListProductVariants` ze szkicami) i zapisuje:
  - `INSERT … ON CONFLICT (variant_id) DO UPDATE SET product_id = excluded.product_id WHERE
    inventory_stock_item.product_id IS NULL`: pusty rekord (0/0, wersja 0, bez wpisu historii) dla wariantu bez
    rekordu, `product_id` w rekordzie założonym wcześniej przez przyjęcie albo korektę (`lockOrCreate` nie zna
    produktu). Stan, wersja i `updated_at` istniejącego rekordu się nie zmieniają. Wiersze idą rosnąco po
    `variant_id`, jak blokady `lockMany`;
  - `DELETE` rekordów produktu (`product_id`) o wariantach, których produkt już nie ma, tylko z `physical = 0 AND
    reserved = 0` (rekord ze stanem, który pojawił się równolegle z usunięciem wariantu, zostaje; historia zostaje
    zawsze). Warunek `physical - reserved = 0` pozwala użyć indeksu częściowego braków.
  Powtórzone zdarzenie nic nie zmienia; produkt nieznany Catalogowi to wiadomość obsłużona bez zmian; zdarzenie bez
  poprawnego UUID produktu idzie do `failed`. Synchronizacje jednego produktu (zdarzenia w kilku workerach)
  idą po kolei, a każda czyta warianty pod blokadą, więc późniejsza widzi to, co Catalog zatwierdził przed końcem
  wcześniejszej: starszy odczyt nigdy nie nadpisuje nowszego (nie usuwa pustego rekordu nowego wariantu ani nie
  zakłada rekordu usuniętemu). Edycja zatwierdzona po odczycie publikuje własne `ProductChanged`, którego
  synchronizacja czyta warianty od nowa, więc rekordy kończą tak, jak warianty w Catalog.
- Rekord bez `product_id` (przyjęcie przed zdarzeniem albo dane sprzed kolumny) nie należy do list ani liczników
  poziomów. Rekord wariantu usuniętego przed wprowadzeniem kolumny zostaje bez `product_id`.
- `StockRecordSync::ofCatalog` (woła go seed i generator danych demo) przechodzi wszystkie produkty Catalog (szkice też) stronami po 100 z `ProductDirectory::page` (Catalog
  `SearchBackofficeProducts`, kursor po `(name, id)`) i każdą stronę synchronizuje jak zdarzenie (`ofCatalog`), w osobnej
  transakcji. Idempotentna: drugi przebieg zapisuje 0 rekordów. Produkt przemianowany w trakcie może zostać pominięty
  albo odwiedzony dwa razy; jego `ProductChanged` i tak go synchronizuje. Raportuje liczbę produktów, zapisanych
  rekordów i usuniętych pustych rekordów; błąd przerywa przebieg, a zapisane wcześniej partie zostają.
- Indeksy częściowe po produkcie na wyrażeniu `physical - reserved`: `inventory_stock_item_out_of_stock_idx
  (product_id) WHERE physical - reserved = 0` i `inventory_stock_item_low_stock_idx (product_id) WHERE physical -
  reserved BETWEEN 1 AND 5` (5 to `AvailabilityLevel::LOW_STOCK_THRESHOLD`; `InventorySchemaTest` nie przechodzi,
  gdy stała zmieni się bez migracji indeksu). Migracja buduje je `CONCURRENTLY` (zasada w `apps/api/CLAUDE.md`).

### Agregat `Reservation`

Identyfikator = `ReservationKey`. Linie `[{variantId, quantity}]`: 1–100 linii, quantity 1–1000, bez powtórzonego
wariantu (`InvalidReservation`, 422). Status: `active → released | committed`.

- `release(): bool` i `commit(): bool`: przejście z `active`; powtórzenie tej samej operacji na rezerwacji w jej
  stanie końcowym zwraca `false` (bez zmian). `commit` zwolnionej i `release` zatwierdzonej: `ReservationStateConflict`
  (409).
- Rezerwacja nie wygasa. Kończy ją wyłącznie zwolnienie albo zatwierdzenie.

Dlaczego dwa agregaty: `StockItem` per wariant ogranicza blokadę i rywalizację do jednego wariantu; rezerwacja
obejmuje wiele wariantów, ma własny cykl życia i jest rekordem idempotencji. Rezerwację „wszystko albo nic”
koordynuje handler aplikacji w jednej transakcji bazy (moduły dzielą bazę; saga byłaby zbędną złożonością).
Świadomy kompromis: jedna transakcja zmienia wiele agregatów, a niezmienniki każdego pilnuje domena.

### Value objecty

- `VariantId` (UUID), `ProductId` (UUID, tylko lista panelu).
- `ReceiptKey`, `ReservationKey`: 1–100 znaków `[A-Za-z0-9._:-]`. Zły format: 422 w porcie, 400 w nagłówku HTTP.
- `CorrectionReason`: `inventory_count` (inwentaryzacja), `damage` (uszkodzenie), `loss` (zaginięcie), `other` (inne).
  Przy `other` notatka jest wymagana.
- `StockNote`: tekst według reguły tekstu (`App\Shared\Domain\Text`, `docs/features/api-input-contract/spec.md`, „Etap 2:
  reguła tekstu”), wielowierszowy: dozwolone są tabulator, koniec wiersza i powrót karetki (U+0009, U+000A, U+000D),
  każdy inny znak sterujący (także C1: U+0085, U+009F), U+2028 i U+2029 daje 422 „Notatka nie może zawierać znaków
  sterujących (poza tabulatorem i końcem wiersza).” (znaki szukane w notatce, jak przyszła, przed przycięciem); brzegi
  przycięte z białych znaków Unicode i znaków niewidocznych (U+200B, U+2060, U+FEFF, U+00AD); do 500 znaków po
  przycięciu; notatka bez znaku widocznego (same białe znaki, U+200B, U+3164) = brak notatki, a przy powodzie `other`
  422 „Przy powodzie „inne” notatka jest wymagana.”. Notatka zapisana przed regułą (z brzegami, które zostawiał
  `trim()`) jest odczytywana bez zmian; przy powtórzeniu przyjęcia porównuje się ją po tym samym przycięciu.
- `StockChangeOrigin`: źródło (`staff`, `seed`, `system`) i aktor (`sub` i nazwa pracownika z tokena; `null` dla
  `seed` i `system`). Operacje portu rezerwacji mają źródło `system`.
- `StockMovement` (wpis historii, tylko dopisywany): `type` (`receipt`, `correction`, `reservation`, `release`,
  `commit`), `physicalDelta`, `reservedDelta`, `physicalAfter`, `reservedAfter`, `reason` (tylko korekta), `note`,
  `reference` (klucz przyjęcia albo rezerwacji), origin, `occurredAt`.
- `AvailabilityLevel::of(available)`: 0 → `out_of_stock`, 1–5 → `low_stock`, ≥ 6 → `in_stock`. Próg 5 jest stałą
  w domenie Inventory, jedynym miejscem tej reguły.

## Współbieżność i blokowanie

Wybrane: blokada wiersza `SELECT … FOR UPDATE` i decyzja w agregacie (zamiast atomowego warunkowego `UPDATE … WHERE
physical - reserved >= :q`). Reguła zostaje w domenie, rezerwacja wielu linii jest naturalnie „wszystko albo nic”,
wpis historii ze stanem po operacji powstaje z agregatu, a wynik jest deterministyczny (dokładnie min(N, M) sukcesów,
bez fałszywych odmów i ponawiania). Krótsza blokada warunkowego `UPDATE` jest pomijalna przy krótkiej transakcji.

- Repozytorium: `lockMany(variantIds)` blokuje wiersze `inventory_stock_item` w kolejności rosnącego `variant_id`
  (bez zakleszczeń przy liniach w dowolnej kolejności). Wiersz dla przyjęcia lub korekty zmieniającej stan wariantu
  bez rekordu zakłada `INSERT … ON CONFLICT DO NOTHING` przed blokadą.
- Model mieszany: operacje atomowe (przyjęcie, rezerwacja, zwolnienie, zatwierdzenie) nie sprawdzają wersji z widoku,
  szereguje je blokada wiersza. Korekta z panelu dodatkowo sprawdza `expectedVersion` (nieaktualny widok: 409,
  `StockModifiedConcurrently`). Każda zmiana podnosi `version`.
- Ostatnia linia obrony w bazie: `CHECK (reserved >= 0 AND physical >= reserved AND physical <= 1000000)`.
- Poziom izolacji: READ COMMITTED (domyślny PostgreSQL). Po uzyskaniu blokady handler czyta stan od nowa.

## Idempotencja

### Rezerwacja (`ReserveStock`)

1. `INSERT … ON CONFLICT DO NOTHING` nagłówka `inventory_reservation`. Równoległa transakcja z tym samym kluczem
   czeka na unikalnym kluczu do zatwierdzenia lub wycofania pierwszej.
2. Klucz już istnieje: te same linie (ten sam zbiór wariantów i ilości) → zwracany jest `ReservationView`
   z **aktualnym statusem** rezerwacji (`active`, `released` albo `committed`), bez ponownej zmiany stanów i bez
   wpisu historii, także po zwolnieniu lub zatwierdzeniu. Inne linie → `ReservationKeyReused` (409).
3. Klucz nowy: `lockMany` po posortowanych id, `reserve` na każdej linii.
4. Niedobór na dowolnej linii: `InsufficientStock` (409) z listą `shortages: [{variantId, requested, available}]`
   dla wszystkich brakujących linii. Cała transakcja się wycofuje, więc klucz nie zostaje zapisany i ponowienie
   później może się udać. Wariant bez rekordu ma 0 dostępnych (Inventory nie sprawdza Catalog przy rezerwacji).

### Zwolnienie i zatwierdzenie

`ReleaseReservation(key)`, `CommitReservation(key)`: blokada wiersza rezerwacji (`FOR UPDATE`, szereguje zwolnienie
i zatwierdzenie tej samej rezerwacji), przejście statusu w domenie, `lockMany` wariantów rezerwacji i zmiana stanów,
po jednym wpisie historii na linię. Powtórzenie tej samej operacji: sukces bez zmian. Nieznany klucz:
`ReservationNotFound` (404).

### Przyjęcie (`ReceiveStock`)

- Klucz przyjęcia jest wymagany (z panelu nagłówek `Idempotency-Key`). Klucz z panelu nie może zaczynać się od
  `seed:`, `opening:` ani `return:` (400, jak zły format): te przedrostki mają klucze, które zakłada serwer (dane
  demo, generator danych demo, zwrot zamówienia), a klucz zajęty wcześniej przez panel zablokowałby na stałe ich przyjęcie (409).
- Handler zakłada (jeśli trzeba) i blokuje wiersz `StockItem`, potem szuka klucza w historii (`type = 'receipt'`).
  Równoległe przyjęcia tego samego wariantu szereguje blokada wiersza.
- Klucz istnieje z tym samym wariantem, ilością i notatką (po przycięciu regułą tekstu): zwracany jest bieżący stan bez zmiany (HTTP 200 zamiast
  201). Klucz istnieje z inną ilością lub notatką albo dla innego wariantu: `ReceiptKeyReused` (409). Przypadek
  innego wariantu wykrywa także unikalny indeks częściowy `(reference) WHERE type = 'receipt'`.
- Klucze przyjęć i rezerwacji są przechowywane na zawsze.

Korekta jest wartością bezwzględną z wersją: powtórzenie po sukcesie daje 409 (wersja się zmieniła), panel odświeża
wiersz, a stan nie zmienia się dwa razy.

## Persystencja i transakcje

- `inventory_stock_item`: `variant_id uuid` (PK), `product_id uuid` (null do czasu synchronizacji), `physical int`,
  `reserved int`, `version int`, `updated_at`; `CHECK (reserved >= 0 AND physical >= reserved AND physical <= 1000000)`;
  indeksy częściowe poziomów po `product_id` (sekcja „Rekord stanu każdego wariantu”).
- `inventory_reservation`: `reservation_key varchar(100)` (PK), `status`, `created_at`, `updated_at`.
- `inventory_reservation_line`: `reservation_key`, `variant_id`, `quantity`; PK `(reservation_key, variant_id)`;
  klucz obcy `reservation_key` → `inventory_reservation` (`inventory_reservation_line_reservation_fk`, bez
  `ON DELETE CASCADE`: rezerwacje są przechowywane na zawsze, więc nagłówek z liniami nie daje się usunąć).
- `inventory_stock_movement`: `id uuid` (v7, PK), `variant_id`, `type`, `physical_delta`, `reserved_delta`,
  `physical_after`, `reserved_after`, `reason` (null), `note` (null), `reference` (null), `source`, `actor_id` (null),
  `actor_name` (null), `occurred_at`; indeks `(variant_id, occurred_at DESC, id)`; unikalny indeks częściowy
  `(reference) WHERE type = 'receipt'`.
- Migracja `Version20261104140000KeyStockByVariant` przemianowała `product_id` na `variant_id` w trzech tabelach (i
  indeks historii), bez zmiany wartości: migracja Catalog nadała każdemu istniejącemu produktowi wariant domyślny
  o `id` produktu, więc każdy stan, linia rezerwacji, wpis historii i klucz przyjęcia zachowały identyfikator
  i wskazują wariant domyślny swojego dawnego produktu.
- Bez kluczy obcych do tabel Catalog.
- Repozytoria (`Inventory/Infrastructure/Persistence/Doctrine`) zapisują i czytają przez DBAL na połączeniu Doctrine,
  w transakcji `command.bus`: `SELECT … FOR UPDATE`, `INSERT … ON CONFLICT DO NOTHING`, `UPDATE` z wersją. Agregat jest
  odtwarzany przez `reconstitute()` bez wpisów historii. Rekordy Doctrine (`…/Doctrine/Record`) są wyłącznie definicją
  schematu dla `doctrine:schema` i migracji (`doctrine:schema:update --dump-sql` nie pokazuje różnic dla tabel
  Inventory), repozytoria ich nie używają. To świadomy wyjątek od reguły „agregat ↔ rekord” (`apps/api/CLAUDE.md`):
  rollback do savepointu przy zagnieżdżonym dispatchu nie czyści `UnitOfWork`, więc `flush` wywołującego zapisałby
  wycofane zmiany; błąd bazy zamyka wspólny `EntityManager`; `find()` z `PESSIMISTIC_WRITE` na encji już obecnej
  w identity map nie odświeża jej stanu (ryzyko sprzedaży ponad stan); `ON CONFLICT` i tak wymaga SQL.
- Stan, rezerwacja i wpisy historii zapisują się w jednej transakcji `command.bus` (`doctrine_transaction`).
  Nie ma zmiany stanu bez wpisu ani wpisu bez zmiany.
- Repozytoria nie mają operacji zmiany ani usuwania wpisów historii. Tabele Inventory czyści wyłącznie
  `inventory:seed-demo` (`DbalInventoryReset`), jednym `TRUNCATE` wszystkich czterech tabel. Poza nim usuwane są tylko
  puste rekordy stanów wariantów, których produkt już nie ma (`SyncStockRecords`), nigdy wpisy historii.

## Warstwa aplikacji

Komendy (`command.bus`):
- `ReceiveStock` (`byStaff(variantId, quantity, receiptKey, note, actorId, actorName)` z panelu i z przyjęcia zwrotu
  zamówienia na stan w Ordering, klucz `return:<returnId>:<variantId>`,
  `bySeed(variantId, quantity, receiptKey)` dla seeda) → `StockView` (z `variantId`) i znacznik, czy to powtórzenie.
  Nieznany wariant (port `VariantCatalog`, Catalog `GetVariant`; także identyfikator produktu i wariant usunięty
  w panelu): `VariantNotFound` (404, „Wariant produktu nie istnieje.”). Wariant szkicu jest znany (`GetVariant` widzi
  szkice).
- `CorrectStock(variantId, countedPhysical, expectedVersion|null, reason, note, actorId, actorName)` → `StockView`.
  Nieznany wariant: 404. Wariant bez rekordu wymaga `expectedVersion = null`; `null` przyjmuje też pusty rekord
  (0/0, wersja 0) zapisany w międzyczasie (np. przez synchronizację rekordów po zdarzeniu produktu), bo jest
  równoważny brakowi stanu. Rekord istnieje, a wersja jest inna (także `null` przy wersji powyżej 0): 409.
- `CreateEmptyStock(variantId)`: pusty rekord (0/0) w wersji 0 bez wpisu historii; idempotentna (istniejący rekord
  zostaje bez zmian). Nieznany wariant: `VariantNotFound` (404). Używa jej tylko seed.
- Port dla Ordering:
  - `ReserveStock(reservationKey, lines)` (linie `{variantId, quantity}`, bez powtórzonego wariantu) →
    `ReservationView {key, status, lines}`;
  - `ReleaseReservation(reservationKey)` → `ReservationView`;
  - `CommitReservation(reservationKey)` → `ReservationView`;
  - wyjątki: `InsufficientStock` (z `shortages`), `ReservationKeyReused`, `ReservationNotFound`,
    `ReservationStateConflict`, `InvalidReservation`.

Zapytania (`query.bus`):
- `GetStockLevels(variantIds)` (1–4800 id, czyli 48 produktów po 100 wariantów) → dla każdego id
  `StockLevel {variantId, physical, reserved, available, level, version|null}` w kolejności żądania (powtórzone id
  raz); wariant bez rekordu: zera i `version = null`. Jedno zapytanie `WHERE variant_id = ANY(:ids)`, z bazy, bez
  cache. `level` z `AvailabilityLevel`. Autorytatywny odczyt dla Cart (linie koszyka i oferta produktów listy).
- `ListBackofficeStock(term, categoryId, after, perPage)`: strona produktów z portu `ProductDirectory` (Catalog
  `SearchBackofficeProducts`, kursor po produktach), warianty strony z etykietami jednym wywołaniem (Catalog
  `ListProductVariants`) i ich stany jednym zapytaniem. Wynik: produkty strony, a w każdym jego warianty w kolejności
  pozycji, każdy ze stanem albo bez (brak rekordu). Szkice są na liście z wariantami, bez oznaczenia statusu. Produkt,
  dla którego Catalog nie ma już wariantów, jest na liście bez wariantów.
- `GetStockHistory(variantId, after, perPage)`: od najnowszych, keyset po `(occurred_at, id)` malejąco. Nieznany
  wariant: 404. Wariant bez rekordu: pusta lista.

Kontrakt dla Ordering:
- Ordering wywołuje komendy w procesie, przez własny port (`StockReservations`), w swojej transakcji (zagnieżdżony
  dispatch na tym samym połączeniu), więc zamówienie i rezerwacja zapisują się razem. Zrealizowane w `PlaceOrder`
  (`docs/features/checkout/spec.md`): `ReserveStock` z kluczem `orderId` i liniami zamówienia jest ostatnią operacją
  przed zapisem zamówienia; `InsufficientStock` Ordering tłumaczy na własny `InsufficientStockForOrder` (bez liczby
  sztuk) i rzuca dalej, więc cała transakcja (koszyk, rezerwacja, zamówienie, outbox) jest wycofana.
- Kluczem rezerwacji jest identyfikator zamówienia.
- Zatwierdzenie przy wysyłce, zwolnienie przy anulowaniu lub nieopłaceniu (ORDER-MANAGEMENT, PAYMENT). Czas na
  opłacenie ustala Ordering.

Dane demo: `inventory:seed-demo`
- Czyści tabele Inventory i przechodzi warianty z portu `VariantsForInventory` (Catalog `ListVariantIdentities`).
- `fixtures/stock.yaml`: wzorce kluczy wariantów → stan fizyczny (`key` = `<slug produktu>/<slug etykiety>`, wariant
  domyślny `<slug produktu>/standard`; `*` dopasowuje dowolny ciąg znaków, także `/`; zasada „pierwszy pasujący” jak
  `prices.yaml`). Większość wariantów 20–50 sztuk, kilka 2–3 (`low_stock`), kilka 0 (`out_of_stock`). Wszystkie
  warianty produktu „Kajak turystyczny Vilmar Rzeka 2” mają 0, produkty „Hantle regulowane” (wariant domyślny) mają
  stan > 0, a niektóre inne produkty mają warianty o stanie 0 i > 0 (używa ich E2E; komentarze w pliku nazywają produkty).
- Stan > 0: `ReceiveStock` ze źródłem `seed` i kluczem `seed:<variantId>`. Stan 0: pusty rekord przez
  `CreateEmptyStock`, bez przyjęcia i wpisu historii.
- Na końcu `StockRecordSync::ofCatalog` (jak `inventory:stock-records:sync`) wpisuje `product_id` każdemu rekordowi,
  więc po seedzie każdy wariant demo ma rekord z produktem.
- Wariant demo bez dopasowanego wzorca kończy seed błędem bez zmian w danych.
- `make seed` uruchamia go po `pricing:seed-demo` i `ordering:seed-demo` (ten usuwa zamówienia, więc po seedzie nie
  ma zamówienia bez rezerwacji ani rezerwacji zamówienia bez zamówienia). W `prod` wymaga `--force-reset`.

## API

Błędy w formacie RFC 9457 (problem details).

Sklep (`apps/api/openapi.json`):
- Publicznego endpointu dostępności nie ma: poziom produktu i wariantów kafelka zwraca oferta produktów listy
  (`GET /api/v1/product-offers`, Cart, `docs/features/cart/spec.md`), która czyta stany przez `GetStockLevels`.
  Liczba sztuk nigdy nie jest zwracana.

Panel (`apps/api/openapi-admin.json`, firewall `backoffice`, `Cache-Control: private, no-store`; bez tokena albo
z tokenem realmu `shop`: 401):

| Endpoint | Uprawnienie | Odpowiedzi |
|---|---|---|
| `GET /api/v1/admin/stock?q&category&sort&level&productId&warehouseId&after&perPage` | pracownik z rolą personelu | `200 {items: [{productId, name, image: {alt, variants} \| null, variants: [{variantId, label, sku, stock: {physical, reserved, available, level, version, updatedAt} \| null, matchesLevel, inTransit, warehouse: {physical, level} \| null}]}], next, total}` (warianty w kolejności pozycji, `perPage` liczy produkty; `image`: miniatura pierwszego zdjęcia produktu); `level` (`out_of_stock` albo `low_stock`, opis niżej); `productId` (opis niżej); `warehouseId` (zakres magazynu, opis niżej; z `level` to 400, nieznany magazyn 404); `sort` `name` (domyślny), `-name`, `-updatedAt`, `updatedAt` (kolejność produktów jak w Catalog, kursor z kluczem sortu); 400 złe parametry (także klucz spoza listy i kursor innego sortu); 404 nieznana kategoria |
| `POST /api/v1/admin/variants/{variantId}/stock/receipts`, nagłówek `Idempotency-Key`, body `{warehouseId, quantity: int, note: string \| null}` | `admin`, `warehouse` | 201 stan po przyjęciu (`{variantId, physical, reserved, available, level, version, updatedAt, warehouse}`, S2 w `docs/features/warehouses/spec.md`); 200 powtórzenie z tym samym kluczem i treścią (stan bieżący); 400 brak lub zły klucz; 403; 404 nieznany wariant; 409 klucz użyty z inną treścią; 422 ilość, limit 1 000 000, notatka |
| `POST /api/v1/admin/variants/{variantId}/stock/corrections`, body `{warehouseId, physical: int, version: int \| null, reason: string, note: string \| null}` (`physical`: stan policzony w magazynie) | `admin`, `warehouse` | 200 stan (ta sama wartość: bez zmiany wersji i bez wpisu); 403; 404 nieznany wariant; 409 konflikt wersji (`stock-modified`) albo poniżej zarezerwowanego (`correction-below-reserved`), schemat `StockCorrectionConflictProblem`; 422 zakres, powód, brak notatki przy `other` |
| `GET /api/v1/admin/variants/{variantId}/stock-history?after&perPage` | pracownik z rolą personelu | `200 {items: [{occurredAt, type, physicalDelta, reservedDelta, physicalAfter, reservedAfter, reason, note, reference, source, actorName, warehouse}], next}`; 400 zły kursor lub parametr; 404 nieznany wariant |

- „W drodze” (`inTransit`): sztuki wariantu na pozycjach przesunięć w statusie `in_transit`
  (`docs/features/stock-transfers/spec.md`), w zakresie magazynu tylko przesunięć do niego; nie są dostępne do
  sprzedaży. Jedno zapytanie na stronę (`StockTransferReader::inTransitOf`: `SUM ... GROUP BY variant_id` po indeksie
  `inventory_stock_transfer_line_variant_idx`).
- Zakres magazynu `warehouseId`: rezerwacje są na poziomie wariantu, więc w zakresie magazynu `warehouse` podaje
  tylko stan fizyczny w tym magazynie i jego poziom (`AvailabilityLevel` z liczby fizycznej; wariant bez wiersza
  w magazynie ma 0), a `stock` zostaje stanem wariantu. Wiersze magazynów wariantów strony czyta jedno zapytanie po
  kluczu głównym (`WarehouseDirectory::unitsOf`), a magazyn wybiera PHP: warunek po magazynie skłaniał planer do
  skanu całego magazynu. Bez zakresu `warehouse` to `null`.
- Filtr poziomu `level=out_of_stock|low_stock` (kolejki pulpitu, `docs/features/admin-features/spec.md`): odpowiada
  produktami z co najmniej jednym wariantem na tym poziomie, każdy z wszystkimi swoimi wariantami; pasujące warianty
  (stan zapisany i `level` równy filtrowi) mają `matchesLevel: true`, pozostałe i wszystkie wiersze listy bez `level`
  `false`. Stronicuje Inventory, nie Catalog: port `StockLevelProducts` (adapter `DbalStockLevelProducts`) czyta
  identyfikatory produktów z rekordów stanów rosnąco (`GROUP BY product_id ORDER BY product_id LIMIT`) z częściowych
  indeksów poziomów (warunek `physical - reserved = 0` albo `BETWEEN 1 AND` stała `AvailabilityLevel::LOW_STOCK_THRESHOLD`
  jako literał, bez parametru, żeby planista mógł dowieść predykatu) z własnym kursorem keyset
  (`StockLevelCursor`: base64url JSON `{l: poziom, p: identyfikator produktu}`; kursor innego poziomu i kursor listy po
  nazwie to 400 przy `after`, jak kursor innego sortu). Nazwy produktów i etykiety wariantów strony podaje Catalog przez
  istniejący port `ProductDirectory` (`describe`: `ListProductVariants` z nazwą produktu, szkice też), stany wariantów
  jedno `findMany`. Rekord bez `product_id` nie należy do filtra; produkt, którego Catalog już nie ma, jest pomijany
  na stronie (kursor prowadzi dalej, strona może być krótsza albo pusta). `total` (limit 10 000) liczy produkty poziomu na
  pierwszej stronie, gdy jest następna. `level` wyklucza `q`, `category` i `sort` (400 z naruszeniem przy każdym z tych pól, „Filtr
  poziomu nie łączy się z wyszukiwaniem, kategorią ani sortowaniem.”) i `productId` (400 przy `level` z komunikatem
  filtra produktu); inna wartość `level` to 400 przy `level`. Test planu: `StockLevelProductsPlanTest` (100 000 rekordów w tabeli tymczasowej, plan bez wyłączania skanów:
  strona, kolejna strona i licznik czytają indeks poziomu, bez `Seq Scan`).
  Panel (`/inventory?level=`): `Select` „Poziom” (Wszystkie, Bez stanu, Niski stan) wyłącza i czyści wyszukiwanie oraz kategorię
  z opisem „Filtr poziomu nie łączy się z wyszukiwaniem ani kategorią.”, wysyła tylko `level` i `perPage`, a wiersze wariantów
  na poziomie filtra oznacza z `matchesLevel`.
- Filtr `productId=<uuid>` (karta „Ceny i stany” w formularzu produktu, `docs/features/admin-features/spec.md`):
  odpowiada jednym produktem (także szkicem) ze wszystkimi wariantami i ich stanami (`matchesLevel: false`), przez
  `ProductDirectory::describe` (Catalog `ListProductVariants` z `includeDrafts`), bez stronicowania: `next: null`, a
  `total` pierwszej strony to `{value: 1, capped: false}`. Nieznany produkt to pusta lista z `total` 0. `productId`
  wyklucza `q`, `category`, `level`, `sort` i `after` (400 z naruszeniem przy każdym z tych pól, „Filtr produktu nie
  łączy się z wyszukiwaniem, kategorią, poziomem, sortowaniem ani kursorem.”); `productId`, który nie jest UUID-em, to
  400 przy `productId`.
- Uprawnienie `MANAGE_STOCK` sprawdza `StockVoter` w `Inventory_Infrastructure` na podstawie ról
  `AuthenticatedStaffMember`. `support` i `marketing` dostają 403.
- Aktor (`sub` i nazwa) pochodzi z tokena, nigdy z treści żądania.
- Uprawnienie jest sprawdzane przed treścią i wariantem. Identyfikator, który nie jest UUID: 404; treść, która nie
  jest poprawnym JSON-em: 400; treść inna niż JSON: 415. Typy ścisłe, bez rzutowania (liczba w napisie, ułamek: 422).
  Oba klucze treści są wymagane (`note` może być `null`).
- Stronicowanie list i historii: `perPage` 1–100 (domyślnie 25), `after` to nieprzezroczysty kursor z `next`.
  Zły kursor: 400. `occurredAt` i `updatedAt` w UTC (RFC 3339). Identyfikator aktora nie jest zwracany.

## Sklep (`apps/store`)

- Dostępność listy pochodzi z oferty produktów (`GET /api/v1/product-offers`, `docs/features/cart/spec.md`):
  `ProductTile` pokazuje etykietę „Dostępny”, „Ostatnie sztuki” albo „Niedostępny” według `level` z API; przy błędzie
  ofert kafelki są bez etykiety, a błąd trafia do logu serwera.
- Produkty niedostępne zostają na liście, bez zmian w Elasticsearch.
- Nowy poziom dostępności jest widoczny w sklepie po obsłużeniu zdarzenia (purge w Varnishu i rewalidacja strony
  produktu), w sekundach. Rozstrzyga rezerwacja, nie widok sklepu.

## Panel (`apps/admin`)

- Pozycja menu „Stany magazynowe” i trasa `/inventory`.
- Lista (H1 „Stany magazynowe”, okruszki „Pulpit › Katalog › Stany magazynowe”, standard listy panelu:
  `docs/features/admin-design/spec.md`, układ Product Stocks z Paces): wyszukiwanie po nazwie produktu albo dokładnym SKU (od 2 do 100 znaków po przycięciu regułą tekstu, bez znaków sterujących, z opóźnieniem), filtr
  kategorii `CategoryCombobox` (z podkategoriami), filtr „Magazyn” (wszystkie albo jeden; wybór magazynu zeruje poziom
  i blokuje jego filtr z podpowiedzią, wybór poziomu zeruje magazyn), `Select` „Sortuj” produktów („Nazwa A–Z”, „Nazwa Z–A”, „Ostatnio
  zmienione”, „Najdawniej zmienione”; nazwa jest w wierszu grupy, więc nagłówki kolumn nie mają `aria-sort`), rozmiar
  strony 10, 25 albo 50 produktów (domyślnie 10; do API idzie zawsze) i „Wyczyść filtry”. Wyszukiwanie, kategoria,
  magazyn, kolejność i rozmiar strony są w adresie (`q`, `category`, `warehouse`, `sort`, `perPage`; domyślne `name` i 10 nie są zapisywane,
  a `sort` do API idzie tylko, gdy to nie `name`). Stronicowanie „następna/poprzednia” po kursorach, strona to produkty, a „Pokazano produkty X–Y” liczy
  produkty niezależnie od liczby wariantów. Lista jest pogrupowana po produkcie: wiersz produktu (miniatura 42 px i nazwa pogrubiona) bez
  akcji, a pod nim wiersz na wariant z etykietą wariantu („Wariant domyślny” dla pustej) i linią „SKU: …”. Kolumny: wariant, fizycznie,
  zarezerwowane, dostępne, w drodze (od 1024 px), poziom (etykieta `Badge`: Dostępny, Ostatnie sztuki, Niedostępny), akcje.
  W zakresie magazynu: wariant, fizycznie (w magazynie), w drodze (do magazynu), „Stan fizyczny” (Na stanie, Niski stan,
  Brak), akcje; zarezerwowane i dostępne są ukryte, bo rezerwacje nie należą do magazynu. Zapis stanu w zakresie
  magazynu odświeża stronę. Zmiana zakresu magazynu pokazuje stan ładowania tabeli zamiast wierszy poprzedniego zakresu. Eksport CSV z listy
  nie zawęża się do magazynu: plik ma już wiersz na SKU i każdy magazyn (`docs/features/csv-transfer/spec.md`), a przy
  wybranym magazynie obok przycisku stoi „Eksport CSV obejmuje wszystkie magazyny.”. Filtr magazynu ma stan błędu wczytania z „Spróbuj ponownie”; wartość
  `warehouse` w adresie, która nie jest UUID, nie zawęża listy. Wariant bez rekordu
  stanu: „—” w liczbach i w komórce poziomu, bez etykiety poziomu. Poniżej 1024 px zarezerwowane jest linią komórki wariantu.
  Błąd przy zmianie zapytania ukrywa tabelę i pager do udanego ponowienia; 403 nie ma ponowienia. Stan zapisany z odpowiedzi
  API jest nakładką nad stroną z listy, więc odświeżenie, także spóźnione, nie przywraca starego stanu.
- „Przyjęcie”, „Korekta” i „Historia” to przyciski ikon wiersza wariantu z nazwą dostępną „Przyjęcie: <produkt> / <wariant>”;
  okna (`Dialog`) pokazują nazwę produktu z etykietą wariantu i mieszczą się w 375 px.
- „Przyjęcie” i „Korekta” tylko dla ról `admin` i `warehouse` (role z `/api/v1/admin/me`; API sprawdza niezależnie).
  Fokus trafia w pierwsze pole po otwarciu okna (także klawiaturą), po błędzie w pole z błędem albo na komunikat okna, a po
  zapisie okno się zamyka, pojawia się toast i fokus wraca na przycisk wiersza.
  - Przyjęcie: magazyn (combobox, P2 w `docs/features/warehouses/spec.md`), ilość całkowita i notatka; przycisk „Przyjmij”; toast „Przyjęto N szt.: <produkt> / <wariant>”. Klucz (UUID)
    powstaje przy otwarciu okna i jest używany ponownie przy ponowieniu tego samego zapisu po błędzie sieci; nowe okno to
    nowy klucz.
  - Korekta: magazyn z jego bieżącym stanem, stan policzony w nim (liczba całkowita), powód z listy (Inwentaryzacja, Uszkodzenie, Zaginięcie, Inne), notatka
    (wymagana przy „Inne”), wersja z wiersza; przycisk „Zapisz korektę”; toast „Stan skorygowany: <produkt> / <wariant>”.
  - 409 korekty po `type`: `correction-below-reserved`: `detail` z API; każdy inny (`stock-modified`): panel odświeża
    bieżącą stronę i pokazuje „Stan został w międzyczasie zmieniony – odśwież”. 409 klucza przyjęcia: `detail` z API (409 klucza też odświeża bieżącą stronę); 422: komunikat naruszenia przy polu.
- „Historia” (okno `Dialog`, dla każdego pracownika): wpisy od najnowszych, „Pokaż więcej”, etykiety typów (Przyjęcie,
  Korekta, Rezerwacja, Zwolnienie, Zatwierdzenie), powodów i źródeł (Pracownik, Dane demo, System). Tabela ma 11 kolumn
  w przewijanym regionie dostępnym z klawiatury; poniżej 1024 px zostają Data, Rodzaj, Zmiana fizycznego i Stan fizyczny
  po zmianie, a reszta jest liniami komórki daty.

## Scenariusze błędów

| Sytuacja | Wynik |
|---|---|
| Przyjęcie lub korekta przez `support` albo `marketing` | 403; w panelu brak przycisków |
| Ponowione przyjęcie z tym samym kluczem i treścią | 200, stan zwiększony raz |
| Ten sam klucz przyjęcia z inną treścią lub dla innego wariantu | 409 |
| Przyjęcie, korekta lub historia nieznanego wariantu (także identyfikator produktu) | 404 |
| Korekta z nieaktualnego widoku | 409, bez nadpisania |
| Korekta poniżej stanu zarezerwowanego | 409 z liczbą zarezerwowanych |
| Przyjęcie ponad 1 000 000 sztuk stanu | 422 |
| Rezerwacja przy niedoborze dowolnej linii | `InsufficientStock` z listą braków, nic nie zarezerwowane |
| Ponowione `ReserveStock` z tym samym kluczem i liniami | aktualny status rezerwacji, bez zmiany stanów |
| Ten sam klucz rezerwacji z innymi liniami | `ReservationKeyReused` |
| Zatwierdzenie zwolnionej albo zwolnienie zatwierdzonej | `ReservationStateConflict` |
| Błąd zapisu historii | cała transakcja wycofana, stan bez zmian |
| Błąd endpointu dostępności w sklepie | lista bez etykiet dostępności |

## Kryteria akceptacji

1. Dostępny = fizyczny − zarezerwowany. Niezmiennik `0 ≤ reserved ≤ physical ≤ 1 000 000` pilnuje domena i `CHECK`
   w bazie.
2. Przyjęcie zwiększa stan fizyczny. To samo `Idempotency-Key` zwiększa go dokładnie raz, także przy równoległych
   żądaniach; inna treść z tym kluczem to 409.
3. Korekta ustawia stan policzony z obowiązkowym powodem (notatka przy `other`). Poniżej zarezerwowanego: 409.
   Nieaktualna wersja: 409.
4. Rezerwacja jest „wszystko albo nic”, nie wygasa i jest idempotentna po kluczu; ponowienie zwraca aktualny status
   bez zmiany stanów. Zwolnienie i zatwierdzenie są idempotentne, niedozwolone przejścia dają 409.
5. Każda zmiana stanu tworzy w tej samej transakcji wpis historii ze stanem po operacji, źródłem i aktorem.
6. Przyjęcia i korekty wykonują tylko `admin` i `warehouse`; stany i historię widzi każdy pracownik z rolą personelu.
7. Sklep pokazuje poziom dostępności (próg „Ostatnie sztuki” 1–5 w API), nigdy liczby sztuk.
8. Kryteria współbieżności C1–C6 przechodzą na prawdziwym PostgreSQL w CI.
9. Po `make seed` każdy wariant demo ma rekord stanu z `product_id`; po zdarzeniu Catalog i po
   `inventory:stock-records:sync` każdy wariant produktu ma rekord z `product_id`.
10. Catalog i Pricing nie zależą od Inventory; Deptrac odrzuca zależności spoza reguł Inventory.
11. Przechodzą `make -C apps/api check`, `make -C apps/api test`, `check` i `test` sklepu i panelu oraz `make e2e`.

## Testy

### Współbieżność (integracyjne, PostgreSQL)

Część `make -C apps/api test`, więc działają w CI. Każdy uczestnik to osobny proces (`pcntl_fork`, rozszerzenie jest
w obrazie API) z własnym jądrem i połączeniem do bazy, otwieranym po forku. Wspólny start przez barierę na advisory
locku PostgreSQL. Uczestnicy wywołują handlery aplikacji (komendy na `command.bus`), nie endpointy. Każdy scenariusz
w 5 rundach; po każdej rundzie niezmiennik: `reserved` = suma linii aktywnych rezerwacji, `physical` = suma
`physical_delta` historii, `available ≥ 0`.

| ID | Scenariusz | Oczekiwany wynik |
|---|---|---|
| C1 | 20 rezerwacji po 1 szt. (różne klucze), stan M = 7 | dokładnie 7 sukcesów i 13 `InsufficientStock`, żadnych innych błędów; `reserved` = 7, `available` = 0; 7 wpisów `reservation` |
| C2 | 10 rezerwacji `[A:1, B:1]`, połowa z liniami w odwrotnej kolejności; A = 5, B = 3 | dokładnie 3 sukcesy; A i B mają `reserved` = 3; zero zakleszczeń i błędów innych niż `InsufficientStock` |
| C3 | 10 procesów, ten sam klucz i linie rezerwacji | 1 rezerwacja, stan zmieniony raz, 10 identycznych wyników, 1 wpis na linię |
| C4 | 10 procesów, ten sam klucz przyjęcia | `physical` += q raz, 1 wpis, wszystkie wyniki to sukces |
| C5 | 10 procesów naraz zwalnia albo zatwierdza tę samą rezerwację | wygrywa jedno przejście; powtórzenia tego przejścia: sukces bez zmian; przeciwne: `ReservationStateConflict`; stan spójny z wygranym przejściem |
| C6 | korekty w dół (na tej samej wersji) równolegle z rezerwacjami | zapisana co najwyżej jedna korekta, nigdy poniżej `reserved`; pozostałe: `StockModifiedConcurrently` albo `CorrectionBelowReserved`; `physical ≥ reserved ≥ 0` w każdym stanie historii |

### Pozostałe

- Architektura: Deptrac z regułami `Inventory_Infrastructure → Catalog_Application`,
  `Inventory_Infrastructure → Backoffice_Application`, `Inventory_UI → Backoffice_Application`; zakazane (brak reguły,
  Deptrac zgłasza błąd): `Catalog_* → Inventory_*`, `Pricing_* → Inventory_*`, `Inventory_* → Pricing_*`,
  `Inventory_Domain → Catalog_*`, `Inventory_Application → Catalog_Domain`,
  `Inventory_Domain → Backoffice_Application`, `Inventory_Application → Backoffice_Application`,
  `Inventory_Infrastructure → Backoffice_Infrastructure`.
- Domena i aplikacja (TDD, adaptery in-memory): metody `StockItem` i limity, `AvailabilityLevel` na granicach 0/1/5/6,
  korekta bez zmiany, poniżej zarezerwowanego, wersja; `Reservation` (walidacja linii, przejścia, powtórzenia);
  handlery: idempotencja przyjęcia i rezerwacji (także ponowienie po zwolnieniu i zatwierdzeniu zwraca aktualny
  status), `InsufficientStock` z pełną listą braków, „wszystko albo nic”.
- Integracyjne (PostgreSQL): blokady i `ON CONFLICT`, wymuszony błąd zapisu historii wycofuje zmianę stanu,
  `GetStockLevels` dla 4800 id jednym zapytaniem, indeks unikalny klucza przyjęcia, `CHECK` odrzucający
  bezpośredni SQL łamiący niezmiennik, adaptery zapytań Catalog dla Inventory, lista panelu z wariantami na wielu
  stronach, migracja na danych sprzed zmiany (stan, linia rezerwacji, wpis historii i klucz przyjęcia wskazują
  wariant domyślny), seed i reset (także wariant bez wzorca). Testy poza migracją używają wariantów o `id` różnym
  od `id` produktu.
- Funkcjonalne API: każdy endpoint z przypadkami 200/201, 400, 401 (bez tokena i z tokenem `shop`), 403 (`support`,
  `marketing` przy POST), 404, 409, 415, 422.
- Vitest (kafelek z ofertą i etykiety poziomów opisuje `docs/features/cart/spec.md`): panel – widok
  stanów, dialogi przyjęcia (ponowne użycie klucza) i korekty (notatka przy „Inne”), 403, 409, 422, historia.
- E2E: pracownik `warehouse` przyjmuje towar dla wariantu produktu demo ze stanem 0 (wiersz po nazwie produktu
  i etykiecie wariantu), sklep pokazuje „Dostępny” (oczekiwanie do 70 s).

## Ryzyka i ograniczenia

- Popularny wariant szereguje rezerwacje na jednym wierszu; przepustowość zależy od długości transakcji, a wywołanie
  w transakcji Ordering wydłuża blokadę. Wydajność nie jest potwierdzona testami obciążeniowymi.
- Wersja rośnie przy każdej rezerwacji, więc korekta w trakcie ruchu częściej kończy się 409.
- Historia rośnie o 2–3 wpisy na linię zamówienia, bez partycjonowania w MVP.
- Sklep pokazuje dostępność z opóźnieniem obsługi zdarzenia (sekundy; utracone unieważnienie: do 1 h) i wykonuje
  dodatkowe wywołanie API na stronę listy (obok kategorii, produktów i cen).
