# CLAUDE.md – apps/admin

Vue 3 (Composition API), Vite, TypeScript, Pinia, Vue Router, Tailwind CSS 4, shadcn-vue (Reka UI), Lucide.
Panel dla pracowników. Domena: `docs/vision.md`; wygląd, standard listy, formularza i okien:
`docs/features/admin-design/spec.md`; biblioteka UI: `docs/adr/admin-ui-library.md`.

## Komendy

`make -C apps/admin <cel>`:
- `check` – ESLint, `vue-tsc --noEmit` i `audit`
- `audit` – `npm audit --omit=dev --audit-level=high`; high/critical, błąd narzędzia i brak sieci kończą błędem,
  bez wyjątków (podatny pakiet się aktualizuje)
- `test` – Vitest; `shell` – powłoka w kontenerze `admin`

Klienta API generuje `make api-client` z katalogu głównego.

## Skille

Wczytaj przed pracą w zakresie:
- `admin-patterns` – ekrany, listy, formularze, okna, menu, `ConfirmDialog`, focus po akcji, kwoty i czas, komponenty
  shadcn-vue, testy okien i comboboxów w jsdom.
- `admin-runtime` – `src/config`, `src/observability`, `Dockerfile`, `docker/`, `nginx.conf`, CSP, `vite.config.ts`,
  `index.html`, zmienne `VITE_*` i `SENTRY_*`, testy Sentry.

## Konfiguracja, obraz, Sentry

- `import.meta.env` czytaj tylko w `src/config` (`readUrl`, `readSentryConfig`).
- W `Dockerfile` etap `dev` jest ostatni (compose buduje bez `target`).
- Nowa lokalizacja w `docker/nginx.conf` dołącza `security-headers.conf` (`add_header` w `location` zastępuje nagłówki
  serwera). `index.html` bez skryptów inline i zewnętrznych (CSP `script-src 'self'`).
- Sentry (spec: `docs/features/sentry/spec.md`): aktywny tylko z DSN; bez propsów komponentów, bez integracji Pinii,
  Replay i Feedback, bez danych użytkownika poza `id` (`setSentryUser`, czyszczone przy każdym wylogowaniu); trace'y
  tylko do API, nigdy do Keycloaka; zdarzenia przechodzą przez jedyny filtr `src/observability/filter.ts`.
- Token map źródeł tylko jako sekret budowania (`--mount=type=secret`), nigdy `ARG`/`ENV`; w obrazie nie zostaje
  żaden `.map`; `SENTRY_UPLOAD=true` ustawia tylko job `images` w `deploy.yml`.
- Nowy format danych klienta w logach albo wyjątkach: wzorzec w `MASKS` filtra panelu, sklepu
  (`apps/store/src/observability/filter.ts`) i API (`SentryEventFilter::MASKS`) oraz w Alloy
  (`infra/k8s/argocd/apps/monitoring.yaml`, korpus `infra/k8s/tests/log-corpus`) w tym samym PR; test filtra ma kopię
  wierszy korpusu (kontener widzi tylko `apps/admin`), więc zmiana korpusu zmienia też kopię.

## Dane i API

- Dane tylko z API przez wygenerowanego klienta (`src/api/client.ts`; `schema.d.ts` nie edytuj ręcznie). ESLint
  blokuje globalny `fetch` poza tym plikiem, także w testach.
- Żadnej logiki biznesowej: ceny, sumy, dostępność, liczniki, statusy, role i reguły (np. drzewo kategorii, slug)
  liczy API; panel wyświetla i najwyżej wyłącza to, co oczywiście niemożliwe.
- Role i uprawnienia z API (`/me`, pola odpowiedzi), nigdy z dekodowania tokena. Front tylko ukrywa elementy,
  autoryzację egzekwuje API.
- Lista produktów czyta indeks wyszukiwania (zapis chwilę po bazie): każda nowa akcja zmieniająca produkt zapisuje
  id i wersję w `ownWrites` (`useIndexingConfirmation`, `docs/features/admin-queries/spec.md`, D12).

## Logowanie

- Tokeny OIDC tylko w pamięci (`InMemoryWebStorage`), nigdy w `localStorage`, `sessionStorage` ani ciasteczkach.
  W `sessionStorage` karty wolno trzymać wyłącznie stan trwającego logowania (state, weryfikator PKCE).
