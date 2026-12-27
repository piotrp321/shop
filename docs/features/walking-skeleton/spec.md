# Walking skeleton

Pierwszy krok zakresu MVP. Szkielet przeprowadza najcieńszy działający kawałek przez każdą warstwę systemu:
wszystkie usługi startują jedną komendą, klient i pracownik logują się przez Keycloak, lista produktów ze
zdjęciami przechodzi drogę Postgres → outbox → RabbitMQ → Elasticsearch → API → sklep (obrazy z Garage przez
imgproxy), a fronty rozmawiają z API wyłącznie przez klientów TS wygenerowanych z OpenAPI.

## Cel i kryteria sukcesu

Na czystym klonie repozytorium, z zainstalowanym tylko Dockerem:

1. `make up` stawia cały stos i kończy się dopiero, gdy wszystkie usługi są zdrowe.
2. `make seed` ładuje dane demo (191 produktów sport/outdoor z 1012 wariantami w drzewie kategorii, 37 zdjęć)
   i kończy się, gdy indeks w Elasticsearch jest zgodny z Postgresem. Kolejno: `catalog:seed-demo`,
   `pricing:seed-demo`, `ordering:seed-demo`, `inventory:seed-demo`, `catalog:reindex` (indeks z cenami
   i dostępnością; zdarzenia cen i stanów ze źródła `seed` nie reindeksują produktów) i `storefront:cache:purge-all`.
   Błąd kroku przerywa `make seed`.
3. Sklep pokazuje drzewo kategorii i siatkę produktów ze zdjęciami (WebP z imgproxy). Kliknięcie kategorii
   zawęża listę razem z podkategoriami.
4. Klient loguje się w sklepie (realm `shop`), może się zarejestrować z weryfikacją e-mail (Mailpit), widzi
   „Zalogowany jako …” i może się wylogować.
5. Pracownik loguje się w panelu hasłem i TOTP (realm `backoffice`) i widzi dashboard na prawdziwych danych z API.
   Sekcję „Stan systemu” widzi tylko pracownik z uprawnieniem `system.status.view`.
6. `make check`, `make test` i `make e2e` przechodzą dla wszystkich aplikacji. Lekkie CI w GitHub Actions
   przechodzi na PR.

Kolejne kroki MVP mają tylko dokładać contexty i ekrany, bez przebudowy infrastruktury.

## Poza zakresem

Varnish, koszyk, zamówienia, płatności, stany magazynowe, ceny i stawki VAT (Pricing), zarządzanie katalogiem
w panelu i upload zdjęć, wyszukiwanie pełnotekstowe, strona produktu, SEO poza metadanymi strony katalogu (JSON-LD, sitemap, adresy
kategorii `/<ścieżka>`), docelowy projekt wizualny sklepu, correlation ID, rate limiting w API, deployment.

## Środowisko uruchomieniowe

### Usługi

Stos jest zdefiniowany w `infra/docker-compose.yml`, dołączanym (`include`) przez `compose.yaml` w korzeniu repo,
więc `docker compose` działa z korzenia i czyta `.env` z korzenia. Wersje główne poniżej, dokładne wersje obrazów
są przypięte w pliku compose, a wersje Elasticsearch i Keycloaka w `infra/elasticsearch/Dockerfile` i `infra/keycloak/Dockerfile`.

| Usługa | Obraz | Rola | Health check |
|---|---|---|---|
| `postgres` | PostgreSQL 18 | bazy `shop`, `shop_test` (API, właścicielem jest rola `shop`) i `keycloak` | `pg_isready` |
| `redis` | Redis 8 | sesje sklepu; sonda w dashboardzie | `redis-cli ping` |
| `elasticsearch` | Elasticsearch 9 z wtyczką `analysis-stempel` (własny obraz z `infra/elasticsearch/Dockerfile`: oficjalny obraz + `elasticsearch-plugin install --batch analysis-stempel`, budowany przez `build` w compose), jeden węzeł, security wyłączone lokalnie, `ES_JAVA_OPTS=-Xms512m -Xmx512m` | indeks `products` | `_cluster/health` (yellow lub green) |
| `rabbitmq` | RabbitMQ 4 z wtyczką management | transport `events` Messengera; vhost `/` dla dev, vhost `test` dla testów. Hook `post_start` usługi odbiera użytkownikowi aplikacji tag `administrator` (zostają `management` i `policymaker`: odczyt kolejek i sond oraz polityki kolejek, których używa test relaya, bez zarządzania użytkownikami, vhostami i uprawnieniami; w klastrze samo `management`) i zakłada vhost `test` | `rabbitmq-diagnostics ping` jako użytkownik `rabbitmq` (sonda jako root tworzy na świeżym wolumenie `.erlang.cookie`, którego serwer nie może odczytać) |
| `keycloak` | Keycloak 26 z motywami logowania (własny obraz z `infra/keycloak/Dockerfile`, budowany przez `build` w compose), `start-dev --import-realm`, baza `keycloak` w Postgresie, ograniczony heap | realmy `shop` i `backoffice` | `/health/ready` na porcie zarządzania |
| `garage` | Garage 2 | bucket `product-images` (i `product-images-test`) z oryginałami zdjęć | `garage status` (obraz nie ma powłoki ani curl, a admin API `/health` zwraca 503 do czasu zastosowania układu przez `garage-init`) |
| `garage-init` | Garage 2 (jednorazowy) | idempotentnie: układ węzła, import klucza z `.env.local`, buckety, uprawnienia | kończy się kodem 0 |
| `imgproxy` | imgproxy 3, źródło S3 → Garage | przetwarzanie obrazów na żądanie | `imgproxy health` |
| `mailpit` | Mailpit | SMTP dla realmu `shop` (weryfikacja e-mail, reset hasła) | `/readyz` |
| `api` | własny obraz FrankenPHP, PHP 8.5, target `dev` (z SPX) | HTTP API | `GET /health` |
| `worker` | obraz z tego samego Dockerfile i targetu co `api`, własny katalog cache (`APP_CACHE_DIR=/tmp/cache`) | `messenger:consume events --time-limit=86400 --memory-limit=192M`: zdarzenia RabbitMQ (relay outboxa: `worker-relay`, e-maile: `worker-notifications`) | proces konsumenta działa |
| `worker-payments`, `worker-scheduled`, `worker-jobs` | ten sam obraz co `worker` i `api`, własne katalogi cache, zależą tylko od `api` (nie czekają na RabbitMQ) | `messenger:consume` odpowiednio `payment_simulator`, `scheduled promotions` i `jobs` z `--time-limit=86400 --memory-limit=192M`: komendy czekające w Postgresie | proces konsumenta działa |
| `store` | Node 24, `next dev` | sklep | `GET /` |
| `admin` | Node 24, `vite dev` | panel | `GET /` |
| `e2e` | obraz Playwright, profil `e2e` | testy E2E i pomiar Lighthouse, uruchamiany tylko przez `make e2e` i `make lighthouse` | — |

Aplikacje zależą od usług przez `depends_on: condition: service_healthy`. `make up` używa `docker compose up -d --wait` dla wszystkich usług poza workerami. Potem uruchamia krok inicjalizacji (niżej) i dopiero na końcu workery (`LAST` w `Makefile`), bo bez migracji nie ma tabel transportów. Workery są tworzone od nowa przy każdym `make up` (`--force-recreate`), więc działają na kodzie i konfiguracji skompilowanych przez `init`. Każdy ma własny katalog cache poza bind mountem: gdy `api` przebudowuje kontener DI we wspólnym `var/cache` (po zmianie kodu), usuwa pliki, które długo działający worker wczytuje leniwie, a worker kończy się błędem na pierwszej wiadomości, której nie przetworzy przed `redeliver_timeout` (300 s).

Obraz API zawiera rozszerzenia `pdo_pgsql`, `amqp`, `redis`, `intl`, `opcache`, `pcntl` (worker kończy bieżącą
wiadomość i zatrzymuje się na SIGTERM), a target `dev` dodatkowo SPX.
Entrypoint `api` w trybie dev instaluje tylko zależności, jeśli zmienił się lock.

### Inicjalizacja bazy i indeksu

Migracje i indeks Elasticsearch nie powstają przy starcie kontenera (`api` ani workery). Robi to osobny,
idempotentny krok, uruchamiany jawnie:

| Gdzie | Krok |
|---|---|
| lokalnie | `make up` po starcie usług, a przed startem workerów, wywołuje `make -C apps/api init`: `doctrine:migrations:migrate` i `catalog:search-index:setup` |
| testy na usługach stosu | `make -C apps/api init-test`: te same komendy w środowisku `test` (baza `shop_test`, alias `test_products`), przy czym indeks testowy powstaje od nowa (`catalog:search-index:setup --recreate`); cel `test` api wywołuje go przed testami |
| CI | usługi potrzebne testom startują przed `make -C apps/api test`, który sam wywołuje `init-test` |
| wdrożenie (Kubernetes) | osobny Job z tymi samymi komendami co `init`, przed wdrożeniem nowej wersji aplikacji |

`node_modules` i `vendor` są w wolumenach Dockera. Obrazy `store` i `admin` mają `node_modules` zainstalowane
z `package-lock.json` z chwili budowania. Docker kopiuje je do pustego wolumenu przy jego utworzeniu, więc świeży
stos (CI) startuje bez `npm ci`. Kontener uruchamia `npm ci`, gdy `package-lock.json` jest nowszy od instalacji.
Istniejący wolumen zachowuje swoją zawartość. Healthchecki usług sprawdzają stan co sekundę w okresie startu
(`start_interval`), więc `make up` i zależności widzą usługę gotową od razu, a nie przy następnym zwykłym
sprawdzeniu.

CI pobiera obrazy `api`, `store`, `admin` i `e2e` z GitHub Container Registry
(`ghcr.io/piotrp321/shop-<obraz>`, pakiety publiczne). Tagiem jest skrót treści plików, z których obraz powstaje
(`.github/scripts/ghcr-image.sh key`). Obraz, którego rejestr jeszcze nie ma, bo zmienił się jego Dockerfile albo
lock, CI buduje z cache GitHub Actions i wypycha, więc następny przebieg już go pobiera. Z rejestru pobiera wyłącznie
przebieg PR do `develop` (`quick`): tag w rejestrze może wypchnąć każdy przebieg workflowu repozytorium, także kod PR, więc
przebiegi, od których zależy `main` i wdrożenie (PR do `main`, push na `main`, przebieg ręczny, `demo-data.yml`
i `store-checks.yml`), budują wszystkie obrazy z cache GitHub Actions (`GHCR_PULL` w `ghcr-image.sh`). Obrazy `elasticsearch`
(oficjalny obraz z wtyczką, `infra/elasticsearch/Dockerfile`) i `keycloak` (oficjalny obraz z motywami logowania,
`infra/keycloak/Dockerfile`) nie trafiają do rejestru: oba joby budują je przez compose w tle, obok budowy obrazów aplikacji. Lokalnie `make up` nadal buduje obrazy samo.

### Adresy: przeglądarka i kontenery

- Przeglądarka używa `http://localhost:<port>`. Kontenery rozmawiają ze sobą po nazwach usług.
- Keycloak: `KC_HOSTNAME=http://localhost:${KEYCLOAK_PORT}` i `KC_HOSTNAME_BACKCHANNEL_DYNAMIC=true`. Wystawca
  tokenów (`iss`) jest zawsze adresem publicznym, a API i serwer sklepu pobierają discovery, JWKS i wymieniają
  kod na token przez `http://keycloak:8080`.
- API sprawdza `iss` z publicznym adresem Keycloak i buduje adresy obrazów z publicznym adresem imgproxy.
  Adresy Keycloak dostaje z env: `KEYCLOAK_PUBLIC_URL` (wystawca) i `KEYCLOAK_INTERNAL_URL` (discovery i JWKS).
- Domyślne porty na hoście: sklep 3000, panel 5173, API 8000, Keycloak 8080, imgproxy 8081, Mailpit 8025,
  RabbitMQ management 15672. Każdy port jest zmienną w `.env` i jest wystawiony tylko na `127.0.0.1`.

### Profile i sekrety

- `.env` (w `.gitignore`) to lokalny profil Compose: `COMPOSE_PROJECT_NAME` i porty. Dzięki temu w osobnych
  worktree może działać kilka stosów naraz. Wszystkie zmienne mają wartości domyślne w compose i są opisane
  w `.env.example`.
- `.env.local` (w `.gitignore`) zawiera sekrety lokalne. Tworzy go `infra/scripts/init-env.sh` przy pierwszym
  `make up`, jeśli plik nie istnieje: klucz i sól imgproxy, klucz dostępu i sekret Garage, sekret klienta `store`,
  sekret sesji sklepu, hasło administratora Keycloak, hasła do Postgresa (superużytkownik, role `keycloak` i `shop`)
  i RabbitMQ. Gdy plik istnieje, skrypt sprawdza, że ma wszystkie klucze; brakujący klucz kończy `make up` błędem
  z jego nazwą i instrukcją odtworzenia stosu (usunąć `.env.local` i wolumeny projektu Compose). Skrypt niczego
  nie dopisuje, bo nowy sekret zwykle wymaga też nowego wolumenu (np. rola `shop` w Postgresie).
- Usługi, które potrzebują sekretów, wczytują go przez `env_file: {path: .env.local, required: true}`.
  Plik compose nie podstawia sekretów przez `${...}`. Brak pliku kończy się błędem Compose, a nie pustą wartością.
- Lokalnie jeden `.env.local` trafia do wszystkich usług, które potrzebują sekretów. Podział sekretów per usługa
  (np. klucz i sól imgproxy tylko dla `api` i `imgproxy`) obowiązuje przy wdrożeniu (Kubernetes), nie lokalnie.
