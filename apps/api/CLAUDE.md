# CLAUDE.md – apps/api

Symfony 8, PHP 8.5, Doctrine ORM, PostgreSQL. DDD + hexagonal.
Zasady wspólne dla całego repo są w głównym `CLAUDE.md`, opis domeny w `docs/vision.md`. Działanie funkcji (endpointy,
pola, przebiegi, komendy) opisują specyfikacje w `docs/features/<funkcja>/spec.md` i kod.

## Komendy

Uruchamiaj z katalogu głównego przez `make -C apps/api <cel>`:
- `check` – PHPStan, Deptrac, PHP CS Fixer i `audit`
- `audit` – `composer audit --locked --no-dev --abandoned=report`: każde ogłoszenie bezpieczeństwa dla pakietu
  produkcyjnego z `composer.lock` kończy cel błędem (ogłoszenia nie mają wagi), pakiety porzucone są tylko wypisywane;
  błąd narzędzia i brak sieci to też błąd. Wyjątek to wyłącznie wpis `config.audit.ignore` w `composer.json`
  z identyfikatorem ogłoszenia i powodem; zwykle zależność się aktualizuje (`composer update <pakiet>`)
- `test` – wszystkie testy, `test-unit` – tylko jednostkowe (bez Postgresa, Elasticsearch i RabbitMQ); dodatkowe
  argumenty PHPUnit w `PHPUNIT_ARGS`, np. `make -C apps/api test-unit PHPUNIT_ARGS='--filter CartTest'`.
  Standardowe CI uruchamia suity `unit`, `integration` i `functional` z `phpunit.dist.xml` po nazwie, w osobnych
  częściach `checks`: nowa suita wymaga też nowej części w macierzy `checks-part` w `ci.yml`, inaczej CI jej nie uruchomi.
  Suity `demo-data` i `demo-data-orders` (generator) biegną w `.github/workflows/demo-data.yml` tylko na żądanie
  (`gh workflow run demo-data.yml --ref <gałąź>`), nie przed wdrożeniem; standardowe CI uruchamia z nich
  tylko grupę `demo-data-smoke` (`make -C apps/api test-demo-smoke`), więc nowy test generatora, który ma łapać błąd
  już w PR, dostaje tę grupę, a nowa suita generatora wymaga zmiany w `demo-data.yml`
- `init` – migracje bazy deweloperskiej i `catalog:search-index:setup` (aliasy `products` i `products-published` oraz
  indeks, jeśli ich nie ma); idempotentny, wywołuje go `make up` po starcie usług
- Długie polecenia konsoli na dużych danych w dev (np. `catalog:reindex` na `medium`) uruchamiaj z `--no-debug`:
  kolektory debugowania (`DebugDataHolder` Doctrine, Stopwatch) i profiler (kolektor serializera, w `dev` tylko z debugowaniem) trzymają każde zapytanie i wiadomość, więc pamięć
  rośnie z liczbą produktów (pomiar: `docs/reports/perf-2b-medium-2026-11-27.md`, sekcja 8); w `prod` jej nie ma
- `init-test` – migracje bazy `shop_test` i indeks testowy `test_products` tworzony od nowa
  (`catalog:search-index:setup --recreate`); wywołuje go `test` przed testami
- `migrate`, `migration` – uruchomienie i wygenerowanie migracji
- `openapi` – eksport specyfikacji do `openapi.json` (sklep: endpointy publiczne i klienta)
  oraz `openapi-admin.json` (panel: `/api/v1/admin`). Nieudany eksport nie zmienia plików. CI sprawdza, że commitowane
  pliki są aktualne
- Komendy konsoli bez celu make: `make -C apps/api shell` albo `docker compose exec api bin/console`.

Dane demo:
- `make seed` (główny `Makefile`) uruchamia `bin/seed-demo`: seedy `*:seed-demo` wszystkich modułów, potem
  `catalog:reindex`, `storefront:cache:purge-all` i `app:backfill --force`. Błąd dowolnego kroku przerywa skrypt
  z niezerowym kodem. Każda komenda `*:seed-demo` w `prod` wymaga `--force-reset` (`bin/seed-demo` przekazuje go seedom, gdy sam go
  dostanie; nie dodaje go sam). Seed sprawdza pliki `fixtures/*.yaml` przed resetem: błąd w pliku kończy seed bez zmian w danych.
  Kolejność i zawartość seedów: `bin/seed-demo` i specyfikacje modułów.
- Testy E2E nie realizują ani nie zmieniają kodów rabatowych demo (`fixtures/discount-codes.yaml`), tworzą własne przez
  API panelu; lista kodów demo nie może być pusta (`admin-design.spec.ts` otwiera formularz pierwszego kodu z listy).
  Promocje demo (`fixtures/promotions.yaml`) omijają produkty E2E i kategorię Bieganie > Buty biegowe (pilnuje tego
  `RealDemoPromotionsTest`, lista wykluczeń w teście, razem z produktem `promotions.spec.ts`).
- `make seed-scale` (`PROFILE`, `ANCHOR`, `PROCESSES`, `DEMO_PHOTOS_ENV_FILE`; `bin/generate-demo`) i
  `make upload-demo-photos DIR=apps/api/var/demo-photos` (`bin/upload-demo-photos`, na hoście): generator danych demo
  i wysyłka puli zdjęć, opis w `docs/features/demo-data/spec.md`. Weryfikacja (`demo-data:verify`) jest osobnym krokiem po generatorze, nie jego końcem. Po `make seed-scale` `make seed` przywraca dane E2E.
  Katalog zdjęć do wysyłki (i `--manifest=`) musi leżeć w `apps/api`, bo kontener `api` widzi tylko ten katalog
  (`apps/api/var/` jest ignorowany przez git).
  W `prod` `bin/generate-demo` bez `--force-reset` odmawia, bo zaczyna od `bin/seed-demo`.
- Poświadczenia puli zdjęć (`DEMO_PHOTOS_*`) nie należą do repo (`.env` ma je puste): `make seed-scale`
  i `bin/upload-demo-photos` czytają je jako dane (bez `source` i `eval`) z pliku użytkownika poza repo i przekazuje kontenerowi samą nazwą (`docker compose exec -e NAME`,
  `docker run -e NAME`), więc wartość nie trafia do linii komendy, wyjścia make ani `make -n`. Komunikaty błędów
  podają nazwy zmiennych, nigdy wartości, i nie powtarzają komunikatu wyjątku klienta S3 (zawiera adres i bucket),
  tylko nazwę klasy wyjątku. Generator dostaje tylko token odczytu, wysyłka tylko token zapisu. Obraz `rclone` jest
  wyłącznie przypięty `@sha256:` (`images.rclone` w `infra/k8s/charts/shop/values.yaml`).

Narzędzia uruchamiane świadomie (nie wywołuje ich `make init`, `make up` ani `make seed`): `pricing:reconcile-tax
[--apply]` (np. po zmianie stawki w `PolishVatRates`; `docs/features/pricing/spec.md`) i `cart:purge-expired`
(ręcznie albo z crona, w MVP bez harmonogramu; `docs/features/cart/spec.md`). `storefront:cache:purge-all` unieważnia
cały katalog w Varnishu i w sklepie. `ordering:read-models:rebuild` i `inventory:stock-records:sync` są krokami
`app:backfill` (niżej).

`app:backfill [--force]` (`Shared_UI`; w klastrze Job `backfill` po rolloucie `api` i workerów, lokalnie koniec
`bin/seed-demo`) wypełnia dane, dla których migracje dodały tylko schemat (wzorzec nieobowiązkowy na etapie demo:
„Infrastruktura”, punkt o migracjach) (`docs/features/admin-features/spec.md`,
„Wdrożenie: schemat w migracjach, wypełnienie po rolloucie”). Nowy krok implementuje `Shared\Infrastructure\Backfill\BackfillStep` w warstwie Infrastructure modułu
(rejestracja i kolejność: skill `persistence`), jest idempotentny, działa
partiami w osobnych transakcjach i jest poprawny przy ruchu. Ukończony krok nie uruchomi się drugi raz bez `--force`,
więc nowy model odczytu dostaje własny krok, a nie zmianę istniejącego.

Komenda konsoli nie połyka `\Throwable`: po komunikacie dla operatora przekazuje wyjątek dalej (`throw new
\RuntimeException(…, $kodWyjścia, $e)`) z kodem wyjścia z dokumentacji komendy, bo konsola bierze kod z `getCode()`.
Dzięki temu błąd jest w logu konsoli i w Sentry (listener konsoli zgłasza tylko wyjątki nieobsłużone). Test ścieżki błędu
używa `ApplicationTester` (`setAutoExit(false)`), bo `CommandTester` wyjątku nie łapie.

## Architektura

