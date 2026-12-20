# ORDER-MANAGEMENT: obsługa zamówień w panelu i historia klienta

Punkt 7 „Zakresu MVP” z `docs/vision.md` (zamówienia ze statusami: nowe → opłacone → wysłane → dostarczone, plus
anulowanie i zwrot) i ścieżka E2E nr 2 (logowanie klienta przez Keycloak → historia zamówień).

Issues: #92, #1212 (ORDER-PROCESS: anulowanie `new`, przyjęcie zwrotu na stan)
Zakres: `apps/api/src/Ordering`, `apps/api/src/Payment/Infrastructure/Ordering`, `apps/api/tests/Unit/Ordering`, `apps/api/tests/Integration/Ordering`, `apps/api/tests/Functional/Ordering`, `apps/api/tests/Integration/Payment`, `apps/api/tests/Functional/Payment`, `apps/api/deptrac.yaml`, `apps/api/config/packages/nelmio_api_doc.yaml`, `apps/api/config/packages/test_messaging/messenger.yaml`, `apps/api/phpunit.dist.xml`, `infra/docker-compose.yml`, `apps/api/openapi.json`, `apps/api/openapi-admin.json`, `apps/store/src/api/schema.d.ts`, `apps/admin/src/api/schema.d.ts`, `apps/admin/src/orders`, `apps/admin/src/router/index.ts`, `apps/admin/src/layout/AppMenu.vue`, `apps/admin/tests/AppMenu.test.ts`, `apps/admin/tests/router.test.ts`, `apps/store/src/account`, `apps/store/app/konto`, `apps/store/app/api/account`, `apps/store/src/api/client.ts`, `apps/store/src/api/client.test.ts`, `apps/store/src/checkout/PaymentConfirmation.tsx`, `apps/store/src/checkout/PaymentConfirmation.test.tsx`, `e2e/support`, `docs/vision.md`, `apps/api/CLAUDE.md`, `apps/admin/CLAUDE.md`, `apps/store/CLAUDE.md`, `docs/features/payment/spec.md`, `docs/features/checkout/spec.md`

