# CLAUDE.md – apps/api

Symfony 8, PHP 8.5, Doctrine ORM, PostgreSQL. DDD + hexagonal. Działanie funkcji: `docs/features/<funkcja>/spec.md`
i kod.

## Komendy

Z katalogu głównego: `make -C apps/api <cel>`.
- `check` – PHPStan, Deptrac, PHP CS Fixer i `audit`.
- `audit` – `composer audit --locked --no-dev --abandoned=report`: każde ogłoszenie bezpieczeństwa dla pakietu
  produkcyjnego kończy cel błędem (ogłoszenia nie mają wagi), pakiety porzucone są tylko wypisywane; błąd narzędzia
  i brak sieci to też błąd. Wyjątek to wyłącznie wpis `config.audit.ignore` w `composer.json` z identyfikatorem
  ogłoszenia i powodem (test `ComposerAuditConfigTest` w `check` zakazuje kluczy `config.policy` i innych kluczy
  `config.audit` niż `ignore`, bo wyłączają audyt albo robią z braku sieci wynik „czysto”); zwykle zależność się aktualizuje (`composer update <pakiet>`).
- `test` – wszystkie, `test-unit` – jednostkowe i strażniki list zamkniętych z `phpunit.dist.xml` (bez Postgresa, Elasticsearch, RabbitMQ; to jedyna suita w `quick`, nowy strażnik czytający tylko router i OpenAPI dopisuje się do niej i wyłącza ze swojej suity); argumenty w `PHPUNIT_ARGS`.
  CI uruchamia suity `unit`, `integration`, `functional` w macierzy `checks-part` w `ci.yml`: nowa suita wymaga
  nowej części. Suity `demo-data*` biegną tylko na żądanie (`demo-data.yml`); standardowe CI uruchamia grupę
  `demo-data-smoke` (`test-demo-smoke`): test generatora łapiący błąd w PR dostaje tę grupę.
- `init` (migracje dev, `catalog:search-index:setup`; woła go `make up`), `init-test`, `migrate`, `migration`.
- `openapi-lint` (w `check`) – Redocly CLI na obu dokumentach OpenAPI (`redocly.yaml`, wyjątki miejsc w
  `.redocly.lint-ignore.yaml` z powodem).

Dane demo:
- `make seed` (główny `Makefile`) uruchamia `bin/seed-demo`: seedy `*:seed-demo` wszystkich modułów, potem
  `catalog:reindex` i `storefront:cache:purge-all`. Błąd dowolnego kroku przerywa skrypt
  z niezerowym kodem. Po seedzie nie ma zamówień ani płatności (dodaje je `bin/generate-demo`). Każda komenda `*:seed-demo` w `prod` wymaga `--force-reset` (`bin/seed-demo` przekazuje go seedom, gdy sam go
  dostanie; nie dodaje go sam). Seed sprawdza pliki `fixtures/*.yaml` przed resetem: błąd w pliku kończy seed bez zmian w danych.
- `make seed-scale` (`bin/generate-demo`) i `make upload-demo-photos DIR=apps/api/var/demo-photos`
  (`docs/features/demo-data/spec.md`); po `seed-scale` `make seed` przywraca dane E2E. Katalog zdjęć (i `--manifest=`)
  musi leżeć w `apps/api`. Poświadczenia `DEMO_PHOTOS_*` nie należą do repo: skrypty czytają je jako dane (bez `source`
  i `eval`) z pliku poza repo i przekazują kontenerowi samą nazwą (`-e NAME`); błędy podają nazwy zmiennych, nigdy
  wartości. Obraz `rclone` wyłącznie przypięty `@sha256:`.

Narzędzia uruchamiane świadomie (nie woła ich `make init`, `up` ani `seed`): `cart:purge-expired`,
`storefront:cache:purge-all`, `ordering:read-models:rebuild` (woła go też `bin/generate-demo`).

