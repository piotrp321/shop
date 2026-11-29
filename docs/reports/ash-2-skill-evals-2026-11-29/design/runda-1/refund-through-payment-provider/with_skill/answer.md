# Projekt: zwrot pieniędzy przez operatora płatności („Zwróć” w panelu)

Poniżej jest projekt. Niczego nie zaimplementowałem ani nie zapisałem w repo. Na końcu zebrałem decyzje, które należą do Ciebie. Każda ma rekomendację, więc wystarczy jedna odpowiedź „przyjmuję rekomendacje”.

## 1. Co jest dziś (sprawdziłem w kodzie)

- Zwrot pieniędzy to value object `Refund` w agregacie `Order` (`apps/api/src/Ordering/Domain/Refund.php`). Ma kwotę (całe brutto z dostawą), termin (+14 dni, `Order::REFUND_TIME`) i dwa stany: do wykonania albo wykonany (`completedAt`, `completedBy`, notatka). Zakładają go `cancel` (anulowanie opłaconego przez pracownika) i `registerReturn` (zwrot towaru). Zamówienie ma najwyżej jeden zwrot.
- „Oznacz zwrot jako wykonany” woła `POST /api/v1/admin/orders/{orderId}/refund-completion`, a ten uruchamia `CompleteRefundHandler`: blokada zamówienia, wersja, `completeRefund`, zapis. Bez zdarzenia i bez wpisu w historii. Uprawnienie to `COMPLETE_REFUND` (role `admin` i `support`, order-management P6).
- Decyzja P5 w `docs/features/order-management/spec.md` mówi wprost, że wykonanie zwrotu pieniędzy jest **bez e-maila**. E-maile wychodzą z handlerów zdarzeń z outboxu (`SendReturnReceived`, `SendOrderCancelled`) i są wysyłane raz, przez `ordering_order_notification` (`NotificationKind`).
- Port `PaymentProvider` ma tylko `createSession`, `cancelSession` i `parseWebhook`, bez zwrotu. Symulator (`PaymentSimulator/Http/*ApiController`) też nie ma API zwrotu. Ma tworzenie i anulowanie sesji oraz webhooki `PAID`/`REJECTED`.
- Granice modułów (`apps/api/deptrac.yaml`, komentarz nad `Payment_Domain`): Payment zależy od Ordering jednokierunkowo (`Payment_Infrastructure` → `Ordering_Application`). Ordering nie zależy od Payment w żadnej warstwie. Wywołanie operatora może więc wyjść tylko z Payment.
- Płatność, która opłaciła zamówienie, to `Order::paymentId()`. Dostawcę i identyfikator transakcji u dostawcy (`providerPaymentId`) zna tylko Payment.
- Payment ma już osobne oznaczenie „do zwrotu ręcznego” (`Payment::requireRefund`, `RefundReason`: płatność po terminie, po anulowaniu, podwójna). Nie ma ono `Refund` w Ordering i jest poza panelem (#221, order-management P3).
- `StartPaymentHandler` woła dostawcę wewnątrz transakcji (limit 5 s). Tam to jest bezpieczne, bo zbędna sesja płatności nic nie kosztuje i da się ją anulować.
- Generator danych demo zapisuje kolumny zwrotu przez COPY (`DemoData/Orders/OrderGenerator.php:423`). Zmiana kolumn dotyka więc też generatora i `demo-data:verify`.
- Wizja: prawdziwy operator płatności ze zwrotami jest w „Zakresie po MVP”. Taki epik zaczyna się od porównania integracji z własną budową (`docs/vision.md`, „Zakres po MVP”). Etap demo pozwala na reset i seed zamiast migracji, która zachowuje dane. Poprawność płatności i współbieżności obowiązuje w pełni.

## 2. Strona biznesowa (do potwierdzenia w decyzjach)

- **Kto:** `admin` i `support`, czyli te same role co dziś przy wykonaniu zwrotu. Sprawdza to voter w API, nie tylko ukrycie przycisku.
- **Co jest zwracane:** całe brutto zamówienia z dostawą, jednorazowo, na tę płatność, która opłaciła zamówienie. Bez zwrotów częściowych (order-management P1).
- **Kiedy da się kliknąć:** zamówienie ma zwrot w stanie „Do wykonania” albo „Nieudany”. Przycisk znika, gdy zwrot jest „W toku” albo „Wykonany”.
- **Co widzi pracownik:** po kliknięciu zwrot od razu przechodzi w stan „W toku” (toast „Zlecono zwrot u operatora”). Po potwierdzeniu przez operatora jest „Wykonany”: z datą, z pracownikiem, który zlecił, i z operatorem jako wykonawcą. Gdy operator odmówi albo jest niedostępny dłużej niż przez ponowienia, zwrot ma stan „Nieudany” z powodem po polsku. Wraca wtedy do kolejki „Zwroty do wykonania”, a termin i oznaczenie „Po terminie” liczą się dalej.
- **Co widzi klient:** e-mail „Zwróciliśmy płatność” dopiero po potwierdzeniu przez operatora, nie po kliknięciu. Przy nieudanym zwrocie klient nie dostaje e-maila; sprawa zostaje w panelu.

## 3. Projekt

### 3.1 Przebieg

1. **Zlecenie (żądanie HTTP z panelu).** Nowy endpoint w `Payment_UI`: `POST /api/v1/admin/orders/{orderId}/refund` z `version` i nagłówkiem `Idempotency-Key`. Uprawnienie `COMPLETE_REFUND`. Komenda Payment `RequestRefund` w jednej transakcji `command.bus`:
   - zagnieżdżony dispatch do Ordering, przez nowy port w `Payment_Infrastructure` i ten sam wzorzec co `MarkOrderPaid`: `StartRefund(orderId, expectedVersion, staff)`. Komenda blokuje zamówienie, sprawdza wersję i przestawia `Refund` z „Do wykonania” albo „Nieudany” na „W toku”. Zwraca kwotę, walutę i `paymentId`;
   - Payment zakłada rekord `PaymentRefund {id (UUID, zarazem klucz idempotencji u operatora), paymentId, amount, status: requested, requestedBy, createdAt}`. Wcześniej sprawdza, że płatność jest `succeeded` i że jej kwota równa się kwocie zwrotu. Przy różnicy rzuca błąd domeny 409 i nie woła operatora;
   - w tej samej transakcji i na tym samym połączeniu zapisuje wiadomość `SubmitRefund(refundId)` na transport Doctrine. To ten sam wzorzec co `ExpireUnpaidOrder` (payment A4). Zlecenie i wiadomość są więc atomowe.
   - Odpowiedź to widok zamówienia ze zwrotem „W toku”. Operator nie jest wołany w żądaniu.
2. **Wysłanie do operatora (worker).** `SubmitRefundHandler` woła `PaymentProvider::refund(providerPaymentId, amount, refundId)` poza blokadą zamówienia, z limitem 5 s jak każde wywołanie portu. Wyniki:
   - operator przyjął zwrot, a wynik przyjdzie webhookiem: `submitted`;
   - operator od razu potwierdził: `succeeded`, dalej jak w kroku 3;
   - operator odmówił: `failed` z powodem, a Ordering dostaje `FailRefund` (zwrot „Nieudany”);
   - `PaymentProviderUnavailable` albo przekroczenie czasu: wyjątek i ponowienie przez Messenger. Ponowienie jest bezpieczne, bo niesie ten sam `refundId` jako klucz idempotencji. Po wyczerpaniu ponowień obsługa transportu `failed` przestawia zwrot na „Nieudany”.
3. **Potwierdzenie (webhook operatora).** Istniejący `WebhookController` i `HandleProviderWebhook` (podpis, deduplikacja po `eventId`, limit żądań D9) dostają drugi rodzaj zdarzenia, czyli zwrot zakończony sukcesem albo odmową. Przy sukcesie Payment oznacza `PaymentRefund` jako `succeeded` i w tej samej transakcji wysyła do Ordering `ConfirmRefund(orderId)`. Ten ustawia `Refund` jako „Wykonany” z aktorem `system`/operator i zapisuje zdarzenie `RefundCompleted` do outboxu.
4. **E-mail.** `SendRefundCompleted` na `event.bus` wysyła e-mail raz, przez `NotificationSender` z nowym `NotificationKind::RefundCompleted`. Wzorzec jest ten sam co w `SendReturnReceived`: lease, ponowienia, `Unrecoverable` przy braku zamówienia.

### 3.2 Najważniejsze decyzje techniczne (proponuję; agregaty i persystencja są niżej w decyzjach właściciela)

- **Operator wołany po zatwierdzeniu zlecenia, nie w transakcji żądania.** Odrzucona alternatywa to synchroniczne wywołanie w transakcji, tak jak w `StartPayment`. Problem pojawia się, gdy przelew już wyszedł, a odpowiedź nie dotarła w 5 s. Rollback zostawia wtedy pieniądze zwrócone bez śladu w systemie, a ponowne kliknięcie zleca drugi zwrot. Przy zwrocie pieniędzy skutek poza bazą musi mieć zapisaną intencję i klucz idempotencji, zanim wyjdzie żądanie.
- **Klucz idempotencji u operatora to `PaymentRefund.id`.** Dzięki temu ponowienie wiadomości, restart workera po wywołaniu, ale przed zapisem wyniku, i ponowne dostarczenie webhooka nie dają drugiego zwrotu.
- **Stan zwrotu w `Refund`, bez nowego `OrderStatus`.** Stany: `due` → `processing` → `completed`, a z `processing` także → `failed` → (ponowne zlecenie) `processing`. `cancelled` i `returned` zostają statusami zamówienia. Odrzucona alternatywa to status zamówienia `refunded`. Zmieniłby tabelę przejść, filtry, kolejki panelu, modele odczytu, generator demo i historię statusów, a zwrot pieniędzy jest cechą prostopadłą do cyklu zamówienia. Wpis w historii przy wykonaniu zwrotu: patrz D2.
- **Ordering pozostaje właścicielem zwrotu, Payment wykonuje go u operatora.** To zgodne z order-management P3 i z kierunkiem zależności. Ordering nie dowiaduje się o operatorze. Dostaje tylko komendy `StartRefund`, `ConfirmRefund` i `FailRefund` na `command.bus`, wołane z Payment.
- **Ręczne „Oznacz jako wykonany” zostaje jako ścieżka awaryjna,** ale `CompleteRefund` odrzuca zwrot „W toku” (409). Bez tego ręczne oznaczenie w trakcie zwrotu u operatora dałoby podwójną wypłatę albo rozjechany stan.
- **Symulator:** dwa nowe API, każde w kształcie swojego dostawcy, jak dziś przy sesjach:
  - `demo-transfer`: `POST …/transactions/{id}/refunds` z nagłówkiem `Idempotency-Key`, kwota w groszach;
  - `demo-card`: `POST …/v1/refunds` z `{session, amount: "123.45"}` i nagłówkiem idempotencji.

  Do tego podpisane webhooki zwrotu wysyłane transportem `payment_simulator` z jego ponowieniami. Odmowę wyzwala deterministyczny znacznik testowy (np. konkretna kwota albo flaga w transakcji demo), żeby testy i E2E przechodziły ścieżkę błędu. Symulator odrzuca zwrot transakcji nieopłaconej i drugi zwrot z innym kluczem tej samej transakcji (409). Ten sam klucz zwraca istniejący zwrot.

### 3.3 Zmiana stanu: współbieżność, ponowienia, awarie

| Sytuacja | Zachowanie |
|---|---|
| Podwójne kliknięcie, ten sam `Idempotency-Key` | Drugie żądanie zwraca wynik pierwszego (powtórzenie), bez drugiego `PaymentRefund`. |
| Dwie karty albo nieaktualny widok | `StartRefund` z `expectedVersion`: przegrany dostaje `OrderModifiedConcurrently` (409). Zwrot „W toku” z innej karty daje nowy problem `refund-in-progress` (409, komunikat po polsku). |
| Zlecenie równolegle z ręcznym „Oznacz jako wykonany” | Oba idą przez blokadę i wersję zamówienia. Po zleceniu ręczne oznaczenie daje 409 (`processing`). Po ręcznym oznaczeniu zlecenie dostaje `RefundNotPending`. |
| Najwyżej jeden aktywny zwrot płatności | Częściowy unikalny indeks `payment_refund(payment_id) WHERE status IN ('requested','submitted','succeeded')`. To druga linia obrony za blokadą zamówienia. |
| Worker pada po wywołaniu operatora, przed zapisem | Wiadomość wraca (`redeliver_timeout`), ten sam klucz, operator zwraca istniejący zwrot, zapis wyniku jest idempotentny. |
| Wyczerpane ponowienia (operator leży) | Zwrot przechodzi na „Nieudany” z powodem „Operator niedostępny”, a pracownik może zlecić ponownie. Nowa próba to nowy `PaymentRefund`, bo poprzedni jest `failed`. Wiadomość ląduje w `failed`; istniejące alerty na transport `failed` do sprawdzenia, patrz Z5. |
| Webhook sukcesu po „Nieudany” (operator jednak wykonał) | Payment zapisuje `succeeded`, Ordering `ConfirmRefund` przyjmuje go także z `failed` (pieniądze faktycznie wyszły). Log `error` mówi, że stan był sprzeczny. Gdy w tym czasie zlecono drugą próbę, ta druga kończy się u operatora odmową „już zwrócono”. Zostaje to sprawdzone testem. |
| Duplikat webhooka | Istniejąca deduplikacja `(provider, eventId)`. `ConfirmRefund` na zwrocie już wykonanym niczego nie zmienia. |
| Inni konsumenci | `BackofficeOrderView`, `BackofficeOrderListRefund`, kolejki `pendingRefunds`/`overdueRefunds` (Backoffice). „W toku” liczy się jako niewykonany, więc zostaje w kolejce terminów, a filtr `refund=pending` pokazuje stan. Częściowy indeks `(refund_due_at, id)` zostaje bez zmian, bo warunek „niewykonany” się nie zmienia. Widok klienta (`CustomerOrderView`) nie pokazuje zwrotu i nie musi. Indeks wyszukiwania i cache sklepu nie są dotknięte. |
| Awaria w połowie zlecenia | Jedna transakcja: zlecenie, przejście `Refund` i wiadomość zapisują się razem albo wcale. |

Skala: zwroty to rzadkie operacje panelu, a nie gorąca ścieżka. Ryzyko dotyczy tylko kolejek panelu przy 50 mln zamówień. Ich zapytania czytają już częściowy indeks zwrotów niewykonanych, a nowy stan go nie poszerza. Osobny pomiar nie jest potrzebny, poza sprawdzeniem planu zapytania kolejek po migracji na profilu `medium` (Z4).

## 4. Wymagania sprawdzalne

| # | Wymaganie | Czym sprawdzone |
|---|---|---|
| W1 | „Zwróć” przy zwrocie „Do wykonania” lub „Nieudany” zakłada zlecenie, przestawia zwrot na „W toku” i nie woła operatora w żądaniu. | test funkcjonalny endpointu (atrapa portu bez wywołań w żądaniu) |
| W2 | Operator dostaje kwotę równą brutto zamówienia i klucz równy `PaymentRefund.id`; ponowienie wiadomości wysyła ten sam klucz. | test integracyjny handlera z symulatorem; test ponowienia |
| W3 | Potwierdzenie operatora daje „Wykonany” i dokładnie jeden e-mail. Duplikat webhooka i ponowienie zdarzenia nie wysyłają drugiego. | test integracyjny webhook → outbox → mailer (Mailpit w CI) |
| W4 | Odmowa i wyczerpane ponowienia dają „Nieudany” z powodem po polsku; ponowne zlecenie działa. | testy handlera; scenariusz E2E ze znacznikiem odmowy w symulatorze |
| W5 | Równoległe zlecenie z dwóch kart: jeden zwrot u operatora, drugi dostaje 409. Ręczne oznaczenie zwrotu „W toku” daje 409. | test współbieżności (dwa połączenia, wstrzymana transakcja) |
| W6 | Kwota płatności ≠ kwota zwrotu albo płatność nie `succeeded`: 409, bez wywołania operatora. | test jednostkowy i funkcjonalny |
| W7 | `marketing` i `warehouse` dostają 403; brak `version`, zły typ, zły `Idempotency-Key` dają 4xx z polem naruszenia. | testy funkcjonalne (lista jakości: błędy API) |
| W8 | Panel: przycisk, dialog i stan zwrotu działają z klawiatury, status w `aria-live`, focus po akcji i po błędzie; widok 375 px. Odświeżenie w trakcie zlecenia nie nadpisuje pól. | testy widoku (Vitest) i E2E panelu |
| W9 | Webhook zwrotu ze złym podpisem: 400, bez zmiany stanu. | test funkcjonalny `WebhookController` |
| W10 | Generator demo i `demo-data:verify` znają nowe stany zwrotu. | suity `demo-data`, `demo-data-orders` |

TDD dotyczy logiki domeny (przejścia `Refund`, `PaymentRefund`) i handlerów: test najpierw, faza RED w raporcie.

## 5. Założenia

Zweryfikowane, ze źródłem: lista w punkcie 1 (pliki podane przy każdym punkcie). Atomowy zapis wiadomości na transporcie Doctrine w transakcji komendy ma precedens w payment A4 (`ExpireUnpaidOrder`, ten sam `default` w `messenger.yaml`).

Do sprawdzenia przed implementacją albo w pierwszym zadaniu:

- **Z1** Kwota opłacającej płatności równa się `Refund.amount` (brutto z dostawą) dla każdego opłaconego zamówienia, także z kodem rabatowym i dostawą. Sposób: odczyt `MarkOrderPaid` i porównania kwot w webhooku oraz zapytanie SQL na danych `medium`, tylko do odczytu, w uzgodnionym oknie.
- **Z2** Który transport przyjmie `SubmitRefund`: istniejący Doctrine (`jobs` albo `scheduled`), jeśli jego konsument (`worker` albo `worker-commands`) i polityka ponowień pasują, albo nowy. Nowy transport oznacza też zmianę w chartcie (`infra/k8s/charts/shop`, transporty workera) w tym samym PR. Sposób: `messenger.yaml` i `values.yaml` chartu. Domyślne `max_retries` i opóźnienia ustawiamy jawnie, na przykład 5 prób w ciągu około 10 minut, nie zostawiamy wartości domyślnej.
- **Z3** Czy obsługa „wiadomość w `failed`” powinna przestawiać zwrot na „Nieudany”. Messenger nie ma haka „po ostatnim ponowieniu” w handlerze. Do sprawdzenia w kodzie `symfony/messenger` z lockfile (`SendFailedMessageForRetryListener`, zdarzenie `WorkerMessageFailedEvent` z `willRetry()`). Gdyby to wymagało własnego listenera, alternatywą jest licznik prób w `PaymentRefund` i decyzja w samym handlerze.
- **Z4** Plan zapytań kolejek i filtra `refund=pending` po zmianie schematu, na profilu `medium` (nie na pustej bazie).
- **Z5** Czy istniejące alerty obejmują rosnący transport `failed`; jeśli nie, potrzebny jest alert na zwroty „W toku” starsze niż godzina.
- **Z6** (tylko przy prawdziwym operatorze, D1) Semantyka zwrotów u operatora: idempotencja, potwierdzenie asynchroniczne, okno czasowe zwrotu, zwrot przelewu na rachunek. Sposób: dokumentacja operatora i środowisko testowe, z porównaniem integracji zgodnie z wizją.

## 6. Plan (kilka PR-ów, po kolei)

1. **Specyfikacja:** aktualizacja `docs/features/order-management/spec.md` (P3, P5, nowe stany), `docs/features/payment/spec.md` (port, symulator, `PaymentRefund`, webhook zwrotu) i `docs/vision.md` (zwrot dopisany do operacji z `Idempotency-Key`). Potem przegląd projektu przez agenta `verifier` (opus) przed implementacją, bo zmiana dotyka agregatu, persystencji i granicy Payment↔Ordering.
2. **Symulator i adaptery:** API zwrotu obu dostawców, webhooki zwrotu, `PaymentProvider::refund` i parsowanie zdarzeń zwrotu w adapterach. Niezależne od 3, można robić równolegle.
3. **Ordering:** stany `Refund`, `StartRefund`/`ConfirmRefund`/`FailRefund`, blokada „W toku” w `CompleteRefund`, `RefundCompleted` i e-mail, migracja (etap demo: reset i seed), generator demo i `verify`.
4. **Payment i panel:** `PaymentRefund`, `RequestRefund`, `SubmitRefund`, obsługa webhooka, endpoint, eksport OpenAPI i klient panelu, przycisk i stany w `OrderDetailView`, E2E ścieżki sukcesu i odmowy. Zależy od 2 i 3.

Brak nowych zależności: wystarcza `symfony/http-client` i Messenger. Przy prawdziwym operatorze dochodzą sekrety jako sekret środowiska GitHub i w chartcie; to osobny epik.

## 7. Decyzje do Ciebie (każda z rekomendacją)

- **D1 Operator.** Rekomendacja: zwroty w dwóch udawanych dostawcach symulatora, za tym samym portem. Prawdziwy operator to osobny epik po MVP, z porównaniem integracji (`docs/vision.md`, „Zakres po MVP”). Alternatywa: od razu sandbox prawdziwego operatora, co oznacza nową integrację, sekrety i zmianę zasady „dostawcy są udawani”.
- **D2 „Status zwrotu”.** Rekomendacja: stan zwrotu w zamówieniu („Do wykonania”, „W toku”, „Wykonany”, „Nieudany”), bez nowego statusu zamówienia, za to z wpisem w historii przy zleceniu i przy wykonaniu, żeby było widać, kto zlecił i kiedy operator potwierdził. Alternatywa: status zamówienia `refunded` po `cancelled` albo `returned`.
- **D3 E-mail do klienta.** Rekomendacja: jeden e-mail po potwierdzeniu przez operatora, z kwotą i numerem zamówienia, bez terminu księgowania. Treść do Twojej akceptacji, np. „Zwróciliśmy 249,00 zł za zamówienie R-100001 na metodę, którą zapłaciłeś. Pieniądze mogą pojawić się na koncie w ciągu kilku dni roboczych.”. Przy nieudanym zwrocie bez e-maila. To zmienia przyjętą decyzję P5.
- **D4 Ścieżka ręczna.** Rekomendacja: „Oznacz jako wykonany” zostaje dla zwrotu „Do wykonania” i „Nieudany” (np. przelew poza systemem po odmowie operatora), te same role, bez e-maila. Alternatywa: usunąć ją. Wtedy odmowa operatora nie ma wyjścia bez poprawki w bazie.
- **D5 Zakres źródeł zwrotu.** Rekomendacja: teraz tylko zwroty Ordering (anulowanie przez pracownika, zwrot towaru). Płatności oznaczone przez Payment (`refund_required_reason`: po terminie, po anulowaniu, podwójna) dostaną ten sam mechanizm w #221. Dojdzie tam przycisk przy płatności zamiast przy zamówieniu, bo dla nich nie ma `Refund` w Ordering.
- **D6 Uprawnienia.** Rekomendacja: zlecenie zwrotu przez operatora mają te same role co dziś wykonanie zwrotu (`admin`, `support`, uprawnienie `COMPLETE_REFUND`). Alternatywa: tylko `admin`, bo wypłata wychodzi automatycznie.
- **D7 Architektura (agregat i persystencja).** Rekomendacja: w Payment nowa encja i tabela `payment_refund` (zlecenia zwrotu, klucz idempotencji i stan u operatora) jako osobny agregat. W Ordering rozszerzony `Refund` o stany i nowe komendy wołane z Payment, w istniejącym kierunku zależności. Alternatywa: zlecenie jako zdarzenie z Ordering konsumowane przez Payment. Wymagałoby to zdarzeń Ordering → Payment, a dziś między tymi modułami ich nie ma (payment A2), i dawałoby stan „kliknięto, ale Payment jeszcze nie wie”.
- **D8 Kwota różna od płatności.** Rekomendacja: przy niezgodności kwoty płatności i zwrotu system odmawia automatycznego zwrotu (409, komunikat „Kwota płatności różni się od kwoty zwrotu. Wykonaj zwrot ręcznie.”), a pracownik używa ścieżki ręcznej. Bez zwrotów częściowych (P1).

Po Twojej odpowiedzi zapisuję decyzje w specyfikacjach (krok 1 planu) i przekazuję projekt do `verifier` przed implementacją.
