# CLAUDE.md – e2e

Testy end-to-end (Playwright) i pomiar Lighthouse na pełnym stosie. Cele są w `make/e2e.mk` (opis przy celu), tryb
sklepu (`STORE_MODE`) opisuje sekcja „Tryb sklepu” niżej. Co trafia do E2E i jak nazywa się plik: skill `testing`,
„Poziom”.

## Tryb sklepu

- Tryb sklepu wybiera zmienna `STORE_MODE` dla `make up`: `dev` (domyślnie) uruchamia `next dev`, `production` robi
  `next build` i uruchamia `next start`. Inna wartość zatrzymuje kontener sklepu, a nieudany build też, więc `make up`
  kończy się błędem. Tryb podaje się przy każdym `make up` (`STORE_MODE=production make up`); bez zmiennej
  sklep wraca do `dev`. Powtórzone `STORE_MODE=production make up` nie przebuduje działającego sklepu (compose
  odtwarza kontener tylko przy zmianie konfiguracji): po zmianie kodu użyj `docker compose restart store`, który
  uruchamia `next build` od nowa w tym samym trybie. Kontener `e2e` czyta `STORE_MODE` ze środowiska `make e2e`,
  nie z działającego sklepu, więc ten sam tryb podaj też tam (`STORE_MODE=production make e2e`); bez tego testy
  tylko produkcyjne są pomijane, a asercje ISR nie przechodzą. Lokalnie E2E działa domyślnie na `next dev`;
  E2E w CI działa na buildzie produkcyjnym (`STORE_MODE=production`), bo tylko on ma cache ISR.

## Skrypty agenta (`make e2e-agent`)

Weryfikacja na działającym stosie skryptami Playwrighta pisanymi poza repo (skille `qa` i `ui`, agent `verifier`).

- Katalog roboczy `AGENT_DIR`: bezwzględna ścieżka poza repo, w katalogu udostępnionym Dockerowi
  (`~/Development/claude` albo `/private/tmp`; `~/.local/state` kontener nie widzi). Skrypty w
  `<AGENT_DIR>/tests/<nazwa>.spec.ts`, importy:

  ```ts
  import { test, expect, snap, checkA11y } from "../../support/agent";
  import { loginStaff, waitForBearerToken } from "../../support/staff-login";
  import { customers, staff, demoStaff, totpAccounts } from "../../support/accounts";
  import { urls } from "../../support/urls";
  import { waitForEmail } from "../../support/mailpit";
  ```

  `test` z `support/agent` dołącza `runtime-errors` (błędy konsoli, `pageerror`, `requestfailed`, odpowiedzi ≥ 500),
  `checkA11y(page, name)` wynik axe (WCAG 2.1 A i AA), `snap(page, name)` zapisuje zrzut całej strony. `baseURL` to
  sklep, panel to `urls.admin`, API w kontenerze `http://localhost:${process.env.API_PORT}`. Drzewo dostępności:
  `await page.locator("main").ariaSnapshot()`.
- Uruchomienie (limit czasu parametrem narzędzia Bash; polecenia `timeout` nie ma na macOS; filtr pliku stoi przed
  `--project`, bo opcja przyjmuje kilka nazw):

  ```bash
  make -C <worktree stosu> e2e-agent AGENT_DIR=<AGENT_DIR> E2E_FLAGS=-T E2E_ARGS="<filtr pliku> --project desktop"
  ```

- Projekty: `desktop` (1280 × 720) i `mobile` (375 × 812 z dotykiem); bez `--project` biegną oba. Inny rozmiar
  ustawia skrypt (`test.use({ viewport })` albo `page.setViewportSize` przed `page.goto`) i biegnie na `desktop`.
- Wyniki w `<AGENT_DIR>/results` (`report.json`, katalog na test ze zrzutami i `trace.zip`). Playwright czyści
  `results` na starcie każdego przebiegu: potrzebne wyniki skopiuj wcześniej.
- Każdy test ma nowy kontekst przeglądarki, więc czysty stan to osobny test. Kontekstu z `browser.newContext()`
  fixture nie obserwuje.
