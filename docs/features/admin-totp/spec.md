# TOTP panelu administracyjnego, zarządzanie w panelu i konta testowe

Status: wdrożona (decyzje właściciela W1–W5, 2026-12-07).
Audyt stanu obecnego i wyniki eksperymentu na Keycloak 26.8.2: `docs/reports/admin-totp-audit-2026-12-07.md`.

## Cel

Logowanie do panelu (realm `backoffice`) wymaga hasła i TOTP. Administrator w panelu wyłącza obowiązek globalnie,
zwalnia z niego pojedyncze konto, resetuje TOTP pracownika i widzi, kto ma TOTP skonfigurowane, bez usuwania
poświadczeń przy wyłączeniu. Jedynym źródłem prawdy tych ustawień jest Keycloak: wdrożenie ich nie nadpisuje. Testy,
E2E, k6, pomiary i profilowanie logują się same, prawdziwym przepływem logowania panelu, na kontach testowych z rolami,
lokalnie, w CI i na serwerze (tam w oknie pomiarowym).

## Wymagania

| # | Wymaganie | Sprawdzenie |
|---|---|---|
| T1 | Globalny obowiązek TOTP ma dwa stany: wymagany (domyślny w nowym realmie) i wyłączony; zmienia go administrator w „Ustawieniach logowania” panelu; stan jest w Keycloaku (wymaganie wykonania OTP przepływu `browser-totp`) i ani Job `keycloak-config`, ani wdrożenie, ani restart go nie zmieniają | test API (adapter na atrapie HTTP), testy panelu |
| T2 | Przy wymaganym TOTP konto bez wyjątku podaje kod; konto bez TOTP i bez wyjątku (także nowo założone) musi je skonfigurować przy logowaniu | E2E `staff-totp` |
| T3 | Konto z wyjątkiem loguje się samym hasłem przy wymaganym TOTP, także gdy ma poświadczenie TOTP; poświadczenie zostaje | E2E `staff-totp` |
| T4 | Przy wyłączonym TOTP żadne konto nie podaje kodu (W1), także konto z zapisaną akcją `CONFIGURE_TOTP` (wyłączenie zdejmuje ją ze wszystkich kont); poświadczenia zostają; ponowne włączenie przywraca kod kontom, które go mają, i konfigurację pozostałym | testy panelu (Vitest) |
| T5 | Brak roli `totp-exempt` w realmie nie zwalnia nikogo (fail-closed); wyjątek ma tylko konto, któremu rolę nadano bezpośrednio: Job kończy się błędem, gdy `totp-exempt` jest w roli złożonej, w rolach domyślnych albo w grupie, albo gdy któryś Conditional OTP Form realmu ma inną konfigurację niż `totp-unless-exempt`; API nadaje rolę wyłącznie bezpośrednio | `test_keycloak_config.py` (usunięta rola, rola w `default-roles-backoffice`) |
| T6 | Włączenie globalnego TOTP kończy wszystkie sesje realmu `backoffice` (także sesję administratora, który je włączył), a awaria w trakcie zostawia stan „wyłączony” albo tylko sesje z ostatnich sekund, więc ponowienie z panelu jest możliwe i bezpieczne; odebranie wyjątku i reset TOTP kończą sesje tego konta; wyłączenie kont testowych kończy ich sesje; pierwsza migracja ze słabszej polityki też kończy wszystkie sesje, odpornie na ponowienie Joba. Zakończenie sesji blokuje odnowienie tokenu; wydany token dostępu działa do swojego wygaśnięcia (W5) | testy API, `test_keycloak_config.py` (atrapa `kcadm` odrzucająca pierwszy `logout-all`) |
| T7 | Reset TOTP usuwa poświadczenia OTP konta w każdym stanie globalnym i nie zmienia wyjątku; nadanie i odebranie wyjątku nie zmienia poświadczeń; nadanie zdejmuje z konta zapisaną akcję `CONFIGURE_TOTP` | testy API |
| T8 | Lista i karta pracownika w panelu pokazują: login, imię i nazwisko, e-mail, aktywność, role Shop, superadministrator, stan TOTP (skonfigurowane / nieskonfigurowane), wyjątek, oznaczenie konta testowego; stany loading, empty, error; ekran 375 px | testy widoków (Vitest), E2E, skill `qa` |
| T9 | Podgląd pracowników wymaga `staff.view`, wyjątek i reset TOTP `staff.security.manage`, globalny obowiązek osobnego `staff.login_policy.manage` (`docs/features/staff-rbac/spec.md`), niezależnie od własnego wyjątku; wyjątek i reset TOTP tylko wobec konta, nad którym pracownik ma przewagę (nigdy własnego ani superadministratora); bez uprawnienia 403, a panel nie pokazuje modułu | testy funkcjonalne API (uprawnienia, przewaga), testy panelu |
| T10 | Każda operacja bezpieczeństwa zostawia wpis w logu API (kto, co, któremu kontu, wynik), bez danych uwierzytelniających | test funkcjonalny (log testowy) |
| T11 | Niedostępny Keycloak: lista, karta i operacje dają w panelu istniejący stan błędu, API odpowiada 503 z problemem, nigdy 500; operacje są idempotentne, więc ponowienie po błędzie jest bezpieczne | testy funkcjonalne (wzór `KeycloakOutageTest`), testy panelu |
| T12 | Konta testowe `test-admin`, `test-support`, `test-warehouse`, `test-marketing` (rola panelu i `totp-exempt`, bez TOTP) istnieją w każdym środowisku; lokalnie, w CI i na k3d są włączone stale, na worf.pl tylko w oknie pomiarowym (`test-accounts ON=1\|0` w ramach zgody na okno, W2); w klastrze zakłada je Job `keycloak-config` i później nie zmienia ich `enabled` ani hasła; Job kończy się błędem, gdy konto o tej nazwie jest spoza grupy `panel-test-accounts` albo grupa ma innych członków | E2E, `test_keycloak_config.py`, testy celu |
| T13 | Hasło kont testowych w klastrze jest losowe (256 bitów), tylko w Secrecie `shop-secrets` (zapieczętowane w repo); nie pojawia się w argumentach poleceń, wyjściu, logach ani kontekście agenta | testy skryptów (wyjście bez sekretu), przegląd |
| T14 | E2E, k6 (`panel`, `writes`, `panel_mix`), `measure`, `load` na k3d i profilowanie API panelu dostają token bez udziału człowieka, także równolegle (każdy przebieg ma własną sesję), i odnawiają go w trakcie; odmowa odnowienia kończy przebieg z nazwaną przyczyną | przebieg lokalny każdego narzędzia, dwa przebiegi naraz |
| T15 | Jedna implementacja logowania HTTP (Python), jedna obsługa odnawiania w k6, jedna sesja administracyjna Keycloaka w API; Playwright loguje się przez UI panelu | przegląd, `git grep` |
| T16 | Przypomnienie hasła (`resetPasswordAllowed`, natywny przepływ `reset credentials`) nie omija TOTP: link z e-maila prowadzi do nowego hasła, ale nie loguje (`force-login` kroku „Send Reset Email”), więc pracownik loguje się potem przepływem `browser-totp` (kod, konfiguracja albo wyjątek jak zawsze); krok resetujący kod jednorazowy jest wyłączony, więc reset hasła nie usuwa ani nie zakłada TOTP: skonfigurowany wcześniej TOTP działa po resecie | E2E `admin-password-reset`, `test_keycloak_config.py` |

