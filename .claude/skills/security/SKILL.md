---
name: security
description: "Wiedza o bezpieczeństwie aplikacji tego sklepu: dwa realmy Keycloaka, votery i role, granice zaufania BFF i API, klasy dziur z audytów, przepływ sekretów i danych osobowych, limity nadużyć. Użyj przed projektem i przed oddaniem zmiany uwierzytelniania, uprawnień, nowej trasy publicznej, wejścia, danych osobowych, sekretów, uploadu, nagłówków, CORS, ciasteczek, rate limitów, płatności albo webhooków."
---

# Bezpieczeństwo aplikacji

Cel: zmiana dotykająca bezpieczeństwa jest zaprojektowana i sprawdzona względem tego, jak zabezpieczenia działają
tutaj, i względem klas dziur, które audyty tu znalazły. Reguły obowiązujące zawsze są w `CLAUDE.md` (wskazane niżej
sekcjami) i ich tu nie powtarzam. Bezpieczeństwo samych agentów (prompt injection, bramka treści z GitHuba) to osobny
temat: `docs/adr/agent-security.md`.

Źródła: `docs/reports/security-review-2026-11-10.md` (SR-*), `docs/reports/security-audit-2026-11-18.md` (SA-*,
model zagrożeń w sekcji 3, mapa powierzchni ataku w sekcji 4, brakujące testy w sekcji 10). Raporty są przypięte do
rewizji: stan znaleziska sprawdzaj w kodzie, nie w raporcie.

## Natywny `/security-review`

Uruchom go na gałęzi po implementacji zmiany z obszarów z opisu skilla, przed oddaniem do przeglądu. Robi przegląd
ogólny; nie wie, że: trasa poza `/api/v1` nie ma firewalla; `ROLE_STAFF` przepuszcza każdą rolę panelu; Varnish trzyma
odpowiedź według `Cache-Control`; maskowanie danych ma cztery kopie (api, sklep, panel, Alloy); etap demo dopuszcza
przestój, ale nie lukę. Jego znaleziska oceń według tego skilla, a ryzyka, których nie zgłosił, sprawdź z list niżej.

## Tożsamość i uprawnienia

Reguły: `apps/api/CLAUDE.md`, „API” (firewalle, votery, `ROLE_STAFF`, właściciel zasobu, 404 dla cudzego), logowanie:
`apps/store/CLAUDE.md`, „Logowanie”, i `apps/admin/CLAUDE.md`, „Logowanie” oraz „Dane i API”.

- Ścieżka wybiera firewall (`apps/api/config/packages/security.yaml`): `^/api/v1/admin` przyjmuje tylko token realmu
  `backoffice` z `aud` `backoffice-api`, reszta `/api/v1` tylko `shop` z `shop-api`. Ścieżka poza `/api/v1` (`/health`,
  `/payment-simulator/*`) nie ma firewalla, więc nowa trasa tam jest publiczna z definicji.
- `access_control`: pierwsza pasująca reguła wygrywa, domyślnie `ROLE_CUSTOMER`. Publiczna trasa to jawny wpis
  `PUBLIC_ACCESS` z wyrażeniem zakotwiczonym. Wpisy publiczne kończą się dziś `$`; tylko `/api/v1/admin/me` ma `\z`,
  bo `$` pasuje też przed końcowym znakiem nowej linii (komentarz w pliku), więc przy dokładnej ścieżce `\z` jest
  ściślejsze. Publiczny odczyt ma `methods: [GET, HEAD]`, bo wpis bez `methods:` otwiera też zapisy pod tą ścieżką.
  Wpis stawiasz przed regułą ogólną, której ścieżka by go przykryła.