- W repo nie ma żadnego sekretu. Hasła i sekrety TOTP kont demo są jawnymi danymi demo opisanymi w `docs/development.md`.

### Wymagania sprzętowe

`docs/development.md` podaje minimalną i zalecaną ilość pamięci dla Docker Desktop, zmierzoną przez `docker stats`
po `make up`, `make seed` i `make e2e`.

### Makefile

Wszystkie cele uruchamiają komendy przez zmienną `RUN ?= docker compose exec`. CI nadpisuje ją na
`docker compose run --rm --no-deps -T`, więc analiza statyczna i testy, które nie potrzebują usług, działają bez
całego stosu.

| Makefile | Cele |
|---|---|
| główny | `up`, `down`, `logs`, `ps`, `seed`, `check`, `test`, `e2e`, `e2e-check`, `lighthouse`, `api-client`, `keycloak-reset` |
| `apps/api` | `check` (`phpstan`, `deptrac`, `cs-check`), `cs-fix`, `test`, `test-unit`, `init`, `init-test`, `migrate`, `migration`, `openapi`, `shell` |
| `apps/store` | `check` (`lint`, `typecheck`), `test`, `test-unit`, `shell` |
| `apps/admin` | `check` (`lint`, `typecheck`), `test`, `shell` |

- Główne `check` i `test` uruchamiają cele wszystkich trzech aplikacji.
- `test` uruchamia wszystkie testy aplikacji, także te, które potrzebują usług stosu. `test-unit` nie wymaga żadnej
  usługi.
- `e2e` wymaga wcześniejszego `make up` i `make seed`.
- `e2e-check` sprawdza typy pakietu `e2e` (`tsc --noEmit` w obrazie `e2e`, bez usług stosu) i uruchamia testy `node --test`
  skryptu median Lighthouse (`e2e/lighthouse/summary.test.mjs`). Nie wchodzi w `check`, bo wymaga obrazu Playwright;
  uruchamia go job `e2e` w CI.
- `lighthouse` mierzy Lighthouse'em trzy strony sklepu (`/`, `/turystyka/biwak/namioty`, `/p<publicId>-namiot-turystyczny-norvane-biwak-2`),
  po 3 przebiegi w profilu mobilnym, w kontenerze `e2e` (`e2e/lighthouse`). Wymaga stosu ze sklepem w trybie produkcyjnym
  (`STORE_MODE=production make up` i `make seed`): tryb czyta z działającego kontenera `store`, a w innym trybie albo przy
  zatrzymanym sklepie kończy się komunikatem, bez pomiaru. Raporty, `manifest.json` i `medians.md` (mediany SEO, Performance,
  LCP, CLS i TBT) są w `e2e/lighthouse-results/` (poza gitem). Blokuje tylko wynik SEO (mediana każdego adresu ≥ 0,9);
  progi Performance, LCP, CLS i TBT ostrzegają. Opis: `docs/features/lighthouse/spec.md`.
- `e2e`, `e2e-check` i `lighthouse` przyjmują dodatkowe flagi `docker compose run` w zmiennej `E2E_FLAGS` (CI przekazuje `-T`, bo nie ma terminala).
- `keycloak-reset` usuwa bazę `keycloak` i restartuje Keycloak, który importuje realmy od nowa.

## Keycloak

Realmy są w `infra/keycloak/realms/shop.json` i `infra/keycloak/realms/backoffice.json`, importowane przy starcie,
gdy realmu jeszcze nie ma. Adresy (`${STORE_URL}`, `${ADMIN_URL}`) i sekret klienta (`${STORE_CLIENT_SECRET}`)
są placeholderami podstawianymi przez Keycloak z env.

| | realm `shop` | realm `backoffice` |
|---|---|---|
| Klient OIDC | `store`: confidential, Authorization Code + PKCE S256, tylko standard flow | `admin`: public, Authorization Code + PKCE S256, tylko standard flow |
| Przekierowania | `${STORE_URL}/auth/callback`; po wylogowaniu `${STORE_URL}/` | `${ADMIN_URL}/auth/callback`; po wylogowaniu `${ADMIN_URL}/`; web origin `${ADMIN_URL}` |
| Audience w access tokenie | `shop-api` (mapper audience) | `backoffice-api` (mapper audience) |
| Rejestracja | włączona, login e-mailem, weryfikacja e-mail wymagana; formularz bez hasła (e-mail, imię, nazwisko), hasło klient ustawia po otwarciu linku z e-maila weryfikacyjnego i dopiero wtedy jest zalogowany | wyłączona |
| Reset hasła | włączony | wyłączony |
| SMTP | `mailpit:1025`, nadawca `sklep@example.com` | brak |
| 2FA | brak | przepływ `browser-totp` z Conditional OTP Form: kod od każdego konta bez roli `totp-exempt` (konto bez TOTP konfiguruje je przy logowaniu); polityka TOTP: SHA1, 6 cyfr, 30 s; globalny obowiązek i wyjątek konta zmienia panel (`docs/features/admin-totp/spec.md`) |
| Sesja SSO | bezczynność 30 min; z „zapamiętaj mnie” bezczynność 30 dni | bezczynność 15 min, maksymalnie 8 h |
| Blokada kont (brute force) | czasowa po 10 błędnych hasłach (1–15 min), obok limitu logowań na adres IP na ingressie | czasowa po 10 błędnych hasłach (1–15 min), obok limitu logowań na adres IP na ingressie |
| Role | brak | rola realmu `admin` (superadministrator); role pracowników zna Shop (`docs/features/staff-rbac/spec.md`) |

Konta demo:

| Realm | Login | Rola Shop | Uwagi |
|---|---|---|---|
| `shop` | `jan.kowalski@example.com` | — | e-mail zweryfikowany |
| `shop` | `anna.nowak@example.com` | — | e-mail zweryfikowany |
| `backoffice` | `admin` | superadministrator (rola realmu `admin`) | hasło + wgrany sekret TOTP |
| `backoffice` | `support` | Obsługa klienta | hasło + wgrany sekret TOTP |
| `backoffice` | `warehouse` | Magazyn | hasło + wgrany sekret TOTP |
| `backoffice` | `marketing` | Marketing | hasło + wgrany sekret TOTP |

Sekrety TOTP są stałe i jawne. `docs/development.md` podaje dla każdego konta hasło i sekret w base32 oraz wzór URI `otpauth://` do zeskanowania
w aplikacji uwierzytelniającej. W realmie sekret jest zapisany jako zwykły tekst (`demo-totp-<konto>`), a base32 to jego kodowanie.

## API (`apps/api`)

### Moduły

| Moduł | Domain | Application | Infrastructure | UI |
|---|---|---|---|---|
| `Catalog` | `Category`, `Product`, value objecty, zdarzenie `ProductCreated`, interfejsy repozytoriów | komendy `CreateCategory`, `CreateProduct`; zapytania `ListProducts`, `GetProductByPublicId`, `GetCategoryTree`, `GetCatalogStatistics`; handler zdarzenia `IndexProduct`; zapis produktu do indeksu `ProductIndexing`; przebudowa indeksu `ProductSearchIndexRebuilder`; porty `ProductSearch`, `ProductIndexer`, `ProductSearchSource`, `ProductOfferFacts` (adapter w Cart), `Clock`, `SearchIndexMaintenance`, `SearchIndexRebuildLock`, `ProductImageStorage`, `ImageUrlGenerator`, `DemoCatalogSource`, `CatalogReset`; ładowanie danych demo `DemoCatalogLoader` (przez `command.bus`); lista rozmiarów `ImageSize` | Doctrine (rekordy z atrybutami), adapter Elasticsearch, Flysystem → Garage, generator podpisanych adresów imgproxy, źródło danych demo z `catalog.yaml` (parsowanie, rozwijanie szablonów, UUID v5) i `CatalogReset` | `GET /api/v1/products`, `GET /api/v1/products/{publicId}`, `GET /api/v1/categories`, komendy konsoli |
| `Customer` | — | interfejs `AuthenticatedCustomer` (klient z tokena) | `CustomerUser` (implementuje `AuthenticatedCustomer`) i `CustomerUserProvider` (z tokena realmu `shop`) | `GET /api/v1/me` |
| `Backoffice` | — | zapytanie `GetDashboard`; porty `CatalogStatistics`, `SystemHealth`, `MessagingStatistics`; interfejs `AuthenticatedStaffMember` (pracownik z tokena) | `StaffUser` (implementuje `AuthenticatedStaffMember`) i `StaffUserProvider` (z tokena realmu `backoffice`), adaptery portów | `GET /api/v1/admin/me`, `GET /api/v1/admin/dashboard` |
| `Shared` | interfejs `DomainEvent` (`occurredAt()`), port `DomainEventPublisher`, interfejsy-znaczniki wyjątków `ProblemException`, `NotFound`, `Conflict`, `InvalidInput` | — | konfiguracja szyn Messengera, przekaźnik outboxa, problem details, nagłówki cache, `GET /health`, sondy usług | — |

`Backoffice` to moduł funkcji panelu, a nie context domenowy: pracownik nie ma własnego modelu, tożsamość
pochodzi z tokena, a uprawnienia z bazy (`docs/features/staff-rbac/spec.md`).

Reguły Deptrac:

- Klasy wbudowane PHP (rdzeń i rozszerzenia, np. `\DateTimeImmutable`, `\InvalidArgumentException`) są dozwolone
  w każdej warstwie, także w `Domain` (warstwa `Native`).
- `Domain` modułu zależy tylko od `Shared\Domain` (poza klasami wbudowanymi PHP). Nie używa żadnego frameworka
  ani biblioteki.
- `Application` zależy od własnego `Domain` i `Shared\Domain`. Może używać atrybutów i interfejsów Symfony
  Messenger (warstwa `Vendor`).
- `Infrastructure` i `UI` zależą od własnego `Application` i `Domain` oraz `Shared\Domain` i `Shared\Infrastructure`.
- Jedyna dozwolona zależność między modułami: `X\Infrastructure` → `Y\Application` (np. adapter portu
  `CatalogStatistics` w `Backoffice` woła zapytanie `GetCatalogStatistics` z `Catalog`). Nikt nie importuje
  cudzego `Domain`.

### Model Catalog

**`Category`** (agregat)
- `CategoryId` (UUID), `CategoryName` (niepusta, do 100 znaków), `CategorySlug`, `parentId` (`?CategoryId`),
  `CategoryPath`.
- `CategorySlug`: format: małe litery `a-z`, cyfry, pojedyncze myślniki, bez myślnika na początku
  i końcu, 1–60 znaków. Slug jest unikalny wśród rodzeństwa (także wśród korzeni), nie globalnie: pilnuje tego
  `CreateCategory` (`CategorySlugTaken`, 409) przez `CategoryRepository::slugTakenAmongSiblings`, a w bazie unikalne
  indeksy (wyścig zapisu `save()` zamienia na `CategorySlugTaken`).
- Drzewo jako lista sąsiedztwa (`parent_id`) będąca źródłem prawdy oraz zmaterializowana ścieżka do zapytań
  o poddrzewo. Ścieżka to identyfikatory od korzenia do kategorii włącznie, w bazie jako tekst
  `/<id-korzenia>/…/<id>/` z indeksem `text_pattern_ops`. Poddrzewo: `path LIKE '/…/<id>/%'`.
- Tworzenie: `Category::createRoot(id, name, slug)` albo `Category::createChild(id, name, slug, parent)`. Ścieżkę
  liczy domena z ścieżki rodzica.
- Odtworzenie z zapisanego stanu: `Category::reconstitute(id, name, slug, parentId, path)`. Odrzuca stan niespójny:
  ścieżka nie kończy się własnym id, rodzic nie jest przedostatnim elementem ścieżki albo korzeń ma rodzica.

**`Product`** (agregat)
- `ProductId` (UUID), `ProductName` (niepusta, do 200 znaków), `ShortDescription` (do 500 znaków, może być pusty), `ProductCategories`, `TaxCategory`,
  `ProductImages`, `ProductVariants` (osie `VariantAxes` i warianty `ProductVariant`; opis w `docs/features/variants/spec.md`,
  sekcja „Catalog”).
- `ProductCategories`: dokładnie jedna kategoria główna i najwyżej 10 dodatkowych, wszystkie jako
  `CategoryId`. Kategoria nie powtarza się na liście, a główna nie jest jednocześnie dodatkową. `all()` zwraca
  główną, a po niej dodatkowe. Kolejność dodatkowych nie ma znaczenia biznesowego.
- `Product` i `Category` to niezależne agregaty. Odwołują się do siebie wyłącznie przez identyfikatory.
- `TaxCategory`: `standard`, `food`, `food_supplement`, `printed_publication`. Produkt ma kategorię podatkową,
  a nie stawkę.
- `ProductImages`: lista `ProductImage` (`ImageKey` – klucz oryginału w magazynie, `alt` niepusty, pozycja).
  `ImageKey` ma postać `originals/<sha256>.<rozszerzenie>`, gdzie rozszerzenie pochodzi z enumu
  `OriginalImageType` (`jpg`, `png`, `webp`, `avif`, `heic`).
  Najwyżej 10 zdjęć, pozycja zdjęcia równa jego indeksowi na liście (ciągła od 0), bez powtórzonego `ImageKey`.
  Pierwsze zdjęcie jest główne.
- `Product::create(...)` zapisuje w agregacie zdarzenie `ProductCreated(productId, occurredAt)`.
- `Product::reconstitute(...)` przyjmuje te same argumenty co `create` i odtwarza produkt z zapisanego stanu bez
  zapisywania zdarzeń.
- Naruszenie niezmiennika value objectu rzuca `\InvalidArgumentException`. To strażnik spójności modelu: dane
  od klienta API waliduje wcześniej warstwa aplikacji.