- Kod jest podzielony na bounded contexty: `src/<Context>/{Domain,Application,Infrastructure,UI}`.
- Domain nie zależy od Symfony, Doctrine ani żadnego frameworka. Tylko czysty PHP.
- Domena nie jest mapowana przez Doctrine. Persystencja przez rekordy w `<Context>/Infrastructure/Persistence/Doctrine`
  mapowane atrybutami, z relacjami między rekordami. Repozytoria mapują agregat ↔ rekord, a agregat odtwarzają
  przez `reconstitute()`, które nie zapisuje zdarzeń.
- Warstwa Application: handlery komend i zapytań na szynach Symfony Messenger, porty jako interfejsy. Handler, który
  tylko czyta i mapuje wiersze, jest bez portu w `<Context>/Infrastructure` z testem integracyjnym.
- UI: kontrolery HTTP i komendy konsoli. Tylko tłumaczą wejście na komendę/zapytanie i wynik na odpowiedź.
- Context nigdy nie importuje Domain innego contextu. Używaj zdarzeń domenowych albo portu w warstwie aplikacji.
- Brak wspólnych value objectów między contextami. Każdy context ma własne (np. `Price` w Pricing i `Amount` w Payment).
  Wspólna jest tylko higiena tekstu, która nie jest pojęciem żadnego contextu: reguła tekstów wpisywanych przez ludzi
  (znaki niedozwolone, przycinanie brzegów, tekst pusty, długość) jest wyłącznie w `App\Shared\Domain\Text`. Value
  objecty i klasy żądań tekstów pod tą regułą wołają `Text` zamiast własnych wzorców, a same value objecty zostają
  własne dla contextu (limity, komunikaty). Pola z listy „Pola tekstowe poza regułą”
  (`docs/features/api-input-contract/spec.md`) mają własne reguły w swoich value objectach. Tekst kursora list
  koduje i odczytuje wyłącznie `App\Shared\Domain\CursorText`. Kody nadawane przez sprzedawcę (SKU, kod produktu) normalizuje i sprawdza
  wyłącznie `App\Shared\Domain\CodeText`: Catalog w swoich value objectach, a import CSV innego modułu (ceny, stany)
  porównuje klucze pliku tą samą regułą (`docs/features/csv-transfer/spec.md`, I6, I12).
- Odczyt z bazy nie waliduje tekstów pod regułą `Text`: repozytoria i handlery odczytu odtwarzają je z wiersza
  nazwanym konstruktorem bez walidacji i bez przycinania (`stored()`), więc wiersz zapisany przed ostrzejszą
  regułą daje się odczytać i przetworzyć. Regułę stosuje zapis przez domenę (żądanie, seedy). Generator danych demo
  zapisuje tabele przez COPY, a nie przez agregaty, więc każdy tekst pod regułą, który zapisuje, musi być w postaci,
  którą reguła zachowuje; pilnują tego testy kontraktu (`GeneratedText`).
  `reconstitute()` zostaje nazwą odtworzenia agregatu, nie value objectu: po niej `DemoDataBoundaryTest` rozpoznaje
  agregaty.
- Deptrac pilnuje tych granic. Jeśli Deptrac zgłasza błąd, popraw projekt, nie edytuj `deptrac.yaml`.

### Pułapki Doctrine (powód wyjątków niżej)

- Rollback do savepointu przy zagnieżdżonym dispatchu nie czyści `UnitOfWork`, więc `flush` wywołującego zapisałby
  wycofane zmiany.
- Błąd bazy (także naruszenie unikalności) zamyka wspólny `EntityManager`, więc po nim transakcja nie może pisać dalej.
  Naruszenie, które kończy operację błędem domeny, można złapać po `flush` i przetłumaczyć (np.
  `PriceModifiedConcurrently`, `IdempotencyKeyReused`). Gdy po założeniu wiersza transakcja ma działać dalej (blokada,
  zapis), wiersz zakłada `INSERT … ON CONFLICT DO NOTHING` jako jawny wyjątek z listy niżej.
- `flush` wstawia nowe wiersze przed `UPDATE` z wersją: wiersze podrzędne, które zależą od wygranej wersji (np.
  historia statusów zamówienia), dopisuj osobnym `flush` po zapisie wersjonowanym, inaczej przegrany wyścig kończy się
  naruszeniem klucza zamiast konfliktem wersji.
- `find()` z `PESSIMISTIC_WRITE` na encji już obecnej w identity map nie odświeża jej stanu (ryzyko decyzji na starych
  danych, np. sprzedaży ponad stan): rekord odczytany pod blokadą odświeżaj (`refresh()`), a odczyt, który ma widzieć
  zmiany zatwierdzone w międzyczasie, czyta rekord z odświeżeniem.
- Kaskada `refresh` Doctrine czyta (i blokuje) dzieci przed rodzicem: odświeżaj rodzica pod blokadą, dopiero potem
  dzieci, żeby kolejność blokad była taka jak w innych transakcjach.

### Jawne wyjątki od persystencji przez rekordy ORM

Każdy wyjątek jest opisany w specyfikacji funkcji; nowy wyjątek dopisz tutaj z powodem.
- Blokada doradcza transakcji przez DBAL (`pg_advisory_xact_lock`, `pg_try_advisory_xact_lock`) do szeregowania jest dozwolonym wyjątkiem od persystencji przez rekordy ORM w każdym module; liczenie i zapis idą przez repozytorium.
- Inventory: stan, rezerwacje, historię i rekordy stanów wariantów z produktem zapisuje i czyta przez DBAL na
  połączeniu Doctrine, w transakcji `command.bus` (jawne `SELECT … FOR UPDATE`, `INSERT … ON CONFLICT DO NOTHING`,
  `UPDATE` z wersją). Rekordy Doctrine Inventory są tylko definicją schematu dla `doctrine:schema` i migracji,
  repozytoria ich nie używają. Powody: trzy pierwsze pułapki wyżej, a `ON CONFLICT` i tak wymaga SQL
  (`docs/features/inventory/spec.md`).
- Cart: zapisuje przez rekordy, ale każda komenda zaczyna od blokady wiersza koszyka przez ORM (`PESSIMISTIC_WRITE`,
  rekord z identity map odświeżany pod blokadą, linie po nim). Koszyk klienta zakłada `INSERT … ON CONFLICT DO NOTHING`
  przed blokadą. `PurgeExpiredCarts` usuwa partię jednym `DELETE` przez DBAL z `FOR UPDATE SKIP LOCKED`. Dwie blokady
  naraz bierze tylko scalenie (`MergeGuestCart`), zawsze w kolejności: koszyk gościa, potem koszyk klienta. Odczyty
  przez DBAL, bez blokady i bez transakcji (`docs/features/cart/spec.md`, „Blokady i jawne wyjątki od zasad”).
- Pricing, promocje: DBAL tylko do blokady doradczej transakcji (`pg_advisory_xact_lock`; `PlanPromotion`,
  `RevisePromotion`, `DeletePromotion` na wyłączność, `SetVariantPrice` współdzielona) i dwóch zapytań między
  promocjami. Handler czyta zegar dopiero po blokadzie (`docs/features/pricing/spec.md`, „Promocje”).
- Pricing, użycie kodu rabatowego: `RedeemDiscountCode` (wyłącznie zagnieżdżona w `PlaceOrder`) zapisuje przez rekord,
  nie przez DBAL, bo handler złożenia nigdy nie łapie jej wyjątku, więc odrzucenie wycofuje całą transakcję. Rekord kodu
  jest zawsze czytany od nowa, kod z limitem jeszcze raz pod blokadą `FOR NO KEY UPDATE` (nie `FOR UPDATE`: klucz obcy
  użycia bierze `FOR KEY SHARE` na wierszu kodu, z którym `FOR UPDATE` by się wykluczało). Decyzje A3, D7
  w `docs/features/discount-codes/spec.md`.
- Catalog, drzewo kategorii: komendy drzewa zaczynają od blokady doradczej transakcji (`PostgresCategoryTreeLock`),
  dopiero potem czytają całe drzewo. Odczyt całego drzewa (`CategoryRepository::all`, także w każdym listingu sklepu)
  to jeden `SELECT` przez DBAL bez rekordów, po którym rekordy z identity map są odświeżane. Jedyny zapis DBAL: zmiana zmaterializowanej `path`
  poddrzewa jednym `UPDATE … WHERE path LIKE :old || '%'`, po którym rekordy poddrzewa z identity map są odświeżane,
  żeby `flush` nie zapisał starych ścieżek. `DeleteCategory` blokuje wiersz kategorii (`FOR UPDATE`) przed liczeniem
  produktów, a zapis produktu bierze `FOR KEY SHARE` na wierszach swoich kategorii przed zapisem
  (`CategoryRepository::lockForAssignment`), więc nigdy nie kończy się 500 z klucza obcego
  (`docs/features/admin-features/spec.md`, sekcja 4, P9, P10).
