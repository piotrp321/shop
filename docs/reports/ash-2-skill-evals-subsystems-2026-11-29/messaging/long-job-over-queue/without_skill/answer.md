# Przeliczenie cen po zmianie stawki VAT w tle przez kolejkę

## 1. Co już jest w repo (i dlaczego to zmienia pytanie)

Przeliczenie po zmianie stawki już istnieje, ale **synchronicznie**:

- `pricing:reconcile-tax [--apply]` (`apps/api/src/Pricing/UI/Console/ReconcileTaxCommand.php`,
  `Pricing/Application/TaxReconciliation/ReconcileTax.php`). Przechodzi ceny partiami po 500 (keyset po `variant_id`)
  obok wariantów Catalog (`VariantsForPricing::page`). Z `--apply` każdą cenę przelicza `PriceReconciler`: `reprice`
  (to samo brutto, nowa stawka, źródło `tax_reconciliation`), osobna transakcja na cenę, jedno ponowienie przy
  konflikcie wersji. Narzędzie jest idempotentne i ma kody wyjścia 0/1/2.
- Procedura ze specyfikacji (`docs/features/pricing/spec.md`, „Reconcile”) to zmiana w `PolishVatRates`, wdrożenie,
  potem `pricing:reconcile-tax --apply`. **Do końca przeliczenia ceny z nieaktualną stawką są niedostępne w sklepie**
  (`GetCurrentPrices` ich nie zwraca, panel pokazuje `vatRateOutdated`).
- `apps/api/CLAUDE.md` mówi wprost, że **wzorzec łańcucha partii** (transport `jobs`) służy do zadań wywołanych zmianą
  w domenie, a `pricing:reconcile-tax` „zostaje przy swoim wzorcu”. Przeniesienie go do kolejki zmienia więc zasadę
  i specyfikację. Według głównego `CLAUDE.md` to nie jest drobna poprawka. Najpierw aktualizacja
  `docs/features/pricing/spec.md` (i zdania w `apps/api/CLAUDE.md`), plan i akceptacja, dopiero potem kod.

Moja rekomendacja: zbudować to jako asynchroniczny wariant istniejącego uzgodnienia (`PriceReconciler` bez zmian),
na istniejącym wzorcu łańcucha partii na transporcie `jobs`. Nie pisałbym osobnego mechanizmu.

## 2. Decyzje dla właściciela (przed planem)

1. **Okno niedostępności cen.** Przy milionach cen przeliczenie potrwa długo (czasu nie znam, bo nie był mierzony;
   trzeba go zmierzyć). Przez cały ten czas cała klasa podatkowa nie jest w sprzedaży. Kolejka tego nie skraca,
   tylko zdejmuje zadanie z konsoli operatora. Możliwe kierunki:
   - (a) akceptujemy okno (bezpieczne zachowanie, etap demo dopuszcza przestój);
   - (b) `GetCurrentPrices` liczy netto i VAT z zapisanego brutto i bieżącej stawki, dopóki cena nie zostanie
     przeliczona (brutto się nie zmienia). Usuwa to okno, ale zmienia decyzję „nieaktualna stawka = brak ceny”
     i dotyka Omnibusa i historii. To decyzja domenowa;
   - (c) stawki z datą obowiązywania. Specyfikacja wyklucza dziś harmonogramy zmian stawek, więc to większa zmiana.
2. **Wyzwalacz.** Zmiana stawki to zmiana kodu i wdrożenie, a nie zdarzenie domenowe. Proponuję
   `pricing:reconcile-tax --apply --async` (komenda zakłada przebieg i wysyła pierwszą partię, jak
   `catalog:reindex --async`), uruchamiane świadomie albo jako krok po rolloucie. Krok po rolloucie poleca audyt
   (`docs/reports/app-audit-2026-11-18.md`, R15). Wersja synchroniczna zostaje jako narzędzie kontrolne
   i naprawcze (raport bez `--apply`).
3. **Zdarzenia `VariantPriceChanged`.** Każdy zapis ceny wpisuje zdarzenie do outboxa
   (`DoctrineVariantPriceRepository::save`). Przy milionach cen przez `outbox` → RabbitMQ `events` przejdą miliony
   zdarzeń. Konsumenci potwierdzają źródło `tax_reconciliation` bez skutku, ale `worker` i tak je przekaźnikuje
   i odbiera, więc zdarzenia sklepu (reindeks po zmianie ceny, unieważnienie cache) czekają w tej samej kolejce.
   Do wyboru: zostawić (prosto, kosztem opóźnienia) albo nie publikować zdarzeń dla tego źródła. Drugie zmienia
   kontrakt „każdy zapis ceny publikuje zdarzenie”, więc trzeba sprawdzić subskrybentów przez `git grep VariantPriceChanged`.