- Identyfikatory (`CategoryId`, `ProductId`) domena sprawdza formatem UUID w czystym PHP i zapisuje małymi
  literami.

Persystencja:

- `catalog_category`: `id`, `parent_id` (FK), `name`, `slug` (NOT NULL; unikalne indeksy `(parent_id, slug)`
  i częściowy `(slug) WHERE parent_id IS NULL`, bo `NULL` w pierwszym nie koliduje), `path` (tekst z indeksem
  `text_pattern_ops`).
- `catalog_product`: `id`, `public_id` (`BIGINT GENERATED ALWAYS AS IDENTITY`, ograniczenie unikalności), `name`, `short_description`, `primary_category_id`
  (NOT NULL, FK do `catalog_category`, indeks), `tax_category`, `images` (JSONB), `variant_axes` (JSONB), `version`
  (BIGINT NOT NULL).
- `catalog_product_variant`: warianty produktu (`id`, `product_id` FK `ON DELETE CASCADE`, `position`, `option_values`
  JSONB, `values_key`: klucz porównania kombinacji liczony przez domenę i zapisywany przez repozytorium, `NULL`
  w wierszu zapisanym bez niego, którego indeks nie sprawdza; unikalne `(product_id, position)` i
  `(product_id, values_key)`; szczegóły i okno zgodności wersji: `docs/features/variants/spec.md`, „Persystencja”).
- `catalog_product_category`: dodatkowe kategorie produktu. `product_id` (FK do `catalog_product`, `ON DELETE
  CASCADE`) i `category_id` (FK do `catalog_category`), klucz główny (`product_id`, `category_id`) i indeks na
  `category_id` do wyszukiwania produktów po kategorii. Kategoria główna nie trafia do tej tabeli (niezmiennik
  `ProductCategories`). Kolejność kategorii dodatkowych nie jest zapisywana: odczyt zwraca je posortowane po
  `category_id`.
- API łączy się z bazą jako rola `shop`, właściciel baz `shop` i `shop_test`, nigdy jako superużytkownik
  `postgres`. Rolę i bazy tworzy skrypt inicjalizacji Postgresa przy pierwszym starcie pustego wolumenu. Połączenie
  składa się ze zmiennych: `SHOP_DB_HOST`, `SHOP_DB_NAME`, `SHOP_DB_USER` (jawne, w `environment` usługi `api`)
  i `SHOP_DB_PASSWORD` (`.env.local`). Testy używają tej samej roli i bazy `shop_test`.
- Domena nie jest mapowana przez Doctrine. Model persystencji to rekordy `CategoryRecord` i `ProductRecord`
  w `Catalog/Infrastructure/Persistence/Doctrine/Record`, mapowane atrybutami Doctrine, z identyfikatorami jako
  tekst UUID. Rekordy mają relacje między sobą: `CategoryRecord::parent` (ManyToOne do `CategoryRecord`),
  `ProductRecord::primaryCategory` (ManyToOne) i `ProductRecord::additionalCategories` (ManyToMany przez
  `catalog_product_category`). Klucze obce, tabelę łączącą i indeksy tworzy z tego Doctrine. Indeksy kluczy obcych
  tworzone automatycznie przez Doctrine zostają, także pokryty przez klucz główny indeks na
  `catalog_product_category.product_id`. Jedynym elementem schematu spoza mapowania jest klasa operatorów
  `text_pattern_ops` indeksu `path`, dopisana w migracji.
- Agregaty w domenie odwołują się do siebie wyłącznie przez identyfikatory. `DoctrineCategoryRepository`
  i `DoctrineProductRepository` mapują agregat na rekord przy zapisie, a przy odczycie odtwarzają agregat przez
  `reconstitute()`.
- `ProductRepository::save()` zapisuje od razu (flush w transakcji szyny komend) i zamienia naruszenie ograniczenia
  unikalności (SKU wariantu, id wariantu) na błąd domeny (409). Zamknięty po tym błędzie EntityManager nie przechodzi do kolejnego żądania
  ani kolejnej wiadomości.
- `save()` w obu repozytoriach zapisuje agregat jako nowy albo nadpisuje istniejący o tym samym id (upsert).
  Tworzenia pilnują handlery: `CreateCategory` i `CreateProduct` odrzucają istniejące id wyjątkami
  `CategoryAlreadyExists` i `ProductAlreadyExists` (`Conflict`, 409). Gdy dwa równoczesne utworzenia z tym samym id
  oba przejdą sprawdzenie, repozytorium zamienia naruszenie klucza głównego na ten sam wyjątek.
- Handler `CreateProduct` sprawdza, że istnieją wszystkie kategorie produktu (`CategoryNotFound`, 404).
- Wersja produktu (`catalog_product.version`) należy do persystencji, nie do domeny: `Product` jej nie zna.
  Nowy produkt ma wersję 1. Każdy zapis, który zmienia wiersz produktu albo jego kategorie dodatkowe, zwiększa ją
  o 1 w tej samej transakcji. Wersję pilnuje `#[ORM\Version]` na `ProductRecord`. Doctrine nie zwiększa wersji
  przy zmianie wyłącznie kolekcji ManyToMany, więc robi to repozytorium w tej samej transakcji zapytaniem
  `UPDATE catalog_product SET version = version + 1 WHERE id = :id AND version = :expected`. Porównywana jest wersja
  odczytana w tej samej jednostce pracy (`get()`, a potem `save()` w jednym handlerze albo jednej transakcji).
  Zapis, w którym ten odczyt jest nieaktualny (równoległy zapis tego samego produktu), rzuca
  `ProductModifiedConcurrently` (`Conflict`, 409) i nie zmienia ani `catalog_product`, ani
  `catalog_product_category`. Stan odczytany we wcześniejszym żądaniu nie jest wykrywany, bo `Product` nie niesie
  wersji. Ochrona między żądaniami wymagałaby wersji w komendzie i nie jest teraz w zakresie. Dwa różne stany produktu nigdy nie
  mają tej samej wersji.
- Wersja produktu chroni tylko dane z wiersza produktu i jego przypisań do kategorii. Dokument wyszukiwarki nie
  używa jej: jego wersja to znacznik czasu odczytu (opis w „Indeks Elasticsearch”), który obejmuje też ceny
  i dostępność. Zmiana drzewa kategorii (ścieżki, nazwy) nie ma zdarzenia i wymaga pełnej przebudowy indeksu
  (w szkielecie drzewo się nie zmienia).
- Po odtworzeniu bazy z kopii obowiązuje pełna przebudowa indeksu.

Identyfikatory nadaje wywołujący komendę (komendy przyjmują `id`). Domena nigdy nie wylicza identyfikatora
z innych pól. Seed używa UUID v5 ze sluga (opis niżej), przyszłe kontrolery będą nadawać UUID v7.

W szkielecie katalog nie ma edycji ani usuwania, istnieje tylko tworzenie.

### Zdarzenia: outbox → RabbitMQ → handler

Szyny Messengera: `command.bus` (`CorrelationIdMiddleware` i `doctrine_transaction`, szyna domyślna), `query.bus`,
`event.bus` (zdarzenie bez odbiorcy nie jest błędem: `allow_no_handlers`).

Transporty:

| Transport | DSN | Rola |
|---|---|---|
| `outbox` | Doctrine, to samo połączenie co agregaty, `queue_name=outbox` | transactional outbox |
| `events` | AMQP (RabbitMQ), exchange i kolejka `events`, serializer JSON, `confirm_timeout` 5 s, publikacja `mandatory` | dystrybucja zdarzeń do odbiorców |
| `failed` | Doctrine, `queue_name=failed` | wiadomości po wyczerpaniu ponowień |

`outbox` i `failed` dzielą tabelę `messenger_messages`, którą tworzy migracja (`auto_setup=false`). Worker odpytuje
je co sekundę (`use_notify: false`, migracja nie tworzy wyzwalacza NOTIFY). Połączenie
z RabbitMQ składa się ze zmiennych `RABBITMQ_HOST`, `RABBITMQ_USER`, `RABBITMQ_VHOST` (jawne, w `environment`
usług `api` i obu workerów) oraz `RABBITMQ_DEFAULT_PASS` (`.env.local`).

Przepływ:

1. Handler komendy zapisuje agregat i publikuje jego zdarzenia na `event.bus`. Każdy `DomainEvent` jest
   kierowany na transport `outbox`, więc wiersz w outboxie powstaje w tej samej transakcji co agregat.
   Wycofanie transakcji usuwa oba.
2. `worker-relay` konsumuje `outbox`. Jedyny handler z `from_transport: outbox` to przekaźnik, który wysyła to samo
   zdarzenie dalej z `TransportNamesStamp(['events'])`. Transport `events` czeka na potwierdzenie publikacji
   przez brokera (publisher confirms) i publikuje z flagą `mandatory`, więc wiersz outboxa dostaje ack dopiero,
   gdy RabbitMQ skierował wiadomość do kolejki. Sam confirm tego nie mówi: wiadomość bez trasy (brak kolejki albo
   bindingu) broker też potwierdza, ale z `mandatory` najpierw ją zwraca (`basic.return`). Wszystkie transporty AMQP
   tworzy `RoutedAmqpTransportFactory` (dekorator fabryki Symfony), a jego `RoutedAmqpTransport` zamienia zwrot na
   błąd publikacji. Fabryka odrzuca transport AMQP bez `confirm_timeout`, bo zwrot jest odczytywany tylko podczas
   oczekiwania na potwierdzenie. Publikacja, w trakcie której połączenie zostało odnowione, też jest błędem, bo zwrot mógł trafić
   na stary kanał. Nieudana publikacja to wyjątek przekaźnika i ponowienie wiersza outboxa.
   Kolejkę i binding transport deklaruje raz na proces. Gdy znikną, przekaźnik ponawia wiersze, a worker przy
   pobieraniu z `events` kończy się błędem 404; po restarcie (`restart: unless-stopped`) deklaruje je od nowa.
3. `worker` konsumuje `events` (e-maile zamówień: `worker-notifications` z `notifications`). Handlery odbiorców mają
   `from_transport: events`, dla indeksu wyszukiwarki są to
   `IndexProduct` (`ProductCreated`), `RefreshProductOnPriceChange` (`VariantPriceChanged`) i
   `RefreshProductOnStockLevelChange` (`StockLevelChanged`).
4. Każdy handler zdarzenia ma jawny `from_transport`. Przekaźnik nigdy nie działa przy konsumpcji z `events`,
   a odbiorcy nigdy przy konsumpcji z `outbox`, więc nie ma pętli ani podwójnej obsługi.
5. Ponowienia (z domyślnym jitterem ±10 %), potem transport `failed`, gdzie zdarzenie czeka na
   `messenger:failed:retry`:
   - `events`: 10 prób z opóźnieniem 1 s, mnożnikiem 3 i najwyżej 300 s, razem około 26 minut,
   - `outbox`: 200 prób z opóźnieniem 1 s, mnożnikiem 2 i najwyżej 60 s, razem około 3 godzin. Błąd przekaźnika to
     zawsze niedostępny, odrzucający albo niemający trasy broker, więc restart RabbitMQ nie przenosi zdarzeń do
     `failed`.
     Ponowienie to nowy wiersz z późniejszym `available_at`.

Gwarancja dostarczenia to at-least-once. Pobrany wiersz outboxa ma `delivered_at` i zostaje w tabeli do ack.
Gdy przekaźnik padnie po publikacji, a przed ackiem, wiersz wraca po `redeliver_timeout` (300 s; przekazanie trwa
milisekundy plus najwyżej 5 s oczekiwania na potwierdzenie) i zdarzenie trafia
do RabbitMQ drugi raz. Tak samo RabbitMQ doręcza ponownie wiadomość bez ack odbiorcy. Kilka workerów nie bierze
tego samego wiersza (`SELECT … FOR UPDATE SKIP LOCKED`), ale kolejność zdarzeń nie jest gwarantowana.

Zdarzenia niosą tylko identyfikatory i czas. `IndexProduct` deleguje do `ProductIndexing::reindex` (Catalog
Application, poza `command.bus`, bo tylko czyta bazę): bierze znacznik czasu w mikrosekundach, potem czyta aktualny
stan produktu (`ProductSearchSource`) i fakty jego oferty (`ProductOfferFacts`) i zapisuje dokument z tym znacznikiem
jako wersją. Zapis starszego odczytu po nowszym Elasticsearch odrzuca (wynik „przestarzały”), a handler traktuje to
jako obsłużoną wiadomość, bez ponowienia. Handler jest więc idempotentny i niezależny od kolejności zdarzeń.
Błąd przejściowy (`SearchUnavailable`, `OfferFactsUnavailable`) ponawia Messenger według strategii `events`. Błąd
trwały (`SearchIndexError`) i produkt, którego nie da się odczytać (wynik „brak produktu”; katalog nie ma usuwania,
więc to niespójność), kończą się `UnrecoverableMessageHandlingException`: wiadomość od razu trafia do `failed`.

Zmiana ceny i poziomu stanu reindeksuje produkt: `RefreshProductOnPriceChange` (`Pricing_Infrastructure`,
`VariantPriceChanged`) i `RefreshProductOnStockLevelChange` (`Inventory_Infrastructure`, `StockLevelChanged`) to
handlery wsadowe (do 100 zdarzeń). Biorą produkty z Catalog `GetVariants` (`query.bus`, jedno zapytanie), wołają
`ProductIndexing::reindexEach` i potem unieważniają produkty wsadu w cache sklepu (jedno `invalidateTags`). Wariant
nieznany Catalogowi, wynik „brak produktu” i wynik „przestarzały” to zdarzenie obsłużone bez zapisu. Zdarzenie ze źródła `seed` jest obsłużone bez reindeksacji, bo
`make seed` przebudowuje indeks po wszystkich seedach. Błędy jak w `IndexProduct`: przejściowy (`SearchUnavailable`,
`OfferFactsUnavailable`) ponawia Messenger, trwały (`SearchIndexError`) idzie od razu do `failed`: przejściowy odrzuca cały wsad, trwały tylko zdarzenia
zawodzącego produktu.