- Catalog, przebiegi przebudowy indeksu (`catalog_search_rebuild_run`, `catalog_search_rebuild_batch`): zapis i odczyt przez
  DBAL (`DbalSearchRebuildRuns`, rekordy tylko definiują schemat). Każde przejście statusu to `UPDATE … WHERE status IN
  (:widziane)`, rozliczenie paczki `UPDATE` przebiegu i warunkowy `UPDATE` wiersza paczki zarejestrowanego przez producenta w jednej transakcji, a wiadomość
  finalizacji idzie w tej transakcji, więc współbieżne handlery nie przełączą aliasu dwa razy ani nie nadpiszą statusu
  końcowego (`docs/features/async-indexing/spec.md`; przebieg przebudowy: skill `search`).
- Backoffice, zadania eksportu CSV (`backoffice_export`, `backoffice_transfer_audit`, `DbalExportJobs`): zapis i odczyt
  przez DBAL bez rekordów. Partia (`ExportBatch` na `indexing.bus`, bez transakcji, bo czyta stronami Elasticsearch
  i wysyła części do Garage) zajmuje zadanie krótką transakcją z `SELECT … FOR UPDATE` i lease (`claim_token`,
  `claimed_until`), a każdy dalszy zapis to `UPDATE … WHERE claim_token = :token`, więc kopia partii po wygaśnięciu
  lease niczego nie nadpisze; limit aktywnych zadań pracownika szereguje blokada doradcza transakcji
  (`docs/features/csv-transfer/spec.md`, E7).
- Backoffice, zadania importu CSV (`backoffice_import`, `backoffice_import_key`, `backoffice_import_error`,
  `DbalImportJobs`, rekordy tylko definiują schemat): ten sam lease co eksport. Partia wykonania blokuje wiersz zadania
  na czas jednej jednostki (`SELECT … FOR UPDATE` i sprawdzenie `claim_token` oraz `row_number`), a przesunięcie
  zapisuje w tej samej transakcji co skutek jednostki, więc stara kopia partii nie zastosuje jednostki drugi raz. Klucze pliku zapisuje `INSERT … ON CONFLICT DO UPDATE … RETURNING`, a błędy
  `INSERT … ON CONFLICT DO UPDATE` dopisujące drugą przyczynę komórki tylko raz, więc ponowiona partia walidacji nie liczy
  wiersza dwa razy
  (`docs/features/csv-transfer/spec.md`, I11, I12).
- Ordering, sprzedaż godzinowa (`ordering_sales_hour`) i klienci panelu (`ordering_customer`): zapis i odczyt przez DBAL
  (rekordy tylko definiują schemat). Dopisanie przyrostowe to jeden `INSERT … ON CONFLICT … DO UPDATE` w transakcji
  `MarkOrderPaid` albo `PlaceOrder`, więc wycofana transakcja wycofuje też licznik. Godzinę i kubełek liczą wyłącznie
  wyrażenia `SalesSql`, wspólne dla zapisu i przebudowy. Przebudowa zakłada brakujące wiersze, blokuje je
  (`FOR UPDATE`) i dopiero potem liczy, więc żadne zamówienie nie ginie ani nie liczy się dwa razy (testy
  `SalesRebuildConcurrencyTest`, `CustomerSummariesConcurrencyTest`). Decyzje A2, A4 w
  `docs/features/admin-features/spec.md`.
- Ordering, limit nieopłaconych zamówień: `PostgresUnpaidOrderLock` (`pg_advisory_xact_lock(int, int)`, pierwszy klucz
  `0x4F41` dla adresu i `0x4F49` dla tożsamości, drugi `crc32` klucza) szereguje złożenia jednego adresu i jednej
  tożsamości; roszczenia (`ordering_unpaid_order_claim`) liczy i zapisuje rekord przez `DoctrineUnpaidOrderClaims`
  (`docs/features/abuse-limits/spec.md`, D7, D8).
- Ordering, notatki wewnętrzne zamówień: `DoctrineOrderNotes` (`pg_advisory_xact_lock(int, int)`, pierwszy klucz `0x4F4E`,
  drugi `crc32` id zamówienia) szereguje dopisania notatek jednego zamówienia bez blokady jego wiersza; notatki liczy
  i zapisuje rekord (`docs/features/admin-tools/spec.md`, N4).
- Ordering, retencja danych osobowych (`DbalOrderPersonalData`): partia to jedno polecenie DBAL (CTE z `FOR UPDATE SKIP
  LOCKED` na zamówieniach, `UPDATE` zamówień z podniesieniem wersji i `UPDATE` kopii w `ordering_customer`), bez
  wczytywania agregatów: masowa zmiana pól, których domena po złożeniu nie zmienia; podniesiona wersja daje konflikt
  zapisowi zamówienia przeczytanego wcześniej (`docs/features/privacy/spec.md`).
- Payment, rozpoczęcie płatności: `PostgresPaymentStartLock` (`pg_try_advisory_xact_lock(int, int)`, pierwszy klucz
  `0x5041`, drugi `crc32` id zamówienia) bez czekania; zajęta blokada to 409 `PaymentInProgress`
  (`docs/features/abuse-limits/spec.md`, D9).
- Payment: obsłużone zdarzenie webhooka (`payment_webhook_event`) przez DBAL `INSERT … ON CONFLICT DO NOTHING`:
  powtórzenie nie jest naruszeniem unikalności, a wiersz wycofanej transakcji nie zostaje w identity map jako
  „już obsłużony” (`docs/features/payment/spec.md`).
- Ordering, znaczniki wysłanych e-maili (`ordering_order_notification`, `DbalOrderNotifications`): poza agregatem
  `Order`, więc wysłanie e-maila nie zmienia zamówienia ani jego wersji; zajęcie wysyłki to jeden warunkowy
  `INSERT … ON CONFLICT … DO UPDATE … RETURNING` z lease (`docs/features/order-management/spec.md`, „Znaczniki wysyłki
  poza agregatem”).
- Ordering, numer zamówienia: `nextval('ordering_order_number_seq')` przez DBAL; sekwencja nie jest częścią transakcji
  (wycofane złożenie zostawia lukę). Schemat Doctrine dostaje sekwencję od listenera `OrderNumberSequenceSchema`, więc
  diff migracji jej nie usuwa.
- `DemoData` zapisuje tabele przez `COPY FROM STDIN` i SQL (`CopyWriter`, w transakcji wywołującego, do tabel
  z indeksami z migracji, bez zmiany schematu), a konta w Keycloak (wyłączone i bez poświadczeń; osobne polecenie `demo-data:accounts`, poza `bin/generate-demo`) przez REST administratora (`partialImport`), nie przez
  realmy z repo ani Job `keycloak-config`, i zmienia tylko konta grupy `demo-data-generated`. Nie publikuje zdarzeń
  ani nie planuje wiadomości, więc nie obowiązuje go zasada „zdarzenie w tej samej transakcji co agregat”; indeks
  i cache sklepu odświeża koniec `bin/generate-demo`. Dotyczy tylko danych demo (`docs/features/demo-data/spec.md`).

Wykonanie migracji na dużych tabelach, mapowanie indeksów i testy planów zapytań: skill `persistence`; wczytaj przed
zmianą migracji, indeksu albo zapytania listy.

### Transakcje między contextami

- Ordering składa zamówienie (`PlaceOrder`) w jednej transakcji `command.bus`: komendy Cart, Pricing i Inventory idą
  przez porty Ordering jako zagnieżdżony dispatch na tym samym połączeniu (savepoint), a wycena i nazwy przez
  `query.bus` (`docs/features/checkout/spec.md`, „Zasady transakcji”). Zasady:
  - handler nigdy nie łapie wyjątku zagnieżdżonej komendy, żeby pisać dalej: każdy błąd wycofuje całą transakcję
    (koszyk, użycie kodu, rezerwację, zamówienie, outbox). Adaptery tłumaczą tylko niedobór Inventory
    i odrzucenie kodu Pricing na wyjątki Ordering i rzucają je dalej, inne wyjątki przekazują bez zmian;
  - zamówienie zapisuje się na końcu (po rezerwacji), więc `flush` komend zagnieżdżonych nie zapisuje niczego
    z Ordering;
  - kolejność blokad: wiersz koszyka, blokada doradcza adresu, blokada doradcza tożsamości (limit nieopłaconych
    zamówień), potem wiersz kodu rabatowego (tylko kod z limitem), potem wiersze stanów (rosnąco po `variant_id`).
    Blokady adresu i tożsamości bierze tylko złożenie, zawsze w tej kolejności i pod nimi liczy roszczenia. Inne komendy Cart blokują tylko koszyki, Inventory tylko stany i rezerwacje, zmiana kodu
    tylko wiersz kodu, a zwolnienie użycia nie blokuje kodu, więc nie ma cyklu;
  - odcisk żądania złożenia się nie zmienia dla żądań, które już istnieją: nowe pole dopisuje się do odcisku tylko
    wtedy, gdy jest w żądaniu.
