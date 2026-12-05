---
name: messaging
description: "Kolejki i zdarzenia w API: szyny Symfony Messenger, outbox i relay do RabbitMQ, transporty Doctrine i AMQP, przydział do workerów, ponowienia, kolejka failed i jej ponawianie, idempotentni konsumenci, wzorzec łańcucha partii (jobs) i testy na kernelu test_messaging. Użyj przed dodaniem albo zmianą wiadomości, zdarzenia, handlera, transportu, workera, strategii ponowień albo testu kolejki w apps/api."
---

# Kolejki i zdarzenia

Zasady, które obowiązują zawsze, są w `apps/api/CLAUDE.md`: zdarzenie w outboxie w transakcji agregatu, kto je
publikuje, zdarzenia integracyjne, idempotentni odbiorcy czytający stan zapytaniem („Reguły modelu”), workery i nowy
transport w compose i chartcie („Infrastruktura”), zgodność kształtu wiadomości przy wdrożeniu i zapisy
`MessageVersionCompatibilityTest` („Zgodność wersji”). Konfiguracja z komentarzem przy każdym transporcie:
`apps/api/config/packages/messenger.yaml`. Decyzje i scenariusze awarii: `docs/features/async-reliability/spec.md`.

## Szyny

- `command.bus` (domyślna) ma `doctrine_transaction`: handler komendy i wszystko, co wyśle, jest w jednej transakcji.
- `query.bus` bez transakcji; `event.bus` bez transakcji i z `allow_no_handlers` (zdarzenie bez subskrybenta nie jest
  błędem).
- `indexing.bus` bez transakcji (zasada: `apps/api/CLAUDE.md`, „Infrastruktura”; przebudowa indeksu: skill `search`).
- Każda szyna zaczyna od `CorrelationIdMiddleware`, więc obsługa wiadomości działa pod jej identyfikatorem.

## Droga zdarzenia domenowego

1. `DomainEventPublisher` (`MessengerDomainEventPublisher`) wysyła zdarzenie na `event.bus`; routing
   `DomainEvent: events`, a transport `events` ma opcję `outbox: outbox` (natywny outbox Messengera), więc wiadomość
   trafia do wiersza w `messenger_messages` na połączeniu agregatu, czyli w transakcji komendy.
2. `worker-relay` konsumuje `outbox` i przekazuje zdarzenie do jego celu (`events`, a zdarzenia zamówienia z e-mailem
   także `notifications`, osobnym wierszem outboxa) bez uruchamiania handlerów. Nieudana publikacja
   rzuca wyjątek, więc wiersz outboxa jest ponawiany strategią transportu `outbox`.
3. `events` (AMQP, JSON przez `messenger.transport.symfony_serializer`) czeka na potwierdzenie brokera
   (`confirm_timeout`), a `RoutedAmqpTransport` sprawdza, że wiadomość trafiła do kolejki (publikacja `mandatory`).
4. Subskrybent to `#[AsMessageHandler(bus: 'event.bus')]` z `fromTransport: 'events'`. Wyjątek to subskrybenci
   e-maili: `fromTransport: 'notifications'`, a kopii w `events` nie obsługuje nikt (`allow_no_handlers`).
   Powtórne doręczenie nie daje drugiego e-maila dzięki `NotificationSender::sendOnce`
   (`EventSubscriberTransportTest`).

Wiadomość, która nie jest `DomainEvent`, nie przechodzi przez outbox: trasuje ją `routing` w `messenger.yaml` wprost
na swój transport (np. paczki przebudowy indeksu `IndexDocuments` na `indexing`).

## Transporty i workery

- Transporty Messengera na Doctrine (`scheduled`, `payment_simulator`, `promotions`, `jobs`; ta sama tabela
  `messenger_messages` i to samo połączenie co `outbox`) trzymają wiadomości zapisane w transakcji wywołującego, więc
  przestój workera tylko opóźnia ich obsługę. `indexing_finalize` też jest na Doctrine. Wiersz wzięty przez workera,
  który zginął przed potwierdzeniem, wraca po `redeliver_timeout` z DSN.