- Trasa panelu dostaje `ROLE_STAFF` sama, a `AdminRouteAccessTest` bierze trasy z routera. SR-4 (konto bez żadnej
  roli czytało panel, bo `StaffUser::getRoles()` zawsze dawało `ROLE_STAFF`) jest naprawione: `ROLE_STAFF` ma tylko
  konto z rolą, czego pilnuje ten test. Stan obecny (SA-32): `ROLE_STAFF` znaczy „każda rola”, więc odczyt chroniony
  samym `ROLE_STAFF` albo voterem, który przepuszcza każdego `AuthenticatedStaffMember`, ujawnia dane każdej roli
  (np. kody rabatowe, a zamówienia z danymi klientów czyta rola `warehouse`). Gdy dane nie są dla wszystkich ról,
  trasa ma `#[IsGranted]` z atrybutem votera modułu (`<Moduł>/Infrastructure/Security/*Voter.php`),
  sprawdzany testem macierzy ról (audyt, sekcja 10: części voterów takiego testu brakuje).
- Rozdział uprawnień liczy skutek, nie nazwę akcji: rola `marketing` bez `CHANGE_PRICE` obniża cenę promocją i kodem
  (audyt, sekcja 9). Nowe uprawnienie oceniaj po tym, co da się nim osiągnąć innymi trasami.
- Nowa rola personelu: `StaffUser::STAFF_ROLES`, `infra/keycloak/realms/backoffice.json`, voter i chart w tym samym PR
  (główny `CLAUDE.md`, „Sposób pracy”, punkt o chartcie). Istniejącego klienta albo roli Job `keycloak-config` w klastrze
  nie zmieni (`infra/k8s/CLAUDE.md`, „Chart a compose”): taka zmiana wymaga kroku w Jobie i decyzji właściciela.
- TOTP panelu (`docs/features/admin-totp/spec.md`): z kodu zwalnia tylko rola `totp-exempt` nadana kontu
  bezpośrednio; nigdy przez grupę, rolę złożoną ani rolę domyślną (Job `keycloak-config` kończy się wtedy błędem), bo
  Conditional OTP Form sprawdza `hasRole` ze wszystkimi tymi drogami. Nowy formularz OTP w realmie dostaje tę samą
  konfigurację `totp-unless-exempt`. Warunek z `negate` na roli (brak roli = brak TOTP) jest zakazany: po usunięciu roli
  otwiera logowanie bez kodu wszystkim. Uprawnienie do kont personelu i stanu TOTP ma tylko konto usługi
  `backoffice-api`, którego sekret dostaje wyłącznie Deployment `api`.
- Klient: tożsamość tylko z `#[CurrentUser]` (`AuthenticatedCustomer`, `AuthenticatedStaffMember`). Gość ma dwa klucze:
  losowy id koszyka gościa i `Order-Access-Token` zamówienia (`Ordering\Domain\AccessToken`, `Payment\Application\
  PaymentAccess`). Koszyk klienta użyty jako koszyk gościa to 404. Nowy zasób gościa dostaje taki klucz, nie numer.
- API nie ufa żadnemu nagłówkowi tożsamości z BFF ani proxy (audyt, B.2): BFF nie ma tokenu serwisowego i woła API
  tokenem klienta z sesji albo anonimowo. Token serwisowy albo nagłówek „kto pyta” zmienia ten model: decyzja
  właściciela.
- Odrzucone próby z audytu (nie przerabiaj ich, ale nie psuj): `alg=none`, HS256 z kluczem publicznym, klucz z nagłówka
  `jwk`/`jku`, token przeterminowany, ID token i refresh token zamiast access tokenu, token drugiego realmu, token
  klienta `admin-cli` bez `aud`, token w query, obejście ścieżką (`//`, `%2f`, `/index.php/…`).

## Wejście: co jest niezaufane

- Niezaufane jest wszystko z przeglądarki i z internetu, także przez BFF: treść, parametry, nagłówki, ciasteczka
  (poza podpisem), webhook przed weryfikacją podpisu, plik uploadu, wartości w bazie zapisane przed zmianą reguły
  (zamówienie z tabulatorem w `full_name` dawało potem 422 przy odczycie: `docs/features/api-input-contract/spec.md`).