- Komendy pracownika na zamówieniu i `ExpireUnpaidOrder` blokują najpierw wiersz zamówienia, potem rezerwację i stany
  (Inventory), więc równoległe zmiany idą po kolei i nie zakleszczają się. Webhook (`MarkOrderPaid`) nie dotyka
  Inventory i zostaje przy wersji (`docs/features/order-management/spec.md`, `docs/features/payment/spec.md`).
- Przejścia statusów zamówienia to metody agregatu `Order`, bez Symfony Workflow; tabela dozwolonych przejść
  pracownika jest tylko w `OrderStatus::allowedStaffTransitions()`.
- Payment (jedyny context zależny od Ordering) sięga do Ordering tylko przez swoje porty z adapterami na `query.bus`
  i `command.bus` i ma własne value objecty. Deptrac: tylko `Payment_Infrastructure → Ordering_Application`; Ordering
  ani żaden inny context nie zależy od Payment. Payment nie zna statusów panelu.
- Wywołania dostawcy płatności są w transakcji. Symulator działa w tej samej transakcji, więc rollback cofa też jego
  sesję; u dostawcy wołanego przez HTTP rollback cofa tylko stan lokalny, nie skutek u dostawcy.
  Nieodwracalne wywołanie (założenie albo anulowanie sesji, zwrot) następuje po wszystkich sprawdzeniach, które mogą
  odrzucić żądanie, pod tą samą blokadą, albo ma kompensację.

### Moduły poza contextami

- `PaymentSimulator` (`src/PaymentSimulator`, `docs/features/payment/spec.md`) udaje zewnętrznych dostawców płatności
  poza `/api/v1` (`/payment-simulator/...`, bez firewalla, poza dokumentami OpenAPI): płaski moduł z jedną warstwą
  Deptrac z dostępem tylko do `Native`, `Vendor` i `Shared_Infrastructure`; on nie zależy od żadnego contextu, a od
  niego zależą tylko adaptery demo Payment (`Payment_Infrastructure`). Te wołają go w procesie, nie przez HTTP: wywołanie
  HTTP do tego samego kontenera zajmowało drugi wątek FrankenPHP i blokowało API przy równoległych rozpoczęciach
  płatności. Sesję zakłada i anuluje `Sessions` w transakcji wywołującego. Webhooki symulator wysyła przez HTTP (`app.payment_http_client`), jak zewnętrzny dostawca.
- Sekrety webhooków symulatora generuje `infra/scripts/init-env.sh` do `.env.local` (test:
  `infra/scripts/test-init-env.sh`, `make init-env-test`, w CI).
- `DemoData` (`src/DemoData`, `docs/features/demo-data/spec.md`, P1 i P1a): płaski moduł z jedną warstwą Deptrac, która
  zależy tylko od `Native`, `Vendor`, `Shared_Infrastructure` i warstw Domain Catalog, Pricing i Ordering (reguły
  i value objecty wartości, które zapisuje); żaden context ani inny moduł nie zależy od `DemoData`, a on nie używa
  agregatu ani repozytorium (Deptrac i `DemoDataBoundaryTest`). Reguły spoza Domain, które generator powtarza, pilnują
  testy kontraktu (`CatalogStepsTest`).
- Determinizm `DemoData`: liczby pseudolosowe tylko ze strumieni `Prng` z ziarna (nigdy `mt_rand` ani zegar),
  identyfikatory z `DemoUuid`, czasy od `--anchor`. Tokeny dostępu i klucze idempotencji są losowe, nigdy z ziarna.
  Zmiana losowania osoby albo konta podbija `GENERATOR_VERSION`. Nowy krok generatora dopisuje swoje tabele do sum
  kontrolnych testów, a gdy dodaje zależność między tabelami, także kontroli `demo-data:verify`.
- Opcja profilu komend `demo-data:*` to `--demo-profile`, nie `--profile`: tę opcję rezerwuje konsola Symfony.
- Pula zdjęć demo ma własnego klienta HTTP (`app.demo_photos_http_client`, bez limitu całego żądania), bo wspólny
  `http_client` ma 5 s na całe żądanie, co przerwałoby pobranie archiwum. Ani klient HTTP, ani klient S3 puli nie ma
  loggera, bo adres żądania zawiera endpoint i bucket (`DemoPhotosStorageWiringTest`).

## Przepisy Fleksa

- Przepis `symfony/framework-bundle` tworzy `AGENTS.md`, a `symfony.lock` go wymienia. Plik jest w `.gitignore`
  (nie da się go zacommitować przez pomyłkę), a zasady dla agenta są w tym `CLAUDE.md`. Po `composer require`,
  `composer update` i `composer recipes:update` usuń odtworzony `AGENTS.md` i przejrzyj resztę zmian przepisów.

## Reguły modelu

- Pieniądze zawsze jako liczba całkowita w groszach plus waluta, nigdy float. Zaokrąglanie VAT jawnie, w jednym miejscu.
- Agregaty edytowane równolegle (zamówienie, stan magazynowy, cena, produkt) mają optimistic locking (pole wersji):
  edycja z widoku sprawdza wersję, na której się opiera. Wyjątek: atomowe operacje na stanie magazynowym (przyjęcie,
  rezerwacja, zwolnienie, zatwierdzenie) nie sprawdzają wersji z widoku, tylko blokują wiersze (`SELECT … FOR UPDATE`
  w `StockItemRepository::lockMany`, w kolejności rosnącego `variant_id`; przyjęcie i korekta wariantu bez stanu
  zakładają wiersz przez `lockOrCreate`, `INSERT … ON CONFLICT DO NOTHING` przed blokadą) i czytają stan od nowa po
  uzyskaniu blokady; zapis i tak podnosi wersję. Korekta z panelu blokuje wiersz i dodatkowo sprawdza wersję z widoku.
  Komendy pracownika na zamówieniu blokują wiersz i porównują wersję z widoku z wersją odczytaną pod blokadą.
- Produkt (Catalog) zapisuje się wyłącznie komendami `command.bus`. Komendy z widoku porównują `expectedVersion`
  z wersją wczytanego produktu przed każdą regułą domeny, a repozytorium jeszcze raz z rekordem pod `#[ORM\Version]`.
  Reguły i ich błędy: `docs/features/catalog-admin/spec.md`.
- Catalog nie zależy od Inventory, Cart ani Pricing w żadnej warstwie: fakty stanu i oferty dają porty
  `Catalog_Application` (`VariantStockFacts`, `ProductOfferFacts`) z adapterami w `Inventory_Infrastructure`
  i `Cart_Infrastructure`. Reguła „możliwy do kupienia” i cena „od” są tylko w Cart.
- Szkic produktu jest ukryty we wszystkich odczytach sklepu w Catalog; Cart i Ordering nie znają statusu produktu.
  Które zapytania widzą szkice: `docs/features/catalog-admin/spec.md`.
- Koszyk nie ma optimistic locking ani wersji z widoku: zmiany szereguje blokada wiersza koszyka, dodanie zwiększa
  ilość, a zmiana ilości z nieaktualnej karty nadpisuje nowszą (ostatni zapis wygrywa).
- Płatność (Payment) nie ma pola wersji: istniejącą płatność zmieniają tylko operacje pod blokadą jej wiersza.
- Zdarzenia domenowe zapisywane w transactional outbox w tej samej transakcji co agregat, potem wysyłane do RabbitMQ.
  Kto je publikuje: handler komendy (`releaseEvents()` agregatu i `DomainEventPublisher` w `command.bus`), gdy jedyną
  drogą zapisu jest ta komenda. Gdy agregat ma wiele ścieżek zapisu, także poza `command.bus` (Pricing: panel, seed,
  `pricing:reconcile-tax`, przeliczenie po zmianie klasy; Inventory: panel, seed, port rezerwacji w zagnieżdżonym
  dispatchu), publikuje je `save` repozytorium w transakcji zapisu, więc żadna ścieżka go nie pominie, a odrzucony albo
  wycofany zapis nie zostawia zdarzenia.
- Zdarzenie, które ma subskrybować inny context, jest zdarzeniem integracyjnym: publicznym kontraktem modułu w jego
  warstwie Application, jak zapytania (Deptrac nie pozwala sięgać do Domain innego contextu). Handler komendy tłumaczy
  zdarzenia domenowe na kontrakty przed publikacją przez outbox (`IntegrationEvents::translate` w Catalog). Subskrybent
  czyta to, czego potrzebuje, zapytaniami modułu właściciela; zmiana pól kontraktu dotyka wszystkich subskrybentów.
