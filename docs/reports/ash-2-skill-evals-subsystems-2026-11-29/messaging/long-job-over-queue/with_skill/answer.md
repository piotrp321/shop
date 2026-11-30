# Przeliczenie cen po zmianie stawki VAT: jak to zrobić w tym projekcie

Krótko: przeliczenie już istnieje i z założenia nie idzie przez kolejkę. Własną kolejkę warto budować dopiero wtedy, gdy stawka zmienia się w domenie, czyli w panelu, a nie w kodzie. Do takiego przypadku projekt ma gotowy wzorzec: łańcuch partii na transporcie `jobs`. Niżej opisuję oba przypadki i to, co zostaje do decyzji.

## 1. Co już jest

- Stawki są w kodzie domeny: `apps/api/src/Pricing/Domain/Tax/PolishVatRates.php`, w punktach bazowych dla każdej klasy podatkowej. Komentarz w tej klasie opisuje procedurę: zmień stawkę tutaj, wdroż, potem uruchom `pricing:reconcile-tax --apply`.
- `pricing:reconcile-tax` (`Pricing/UI/Console/ReconcileTaxCommand.php` → `Application/TaxReconciliation/ReconcileTax.php`):
  - czyta ceny partiami po 500 kursorem po `variant id` (`VariantPriceRepository::page`);
  - równolegle tym samym kursorem przechodzi warianty z Catalogu, więc niczego nie trzyma w pamięci i nadaje się na miliony wierszy;
  - po każdej partii robi `session->reset()`.
- Każdą cenę przelicza `PriceReconciler` w osobnej transakcji. Brutto zostaje bez zmian, a netto, VAT i stawkę liczy od nowa (`VariantPrice::reprice`, źródło `tax_reconciliation`). Gdy zapis odrzuci współbieżna zmiana, ponawia go raz na świeżo odczytanej cenie.
- Komenda kończy się kodem 0, 1 albo 2. Przerwany przebieg uruchamia się ponownie: ceny już poprawione nie mają rozbieżności, więc drugi przebieg ich nie zapisuje.
- Zapis publikuje `VariantPriceChanged` przez outbox w `save` repozytorium. Odbiorcy `ReindexProductOnPriceChange` i `InvalidateStorefrontOnPriceChange` potwierdzają źródło `tax_reconciliation` bez pracy, bo brutto, indeks i cache sklepu się nie zmieniają (`docs/features/async-reliability/spec.md`, pkt 8).

Zasada w `apps/api/CLAUDE.md`, „Infrastruktura”: łańcuch partii na `jobs` służy zadaniom, które wywołuje zmiana w domenie i wykonuje worker. Komendy uruchamiane świadomie, wśród nich wprost `pricing:reconcile-tax`, zostają przy swoich wzorcach. Zmiana stawki w `PolishVatRates` to wdrożenie, a nie zdarzenie domenowe. Nie ma więc czego subskrybować, a przeniesienie tej komendy do kolejki byłoby obejściem tej zasady.

**Rekomendacja:** jeśli stawka nadal zmienia się w kodzie, nie budujemy kolejki:
1. zmiana w `PolishVatRates`, razem z testem kontraktu klas i stawek;
2. wdrożenie;
3. `pricing:reconcile-tax` bez `--apply`, żeby zobaczyć listę rozbieżności;
4. to samo z `--apply`.

Na serwerze brakuje jednej rzeczy. Agent działa tam wyłącznie celami `infra/k8s/Makefile`, a celu dla `pricing:reconcile-tax` nie ma (`git grep` w `infra/` nic nie znajduje). Potrzebny jest nowy cel, opisany w runbooku jako krok „zgoda użytkownika”, bo zmienia dane, oraz test jego ścieżki błędu.

## 2. Gdy stawka zmienia się w panelu: łańcuch partii na `jobs`

Jeśli stawki mają się stać danymi, które pracownik edytuje w panelu, zmiana stawki staje się zmianą w domenie i pasuje do wzorca łańcucha partii. Wzór w repo to reindeksacja poddrzewa kategorii:
- `ReindexSubtreeOnCategoryTreeChange` → `StartCategoryReindexHandler`;
- `ReindexCategoryBatchHandler`;
- `CategoryReindexRuns`, `MessengerCategoryReindexBatches`;
- test `CategoryReindexConcurrencyTest`.

Przebieg:

1. **Zdarzenie.** Zapis nowej stawki publikuje zdarzenie domenowe, np. `VatRateChanged {taxClass}`, przez outbox w transakcji zapisu. Jeśli zdarzenie ma zostać w Pricing, zostaje domenowe. Kontrakt integracyjny w Application jest potrzebny tylko wtedy, gdy subskrybuje je inny moduł.
2. **Start.** Subskrybent `#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]` wysyła komendę startu na `command.bus`. Bez `fromTransport` handler uruchomiłby się też przy relayu z outboxa. Handler startu w jednej transakcji `command.bus` zakłada wiersz przebiegu (`next_batch` = 0, pusty `cursor`, `finished_at` = NULL, opcjonalnie klasa) i wysyła pierwszą partię `RepriceTaxBatch {runId, batch: 0}`.
3. **Partia.** Handler na `command.bus`, czyli w jednej transakcji:
   - blokuje wiersz przebiegu (`SELECT … FOR UPDATE`);
   - partia inna niż `next_batch` albo przebieg zakończony lub nieznany kończy obsługę bez skutku;
   - bierze kolejne ceny po `cursor` przez istniejący `VariantPriceRepository::page`, a klasy wariantów z Catalogu zapytaniem `VariantsForPricing`, nigdy ze zdarzenia;
   - przelicza je, zapisuje nowy `cursor` i `next_batch + 1` i w tej samej transakcji wysyła następną partię;
   - pusta partia ustawia `finished_at`.

   Druga kopia tej samej partii czeka na blokadę i widzi już nowy `next_batch`. Dzięki temu partia jest wykonana raz i następna wiadomość jest jedna.
