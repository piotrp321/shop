# STOCK-TRANSFERS: przesunięcia międzymagazynowe

Issue: #1364. Magazyny, stan per magazyn i historia ruchów: `docs/features/warehouses/spec.md`
i `docs/features/inventory/spec.md`.

Model, statusy, wpływ na stany, współbieżność, idempotencję, uprawnienia, API i panel właściciel przyjął 2026-12-11,
ze zmianami: do 1000 pozycji w przesunięciu, wyszukiwanie wariantu w formularzu po SKU i nazwie produktu, generator
tworzy 1000 przesunięć, wyłącznie istniejące mechanizmy idempotencji, blokad, uprawnień i komponenty panelu.

## Cel

Pracownik magazynu przesuwa towar z magazynu A do magazynu B. Stany i historia ruchów pozostają spójne, a towar w
drodze nie jest dostępny do sprzedaży.

Poza zakresem: częściowe przyjęcie i rozbieżności przy przyjęciu, rezerwacja towaru na etapie utworzenia, dokumenty
WZ i PZ, edycja przesunięcia po utworzeniu, eksport listy przesunięć.

## Decyzje (przyjęte 2026-12-11)

**T1. Agregat.** `StockTransfer` w module Inventory (bez nowego modułu): numer (`MM-000123`), magazyn źródłowy
i docelowy (różne), 1–1000 pozycji `{wariant, ilość 1–1 000 000}` z wariantem najwyżej raz, notatka, status, wersja,
autor i czas każdego przejścia. Pozycja ma kopię SKU, nazwy produktu i etykiety wariantu z chwili utworzenia.
Stan dalej prowadzi `StockItem` per wariant (D1 magazynów).

**T2. Statusy i wpływ na stany: towar w drodze nie jest dostępny.**

| Przejście | Stan |
|---|---|
| utworzenie → `created` | bez zmian |
| `created` → `in_transit` (wydanie) | źródło −q i suma −q; ruch `transfer_out` w źródle |
| `in_transit` → `received` (przyjęcie) | cel +q i suma +q; ruch `transfer_in` w celu |
| `created` → `cancelled` | bez zmian |
| `in_transit` → `cancelled` | źródło +q i suma +q; ruch `transfer_in` w źródle |

- Niezmienniki stanu bez wyjątków: suma magazynów = `physical`, `0 ≤ reserved ≤ physical`, magazyn `≥ 0`.
- Wydanie każdej pozycji wymaga `q ≤ physical źródła` i `q ≤ physical − reserved` (dostępność z rezerwacjami). Gdy
  choć jedna pozycja nie spełnia warunku, nic się nie zmienia, a odpowiedź (409) wymienia wszystkie braki.
- Utworzenie nie sprawdza stanu: formularz pokazuje stan fizyczny źródła, a regułę egzekwuje wydanie pod blokadą.
- Przyjęcie i anulowanie w drodze podlegają limitowi stanu wariantu (1 000 000 szt.) jak każde przyjęcie: gdy
  przyjęcia w czasie drogi wyczerpały limit, przejście daje 422, a przesunięcie czeka w drodze na zmniejszenie stanu
  korektą (bez rezerwowania limitu na sztuki w drodze).
- Ruchy mają referencję numeru przesunięcia i autora przejścia. Rezerwacje, sklep, oferta i plan pobrania bez zmian.

**T3. Współbieżność.** Przejście blokuje wiersz przesunięcia (`FOR UPDATE`), potem stany wariantów
`lockManyWithWarehouses` rosnąco po `variant_id`: ta sama kolejność co przejście rezerwacji, więc bez zakleszczeń.
Przejście z widoku podaje `version` (nieaktualna: 409). Przejście niedozwolone z bieżącego statusu, także powtórzone:
409.

**T4. Idempotencja utworzenia.** Nagłówek `Idempotency-Key` (reguła klucza przyjęcia). Ponowienie z tą samą treścią:
200 i to samo przesunięcie; z inną treścią: 409. Równoległe ponowienia zapisują jedno (unikalny indeks klucza).

**T5. Uprawnienia.** Tworzą i zmieniają pracownicy z uprawnieniem `inventory.stock.change`. Odczyt: `inventory.stock.view`.

**T6. Usunięcie wariantu.** Wariant z pozycją przesunięcia `created` albo `in_transit` jest „w użyciu” dla Catalog
(jak wariant ze stanem), więc nie da się go usunąć, dopóki przesunięcie się nie zakończy (`QueryBusVariantStockFactsTest`).
Catalog czyta najpierw otwarte przesunięcia, potem stany: przesunięcie zakończone między odczytami jest już w stanie.
Utworzenie sprawdza wariant bez blokady Catalogu, więc przesunięcie utworzone w chwili usunięcia wariantu może
wskazywać wariant bez stanu: wydanie odmawia go jako braku (409), a przesunięcie da się anulować; stany się nie
zmieniają.

## API