- 401 daje najwyżej jedno `signinRedirect()` na cykl logowania (znacznik z czasem w `sessionStorage`, nigdy token);
  kolejny 401 to błąd z przyciskiem „Zaloguj ponownie”, bez pętli przekierowań.

## Wygląd i formularze

- Wzorzec: szablon Paces, skórka Minimal (`docs/adr/ui-reference-templates.md`, kopia lokalna
  `~/.local/state/admin-panel/paces/Paces_v1.5.0/Tailwind CSS/`); każdy ekran według odpowiadającego ekranu wzorca.
- Najpierw komponent shadcn-vue z `src/components/ui/`, potem własny w `src/components/`, na tokenach i klasach
  Tailwinda; ikony Lucide (dekoracyjne z `aria-hidden`). Teksty interfejsu po polsku.
- Tokeny wyglądu tylko w `src/styles/tokens.css` (domyślnej palety Tailwinda nie ma); kolory z Paces Minimal bez
  poprawek kontrastu (panel nie musi spełniać WCAG, `docs/adr/ui-reference-templates.md`). Nowy kolor ma wartość
  jasną w `:root` i, gdy Paces Dark ją zmienia, ciemną w `.dark`.
- ESLint (`eslint.config.js`, cały `src/**/*.{ts,vue}`, bez wyjątków): kolor „na sztywno” poza `tokens.css`, klasa
  spoza tokenów, statyczny `style`, blok `<style>` i pakiety dawnej biblioteki panelu to błąd.
- Krój Hanken Grotesk z plików panelu (licencja i SHA-256 w `THIRD_PARTY_NOTICES.md`); kolumny liczbowe z
  `tabular-nums`.
- Formularz według standardu (wzór: `ProductFormView`, `PromotionFormView`): `PageHeader`, `FormSection`, `FormField`,
  `SaveBar`, `useUnsavedChangesGuard` z `UnsavedChangesDialog` (nie `window.confirm`), toast po zapisie, focus według
  wzorca z `admin-patterns`, akcje nieodwracalne przez `ConfirmDialog`.
- Na czas żądania, którego odpowiedź zastępuje pola albo stan bazowy formularza, pola są zablokowane (nie tylko
  przyciski); „Zapisz” przez `aria-disabled`, nie `disabled`, żeby zachował focus.
- Szkic zmienia tylko pracownik: odczyt, 409 ani spóźniona odpowiedź go nie zastępują (wyjątki: potwierdzony sukces
  zapisu, „Sprawdź stan”, jawne „Odrzuć moje zmiany…”). Brak odpowiedzi przez 10 s, błąd sieci i 5xx to „nieznany
  wynik” zapisu, nigdy „zapis się nie powiódł”; panel niczego nie ponawia sam. Logika jest w jednym miejscu
  (`useFormSafety`, `formRequests`, `FormSafetyNotices`; wzór `usePromotionForm`): nowy formularz jej używa, nie
  pisze własnych limitów ani odczytów po 409.
- Lista według standardu (wzór `ProductsView`): `ListToolbar`, `DataTable`, `ListPager`; stan listy w adresie
  (`useListUrlState`), strona się nie przewija w poziomie, akcję, której rola nie wykona, widok w ogóle nie podaje.
  Sortuje API, bez `@tanstack/vue-table`; zaznaczania nie ma.
- Eksport CSV listy dostaje wszystkie jej filtry i wyszukiwanie z tej samej funkcji co zapytanie listy; nowy filtr listy
  wchodzi do eksportu w tym samym PR, także w API (`docs/features/csv-transfer/spec.md`, E1), bez wyłączania eksportu
  i komunikatów o pominiętym filtrze.
- Czasy w `Europe/Warsaw`, kwoty bez `float` (`parseGross.ts`, `time.ts`): szczegóły w `admin-patterns`.

## Testy

- Vitest, `@vue/test-utils`, jsdom; testy jednostkowe bez usług stosu, wyłącznie w `tests/` jako `*.test.ts`
  (tylko tam szuka ich `vitest.config.ts`).
- Mechanizm wspólny (np. `formRequests`, `useNameSearch`) testuje się raz; formularz ma po jednym teście
  podłączenia na rodzaj żądania.
- Testy Sentry bez konta i ruchu do Sentry (`admin-runtime`); okna, menu, comboboxy w jsdom (`admin-patterns`).