- W `test` transporty są w pamięci (jak `outbox`), w `test_messaging` prawdziwe.
- `worker-relay` konsumuje `outbox`, `worker` `events`, `worker-notifications` `notifications` (e-maile zamówień,
  więc zaległość odświeżania produktów ich nie opóźnia; docs/features/async-indexing/spec.md, „Kolejki i workery”),
  `worker-commands` `payment_simulator scheduled promotions jobs` po kolei, bez
  RabbitMQ (webhooki symulatora przed anulowaniami), więc długa kolejka wcześniejszego transportu opóźnia następne
  w tym samym workerze (`docs/features/async-reliability/spec.md`, W1), a `worker-indexing`
  `indexing_finalize indexing` (pełna przebudowa indeksu, skalowana replikami; zdarzenia sklepu na nią nie czekają).
- Granice promocji mają osobną kolejkę `promotions`, bo `ordering:seed-demo` czyści całe `scheduled`.
- Workery mają `--time-limit=86400 --memory-limit=192M` i kończą się po bieżącej wiadomości; compose i Kubernetes
  uruchamiają je od nowa (`docs/features/async-reliability/spec.md`, W2).
- `redeliver_timeout` każdej kolejki Doctrine jest też wpisem `app.messaging.redeliver_timeouts`
  (`config/services.yaml`), z którego liczy pulpit; test porównuje go z DSN, a lista kolejek adaptera pulpitu
  (`MessagingStatistics`) to transporty `doctrine://` poza `failed`, więc nowy transport Doctrine bez wpisu łamie
  testy (W7). Ocenę zdrowia kolejek wypisuje `app:messaging:check`.

## Ponowienia i `failed`

- Strategia ponowień jest przy każdym transporcie w `messenger.yaml` z wyliczonym czasem: `events` około 26 minut
  (konsumenci czytają stan bieżący, więc awarię indeksu, Varnisha albo SMTP przeczekują), `outbox` około 3 godzin
  (zawodzi tylko przy niedostępnym RabbitMQ), transporty komend 5 prób przez około 2 minuty.
- Handler rozróżnia błąd przejściowy (zwykły wyjątek: ponowienie) od trwałego
  (`UnrecoverableMessageHandlingException`: od razu `failed`). Wzór: `RefreshProductOnPriceChange` (handler wsadowy,
  `BoundedWaitBatch`: do 100 zdarzeń, pierwsze czeka najwyżej ok. 1 s) odrzuca (`Acknowledger::nack`) z wyjątkiem nieodwracalnym
  tylko zdarzenia produktu z `SearchIndexError`, a przy `SearchUnavailable` i `OfferFactsUnavailable` odrzuca cały wsad do ponowień.
- Wiadomość ponowiona z `failed`, która znów zawiedzie, zostaje w `failed` pod nowym ID
  (`KeepFailedMessageListener`); błąd `RecoverableExceptionInterface` Symfony odsyła sam z opóźnieniem
  (`docs/features/async-reliability/spec.md`, W12).
- Ponowienie zbiorcze to wyłącznie `app:messaging:failed-retry [--max=200]`; `messenger:failed:retry` bez ID
  i `messenger:consume`, które mógłby konsumować `failed`, są wyłączone w konsoli (`DisableBulkFailedRetryListener`,
  kod 113), bo zachowana wiadomość jest od razu dostępna i przebieg nie skończyłby się nigdy.
- Na serwerze: `make -C infra/k8s failed` (odczyt), `failed-retry` i `failed-remove` to kroki „zgoda użytkownika”
  w runbooku `infra/k8s/README.md`.
- Zgłaszanie do Sentry po ostatniej próbie: `apps/api/CLAUDE.md`, „Infrastruktura”, Sentry.