- `staff` to konta testowe panelu (`test-admin`, `test-support`, `test-warehouse`, `test-marketing`; rola `totp-exempt`), które
  logują się samym hasłem; testy i skrypty agenta używają ich, nie kont demo. `demoStaff` (konta demo z TOTP) i `totpAccounts`
  (`totp-setup`, `totp-target`) służą tylko testom samego kroku TOTP i zarządzania nim
  (`docs/features/admin-totp/spec.md`). `loginStaff` loguje konto formularzem raz na proces roboczy Playwrighta,
  zapamiętuje ciasteczka sesji Keycloaka i kolejne logowania tego konta otwierają panel bez formularza, więc test nie
  zakłada czystej sesji Keycloaka: kto jej potrzebuje, używa własnego kontekstu bez `loginStaff`. Kod TOTP konta demo jest
  jednorazowy w oknie 30 s: po odrzuceniu kodu `loginStaff` czeka raz na następne okno i próbuje ponownie. Nieudanego
  logowania sam nie ponawiaj. Token do żądań API panelu
  daje `waitForBearerToken(page)` wywołane przed `loginStaff`.
- Szum, który nie jest błędem: `requestfailed` z `net::ERR_ABORTED` (przerwana nawigacja), drugi wpis konsoli
  „Failed to load resource” do tego samego zasobu, pusty `role=alert` Next.js (route announcer; zawężaj lokatory do
  `main`).
- Przed pomiarem stylu po akcji dokończ animacje:
  `await page.evaluate(() => document.getAnimations().forEach((a) => a.finish()))`.
- Gdy `make e2e-agent` pada przed startem testów (np. „Start the stack first”), nie obchodź go: to wynik do
  zgłoszenia.

## CI

- E2E biegnie tylko w pełnym CI: w PR kandydata `promote/*` i hotfixu do `main` albo ręcznie
  (`gh workflow run ci.yml --ref <gałąź>`); PR do `develop` ma tylko `quick`, które sprawdza typy pakietu `e2e`
  (`make e2e-check`). Zmieniony obszar sesja przećwicza lokalnie przed PR (skill `testing`).
- Zestaw biegnie w czterech jobach `e2e shard 1`…`4` (macierz `e2e-shard` w `ci.yml`), każdy na własnym
  runnerze z własnym, świeżo zasianym stosem, bo testy dzielą stan jednego stosu i działają po kolei (`workers: 1`).
  Część to całe pliki spec: test nie może zależeć od stanu, który zostawia inny plik, bo ten może być w innej części.
  Podział ustawiają wagi `E2E_SHARD_WEIGHTS` w kroku `make e2e`: to udziały testów na część, więc dodane testy
  biegną dokładnie raz bez zmiany wag. Zadanie ani epik nie zmienia wag i nie ma kryterium o granicach części.
  Wyrównanie części to osobny, mały PR do `develop`: wagi liczy się z czasów plików w logach części z kilku pełnych
  zielonych przebiegów na `main`, nie z liczby testów (test panelu trwa kilka razy dłużej niż test sklepu), a każda
  granica zostaje w środku pliku z co najmniej 8 testami. Podział sprawdza się bez stosu: suma testów części równa
  się liczbie testów całego zestawu
  (`docker compose --profile e2e run --rm --no-deps -e PWTEST_SHARD_WEIGHTS=<wagi> --entrypoint npx e2e playwright test --list --shard=<i>/4`).
  Powodem do wyrównania jest rozrzut czasów części E2E w przebiegach CI na `main`. Jedną
  dodatnią wagę na każdą część macierzy sprawdza test `e2e/support/test_e2e_parts.py`.
- Wymagany check `e2e` to osobny, lekki job, który jest zielony tylko wtedy, gdy zakończył się sukcesem job `scope`
  i wszystkie części (także po błędzie albo anulowaniu jednej z nich czerwony, nie pominięty). Części nie nazywają się `e2e`.
- Część z `after_e2e` (ostatnia, czwarta) po `make e2e` uruchamia `make ci-after-e2e`: każdy cel, który fragment `make/*.mk` dopisuje
  do listy `CI_AFTER_E2E` (trasy robots i sitemap, `make load-smoke`, testy `init-env.sh`). Nowe sprawdzenie
  na stosie trafia do swojego fragmentu, nie do `ci.yml`. Kolejność to kolejność plików fragmentów, więc żaden cel listy
  nie może od niej zależeć.
- Lighthouse i `check-isr-memory-cache` nie biegną w standardowym CI: `make store-checks` uruchamia `store-checks.yml`
  przed wdrożeniem (blokuje je) i na żądanie. Niespełniony wynik SEO albo błąd pomiaru robi czerwony job `store checks`.