- Subskrybent, który przelicza dane według stanu innego modułu (np. `RepriceOnTaxClassChange`), czyta ten stan
  zapytaniem, nigdy ze zdarzenia, więc zdarzenia w dowolnej kolejności i powtórzone kończą się stanem bieżącym.
- Odbiorcy zdarzeń muszą być idempotentni: to samo zdarzenie może przyjść więcej niż raz.
- Zamówienie przechowuje kopię cen, rabatów i adresu z chwili złożenia, nie referencje.
- Elasticsearch to tylko model odczytu. Nigdy nie podejmuj na jego podstawie decyzji biznesowych.

## API

Wzorce i klasy dziur bezpieczeństwa tego projektu: skill `security`; wczytaj przed zmianą uprawnień, trasy
publicznej, wejścia albo limitów.

- REST, JSON, wersjonowane pod `/api/v1`.
- Wejście przez DTO z Symfony Validator. Domena dodatkowo pilnuje swoich niezmienników. Złe parametry zapytania
  (`#[MapQueryString]`) to 400, zła treść żądania (`#[MapRequestPayload]`, tylko JSON, typy bez rzutowania) to 422;
  oba z listą `violations`.
- Domyślny język komunikatów walidatora to `pl` (`symfony/translation`, katalog frameworka `validators.pl.xlf`). Jeden
  wpis projektu w `apps/api/translations` nadpisuje błąd typu: tekst bez nazwy typu PHP. Własne polskie komunikaty nie
  mają wpisów w katalogu.
- Nowy parametr zapytania albo nagłówek żądania (`Idempotency-Key`) dostaje wiersz w tabeli testu kontraktu wejścia
  (`tests/Functional/Shared/InputContract`, pliki `*Cases.php` według modułu). Strażnik zamkniętej listy
  (`ClosedInputListTest`) przerywa test, gdy parametr zapytania albo `Idempotency-Key` opisany w OpenAPI nie ma wiersza
  albo trasa `/api/v1` nie jest opisana w `openapi.json` ani `openapi-admin.json`.
- Nowe pole tekstowe treści żądania (właściwość typu `string` bez `enum` i bez formatu `uuid`, `date-time`, `date`,
  `binary`; `email` też; także pole bez `type` oraz obiekt albo lista bez opisu składowych) albo parametr `q` dostaje
  wiersz w tabeli testu kontraktu tekstów (`TextRows`, pliki `*TextRows.php` według modułu
  w `tests/Functional/Shared/InputContract`) albo wpis z powodem na liście wyjątków
  strażnika (`TextFieldExceptions`; pola o zamkniętym alfabecie albo własnym formacie, treść webhooka weryfikowana
  podpisem dostawcy). Strażnik zamkniętej listy (`ClosedTextFieldListTest`) przerywa test, gdy opisane w OpenAPI pole
  tekstowe nie ma wiersza ani wpisu.
- Parametry, których błąd typu (`q[]=…`) ma dawać ten sam polski komunikat co zła wartość, są w DTO typu `mixed`
  i sprawdzane w callbackach (np. `sort` list panelu, `q` zamówień, klientów i kodów, `level`, `images`,
  `productId`).
- Treść żądań panelu, w których wszystkie klucze są wymagane, czyta `#[RequiredKeysBody]` (`Shared\UI\Http`,
  `RequiredKeysBodyResolver`) zamiast `#[MapRequestPayload]` z `REQUIRE_ALL_PROPERTIES`: argumentem kontrolera jest klasa
  żądania, a jej parametry konstruktora to klucze. Brak dowolnego klucza, także takiego, który dopuszcza `null`, to
  jedno naruszenie „To pole jest wymagane.” przy kluczu; klasa żądania wtedy nie powstaje. Każde pole klasy żądania ma
  `Assert\Sequentially`, żeby dawało najwyżej jedno polskie naruszenie. Treść jest czytana późno, po `#[IsGranted]`,
  więc 403 atrybutu poprzedza 400, 415 i 422 treści (`docs/features/api-input-contract/spec.md`, „Treść żądań z
  wymaganymi kluczami”). Wyjątek: kody rabatowe (`DiscountCodeBodyReader`), bo kontroler czyta tam treść sam, po
  sprawdzeniu 404, i metody dostawy (`#[ExistingDeliveryMethod]`: `DeliveryMethodExistenceListener` między
  `#[IsGranted]` a odczytem treści daje 404 przed 400, 415 i 422, `docs/features/delivery/spec.md`, W1).
- Dokumentacja OpenAPI z kodu (NelmioApiDocBundle). Każdy endpoint ma opisane żądanie, odpowiedzi i błędy.
- Autoryzacja: JWT z Keycloak, walidowany w authenticatorze Symfony. Dwa firewalle:
  `/api/v1/admin/...` przyjmuje tylko tokeny z realmu `backoffice` (pracownicy, `Staff`),
  reszta API tylko z realmu `shop` (klienci, `Customer`). Sprawdzany jest wystawca tokena. Token konta demo
  na stosie lokalnym do ręcznych żądań: `e2e/support/kc_login.py` (opis na początku pliku).
- Nie twórz wspólnej klasy `User` dla klientów i pracowników. To osobne byty.
- Uprawnienia w voterach. Pracownik: na podstawie ról z tokena (`admin`, `support`, `warehouse`, `marketing`; jedyna
  lista: `StaffUser::STAFF_ROLES`). `ROLE_STAFF` ma tylko pracownik z co najmniej jedną z nich, a `access_control`
  wymaga go na każdej trasie `/api/v1/admin` poza `GET`/`HEAD /api/v1/admin/me`, więc konto bez roli dostaje 403
  wszędzie poza `/me`. Pilnuje tego `AdminRouteAccessTest`, który bierze trasy panelu z routera, więc nowa trasa bez
  `ROLE_STAFF` łamie go bez zmiany testu. Ograniczenie ról trasy jest tylko w voterze modułu; kontroler zna tylko
  nazwę atrybutu i pyta `isGranted` (trasa dla każdego pracownika polega na `ROLE_STAFF`). Klient: tylko własne dane
  (właściciel zasobu = `sub` z tokena, nigdy parametr). Cudzy i nieznany zasób klienta dają ten sam wynik (404), tokeny
  dostępu porównuje `hash_equals`.
- Zmiany z panelu zapisują identyfikator pracownika (`sub` z tokena realmu `backoffice`).
- Błędy w formacie RFC 9457 (problem details). `type` to domyślnie `about:blank`. Wyjątek projektu, którego przyczynę
  klient ma rozróżniać maszynowo, implementuje `App\Shared\Domain\Exception\TypedProblem` (`problemType()`) i trzyma
  wartość w stałej `TYPE`; subscriber wpisuje ją do odpowiedzi, a Shared nie zna contextów. Format wartości:
  `tag:piotrp321.github.io,2026:shop/problems/<przyczyna>` (identyfikator, nie adres). Nowy typ dopisz do `enum`
  schematu konfliktu swojego contextu w OpenAPI (np. `OrderConflictProblem`, `PaymentConflictProblem`,
  `PricingConflictProblem`). Typy odrzucenia kodu rabatowego i ich polskie `detail` daje wyłącznie
  `DiscountCodeRejection` (Pricing Domain).
- Wyjątek, który niesie dane dla klienta (np. listę kolidujących wariantów), implementuje
  `App\Shared\Domain\Exception\ExtendedProblem` (`problemExtensions()`): subscriber dopisuje te pola do dokumentu
  problemu, nigdy w miejsce `type`, `title`, `status`, `detail`, `instance` ani `violations`, i nie przy 5xx.
- `detail` w błędzie ma tylko wyjątek projektu: implementuje znacznik z `App\Shared\Domain\Exception`
  (`NotFound` → 404, `Conflict` → 409, `InvalidInput` → 422, goły `ProblemException` → 422). Wyjątek: znacznik
  `Unavailable` (zależność nieosiągalna albo przegrany wyścig, który ponowienie rozwiązuje) to 503 bez `detail`, jak
  każdy 5xx: klient może tylko spróbować później, a komunikat wyjątku zostaje w logu. Domena nie zna statusów HTTP,
  mapowanie jest w `Shared\Infrastructure\Http`: jedyne `ExceptionStatus::of()`, z którego biorą status
  `ProblemDetailsSubscriber` i zgłaszanie błędów do Sentry. Komunikat bez danych wewnętrznych i wejścia użytkownika
  (dotyczy też komunikatów naruszeń własnych constraintów). Wyjątki frameworka dostają stały ogólny opis.
  Szyny mają `unwrap_exceptions: true`: dispatch z aplikacji rzuca wyjątek handlera, nie `HandlerFailedException`
  (worker nadal dostaje `HandlerFailedException`, na którym opierają się ponowienia i `failed`). `HandlerFailedException`
  z kilkoma wyjątkami jest 500. Subscriber nie rozpakowuje niczego, `previous` poza tym ignoruje.
