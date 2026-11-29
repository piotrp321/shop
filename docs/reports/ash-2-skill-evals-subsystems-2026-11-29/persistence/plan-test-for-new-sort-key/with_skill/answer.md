# Nowy klucz sortu listy klientów: indeks i test planu pierwszej strony

Na początek jedna rzecz do rozstrzygnięcia, bo od niej zależy kolumna indeksu.

## 0. Decyzja otwarta: skąd wziąć „datę rejestracji”

`ordering_customer` (`CustomerRecord`, migracja `Version20261116090000CreateCustomers`) nie ma żadnej daty rejestracji.
Ma `first_order_at` i `last_order_at`. Lista obejmuje tylko konta sklepu, które mają co najmniej jedno zamówienie.
Konto zakłada Keycloak, a API nie zapisuje nigdzie chwili rejestracji: w `src/` nie ma `registered*` ani
`createdTimestamp`. Specyfikacja `admin-features` wyłącza też z zakresu „klientów bez zamówień”. Masz dwie drogi:

- **A. „Klient od” = `first_order_at`.** Kolumna już jest i wypełniają ją `DbalCustomerSummaries` oraz
  `ordering:read-models:rebuild`. Dochodzi tylko indeks. To najprostszy wariant, ale nie jest to data rejestracji
  i etykieta w panelu powinna to mówić.
- **B. Prawdziwa data założenia konta.** Potrzebna jest nowa kolumna (np. `registered_at`) i źródło danych: Keycloak
  REST administratora albo claim w tokenie. Do tego wypełnienie istniejących wierszy, czyli krok `app:backfill`
  albo, na etapie demo, odtworzenie danych. To zmiana modelu i integracji, więc trzeba ją zapisać w specyfikacji
  (`docs/features/admin-features/spec.md`, „Sortowanie”) i dostać akceptację, zanim powstanie kod.

Dalej używam `first_order_at`. W wariancie B mechanika indeksu i testu jest taka sama, zmienia się tylko kolumna.

## 1. Indeks: osobna migracja nietransakcyjna z `CONCURRENTLY`

Zasada z `apps/api/CLAUDE.md` („Infrastruktura”, „Listy panelu”): nowy klucz sortu dostaje nowy indeks w migracji
nietransakcyjnej, wpis `#[ORM\Index]` w rekordzie i test planu pierwszej strony. Wzory w repo to
`Version20261116090100IndexCustomerSearch` (ta sama tabela) i `Version20261115120100IndexStockLevels`.

Nowa migracja, np. `VersionYYYYMMDDhhmmssIndexCustomerFirstOrderAt`:

- `isTransactional(): false`, bo `CONCURRENTLY` nie działa w transakcji.
- `up()` sprawdza w `pg_index.indisvalid`, czy indeks o tej nazwie jest `INVALID`. Tak zostawia go nieudany albo
  przerwany build (metoda `isInvalid()` jak we wzorach). Tylko wtedy dodaje
  `DROP INDEX CONCURRENTLY IF EXISTS ordering_customer_first_order_at_idx`. Potem zawsze dodaje
  `addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS ordering_customer_first_order_at_idx ON ordering_customer (first_order_at DESC, customer_id)')`.
  Poprawny indeks zostaje, więc ponowiony Job `migrate` przechodzi.
- `down()`: `DROP INDEX CONCURRENTLY IF EXISTS …`.
- Kształt `(kolumna DESC, customer_id)` jest taki sam jak w pozostałych sortach malejących. Id rozstrzyga remisy
  rosnąco, a oba kierunki czytają ten sam indeks.
- Nie ustawiaj `lock_timeout` w migracji. Middleware `Shared\Infrastructure\Persistence\Timeout` rozpoznaje
  `CONCURRENTLY` po tekście SQL i puszcza je bez limitu. Dlatego instrukcja musi być dosłownie w `addSql(...)`.
- Nie dopisuj indeksu do starej migracji `CreateCustomers`. Migracji, które są już w repo, nie edytujemy.

W wariancie B dodanie kolumny idzie w zwykłej, transakcyjnej migracji obok, a indeks w tej nietransakcyjnej.

## 2. Mapowanie równe schematowi

W `CustomerRecord` dopisz `#[ORM\Index(name: 'ordering_customer_first_order_at_idx', columns: ['first_order_at', 'customer_id'])]`.
Mapowanie nie wyraża `DESC`, tak samo jak przy pozostałych sortach (komentarz nad indeksami w rekordzie). Dzięki temu
diff schematu nie usunie indeksu. Rozszerz też `OrderingSchemaTest::testTheCustomerListHasItsSortAndSearchIndexes`
o oczekiwany `indexdef`:
`CREATE INDEX ordering_customer_first_order_at_idx ON public.ordering_customer USING btree (first_order_at DESC, customer_id)`.

## 3. Klucz sortu w kodzie (w tym samym zadaniu)

- `BackofficeCustomerSort`: nowy przypadek, np. `FirstOrderDescending = '-firstOrderAt'`. Kierunek to Twoja decyzja:
  „najnowsi klienci najpierw” to wariant malejący.
