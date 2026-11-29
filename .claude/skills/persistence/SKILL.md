---
name: persistence
description: "Doctrine i PostgreSQL w API, wykonanie: migracje na dużych tabelach bez blokady zapisów (indeks CONCURRENTLY odporny na ponowienie, CHECK NOT VALID z osobnym VALIDATE, krok app:backfill), lock_timeout a CONCURRENTLY, mapowanie indeksów równe schematowi, testy planów zapytań list panelu i statystyki planera w testach generatora. Użyj przed napisaniem migracji, dodaniem indeksu albo klucza sortu, zmianą mapowania rekordu albo testem planu zapytania w apps/api."
---

# Persystencja: Doctrine i PostgreSQL

Zasady, które obowiązują zawsze (domena bez Doctrine, rekordy w `<Context>/Infrastructure/Persistence/Doctrine`,
`reconstitute()`, pułapki Doctrine i lista jawnych wyjątków od persystencji przez rekordy ORM z ich blokadami,
transakcje między contextami, migracje, limity czasu bazy), są w `apps/api/CLAUDE.md` („Architektura”, „Reguły
modelu”, „Infrastruktura”). Tu jest wykonanie wzorców migracji na dużych tabelach, zapis mapowania i testy planów.
Wzorce testów współbieżności (`ConcurrentCommands`, `ParallelProcesses`): `apps/api/CLAUDE.md`, „Testy”.

## Migracje i backfill

Kiedy stosować trzy wzorce ciągłości działania (są nieobowiązkowe na etapie demo): `apps/api/CLAUDE.md`,
„Infrastruktura”, punkt o migracjach.

- Krok `app:backfill` (`Shared\Infrastructure\Backfill\BackfillStep` w warstwie Infrastructure modułu) rejestruje tag
  z interfejsu, a kolejność kroków wyznacza `#[AsTaggedItem(priority: …)]` malejąco.
- Indeks na dużej tabeli tworzony bez blokady zapisów powstaje w osobnej migracji
  nietransakcyjnej (`isTransactional(): false`, bo `CONCURRENTLY` nie działa w transakcji; `all_or_nothing` jest
  wyłączone): `up()` sprawdza w `pg_index.indisvalid`, czy indeks o tej nazwie jest `INVALID` (zostawia go nieudane albo
  przerwane `CREATE INDEX CONCURRENTLY`), i tylko wtedy dodaje `DROP INDEX CONCURRENTLY IF EXISTS`, potem zawsze
  `CREATE INDEX CONCURRENTLY IF NOT EXISTS`. Poprawny indeks zostaje, więc ponowiony Job `migrate` przechodzi. Pozostałe
  zmiany schematu idą w zwykłej, transakcyjnej migracji obok. Wzór: `Version20261115120100IndexStockLevels`, test:
  `StockLevelIndexMigrationTest`.
- Instrukcja `CONCURRENTLY` (indeks w migracji nietransakcyjnej) idzie bez `lock_timeout`, bo czeka na starsze
  transakcje i nikogo nie blokuje: rozpoznaje ją middleware DBAL `Shared\Infrastructure\Persistence\Timeout` po tekście
  SQL, więc migracja nie ustawia nic sama, a test przegląda każdą migrację; nowa migracja z `CONCURRENTLY` zapisuje
  instrukcję w `addSql('CREATE INDEX CONCURRENTLY …')`.
- Ograniczenie CHECK na dużej tabeli dodawane bez długiej blokady migracja zapisuje jako `NOT VALID` (bez skanu
  tabeli pod blokadą `ACCESS EXCLUSIVE` migracji; nowe i zmieniane wiersze są sprawdzane od razu), a osobna, późniejsza migracja robi `VALIDATE CONSTRAINT`
  (skan pod `SHARE UPDATE EXCLUSIVE`, odczyty i zapisy trwają). Wzór: `Version20261121100000AddOrderDelivery`
  i `Version20261121100100ValidateOrderDeliveryChecks`, test: `OrderDeliveryMigrationTest`.
