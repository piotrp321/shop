# POST-SALE: zgłoszenia zwrotów i reklamacji

Klient i gość sami zgłaszają zwrot (odstąpienie od umowy) albo reklamację pozycji dostarczonego zamówienia i widzą
status zgłoszenia. Pracownik obsługuje zgłoszenia w panelu: kolejka, szczegół, przyjęcie albo odrzucenie z powodem.
Przyjęcie woła istniejący zwrot zamówienia (`docs/features/order-management/spec.md`, P1–P4; INVOICING D7, F8, F9):
wycenę, rejestrację zwrotu z płatnością do zwrotu, korektę faktury i osobne przyjęcie na stan. Zamówienie może mieć
wiele zwrotów (D2): istniejący zwrot rozszerza się z jednego na listę, bez drugiego mechanizmu.

Epik #1357: API, panel i generator danych demo; epik POST-SALE-STORE (#1371): ekrany klienta i gościa w sklepie
(sekcja „Sklep”). Specyfikacje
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
| D2 | Zamówienie ma wiele zwrotów. Każde przyjęte zgłoszenie i każdy zwrot zarejestrowany w panelu to osobny zwrot zamówienia z własnymi sztukami, płatnością do zwrotu, przyjęciem na stan i korektą faktury. Suma zwróconych sztuk pozycji nie przekracza zamówionej ilości; sztuki z otwartych zgłoszeń nie mogą trafić do kolejnego zgłoszenia ani do zwrotu z panelu (wracają przyjęciem zgłoszenia albo zostają u klienta po jego odrzuceniu; zwrot z panelu wszystkich sztuk przy otwartym zgłoszeniu to 422). Kwota zwrotu to wartość wszystkich zwróconych sztuk po tym zwrocie minus wartość przed nim, a dostawa wraca ze zwrotem, który zamyka wszystkie sztuki. Zamówienie zostaje `delivered`, dopóki nie wrócą wszystkie sztuki, wtedy przechodzi na `returned`; zwrot z `shipped` (paczka niedoręczona) obejmuje całe zamówienie jak dziś. Przyjęta reklamacja kończy się zwrotem pieniędzy za przyjęte sztuki; naprawy i wymiany nie ma. Bez limitu liczby zgłoszeń na zamówienie: nadużycia ogranicza limiter żądań (D4). Decyzja właściciela z 2026-12-10. | Klient zwraca jedną rzecz, a pół roku później reklamuje inną z tego samego zamówienia. Różnica wartości narastających trzyma sumę zwrotów pozycji w jej wartości i zgadza się z różnicą VAT korekt (INVOICING, „Kwoty korekty”). |
| D3 | Samoobsługa klienta i gościa przyjmuje zgłoszenie tylko dla zamówienia `delivered`: zwrot do 14 dni od `deliveredAt`, reklamacja do 24 miesięcy od `deliveredAt` (granica włącznie, do końca dnia w Europe/Warsaw). Terminy nie ograniczają pracownika: zwrot z panelu i przyjęcie zgłoszenia po terminie działają jak dziś. Bez dodatkowych wyjątków prawnych. Decyzja właściciela z 2026-12-10. | Terminy ustawowe dla konsumenta; liczy je API, sklep wyświetla wynik. Pracownik rozstrzyga sytuacje nietypowe ręcznie. |
| D4 | Nowa publiczna trasa zapisu gościa `POST /api/v1/orders/{orderId}/return-requests` (klucz: `Order-Access-Token`) i osobny limiter `return_request` w istniejącym mechanizmie limitów: 10 zgłoszeń na godzinę na adres gościa (`BY_GUEST`) albo na klienta (`BY_CUSTOMER`), fail open jak pozostałe. Decyzja właściciela z 2026-12-10. | Zapis bez logowania wymaga limitera i testu obejść (`apps/api/CLAUDE.md`, „API”); wspólny licznik z innym limitem łączyłby budżety niezależnych operacji. |
| D5 | Przyjęcie to jedna decyzja: rejestracja zwrotu następuje w chwili przyjęcia (pracownik przyjmuje zgłoszenie po odebraniu paczki, jak dziś rejestruje zwrot). Przyjęcie na stan i oznaczenie zwrotu pieniędzy jako wykonanego zostają osobnymi akcjami zwrotu (P4, P3; inne uprawnienia). | #1357: „decyzja (przyjęcie, odrzucenie z powodem)”; rozdzielenie uprawnień z P6 zostaje. |
| D6 | Pracownik przy przyjęciu może zmniejszyć ilości (0 do zgłoszonej ilości pozycji, co najmniej jedna sztuka w sumie); kwotę pokazuje istniejąca wycena `return-quote`. | Paczka może zawierać mniej, niż zgłoszono. |
| D7 | Wersja zgłoszenia (optimistic locking) chroni decyzję; wersji zamówienia przyjęcie nie porównuje, bo kwota zależy tylko od pozycji i wcześniejszych zwrotów, a te sprawdza reguła agregatu pod blokadą zamówienia. | Notatka albo numer przesyłki dodane do zamówienia nie unieważniają decyzji o zgłoszeniu. |
| D8 | Zgłoszenie wymaga `Idempotency-Key` (istniejący mechanizm złożenia zamówienia: klucz i odcisk treści). | Zamówienie może mieć kilka otwartych zgłoszeń, więc podwójne kliknięcie bez klucza dałoby dwa. |
| D9 | E-maile: „otrzymaliśmy zgłoszenie” i „zgłoszenie odrzucone” (z powodem) to nowe rodzaje; przyjęcie wysyła istniejący e-mail zwrotu (P14), raz na każdy zwrot. Znaczniki wysyłki w `ordering_order_return_notification (return_id, kind)` i `ordering_return_request_notification (request_id, kind)` (każda z kluczem obcym do swojej tabeli) przez `DbalNotificationLedger`. | Jeden mechanizm e-maili (`OnceSender`); znacznik zamówienia `(order_id, kind)` nie pomieści kilku zwrotów ani zgłoszeń. |
| D10 | Uprawnienia jak przy zwrocie (P6): kolejkę i szczegół widzi `returns.view`; przyjmuje i odrzuca `returns.decide`. | Decyzja o zgłoszeniu jest rejestracją zwrotu. |
| D11 | Reklamacja ma termin odpowiedzi z art. 7a ustawy o prawach konsumenta: 14 dni od dnia zgłoszenia, liczone dniami kalendarzowymi w Europe/Warsaw (dzień zgłoszenia się nie liczy, art. 111 § 2 KC; ostatni dzień to dzień zgłoszenia + 14, a gdy wypada w sobotę albo dzień ustawowo wolny od pracy, następny dzień, który nim nie jest, art. 115 KC). Dni wolne: niedziele i święta z ustawy o dniach wolnych od pracy, także ruchome (Poniedziałek Wielkanocny, Boże Ciało) i Wigilia od 2025 roku; liczy je sama klasa, bez kalendarza zewnętrznego. Licznik pulpitu stosuje tę regułę jako jedną granicę `submitted_at` wyliczaną w PHP (termin rośnie z dniem zgłoszenia). Reklamacja `submitted` jest po terminie od północy dnia po ostatnim dniu. Zwrot (odstąpienie) nie ma terminu odpowiedzi; terminu wykonania zwrotu pieniędzy (`refundDueAt`, 14 dni od zwrotu) to nie zmienia. Termin liczy API (`ComplaintAnswerDeadline`), panel tylko go wyświetla. Bez mechanizmu SLA, workerów, eskalacji, powiadomień i automatycznych decyzji. Decyzja właściciela z 2026-12-15. | Brak odpowiedzi w terminie oznacza uznanie reklamacji (art. 7a ust. 1), więc obsługa musi widzieć sprawy zagrożone; liczenie w jednym miejscu daje ten sam wynik na liście, w szczególe i na pulpicie. |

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
- Persystencja: tabela `ordering_order_return` (zwrot, płatność, przyjęcie na stan, `request_id` zgłoszenia bez klucza
  obcego, bo zgłoszenie wskazuje zwrot kluczem obcym); kolumny `return_lines`, `restock_*` i płatności zwrotu znikają
  z `ordering_order`, które zachowuje płatność po anulowaniu. Kolejka „Zwroty pieniędzy” i lista zamówień czytają
  podsumowanie oczekujących płatności w `ordering_order` (`pending_refund_amount` suma, `pending_refund_due_at`
  najbliższy termin), zapisywane tym samym wersjonowanym `UPDATE` zamówienia.