Komenda konsoli nie połyka `\Throwable`: po komunikacie dla operatora rzuca dalej `\RuntimeException(…, $kodWyjścia,
$e)` (konsola bierze kod z `getCode()`), żeby błąd trafił do logu i Sentry. Wyjątek: komenda sprawdzająca usługę
(`*:check`) zwraca kod błędu z powodem w wyjściu bez wyjątku, bo niedostępna usługa to jej wynik, a wyjątek zgłaszałby
do Sentry każde uruchomienie w czasie awarii. Test ścieżki błędu używa `ApplicationTester` (`setAutoExit(false)`), bo
`CommandTester` wyjątku nie łapie.

## Architektura

- `src/<Context>/{Domain,Application,Infrastructure,UI}`. Deptrac pilnuje granic; przy błędzie popraw projekt, nie
  `deptrac.yaml`.
- Domain: czysty PHP, bez Symfony i Doctrine. Persystencja przez rekordy w `Infrastructure/Persistence/Doctrine`
  (`docs/adr/persistence-model.md`);
  repozytoria mapują agregat ↔ rekord, agregat odtwarzają przez `reconstitute()` (bez zdarzeń; po tej nazwie
  `DemoDataBoundaryTest` rozpoznaje agregaty, więc nie używaj jej dla value objectów).
- Context nie importuje Domain innego contextu (zdarzenia albo port w Application) i nie woła cudzego repozytorium
  ani encji. Logika biznesowa nie trafia do kontrolerów, listenerów Doctrine ani handlerów wiadomości.
- Odczyty w nowym kodzie (istniejącego nie przenosimy): odczyt, o który pyta inny context, jest zapytaniem na
  `query.bus` w pytanym contexcie, a pytający woła je przez własny port z adapterem `QueryBus*` w Infrastructure.
  Odczyt używany tylko we własnym contexcie nie dostaje klasy zapytania ani handlera: kontroler albo handler woła port
  odczytu z Application wprost. Wynik szyny odbieraj przez `HandleTrait`, nie ręcznie z `HandledStamp`.
- Brak wspólnych value objectów między contextami. Wyjątek: reguła tekstów wpisywanych przez ludzi jest wyłącznie
  w `App\Shared\Domain\Text` (value objecty i klasy żądań wołają `Text`, limity i komunikaty zostają własne; pola
  z listy „Pola tekstowe poza regułą” w `docs/features/api-input-contract/spec.md` mają własne reguły). Kursor koduje
  i czyta wyłącznie `App\Shared\Domain\CursorText`. Kody sprzedawcy (SKU, kod produktu) normalizuje
  i sprawdza wyłącznie `App\Shared\Domain\CodeText`, także przy kluczach importu CSV innego modułu
  (`docs/features/csv-transfer/spec.md`, I6, I12).

### Pułapki Doctrine (powód wyjątków niżej)

- Rollback do savepointu przy zagnieżdżonym dispatchu nie czyści `UnitOfWork`: `flush` wywołującego zapisałby
  wycofane zmiany.
- Błąd bazy (też unikalności) zamyka `EntityManager`: naruszenie kończące operację błędem domeny łap po `flush`;
  gdy transakcja ma działać dalej, wiersz zakłada `INSERT … ON CONFLICT DO NOTHING` (jawny wyjątek).
- `flush` wstawia nowe wiersze przed `UPDATE` z wersją: wiersze podrzędne zależne od wygranej wersji dopisuj osobnym
  `flush` po zapisie wersjonowanym.
- `find()` z `PESSIMISTIC_WRITE` na encji z identity map nie odświeża stanu: odświeżaj (`refresh()`) rekord odczytany
  pod blokadą, rodzica przed dziećmi.

### Jawne wyjątki od persystencji przez rekordy ORM

Opis każdego w specyfikacji funkcji; nowy dopisz tu z powodem.
- Blokada doradcza transakcji przez DBAL (`pg_advisory_xact_lock`, `pg_try_advisory_xact_lock`) do szeregowania:
  dozwolona w każdym module; liczenie i zapis przez repozytorium.