### Indeks Elasticsearch

Elasticsearch jest wyłącznie modelem odczytu, odtwarzanym z Postgresa.

**Indeksy i alias**
- Aplikacja zapisuje przez alias (`products` w dev, `test_products` w testach, z parametru), a sklep czyta wyszukiwaniem
  przez jego alias z filtrem `<alias>-published` (`docs/features/search/spec.md`, M9). Alias wskazuje
  dokładnie jeden fizyczny indeks `<alias>_<UTC rrrrmmddggmmssmmm>_<6 znaków hex>`, więc kolejne przebudowy nie
  kolidują nazwami.
- `ProductIndexDefinition` w kodzie definiuje ustawienia i mapping. Indeks ma 4 shardy (stała w kodzie;
  `docs/features/search/spec.md`, M3 i „Infrastruktura”), repliki z parametru (0), `refresh_interval`
  ze zmiennej `SEARCH_REFRESH_INTERVAL` (bez niej `1s`; liczba z jednostką `ms` albo `s`). Indeks jest posortowany po
  polu `sort_path` (rosnąco), więc produkty jednej kategorii leżą obok siebie. W `_meta.definition_hash` indeksu
  zapisany jest hash definicji (mapping, analiza i sortowanie, bez shardów, replik i interwału odświeżania), z którym
  porównujemy indeks przy `setup` (ostrzeżenie) i przed przepięciem (odmowa). Sortowanie jest ustawieniem statycznym
  (zmiana wymaga przebudowy), interwał dynamicznym: `setup` ustawia go na indeksie aliasu, gdy jest inny, a przebudowa
  wypełnia nowy indeks z `refresh_interval` `-1` i ustawia interwał z konfiguracji przed jawnym `refresh`.
- Analiza: `polish_text` (tokenizer standardowy, `lowercase`, `polish_stem` z wtyczki `analysis-stempel`,
  `asciifolding`: „kurtki” i „kurtka” dają ten sam token) i `folded_text` (tokenizer standardowy, `lowercase`,
  `asciifolding`, bez stemmera: „Śpiwór” daje „spiwor”).
- Mapping ma `dynamic: strict`. Pola: `id` (keyword), `version` (long), `name` (text z `polish_text`, podpola
  `name.sort` typu keyword z normalizerem lowercase + asciifolding i `name.folded` z `folded_text`), `public_id` (long, `index: false`),
  `short_description` i `category_names` (text z `polish_text` i podpolem `folded`; `category_names` to nazwy kategorii
  produktu i wszystkich ich przodków), `main_category_id`, `category_ids` (keyword, wszystkie kategorie produktu,
  główna pierwsza), `category_ancestor_ids` (keyword, suma kategorii produktu i wszystkich ich przodków, bez
  powtórzeń), `main_image` (obiekt z `enabled: false`: `key`, `alt`), `variants` (`nested`, obiekt na wariant
  w kolejności Catalog: `gross` long, brak przy braku ceny; `purchasable` boolean;
  `options` keyword, pary `<oś>` U+001F `<wartość>` dokładnie jak w Catalog; `axes` keyword bez indeksu (`index: false`), osie wariantu;
  wariant domyślny bez osi ma puste `options` i `axes`), pola produktu z tokenami faset
  (`facets`, `buy_facets`, `pair_any`, `pair_buy`: keyword; składnia i reguły w `docs/features/search/spec.md`, „Dokument”;
  budowa dokumentu odrzuca produkt łamiący reguły modelu), `purchasable` (boolean), `buy_prices` (long bez `doc_values`: różne ceny wariantów
  możliwych do kupienia) i `max_gross` (long, najwyższa taka cena; brak bez takiego wariantu), `from_gross` (long, cena „od”; brak, gdy produkt nie ma wariantu możliwego do kupienia), `sort_path` (keyword bez
  indeksu: identyfikatory ścieżki głównej kategorii od korzenia połączone `/`, klucz sortowania indeksu).
  `nested` sprawia, że warunki na osie, cenę i dostępność dotyczą jednego wariantu. `gross`, `purchasable`
  i `from_gross` pochodzą z oferty Cart (port `ProductOfferFacts`, opis w `docs/features/search/spec.md`).

**Zapis**
- Wersja dokumentu (`version` w dokumencie i wersja Elasticsearch) to znacznik czasu w mikrosekundach pobrany przed
  odczytem stanu, zapisywany z `version_type=external_gte`. Elasticsearch odrzuca zapis z wersją mniejszą niż
  zapisana (409). To wynik „przestarzały”, a nie błąd. Przy dwóch równoległych obsługach wygrywa ta z późniejszym
  znacznikiem czasu (pobranym przed odczytem). Obsługa z wcześniejszym znacznikiem może czytać później i zostać
  odrzucona jako przestarzała, ale odczyt rozpoczęty po znaczniku widzi co najmniej dane zatwierdzone przed nim,
  więc stan końcowy jest aktualny. Ta sama wersja zapisuje się ponownie. Przy kilku workerach na różnych hostach przesunięcie zegarów może przepuścić starszy odczyt; skutek
  naprawia następna zmiana produktu albo przebudowa.
- Pojedynczy zapis (`ProductIndexer`) to jeden bulk z dwiema pozycjami z `require_alias=true` (więc nigdy nie utworzy
  indeksu o nazwie aliasu): najpierw do aliasu przebudowy `<alias>-rebuild`, potem do aliasu
  (`docs/features/search/spec.md`, „Zapisy w trakcie przebudowy”). Zapis paczki przy przebudowie idzie bulkiem
  bezpośrednio do wskazanego indeksu fizycznego.
- Wynik bulka jest sprawdzany pozycja po pozycji: zapisany, przestarzały, błąd przejściowy albo błąd trwały.
- Zapisy nie wymuszają odświeżenia indeksu.

**Wyszukiwanie**
- Filtr `term` na `category_ancestor_ids` w kontekście `filter`, sortowanie po `name.sort`, potem po `id`,
  `track_total_hits: true`.
- Okno wyników ES ma 10 000 pozycji. Gdy `from` sięga końca okna, zapytanie ma `size: 0` i zwraca pustą listę
  z prawdziwym `total`. Gdy `from + size` przekracza okno, `size` jest przycinany do końca okna.

**Błędy**
- `SearchUnavailable`: błąd przejściowy, czyli brak połączenia, przekroczony czas, 429, 502, 503, 504, odrzucenie
  z braku zasobów (`es_rejected_execution_exception`). Endpoint mapuje go na 503, a worker ponawia.
- `SearchIndexError`: błąd trwały, czyli pozostałe 4xx, odrzucony mapping, brak aliasu albo stan indeksów
  niezgodny z oczekiwanym. To błąd programisty albo konfiguracji: 500 w API, bez ponowień w workerze.
- Klient nie ponawia żądań. Limit połączenia 1 s. Limit odpowiedzi z parametrów: 2 s dla wyszukiwania,
  liczenia, pojedynczych zapisów i pozostałych operacji na aliasach; 30 s dla bulka, tworzenia i usuwania indeksu,
  odświeżania i przepięcia aliasu na końcu przebudowy (w tym do 10 s w kolejce mastera i do 10 s na potwierdzenie).

**`catalog:search-index:setup`**
- Gdy nie ma aliasu ani indeksu o jego nazwie: tworzy indeks fizyczny i alias. Wywołany drugi raz nie tworzy
  niczego nowego: na indeksie, na który wskazuje alias, ustawia tylko `refresh_interval` z `SEARCH_REFRESH_INTERVAL`,
  gdy jest inny.
- Kończy się błędem (kod 1, komunikat z instrukcją) i niczego nie zmienia, gdy: istnieje zwykły indeks o nazwie
  aliasu, alias wskazuje inną liczbę indeksów niż jeden albo trwa przebudowa albo inny `setup` (blokada przebudowy).
- Gdy `definition_hash` indeksu, na który wskazuje alias, różni się od definicji albo indeks ma inną liczbę shardów niż definicja, wypisuje ostrzeżenie z nazwą indeksu
  i instrukcją `catalog:reindex`, poza `refresh_interval` niczego nie zmienia (interwał ustawia także na takim indeksie)
  i kończy się kodem 0, żeby wdrożenie nowej definicji nie
  zatrzymało się na `setup`. Do przebudowy indeks ma starą definicję (`docs/features/search/spec.md`, „Infrastruktura”).
- Wypisuje ostrzeżenie z listą indeksów `<alias>_*`, na które nie wskazuje alias. Nie usuwa ich.
- `--recreate` usuwa alias i wszystkie indeksy `<alias>_*`, potem tworzy je od nowa. Przy `APP_ENV=prod` odmawia
  (kod 1). Używa go `init-test`, bo indeks testowy jest jednorazowy.

**`catalog:reindex` (przebudowa synchroniczna)**

`ProductSearchIndexRebuilder` w warstwie aplikacji, kolejno:

1. Bierze blokadę przebudowy (`SearchIndexRebuildLock`: sesyjna blokada doradcza Postgresa, zwalniana też
   przy awarii procesu). Gdy blokada jest zajęta, kończy się kodem 1, nic nie zmieniając. Tej samej blokady
   używa `setup`.
2. Odczytuje aktualny cel aliasu. Musi to być dokładnie jeden indeks.
3. Zdejmuje alias przebudowy `<alias>-rebuild` z każdego indeksu (zostawia go przebudowa przerwana awarią procesu)
   i tworzy nowy indeks fizyczny z aktualną definicją razem z tym aliasem, przez który trafiają do niego zapisy
   pojedyncze w trakcie przebudowy.
4. Czyta produkty paczkami (`ProductSearchSource::page`, domyślnie po 500, z parametru i opcji
   `--batch-size`), pobiera fakty ofert produktów paczki (`ProductOfferFacts`) i zapisuje każdą paczkę bulkiem.
   Wersja dokumentów paczki to znacznik czasu pobrany przed jej odczytem (jak w `ProductIndexing`). Pierwszy błąd
   przejściowy (po wyczerpaniu ponowień), trwały albo błąd faktów ofert (`OfferFactsUnavailable`) przerywa przebudowę.
   Wynik „przestarzały” jest poprawny: zapis pojedynczy przez alias przebudowy był nowszy.
5. Weryfikuje: odświeżenie, liczba dokumentów równa liczbie zapisanych, `definition_hash` zgodny, indeks
   istnieje i ma zdrowe shardy. Liczba dokumentów to dodatkowy test, a nie dowód pełnej spójności.
6. Przepina alias jednym żądaniem `_aliases`: `remove` starego celu z `must_exist: true`, `add` nowego i `remove`
   aliasu przebudowy z nowego indeksu.
   Elasticsearch nie ma porównania i zamiany aliasu, więc poprawność zapewniają razem: blokada przebudowy,
   sprawdzenie dokładnego celu przed żądaniem, atomowość akcji w jednym żądaniu (`remove` nie przejdzie, gdy
   alias nie wskazuje już starego celu) i sprawdzenie po żądaniu, że alias wskazuje dokładnie nowy indeks.
7. O wyniku decyduje rzeczywisty cel aliasu, odczytany po żądaniu:
   - dokładnie nowy indeks: przepięcie się udało;
   - dokładnie stary, a Elasticsearch odrzucił żądanie (4xx): przepięcie się nie udało;
   - dokładnie stary bez odrzucenia (przekroczony czas, zerwane połączenie, 5xx, `acknowledged: false`): stan nieznany,
     bo Elasticsearch może jeszcze kończyć przepięcie, a usunięcie nowego indeksu, wykonane po nim, skasowałoby
     indeks aktywny;
   - inny stan albo brak odpowiedzi: stan nieznany.
8. Po udanym przepięciu usuwa stary indeks. Nieudane usunięcie to ostrzeżenie, a nie porażka przebudowy:
   stary indeks zostaje na liście osieroconych w `setup`.
9. Po nieudanej przebudowie, czyli błąd w krokach 3–5 albo przepięcie, które się nie udało, usuwa nowy indeks
   (razem z aliasem przebudowy) i kończy się kodem 1. Alias zostaje przy starym indeksie.
10. Przy stanie nieznanym niczego nie usuwa i kończy się kodem 2 z nazwami obu indeksów i wskazówką, jak sprawdzić
    alias i kiedy wyczyścić cache sklepu.

Usunięcie indeksu zawsze najpierw sprawdza, że alias na niego nie wskazuje, i odmawia w przeciwnym razie.

`ProductSearchIndexRebuilder::reset()` (używany przez seed) tworzy pusty indeks, przepina na niego alias
i usuwa stary, tak jak przebudowa, tylko bez zasilania. Alias nie znika ani na chwilę.

**Ograniczenia tej przebudowy**

To świadome ograniczenia szkieletu, a nie docelowe rozwiązanie dla katalogu rzędu 10 mln produktów:

- Brak checkpointów i wznowienia: przerwana przebudowa zaczyna się od początku. Indeks osierocony po awarii
  procesu zostaje i jest wypisywany przez `setup`; do kolejnej przebudowy ma alias przebudowy, więc zapisy pojedyncze
  trafiają też do niego (bez szkody).
- Produktu nie da się utworzyć w trakcie przebudowy (409 `search-rebuild-running`; `docs/features/search/spec.md`,
  „Zapisy w trakcie przebudowy”): inaczej nowy indeks miałby dokument, którego paczki nie policzyły, a weryfikacja
  (krok 5) wymaga dokładnej równości. Tworzenie bez odmowy: #979.
- Brak równoległego zasilania przez wielu consumerów, okresu retencji starego indeksu i rollbacku.

