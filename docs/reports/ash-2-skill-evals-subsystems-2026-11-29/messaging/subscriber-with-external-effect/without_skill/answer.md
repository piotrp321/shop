## Jak to podpiąć

Nie dopisujesz nic do `routing` ani do transportów. Kolejki już są przygotowane na kolejnego subskrybenta:

- `OrderPaid` (`src/Ordering/Domain/OrderPaid.php`) to `DomainEvent`, więc `messenger.yaml` kieruje je na `outbox`. Zdarzenie trafia tam w tej samej transakcji, w której `MarkOrderPaidHandler` oznacza zamówienie jako opłacone.
- `RelayDomainEventToBroker` (`fromTransport: 'outbox'`) przekazuje je do RabbitMQ na transport `events`. Oba transporty konsumuje już `worker` (`messenger:consume outbox events` w `infra/docker-compose.yml` i w chartcie).
- Subskrybenta piszesz tak jak `SendPaymentReceived`:

```php
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class IssueInvoiceOnOrderPaid
{
    public function __invoke(OrderPaid $event): void { ... }
}
```

  Atrybut `fromTransport: 'events'` jest obowiązkowy. Bez niego handler uruchomi się także przy konsumpcji `outbox`, czyli przy przekazywaniu zdarzenia do brokera. Wtedy wywoła API w procesie relaya, a jego błąd spowoduje ponowienia według polityki `outbox`: do 200 prób przez około 3 godziny. Do tego zdarzenie zostanie przekazane do brokera jeszcze raz.
- Nowy transport nie jest potrzebny, więc compose i chart zostają bez zmian. Nie powstaje też nowa klasa wiadomości, więc nie dopisujesz zapisu do `MessageVersionCompatibilityTest`. Jeżeli zdecydujesz się na nową wiadomość (np. komendę `IssueInvoice`), dostaje ona zapis w `tests/Fixtures/MessageSerialization` w tym samym PR.

**Gdzie umieścić kod (decyzja przed implementacją).** `OrderPaid` jest zdarzeniem z `Ordering_Domain`, a Deptrac nie pozwala innemu kontekstowi sięgać do Domain Orderingu. Są dwie drogi:

- **(a)** Subskrybent w Ordering (`Ordering/Application/EventHandler`), a port `InvoiceIssuer` z adapterem HTTP w `Ordering/Infrastructure`. Wzorzec jest ten sam co dla e-maili.
- **(b)** Osobny moduł fakturowania. Wtedy Ordering musi wystawić zdarzenie integracyjne `OrderPaid` w swojej warstwie Application jako publiczny kontrakt, tak jak `IntegrationEvents::translate` w Catalog. Subskrybent czyta dane zamówienia zapytaniem Orderingu, nie z repozytorium.

Wybór (b) to nowy moduł, a więc decyzja DDD dla właściciela, ze specyfikacją w `docs/features/<funkcja>/`.

## Dlaczego faktura może pójść dwa razy

Dostarczenie zdarzenia jest „co najmniej raz”. To samo `OrderPaid` może dotrzeć do handlera kilka razy:

1. **Ponowienia `events`:** 10 prób przez około 26 minut, potem `failed`.
2. **Ponowne pobranie z `outbox`:** relay umiera po publikacji, a przed potwierdzeniem wiersza; po `redeliver_timeout=300` wiersz zostaje pobrany drugi raz.
3. **Wiadomość z `failed`:** ponawiana przez `app:messaging:failed-retry`.
4. **Inny handler `OrderPaid` na tym samym transporcie:** gdy na przykład `SendPaymentReceived` rzuci błąd, ponowienie wiadomości może uruchomić Twój handler jeszcze raz. Nie zakładaj, że Messenger tego nie zrobi.
5. **Równoległe dostawy u dwóch replik workera.**

Zasada z `apps/api/CLAUDE.md` mówi, że odbiorcy zdarzeń muszą być idempotentni. Przy zewnętrznym skutku musisz to zapewnić sam.

## Czego dopilnować

1. **Trwały znacznik „faktura wystawiona” z zajęciem na czas (lease).** Wzorzec już istnieje: `NotificationSender::sendOnce` z portem `OrderNotifications` i adapterem `DbalOrderNotifications`. Kroki:
   - `claim` to atomowy `INSERT … ON CONFLICT … DO UPDATE … WHERE … RETURNING`;
   - dalej wywołanie API;
   - na koniec `markSent`;
   - gdy wysyłkę trzyma inny handler, `RecoverableMessageHandlingException` z opóźnieniem do końca lease plus 1 s;
   - błąd wywołania zwalnia zajęcie i rzuca wyjątek dalej.

   Dzięki temu dwie równoległe dostawy dają jedno wywołanie. Handler działa na `event.bus` bez `doctrine_transaction`, a każdy krok jest zatwierdzany od razu. Nie owijaj wywołania HTTP w transakcję.

   Decyzja: dopisać `NotificationKind::Invoice` albo zrobić osobną tabelę faktur. Dopisanie rodzaju wymaga migracji, która zmieni `CHECK` `ordering_order_notification_kind_check`, a `kind` ma `VARCHAR(20)`. Osobna tabela pozwala dodatkowo zapisać numer albo identyfikator faktury u dostawcy. Według mnie osobna tabela jest lepsza, bo faktura nie jest e-mailem i identyfikator zewnętrzny się przyda.

