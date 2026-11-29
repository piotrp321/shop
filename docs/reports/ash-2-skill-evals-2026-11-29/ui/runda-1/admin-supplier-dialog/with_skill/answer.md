# Okno „Edytuj dostawcę” w panelu: na co uważać i jak to sprawdzić

Najpierw jedna rzecz, która blokuje resztę. W repo nie ma jeszcze dostawców. `git grep -i supplier` w `apps/api/src` i `apps/admin/src` nic nie znajduje, a w `docs/vision.md` „dostawcy” to tylko dostawcy płatności. To nie jest więc drobna poprawka: potrzebna jest specyfikacja w `docs/features/<funkcja>/spec.md`, plan i akceptacja, zanim powstanie kod.

## Decyzje do podjęcia przed implementacją

1. **Moduł i agregat w API (decyzja DDD dla właściciela).** Dostawca to nowe pojęcie. Trzeba ustalić, do którego modułu należy (Catalog, Inventory czy nowy, np. Purchasing) i czy jest osobnym agregatem z wersją. Potrzebne są endpointy `GET`/`PATCH /api/v1/admin/suppliers/{id}` i lista, wyeksportowane do `apps/api/openapi-admin.json` (`make -C apps/api openapi`, `make api-client`). Panel używa wyłącznie wygenerowanego klienta, bez ręcznie pisanych typów.
2. **Reguły NIP (logika w API, nie w panelu).** Do ustalenia:
   - czy API przyjmuje kreski i spacje (`123-456-32-18`) i normalizuje NIP do 10 cyfr;
   - czy sprawdza sumę kontrolną;
   - czy przyjmuje prefiks `PL` i numery zagranicznych dostawców (VAT UE);
   - czy NIP jest unikalny i czy pole jest wymagane.

   Panel może co najwyżej podpowiedzieć format w podpowiedzi pod polem. Ostatecznie waliduje API (422 z polem naruszenia).
3. **Reguły e-maila.** Do ustalenia, czy API przycina e-mail, zmienia wielkość liter, czy e-mail jest unikalny i czy jest wymagany. Jeśli NIP albo e-mail ma być kluczem unikalności po normalizacji, przypadki testów wynikają z „Listy jakości”, punkt „Zmiana reguły porównania albo normalizacji”:
   - wartość zapisana w starej postaci i wysłana bez zmian przechodzi;
   - dwie wartości, które po normalizacji są równe, dają kolizję 409/422 przy polu;
   - znak usuwany w jednej warstwie, a zostawiany w innej (walidacja, handler, indeks).
4. **Nazwa do 255 znaków.** Trzeba ustalić, w czym liczy się limit: w znakach Unicode (`mb_strlen`), a nie w bajtach. Polskie litery muszą się mieścić w 255. Do ustalenia też, czy limit obejmuje nazwę przed `trim()` czy po. Odrzucane muszą być: sama spacja, NBSP i inne białe znaki Unicode, NUL, U+2028 (`trim()` i wyrażenia bez `/u` działają tylko na ASCII). Atrybut `maxlength="255"` w polu nie zastępuje walidacji API.
5. **Współbieżna edycja.** Do ustalenia, czy dostawca ma wersję (409 przy konflikcie, jak kategorie i produkty), czy zapis „ostatni wygrywa”. Dla okna z polami zalecam wersję.
6. **Role.** Do ustalenia, kto może edytować. Panel ukrywa przycisk „Edytuj” tylko na podstawie pola z API (`/me` albo pole odpowiedzi listy), nigdy z tokena. API zwraca 403, a okno pokazuje ten błąd w swoim komunikacie.

## Implementacja: na co uważać

1. **Wzór: `apps/admin/src/categories/CategoryFormDialog.vue`.** To istniejące okno edycji z polami. Daje gotowe: `Dialog` z `src/components/ui/dialog`, `FormField`, `Alert` z `tabindex="-1"`, fokus na pierwsze pole przy otwarciu (`@open-auto-focus`), powrót fokusu przez `focusAfterAction(wyzwalacz, nagłówek)` przy zamknięciu i licznik otwarć `session`, który ignoruje odpowiedź spóźnioną po zamknięciu albo ponownym otwarciu okna. Nie twórz nowego komponentu okna.
2. **Standard „Okna z polami”** (`docs/features/admin-design/spec.md`, „Standard formularza i okien”):
   - fokus po otwarciu w polu „Nazwa”;
   - przycisk zamykania „Zamknij”;
   - szerokość `w-[min(28rem,calc(100vw-2rem))]` z `max-h-[calc(100dvh-2rem)] overflow-y-auto`, żeby okno mieściło się przy 375 i 320 px oraz z otwartą klawiaturą ekranową;
   - po 403, 409 albo innym błędzie fokus na komunikat w oknie, nigdy na `body`.
