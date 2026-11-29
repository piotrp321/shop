Niczego nie uruchamiałem ani nie zmieniałem. Poniższe wnioski wynikają z kodu i konfiguracji repo. Komendy diagnostyczne niżej uruchamiasz sam.

## 1. „all predefined address pools have been fully subnetted”

**Przyczyna.** To błąd demona Dockera, a nie stosu. `compose.yaml` dołącza `infra/docker-compose.yml`, który nie definiuje własnych sieci. Każdy projekt Compose dostaje więc własną sieć `<COMPOSE_PROJECT_NAME>_default`, a demon wycina ją z domyślnych pul adresów. Domyślne pule Docker Desktop mieszczą kilkadziesiąt takich sieci. Na tym hoście sieci przybywa z wielu źródeł:
- osobny projekt na każdy worktree, a bez `.env` nazwa projektu to nazwa katalogu, więc każdy nowy worktree to nowa sieć;
- stosy AO i zadań (`.ao/setup`);
- klastry k3d (`sm-*`, `ld-*`, `mon-*` ze skryptów `infra/k8s/scripts/`);
- sieci tworzone przez `exporters.sh` i `load/test/cookies.sh`.

Sieć zostaje po każdym projekcie, którego nikt nie zamknął przez `docker compose down`. Dzieje się tak np. po usunięciu worktree przy działającym albo zatrzymanym stosie. W końcu pula się wyczerpuje.

**Co zrobić.**
1. Sprawdź, co zajmuje pulę: `docker network ls` i `docker ps -a --format '{{.Names}}\t{{.Status}}'`. Zwróć uwagę na sieci projektów, których worktree już nie istnieje.
2. Zamknij tylko swoje porzucone projekty: `docker compose -p <projekt> down`. Opcja `-v` kasuje dane, więc dodaj ją tylko wtedy, gdy wolumeny są niepotrzebne. Nie rób `docker network prune` ani `docker system prune`: na tym hoście pracują inne sesje i stosy, a prune usuwa też sieci zatrzymanych stosów innych osób (to samo zakazuje wykonawcom `.claude/agents/developer.md`). Najpierw uzgodnij to z innymi sesjami.
3. Trwałe rozwiązanie to ustawienie hosta, nie repo: `default-address-pools` w konfiguracji demona (Docker Desktop, Settings, Docker Engine), np. `{"base":"10.200.0.0/16","size":24}`. Taka pula mieści setki sieci /24. To zmiana ustawień demona: wymaga restartu Dockera, a restart zatrzymuje wszystkie stosy na hoście. Decyzja należy do Ciebie.
4. Nie wpisuj stałej podsieci w `infra/docker-compose.yml`. Kolidowałaby między worktree, a `infra/varnish/default.vcl` celowo zakłada, że podsieć różni się między projektami.
5. Nowy worktree powinien od początku mieć własny `.env` z `COMPOSE_PROJECT_NAME` i wolnymi portami (wzór w `.env.example` i `README.md`, „Porty i kilka stosów naraz”). Tego worktree to też dotyczy: w katalogu nie ma `.env`.

## 2. 401 na poprawny token pracownika

**Jak API sprawdza token.** Firewall `admin` (`apps/api/config/packages/security.yaml`) obejmuje tylko `^/api/v1/admin`. Sprawdza:
- podpis RS256 kluczem z JWKS realmu `backoffice`, pobranym przez `KEYCLOAK_INTERNAL_URL` (`http://keycloak:8080`);
- `iss` równe `KEYCLOAK_PUBLIC_URL/realms/backoffice`, czyli `http://localhost:${KEYCLOAK_PORT}/realms/backoffice` (`apps/api/config/services.yaml`);
- `aud` zawierające `backoffice-api`;
- `exp`, `nbf` i `iat`.

Każde niepowodzenie kończy się tym samym 401 (`ProblemAuthenticationEntryPoint`). Brak roli pracownika dałby 403, nie 401, więc problem leży w weryfikacji tokena, a nie w uprawnieniach.