## Rozwiązanie

### Keycloak (realm `backoffice`)

- Przepływ `browser-totp`: `auth-cookie` ALTERNATIVE; podprzepływ formularzy ALTERNATIVE {
  `auth-username-password-form` REQUIRED, `auth-conditional-otp-form` REQUIRED albo DISABLED (T1) } z konfiguracją
  `totp-unless-exempt`: `skipOtpRole=totp-exempt`, `defaultOtpOutcome=force`. Żadnego własnego authenticatora.
- Rola realmu `totp-exempt`, nadawana bezpośrednio kontu. Rola trafia do `realm_access.roles` tokenu.
- `CONFIGURE_TOTP` włączone, `defaultAction: false`: konfigurację wymusza sam przepływ, w sesji logowania (eksperyment),
  więc nic nie zostaje zapisane na koncie i wyjątek albo wyłączenie działa od razu.
- Klient poufny `backoffice-api` z kontem usługi (`client_credentials`, bez logowania użytkowników, bez przepływu
  standardowego), z rolami `realm-management`: `view-users`, `query-users`, `manage-users` (lista, wyjątek, reset,
  wylogowanie konta, `logout-all`) i `manage-realm` (wyłącznie wymaganie wykonania OTP; źródło: `RealmAdminResource`,
  `AuthenticationManagementResource` 26.8.3). Jedyny domyślny zakres klienta to `kc-admin-api`: Keycloak 26.8 przyjmuje
  w admin API token konta usługi realmu tylko z jego audiencją, bez niej odpowiada 401 (eksperyment). Sekret klienta `BACKOFFICE_API_CLIENT_SECRET`: w compose z
  `init-env.sh` i placeholdera w pliku realmu, w klastrze z Secretu `shop-secrets` (lista `appendable`,
  `seal-secrets WHAT=shop`), ustawiany przez Job przy każdym uruchomieniu. Dostaje go Deployment `api` i dwa
  uruchomienia `bin/seed-demo`, które zakładają pracowników demo w Keycloaku: Joby `initialize` i `demo-data` (osobne
  zestawy w `shop.secretEnv`, nie zestaw `api` workerów, pozostałych CronJobów, `restore`, `reindex` ani
  `api-profiler`; test renderu chartu). Podmiana placeholderów w Jobie (`with_secrets`) kończy się błędem, gdy w pliku realmu zostaje
  jakikolwiek placeholder zmiennej (`${NAZWA}`; klucze komunikatów Keycloaka `${role_…}` zostają), więc klient nie powstanie ze znanym z repo sekretem.
