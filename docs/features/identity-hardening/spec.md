# IDENTITY-HARDENING: Keycloak skonfigurowany jak dla prawdziwych kont

Epik #774 (pozycje #414, #415). Źródło: `docs/reports/security-audit-2026-11-18.md` (P1 poz. 9, P3, epiki 4 i 8).
Konta klientów i pracowników są chronione, a ustawienia bezpieczeństwa realmów z repozytorium docierają do istniejącego
realmu na serwerze. Polityka haseł (SA-08) jest już zrobiona w ABUSE-LIMITS (D11).

Zakres: `infra/keycloak/realms`, `infra/k8s/charts/shop` (szablony realmów, Job `keycloak-config`, middleware'y,
ingress), `infra/k8s/tests`, `infra/k8s/scripts`, `apps/store/src/auth`, `apps/store/app/auth`, `apps/store/src/cart`,
`apps/store/src/checkout`, `apps/store/src/lib`, `apps/store/next.config.ts`, `apps/admin/docker`,
`apps/api/config/packages`, `apps/api/src/Payment/UI/Http`, `apps/api/src/Pricing/UI/Http`,
`apps/api/src/Catalog/Infrastructure/Image`, `apps/api/src/Shared/Infrastructure`, testy tych miejsc, dokumentacja
funkcji, których dotyczy zmiana.

## Stan przed epikiem