- Inventory: stany, rezerwacje, historia przez DBAL w transakcji `command.bus`; rekordy tylko definiują schemat.
- Cart: rekordy, ale komenda zaczyna od blokady wiersza koszyka przez ORM; dwie blokady bierze tylko `MergeGuestCart`
  (gościa, potem klienta).
- Pricing: `RedeemDiscountCode` (tylko zagnieżdżona w `PlaceOrder`) zapisuje rekordem, bo odrzucenie ma wycofać całą
  transakcję; kod z limitem pod `FOR NO KEY UPDATE`.
- DBAL zamiast rekordów: Catalog (drzewo kategorii, przebiegi przebudowy indeksu, lista parametrów filtrowalnych:
  nazwy bez reguł agregatu, `ON CONFLICT DO NOTHING` po kluczu nazwy, zmiany z panelu pod `LOCK TABLE`,
  `docs/features/search-completeness/spec.md`), eksport i import CSV (lease
  `claim_token`, przesunięcie importu w transakcji skutku jednostki, `ON CONFLICT` kluczy i błędów; spec E7, I11, I12), Ordering (sprzedaż
  godzinowa i dzienna produktów; ranking raportu sprzedaży czyta też `catalog_product` i `catalog_category`, bo
  kategoria ma być bieżąca, a ranking sumuje wszystkie produkty okresu: `docs/features/sales-reports/spec.md`; klienci panelu, retencja danych osobowych, numer zamówienia `nextval`), Invoicing (`DbalBillingProfiles`), Delivery
  (`DbalPickupPoints`: wyszukiwanie punktów odbioru i ich zasiew),
  `payment_webhook_event`, role i dostęp pracowników (Backoffice: `DbalStaffAccessStore`, `DbalStaffPermissionsSource`,
  `DbalStaffAccessReset`; odczyt uprawnień to jedno zapytanie na żądanie bez hydratacji, zapisy szereguje blokada
  doradcza, bo zmiana roli zmienia uprawnienia wszystkich jej członków; `docs/features/staff-rbac/spec.md`), dziennik zmian (Backoffice: `DbalAuditTrail` wstawia wpis połączeniem
  w transakcji zmiany i odmawia poza transakcją, `DbalAuditEntries` czyta listę keysetem, `DbalAuditEntryRetention`
  usuwa partiami; `docs/features/audit-log/spec.md`), profil i powiadomienia panelu (Backoffice: upsert profilu, powiadomienie w transakcji wołającego
  z `ON CONFLICT DO NOTHING`, znacznik przeczytania z migawką `pg_current_snapshot()`; `docs/features/staff-profile/spec.md`), znaczniki wysłanych e-maili (`DbalNotificationLedger`, poza agregatami, żeby wysyłka nie
  zmieniała ich wersji), `DemoData` (`COPY`; nie publikuje zdarzeń), Review (liczniki ocen produktu
  `review_product_rating` w transakcji zapisu opinii: dodanie oceny atomowym `INSERT … ON CONFLICT DO UPDATE`, odjęcie
  `UPDATE … - 1`; zmiana bez odczytu i wersji,
  więc równoległe moderacje opinii jednego produktu nie gubią zmian ani nie kończą się konfliktem; `docs/features/reviews/spec.md`),
  symulator ruchu demo (`DemoTraffic`: odczyty terminów i wyboru zapytaniami SQL, zapis wyłącznie komendami szyn;
  flagę `demo` zamówienia i zgłoszenia ustawia port Ordering `DemoOrderFlag` jednym `UPDATE`, bo agregat jej nie zna;
  `docs/features/demo-traffic/spec.md`),
  klucze tworzenia w panelu (`AdminCreations`: `admin_creation_key` zajmowany `INSERT … ON CONFLICT DO NOTHING`
  w transakcji tworzenia, żeby równoległe ponowienie czekało na jej wynik; `docs/features/admin-idempotency/spec.md`).