- Invoicing: korekta dla każdego zwrotu, bez kolumny zwrotu w dokumencie: n-ta korekta zwrotu odpowiada n-temu
  zwrotowi zamówienia, bo korekty powstają po kolei pod blokadą zamówienia; ponowienie wystawia korekty tylko zwrotów
  bez korekty. Korekta danych nabywcy ze zmianą NIP jest niemożliwa po pierwszym zwrocie (jak dziś po zwrocie).
- Panel zamówienia: sekcja „Zwroty” jako tabela zwrotów (numer z chwilą, pracownikiem i notatką, sztuki, kwota,
  zwrot pieniędzy ze stanem i terminem, przyjęcie na stan); akcje zwrotu (wykonanie płatności, przyjęcie na stan)
  i linki do zgłoszenia i korekty są przyciskami w wierszu zwrotu; okno zwrotu przyjmuje pozostałe sztuki.
- E-maile zwrotu mają znaczniki wysyłki na zwrot (`ordering_order_return_notification`), e-maile zgłoszeń na
  zgłoszenie i rodzaj (`ordering_return_request_notification`).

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
- `ListBackofficeReturnRequests(status?, kind?, search?, after?, perPage)` (DBAL, kursor keyset): `status=submitted`
  to kolejka od najstarszego (`submitted_at ASC, id ASC`), więc reklamacje po terminie (D11) są na jej początku;
  pozostałe od najnowszego; licznik `BoundedCounter` na pierwszej stronie; indeksy `(status, submitted_at, id)`
  i `(submitted_at, id)`, test planu pierwszej strony. Wyszukiwanie `q` ma zamknięty format: numer zamówienia
  (`R-100001`, wszystkie jego zgłoszenia) albo zgłoszenia (`R-100001/1`), wielkość litery `R` bez znaczenia; czyta
  zamówienie po unikalnym numerze i jego zgłoszenia po indeksie `order_id` (test planu), bez nowego indeksu. Pozycja
  listy ma klienta (imię i nazwisko, e-mail zamówienia), pierwszą pozycję zgłoszenia (nazwa, zdjęcie) i liczbę pozycji,
  chwilę decyzji, kwotę zwrotu przyjętego zgłoszenia (`refundAmount`, `null` bez zwrotu) oraz termin odpowiedzi
  (`answerDueOn`, `answerOverdue`, D11). Eksport CSV listy stosuje ten sam filtr `q`.