- Przypomnienie hasła (T16): `resetPasswordAllowed`, poczta realmu (SMTP jak w realmie `shop`: lokalnie Mailpit, w klastrze
  ustawia ją Job) i wbudowany przepływ `reset credentials` bez własnych authenticatorów: „Send Reset Email” z
  konfiguracją `force-login=true` (po nowym haśle Keycloak nie zakłada sesji, tylko prosi o ponowne logowanie, a to
  idzie przepływem `browser-totp`), bez podprzepływu „Reset - Conditional OTP” (jego „Reset OTP” kasuje i zakłada
  TOTP poza wymaganiem globalnym). Plik realmu ma przepływ w tym kształcie; istniejącemu realmowi ustawia go Job (krok 7).
  Keycloak wysyła najwyżej jeden e-mail przypomnienia na konto na 30 s (`emailResendCooldownSeconds` kroku „Send
  Reset Email”, wartość domyślna Keycloaka); żądanie w tym czasie dostaje tę samą stronę bez e-maila.
- Wygląd stron logowania: motyw `worf-panel` (`infra/keycloak/themes/`): domyślny motyw Keycloaka z własnym CSS na
  tokenach panelu i czcionką Hanken Grotesk, bez nadpisanych szablonów, więc identyfikatory i nazwy pól (`username`,
  `password`, `kc-login`, `otp`) zostają tymi, od których zależą E2E, `kc_login.py` i k6. Motywy (wszystkie z katalogu, także
  `worf-store` realmu `shop`) są w obrazie Keycloaka z `infra/keycloak/Dockerfile`, który buduje compose i wdrożenie (po zmianie motywu lokalnie: `docker compose up -d --build keycloak`);
  `loginTheme` ustawia plik realmu i Job.
- `create-admin`: e-mail z akcją „ustaw hasło” (`UPDATE_PASSWORD`); akcji `CONFIGURE_TOTP` nie zapisuje na koncie, TOTP konfiguruje przepływ logowania zgodnie z globalnym ustawieniem.

### Job `keycloak-config` (przy każdym uruchomieniu)

1. Role, klient `backoffice-api` i grupa `panel-test-accounts` z pliku realmu (`partialImport` dodaje brakujące).
   Sekret klienta, jego role konta usługi i lokalizacje ustawione zawsze.
   `browserFlow` znika z `backoffice.settings.json`: ustawia go dopiero krok 4, gdy przepływ jest gotowy.
2. Przepływ `browser-totp` i konfiguracja `totp-unless-exempt` (`partialImport` nie importuje przepływów, sprawdzone).
   Job porównuje kształt istniejącego przepływu z oczekiwanym (wykonania i ich kolejność, wymagania poza wykonaniem
   OTP, konfiguracja); wymaganie wykonania OTP nie należy do kształtu, bo to stan T1. Brak przepływu albo
   nieprzypięty przepływ o złym kształcie (np. po przerwanym przebiegu, `backoffLimit: 3`): usunięcie i zbudowanie od
   nowa z wymaganiem OTP przepisanym z przypiętego przepływu, jeśli to poprzednia wersja `browser-totp`, a w każdym
   innym przypadku `REQUIRED`. Przypięty przepływ o złym kształcie (ręczna zmiana w konsoli, zmiana po aktualizacji
   Keycloaka): błąd Joba z nazwaną różnicą; runbook ma krok naprawy (przywrócenie kształtu w konsoli). Zmiana
   kształtu z repo idzie nowym aliasem (`browser-totp-2`): Job buduje go z wymaganiem OTP przepisanym z przypiętego
   przepływu i przepina (krok 4), więc stan ustawiony w panelu zostaje.
