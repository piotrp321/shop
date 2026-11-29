# Zwrot pieniędzy przez operatora płatności: krótki projekt

Nic nie implementowałem i nie zapisałem żadnych plików w repo. Projekt opiera się na obecnym kodzie i specyfikacjach
(`docs/features/order-management/spec.md`, P3/P5/A2; `docs/features/payment/spec.md`, A2/A3; `docs/vision.md`, „Zakres po MVP”, pkt 2).

## Stan obecny (co zastajemy)

- Zwrot pieniędzy należy do Ordering. `Order::cancel()` (pracownik) i `Order::registerReturn()` zakładają
  `Refund` (pełne brutto z dostawą, termin +14 dni). `CompleteRefund` → `Order::completeRefund()` tylko oznacza go
  jako wykonany (kto, kiedy, notatka). Status zamówienia się nie zmienia, nie ma zdarzenia ani e-maila (P5).
  Endpoint: `POST /api/v1/admin/orders/{id}/refund-completion`, uprawnienie `COMPLETE_REFUND` (admin, support).
- Payment zależy od Ordering, nigdy odwrotnie (Deptrac: `Payment_Infrastructure → Ordering_Application`;
  spec płatności A2: opłacenie to komenda `MarkOrderPaid` na `command.bus`, „bez zdarzeń między Payment i Ordering”).
  Ordering zna tylko `paymentId`. Dostawcę i `providerPaymentId` zna Payment.
- Port `PaymentProvider` ma tylko `createSession`, `cancelSession` i `parseWebhook`. Symulator (`PaymentSimulator`)
  nie ma API zwrotów (`TransactionStatus`: open/paid/rejected/cancelled).
