# Okno edycji dostawcy w panelu: na co uważać i jak to sprawdzić

Najpierw jedna rzecz, którą znalazłem w repo: dostawców jeszcze nie ma. `git grep -i supplier` w `apps/admin/src` i `apps/api/src` nic nie zwraca. Nie ma też listy dostawców, endpointu ani modelu. To nie jest drobna poprawka panelu, tylko nowa funkcja na całym stosie.

## Zanim zaczniesz kod

1. **Specyfikacja i plan.** Przeczytaj `docs/vision.md`. Potem napisz `docs/features/<funkcja>/spec.md` i plan, a z kodem poczekaj na akceptację. To zasada „nie ma kodu bez planu” z głównego `CLAUDE.md`.
2. **Decyzje DDD do przedstawienia właścicielowi przed implementacją.** Do którego modułu należy dostawca (Catalog, Inventory czy nowy)? Czy to agregat z wersją do optimistic locking? Czy jest powiązany z produktem?
3. **Kontrakt API.** Potrzebne są endpointy listy i edycji pod `/api/v1/admin` z DTO. Potem `make -C apps/api openapi` (wynik w `openapi-admin.json`) i `make api-client`, a wszystko w jednym commicie ze zmianą w API. Panel woła API tylko przez `src/api/client.ts` i wygenerowany `schema.d.ts`, bez ręcznie pisanych typów.
4. **Testy kontraktu w API.** Każde nowe pole tekstowe (nazwa, NIP, e-mail) dostaje wiersz w `*TextRows.php` (`tests/Functional/Shared/InputContract`) albo wpis z powodem w `TextFieldExceptions`. Bez tego `ClosedTextFieldListTest` nie przejdzie. Gdy lista ma `q`, `after` albo `sort`, dochodzą wiersze w `*Cases.php`. Treść żądania z samymi wymaganymi kluczami czyta `#[RequiredKeysBody]`.

## Walidacja pól

Reguły należą do API, panel ich nie powtarza. Panel tylko pokazuje błędy przy polach.

5. **Nazwa do 255 znaków.**
   - Zapisz w specyfikacji, czym jest „znak”: punktem kodowym (`mb_strlen` w PHP, a Symfony `Length` tak liczy) czy jednostką UTF-16. Atrybut `maxlength` i `.length` w JS liczą jednostki UTF-16, więc emoji spoza BMP liczy się podwójnie. Front z `maxlength=255` utnie nazwę, którą API by przyjęło. Front bez limitu przepuści 256 znaków do API.
   - Bezpieczniej nie ustawiać `maxlength`, albo liczyć tak samo jak API. Limit zostaje w API, a błąd ma być polskim komunikatem „Ta wartość jest zbyt długa…” w `violations` przy polu `name`.
6. **Treść tekstu według T1–T3** (`docs/features/api-input-contract/spec.md`, `apps/api/src/Shared/Domain/Text.php`):
   - nazwa z samych białych znaków Unicode (NBSP, U+3000) albo znaków niewidocznych (U+200B) jest pusta, więc 422;
   - znaki sterujące (NUL, C1, U+2028) dają 422;
   - brzegi są przycinane.
   W panelu nie używaj samego `trim()` jako reguły pustości, bo działa tylko na ASCII. W `CategoryFormDialog` `trim()` jest tylko szybkim sprawdzeniem pustego pola, a resztę rozstrzyga API.
7. **NIP: decyzje do zapisania w specyfikacji.**
   - Czy pole jest wymagane?
   - Jakie formaty przyjmujemy: same cyfry, myślniki, spacje, prefiks `PL`?
   - Czy API sprawdza sumę kontrolną i normalizuje do 10 cyfr?
   - Czy NIP jest unikalny?
   Sumę kontrolną liczy API, nie front, bo to logika biznesowa. Gdy jest normalizacja albo unikalność, testy wynikają z różnicy reguł: wartości `123-456-32-18` i `1234563218` zapisane obok siebie (kolizja), stary zapis z myślnikami wysłany bez zmian (musi przejść), myślnik usuwany w handlerze, ale nie w indeksie unikalnym. Na koniec `git grep` każdego miejsca, które porównuje NIP.