Migracje na dużych tabelach, mapowanie indeksów, testy planów: skill `persistence`.

### Transakcje między contextami

- `PlaceOrder` to jedna transakcja `command.bus`: Cart, Pricing i Inventory przez porty Ordering jako zagnieżdżony
  dispatch (savepoint). Handler nigdy nie łapie wyjątku zagnieżdżonej komendy, żeby pisać dalej; zamówienie zapisuje
  się na końcu. Kolejność blokad: wiersz koszyka, blokada adresu, tożsamości, wiersz kodu rabatowego (tylko z limitem),
  wiersze stanów rosnąco po `variant_id`, blokada książki adresów klienta (tylko z `saveAddress`). Odcisk żądania złożenia nie zmienia się dla istniejących żądań.
- Payment (jedyny zależny od Ordering) sięga do Ordering tylko przez własne porty (Deptrac: tylko
  `Payment_Infrastructure → Ordering_Application`). Nieodwracalne wywołanie dostawcy płatności następuje po
  wszystkich sprawdzeniach, które mogą odrzucić żądanie, pod tą samą blokadą, albo ma kompensację.

### Moduły poza contextami

- `PaymentSimulator`: płaski moduł z jedną warstwą Deptrac (tylko `Native`, `Vendor`, `Shared_Infrastructure`), poza
  `/api/v1` i OpenAPI; zależą od niego tylko adaptery demo Payment, wołające go w procesie, nie przez HTTP (blokowało
  wątki FrankenPHP).
- `DemoTraffic`: płaski moduł z jedną warstwą Deptrac (`Native`, `Vendor`, `Shared_Domain`, `PaymentSimulator`,
  warstwy Application Cart, Ordering, Payment, Inventory i Review, z Domain tylko `StaffTransition`); działa jak klienci
  i pracownicy wyłącznie komendami i zapytaniami szyn, na danych z `demo = true`; nic od niego nie zależy
  (`docs/features/demo-traffic/spec.md`).
- `Storefront`: płaski moduł z jedną warstwą Deptrac (`Native`, `Vendor`, `Shared_Domain`, `Shared_Infrastructure`,
  Application Catalog, Cart i Review, UI Cart i Review dla klas odpowiedzi); tylko składa publiczne odczyty jednej
  strony sklepu w jedną odpowiedź (`GET /api/v1/product-views/{publicId}`, `docs/features/product-page/spec.md`), bez
  reguł i danych; ciało każdej części to ciało jej własnego endpointu, tagi xkey to ich suma. Nic od niego nie zależy.
- `DemoData`: płaski moduł z jedną warstwą Deptrac (tylko `Native`, `Vendor`, `Shared_Infrastructure`, Domain Catalog,
  Pricing, Ordering); nic nie zależy od niego, nie używa agregatów ani repozytoriów (`DemoDataBoundaryTest`).
  Determinizm: liczby pseudolosowe tylko ze strumieni `Prng` z ziarna (nigdy `mt_rand` ani zegar), identyfikatory
  z `DemoUuid`, czasy od `--anchor`; zmiana losowania osoby albo konta podbija `GENERATOR_VERSION`. Opcja profilu to
  `--demo-profile` (`--profile` rezerwuje konsola).

## Przepisy Fleksa

Po `composer require`, `update`, `recipes:update` usuń odtworzony `AGENTS.md` (`.gitignore`) i przejrzyj zmiany przepisów.

## Reguły modelu

- Pieniądze: liczba całkowita w groszach plus waluta, nigdy float. Zaokrąglanie VAT jawnie, w jednym miejscu.
- Agregaty edytowane równolegle (zamówienie, stan, cena, produkt) mają optimistic locking: edycja z widoku sprawdza
  wersję, na której się opiera. Wyjątki: atomowe operacje na stanie magazynowym blokują wiersze
  (`StockItemRepository::lockMany`, rosnąco po `variant_id`) i czytają po blokadzie; komendy pracownika na zamówieniu
  porównują wersję z widoku z wersją pod blokadą. Koszyk i płatność nie mają wersji (blokada wiersza).