3. Kontrola niezmienników (T5) zapytaniami `kcadm`: żadna rola złożona realmu (także `default-roles-backoffice`) nie
   zawiera `totp-exempt`, `roles/totp-exempt/groups` puste, każdy Conditional OTP Form w realmie ma konfigurację
   równą `totp-unless-exempt` (`isOTPRequired` czyta wszystkie). Naruszenie: błąd Joba przed przypięciem i usunięciem
   starszych przepływów.
4. Gdy `browserFlow` nie wskazuje bieżącego aliasu (pierwsza migracja z `browser-otp` albo `browser`, nowy alias):
   jeśli nowy stan jest ostrzejszy od poprzedniego (inny przepływ niż `browser-totp` albo `DISABLED` → `REQUIRED`),
   `logout-all`, przypięcie, drugie `logout-all` (sesje założone w tych sekundach); inaczej samo przypięcie.
   Nieudane pierwsze `logout-all` kończy Joba przed zmianą, więc ponowienie powtarza całość; nieudane drugie kończy Joba błędem, a sesje sprzed zmiany już
   wylogowano. Poprzedni przepływ `browser-otp` jest usuwany, gdy nie jest przypięty. Wymagania OTP
   przypiętego przepływu Job nie zmienia, więc stan globalny ustawiony w panelu zostaje (T1).
5. `CONFIGURE_TOTP`: `defaultAction=false`.
6. Konta testowe (T12): brakujące zakłada w grupie `panel-test-accounts` z rolą panelu, `totp-exempt`, hasłem z
   `PANEL_TEST_PASSWORD`, adresem e-mail i imieniem oraz nazwiskiem z pliku realmu (bez nich Keycloak po haśle żąda
   uzupełnienia profilu, więc narzędzia nie zalogowałyby się samym hasłem) i `enabled` z wartości chartu
   `keycloak.testAccountsEnabled` (`true` domyślnie, `false` w `prod`). Treść każdego konta renderuje chart (plik
   `backoffice.test-account.<login>.json` ConfigMapy realmów, hasło jako placeholder). Istniejącym kontom testowym nie zmienia `enabled` (wdrożenie nie cofa wyłączenia ani włączenia) ani
   hasła (`passwordHistory(5)` odrzuca to samo hasło); rolę panelu i `totp-exempt` dodaje każdemu przy każdym
   przebiegu (dodanie posiadanej roli nic nie zmienia, a ponowienie po awarii między założeniem konta a nadaniem ról
   kończy pracę). Najpierw sprawdza, że hasło jest ustawione, potem
   że członkowie grupy to podzbiór czterech loginów, a konta o tych loginach należą do grupy; inaczej błąd bez zmian.
   Ciało żądania z hasłem idzie do `kcadm` przez plik roboczy Joba, nigdy w argumencie. Innych kont Job nie dotyka.

7. Przypomnienie hasła (T16): „Send Reset Email” ma `force-login=true`, a podprzepływ resetu kodu przepływu `reset
   credentials` jest `DISABLED`; ustawiane przy każdym przebiegu, więc realm sprzed zmiany też je dostaje. Dopiero potem
   Job włącza `resetPasswordAllowed` (nie jest w `backoffice.settings.json`): istniejący realm nie oferuje przypomnienia, zanim przepływ
   jest zabezpieczony. Brak kroku „Send Reset Email” to błąd Joba przed włączeniem.

Zasada D9 (`docs/features/deploy/spec.md`): Job zakłada brakujące konta testowe z grupy-znacznika; innych
kont nie zakłada ani nie zmienia.

### API (moduł `Backoffice`)

- Port aplikacji `StaffAccounts` (lista z wyszukiwaniem i stronicowaniem, karta, nadanie i odebranie wyjątku, reset
  TOTP) i `LoginPolicy` (odczyt i zmiana globalnego obowiązku); adapter Keycloak w infrastrukturze na sesji konta
  usługi `backoffice-api`. Sesja administracyjna Keycloaka (token, odnowienie przed wygaśnięciem, błędy) istnieje raz,
  we wspólnym kodzie, a generator danych demo korzysta z niej ze swoim źródłem tokenu (T15). Adapter panelu na
  odpowiedź 401 bierze nowy token i ponawia żądanie raz: `logout-all` przesuwa `notBefore` realmu, więc Keycloak
  odrzuca token konta usługi, który trzyma każdy proces API wydany przed włączeniem obowiązku.
