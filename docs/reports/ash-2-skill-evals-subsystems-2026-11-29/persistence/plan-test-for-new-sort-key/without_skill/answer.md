# Nowy klucz sortu listy klientów: indeks i test planu pierwszej strony

Niczego nie uruchamiałem ani nie zmieniałem. Wszystko poniżej pochodzi z odczytu kodu na tej gałęzi.

## 0. Decyzja do podjęcia przed kodem: skąd wziąć „datę rejestracji”

Lista klientów panelu to model odczytu `ordering_customer` w module Ordering (`DbalCustomerReader`,
`Version20261116090000CreateCustomers`). Klientem jest tam konto z co najmniej jednym zamówieniem. Tabela **nie ma
daty rejestracji**: ma `first_order_at` i `last_order_at`. Sama rejestracja konta odbywa się w Keycloaku
(`createdTimestamp` konta), a API nigdzie tej daty nie zapisuje (`git grep registered_at|createdTimestamp` w `apps/api/src` nic nie zwraca).
Są dwie drogi:

- **A. „Klient od” = `first_order_at`.** Nie trzeba nowej kolumny ani danych z Keycloaka, wystarczy indeks. To jednak
  nie jest data rejestracji, więc etykieta w panelu powinna brzmieć np. „Pierwsze zamówienie”.
- **B. Prawdziwa data rejestracji.** Potrzebna jest nowa kolumna (np. `registered_at`), jej źródło (Keycloak
  albo zdarzenie konta) i wypełnienie istniejących wierszy: krok `app:backfill` albo rozszerzenie przebudowy
  `ordering:read-models:rebuild`. To zmiana modelu odczytu i granicy modułu (Ordering musiałby poznać dane konta),
  więc według `CLAUDE.md` przedstawiamy ją właścicielowi przed implementacją. Potrzebna jest też aktualizacja
  specyfikacji `docs/features/admin-features/spec.md` („Sortowanie”).

Niżej zakładam kolumnę `X`: w wariancie A to `first_order_at`, w wariancie B nowa `registered_at`. Mechanika
indeksu i testu jest w obu wariantach taka sama. Druga decyzja to kierunek. Obecne sorty malejące mają remisy po
`customer_id` rosnąco i indeks `(kolumna DESC, customer_id)`. Taki indeks obsługuje tylko ten jeden kierunek, bo
skan wstecz dałby `(kolumna ASC, customer_id DESC)`, a reader rozstrzyga remisy rosnąco. Proponuję jeden klucz
`-registeredAt` (najnowsi pierwsi), spójny z `-lastOrderAt`.

## 1. Kolejność pracy (TDD)

Zmiana dotyczy zapytania listy i infrastruktury, więc zaczynam od testu planu i testu stronicowania. Oba muszą
nie przejść przed migracją.

1. **Test (RED)** w `apps/api/tests/Integration/Ordering/Persistence/DbalCustomerReaderTest.php`. Ten test już
   istnieje dla wszystkich sortów, więc wystarczy dopisać wiersze do providerów:
   - `sorts()`: `yield 'the newest registration first' => [BackofficeCustomerSort::RegisteredDescending, [...]]`.
     Kolejność wynika z danych `customers()`. Muszą w nich być remisy, żeby sprawdzić kursor przy równych wartościach.
   - `indexedPages()`: `yield 'the newest registration first' => [BackofficeCustomerSort::RegisteredDescending, 'ordering_customer_registered_at_idx'];`

   Test `testEveryPageOfEverySortIsServedByItsIndexWithoutASort` sprawdza plan **pierwszej strony i strony po
   kursorze**. Pod spodem `RecordingConnection::planOfTheLastQuery()` (`apps/api/tests/Support/RecordingConnection.php`)
   zapamiętuje dokładnie to SQL i te parametry, które wysłał reader, ustawia `SET LOCAL enable_seqscan = off`
   i `enable_sort = off` (w transakcji DAMA, więc nic nie wycieka) i woła `EXPLAIN`. Asercje:
   - plan zawiera nazwę indeksu sortu,
   - plan nie ma węzła `Sort`,
   - plan nie ma `Seq Scan`.

   Dlaczego te przełączniki są potrzebne: w teście tabela ma kilka wierszy, więc planer bez nich i tak wybrałby
   `Seq Scan` + `Sort`, bo to taniej. Przy `enable_sort = off` węzeł `Sort` pojawi się w planie tylko wtedy, gdy
   żaden indeks nie daje kolejności. Bez nowego indeksu test pada więc z czytelnym planem w komunikacie. To jest
   prawdziwa faza RED, nie sztuczna. Asercja na nazwę indeksu odróżnia „używa naszego indeksu” od „używa jakiegoś
   indeksu”, na przykład PK.

   Przed migracją test nie przejdzie też z drugiego powodu: zabraknie przypadku enuma i kolumny w
   `DbalCustomerReader::SORT_COLUMNS`. Żeby RED dotyczył planu, a nie błędu kompilacji, najpierw dodaję enum i wpis
   w readerze, a dopiero potem migrację. Wtedy test stronicowania przechodzi, a test planu nie (`Sort` + `Seq Scan`).
   W raporcie podaję komendę i wynik obu uruchomień.

