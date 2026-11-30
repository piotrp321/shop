# CLAUDE.md – apps/admin

Vue 3 (Composition API), Vite, TypeScript, Pinia, Vue Router, Tailwind CSS 4, shadcn-vue (Reka UI), ikony Lucide.
Panel administracyjny dla pracowników. Zasady wspólne dla całego repo są w głównym `CLAUDE.md`,
opis domeny w `docs/vision.md`.

## Komendy

Uruchamiaj z katalogu głównego przez `make -C apps/admin <cel>`:
- `check` – ESLint, `vue-tsc --noEmit` i `audit`
- `audit` – `npm audit --omit=dev --audit-level=high`: podatność wagi high lub critical w pakiecie produkcyjnym
  kończy cel błędem, błąd narzędzia i brak sieci też; bez wyjątków, podatny pakiet się aktualizuje
- `test` – wszystkie testy (Vitest)
- `shell` – powłoka w kontenerze `admin`

Klienta API generuje `make api-client` z katalogu głównego.

## Struktura

- `src/api/` – `client.ts` (jedyne miejsce rozmowy z API) i wygenerowany `schema.d.ts` (nie edytuj ręcznie).
- `src/config/` – `readUrl(klucz)`: jedyny czytnik konfiguracji (adresy API, Keycloaka i panelu), patrz „Konfiguracja
  i obraz produkcyjny” i skill `admin-runtime`;
  `readSentryConfig()`: opcjonalne klucze Sentry, patrz „Sentry”.
