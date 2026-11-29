# Subskrybent `OrderPaid` wysyłający fakturę: jak go podpiąć i jak uniknąć drugiej faktury

Nic nie uruchamiałem i nie zmieniałem żadnych plików. Opieram się na skillu `messaging`, `apps/api/CLAUDE.md`, `config/packages/messenger.yaml` i kodzie e-maili zamówienia. Najbliższy wzór w repo to `SendPaymentReceived` + `NotificationSender::sendOnce` + `DbalOrderNotifications`.

## 1. Podpięcie do kolejek: nowego transportu nie potrzebujesz

`OrderPaid` (`App\Ordering\Domain\OrderPaid`, tylko `orderId` i `occurredAt`) już przechodzi całą drogę zdarzenia:

1. `MarkOrderPaidHandler` na `command.bus` publikuje zdarzenie. Routing `DomainEvent: outbox` zapisuje je do outboxa w transakcji, która opłaca zamówienie.
2. `worker` konsumuje `outbox`, a `RelayDomainEventToBroker` przekazuje zdarzenie do RabbitMQ na transport `events`.
3. Tam konsumuje je ten sam `worker`.

Subskrybent to zwykły handler:

```php
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class SendInvoice { public function __invoke(OrderPaid $event): void { ... } }
```

- **`fromTransport: 'events'` jest obowiązkowe.** Bez niego handler uruchomiłby się już przy relayu z outboxa, czyli drugi raz. To pierwsze źródło podwójnej faktury.
- **Bez zmian w `routing`, w workerach, w compose i w chartcie, jeśli chodzi o kolejki.** Własny transport (np. z inną strategią ponowień) oznaczałby:
  - przydział do workera,
  - compose i chart w tym samym PR,
  - wpis w `app.messaging.redeliver_timeouts`, jeśli to Doctrine.

  Nie widzę takiej potrzeby.
- **Gdzie leży handler (decyzja otwarta).** Jeśli w Ordering (`src/Ordering/Application/EventHandler`), może subskrybować domenowe `OrderPaid` jak e-maile. Jeśli to nowy moduł (np. Invoicing), Deptrac nie pozwoli mu sięgać do `Ordering\Domain`. Wtedy Ordering musi wystawić zdarzenie integracyjne w swojej warstwie Application, a handler komendy musi je przetłumaczyć przed outboxem (wzór: `IntegrationEvents::translate` w Catalog). To decyzja o granicy modułów, więc trzeba ją uzgodnić przed implementacją.
  - Nowa klasa zdarzenia dostaje w tym samym PR zapis w `tests/Fixtures/MessageSerialization` (`MessageVersionCompatibilityTest`).
  - `OrderPaid` zapis już ma.
- **Dane faktury czytaj zapytaniem o bieżący stan zamówienia, nie ze zdarzenia.** Zdarzenie może przyjść powtórzone albo w innej kolejności niż inne zdarzenia.
  - Nieistniejące zamówienie: `UnrecoverableMessageHandlingException`, jak w `SendPaymentReceived`.
  - Co zrobić, gdy zamówienie w chwili obsługi jest już anulowane albo zwrócone (wystawić, pominąć, korekta), to decyzja produktowa do zapisania w specyfikacji.
- **`event.bus` nie ma `doctrine_transaction`.** Każdy krok zatwierdza się od razu. Nie zamykaj wywołania HTTP w transakcji bazy.

## 2. Jak nie wysłać faktury dwa razy

Źródła duplikatu:
- powtórne dostarczenie z `events`,
- ponowienie po błędzie,
- `app:messaging:failed-retry`,
- dwa workery z tą samą wiadomością po `redeliver_timeout`,
- crash workera albo timeout po tym, jak API przyjęło żądanie.

Potrzebne są dwie warstwy.

### a) Lokalne zajęcie wysyłki z lease, jak `NotificationSender::sendOnce`

Przebieg: `claim` (warunkowy `INSERT … ON CONFLICT … DO UPDATE … WHERE sent_at IS NULL AND (claimed_until IS NULL OR claimed_until <= now) RETURNING 1`), potem wysyłka, potem `markSent`.

- Wynik `alreadySent`: nic nie rób.
- Wynik `inProgress`: `RecoverableMessageHandlingException` z opóźnieniem do końca lease + 1 s.
- Gdzie trzymać znacznik:
  - w Ordering: nowy `NotificationKind` (np. `invoice`) w `ordering_order_notification`, a wtedy zmienia się lista `kind` w `docs/features/order-management/spec.md`;
  - w osobnym module: własna tabela z tym samym wzorcem przez DBAL (lista wyjątków w skillu `persistence`).
- Znacznik jest poza agregatem `Order`, więc wysłanie faktury nie podnosi wersji zamówienia.

### b) Idempotencja po stronie zewnętrznego API (warunek konieczny)

`sendOnce` daje „najwyżej jedną wysyłkę naraz i żadnej po `markSent`”, ale nie daje „dokładnie raz”. Dwa przypadki nadal kończą się drugą fakturą:

- **Handler ginie między wysyłką a `markSent`.** Po lease kolejny handler wysyła ponownie (komentarz w `NotificationSender` mówi to wprost).
- **Wywołanie kończy się timeoutem albo błędem sieci po tym, jak API przyjęło żądanie.** `sendOnce` zwalnia zajęcie i rzuca wyjątek dalej. Ponowienie transportu `events` wysyła drugi raz.

