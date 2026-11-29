## Najpierw: taki indeks już jest

`ordering_order` ma indeks `ordering_order_status_placed_at_id_idx` na `(status, placed_at DESC, id DESC)`. Dodała go
`migrations/Version20261107150000AddBackofficeOrderListIndexes.php`, a mapowanie ma go w
`OrderRecord` (`#[ORM\Index(name: 'ordering_order_status_placed_at_id_idx', columns: ['status', 'placed_at', 'id'])]`).
Korzystają z niego lista zamówień panelu (testy planu w `DbalBackofficeOrderReaderPlanTest`: „newest/oldest first of
a status”) i `DbalOverdueOrderIds` (`DbalOverdueOrderIdsTest`). Pilnuje go też `OrderingSchemaTest`.

Indeks na `(status, placed_at)` byłby więc jego duplikatem. Każdy zapis zamówienia płaciłby za dwa indeksy, a zapytania
nie zyskałyby nic: przedrostek `(status, placed_at)` obecnego indeksu obsługuje filtr po statusie z zakresem albo
sortem po dacie, w obu kierunkach. Zanim cokolwiek dodasz, sprawdź `EXPLAIN` zapytania, które ma przyspieszyć. Jeśli
plan nie używa tego indeksu, przyczyną jest najpewniej zapytanie albo statystyki, a nie brakujący indeks.

Nowej migracji potrzebujesz tylko wtedy, gdy chodzi o inny indeks, np. częściowy (`WHERE status = 'new'`), z inną
kolejnością kolumn albo z kolumną dołączoną. To jest decyzja do podjęcia: jakie zapytanie, jaki indeks. Poniżej jest
sposób jej wykonania.

## Migracja (wzorzec projektu)

Na etapie demo przestój jest dopuszczalny, a `CONCURRENTLY` nie jest obowiązkowe (`apps/api/CLAUDE.md`,
„Infrastruktura”). Ty jednak wymagasz, żeby sklep działał w trakcie migracji, a `ordering_order` jest jedną z dużych
tabel wymienionych w tym punkcie, więc ten wzorzec pasuje. Wzory w repo to
`Version20261115160100IndexOrderPaidAt` (zamówienia, jeden indeks) i `Version20261115120100IndexStockLevels`.

Zasady:

1. **Nowa, osobna migracja** z nazwą o znaczniku czasu późniejszym niż ostatnia (dziś jest nią
   `Version20261129090000…`). Nie edytujesz istniejących migracji. W tej migracji jest tylko indeks. Inne zmiany
   schematu idą w zwykłej, transakcyjnej migracji obok.
2. **`isTransactional(): false`**, bo `CREATE INDEX CONCURRENTLY` nie działa w bloku transakcji.
3. **Odporność na ponowienie Joba `migrate`.** Nieudane albo przerwane `CREATE INDEX CONCURRENTLY` zostawia indeks
   `INVALID` o tej nazwie, a samo `IF NOT EXISTS` zatrzymałoby go na zawsze. Dlatego `up()` sprawdza
   `pg_index.indisvalid` i tylko dla indeksu `INVALID` dodaje `DROP INDEX CONCURRENTLY IF EXISTS`, a potem zawsze
   `CREATE INDEX CONCURRENTLY IF NOT EXISTS`. Poprawny indeks zostaje bez zmian.
4. **Bez `lock_timeout` w migracji.** Middleware `Shared\Infrastructure\Persistence\Timeout` rozpoznaje `CONCURRENTLY`
   po tekście SQL i nie nakłada na tę instrukcję limitu blokady. Instrukcja czeka na starsze transakcje i nikogo nie
   blokuje, a z limitem kończyłaby się indeksem `INVALID` przy każdym ponowieniu. Wystarczy, że SQL trafi dosłownie do
   `addSql('CREATE INDEX CONCURRENTLY …')`. Niczego nie ustawiasz ręcznie.
5. **`down()`** wykonuje `DROP INDEX CONCURRENTLY IF EXISTS`.

Szkic (nazwa i kolumny są przykładowe, np. indeks częściowy nowych zamówień):

```php
final class Version20261130100000IndexNewOrdersPlacedAt extends AbstractMigration
{
    private const string NAME = 'ordering_order_new_placed_at_id_idx';

    public function getDescription(): string
    {
        return 'Partial index by placed_at of the new orders of ordering_order, built concurrently.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (true === $this->connection->fetchOne(
            'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
            [self::NAME],
        )) {
            $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);
        }
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::NAME." ON ordering_order (placed_at, id) WHERE status = 'new'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);
    }
}
```