## Idempotentny konsument

Sposoby spełnienia zasady idempotentnych odbiorców („Reguły modelu”) używane w repo; zdarzenia mogą też przyjść
w innej kolejności, niż powstały:

- Zapis skutku, który może się spóźnić względem nowszego, chroni wersja (dokument indeksu z `external_gte`, skill
  `search`).
- Zdarzenia ze źródła, po którym inny krok i tak odtworzy skutek, potwierdzaj bez pracy (`seed`,
  `tax_reconciliation` w `RefreshProductOnPriceChange`, potwierdzane przez `ack()` we wsadzie).
- Nieistniejący już obiekt (wariant nieznany Catalogowi) to wiadomość obsłużona, nie błąd.
- Jednorazowy skutek zewnętrzny (e-mail) zajmuj warunkowym zapisem z lease przed wysłaniem
  (`NotificationSender::sendOnce`, `DbalOrderNotifications`); deduplikację webhooka robi
  `INSERT … ON CONFLICT DO NOTHING` (skill `persistence`, lista wyjątków).

## Wzorzec łańcucha partii (transport `jobs`)

Kiedy go stosować: `apps/api/CLAUDE.md`, „Infrastruktura”. Przebieg:

- Odbiorca zdarzenia w jednej transakcji `command.bus` zakłada wiersz przebiegu (`next_batch` 0, `cursor` pusty)
  i wysyła wiadomość pierwszej partii `{runId, batch}`.
- Handler partii w jednej transakcji `command.bus` najpierw blokuje wiersz przebiegu (`SELECT … FOR UPDATE`), partia
  inna niż `next_batch` albo przebieg zakończony (albo nieznany) to koniec bez skutku, potem robi partię po `cursor`,
  zapisuje nowy `cursor` i `next_batch + 1` i wysyła wiadomość następnej partii w tej samej transakcji; pusta partia
  ustawia `finished_at`.
- Druga kopia partii czeka na blokadę i widzi nowy `next_batch`, więc partia jest zrobiona raz i następna wiadomość
  jest jedna (`CategoryReindexConcurrencyTest`, dwa procesy). Partia trwa sekundy, daleko poniżej
  `redeliver_timeout`.
- Przebieg, którego wiadomość trafiła do `failed`, zostaje bez `finished_at` i nikt go nie wznawia, a skutek naprawia
  narzędzie zadania (dla reindeksacji `catalog:reindex`).
- Łańcuch jest szeregowy, więc nie daje równoległości; równoległą pracę na wielu workerach robi wachlarz paczek pełnej
  przebudowy indeksu (skill `search`).

## Testy kolejek

- Testy prawdziwej drogi wiadomości dziedziczą po `MessagingKernelTestCase` (`tests/Integration/Shared/Messaging`):
  kernel `test_messaging`, outbox i transporty Doctrine w `shop_test` (wycofywane przez DAMA po teście), `events`
  i `indexing` na vhoście `test` RabbitMQ (nietransakcyjne, więc `setUp` opróżnia `events`). Worker deweloperski
  (baza `shop`, vhost `/`) nie widzi wiadomości testów. Pomocniki: `rows()`, `drainEvents()`, `consume()`.
- Kernel `test_messaging` ma krótsze ponowienia transportu `events`: pierwsze opóźnienie 2 ms zamiast 1 s i `max_delay`
  600 ms zamiast 300 s (liczba prób, mnożnik i proporcja opóźnień jak w produkcji, pilnuje tego
  `EventsRetryStrategyTest`), a testy czekające na ponowienie śpią 300 ms.
- Worker w testach pyta o wiadomości co 50 ms (`--sleep`). Test, który czeka na powrót ponowienia do kolejki, odpytuje
  ją co 20 ms (`awaitEventsInQueue`, do 3 s) zamiast spać.
- Fork uczestników testu współbieżności z kernelem `test_messaging`: `apps/api/CLAUDE.md`, „Testy”.