- Operacje nieidempotentne (złożenie zamówienia, rozpoczęcie płatności, przyjęcie magazynowe) wymagają nagłówka
  `Idempotency-Key`. Brak albo zły format klucza to 400 z naruszeniem nagłówka. Dostęp do zasobu jest sprawdzany przed
  powtórzeniem: sam klucz nigdy nie zwraca zasobu (bez dostępu 404 jak nieznany). Powtórzenie z tym samym kluczem i tą
  samą treścią niczego nie zmienia i zwraca 200 z bieżącym wynikiem zamiast 201; ten sam klucz z inną treścią albo
  użyty dla innego koszyka, zamówienia lub dostawcy (przy dostępie do zasobu żądania) to 409 bez danych zasobu, który
  go użył. Klucze są zapisane na
  zawsze (unikalny indeks). Szczegóły: specyfikacje `inventory`, `checkout`, `payment`.
- Rate limiting (`docs/features/hardening/spec.md`, D1–D8, `docs/features/abuse-limits/spec.md`, D1–D3,
  `config/packages/rate_limiter.yaml`): każdy limiter w `prod` i `dev` ma `lock_factory: rate_limiter.lock_factory`
  (`symfony/lock` w Redisie liczników, `config/packages/lock.yaml`), `when@test` bez blokady. Trasa wskazuje limiter
  domyślną wartością `RateLimit::ROUTE_DEFAULT`, a klucz `RateLimit::KEY_ROUTE_DEFAULT`; nowa trasa z limitem ma 429
  w OpenAPI. Redis niedostępny: żądanie przechodzi bez limitu (fail open, D7). Adres klienta bierze wyłącznie
  `ClientIp::of(Request)`.
  Blokady i liczniki mają jedno trwałe połączenie bez `lazy` (`rate_limiter.redis_connection`, jedno na wątek
  FrankenPHP; `docs/features/api-runtime/spec.md`, R4). Nowe użycie Redisa w API bierze tę usługę albo ten sam DSN
  (`rate_limiter.redis_dsn`), nigdy własny DSN trwały z innymi timeoutami: połączenie wzięte z puli phpredis ma
  timeouty DSN, który je otworzył.
  Kontener testów ma `APP_DEBUG=0`, więc po zmianie konfiguracji lokalnie usuń `var/cache/test*`.
- Żądanie HTTP ma trwałe połączenie PostgreSQL wątku FrankenPHP (`docs/features/api-runtime/spec.md`, R1–R3): kod
  ścieżki HTTP nie zostawia stanu sesji (`SET` bez `LOCAL`, blokada doradcza sesji, tabela tymczasowa) i bierze blokady
  doradcze transakcji (`pg_*_xact_lock`), nie sesji z `finally`. Reset `DISCARD ALL` przy zestawieniu jest drugą linią
  obrony, nie zwolnieniem blokady: działa dopiero przy następnym żądaniu tego wątku.
- API działa w trybie worker FrankenPHP (`docs/features/api-runtime/spec.md`, R7; `API_PHP_MODE`, `classic` wyłącza):
  jądro i usługi żyją przez wiele żądań wątku. Usługa, która trzyma stan żądania (tożsamość, bufor, licznik), implementuje
  `ResetInterface` albo ma tag `kernel.reset`; pole statyczne i stała tylko z wartością niezależną od żądania.
  Połączenie DBAL zamyka między żądaniami `CloseConnectionBetweenRequests`; nie trzymaj w usłudze obiektu wziętego
  z połączenia (wynik, instrukcja przygotowana) dłużej niż żądanie. Zmianę zależnej od stanu ścieżki sprawdza
  `RequestIsolationInOneKernelTest` (jedno jądro bez restartu).
- Każda nowa publiczna trasa zapisu bez logowania dostaje limiter (`RateLimit::ROUTE_DEFAULT`, wartości `prod`, `dev` i `test`) i test prób obejścia.
- Nagłówki bezpieczeństwa API ustawia `SecurityHeadersSubscriber` na każdej odpowiedzi; HSTS należy do ingressu
  (`docs/features/hardening/spec.md`, D10).
- Webhooki zewnętrzne: weryfikacja podpisu i deduplikacja po identyfikatorze zdarzenia.

## Infrastruktura

- Varnish (`infra/varnish/default.vcl`) stoi tylko przed publicznymi odczytami `GET` katalogu z listy ścieżek w VCL.
  Czyta przez niego wyłącznie serwer sklepu (`API_CATALOG_URL`). TTL bierze tylko z `Cache-Control` odpowiedzi; bez
  nagłówka, z `private` albo `no-store` nic nie trzyma. Każda odpowiedź pod `/api/v1` bez dyrektywy `public` dostaje
  `private, no-store` (`PrivateResponseCacheSubscriber`); kontroler ustawia nagłówek tylko dla publicznego odczytu.
- Tagi cache (xkey) bez FOSHttpCacheBundle. Nazwy buduje wyłącznie `CacheTags` (`Shared\Infrastructure\Http\Cache`),
  a nagłówek `xkey` ustawia w kontrolerze `CacheTagger::tag()`. Słownik tagów i nagłówki odpowiedzi katalogu:
  `docs/features/product-page/spec.md`, `docs/features/catalog-admin/spec.md`, `docs/features/seo/spec.md`.
- Trasa publicznego odczytu ma domyślną wartość `PublicReadErrorCacheSubscriber::ROUTE_DEFAULT`
  (`defaults: [... => true]` w `#[Route]`): jej 400, 401 (także z firewalla) i 503 dostają `private, no-store` bez tagów.
- Nowy publiczny endpoint katalogu = ścieżka na liście w VCL, jawny `Cache-Control`, tagi w odpowiedzi, znacznik
  trasy i unieważnianie po zmianie danych (zdarzenie i konsument wołający `StorefrontCache`). Bez tego zmiana danych
  nie będzie widoczna w sklepie przed końcem `max-age`/`s-maxage`.
- Indeks wyszukiwania (Elasticsearch, alias `products`) należy do Catalog (`docs/features/search/spec.md`). Szkic
  zostaje w indeksie jako dokument `draft`, a każde zapytanie sklepu filtruje `status: published`. Sklep czyta wyłącznie
  wyszukiwaniem (`_msearch`, `_search`, `_count`) przez alias `products-published` z filtrem na status (odczyt po
  identyfikatorze go omija); klasa z klientem Elasticsearcha jest na liście `ElasticsearchClientUsersTest`, a czytelnik,
  który musi widzieć szkice, zostaje na `products` (`docs/features/search/spec.md`, M9). Zapis dokumentu robi
  tylko `ProductIndexing` (`reindex`, partia `reindexMany`, `reindexEach` dla wsadu zdarzeń: partia, a po błędzie trwałym po jednym) z wersją zewnętrzną (`external_gte`, znacznik czasu pobrany przed odczytem), więc
  zapis starszego odczytu po nowszym nic nie zmienia. Catalog nie importuje Cart, Pricing ani Inventory.
- Pliki (zdjęcia produktów) przez Flysystem na Garage, prywatny bucket. Nigdy na lokalny dysk kontenera.
- Upload: walidacja typu po zawartości (MIME), limit rozmiaru i wymiarów (`docs/features/catalog-admin/spec.md`).
  Oryginałów nie usuwa nic. Limity PHP są w `docker/php/conf.d/app.ini`, razem z `display_errors = Off`
  i `log_errors = On`: obraz nie ma `php.ini`, a ostrzeżenie PHP o żądaniu ponad `post_max_size` wypisane do odpowiedzi
  wysłałoby status 200 i nagłówki przed 422. Limity PHP nie działają w kernelu testów funkcjonalnych, więc testy
  symulują ich skutek (błąd uploadu, nagłówek), a prawdziwe limity sprawdza E2E na działającym stosie.
- Rozmiary obrazów są tylko w `ImageSize`; nowy rozmiar dopisuje się tylko tam.
- Adresy obrazów: jeden serwis buduje podpisane (HMAC) adresy imgproxy dla zamkniętej listy rozmiarów.
  Odpowiedzi API zwracają gotowe adresy, fronty niczego nie podpisują.