3. **Pola.** Każde ma etykietę przez `FormField` („Nazwa”, „NIP”, „E-mail”). Podpowiedź i błąd są połączone przez `aria-describedby`, przy błędzie jest `aria-invalid`, a pola wymagane mają `aria-required`.
   - E-mail: `type="email"`, `autocomplete="email"`, `autocapitalize="none"`, `spellcheck="false"`.
   - NIP: `inputmode="numeric"`, ale nie `type="number"`, bo zgubi kreski i zera wiodące.
   - Formularz ma `novalidate`, żeby komunikaty były polskie i z API, a nie z przeglądarki.
4. **Błędy API przy polach.** 422 z `violations[]` trafia do pól `name`, `taxId`/`nip` i `email` (nazwy według kontraktu). Duplikat NIP lub e-maila ma błąd przy polu, a reszta (409, 403, 404 „dostawca usunięty”, sieć) idzie do `Alert` okna. Wszystkie komunikaty muszą być po polsku, także `title` z deserializacji frameworka, np. przy złym typie pola.
5. **Żądanie w toku. Tu nie kopiuj wzoru 1:1.** `CategoryFormDialog` w trakcie zapisu wyłącza tylko przycisk (`:disabled="saving"`), a pola zostają edytowalne. Po sukcesie okno się zamyka, więc zmiana wpisana w trakcie zapisu ginie bez śladu. Zasada panelu („Wygląd”) i skilla `ui` każe na czas żądania zablokować pola albo zachować zmiany. Dla okna dostawcy:
   - zablokuj pola na czas zapisu;
   - „Zapisz” zablokuj przez `aria-disabled`, nie `disabled`, bo `disabled` oddaje fokus `body`; podwójne kliknięcie odcina warunek `if (saving) return`;
   - jeśli okno czyta świeży stan dostawcy przy otwarciu albo po 409, ten odczyt też blokuje pola albo nie nadpisuje tego, co pracownik już wpisał.

   Rozważ `useFormSafety`/`formRequests`: dają klasyfikację „nieznany wynik” dla 5xx, błędu sieci i braku odpowiedzi przez 10 s. To decyzja do planu. Standard opisuje je dla formularzy na trasie, a okno kategorii ich nie używa.
6. **Niezapisane zmiany.** Do ustalenia, czy `Escape`, „Anuluj” albo klik poza oknem przy zmienionych polach zamyka okno bez pytania (jak kategorie), czy pyta. Zapisz decyzję w specyfikacji.
7. **Po zapisie.** Okno się zamyka, pojawia się toast `vue-sonner` („Dostawca zapisany.”, region `aria-live`), a lista dostawców dostaje dane z odpowiedzi API, nie z pól formularza. Fokus wraca na przycisk „Edytuj: <nazwa>” w wierszu. Jeśli wiersz zniknął albo zmienił się (filtr, sortowanie po nazwie, inna strona), fokus trafia na wskazany nagłówek (`fallbackFocus`, H1 z `PageHeader`).
8. **Wyzwalacz na liście.** `RowActions` (`src/components/list/`): kwadratowy przycisk 34 px z ikoną Lucide (`aria-hidden`) i nazwą dostępną „Edytuj: <nazwa dostawcy>” z podpowiedzią. Dla roli bez uprawnień akcji w ogóle nie ma. Lista według standardu (`ProductsView`): `ListToolbar`, `DataTable` w regionie przewijanym, `ListPager`, stan w adresie. Długa nazwa (255 znaków bez spacji) zawija się (`break-words`/`[overflow-wrap:anywhere]`) albo jest obcięta z dostępem do pełnej wartości. Nie może rozpychać tabeli ani strony.
9. **Wygląd.** Tylko tokeny z `apps/admin/src/styles/tokens.css` i klasy Tailwinda. ESLint odrzuca kolor na sztywno, `<style>` i statyczny `style`. Przycisk skutku to wariant `interface` (niebieski), bo edycja nie niszczy danych.
10. **Dane osobowe.** E-mail dostawcy to może być adres osoby. Jeśli trafia do logów albo wyjątków w nowym formacie, potrzebny jest wzorzec w filtrach Sentry i Alloy (`apps/admin/CLAUDE.md`, „Sentry”). Do sprawdzenia przy implementacji API.
11. **Testy Vitest (TDD dla logiki).** Dla okna przygotuj testy na:
    - fokus po otwarciu i po zamknięciu (`Escape`, „Anuluj”, zapis, wyzwalacz zniknął);
    - błędy 422 przy właściwych polach i fokus na pierwszym z nich;
    - 403/409 w `Alert` z fokusem;
    - niezałatwioną obietnicę mocka zapisu, w trakcie której pola są zablokowane, a zmiana pola jest niemożliwa;
    - spóźnioną odpowiedź po zamknięciu i ponownym otwarciu (ignorowaną);
    - polskie znaki i 255 znaków.

    Montowanie z `attachTo: document.body` i atrapami z `tests/setup/jsdom-mocks.ts`. Testy API: brak klucza, zły typ, 256 znaków (także 255 polskich liter jako przypadek poprawny), NBSP, NUL, U+2028, duplikat NIP/e-maila różniący się wielkością liter lub separatorami. Każdy z nich daje 4xx z polem, nigdy 500.