- BFF przekazuje do API tylko pola kontraktu: listy `GUEST_ORDER_FIELDS` i `CUSTOMER_ORDER_FIELDS`
  (`apps/store/src/checkout/api.ts`) i `["provider"]` płatności (`payment-bff.ts`), wybierane funkcją `pickFields`;
  `cartId` bierze z ciasteczka, kupującego z sesji (`apps/store/CLAUDE.md`, „Kasa”). Nowe pole dopisujesz do właściwej
  listy, a nie przekazujesz treści przeglądarki w całości (mass assignment).
- Adres klienta: tylko serwis `ClientIp` (`Shared\Infrastructure\Http`); nagłówek `CLIENT_IP_HEADER` jest wiarygodny
  wyłącznie za `ipAllowList` Cloudflare, a schemat chartu odrzuca render bez niej (`docs/features/hardening/spec.md`,
  D2, D3). `X-Forwarded-For` i `trusted_proxies` nie są używane; ich włączenie zmienia klucz wszystkich limitów.
- Teksty: jedna reguła w `App\Shared\Domain\Text` (spec `api-input-contract`, etap 2). Klasy, które dały tu znaleziska:
  same białe znaki Unicode (NBSP, U+3000), znaki niewidoczne, C1 i separatory linii, nieprawidłowy UTF-8, UUID wielkimi
  literami i UUID nil/max, duplikat różniący się wielkością liter, typ tablicowy (`q[]=`). Wartości do testów:
  `apps/api/tests/Support/InputConformance/InputValues.php`; strażniki zamkniętych list: `apps/api/CLAUDE.md`, „API”.
- Rozmiar i czas treści: Caddy w `apps/api/docker/frankenphp/Caddyfile` (1 MiB, wyjątek tylko dla ścieżki uploadu),
  BFF sklepu `readJsonObject`/`readBodyText` (`apps/store/src/cart/bff.ts`, `json-body.ts`). Nowa trasa z większą treścią
  to wyjątek w Caddyfile i w middleware `buffering` chartu (`docs/features/abuse-limits/spec.md`, D10), nie wyższy limit
  globalny.
- Upload: typ po zawartości i limity są (`apps/api/CLAUDE.md`, „Infrastruktura”), ale wymiary pochodzą z nagłówka pliku,
  a dane doklejone po obrazie przechodzą (SR-5). Bezpieczne jest to tylko dlatego, że oryginału nic nie serwuje: obraz
  wychodzi wyłącznie przez imgproxy z podpisanym adresem z `ImgproxyUrlGenerator`. Nie wystawiaj adresu oryginału.
- Tekst gościa trafia do e-maili wysyłanych z adresu sklepu (SA-31: treść phishingowa w `fullName`). Zmiana treści
  e-maila albo włączenie prawdziwej poczty ocenia tę drogę.
- CORS (`apps/api/config/packages/nelmio_cors.yaml`): tylko origin `ADMIN_URL`, bez wyrażeń; nowy nagłówek żądania
  panelu dopisujesz do `allow_headers`, a origin sklepu nie potrzebuje CORS (woła API z serwera).
- Ochrona CSRF zapisów BFF (`apps/store/CLAUDE.md`, „Koszyk”) jest w `refuseForeignWrite` (`apps/store/src/cart/bff.ts`):
  nowy route handler zapisu woła ją, zamiast sprawdzać `Origin` po swojemu. Wzorce BFF: skill `store-bff`.

## Klasy nadużyć znalezione tutaj

Audyt 2026-11-18 (podsumowanie) widzi słabości w aktualności komponentów, odporności na tanie nadużycia dostępności,
izolacji w klastrze i brakujących funkcjach prawdziwego sklepu; autoryzacja też miała znaleziska (SR-4, SA-32 wyżej).
Tanie nadużycia anonima z jednego adresu to SA-03, SA-04, SA-12…SA-15, SA-30 i SR-16…SR-18. Przy nowej publicznej
operacji pytaj o każdą z tych dróg:

- tworzenie bez limitu (koszyki gościa, wiersze żyjące dni);
- wyrocznia, która odpowiedzią mówi, czy wartość istnieje (podgląd kodu rabatowego);
- rezerwacja zasobu bez zapłaty (stan i kod z limitem nieopłaconym zamówieniem). Limiter liczy żądania, nie zasoby:
  zasób ogranicza roszczenie z wygaśnięciem (`UnpaidOrderClaimRecord`, abuse-limits D6–D8);