- Produkt (Catalog) zapisują wyłącznie komendy `command.bus`; `expectedVersion` sprawdzany przed regułami domeny.
- Catalog nie zależy od Inventory, Cart ani Pricing w żadnej warstwie: stan i ofertę dają porty `Catalog_Application`
  z adapterami w `Inventory_Infrastructure` i `Cart_Infrastructure`. „Możliwy do kupienia” i cena „od” są tylko
  w Cart. Szkic produktu jest ukryty we wszystkich odczytach sklepu; Cart i Ordering nie znają statusu produktu.
- Zdarzenia domenowe idą do transactional outbox w tej samej transakcji co agregat. Publikuje handler komendy
  (`DomainEventPublisher`), a gdy agregat ma wiele ścieżek zapisu (Pricing, Inventory), `save` repozytorium.
- Zdarzenie subskrybowane przez inny context to zdarzenie integracyjne: kontrakt w Application modułu, tłumaczony
  w handlerze przed outboxem (`IntegrationEvents::translate`). Subskrybent czyta resztę zapytaniami modułu właściciela
  (przeliczający według stanu innego modułu nigdy ze zdarzenia). Odbiorcy są idempotentni.
- Elasticsearch to tylko model odczytu: nigdy decyzji biznesowych na jego podstawie.

## API

Klasy dziur bezpieczeństwa: skill `security`; wczytaj przed zmianą uprawnień, trasy publicznej, wejścia, limitów.

- REST, JSON, `/api/v1`. Wejście przez DTO z Validatorem. Złe parametry zapytania (`#[MapQueryString]`) to 400, zła
  treść (`#[MapRequestPayload]`, tylko JSON, typy bez rzutowania) to 422; oba z listą `violations`.
- Kontrakt to `openapi.json` i `openapi-admin.json`, edytowane ręcznie (`docs/features/api-contract/spec.md`): każdy
  endpoint ma tam żądanie, odpowiedzi i błędy, a zmiana API zmienia dokument w tym samym commicie. Testy funkcjonalne
  walidują każdą odpowiedź `/api/v1` i każde żądanie z odpowiedzią sukcesu z dokumentem (`tests/Support/Contract`);
  po całej suicie `functional` każda operacja musi mieć test z odpowiedzią sukcesu. Test celowo wysyłający wejście
  niekanoniczne (spacje na brzegach, NBSP) woła `ApiContract::acceptNonCanonicalInput('powód')`. Strażnicy
  w `tests/Functional/Shared/Contract` (suita `unit`) porównują z dokumentem ograniczenia klas wejścia, `security`
  z `access_control` i `#[IsGranted]` oraz zamknięcie obiektów odpowiedzi (`additionalProperties: false`, wyjątki
  w specyfikacji). Nie wyłączaj walidacji odpowiedzi ani nie dopisuj pól do dokumentu „na zapas”.
- Nowy parametr zapytania albo nagłówek (`Idempotency-Key`) dostaje wiersz w teście kontraktu wejścia
  (`tests/Functional/Shared/InputContract`, `*Cases.php`). Nowe pole tekstowe treści (`string` bez `enum` i formatu
  `uuid`, `date-time`, `date`, `binary`; `email` też; pole bez `type`, obiekt albo lista bez opisu składowych) albo
  parametr `q` dostaje wiersz w `TextRows` (`*TextRows.php`) albo wpis z powodem w `TextFieldExceptions`. Pilnują
  `ClosedInputListTest` i `ClosedTextFieldListTest`.
- Treść żądań panelu z wszystkimi kluczami wymaganymi czyta `#[RequiredKeysBody]`; każde pole klasy żądania ma
  `Assert\Sequentially` (`docs/features/api-input-contract/spec.md`). Wyjątki: kody rabatowe (`DiscountCodeBodyReader`)
  i metody dostawy (`#[ExistingDeliveryMethod]`).