4. **Routing i transport.** `RepriceTaxBatch: jobs` w `routing` w `messenger.yaml`. Transport `jobs` już istnieje: Doctrine, `redeliver_timeout=300`, 5 prób (1, 3, 9, 27 i 81 s), konsumuje go `worker-commands`. Nie potrzeba nowego transportu, więc nie ma zmian w compose, chartcie ani w `app.messaging.redeliver_timeouts`.
5. **Błędy.**
   - Zwykły wyjątek: transport ponawia partię.
   - Trwały błąd, np. klasa bez stawki (`TaxClassWithoutRate`): `UnrecoverableMessageHandlingException`, wiadomość trafia od razu do `failed`, tak jak w `RepriceOnTaxClassChange`.
   - Przebieg, którego wiadomość trafiła do `failed`, zostaje bez `finished_at` i nikt go nie wznawia. Naprawia go narzędzie zadania, tutaj właśnie `pricing:reconcile-tax --apply`.
   - Ponowienie zbiorcze z `failed` tylko przez `app:messaging:failed-retry`.
6. **Testy i zgodność.**
   - Zapis wiadomości w `tests/Fixtures/MessageSerialization` dla `MessageVersionCompatibilityTest`, w tym samym PR.
   - Migracja tabeli przebiegów.
   - Testy prawdziwej drogi na `MessagingKernelTestCase` (kernel `test_messaging`).
   - Test dwóch procesów dla zdublowanej partii, wzorowany na `CategoryReindexConcurrencyTest`.
   - TDD dla handlerów startu i partii.

### Pułapki, które trzeba rozstrzygnąć w specyfikacji

- **Transakcja partii a ponowienie po konflikcie.** `PriceReconciler` zapisuje każdą cenę we własnej transakcji i po `PriceModifiedConcurrently` resetuje sesję i czyta cenę ponownie. Wewnątrz jednej transakcji `command.bus` partii tak się nie da: odrzucony zapis psuje całą partię. Do wyboru:
  - konflikt przerywa partię, a transport ją ponawia (prościej, partia jest powtarzalna, bo ceny już przeliczone nie mają rozbieżności);
  - cała partia czyta ceny pod blokadą wierszy.

  To decyzja do specyfikacji, nie szczegół implementacji.
- **Czas partii.** Partia ma trwać sekundy, czyli wyraźnie poniżej `redeliver_timeout` = 300 s. Każda cena to zapis ceny, wpis historii i wiersz outboxa, więc rozmiar partii trzeba zmierzyć. Nie przyjmowałbym bez pomiaru 500 jak w reindeksacji.
- **Łańcuch jest szeregowy.** Nie daje równoległości. Przy milionach cen to tysiące partii po kolei w `worker-commands`, a każda partia przez swój czas wstrzymuje w tym workerze `payment_simulator`, `scheduled` i `promotions` (W1 w `docs/features/async-reliability/spec.md`). W kolejce czeka zawsze tylko jedna wiadomość łańcucha, więc kolejka nie rośnie, ale całkowity czas nie jest zmierzony. Równoległość na wielu workerach daje w repo tylko wachlarz paczek przebudowy indeksu (`indexing.bus`, skill `search`), który służy indeksowaniu, nie zapisom domeny.
- **Lawina zdarzeń.** Każda przeliczona cena publikuje `VariantPriceChanged`. Miliony wierszy przechodzą przez `outbox`, relay i `events` w workerze `worker`, czyli tam, gdzie są e-maile i inne zdarzenia sklepu. Odbiorcy potwierdzają je bez pracy, ale sam relay i potwierdzenia brokera kosztują. Dotyczy to też dzisiejszej komendy. To hipoteza do sprawdzenia testem obciążeniowym w uzgodnionym oknie, bez innych stosów na hoście. Nie twierdzę, że będzie problemem.
- **Granice DDD do decyzji właściciela przed implementacją:**
  - czy stawka staje się agregatem Pricing (tabela stawek zamiast `PolishVatRates`);
  - czy zmiana stawki ma datę obowiązywania;
  - jak to się ma do historii cen (Omnibus liczy brutto, które się nie zmienia).

## Kolejność pracy

1. Decyzja: stawki zostają w kodzie (wtedy tylko cel `infra/k8s` dla `pricing:reconcile-tax` i jego runbook) albo stają się danymi w panelu (wtedy osobna funkcja).
2. W drugim przypadku: aktualizacja `docs/features/pricing/spec.md` (zdarzenie, przebieg, rozstrzygnięcie transakcji partii, skutek przy wdrożeniu) i plan przez `/planner`, do akceptacji przed kodem.
3. Implementacja w TDD, z wynikami obu uruchomień w raporcie, oraz pomiar rozmiaru partii i czasu całego przebiegu na danych o docelowej skali.

Nic nie uruchamiałem i nie zmieniałem żadnych plików. Wszystko powyżej wynika z przeczytanego kodu i dokumentacji.