- `GetOrderQueues` (pulpit i liczniki listy): przy uprawnieniu do zgłoszeń liczy zgłoszenia `submitted`
  (`returnRequests`) i reklamacje `submitted` po terminie odpowiedzi (`overdueComplaints`: `submitted_at` przed
  północą dnia `dzisiaj − 14` w Europe/Warsaw), oba `BoundedCounter` z limitem kolejek i w cache kolejek. Pulpit
  pokazuje je w kolejce „Zgłoszenia do decyzji” pracownikom z `returns.view`.
- `GetBackofficeReturnRequest(requestId)`: zgłoszenie, numer i status zamówienia, pozycje z nazwą i wariantem (pozycja zamówienia nie ma SKU), zamówioną,
  zwróconą i zgłoszoną ilością, wycena zgłoszonych sztuk (`Order::returnRefund`, gdy zwrot dozwolony), chwile
  zgłoszenia i decyzji (bez osobnej listy historii), termin odpowiedzi reklamacji (D11), `canDecide`. Wycenę mniejszych ilości w oknie przyjęcia daje
  istniejąca wycena zwrotu zamówienia (`/orders/{orderId}/return-quote`).
- Zły kursor listy to 400 tym samym wyjątkiem co lista zamówień.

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
| `GET /api/v1/admin/return-requests?status=&kind=&q=&customerId=&after=&perPage=` | `returns.view` | 200 `{items, nextCursor, total}`; 400, 401, 403, 503 |
| `GET /api/v1/admin/return-requests/{id}` | `returns.view` | 200 `BackofficeReturnRequest`; 401, 403, 404, 503 |
| `POST /api/v1/admin/return-requests/{id}/acceptance` body `{version, note, lines}` | `returns.decide` | 200 `BackofficeReturnRequest`; 400, 401, 403, 404, 409 (`return-request-decided`, `order-transition-not-allowed`, wersja), 415, 422, 503 |
| `POST /api/v1/admin/return-requests/{id}/rejection` body `{version, reason}` | `returns.decide` | jw. bez `order-transition-not-allowed` |

