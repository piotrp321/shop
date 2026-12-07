# Audyt TOTP panelu administracyjnego (2026-12-07)

Rewizja: `4afa51c3` (`main` = `develop` w chwili audytu). Zakres: logowanie do panelu (realm `backoffice`), zmiany z #1052 i #1056,
niezmergowany hotfix #1116, logowanie pracowników w testach, E2E, k6 i pomiarach. Keycloak 26.8.2 (compose i chart).
Rozwiązanie docelowe i plan: `docs/features/admin-totp/spec.md` i `plan.md`.

## Stan obecny

- **Przepływ.** Realm `backoffice` ma własny przepływ `browser-otp`: `auth-cookie` ALTERNATIVE, podprzepływ formularzy
  ALTERNATIVE { `auth-username-password-form` REQUIRED, `auth-otp-form` REQUIRED }. Wymagana akcja `CONFIGURE_TOTP`
  ma `defaultAction: true`.
- **Przełącznik globalny** `keycloak.backofficeOtp` (chart) i `BACKOFFICE_BROWSER_FLOW` / `BACKOFFICE_OTP_REQUIREMENT`
  (compose): `required` (domyślny), `conditional` (wbudowany przepływ `browser`: kod podaje tylko konto, które ma TOTP),
  `off` (formularz OTP `DISABLED`). Job `keycloak-config` ustawia przepływ i wymaganie przy każdym uruchomieniu,
  zachowując `priority` wykonania (#1056).
- **Na koncie:** `make -C infra/k8s otp-remove LOGIN=…` usuwa poświadczenia OTP i oczekujące `CONFIGURE_TOTP`; działa
  tylko przy `conditional` i `off`.
- **worf.pl:** `required`. Hotfix #1116 (`conditional` na czas pomiarów, potem `otp-remove` konta właściciela)
  zamknięty bez merge'a; gałąź `hotfix/backoffice-otp-conditional` (`ddd5d0e4`) została na zdalnym repo.
- **Konta.** Lokalnie i w CI cztery konta demo z importu realmu (`admin`, `support`, `warehouse`, `marketing`), hasło
  i sekret TOTP jawne w `infra/keycloak/realms/backoffice.json`. W klastrze realm nie ma kont demo (D9); jedyne
  konta to administratorzy z `create-admin` i wyłączone konta generatora (`demo-data:accounts`, bez poświadczeń, P5).
- **Logowanie automatów:** cztery osobne implementacje logowania formularzem z TOTP: `e2e/support/staff-login.ts`
  (Playwright), `e2e/support/kc_login.py`, `load/panel_token.py`, `load/admin-token.py`; dwie implementacje odnawiania
  tokenu w k6 (`load/panel.js`, `load/lib/admin.js`). Na serwerze token dla `load/writes.sh`, `make -C infra/k8s
  measure` i profilera pochodzi z ręcznego logowania w przeglądarce i skopiowania `refresh_token` z narzędzi
  deweloperskich (`load/README.md`, „Token”).
- **Panel** nie ma ekranu pracowników; API nie rozmawia z Admin API Keycloaka poza poleceniem generatora danych demo.

## Eksperyment na Keycloak 26.8.2

Jednorazowy kontener `quay.io/keycloak/keycloak:26.8.2` (`start-dev`), realm z pliku repo z dodaną rolą `totp-exempt`,
`CONFIGURE_TOTP` bez `defaultAction` i dwoma przepływami: **A** – `auth-conditional-otp-form` REQUIRED z konfiguracją
`skipOtpRole=totp-exempt`, `defaultOtpOutcome=force`; **B** – podprzepływ CONDITIONAL { `conditional-user-role`
(`condUserRole=totp-exempt`, `negate=true`), `auth-otp-form` REQUIRED }. Logowanie kodem z PKCE klienta `admin`,
skrypt HTTP jak `load/panel_token.py`.

| Przypadek | A | B |
|---|---|---|
| konto z TOTP, bez wyjątku | formularz OTP | formularz OTP |
| konto z TOTP i z wyjątkiem | token samym hasłem | token samym hasłem |
| konto bez TOTP, bez wyjątku | konfiguracja TOTP; akcja **nie** zapisuje się na koncie (tylko sesja logowania) | jak A |
| konto bez TOTP, z wyjątkiem | token samym hasłem | jak A |
| wyjątek przez grupę z rolą | — | token samym hasłem |
| konto z zapisanym `CONFIGURE_TOTP` i z wyjątkiem | konfiguracja TOTP (akcji nie zdejmuje) | jak A |
| globalnie wyłączone (wykonanie `DISABLED`) | konta z TOTP i bez: token samym hasłem; zapisane `CONFIGURE_TOTP` nadal wymusza konfigurację | jak A |
| **rola `totp-exempt` usunięta** | **formularz OTP dla wszystkich (fail-closed)** | **token samym hasłem dla wszystkich (fail-open)**, w logu `Invalid role name submitted` |

Sesje: po ponownym włączeniu TOTP sesja SSO założona bez kodu nadal loguje (ciasteczko) i odnawia token odświeżania.
`POST /admin/realms/backoffice/users/{id}/logout` kończy sesje konta (odnowienie: `Session not active`),
`POST /admin/realms/backoffice/logout-all` wszystkie (`Stale token`). Wydany token dostępu działa do `exp` (5 min).
`partialImport` istniejącego realmu dodaje role, ale nie przepływy ani konfiguracje authenticatorów.

## Źródła

- `ConditionalOtpFormAuthenticator` w 26.x: obecny, bez oznaczenia przestarzałości; klucze `skipOtpRole`,
  `forceOtpRole`, `otpControlAttribute`, wzorce nagłówków, `defaultOtpOutcome` (domyślnie `force`); `setRequiredActions`
  dodaje `CONFIGURE_TOTP` do sesji logowania, nie zdejmuje go z konta; `isOTPRequired` przegląda wszystkie
  konfiguracje authenticatorów realmu (druga konfiguracja tego typu w realmie może zmienić decyzję o konfiguracji TOTP).
  Kod: `services/.../authenticators/browser/ConditionalOtpFormAuthenticator.java` w keycloak/keycloak. Od 26.8.1 pomijanie
  OTP po nagłówku działa tylko za zaufanym proxy (upgrading guide); projekt nie używa wzorców nagłówków.
- `OTPFormAuthenticator.setRequiredActions` dodaje `CONFIGURE_TOTP` do sesji logowania (potwierdzone eksperymentem).
- Wbudowany przepływ `browser` od 26.3: „Browser - Conditional 2FA” z `conditional-user-configured`, OTP jako
  ALTERNATIVE, WebAuthn i kody odzyskiwania `DISABLED`; konto bez poświadczenia nie jest zmuszane do konfiguracji.
  Realm uaktualniony ze starszej wersji zachowuje stary przepływ (upgrading guide 26.3).
- `logout-all` i wylogowanie konta nie unieważniają wydanych tokenów dostępu (server admin guide, „Sessions”).
- ROPC (direct access grants): RFC 9700, 2.4 – „MUST NOT be used”. Keycloak Benchmark loguje użytkowników testowych
  z hasłem i klientem z kontem usługi, bez OTP; Playwright i dojrzałe zestawy E2E liczą kod TOTP ze znanego sekretu
  w czasie testu.
- Fine-grained admin permissions v2 (26.2+): zakres `map-role` pozwala nadać jedną rolę bez `manage-users`; wymaga też
  uprawnień do kont; CVE-2026-9795 (eskalacja przez FGAP v2) do sprawdzenia przed użyciem.

## Znaleziska

| # | Znalezisko | Waga | Wymaganie, którego dotyczy |
|---|---|---|---|
| T1 | Brak wyjątku na koncie: jedynym sposobem, by konto testowe logowało się bez kodu, jest globalne `conditional` albo `off` i usunięcie poświadczeń TOTP (`otp-remove`); #1116 planował usunięcie TOTP konta właściciela | wysoka | wyjątek per konto, poświadczenia zostają, bez zmian kont prywatnych |
| T2 | Tryb `conditional` używa wbudowanego przepływu `browser`: przy nim nowe konto bez TOTP loguje się samym hasłem, a kształt przepływu zależy od wersji, w której powstał realm (26.3 zmieniło go dla nowych realmów) | wysoka | TOTP domyślnie wymagany także dla nowych kont |
| T3 | Ponowne włączenie TOTP nie kończy sesji założonych bez kodu (sprawdzone); runbook (7., punkt 4) zostawia to ręcznemu wylogowaniu | średnia | ponowne włączenie przywraca obowiązek |
| T4 | `CONFIGURE_TOTP` z `defaultAction: true` zapisuje się na koncie przy jego założeniu i wymusza konfigurację także przy `off` i przy wyjątku (sprawdzone); wymuszenie dla konta bez TOTP daje sam przepływ, w sesji logowania | średnia | wyłączenie i wyjątek działają |
| T5 | Brak resetu TOTP przy `required`: `otp-remove` odmawia (kod 4), a zgubiony telefon pracownika wymaga ręcznego `kcadm` | średnia | reset jako osobna operacja |
| T6 | Serwer nie ma kont testowych: `writes.sh` wobec serwera, `measure` z zapisami i profilowanie API panelu wymagają ręcznego logowania i kopiowania tokenu z przeglądarki; sesja wygasa po 15 min bezczynności, najpóźniej po 8 h | wysoka | automaty uwierzytelniają się same, także na serwerze |
| T7 | Cztery kopie logowania formularzem z TOTP i dwie kopie odnawiania tokenu w k6 („klocek techniczny istnieje raz”) | średnia | automatyczne pozyskiwanie i odnawianie tokenów |
| T8 | E2E płaci za TOTP: logowanie czeka na nowe okno 30 s po odrzuceniu kodu, a ponowne użycie ciasteczek sesji (`openWithSession`) istnieje tylko z tego powodu; limit czasu testu `order-management` uwzględnia to oczekiwanie | niska | testy bez kosztu TOTP, mechanizm TOTP testowany osobno |
| T9 | Mechanizm TOTP nie ma własnego testu automatycznego na prawdziwym Keycloaku: zachowanie trybów sprawdzano ręcznie w #1052 i #1056; testy `infra/k8s` używają atrapy `kcadm` | średnia | osobne testowanie mechanizmu TOTP |
| T10 | Wyjątek przez warunek roli z `negate` (wariant B) i podobne konstrukcje otwierają logowanie bez TOTP wszystkim po usunięciu albo zmianie nazwy roli | wysoka (ryzyko projektu) | domyślnie TOTP wymagany |
| T11 | Zostały po #1116: zdalna gałąź `hotfix/backoffice-otp-conditional`; `docs/vision.md` mówi o obowiązkowym 2FA bez wyjątków | niska | spójność dokumentacji |

Mocne strony do zachowania: Job ustawia konfigurację przy każdym uruchomieniu i zachowuje `priority`, schemat chartu
przyjmuje zamkniętą listę wartości, sekrety nie trafiają do argumentów poleceń, cele zmieniające konta wymagają słowa
`tak` i zgody w rozmowie, testy skryptów pokrywają ścieżki błędu.

## Ocena trybów i poleceń

- `required` i `off` odpowiadają wymaganiu globalnego włączenia i wyłączenia; zostają.
- `conditional` zastępuje wyjątek na koncie; zostaje bez zastosowania i jest źródłem T2, więc do usunięcia.
- `otp-remove` łączy dwie operacje (wyłączenie TOTP konta i reset). Do zastąpienia osobnym wyjątkiem konta
  i resetem poświadczeń w każdym trybie (rozwiązanie: `spec.md`).
- `create-admin` zostaje: e-mail z akcjami „ustaw hasło” i „skonfiguruj TOTP”.