8. **E-mail: decyzje.** Czy pole jest wymagane? Czy jest unikalny bez względu na wielkość liter (`A@x.pl` wobec `a@x.pl` musi dać 4xx z polem, nie 500 z naruszenia indeksu)? Czy przyjmujemy domeny z polskimi znakami? Sprawdź też e-mail między NBSP: dziś w zamówieniu daje 422, a między spacjami ASCII 201. Wynik ma być taki sam jak w reszcie API.
9. **Złe dane wejściowe.** Brak klucza, zły typ (`name: 123`, `nip: []`), `null`, za długi tekst i duplikat zawsze dają 4xx z polem naruszenia i polskim tytułem, nigdy 500.

## Okno i lista w panelu

10. **Wzorzec okna z polami.** Wzorem jest `src/categories/CategoryFormDialog.vue` na `Dialog` z `src/components/ui/dialog`, zgodnie ze „Standardem formularza i okien” w `docs/features/admin-design/spec.md`:
    - szerokość `w-[min(28rem,calc(100vw-2rem))]`, `max-h-[calc(100dvh-2rem)]` z przewijaniem;
    - fokus po otwarciu w pierwszym polu (`@open-auto-focus`);
    - przycisk „Zamknij”, a „Anuluj” i „Zapisz” w stopce;
    - pola przez `FormField`: etykieta, podpowiedź i błąd w `aria-describedby`, `aria-invalid`, `aria-required`;
    - `novalidate`, żeby nie było angielskich komunikatów przeglądarki przy `type="email"`;
    - `autocomplete="off"` dla NIP-u i e-maila dostawcy, bo przeglądarka nie powinna podpowiadać e-maila pracownika.
11. **Bezpieczeństwo szkicu.** Główny `CLAUDE.md` i `apps/admin/CLAUDE.md` każą nowemu formularzowi używać `useFormSafety`, `formRequests` i `FormSafetyNotices` (wzór: `usePromotionForm`), bez własnych limitów i odczytów po 409. To znaczy:
    - w trakcie zapisu pola okna są zablokowane, nie tylko przycisk (`safety.locked`);
    - „Zapisz” jest nieaktywny przez `aria-disabled`, nie `disabled`, żeby fokus nie spadł na `body`. `CategoryFormDialog` blokuje dziś tylko przycisk przez `disabled`, więc nie kopiuj tego 1:1;
    - brak odpowiedzi przez 10 s, błąd sieci i 5xx to „nieznany wynik”, nigdy „zapis się nie udał”, a panel niczego sam nie ponawia;
    - 409 (inna wersja) nie nadpisuje szkicu, tylko pokazuje komunikat z „Sprawdź stan” albo „Odrzuć moje zmiany…”.
    Decyzja otwarta: `useFormSafety` jest dziś napisany pod formularze na trasie. Jego użycie w oknie (albo uzasadnione odstępstwo) trzeba ustalić w planie, a odstępstwo od zasady przedstawić właścicielowi.
12. **Spóźniona odpowiedź.** Gdy pracownik zamknie okno (`Escape`, „Anuluj”, kliknięcie tła) albo otworzy je dla innego dostawcy w trakcie żądania, odpowiedź nie może wypełnić nowego okna ani pokazać błędu w złym miejscu. Pomaga licznik sesji jak `session` w `CategoryFormDialog`. Decyzja otwarta: czy zamknięcie okna z niezapisanymi zmianami pyta o potwierdzenie. `useUnsavedChangesGuard` działa tylko przy zmianie trasy. Przy nawigacji z otwartym oknem i szkicem też trzeba ustalić zachowanie.
13. **Błędy w oknie.**
    - 422 trafia do pól (`violations[].propertyPath`), a fokus na pierwsze pole z błędem.
    - 403, 404 (dostawca usunięty), 409 i nieznany wynik trafiają do `Alert` w oknie z `role="alert"` i `tabindex="-1"`, a fokus idzie na komunikat.
    - Statusy asynchroniczne są w `aria-live`.