- `DbalCustomerReader::SORT_COLUMNS`: `'-firstOrderAt' => ['c.first_order_at', 'timestamptz']`. Kolumnę trzeba
  dopisać do `COLUMNS`, a `ListedCustomer` dostaje wartość dla kursora.
- `BackofficeCustomerCursor::after()` i `decode()`: nowa gałąź `match`, moment jak przy `lastOrderAt`
  (`decodeMoment`).
- `BackofficeCustomerListQuery::SORTS`. Wyszukiwanie `q` łączy się dziś tylko z `-lastOrderAt`
  (`SEARCH_WITH_SORT`). Nowy sort z `q` powinien dawać 400 z naruszeniem pola `sort`, bo żaden indeks nie obsługuje
  tego połączenia.
- `InMemoryBackofficeCustomerReader` (testy jednostkowe), zestaw zgodności wejścia
  `tests/Functional/Shared/InputContract/OrderingCases.php`, potem `make -C apps/api openapi` i `make api-client`.
  W panelu dochodzi opcja w `apps/admin/src/customers/useCustomerList.ts`. Wołających znajdziesz przez
  `git grep -- '-lastOrderAt'`.

## 4. Test planu pierwszej strony

Wzór już istnieje: `tests/Integration/Ordering/Persistence/DbalCustomerReaderTest.php`,
`testEveryPageOfEverySortIsServedByItsIndexWithoutASort`. Wystarczy dopisać nowy sort do dwóch dostawców danych:

```php
// indexedPages()
yield 'the newest first order first' => [BackofficeCustomerSort::FirstOrderDescending, 'ordering_customer_first_order_at_idx'];
// sorts(): the expected order of kc-a…kc-e, with a tie broken by the customer id ascending
```

Jak działa ten test:

- Czytnik dostaje `RecordingConnection::like($this->connection)` (`tests/Support`). To połączenie do tej samej bazy
  i tej samej transakcji DAMA, które zapamiętuje wysłane zapytania razem z wartościami.
- Po `page(null, $sort, null, 2)` wołasz `planOfTheLastQuery($this->connection)`. Metoda w transakcji ustawia
  `SET LOCAL enable_seqscan = off` i `enable_sort = off`, a potem robi `EXPLAIN` dokładnie tego zapytania z jego
  parametrami. Zostaje wtedy plan, w którym widać, czy kolejność daje indeks.
- Asercje: plan zawiera nazwę nowego indeksu i nie zawiera `Sort` ani `Seq Scan`. Test sprawdza to także dla strony
  po kursorze, czyli warunku `first_order_at <= … AND (first_order_at < … OR customer_id > …)`.
- Dane testu: `customers()` wstawia dziś wszystkim `first_order_at = '2026-01-01'`. Rozszerz `summary()`
  o `first_order_at` z remisem co najmniej dwóch klientów, żeby `sorts()` sprawdzał przejście kursorem przez remis.
  Pilnuj CHECK `first_order_at <= last_order_at`.

Dlaczego wyłączone `enable_seqscan` i `enable_sort`: na kilku wierszach testu planer i tak wybrałby skan z sortem,
więc test bez nich nic by nie udowodnił. Z nimi plan pokazuje, czy istnieje indeks, który daje porządek
`ORDER BY first_order_at DESC, customer_id` bez sortowania. Jeśli kierunek albo kolejność kolumn indeksu się nie
zgadza, w planie pojawi się `Sort` i test nie przejdzie.

## 5. Test migracji (odporność na ponowienie)

Dopisz nową migrację do `tests/Integration/Shared/Persistence/ConcurrentIndexMigrationsTest.php`: stała i `yield`
w `migrations()` z tabelą `ordering_customer`, definicją budowy i oczekiwanym końcem `indexdef`. Test na osobnym
połączeniu, poza DAMA, sprawdza trzy rzeczy: migracja nie jest transakcyjna, ponowienie po przerwanym
`CREATE INDEX CONCURRENTLY` zastępuje indeks `INVALID`, a poprawny indeks zostaje.

## 6. Kolejność pracy (TDD) i weryfikacja

1. Najpierw testy: nowe `yield` w `indexedPages()`/`sorts()`, `OrderingSchemaTest`, `ConcurrentIndexMigrationsTest`,
   test kursora w `BackofficeCustomerCursorTest`. Uruchom je i zapisz wynik RED: brak przypadku sortu albo indeksu,
   w planie `Sort`.
2. Potem migracja, mapowanie i kod sortu. Zapisz wynik GREEN.
3. Na koniec `make -C apps/api check` i testy API. Przy zmianie panelu także `make -C apps/admin check` i jego testy.
   Wyniki obu uruchomień idą do raportu.

`ordering_customer` nie jest w `TEST_TABLES`, bo generator jej nie pisze bezpośrednio. Test i tak czyści ją
w `setUp()` (`DELETE FROM ordering_customer`), więc nic nie trzeba dopisywać.

Nie uruchamiałem niczego. Odpowiedź opiera się na kodzie i regułach repo (`apps/api/CLAUDE.md`, skill
`persistence`).