- Osobno Payment oznacza płatności do zwrotu ręcznego (`refund_required_reason`: po terminie, po anulowaniu, podwójna).
  Panel ich nie pokazuje (#221).
- Spec ORDER-MANAGEMENT wprost wyłącza „zwrot pieniędzy u dostawcy płatności”, a wizja stawia „prawdziwy operator
  płatności ze zwrotami” w zakresie po MVP i wymaga porównania integracji z własną budową.

## Proponowany przebieg

1. **Panel, „Zwróć”.** Przycisk zastępuje „Oznacz zwrot jako wykonany” przy zwrocie do wykonania. Dialog potwierdzenia
   pokazuje kwotę i numer zamówienia, a notatka jest opcjonalna. Wywołanie:
   `POST /api/v1/admin/orders/{id}/refund` `{version, note}`. Nowa komenda Ordering `RequestRefund`: blokada
   zamówienia, wersja, `Order::requestRefund(staff, note, now)`. Zwrot przechodzi `pending → requested`, a zamówienie
   zapisuje zdarzenie `RefundRequested {orderId, paymentId, amount, currency}` w outboxie, w tej samej transakcji.
   Odpowiedź 200 `BackofficeOrder` ze zwrotem „W trakcie”. **Operatora nie wołamy w transakcji z blokadą zamówienia.**
2. **Payment zleca zwrot.** Handler w Payment (transport `events`) wykonuje nową komendę `RefundPayment`.
   Najpierw zapisuje nowy rekord `PaymentRefund` (`id`, `paymentId`, kwota, status `pending`, `providerRefundId?`,
   powód błędu), unikalny dla zwrotu zamówienia. Dopiero potem woła `PaymentProvider::refund(providerPaymentId,
   amount, idempotencyKey = id zwrotu)`. Powtórzenie wiadomości (ponowienie Messengera, awaria po wywołaniu) trafia
   do tego samego rekordu i do tego samego klucza idempotencji u operatora, więc nie da drugiego zwrotu.
   Niedostępny operator (`PaymentProviderUnavailable`): ponowienia z backoffem. Po wyczerpaniu ponowień zwrot
   kończy się wynikiem „nieudany” (krok 4).
3. **Potwierdzenie.** Operator potwierdza synchronicznie albo webhookiem `refund.succeeded` / `refund.failed`.
   Webhooki zwrotów weryfikujemy tak samo jak płatności: podpis, deduplikacja po id zdarzenia, zgodność kwoty
   i waluty. Payment wywołuje w Ordering komendę `CompleteRefundAtProvider(orderId, executedAt)` na `command.bus`,
   tak samo jak `MarkOrderPaid`. Zwrot przechodzi `requested → completed` z aktorem `system`, a zamówienie
   zapisuje zdarzenie `RefundCompleted`. Odpowiedź na obie ścieżki potwierdzenia (synchroniczną i webhook) jest
   idempotentna: druga zastaje zwrot `completed` i niczego nie zmienia.
4. **Odmowa albo błąd trwały.** `FailRefundAtProvider(orderId, reason)` przestawia zwrot `requested → failed`.
   Panel pokazuje go w filtrze „Zwroty do wykonania” z przyczyną po polsku. Pracownik może zlecić go ponownie
   („Zwróć ponownie”: nowy `PaymentRefund` z nowym kluczem) albo, jeśli zostawimy tę ścieżkę, oznaczyć jako
   wykonany ręcznie (D5).
5. **E-mail.** Klient dostaje e-mail dopiero po potwierdzeniu operatora (`RefundCompleted`), a nie po kliknięciu.
   Nowy `SendRefundCompleted` używa `NotificationSender::sendOnce` i nowego `NotificationKind::RefundCompleted`
   (lease i ponowienia jak w obecnych e-mailach). Treść na przykład: „Zwróciliśmy 249,00 zł za zamówienie R-100001
   na rachunek albo kartę, z której zapłaciłeś. Pieniądze mogą pojawić się w ciągu kilku dni roboczych.”

Kierunek zależności zostaje: Payment czyta zdarzenie Ordering i woła komendy Ordering. Ordering nie dostaje portu do
Payment. To jednak zmienia zasadę A2 („bez zdarzeń między Payment i Ordering”) i wymaga reguły Deptrac dla zdarzenia
(dziś zdarzenia są w `Ordering_Domain`, a Payment może sięgać tylko do `Ordering_Application`), stąd decyzja D2.

## Zmiany według obszarów

- **Ordering (domena):** maszyna stanów `Refund`: `pending → requested → completed | failed`, `failed → requested`.
  Ręczne `completeRefund` zostaje albo znika (D5). Nowe pola: `requestedAt`, `requestedBy`, `failureReason`,
  aktor wykonania `staff | system`. Nowe zdarzenia: `RefundRequested`, `RefundCompleted`. Migracja `ordering_order`
  dostaje kolumny i nowe reguły CHECK. Częściowy indeks `(refund_due_at, id)` dla filtra „do wykonania” trzeba
  przeliczyć według nowego znaczenia filtra (D4).
- **Payment:** encja `PaymentRefund` i tabela `payment_refund` z unikalnością (`payment_id`, klucz), port
  `PaymentProvider::refund()` oraz zdarzenia zwrotów w `parseWebhook` (`ProviderEvent` z rodzajem: płatność albo
  zwrot). Do tego handler zdarzenia i adaptery `DemoTransferProvider` i `DemoCardProvider`.
- **PaymentSimulator:** API zwrotów w dwóch różnych formatach, żeby adaptery nadal coś tłumaczyły:
  - przelew: `POST /api/transactions/{id}/refunds` z `Idempotency-Key`;
  - karta: `POST /v1/refunds {session, amount}`.

  Oba zwracają tylko opłaconą transakcję, nie dopuszczają sumy zwrotów ponad zapłaconą kwotę i są idempotentne
  po kluczu. Podpisane webhooki zwrotu idą obecnym transportem `payment_simulator`. Symulator potrzebuje też
  deterministycznego sposobu na odmowę (do testów i E2E), na przykład konfiguracji transakcji z seeda.
- **API i klienci:** nowy endpoint i DTO, problem `refund-not-requestable` (409) obok `refund-not-pending`, potem
  `make -C apps/api openapi` i `make api-client`. Wołających spoza klientów (`e2e/`, `load/`, `infra/k8s/smoke/`,
  zestawy zgodności wejścia) szukamy przez `git grep refund-completion`.
- **Panel:**
  - przycisk „Zwróć” i dialog;
  - statusy zwrotu „Do wykonania”, „W trakcie”, „Wykonany”, „Nieudany: …” w sekcji „Zwrot pieniędzy” i na liście;
  - status asynchroniczny w `aria-live`;
  - przycisk zablokowany w trakcie żądania;
  - focus po zamknięciu dialogu;
  - widok 375 px.

  Panel pokazuje to, co policzy API (`canRequestRefund`), sam niczego nie liczy.
- **Sklep (opcjonalnie):** szczegóły zamówienia klienta mogą pokazywać „Zwrot wykonany”. Bez tego klient dowie się
  o zwrocie tylko z e-maila.
- **DemoData:** generator zamówień ze statusami zwrotów (`OrderGenerator`) musi znać nowe stany. Zamówienia demo nie
  mają transakcji w symulatorze, więc „Zwróć” na nich kończy się czytelnym „Nieudany: operator nie zna płatności”,
  a nie błędem 500 (albo seed zakłada transakcje; D6).
- **Chart i compose:** nowe sekrety nie są potrzebne, bo zwroty używają tych samych kluczy API i sekretów webhooków.
  Jeśli dojdzie nowy transport albo zmienna, ta sama zmiana trafia do chartu.
- **Dokumentacja:** nowa specyfikacja `docs/features/refunds/` (albo rozdział w specyfikacji płatności). Zmiany:
  P3 i P5 w ORDER-MANAGEMENT, usunięcie linii z „Poza zakresem” obu specyfikacji, A2 w specyfikacji płatności.

## Przypadki brzegowe do testów

- Podwójne kliknięcie i dwie równoległe sesje panelu: wygrywa wersja zamówienia, drugie żądanie dostaje 409
  („zwrot już zlecony” albo konflikt wersji). Test wstrzymuje odpowiedź i dopiero wtedy wysyła drugie żądanie.
- Wiadomość `RefundRequested` dostarczona dwa razy. Proces ginie po wywołaniu operatora, a przed zapisem
  `providerRefundId`. Ponowienie ma użyć tego samego klucza idempotencji i nie może dać drugiego zwrotu.
- Webhook zwrotu przychodzi przed odpowiedzią synchroniczną. Ten sam webhook przychodzi dwa razy. Webhook podaje
  inną kwotę niż zwrot.
- Operator niedostępny (timeout 5 s, 5xx, 429) podczas ponowień i po ich wyczerpaniu.
- Zwrot zostaje w `requested` bez żadnej odpowiedzi operatora (D7).
- Płatność nieznana u operatora, zamówienie bez `paymentId` albo z płatnością innej waluty.
- Komunikaty błędów po polsku, także `violations[].title`. Notatka z NBSP, NUL i U+2028 według reguły `StaffNote`.
- Uprawnienia: `warehouse` i `marketing` dostają 403, także przy bezpośrednim wywołaniu endpointu.

## Decyzje do podjęcia (przed specyfikacją)

- **D1. Co znaczy „status zwrotu”.**
  - Rekomendacja: status samego zwrotu w zamówieniu (`do wykonania / w trakcie / wykonany / nieudany`), a status
    zamówienia zostaje `cancelled` albo `returned`.
  - Alternatywa: nowy `OrderStatus::Refunded` z wpisem historii. Wada: miesza cykl towaru z pieniędzmi i gubi
    informację, czy zamówienie anulowano, czy zwrócono towar. Wymaga też zmian w tabeli przejść, filtrach,
    licznikach panelu i sklepie.
- **D2. Granica Ordering i Payment.**
  - Rekomendacja: zdarzenie Ordering konsumowane przez Payment plus komendy zwrotne. Zmienia A2 i wymaga reguły
    Deptrac dla zdarzenia (przeniesienie do `Ordering_Application` albo nowy wyjątek).
  - Alternatywa: port Ordering do Payment. Odwraca kierunek zależności i grozi cyklem.
  - Druga alternatywa: przeniesienie własności zwrotów do Payment, co łączy się z #221.

  To decyzja architektoniczna dla właściciela.
- **D3. Operator.**
  - Rekomendacja: najpierw obecne symulatory z rozszerzonym portem.
  - Prawdziwy operator (np. PayU, Przelewy24, Stripe) to osobny epik z porównaniem integracji, zgodnie z wizją.
    Port projektujemy tak, żeby jego adapter wszedł bez zmian w Ordering.
- **D4. Filtr „Zwroty do wykonania” i „Po terminie”.** Czy `requested` liczy się do wykonania i do terminu 14 dni?
  Propozycja: „do wykonania” = `pending` + `failed`; „W trakcie” to osobny filtr; termin dotyczy wszystkich
  niewykonanych.
- **D5. Ręczne oznaczenie zostaje jako awaryjne?** Na przykład zwrot przelewem, gdy operator odmawia. Propozycja:
  tak, tylko ze stanu `failed`, z wymaganą notatką i bez e-maila albo z tym samym e-mailem (do decyzji).
- **D6. Zwroty oznaczone przez Payment (#221)** (po terminie, podwójne, po anulowaniu): w tym zakresie czy osobno?
  Propozycja: osobno, ale `PaymentRefund` projektujemy tak, żeby #221 z niego korzystał.
- **D7. Zwrot zawieszony w `requested`.** Do wyboru:
  - CronJob, który pyta operatora o status (jak `payment:close-abandoned`);
  - tylko alert i oznaczenie w panelu po N godzinach.

  Propozycja na start: alert i oznaczenie w panelu.
- **D8. Zwroty częściowe** zostają poza zakresem (jak dziś P1).
- **D9. E-mail na demo (worf.pl)** nie wychodzi na zewnątrz (konfiguracja demo). Trzeba też ustalić, czy klient
  dostaje drugi e-mail przy ręcznym wykonaniu (D5).

## Plan i ryzyko

- Ryzyko `CRITICAL`, bo dotyczy pieniędzy, idempotencji i współbieżności. Specyfikacja przez `/brainstorm`, plan
  przez `/planner`, potem epik.
- Szkic zadań:
  1. Domena `Refund` i komenda `RequestRefund` z endpointem (TDD).
  2. Symulator: API i webhooki zwrotów.
  3. Payment: `PaymentRefund`, port, adaptery, handler (TDD).
  4. Potwierdzenie i odmowa do Ordering oraz e-mail.
  5. Panel.
  6. E2E na stosie: „Zwróć” → webhook symulatora → status „Wykonany” → e-mail w Mailpit; plus ścieżka odmowy.
  7. Dokumentacja i DemoData.
- Zadania 2 i 1 mogą iść równolegle po ustaleniu kontraktu portu.
- Na koniec przegląd całej zmiany: `architecture-reviewer` (D2) i `qa-adversarial` (idempotencja, wyścigi,
  webhooki).
