# Weryfikacja gałęzi z API przed PR: zielone testy mimo błędu i skrypt Playwrighta jako `warehouse`

Niczego nie uruchamiałem. To, co piszę niżej, wynika z kodu i dokumentacji repo: `apps/api/Makefile`,
`apps/api/phpunit.dist.xml`, `apps/api/CLAUDE.md`, `infra/docker-compose.yml`, `make/e2e.mk`, `e2e/CLAUDE.md`
i `e2e/support/*`. Nie sprawdziłem jeszcze, która z przyczyn opisanych w części 1 dotyczy Twojego przypadku. Kolejne kroki
pozwalają to ustalić.

## 1. Dlaczego testy API mogą przechodzić mimo błędu w handlerze

Zielony wynik wcale nie musi znaczyć, że testy sprawdziły kod z diffu. Jest pięć możliwych przyczyn, od najbardziej
prawdopodobnej:

1. **Nieaktualny skompilowany kontener testów (`apps/api/var/cache/test*`).** `phpunit.dist.xml` wymusza
   `APP_ENV=test` i `APP_DEBUG=0`. Bez debugowania Symfony nie sprawdza, czy skompilowany kontener jest aktualny.
   `make -C apps/api test` przed testami woła `warm-test-cache` (`cache:warmup` dla `test`, `test_messaging`
   i `test_oidc`), ale ten krok nie przebudowuje kontenera, który już istnieje. `var/` leży w katalogu worktree
   (bind mount `./apps/api:/app`), więc po zmianie gałęzi zostaje kontener z poprzedniej gałęzi. Jeśli zmiana
   dotyka połączeń (nowa albo przemianowana klasa handlera, mapowanie handlerów Messengera, voter, trasa, dekorator,
   parametry w `config/`), testy biegną na starych połączeniach. `apps/api/CLAUDE.md` mówi wprost: „Kontener testów ma
   `APP_DEBUG=0`, więc po zmianie konfiguracji lokalnie usuń `var/cache/test*`”. Sam kod PHP z dysku jest za to
   świeży, bo w CLI opcache jest wyłączony (`docker/php/conf.d/app.ini`: `opcache.enable_cli = 0`).
2. **Testy biegły w kontenerze innego worktree.** `make -C apps/api test` to `docker compose exec api …`. Kontener
   dostaje projekt Compose z `COMPOSE_PROJECT_NAME` w `.env` worktree, a bez `.env` z nazwy katalogu. Jeśli `.env`
   skopiowano z innego worktree albo stos tego worktree nie działa, a polecenie trafiło do cudzego projektu, `/app`
   w kontenerze to kod innego checkoutu. Wtedy diff, który widzisz, w ogóle nie był testowany.
3. **Uruchomiono tylko część testów.** `test-unit` uruchamia tylko suitę `unit`, a `PHPUNIT_ARGS='--filter …'` tylko
   dopasowane testy. Testy funkcjonalne i integracyjne handlera są w suitach `functional` i `integration`.
4. **Testy były pominięte albo nie dochodzą do handlera.** PHPUnit zgłasza „OK” także przy testach `skipped`
   i `incomplete`. Do tego handler wiadomości wysłanej na transport asynchroniczny (Doctrine albo AMQP
   w `config/packages/messenger.yaml`) w teście żądania HTTP nie wykona się, dopóki test sam nie skonsumuje wiadomości.
   Test może też mockować to, co błąd psuje. W takich przypadkach testy są nieaktualne albo za słabe, a to jest
   znalezisko do PR, nie problem środowiska.
5. **Nieaktualny schemat bazy `shop_test`.** To mniej prawdopodobne, bo `test` najpierw woła `init-test` (migracje
   z `--env=test`). Jeśli jednak puszczałeś samo `vendor/bin/phpunit`, migracje z gałęzi nie zostały zastosowane.

### Jak to sprawdzić i powtórzyć poprawnie (polecenia uruchamiasz Ty, w tym worktree)