- Autoryzacja: JWT z Keycloak, sprawdzany wystawca. `/api/v1/admin/...` tylko realm `backoffice` (`Staff`), reszta
  tylko realm `shop` (`Customer`); bez wspólnej klasy `User`. Token konta demo: `e2e/support/kc_login.py`.
- Uprawnienia pracownika to klucze `PermissionCatalog` (`docs/features/staff-rbac/spec.md`), czytane raz na żądanie;
  superadministrator to rola realmu `admin` i ma wszystkie. Trasa panelu ma `#[IsGranted(PermissionCatalog::…)]`
  (`PermissionVoter`, tylko bez podmiotu) i wpis na zamkniętej liście `AdminRouteAccessTest`; `access_control` wymaga
  `ROLE_STAFF` (choć jedno uprawnienie) poza `GET`/`HEAD /api/v1/admin/me`. Voter modułu tylko dla sprawdzenia
  zależnego od obiektu albo stanu (`OrderVoter`: przejście zamówienia). Klient: tylko własne dane (właściciel = `sub` z tokena, nigdy
  parametr); cudzy i nieznany zasób to ten sam 404; tokeny porównuje `hash_equals`. Zmiany z panelu zapisują `sub`.
- Błędy RFC 9457. Wyjątek z typem do rozróżniania maszynowego implementuje `TypedProblem` (stała `TYPE`, format
  `tag:piotrp321.github.io,2026:shop/problems/<przyczyna>`); nowy typ dopisz do `enum` schematu konfliktu swojego
  contextu w OpenAPI. Dane dla klienta niesie `ExtendedProblem`.
- `detail` ma tylko wyjątek projektu ze znacznikiem z `App\Shared\Domain\Exception` (`NotFound` 404, `Conflict` 409,
  `InvalidInput` 422, goły `ProblemException` 422); `Unavailable` to 503 bez `detail`. Domena nie zna statusów HTTP:
  mapowanie tylko w `ExceptionStatus::of()`. Komunikat bez danych wewnętrznych i wejścia użytkownika. Szyny mają
  `unwrap_exceptions: true` (worker dostaje `HandlerFailedException`, na którym opierają się ponowienia i `failed`).
- Operacje nieidempotentne (złożenie zamówienia, rozpoczęcie płatności, przyjęcie magazynowe, utworzenie obiektu
  w panelu: wspólne `AdminCreations`, `docs/features/admin-idempotency/spec.md`) wymagają
  `Idempotency-Key` (brak lub zły format: 400); powtórzenie z tym samym kluczem i treścią zwraca 200 zamiast 201, ten
  sam klucz z inną treścią albo dla innego zasobu to 409 bez danych zasobu. Dostęp sprawdzany przed powtórzeniem.
- Rate limiting (`docs/features/hardening/spec.md`, `docs/features/abuse-limits/spec.md`): każdy limiter w `prod`
  i `dev` ma `lock_factory: rate_limiter.lock_factory`. Trasa wskazuje limiter przez `RateLimit::ROUTE_DEFAULT`
  i `RateLimit::KEY_ROUTE_DEFAULT`; nowa trasa z limitem ma 429 w OpenAPI; każda nowa publiczna trasa zapisu bez
  logowania dostaje limiter i test prób obejścia. Redis niedostępny: bez limitu (fail open). Adres klienta tylko
  z `ClientIp::of(Request)`. Redis w API: wyłącznie `rate_limiter.redis_connection` albo `rate_limiter.redis_dsn`,
  nigdy własny DSN trwały z innymi timeoutami. Po zmianie konfiguracji usuń `var/cache/test*` (`APP_DEBUG=0`).
