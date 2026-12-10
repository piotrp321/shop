# POST-SALE: zgłoszenia zwrotów i reklamacji

Klient i gość sami zgłaszają zwrot (odstąpienie od umowy) albo reklamację pozycji dostarczonego zamówienia i widzą
status zgłoszenia. Pracownik obsługuje zgłoszenia w panelu: kolejka, szczegół, przyjęcie albo odrzucenie z powodem.
Przyjęcie woła istniejący zwrot zamówienia (`docs/features/order-management/spec.md`, P1–P4; INVOICING D7, F8, F9):
wycenę, rejestrację zwrotu z płatnością do zwrotu, korektę faktury i osobne przyjęcie na stan. Zamówienie może mieć
wiele zwrotów (D2): istniejący zwrot rozszerza się z jednego na listę, bez drugiego mechanizmu.

Issue: #1357. Zakres tej części: API, panel, generator danych demo. Ekrany klienta w sklepie powstają na tej samej
gałęzi po STORE-DESIGN cz. 2 (#777); do tego czasu sklep dostaje tylko wygenerowany klient API. Specyfikacje
ORDER-MANAGEMENT (P1, P3, P4, persystencja, API) i INVOICING (reguły dokumentów zamówienia) zmieniają się w commitach
kodu, który zmienia ich działanie.

## Poza zakresem

- pouczenia i formularze prawne, prawdziwy zwrot przez bramkę płatności, etykiety przewoźników (#1357);
- naprawa i wymiana towaru w reklamacji: przyjęta reklamacja kończy się zwrotem pieniędzy za przyjęte sztuki (D2);
- załączniki (zdjęcia uszkodzeń), korespondencja w zgłoszeniu, wycofanie zgłoszenia przez klienta.

## Decyzje

| # | Decyzja | Uzasadnienie |
|---|---|---|
| D1 | Zgłoszenie to nowy agregat `ReturnRequest` w contexcie Ordering, z własną tabelą `ordering_return_request`, a nie nowy moduł. Przyjęcie blokuje zamówienie, potem zgłoszenie, i w jednej transakcji `command.bus` woła `Order::registerReturn()` z ilościami zgłoszenia. Decyzja właściciela z 2026-12-10. | Zgłoszenie dotyczy wyłącznie zamówienia i korzysta z jego dostępu (token gościa, `sub` klienta), blokady pracownika, wyceny, rejestracji zwrotu, e-maili i retencji. Osobny moduł potrzebowałby portów do każdej z tych rzeczy i transakcji między contextami bez żadnego innego konsumenta. |
| D2 | Zamówienie ma wiele zwrotów. Każde przyjęte zgłoszenie i każdy zwrot zarejestrowany w panelu to osobny zwrot zamówienia z własnymi sztukami, płatnością do zwrotu, przyjęciem na stan i korektą faktury. Suma zwróconych sztuk pozycji nie przekracza zamówionej ilości; sztuki z otwartych zgłoszeń nie mogą trafić do kolejnego zgłoszenia. Kwota zwrotu to wartość wszystkich zwróconych sztuk po tym zwrocie minus wartość przed nim, a dostawa wraca ze zwrotem, który zamyka wszystkie sztuki. Zamówienie zostaje `delivered`, dopóki nie wrócą wszystkie sztuki, wtedy przechodzi na `returned`; zwrot z `shipped` (paczka niedoręczona) obejmuje całe zamówienie jak dziś. Przyjęta reklamacja kończy się zwrotem pieniędzy za przyjęte sztuki; naprawy i wymiany nie ma. Bez limitu liczby zgłoszeń na zamówienie: nadużycia ogranicza limiter żądań (D4). Decyzja właściciela z 2026-12-10. | Klient zwraca jedną rzecz, a pół roku później reklamuje inną z tego samego zamówienia. Różnica wartości narastających trzyma sumę zwrotów pozycji w jej wartości i zgadza się z różnicą VAT korekt (INVOICING, „Kwoty korekty”). |
| D3 | Samoobsługa klienta i gościa przyjmuje zgłoszenie tylko dla zamówienia `delivered`: zwrot do 14 dni od `deliveredAt`, reklamacja do 24 miesięcy od `deliveredAt` (granica włącznie, do końca dnia w Europe/Warsaw). Terminy nie ograniczają pracownika: zwrot z panelu i przyjęcie zgłoszenia po terminie działają jak dziś. Bez dodatkowych wyjątków prawnych. Decyzja właściciela z 2026-12-10. | Terminy ustawowe dla konsumenta; liczy je API, sklep wyświetla wynik. Pracownik rozstrzyga sytuacje nietypowe ręcznie. |
| D4 | Nowa publiczna trasa zapisu gościa `POST /api/v1/orders/{orderId}/return-requests` (klucz: `Order-Access-Token`) i osobny limiter `return_request` w istniejącym mechanizmie limitów: 10 zgłoszeń na godzinę na adres gościa (`BY_GUEST`) albo na klienta (`BY_CUSTOMER`), fail open jak pozostałe. Decyzja właściciela z 2026-12-10. | Zapis bez logowania wymaga limitera i testu obejść (`apps/api/CLAUDE.md`, „API”); wspólny licznik z innym limitem łączyłby budżety niezależnych operacji. |
| D5 | Przyjęcie to jedna decyzja: rejestracja zwrotu następuje w chwili przyjęcia (pracownik przyjmuje zgłoszenie po odebraniu paczki, jak dziś rejestruje zwrot). Przyjęcie na stan i oznaczenie zwrotu pieniędzy jako wykonanego zostają osobnymi akcjami zwrotu (P4, P3; inne role). | #1357: „decyzja (przyjęcie, odrzucenie z powodem)”; rozdzielenie ról z P6 zostaje. |
| D6 | Pracownik przy przyjęciu może zmniejszyć ilości (0 do zgłoszonej ilości pozycji, co najmniej jedna sztuka w sumie); kwotę pokazuje istniejąca wycena `return-quote`. | Paczka może zawierać mniej, niż zgłoszono. |
| D7 | Wersja zgłoszenia (optimistic locking) chroni decyzję; wersji zamówienia przyjęcie nie porównuje, bo kwota zależy tylko od pozycji i wcześniejszych zwrotów, a te sprawdza reguła agregatu pod blokadą zamówienia. | Notatka albo numer przesyłki dodane do zamówienia nie unieważniają decyzji o zgłoszeniu. |
| D8 | Zgłoszenie wymaga `Idempotency-Key` (istniejący mechanizm złożenia zamówienia: klucz i odcisk treści). | Zamówienie może mieć kilka otwartych zgłoszeń, więc podwójne kliknięcie bez klucza dałoby dwa. |
| D9 | E-maile: „otrzymaliśmy zgłoszenie” i „zgłoszenie odrzucone” (z powodem) to nowe rodzaje; przyjęcie wysyła istniejący e-mail zwrotu (P14), raz na każdy zwrot. Znaczniki wysyłki zgłoszeń i zwrotów w `ordering_return_notification (subject_id, kind)` przez `DbalNotificationLedger`. | Jeden mechanizm e-maili (`OnceSender`); znacznik zamówienia `(order_id, kind)` nie pomieści kilku zwrotów ani zgłoszeń. |
| D10 | Uprawnienia jak przy zwrocie (P6): kolejkę i szczegół widzą `admin`, `support`, `warehouse`; przyjmują i odrzucają `admin`, `support`. | Decyzja o zgłoszeniu jest rejestracją zwrotu. |

## Zwroty zamówienia (rozszerzenie ORDER-MANAGEMENT)

- `Order` ma listę zwrotów `OrderReturn {id, sequence, registeredAt, staff, note, quantities, refund: Refund,
  restock: ?ReturnRestock, requestId: ?}` zamiast jednego zestawu pól zwrotu, płatności do zwrotu i przyjęcia na stan.
  Płatność do zwrotu po anulowaniu opłaconego zamówienia zostaje jedną płatnością zamówienia (bez sztuk).
- `registerReturn(staff, note, now, ?quantities, ?requestId)`: z `shipped` tylko całe zamówienie (`null`), z
  `delivered` sztuki nie większe niż pozostałe do zwrotu (zamówione minus zwrócone), `null` to wszystkie pozostałe.
  Dokłada zwrot z kwotą `returnRefund(quantities)` i terminem `now + 14 dni`; gdy wróciły wszystkie sztuki, status
  `returned` (`returnedAt`), inaczej status bez zmian i wpis historii zwrotu. Zdarzenie `OrderReturned` niesie
  `returnId`.
- `returnRefund(quantities)`: dla każdej pozycji wartość (zwrócone wcześniej + teraz) minus wartość (zwrócone
  wcześniej), wartość jak dziś (`intdiv(2 × brutto × sztuki + ilość, 2 × ilość)`); dostawa, gdy po zwrocie wróciły
  wszystkie sztuki.
- `completeRefund(staff, note, now, ?returnId)` i `restockReturn(staff, returnId, quantities, note, now)`: na
  wskazanym zwrocie (płatność po anulowaniu bez `returnId`); przyjęcie na stan raz na zwrot, ilości do zwróconych
  w tym zwrocie. Klucz przyjęcia Inventory `return:<returnId>:<variantId>`.
- Persystencja: tabela `ordering_order_return` (zwrot, płatność, przyjęcie na stan); kolumny `return_lines`,
  `restock_*` i płatności zwrotu znikają z `ordering_order`. Kolejka „Zwroty do wykonania” czyta płatności do zwrotu
  z obu miejsc przez wspólny klucz: `ordering_order` dostaje podsumowanie oczekujących płatności (najbliższy termin,
  suma), zapisywane tym samym wersjonowanym `UPDATE`, więc lista i jej indeks `(refund_due_at, id)` zostają.
- Invoicing: korekta dla każdego zwrotu (`OrderReturned.returnId`, korekta zapisuje `order_return_id`); ponowienie
  rozpoznaje istniejącą korektę tego zwrotu. Korekta danych nabywcy ze zmianą NIP jest niemożliwa po pierwszym
  zwrocie (jak dziś po zwrocie).
- Panel zamówienia: sekcja „Zwroty” z listą zwrotów, każdy z kwotą, terminem, wykonaniem płatności i przyjęciem na
  stan; okno zwrotu przyjmuje pozostałe sztuki.

## Zgłoszenie (Ordering Domain)

`ReturnRequest`:

- `id` (UUID v7), `orderId`, `sequence` (kolejne w zamówieniu; numer widoczny `R-100001/1`), `kind` (`withdrawal`
  zwrot, `complaint` reklamacja), `reason`, `description`, `lines` (`{variantId, quantity}`), `status`, `submittedAt`,
  `decidedAt`, `decidedBy` (`StaffActor`), `rejectionReason`, `returnId` (po przyjęciu), `idempotencyKey`,
  `requestFingerprint`, `version`.
- Powód (zamknięta lista według rodzaju): przy zwrocie opcjonalny (D3), przy reklamacji wymagany.
  - zwrot: `changed_mind` („Rezygnuję z zakupu”), `wrong_size` („Nie pasuje rozmiar”), `not_as_expected`
    („Produkt nie spełnia oczekiwań”), `other` („Inny powód”);
  - reklamacja: `damaged` („Produkt uszkodzony”), `defective` („Produkt wadliwy”), `not_as_described`
    („Niezgodny z opisem”), `wrong_item` („Otrzymano inny produkt”), `other` („Inny powód”).
- Opis: tekst wieloliniowy według `App\Shared\Domain\Text` (dozwolony tylko `\n`), do 2000 znaków; wymagany
  (co najmniej 10 znaków) przy reklamacji, przy zwrocie opcjonalny.
- Pozycje: warianty z zamówienia, każdy najwyżej raz, ilość od 1 do dostępnej (zamówione minus zwrócone minus
  w otwartych zgłoszeniach), co najmniej jedna pozycja.
- Statusy: `submitted` (Zgłoszone) → `accepted` (Przyjęte) albo `rejected` (Odrzucone). Decyzja jest ostateczna.
- `accept(StaffActor, returnId, now)` i `reject(StaffActor, reason, now)`: tylko z `submitted`, inaczej
  `ReturnRequestAlreadyDecided` (409, `TypedProblem` `return-request-decided`). Powód odrzucenia: jedna linia,
  1–500 znaków (reguła `StaffNote`), widoczny dla klienta.

## Komendy i zapytania (Ordering Application)

Kolejność blokad: wiersz zamówienia (jak każda komenda pracownika i wygaśnięcie), potem wiersz zgłoszenia.

- `SubmitReturnRequest(orderId, OrderAccess, idempotencyKey, kind, reason, description, lines)` (`command.bus`):
  powtórzenie klucza (ten sam odcisk: 200 z zgłoszeniem, inny: 409), blokada zamówienia, dostęp (`grantsAccess`,
  cudze i nieznane to ten sam 404), okno (D3, 409 `return-request-window-closed`), dostępne sztuki (422 z polem
  pozycji), zapis, `ReturnRequestSubmitted` do outboxa. Wersji zamówienia nie zmienia.
- `AcceptReturnRequest(requestId, expectedVersion, note, lines, staff)`: blokada zamówienia, zgłoszenia, wersja
  zgłoszenia, ilości ≤ zgłoszone (D6), `Order::registerReturn(staff, note, now, quantities, requestId)` (notatka P7
  i kwota jak przy zwrocie z panelu), `ReturnRequest::accept`, zapis obu, `OrderReturned` (korekta, e-mail).
- `RejectReturnRequest(requestId, expectedVersion, reason, staff)`: blokada zamówienia, zgłoszenia, wersja,
  `reject`, zapis, `ReturnRequestRejected` (e-mail).
- `ListBackofficeReturnRequests(status?, kind?, after?, perPage)` (DBAL, kursor keyset): `status=submitted` to kolejka
  od najstarszego (`submitted_at ASC, id ASC`), pozostałe od najnowszego; licznik `BoundedCounter` na pierwszej
  stronie; indeksy `(status, submitted_at, id)` i `(submitted_at, id)`, test planu pierwszej strony.
- `GetBackofficeReturnRequest(requestId)`: zgłoszenie, numer i status zamówienia, pozycje z nazwą, SKU, zamówioną,
  zwróconą i zgłoszoną ilością, wycena zgłoszonych sztuk (`Order::returnRefund`, gdy zwrot dozwolony), historia
  (zgłoszenie, decyzja), `canDecide`.

## API

### Sklep (`apps/api/openapi.json`)

| Endpoint | Dostęp | Odpowiedzi |
|---|---|---|
| `POST /api/v1/me/orders/{orderId}/return-requests` body `{kind, reason, description, lines: [{variantId, quantity}]}`, `Idempotency-Key` | klient (`sub`) | 201 `ReturnRequest` (200 przy powtórzeniu); 400 klucz, 401, 404, 409 (`return-request-window-closed`, klucz), 415, 422, 429, 503 |
| `POST /api/v1/orders/{orderId}/return-requests` ta sama treść | gość, `Order-Access-Token` | jw.; zamówienie klienta albo zły token: 404 |

- `CustomerOrder` (klient i gość) dostaje `returnRequests` (od najstarszego: `id`, `number`, `kind`, `reason`,
  `description`, `lines`, `status`, `submittedAt`, `decidedAt`, `rejectionReason`), `returnRequestWindow`
  (`{withdrawalUntil, complaintUntil, kinds}`: rodzaje, które można teraz zgłosić) i przy pozycjach
  `requestableQuantity`. Bez danych pracownika i notatek.
- Limiter `return_request` na obu trasach (D4); trasa gościa w `access_control` jako wpis `PUBLIC_ACCESS` tylko `POST` z zakotwiczonym
  wyrażeniem.

### Panel (`apps/api/openapi-admin.json`)

| Endpoint | Uprawnienie | Odpowiedzi |
|---|---|---|
| `GET /api/v1/admin/return-requests?status=&kind=&after=&perPage=` | `VIEW_RETURN_REQUESTS` | 200 `{items, nextCursor, total}`; 400, 401, 403, 503 |
| `GET /api/v1/admin/return-requests/{id}` | `VIEW_RETURN_REQUESTS` | 200 `BackofficeReturnRequest`; 401, 403, 404, 503 |
| `POST /api/v1/admin/return-requests/{id}/acceptance` body `{version, note, lines}` | `DECIDE_RETURN_REQUEST` | 200 `BackofficeReturnRequest`; 400, 401, 403, 404, 409 (`return-request-decided`, `order-transition-not-allowed`, wersja), 415, 422, 503 |
| `POST /api/v1/admin/return-requests/{id}/rejection` body `{version, reason}` | `DECIDE_RETURN_REQUEST` | jw. bez `order-transition-not-allowed` |

- Istniejące akcje zwrotu wskazują zwrot: `refund-completion` i `return-restock` dostają `returnId` (`null` przy
  płatności po anulowaniu); `BackofficeOrder` ma `returns` (lista zwrotów) zamiast pojedynczych `refund`
  i `restock` oraz `returnRequests` (`id`, `number`, `kind`, `status`, `submittedAt`).
- Uprawnienia w `OrderVoter` (D10); 403 przed walidacją treści.

## E-maile (D9)

- Zgłoszenie: „Otrzymaliśmy zgłoszenie R-100001/1 (zwrot|reklamacja) do zamówienia R-100001. Odpowiemy po
  sprawdzeniu.”, z listą pozycji i linkiem statusu (`OrderStatusLink`).
- Odrzucenie: „Zgłoszenie R-100001/1 zostało odrzucone. Powód: …”, z linkiem statusu.
- Przyjęcie i zwrot z panelu: istniejący e-mail zwrotu (`SendReturnReceived`), raz na zwrot.

## Panel (`apps/admin`)

Ekrany według wzorca Paces Minimal (`docs/adr/ui-reference-templates.md`, `docs/features/admin-design/spec.md`) i skilla
`admin-patterns`:

- menu „Zgłoszenia” w grupie zamówień; lista z filtrem statusu (domyślnie „Zgłoszone”) i rodzaju, kolumny: numer,
  zamówienie, rodzaj, powód, liczba sztuk, data, status;
- szczegół: dane zgłoszenia, pozycje, wycena, historia, link do zamówienia; akcje „Przyjmij” (okno z ilościami,
  kwotą z wyceny i notatką) i „Odrzuć” (okno z powodem), tylko gdy `canDecide`;
- szczegół zamówienia: sekcje „Zwroty” i „Zgłoszenia”.

## Dane osobowe

Opis zgłoszenia może zawierać dane osobowe: dla zamówień rzeczywistych (`demo = false`) retencja
(`PersonalDataRetention`) czyści opis zgłoszeń starszych niż 30 dni od zgłoszenia (`docs/features/privacy/spec.md`).

## Generator danych demo

`DemoData` wstawia zwroty do `ordering_order_return` i zgłoszenia (`COPY`, deterministycznie z `Prng`): każde
wygenerowane zamówienie zwrócone po dostarczeniu ma przyjęte zgłoszenie (zgłoszone 1–5 dni przed zwrotem, po
`delivered_at`), część dostarczonych zamówień ma zgłoszenia otwarte (w oknie D3 względem `--anchor`) i odrzucone.
Rodzaj: około 70% zwrotów, 30% reklamacji. Korekty faktur wskazują zwrot. `GENERATOR_VERSION` rośnie.

## Wymagania

| # | Wymaganie | Sprawdzenie |
|---|---|---|
| R1 | Klient i gość zgłaszają zwrot albo reklamację dostępnych sztuk własnego zamówienia `delivered` w oknie D3; cudze, nieznane i zły token: 404; poza oknem: 409; sztuki niedostępne i złe dane: 422 z polem; powtórzenie klucza: 200. | testy jednostkowe `ReturnRequest`, funkcjonalne obu tras, kontrakt wejścia |
| R2 | Zamówienie ma wiele zwrotów: suma sztuk ≤ zamówione, suma kwot pozycji ≤ ich wartość, dostawa raz przy ostatnim, status `returned` dopiero po wszystkich sztukach. | testy jednostkowe `Order` |
| R3 | Przyjęcie rejestruje zwrot z ilościami zgłoszenia (albo mniejszymi), płatnością do zwrotu, korektą faktury tego zwrotu i e-mailem; przyjęcie na stan i wykonanie płatności działają na wskazanym zwrocie. | testy funkcjonalne, `CorrectInvoiceOnReturnFlowTest` dla dwóch zwrotów |
| R4 | Równoległe zgłoszenia tych samych sztuk, równoległe przyjęcie i odrzucenie, przyjęcie i zwrot z panelu dają jeden wynik i 409/422. | testy współbieżności |
| R5 | Odrzucenie z powodem zmienia status i wysyła e-mail z powodem; klient widzi status i powód. | testy funkcjonalne, test e-maila |
| R6 | Uprawnienia: macierz ról D10, 401 bez tokenu i z tokenem drugiego realmu, 403 przed walidacją. | `AdminRouteAccessTest`, test macierzy votera |
| R7 | Limiter na obu trasach zgłoszenia, test limit + 1 i obejść. | test limitu |
| R8 | Kolejka panelu: filtr, keyset, licznik, plan pierwszej strony bez `Sort`; kolejka „Zwroty do wykonania” obejmuje płatności wszystkich zwrotów. | testy funkcjonalne list, testy planów |
| R9 | Generator tworzy zwroty, korekty i zgłoszenia zgodne ze statusami zamówień. | test generatora (`demo-data-smoke`) |
| R10 | Panel: lista i szczegół zgłoszeń, okna decyzji, zwroty w szczególe zamówienia; klawiatura, focus, `aria-live`, stany, 375 px; wygląd jak wzorzec. | testy Vitest, skill `qa` na stosie |