- Endpointy `/api/v1/admin/staff` (lista), `/api/v1/admin/staff/{id}` (karta), `PUT` i `DELETE
  /api/v1/admin/staff/{id}/totp-exemption`, `POST /api/v1/admin/staff/{id}/totp-reset`, `GET` i `PUT
  /api/v1/admin/settings/login` (`{ "totpRequired": bool }`); OpenAPI panelu i wygenerowany klient.
- Stan TOTP z pola `totp` pełnej reprezentacji konta (lista bez wywołań na wiersz); wyjątek i role z mapowań ról,
  dla strony listy równolegle; oznaczenie konta testowego z członkostwa w grupie. Budżet: strona listy p95 poniżej 1 s
  na liczbie kont z worf.pl (sprawdzenie w `qa`).
- Nadanie wyjątku: mapowanie roli `totp-exempt`, a po zatwierdzeniu zmiany osobne zdjęcie zapisanej akcji
  `CONFIGURE_TOTP` z konta (jego błąd zostawia wyjątek, ponowienie żądania zdejmuje akcję). Odebranie: usunięcie
  mapowania i wylogowanie konta. Reset: usunięcie poświadczeń typu `otp` i wylogowanie konta. Włączenie globalne:
  `logout-all`, wymaganie `REQUIRED`, drugie `logout-all` (ta sama kolejność co Job): błąd pierwszego kroku zostawia
  stan „wyłączony”, błąd ostatniego tylko sesje z tych sekund; żądanie włączenia przy stanie włączonym wykonuje te
  same kroki, więc ponowienie po błędzie jest zwykłym ponownym wysłaniem. Wyłączenie: `DISABLED`, a po zatwierdzeniu
  zdjęcie zapisanej akcji `CONFIGURE_TOTP` ze wszystkich kont (jak przy nadaniu wyjątku). Odczyt stanu
  sprawdza, że przypięty jest bieżący alias przepływu (`browser-totp`) o oczekiwanym kształcie; inaczej API zgłasza stan nieznany
  (problem 503 typu `tag:piotrp321.github.io,2026:shop/problems/login-policy-unknown`, bez `detail`; różnica jest
  w logu), a panel pokazuje błąd zamiast przełącznika.
- Uprawnienia (T9): `staff.view` do odczytu, `staff.security.manage` do wyjątku i resetu TOTP,
  `staff.login_policy.manage` do globalnego obowiązku, a wyjątek i reset TOTP także
  przewaga nad kontem (`docs/features/staff-rbac/spec.md`, „Reguła przewagi”); odmowa przewagi trafia do logu
  operacji jako `failed`.
- Log operacji (T10) przez istniejący logger API.

### Panel

- Pozycja menu „Pracownicy” (`staff.view`): lista z wyszukiwaniem i stronicowaniem, karta pracownika z sekcją
  „Logowanie dwuetapowe”: stan TOTP, wyjątek, akcje „Zwolnij z TOTP”, „Przywróć obowiązek TOTP”, „Resetuj TOTP”,
  każda z `ConfirmDialog` opisującym skutek (np. wylogowanie pracownika; przy własnym koncie: wylogowanie bieżącej
  sesji).
- „Ustawienia logowania” (`/settings/login`, `staff.login_policy.manage`), sekcja „Logowanie pracowników”: przełącznik „Wymagaj TOTP od wszystkich pracowników”
  z potwierdzeniem; włączenie ostrzega, że wyloguje wszystkich, także bieżącą sesję, i po sukcesie prowadzi do
  logowania; błąd zostawia przełącznik w stanie z odpowiedzi API z istniejącym komunikatem i ponowieniem.
- Wzorce `admin-patterns` (listy, `ConfirmDialog`, fokus po akcji, blokada formularza do odpowiedzi).
- Moduł pracowników nie zakłada kont ani nie zmienia haseł: zostaje `create-admin` (zakres poza tą funkcją). Role
  i uprawnienia: `docs/features/staff-rbac/spec.md`.

### Operacje awaryjne (`infra/k8s/Makefile`)

- `otp-reset LOGIN=<login>` (wzór `create-admin`: `kcadm` w podzie): usuwa
  poświadczenia OTP i kończy sesje konta, gdy panel jest niedostępny dla jedynego administratora (zgubiony telefon).
  Agent uruchamia go tylko po zgodzie w rozmowie, która nazywa operację, login i host, także w trybie nocnym.