**Najbardziej prawdopodobna przyczyna (wynika z obejścia problemu 1): token z innego Keycloaka niż ten, którego używa API.**
- Realmy w `infra/keycloak/realms/` nie mają przypiętych kluczy, więc każdy Keycloak przy imporcie generuje własną parę RSA. Token z Keycloaka innego stosu (głównego checkoutu na 8080, innego worktree, starego stosu) ma inny `kid` i podpis, a często też inne `iss` (inny port). Nowe API go odrzuci.
- Typowe scenariusze:
  - po obejściu zmieniasz `KEYCLOAK_PORT` albo `COMPOSE_PROJECT_NAME`, a token bierzesz z panelu albo Keycloaka pod starym adresem;
  - `load/admin-token.py` czyta `KEYCLOAK_PORT` z `.env` worktree albo ze zmiennej środowiska powłoki, a wyeksportowana zmienna z innej sesji wygrywa;
  - otwierasz panel na `localhost:5173`, który należy do innego stosu.
- Wariant z cache: `cache.oidc` to pula plikowa w `apps/api/var/cache/dev`, a ten katalog jest bind mountem z worktree i przeżywa odtworzenie stosu (TTL do 1 h). Jeśli w ramach obejścia stos postawiono drugi raz (`down -v`, inna nazwa projektu, nowa baza Keycloaka), API może trzymać JWKS poprzedniego Keycloaka. Wtedy nawet token z bieżącego Keycloaka nie przejdzie, dopóki cache nie wygaśnie.
- Wariant z rozjechaną konfiguracją: `KEYCLOAK_PORT` zmieniony po utworzeniu kontenerów, a odtworzona tylko część usług. `docker compose restart` nie czyta env od nowa, więc `KC_HOSTNAME` Keycloaka i `KEYCLOAK_PUBLIC_URL` API wskazują wtedy różne porty.

**Inne przyczyny, które warto wykluczyć:**
- żądanie poza `/api/v1/admin` z tokenem pracownika: firewall `shop` oczekuje realmu `shop` i `aud: shop-api`, więc daje 401;
- token spoza klienta `admin` realmu `backoffice` (np. `admin-cli` albo realm `master`): nie ma mappera `backoffice-api audience`, więc nie ma `aud: backoffice-api`;
- wygasły token albo zegar VM Dockera rozjechany po uśpieniu Maca (`exp`, `iat`, `nbf`).

**Diagnoza (komendy do uruchomienia przez Ciebie).**
1. Logi API: `docker compose logs api | grep -i security`. W `dev` kanał `security` loguje JSON na stderr, a `OidcTokenHandler` zapisuje powód odrzucenia (podpis, issuer, audience, ważność).
2. Rozkoduj payload i nagłówek tokena (`iss`, `aud`, `azp`, `exp`, `kid`) i porównaj z:
   - `docker compose exec api printenv KEYCLOAK_PUBLIC_URL`;
   - `curl -s localhost:$KEYCLOAK_PORT/realms/backoffice/.well-known/openid-configuration`, pole `issuer`;
   - `kid` z `.../realms/backoffice/protocol/openid-connect/certs`.
3. Sprawdź, czy port, z którego bierzesz token, należy do tego projektu: `docker compose ps` w tym worktree.

**Naprawa.**
- Weź token z Keycloaka tego stosu: panel i Keycloak pod portami z `.env` tego worktree. Dopilnuj, żeby w powłoce nie było wyeksportowanego `KEYCLOAK_PORT` ani `ADMIN_PORT` z innej sesji.
- Po zmianie portów albo nazwy projektu odtwórz całość przez `make up`, nie przez `restart`.
- Jeśli to stary JWKS w cache: wyczyść pulę `cache.oidc` w kontenerze API (`docker compose exec api bin/console cache:pool:clear cache.oidc`) albo poczekaj na wygaśnięcie TTL.
- Jeśli `iss` zawiera inny port niż `KEYCLOAK_PUBLIC_URL`: pod tymi adresami działają różne konfiguracje stosu, więc odtwórz stos przez `make up` z poprawnym `.env`.

## Otwarte decyzje (Twoje)
- Czy ustawić `default-address-pools` w demonie Dockera. Wymaga restartu Dockera, który zatrzymuje wszystkie stosy na hoście.
- Które porzucone projekty Compose i sieci usunąć: tylko własne i po uzgodnieniu z innymi sesjami. Usunięcie wolumenów to utrata danych tych stosów.
- Ewentualne zgłoszenie, żeby nowy worktree dostawał `.env` automatycznie (dziś to krok ręczny). Wymaga osobnego planu.