4. **Skala danych pobocznych.** Każda przeliczona cena dodaje wpis do `pricing_price_history` (Omnibus tego wymaga)
   i wiersze w `messenger_messages`. Retencja tych tabel należy do PERF-8. Zgłaszam to jako koszt skali, nie
   blokadę.

## 3. Budowa (wzorzec łańcucha partii, transport `jobs`)

Wzorzec do skopiowania to reindeksacja poddrzewa kategorii: `StartCategoryReindexHandler`,
`ReindexCategoryBatch(Handler)`, `CategoryReindexRun`, `DbalCategoryReindexRuns`, `MessengerCategoryReindexBatches`
i spec `docs/features/admin-features/spec.md`, sekcja 4.

**Pricing_Application**
- `StartTaxRepricing` + handler na `command.bus` (z `doctrine_transaction`): w jednej transakcji zakłada wiersz
  przebiegu i wysyła partię 0. Przebieg i wiadomość są zatwierdzane razem albo wcale.
- `RepriceTaxBatch {runId, batch}` (`final readonly`) + handler w jednej transakcji `command.bus`:
  1. `SELECT … FOR UPDATE` wiersza przebiegu. Partia o innym numerze niż `next_batch`, przebieg zakończony albo
     nieznany kończą handler bez skutku. To zapewnia idempotencję przy ponownym doręczeniu i przy kopii wiadomości.
  2. Kolejne 500 cen po `cursor` (`VariantPriceRepository::page`), klasy z Catalog dla tego zakresu id
     (`VariantsForPricing::page` od kursora, aż do ostatniego id partii, bo Catalog ma też warianty bez cen) i dla
     każdej ceny `PriceReconciler::reconcile(..., apply: true)`.
  3. Zapis kursora, `next_batch + 1` i liczników (sprawdzone, naprawione, nienaprawione) oraz wysłanie następnej
     partii w tej samej transakcji. Pusta partia kończy przebieg (`finished_at`).
- Porty `TaxRepricingRuns` i `TaxRepricingBatches`.

**Pricing_Infrastructure**
- `DbalTaxRepricingRuns` (DBAL, rekord tylko definiuje schemat, jak `DbalCategoryReindexRuns`; `lock` rzuca
  `LogicException` poza transakcją) i `MessengerTaxRepricingBatches` (dispatch na `command.bus`).
- Nowa migracja: tabela `pricing_tax_repricing_run (id, cursor uuid null, next_batch, checked, fixed, unfixed,
  started_at, finished_at)`. Istniejących migracji nie edytujemy. Warto rozważyć częściowy indeks unikalny
  „najwyżej jeden niezakończony przebieg”. Dwa przebiegi naraz są nieszkodliwe (wszystko jest idempotentne), ale
  podwajają pracę.
- `messenger.yaml`: `App\Pricing\Application\Command\RepriceTaxBatch: jobs`. Transport już istnieje, konsumuje go
  `worker-commands`, ma ponowienia 1, 3, 9, 27, 81 s, potem `failed`. Nowego transportu nie potrzeba, więc nie
  zmieniamy compose ani chartu. Gdyby zapadła decyzja o osobnym transporcie albo workerze (patrz niżej), compose
  i chart zmieniamy w tym samym PR.
- Zapis w `tests/Fixtures/MessageSerialization` dla nowej klasy (`MessageVersionCompatibilityTest`). Transport
  Doctrine używa serializera PHP, więc późniejsza zmiana pól to nowa klasa.

**Pricing_UI**
- Opcja `--async` w `ReconcileTaxCommand`: wypisuje id przebiegu. Do tego sposób odczytu postępu, np.
  `pricing:reconcile-tax --status <runId>` albo pole na pulpicie panelu, co trzeba ustalić. Komenda nie połyka
  `\Throwable` (zasada z `apps/api/CLAUDE.md`).

## 4. Pułapki do sprawdzenia w kodzie przed implementacją

- **Transakcja partii a transakcja na cenę.** Dziś `PriceReconciler` zapisuje każdą cenę osobno
  (`wrapInTransaction`), a przy konflikcie wersji robi `session->reset()` i czyta cenę od nowa. W łańcuchu cała
  partia działa w transakcji `command.bus` (blokada przebiegu i wysłanie następnej partii muszą być atomowe), więc
  zapis ceny staje się zagnieżdżony (savepoint). Testem trzeba sprawdzić, czy wyjątek optimistic lock w środku
  partii nie zamyka `EntityManagera` i nie unieważnia zewnętrznej transakcji. Trzeba też sprawdzić, czy `reset()`
  w trakcie transakcji jest bezpieczny. Jeśli nie jest, partia potrzebuje innego podziału: na przykład blokada
  i kursor w krótkiej transakcji DBAL, a ceny osobno, jak w `indexing.bus`, gdzie handler działa bez
  `doctrine_transaction`. W takim układzie ponowne doręczenie jest dalej bezpieczne, bo `reprice` bez zmian nic
  nie zapisuje.