- `src/observability/` – Sentry (patrz „Sentry”): `index.ts` (`initSentry`, `setSentryUser`), `options.ts` (opcje SDK i adresy
  propagacji trace'ów) i `filter.ts` (jedyny filtr zdarzeń).
- `src/auth/` – logowanie OIDC (`oidc-client-ts`): `config.ts` (adresy przez `readUrl`), `userManager.ts`
  (tokeny w pamięci).
- `src/stores/` – store'y Pinia (`auth` z pracownikiem z `GET /api/v1/admin/me`; ustawia i czyści użytkownika Sentry, patrz „Sentry”).
- `src/router/` – trasy i guard: każda trasa poza `/auth/callback` wymaga zalogowania. Strażniki tras według ról i odmowa
  dostępu: `docs/features/admin-design/spec.md` („Powłoka”) i `docs/features/admin-features/spec.md` (sekcja 5).
- `src/layout/` – powłoka panelu (spec „Powłoka”). `menu.ts` to jedyna definicja menu i wybór bieżącej pozycji;
  jak `AppMenu` i `AppMenuItem` ją renderują (`aria-current`, `useId`): skill `admin-patterns`.
- `src/views/` – widoki przypisane do tras.
- `src/dashboard/` – komponenty i composables pulpitu i ekranu „Stan systemu”. Opis: `docs/features/admin-design/spec.md`
  („Pulpit i Stan systemu”), `docs/features/admin-features/spec.md` (sekcja 1) i
  `docs/features/dashboard-data-freshness/spec.md`.
- `src/composables/` – współdzielona logika reaktywna. `useNameSearch({ initial, apply })`: jedyne miejsce reguł
  wyszukiwania po nazwie listy produktów, listy cen, listy stanów i wyboru wariantów promocji. Reguły są testowane raz,
  w `tests/useNameSearch.test.ts`. `useFormSafety` i `formRequests`: wspólna ochrona szkicu formularza przed jego własnymi żądaniami (patrz „Wygląd”).
  Pozostałe composables (`useCursorPager`, `useListUrlState`, `useUnsavedChangesGuard`,
  `usePagerFocus`) opisują komentarze w ich plikach i `docs/features/admin-design/spec.md`.
- `src/categories/` – ekran „Kategorie” (`/categories`, `CategoriesView`, menu Sklep › Katalog › Kategorie; docs/features/admin-features/spec.md,
  „Kategorie”). Panel nie liczy reguł drzewa (głębokość, cykl, pustość, unikalność sluga to API); wyłącza tylko to, co oczywiście niemożliwe: własne
  poddrzewo w „Przenieś do…” i upuszczenie bez zmiany.
- `src/prices/` – lista cen (`/prices`, widok `PricesView`). `format.ts` formatuje bez liczenia czegokolwiek,
  `parseGross.ts` zamienia tekst kwoty na grosze bez `float` (zakres kwoty sprawdza API). Opis ekranu:
  `docs/features/admin-screens/spec.md`, „Ceny i Stany magazynowe”.
- `src/inventory/` – lista stanów magazynowych (`/inventory`, widok `InventoryView`). Opis: `docs/features/inventory/spec.md`
  i `docs/features/admin-screens/spec.md`, „Ceny i Stany magazynowe”.
- `src/products/` – produkty (menu „Produkty”, trasy `/products`, `/products/new`, `/products/:id`). Panel niczego nie liczy: slug, `slugLocked`, status i wersja pochodzą z odpowiedzi API, a po
  każdym sukcesie formularz jest budowany z odpowiedzi. Odpowiedź żądania, które skończyło się po opuszczeniu formularza, jest ignorowana.
  `thumbnail.ts` buduje `src` i `srcset` z podpisanych adresów API. Opis: `docs/features/admin-design/spec.md` („Produkty”)
  i `docs/features/admin-features/spec.md` (sekcja 2); zapis, błędy 409/422 i role: `src/products/useProductForm.ts`.
  Lista produktów czyta indeks wyszukiwania, który ma zapis chwilę po bazie: każdy udany zapis produktu (tworzenie, zapis,
  publikacja, wycofanie) zapisuje id i wersję z odpowiedzi w `ownWrites`, a widok listy czeka na indeks
  (`useIndexingConfirmation`, `docs/features/admin-queries/spec.md`, D12). Nowa akcja zmieniająca produkt robi to samo.
- `src/orders/` – zamówienia (`OrdersView`, `OrderDetailView`). `useOrderDetail(orderId)`: szczegóły z
  `GET /api/v1/admin/orders/{id}`; przyciski to wyłącznie `allowedTransitions` (`actions`), `canCompleteRefund`
  i `canChangeTrackingNumber` z API, panel nie liczy statusów ani ról.
  Opis: `docs/features/admin-screens/spec.md` („Zamówienia”) i `docs/features/order-management/spec.md`.
- `src/customers/` – klienci. Klient to konto sklepu z co najmniej jednym
  zamówieniem (docs/features/admin-features/spec.md, sekcja 5).
- `src/promotions/` – promocje (menu „Promocje”). Czasy są wpisywane i pokazywane w `Europe/Warsaw` (pole
  `datetime-local`, nie `DatePicker`, bo ten liczy w strefie przeglądarki), a `time.ts` zamienia je bez bibliotek;
  czas, którego nie edytowano, idzie do API tak, jak go zwróciło (sekundy się nie gubią). Opis: `docs/features/admin-screens/spec.md`
  („Promocje i kody rabatowe”) i `docs/features/promotions/spec.md`.
- `src/discount-codes/` – kody rabatowe (menu „Kody rabatowe”). Opis:
  `docs/features/admin-screens/spec.md` („Promocje i kody rabatowe”) i `docs/features/discount-codes/spec.md`.
- `src/components/ui/` – komponenty shadcn-vue na Reka UI:
  nasz kod, tylko na tokenach, z polskimi nazwami dostępnymi („Zamknij”).
- `src/components/` – własne komponenty, gdy `ui/` nie ma odpowiednika. `PageHeader` (H1 i okruszki) używają wszystkie
  ekrany poza pulpitem. Pozostałe komponenty (`CategoryCombobox`, `FormSection`, `FormField`, `SaveBar`, `UnsavedChangesDialog`) opisują ich pliki
  i `docs/features/admin-design/spec.md` („Produkty”, „Standard formularza i okien”).
- `src/components/list/` – standard listy (spec „Standard listy”): strona nie przewija się w poziomie; akcję, której
  rola nie wykona, widok w ogóle nie podaje.
- Wzorce i pułapki ekranów: trasy szczegółów i aktywna pozycja menu, `ConfirmDialog` (`close-on-confirm`, `busy`,
  `fallback-focus`), `focusAfterAction`, `PageHeader` i okruszki, region tabeli i `RowActions`, `SaveBar`, `perPage`
  list cen i stanów, `format.ts`, `parseGross.ts` i `time.ts`, dodawanie komponentu shadcn-vue: skill `admin-patterns`;
  wczytaj przed zmianą ekranu, listy, formularza albo okna.
- `src/lib/utils.ts` – `cn` (łączenie klas) dla komponentów; `src/lib/focus.ts` – `focusAfterAction`.
- `src/styles/tokens.css` – jedyne miejsce wyglądu: `@theme` Tailwinda z paletą (`--palette-*`, bez klas) i warstwą
  semantyczną (tokeny specyfikacji ADMIN-DESIGN i nazwy zmiennych shadcn-vue), promienie, cienie, skala tekstu,
  `@font-face` Nunito i pierścień fokusu. Importowany w `main.ts`; w warstwie `base` ustawia też krój i kolor tekstu `body` (reguła poza warstwami wygrywałaby z Tailwindem).
- `src/assets/fonts/` – Nunito (WOFF2, podzbiory `latin` i `latin-ext`, wagi 400–800); źródło, wersja, licencja
  i SHA-256 plików w `THIRD_PARTY_NOTICES.md` (test `tests/fonts.test.ts`).

## Konfiguracja i obraz produkcyjny

- Nie czytaj `import.meta.env` poza `src/config`.
- W `apps/admin/Dockerfile` etap `dev` jest ostatni, bo compose buduje panel bez `target`.
- Start kontenera `prod` (`docker/40-admin-config.sh`): brak zmiennej adresu, pusta wartość albo biały znak
  w wartości kończy start błędem z nazwą zmiennej; biały znak w wartości opcjonalnej (`SENTRY_*`) kończy start błędem
  jak w adresie.
  Przy katalogu głównym tylko do odczytu `/tmp` musi być zapisywalny (`emptyDir`).
- `docker/nginx.conf`: `Cache-Control: no-cache` dla `index.html` i `/config.js`, długi cache tylko dla haszowanych
  `/assets/`.
- Nagłówki bezpieczeństwa: `docker/security-headers.conf` jest
  dołączany (`include`) w każdej lokalizacji `nginx.conf`, bo `add_header` w `location` zastępuje nagłówki serwera.
  Wszystkie z `always` (także 404): `X-Content-Type-Options: nosniff`, `Referrer-Policy:
  strict-origin-when-cross-origin`, `X-Frame-Options: DENY`, `Permissions-Policy: camera=(), microphone=(),
  geolocation=()` i `Content-Security-Policy: script-src 'self'; frame-ancestors 'none'; object-src 'none';
  base-uri 'self'`. `style-src` nie jest ograniczony (komponenty Reka UI ustawiają style inline przy pozycjonowaniu okien i list). `index.html` nie może mieć
  skryptów inline ani zewnętrznych: skrypt spoza własnego origin (poza `/config.js` i bundlem) zablokuje CSP.
  Nowa lokalizacja w `nginx.conf` musi dołączać ten plik.
- Jak działają `readUrl`, `/config.js`, `docker/40-admin-config.sh`, etapy obrazu, `nginx.conf` i test dymny
  nagłówków: skill `admin-runtime`; wczytaj przed zmianą `src/config`, `Dockerfile`, `docker/`, `index.html`
  albo zmiennych `VITE_*`.

## Sentry

Spec: `docs/features/sentry/spec.md`.

- Konfiguracja: opcjonalne klucze `SENTRY_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_RELEASE` i `SENTRY_TRACES_SAMPLE_RATE` w `/config.js`
  (zapis pliku i odczyt przez `readSentryConfig`: skill `admin-runtime`). Wartości wdrożenia ustawia chart.
- Aktywacja tylko z DSN: `initSentry` (`main.ts`, przed zainstalowaniem routera i `mount`) bez DSN (brak, pusty, same białe znaki)
  nie woła `Sentry.init` i nic nie wysyła; zły format DSN to zachowanie SDK (nic nie jest wysyłane, panel działa). SDK
  (`@sentry/vue`) jest w bundlu, więc CSP (`script-src 'self'`) i nagłówki bezpieczeństwa są bez zmian.
- Opcje (`buildSentryOptions`): `attachProps: false` (propsy komponentów nie trafiają do błędów), bez integracji Pinii
  (`createSentryPiniaPlugin` w stanie store'ów ma pracownika i dane zamówień), bez Replay i Feedback, `dataCollection`
  bez użytkownika, ciasteczek, treści, query stringów, zmiennych
  ramek i linii źródła, z nagłówków tylko `User-Agent`, `Content-Type`, `Accept`. `traceLifecycle: "static"`: transakcja
  wysyłana przez `beforeSendTransaction` (domyślne strumieniowanie spanów omija filtr).
- Propagacja trace'ów: `sentry-trace` i `baggage` dostają tylko żądania do API, nigdy Keycloak ani inny host.
- Użytkownik: `setSentryUser(id)` po wczytaniu `/me` w store `auth` (`StaffMeResponse.id`, `sub`; bez loginu i e-maila),
  `setSentryUser(null)` na początku każdego wylogowania (`logout`, także po bezczynności, bo `useIdleLogout` woła `logout`),
  również gdy wylogowanie się nie uda (sesja się kończy; ponowne wczytanie `/me` ustawia id znowu). Nie ustawiaj innych
  pól użytkownika.
- Filtr zdarzeń (`src/observability/filter.ts`) to jedna funkcja wołana z `beforeSend`,
  `beforeSendTransaction` i `beforeBreadcrumb`. Wzorce działają w czasie liniowym.
- Mapy źródeł (`SENTRY_UPLOAD=true`; jak działa wtyczka: skill `admin-runtime`): błąd wysyłki przerywa build
  (`errorHandler` rzuca). Token to sekret budowania `sentry_auth_token` (`RUN --mount=type=secret`, nigdy `ARG`
  ani `ENV`); flaga włączona bez tokenu, organizacji albo projektu kończy build błędem, a nie obrazem bez map. Bez flagi
  wtyczka nie jest dodawana do `plugins` i nic nie idzie do Sentry. Dockerfile na końcu usuwa każdy `.map` z `dist`. Flagę ustawia tylko
  job `images` workflowu `deploy.yml` (`docs/features/sentry/spec.md`, D10).
- Nowy format danych klienta w logach albo wyjątkach wymaga wzorca w filtrze Sentry (`MASKS` w `src/observability/filter.ts`,
  w filtrze sklepu `apps/store/src/observability/filter.ts` i `SentryEventFilter::MASKS` w api) i w Alloy
  (`infra/k8s/argocd/apps/monitoring.yaml`, korpus `infra/k8s/tests/log-corpus`) w tym samym PR. Test filtra ma kopię wierszy
  korpusu `store.log`, `api.log` i `postgres.log` (kontener panelu widzi tylko `apps/admin`): zmiana korpusu zmienia też kopię.
- Budowa SDK (`readSentryConfig`, opcje, trace'y, wtyczka map źródeł) i wzorce testów Sentry: skill `admin-runtime`;
  wczytaj przed zmianą `src/observability`, `vite.config.ts` albo testów Sentry.

## Dane i API

- Dane wyłącznie z API przez wygenerowanego klienta (`src/api/client.ts`). ESLint blokuje globalny `fetch`
  (także `globalThis.fetch`, `window.fetch`, `self.fetch`) poza tym plikiem.
- Żadnej logiki biznesowej: ceny, sumy, dostępność i liczniki liczy API, panel je wyświetla.
- Role i uprawnienia pochodzą z API (`/me`, pola odpowiedzi), nigdy z dekodowania tokena. Front tylko ukrywa
  elementy interfejsu. Autoryzację egzekwuje API.

## Logowanie

- Tokeny OIDC trzymaj wyłącznie w pamięci (`InMemoryWebStorage`). Nigdy w `localStorage`, `sessionStorage`
  ani w ciasteczkach.
- Poza pamięcią (w `sessionStorage` karty) jest tylko stan trwającego żądania logowania (state i weryfikator PKCE).
  Musi przetrwać przekierowanie do Keycloak i z powrotem, nie zawiera tokenów, a biblioteka usuwa go po callbacku.
- 401 z API daje najwyżej jedno `signinRedirect()` na cykl logowania (jednorazowy znacznik z czasem w `sessionStorage`,
  nigdy token, usuwany po pierwszej odpowiedzi 2xx). Kolejny 401 pokazuje błąd z przyciskiem „Zaloguj ponownie”,
  bez pętli przekierowań. Błędy logowania i wylogowania zgłasza `src/auth/loginProblem.ts`, a pokazuje je `App.vue`.
- Po przeładowaniu strony pamięć jest pusta, a guard routera loguje przez aktywną sesję SSO w Keycloak.

## Wygląd

- Ekrany i komponenty: najpierw komponent shadcn-vue z `src/components/ui/`, potem własny w `src/components/`,
  na tokenach i klasach Tailwinda; ikony z Lucide (`lucide-vue-next`, dekoracyjne z `aria-hidden`). Wszystko w `src/`
  podlega regułom niżej, bez listy wyjątków.
- Formularz według standardu (wzorem jest `ProductFormView`, tak samo `DiscountCodeFormView` i `PromotionFormView`): `PageHeader`, dwie
  kolumny od 1280 px, karty `FormSection`, pola `FormField` (etykieta nad polem, podpowiedź i błąd połączone przez
  `aria-describedby`, `aria-invalid` przy błędzie), `SaveBar` i `useUnsavedChangesGuard` z `UnsavedChangesDialog` zamiast
  `window.confirm`. Po zapisie toast (`vue-sonner`, region `aria-live`) i fokus na H1 (chyba że pracownik przeniósł go do
  pola), po akcji, która zastępuje swój przycisk, na nagłówek karty; po błędzie na pierwszy `data-form-error` albo pole
  `aria-invalid`. Akcje nieodwracalne pytają `ConfirmDialog`. W trakcie każdego żądania, którego odpowiedź
  zastępuje pola formularza albo jego stan bazowy (zapis, „Odśwież”, ponowny odczyt po zapisie), pola formularza są
  zablokowane, nie tylko przyciski paska zapisu (wzór zapisu i odczytu: `safety.locked` z `useFormSafety` w
  `usePromotionForm`); sprawdza to test Vitest z niezałatwioną obietnicą mocka każdego takiego żądania. „Zapisz” paska zapisu jest wtedy nieaktywny przez `aria-disabled`, nie `disabled` (jak przycisk `ConfirmDialog` z `busy`, skill `admin-patterns`): przycisk, który pracownik nacisnął, zachowuje fokus do odpowiedzi.
- Szkic formularza zmienia tylko pracownik: odczyt, 409 ani spóźniona odpowiedź go nie zastępują (wyjątki: potwierdzony
  sukces zapisu, zgodność przy „Sprawdź stan”, udany odczyt po „Odrzuć moje zmiany i pokaż stan z serwera”). Brak
  odpowiedzi przez 10 s, błąd sieci i każde 5xx to „nieznany wynik” zapisu, nigdy komunikat, że zapis się nie powiódł;
  limit nie przerywa żądania i panel niczego nie ponawia sam. Tę logikę ma jeden wspólny kod, bez kopii w formularzach:
  `src/composables/useFormSafety.ts` (stan żądań formularza: zapis, „Sprawdź stan”, odczyty z limitem), `formRequests.ts`
  (limit, teksty, klasyfikacja odpowiedzi, porównanie żądań) i komponent `FormSafetyNotices` (komunikaty i przyciski);
  wzorem jest `usePromotionForm`. Nowy formularz używa ich, nie pisze własnych limitów ani odczytów po 409.
- Lista według standardu: `PageHeader`, karta z `ListToolbar`, `DataTable` i `ListPager`; stan listy (wyszukiwanie, filtry,
  rozmiar strony 10/25/50, domyślnie 25, w Cenach i Stanach 10) jest w adresie przez `useListUrlState`,
  stronicowanie przez `useCursorPager`, a
  pozycja w stronicowaniu tylko w pamięci. Wzorem jest `ProductsView`. Ukrywanie kolumn to klasy CSS na progach 1024 i 900 px
  (`hideBelow`), bez modelu tabeli. Kolejność wybiera `Select` „Sortuj” w `ListToolbar` (lista produktów, cen, stanów,
  zamówień i klientów; klucze API, `sortParam` i `ariaSortOf` z `src/composables/listSort.ts`), jest w adresie jako `sort`
  (domyślna nie jest zapisywana ani wysyłana), a jej zmiana wraca na pierwszą stronę. Sortuje API, bez
  `@tanstack/vue-table`; zaznaczania nie ma.
- Wygląd, standard listy, formularza i okien: `docs/features/admin-design/spec.md`; biblioteka i licencje:
  `docs/adr/admin-ui-library.md`.
- Tokeny wyglądu są wyłącznie w `src/styles/tokens.css` (`--color-*: initial`: domyślnej palety Tailwinda nie ma).
  Nowy kolor to nowy token w tym pliku i para w `tests/tokens.test.ts` (kontrast WCAG 2.x: tekst ≥ 4,5:1, obramowania
  pól, fokus i ikony KPI ≥ 3:1).
- Reguły wyglądu (`eslint.config.js`, każdy plik `src/**/*.{ts,vue}`, w tym `src/main.ts`): kolor „na sztywno” poza `tokens.css` jest błędem.
  `no-restricted-syntax` łapie wartości arbitralne z kolorem (`bg-[#fff]`, `text-[rgb(…)]`, `bg-[oklch(…)]`,
  `color-mix`, kolory nazwane, także we właściwościach arbitralnych `[color:red]` i jako człon wartości złożonej:
  `shadow-[0_0_0_2px_red]`, `bg-[linear-gradient(red,blue)]`; nazwa tokenu jak `var(--kpi-blue)` nie jest kolorem)
  w łańcuchach `<script>` i `.ts`,
  `vue/no-restricted-class` te same wzorce w klasach szablonu, `vue/no-restricted-syntax` w wyrażeniach szablonu poza
  `:class` (np. `cn(…)`, warunek) i w `:style`: tylko obiekt (albo tablica obiektów) z kluczami niewyliczanymi,
  bez spreadu; szablonowy napis, konkatenacja, zmienna, wywołanie i warunek są błędem, a kolory w nim są dozwolone tylko
  jako `var(--token)` (właściwość koloru z wartością wyliczaną też jest błędem), `vue/no-restricted-static-attribute` statyczny `style`, `vue/no-restricted-block` bloki
  `<style>`, a `better-tailwindcss/no-unknown-classes` (punkt wejścia `tokens.css`) klasy spoza tokenów, np.
  `bg-red-500`. `no-restricted-imports` blokuje import pakietów dawnej biblioteki panelu (lista w `docs/adr/admin-ui-library.md`). Kolor złożony w `<script>` poza
  łańcuchem klas (np. wartość zbudowana z kawałków) nie jest analizowany.
- Krój Nunito z plików panelu, stos zapasowy `system-ui, sans-serif`. Cyfry Nunito są tabelaryczne bez cechy `tnum`
  (podzbiory Google Fonts jej nie mają, ale każda cyfra 0–9 ma tę samą szerokość 600 jednostek przy wagach 400–800,
  więc „111” i „888” są równej szerokości), dlatego kolumny liczbowe używają Nunito z `tabular-nums`, bez stosu
  systemowego.
- Teksty interfejsu po polsku.

## Testy

- Vitest, `@vue/test-utils` i jsdom. Wszystkie testy to testy jednostkowe bez usług stosu.
- Testy leżą w `tests/` (reguły lintera w `tests/lint/`) lub obok kodu jako `*.test.ts`.
- Logika w composables i store'ach (np. `useIdleLogout`, obsługa 401, guard routera) ma testy.
- Test reguły ESLint sprawdza identyfikator reguły i liczbę błędów, nie tylko to, że coś zostało zgłoszone.
- `tests/lint/color-rules.test.ts` sprawdza regułę koloru (identyfikator i liczba błędów dla każdej ścieżki i prób
  obejścia, brak błędu dla klas z tokenów), blokadę importu pakietów dawnej biblioteki (także w `src/main.ts`)
  i to, że reguły obejmują każdy plik `src/` (kolor w `src/main.ts`, `<style>` w dowolnym `.vue`; poziom `error` reguł
  wyglądu dla każdego pliku z dysku według `calculateConfigForFile`, więc `ignores` w bloku reguł oblewa test); typy konfiguracji dla testu są
  w `eslint.config.d.ts`. Import dynamiczny `import()` blokuje dopiero brak pakietów (`vue-tsc`), nie ta reguła.
- Testy komponentów Reka UI (okna, menu, combobox) w jsdom i composables list z routerem w pamięci: skill
  `admin-patterns`. `tests/ui-accessible-names.test.ts` sprawdza
  nazwę „Zamknij” okien i brak angielskich nazw dostępnych w `src/components/ui/`.
- Testy Sentry biegną bez konta i bez ruchu do Sentry; jak (transport testowy, `fetch`, fałszywe zegary, czyszczenie
  zakresu): skill `admin-runtime`.
- Wywołania sieci w testach idą przez wygenerowanego klienta (ESLint blokuje globalny `fetch`).
- `tests/tokens.test.ts` czyta `tokens.css` i sprawdza kontrast każdej pary tokenów; `tests/fonts.test.ts` sprawdza
  pliki Nunito, ich deklaracje i sumy SHA-256 w `THIRD_PARTY_NOTICES.md`.