2. **Test schematu** w `apps/api/tests/Integration/Ordering/Persistence/OrderingSchemaTest.php`, metoda
   `testTheCustomerListHasItsSortAndSearchIndexes`: dopisuję oczekiwany `indexdef`, np.
   `CREATE INDEX ordering_customer_registered_at_idx ON public.ordering_customer USING btree (registered_at DESC, customer_id)`.
   To jedyne miejsce, które pilnuje `DESC`, bo mapowania ORM nie da się tym wyrazić.

3. **Implementacja (GREEN).**

## 2. Migracja indeksu

Nowa migracja. Istniejącej `Version20261116090000CreateCustomers` nie edytujemy. Zasada list panelu z
`apps/api/CLAUDE.md` mówi: „nowy klucz sortu to nowy indeks w migracji nietransakcyjnej (`CONCURRENTLY`)”. Wzorzec
jest w repo: `Version20261116090100IndexCustomerSearch.php` i `Version20261125110100IndexVariantSku.php`.

```php
final class Version2026113009xxxxIndexCustomerRegistration extends AbstractMigration
{
    private const string INDEX = 'ordering_customer_registered_at_idx';

    public function getDescription(): string
    {
        return 'Index of the sort of the customer list by the registration, newest first, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false; // CONCURRENTLY cannot run in a transaction
    }

    public function up(Schema $schema): void
    {
        // A failed or stopped build leaves an INVALID index that IF NOT EXISTS would keep: drop it, so a retried Job `migrate` builds it anew.
        if ($this->isInvalid(self::INDEX)) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON ordering_customer (registered_at DESC, customer_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }

    private function isInvalid(string $name): bool { /* jak w Version20261125110100IndexVariantSku */ }
}
```

W wariancie B najpierw osobna, zwykła (transakcyjna) migracja `ALTER TABLE ordering_customer ADD registered_at
TIMESTAMP(0) WITH TIME ZONE ...` z tą samą precyzją co `first_order_at`. Nie łączę jej z migracją nietransakcyjną.
Do tego: decyzja `NULL` / `NOT NULL` (na etapie demo dopuszczalne jest `NOT NULL` z odtworzeniem danych, opis
przejścia trafia do PR) i wypełnienie danych. Jeśli kolumna może być `NULL`, sort musi to obsłużyć: `NULLS LAST`
w `ORDER BY` i w indeksie, i to samo w warunku kursora. Prościej jest tego uniknąć przez `NOT NULL`.

## 3. Mapowanie (mapowanie równe schematowi)

`apps/api/src/Ordering/Infrastructure/Persistence/Doctrine/Record/CustomerRecord.php` dostaje wpis obok
pozostałych sortów:

```php
#[ORM\Index(name: 'ordering_customer_registered_at_idx', columns: ['registered_at', 'customer_id'])]
```

Komentarz nad indeksami już wyjaśnia, że `DESC` dodaje migracja, a mapowanie tego nie wyraża. W wariancie B
dochodzi `#[ORM\Column]` kolumny. Zgodność sprawdza `OrderingSchemaTest`, a diff migracji
(`make -C apps/api migration`) nie powinien niczego proponować.

## 4. Kod listy

