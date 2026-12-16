# CLAUDE.md – e2e

Playwright i pomiar Lighthouse na pełnym stosie. Cele: `make/e2e.mk`. E2E tylko dla krytycznych ścieżek użytkownika i zachowań widocznych dopiero w przeglądarce.

## Tryb sklepu

- `STORE_MODE` dla `make up`: `dev` (domyślnie, `next dev`) albo `production` (`next build` + `next start`). Inna wartość albo nieudany build zatrzymuje kontener sklepu. Tryb podawaj przy każdym `make up`
  (bez zmiennej wraca `dev`).
- Powtórzone `STORE_MODE=production make up` nie przebuduje działającego sklepu: po zmianie kodu
  `docker compose restart store`.
- Kontener `e2e` czyta `STORE_MODE` ze środowiska `make e2e`: podaj ten sam tryb
  (`STORE_MODE=production make e2e`), inaczej testy tylko produkcyjne są pomijane. E2E w CI działa na `production`.
- Przeglądarka i `urls.store` to sklep bez cache; cache HTML (Varnish) sprawdza się żądaniami do `urls.storeCache`
  (`http://varnish` w sieci compose, nagłówek `X-Cache`). Lighthouse mierzy strony przez Varnish (`entrypoint.sh`).

## Skrypty agenta (`make e2e-agent`)

Skrypty Playwrighta poza repo (skill `qa`, agent `verifier`).

- `AGENT_DIR`: bezwzględna ścieżka poza repo w katalogu udostępnionym Dockerowi (`~/Development/claude` albo
  `/private/tmp`). Skrypty: `<AGENT_DIR>/tests/<nazwa>.spec.ts`, importy z `../../support/` (`agent`, `staff-login`,
  `accounts`, `urls`, `mailpit`); `test` z `support/agent` dokłada błędy konsoli i odpowiedzi ≥ 500, są też
  `checkA11y` i `snap`.
- Uruchomienie (filtr pliku przed `--project`):

  ```bash
  make -C <worktree stosu> e2e-agent AGENT_DIR=<AGENT_DIR> E2E_FLAGS=-T E2E_ARGS="<filtr pliku> --project desktop"
  ```

- Projekty `desktop` (1280 × 720) i `mobile` (375 × 812); bez `--project` biegną oba. Wyniki w
  `<AGENT_DIR>/results` (czyszczone na starcie przebiegu: skopiuj wcześniej).
- Każdy test ma nowy kontekst przeglądarki; czysty stan to osobny test.
- Logowanie panelu: `staff` (konta testowe, same hasło); `demoStaff` i `totpAccounts` tylko do testów TOTP
  (`docs/features/admin-totp/spec.md`). `loginStaff` zapamiętuje sesję Keycloaka na proces roboczy; kto potrzebuje
  czystej sesji, używa własnego kontekstu bez niego. Nieudanego logowania nie ponawiaj. Token API:
  `waitForBearerToken(page)` przed `loginStaff`.
- Szum, nie błąd: `requestfailed` z `net::ERR_ABORTED`, drugi „Failed to load resource” tego samego zasobu, pusty
  `role=alert` Next.js (zawężaj lokatory do `main`).
- Gdy `make e2e-agent` pada przed startem testów, nie obchodź go: zgłoś wynik.

## CI

- E2E biegnie tylko w pełnym CI: w PR kandydata `promote/*` i hotfixu do `main` albo ręcznie
  (`gh workflow run ci.yml --ref <gałąź>`); PR do `develop` ma tylko `quick` (typy pakietu `e2e`: `make e2e-check`, gdy zmiana dotyka `e2e/**`).
- Dwa joby `e2e shard 1` i `2` (macierz `e2e-shard` w `ci.yml`), każdy ze świeżo zasianym stosem; testy dzielą stan
  stosu i biegną po kolei (`workers: 1`). Część to całe pliki spec: test nie zależy od stanu z innego pliku.
- Test, który zmienia stan konta klienta (koszyk, ulubione, dane do faktury, zamówienia, zwroty), rejestruje własne
  konto (`registerCustomer` z `support/customer-account.ts`). Konta demo (`customers`) dzielą wszystkie testy
  i przebiegi, więc służą tylko do logowania i odczytu.
- Podział ustawiają wagi `E2E_SHARD_WEIGHTS` (udziały testów na część; dodane testy biegną raz bez zmiany wag).
  Zadanie ani epik wag nie zmienia. Wyrównanie to osobny mały PR do `develop`: wagi z czasów plików z kilku pełnych
  zielonych przebiegów na `main`, granica w środku pliku z ≥ 8 testami; suma testów części = liczba testów zestawu
  (`playwright test --list --shard=<i>/2` z `PWTEST_SHARD_WEIGHTS`). Jedną dodatnią wagę na część sprawdza
  `e2e/support/test_e2e_parts.py`.
- Wymagany check `e2e` to lekki job, zielony tylko gdy `scope` i wszystkie części zakończyły się sukcesem (błąd albo
  anulowanie części = czerwony).
- Ostatnia część po `make e2e` uruchamia `make ci-after-e2e` (cele z `CI_AFTER_E2E`, kolejność plików fragmentów, bez
  zależności od niej). Nowe sprawdzenie na stosie trafia do fragmentu `make/*.mk`, nie do `ci.yml`.
- Lighthouse biegnie w `store-checks.yml` (`make store-checks`): w pełnym CI (blokuje wydanie) i na żądanie;
  niespełnione SEO albo błąd pomiaru to czerwony job `store checks`.