1. **Upewnij się, że testujesz właściwy kod.** Uruchom `git rev-parse HEAD` i `git status`: obie komendy mają pokazać
   gałąź z diffu. `docker compose ps` pokaże, czy kontener `api` należy do projektu tego worktree.
   Źródło montowania sprawdzisz poleceniem
   `docker inspect $(docker compose ps -q api) --format '{{range .Mounts}}{{.Source}} -> {{.Destination}}{{"\n"}}{{end}}'`:
   przy `/app` ma stać ścieżka tego worktree. Na koniec
   `docker compose exec api grep -n '<fragment z błędem>' src/<ścieżka handlera>.php` potwierdzi, że kontener widzi
   linię z diffu. Jeśli stos tego worktree nie działa, nie uruchamiaj testów na cudzym, bo inne sesje mają na nim swój
   stan. Utwórz w tym worktree własny `.env` z unikalnym `COMPOSE_PROJECT_NAME` i wolnymi portami (wzór:
   `.env.example`) i uruchom `make up`.
2. **Usuń nieaktualny kontener testów:** `rm -rf apps/api/var/cache/test*`, na hoście albo przez
   `docker compose exec api rm -rf var/cache/test var/cache/test_messaging var/cache/test_oidc` (nazwy katalogów sprawdź
   w `var/cache`, `test_redis_pool` też można usunąć). Następne `make -C apps/api test` skompiluje kontenery od nowa
   w `warm-test-cache`.
3. **Ustal, które testy powinny paść,** i uruchom je najpierw celowo:
   `git grep -n '<NazwaHandlera>\|<ścieżka endpointu>' apps/api/tests`, potem
   `make -C apps/api test PHPUNIT_ARGS='--filter <NazwaTestu>'` (`test`, nie `test-unit`, żeby zadziałały `init-test`
   i `warm-test-cache`). W wyniku sprawdź liczbę testów (nie może być 0) oraz liczbę `Skipped` i `Incomplete`. Gdy testy
   handlera wciąż przechodzą, przeczytaj je i oceń, czy w ogóle wykonują ścieżkę z błędem (konsumpcja wiadomości,
   mocki, asercje na wyniku).
4. **Uruchom pełny przebieg:** `make -C apps/api test` (wszystkie suity po kolei) i `make -C apps/api check`.
   Jeśli zmiana dotyka endpointu albo DTO, sprawdź też, czy w diffie są `apps/api/openapi*.json` i wygenerowani klienci
   (`make -C apps/api openapi`, `make api-client`). CI sprawdza ich aktualność.
5. **Gdy po tych krokach testy padają,** przyczyną był stan środowiska, a błąd w handlerze jest prawdziwy. Poprawka idzie
   w trybie TDD: najpierw test, który pada przy obecnym kodzie (zapisz komendę i wynik), potem poprawka i ten sam test na
   zielono. Fazy RED nie odtwarzasz po fakcie.
   **Gdy testy wciąż przechodzą,** a błąd jest prawdziwy, brakuje testu albo testy są za słabe. To znalezisko do PR:
   test, który łapie błąd (RED), i dopiero potem poprawka. Pamiętaj, że CI biegnie na świeżym kontenerze i świeżej
   bazie, więc lokalny zielony wynik na nieaktualnym cache nie przesądza o wyniku CI, w żadną stronę.

## 2. Skrypt Playwrighta: nowy ekran panelu jako pracownik magazynu

Repo ma na to gotowy mechanizm, `make e2e-agent` (`make/e2e.mk`, `e2e/CLAUDE.md`, „Skrypty agenta”). Nie dopisuj
skryptu do `e2e/tests` i nie uruchamiaj Playwrighta na hoście.

1. **Stos z kodem tej gałęzi:** zwykle stos tego worktree (`make up`, a na świeżym stosie także `make seed`). Na stosie
   dev panel (Vite) i API (`APP_ENV=dev`, debug włączony) od razu widzą zmienione pliki. Workery Messengera to
   długotrwałe procesy ze starym kodem, więc jeśli ekran zależy od handlera wykonywanego asynchronicznie, po zmianie
   gałęzi wykonaj `make up`. Odtwarza on workery za każdym razem i wcześniej wykonuje migracje (`make -C apps/api init`).
   Jeśli gałąź zmienia kontrakt API, wygeneruj klienta panelu (`make api-client`), bo inaczej panel woła stary kształt.
   Przed uruchomieniem sprawdź `docker ps`: inne sesje pracują na tym hoście, a Twój stos ma mieć własne porty i własny
   projekt.