Port odczytu paczkami (`page(afterId, limit)`), zapis paczki do wskazanego indeksu z wynikiem każdej pozycji
i osobne operacje utworzenia, weryfikacji i przepięcia indeksu są podstawą pod przyszłą przebudowę online
z wieloma consumerami, która zastąpi pętlę w `ProductSearchIndexRebuilder`.

**Odczyt produktów do indeksu**
- `ProductSearchSource` (port w `Application`, implementacja na DBAL, bez hydratacji agregatów) zwraca
  `page(?afterId, limit)`: najwyżej `limit` produktów o `id > afterId`, posortowanych po `id`. Pusta lista oznacza
  koniec. `afterId` musi być UUID (wielkość liter bez znaczenia, wartość jest normalizowana do małych liter) albo
  `null`, w przeciwnym razie metoda rzuca `\InvalidArgumentException`. `limit` musi wynosić co najmniej 1.
- `find(id)` czyta jeden produkt tym samym zapytaniem co `page`, z warunkiem `WHERE id = :id` zamiast kursora, i zwraca
  `null`, gdy produktu nie ma. `id` ma te same wymagania co `afterId`. Używa go `ProductIndexing`.
- Jedno zapytanie SQL na paczkę, czyli jeden spójny snapshot. Najpierw CTE wybiera identyfikatory paczki
  z `LIMIT` na `catalog_product`, dopiero potem zapytanie dołącza kategorie dodatkowe i ścieżki kategorii, warianty
  z wartościami osi (w kolejności pozycji) i nazwy kategorii produktu i ich przodków (każda kategoria raz)
  i agreguje je dla każdego produktu. `LIMIT` nigdy nie działa na wierszach po złączeniu.
  Pierwsza paczka nie ma warunku kursora, kolejne mają `WHERE id > :after`, dzięki czemu kursor pozostaje warunkiem
  indeksu klucza głównego także w planie generycznym (test przypina to przez `EXPLAIN`).
- Wynik dla produktu: id, wersja, pola dokumentu, id kategorii głównej, posortowane id kategorii dodatkowych
  i ścieżki wszystkich kategorii produktu. Przodków liczymy ze ścieżek, bez wczytywania kategorii nadrzędnych.
- Pamięć zależy od rozmiaru paczki, a nie od wielkości katalogu.

### Obrazy

- Oryginały są w prywatnym buckecie `product-images` w Garage, zapisywane przez port `ProductImageStorage`
  (Flysystem z adapterem S3).
- Formaty wejściowe: JPEG, PNG, WebP, AVIF i HEIC (imgproxy dekoduje wszystkie jako źródło). SVG nie jest
  przyjmowany, bo może zawierać skrypty. Typ rozpoznaje `finfo` (rozszerzenie `fileinfo`, libmagic) po zawartości,
  nigdy po rozszerzeniu ani nazwie pliku.
- Klucz oryginału zależy od treści: `originals/<sha256>.<rozszerzenie wykrytego typu>` (`jpg`, `png`, `webp`,
  `avif`, `heic`). Adres obrazu dla danej treści i rozmiaru nigdy się nie zmienia, a to samo zdjęcie jest zapisane
  raz.
- `ProductImageStorage::store` przed zapisem odrzuca (`InvalidImage`) plik większy niż 64 MB, typ spoza listy
  i obraz o rozdzielczości powyżej 50 MP (wymiary z nagłówka przez `getimagesizefromstring`, bez dekodowania).
  Odrzucony plik nie trafia do bucketu.
- imgproxy jest drugą linią obrony z tymi samymi limitami: `IMGPROXY_MAX_SRC_FILE_SIZE` (64 MB)
  i `IMGPROXY_MAX_SRC_RESOLUTION` (50 MP); za duży oryginał daje 422.
- Lista rozmiarów jest zamknięta i zdefiniowana w jednym miejscu: enum `ImageSize` w `Catalog\Application`.
  Każdy rozmiar określa proporcje, sposób skalowania, szerokości i formaty wyjściowe. W szkielecie istnieje jeden rozmiar:

  | Rozmiar | Proporcje | Skalowanie | Szerokości | Formaty |
  |---|---|---|---|---|
  | `listing` | 1:1 | `fill`, gravity `sm` | 256, 384, 512, 768 | WebP |

- Wyjście jest wyłącznie w WebP. Kodowanie AVIF na żądanie mocno obciąża CPU na małym serwerze demo; AVIF można
  dodać później jako kolejny format w `ImageSize`, bez zmiany kształtu odpowiedzi API (warianty są pogrupowane
  po formacie).
- Format jest częścią podpisanego adresu (rozszerzenie w ścieżce imgproxy). Każda para format × szerokość ma
  osobny, jednoznaczny adres. imgproxy nie negocjuje formatu po nagłówku `Accept`, bo CDN przed nim
  (darmowy Cloudflare) nie obsługuje Vary for Images.
- Adresy podpisuje HMAC-em jeden serwis w API (implementacja portu `ImageUrlGenerator`). Podział sekretów
  per usługa (klucz i sól imgproxy tylko dla `api` i `imgproxy`) obowiązuje przy wdrożeniu, lokalnie opisuje go
  sekcja „Profile i sekrety”.
- imgproxy czyta wyłącznie z bucketów zdjęć (`IMGPROXY_ALLOWED_SOURCES`) i zwraca długi `Cache-Control`,
  bo adresy są niezmienne. Lokalnie lista to `s3://product-images/` i `s3://product-images-test/` (bucket testów
  integracyjnych), w demo i produkcji tylko `s3://product-images/`.

### Endpointy

Wszystkie pod `/api/v1`, JSON, opisane w OpenAPI (żądanie, odpowiedzi, błędy).

| Metoda i ścieżka | Dostęp | Źródło danych | Cache |
|---|---|---|---|
| `GET /api/v1/products` | publiczny | Elasticsearch | `public, max-age=60`, `Vary: Origin`, `xkey: catalog product-<id> …` (każdy produkt strony) |
| `GET /api/v1/products/{publicId}` | publiczny | Postgres | 200: `public, max-age=60, s-maxage=3600`, `xkey: catalog product-<id>`; 404: `public, max-age=60`, `xkey: catalog product-page-<publicId>` (numer powyżej 2^53 - 1: `catalog`) |
| `GET /api/v1/categories` | publiczny | Postgres | `public, max-age=60`, `Vary: Origin`, `xkey: catalog` |
| `GET /api/v1/me` | klient (`ROLE_CUSTOMER`) | token | `private, no-store` |
| `GET /api/v1/admin/me` | pracownik (także bez uprawnień) | token | `private, no-store` |
| `GET /api/v1/admin/dashboard` | pracownik z `catalog.products.view`; `sales` tylko z `reports.sales.view` | Postgres | `private, no-store` |
| `GET /api/v1/admin/system` | pracownik z `system.status.view` | Postgres, sondy usług, Management API RabbitMQ | `private, no-store` |
| `GET /health` | publiczny, poza OpenAPI | proces API | `no-store` |

**`GET /api/v1/products`**
- Parametry: `category` (UUID, opcjonalny), `page` (≥ 1, domyślnie 1), `perPage` (1–48, domyślnie 24).
- Filtr `category` obejmuje produkty przypisane do kategorii (jako głównej lub dodatkowej) i do wszystkich jej
  podkategorii (`category_ancestor_ids`). Istnienie kategorii sprawdza Postgres: nieistniejąca kategoria daje 404
  jako problem details, istniejąca bez produktów 200 i pustą listę.
- Sortowanie po nazwie (`name.sort`), potem po `id`.
- Strona poza zakresem (np. `page=999`) daje 200, pustą listę `items` i prawdziwe `total`.
- Błędne parametry: 400 jako problem details z listą naruszeń.
- Niedostępny Elasticsearch: 503 jako problem details, bez szczegółów technicznych w treści.

```json
{
  "items": [
    {
      "id": "0b9f…",
      "name": "Buty do biegania Puls 2 granatowe",
      "slug": "buty-do-biegania-puls-2-granatowe",
      "shortDescription": "…",
      "image": {
        "alt": "Biegaczka na leśnej ścieżce",
        "size": "listing",
        "aspectRatio": "1:1",
        "variants": {
          "webp": [{ "width": 256, "url": "http://localhost:8081/…" }, { "width": 384, "url": "…" }]
        }
      }
    }
  ],
  "page": 1,
  "perPage": 24,
  "total": 412
}
```

`image` jest `null`, gdy produkt nie ma zdjęć.

**`GET /api/v1/categories`**: całe drzewo, rodzeństwo posortowane po nazwie. Węzeł (`CategoryNode`) ma `slug`
i `path`: slugi od korzenia do węzła połączone `/`, liczone w `GetCategoryTreeHandler`. Ten sam schemat zwraca
`GET /api/v1/admin/categories` (panel).

```json
[{ "id": "…", "name": "Bieganie", "slug": "bieganie", "path": "bieganie",
   "children": [{ "id": "…", "name": "Buty", "slug": "buty", "path": "bieganie/buty", "children": [] }] }]
```

**`GET /api/v1/me`**: `{ "id": "<sub>", "email": "…", "name": "…" }`.

**`GET /api/v1/admin/me`**: `{ "id": "<sub>", "username": "…", "name": "…", "email": "…", "avatar": …, "superAdmin": true, "roles": [{ "id": "…", "name": "…" }], "permissions": ["…"] }` (kształt i znaczenie pól: `docs/features/staff-rbac/spec.md`).

**`GET /api/v1/admin/dashboard`**

```json
{
  "catalog": { "productCount": { "value": 412, "estimated": true }, "categoryCount": 36 },
  "queues": { "paidToShip": { "value": 3, "capped": false }, "awaitingPayment": null, "pendingRefunds": null, "overdueRefunds": null,
              "outOfStockVariants": null, "lowStockVariants": null, "productsWithoutImages": { "value": 8, "capped": false } },
  "sales": null
}
```

- `catalog.productCount` to szacunek bazy (`pg_class.reltuples`), `null` przed pierwszymi statystykami; `queues` to liczniki ograniczone
  do 1000, każdy `null` dla pracownika bez uprawnienia kolejki. Szczegóły: `docs/features/admin-features/spec.md`, sekcja 1.

**`GET /api/v1/admin/system`** (uprawnienie `system.status.view`; bez niego 403)

```json
{
  "release": "0123456789abcdef0123456789abcdef01234567",
  "services": [{ "name": "postgres", "status": "up", "latencyMs": 3 }],
  "queues": [{ "name": "events", "messages": 0 }],
  "messages": { "healthy": true, "failed": { "count": 0, "capped": false, "oldestAt": null }, "transports": [] }
}
```

- `release` to rewizja builda (`SENTRY_RELEASE`), `null`, gdy build jej nie ustawił. Odpowiedź nie zawiera danych
  biznesowych, a pulpit nie uruchamia sond.
- `services` zawsze w tej kolejności: `postgres`, `redis`, `elasticsearch`, `rabbitmq`, `keycloak`, `garage`,
  `imgproxy`, `mailpit`. Każda sonda ma limit 1 s, liczony od wysłania żądania. Żądania sond HTTP, połączenie z Redisem
  i żądanie o kolejki do Management API są wysyłane razem, a odpowiedzi zbierane razem, więc endpoint kosztuje około
  jednego limitu (najwyżej 1 s), a nie sumę limitów. Niedostępna usługa ma `status: "down"` i `latencyMs: null`;
  endpoint nadal zwraca 200. Dokumentów Elasticsearcha nie liczy (sonda zdrowia wystarcza).
- `queues` pochodzi z Management API RabbitMQ (vhost transportu `events`); liczby konsumentów nie ma: worker Messengera
  odbiera wiadomości przez `basic.get` (odpytywanie), więc RabbitMQ podaje 0 także wtedy, gdy worker działa. `messages`
  to kolejki Doctrine (w tym `outbox`) i `failed`.
- Częściowa awaria nie psuje odpowiedzi: niedostępne Management API RabbitMQ daje `queues: null`. Niedostępny Postgres
  daje 503 jako problem details.

### Uwierzytelnianie i uprawnienia

Wbudowany w Symfony authenticator `access_token` z handlerem `oidc`. Dwa bezstanowe firewalle, sprawdzane
w tej kolejności:

| Firewall | Ścieżki | Discovery / JWKS | Wymagany `iss` | Wymagane `aud` | Użytkownik |
|---|---|---|---|---|---|
| `admin` | `^/api/v1/admin(/\|$)` | `${KEYCLOAK_INTERNAL_URL}/realms/backoffice/` (`http://keycloak:8080`) | `${KEYCLOAK_PUBLIC_URL}/realms/backoffice` | `backoffice-api` | `StaffUser` |
| `shop` | `^/api/v1(/\|$)` | `${KEYCLOAK_INTERNAL_URL}/realms/shop/` | `${KEYCLOAK_PUBLIC_URL}/realms/shop` | `shop-api` | `CustomerUser` |

- Tylko RS256. Wymagane `iat`, `exp`, `aud` i `iss`, sprawdzane też `nbf`, bez tolerancji czasu. Adres discovery
  kończy się ukośnikiem, bo ścieżki discovery są rozwiązywane względem niego.
- Discovery i JWKS są w puli cache `cache.oidc` przez czas z nagłówków JWKS. Keycloak ich nie podaje, więc obowiązuje
  domyślna 1 h. Klucz po rotacji (nowy `kid`) jest odrzucany do wygaśnięcia cache, najdłużej 1 h.
- Klient HTTP API ma limit 2 s na połączenie i odpowiedź oraz 5 s na całe żądanie, więc zawieszony Keycloak nie
  blokuje żądań.