## Weryfikacja na działającej aplikacji

Narzędzie: `make e2e-agent` (`e2e/CLAUDE.md`, „Skrypty agenta”). Skrypty Playwrighta pisze się poza repo, w `AGENT_DIR`: bezwzględna ścieżka w katalogu widocznym dla Dockera (`~/Development/claude/...` albo `/private/tmp/...`). Plik `<AGENT_DIR>/tests/supplier-dialog.spec.ts` korzysta z importów `test`, `expect`, `snap`, `checkA11y` z `../../support/agent` oraz `loginStaff` i `waitForBearerToken` ze `staff-login`. Uruchomienie:

```bash
make -C <worktree stosu> e2e-agent AGENT_DIR=<AGENT_DIR> E2E_FLAGS=-T E2E_ARGS="supplier-dialog --project desktop"
```

Przed uruchomieniem sprawdź `docker ps` i to, czyj stos działa. Uzgodnij okno z innymi sesjami na tym hoście. Logowanie pracownika z TOTP to jedno logowanie na test, więc scenariusze grupuj w jednym teście. Wyniki skopiuj z `<AGENT_DIR>/results` przed kolejnym przebiegiem, bo Playwright czyści katalog na starcie.

1. **Kto sprawdza.** To nowy ekran (lista) i nowe okno, czyli więcej niż jeden ekran po drobnej zmianie. Weryfikację zleca się agentowi `verifier` na zacommitowanym stanie. W zleceniu: wymagania ze specyfikacji, lista zmienionych plików frontu, katalog i adresy stosu, bez oczekiwanych wyników. Po jego pracy `git status --porcelain` ma być pusty.
2. **Zrzuty oglądasz.** `snap(page, …)` i Read każdego PNG. Ekran ani okno bez obejrzanego zrzutu są niesprawdzone. Drzewo dostępności (`page.locator("main").ariaSnapshot()`, dla okna `page.getByRole("dialog").ariaSnapshot()`) i `checkA11y` tylko to uzupełniają.
3. **Rozmiary.** Listę i otwarte okno sprawdź przy 1280, 768 i 375 px oraz reflow 320 × 640 px. Na każdym rozmiarze zrób zrzut z oknem otwartym, z błędami przy polach i z komunikatem w `Alert`.
4. **Układ (mierzalnie).**
   - `document.documentElement.scrollWidth === clientWidth` z oknem otwartym i zamkniętym;
   - `boundingBox()` okna (`[role=dialog]`): `x ≥ 0`, `x + width ≤ szerokość` i dół w viewporcie albo przewijanie wewnątrz okna;
   - to samo dla podpowiedzi `RowActions` i `Select` w `[data-reka-popper-content-wrapper]`;
   - cele dotyku (przyciski okna, „Zamknij”, akcja w wierszu) co najmniej 24 × 24 px.
5. **Najdłuższe wartości.** Dostawca z nazwą 255 znaków bez spacji (dane przez API z tokenem z `waitForBearerToken` albo z seeda) i e-mailem bliskim limitu:
   - przy 768, 375 i 320 px wymagane kolumny listy są widoczne bez poziomego przewijania strony;
   - nazwa zawija się albo jest obcięta z dostępem do pełnej wartości;
   - w oknie tytuł z nazwą i pole „Nazwa” nie wychodzą poza okno.

   Dodatkowo 255 polskich liter: zapis przechodzi.
