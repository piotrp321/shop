---
name: persistence
description: "Doctrine i PostgreSQL w API, wykonanie: migracje na dużych tabelach bez blokady zapisów (indeks CONCURRENTLY odporny na ponowienie, CHECK NOT VALID z osobnym VALIDATE), lock_timeout a CONCURRENTLY, mapowanie indeksów równe schematowi, testy planów zapytań list panelu i statystyki planera w testach generatora. Użyj przed napisaniem migracji, dodaniem indeksu albo klucza sortu, zmianą mapowania rekordu albo testem planu zapytania w apps/api."
---

# Persystencja: Doctrine i PostgreSQL

Zasady stałe (domena bez Doctrine, rekordy, `reconstitute()`, wyjątki od persystencji przez rekordy ORM, transakcje
między contextami, migracje, limity czasu): `apps/api/CLAUDE.md` („Architektura”, „Reguły modelu”,
„Infrastruktura”, „Testy”). Tu: wzorce migracji na dużych tabelach, mapowanie i testy planów.

## Migracje na dużych tabelach

Kiedy stosować dwa wzorce ciągłości działania (są nieobowiązkowe na etapie demo): `apps/api/CLAUDE.md`,
„Infrastruktura”, punkt o migracjach.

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

- `pg_trgm` nie wyciąga trygramu z fragmentu, którego żadne słowo z dopełnieniem nie ma trzech znaków (`#!#`, `---`);
  indeks trygramów jest wtedy czytany w całości. Taki fragment idzie przez GIN bigramów na
  `ordering_text_bigrams(text)`; trasę wybiera `FragmentRoute::of()`, reszta zostaje na trygramach.
- Indeksy dają tylko kandydatów: warunkiem wyniku jest zawsze `LIKE` na obniżonym tekście. Trasa bigramów stawia
  `LIKE` na `(tekst || '')`, żeby planer nie wybrał indeksu trygramów.
- Zapytanie musi powtarzać wyrażenie indeksu dokładnie, inaczej planer go nie użyje. Treść funkcji IMMUTABLE nie
  zmienia się po zbudowaniu indeksu: inna funkcja to nowa nazwa i nowy indeks (Ordering ma własną, osobną od Catalog).
- Indeks na wyrażeniu ma statystyki dopiero po `ANALYZE` wykonanym po jego zbudowaniu, więc na danych serwera planer
  zgaduje selektywność. Taki indeks dostaje po migracji budującej osobną migrację `ANALYZE <tabela>` (wzór:
  `Version20261129220000AnalyzeOrderingSearchBigrams`). Testy planów robią `ANALYZE` same, więc braku nie wykryją.

## Plany zapytań i statystyki planera

- Test planu pierwszej strony listy panelu (nowy klucz sortu) używa `RecordingConnection` (`tests/Support`):
  zapamiętuje zapytania czytnika z wartościami w tej samej transakcji DAMA i planuje z wyłączonymi `enable_seqscan`
  i `enable_sort` (oczekiwany plan: `apps/api/CLAUDE.md`, „Infrastruktura”).
- Test planu (wybór planera po `ANALYZE`) na tabeli większej niż 30 000 wierszy analizuje ją przez
  `PlannerStatistics::analyze()` (`tests/Support`): zwykłe `ANALYZE` czyta losową próbkę 300 × cel statystyk wierszy,
  więc rzadka wartość czasem trafia do histogramu i plan zmienia się między przebiegami (#1441); helper podnosi cel
  tylko na to `ANALYZE`, tak żeby próbka objęła całą tabelę.
- Test generatora demo, który po krokach czyta załadowane wiersze, kończy kroki `RunsDemoDataSteps::analyze()`
  w swojej transakcji: autovacuum innej sesji nie liczy jej wierszy i bez tego odczyty trwają minuty.
- Krok generatora albo operacja masowa, która w tym samym przebiegu czyta tabelę zapisaną wcześniej (także tabelę
  tymczasową: autovacuum jej nie analizuje), najpierw robi na niej `ANALYZE` (`StockLoader`, `InvoicesLoader`,
  `demo-data:analyze` po zamówieniach w `bin/generate-demo`). Nie wyłączamy `enable_nestloop` ani nie zmieniamy
  globalnych ustawień PostgreSQL.
- Tabele generatora i testów planów czyści przed suitą `TEST_TABLES` w `apps/api/Makefile`.