- Migracja wdrażana w trakcie przebudowy indeksu wyszukiwania musi działać ze starą wersją aplikacji, czyli tylko
  dodawać (zasada i powód: `docs/features/async-indexing/spec.md`, wdrożenie w trakcie przebudowy).
- Mapowanie równe schematowi: indeks częściowy ma w `#[ORM\Index]` warunek zapisany tak, jak zwraca go PostgreSQL;
  indeksy na wyrażeniach (mapowanie ich nie zna) narzędzia schematu pomijają.

## Wyszukiwanie fragmentu w listach zamówień i klientów

- `pg_trgm` nie wyciąga żadnego trygramu z fragmentu, którego żadne słowo (litery i cyfry) z dopełnieniem nie ma
  trzech znaków (`#!#`, `---`, `a--`); indeks trygramów jest wtedy czytany w całości. Taki fragment idzie przez indeks
  GIN bigramów na `ordering_text_bigrams(text)` (migracje `Version20261129100000CreateOrderingTextBigrams`,
  `…100100IndexOrderSearchBigrams`, `…100200IndexCustomerSearchBigrams`). Trasę wybiera `FragmentRoute::of()`; każdy
  inny fragment zostaje na trygramach z tym samym zapytaniem co wcześniej, żeby planer miał statystyki warunku.
- Oba indeksy dają tylko kandydatów: warunkiem wyniku jest zawsze `LIKE` na obniżonym tekście. Trasa bigramów stawia
  `LIKE` na `(tekst || '')`, którego nie pasuje żaden indeks trygramów, więc planer czyta kandydatów z bigramów.
- Zapytanie powtarza wyrażenie indeksu dokładnie (`lower(number || E'\x1f' || email || E'\x1f' || full_name)`),
  inaczej planer indeksu nie użyje. Treść funkcji IMMUTABLE nie zmienia się po zbudowaniu indeksu (indeks trzyma jej
  wyniki): inna funkcja to nowa nazwa i nowy indeks. Moduł Ordering ma własną funkcję, osobną od Catalog.
- Indeks na wyrażeniu ma statystyki dopiero po `ANALYZE` tabeli wykonanym po jego zbudowaniu (autoanaliza rusza po
  zmianie 10% wierszy), więc na danych serwera planer zgaduje selektywność i może przejść indeks sortowania przez całą
  tabelę. Nowy indeks na wyrażeniu, którego plan zależy od selektywności, dostaje po migracji budującej osobną migrację
  `ANALYZE <tabela>` (wzór: `Version20261129220000AnalyzeOrderingSearchBigrams`, test
  `OrderSearchBigramStatisticsTest`). Testy planów robią `ANALYZE` same, więc tego nie wykryją.

## Plany zapytań i statystyki planera

- Test planu pierwszej strony listy panelu (nowy klucz sortu) idzie na `RecordingConnection`
  (`tests/Support`): połączenie do tej samej bazy i tej samej transakcji DAMA, które zapamiętuje zapytania czytnika
  z wartościami, więc test pyta bazę o plan dokładnie tego zapytania. Planuje z wyłączonymi `enable_seqscan`
  i `enable_sort` (oczekiwany plan: `apps/api/CLAUDE.md`, „Infrastruktura”).
- Testy generatora danych demo: test, który po krokach czyta załadowane wiersze, kończy kroki `demo-data:analyze`
  w swojej transakcji (`RunsDemoDataSteps::analyze()`, już w `catalogSteps()`): autovacuum innej sesji nie liczy
  niezatwierdzonych wierszy testu, planer oczekuje wtedy pustych tabel i odczyty trwają minuty
  (`StepsPlannerStatisticsTest`).
- Tabele generatora i testów planów czyści przed każdą suitą `make test` (`TEST_TABLES`; powód w komentarzu przy liście
  w `apps/api/Makefile`, zasada dopisywania tabel: `apps/api/CLAUDE.md`, „Testy”).
