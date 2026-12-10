# POST-SALE: zgłoszenia zwrotów i reklamacji

Klient i gość sami zgłaszają zwrot (odstąpienie od umowy) albo reklamację pozycji dostarczonego zamówienia i widzą
status zgłoszenia. Pracownik obsługuje zgłoszenia w panelu: kolejka, szczegół, przyjęcie albo odrzucenie z powodem.
Przyjęcie woła istniejący zwrot zamówienia (`docs/features/order-management/spec.md`, P1–P4; INVOICING D7, F8, F9):
wycenę, rejestrację zwrotu z płatnością do zwrotu, korektę faktury i osobne przyjęcie na stan.

Issue: #1357. Zakres tej części: API, panel, generator danych demo. Ekrany klienta w sklepie powstają na tej samej
gałęzi po STORE-DESIGN cz. 2 (#777); do tego czasu sklep dostaje tylko wygenerowany klient API.

## Poza zakresem

- pouczenia i formularze prawne, prawdziwy zwrot przez bramkę płatności, etykiety przewoźników (#1357);
- naprawa i wymiana towaru w reklamacji: przyjęta reklamacja kończy się zwrotem pieniędzy za reklamowane sztuki
  (D2);
- kilka zwrotów jednego zamówienia: zamówienie ma jeden zwrot (P1 ORDER-MANAGEMENT), więc przyjęte może być jedno
  zgłoszenie (D2);
- załączniki (zdjęcia uszkodzeń), korespondencja w zgłoszeniu, wycofanie zgłoszenia przez klienta.

## Decyzje

Decyzje oznaczone „do decyzji” czekają na właściciela; do tego czasu specyfikacja opisuje rekomendację.

| # | Decyzja | Uzasadnienie |
|---|---|---|
| D1 | **Do decyzji (architektura).** Zgłoszenie to nowy agregat `ReturnRequest` w contexcie Ordering, z własną tabelą `ordering_return_request`, a nie nowy moduł. Przyjęcie blokuje zamówienie, potem zgłoszenie, i w jednej transakcji `command.bus` woła `Order::registerReturn()` z ilościami zgłoszenia. | Zgłoszenie dotyczy wyłącznie zamówienia i korzysta z jego dostępu (token gościa, `sub` klienta), blokady pracownika, wyceny, rejestracji zwrotu, e-maili i retencji. Osobny moduł potrzebowałby portów do każdej z tych rzeczy i transakcji między contextami bez żadnego innego konsumenta. |
| D2 | **Do decyzji (produkt).** Zamówienie ma najwyżej jedno przyjęte zgłoszenie, bo przyjęcie jest jedynym zwrotem zamówienia (P1). Naraz może być otwarte jedno zgłoszenie; po odrzuceniu klient może zgłosić ponownie, łącznie najwyżej 5 zgłoszeń na zamówienie. Przyjęta reklamacja, tak jak zwrot, kończy się zwrotem pieniędzy za przyjęte sztuki (z dostawą tylko przy zwrocie wszystkiego, D7 INVOICING); naprawy i wymiany nie ma. | Bez zmiany modelu zwrotu, płatności do zwrotu, korekty i przyjęcia na stan, które zakładają jeden zwrot na zamówienie. Limit 5 ogranicza zasób, którego nie ogranicza limiter żądań. |
| D3 | **Do decyzji (produkt).** Zgłoszenie jest możliwe tylko dla zamówienia `delivered`: zwrot do 14 dni od `deliveredAt`, reklamacja do 24 miesięcy od `deliveredAt` (granica włącznie, czas Europe/Warsaw do końca dnia). | Terminy ustawowe dla konsumenta; liczy je API, sklep wyświetla wynik. |
| D4 | **Do decyzji (bezpieczeństwo).** Nowa publiczna trasa zapisu gościa `POST /api/v1/orders/{orderId}/return-requests` (klucz: `Order-Access-Token`) i limiter `return_request`: 10 zgłoszeń na godzinę na adres gościa albo na klienta, fail open jak pozostałe. | Zapis bez logowania wymaga limitera i testu obejść (`apps/api/CLAUDE.md`, „API”). Zasób ogranicza D2 (jedno otwarte, 5 na zamówienie). |
| D5 | Przyjęcie to jedna decyzja: rejestracja zwrotu następuje w chwili przyjęcia (pracownik przyjmuje zgłoszenie po odebraniu paczki, jak dziś rejestruje zwrot). Przyjęcie na stan i oznaczenie zwrotu pieniędzy jako wykonanego zostają osobnymi akcjami zamówienia (P4, P3; inne role). | #1357: „decyzja (przyjęcie, odrzucenie z powodem)”; rozdzielenie ról z P6 zostaje. |
| D6 | Pracownik przy przyjęciu może zmniejszyć ilości (0 do zgłoszonej ilości pozycji, co najmniej jedna sztuka w sumie); kwotę pokazuje istniejąca wycena `return-quote`. | Paczka może zawierać mniej, niż zgłoszono. |
| D7 | Wersja zgłoszenia (optimistic locking) chroni decyzję; wersji zamówienia przyjęcie nie porównuje, bo kwota zależy tylko od pozycji zamówienia, które się nie zmieniają, a status sprawdza reguła agregatu pod blokadą. | Notatka albo numer przesyłki dodane do zamówienia nie unieważniają decyzji o zgłoszeniu. |
| D8 | Bez `Idempotency-Key` przy zgłoszeniu: powtórzenie daje 409 `return-request-open` (jedno otwarte zgłoszenie na zamówienie), a sklep pokazuje wtedy istniejące zgłoszenie. | Reguła jednego otwartego zgłoszenia czyni operację idempotentną co do skutku: drugie zgłoszenie nie powstaje. |
| D9 | E-maile: „otrzymaliśmy zgłoszenie” i „zgłoszenie odrzucone” (z powodem) to nowe rodzaje; przyjęcie wysyła istniejący e-mail zwrotu („Zamówienie … wróciło do nas. Zwrócimy płatność.”, P14), bez drugiego e-maila. Znaczniki wysyłki w `ordering_return_request_notification (request_id, kind)` przez `DbalNotificationLedger`. | Jeden mechanizm e-maili (`OnceSender`); znacznik zamówienia `(order_id, kind)` nie pomieściłby kilku zgłoszeń. |
| D10 | Uprawnienia jak przy zwrocie (P6): kolejkę i szczegół widzą `admin`, `support`, `warehouse`; przyjmują i odrzucają `admin`, `support`. | Decyzja o zgłoszeniu jest rejestracją zwrotu. |

## Model (Ordering Domain)

`ReturnRequest`:

- `id` (UUID v7), `orderId`, `sequence` (1–5 w zamówieniu; numer widoczny: `R-100001/1`), `kind`
  (`withdrawal` zwrot, `complaint` reklamacja), `reason`, `description`, `lines` (lista `{variantId, quantity}`),
  `status`, `submittedAt`, `decidedAt`, `decidedBy` (`StaffActor`), `rejectionReason`, `version`.
- Powody (zamknięta lista według rodzaju):
  - zwrot: `changed_mind` („Rezygnuję z zakupu”), `wrong_size` („Nie pasuje rozmiar”), `not_as_expected`
    („Produkt nie spełnia oczekiwań”), `other` („Inny powód”);
  - reklamacja: `damaged` („Produkt uszkodzony”), `defective` („Produkt wadliwy”), `not_as_described`
    („Niezgodny z opisem”), `wrong_item` („Otrzymano inny produkt”), `other` („Inny powód”).
- Opis: tekst wieloliniowy według `App\Shared\Domain\Text` (dozwolony tylko `\n`), do 2000 znaków; wymagany
  (co najmniej 10 znaków) przy reklamacji i przy powodzie `other`, opcjonalny w pozostałych.
- Pozycje: warianty z zamówienia, każdy najwyżej raz, ilość 1 do zamówionej, co najmniej jedna pozycja.
- Statusy: `submitted` (Zgłoszone) → `accepted` (Przyjęte) albo `rejected` (Odrzucone). Decyzja jest ostateczna.
- Fabryka `ReturnRequest::submit(order facts, kind, reason, description, lines, now)` sprawdza reguły zgłoszenia;
  o tym, czy zamówienie przyjmuje zgłoszenie (D3, D2), decyduje `Order::returnRequestWindow(kind, now)` i liczba
  zgłoszeń zamówienia sprawdzana pod blokadą zamówienia.
- `accept(StaffActor, now)` i `reject(StaffActor, reason, now)`: tylko z `submitted`, inaczej
  `ReturnRequestAlreadyDecided` (409, `TypedProblem` `return-request-decided`). Powód odrzucenia: jedna linia,
  1–500 znaków (reguła `StaffNote`), widoczny dla klienta.

## Komendy i zapytania (Ordering Application)

Kolejność blokad: wiersz zamówienia (jak każda komenda pracownika i wygaśnięcie), potem wiersz zgłoszenia.

- `SubmitReturnRequest(orderId, OrderAccess, kind, reason, description, lines)` (`command.bus`): blokada
  zamówienia, dostęp (`Order::grantsAccess`, cudze i nieznane to ten sam 404), okno (D3), brak otwartego zgłoszenia
  (409 `return-request-open`), limit 5 (409 `return-request-limit`), zapis, `ReturnRequestSubmitted` do outboxa.
  Wersji zamówienia nie zmienia. Częściowy unikalny indeks `(order_id) WHERE status = 'submitted'` jest drugą
  zaporą.
- `AcceptReturnRequest(requestId, expectedVersion, note, lines, staff)`: blokada zamówienia, zgłoszenia, wersja
  zgłoszenia, ilości ≤ zgłoszone (D6), `Order::registerReturn(staff, note, now, quantities)` (ta sama reguła,
  notatka P7 i kwota co zwrot z panelu), `ReturnRequest::accept`, zapis obu, `OrderReturned` (korekta faktury,
  e-mail). Zamówienie już zwrócone albo w innym statusie: `order-transition-not-allowed` jak dziś.
- `RejectReturnRequest(requestId, expectedVersion, reason, staff)`: blokada zgłoszenia, wersja, `reject`, zapis,
  `ReturnRequestRejected` (e-mail).
- `ListBackofficeReturnRequests(status?, kind?, after?, perPage)` (DBAL, kursor keyset): `status=submitted` to kolejka
  od najstarszego (`submitted_at ASC, id ASC`), pozostałe od najnowszego; licznik `BoundedCounter` na pierwszej
  stronie; indeks `(status, submitted_at, id)` i `(submitted_at, id)`, test planu pierwszej strony.
- `GetBackofficeReturnRequest(requestId)`: zgłoszenie, numer i status zamówienia, pozycje z nazwą, SKU, zamówioną
  i zgłoszoną ilością, kwota wyceny zgłoszonych sztuk (`Order::returnRefund`, gdy zwrot dozwolony), historia
  (zgłoszenie, decyzja), `canDecide`.

## API

### Sklep (`apps/api/openapi.json`)

| Endpoint | Dostęp | Odpowiedzi |
|---|---|---|
| `POST /api/v1/me/orders/{orderId}/return-requests` body `{kind, reason, description, lines: [{variantId, quantity}]}` | klient (`sub`) | 201 `ReturnRequest`; 401, 404, 409 (`return-request-open`, `return-request-limit`, `return-request-window-closed`), 415, 422, 429, 503 |
| `POST /api/v1/orders/{orderId}/return-requests` ta sama treść | gość, `Order-Access-Token` | jw.; zamówienie klienta albo zły token: 404 |

- `CustomerOrder` (klient i gość) dostaje `returnRequests` (od najstarszego: `id`, `number`, `kind`, `reason`,
  `description`, `lines`, `status`, `submittedAt`, `decidedAt`, `rejectionReason`) i `returnRequestWindow`
  (`{withdrawalUntil, complaintUntil, kinds}`: rodzaje, które można teraz zgłosić; pusta lista, gdy nie można).
  Bez danych pracownika i notatek.
- Limiter `return_request` (D4) na obu trasach; trasa gościa w `access_control` jako wpis `PUBLIC_ACCESS` tylko
  `POST` z zakotwiczonym wyrażeniem.

### Panel (`apps/api/openapi-admin.json`)

| Endpoint | Uprawnienie | Odpowiedzi |
|---|---|---|
| `GET /api/v1/admin/return-requests?status=&kind=&after=&perPage=` | `VIEW_RETURN_REQUESTS` | 200 `{items, nextCursor, total}`; 400, 401, 403, 503 |
| `GET /api/v1/admin/return-requests/{id}` | `VIEW_RETURN_REQUESTS` | 200 `BackofficeReturnRequest`; 401, 403, 404, 503 |
| `POST /api/v1/admin/return-requests/{id}/acceptance` body `{version, note, lines}` | `DECIDE_RETURN_REQUEST` | 200 `BackofficeReturnRequest`; 400, 401, 403, 404, 409 (`return-request-decided`, `order-transition-not-allowed`, wersja), 415, 422, 503 |
| `POST /api/v1/admin/return-requests/{id}/rejection` body `{version, reason}` | `DECIDE_RETURN_REQUEST` | jw. bez `order-transition-not-allowed` |

- `BackofficeOrder` dostaje `returnRequests` (`id`, `number`, `kind`, `status`, `submittedAt`), żeby szczegół
  zamówienia prowadził do zgłoszenia.
- Uprawnienia w `OrderVoter` (D10); 403 przed walidacją treści.

## E-maile (D9)

- Zgłoszenie: „Otrzymaliśmy zgłoszenie R-100001/1 (zwrot|reklamacja) do zamówienia R-100001. Odpowiemy po
  sprawdzeniu.”, z listą pozycji i linkiem statusu (`OrderStatusLink`).
- Odrzucenie: „Zgłoszenie R-100001/1 zostało odrzucone. Powód: …”, z linkiem statusu.
- Przyjęcie: istniejący e-mail zwrotu (`SendReturnReceived`).

## Panel (`apps/admin`)

Ekrany według wzorca Paces Minimal (`docs/adr/ui-reference-templates.md`, `docs/features/admin-design/spec.md`) i skilla
`admin-patterns`:

- menu „Zgłoszenia” w grupie zamówień; lista z filtrem statusu (domyślnie „Zgłoszone”) i rodzaju, kolumny: numer,
  zamówienie, rodzaj, powód, liczba sztuk, data, status;
- szczegół: dane zgłoszenia, pozycje, wycena, historia, link do zamówienia; akcje „Przyjmij” (okno z ilościami,
  kwotą z wyceny i notatką) i „Odrzuć” (okno z powodem), tylko gdy `canDecide`;
- szczegół zamówienia: sekcja „Zgłoszenia” z linkami.

## Dane osobowe

Opis zgłoszenia może zawierać dane osobowe: dla zamówień rzeczywistych (`demo = false`) retencja
(`PersonalDataRetention`) czyści opis zgłoszeń starszych niż 30 dni od zgłoszenia (`docs/features/privacy/spec.md`).

## Generator danych demo

`DemoData` wstawia zgłoszenia (`COPY`, deterministycznie z `Prng`): każde wygenerowane zamówienie zwrócone po
dostarczeniu ma przyjęte zgłoszenie (wszystkie pozycje, jak generowane zwroty; zgłoszone 1–5 dni przed `returned_at`,
po `delivered_at`), a część dostarczonych zamówień zgłoszenia otwarte (w oknie D3 względem `--anchor`) i odrzucone.
Rodzaj: około 70% zwrotów, 30% reklamacji. `GENERATOR_VERSION` rośnie.

## Wymagania

| # | Wymaganie | Sprawdzenie |
|---|---|---|
| R1 | Klient i gość zgłaszają zwrot albo reklamację pozycji własnego zamówienia `delivered` w oknie D3; cudze, nieznane i zły token: 404; poza oknem, otwarte zgłoszenie, limit: 409; złe dane: 422 z polem. | testy jednostkowe `ReturnRequest`, funkcjonalne obu tras, kontrakt wejścia |
| R2 | Dwa równoległe zgłoszenia jednego zamówienia dają jedno zgłoszenie i 409. | test współbieżności |
| R3 | Przyjęcie rejestruje zwrot zamówienia z ilościami zgłoszenia (albo mniejszymi), kwotą zwrotu z wyceny, korektą faktury i e-mailem zwrotu; przyjęcie na stan i wykonanie zwrotu pieniędzy działają jak dla zwrotu z panelu. | test funkcjonalny przyjęcia, `CorrectInvoiceOnReturnFlowTest` na ścieżce zgłoszenia |
| R4 | Równoległe przyjęcie i odrzucenie albo przyjęcie i zwrot z panelu dają jeden wynik i 409. | test współbieżności |
| R5 | Odrzucenie z powodem zmienia status i wysyła e-mail z powodem; klient widzi status i powód. | testy funkcjonalne, test e-maila |
| R6 | Uprawnienia: macierz ról D10, 401 bez tokenu i z tokenem drugiego realmu, 403 przed walidacją. | `AdminRouteAccessTest`, test macierzy votera |
| R7 | Limiter `return_request` na obu trasach, test limit + 1 i obejść. | test limitu |
| R8 | Kolejka panelu: filtr, keyset, licznik, plan pierwszej strony bez `Sort`. | test funkcjonalny listy, test planu |
| R9 | Generator tworzy zgłoszenia zgodne ze zwrotami i statusami zamówień. | test generatora (`demo-data-smoke`) |
| R10 | Panel: lista, szczegół, okna decyzji; klawiatura, focus, `aria-live`, stany, 375 px; wygląd jak wzorzec. | testy Vitest, skill `qa` na stosie |

## Założenia do sprawdzenia

- `Order::registerReturn` przyjmuje ilości zgłoszenia bez zmiany (lista `ReturnedQuantity`); kwota i korekta liczą
  się jak dla zwrotu z panelu.
- Zgłoszenie nie zmienia wersji zamówienia (zapis tylko wiersza zgłoszenia pod blokadą zamówienia).