- Istniejące akcje zwrotu wskazują zwrot: `refund-completion` i `return-restock` dostają `returnId` (`null` przy
  płatności po anulowaniu); `BackofficeOrder` ma `returns` (lista zwrotów) zamiast pojedynczych `refund`
  i `restock` oraz `returnRequests` (`id`, `number`, `kind`, `status`, `submittedAt`).
- Uprawnienia `returns.view` i `returns.decide` (`#[IsGranted]`, D10); 403 przed walidacją treści. Obie decyzje obsługuje jeden kontroler; konflikty
  panelu mają schemat konfliktu zamówienia (`BackofficeOrderConflictProblem`) z typem `return-request-decided`,
  sklepu własny `ReturnRequestConflictProblem`.

## E-maile (D9)

- Zgłoszenie: „Otrzymaliśmy zgłoszenie R-100001/1 (zwrot|reklamacja) do zamówienia R-100001. Odpowiemy po
  sprawdzeniu.”, z listą pozycji i linkiem statusu (`OrderStatusLink`).
- Odrzucenie: „Zgłoszenie R-100001/1 zostało odrzucone. Powód: …”, z linkiem statusu.
- Przyjęcie i zwrot z panelu: istniejący e-mail zwrotu (`SendReturnReceived`), raz na zwrot.

## Panel (`apps/admin`)

Ekrany według wzorca Paces Minimal (`docs/adr/ui-reference-templates.md`, `docs/features/admin-design/spec.md`) i skilla
`admin-patterns`:

- menu „Zgłoszenia” w grupie zamówień; nad listą kafle kolejek „Zgłoszenia do decyzji”, „Reklamacje po terminie”
  i „Zwroty pieniędzy” (te same liczniki co pulpit); wyszukiwanie po numerze zgłoszenia (`R-100001/1`) albo zamówienia
  (`R-100001`), filtr statusu (domyślnie „Zgłoszone”, także „Wszystkie”) i rodzaju, eksport CSV z tymi samymi filtrami;
  kolumny: numer z rodzajem i powodem, produkt (miniatura, nazwa, liczba sztuk), zamówienie z klientem, kwota, data
  zgłoszenia, termin odpowiedzi (D11, „Po terminie”) albo data decyzji, status, akcje; poniżej 640 px karty;
- karta zgłoszenia według Paces `apps-ticket-details`: dane zgłoszenia, pozycje z miniaturą i SKU, wycena, termin
  odpowiedzi; karta „Zwrot” przyjętego zgłoszenia (numer zwrotu, kwota, zwrot pieniędzy z terminem, przyjęcie na stan,
  korekta z linkiem z `finance.invoices.view`); karta „Zgłaszający” (klient z linkiem z `customers.view`, e-mail, telefon, doręczenie); „Historia” złożona z istniejących danych zgłoszenia, zwrotu i korekty (bez
  osobnego zapisu historii). Dane zwrotu, klienta i korekty panel czyta z istniejących odczytów zamówienia i jego
  dokumentów. Akcje „Przyjmij” (okno z ilościami, kwotą z wyceny i wymaganą notatką zwrotu, jak przy zwrocie
  z panelu) i „Odrzuć” (okno z wymaganym powodem), tylko gdy `canDecide`;
