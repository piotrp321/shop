---
name: security
description: "Wiedza o bezpieczeństwie aplikacji tego sklepu: dwa realmy Keycloaka, votery i role, granice zaufania BFF i API, klasy dziur z audytów, przepływ sekretów i danych osobowych, limity nadużyć. Użyj przed projektem i przed oddaniem zmiany uwierzytelniania, uprawnień, nowej trasy publicznej, wejścia, danych osobowych, sekretów, uploadu, nagłówków, CORS, ciasteczek, rate limitów, płatności albo webhooków."
---

# Bezpieczeństwo aplikacji

Reguły obowiązujące zawsze są w `CLAUDE.md` (wskazane sekcjami) i nie są tu powtarzane. Bezpieczeństwo agentów:
`docs/adr/agent-security.md`. Źródła: `docs/reports/security-review-2026-11-10.md` (SR-*) i
`docs/reports/security-audit-2026-11-18.md` (SA-*; model zagrożeń sekcja 3, powierzchnia ataku 4, brakujące testy 10).
Raporty są przypięte do rewizji: stan znaleziska sprawdzaj w kodzie.

Natywny `/security-review` nie wie, że: trasa poza `/api/v1` nie ma firewalla; `ROLE_STAFF` przepuszcza każdą rolę
panelu; Varnish trzyma odpowiedź według `Cache-Control`; maskowanie danych ma cztery kopie (api, sklep, panel, Alloy);
etap demo dopuszcza przestój, ale nie lukę.

## Tożsamość i uprawnienia

Reguły: `apps/api/CLAUDE.md`, „API”; logowanie: `apps/store/CLAUDE.md` i `apps/admin/CLAUDE.md`, „Logowanie”.

- Firewall wybiera ścieżka (`apps/api/config/packages/security.yaml`): `^/api/v1/admin` tylko token realmu `backoffice`
  z `aud` `backoffice-api`, reszta `/api/v1` tylko `shop` z `shop-api`. Trasa poza `/api/v1` (`/health`,
  `/payment-simulator/*`) jest publiczna z definicji.
- `access_control`: pierwsza pasująca reguła wygrywa, domyślnie `ROLE_CUSTOMER`. Publiczna trasa to jawny wpis
  `PUBLIC_ACCESS` z zakotwiczonym wyrażeniem (`$` pasuje też przed końcowym newline, dla dokładnej ścieżki ściślejsze
  jest `\z`) i `methods: [GET, HEAD]` (bez `methods:` otwiera też zapisy). Wpis stawiasz przed regułą ogólną, która by go przykryła.
- Uprawnienia panelu (`docs/features/staff-rbac/spec.md`): klucze `PermissionCatalog` z ról i uprawnień indywidualnych
  w Shop, czytane jednym zapytaniem na żądanie; superadministrator to rola realmu `admin`. `ROLE_STAFF` znaczy
  „choć jedno uprawnienie” (SA-32): trasa chroniona samym `ROLE_STAFF` ujawnia dane każdemu pracownikowi. Każda trasa
  ma `#[IsGranted(PermissionCatalog::…)]`; podgląd nie daje operacji (eksportu, anulowania, zwrotu). Voter modułu tylko
  dla warunku obiektu albo stanu: `PermissionVoter` głosuje wyłącznie bez podmiotu, więc przy strategii `affirmative`
  nie przepuszcza ograniczeń obiektu. `AdminRouteAccessTest` bierze trasy z routera.
- Zmiany ról i dostępu oraz operacje na kontach pracowników podlegają regule przewagi (`AccessRules`, `StaffDominance`):
  nikt nie nadaje uprawnień, których nie ma, nie zmienia konta szerszego od siebie, własnego ani superadministratora.
  Nowa operacja na cudzym koncie (STAFF-ADMIN: e-mail, aktywacja, zaproszenie) woła `StaffDominance::assert`.
  Role biznesowe nie są rolami realmu; nowej roli realmu nie dodajesz bez decyzji właściciela.
- TOTP panelu (`docs/features/admin-totp/spec.md`): z kodu zwalnia tylko rola `totp-exempt` nadana kontu bezpośrednio,
  nigdy przez grupę, rolę złożoną ani domyślną. Nowy formularz OTP dostaje konfigurację `totp-unless-exempt`. Zakazany
  warunek z `negate` na roli (po usunięciu roli otwiera logowanie bez kodu wszystkim). Uprawnienie do kont personelu i
  stanu TOTP ma tylko konto usługi `backoffice-api`, sekret tylko w Deploymencie `api`.
