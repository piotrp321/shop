## Najpierw: ten indeks już istnieje

Na `ordering_order` jest już indeks po statusie i dacie złożenia:

- `ordering_order_status_placed_at_id_idx ON ordering_order (status, placed_at DESC, id DESC)`, utworzony
  w `apps/api/migrations/Version20261107150000AddBackofficeOrderListIndexes.php` (zwykłym `CREATE INDEX`, bo tabela
  była wtedy mała),
- zmapowany w `src/Ordering/Infrastructure/Persistence/Doctrine/Record/OrderRecord.php`
  (`#[ORM\Index(name: 'ordering_order_status_placed_at_id_idx', columns: ['status', 'placed_at', 'id'])]`),
- sprawdzany przez `tests/Integration/Ordering/Persistence/OrderingSchemaTest.php` (dokładna definicja z `DESC`)
  i używany w testach planu: `DbalBackofficeOrderReaderPlanTest` (lista panelu z filtrem statusu, oba kierunki sortu)
  oraz `DbalOverdueOrderIdsTest`.

Indeks na `(status, placed_at)` byłby jego prefiksem, czyli duplikatem: kosztuje zapis każdego zamówienia i miejsce,
a planner i tak ma już indeks, który obsługuje `WHERE status = ? ORDER BY placed_at` w obu kierunkach (skan wstecz).
Zanim napiszesz migrację, sprawdź, które zapytanie nie jest obsłużone: `EXPLAIN` tego zapytania na danych o realnym
rozkładzie statusów (jak w `DbalBackofficeOrderReaderPlanTest`, 20 000 wierszy, status rzadki). Nowy indeks ma sens,
jeśli np. zapytanie filtruje kilka statusów naraz (`status IN (...)` z sortem po dacie daje `Sort`), potrzebny jest
indeks częściowy dla jednego statusu (`WHERE status = 'new'`) albo kolumny dołączone do index-only scan. To jest
otwarta decyzja – zależy od zapytania, którego nie podałeś.

Poniżej sposób, jeśli po tej weryfikacji nowy indeks jest jednak potrzebny.

## Czy w ogóle `CONCURRENTLY`

`apps/api/CLAUDE.md` („Infrastruktura”): na etapie demo przestój i blokada tabeli w migracji są dopuszczalne, a wzorzec
`CONCURRENTLY` nie jest obowiązkowy. Stosujemy go, gdy zwykła migracja na dużej tabeli (`ordering_order` jest na liście)
trwałaby na danych serwera demo dłużej, niż można przyjąć jako przestój, albo gdy wymaga tego zadanie. Ty piszesz, że
sklep ma działać w trakcie migracji, więc `CONCURRENTLY` jest uzasadnione – zapisz to wymaganie w specyfikacji albo
opisie PR. Zwykły `CREATE INDEX` trzyma blokadę `SHARE` przez całą budowę, więc w tym czasie nie da się złożyć ani
opłacić zamówienia.

## Migracja

Wzór w repo: `Version20261115160100IndexOrderPaidAt.php` (jeden indeks) i `Version20261115130100IndexOrderTotals.php`
(kilka). Nową migrację tworzysz jako nowy plik (istniejących się nie edytuje), np.:

```php
<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * <po co jest indeks: które zapytanie obsługuje>.
 *
 * Built CONCURRENTLY, so orders can be placed and paid while a large table is indexed. That cannot run in a
 * transaction, so the migration is not transactional and every statement commits on its own. A build that failed (or
 * whose Job was stopped) leaves an INVALID index of its name, which IF NOT EXISTS would keep for good: that one is
 * dropped first, so a retried Job `migrate` builds it anew. A valid index is left as it is.
 */
final class Version20261130100000IndexOrderXxx extends AbstractMigration
{
    private const string INDEX = 'ordering_order_xxx_idx';

    public function getDescription(): string
    {
        return '<opis>, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (true === $this->connection->fetchOne(
            'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
            [self::INDEX],
        )) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON ordering_order (<kolumny>)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
    }
}
```

Najważniejsze punkty:

1. **`isTransactional(): false`** – `CREATE INDEX CONCURRENTLY` nie działa w bloku transakcji. Jedna instrukcja
   `CONCURRENTLY` na migrację albo kilka, każda zatwierdza się osobno; nie mieszaj w tej migracji innych zmian schematu,
   które powinny być atomowe.
2. **Odporność na ponowienie Joba `migrate`** – nieudana albo przerwana budowa zostawia indeks `INVALID` o tej nazwie;
   samo `IF NOT EXISTS` zostawiłoby go na zawsze. Stąd sprawdzenie `indisvalid` i `DROP INDEX CONCURRENTLY` przed
   budową, a poprawny indeks zostaje nietknięty.
3. **`lock_timeout`** – migracje mają `lock_timeout` 5 s, ale middleware `Shared\Infrastructure\Persistence\Timeout`
   zdejmuje go dla instrukcji rozpoznanych przez `TimeoutConnection::isConcurrentDdl()`
   (`docs/features/runtime-config/spec.md`, „Limity czasu w bazie”). `CONCURRENTLY` czeka na starsze transakcje
   i z limitem kończyłby się indeksem `INVALID` przy każdym ponowieniu. Warunek: instrukcja w `addSql()` zaczyna się
   literałem tekstowym (`'CREATE INDEX CONCURRENTLY ...'.self::INDEX`), bo `ConcurrentDdlTest::testEveryConcurrentStatementOfTheMigrationsIsRecognized`
   czyta tekst do pierwszej zmiennej. Nie składaj początku instrukcji ze zmiennych.