| Pozycja | Stan |
|---|---|
| SA-08 / SR-6 polityka haseł | zrobione (ABUSE-LIMITS D11), poza zakresem |
| SA-09 limit na adres, ROPC `admin-cli` | brak; `admin-cli` z `directAccessGrantsEnabled` w obu realmach; ingress `auth` bez limitu |
| SA-10 ustawienia w istniejącym realmie | częściowo: `<realm>.settings.json` niesie SMTP, politykę haseł, motyw i rejestrację; brute force, zdarzenia, tokeny i flagi klientów tylko przy tworzeniu realmu |
| SA-11 zdarzenia | wyłączone w obu realmach |
| SA-24 blokada cudzego konta | domyślny „quick login check” (2 próby w 1 s → 60 s blokady) |
| SA-25 enumeracja przy rejestracji | „E-mail już istnieje.” |
| SA-26 wylogowanie i refresh | BFF usuwa sesję, refresh token nierotowany, bez unieważnienia po stronie Keycloaka |
| SA-27 cookies, HSTS | `store_session`, `store_login`, cookies koszyka i kasy bez prefiksu; HSTS bez `includeSubDomains` |
| SA-28 `redirectUris` panelu | `${ADMIN_URL}/*` i `post.logout.redirect.uris: "+"`; panel używa `/auth/callback` i `/` |
| SA-29 / SR-1 CSP, `X-Powered-By` | CSP sklepu bez `default-src`, panelu bez `default-src`, `connect-src`, `form-action`; `X-Powered-By: Next.js` |
| SA-32 odczyty panelu | kody rabatowe czyta pracownik z `marketing.discount_codes.manage`, promocje z `marketing.promotions.manage` |
| SA-41 `sentry-trace` | API kontynuuje decyzję próbkowania każdego klienta |
| SA-42 informacyjne | klucz SPX stały; zrzuty `pg_dump` zostają na wolumenie; stan przez koszyk, numery zamówień |
| SR-5 upload | dane za końcem obrazu przyjmowane |
| SR-13 IPv6 | klucz limitu `/64` |
| SR-15 `npm audit` dev | do sprawdzenia przy implementacji |
| F1–F4 (#415) | otwarte |

## Decyzje

Decyzje zaakceptował właściciel 2026-12-12 (D1, D2, D5, D11 w zmienionym brzmieniu).

- **D1 (SA-09, SA-24) limit na adres w ingressie `auth`:** middleware Traefika `rateLimit` na osobnym ingressie dla
  `/realms/{shop,backoffice}/login-actions/` i `/realms/{shop,backoffice}/protocol/openid-connect/token`: średnio 30
  żądań na minutę na adres, zryw 20; ponad limit 429. Adres to `clientIpHeader` (`CF-Connecting-IP` na produkcji), którego
  nie da się podrobić, bo `ipAllowList` wpuszcza do originu wyłącznie Cloudflare, a Cloudflare nadpisuje ten nagłówek
  (render chartu odrzuca nagłówek bez `ipAllowList`); bez `clientIpHeader` adres połączenia. BFF woła Keycloaka adresem
  wewnętrznym, więc limit dotyczy wyłącznie przeglądarek. Compose nie ma ingressu i limitu.
- **D2 (SA-24) blokada kont:** czasowa, w obu realmach (`bruteForceProtected: true`, `permanentLockout: false`), obok
  limitu D1, który zostaje bez zmian. Po 10 kolejnych błędnych hasłach (`failureFactor`) Keycloak odrzuca logowanie
  na to konto przez minutę, a każda następna dziesiątka wydłuża blokadę o minutę (`bruteForceStrategy: MULTIPLE`,
  `waitIncrementSeconds: 60`), najwyżej do 15 minut (`maxFailureWaitSeconds: 900`). Licznik zeruje udane logowanie
  albo godzina bez błędu (`maxDeltaTimeSeconds: 3600`). Osobna blokada Keycloaka za dwa błędy w krótkim odstępie jest
  wyłączona (`quickLoginCheckMilliSeconds: 0`): blokowałaby konto już po dwóch żądaniach. Blokada mija sama i nikt jej nie zdejmuje ręcznie; konta nie
  da się zablokować na stałe, a cudze konto najwyżej na czas trwania zgadywania (kompromis przyjęty przez
  właściciela: zgadywanie jednego hasła z wielu adresów, którego limit D1 nie widzi, zostaje ograniczone do 10 prób
  na okno blokady). Zablokowane konto dostaje ten sam komunikat co błędne hasło. Limit Traefika liczy pełny adres z `CF-Connecting-IP`: klient z siecią IPv6 /64 ma
  osobny kubełek na każdy adres, więc dla IPv6 limit D1 nie ogranicza zgadywania. Traefik grupuje po prefiksie
  (`ipStrategy.ipv6Subnet`) tylko adres z `X-Forwarded-For` albo połączenia, nie z nagłówka `requestHeaderName`;
  wymagałoby to zaufania nagłówkom Cloudflare w punkcie wejścia Traefika k3s (`forwardedHeaders.trustedIPs`), a błąd
  tej konfiguracji daje wszystkim klientom jeden kubełek albo podrabialny adres. Ograniczenie zostaje (właściciel:
  bez własnego middleware i usług).
- **D3 (SA-26) rotacja i unieważnienie:** `revokeRefreshToken: true`, `refreshTokenMaxReuse: 0` w obu realmach;
  wylogowanie w sklepie unieważnia refresh token w Keycloaku z serwera (endpoint `revocation`) przed przekierowaniem
  na `end_session`. Bez back-channel logout (okno do 5 min ważności access tokenu zostaje). Równoległe odświeżenia jednej sesji BFF
  serializuje blokada `lock:refresh:<id>` (`src/auth/refresh.ts`), więc rotacja nie wylogowuje klienta (na stosie: 3 rundy
  po 10 równoległych żądań z wygasającym tokenem, wszystkie 200, sesja zostaje). Keycloak przy drugim użyciu jednego
  refresh tokenu kończy sesję klienta (`Session doesn't have required client`). Każda karta panelu ma własny kod, więc
  własny łańcuch tokenów (sprawdzone: dwa kody w jednej sesji SSO odświeżane na przemian działają). Skrypty k6
  (`load/lib/admin.js`) nie dzielą już tokenu z pliku sesji: `setup` i każdy wirtualny użytkownik biorą własny kod
  ciasteczkami SSO z pliku `kc_login.py` (`prompt=none`).
- **D4 (SA-27) cookies i HSTS:** cookies sklepu z prefiksem `__Host-` przy `STORE_URL` z HTTPS (cookie logowania z
  `Path=/auth/callback`: `__Secure-`), lokalnie bez prefiksu; po wdrożeniu klienci są jednorazowo wylogowani, a koszyk
  gościa zaczyna się od nowa. HSTS z `includeSubDomains` (bez `preload`).
- **D5 (SA-25) enumeracja przez rejestrację:** Keycloak nie ma natywnego ustawienia, które ukrywa istnienie adresu w
  formularzu rejestracji (przy `duplicateEmailsAllowed: false` zawsze zwraca błąd „E-mail już istnieje.”, a
  `duplicateEmailsAllowed: true` psuje logowanie e-mailem). Zachowanie zostaje, ograniczone limitem D1 (ryzyko przyjęte
  przez właściciela); bez SPI, CAPTCHA i zmiany przepływu.
- **D6 (SA-11) zdarzenia:** `eventsEnabled` z typami logowania, rejestracji, zmian hasła, TOTP i ich błędów, retencja
  30 dni (zdarzenia zawierają adres IP); `adminEventsEnabled` z treścią zmian. Listener `jboss-logging` zostaje.
- **D7 (SA-10) krok wdrożenia:** `<realm>.settings.json` niesie też ustawienia brute force, zdarzeń i tokenów z pliku
  realmu (chart kopiuje je z pliku, brak klucza zatrzymuje render); `<realm>.client.<id>.json` niesie flagi
  bezpieczeństwa klientów (`directAccessGrantsEnabled`, `publicClient`, `standardFlowEnabled`,
  `implicitFlowEnabled`, PKCE). Plik realmu ma klienta `admin-cli` z `directAccessGrantsEnabled: false`, więc Job
  ustawia to także w istniejącym realmie (`<realm>.client.admin-cli.json`; Job niczego nie usuwa, tylko ustawia). Test chartu sprawdza, że każde pole z listy bezpieczeństwa pliku realmu jest w plikach Joba.
- **D8 (SA-28):** `redirectUris: ["${ADMIN_URL}/auth/callback"]`, `post.logout.redirect.uris: "${ADMIN_URL}/"`.
- **D9 (SA-29, SR-1):** `poweredByHeader: false`; CSP panelu uzupełnione o `form-action 'self'` i
  `Cross-Origin-Opener-Policy: same-origin`. Odstępstwo: CSP sklepu bez zmian (nonce i `script-src` różniłyby HTML
  między odpowiedziami, a Varnish współdzieli HTML; `apps/store/CLAUDE.md`, „Nagłówki bezpieczeństwa”), panel bez
  `default-src`, `connect-src` i `img-src`, bo jego konfiguracja nginx jest statyczna i nie zna adresów wdrożenia.
- **D10 (SA-32):** odczyt kodów rabatowych i promocji (listy i szczegóły) tylko dla pracowników, którzy nimi zarządzają
  (`marketing.discount_codes.manage`, `marketing.promotions.manage`), jak w panelu (`apps/admin/src/auth/permissions.ts`).
  Zamówienia z danymi klientów widzi pracownik z `orders.view` (wysyłka ich potrzebuje).
- **D11 (SA-41):** API samo decyduje o próbkowaniu według `traces_sample_rate` i nie kontynuuje decyzji z nagłówków
  `sentry-trace`/`baggage` żadnego klienta, także panelu.
- **D12 (SA-42):** stan przez koszyk i kolejne numery zamówień przyjęte świadomie; zrzuty bazy usuwane po udanym
  `restic backup` nie dotyczy: repo i klaster nie robią zrzutów `pg_dump` (jedyną kopią jest backup VPS-a,
  runbook 5.4). Klucz SPX obrazu `dev` losowy przy budowie obrazu (`Dockerfile`, etap `dev`), nie w `init-env.sh`,
  bo klucz z tej listy byłby sekretem klastra. Token zamówienia gościa jako skrót: poza zakresem (PRIVACY).
- **D13 (SR-5):** bez kontroli danych za końcem obrazu: odrzucałaby poprawne zdjęcia z dopiskiem producenta (Motion
  Photo, trailer Samsunga), a dane ukryte w chunkach albo segmentach wewnątrz obrazu i tak by przeszły. Ochroną zostaje
  dotychczasowa kontrola typu, rozmiaru i wymiarów oraz serwowanie wyłącznie obrazów przetworzonych przez imgproxy
  (oryginały w prywatnym buckecie).
- **D14 (SR-13):** klucz limitu IPv6 `/56` (typowy przydział klienta) zamiast `/64`.
- **D15 (#415):** F1 wymaganie trasy webhooka na `ProviderCode`, F2 wspólne funkcje w `infra/k8s/scripts/tools.sh` (`cluster_failures`, `wait_for_traefik`; `all_ready` i
  `wait_ready` zostają w skryptach, bo mają różne reguły replik i obsługi błędu),
  F3 `src/lib/client-ip.ts`, F4 kody wyjścia `load.sh` w dokumentacji.
- **SR-15:** `npm audit --audit-level=high` z zależnościami dev sklepu i panelu: 0 podatności (2026-12-12), bez zmian.

## Weryfikacja

- Testy chartu: limit `auth`, pola bezpieczeństwa w plikach Joba, `redirectUris`, HSTS.
- Test Joba (`test_keycloak_config.py`): `admin-cli` bez ROPC, ustawienia realmu w istniejącym realmie.
- Testy sklepu: nazwy cookies, unieważnienie przy wylogowaniu; API: trasy odczytu × uprawnienia, webhook.
- Na stosie: ROPC `admin-cli` → 400, zdarzenia w `event_entity`, druga próba tym samym refresh tokenem → 400,
  `redirect_uri` panelu na inną ścieżkę → 400; pełne e2e logowania klienta i panelu.