- równoległe żądania trzymające wątki FrankenPHP: transakcja z wywołaniem HTTP w środku, czekanie na blokadę.
  Wzór: blokada bez czekania i od razu 409 (`PostgresPaymentStartLock`, D9);
- duża albo wolna treść, wzrost cache z dowolnych adresów (ISR), zalew Sentry błędnymi tokenami
  (`InvalidBearerTokenSentryTest`);
- limit ruchem równoległym: limitery mają blokadę licznika (`RateLimitLockFactory`) i fail open przy awarii Redisa
  (hardening D7). Test limitu wykonuje limit + 1 żądań i próby obejścia (inny nagłówek adresu, zmiana trasy gościa i
  klienta, prefiks IPv6 /64).

## Sekrety i dane osobowe

- Sekrety: w compose `infra/scripts/init-env.sh` i `.env.local`, w klastrze Sealed Secrets; reguły: główny `CLAUDE.md`,
  „Serwer, GitHub i bezpieczeństwo agentów” i „Kontrakt API, obrazy, skala” (klucz imgproxy tylko w API). W klastrze
  każdy kontener dostaje tylko klucze sekretu, których używa (zestawy `shop.secretEnv` w
  `infra/k8s/charts/shop/templates/_helpers.tpl`, test `infra/k8s/tests/test_secrets.py`; SA-05): nowy klucz dopisujesz
  do zestawu kontenera, który go czyta. Zestaw `api` (API, workery i ich Joby) jest wspólny, więc kod API nie może
  polegać na tym, że inny jego proces „nie zna” sekretu. Postgres, Redis, Elasticsearch, RabbitMQ, Garage i Mailpit
  przyjmują połączenia tylko od podów z listy w `templates/network-policies.yaml` (SA-06); Redis sesji i limiterów wymaga
  hasła `REDIS_PASSWORD`, a Redis cache sklepu własnego hasła `REDIS_CACHE_PASSWORD` (żaden nie zna hasła drugiego), ale
  Elasticsearch działa bez uwierzytelnienia, więc każdy pod z jego listy ma do niego pełny dostęp.
- Fronty są publiczne: `/config.js` panelu, DSN Sentry i bundle widzi każdy. Tokeny sklepu są tylko w sesji w Redisie,
  panelu tylko w pamięci (sekcje „Logowanie” obu aplikacji). Sekret w `NEXT_PUBLIC_*` albo `VITE_*` to wyciek.
- Wartości z `STORE_SESSION_SECRET`: `apps/store/CLAUDE.md`, „Logowanie”. `signValue` podpisuje pięć rodzajów
  ciasteczek jednym kluczem bez separacji celu (audyt, sekcja 9); dziś chronią je tylko różne formaty wartości, więc
  nowe podpisane ciasteczko ma format, którego nie da się pomylić z istniejącym.
- Logi i Sentry: zasady w `apps/api/CLAUDE.md`, „Infrastruktura” (Sentry) i w sekcjach „Sentry” sklepu i panelu. SDK
  usuwa nagłówki `Authorization`, `Cookie`, `Order-Access-Token`, ciasteczka, query stringi, treść żądań, parametry
  SQL, zmienne ramek (`docs/features/sentry/spec.md`, „Model zagrożeń”). Maskowanie wzorcami to siatka, nie zgoda:
  imię w komunikacie wyjątku przejdzie, a id koszyka gościa i kod rabatowy przechodzą przez Alloy (SA-39). Stąd
  komunikat bez wejścia użytkownika (`apps/api/CLAUDE.md`, „API”) dotyczy też logów i kontekstu wyjątku.
- Adresy: dane osobowe nie idą w ścieżce ani w query (trafiają do logów dostępu, historii, `Referer`). Odpowiedź
  zależna od sesji ma `private, no-store`, a HTML katalogu nie zależy od sesji (`apps/api/CLAUDE.md`, „Infrastruktura”;
  `apps/store/CLAUDE.md`, „Dane i API”): inaczej Varnish albo ISR poda ją innej osobie.
