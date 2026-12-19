---
name: messaging
description: "Kolejki i zdarzenia w API: szyny Symfony Messenger, outbox i relay do RabbitMQ, transporty Doctrine i AMQP, workery, ponowienia, kolejka failed, idempotentni konsumenci, łańcuch partii (jobs) i testy na kernelu test_messaging. Użyj przed dodaniem albo zmianą wiadomości, zdarzenia, handlera, transportu, workera, strategii ponowień albo testu kolejki w apps/api."
---

# Kolejki i zdarzenia

Zasady stałe: `apps/api/CLAUDE.md` („Reguły modelu”, „Infrastruktura”, „Wiadomości”). Konfiguracja z komentarzem
przy każdym transporcie: `apps/api/config/packages/messenger.yaml`. Decyzje i awarie:
`docs/features/async-reliability/spec.md`.

## Szyny

- `command.bus` ma `doctrine_transaction`; `query.bus`, `event.bus` (z `allow_no_handlers`) i `indexing.bus` nie.

## Droga zdarzenia domenowego

1. `MessengerDomainEventPublisher` wysyła na `event.bus`; transport `events` ma `outbox: outbox`, więc zdarzenie
   ląduje w `messenger_messages` w transakcji komendy.
2. `worker-relay` konsumuje `outbox` i przekazuje na `events` (zdarzenia zamówień z e-mailem także na
   `notifications`, osobnym wierszem) bez handlerów; nieudana publikacja ponawia wiersz outboxa.
3. Subskrybent to `#[AsMessageHandler(bus: 'event.bus')]` z `fromTransport: 'events'`. Wyjątek: subskrybenci
   e-maili mają `fromTransport: 'notifications'`, a kopii w `events` nie obsługuje nikt. Powtórne doręczenie nie
   da drugiego e-maila dzięki `NotificationSender::sendOnce`.

Wiadomość spoza `DomainEvent` omija outbox i idzie wprost na transport z `routing` (np. `IndexDocuments` na `indexing`).

## Transporty i workery

- Transporty Doctrine (`scheduled`, `payment_simulator`, `promotions`, `jobs`, `indexing_finalize`) dzielą tabelę
  i połączenie z `outbox`; wiersz wzięty przez martwego workera wraca po `redeliver_timeout` z DSN.
- Osobne workery (relay, events, notifications, payments, scheduled, jobs, indexing) są po to, żeby zaległość
  jednego nie opóźniała pozostałych; lista i przydział: `messenger.yaml` i compose.
- `promotions` jest osobną kolejką, bo `ordering:seed-demo` czyści całe `scheduled`.
- Nowy transport Doctrine wymaga wpisu w `app.messaging.redeliver_timeouts` (`config/services.yaml`); bez niego
  padają testy pulpitu (W7).
- W `test` transporty są w pamięci, w `test_messaging` prawdziwe.

## Ponowienia i `failed`

- Strategia ponowień jest przy transporcie w `messenger.yaml`: `events` ok. 26 min (konsumenci czytają stan
  bieżący, więc awarię indeksu, Varnisha albo SMTP przeczekują), `outbox` ok. 3 h, komendy 5 prób przez ok. 2 min.
- Błąd przejściowy to zwykły wyjątek, trwały to `UnrecoverableMessageHandlingException` (od razu `failed`). Wzór
  handlera wsadowego: `RefreshProductOnPriceChange` (nieodwracalnie odrzuca tylko zdarzenia z `SearchIndexError`;
  przy `SearchUnavailable` i `OfferFactsUnavailable` cały wsad wraca do ponowień).
- Ponowienie zbiorcze to tylko `app:messaging:failed-retry [--max=200]`; `messenger:failed:retry` bez ID jest
  wyłączone (`DisableBulkFailedRetryListener`), bo zachowana wiadomość jest od razu dostępna i przebieg nie skończyłby
  się nigdy. Wiadomość ponowiona z `failed`, która znów zawiedzie, zostaje tam pod nowym ID.
- Na serwerze `failed` pokazuje ekran „Stan systemu” panelu albo `kubectl -n shop exec deploy/worker-scheduled --
  bin/console messenger:failed:show` (odczyt); ponowienie (`app:messaging:failed-retry`) i usunięcie wiadomości
  (`messenger:failed:remove`) po zgodzie.

## Idempotentny konsument

Zdarzenia mogą przyjść w innej kolejności, niż powstały. Sposoby w repo:

- Zapis skutku, który może się spóźnić, chroni wersja (`external_gte`, skill `search`).
- Zdarzenia ze źródła, po którym inny krok odtworzy skutek, potwierdzaj bez pracy (`seed`, `tax_reconciliation`).
- Nieistniejący już obiekt to wiadomość obsłużona, nie błąd.
- Jednorazowy skutek zewnętrzny (e-mail): warunkowy zapis z lease przed wysłaniem (`OnceSender`,
  `DbalNotificationLedger`); webhook: `INSERT … ON CONFLICT DO NOTHING`.

## Łańcuch partii (transport `jobs`)

Kiedy stosować: `apps/api/CLAUDE.md`, „Infrastruktura”. Odbiorca zdarzenia zakłada wiersz przebiegu i wysyła partię
`{runId, batch}`. Handler partii w jednej transakcji blokuje wiersz (`FOR UPDATE`), kończy bez skutku, gdy partia
≠ `next_batch` albo przebieg zakończony, robi partię po `cursor`, zapisuje `cursor` i `next_batch + 1` i wysyła
następną wiadomość w tej samej transakcji (wzór i test: `CategoryReindexConcurrencyTest`).

- Przebieg, którego wiadomość trafiła do `failed`, zostaje bez `finished_at` i nikt go nie wznawia; skutek naprawia
  narzędzie zadania (`catalog:reindex`).
- Łańcuch jest szeregowy (kursor wymaga poprzedniej strony), ale praca kroku może iść wachlarzem: reindeks kategorii
  (`ReindexCategoryBatchHandler`) w kroku tylko skanuje 5000 produktów i wysyła paczki po 500 na `indexing`, które
  rozlicza tabela `catalog_category_reindex_batch` i licznik przebiegu (koniec: ostatni krok albo ostatnia rozliczona
  paczka, pod blokadą wiersza; `CategoryReindexConcurrencyTest`). Podobny wachlarz ma przebudowa indeksu (skill `search`).

## Testy kolejek

- Testy prawdziwej drogi dziedziczą po `MessagingKernelTestCase` (`tests/Integration/Shared/Messaging`): outbox
  i Doctrine w `shop_test`, `events` i `indexing` na vhoście `test` RabbitMQ (nietransakcyjne: `setUp` opróżnia
  `events`). Worker deweloperski nie widzi wiadomości testów.
- Kernel `test_messaging` skraca ponowienia `events` (proporcje jak w produkcji pilnuje `EventsRetryStrategyTest`);
  test czekający na ponowienie odpytuje kolejkę (`awaitEventsInQueue`) zamiast spać.
- Fork uczestników testu współbieżności: `apps/api/CLAUDE.md`, „Testy”.