- pulpit: wiersze „Zgłoszenia do decyzji” i „Reklamacje po terminie” w „Do zrobienia”;
- szczegół zamówienia: sekcje „Zwroty” i „Zgłoszenia”.

## Sklep (`apps/store`)

- Sekcja „Zwroty i reklamacje” na stronie szczegółów zamówienia klienta (`/konto/zamowienia/<id>`) i statusu gościa
  (`/zamowienie/<id>#<token>`): terminy z `returnRequestWindow`, lista zgłoszeń od najnowszego (numer i data, rodzaj
  i powód, produkty z ilościami, status z datą decyzji i powodem odrzucenia), przycisk zgłoszenia tylko gdy API podaje
  rodzaj (`kinds`) i pozycję z `requestableQuantity > 0`. Wygląd: `docs/features/store-design/spec.md`, „Konto”.
- Formularz w oknie modalnym: rodzaj (tylko z `kinds`, z terminem), powód (opcjonalny przy zwrocie), ilości pozycji
  od 0 do `requestableQuantity`, opis. Reguły (wymagany powód, opis reklamacji, długości, sztuki) sprawdza API; 422
  pokazuje błąd przy polu i przenosi na nie fokus, 409 terminu i 404 zamykają okno z komunikatem i odświeżają
  zamówienie, 429 podaje komunikat API. Po przyjęciu: komunikat z numerem zgłoszenia (`aria-live`, fokus) i odświeżona
  lista.
- BFF: `POST /api/account/orders/<id>/return-requests` (sesja) i `POST /api/orders/<id>/return-requests` (nagłówek
  `Order-Access-Token`), oba z `Idempotency-Key` z przeglądarki: klucz jest jeden dla tej samej treści, więc ponowienie
  po błędzie sieci nie tworzy drugiego zgłoszenia; zmiana treści i konflikt klucza dają nowy. BFF przekazuje tylko pola
  kontraktu i adres klienta dla limitera (D4); 401 API w trasie klienta kończy sesję, w trasie gościa to 503.

## Dane osobowe

Opis zgłoszenia może zawierać dane osobowe: retencja (`PersonalDataRetention`) czyści opis zgłoszeń z `demo = false`
starszych niż 30 dni od zgłoszenia, w osobnych partiach po częściowym indeksie (`docs/features/privacy/spec.md`, P8).
Flaga `demo` jest własna zgłoszenia: każde zgłoszenie z API ma `false`, `true` zapisuje tylko generator i symulator ruchu demo (`docs/features/demo-traffic/spec.md`, D3).

## Generator danych demo

`DemoData` wstawia zwroty do `ordering_order_return`, zgłoszenia i płatności do zwrotu (`COPY`, deterministycznie
z osobnego strumienia `Prng`, więc zamówienia się nie zmieniają), dla wszystkich trzech kolejek: zwroty całe,
częściowe i kolejne tego samego zamówienia, każdy z przyjętym zgłoszeniem; zwroty rozliczone i do wykonania (część po
terminie), przyjęte na stan (ruch magazynowy jak `CommandBusReturnedStock`) i jeszcze nie; zgłoszenia otwarte (paczka
w drodze albo decyzja po `--anchor`, w tym reklamacje po terminie D11), odrzucone i przyjęte; wpłaty po terminie
i podwójne, rozliczone i do zwrotu. Rodzaj: około 70% zwrotów, 30% reklamacji. Każdy zwrot ma swoją korektę faktury
(`Invoice::correctReturn()`). Losowanie osób i kont się nie zmienia, więc `GENERATOR_VERSION` zostaje
(`docs/features/demo-data/spec.md`, „Zwroty, zgłoszenia i wpłaty do zwrotu”).