Przy e-mailu to akceptowalne, przy fakturze nie. Dlatego:

- **Przekazuj deterministyczny klucz idempotencji**, jeśli API go obsługuje (nagłówek albo pole: `orderId` + rodzaj, albo lokalny numer faktury nadany przed wywołaniem). Ten sam klucz idzie przy każdym ponowieniu.
- **Jeśli API nie ma kluczy, ale pozwala szukać po referencji zewnętrznej**, przed ponowną wysyłką sprawdź, czy faktura z tą referencją już istnieje.
- **Jeśli API nie daje żadnego z tych dwóch (decyzja otwarta):** błąd niejednoznaczny (timeout po wysłaniu) nie powinien zwalniać zajęcia i ponawiać automatycznie. Lepiej zostawić wiadomość w `failed` do ręcznego sprawdzenia, niż wystawić dwie faktury. To wymaga wariantu `sendOnce`, który odróżnia „na pewno nie wysłano” (błąd połączenia przed wysłaniem, odpowiedź 5xx) od „nie wiadomo”.

### c) Czas wywołania musi być krótszy od lease

Lease ma 5 minut (`OrderNotifications::LEASE`). Klient HTTP musi mieć `timeout` i `max_duration`, wzorem `ProviderHttp` w Payment (5 s). Inaczej lease wygaśnie w trakcie wywołania i drugi handler wyśle równolegle.

Dodaj test tego ograniczenia, jak `SmtpTimeoutWithinTheLeaseTest` dla SMTP. Krótki timeout chroni też innych konsumentów `events` w tym samym `worker`, które czekałyby za wolnym API.

## 3. Ponowienia, `failed` i obserwowalność

- **Błąd przejściowy (sieć, timeout, 5xx, 429):** zwykły wyjątek. Transport `events` ponawia około 26 minut (1, 3, 9, 27, 81, 243 s, potem 4 × 300 s), potem wiadomość trafia do `failed`.
- **Błąd trwały (4xx walidacji, odrzucone dane):** `UnrecoverableMessageHandlingException`, od razu `failed`. Wzór tłumaczenia błędów: `ReindexProductOnPriceChange`.
- **Zajęte zajęcie:** `RecoverableMessageHandlingException`, ponawiane bez limitu prób.
- **Ponowienie z `failed`:** tylko `app:messaging:failed-retry`. Jest bezpieczne dzięki znacznikowi `sent_at` i kluczowi idempotencji. Na serwerze `make -C infra/k8s failed-retry` to krok „zgoda użytkownika”.
- **Sentry:** błąd po ostatniej próbie zgłasza listener Messengera bundla. Nie dodawaj własnego zgłaszania obok.
- **Logi:** komunikaty wyjątków bez danych klienta i bez klucza API. Nowy format danych klienta w logach wymaga wzorca w `SentryEventFilter::MASKS` i w Alloy w tym samym PR.
- **Nagłówki śledzenia:** wywołanie wychodzące nie niesie `sentry-trace` ani `baggage` (`trace_propagation_targets: []`).
- **Konfiguracja API:**
  - adres i klucz przez zmienne środowiska;
  - nowa zmienna albo sekret to ta sama zmiana w compose (`infra/scripts/init-env.sh`) i w chartcie w tym samym PR;
  - klucz nigdy nie trafia do repozytorium.
- **Zależności:** `symfony/http-client` już jest w `composer.json`, więc żadnej nie dodajesz.

## 4. Testy (TDD: najpierw test, który nie przechodzi)

- **Jednostkowe testy handlera z fałszywym portem API i znaczników:**
  - zamówienie już zafakturowane: brak wywołania;
  - zajęcie trzymane przez innego: wyjątek odzyskiwalny z opóźnieniem;
  - błąd API: zwolnienie zajęcia (albo jego zatrzymanie przy błędzie niejednoznacznym) i wyjątek do ponowień;
  - crash między wysyłką a `markSent`: druga wysyłka z tym samym kluczem idempotencji;
  - 4xx: `failed` od razu;
  - brak zamówienia.
- **Integracyjne testy adaptera znaczników na Postgresie:** równoległe `claim`, wygasły lease, `release`.
- **Adapter HTTP na `MockHttpClient`:** mapowanie statusów, timeout, klucz idempotencji w każdym żądaniu.
- **Prawdziwa droga na `MessagingKernelTestCase` (kernel `test_messaging`):** opłacenie zamówienia, potem outbox, `events` i handler. Powtórzone dostarczenie tego samego zdarzenia daje jedno wywołanie API.
- **Współbieżność:** dwa procesy z tą samą wiadomością dają jedną fakturę (fork uczestników: `apps/api/CLAUDE.md`, „Testy”, wzór `CategoryReindexConcurrencyTest`).

## 5. Przed kodem

To więcej niż drobna poprawka, więc najpierw specyfikacja w `docs/features/<funkcja>/` i plan do akceptacji. Do rozstrzygnięcia przez Ciebie albo właściciela:

1. moduł Ordering albo nowy moduł z kontraktem integracyjnym;
2. co robić z zamówieniem anulowanym albo zwróconym przed obsługą zdarzenia;
3. jak zewnętrzne API zapewnia idempotencję (klucz, wyszukiwanie po referencji albo nic), a od tego zależy obsługa błędu niejednoznacznego;
4. kto i gdzie nadaje numer faktury.