**Zależność od PAYMENT (#91) i CHECKOUT (#90).** Zamówienie (`Order`, Ordering) ma statusy `new`, `paid`,
`cancelled`, wersję (optimistic locking), rezerwację stanów o kluczu `orderId` i przejścia jako metody agregatu
(`markPaid`, `expireUnpaid`). Inventory ma `CommitReservation(reservationKey)` (aktywna → zatwierdzona: `physical`
i `reserved` maleją; już zatwierdzona → bez zmian; zwolniona → `ReservationStateConflict`) i
`ReleaseReservation(reservationKey)` (`docs/features/inventory/spec.md`). Ordering zatwierdza i zwalnia rezerwację
przez port `StockReservations` (`commit`, `release`).

## Cel i zakres

- Pracownik panelu przegląda zamówienia (lista z filtrem statusu, filtrem zwrotów do wykonania i wyszukiwaniem,
  szczegóły z historią statusów) i zmienia ich status: wysłane, dostarczone, anulowanie, zwrot. Każda zmiana wskazuje
  wersję zamówienia z widoku (optimistic locking) i zapisuje pracownika z tokena.
- Wysyłka zatwierdza rezerwację stanów (towar schodzi z magazynu), anulowanie przed wysyłką ją zwalnia. Przy wysyłce
  pracownik może wpisać numer przesyłki; numer dodaje się, poprawia i usuwa także po wysyłce (sekcja „Numer
  przesyłki”).
- Anulowanie opłaconego zamówienia i zwrot towaru zakładają zwrot pieniędzy do wykonania z terminem; pracownik
  oznacza go jako wykonany (sam zwrot jest ręczny, poza systemem).
- Pracownik anuluje też zamówienie nieopłacone (`new`); rezerwacja i użycie kodu wracają jak przy wygaśnięciu (P2).
- Magazyn przyjmuje na stan sztuki zwróconego zamówienia, które nadają się do sprzedaży, osobno od rejestracji zwrotu
  i od zwrotu pieniędzy (P4, „Przyjęcie zwrotu na stan”).
- Klient zalogowany widzi w sklepie historię swoich zamówień i szczegóły każdego z nich.
- Klient dostaje e-maile o wysyłce, anulowaniu przez pracownika i przyjęciu zwrotu.
- Znaczniki wysłanych e-maili wychodzą z agregatu `Order` (bez podnoszenia wersji) i chronią przed równoległym
  wysłaniem tej samej wiadomości.

Poza zakresem:
- integracje z kurierami, statusy przesyłki ze śledzenia i etykiety, faktury (`docs/vision.md`, „Poza zakresem”);
  numer przesyłki wpisuje pracownik ręcznie (sekcja „Numer przesyłki”, `docs/features/delivery/spec.md`);
- zwrot pieniędzy u dostawcy płatności (dostawcy są udawani); system tylko śledzi zwrot ręczny (P3);
- zwroty płatności oznaczane przez Payment (po terminie, po anulowaniu, podwójne) opisuje
  `docs/features/payment/spec.md`, „Zwroty płatności w panelu”; tu tylko zwroty Ordering;
- edycja pozycji, ilości i metody dostawy zamówienia (dane kontaktowe, adres, punkt odbioru i dane do faktury przed wysyłką: `docs/features/order-edit/spec.md`);
- anulowanie zamówienia przez klienta w sklepie;
- przyjęcie na stan w kilku częściach (jedno przyjęcie na zwrot) i zwrot towaru bez rejestracji zwrotu;
- historia zamówień gościa (zamówienie gościa nie jest wiązane z kontem, CHECKOUT P10);
  status zamówienia gościa pod trwałym linkiem: CUSTOMER-ACCOUNT (#776);
- płatność zamówienia z historii (P8);
- zamówienia w danych demo (P11).

## Decyzje

Decyzje użytkownika:

| # | Decyzja |
|---|---|
| P1 | Zwrot to zwrot towaru, rejestrowany przez pracownika po odebraniu paczki: z `delivered` i z `shipped` (paczka wróciła niedoręczona). Pracownik podaje, ile sztuk każdej pozycji wróciło (0 do ilości z zamówienia, co najmniej jedna sztuka w sumie); bez listy wraca całe zamówienie (`docs/features/invoicing/spec.md`, F8). Zamówienie ma wiele zwrotów (`docs/features/post-sale/spec.md`, „Zwroty zamówienia”): z `shipped` jeden, całego zamówienia; z `delivered` kolejne zwroty sztuk jeszcze niezwróconych, a status `returned` dopiero, gdy wróciły wszystkie. |
| P2 | Pracownik anuluje zamówienie `new` i `paid` (przed wysyłką), z notatką (P7). Anulowanie `new` robi to samo co wygaśnięcie (zwolnienie rezerwacji i użycia kodu rabatowego, usunięcie roszczenia limitu nieopłaconych zamówień), ale z aktorem `staff`, przyczyną `staff` i e-mailem „anulowane” bez obietnicy zwrotu; zwrotu pieniędzy w Ordering nie zakłada (nic nie zapłacono). Otwartą sesję płatności zamyka `payment:close-abandoned` (CronJob `order-expiry`, `docs/features/async-reliability/spec.md`, W6), a płatność wykonana po anulowaniu jest oznaczona do zwrotu w Payment (`order_cancelled`) i widoczna w panelu (`docs/features/payment/spec.md`, „Zwroty płatności w panelu”). Wysłanego nie da się anulować; wraca jako zwrot (P1). |
| P3 | Anulowanie przez pracownika i zwrot zakładają zwrot pieniędzy w zamówieniu: kwota (przy anulowaniu pełne brutto zamówienia z kosztem dostawy; przy zwrocie wartość zwróconych sztuk po rabacie, a koszt dostawy tylko przy zwrocie wszystkich sztuk; `docs/features/invoicing/spec.md`, D7), status „do wykonania” → „wykonany”, termin (chwila przejścia + 14 dni), data wykonania, pracownik i opcjonalna notatka. Pracownik oznacza zwrot jako wykonany; samo przekazanie pieniędzy jest ręczne, poza systemem. Lista zamówień ma filtr „Zwroty pieniędzy” (od najbliższego terminu, z oznaczeniem „Po terminie”). Właścicielem zwrotów wywołanych przez pracownika (anulowanie opłaconego zamówienia, zwrot towaru) jest Ordering; Payment jest właścicielem zwrotów płatności, których Ordering nie zna (po terminie, po anulowaniu, podwójne), z własnym ekranem w panelu (`docs/features/payment/spec.md`, „Zwroty płatności w panelu”). Trzeciego rejestru nie ma. |
| P4 | Ani rejestracja zwrotu (`returned`), ani wykonanie zwrotu pieniędzy nie zmieniają stanów. Po odbiorze paczki pracownik z `orders.restock` zapisuje w szczegółach zwróconego zamówienia, ile sztuk każdej pozycji nadaje się do sprzedaży (0 do zwróconej ilości pozycji); tylko te sztuki trafiają na stan przyjęciem Inventory (`ReceiveStock`). Jedno przyjęcie na zwrot; widać je w historii zamówienia i w historii ruchów stanu wariantu. Przyjęcie na stan nie oznacza zwrotu pieniędzy i odwrotnie. |
| P5 | E-mail do klienta: wysłane, anulowane przez pracownika, zwrot przyjęty. Dostarczone i wykonanie zwrotu pieniędzy bez e-maila. E-maile nie podają terminu zwrotu pieniędzy (termin pilnuje panel). |
| P6 | Podgląd zamówień: `orders.view`. Wysłane i dostarczone (także numer przesyłki): `orders.fulfil`; przyjęcie zwrotu na stan: `orders.restock`. Anulowanie: `orders.cancel`; zwrot (przyjęcie i wycena): `orders.return`; wykonanie zwrotu pieniędzy: `finance.refunds.manage`. Bez `orders.view` nie ma dostępu do zamówień. |
| P7 | Notatka przy zmianie: wymagana przy anulowaniu i zwrocie (1–500 znaków, jedna linia, tylko w panelu), opcjonalna przy wysyłce, dostarczeniu, wykonaniu zwrotu pieniędzy i przyjęciu zwrotu na stan. |
| P8 | Bez płatności z historii klienta (jak w PAYMENT): historia pokazuje „Czeka na płatność do 14:35” albo „Termin płatności minął”. |
| P9 | Wyszukiwanie w panelu: dokładny numer (`R-100001`, bez względu na wielkość liter), dokładny pełny e-mail (bez względu na wielkość liter) albo fragment (od 3 znaków) numeru, e-maila lub imienia i nazwiska; zakres dni złożenia (dni `Europe/Warsaw`); filtr statusu; od najnowszych albo w innej kolejności z `sort` (data złożenia albo kwota); stronicowanie po kursorach. |
| P10 | Historia klienta: lista od najnowszych, po 10 z „Pokaż więcej” (numer, data, status, kwota, liczba sztuk); szczegóły: pozycje, sumy, adres, daty kolejnych statusów. |
| P12 | Strona potwierdzenia płatności w sklepie dla anulowanego zamówienia mówi neutralnie „Zamówienie zostało anulowane.” (A3 daje `cancelled` także po anulowaniu przez pracownika); przyczynę podaje e-mail. Payment nie poznaje przyczyny anulowania. |
| P13 | Szczegóły zamówienia w panelu pokazują `paymentId` opłacającej płatności (sekcja „Zwrot pieniędzy” i dane płatności), żeby pracownik wiedział, którą płatność zwraca. Dostawca i transakcja: #221. |
| P14 | E-mail po zwrocie nie sugeruje, że klient odesłał towar (zwrot z `shipped` to paczka niedoręczona): „Zamówienie R-100001 wróciło do nas. Zwrócimy płatność.”. |
| P11 | Bez zamówień w danych demo: panel po `make seed` jest pusty, E2E tworzy własne zamówienia. |
| A1 | Przejścia jako metody agregatu `Order` z tabelą dozwolonych przejść w czystym PHP, bez `symfony/workflow`: domena nie zależy od frameworka, a Workflow wymagałby publicznego ustawiania statusu albo powielenia reguł poza domeną. `docs/vision.md` zmienia opis Ordering. |
| A2 | Historia statusów jest częścią agregatu `Order` (wpisy tylko dopisywane) i zapisuje się razem z zamówieniem w tabeli podrzędnej. |
| A3 | Payment nie poznaje nowych statusów. `OrderForPayment` zamiast `status` ma pole `statusForPayment` (`new`, `paid`, `cancelled`): status zamówienia z punktu widzenia płatności, z mapowaniem w Ordering (`shipped`, `delivered`, `returned` → `paid`). Payment zmienia tylko odczyt nazwy pola w adapterze. |
| A4 | Wysłanie e-maila nie podnosi wersji zamówienia: znaczniki wysyłki są w osobnej tabeli powiadomień poza agregatem, z zajęciem wysyłki na czas (lease), które chroni przed równoległym wysłaniem tej samej wiadomości; testy obejmują ponowienia. |

## Model (Ordering Domain)

### Statusy i przejścia

| Status | Etykieta (panel i sklep) |
|---|---|
| `new` | Czeka na płatność |
| `paid` | Opłacone (sklep); w panelu „Do wysłania”, bo obok stoi stan płatności „Opłacone” |
| `shipped` | Wysłane |
| `delivered` | Dostarczone |
| `cancelled` | Anulowane |
| `returned` | Zwrócone |

| Przejście | Z | Do | Kto | Skutek |
|---|---|---|---|---|
| opłacenie (`markPaid`) | `new` | `paid` | webhook płatności | — |
| wygaśnięcie (`expireUnpaid`) | `new` | `cancelled` (`payment_timeout`) | system | zwolnienie rezerwacji, potem zwolnienie użycia kodu rabatowego |
| `ship` | `paid` | `shipped` | pracownik | zatwierdzenie rezerwacji (`CommitReservation`), `OrderShipped` |
| `deliver` | `shipped` | `delivered` | pracownik | — |
| `cancel` | `new` | `cancelled` (`staff`) | pracownik | zwolnienie rezerwacji, zwolnienie użycia kodu, usunięcie roszczenia limitu nieopłaconych, `OrderCancelled`; bez zwrotu pieniędzy |
| `cancel` | `paid` | `cancelled` (`staff`) | pracownik | zwolnienie rezerwacji, zwrot pieniędzy do wykonania, `OrderCancelled`; użycie kodu zostaje |
| `return` | `shipped`, `delivered` | `returned` | pracownik | zwrot pieniędzy do wykonania, `OrderReturned`; użycie kodu zostaje |

- Użycie kodu rabatowego (`docs/features/discount-codes/spec.md`, D4, Q1, A4) zwalniają wygaśnięcie i anulowanie
  nieopłaconego zamówienia przez pracownika: po zwolnieniu rezerwacji port `DiscountCodeRedemptions::release(orderId)`
  (Pricing `ReleaseDiscountCodeUsage`, zagnieżdżony dispatch, idempotentny), także dla zamówienia bez kodu (bez
  skutku), potem zapis zamówienia i usunięcie roszczenia limitu nieopłaconych (`UnpaidOrderClaims::remove`).
  Anulowanie opłaconego zamówienia przez pracownika i zwrot towaru nie zwalniają użycia (zwrot pieniędzy jest już po
  rabacie). Kroki anulowania nieopłaconego zamówienia wybiera `ChangeOrderStatusHandler` według `Order::cancel()`
  (wynik mówi, czy zamówienie było opłacone).

- Enum `StaffTransition` (`ship`, `deliver`, `cancel`, `return`; tabela: `new` → `cancel`, `paid` → `ship`, `cancel`,
  `shipped` → `deliver`, `return`, `delivered` → `return`) i `OrderStatus::allowedStaffTransitions()` to jedyne
  miejsce reguły przejść. Przejście spoza tabeli: `OrderTransitionNotAllowed` (409, `TypedProblem`
  `order-transition-not-allowed`, „Tej zmiany nie można wykonać w obecnym statusie zamówienia.”).
- `markPaid` traktuje `shipped`, `delivered` i `returned` jak `paid`: ten sam `paymentId` → `alreadyPaid`, inny →
  `paidByAnotherPayment`. `expireUnpaid` dla każdego statusu poza `new` → `notApplicable`.
- `CancellationReason`: `payment_timeout`, `staff`.
- Nowe pola: `shippedAt`, `deliveredAt`, `returnedAt` (null do przejścia, `returnedAt` do zwrotu ostatnich sztuk;
  zwrot z `shipped` zostawia `deliveredAt` null), `refund` płatności po anulowaniu i lista zwrotów `returns` (P3, niżej). `paidAt` i `paymentId` zostają po anulowaniu i zwrocie. Kto wykonał przejście, mówi
  historia (bez osobnych pól).
- Agregat nie ma pól znaczników e-maili: są w tabeli powiadomień (A4, „E-maile”).
- Metody pracownika: `ship(StaffActor, ?note, now)`, `deliver(StaffActor, ?note, now)`, `cancel(StaffActor, note,
  now)`, `registerReturn(StaffActor, note, now, ?quantities, ?requestId)`, `completeRefund(StaffActor, ?note, now,
  ?returnId)`, `restockReturn(StaffActor, returnId, quantities, ?note, now)`. Notatka (`StaffNote`):
  tekst według reguły tekstu (`App\Shared\Domain\Text`, `docs/features/api-input-contract/spec.md`, „Etap 2: reguła
  tekstu”), jedna linia: bez znaków niedozwolonych (wszystkie znaki sterujące, także nowa linia, tabulator i C1,
  U+2028, U+2029 i tekst, który nie jest poprawnym UTF-8), szukanych w notatce w takiej postaci, w jakiej przyszła;
  brzegi przycięte z białych znaków Unicode i znaków niewidocznych (U+200B, U+2060, U+FEFF, U+00AD); 1–500 znaków po
  przycięciu. Wymagana przy `cancel` i `registerReturn` (P7); notatka bez znaku widocznego (same białe znaki, także
  NBSP, albo same znaki niewidoczne, np. U+200B, U+3164) to brak notatki: przy `cancel` i `registerReturn` „Notatka jest
  wymagana.”, przy pozostałych `null`; naruszenie to `InvalidOrderInput` (422). Żądania `ChangeOrderStatusRequest`
  i `CompleteRefundRequest` stosują tę samą regułę (limit długości liczony po tym samym przycięciu, „Notatka zawiera
  niedozwolone znaki.” przy `note`).

### Zwrot pieniędzy (P3)

- Value object `Refund {amount: Money, dueAt, completedAt: ?, completedBy: ?StaffActor, note: ?string}`; status
  „do wykonania” (`completedAt` null) albo „wykonany”.
- `cancel` opłaconego zamówienia zakłada `Refund` zamówienia z `amount = totals.gross`, a `registerReturn` dokłada
  `OrderReturn` (numer kolejny, sztuki, pracownik, notatka, zgłoszenie) z własnym `Refund` o `amount =
  returnRefund(quantities)`; oba z `dueAt = now + 14 dni` (`Order::REFUND_TIME = '+14 days'`). Anulowanie kończy cykl;
  zwrotów może być kilka (P1).
- Zwrócone ilości (`quantities`, lista `ReturnedQuantity {variantId, quantity}` albo `null` = wszystkie pozostałe sztuki):
  każdy wariant zamówienia najwyżej raz, 0 do pozostałych do zwrotu (zamówione minus zwrócone), pominięty wariant to 0,
  w sumie co najmniej jedna sztuka.
  Naruszenie to `InvalidReturnQuantities` (`InvalidInput`, 422 przy `lines[i].variantId`, `lines[i].quantity` albo
  `lines`): „Ten wariant nie należy do zamówienia.”, „Wariant może wystąpić na liście tylko raz.”, „Podaj liczbę sztuk
  od 0 do ilości z zamówienia.”, „Zwróć co najmniej jedną sztukę.”. Agregat zapisuje ilości każdej linii
  (`returnedQuantities()`, `null` przed zwrotem i przy zwrocie sprzed zapisu ilości, który oznacza całe zamówienie).
- `returnRefund(quantities)`: suma po liniach wartości (zwrócone wcześniej + teraz) minus wartości (zwrócone
  wcześniej), wartość `intdiv(2 × brutto linii × sztuki + ilość, 2 × ilość)` (brutto linii po rabacie, zaokrąglenie
  połówkowe w górę na linię), więc suma zwrotów pozycji nie przekracza jej wartości; plus brutto dostawy, gdy po tym
  zwrocie wróciły wszystkie sztuki
  (`docs/features/invoicing/spec.md`, D7). Liczy ją tylko agregat: zwrot i podgląd kwoty w panelu.
- `completeRefund`: płatność do zwrotu wskazanego zwrotu (`returnId`) albo po anulowaniu (`null`) → wykonana
  (`completedAt = now`, pracownik, notatka); brak takiej płatności albo już wykonana: `RefundNotPending` (409, `TypedProblem` `refund-not-pending`, „To zamówienie nie ma zwrotu do
  wykonania.”). Wykonanie nie zmienia statusu zamówienia i nie dopisuje wpisu historii statusów.
- `refundOverdue(now)`: zwrot do wykonania i `now > dueAt`; liczy API.

### Historia statusów (A2)

- `OrderStatusChange {from: ?OrderStatus, to, occurredAt, actor: StatusActor, note: ?string}`; `StatusActor` to
  `system`, `customer` (złożenie, także gość) albo `staff(staffId, username)`. Złożenie zapisuje wpis `null → new`,
  opłacenie `new → paid` (`system`), wygaśnięcie `new → cancelled` (`system`), przejścia z panelu aktora `staff`
  z notatką.

### Wersja i blokady

- Komendy pracownika najpierw blokują wiersz zamówienia (`OrderRepository::lock`, `PESSIMISTIC_WRITE` z odświeżeniem
  rekordu z identity map, jak koszyk), potem porównują `expectedVersion` z żądania z wersją odczytaną pod blokadą;
  różna → `OrderModifiedConcurrently` (409). Powtórzenie udanej zmiany z tą samą wersją jest więc 409
  (jak korekta stanu). Blokada przed Inventory sprawia, że równoległe zmiany z tą samą wersją (np. `ship`
  i `cancel`) idą po kolei, a druga kończy się 409, nigdy `ReservationStateConflict` z Inventory.
- Kolejność blokad: wiersz zamówienia, potem rezerwacja i stany (Inventory). `ExpireUnpaidOrderHandler` też zaczyna
  od `lock`, więc wygaśnięcie i zmiana z panelu nie zakleszczają się. Zwolnienie użycia kodu zmienia tylko wiersz
  użycia (bez blokady kodu), więc wygaśnięcie nie tworzy cyklu ze złożeniem (koszyk → kod → stany). Webhook (`MarkOrderPaid`) nie
  dotyka Inventory i zostaje przy wersji.
- Anulowanie `new` przez pracownika konkuruje z `markPaid` (webhook) i z wygaśnięciem. Wygaśnięcie też blokuje
  wiersz, więc idzie po anulowaniu i widzi `cancelled` (`notApplicable`). Webhook nie blokuje: przy anulowaniu
  trzymającym blokadę jego `UPDATE` z wersją czeka i przegrywa (`OrderChangedConcurrently` → 503, dostawca ponawia,
  ponowienie widzi `cancelled` i oznacza płatność do zwrotu `order_cancelled`); opłacenie zatwierdzone przed blokadą
  daje anulowaniu 409 konfliktu wersji (widok miał `new`). Pozostałe zmiany pracownika dotyczą zamówień opłaconych
  (`paid` i dalej), więc nie konkurują z `markPaid` ani z wygaśnięciem. Kolejny webhook dla wysłanego, dostarczonego, zwróconego albo
  anulowanego przez pracownika zamówienia nie zmienia go (`alreadyPaid`, `paidByAnotherPayment`, `orderCancelled`;
  Payment oznacza płatność do zwrotu: `payment_payment.refund_required_reason`).
- E-maile nie zmieniają zamówienia (A4), więc nie dają fałszywych 409.

## Komendy i zapytania (Ordering Application)

- `ChangeOrderStatus(orderId, transition, expectedVersion, note, staffId, staffUsername)` (`command.bus`, jedna
  transakcja) → `BackofficeOrderView`:
  - nieznane zamówienie albo id spoza UUID: `OrderNotFound` (404);
  - blokada, wersja, metoda agregatu;
  - `ship`: port `StockReservations::commit(orderId)` (adapter `CommandBusStockReservations` →
    Inventory `CommitReservation`, zagnieżdżony dispatch) przed zapisem zamówienia;
  - `cancel`: `StockReservations::release(orderId)` przed zapisem; przy zamówieniu nieopłaconym także
    `DiscountCodeRedemptions::release(orderId)` przed zapisem i `UnpaidOrderClaims::remove(orderId)` po nim;
  - błędy Inventory (`ReservationNotFound`, `ReservationStateConflict`) to błędy logiczne: 500, wycofanie całości;
  - zapis zamówienia z historią i zdarzeniem w outboxie.
- `CompleteRefund(orderId, expectedVersion, note, staffId, staffUsername)` (`command.bus`): blokada, wersja,
  `completeRefund`, zapis → `BackofficeOrderView`.
- `ListBackofficeOrders(status?, refund?, q?, after?, perPage, sort?, placedFrom?, placedTo?)` (`query.bus`, DBAL, bez blokad):
  - `q` (przycięte według reguły tekstu, także o spacje Unicode i znaki niewidoczne, najwyżej 254 znaki, dłuższe to 400): numer, gdy pasuje do `^[Rr]-[0-9]+$`; pełny adres e-mail (lokalna część, `@`,
    domena z kropką i ostatnim członem co najmniej 2 znaki, do 254 znaków); porównanie obu dokładne bez względu na
    wielkość liter (P9); inny tekst 3–100 znaków (także „jan@gm”) to fragment numeru, e-maila albo imienia i nazwiska
    bez względu na wielkość liter, `%` i `_` znaczą siebie (jeden indeks GIN trigram na `lower(number || U+001F || email ||
    U+001F || full_name)`, więc fragment nie przechodzi przez granicę pól; fragment, z którego pg_trgm nie wyciąga żadnego
    trygramu (np. `#!#`, `---`, `a--`), bierze kandydatów z indeksu GIN bigramów tego samego wyrażenia, a warunek
    dokładny zostaje; `a.b`, `ab-cd` i `@wp.pl` mają trygram i idą przez indeks trygramów); inaczej (krótszy, dłuższy, bez znaku widocznego, znak
    niedozwolony reguły tekstu) 400 przy `q`;
  - `placedFrom`, `placedTo` (`YYYY-MM-DD`, dni `Europe/Warsaw`, oba końce włącznie, zamieniane na chwile UTC; dzień zmiany
    czasu ma 23 albo 25 godzin); `placedFrom` po `placedTo` to 400 przy `placedTo`; łączą się ze `status`, `q` i sortem po
    dacie;
  - bez `refund`: sort z `sort` (zamknięta lista kluczy, `-` to malejąco): `-placedAt` (domyślny: `placed_at DESC,
    id DESC`), `placedAt`, `-total` i `total` (`total_gross`, potem `id` w tym samym kierunku); `refund=pending`: tylko
    zwroty do wykonania (zamówienia z niewykonaną płatnością po anulowaniu albo któregoś zwrotu: podsumowanie
    `pending_refund_amount` i `pending_refund_due_at` w `ordering_order`, zapisywane razem z zamówieniem), własny sort
    `pending_refund_due_at ASC, id ASC`, bez `sort` (łączy się ze `status` i `q`);
    `refund=overdue`: podzbiór `refund=pending` ze zwrotami po terminie (`pending_refund_due_at` < chwila odczytu, ścisło), ten
    sam sort i ten sam kursor (kursor strony `pending` prowadzi dalej `overdue` i odwrotnie), te same łączenia i
    odrzucenia; czyta ten sam częściowy indeks `(pending_refund_due_at, id)` jako zakres, licznik `total` jak przy `pending`;
  - połączenia, których nie obsługuje żaden indeks, to 400 z naruszeniem pola `sort`: `sort` z `refund=pending`
    albo `refund=overdue` i kwota (`-total`, `total`) z `q` albo zakresem dni; `refund=pending` i `refund=overdue`
    z zakresem dni to 400 przy polach dat; `refund` inny niż `pending` i `overdue` to 400 przy `refund`; klucz
    spoza listy to 400 przy `sort`;
  - `customerId` (`sub` konta sklepu, 1–255 znaków bez znaków sterujących, inaczej 400 przy `customerId`): tylko
    zamówienia tego klienta (`owner_type = 'customer'`), od najnowszego, po częściowym indeksie `(customer_id,
    placed_at DESC, id DESC)`; łączy się tylko ze `status`, a `q`, `sort`, `placedFrom`, `placedTo` i `refund` z nim to
    400 przy każdym z tych pól; ten sam kursor i `total` co lista (historia zamówień na karcie klienta panelu);
  - kursor keyset (base64url JSON `{s: klucz sortu, v: chwila albo kwota, i: id}`), `perPage` 1–100 (domyślnie 25), zły
    kursor albo kursor innego sortu 400 przy `after`;
  - element: `orderId, number, placedAt, status, email, fullName, totalGross, currency, itemCount, refund:
    {amount, dueAt, overdue} | null` (suma i najbliższy termin niewykonanych płatności do zwrotu), `paymentState`
    (sekcja „Stan płatności”), `deliveryMethodName` (kopia z zamówienia, `null` bez metody) i `pickup` (dostawa do
    punktu odbioru).
  - filtry `payment` (stan płatności) i `deliveryMethodId` (metoda dostawy z kopii w zamówieniu); `payment` nie łączy
    się z `refund`, a oba nie łączą się z `customerId` (400 przy polu).
- `GetBackofficeOrder(orderId)` → `BackofficeOrderView`: `customerId` (`sub` konta, `null` dla gościa), kontakt, adres, pozycje (z `grossBeforeDiscount`,
  `discountGross`, wartością po rabacie i kopią promocji `promotion {name, percentOff | amountOff, regularUnitGross} | null`),
  kopia kodu `discount {code, kind, value, amountGross} | null`, kopia rabatu koszykowego `cartPromotion {name, kind, value, amountGross} | null` i darmowej dostawy `freeDelivery {name} | null` (R14, `docs/features/promotions/spec.md`), sumy po rabacie, daty statusów,
  `paymentDeadline`, `cancellationReason`, `paidAt`, `paymentId` (P13), `version`, `history` (od najstarszego), `refund` płatności po anulowaniu (kwota, termin,
  `overdue`, wykonanie: data, pracownik, notatka), `returns` (każdy zwrot: numer, chwila, pracownik, notatka, sztuki,
  płatność jak `refund`, przyjęcie na stan, zgłoszenie), `returnRequests` (`docs/features/post-sale/spec.md`), przy
  pozycjach `returnedQuantity` i `returnableQuantity`, `statusTransitions` (`allowedStaffTransitions()` statusu).
- Reguły uprawnień (P6) to klucze `PermissionCatalog` w `#[IsGranted]` i `OrderVoter` (Ordering Infrastructure) tylko dla
  przejść statusu. Kontrolery szczegółów, zmiany statusu i wykonania zwrotu zwracają `allowedTransitions` =
  `statusTransitions` przefiltrowane przez `isGranted(CHANGE_ORDER_STATUS, transition)` oraz `canCompleteRefund` = zwrot
  do wykonania i `isGranted('finance.refunds.manage')`; panel nie liczy reguł.
- `ListCustomerOrders(customerId, after?, perPage)` → elementy `orderId, number, placedAt, status, totalGross,
  currency, itemCount, paymentDeadline, paymentDeadlinePassed`; sort `placed_at DESC, id DESC`, kursor jak wyżej,
  `perPage` 1–50 (domyślnie 10). `paymentDeadlinePassed` liczy API (zegar).
- `GetCustomerOrder(orderId, customerId)` → `CustomerOrderView` albo null (nieznane, cudze, gościa, id spoza UUID:
  jeden wynik). Pozycje z `grossBeforeDiscount`, `discountGross` i wartością po rabacie, `discount | null`, `cartPromotion | null` i `freeDelivery | null` jak w panelu,
  sumy po rabacie, zwrócona ilość pozycji (`returnedQuantity`, `null` przed zwrotem); bez kopii promocji (Q5). Bez historii, notatek, danych pracowników i zwrotu; daty: `placedAt`, `paidAt`, `shippedAt`,
  `deliveredAt`, `cancelledAt`, `returnedAt`, oraz `paymentDeadline` i `paymentDeadlinePassed`.
- `GetOrderForPayment`: pole `statusForPayment` (A3).

## E-maile (P5, A4)

### Treści

Klasy treści w `Ordering_Application` (jak `PaymentReceivedText`), testowane jednostkowo. Notatka pracownika nie
trafia do e-maila.

- `OrderShipped` → handler `SendOrderShipped`: „Zamówienie R-100001 wysłane”: powitanie, numer, „Zamówienie zostało
  wysłane na adres:”, adres, a po adresie „Sposób dostawy: <nazwa>” (gdy zamówienie ma metodę dostawy, także bez numeru
  przesyłki) oraz, tylko gdy pracownik wpisał numer, „Numer przesyłki: <numer>” i „Śledzenie przesyłki: <link>” (link
  tylko przy metodzie z szablonem). Zdarzenie `OrderShipped` nie niesie numeru: handler czyta go z zamówienia. Poprawienie
  numeru po wysyłce nie wysyła e-maila ponownie.
- `OrderCancelled` → `SendOrderCancelled` wybiera treść według `cancellationReason` zamówienia:
  `payment_timeout` → „Nie otrzymaliśmy płatności w terminie, więc anulowaliśmy zamówienie.”; `staff` → „Zamówienie R-100001 anulowane”: „Anulowaliśmy Twoje zamówienie. Zwrócimy
  płatność.” przy zamówieniu opłaconym (ma zwrot pieniędzy), „Anulowaliśmy Twoje zamówienie.” przy nieopłaconym.
- `OrderReturned` → `SendReturnReceived`: „Zamówienie R-100001 wróciło do nas”: „Zamówienie R-100001 wróciło do nas.
  Zwrócimy płatność.” (P14).

## Numer przesyłki

Reguły i decyzje: `docs/features/delivery/spec.md` (W8, W8a, P9, P18).

- `POST /api/v1/admin/orders/{orderId}/status-changes` ma wymagany klucz `trackingNumber` (brak klucza to 422 „To pole
  jest wymagane.”). Numer przyjmuje tylko wysyłka: 1–40 znaków ASCII (litery, cyfry, myślniki) po obcięciu białych
  znaków Unicode na brzegach; `null` i same białe znaki (także NBSP) to brak numeru przy każdym przejściu. Zły typ: 422
  „Numer przesyłki musi być tekstem.”, zły format (polskie litery, spacja w środku, 41 znaków, NUL, U+2028): 422
  „Numer przesyłki może mieć 1–40 znaków: litery bez polskich znaków, cyfry i myślniki.”. Przy `deliver`, `cancel` i
  `return` każda inna wartość (także w złym formacie i złego typu): 422 „Numer przesyłki można podać tylko przy
  wysyłce.” (pierwszeństwo przed komunikatem formatu).
- `PUT /api/v1/admin/orders/{orderId}/tracking-number` z treścią `{trackingNumber, version}` (oba klucze wymagane) dodaje,
  zastępuje albo usuwa (`null`, same białe znaki) numer zamówienia `shipped` albo `delivered`. Wymaga uprawnienia `orders.fulfil`
  (`#[IsGranted]`, sprawdzane przed odczytem treści: bez niego 403). Inny status: 409
  `tracking-number-not-changeable` („Numer przesyłki można zmienić tylko w zamówieniu wysłanym albo dostarczonym.”).
  Wersja jak przy zmianie statusu (`StaffOrderLock`): inna wersja to 409 konfliktu wersji, zapis podnosi wersję. Bez
  zdarzenia, e-maila i wpisu historii; zamówienie nie zapisuje, kto zmienił numer.
- Widoki (klienta, gościa przy złożeniu i panelu) mają `shipment: {carrier, trackingNumber, trackingUrl} | null`: tylko
  gdy zamówienie ma numer; `carrier` to nazwa metody dostawy z kopii zamówienia (`null` bez metody), `trackingUrl` to
  kopia szablonu z zakodowanym numerem (`null` bez szablonu). Odpowiedź panelu ma też `canChangeTrackingNumber`: status
  `shipped` albo `delivered` (reguła `OrderStatus::allowsTrackingNumberChange()`) i uprawnienie `orders.fulfil`.
- Persystencja: kolumna `ordering_order.tracking_number` (`VARCHAR(40)`, CHECK: tylko od wysyłki), zapis i odczyt
  w `DoctrineOrderRepository`, value object `TrackingNumber`.

### Znaczniki wysyłki poza agregatem

- Tabela `ordering_order_notification (order_id, kind, claimed_until NULL, sent_at NULL)`, PK `(order_id, kind)`,
  `kind`: `confirmation`, `payment_received`, `cancelled`, `shipped`, `return_received`. Port
  `NotificationLedger` i `OnceSender` (Shared Application, wspólne z Invoicing), adapter `DbalNotificationLedger`
  (Shared Infrastructure, tabela i kolumna przedmiotu w `config/services.yaml`), DBAL (jawny wyjątek od zapisu przez rekordy ORM, jak
  `payment_webhook_event`: warunkowy `INSERT … ON CONFLICT … DO UPDATE … WHERE … RETURNING` daje atomowe zajęcie bez
  naruszenia unikalności, które zamknęłoby `EntityManager`, i nie dotyka wersji zamówienia). Rekord Doctrine tylko
  definiuje schemat.
- Handler (`event.bus`, `fromTransport: 'notifications'`, bez transakcji, każdy krok zatwierdzany od razu) wysyła
  przez `NotificationSender::sendOnce`. Najpierw odczyt zamówienia (nieznane: błąd trwały, bez zajęcia), potem:
  1. `claim(orderId, kind, now)` zajmuje wysyłkę do `now + 5 min` (lease), gdy `sent_at IS NULL` i nikt jej nie
     trzyma (`claimed_until IS NULL OR claimed_until <= now`). Wynik: `claimed`, `alreadySent`, `inProgress(until)`.
  2. `alreadySent`: nic. `inProgress`: `RecoverableMessageHandlingException` z opóźnieniem ponowienia do `until`
     + 1 s (ponawiane zawsze, bez limitu prób transportu), więc wiadomość wraca, gdy zajmujący skończy albo jego
     lease wygaśnie.
  3. `claimed`: wysyłka, `markSent(orderId, kind, now)` (`sent_at`, `claimed_until` null). Błąd wysyłki:
     `release(orderId, kind)` (`claimed_until` null) i wyjątek dalej, transport `notifications` ponawia swoją
     strategią.
- Skutek: dwie równoległe dostawy tego samego zdarzenia wysyłają jeden e-mail. Awaria procesu między wysyłką a
  `markSent` daje drugi e-mail po wygaśnięciu lease (co najmniej raz); limit czasu SMTP jest krótszy niż
  lease (`MAILER_DSN` z opcją `timeout` Symfony Mailer).
- Migracja przenosi istniejące znaczniki (`confirmation_sent_at`, `payment_notification_sent_at`,
  `cancellation_notification_sent_at`) do tabeli i usuwa te kolumny z `ordering_order`. Handlery
  `SendOrderConfirmation`, `SendPaymentReceived`, `SendOrderCancelled` przechodzą na port; nie zapisują zamówienia.
- Testy:
  - jednostkowe handlerów z portem w pamięci: już wysłane (nic), zajęte (wyjątek z opóźnieniem do końca lease), błąd
    wysyłki (zwolnienie i wyjątek; ponowienie wysyła raz), wygasły lease (wysyłka), zamówienie nieznane (błąd trwały, wiadomość trafia do `failed`);
  - integracyjne adaptera na prawdziwej bazie: równoległe `claim` z kilku połączeń → dokładnie jedno `claimed`;
    `claim` po `markSent` → `alreadySent`; po `release` i po wygaśnięciu lease → `claimed`;
  - integracyjny ponowień Messengera (`test_messaging`, transport z polityką `notifications`): zajęta wysyłka wraca
    z opóźnieniem do końca lease i po zwolnieniu kończy się jednym e-mailem; błąd SMTP ponawia i kończy się jednym
    e-mailem.

## Przyjęcie zwrotu na stan (P4)

- Metoda agregatu `restockReturn(StaffActor, returnId, quantities, ?note, now)`: tylko zwrot tego zamówienia bez
  wcześniejszego przyjęcia (status zamówienia bez znaczenia: zwrot części zostawia `delivered`), inaczej
  `ReturnNotRestockable` (409, `TypedProblem` `return-not-restockable`, „Towar tego zamówienia nie czeka na przyjęcie
  na stan.”). `quantities` to liczba sztuk do sprzedaży dla wariantów zamówienia: każdy wariant najwyżej raz, liczba
  całkowita od 0 do ilości linii zwróconej w tym zwrocie; wariant pominięty to 0; wariant spoza zamówienia,
  powtórzony albo liczba poza zakresem: `InvalidOrderInput` (422, „Podaj liczbę sztuk od 0 do zwróconej ilości.” albo „Ten
  wariant nie należy do zamówienia.”). Same zera są dozwolone: przyjęcie zapisuje, że nic nie nadaje się do sprzedaży,
  i zamyka proces. Notatka opcjonalna (`StaffNote`).
- Skutek: `ReturnRestock {restockedAt, staff, note, quantities}` w zwrocie (liczba przyjętych sztuk każdej linii,
  pominięta linia to 0); linie zamówienia się nie zmieniają; wersja rośnie, status i historia statusów bez zmian, bez
  zdarzenia i e-maila.
- Komenda `RestockReturn(orderId, returnId, expectedVersion, lines: list<{variantId, quantity}>, note, staffId, staffUsername)`
  (`command.bus`, jedna transakcja): `StaffOrderLock` (blokada, wersja), metoda agregatu, potem port
  `ReturnedStock::receive(orderId, orderNumber, lines z liczbą > 0, staff)` przed zapisem zamówienia. Adapter
  `CommandBusReturnedStock` wysyła dla każdej linii, rosnąco po `variantId` (kolejność blokad Inventory), zagnieżdżone
  `ReceiveStock::byStaff(variantId, quantity, "return:<returnId>:<variantId>", "Zwrot zamówienia R-100001", staffId,
  username)`. Klucz przyjęcia ze zwrotu i wariantu wiąże ruch stanu ze zwrotem; przed drugim przyjęciem chronią
  blokada, wersja i reguła agregatu. Klucze z przedrostkiem `return:` zakłada tylko serwer (panel nie może go użyć,
  `docs/features/inventory/spec.md`), więc przyjęcia zwrotu nic nie zablokuje. Przed pierwszym `ReceiveStock` adapter pyta Catalog (`GetVariants`, jeden odczyt) o każdy wariant
  z liczbą > 0: wariantu usuniętego z katalogu nie da się przyjąć na stan, więc adapter rzuca `ReturnedVariantMissing`
  ze wszystkimi takimi wariantami, a handler nazywa ich pozycje z kopii zamówienia (`Ordering_Application`, 422,
  „Tych produktów nie ma już w katalogu: Buty (42), Czapka. Przy tych pozycjach wpisz 0.”, nazwa i wariant albo sama
  nazwa) i nic nie zapisuje (`VariantNotFound` z Inventory to 404, a Ordering nie może go złapać, bo leży w `Inventory_Domain`). Inne
  błędy Inventory (np. `PhysicalStockLimitExceeded`, 422) przechodzą bez zmian i wycofują całość. Kolejność blokad:
  zamówienie, potem stany (jak wysyłka).
- Przyjęcie widać w historii ruchów stanu wariantu (ruch `receipt` z pracownikiem, notatką „Zwrot zamówienia …”
  i kluczem) i w historii zamówienia w panelu (wpis „Przyjęto na stan” z czasem, pracownikiem, liczbą sztuk
  i notatką po wpisach statusów, a wśród notatek wewnętrznych według chwili; `docs/features/admin-tools/spec.md`, N5).

## Stan płatności, kolejki i skutki operacji

- **Stan płatności** (`PaymentState`, `Order::paymentState()`) to pochodna istniejącego stanu agregatu, nie osobne
  źródło prawdy: `refund_pending` (jest niewykonany zwrot pieniędzy), `awaiting` (status `new`), `unpaid` (bez
  `paidAt`: anulowane albo wygasłe przed płatnością), `paid` (opłacone bez zwrotów), `refunded` (anulowane albo
  zwrócone w całości z wykonanym zwrotem), `partially_refunded` (pozostałe ze zwrotem). Repozytorium zapisuje wartość
  w `ordering_order.payment_state` przy każdym zapisie agregatu, tylko na potrzeby filtra i eksportu. Kolumna nie ma
  wartości domyślnej.
- **Kolejki** (`GET /api/v1/admin/orders/queues`, `GetOrderQueues`): liczniki kafli listy i pulpitu, każdy z filtrem
  listy, do którego prowadzi (`paidToShip`: `status=paid`; `awaitingPayment`: `new`; `pendingRefunds`, `overdueRefunds`:
  zwroty do wykonania i po terminie; `returnRequests`: zgłoszenia `submitted`), do 1000 (`BoundedCount`, powyżej
  „1000+”). Licznik, którego pracownik nie może zobaczyć (te same uprawnienia co lista, do której prowadzi), to `null`. Każdy licznik
  jest w Redisie (`cache.order_queues`, połączenie `rate_limiter.redis_connection`) przez 300 s, osobny klucz na
  kolejkę, bez unieważniania: liczba może być do 5 minut stara. Redis niedostępny: licznik liczony bez cache
  z ostrzeżeniem w logu. Bez workerów i tabel agregatów.
- **Skutki operacji** (`transitionEffects` w `BackofficeOrder`, `TransitionEffectsView`): dla każdego przejścia
  z `allowedTransitions` panel dostaje `{transition, refund: {amount, currency, dueAt} | null, customerNotified,
  stockReleased, invoiceIssued, invoiceCorrected}` policzone regułami agregatu: kwota zwrotu przy anulowaniu z `Order::cancellationRefund()`
  (ta sama metoda, której używa `cancel()`), termin `Order::refundDueAt()` (+14 dni), e-mail przy każdym przejściu poza
  `deliver`, gdy kontakt nie jest zanonimizowany, zwolnienie rezerwacji przy `cancel`, faktura przy `ship`, korekta faktury przy `return` (zwrot jest zawsze po wysyłce:
  `CorrectInvoiceOnReturn`, `docs/features/invoicing/spec.md`). Wycena zwrotu (`return-quote`) ma też `dueAt`
  i `customerNotified`; okno zwrotu pokazuje e-mail tylko w „Skutki”, pod kwotą sam termin. `allowedTransitions` zostaje (przyciski), skutki są
  obok niego.
- **Pozycje**: `sku` to kopia SKU wariantu z chwili złożenia (`ordering_order_line.sku`, `null` dla zamówień
  sprzed kopii i wariantów bez SKU). Miniatura i link produktu w szczegółach panelu pochodzą z bieżącego katalogu jednym
  zapytaniem dla wszystkich pozycji (`GetOrderLineImages`, port `OrderCatalog::variants`); błąd katalogu albo
  usunięty produkt dają pozycję bez obrazu (`image: null`), nigdy błąd szczegółów.

## Persystencja

- `ordering_order`: `shipped_at`, `delivered_at`, `returned_at`, płatność po anulowaniu `refund_amount bigint NULL`,
  `refund_due_at NULL`, `refund_completed_at NULL`, `refund_completed_by_staff_id NULL`, `refund_completed_by_username
  NULL`, `refund_note varchar(500) NULL`, podsumowanie niewykonanych płatności `pending_refund_amount`,
  `pending_refund_due_at` (lista „Zwroty pieniędzy”); `cancellation_reason` przyjmuje `staff`; bez kolumn znaczników
  e-maili (A4). Zwroty, ich płatności i przyjęcia na stan są w `ordering_order_return` (jeden wiersz na zwrot,
  `docs/features/post-sale/spec.md`), z CHECK płatności i przyjęcia jak niżej.
- Ograniczenia CHECK na `ordering_order` (opłacone zamówienie może być wysłane, zwrócone albo anulowane przez
  pracownika, a `paid_at` i `payment_id` zostają):
  - `(paid_at IS NULL) = (payment_id IS NULL)`;
  - `status IN ('paid','shipped','delivered','returned')` ⇒ `paid_at IS NOT NULL`; `paid_at IS NOT NULL` ⇒ (ten
    status albo `cancellation_reason IS NOT DISTINCT FROM 'staff'`; forma z `=` dałaby NULL dla zamówienia bez
    anulowania i przepuściła wiersz): anulowane przez pracownika może być opłacone albo nie (P2);
  - `shipped_at IS NOT NULL` ⇔ `status IN ('shipped','delivered','returned')`; `delivered_at IS NOT NULL` ⇒ `status
    IN ('delivered','returned')`; `returned_at IS NOT NULL` ⇔ `status = 'returned'`;
  - `refund_amount IS NOT NULL` ⇔ `refund_due_at IS NOT NULL` ⇔ (`cancellation_reason IS NOT DISTINCT FROM 'staff'`
    i `paid_at IS NOT NULL`);
  - przyjęcie zwrotu na stan (w `ordering_order_return`): `restocked_at`, `restocked_by_staff_id`,
    `restocked_by_username`, `restock_lines` razem null albo razem ustawione; `restock_note` tylko przy przyjęciu.
    `restock_lines jsonb` to lista `[{variantId, quantity > 0}]` (pusta, gdy nic nie nadaje się do sprzedaży) w wierszu
    zwrotu, nie kolumna linii: linie zostają niezmienne, a przyjęcie zapisuje się razem z wersjonowanym `UPDATE`
    zamówienia. Zakres liczb względem linii pilnuje agregat; `refund_completed_at`, `refund_completed_by_staff_id`,
    `refund_completed_by_username` razem null albo razem ustawione, tylko przy `refund_amount`; `refund_note` tylko
    przy wykonanym zwrocie.
- Indeksy: `(placed_at DESC, id DESC)`, `(status, placed_at DESC, id DESC)`, `(total_gross, id)`,
  `(status, total_gross, id)` (oba kierunki sortu czytają ten sam indeks wprzód albo wstecz), `(lower(email))`,
  `(customer_id, placed_at DESC, id DESC) WHERE owner_type = 'customer'`,
  `(refund_due_at, id) WHERE refund_amount IS NOT NULL AND refund_completed_at IS NULL`, dla filtra płatności
  częściowe `(payment_state, placed_at DESC, id DESC)`, `(payment_state, total_gross, id)` i, dla statusu ze stanem
  płatności przy sortowaniu po dacie i w liczniku, `(payment_state, status, placed_at DESC, id DESC)`, wszystkie `WHERE
  payment_state <> 'paid'` (`paid` to większość zamówień i czyta indeksy bez filtra). Bez trzeciego status, którego
  stan płatności prawie albo wcale nie ma (dostarczone i zwrócone), czytał na 10 mln zamówień wszystkie zamówienia stanu
  (0,6–0,8 s strona); `(payment_state, status)` bez daty nie wystarczał, bo planer i tak wybiera indeks posortowany.
  Sortowanie po kwocie takiej kombinacji bez wyników nadal czyta zamówienia stanu (0,9–1,3 s); drugiego indeksu nie ma
  (decyzja właściciela: jeden indeks). Pomiary w opisie PR epiku ORDERS-ADMIN. Dla
  filtra metody dostawy `(delivery_method_id, placed_at DESC, id DESC)` (metoda rzadka albo nowa bez niego czyta całą
  tabelę przy pierwszej stronie i liczniku).
- `ordering_order_status_change`: `order_id` (FK do `ordering_order`), `position`, `from_status NULL`, `to_status`,
  `occurred_at`, `actor_type`, `staff_id NULL`, `staff_username NULL`, `note varchar(500) NULL`; PK
  `(order_id, position)`. Migracja dopisuje historię istniejących zamówień z ich kolumn (`placed_at`, `paid_at`,
  `cancelled_at`).
- `DbalOrderingReset` czyści też `ordering_order_status_change` i `ordering_order_notification`.

## API

Błędy RFC 9457. Odpowiedzi `private, no-store` (`PrivateResponseCacheSubscriber`: każda odpowiedź pod `/api/v1` bez `public`). 409 panelu
mają osobny schemat `BackofficeOrderConflictProblem` w obszarze `admin` (`nelmio_api_doc.yaml`) z `enum` typów
`order-transition-not-allowed`, `refund-not-pending`, `return-not-restockable` i `about:blank` (konflikt wersji); `OrderConflictProblem`
sklepu się nie zmienia.

### Panel (`apps/api/openapi-admin.json`)

| Endpoint | Uprawnienie | Sukces | Błędy |
|---|---|---|---|
| `GET /api/v1/admin/orders?status=&refund=&payment=&deliveryMethodId=&q=&placedFrom=&placedTo=&sort=&customerId=&after=&perPage=` | `orders.view` | 200 `{items, nextCursor, total}` | 400 parametry, 401, 403, 503 |
| `GET /api/v1/admin/orders/queues` | `orders.view` (licznik: uprawnienie jego listy) | 200 `OrderQueues` | 401, 403, 503 |
| `GET /api/v1/admin/orders/{orderId}` | `orders.view` | 200 `BackofficeOrder` | 401, 403, 404, 503 |
| `POST /api/v1/admin/orders/{orderId}/status-changes`, body `{transition, version, note, trackingNumber, picking, lines}` (wszystkie klucze wymagane; `picking` to plan kompletacji wysyłki, `null` przy innych przejściach: `docs/features/warehouses/spec.md`, R6; `lines` to zwracane sztuki zwrotu, `null` dla całego zamówienia i przy innych przejściach: `docs/features/invoicing/spec.md`, F8) | `orders.view` i `CHANGE_ORDER_STATUS` (`OrderVoter`: `orders.fulfil`, `orders.cancel`, `orders.return`) dla przejścia | 200 `BackofficeOrder` | 400 zły JSON, 401, 403, 404, 409 (przejście, wersja, `picking-plan-changed`), 415, 422, 503 |
| `POST /api/v1/admin/orders/{orderId}/return-quote`, body `{lines}` | `orders.view` i `orders.return` | 200 `ReturnQuote {amount, currency, dueAt, customerNotified}` | 400, 401, 403, 404, 409 (`order-transition-not-allowed`), 415, 422, 503 |
| `POST /api/v1/admin/orders/{orderId}/refund-completion`, body `{returnId, version, note}` (`returnId` `null` przy płatności po anulowaniu) | `finance.refunds.manage` | 200 `BackofficeOrder` | 400, 401, 403, 404, 409 (`refund-not-pending`, wersja), 415, 422, 503 |
| `POST /api/v1/admin/orders/{orderId}/return-restock`, body `{returnId, version, warehouseId, note, lines: [{variantId, quantity}]}` | `orders.restock` | 200 `BackofficeOrder` | 400, 401, 403, 404, 409 (`return-not-restockable`, wersja), 415, 422, 503 |

- Typy ścisłe (jak korekta stanu): `transition` spoza enum, `version` nie liczba całkowita ≥ 1, `note` nie string
  ani null: 422.
- Kolejność sprawdzeń zmiany statusu: 401, 403 `orders.view` (atrybut kontrolera), 400/415/422 treści, 403
  dla przejścia z treści (`CHANGE_ORDER_STATUS`, `OrderVoter`), 404 zamówienia, 409. Wykonanie zwrotu: 403
  `finance.refunds.manage` przed treścią, potem 404, 409. Przyjęcie zwrotu na stan: 403 `orders.restock` przed treścią, potem 404, 409, 422
  agregatu. Treść przyjęcia: wszystkie klucze wymagane (`RequiredKeysBody`), `lines` lista do 50 elementów
  `{variantId: uuid, quantity: int 0–99}` (zły typ, brak klucza, za długa lista: 422 przy polu).
- Zmiana statusu: wszystkie klucze wymagane (`RequiredKeysBody`); `lines` (kształt jak przy przyjęciu na stan) albo
  `null` (całe zamówienie) przyjmuje tylko `return`, przy innych przejściach wartość różna od `null` to 422 „Pozycje
  zwrotu można podać tylko przy zwrocie.”. Podgląd kwoty zwrotu (`return-quote`) przyjmuje tę samą treść `lines`,
  liczy kwotę metodą agregatu i niczego nie zmienia; panel pokazuje ją w oknie zwrotu.
- `BackofficeOrder` ma przy każdej pozycji `returnedQuantity` (`null` przed zwrotem) i `restockedQuantity` (`null`
  przed przyjęciem), przy każdym zwrocie (`returns`) jego sztuki z przyjętą liczbą, płatność i `restock:
  {restockedAt, staffUsername, note} | null`, oraz `canCompleteRefund` (jest niewykonana płatność i
  `isGranted('finance.refunds.manage')`) i `canRestockReturn` (jest zwrot bez przyjęcia i `isGranted('orders.restock')`).
- Deptrac: `Ordering_UI → Backoffice_Application` (`AuthenticatedStaffMember`) i
  `Ordering_Infrastructure → Backoffice_Application` (`OrderVoter`).

### Sklep (`apps/api/openapi.json`)

| Endpoint | Sukces | Błędy |
|---|---|---|
| `GET /api/v1/me/orders?after=&perPage=` | 200 `{items, nextCursor}` | 400, 401, 503 |
| `GET /api/v1/me/orders/{orderId}` | 200 `CustomerOrder` | 401, 404 (nieznane, cudze, gościa, zły UUID), 503 |

- `OrderView` (odpowiedź złożenia) ma `status` z pełnym enum.

## Panel (`apps/admin`)

- Menu „Zamówienia” (uprawnienie `orders.view` z `/me`), trasa `/orders` (`OrdersView`, standard listy panelu, wzorzec Paces
  „Orders”): nad listą kafle kolejek (`OrderQueues`, widżet statystyki Paces: liczba, ikona w kolorowym kole, tytuł;
  każdy kafel to link do listy z filtrem kolejki, kafel bez uprawnienia pracownika nie jest pokazywany, każdy ładuje się
  niezależnie od listy). Tabela (numer, data, klient z e-mailem, liczba pozycji, kwota, stan płatności, status jako
  `Badge`, metoda dostawy, akcja „Zobacz” w `RowActions`), od 640 px; poniżej 640 px lista kart z tych samych danych
  (jeden układ naraz). Filtry jako zwarte `Select` z ikoną (pusty pokazuje nazwę filtru, wybrany samą wartość):
  „Status”, „Płatność” (stany płatności bez „Zwrot do wykonania”, który zastępuje „Zwroty pieniędzy”, oraz „Zwroty
  do wykonania” i „Zwroty po terminie”, które pokazują kolumny kwoty
  i terminu zwrotu z `Badge` „Po terminie” według `overdue`), „Dostawa” (metody dostawy z API) i „Data” („Wszystkie”,
  „Dziś”, „Ostatnie 7 dni”, „Ostatnie 30 dni”, „Ten rok” liczone w czasie polskim, „Własny zakres”); pole wyszukiwania
  (numer, e-mail albo fragment od 3 znaków, po Enter; tekst o 1–2 znakach nie wyszukuje, podpowiedź mówi,
  że trzeba 3); „Własny zakres” pokazuje pola „Od” i „Do” (`input type="date"`, grupa „Własny zakres dat zamówienia”;
  zakres zastosowany od razu po wybraniu dnia; koniec przed początkiem nie jest stosowany i ma komunikat
  w `role="alert"`); filtr daty jest wyłączony przy zwrotach do wykonania z opisem; `Select` „Sortuj”
  („Najnowsze”, „Najstarsze”, „Najwyższa kwota”, „Najniższa kwota”; także nad kartami poniżej 640 px; nagłówki „Data”
  i „Kwota” mają `aria-sort` posortowanej kolumny; opcje niedozwolone są wyłączone z opisem: wszystkie dla zwrotów do
  wykonania, które mają własną kolejność wg terminu zwrotu, kwota przy zastosowanym wyszukiwaniu, zakresie dat albo metodzie
  dostawy, a zatwierdzenie wyszukiwania, wybór dnia albo metody dostawy przy sortowaniu po kwocie wraca do „Najnowsze”;
  API odrzuca te połączenia 400 przy `sort`, bo żaden indeks ich nie obsługuje), rozmiar strony
  10, 25 albo 50 i stronicowanie po kursorach (`useCursorPager`). Błąd listy: komunikat z „Spróbuj ponownie”; 403
  (zabezpieczenie, gdy API odmówi mimo strażnika trasy): „Nie masz dostępu do zamówień.”. Pusta lista bez filtrów
  i wyszukiwania: „Nie ma jeszcze zamówień.”; z filtrem albo wyszukiwaniem: „Brak wyników dla wybranych filtrów.”.
- Strażnik trasy: `/orders` i `/orders/:orderId` otwierają tylko pracownicy z `orders.view` (uprawnienia z `/me`,
  które strażnik w razie potrzeby sam pobiera). Pozostali trafiają na pulpit (`history.state.denied`), który
  pokazuje „Nie masz dostępu do tej strony.” (`role="alert"`) i czyści znacznik, więc przeładowanie komunikatu nie
  powtarza. Gdy `/me` się nie wczyta, strażnik przepuszcza trasę, a dostęp sprawdza API (403 widoku). Menu ukrywa
  pozycje tak samo, ale to strażnik i API egzekwują dostęp.
- Stan listy w adresie (`useListUrlState`): `status` (znany status), `payment` (stan płatności), `deliveryMethodId`, `refund` (`pending`: zwroty do wykonania, `overdue`: tylko po terminie;
  wybór w „Płatność”: zwrot zdejmuje `payment`, zakres dat i sort, stan płatności zdejmuje `refund`; sort i zakres dat są
  przy zwrotach wyłączone), `q` (zastosowane wyszukiwanie,
  np. link „Inne zamówienia klienta” `/orders?q=<e-mail>`), `placedFrom` i `placedTo` (dni `YYYY-MM-DD`), `sort` (klucz API; domyślny `-placedAt` nie jest
  zapisywany ani wysyłany, a zmiana wraca na pierwszą stronę) i `perPage`; czytane przy wejściu i przy każdej zmianie
  `route.query` przy otwartej liście (pozycja menu „Zwroty pieniędzy” na `/orders`), zapisywane przez `replace`
  bez nowego wpisu historii. Zmiana z adresu wraca na pierwszą stronę. Nieznana, pusta albo powtórzona wartość jest
  pomijana, a adres poprawiany. Wartości, których API nie łączy (przy `refund`: `payment`, `placedFrom`, `placedTo`
  i `sort`; sort po kwocie przy `q`, zakresie dat albo `deliveryMethodId`), lista usuwa jedną regułą przy wyborze
  w filtrach, przy wejściu z adresu i przy zmianie adresu z zewnątrz, więc filtry, adres, zapytanie i eksport CSV są
  zgodne.
- `/orders/:orderId` (`OrderDetailView`, wzorzec Paces „Order Details”): H1 „Zamówienie numer”, okruszki „Pulpit ›
  Zamówienia › numer”; od 1024 px siatka czterech kolumn: główna (trzy czwarte, pierwsza w kolejności Tab) i boczna.
  Główna zaczyna się kartą podsumowania: nagłówek z datą i godziną złożenia, stanem płatności, `Badge` statusu
  i grupą „Akcje” po prawej (przyciski z `allowedTransitions`: „Oznacz jako wysłane”, „Oznacz jako dostarczone”,
  „Anuluj zamówienie” także dla `new`, „Przyjmij zwrot”; „Oznacz zwrot jako wykonany” przy `canCompleteRefund`
  i „Przyjmij towar na stan” przy `canRestockReturn`; okna wybierają zwrot, gdy jest ich kilka), pod nim tabela
  „Pozycje” z obramowaniem (miniatura i link produktu, SKU, promocja) i wierszami sum w stopce tabeli: promocja
  koszykowa, kod rabatowy, dostawa, darmowa dostawa, netto, VAT i „Razem brutto” (wartości z API, panel nic nie
  liczy). Dalej „Kompletacja”, „Historia” jako oś czasu Paces (czas po lewej, kropka na przerywanej linii, zmiana,
  aktor, notatka), sekcja „Zwrot pieniędzy” (kwota, termin z „Po terminie”, wykonanie: data, pracownik, notatka)
  i „Płatności”. Boczna: „Klient” (z linkiem „Inne zamówienia klienta”), „Adres dostawy”, „Dane do faktury”,
  „Płatność” (daty, termin płatności dla `new`, `paymentId` z kopiowaniem) i „Faktury”.
  Okno zmiany na `Dialog` z listą „Skutki” z `transitionEffects` i jednowierszowym polem notatki (wymagane przy
  anulowaniu i zwrocie); po zmianie toast ze statusem z odpowiedzi API i fokus na H1. Wysyła `version` widoku.
  Okno anulowania zamówienia `new` pokazuje ostrzeżenie, gdy karta „Płatności” ma płatność `pending` albo
  `succeeded` albo płatności nie są znane (wczytywanie, błąd odczytu) („Klient mógł już zapłacić. Po anulowaniu wpłatę
  trzeba będzie zwrócić.”): anulowanie przez pracownika
  nie czeka na spóźniony webhook tak jak wygaśnięcie, więc pracownik widzi ryzyko przed decyzją.
- 409 (wersja, przejście, zwrot): zamknięcie okna, odświeżenie szczegółów i komunikat „Zamówienie zostało w międzyczasie
  zmienione – sprawdź jego stan.” z fokusem; 422 przy polu notatki; 403 komunikat w oknie. 404 szczegółów: „Nie
  znaleźliśmy zamówienia.” z linkiem do listy; inny błąd odczytu: komunikat z „Spróbuj ponownie”.
- „Przyjmij towar na stan” otwiera okno z listą pozycji (nazwa, wariant, „z N szt.”) i polem liczby sztuk do sprzedaży
  (0–N, domyślnie 0, żeby pracownik świadomie wpisał to, co sprawdził) oraz opcjonalną notatką; wysyła `version`
  widoku i wszystkie pozycje. Po przyjęciu pozycje pokazują „Przyjęto na stan: X z N”, a historia ma wpis przyjęcia.
  Błędy jak przy zmianie statusu (409 odświeżenie z komunikatem, 422 przy polu).
- Karta „Płatności” zamówienia (`docs/features/payment/spec.md`, „Zwroty płatności w panelu”) w kolumnie głównej
  pokazuje płatności zamówienia z oznaczeniem zwrotu Payment (powód, od kiedy albo wykonanie) i, z `finance.refunds.manage`, link do ekranu „Wpłaty do zwrotu”. Płatności są czytane po wczytaniu zamówienia i ponownie
  przy każdej nowej `version` zamówienia (zmiana z panelu, odświeżenie po 409).
- Kod w `src/orders/` (`useOrderList`, `useOrderDetail`, `OrderTimeline`, `format.ts` z etykietami statusów i aktorów).

## Sklep (`apps/store`)

- „Moje zamówienia” w `AccountMenu` dla zalogowanego klienta.
- `/konto/zamowienia` i `/konto/zamowienia/[orderId]`: renderowane po stronie klienta, `noindex`, BFF
  `app/api/account/orders` i `app/api/account/orders/[orderId]` (`withAuthDeps`, `freshAccessToken`,
  `API_INTERNAL_URL`, `private, no-store`). Brak sesji przy wejściu i 401 z BFF w trakcie pracy (np. „Pokaż więcej”
  po wygaśnięciu sesji): przekierowanie na `/auth/login?returnTo=<bieżąca ścieżka>` (`sanitizeReturnTo`); 503 BFF
  to ogólny błąd niżej.
- Strona potwierdzenia płatności (`PaymentConfirmation`) dla `cancelled`: „Zamówienie zostało anulowane.” (P12).
- Lista: numer, data (`Europe/Warsaw`), status, kwota z API, liczba sztuk, „Pokaż więcej”; pusta: „Nie masz jeszcze
  zamówień.”. Szczegóły: pozycje, sumy, wiersz „Dostawa (<nazwa metody>)” z kosztem („Darmowa” przy 0; bez wiersza dla zamówienia
  bez metody), adres, przesyłka (tylko z numerem: „Numer przesyłki” i link „Śledź przesyłkę (otwiera się w nowej
  karcie)” z `target="_blank"` i `rel="noopener noreferrer"`, tylko przy `trackingUrl`), daty statusów; `new` z „Czeka na płatność do 14:35”, po terminie
  (`paymentDeadlinePassed`) „Termin płatności minął” (P8). 404: „Nie znaleźliśmy zamówienia.”. Inny błąd listy albo
  szczegółów: „Nie udało się wczytać zamówień. Spróbuj ponownie.” z przyciskiem; nieudane „Pokaż więcej” zostawia
  wczytane pozycje i pozwala ponowić.
- Kod w `src/account/`; wywołania przeglądarki przez `src/api/client.ts`.

## Kryteria akceptacji

1. Pracownik z `orders.fulfil` oznacza opłacone zamówienie jako wysłane: `shipped`, rezerwacja zatwierdzona (`physical`
   i `reserved` wariantów maleją), wpis historii z pracownikiem, e-mail „wysłane” w Mailpit.
2. Pracownik z `orders.cancel` anuluje zamówienie `paid` z notatką: `cancelled` (`staff`), rezerwacja zwolniona, zwrot pieniędzy do
   wykonania z terminem +14 dni, e-mail „anulowane” (bez e-maila o braku płatności).
3. Pracownik z `orders.return` przyjmuje zwrot zamówienia `shipped` i `delivered`: `returned`, zwrot pieniędzy do wykonania, e-mail
   „zwrot przyjęty”, stany magazynowe bez zmian.
4. Pracownik z `finance.refunds.manage` oznacza zwrot pieniędzy jako wykonany: data i pracownik w szczegółach; zamówienie znika z filtra
   „Zwroty pieniędzy”; ponowienie: 409. Zwrot po terminie ma `overdue`.
5. Przejście spoza tabeli (np. `ship` dla `new`, `cancel` dla `new` albo `shipped`, `return` dla `paid`): 409
   `order-transition-not-allowed`, bez zmian.
6. Nieaktualna wersja: 409, bez zmian. Równoległe żądania z tą samą wersją (także `ship` z `cancel`, test na
   prawdziwej bazie): jedno 200, pozostałe 409, rezerwacja zgodna ze zwycięzcą, bez 500.
7. Wygaśnięcie i webhook opłacenia zmieniają tylko zamówienia `new`; webhook dla wysłanego albo anulowanego przez pracownika
   zamówienia nie zmienia statusu. `GetPaymentStatus` dla wysłanego, dostarczonego i zwróconego widzi `paid` (A3).
8. Uprawnienia: bez `orders.view` 403 na każdym endpointcie zamówień; bez `orders.cancel`, `orders.return` i
   `finance.refunds.manage` 403 na `cancel`, `return` i wykonaniu zwrotu; bez `orders.fulfil` 403 na `ship` i `deliver`; token klienta nie przechodzi przez firewall panelu.
9. Klient widzi tylko swoje zamówienia (cudze i gościa: 404), od najnowszych, ze stronicowaniem; szczegóły mają
   pozycje, sumy, adres i daty statusów (P10).
12. Panel: wyszukiwanie po numerze, pełnym e-mailu i fragmencie numeru, e-maila lub nazwiska bez względu na wielkość liter,
    zakres dni złożenia, filtr statusu, filtr „Zwroty pieniędzy” od najbliższego terminu (także w połączeniu ze
    statusem), zły kursor, `q` krótsze niż 3 znaki albo za długie i odwrócony zakres dni: 400.
13. Migracja: istniejące zamówienia mają historię z `placed_at`, `paid_at`, `cancelled_at`, a ich znaczniki e-maili
    są w tabeli powiadomień (żaden e-mail nie wychodzi drugi raz).
10. E-mail nie zmienia wersji zamówienia; dwie równoległe dostawy tego samego zdarzenia wysyłają jeden e-mail;
    ponowienia jak w „E-maile”.
11. E2E: logowanie klienta → złożenie i opłacenie → „Moje zamówienia” pokazuje „Opłacone” → pracownik wysyła je
    w panelu → historia klienta pokazuje „Wysłane”, Mailpit ma e-mail „wysłane”.
15. Pracownik z `orders.cancel` anuluje zamówienie `new` z notatką: `cancelled` (`staff`), rezerwacja i użycie kodu zwolnione, roszczenie
    limitu nieopłaconych usunięte, bez zwrotu pieniędzy, e-mail „anulowane” bez „Zwrócimy płatność”; bez `orders.cancel` 403;
    bez notatki 422. Webhook sukcesu po anulowaniu: zamówienie zostaje `cancelled`, płatność oznaczona do zwrotu
    (`order_cancelled`). Równoległe anulowanie `new` i opłacenie (test na prawdziwej bazie): jeden status końcowy,
    rezerwacja zwolniona wtedy i tylko wtedy, gdy `cancelled`, płatność do zwrotu wtedy i tylko wtedy, gdy `cancelled`.
16. Pracownik z `orders.restock` przyjmuje na stan zwrócone zamówienie (2 z 3 sztuk jednej pozycji, 0 drugiej): `physical` pierwszego
    wariantu +2, drugiego bez zmian, ruch `receipt` z kluczem `return:<returnId>:<variantId>` i notatką, przyjęcie
    w szczegółach zamówienia; drugie przyjęcie 409 `return-not-restockable`, przyjęcie zamówienia innego niż
    `returned` 409, ilość ponad zamówioną albo wariant spoza zamówienia 422, bez `orders.restock` 403. Rejestracja zwrotu
    i wykonanie zwrotu pieniędzy nie zmieniają stanów.
14. Numer przesyłki: wysyłka z numerem i bez, białe znaki i `null` jako brak numeru, zły format i inne przejścia z numerem:
    422 z komunikatami powyżej; `shipment` tylko z numerem; e-mail z „Sposób dostawy”, numerem i linkiem tylko przy numerze;
    `PUT …/tracking-number` ustawia, zastępuje i usuwa numer w `shipped` i `delivered` (`orders.fulfil`), w innych
    statusach 409, inna wersja 409, bez `orders.fulfil` 403, bez tokena 401, nieznane zamówienie 404; bez zdarzenia,
    e-maila i wpisu historii. E2E: numer i link w sklepie i w Mailpit, poprawa numeru w panelu widoczna u klienta.