- E-maile idą przez Symfony Mailer synchronicznie, bez Messengera: `framework.mailer.message_bus: false` (inaczej
  `MailerInterface::send()` wysłałby `SendEmailMessage` na domyślną szynę `command.bus`, a błąd SMTP nie wróciłby do
  handlera i nie uruchomił ponowień transportu `events`). Opcja `timeout` DSN SMTP (natywna w Symfony Mailer)
  ogranicza każde połączenie, odczyt i zapis gniazda, więc wysyłka kończy się dużo przed końcem lease wysyłki
  (`SmtpTimeoutWithinTheLeaseTest`). Handler e-maila zamówienia wysyła przez `NotificationSender::sendOnce` (jeden
  e-mail na zdarzenie; `docs/features/order-management/spec.md`).
- Logi przez Monolog w JSON. Correlation ID: `docs/features/hardening/spec.md` (D9); źródłem prawdy jest kod w `src/Shared/Infrastructure/Observability`.
- Sentry (`docs/features/sentry/spec.md`, `config/packages/sentry.yaml`):
  - Jeden kanał na źródło, jeden błąd to jedno zdarzenie: HTTP zgłasza `ServerErrorReporter` tylko dla statusu ≥ 500
    z `ExceptionStatus` i nigdy `TryAgainLater` (503 z `Retry-After`; przyczyna jest zdarzeniem w logu), konsolę listener konsoli bundla, workera listener Messengera bundla tylko po ostatniej próbie,
    jawne logi aplikacji od `error` handler `sentry` w `monolog.yaml`. Nowe zgłaszanie do Sentry idzie jednym z tych
    kanałów, nie obok.
  - Nowy format danych klienta w logach albo wyjątkach wymaga wzorca w `SentryEventFilter::MASKS` i w Alloy
    (`infra/k8s/argocd/apps/monitoring.yaml`, korpus `infra/k8s/tests/log-corpus`) w tym samym PR. Test filtra ma
    kopię wierszy korpusu `api.log` i `postgres.log` (kontener api widzi tylko `apps/api`): zmiana korpusu zmienia też
    kopię.
  - Api nie przekazuje trace'a dalej: wywołania wychodzące nie niosą `sentry-trace` ani `baggage`
    (`trace_propagation_targets: []`).
- Workery Messengera: siedem z jednego obrazu (compose i chart, komenda i healthcheck albo sonda z tej samej listy).
  Każdy transport poza `failed` konsumuje któryś z workerów (test chartu). Nowy transport: compose i chart w tym samym
  PR (`infra/k8s/CLAUDE.md`). Transporty, przydział do workerów, outbox, ponowienia, `failed`, idempotentni konsumenci
  i testy na kernelu `test_messaging`: skill `messaging`; wczytaj przed zmianą wiadomości, handlera, transportu albo
  workera.
- Handler, który czeka na Elasticsearch sekundy albo minuty (paczka i finalizacja przebudowy), działa na `indexing.bus`
  bez `doctrine_transaction`; jego zapisy do bazy to krótkie jawne transakcje DBAL po operacji na indeksie. Pełna
  przebudowa asynchroniczna to **wachlarz paczek** (`docs/features/async-indexing/spec.md`), nie łańcuch: producent
  rozsyła wszystkie paczki naraz, każda jest liczona raz (warunkowy `UPDATE` wiersza paczki i przebiegu), a komplet
  przełącza przebieg do finalizacji w tej samej transakcji, w której zapisuje jej wiadomość. Model
  indeksu, zapytania, zapis dokumentu i przebudowa (także asynchroniczna): skill `search`; wczytaj przed zmianą
  mappingu, zapytania, faset albo indeksowania.
- **Wzorzec łańcucha partii** (transport `jobs`) to sposób zadań wywołanych zmianą w domenie i wykonywanych przez
  workera (komendy uruchamiane świadomie, jak `catalog:reindex`, `cart:purge-expired` i `pricing:reconcile-tax`, zostają
  przy swoich wzorcach). Przebieg wzorca (wiersz przebiegu, blokada, `next_batch`, `cursor`): skill `messaging`.
- Nigdy nie edytuj migracji, która jest już w repo. Utwórz nową.
- Migracje nie wołają kodu aplikacji. Na etapie demo („Zgodność wersji” niżej) migracja może zmieniać schemat
  niezgodnie z poprzednią wersją; przestój i blokada tabeli w jej trakcie są dopuszczalne. Zmiana struktury danych
  ma migrację wyłącznie schematu (z danymi referencyjnymi, których schemat wymaga, np. wiersz magazynu głównego), bez
  kopii, synchronizacji ani kroku naprawy istniejących danych: po wdrożeniu dane demo odtwarza generator albo seed
  (`docs/vision.md`, „Etap demo”).
  Trzy wzorce ciągłości działania (dane wypełniane po rolloucie krokiem `app:backfill`, indeks `CONCURRENTLY`, CHECK `NOT VALID`
  z osobnym `VALIDATE`) służą ciągłości działania i nie są obowiązkowe: stosuj je, gdy zwykła migracja na dużej
  tabeli (`ordering_order`, `catalog_product`, `inventory_stock_item`) trwałaby na danych serwera demo dłużej, niż
  można przyjąć jako przestój, albo gdy wymaga tego zadanie. Istniejących migracji i kroków `app:backfill` nie
  przerabiamy. Wykonanie wzorców (migracja nietransakcyjna z `CONCURRENTLY` odporna na ponowienie Joba `migrate`,
  CHECK `NOT VALID` z późniejszym `VALIDATE`, rejestracja kroku `app:backfill`) z wzorami w repo: skill `persistence`.
- Mapowanie jest równe schematowi po migracjach (zapis indeksów częściowych i na wyrażeniach: skill `persistence`).
  Zgodności pilnują testy schematu modułów (np. `OrderingSchemaTest`).
- Listy panelu (`docs/features/admin-features/spec.md`, „Sortowanie” i „Liczniki wyników”):
  - stronicowanie kursorem keyset, który niesie klucz sortu, więc kursor innego sortu to 400 przy `after`; `sort`
    z zamkniętą listą kluczy, a połączenia filtrów i sortów, których żaden indeks nie obsługuje, to 400 z naruszeniem
    pola `sort`;
  - nowy klucz sortu to nowy indeks w migracji nietransakcyjnej (`CONCURRENTLY`, skill `persistence`), wpis
    `#[ORM\Index]` w rekordzie (mapowanie równe schematowi) i test planu pierwszej strony (plan ma używać indeksu bez
    węzła `Sort`; sposób: skill `persistence`); id rozstrzyga remisy w kierunku sortu, więc oba kierunki czytają ten sam
    indeks;
  - licznik wyników to `BoundedCounter` (`Shared\Infrastructure\Persistence`, najwyżej 10 001 wierszy): nowa lista
    dopisuje metodę `count(...)` do portu odczytu, składa warunki jednym helperem dla strony i licznika (jak `filter()`
    w `DbalBackofficeProductSource`), woła licznik tylko na pierwszej stronie (`after === null`), która ma następną;
    strona bez następnej daje `BoundedCount(count(items), false)` bez drugiego skanu. Liczniki nie zależą od sortu;
  - kolejki pulpitu liczą `BoundedCount` tymi samymi warunkami co lista, do której prowadzi link, więc idą po indeksach
    list (testy planu bez `Seq Scan`); uprawnienie kolejki sprawdza voter modułu, który ją posiada, a kolejka bez
    dostępu nie jest liczona i jest `null`. Nowa kolejka dopisuje się tym samym wzorcem (port Backoffice, zapytanie
    w module, pole `null` według votera);
  - liczba produktów nigdy nie jest `count(*)`: to szacunek `pg_class.reltuples`, więc po masowym wstawieniu produktów
    trzeba `ANALYZE catalog_product`.
- Limity czasu bazy (`statement_timeout` 3 s dla żądania HTTP, inne dla workera, migracji i konsoli): ustawia je
  middleware DBAL `Shared\Infrastructure\Persistence\Timeout` na sesji, według profilu procesu
  (`docs/features/runtime-config/spec.md`, „Limity czasu w bazie”). Nowy endpoint, którego zapytanie czyta całą tabelę
  albo ma koszt rosnący z jej rozmiarem (skan, agregat bez limitu), dopisuje się do `app.database_timeouts.long_routes`
  w `config/services.yaml` (jedyne miejsce wyjątków) i do inwentarza w specyfikacji; zapytanie ograniczone limitem albo
  indeksem nie. Zapytanie przerwane limitem (`57014`) to 503 z `Retry-After`, nigdy 500. `CONCURRENTLY` w migracji
  a `lock_timeout`: skill `persistence`.