- `BackofficeCustomerSort`: nowy przypadek `RegisteredDescending = '-registeredAt'`.
- `DbalCustomerReader::SORT_COLUMNS`: `'-registeredAt' => ['c.registered_at', 'timestamptz']`. Kierunek malejący
  bierze się z `$descending = Name !== $sort`, więc kursor to już
  `col <= v AND (col < v OR customer_id > id)`, z pierwszą częścią jako warunkiem indeksu. Do `COLUMNS` dopisuję
  kolumnę, a `ListedCustomer` dostaje wartość, bo kursor jej potrzebuje.
- `BackofficeCustomerCursor::after()` / `decode()`: nowa gałąź `match` (moment, jak `-lastOrderAt`,
  `decodeMoment`). Testy jednostkowe w `tests/Unit/Ordering/Application/BackofficeCustomerCursorTest.php`
  (kursor tego sortu, kursor innego sortu odrzucony) piszę przed kodem.
- `BackofficeCustomerListQuery::SORTS` i `BAD_SORT`: nowa wartość i polski komunikat z pełną listą. Wyszukiwanie
  `q` dalej łączy się tylko z `-lastOrderAt` (`SEARCH_WITH_SORT`), bo trigramy nie dają kolejności nowego sortu.
  Połączenie bez indeksu daje 400, nie skan.
- Licznik (`count()`, `BoundedCounter`) nie zależy od sortu, więc się nie zmienia. Zapytanie jest ograniczone
  `LIMIT` i indeksem, więc trasa nie trafia do `app.database_timeouts.long_routes`.

## 5. Kontrakt i fronty

- `tests/Functional/Ordering/BackofficeCustomersEndpointTest.php`: sort przez HTTP, kursor i 400 dla kursora
  innego sortu.
- `tests/Functional/Shared/InputContract/OrderingCases.php`: wiersz `sort` zawiera tekst komunikatu `BAD_SORT`,
  więc trzeba go zaktualizować (inaczej test kontraktu wejścia padnie).
- `make -C apps/api openapi` i `make api-client`, commitowane razem ze zmianą API. Panel:
  `apps/admin/src/customers/useCustomerList.ts` (`CUSTOMER_SORTS`: `{ value: "-registeredAt", label: "Data rejestracji" }`,
  albo „Pierwsze zamówienie” w wariancie A) i test widoku.
- `git grep "admin/customers"` w `e2e/`, `load/`, `infra/k8s/smoke/`. Kształt odpowiedzi się nie zmienia, ale jeśli
  coś tam wylicza listę sortów, też to aktualizuję.
- Specyfikacja `docs/features/admin-features/spec.md`, „Sortowanie”: nowy klucz i jego indeks, w tym samym commicie.

## 6. Weryfikacja (komendy, których tu nie uruchamiałem)

```bash
make -C apps/api test PHPUNIT_ARGS='--filter DbalCustomerReaderTest'   # RED przed migracją, GREEN po
make -C apps/api test PHPUNIT_ARGS='--filter OrderingSchemaTest'
make -C apps/api test-unit PHPUNIT_ARGS='--filter BackofficeCustomerCursorTest'
make -C apps/api check && make -C apps/api test
make -C apps/admin check && make -C apps/admin test
```

`make test` czyści tabele generatora przed suitą (`TEST_TABLES`), więc test planu nie zależy od danych demo.
Test planu dowodzi tylko, że **istnieje indeks, który daje kolejność bez sortowania**. Nie dowodzi, że planer
wybierze go sam na dużej tabeli. Do tego służy `planOfTheLastQuery($db, steerAwayFromScans: false)` po `ANALYZE`
na danych w skali, na przykład na profilu `medium`. Taki pomiar wymaga uzgodnienia okna na hoście i nie zastępuje
testu obciążeniowego.

## Otwarte decyzje

1. Wariant A (`first_order_at`, etykieta „Pierwsze zamówienie”) czy B (prawdziwa data rejestracji z Keycloaka:
   nowa kolumna, źródło danych, backfill). B wymaga akceptacji właściciela i zmiany specyfikacji.
2. Tylko kierunek malejący (`-registeredAt`) czy oba. Drugi kierunek oznacza drugi indeks
   `(registered_at, customer_id)`.
3. W wariancie B: `NOT NULL` z odtworzeniem danych demo czy `NULL` z `NULLS LAST` w sorcie, indeksie i kursorze.