| ID | Wymaganie | Sprawdzenie |
|---|---|---|
| A1 | `POST /api/v1/admin/stock-transfers` z `Idempotency-Key` i `{sourceWarehouseId, destinationWarehouseId, note, lines: [{variantId, quantity}]}` daje 201 ze szczegółem (T4: ponowienie 200 albo 409). Błędy pól (422 z polem): nieznany magazyn, ten sam magazyn, 0 albo ponad 1000 pozycji, powtórzony wariant, ilość poza 1–1 000 000, nieznany wariant (`lines[i].variantId`). `support`, `marketing`: 403. | `StockTransfersEndpointTest` |
| A2 | `GET /api/v1/admin/stock-transfers?status=&warehouseId=&after=&perPage=` zwraca przesunięcia od najnowszego (keyset po numerze), z filtrem statusu i magazynu (źródłowy albo docelowy). | `StockTransfersEndpointTest` |
| A3 | `GET /api/v1/admin/stock-transfers/{id}` zwraca szczegół z pozycjami, autorami i czasami przejść; nieznane: 404. | `StockTransfersEndpointTest` |
| A4 | `POST /api/v1/admin/stock-transfers/{id}/status-changes {transition: dispatch\|receive\|cancel, version}` wykonuje przejście T2 i zwraca szczegół. Brak stanu przy wydaniu: 409 z listą `shortages [{variantId, sku, requested, available}]`. | `StockTransferTest`, `StockTransfersEndpointTest` |
| A5 | Historia stanu wariantu pokazuje ruchy `transfer_out` i `transfer_in` z magazynem i numerem przesunięcia. | `StockTransfersEndpointTest` |
| A6 | Wyszukiwanie listy stanów (`q`) znajduje produkt także po dokładnym SKU wariantu według reguły SKU (jak po kodzie produktu); gdy tekst jest kodem jednego produktu i SKU wariantu innego, znajduje oba. Wariant listy stanów ma pole `sku`. Lista stanów korzysta z wyszukiwania listy produktów Catalog, więc lista produktów panelu też znajduje produkt po SKU. | `BackofficeProductsEndpointTest` |

## Spójność i współbieżność

| ID | Scenariusz | Oczekiwany wynik |
|---|---|---|
| K1 | Wydanie, przyjęcie, anulowanie w każdym statusie. | suma = magazyny, `physical` = suma `physical_delta` historii |
| K2 | Równoległe wydania przesunięć z tego samego źródła razem z rezerwacjami tych wariantów. | żaden magazyn < 0, `reserved ≤ physical`, wydania ponad stan dostają 409, K1 |
| K3 | Równoległe wydanie i anulowanie tego samego przesunięcia; przyjęcie i anulowanie przesunięcia w drodze. | jedno przejście wygrywa, drugie 409; ruchy dokładnie jednego |

Scenariusze K1–K3 i równoległe ponowienia utworzenia (T4) sprawdza `StockTransferConcurrencyTest` (procesy
równoległe na PostgreSQL), reguły przejść i wydania `StockTransferTest`.

## Panel

Wzorzec Paces Minimal na istniejących komponentach panelu (`admin-patterns`).

- **Lista** `/stock-transfers` (menu Magazyn, po „Stanach magazynowych”; układ Purchased Orders z Paces): numer, trasa
  źródło → cel, pozycje, data utworzenia (dzień i godzina w dwóch liniach), sztuki, status; filtr statusu i magazynu; „Nowe przesunięcie” z `inventory.stock.change`.
- **Formularz** `/stock-transfers/new` (jedna karta „Utwórz przesunięcie” jak Create Order z Paces; zapis we wspólnym
  pasku zapisu panelu zamiast przycisków w karcie, jak w pozostałych formularzach): comboboxy magazynów, wyszukiwanie wariantu po nazwie produktu albo SKU (lista
  stanów, A6), wybór i pozycje z SKU wariantu, pozycje z ilością i stanem fizycznym w źródle (wydanie sprawdza jeszcze rezerwacje).
- **Szczegół** `/stock-transfers/:id` (układ Order Details z Paces: karta z numerem, datą, statusem i akcjami po lewej,
  karty magazynu źródłowego, docelowego i notatki po prawej): pozycje z wierszem „Razem”, przebieg (utworzone, wydane, przyjęte, anulowane: kto i kiedy),
  akcje „Wydaj”, „Przyjmij”, „Anuluj” w oknie potwierdzenia; 409 braków pokazuje listę braków.

## Dane demo

Krok `demo-data:stock` po stanach i ruchach zamówień tworzy 1000 przesunięć między magazynami wariantów: 70%
przyjętych, 10% w drodze, 10% utworzonych, 10% anulowanych (połowa po wydaniu), 1–20 pozycji po 1–3 sztuki, różne
magazyny i daty z pierwszych 80 dni okna generatora. Wariant bierze udział z jednego swojego magazynu, a jego pozycje
razem nie przekraczają ani udziału tego magazynu, ani najmniejszej dostępnej ilości w całej historii wariantu, więc
żaden stan historii nie ma fizycznego poniżej zarezerwowanego. Ruchy wydania i przyjęcia (źródło `seed`, odniesienie
`MM-…`) zmieniają magazyny i stany, a wartości po ruchach są przeliczone, więc `demo-data:verify` (suma magazynów
i historia) przechodzi; sprawdza to `OrderStepsTest`. Pula wariantów kroku ma na profilu `server` do 30 mln wierszy, więc
żadne zapytanie nie czyta jej raz na kandydata ani raz na pozycję; `StockTransfersPoolScaleTest` wykonuje krok na puli
200 tys. wariantów z limitem 30 s.

## Persystencja

- `inventory_stock_transfer`: `id`, `number` (identity, unikalny), `status`, magazyny (FK), `note`,
  `idempotency_key` (unikalny), liczba pozycji i sztuk, `version`, czasy i autorzy przejść; indeksy
  `(status, number)`, `(source_warehouse_id, number)`, `(destination_warehouse_id, number)`.
- `inventory_stock_transfer_line`: PK `(transfer_id, variant_id)`, ilość, kopia SKU, produktu i etykiety; indeks
  `variant_id` (T6).
- Zapis i odczyt przez DBAL, rekordy tylko jako definicja schematu (jak reszta Inventory).
