# Uruchomienie i praca lokalna

Szczegóły uruchomienia stosu lokalnego, kont demo i komend. Skrócona wersja jest w [README](../README.md#quick-start),
zasady pracy w [`CLAUDE.md`](../CLAUDE.md), wdrożenie na serwer w [`infra/k8s/README.md`](../infra/k8s/README.md).

## Wymagania

- Docker z Docker Compose, `make` i `openssl`. PHP i Node działają w kontenerach, na hoście ich nie instaluj.
- Pamięć dla Docker Desktop (Settings → Resources → Memory): **minimum 5 GB, zalecane 7 GB**. Wartości wynikają
  z pomiaru `docker stats` na pełnym stosie (12 kontenerów aplikacji): po `make up` suma wynosi około 2,3 GB
  (Elasticsearch około 0,9 GB, Keycloak około 0,6 GB, panel około 0,3 GB), a szczyt podczas `make e2e`, razem
  z kontenerem Playwright, około 3,6 GB (3659 MiB). Minimum to szczyt zaokrąglony w górę do pełnego GB (4 GB) plus
  1 GB zapasu, zalecane to minimum plus 2 GB. Kilka stosów naraz wymaga odpowiednio więcej.
- Pierwsze `make up` buduje obrazy i pobiera zależności, więc trwa dłużej niż kolejne.

## Uruchomienie

```bash
make up     # przy pierwszym uruchomieniu tworzy .env.local z sekretami; czeka, aż usługi będą zdrowe
make seed   # czyści katalog i ładuje dane demo (kategorie, produkty ze zdjęciami); czeka na indeks
make down   # zatrzymuje stos (dane zostają w wolumenach)
```

Adresy przy domyślnych portach:

| Adres | Co | Zmienna portu |
|---|---|---|
| http://localhost:3000 | sklep | `STORE_PORT` |
| http://localhost:5173 | panel administracyjny | `ADMIN_PORT` |
| http://localhost:8000/health | API (`/health`) | `API_PORT` |
| http://localhost:8080 | Keycloak | `KEYCLOAK_PORT` |
| http://localhost:8081 | imgproxy (adresy zdjęć podpisuje API) | `IMGPROXY_PORT` |
| http://localhost:3900 | Garage S3 (pobieranie eksportów CSV przez podpisane adresy z API) | `FILES_PORT` |
| http://localhost:8025 | Mailpit (e-maile z Keycloak i potwierdzenia zamówień z API) | `MAILPIT_PORT` |
| http://localhost:15672 | RabbitMQ, panel zarządzania | `RABBITMQ_MANAGEMENT_PORT` |

Porty są wystawione tylko na `127.0.0.1`. Konsola administracyjna Keycloak: użytkownik `admin`, hasło
`KC_BOOTSTRAP_ADMIN_PASSWORD` z wygenerowanego `.env.local`. Panel RabbitMQ: użytkownik `shop`,
hasło `RABBITMQ_DEFAULT_PASS` z `.env.local`.

### Porty i kilka stosów naraz

Nazwę projektu Compose i porty zmienia się w `.env` w korzeniu repo (gitignorowany, wzór w `.env.example`). Każda
zmienna jest opcjonalna. Dzięki temu stosy z różnych worktree nie kolidują ze sobą, np.:

```bash
# .env
COMPOSE_PROJECT_NAME=shop-feature-x
STORE_PORT=3100
ADMIN_PORT=5273
API_PORT=8100
KEYCLOAK_PORT=8180
IMGPROXY_PORT=8181
FILES_PORT=4000
MAILPIT_PORT=8125
RABBITMQ_MANAGEMENT_PORT=15772
```

Zmiana portów wystarcza: API, Keycloak i testy E2E biorą adresy publiczne z tych samych zmiennych. Każdy stos ma
własny `.env.local` i własne wolumeny.

### Odtworzenie stosu

Jeśli `make up` zgłosi brak klucza w `.env.local` (nowy sekret, np. hasło roli `shop` w Postgresie), stos
trzeba odtworzyć: usunąć `.env.local` i wolumeny projektu Compose (`make down` i `docker compose down -v` dla
właściwego `COMPOSE_PROJECT_NAME`). Skrypt inicjalizacji Postgresa tworzy role i bazy tylko na pustym wolumenie.

`make keycloak-reset` usuwa bazę Keycloak i importuje realmy od nowa z `infra/keycloak/realms/` (znikają konta
założone w sklepie i zmiany z konsoli Keycloak).

### Zmiana kodu handlerów

Workery (konsumenci kolejek: `worker-relay` przekazuje outbox do RabbitMQ, `worker` obsługuje zdarzenia, `worker-notifications` e-maile zamówień, `worker-payments` webhooki symulatora płatności, `worker-scheduled` wiadomości z harmonogramu (wygaszanie zamówień, granice promocji), `worker-jobs` zadania w tle (łańcuchy partii), `worker-indexing` paczki przebudowy indeksu wyszukiwarki) ładują
kod i konfigurację handlerów przy starcie. Po zmianie kodu handlerów albo ich konfiguracji uruchom je od nowa:
`docker compose restart worker-relay worker worker-notifications worker-payments worker-scheduled worker-jobs worker-indexing` (`make up` też tworzy je od nowa).

## Konta demo

Jawne dane demo, nie sekrety: występują tylko w lokalnym stosie, a ich źródłem są realmy w `infra/keycloak/realms/`.
Kod TOTP panelu: SHA1, 6 cyfr, 30 s. Sekret w base32 dodaj ręcznie w aplikacji uwierzytelniającej albo użyj URI
`otpauth://totp/Worf:<login>?secret=<sekret>&issuer=Worf&algorithm=SHA1&digits=6&period=30` (np. do wygenerowania
kodu QR).

| Realm | Login | Hasło | TOTP (base32) |
|---|---|---|---|
| `shop` | `jan.kowalski@example.com`, `anna.nowak@example.com` | `Klient-Demo-1` | — |
| `backoffice` | `admin` | `Pracownik-Demo-1` | `MRSW23ZNORXXI4BNMFSG22LOFUYDAMBR` |
| `backoffice` | `support` | `Pracownik-Demo-1` | `MRSW23ZNORXXI4BNON2XA4DPOJ2C2MBR` |
| `backoffice` | `warehouse` | `Pracownik-Demo-1` | `MRSW23ZNORXXI4BNO5QXEZLIN52XGZJR` |
| `backoffice` | `marketing` | `Pracownik-Demo-1` | `MRSW23ZNORXXI4BNNVQXE23FORUW4ZZR` |
| `backoffice` | `test-admin`, `test-support`, `test-warehouse`, `test-marketing` (konta testowe: wyjątek od TOTP) | `Konto-Testowe-1` | — |
| `backoffice` | `totp-setup`, `totp-target` (E2E mechanizmu TOTP: bez TOTP i bez wyjątku) | `Konto-Testowe-1` | — |

## Komendy Makefile

| Komenda | Działanie |
|---|---|
| `make up` / `make down` | start (z oczekiwaniem na zdrowe usługi) i zatrzymanie stosu |
| `make logs` / `make ps` | logi (ogon 100 linii, na żywo) i stan kontenerów |
| `make seed` | reset katalogu i dane demo |
| `make check` | analiza statyczna, lint, audyt podatności zależności produkcyjnych wszystkich aplikacji i kontrola digestów obrazów bazowych |
| `make test` | testy wszystkich aplikacji |
| `make e2e` | testy Playwright na działającym stosie (po `make up` i `make seed`) |
| `make e2e-check` | kontrola typów pakietu `e2e` (bez usług stosu) |
| `make api-client` | generowanie klientów TypeScript z dokumentów OpenAPI (`apps/api/openapi*.json`) |
| `make keycloak-reset` | import realmów Keycloak od nowa |
| `make -C apps/<api\|store\|admin> <cel>` | cele jednej aplikacji, m.in. `check`, `test`, `shell` oraz w api `migrate`, `openapi-lint` |

## Testy i kontrola jakości

```bash
make check   # PHPStan, Deptrac, PHP CS Fixer; ESLint i TypeScript w sklepie i panelu; audyt zależności (composer, npm);
             # obrazy bazowe Dockerfile z digestem
make test    # PHPUnit i Vitest wszystkich aplikacji
make -C apps/api test   # jedna aplikacja: make -C apps/<api|store|admin> <cel>
make e2e     # testy Playwright na działającym stosie (najpierw make up i make seed)
```

Komendy działają w kontenerach postawionych przez `make up`. Wszystkie testy API, także te na usługach stosu,
wymagają działającego stosu. Poziomy CI (szybkie `quick` dla PR do `develop`, pełne CI z testami E2E przed merge'em do
`main`) opisuje [`docs/features/ci/spec.md`](features/ci/spec.md).