6. **Klawiatura.**
   - Tab do „Edytuj: <nazwa>” i Enter lub spacja otwiera okno, a fokus jest w polu „Nazwa” (zrzut po Tab: pierścień fokusu widoczny);
   - Tab i Shift+Tab chodzą w pułapce fokusu okna w kolejności Nazwa → NIP → E-mail → Anuluj → Zapisz → Zamknij;
   - `Escape` zamyka okno, a `document.activeElement` to wyzwalacz;
   - Enter w polu wysyła formularz.

   Zapis wykonaj też myszą. Po zamknięciu `document.activeElement` nie jest `body`: to wyzwalacz albo H1, gdy wiersz zniknął (np. lista sortowana po nazwie albo filtr, którego nowa nazwa już nie spełnia).
7. **Błędy walidacji.** Przez UI wyślij pustą nazwę, same spacje i NBSP, 256 znaków (wklejone, jeśli `maxlength` utnie wpisywanie, i bezpośrednio do API), zły NIP, zły e-mail i duplikat NIP/e-maila innego dostawcy. Oczekiwane:
   - komunikat po polsku przy właściwym polu z `aria-invalid` i `aria-describedby`;
   - fokus na pierwszym błędnym polu;
   - żadnej odpowiedzi ≥ 500 (fixture `runtime-errors` je zgłasza).
8. **Żądanie w toku.**
   - `page.route` na `PATCH` dostawcy wstrzymuje odpowiedź. W tym czasie spróbuj zmienić pole: ma być zablokowane (`toBeDisabled()`/`readonly`) albo zmiana ma przetrwać po zwolnieniu odpowiedzi. „Zapisz” ma `aria-disabled="true"` i zachowuje fokus, a drugi klik nie wysyła drugiego żądania (licznik żądań w `page.route`).
   - To samo dla odczytu, jeśli okno czyta dostawcę przy otwarciu albo po 409.
   - Zamknij okno w trakcie zapisu i otwórz ponownie: spóźniona odpowiedź nie nadpisuje pól.
9. **Stany.**
   - Ładowanie: opóźnione `route.continue()` na liście i na odczycie okna.
   - Błąd: `route.fulfill({ status: 500 })` na zapisie (komunikat „nieznany wynik” albo błąd w oknie, z fokusem), 403 (odmowa w oknie), 409 (konflikt w oknie z drogą wyjścia), 404 (dostawca usunięty).
   - Pusta lista dostawców prawdziwymi danymi, z komunikatem pustego stanu.
   - Panel to SPA, więc `page.route` widzi wszystkie żądania. Ograniczenie SSR dotyczy tylko sklepu.
10. **Spójność.** Przyciski, pola, `Alert` i toast okna dostawcy mają wyglądać i zachowywać się jak w oknie kategorii i w oknach Cen i Stanów. Porównaj `getComputedStyle` (kolor tła przycisku `interface`, obramowanie pola, promień, pierścień fokusu) z tokenami. Oceniasz charakter i układ, nie różnice o piksel.
11. **Dostępność według wpływu.** Naruszenie axe z `checkA11y(page, "supplier-dialog")` to dowód do potwierdzenia, nie wyrok: czy pole albo przycisk nie ma nazwy, czy nie da się go obsłużyć klawiaturą, czy tekst potrzebny do zadania jest nieczytelny. Okno ma mieć nazwę z tytułu („Edytuj dostawcę <nazwa>”) i opis.
12. **Potwierdzenie problemu.** Problem jest potwierdzony, gdy test z mierzalnym oczekiwaniem (nazwa dostępna, `boundingBox`, `scrollWidth`, kolor z `getComputedStyle`, element z fokusem) pada dwa razy od czystego stanu (`--repeat-each 2`). Samo wrażenie to uwaga. Potwierdzony problem na tym ekranie naprawiasz w tej zmianie. Jego test trafia do testów panelu (Vitest) albo do `e2e/`, jeśli da się go tam utrzymać, np. okno dostawcy w projekcie `mobile` 375 px bez poziomego przewijania.
13. **Na koniec:** `make -C apps/admin check` i `make -C apps/admin test`, a przy zmianie API także `make -C apps/api check` i testy API (z `openapi-admin.json` i wygenerowanym klientem w tym samym commicie). Zadanie jest skończone, gdy te wyniki są pokazane, nie zadeklarowane.