- `StaffUser`: `sub`, `preferred_username`, uprawnienia efektywne wczytane z bazy (superadministrator, rola realmu
  `admin`, ma cały katalog); `ROLE_STAFF` dostaje tylko z co najmniej jednym uprawnieniem.
- `CustomerUser`: `sub`, `email`, `name` (pusty, gdy go nie ma); dostaje `ROLE_CUSTOMER`. Token bez `email` daje 401.
- `StaffUser` i `CustomerUser` to osobne klasy, bez wspólnej klasy bazowej. Implementują interfejsy z warstwy
  Application swoich modułów (`AuthenticatedStaffMember`, `AuthenticatedCustomer`), a kontrolery dostają je przez
  `#[CurrentUser]`. Dzięki temu UI nie zależy od Infrastructure.
- `access_control` domyślnie odmawia: `/api/v1/admin` wymaga `ROLE_STAFF` (poza `GET /api/v1/admin/me`, które wymaga
  tylko uwierzytelnienia), reszta `/api/v1` `ROLE_CUSTOMER`, poza
  jawnie publicznymi `GET` (`products`, `categories`) z `PUBLIC_ACCESS`. Nowy endpoint publiczny trzeba tam dopisać.
- Przesłanie nieprawidłowego tokena do endpointu publicznego też daje 401. Nagłówek `Authorization` z innym
  schematem niż `Bearer` (albo z wartością spoza składni tokena) jest traktowany jak brak tokena.
  Rozpoznawany jest tylko schemat `Bearer` z dokładną wielkością liter, po nim dowolna liczba białych znaków (spacje,
  tabulator) i token, który kończy nagłówek. Nagłówek w innej formie (`bearer`, `BEARER`, spacja po tokenie, brak
  separatora, sam token) to brak tokena, więc endpoint publiczny odpowiada jak anonimowemu klientowi, a chroniony 401.
- Brak tokena, zły wystawca (w tym token z drugiego realmu), zła audience, wygasły, jeszcze nieważny lub uszkodzony
  token, zły podpis lub algorytm: 401 jako problem details z nagłówkiem `WWW-Authenticate: Bearer` i stałym `detail`,
  bez powodu odrzucenia.
- Keycloak nieosiągalny albo odpowiadający błędem przy pobieraniu discovery lub JWKS: 503 jako problem details
  bez `detail` i bez `WWW-Authenticate`. Tokena nie da się wtedy ocenić, więc to awaria, a nie zły token. Sklep na 503
  z `GET /api/v1/me` nie usuwa sesji. Żądanie bez tokena nie potrzebuje kluczy i nadal daje 401.
- Środowisko `test`: handler `oidc` dostaje stały `keyset` z env zamiast discovery. Bootstrap testów generuje
  w pamięci parę kluczy RSA, a `TestTokenFactory` podpisuje nią tokeny obu realmów. W repo nie ma kluczy.
  Środowisko `test_oidc` pobiera klucze przez discovery jak dev i prod (cache tylko w pamięci); używają go testy
  awarii Keycloak.

### Wspólne zachowanie HTTP

- Błędy w formacie RFC 9457 (`application/problem+json`: `type`, `title`, `status`, `detail`; dla 400 także
  `violations` z `propertyPath` i `title`).
- `detail` zależy od rodzaju wyjątku, a decyduje wyłącznie wyjątek rzucony, nie jego łańcuch `previous`:
  - wyjątek projektu (interfejs `App\Shared\Domain\Exception\ProblemException`): `detail` to jego komunikat,
    napisany dla klienta po angielsku, bez danych wewnętrznych i wejścia użytkownika. Interfejs nie niesie statusu
    HTTP. Rodzaj problemu wyrażają interfejsy-znaczniki `NotFound` (404), `Conflict` (409) i `InvalidInput` (422);
    mapowanie na status jest w `Shared\Infrastructure\Http` (pierwsze dopasowanie wygrywa). `ProblemException`
    bez znanego rodzaju daje 422. Klasa będąca jednocześnie `HttpExceptionInterface` jest traktowana jako wyjątek
    projektu, jej status i nagłówki HTTP są ignorowane,
  - wyjątek frameworka (`HttpExceptionInterface`: 404 routera, 405, `MapQueryString` itp.): status i nagłówki
    (np. `Allow`) są zachowane, a `detail` to stały angielski opis zależny od statusu, nigdy komunikat wyjątku
    (komunikaty routera zawierają żądany adres),
  - `ValidationFailedException` (także w łańcuchu `previous`): 400 z `violations`. Komunikaty naruszeń (także
    własnych constraintów) nie zawierają wejścia użytkownika ani danych wewnętrznych,
  - wyjątek handlera szyny Messengera (szyny mają `unwrap_exceptions: true`): dispatch z aplikacji rzuca ten wyjątek,
    więc obowiązują dla niego powyższe reguły. `HandlerFailedException`, który mimo to dotrze (opakowuje kilka
    wyjątków): 500 bez `detail` i bez `violations`, także gdy pierwszy opakowany wyjątek to `ValidationFailedException`,
  - każdy inny wyjątek, także projektowy opakowany w wyjątek frameworka i frameworkowy opakowany w zwykły:
    pierwszy dostaje ogólny opis frameworka, drugi 500 bez `detail`,
  - 5xx nigdy nie ma `detail`.
- Każda odpowiedź z `Cache-Control: public` ma `Vary: Origin` (ustawia jeden subscriber).
- Odczyty katalogu (`products`, `categories`) czyta sklep przez Varnish. Tagi w nagłówku `xkey` (spacje; `catalog`
  i `product-<id>` z UUID małymi literami) ustawia `CacheTagger` z nazwami z `CacheTags`; Varnish usuwa nagłówek
  przed wysłaniem odpowiedzi. 400, 401 i 503 tych endpointów mają `private, no-store` i nie mają tagów.
- CORS (NelmioCorsBundle) dla `^/api/v1` tylko z `ADMIN_URL`. Sklep woła API wyłącznie z serwera, więc jego
  domena nie dostaje CORS.
- Logi Monolog w JSON na stderr.

### Komendy konsoli

| Komenda | Działanie |
|---|---|
| `catalog:search-index:setup [--recreate]` | tworzy indeks i alias `products`, jeśli nie istnieją, i sprawdza ich stan (sekcja „Indeks Elasticsearch”) |
| `catalog:reindex [--batch-size=N]` | przebudowa synchroniczna z Postgresa i faktów ofert (`ProductOfferFacts`) z przepięciem aliasu; kod 0 po przepięciu, 1 gdy alias zostaje przy starym indeksie, 2 gdy stan aliasu jest nieznany |
| `catalog:seed-demo` | resetuje dane katalogu (tabele, outbox, indeks, bucket) i ładuje dane demo (opis niżej); przy `APP_ENV=prod` odmawia działania (kod 1, bez zmian w danych), chyba że dostanie flagę `--force-reset` |

## Kontrakt API i klienci TS

- Dwa ręcznie utrzymywane dokumenty (`docs/features/api-contract/spec.md`):
  - `apps/api/openapi.json`: `/api/v1` bez `/api/v1/admin`,
  - `apps/api/openapi-admin.json`: `/api/v1/admin`.
- Oba schematy bezpieczeństwa są typu bearer: `shop` w pierwszej specyfikacji, `backoffice` w drugiej.
- `make api-client` generuje `apps/store/src/api/schema.d.ts` z `openapi.json` i `apps/admin/src/api/schema.d.ts`
  z `openapi-admin.json` (`openapi-typescript`). Kontener każdego frontu ma zamontowany tylko do odczytu wyłącznie
  swój plik specyfikacji.
- W runtime oba fronty używają `openapi-fetch`, każdy z jednym modułem `src/api/client.ts`.
- ESLint w obu frontach zabrania globalnego `fetch` poza `src/api/client.ts`.
- Wyeksportowane specyfikacje i wygenerowane `schema.d.ts` są commitowane.

## Sklep (`apps/store`)

Next.js 16 (App Router), React, TypeScript w trybie strict, domyślnie Server Components. Robocza nazwa sklepu:
„Worf”.

### Wygląd

- Komponenty na shadcn/ui, style w Tailwind CSS 4. W szkielecie z shadcn/ui pochodzą `button`, `card`
  i `pagination` w `src/components/ui/`. Tryb ciemny nie jest obsługiwany.
- Tokeny są w jednym miejscu, w `src/styles/tokens.css`. Na ten plik wskazuje też `components.json` shadcn/ui.
  - Paleta: surowe wartości kolorów w `@theme` pod przestrzenią `--palette-*`, której Tailwind nie zamienia
    na klasy (nie ma `bg-gray-500`). `--color-*: initial` usuwa domyślną paletę Tailwinda. Na klasy `--color-*`
    mapowane są tylko zmienne semantyczne.
  - Warstwa semantyczna: zmienne motywu shadcn/ui (`--background`, `--foreground`, `--card`, `--card-foreground`,
    `--primary`, `--primary-foreground`, `--secondary`, `--secondary-foreground`, `--muted`, `--muted-foreground`,
    `--accent`, `--accent-foreground`, `--destructive`, `--border`, `--input`, `--ring`, `--radius`) zdefiniowane
    przez odwołania do palety i mapowane w `@theme inline` na klasy (`bg-background`, `text-foreground`,
    `bg-primary` i pozostałe).
- Komponenty, także wygenerowane przez shadcn/ui, używają wyłącznie warstwy semantycznej. Klasy z kolorami palety
  w wygenerowanym kodzie (np. `bg-black/50`) są zastępowane tokenami semantycznymi.
- ESLint odrzuca:
  - wartości arbitralne z kolorem w `className` (`[#…]`, `rgb(`, `hsl(`, `oklch(`),
  - kolory w atrybucie `style`,
  - klasy nieznane Tailwindowi skonfigurowanemu z `tokens.css` (reguła `no-unregistered-classes` z
    `eslint-plugin-better-tailwindcss`), więc `bg-black` czy `text-red-500` nie przejdą.
- Wygląd sklepu odtwarza wzorzec Framo, Megastore 1: opis i odstępstwa w
  `docs/features/store-design/spec.md`, tokeny w `src/styles/tokens.css`. `/` w stanie domyślnym ma nad listą hero
  (banery z API) i działy z wyróżnionych kategorii (`docs/features/content/spec.md`; zdjęcia działów to statyczne
  pliki sklepu, patrz tamże).
- Komponenty i układy przenoszone później z vercel/shop podlegają zasadom z `apps/store/CLAUDE.md`
  (informacja o licencji MIT, dane tylko z naszego API, obrazy przez `ProductPhoto`).

### Strony `/` i `/<ścieżka>`

- Server Components, renderowane przy każdym żądaniu. Odczyty przez Varnish (`API_CATALOG_URL`, `http://varnish`,
  wygenerowany klient): strona produktów dla numeru strony z adresu (w kategorii dla kategorii wskazanej ścieżką slugów w drzewie),
  oferty strony, a drzewo kategorii raz na żądanie dla nagłówka, metadanych i strony (szczegóły: skill `store-caching`).
- Nagłówek z menu działów zbudowanym z drzewa kategorii (zamiast lewej kolumny z drzewem).
- Siatka produktów: kafel (`card`) ze zdjęciem i nazwą. Responsywnie 2, 3 albo 4 kolumny.
- Paginacja (`pagination`): linki „Poprzednia” i „Następna” w adresach strony (`/<ścieżka>/<n>`, pierwsza strona bez numeru).
- Pusty wynik pokazuje komunikat z linkiem do całego katalogu. Produkt bez zdjęcia ma neutralny placeholder.
- 400 z API pokazuje „Nieprawidłowy filtr” z linkiem do całego katalogu. 404 dla listy produktów (nieznana kategoria),
  nieznana ścieżka kategorii i strona za ostatnią dają stronę 404 (`notFound()`). Niedostępne API kończy się w `error.tsx`.
- Nagłówek: nazwa sklepu, menu działów oraz komponent konta (niżej).
- Tytuł, opis, adres kanoniczny i `noindex` strony zależą od kategorii i numeru strony (szczegóły:
  `docs/features/catalog-page-metadata/spec.md`).

### Obrazy

- `ProductPhoto` renderuje zwykły `<img>` ze `srcset` z wariantów WebP z API, `src` z największym wariantem,
  atrybutem `sizes` zgodnym z siatką oraz `width`/`height` z proporcji rozmiaru. Nie ma `<picture>`, bo API
  zwraca jeden format.
- Front niczego nie podpisuje ani nie dobiera rozmiarów spoza odpowiedzi API.
- Wyjątek: zdjęcia działów strony głównej to statyczne pliki WebP sklepu renderowane zwykłym `<img srcset>` (opis:
  `docs/features/store-design/spec.md`, „Zdjęcia strony głównej”).
- Globalny loader obrazów Next.js (`images.loader: 'custom'`) rzuca błąd, więc użycie `<Image>` jest niemożliwe, a wbudowana optymalizacja nigdy nie przetwarza obrazów.

### Logowanie (BFF)

Tokeny nigdy nie trafiają do przeglądarki. Serwer sklepu jest klientem confidential `store`
(`openid-client`), sesje są w Redisie.