- Tryb worker FrankenPHP (`API_PHP_MODE`, `classic` wyłącza): usługa ze stanem żądania implementuje `ResetInterface`
  albo ma tag `kernel.reset`; pole statyczne i stała tylko z wartością niezależną od żądania; nie trzymaj w usłudze
  obiektu z połączenia dłużej niż żądanie (`RequestIsolationInOneKernelTest`).
- Połączenie PostgreSQL wątku FrankenPHP jest trwałe: ścieżka HTTP nie zostawia stanu sesji i bierze blokady
  transakcji (`pg_*_xact_lock`), nie sesji.
- Pliki: Flysystem na Garage (prywatny bucket), nigdy lokalny dysk kontenera; oryginałów nic nie usuwa.
- Sklep czyta indeks tylko przez alias `products-published`; zapis dokumentu robi tylko `ProductIndexing`
  (`external_gte`); klienci Elasticsearcha są na liście `ElasticsearchClientUsersTest`.
- Webhooki zewnętrzne: weryfikacja podpisu i deduplikacja po identyfikatorze zdarzenia. HSTS należy do ingressu.

## Infrastruktura

- Varnish (`infra/varnish/default.vcl`) przed API stoi tylko przed publicznymi odczytami `GET` katalogu z listy ścieżek
  w VCL (strony sklepu: `docs/features/frontend-cache/spec.md`); TTL tylko z `Cache-Control`, odpowiedź pod `/api/v1`
  bez `public` dostaje `private, no-store`. Tagi xkey: nazwy tylko z `CacheTags`, nagłówek ustawia `CacheTagger::tag()`. Nowy publiczny endpoint katalogu = ścieżka w VCL, jawny
  `Cache-Control`, tagi, `PublicReadErrorCacheSubscriber::ROUTE_DEFAULT` na trasie i unieważnianie po zmianie danych
  (zdarzenie i konsument wołający `StorefrontCache`). Zmiana produktu widoczna w sklepie unieważnia wyłącznie
  `StorefrontCatalogCache::invalidateProducts()` po zapisie w indeksie (listingi dopiero wtedy pokazują zmianę).
- Sentry (`docs/features/sentry/spec.md`): jeden kanał na źródło, jeden błąd to jedno zdarzenie; nowe zgłaszanie idzie
  istniejącym kanałem. Nowy format danych klienta w logach albo wyjątkach wymaga wzorca w `SentryEventFilter::MASKS`
  i w Alloy (`infra/k8s/argocd/apps/monitoring.yaml`, korpus `infra/k8s/tests/log-corpus`) w tym samym PR; test filtra
  ma kopię wierszy korpusu `api.log` i `postgres.log`.
- Każdy transport Messengera poza `failed` konsumuje któryś worker (test chartu); nowy transport: compose i chart
  w tym samym PR (skill `messaging`). Handler czekający na Elasticsearch sekundy albo minuty działa na `indexing.bus`
  bez `doctrine_transaction` (skill `search`).
- Migracji, która jest już w `develop`, nie edytujesz: zmiana to nowa migracja. Migrację, której nie ma jeszcze
  w `develop`, poprawiasz na gałęzi epiku, bez migracji naprawczej.
- Migracje nie wołają kodu aplikacji. Zmiana struktury danych ma migrację wyłącznie schematu (z danymi referencyjnymi,
  których schemat wymaga, np. wiersz magazynu głównego), bez kopii, synchronizacji i naprawy danych: dane demo odtwarza
  generator albo seed.
  Dwa wzorce ciągłości działania (indeks `CONCURRENTLY`, CHECK `NOT VALID` z osobnym `VALIDATE`) służą ciągłości działania i nie są obowiązkowe: stosuj je, gdy zwykła migracja na dużej
  tabeli (`ordering_order`, `catalog_product`, `inventory_stock_item`) trwałaby na danych serwera demo dłużej, niż
  można przyjąć jako przestój, albo gdy wymaga tego zadanie. Migracji z `develop` nie
  przerabiamy. Wykonanie wzorców (migracja nietransakcyjna z `CONCURRENTLY` odporna na ponowienie Joba `migrate`,
  CHECK `NOT VALID` z późniejszym `VALIDATE`) z wzorami w repo: skill `persistence`.