14. **Po zapisie.**
    - Okno się zamyka, a toast „Dostawca zapisany.” idzie przez `vue-sonner`.
    - Wiersz na liście dostaje dane z odpowiedzi API, bez lokalnego liczenia. Pozycja stronicowania nie ginie, nie przeładowuj listy od pierwszej strony.
    - Fokus wraca na przycisk „Edytuj: <nazwa>” z `RowActions`. Jego nazwa dostępna zmienia się razem z nazwą dostawcy.
    - Gdy wiersz zniknął (sortowanie po nazwie, filtr `q`), fokus idzie na H1 przez `focusAfterAction(wyzwalacz, nagłówek)`.
15. **Lista według standardu.** `PageHeader`, `ListToolbar`, `DataTable`, `ListPager`, `useListUrlState`, `useCursorPager`, rozmiar strony 10/25/50 i wzór `ProductsView`. Każde zapytanie ma stany loading, empty i error. Nową pozycję menu dodaje się wyłącznie w `src/layout/menu.ts`.
16. **Role.** Przycisk „Edytuj” pokazuj tylko roli, która może edytować, na podstawie pól z API albo `/me`, nigdy z tokena. Autoryzację i tak egzekwuje API, więc trzeba sprawdzić 403 przy bezpośrednim żądaniu roli bez uprawnień. Do ustalenia w specyfikacji: które role widzą listę, a które edytują.
17. **Wygląd.** Kolory tylko z tokenów `tokens.css`, ikony Lucide z `aria-hidden` i teksty po polsku. ESLint z `make -C apps/admin check` łapie kolory na sztywno.
18. **Sentry i logi.** NIP i e-mail dostawcy to dane kontrahenta. Jeśli mogą trafić do wyjątków albo logów w nowym formacie, w tym samym PR dochodzą wzorce w `MASKS` (panel, sklep, `SentryEventFilter::MASKS` w api) i w Alloy z korpusem (`apps/admin/CLAUDE.md`, „Sentry”). Do rozstrzygnięcia w planie.
19. **Testy jednostkowe (Vitest).**
    - TDD dla logiki domeny i aplikacji w API, w tym walidacji NIP-u i unikalności. Raport pokazuje fazę RED i GREEN z komendami.
    - W panelu: test komponentu okna z `attachTo: document.body`.
    - Test z niezałatwioną obietnicą mocka zapisu: pole zablokowane, a po zwolnieniu odpowiedzi szkic nie nadpisany przy 409 i spóźnionej odpowiedzi.
    - Fokus po otwarciu, po błędzie i po zamknięciu.
    - Do tego 10 s limitu na fałszywych zegarach.

## Weryfikacja na działającej aplikacji

20. **Przygotowanie.**
    - Stos z własnego worktree z lokalnym `.env` (własny `COMPOSE_PROJECT_NAME` i porty): `make up`, potem `make seed` z danymi dostawców w seedzie.
    - Przed czymkolwiek, co mierzy czas, sprawdź `docker ps` i uzgodnij okno z innymi sesjami na hoście.
21. **Skrypty agenta.** Playwright poza repo przez `make -C <worktree> e2e-agent AGENT_DIR=<ścieżka> E2E_FLAGS=-T E2E_ARGS="<plik> --project desktop"`, opis w `e2e/CLAUDE.md`.
    - Importy `test`, `snap`, `checkA11y`, `loginStaff`, `waitForBearerToken` i `staff`.
    - Jedno logowanie konta na test (TOTP), a scenariusze jednego konta zebrane w jednym teście.
