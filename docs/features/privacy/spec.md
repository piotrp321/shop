# PRIVACY: retencja danych osobowych zamówień rzeczywistych

Publiczne demo przyjmuje zamówienia prawdziwych odwiedzających. Ich dane osobowe (kontakt i adres dostawy) sklep
trzyma 30 dni od złożenia zamówienia, potem je usuwa. Dane wygenerowane przez generator danych demo i symulator ruchu demo zostają bez zmian.
Dane rzeczywiste od wygenerowanych odróżnia wyłącznie flaga `demo` zamówienia (`docs/features/demo-data/spec.md`,
„Flaga `demo`”).

Issue: #119
Zakres: `apps/api/src/Ordering`, `apps/admin/src/views` (zamówienia i klienci), `apps/api/src/DemoData/Orders`, `apps/api/migrations`, `apps/api/tests`,
`infra/k8s/charts/shop/templates/order-expiry.yaml`, `infra/k8s/tests/test_jobs.py`

## Decyzje właściciela (2026-12-06)

- Okres przechowywania: 30 dni od złożenia zamówienia, tylko zamówienia z `demo = false`. Retencja obejmuje też kopie
  danych osobowych w modelu odczytu klientów panelu (`ordering_customer`) według flagi zamówień, z których powstały.
- Flaga `demo` i migracja, która ją wprowadza: `docs/features/demo-data/spec.md`, „Flaga `demo`”. Po migracji flaga jest
  jedynym kryterium; retencja nie patrzy na numer zamówienia, domenę adresu e-mail ani tabelę powiadomień.
- Bez osobnej komendy oznaczania ani blokad retencji.

## Wymagania

