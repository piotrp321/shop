# Plan: TOTP panelu, zarządzanie w panelu i konta testowe

Specyfikacja: `spec.md`. Epik `epic/admin-totp` z `develop`; pięć PR-ów do epiku, po kolei, każdy sprawdzony lokalnie
(`make check`, testy zmienianych aplikacji, smoke na k3d przy zmianie `infra/k8s`). Epik wchodzi do `develop`
squashem, po przeglądzie całości i weryfikacji agentem `verifier` (uprawnienia, bezpieczeństwo). Między PR 1 a PR 4
stan globalny zmienia tylko konsola Keycloaka, więc epik nie trafia do `develop` po części. Nic nie trafia na worf.pl
bez osobnej zgody właściciela.

## PR 1 – model Keycloaka i Job (T1 w Keycloaku, T2–T7)

- `infra/keycloak/realms/backoffice.json`: przepływ `browser-totp` z Conditional OTP Form i konfiguracją, rola
  `totp-exempt`, `CONFIGURE_TOTP` bez `defaultAction`, klient `backoffice-api` z kontem usługi i rolami
  `realm-management`, grupa `panel-test-accounts`, konta `test-*`, `totp-setup` i `totp-target` (stos lokalny i CI);
  usunięcie `browser-otp`.
- Usunięcie `keycloak.backofficeOtp` (schemat, `_keycloak.tpl`, `values.yaml`) i `BACKOFFICE_*` z compose;
  `BACKOFFICE_API_CLIENT_SECRET` w `init-env.sh`, compose i chartcie.
- `keycloak-config.sh`: kroki 1–5 ze specyfikacji; testy w `test_keycloak_config.py`: przepływ brakujący, kompletny,
  niekompletny po przerwaniu, przypięty o złym kształcie, przypięty z `DISABLED` (bez zmian), migracja z `browser-otp`
  i `browser` z dwoma `logout-all` i nieudanym pierwszym, naruszone niezmienniki, sekret klienta, błąd `kcadm`.
- `with_secrets` kończy Joba błędem przy pozostałym `${…}`; sekret klienta w osobnym zestawie `shop.secretEnv` tylko
  dla Deploymentu `api` (test renderu).
- `otp-reset` zamiast `otp-remove` (skrypt, Makefile, testy); krok runbooka dla błędu „przypięty przepływ o złym
  kształcie”.
- Lokalne stosy z istniejącym realmem: compose importuje tylko brakujący realm, więc `make up` sprawdza przypięty
  przepływ `browser-totp` (`make keycloak-realm-check`) i prosi o `make keycloak-reset` jasnym komunikatem; wpis
  w opisie PR.
- Smoke na k3d: T2–T7 przez `kcadm`, T5, migracja, ponowny Job, próba tokenu `offline_access`.
- E2E `staff-totp`.
- Dokumentacja: `docs/features/deploy/spec.md` (D9, tabela hostów, lista celów), `infra/k8s/README.md` (7. na nowo),
  `infra/k8s/CLAUDE.md`, główny `CLAUDE.md` i `docs/features/night-mode/spec.md` (lista celów za zgodą),
  `docs/vision.md` (2FA obowiązkowe z wyjątkiem konta nadawanym w panelu), `README.md` („Konta demo”), skille
  `night` i `security`.

## PR 2 – konta testowe w klastrze (T12, T13)

- `PANEL_TEST_PASSWORD` w `appendable`, zapieczętowany przez `seal-secrets WHAT=shop`.
- `keycloak.testAccountsEnabled` (`false` w `prod`), `keycloak-config.sh` krok 6 i testy (konto spoza grupy, obcy
  członek grupy, ponowny przebieg bez zmian kont i hasła).
- Cel `test-accounts ON=1|0 [ROTATE=1]` (`ON=0` wylogowuje każde konto testowe) i testy z atrapą `kcadm`; hasło przez stdin, nigdy w argumentach ani na
  wyjściu; `status` pokazuje konta testowe włączone bez zajętego okna.
- Dokumentacja okna pomiarowego (`ON=1` na początku, `ON=0` na końcu, także po przerwaniu): runbook,
  `docs/features/performance-program/plan.md`, skille `perf` i `night` (poranny raport), lista celów okna
  w `CLAUDE.md` i `infra/k8s/CLAUDE.md`.
- Smoke: logowanie kont testowych samym hasłem z rolą w tokenie, `ON=0` blokuje logowanie i odnowienie tokenu, ponowny Job nie zmienia
  `enabled`, hasło nie pojawia się w logach Joba, potwierdzenie założenia o `passwordHistory`.

## PR 3 – API (T1, T6, T7, T9–T11, T15)

- Wspólna sesja administracyjna Keycloaka (z `DemoData`) ze źródłami tokenu: konto usługi i hasło `master` generatora.
- Porty `StaffAccounts` i `LoginPolicy`, adapter Keycloak, uprawnienie roli `admin`, endpointy, log
  operacji, 503 przy niedostępnym Keycloaku i nieznanym stanie przepływu; włączenie globalne w kolejności
  `logout-all`, `REQUIRED`, `logout-all` z testem awarii każdego kroku. Test przed kodem dla operacji.
- Testy integracyjne adaptera na Keycloaku stosu (założenia o polu `totp` i o rolach konta usługi), testy funkcjonalne
  uprawnień dla każdej roli.
- `make -C apps/api openapi`, `make api-client`.

## PR 4 – panel (T8, T9 w UI)

- „Pracownicy” (lista, karta, sekcja „Logowanie dwuetapowe”), „Ustawienia logowania” (przełącznik), uprawnienia
  w `permissions.ts` i trasach, testy widoków (skill `admin-patterns`).
- E2E zarządzania i przełącznika globalnego (szeregowo albo w smoke, `spec.md`).
- Weryfikacja na działającym stosie (skille `qa` i `ui`), pomiar budżetu listy na liczbie kont z profilu worf.pl.
- Specyfikacja panelu (`docs/features/admin-features/spec.md`), jeśli opisuje menu i uprawnienia ról.

## PR 5 – narzędzia logują się same (T14, T15)

- Jeden moduł logowania (Python) z testami; usunięcie `load/panel_token.py`, `load/admin-token.py`, logowania
  pracownika z `kc_login.py` i odnawiania z `load/panel_mix.py`.
- Jeden moduł sesji panelu w k6 dla `panel.js` i `writes.js`.
- `load/panel.sh`, `load/writes.sh`, `make -C infra/k8s measure` i `load` na k3d bez `ADMIN_REFRESH_TOKEN`; cel
  `infra/k8s` dla przebiegów z hosta wobec serwera (hasło z Secretu, bez wypisywania); dwa przebiegi naraz.
- E2E: `loginStaff` na kontach testowych bez TOTP.
- Dokumentacja: `load/README.md` („Token”), `e2e/CLAUDE.md`, `apps/api/CLAUDE.md` (pomocnik do ręcznych żądań).

## Po epiku

- Usunięcie zdalnej gałęzi `hotfix/backoffice-otp-conditional` (zamknięty #1116), za zgodą właściciela.
- Wdrożenie na worf.pl (osobna zgoda): przed nim odczyt kont z zapisanym `CONFIGURE_TOTP` i zapieczętowanie nowych
  kluczy Secretu; po nim sprawdzenie, że konto właściciela nadal podaje kod, karta pracownika pokazuje jego TOTP,
  a `test-admin` po `ON=1` loguje się bez kodu, a po `ON=0` wcale.
- Ten plan usuwa się po ukończeniu funkcji.