- `otp-remove` i wartość chartu `keycloak.backofficeOtp` z `BACKOFFICE_*` w compose znikają (jedno źródło prawdy).

### Konta testowe

- Nazwy jednakowe w każdym środowisku: `test-admin`, `test-support`, `test-warehouse`, `test-marketing`; `totp-exempt`
  (a `test-admin` także rola realmu `admin`), bez TOTP i bez e-maila, w grupie `panel-test-accounts`. Role Shop
  (Obsługa klienta, Magazyn, Marketing) przypisuje im seed albo generator (`docs/features/staff-rbac/spec.md`).
- Lokalnie i w CI: sekcja `users` pliku realmu, hasło jawne jak konta demo (stos lokalny nie jest publiczny).
- Klaster: Job (krok 6), hasło losowe z `PANEL_TEST_PASSWORD` (lista `appendable` w `infra/scripts/init-env.sh`,
  `seal-secrets WHAT=shop`). Cel `make -C infra/k8s test-accounts ON=1|0` (wzór `profiler ON=1|0`) włącza i wyłącza
  konta testowe, a wyłączenie kończy ich sesje (wylogowanie każdego konta); `ROTATE=1` (po nowej wartości
  zapieczętowanej i wdrożonej) najpierw ustawia im hasło z Secretu. Skrypt w kontenerze Keycloaka
  (`scripts/test-accounts-keycloak.sh`) dostaje hasło na wejściu standardowym `kubectl exec` (wiersz przed skryptem),
  nigdy w argumencie, a wartość spoza znaków `A-Za-z0-9._~-` odrzuca bez zmian. Każde z czterech kont musi istnieć
  i należeć do grupy `panel-test-accounts`, inaczej cel niczego nie zmienia (kod 3). `ON=1|0` uruchamia agent
  w ramach zgody na okno pomiarowe (W2), `ROTATE=1` za zgodą jak `otp-reset`.
- worf.pl (W2): sesja z oknem pomiarowym wykonuje `ON=1` na początku i `ON=0` na końcu, także po przerwanym albo nieudanym pomiarze; równoległe przebiegi
  w jednym oknie mają osobne sesje tych samych kont. Gdy okno skończy się bez `ON=0` (awaria sesji), `make -C
  infra/k8s status` i poranny raport trybu nocnego pokazują konta testowe włączone, a pierwsza
  sesja, która to zobaczy, wyłącza je (`ON=0` nie zmienia danych). Konto `test-admin` jest superadministratorem
  (ceny, zwroty, eksport zamówień z danymi klientów), dlatego na publicznym serwerze nie jest włączone stale.
- Konta demo `admin`, `support`, `warehouse`, `marketing` zostają z TOTP i jawnym sekretem: logowanie ręczne lokalnie
  i test mechanizmu TOTP.

### Uwierzytelnianie narzędzi

- Jeden moduł Pythona (biblioteka standardowa) loguje konto przepływem kodu z PKCE klienta `admin`, jak przeglądarka:
  hasło, kod TOTP tylko gdy konto go ma, wynik JSON z tokenem dostępu, tokenem odświeżania, czasami życia i adresem
  endpointu tokenów. Hasło tylko ze zmiennej środowiska albo domyślnych kont lokalnych.
- k6: jeden moduł sesji panelu (odnawianie w ostatniej minucie, licznik odnowień, odmowa kończy przebieg kodem
  przyczyny) dla `panel.js` i `writes.js`. Przebieg nie przekracza maksymalnej sesji (8 h); każdy przebieg loguje się
  osobno, więc równoległe przebiegi mają osobne sesje.
- Lokalnie i w CI: konta testowe stosu. W klastrze (`measure`, `load` na k3d): Job loguje się sam w kroku z obrazem
  Pythona, hasło z `secretKeyRef`, token przekazany k6 przez wolumen `emptyDir`; `ADMIN_REFRESH_TOKEN` znika.
  Strony Keycloaka wskazują jego adres publiczny (`KC_HOSTNAME`, ciasteczka `Secure`), więc logowanie w podzie wysyła
  każde żądanie do tego adresu na `http://keycloak:8080` z nagłówkiem `Host` adresu publicznego (`--keycloak-via`; adresy
  z Deploymentu `api`), bez przejścia przez Traefik i Cloudflare. Z hosta wobec serwera
  (`writes.sh`, profilowanie): `make -C infra/k8s staff-token TOKEN_FILE=<plik poza repo>` czyta hasło z Secretu klastra
  do zmiennej procesu, nie wypisuje go i zapisuje sesję z prawami 0600; ręczne kopiowanie tokenu
  z przeglądarki znika z `load/README.md`.