| Id | Wymaganie | Sprawdzenie |
|---|---|---|
| P1 | Zamówienie z `demo = false` złożone ponad 30 dni temu (`placed_at` przed chwilą „teraz minus 30 dni”) traci e-mail, imię i nazwisko, telefon, ulicę, kod pocztowy i miasto: każde z tych pól dostaje pusty tekst, a odcisk żądania złożenia (SHA-256 kontaktu i adresu) stałą wartość z samych zer, więc powtórzenie złożenia z tym kluczem daje konflikt klucza z inną treścią. Okres liczy się od złożenia, bez względu na status: zamówienie opłacone, którego nikt nie wysłał przez 30 dni, też traci adres. Poprawki danych zamówienia przez personel (`docs/features/order-edit/spec.md`) zostają bez wartości przed i po: tylko nazwy pól, czas i pracownik. Zostaje reszta: numer, status, kwoty, pozycje, dostawa, historia, kraj, właściciel (`customer_id`), token dostępu gościa. Wersja zamówienia rośnie, więc zapis zamówienia przeczytanego przed anonimizacją (pracownik w panelu) kończy się konfliktem wersji, a nie przywróceniem danych. | `DbalOrderPersonalDataTest`, `AnonymizeExpiredPersonalDataCommandTest`, `DoctrineOrderRepositoryTest` |
| P2 | Zamówienie z `demo = true` nie traci danych nigdy; zamówienie złożone dokładnie 30 dni temu jeszcze nie. Ponowne uruchomienie nic nie zmienia. | `DbalOrderPersonalDataTest` |
| P3 | Kopia kontaktu klienta w `ordering_customer` pochodzi z najnowszego zamówienia klienta (`last_order_id`), więc traci dane razem z nim; liczniki i sumy klienta zostają. Kopia z nowszego zamówienia zostaje. Przebudowa modelu odczytu kopiuje wartości już zanonimizowane. Adresy klienta w panelu nie obejmują zamówień zanonimizowanych. | `DbalOrderPersonalDataTest`, `DbalCustomerReaderTest` |
| P4 | Zamówienie bez danych osobowych (pusty e-mail, `Contact::isAnonymized`) nie dostaje e-maila o późniejszej zmianie statusu i nie zajmuje wysyłki: nie ma do kogo pisać. | `SendOrderEmailsTest` |
| P5 | Żadne API HTTP nie ustawia, nie zmienia ani nie pokazuje flagi `demo`: nie ma jej w `openapi.json` ani `openapi-admin.json`, a `"demo": true` w treści złożenia zamówienia daje zamówienie z `false`. Flagę `true` zapisuje wyłącznie generator (`OrdersLoader`) i symulator ruchu demo (`DemoOrderFlag`, `docs/features/demo-traffic/spec.md`, D3), żaden przez HTTP. | `DemoFlagOutsideTheApiContractTest`, `GuestOrderEndpointTest`, `OrderStepsTest`, `OrderDemoFlagMigrationTest` |
| P6 | Retencję wykonuje `ordering:anonymize-expired [--batch-size=1..999999, domyślnie 500]` w CronJobie `order-expiry` (co 5 minut, po `ordering:expire-overdue` i `payment:close-abandoned`, zawsze wszystkie). Błędny rozmiar partii: kod 1, bez zmian. Błąd w trakcie (np. niedostępna baza): kod 2, partie wykonane do tej chwili zostają, Job kończy się błędem i daje alert `OrderExpiryFailed`. Po niej `invoicing:anonymize-expired` usuwa dane nabywcy z dokumentów tych zamówień (`docs/features/invoicing/spec.md`, F19). | `AnonymizeExpiredPersonalDataCommandTest`, `infra/k8s/tests/test_jobs.py` |
| P8 | Opis zgłoszenia zwrotu albo reklamacji (`ordering_return_request`, `docs/features/post-sale/spec.md`) z `demo = false` złożonego ponad 30 dni temu (`submitted_at`) dostaje `NULL`, odcisk żądania stałą wartość z samych zer, a wersja zgłoszenia rośnie; reszta zgłoszenia zostaje. Flaga `demo` jest własna zgłoszenia: zgłoszenie z API ma zawsze `false`, także do zamówienia generatora, `true` zapisuje tylko generator i symulator ruchu demo dla zgłoszeń do zamówień demo. Ta sama komenda, osobne partie po częściowym indeksie `ordering_return_request_retention_idx (submitted_at, id) WHERE NOT demo AND description IS NOT NULL`. | `DbalOrderPersonalDataTest`, `AnonymizeExpiredPersonalDataCommandTest` |
| P7 | Partia czyta częściowy indeks `ordering_order_retention_idx (placed_at, id) WHERE NOT demo AND email <> ''`, nigdy całej tabeli: przy 10 mln zamówień demo koszt zależy od liczby zamówień rzeczywistych do anonimizacji, nie od rozmiaru tabeli. | test planu w `DbalOrderPersonalDataTest` (100 000 zamówień demo, `ANALYZE`) |

## Działanie

- `PersonalDataRetention::anonymizeExpired()` ustala granicę raz (teraz minus 30 dni) i woła partie, dopóki partia jest
  pełna. Granica nie przesuwa się w trakcie, więc przebieg się kończy.
- Partia (`DbalOrderPersonalData`) to jedno polecenie SQL w jednej transakcji: wybiera najstarsze zamówienia
  z `demo = false`, niepustym e-mailem i `placed_at` przed granicą (`FOR UPDATE SKIP LOCKED`: zamówienie zablokowane
  przez równoległą zmianę zostaje do następnego przebiegu), czyści ich dane osobowe, podnosi wersję i czyści kopie
  w `ordering_customer`, których `last_order_id` jest w partii. To jawny wyjątek od persystencji przez rekordy ORM
  (`apps/api/CLAUDE.md`, „Architektura”): masowa zmiana bez wczytywania agregatów.
- `PersonalDataRetention::clearExpiredRequestDescriptions()` robi to samo dla opisów zgłoszeń (P8), z własną granicą
  i partiami; komenda wypisuje liczbę zanonimizowanych zamówień i wyczyszczonych opisów.
- Pusty e-mail jest znacznikiem anonimizacji: złożone zamówienie zawsze ma poprawny adres, więc pusty pojawia się tylko
  po retencji. Kod pocztowy (`CHAR(6)`) przechowuje pusty tekst jako spacje; odczyt zamówienia zwraca pusty tekst.
  Lista adresów na karcie klienta w panelu pomija zamówienia zanonimizowane.