4. **Mapowanie równe schematowi** – dopisz `#[ORM\Index(...)]` w `OrderRecord` (dla indeksu częściowego `options:
   ['where' => ...]` w postaci, jaką zwraca PostgreSQL, jak przy `ordering_order_customer_placed_at_id_idx`). Kierunku
   `DESC` mapowanie nie zapisuje; definicję z kierunkiem pilnuje `OrderingSchemaTest`.
5. **Nazwa** według konwencji `ordering_order_<kolumny>_idx`; klasa `VersionYYYYMMDDHHMMSS...` późniejsza niż ostatnia
   (`Version20261129090000TuneProductAutovacuum`).
6. Indeks na zwykłych kolumnach nie wymaga `ANALYZE`; indeks na wyrażeniu tak (statystyki wyrażenia) – wtedy krok po
   migracji.

## Testy

Logika migracji (ponowienie po nieudanej budowie) to poprawka zachowania infrastruktury, ale dla nowego indeksu
w praktyce repo test pisze się przed migracją: pierwsze uruchomienie nie przechodzi (brak pliku migracji, brak indeksu
w schemacie, plan z `Sort`), po implementacji przechodzi. Wyniki obu uruchomień idą do raportu.

1. **`tests/Integration/Shared/Persistence/ConcurrentIndexMigrationsTest.php`** – dopisz migrację do providera
   `migrations()`: stała z nazwą klasy, tabela `ordering_order`, `[nazwa => '(<kolumny>)']` do zbudowania i `[nazwa =>
   'USING btree (<kolumny>)']` – koniec definicji z `pg_indexes`. Test sam sprawdza:
   - `isTransactional()` jest `false`,
   - ponowienie po nieudanej budowie: zostawia indeks `INVALID` (druga transakcja trzyma `ROW EXCLUSIVE`, budowa
     z `lock_timeout` 300 ms kończy się `55P03`), uruchamia migrację i wymaga indeksu poprawnego o oczekiwanej definicji,
   - przy kilku indeksach: ponowienie po zbudowaniu pierwszego buduje drugi i nie przebudowuje pierwszego (to samo `oid`),
   - ponowne uruchomienie na istniejących indeksach niczego nie zmienia,
   - po każdym teście przywraca schemat `shop_test`.
   Test działa na niezależnym połączeniu (`IndependentConnections`), poza transakcją DAMA, bo `CONCURRENTLY` w niej nie
   zadziała.
2. **`ConcurrentDdlTest`** (unit) obejmie nową instrukcję automatycznie; próg `assertGreaterThanOrEqual(9, ...)` możesz
   podnieść, żeby test wymagał też nowej migracji.
3. **`OrderingSchemaTest`** – `testMigratedSchemaMatchesTheMapping` wyłapie brak wpisu w `OrderRecord`; jeśli indeks
   ma kierunek albo predykat, dopisz jego dokładną definicję z `pg_indexes` do asercji (jak dla indeksów listy panelu).
4. **Test planu** zapytania, dla którego jest indeks, wzorem `DbalBackofficeOrderReaderPlanTest`: tymczasowa kopia
   `ordering_order` (`LIKE ... INCLUDING ALL`, indeksy przemianowane na nazwy z tabeli), 20 000 wierszy z realnym
   rozkładem statusów (rzadki status ~2 %), `ANALYZE`, a potem asercje na planie prawdziwego zapytania z adaptera
   (`RecordingConnection::planOfTheLastQuery`): zawiera nazwę nowego indeksu, nie zawiera `Sort` ani `Seq Scan`. Bez
   tego testu nie wiadomo, czy indeks w ogóle jest używany. Na tabeli kilku wierszy planner wybierze co innego.

Uruchomienie (nie robiłem tego, zgodnie z prośbą): `make -C apps/api test PHPUNIT_ARGS='--filter "ConcurrentIndexMigrationsTest|ConcurrentDdlTest|OrderingSchemaTest|<PlanTest>"'`,
na końcu `make -C apps/api check` i pełne `make -C apps/api test`. Suity `unit` i `integration` są już w CI.

## Wdrożenie i dokumentacja

- Job `migrate` biegnie przed startem nowej wersji; budowa `CONCURRENTLY` na dużej tabeli może trwać długo
  (dwa skany tabeli i czekanie na starsze transakcje – np. długie zapytanie panelu albo dump). Sprawdź, czy limit
  czasu Joba w chartcie `infra/k8s` wystarczy na rozmiar `ordering_order` na serwerze demo; jeśli nie, to decyzja przed
  wdrożeniem (zmiana limitu albo zbudowanie indeksu osobno). Przerwany Job dzięki punktowi 2 da się bezpiecznie
  ponowić.
- W opisie PR albo specyfikacji funkcji (`docs/features/<funkcja>/spec.md`) zapisz, po co jest indeks, że budowa jest
  bez blokady zapisów i czego wymaga wdrożenie. Wdrożenie i operacje na serwerze tylko po zgodzie właściciela.
- Czasu budowy nie mierz na hoście obciążonym innymi stosami; taki wynik jest tylko porównawczy.

## Otwarte decyzje

1. Czy potrzebny jest nowy indeks, skoro `ordering_order_status_placed_at_id_idx` już istnieje – zależy od zapytania
   (podaj je, wtedy `EXPLAIN` rozstrzygnie).
2. Jeśli tak: jaki dokładnie (częściowy dla statusu, inna kolejność kolumn, `INCLUDE`) i czy po nim któryś istniejący
   indeks staje się zbędny (usunięcie też przez `DROP INDEX CONCURRENTLY` w osobnej migracji nietransakcyjnej).
3. Czy limit czasu Joba `migrate` wystarcza na rozmiar tabeli na serwerze.