- Dane osobowe zamówień rzeczywistych (`demo = false`) i ich kopie w `ordering_customer` retencja usuwa po 30 dniach
  (`docs/features/privacy/spec.md`); eksportu i usuwania na żądanie nie ma (SA-21). Nowe pole albo nowa kopia danych
  osobowych zamówienia wchodzi do partii retencji (`DbalOrderPersonalData`) i do specyfikacji w tym samym zadaniu.

## Sprawdzenie na działającym stosie

- Uprawnienia sprawdzasz statusem odpowiedzi API, nie ukryciem przycisku. `e2e/support/kc_login.py`
  (opis na początku pliku): `staff --account test-admin|test-support|test-warehouse|test-marketing` wypisuje token realmu
  `backoffice` konta testowego (samo hasło; konta demo `admin`… logują się z TOTP), a `--json` sesję z tokenem odświeżania;
  `customer --store … --cookie-jar <plik> --account jan|anna` loguje przez sklep do pliku ciasteczek curl,
  bo token klienta z założenia nie opuszcza Redisa. Każde konto personelu ma jedną rolę, więc „rola bez uprawnienia” to
  inne konto testowe. Token bez żadnej roli, token klienta i cudzy `sub` buduje w testach funkcjonalnych
  `TestTokenFactory` (`apps/api/tests/Support/Security`).
- Macierz dla zmiany: bez tokenu (401), token drugiego realmu (401), rola bez uprawnienia (403 przed walidacją treści),
  rola z uprawnieniem, `HEAD` jak `GET`, gość z cudzym tokenem zamówienia i klient A na zasobie klienta B (404 jak
  nieznany). Klienta A wobec B sprawdzasz w API testem funkcjonalnym z dwoma `sub` z `TestTokenFactory`, a na stosie
  przez BFF sklepu dwoma plikami ciasteczek (`jan`, `anna`), np. `/api/account/orders/{orderId}` zamówienia drugiego.
- Nagłówki panelu i CSP istnieją tylko w obrazie nginx (`make -C infra/k8s smoke`); compose ma `vite dev` bez nich.
  Limitery API w compose mają wartości `when@dev` (10 000, `rate_limiter.yaml`), a limit logowania sklepu 100000
  (`apps/store/CLAUDE.md`, „Logowanie”): 429 pokazują testy, nie stos.
- Pomiar albo próba na serwerze demo: tylko celami `infra/k8s/Makefile` po zgodzie (główny `CLAUDE.md`).

## Zależności i obrazy

Cel `audit` każdej aplikacji w `check`; wyjątek tylko w Composerze (`config.audit.ignore` z identyfikatorem i powodem:
`apps/api/CLAUDE.md`, „Komendy”), npm bez wyjątków. Digesty obrazów bazowych: `make/base-images.mk`; obrazy usług
i ich digesty w chartcie: `infra/k8s/CLAUDE.md`, „Chart a compose”. Brak wyniku w bazie podatności nie dowodzi braku
podatności (opóźnienie OSV, audyt sekcja 11): przy aktualizacji komponentu z własną powierzchnią publiczną (Keycloak,
imgproxy, Next.js, FrankenPHP) czytaj noty wydania.

## Decyzje właściciela

Przynieś, zanim zaimplementujesz: wartości limitów i fail open (`hardening`, `abuse-limits`: „decyzje użytkownika”);
nową publiczną trasę, host albo usługę z ingressem; zmianę CSP i nagłówków (sklep bez `script-src` jest decyzją D10);
zmianę realmów (polityka haseł, brute force, klienci, adresy przekierowań); nowy sekret i nową zależność; przyjęcie
ryzyka zamiast naprawy (znalezisko `Critical`/`High` blokuje publiczne demo: hardening D12, D19); dane osobowe
i retencję; operatora płatności i wystawienie symulatora (SA-02). Luki nie wpisujesz do specyfikacji jako przyjętej
bez jego decyzji.