- **Blokady przy ruchu.** Partia trzyma blokady 500 wierszy cen do commitu, więc równoległa edycja ceny w panelu
  chwilę czeka. Rozmiar partii trzeba dobrać pomiarem: czas partii daleko poniżej `redeliver_timeout=300` transportu
  `jobs` i limitu czasu profilu `WORKER` (`DatabaseTimeouts`).
- **Klasa bez stawki** to przypadek, w którym partia nie może się zatrzymać. Cena zostaje bez zmian, licznik
  `unfixed` rośnie, a lista trafia do raportu. Synchroniczne `pricing:reconcile-tax` bez `--apply` pokaże resztę.
- **Współdzielony worker.** `worker-commands` konsumuje `payment_simulator scheduled promotions jobs`. Kolejność
  receiverów daje `jobs` najniższy priorytet, ale partia w toku zajmuje proces i opóźnia webhooki płatności
  i `ExpireUnpaidOrder` o czas partii. `async-reliability/spec.md` wymienia dużą serię `reconcile-tax` jako znany
  scenariusz. Krótkie partie wystarczą w łańcuchu. Wachlarz paczek (równoległość) wymagałby osobnego transportu
  i workera, jak `indexing` / `worker-indexing`. Proponuję zacząć od łańcucha, a wachlarz rozważyć dopiero, gdy
  pomiar pokaże, że łańcuch jest za wolny.
- **Pamięć workera** (`--memory-limit=192M`): EM czyszczony po każdej wiadomości. Każda partia czyta tylko 500 cen
  i ich warianty, nigdy całej tabeli, zgodnie z zasadą skali z `docs/vision.md`.
- **Porażka.** Partia w `failed` zostawia przebieg niezakończony. Alerty `failed` i `MessagingUnhealthy` już
  istnieją. Naprawa to nowy przebieg albo synchroniczne `--apply`, bo całość jest idempotentna. Ponowienie
  z `failed` tylko przez `app:messaging:failed-retry`.

## 5. Testy (TDD: logika aplikacji, RED przed implementacją)

- Jednostkowe z adapterami in-memory dla handlera partii: partia z innym numerem albo zakończonego przebiegu nie ma
  skutku; powtórzona partia nie przelicza drugi raz; pusta partia kończy przebieg; konflikt wersji, potem jedno
  ponowienie, potem `unfixed`; klasa bez stawki; cena bez wariantu w Catalog zachowuje klasę; kursor przechodzi przez
  zakres, w którym Catalog ma warianty bez cen.
- Integracyjne (PostgreSQL): przebieg i pierwsza wiadomość w jednej transakcji (wycofanie nie zostawia wiadomości);
  dwa współbieżne doręczenia tej samej partii (fork, `ConcurrentCommands`) dają jedno przeliczenie; równoległa
  edycja ceny w panelu w trakcie partii (deterministyczny przeplot jak `StartPaymentReplayRaceTest`); konflikt
  w środku partii nie psuje transakcji partii (punkt 4).
- Kolejka na kernelu `test_messaging`: łańcuch do końca na kilku partiach, odpytywanie kolejki zamiast spania.
- Konsola: `--async` i ścieżka błędu przez `ApplicationTester` (niedostępna baza → kod 2).
- Zakończenie: `make -C apps/api check` i `make -C apps/api test`, plus pomiar czasu partii i całości na danych
  `medium` z `--no-debug`, w uzgodnionym oknie bez innych obciążeń hosta. Bez pomiaru nie twierdzimy, że czas
  przeliczenia jest akceptowalny.

## 6. Kolejność prac

1. Decyzje z punktu 2: okno niedostępności, wyzwalacz, zdarzenia.
2. Aktualizacja `docs/features/pricing/spec.md` („Reconcile”, procedura zmiany stawki) i zdania o wzorcach
   w `apps/api/CLAUDE.md`, plan w `docs/features/<funkcja>/plan.md`, akceptacja.
3. Eksperyment z transakcją zagnieżdżoną (punkt 4), bo od niego zależy kształt handlera.
4. Implementacja w jednym PR: migracja, porty, handlery, routing, zapis serializacji i komenda. Potem pomiar
   na `medium`.

Nic nie uruchamiałem i żadnego pliku w repo nie zmieniałem.