| Route handler | Działanie |
|---|---|
| `GET /auth/login?returnTo=…` | generuje `state`, `nonce` i weryfikator PKCE; zapisuje je w Redisie pod jednorazowym kluczem (TTL 10 min), którego id trafia do krótkiego ciasteczka; przekierowuje do Keycloak (adres publiczny) |
| `GET /auth/callback` | sprawdza `state`; wymienia kod na tokeny przez `http://keycloak:8080`; waliduje `id_token`; tworzy sesję z imieniem i adresem e-mail ze zweryfikowanego `id_token` (roszczenia `name` i `email`; bez `name` imieniem jest e-mail) i przekierowuje na `returnTo` |
| `GET /auth/session` | zwraca `{ "name": "…", "email": "…" }` albo `null`; `name` i `email` z sesji (z `id_token` logowania albo ostatniego odświeżenia tokenu), bez wywołania API: sesję sprawdza odświeżenie tokenu, a token waliduje API przy każdym żądaniu w imieniu klienta. Tylko sesja bez tych danych (`id_token` bez `email`) pyta `GET /api/v1/me` tokenem z sesji: 401 z API usuwa sesję. Brak tokenu do użycia usuwa sesję; błąd API, Redisa albo Keycloak daje 503 bez usuwania sesji |
| `POST /auth/logout` | tylko POST (`GET` dostaje 405 z `Allow: POST`); żądanie bez nagłówka `Origin` równego `STORE_URL` dostaje 403 (ta sama ochrona co zapisy BFF: `refuseForeignWrite`); usuwa sesję i jej ciasteczko oraz ciasteczko `store_order_confirmation` (zawiera e-mail ostatniego zamówienia; checkout); unieważnia refresh token sesji w Keycloaku (endpoint `revocation`, adres wewnętrzny; błąd tylko w logu); przekierowuje do `end_session` Keycloak z `id_token_hint` i `post_logout_redirect_uri` |