## Wymagania

| # | Wymaganie | Sprawdzenie |
|---|---|---|
| R1 | Klient i gość zgłaszają zwrot albo reklamację dostępnych sztuk własnego zamówienia `delivered` w oknie D3; cudze, nieznane i zły token: 404; poza oknem: 409; sztuki niedostępne i złe dane: 422 z polem; powtórzenie klucza: 200. | testy jednostkowe `ReturnRequest`, funkcjonalne obu tras, kontrakt wejścia |
| R2 | Zamówienie ma wiele zwrotów: suma sztuk ≤ zamówione, suma kwot pozycji ≤ ich wartość, dostawa raz przy ostatnim, status `returned` dopiero po wszystkich sztukach. | testy jednostkowe `Order` |
| R3 | Przyjęcie rejestruje zwrot z ilościami zgłoszenia (albo mniejszymi), płatnością do zwrotu, korektą faktury tego zwrotu i e-mailem; przyjęcie na stan i wykonanie płatności działają na wskazanym zwrocie. | testy funkcjonalne, `CorrectInvoiceOnReturnFlowTest` dla dwóch zwrotów |
| R4 | Równoległe zgłoszenia tych samych sztuk, równoległe przyjęcie i odrzucenie, przyjęcie i zwrot z panelu sztuk zgłoszenia kończą się przyjęciem i 409/422. | testy współbieżności |
| R5 | Odrzucenie z powodem zmienia status i wysyła e-mail z powodem; klient widzi status i powód. | testy funkcjonalne, test e-maila |
| R6 | Uprawnienia: `returns.view` i `returns.decide` (D10), 401 bez tokenu i z tokenem drugiego realmu, 403 przed walidacją. | `AdminRouteAccessTest` |
| R7 | Limiter na obu trasach zgłoszenia, test limit + 1 i obejść. | test limitu |
| R8 | Kolejka panelu: filtr, wyszukiwanie po numerze, keyset, licznik, plan pierwszej strony bez `Sort`, plan wyszukiwania po indeksie zamówienia; kolejka „Zwroty pieniędzy” obejmuje płatności wszystkich zwrotów. | testy funkcjonalne list, testy planów |
| R12 | Termin odpowiedzi reklamacji (D11): ostatni dzień w Europe/Warsaw także przy zgłoszeniu wieczorem UTC, zmianie czasu i końcu roku, przesunięty za sobotę, niedzielę i święto (stałe, ruchome, Wigilia od 2025); po terminie dopiero od północy dnia po ostatnim; zwrot i zgłoszenie rozpatrzone nigdy po terminie; licznik pulpitu z tą samą granicą (zgodność na każdym dniu kilku lat). | `ComplaintAnswerDeadlineTest`, `GetOrderQueuesHandlerTest`, testy funkcjonalne kolejek |
| R9 | Generator tworzy zwroty (całe, częściowe, kolejne; rozliczone i nie; przyjęte na stan i nie), korekty, zgłoszenia we wszystkich statusach i wpłaty do zwrotu zgodne z regułami agregatów. | `OrderGeneratorTest`, `OrderStepsTest`, `InvoiceStepTest`, `demo-data:verify` |
| R11 | Sklep: klient i gość zgłaszają zwrot i reklamację z sekcji zamówienia i widzą status i powód odrzucenia; cudze zamówienie i zły token w BFF: 404; klawiatura, focus, `aria-live`, stany, 375 px; wygląd jak wzorzec. | testy Vitest BFF i komponentu, E2E `post-sale-store.spec.ts`, skill `qa` |
| R10 | Panel: lista i szczegół zgłoszeń, okna decyzji, zwroty w szczególe zamówienia; klawiatura, focus, `aria-live`, stany, 375 px; wygląd jak wzorzec. | testy Vitest, skill `qa` na stosie |