2. **Katalog roboczy poza repo,** w miejscu udostępnionym Dockerowi, np.
   `/private/tmp/warehouse-screen-check/tests/warehouse-screen.spec.ts` (`~/.local/state` kontener nie widzi). Importy
   według `e2e/CLAUDE.md`:

   ```ts
   import { test, expect, snap, checkA11y } from "../../support/agent";
   import { loginStaff, waitForBearerToken } from "../../support/staff-login";
   import { staff } from "../../support/accounts";
   import { urls } from "../../support/urls";

   test("magazyn: nowy ekran", async ({ page }) => {
     const token = waitForBearerToken(page); // before the login
     await loginStaff(page, staff.warehouse);  // one login of the account per test (TOTP)
     await token;                              // for direct admin API requests, if needed
     await page.goto(`${urls.admin}/<ścieżka ekranu>`);
     const main = page.locator("main");
     await expect(main.getByRole("heading", { name: "<nagłówek>" })).toBeVisible();
     // all scenarios of this account in this one test: states (loading/empty/error), the action, focus after it,
     // the aria-live status, the API result after the action
     await checkA11y(page, "warehouse-screen");
     await snap(page, "warehouse-screen");
   });
   ```

   - Konto `staff.warehouse` (rola `warehouse`) to publiczne konto demo z realmu `backoffice` (`e2e/support/accounts.ts`).
     Haseł ani sekretów nie wpisuj ręcznie, korzystaj z `support`.
   - Kod TOTP jest jednorazowy w oknie 30 s, dlatego każde konto loguje się raz na test, a scenariusze jednego konta są
     w jednym teście. `loginStaff` sam raz ponawia po odrzuceniu kodu. Nieudanego logowania nie ponawiaj sam.
   - Uprawnienia sprawdzaj w osobnych testach, bo każdy test ma nowy kontekst przeglądarki. Pierwszy: konto bez roli
     `warehouse`, np. `staff.marketing`, nie widzi ekranu albo dostaje 403. Drugi: żądanie API ekranu z tokenem
     `warehouse` przechodzi. Ograniczenie ról jest tylko w voterze modułu, więc tego właśnie ma dotyczyć test.
   - Szum, który nie jest błędem: `net::ERR_ABORTED` i powtórzone „Failed to load resource”. Lokatory zawężaj do `main`.
     Przed pomiarem stylu dokończ animacje (`document.getAnimations().forEach(a => a.finish())`).
   - Skrypt zmienia dane stosu, np. operacja magazynowa z `Idempotency-Key`. Używaj danych utworzonych w teście albo
     takich, których zmiana nie zaszkodzi, a nie danych, na których opierają się E2E (np. kody rabatowe demo).
3. **Uruchomienie** z worktree, którego stos działa (limit czasu ustaw w narzędziu, na macOS nie ma `timeout`):

   ```bash
   make -C <ścieżka worktree stosu> e2e-agent AGENT_DIR=/private/tmp/warehouse-screen-check E2E_FLAGS=-T \
     E2E_ARGS="warehouse-screen --project desktop"
   ```

   Potem ten sam test z `--project mobile` (375 × 812). Inny rozmiar ustawiasz w skrypcie przez `test.use({ viewport })`
   i uruchamiasz na `desktop`. Bierz `-C` worktree, którego stos testujesz: kontener `e2e` montuje `e2e/support`
   i porty z jego `.env`.
4. **Wyniki** trafiają do `/private/tmp/warehouse-screen-check/results` (`report.json`, zrzuty, `trace.zip`).
   Playwright czyści ten katalog na starcie każdego przebiegu, więc skopiuj to, czego potrzebujesz, przed następnym.
   Jeśli `make e2e-agent` pada przed testami (np. „Start the stack first”), nie obchodź tego. To wynik: stos nie działa
   albo działa cudzy.

## Otwarte decyzje

- **Na którym stosie weryfikujesz?** Masz dwie możliwości: własny stos tego worktree (osobny `COMPOSE_PROJECT_NAME`
  i porty, `make up` i `make seed`) albo stos, który już działa, ale tylko jeśli montuje ten worktree. Uruchamianie
  testów i skryptów na stosie innej sesji zmienia jej dane (`TRUNCATE` w `shop_test`, zmiany w bazie dev), więc to
  wymaga uzgodnienia z tą sesją.
- **Co zrobić, gdy błąd w handlerze się potwierdzi?** Poprawka w tej gałęzi przed PR (TDD: test RED, potem poprawka)
  albo zgłoszenie autorowi zmiany. Decyduje właściciel gałęzi.
- **Co, jeśli testy po wyczyszczeniu cache nadal przechodzą?** Wtedy brakuje testu na tę ścieżkę albo istniejące są za
  słabe. To uwaga do przeglądu PR i powód, żeby dopisać test, a nie dowód, że kod jest poprawny.