2. **Klucz idempotencji po stronie zewnętrznego API.** Sam lease nie zamyka okna między udanym wywołaniem API a `markSent`. Przy padzie procesu albo timeoucie, gdy żądanie dotarło do dostawcy, kolejny handler wyśle fakturę ponownie po wygaśnięciu lease. Spec e-maili wprost przyjmuje tam „co najmniej raz”. Przy fakturze to nie wystarczy. Potrzebujesz jednego z dwóch mechanizmów:
   - **deterministycznego klucza** z tożsamości zamówienia (np. `invoice-<orderId>`), wysyłanego jako `Idempotency-Key` albo numer zewnętrzny dokumentu. Dostawca zwraca wtedy przy powtórzeniu tę samą fakturę. Klucz musi być stały między próbami, nigdy losowy przy każdej próbie;
   - jeżeli API nie ma idempotencji: **sprawdzenia przed wystawieniem**, czy faktura z tym numerem zamówienia już istnieje.

   Do sprawdzenia w dokumentacji dostawcy: czas życia klucza musi przekraczać okno ponowień, czyli około 26 minut na `events`, a z ręcznym ponowieniem z `failed` nawet dni. Jeżeli API nie oferuje żadnego z tych mechanizmów, zgłoś to jako ryzyko: duplikat faktury jest wtedy możliwy.

3. **Limit czasu wywołania krótszy niż lease.** Domyślny `http_client` ma `timeout: 2` i `max_duration: 5` (`config/packages/framework.yaml`), a lease w `DbalOrderNotifications` trwa 5 minut. Zostaw limit czasu krótszy niż lease, tak jak przy SMTP (`SmtpTimeoutWithinTheLeaseTest`). W przeciwnym razie drugi handler wejdzie, zanim pierwszy skończy. Wywołanie musi iść synchronicznie w handlerze, nie przez kolejną wiadomość na `command.bus`, tak jak mailer z `message_bus: false`. Inaczej błąd nie wróci do handlera i ponowienia `events` nie zadziałają.

4. **Klasyfikacja błędów:**
   - nieznane zamówienie albo trwałe 4xx (np. odrzucone dane) → `UnrecoverableMessageHandlingException`, czyli od razu `failed`;
   - 5xx, sieć albo timeout → zwykły wyjątek, który transport ponowi.

   Nie łap błędów po cichu, bo to też gubi albo dubluje fakturę.

5. **Dane z bieżącego stanu, nie ze zdarzenia.** Zdarzenie niesie tylko `orderId`. Kwoty, adres i pozycje odczytaj z zamówienia: przechowuje ono kopię cen i adresu z chwili złożenia. Decyzja biznesowa: co zrobić, gdy w chwili obsługi zamówienie jest już anulowane albo zwrócone. Czy faktura i tak ma powstać?

6. **Testy (TDD, handler i port w pamięci przed implementacją):**
   - jednostkowe: już wystawiona → brak wywołania; zajęta → wyjątek z opóźnieniem; błąd API → zwolnienie i ponowienie, które wystawia raz; wygasły lease → wystawienie; zamówienie nieznane → `failed`;
   - integracyjny adaptera na prawdziwej bazie: równoległe `claim` dają dokładnie jedno zajęcie;
   - deterministyczny przeplot według `StartPaymentReplayRaceTest`: konkurent zatwierdza między sprawdzeniem a zajęciem, a asercja liczy wywołania fałszywego klienta API, nie tylko stan bazy;
   - ponowienia na kernelu `test_messaging` (`MessagingKernelTestCase`, wzór `SendOrderStatusEmailsFlowTest`): błąd API i powtórzone zdarzenie kończą się jednym wywołaniem;
   - test, że ten sam klucz idempotencji idzie przy każdej próbie.

7. **Konfiguracja:** adres i klucz API to zmienne środowiska i sekret. Muszą trafić do compose (`infra/scripts/init-env.sh`) i do chartu w tym samym PR, bez commitowania wartości. Nowy klient HTTP albo SDK dostawcy to nowa zależność i wymaga Twojej zgody.

## Otwarte decyzje

- Ordering czy nowy moduł z kontraktem integracyjnym.
- `NotificationKind` czy osobna tabela faktur.
- Czy API dostawcy ma klucz idempotencji i jak długo go trzyma.
- Faktura dla zamówienia anulowanego po opłaceniu.

Niczego nie uruchamiałem ani nie zmieniałem. Odpowiedź opiera się na `config/packages/messenger.yaml`, `SendPaymentReceived`, `NotificationSender`, `DbalOrderNotifications`, `docs/features/order-management/spec.md` i `apps/api/CLAUDE.md`.