**Mapowanie równe schematowi:** dopisz `#[ORM\Index]` w
`src/Ordering/Infrastructure/Persistence/Doctrine/Record/OrderRecord.php`. Indeks częściowy ma `options: ['where' => …]`
w postaci, w jakiej zwraca go PostgreSQL, np. `"((status)::text = 'new'::text)"` (tak samo jak
`ordering_order_customer_placed_at_id_idx`). Indeks na wyrażeniu nie trafia do mapowania, bo narzędzia schematu go
pomijają.

## Testy

TDD: testy piszesz przed migracją. Bez niej nie przechodzą, bo nie ma pliku albo indeksu. Oba uruchomienia (RED
i GREEN) idą do raportu.

1. **Test migracji: nowy przypadek w `tests/Integration/Shared/Persistence/ConcurrentIndexMigrationsTest.php`.** Ten
   test już obejmuje migracje indeksów `ordering_order` (`IndexOrderTotals`, `IndexOrderSearch`, `IndexOrderPaidAt`).
   Dopisujesz stałą z nazwą klasy i `yield` w `migrations()`: migracja, tabela, kolumny i predykat budowy, końcówka
   `indexdef` (np. `"USING btree (placed_at, id) WHERE ((status)::text = 'new'::text)"`). Test uruchamia prawdziwą
   migrację na własnym połączeniu, poza transakcją DAMA (`IndependentConnections`), i sprawdza:
   - że migracja jest nietransakcyjna;
   - że po nieudanej budowie zostawia indeks `INVALID`, który ponowienie usuwa i buduje na nowo. Indeks `INVALID`
     test robi tak, jak zostawia go zatrzymany Job: inna transakcja trzyma blokadę zapisu, a budowa kończy się na
     limicie blokady;
   - że poprawnego indeksu nie przebudowuje (ten sam `oid`);
   - że po teście schemat `shop_test` wraca do stanu po migracjach (hook `#[After]`).

   Osobna klasa jak `StockLevelIndexMigrationTest` jest potrzebna tylko wtedy, gdy przypadek nie mieści się w tym
   data providerze.
2. **Test schematu:** dopisz indeks i jego `indexdef` do `OrderingSchemaTest`, żeby mapowanie i migracja się zgadzały.
   Sprawdź też, że diff migracji (`make -C apps/api migration`) jest pusty.
3. **Test planu,** jeśli indeks obsługuje listę panelu albo nowy klucz sortu: przypadek w
   `DbalBackofficeOrderReaderPlanTest` na `RecordingConnection` (`tests/Support`), z wyłączonymi `enable_seqscan`
   i `enable_sort`. Plan pierwszej strony ma używać nowego indeksu bez węzła `Sort`. Dla innego zapytania (np. jak
   w `DbalOverdueOrderIdsTest`) asercja, że plan nazywa ten indeks i nie ma `Seq Scan`.
4. `ConcurrentDdlTest` (rozpoznawanie `CONCURRENTLY` przez middleware) zostaje bez zmian, o ile SQL ma zwykłą postać
   `CREATE INDEX CONCURRENTLY …`.

Na koniec `make -C apps/api check` i `make -C apps/api test`. Według prośby niczego nie uruchamiałem.

## Otwarte decyzje

- **Czy nowy indeks jest w ogóle potrzebny** wobec `ordering_order_status_placed_at_id_idx`. Proponuję sprawdzić
  `EXPLAIN` docelowego zapytania. Jeśli plan używa obecnego indeksu, nie dodajemy nic.
- Jeśli potrzebny jest inny indeks: który wariant (częściowy, inna kolejność, `INCLUDE`) i czy któryś istniejący
  indeks ma potem zniknąć. Usunięcie indeksu na dużej tabeli też idzie przez `DROP INDEX CONCURRENTLY` w migracji
  nietransakcyjnej.
- Czas budowy na danych serwera demo (`ordering_order` ma tam miliony wierszy) nie był mierzony. `CONCURRENTLY`
  nie blokuje zapisów, ale skanuje tabelę dwa razy, a Job `migrate` musi się zmieścić w swoim limicie. Pomiar na
  serwerze wymaga zgody właściciela.