- E2E: `loginStaff` loguje konta testowe samym hasłem przez stronę Keycloaka (bez oczekiwania na okno TOTP).

### Testy mechanizmu TOTP i zarządzania

- E2E `staff-totp` (stos compose): konto demo z TOTP dostaje formularz OTP, zły kod jest odrzucony, dobry otwiera
  panel; `test-support` wchodzi bez formularza; konto `totp-setup` (bez TOTP i wyjątku) trafia na konfigurację, której
  test nie kończy.
- E2E zarządzania (`admin-staff-totp`): `totp-target` z pliku realmu sam konfiguruje TOTP przy logowaniu, `admin`
  (z TOTP) widzi to na jego karcie, nadaje i odbiera mu wyjątek (odebranie kończy sesję `totp-target`: przeładowanie
  pokazuje logowanie) i resetuje jego TOTP (kolejne logowanie wymaga konfiguracji). Stan początkowy (bez TOTP i wyjątku)
  test ustawia przez API, więc przebieg przerwany w połowie nie psuje następnego.
- Przełącznik globalny nie ma E2E: wylogowuje wszystkie sesje realmu, także sesje innych testów. Sprawdzają go testy
  widoku „Ustawienia logowania” (Vitest), testy funkcjonalne API.

## Decyzje

- **Conditional OTP Form zamiast warunku roli z `negate`.** Oba działają tak samo (eksperyment), ale warunek roli
  z `negate` po usunięciu roli zwalnia z TOTP wszystkich, a Conditional OTP Form wtedy wymusza TOTP. Odrzucone: atrybut
  konta `otpControlAttribute` (Keycloak 26 domyślnie nie przechowuje atrybutów spoza profilu użytkownika), wzorce
  nagłówków (tylko za zaufanym proxy od 26.8.1, a to obejście, nie wyjątek konta).
- **Wbudowany przepływ `browser` odrzucony:** nie wymusza TOTP konta bez poświadczenia, a jego kształt zależy od
  wersji, w której powstał realm.
- **Źródło prawdy stanu globalnego i wyjątków: Keycloak.** Panel czyta i zmienia je przez API, Job buduje przepływ
  tylko, gdy go nie ma. Odrzucone: ustawienie w bazie API (dwa źródła, Keycloak i tak musi je egzekwować) i wartość
  chartu (redeploy nadpisywałby panel).