- `returnTo` jest akceptowany tylko jako ścieżka w obrębie sklepu: zaczyna się od pojedynczego `/`, nie od `//`,
  nie zawiera `\` ani znaków sterujących (C0, DEL, C1), a `new URL(returnTo, STORE_URL).origin` równa się `STORE_URL`.
  Każda inna wartość (także brak) daje przekierowanie na `/`.
- Sesja: klucz `session:<losowe id>` w Redisie z `sub`, tokenami i czasem wygaśnięcia access tokena; TTL równy
  czasowi życia refresh tokena. Ciasteczko `store_session` zawiera tylko id: `HttpOnly`, `SameSite=Lax`,
  `Path=/`, `Secure` poza `localhost`, bez `Max-Age` (o czasie życia sesji decyduje Redis). Każde logowanie
  tworzy nową sesję pod nowym id i usuwa sesję, z którą przyszła przeglądarka.
- Wartości ciasteczek sklepu (`store_session` i ciasteczka transakcji logowania `store_login`, `Path=/auth/callback`,
  10 min) są podpisane HMAC-SHA256 kluczem `STORE_SESSION_SECRET`. Wartość bez poprawnego podpisu jest traktowana
  jak brak ciasteczka, bez odczytu z Redisa.
- Przy `STORE_URL` z HTTPS ciasteczka sklepu mają przedrostek `__Host-` (`store_login`, z `Path=/auth/callback`:
  `__Secure-`), lokalnie po HTTP bez przedrostka (`docs/features/identity-hardening/spec.md`, D4).
- Odświeżanie: gdy access token wygasa za mniej niż 30 s, serwer odświeża go pod blokadą
  `SET lock:refresh:<id sesji> <losowy token> NX PX 5000`. Zwycięzca odświeża tokeny, zapisuje sesję i zwalnia
  blokadę (usunięcie tylko przy zgodnym tokenie). Discovery OIDC odbywa się przed założeniem blokady, a każde
  żądanie HTTP do Keycloak ma limit 2 s. Pozostałe żądania co 100 ms czytają sesję, aż zmieni się czas
  wygaśnięcia, i używają nowego tokena. Gdy blokada zniknęła, a sesja się nie zmieniła (zwycięzca nie odświeżył,
  np. Keycloak nieosiągalny), dostają 503 bez usuwania sesji, tak jak sam zwycięzca. Odrzucony refresh token
  (`invalid_grant`) usuwa sesję. Jeśli blokada nadal istnieje, a przez 5 s nic się nie zmieni, sesja jest
  traktowana jak wylogowana. Ciasteczko się nie zmienia.
- Wszystkie odpowiedzi `/auth/*` mają `Cache-Control: private, no-store`, także 503, gdy brakuje konfiguracji.
- Komponent konta w nagłówku to Client Component, który pokazuje „Zaloguj się” albo „Zalogowany jako …” z przyciskiem
  wylogowania według sesji z odpowiedzi `/api/cart/summary` (pole `session`, takie samo jak `/auth/session`), którą
  nagłówek czyta raz na stronę (`docs/features/cart/spec.md`). HTML katalogu nie zależy od sesji. Sesję odczytaną
  później przez stronę (kasa po zmianie kupującego albo po 401: `announceSession` w
  `apps/store/src/account/session-events.ts`) pokazuje bez własnego żądania, także gdy odczyt nagłówka odpowie po niej.

## Panel (`apps/admin`)

Vue 3 (Composition API), Vite, TypeScript, Pinia, Vue Router, Tailwind CSS 4, komponenty shadcn-vue na Reka UI
(`src/components/ui/`) i ikony Lucide (wygląd: `docs/features/admin-design/spec.md`, biblioteka: `docs/adr/admin-ui-library.md`).

### Logowanie

- `oidc-client-ts`, klient public `admin`, PKCE. Tokeny wyłącznie w pamięci (`InMemoryWebStorage`).
- Odnawianie access tokena refresh tokenem (`automaticSilentRenew`).
- Każda trasa wymaga zalogowania. Po przeładowaniu strony guard routera wywołuje `signinRedirect()`; aktywna sesja
  SSO w Keycloak zwraca użytkownika bez ponownego hasła i TOTP.
- Store Pinia `auth` trzyma pracownika z `GET /api/v1/admin/me`. Role pochodzą z API, nie z dekodowania tokena.
- Middleware wygenerowanego klienta dodaje `Authorization: Bearer …`; odpowiedź 401 wywołuje `signinRedirect()`
  najwyżej raz na cykl logowania. Przed przekierowaniem klient zapisuje w `sessionStorage` jednorazowy znacznik
  (znacznik czasu, nigdy token), a pierwsza odpowiedź 2xx go usuwa. 401 przy ustawionym znaczniku (API odrzuca świeży
  token) nie przekierowuje ponownie, tylko pokazuje `Message` z błędem i przyciskiem „Zaloguj ponownie”.
- Błąd `signinRedirect()` lub `signoutRedirect()` (Keycloak niedostępny) pokazuje ten sam `Message` zamiast pustej strony.
- Wylogowanie: `signoutRedirect()` z powrotem na `ADMIN_URL`.
- Bezczynność: `useIdleLogout` nasłuchuje `pointerdown`, `keydown`, `wheel` i `visibilitychange` (z throttlingiem)
  i dzieli czas ostatniej aktywności między kartami przez `BroadcastChannel`. Po 15 minutach bez aktywności we
  wszystkich kartach wywołuje `signoutRedirect()`. Automatyczne odświeżanie tokena i danych nie jest aktywnością.

### Layout i dashboard

- Layout (szczegóły i testy: `docs/features/admin-design/spec.md`, „Powłoka”): ciemny sidebar 244 px z menu w sekcjach
  i grupach (pozycje według uprawnień z `/me`, bieżąca pozycja z `aria-current`), poniżej 1024 px szuflada otwierana
  przyciskiem „Menu”, link „Przejdź do treści”, topbar z wyszukiwarką produktów, linkiem „Sklep” (adres z `VITE_STORE_URL`)
  i kontem pracownika (login, nazwy ról Shop, menu z „Wyloguj”), stopka i kontener toastów. Trasy `/orders`
  mają strażnika uprawnienia `orders.view` (pulpit z komunikatem „Nie masz dostępu do tej strony.”). Problem z logowaniem i powrót
  z logowania to karta ze znakiem Worf i przyciskiem „Zaloguj ponownie”.
- Pulpit (`/`, H1 „Pulpit”; szczegóły: `docs/features/admin-design/spec.md`, „Pulpit i Stan systemu”): kafle katalogu
  (`KpiTile`: „Produkty” z liczbą produktów jako link do `/products` i stopką „Bez zdjęć”, „Kategorie”, „Bez zdjęć”
  z prośbą o uzupełnienie zdjęć, gdy jest ich więcej niż 0), karta „Do obsługi” (linki według uprawnień, bez liczb) i dla pracowników
  z `orders.view` karta „Ostatnie zamówienia” (pięć najnowszych z `GET /orders?perPage=5`; jej błąd zostaje
  w karcie). Pulpit nie pokazuje stanu systemu i niczego nie liczy.
- Ekran „Stan systemu” (`/system`, tylko z `system.status.view`, pozycja „Stan systemu” w sekcji „System” menu): usługi z polską
  etykietą i stanem „Działa” / „Nie działa” oraz opóźnieniem, liczba zdarzeń czekających na wysłanie, tabela kolejek
  (nazwa, wiadomości, konsumenci) i porównanie liczby dokumentów w ES z liczbą produktów w Postgresie z oznaczeniem
  rozbieżności. Pozostałych strażnik trasy odsyła na pulpit z komunikatem „Nie masz dostępu do tej strony.”.
- Szkielet podczas ładowania, komunikat błędu API (`role="alert"`), przycisk „Odśwież” i automatyczne odświeżanie co
  30 s, wstrzymane w ukrytej karcie, na pulpicie i na „Stanie systemu”. Obok przycisku widać czas ostatniego udanego
  pobrania (czas polski), a komunikat błędu podaje czas pokazanych danych (szczegóły:
  `docs/features/dashboard-data-freshness/spec.md`).
- Pulpit i „Stan systemu” pokazują wyłącznie dane z API. Nie ma danych zmockowanych ani kafli sprzedaży.

## Dane demo

- Branża: sport i outdoor. Drzewo kategorii na 3–4 poziomy z kategoriami najwyższego poziomu: bieganie, rower, turystyka,
  sporty zimowe, fitness, sporty wodne, sporty drużynowe.
- `apps/api/fixtures/catalog.yaml` definiuje drzewo kategorii (każdy węzeł ma nazwę i `slug`, który seed przekazuje
  do `CreateCategory`; szablony wskazują kategorie ścieżką slugów) oraz szablony produktów dla kategorii: fikcyjne marki
  własne sklepu, modele, osie wariantów z ich wartościami (`variantAxes`: 0–2 nazwy osi, np. „Kolor”, „Rozmiar”;
  `axisValues`: lista wartości dla każdej osi, w kolejności osi), szablony opisów, kategorię podatkową, pulę zdjęć
  i opcjonalne kategorie dodatkowe (część szablonów ma kategorię dodatkową w innej gałęzi drzewa). Produkt to marka
  × model, a jego nazwa i slug nie zawierają wartości wariantów (kolor, rozmiar).
- Część asortymentu ma obniżoną kategorię podatkową: żywność sportowa (`food`), suplementy (`food_supplement`),
  przewodniki i mapy (`printed_publication`).
- `catalog:seed-demo` rozwija szablony deterministycznie (iloczyn kombinacji w ustalonej kolejności, bez losowości)
  do 191 produktów i 1012 wariantów: warianty produktu to iloczyn wartości jego osi w kolejności pliku (pierwsza oś
  zmienia się najwolniej), a produkt bez osi (Hantle regulowane) ma jeden wariant domyślny. Zdjęcie produktu jest wybierane z puli szablonu według pozycji produktu
  w kolejności rozwijania. Reguła zapisana w pliku pozostawia kilka produktów bez zdjęć.
- Zdjęcia własne produktu: szablon może mieć opcjonalną listę `productImages`, w której wpis wskazuje produkt (marka
  i model z tego szablonu) i jego listę zdjęć (`file`, `alt`). Taki produkt ma wszystkie te zdjęcia w kolejności pliku
  (galeria karty produktu ma kilka zdjęć) zamiast zdjęcia z puli, także tam, gdzie reguła produktów bez zdjęć
  zostawiłaby go bez zdjęcia; każdy inny produkt zachowuje zdjęcie z puli i regułę bez zmian. Marka albo model spoza
  szablonu, pusta lista zdjęć i powtórzony produkt (ta sama marka i model) kończą seed błędem z komunikatem. Dane demo
  używają tego dla czterech kajaków z kategorii „Kajaki” i Nart skiturowych Stavro Grań 95 (trzy zdjęcia).
- Zdjęcia: 37 prawdziwych zdjęć „w terenie” (ludzie w górach, na szlaku, na rowerze, na wodzie) w spójnej tonacji,
  z Unsplash lub Pexels, przeskalowanych do około 1600 px na dłuższym boku, w `apps/api/fixtures/images/`.
  `apps/api/fixtures/images/CREDITS.md` podaje dla każdego pliku źródło, autora i licencję.
- Seed nadaje kategoriom, produktom i wariantom UUID v5 wyliczane ze sluga (wariant: z klucza
  `<slug produktu>/<slug etykiety>`, wariant domyślny `<slug produktu>/standard`) w stałej przestrzeni nazw, więc
  identyfikatory są takie same po każdym seedzie. Klucz buduje jedna funkcja Catalog (`VariantKey`), a powtórzony klucz
  (np. wartości „1,5” i „1.5”) albo slug kończy seed błędem. To wyłącznie mechanizm seeda: komendy aplikacji przyjmują
  identyfikator od wywołującego.
- Seed tworzy dane przez komendy aplikacji (`CreateCategory`, `CreateProduct`), więc indeks powstaje drogą
  outbox → RabbitMQ → `IndexProduct`. Na koniec czeka (do 60 s), aż liczba dokumentów w ES zrówna się z liczbą
  produktów, i wypisuje podsumowanie. Ceny i stany powstają później, więc `make seed` przebudowuje indeks
  (`catalog:reindex`) po wszystkich seedach. Jeśli indeks nie dogoni Postgresa w tym czasie (np. nie działa `worker`),
  komenda kończy się kodem różnym od 0 i komunikatem z obiema liczbami.
- Konta demo w Keycloak pochodzą z importu realmów, nie z seeda.

## Testy

| Aplikacja | Testy jednostkowe (bez usług) | Testy integracyjne i funkcjonalne (na stosie) |
|---|---|---|
| api | domena: ścieżka kategorii, niezmienniki produktu, `TaxCategory`; handlery z adapterami in-memory; budowa dokumentu wyszukiwarki; przebieg przebudowy indeksu na fake'ach portów; routing Messengera na transportach `in-memory://` | repozytoria Doctrine (z wersją produktu); odczyt paczkami; adapter ES (filtr po przodkach, sortowanie, paginacja, wersje, bulk, alias); zapis do Garage; podpis imgproxy na żywym imgproxy; droga seed → outbox → RabbitMQ → ES; sondy usług; testy funkcjonalne endpointów |
| store | reguły ESLint (kolory, klasy spoza tokenów, `fetch`); walidacja `returnTo`; budowa `srcset` z wariantów; menu nagłówka; `ProductGrid` | blokada odświeżania na prawdziwym Redisie |
| admin | dashboard; `useIdleLogout`; 401 → `signinRedirect`; guard routera | — |

Wymagane przypadki:

- **Routing Messengera:** konsumpcja `outbox` umieszcza dokładnie jedną wiadomość na `events` i nie wywołuje
  `IndexProduct`; konsumpcja `events` wywołuje `IndexProduct` raz i nie umieszcza niczego na `outbox` ani `events`.
- **Atomowość outboxa:** wyjątek po zapisaniu zdarzenia, a przed commitem, zostawia zero produktów, zero wierszy
  w outboxie i zero wiadomości w RabbitMQ; udany commit zostawia jeden produkt i jeden wiersz.
- **Przekaźnik outboxa:** nieosiągalny broker zostawia zdarzenie w outboxie z kolejnymi ponowieniami, potem
  w `failed`, skąd `messenger:failed:retry` publikuje je po powrocie brokera; publikacja odrzucona przez brokera
  (nack) zostawia zdarzenie w outboxie; publikacja bez trasy (usunięta kolejka `events`) zostawia zdarzenie
  w outboxie; przekaźnik, który padł przed ackiem, publikuje zdarzenie drugi raz.
- **imgproxy:** podpisany adres WebP zwraca 200 i `image/webp` dla oryginału w każdym formacie wejściowym (JPEG,
  PNG, WebP, AVIF, HEIC); zmieniony podpis zwraca 403; oryginał powyżej 50 MP wgrany bezpośrednio do bucketu
  zwraca 422.
- **Upload:** typ rozpoznany po treści (PNG z rozszerzeniem `.jpg` dostaje klucz `.png`); SVG, HTML, pusta treść,
  plik ponad limit rozmiaru i obraz ponad limit rozdzielczości dają `InvalidImage` i nie trafiają do bucketu.
- **Wersja produktu:** zmiana pól i zmiana samych kategorii dodatkowych zwiększają wersję; dwa zapisy oparte na
  tym samym odczycie (drugi po commicie pierwszego, na osobnych połączeniach) dają konflikt drugiego bez zmian
  w tabelach.
- **Odczyt paczkami:** kilka paczek, granica paczki na ostatnim produkcie, pusty katalog, każdy produkt dokładnie
  raz, poprawne kategorie dodatkowe przy produktach z wieloma kategoriami (paczka liczy produkty, nie wiersze
  złączenia), stała liczba zapytań na paczkę, szczyt pamięci przy kilku tysiącach produktów w ustalonym limicie.
- **Indeks:** starsza wersja i powtórzenie nie nadpisują dokumentu; częściowy błąd bulka jest wykryty;
  zerwana odpowiedź po wykonanym przepięciu aliasu (prawdziwy ES, dekorator klienta HTTP) kończy się
  sprawdzeniem stanu i nie usuwa nowego indeksu, także gdy przepięcie wykona się dopiero po tym sprawdzeniu; nieudana weryfikacja nie zmienia aliasu; druga przebudowa przy
  zajętej blokadzie odmawia; zwykły indeks o nazwie aliasu jest wykryty przez `setup` i odrzucony przy zapisie.
- **Endpointy:** każdy ma test funkcjonalny. Endpointy chronione: brak tokena, token z drugiego realmu, zła
  audience, wygasły token, poprawny token. Uwierzytelnianie: zły podpis, `alg: none`, HS256 z kluczem publicznym,
  zmieniona treść; nieosiągalne discovery daje 503, a zły token przy osiągalnym Keycloak 401. Endpointy publiczne: nagłówki `Cache-Control` i `Vary: Origin`, błędne
  parametry (400 z naruszeniami). Dashboard: pracownik bez `system.status.view` dostaje `system: null`, z nim dostaje `system`.
- **Odświeżanie w sklepie:** 5 równoległych żądań z wygasającym tokenem daje dokładnie jedno wywołanie endpointu
  tokenów, a wszystkie żądania dostają nowy token.
- **Open redirect:** `//evil.com`, `/\evil.com`, `https://evil.com`, `javascript:alert(1)`, wartość pusta i brak
  wartości dają przekierowanie na `/`.
- **Bezczynność w panelu:** fake timers; wylogowanie po 15 min bez aktywności; aktywność w innej karcie
  (przez `BroadcastChannel`) odsuwa wylogowanie.

Dane testowe w API przez fabryki Foundry. Fabryki agregatów Catalog budują obiekty domenowe przez ich metody
fabryczne, a test zapisuje je przez repozytorium. `dama/doctrine-test-bundle` wycofuje transakcję po każdym teście.

Izolacja od środowiska deweloperskiego: testy integracyjne używają bazy `shop_test`, indeksów z prefiksem `test_`,
bucketu `product-images-test` i vhosta RabbitMQ `test`. Deweloperski `worker` (baza `shop`, vhost `/`) nigdy
nie widzi wiadomości testów.

Transporty Messengera w testach:
- Środowisko kernela `test` ma wszystkie transporty `in-memory://`.
- Testy prawdziwej drogi wiadomości (atomowość outboxa, przepływ outbox → RabbitMQ → handler, statystyki kolejek)
  jawnie uruchamiają kernel w środowisku `test_messaging`: `outbox` Doctrine w `shop_test`, `events` AMQP na
  vhoście `test`, `failed` Doctrine.

Dodatkowe przypadki:
- **Seed w produkcji:** przy `APP_ENV=prod` bez `--force-reset` komenda kończy się kodem 1 i nie wywołuje resetu;
  z `--force-reset` działa normalnie.
- **CORS:** preflight z `ADMIN_URL` dostaje `Access-Control-Allow-Origin`; z `STORE_URL` i z obcej domeny nie.

### E2E (`e2e/`, Playwright)

Kontener `e2e` uruchamia `socat`, który przekierowuje `localhost:<port publiczny>` na odpowiednią usługę, więc
przeglądarka testowa używa tych samych adresów co przeglądarka na hoście (zgodne `iss` i przekierowania OIDC).

1. Katalog: strona główna pokazuje produkty z załadowanymi zdjęciami; wybór kategorii pokazuje też produkty
   z podkategorii; paginacja działa.
2. Klient: logowanie kontem demo, „Zalogowany jako …”, wylogowanie.
3. Rejestracja: formularz bez pola hasła, nowe konto na unikalny adres, e-mail weryfikacyjny w Mailpicie (API
   Mailpita), otwarcie linku, ustawienie hasła na stronie Keycloaka, klient zalogowany w sklepie; po wylogowaniu
   logowanie tym hasłem działa.
4. Pracownik: `admin` loguje się hasłem i kodem TOTP wyliczonym ze stałego sekretu i widzi oba działy dashboardu;
   `support` (Obsługa klienta) widzi dział „Katalog” bez działu „Stan systemu”.

## CI

`.github/workflows/ci.yml`, uruchamiany przy każdym pull requeście (także ze zmianami wyłącznie w dokumentacji)
i pushu na `main`, więc job `checks` może być wymaganym checkiem gałęzi `main`. Nowe uruchomienie dla tego samego
PR (albo refu) przerywa poprzednie. Działa bez całego stosu: kontenery aplikacji startują z `--no-deps`.
Job `checks` tylko zbiera wynik sześciu części (`checks part <nazwa>`), z których każda biegnie na własnym runnerze
i ma tylko obrazy i usługi, których potrzebuje. Część pobiera tylko obrazy deweloperskie, których potrzebuje (`apps`: `api`, `store` i `admin`; części api: `api`),
z GHCR (a brakujące zbudowane z cache buildx, `type=gha`) i instalacja zależności do wolumenów, jak lokalnie.
Polecenia mają `RUN="docker compose run --rm --no-deps -T"`.

1. `k8s`: `make -C infra/k8s check` (bez obrazów i usług); pliki testów chartu i skryptów biegną równolegle
   (`infra/k8s/tests/run_parallel.py`, tyle naraz, ile procesorów ma runner).
2. `apps`: `make check-code` (`make check` bez `infra/k8s`), suita `unit` api (bez usług), aktualność klientów
   (`make api-client`, potem `git diff --exit-code` na obu `schema.d.ts`), `make -C apps/store test` (z Redisem),
   `make -C apps/admin test`, testy VCL i testy skryptów.
3. `api integration`, `api demo data`, `api demo data orders` i `api functional`: `make -C apps/api test`
   z `PHPUNIT_ARGS` jednej z suit (`integration`; `demo-data` i `demo-data-orders`, czyli testy integracyjne generatora
   danych demo podzielone na dwie części o podobnym czasie; `functional`), na usługach stosu.
   Podsumowanie kroku każdej z nich podaje najwolniejsze testy i klasy z logu JUnit
   (`.github/scripts/junit-slowest.py`). Zmiana, która dodaje testy na usługach stosu, w tym samym PR uruchamia
   w CI te usługi przed testami.

Osobny job `e2e` najpierw sprawdza typy testów i uruchamia testy skryptu median (`make e2e-check`), potem uruchamia pełny
stos (`make up`, `make seed`) i `make e2e`. Po `make e2e` i testach `init-env.sh` uruchamia `make lighthouse` (sklep
w trybie produkcyjnym), dopisuje `e2e/lighthouse-results/medians.md` do podsumowania kroku i wysyła `e2e/lighthouse-results`
jako artefakt `lighthouse-results`, także po błędzie pomiaru. Przy porażce wypisuje logi usług
i zapisuje ślady Playwrighta (`e2e/test-results`) jako artefakt.

## Zależności

Akceptacja tej specyfikacji jest zgodą na poniższą listę. Każda inna zależność wymaga osobnego pytania.

| Gdzie | Produkcyjne | Deweloperskie |
|---|---|---|
| api (Composer) | `symfony/flex`, `symfony/framework-bundle`, `symfony/runtime`, `symfony/console`, `symfony/dotenv`, `symfony/yaml`, `symfony/security-bundle`, `symfony/messenger`, `symfony/amqp-messenger`, `symfony/doctrine-messenger`, `symfony/serializer`, `symfony/property-access`, `symfony/property-info`, `symfony/validator`, `symfony/uid`, `symfony/http-client`, `symfony/monolog-bundle`, `doctrine/doctrine-bundle`, `doctrine/orm`, `doctrine/doctrine-migrations-bundle`, `nelmio/cors-bundle`, `web-token/jwt-library`, `league/flysystem-bundle`, `league/flysystem-async-aws-s3`, `elasticsearch/elasticsearch` (wraz z zależnościami przechodnimi: `elastic/transport`, `nyholm/psr7`, `psr/http-client`, `psr/http-factory`, `psr/http-message`, `php-http/httplug`, `php-http/promise`, `php-http/discovery` jako plugin Composera wyłączony w `allow-plugins`, `open-telemetry/api`, `open-telemetry/context`, `symfony/polyfill-php82`; klient HTTP to `symfony/http-client` przez `Psr18Client`) | `phpunit/phpunit`, `symfony/browser-kit`, `phpstan/phpstan`, `phpstan/phpstan-symfony`, `phpstan/phpstan-doctrine`, `phpstan/phpstan-phpunit`, `deptrac/deptrac`, `friendsofphp/php-cs-fixer`, `zenstruck/foundry`, `dama/doctrine-test-bundle`, `osteel/openapi-httpfoundation-testing` |
| api (rozszerzenia PHP) | `pdo_pgsql`, `amqp`, `redis`, `intl`, `opcache`, `pcntl` | `spx` |
| store (npm) | `next`, `react`, `react-dom`, `openid-client`, `redis`, `openapi-fetch`, `radix-ui`, `class-variance-authority`, `clsx`, `tailwind-merge`, `lucide-react` | `typescript`, `@types/node`, `@types/react`, `@types/react-dom`, `tailwindcss`, `@tailwindcss/postcss`, `tw-animate-css`, `eslint`, `eslint-config-next`, `eslint-plugin-better-tailwindcss`, `openapi-typescript`, `vitest`, `@vitejs/plugin-react`, `@testing-library/react`, `jsdom` |
| admin (npm) | `vue`, `vue-router`, `pinia`, `oidc-client-ts`, `openapi-fetch`, `reka-ui`, `class-variance-authority`, `clsx`, `tailwind-merge`, `@vueuse/core`, `lucide-vue-next`, `vue-sonner` | `vite`, `@vitejs/plugin-vue`, `typescript`, `vue-tsc`, `eslint`, `typescript-eslint`, `eslint-plugin-vue`, `eslint-plugin-better-tailwindcss`, `openapi-typescript`, `vitest`, `@vue/test-utils`, `jsdom`, `tailwindcss`, `@tailwindcss/vite`, `tw-animate-css` |
| e2e (npm) | — | `@lhci/cli`, `@playwright/test`, `otpauth`, `typescript` |
| obrazy | — | `socat` w obrazie `e2e` |

CLI `shadcn` jest uruchamiane w kontenerze `store` (`npx shadcn@latest`) tylko do dodawania komponentów i nie jest
zależnością projektu.