- Klient: tożsamość tylko z `#[CurrentUser]`. Gość ma dwa klucze: losowy id koszyka i `Order-Access-Token` zamówienia
  (`Ordering\Domain\AccessToken`, `Payment\Application\PaymentAccess`). Koszyk klienta użyty jako gościa to 404. Nowy
  zasób gościa dostaje taki klucz, nie numer.
- API nie ufa żadnemu nagłówkowi tożsamości z BFF ani proxy: BFF woła API tokenem klienta z sesji albo anonimowo.
  Token serwisowy albo nagłówek „kto pyta” to decyzja właściciela.

## Wejście: co jest niezaufane

- Wszystko z przeglądarki i internetu, także przez BFF: treść, parametry, nagłówki, ciasteczka (poza podpisem), webhook
  przed weryfikacją podpisu, upload, wartości w bazie zapisane przed zmianą reguły.
- BFF przekazuje do API tylko pola kontraktu: `GUEST_ORDER_FIELDS`, `CUSTOMER_ORDER_FIELDS`
  (`apps/store/src/checkout/api.ts`), `["provider"]` płatności, przez `pickFields`; `cartId` z ciasteczka, kupujący z
  sesji. Nowe pole dopisujesz do listy (mass assignment).
- Adres klienta tylko przez `ClientIp` (`Shared\Infrastructure\Http`); `CLIENT_IP_HEADER` jest wiarygodny wyłącznie za
  `ipAllowList` Cloudflare (`docs/features/hardening/spec.md`, D2, D3). `X-Forwarded-For` i `trusted_proxies` nie są
  używane; włączenie zmienia klucz wszystkich limitów.
- Teksty: jedna reguła w `App\Shared\Domain\Text` (spec `api-input-contract`). Klasy znalezisk: białe znaki Unicode
  (NBSP, U+3000), znaki niewidoczne, C1 i separatory linii, zły UTF-8, UUID wielkimi literami i nil/max, duplikat
  różniący się wielkością liter, typ tablicowy (`q[]=`). Wartości testowe:
  `apps/api/tests/Support/InputConformance/InputValues.php`.
- Rozmiar treści: Caddy (`apps/api/docker/frankenphp/Caddyfile`, 1 MiB, wyjątek tylko dla uploadu), BFF
  `readJsonObject`/`readBodyText`. Nowa trasa z większą treścią to wyjątek w Caddyfile i middleware `buffering` chartu
  (`docs/features/abuse-limits/spec.md`, D10), nie wyższy limit globalny.
- Upload: typ po zawartości, ale wymiary z nagłówka, a dane doklejone po obrazie przechodzą (SR-5). Bezpieczne tylko
  dlatego, że oryginału nic nie serwuje: obraz wychodzi przez imgproxy z adresem z `ImgproxyUrlGenerator`.
- CSRF zapisów BFF: `refuseForeignWrite` (`apps/store/src/cart/bff.ts`); nowy route handler zapisu go woła. Wzorce: skill `store-bff`.

## Klasy nadużyć znalezione tutaj

Tanie nadużycia anonima z jednego adresu: SA-03, SA-04, SA-12…SA-15, SA-30, SR-16…SR-18. Przy nowej publicznej operacji
pytaj o każdą drogę:

- tworzenie bez limitu (koszyki gościa, wiersze żyjące dni);
- wyrocznia mówiąca, czy wartość istnieje (podgląd kodu rabatowego);
- rezerwacja zasobu bez zapłaty (stan, kod z limitem). Limiter liczy żądania, nie zasoby: zasób ogranicza roszczenie z
  wygaśnięciem (`UnpaidOrderClaimRecord`, abuse-limits D6–D8);
- równoległe żądania trzymające wątki FrankenPHP (HTTP w transakcji, czekanie na blokadę); wzór: blokada bez czekania
  i 409 (`PostgresPaymentStartLock`, D9);
- duża albo wolna treść, wzrost cache z dowolnych adresów (Varnish), zalew Sentry błędnymi tokenami;
- limitery mają blokadę licznika (`RateLimitLockFactory`) i fail open przy awarii Redisa (hardening D7). Test limitu:
  limit + 1 żądań i obejścia (inny nagłówek adresu, zmiana trasy gościa i klienta, prefiks IPv6 /56).

## Sekrety i dane osobowe