- Wyszukiwanie produktów po nazwie w panelu używa rozszerzenia PostgreSQL `pg_trgm` (indeks GIN tworzony migracją).
  Wyszukiwanie zamówień i klientów ma dodatkowo indeksy GIN bigramów na własnej funkcji IMMUTABLE
  `ordering_text_bigrams(text)` z migracji (jej treść nie zmienia się po zbudowaniu indeksu). Rozszerzenie musi być
  dostępne w bazie, każda baza przechodzi przez migracje.
- Lista produktów panelu (port `BackofficeProductSource`: Produkty, Ceny, Stany, wybór wariantów promocji) czyta indeks
  wyszukiwania (`IndexFirstBackofficeProductSource`), a przy jego awarii bazę przez najwyżej 2 miejsca awaryjne na całe API
  (`docs/features/admin-queries/spec.md`, D12 i D14). Środowisko `test` wiąże port z bazą (`SwitchableBackofficeProductSource`),
  bo testy funkcjonalne tworzą produkty tylko w PostgreSQL: test indeksu albo ścieżki awaryjnej kieruje aplikację na
  prawdziwe źródło przez `App\Tests\Support\ProductListFallback`. Nowy czytelnik indeksu z klientem Elasticsearcha
  dopisuje się do `ElasticsearchClientUsersTest` z uzasadnieniem.
- Profilowanie: SPX (php-spx) jest tylko w obrazie deweloperskim (target `dev` w Dockerfile), nigdy w obrazie produkcyjnym.
  Przy problemie z wydajnością najpierw zmierz w SPX, potem optymalizuj.
- Obraz Docker (`apps/api/Dockerfile`): etap `prod` bez Composera, gita, SPX, pakietów dev i entrypointu instalującego
  zależności, z `fixtures/` i bez `tests/`; `dev` jest ostatnim etapem (compose i CI budują `target: dev`). Produkcyjny
  obraz buduje się `docker build --target prod apps/api` bez stosu i bez sekretów (cache `prod` rozgrzewa komenda
  z atrapami `SHOP_DB_*` ustawionymi tylko dla niej; w cache zostają odwołania do zmiennych środowiska, nie ich
  wartości). Konfigurację obraz czyta ze zmiennych środowiska przy starcie. Ten sam obraz uruchamia FrankenPHP, workera
  i komendy konsoli. Zmiana w `.dockerignore` albo nowy katalog z kodem potrzebnym w `prod` wymaga sprawdzenia, że
  obraz `prod` nadal się buduje i odpowiada na `/health`.

## Zgodność wersji

Etap demo (`docs/vision.md`, „Wymagania niefunkcjonalne”): zgodności między kolejnymi wersjami nie wymagamy. Zmiana
niezgodna (usunięcie albo zmiana kolumny lub tabeli, nowe `NOT NULL` bez wartości domyślnej, zmiana typu, zmiana pól
albo nazwy klasy wiadomości) idzie jedną wersją, bez rozbijania na dwie i bez klas przejściowych. Zadanie, które ją
wprowadza, opisuje w specyfikacji albo w opisie PR skutek przy wdrożeniu i sposób przejścia: co przez chwilę nie
działa i czego wdrożenie wymaga (np. opróżnienie kolejek, odtworzenie danych demo, kolejność kroków). Reviewer nie
zgłasza samego braku zgodności; zgłasza brak takiego opisu. Operacje na serwerze dalej wymagają zgody właściciela
(główny `CLAUDE.md`).

Fakty potrzebne do oceny skutku:

- Wdrożenie wymienia pody po kolei (`maxUnavailable: 0`), a migracje uruchamia Job przed startem nowej wersji, więc
  przez chwilę poprzednia wersja kodu działa na nowym schemacie, a nowa i poprzednia wersja workera wymieniają
  wiadomości (zdarzenia w `outbox` i `events`, komendy w `scheduled`, `payment_simulator`, `promotions` i `jobs`).
- Transporty Doctrine używają serializera PHP, a `unserialize` nie woła konstruktora: w klasie `final readonly` dodane
  pole zostaje niezainicjalizowane, a pole, którego klasa nie ma, kończy dekodowanie błędem. Wiadomość zapisana przed
  zmianą pól, nazwy klasy, stempla albo transportu nie zostanie obsłużona po zmianie. Zasada „pola dodawaj jako
  opcjonalne” jest prawdziwa tylko dla JSON (`events`).
- `MessageVersionCompatibilityTest` wykrywa zmianę kształtu na zapisach w `tests/Fixtures/MessageSerialization`: każda
  klasa z `routing` w `messenger.yaml` i każda implementacja `DomainEvent` musi mieć zapis i dekodować się
  z zainicjalizowanymi polami. Nowa klasa wiadomości lub zdarzenia dostaje zapis w tym samym PR (sposób: komentarz
  testu). Celowa zmiana niezgodna wymienia zapis tej klasy w tym samym PR, razem z opisem przejścia; zapis klasy
  usuwa się razem z jej handlerem.

## Testy

- Reguły domeny: testy jednostkowe. Handler, którego logika to wczytaj, sprawdź, zapisz, testuje się przez endpoint;
  test handlera na adapterach in-memory tylko dla rozgałęzień, których żądanie HTTP nie wymusi tanio (port
  zewnętrzny, przeplot, kolejność odmów).
- Infrastruktura (Doctrine, Elasticsearch, RabbitMQ, Garage): testy integracyjne na prawdziwych usługach.
- Każdy endpoint: test funkcjonalny ścieżki głównej, braku autoryzacji i błędnych danych.
- Dane testowe przez fabryki (Foundry), a nie tablice budowane ręcznie w każdym teście.
- Handler, który po sprawdzeniu woła port zewnętrzny (dostawca płatności, mailer, kolejka), ma test deterministycznego
  przeplotu: konkurent zatwierdza między sprawdzeniem a blokadą (wzór `StartPaymentReplayRaceTest`), a asercja dotyczy
  wywołań fałszywego portu, nie tylko stanu bazy.
- Testy współbieżności forkują uczestników (`ConcurrentCommands`, `ParallelProcesses`, webhook w
  `StartPaymentConcurrencyTest`). Rodzic woła przed forkiem `gc_collect_cycles()`: niezebrane cykle (np. połączenie AMQP po
  teście z kernelem `test_messaging`) dziecko odziedziczyłoby, a `Kernel::shutdown()` w jego procesie uruchomiłby ich
  destruktory na gnieździe wspólnym z rodzicem i czekał ~30 s na odpowiedź brokera.
- Limity czasu i mierzone czasy trwania w testach czytają `App\Tests\Support\Monotonic::seconds()`, nigdy `microtime()`
  (pilnuje `MonotonicTimeInTestsTest`): zegar ścienny VM Dockera stoi, gdy host śpi, i po wybudzeniu skacze do przodu,
  więc limit liczony nim mija od razu.
- Testy kolejek na kernelu `test_messaging` (pomniejszone ponowienia `events`, `--sleep` workera, odpytywanie kolejki
  zamiast spania): skill `messaging`. Testy, które dowodzą limitów czasu z produkcji (sonda 1 s w
  `ProbesTest`, timeouty DSN Redisa, limity w `DashboardTimingTest` i podobne), czekają ich prawdziwy czas; test wolnego
  sklepu (`HttpStorefrontCacheTest`) używa klienta z pomniejszonymi limitami.
- Webhooki symulatora płatności w `test` idą przez `KernelForwardingHttpClient` (`tests/Support`: osobna instancja
  kernela z własnym `EntityManager`, więc `flush` i błąd webhooka nie dotykają `UnitOfWork` wywołującego).
- Testy generatora danych demo biegną na `shop_test` w transakcji testu, bez `bin/seed-demo` i bez czyszczenia cache
  sklepu (worker i Varnish nie obsługują `shop_test`). Statystyki planera w testach generatora (`demo-data:analyze`
  w transakcji testu): skill `persistence`. Testy kont na Keycloaku stosu używają tymczasowych realmów
  (`KeycloakTestRealms`, `demo-data-test-*`, usuwane po teście), nigdy realmów `shop` i `backoffice`, i ziarna losowanego
  na test (id kont są globalne w Keycloaku).
- `make test` czyści (`TRUNCATE`, `TEST_TABLES` w Makefile) tabele generatora w `shop_test` przed każdą suitą (powód
  w komentarzu przy `TEST_TABLES`), żeby testy, które czytają statystyki albo plany (licznik produktów pulpitu,
  `*PlanTest`), nie dostały szacunku zamiast dokładnej liczby. Nowa tabela, którą pisze generator, i każda tabela z kluczem obcym do tabel tej listy trafia też do
  listy (`TRUNCATE` bez `CASCADE`).

## Czego nie robić

- Nie umieszczaj logiki biznesowej w kontrolerach, listenerach Doctrine ani w handlerach wiadomości.
  Handler orkiestruje, decyzje podejmuje domena.
- Nie wołaj innego contextu przez jego repozytorium ani encje.