- Panel (listy i szczegóły zamówień i klientów) pokazuje puste imię jako „Dane usunięte”, pusty e-mail i telefon jako
  „—” bez linku, adres jako „Dane usunięte” z krajem i nie podaje linku „Inne zamówienia klienta”
  (`apps/admin/src/lib/personalData.ts`).
- Lokalnie (compose) harmonogramów nie ma, jak dla `cart-purge-expired`; komendę uruchamia się ręcznie
  (`docker compose exec api bin/console ordering:anonymize-expired`).

## Indeks i wdrożenie

- Migracje: `Version20261206130000AddOrderDemoFlag` (flaga, trzy kroki w jednej transakcji) i
  `Version20261206130100IndexOrderRetention` (indeks częściowy, zwykłe `CREATE INDEX` w transakcji). Indeks blokuje
  zapisy zamówień na czas budowy; na etapie demo przestój jest dopuszczalny, a indeks zawiera tylko zamówienia
  rzeczywiste, więc budowa czyta tabelę raz i zapisuje niewiele.
- Koszt migracji flagi przy 10 mln zamówień: `ADD COLUMN … DEFAULT true` i `SET DEFAULT` zmieniają tylko katalog;
  sprawdzenie kompletności zakresu i `UPDATE` czytają tabelę po jednym razie, a `UPDATE` przepisuje tylko zamówienia
  spoza zakresu generatora (rzeczywiste). Wdrożenie nie potrzebuje kroku poza zwykłym Jobem `migrate`; pierwszy przebieg
  `order-expiry` po wdrożeniu anonimizuje zaległe zamówienia rzeczywiste starsze niż 30 dni.

## Poza zakresem i dane poza bazą

- Poczta: w klastrze e-maile trafiają do Mailpita w klastrze (`orderMail: mailpit`), który trzyma ograniczoną liczbę
  ostatnich wiadomości i nic nie wysyła na zewnątrz. Przy prawdziwej poczcie (`brevo`) treść wysłanych e-maili jest
  poza sklepem.
- Konta klientów (Keycloak) usuwa sam klient w konsoli konta realmu `shop` („Delete account”, link „Dane konta
  i usunięcie konta” na `/konto/zamowienia`; `docs/vision.md`, „Uwierzytelnianie”). API nie trzyma profilu klienta
  poza zapamiętanymi danymi do faktury i zapisanymi adresami, które znikają razem z kontem
  (`invoicing:forget-deleted-accounts` i `customer:forget-deleted-accounts` w CronJobie `order-expiry`,
  `docs/features/invoicing/spec.md`, F4, `docs/features/checkout-delivery/spec.md`, D1): zamówienia usuniętego konta i ich kopie w `ordering_customer` tracą dane osobowe tą samą retencją, 30 dni od złożenia
  (P1), a do tego czasu widzi je tylko personel. Zamówienie w toku realizuje się dalej, a jego e-maile przychodzą
  z treścią statusu, ale link w nich prowadzi do historii konta, którego już nie ma (zamówienie klienta nie ma tokenu
  dostępu gościa). Eksport danych i usuwanie na żądanie przed upływem okresu nie są
  częścią tej funkcji.
- Wiadomości outboxa i powiadomień niosą tylko identyfikatory, bez danych osobowych.
- Pliki eksportów CSV panelu (`docs/features/csv-transfer/spec.md`, R4) nie podlegają tej retencji: plik z zamówieniem
  sprzed anonimizacji zostaje w prywatnym buckecie do wygaśnięcia zadania (rok) albo ręcznego usunięcia i wychodzi
  tylko przez API dla autora albo administratora z uprawnieniem do eksportu tej listy.
- Notatki personelu w historii zamówienia (zmiana statusu, zwrot) i nazwisko pracownika zostają: to tekst personelu,
  nie dane odwiedzającego, a panel nie prosi w nich o dane klienta.