- **Konto usługi z rolami `realm-management` zamiast FGAP v2.** `manage-users` daje już przejęcie kont personelu
  (np. reset hasła), więc `manage-realm` w tym samym realmie nie zmienia istotnie skutku przejęcia API, a uprawnienia
  nie sięgają realmów `master` ani `shop`. FGAP v2 (zakres `map-role` na jedną rolę) nie obejmuje wymagań przepływu
  ani usuwania poświadczeń i ma CVE-2026-9795 do sprawdzenia. Hasło administratora `master` nie trafia do API
  (zgłoszenie #485 zostaje osobne).
- **Konta testowe zwolnione z TOTP zamiast kont testowych z sekretem TOTP.** Sekret TOTP przechowywany obok hasła
  nie jest drugim składnikiem, a kod jednorazowy w oknie 30 s spowalnia i serializuje logowania. Mechanizm TOTP ma
  osobne testy.
- **Konta testowe na worf.pl tylko w oknie pomiarowym (W2).** Stałe konto `test-admin` na publicznej stronie
  logowania, samym hasłem, dawałoby pełny dostęp superadministratora, rolę `admin` (ceny, zwroty, dane klientów), a znany login można blokować
  próbami logowania. Równoległości okien na serwerze nie trzeba liczyć, bo sesje uzgadniają się w rozmowie z właścicielem;
  włączenie i wyłączenie to istniejący wzorzec `profiler ON=1|0`. Lokalnie, w CI i na k3d konta są włączone stale.
- **Odrzucone dla narzędzi:** ROPC (direct access grants, RFC 9700: „MUST NOT be used”, inny przepływ niż panel);
  `client_credentials` dla testów (token bez pracownika, inna ścieżka niż panel); tokeny `offline_access`;
  wyłączanie TOTP globalnie na czas pomiarów.
- **Bez unieważniania tokenów dostępu (W5).** Zakończenie sesji blokuje odnowienie; token dostępu wydany wcześniej
  działa do wygaśnięcia (5 min). Odrzucone: lista unieważnionych tokenów i sprawdzanie sesji przy każdym żądaniu API.
- **Generator kont demo (`demo-data:accounts`) nie zakłada kont testowych.** Jego konta są z założenia wyłączone
  i bez poświadczeń (P5), zbiór zależy od profilu i ziarna, uzgodnienie usuwa konta spoza celu, uruchamia się rzadko
  i za zgodą, a nie działa w CI. Konta testowe przejmują jego wzorzec grupy-znacznika.
- **Moduł pracowników bez zakładania kont i zmiany ról** (W3 obejmuje TOTP): zakładanie zostaje w `create-admin`.

## Założenia

| Założenie | Stan |
|---|---|
| Konfiguracja TOTP wymuszona przez przepływ nie zapisuje się na koncie | sprawdzone (eksperyment, kod `OTPFormAuthenticator`) |
| Conditional OTP Form bez roli `totp-exempt` wymusza TOTP | sprawdzone (eksperyment) |
| Zmiana przepływu nie kończy sesji; `logout-all` i wylogowanie konta kończą je i blokują odnowienie | sprawdzone (eksperyment) |
| `logout-all` przesuwa `notBefore` realmu (sekundy), więc admin API odrzuca 401 także token konta usługi wydany wcześniej (bez `sid`) | sprawdzone (eksperyment, test integracyjny adaptera z dwiema sesjami API) |
| `isOTPRequired` przegląda wszystkie konfiguracje authenticatorów realmu | źródło (kod 26.8.3); kontrola niezmienników w Jobie |
| `ConditionalOtpFormAuthenticator` sprawdza rolę przez `user.hasRole` (grupy, role złożone, domyślne) | źródło (kod 26.8.3); kontrola niezmienników w Jobie |
| `passwordHistory(5)` odrzuca ustawienie hasła równego bieżącemu | źródło (`HistoryPasswordPolicyProvider`, 26.8.3); potwierdzić na k3d |
| Pełna reprezentacja konta na liście (`briefRepresentation=false`) ma pole `totp`; lista bez filtrów pomija konta usług | źródło (`ModelToRepresentation`, `UsersResource`, 26.8.3); test integracyjny adaptera |
| `manage-realm` wystarcza do zmiany wymagania wykonania, `manage-users` do `logout-all`, mapowań ról, usuwania poświadczeń i wylogowania konta | źródło (26.8.3); test integracyjny adaptera na Keycloaku stosu |
| Token `offline_access` personelu nie przeżywa `logout-all` ani wylogowania konta (odnowienie: `invalid_grant`, „Stale token”) | sprawdzone (eksperyment na Keycloaku stosu, konto z rolą `offline_access` z ról domyślnych, jak konta z `create-admin`; konta importowane z realmu tej roli nie mają i tokenu offline nie dostają) |
| Na worf.pl żadne konto nie ma zapisanego `CONFIGURE_TOTP` poza nieukończonym `create-admin` | do sprawdzenia odczytem przed wdrożeniem; takie konto bez wyjątku i tak konfiguruje TOTP |

## Decyzje właściciela (2026-12-07)

| # | Decyzja |
|---|---|
| W1 | Wyłączony TOTP oznacza całkowite wyłączenie obowiązku, bez usuwania istniejących poświadczeń |
| W2 | Automatyczne włączanie i wyłączanie kont testowych w ramach zgody na pomiar, z uwzględnieniem równoległych pomiarów, przerwania i awarii; stałe konta dopuszczone, jeśli równie proste i bezpieczne (nie są: „Decyzje”) |
| W3 | Zarządzanie TOTP od razu w panelu: stan TOTP pracownika, wyjątek, reset, uprawnienia; globalny obowiązek w ustawieniach panelu, z jednym źródłem prawdy odpornym na redeploy |
| W4 | Wyjątkiem i resetem TOTP zarządza pracownik z `staff.security.manage` (niezależnie od własnego TOTP), tylko wobec kont, nad którymi ma przewagę; globalnym TOTP pracownik z `staff.login_policy.manage`, którego nie ma żadna rola domyślna (STAFF-RBAC, `docs/features/staff-rbac/spec.md`); dedykowane konto usługi API z `manage-users` i `manage-realm` przyjęte |
| W5 | Wyłączenie kont testowych kończy ich sesje; wydane tokeny dostępu działają do wygaśnięcia, zakończenie sesji blokuje odnowienie, bez listy unieważnień i sprawdzania sesji przy każdym żądaniu |