22. **Scenariusze w przeglądarce.**
    - **Klawiatura.** Otwórz okno samą klawiaturą (Tab do „Edytuj: …”, Enter) i sprawdź, że fokus jest w polu „Nazwa”. Tab nie wychodzi poza okno. `Escape` zamyka okno i oddaje fokus na wyzwalacz.
    - **Granica nazwy.** Nazwa z polskimi znakami („Łódzka Hurtownia Żółć…”) o długości dokładnie 255 zapisuje się. 256 daje błąd przy polu. Nazwa z emoji przy granicy pokazuje, czy front i API liczą tak samo.
    - **Treść tekstu.** Same NBSP, sam U+200B, NUL i U+2028 w środku: błąd przy polu, brak 500 w `runtime-errors`.
    - **NIP i e-mail.** Błędna suma kontrolna i warianty formatu NIP-u. E-mail wielkimi literami jako duplikat. E-mail między NBSP.
    - **Wstrzymana odpowiedź.** `page.route` wstrzymuje odpowiedź PATCH/PUT. Wtedy pola są zablokowane, a „Zapisz” ma `aria-disabled`. Próba wpisania w pole nic nie zmienia. Po zwolnieniu odpowiedzi wynik jest poprawny.
    - **Odpowiedź po zamknięciu okna.** Zamknij okno w trakcie wstrzymanego żądania i zwolnij odpowiedź. Nic nie trafia do innego okna, a lista pokazuje stan z serwera.
    - **Nieznany wynik.** Odpowiedź 500, `route.abort()` i opóźnienie ponad 10 s dają komunikat „nieznanego wyniku”, nie „nie zapisano”.
    - **Konflikt wersji.** Dwa konteksty przeglądarki edytują tego samego dostawcę: drugi zapis dostaje 409 z komunikatem, a jego szkic zostaje.
    - **Dostawca usunięty albo zmieniony.** Między otwarciem a zapisem okna komunikat jest w oknie, a fokus na nim.
    - **Rola bez uprawnień.** Nie widzi „Edytuj”. Bezpośrednie żądanie z jej tokenem (`waitForBearerToken`) daje 403.
    - **Po zapisie.** Toast w `aria-live`, wiersz zaktualizowany, ta sama strona listy i fokus na „Edytuj: <nowa nazwa>”.
    - **Ekrany.** 1280 i 375 px (projekt `mobile`): okno mieści się w ekranie, przyciski stopki są widoczne, a długa nazwa i e-mail się zawijają. Zrzuty `snap` i `checkA11y` (axe WCAG 2.1 A/AA) z otwartym oknem, ze stanem błędu i z listą.
23. **API bez panelu.** Żądania z tokenem pracownika:
    - brak każdego klucza, zły typ, `null`, obiekt zamiast tekstu i niepoprawny UTF-8 dają 4xx z polem i polskim `violations[].title`;
    - duplikat e-maila lub NIP-u różniący się wielkością liter albo formatem daje 4xx, nie 500.
24. **Domknięcie.**
    - `make check` i testy wszystkich dotkniętych aplikacji (`make -C apps/api test`, `make -C apps/admin test`) z pokazanym wynikiem.
    - Test E2E edycji dostawcy w `e2e/` w tym samym PR, żeby biegł w CI.
    - Na koniec przegląd całej zmiany w świeżym kontekście.

## Otwarte decyzje do specyfikacji

- moduł i agregat dostawcy, wersja do optimistic locking;
- definicja „znaku” w limicie 255;
- format, normalizacja, suma kontrolna, wymagalność i unikalność NIP-u;
- wymagalność e-maila, jego unikalność bez względu na wielkość liter i znaki spoza ASCII;
- role edycji;
- potwierdzenie przy zamknięciu okna z niezapisanymi zmianami;
- użycie `useFormSafety` w oknie;
- maskowanie NIP-u i e-maila w Sentry i logach.