- Sekrety: compose `infra/scripts/init-env.sh` i `.env.local`, klaster Sealed Secrets. Kontener dostaje tylko klucze,
  których używa (`shop.secretEnv` w `_helpers.tpl`, `infra/k8s/tests/test_secrets.py`; SA-05): nowy klucz do zestawu
  kontenera. Zestaw `api` jest wspólny dla API, workerów i Jobów. Każdy pod ma domyślną odmowę ruchu, a dozwolone
  przepływy to wiersze tabeli w `network-policies.yaml` (SA-06); Redis ma osobnych użytkowników ACL dla API (`api:*`) i sklepu (sesje), RabbitMQ użytkownika bez tagu `administrator`, Garage osobny klucz tylko do odczytu zdjęć dla imgproxy (`docs/features/deploy-ops/spec.md`, „Sieć klastra”), a Elasticsearch
  wymaga uwierzytelnienia (konta `shop`, `exporter`, `elastic`).
- Fronty są publiczne (`/config.js`, DSN Sentry, bundle). Tokeny sklepu tylko w sesji w Redisie, panelu tylko w pamięci.
  Sekret w `NEXT_PUBLIC_*` albo `VITE_*` to wyciek.
- Logi i Sentry: SDK usuwa `Authorization`, `Cookie`, `Order-Access-Token`, query stringi, treść żądań, parametry SQL
  (`docs/features/sentry/spec.md`). Maskowanie wzorcami to siatka: imię w komunikacie wyjątku przejdzie, a id koszyka
  gościa i kod rabatowy przechodzą przez Alloy (SA-39). Komunikaty wyjątków i logów bez wejścia użytkownika.
- Dane osobowe nie idą w ścieżce ani query. Odpowiedź zależna od sesji ma `private, no-store`, a HTML katalogu nie
  zależy od sesji (inaczej Varnish poda ją innej osobie).
- Dane osobowe zamówień rzeczywistych (`demo = false`) i kopie w `ordering_customer` retencja usuwa po 30 dniach
  (`docs/features/privacy/spec.md`); eksportu i usuwania na żądanie nie ma (SA-21). Nowe pole albo kopia danych
  osobowych wchodzi do partii retencji (`DbalOrderPersonalData`) i specyfikacji.

## Sprawdzenie na działającym stosie

- Uprawnienia sprawdzasz statusem API, nie ukryciem przycisku. `e2e/support/kc_login.py`: `staff --account
  test-admin|test-support|test-warehouse|test-marketing` (token realmu `backoffice`, `--json` z refresh), `customer
  --store … --cookie-jar <plik> --account jan|anna` (przez sklep, token klienta nie opuszcza Redisa). Konta testowe
  mają role seeda (`backoffice:seed-demo`). W testach dostęp dają `GrantsStaffAccess` (role i uprawnienia w bazie)
  i `TestTokenFactory` (token bez uprawnień, klienta, cudzy `sub`; `apps/api/tests/Support/Security`).
- Macierz: bez tokenu (401), token drugiego realmu (401), pracownik bez uprawnienia (403 przed walidacją), z
  uprawnieniem, `HEAD` jak `GET`, gość z cudzym tokenem zamówienia i klient A na zasobie B (404). Klient A wobec B:
  test funkcjonalny z dwoma `sub` albo dwa pliki ciasteczek przez BFF.

## Zależności i obrazy

`audit` każdej aplikacji w `check`; wyjątek tylko w Composerze (`config.audit.ignore`, `apps/api/CLAUDE.md`). Digesty:
`make/base-images.mk`, chart: `infra/k8s/CLAUDE.md`. Brak wyniku w bazie podatności nie dowodzi braku podatności
(opóźnienie OSV): przy komponencie z własną powierzchnią (Keycloak, imgproxy, Next.js, FrankenPHP) czytaj noty wydania.

## Decyzje właściciela

Przynieś przed implementacją: wartości limitów i fail open; nową publiczną trasę, host albo usługę z ingressem; CSP i
nagłówki (sklep bez `script-src` to decyzja D10); realmy (hasła, limit logowań, klienci, przekierowania); nowy sekret i
zależność; przyjęcie ryzyka zamiast naprawy (`Critical`/`High` blokuje publiczne demo, hardening D12, D19); dane
osobowe i retencję; operatora płatności i symulator (SA-02). Luki nie wpisujesz do specyfikacji jako przyjętej bez jego decyzji.