- Listy panelu (`docs/features/admin-features/spec.md`): kursor keyset niosący klucz sortu, `sort` z zamkniętą listą
  kluczy. Nowy filtr listy wchodzi w tym samym PR do jej eksportu CSV i stosuje go to samo zapytanie
  (`docs/features/csv-transfer/spec.md`, E1; pilnuje `ExportDefinitionsCompletenessTest`). Nowy klucz sortu = nowy indeks w migracji nietransakcyjnej, `#[ORM\Index]` w rekordzie i test planu
  pierwszej strony bez węzła `Sort` (skill `persistence`). Licznik to `BoundedCounter`, wołany tylko na pierwszej
  stronie z następną. Liczba produktów nigdy nie jest `count(*)` (szacunek `pg_class.reltuples`).
- Limity czasu bazy ustawia middleware DBAL `Shared\Infrastructure\Persistence\Timeout`. Nowy endpoint o koszcie
  rosnącym z rozmiarem tabeli dopisuje się do `app.database_timeouts.long_routes` w `config/services.yaml` i do
  inwentarza w `docs/features/runtime-config/spec.md`. Zapytanie przerwane limitem (`57014`) to 503 z `Retry-After`.
- Obraz `prod` (`apps/api/Dockerfile`): bez Composera, gita, SPX i pakietów dev; `dev` jest ostatnim etapem. Zmiana `.dockerignore` albo nowy katalog z kodem potrzebnym w `prod` wymaga sprawdzenia, że
  `docker build --target prod apps/api` się udaje i obraz odpowiada na `/health`.

## Wiadomości

Transporty Doctrine używają serializera PHP; `unserialize` nie woła konstruktora (w `final readonly` dodane pole
zostaje niezainicjalizowane); „pola dodawaj jako opcjonalne” działa tylko dla JSON (`events`).
`MessageVersionCompatibilityTest` dekoduje zapisy z `tests/Fixtures/MessageSerialization`: każda klasa z `routing`
w `messenger.yaml` i każda implementacja `DomainEvent` ma tam zapis (nowa klasa dopisuje go w tym samym PR; zapis
usuwa się z handlerem; celowa zmiana kształtu wymienia zapis).

## Testy

Zakres proporcjonalny do ryzyka: przypadek ma jeden test na właściwym poziomie.
- Reguły domeny: jednostkowe. Handler „wczytaj, sprawdź, zapisz” przez endpoint. Infrastruktura: integracyjne na
  prawdziwych usługach. Endpoint: funkcjonalny dla ścieżki głównej, braku autoryzacji i błędnych danych. Dane przez
  fabryki (Foundry).
- Handler, który po sprawdzeniu woła port zewnętrzny, ma test deterministycznego przeplotu (konkurent zatwierdza
  między sprawdzeniem a blokadą; wzór `StartPaymentReplayRaceTest`) z asercją na wywołaniach fałszywego portu.
- Testy współbieżności forkują uczestników (`ConcurrentCommands`, `ParallelProcesses`); rodzic woła przed forkiem
  `gc_collect_cycles()` (inaczej dziecko dziedziczy np. połączenie AMQP i `Kernel::shutdown()` czeka ~30 s).
- Limity i czasy w testach: `App\Tests\Support\Monotonic::seconds()`, nigdy `microtime()`.
- Testy kolejek na kernelu `test_messaging`: skill `messaging`. Testy kont Keycloak używają tymczasowych realmów
  (`KeycloakTestRealms`), nigdy `shop` i `backoffice`.
- `make test` czyści (`TRUNCATE`, `TEST_TABLES` w Makefile) tabele generatora w `shop_test` przed każdą suitą. Nowa
  tabela generatora i każda tabela z kluczem obcym do tabel tej listy trafia do niej (bez `CASCADE`).
