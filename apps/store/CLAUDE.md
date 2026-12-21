# CLAUDE.md – apps/store

Next.js (App Router), React, TypeScript, Tailwind CSS 4, shadcn/ui. Zasady wspólne dla repo: główny `CLAUDE.md`;
domena i kierunek wyglądu: `docs/vision.md`. Opisy stron i przepływów są w `docs/features/*/spec.md` i w kodzie.

## Wersja Next.js

- Ta wersja Next.js ma zmiany łamiące. Przed pisaniem kodu przeczytaj właściwy przewodnik w
  `node_modules/next/dist/docs/` (`make -C apps/store shell`) i zwracaj uwagę na ostrzeżenia o wycofywanych funkcjach.
- Nie usuwaj opcji `agentRules: false` (bez niej `next dev` generuje `AGENTS.md`) ani
  `experimental.turbopackFileSystemCacheForDev: false` (cache Turbopacka z innych źródeł zapętla HMR `restart`).

## Cache stron (decyzja)

HTML stron sklepu trzyma wyłącznie Varnish, RSC renderuje się przy każdym żądaniu (`docs/adr/storefront-framework.md`,
`docs/features/frontend-cache/spec.md`). Sklep nie ma własnego cache stron ani danych: główny layout ma
`dynamic = "force-dynamic"`, strony nie eksportują `revalidate` ani `generateStaticParams`, odczyty nie mają tagów
Next. Bez wyraźnej zgody właściciela nie wprowadzaj ISR, Cache Components (`use cache`, `cacheComponents`), drugiej
warstwy cache obok Varnisha, własnego handlera cache (`cacheHandler`, `cacheHandlers`), biblioteki cache dla Next ani
łatki Next.js; nie rób też benchmarków ani researchu takich wariantów. `revalidateTag`, `revalidatePath` i `updateTag`
blokuje ESLint.

- Strona katalogu (lista, kategoria, produkt, wyszukiwarka; adresy: `docs/features/storefront-urls/spec.md`)
  odpowiada 200 wyłącznie po pełnym renderze: nieudany odczyt listy, ofert, produktu albo drzewa kategorii rzuca wyjątek
  (Varnish nie zapisuje 5xx i podaje starą kopię albo 503). Nie renderuj zastępczej strony 200 ani strony bez menu;
  drzewo stron katalogu czyta `loadCategoryTreeForRequest()` (ścisły), a łagodny `loadMenuCategories()` tylko layout.
- HTML strony katalogu nie zależy od sesji, nagłówków ani parametrów spoza listy F2 specyfikacji: klucz Varnisha to
  znormalizowany adres. Nowy parametr listingu dopisz do listy w VCL (`infra/varnish/default.vcl`) i do jej testu VTC.
- Powłoka `/cart` jest też stroną Varnisha (`X-Shop-Page: cart`): czeka na `loadCategoryTreeForRequest()` jak strona
  katalogu i nie czyta ciasteczek ani nagłówków; pozycje, liczniki i sesję czyta przeglądarka z BFF. Dane zależne od
  klienta w jej renderze (także w `CartPage` po stronie serwera) psują cache dla wszystkich.
- Adresy katalogu składają wyłącznie funkcje `src/catalog/catalog-href.ts` (rozbiór ścieżki też tam); nowa trasa
  w korzeniu `app/` to slug zarezerwowany: dopisz ją do `CategorySlug::RESERVED_AT_ROOT` w API i do wyjątków listingu
  w VCL.
- Skill `store-caching`: wczytaj przed zmianą odczytów katalogu, layoutu, tras i mapy strony.

## Nagłówki bezpieczeństwa

`next.config.ts` (`headers()`, `/:path*`) dodaje do każdej odpowiedzi `X-Content-Type-Options`, `Referrer-Policy`,
`X-Frame-Options: DENY`, `Permissions-Policy` i CSP `frame-ancestors 'none'; object-src 'none'; base-uri 'self'`.
CSP nie ma `script-src` ani `default-src`: nonce różniłby się w każdej odpowiedzi, więc Varnish nie mógłby współdzielić
HTML strony. Nie dodawaj dyrektywy skryptów ani nonce. Nagłówki nie zmieniają `Cache-Control`. HSTS ustawia ingress. Test:
`tests/security-headers.test.ts`.

## Komendy

`make -C apps/store <cel>`:
- `check` – ESLint, `tsc --noEmit` (po `next typegen`) i `audit`; `audit` – `npm audit --omit=dev --audit-level=high`,
  bez wyjątków (podatny pakiet się aktualizuje)
- `test` – Vitest, także integracyjne na usługach stosu; `test-unit` – bez usług; `shell` – powłoka w kontenerze `store`
- `check-dynamic-routes` – na buildzie produkcyjnym (`STORE_MODE=production make up`) sprawdza, że `/robots.txt`,
  `/sitemap.xml` i `/sitemaps/…` nie są prerenderowane (kod 1) i że tryb to `production` (kod 2); biegnie w jobie `e2e`.
  Nowa trasa mapy strony albo `robots.txt` musi być dynamiczna.

## Obraz produkcyjny

- `Dockerfile` ma etapy `node`, `build`, `prod`, `dev` (`dev` ostatni, bo compose buduje bez `target`);
  `docker build --target prod apps/store` działa bez stosu i sekretów.
- `STORE_STANDALONE=1` (włącza `output: "standalone"`) ustawia wyłącznie Dockerfile, nigdzie indziej.
- `prod` zawiera tylko serwer standalone, działa jako `node` i czyta konfigurację ze zmiennych środowiska przy starcie;
  nic nie jest wbudowane w obraz poza `NEXT_DEPLOYMENT_ID` (rewizja, `deploymentId` Next, podaje `deploy.yml`). Build
  nie woła API.
- `compress: false`: kompresuje Cloudflare (`docs/adr/k3s-argo-cd.md`).
- Limit sterty Node (`--max-old-space-size`) ustawia wyłącznie chart (`NODE_OPTIONS` Deploymentu `store`,
  `docs/features/overload-protection/spec.md`); obraz i compose go nie ustawiają. Pomiar CPU renderu wiarygodny jest
  tylko w kontenerze obrazu `prod` z `--memory=1536m` i tą opcją.
- Mapy źródeł Sentry nigdy nie zostają w obrazie (skill `store-sentry`).

## Struktura i dane

- Trasy w `app/`, komponenty, BFF i ładowanie danych obszaru w `src/<obszar>/`; `src/components/ui/` to shadcn/ui.
- `src/api/client.ts` jest jedynym miejscem rozmowy z API i jedynym miejscem wywołań BFF z przeglądarki;
  `schema.d.ts` jest generowany (nie edytuj). ESLint blokuje globalny `fetch` poza klientem.
- Żadnej logiki biznesowej: ceny, sumy, dostępność, poziomy, kolejność kategorii i filtrowanie liczy API.
  Jedyny wyjątek: napis z samych cyfr w polu ceny filtra dostaje `00` (złote na grosze).
- `src/site.ts` (`STORE_NAME`) jest jedynym miejscem nazwy sklepu; nie wpisuj jej w komponentach ani metadanych.
- Domyślnie Server Components; Client Component tylko tam, gdzie potrzebna jest interakcja.
- HTML katalogu nie zależy od sesji: to, co zależy od zalogowania, ładuje Client Component w przeglądarce. Nowa rzecz
  nagłówka zależna od sesji dochodzi do istniejącego żądania `/api/cart/summary`, nie do osobnego, i nie powstaje
  bez znacznika obecności (`store_present`, niżej): gość bez koszyka i sesji nie wysyła żadnego żądania nagłówka.
- Serwer woła API pod dwoma adresami: `API_CATALOG_URL` (Varnish; odczyty katalogu, brak zmiennej to błąd, bez obejścia
  na adres bezpośredni) i `API_INTERNAL_URL` (koszyk, kasa, konto, bezpośrednio, nigdy przez Varnish). Klient odczytów
  katalogu to `createCatalogClient` (limit czasu i `Accept-Encoding: identity`): Varnish trzyma jedną kopię gzip
  i rozpakowuje ją przy dostawie, więc sklep nie dekompresuje JSON-a.
- Jedno wejście to jedno żądanie na endpoint: loadery owinięte w `React.cache` (skill `store-caching`).
- Treść z panelu (`src/content/`, `GET /api/v1/content/…` przez `API_CATALOG_URL`; Varnish jej nie trzyma): odczyt
  ścisły jak w katalogu, strony informacyjne czytane przy każdym żądaniu. Tekst treści to czysty tekst: wyłącznie
  `FormattedText` (akapity i linki, bez `dangerouslySetInnerHTML`).
- Do menu nagłówka (`DepartmentsMenu`, `MobileMenu`) i innych Client Componentów layoutu trafiają tylko działy, nigdy
  drzewo kategorii (props idą do HTML każdej strony).
- Linki i formularze nagłówka, listingu, strony głównej i stopki mają `prefetch={false}` (prefetch na buildzie
  produkcyjnym renderował kilkanaście celów na wejście).
- Kolejność w dokumencie jest kolejnością wizualną (WCAG 2.4.3): bez CSS zmieniającego kolejność fokusu (`order`,
  obszary siatki przestawiające elementy). Dotyczy nagłówka i galerii; sprawdza to `e2e/support/focus-order.ts`.
- `serializeJsonLd` ucieka `<`; nie wstawiaj JSON-LD inaczej.
- Wariant możliwy do kupienia to ten z `purchasable = true` w ofercie; cena zawsze skuteczna z API.

## BFF, logowanie, kasa

Skill `store-bff`: wczytaj przed zmianą koszyka, kasy, logowania albo konta. Zasady:
- Przeglądarka rozmawia z koszykiem i kasą wyłącznie przez BFF sklepu. Żądania zmieniające wymagają `Origin` równego
  `STORE_URL` (i `Content-Type: application/json` dla `POST`/`PATCH`), inaczej 403 bez wywołania API.
- Wszystkie odpowiedzi BFF i `/auth/*` mają `Cache-Control: private, no-store`.
- Tokeny OIDC nigdy nie trafiają do przeglądarki (tylko sesja w Redisie, w ciasteczku podpisane id). Nie loguj
  obiektów błędów openid-client (użyj `logFailure`), znacznika `buyer`, `sub` ani tokenów. Znaczniki nie są liczone
  samym `STORE_SESSION_SECRET`. `returnTo` zawsze przez `sanitizeReturnTo`.
- Do API trafiają tylko pola kontraktu (`pickFields`); `cartId` wyłącznie z ciasteczka; `buyer` nigdy nie idzie do API.
- Przyczynę 409 wyznacza `type`, nigdy tekst `detail`. Żadne odrzucenie nie ponawia zamówienia samo.
- Zapisy koszyka z przeglądarki idą po jednym (kolejka karty i Web Locks) i nigdy nie odrzucają obietnicy.
- Fokus po odrzuceniu zamówienia: na komunikat (`role="alert"`, `tabIndex={-1}`), po 422 na pierwsze błędne pole.
- `GET /auth/login` ma limit `STORE_LOGIN_RATE_LIMIT` (`docs/features/hardening/spec.md`, D4 i D5).
- Token dostępu zamówienia gościa jest tylko we fragmencie adresu (`#`), nigdy w ścieżce ani zapytaniu.
- Przełączniki wdrożenia (`readSiteSwitches`, `src/site-switches.ts`) czyta layout przy żądaniu i wpisuje do HTML
  (`SiteSwitchesProvider`); przeglądarka nie robi osobnego żądania. HTML jest taki sam dla każdego klienta, a zmianę
  zmiennych wprowadza purge `pages` po wdrożeniu (Job `purge-caches`). Nie czytaj w layoucie niczego, co zależy od
  klienta.
- Znacznik obecności `store_present` (`src/auth/presence.ts`, `src/lib/presence-marker.ts`): ciasteczko bez treści
  (`1`), czytelne dla skryptu, ustawiane i czyszczone razem z ciasteczkami koszyka i sesji w BFF. Bez niego
  `HeaderSession` nie woła `/api/cart/summary` (licznik 0, brak sesji, jak odpowiedź dla gościa). Niczego nie autoryzuje:
  brakujący znacznik przy istniejącym koszyku albo sesji jest błędem (ukryty koszyk), więc BFF ustawia go przy każdej
  odpowiedzi, która widzi koszyk albo sesję, a usuwa go tylko odczyt `summary` albo komenda koszyka, która nie widzi
  żadnego z nich. Zalegający znacznik kosztuje jedno żądanie więcej, nie błąd.
- Front niczego nie liczy i nie porównuje z zegarem przeglądarki; godziny formatuje jawnie w `Europe/Warsaw`.

## Sentry

Spec: `docs/features/sentry/spec.md`; skill `store-sentry` przed zmianą `src/observability/`, `instrumentation.ts`,
konfiguracji Sentry w `next.config.ts` albo etapu `build` w `Dockerfile`.
- Tylko `browser.ts` i `server.ts` importują SDK, wyłącznie przez `import()` (`tests/sentry-lazy.test.ts`).
- Błędy serwera zgłasza wyłącznie `onRequestError`; przeglądarka: tylko błędy, bez trace'ów, Replay i Feedback.
- Nowy format danych klienta w logach albo wyjątkach wymaga wzorca w `MASKS` filtra sklepu
  (`src/observability/filter.ts`), panelu i api (`SentryEventFilter::MASKS`) oraz w Alloy
  (`infra/k8s/argocd/apps/monitoring.yaml`, korpus `infra/k8s/tests/log-corpus`) w tym samym PR; test filtra ma
  kopię korpusu (kontener widzi tylko `apps/store`).
- Token `sentry_auth_token` to sekret budowania (`RUN --mount=type=secret`), nigdy `ARG` ani `ENV`.

## Wygląd

- Wzorzec: szablon Framo, Megastore 1 (`docs/adr/ui-reference-templates.md`, kopia lokalna
  `~/.local/state/store-design/framo-1.0.0/framo-html/demo-megastore-1*.html`); tokeny, komponenty, ekrany
  i odstępstwa: `docs/features/store-design/spec.md`. Wzorzec obowiązuje też dla zachowania (przyklejanie, menu,
  filtry, galeria, zakładki, najechanie, animacje); odstępstwo tylko za akceptacją właściciela. Kontrast WCAG 2.2 AA
  i widoczny fokus; `prefers-reduced-motion` wyłącza ruch (`tokens.css`).
- Nowy komponent shadcn dodaj CLI w kontenerze (`npx shadcn@latest add <komponent>`) i dopasuj do tokenów: popraw
  import `cn` na `@/lib/utils`, cofnij zmianę w `package.json` i `package-lock.json`; klasy `data-open:` i `dark:`
  z szablonów nie działają (Radix ustawia `data-state`, ciemnego motywu nie ma).
- Kolory, typografia, promienie i cienie wyłącznie z tokenów `src/styles/tokens.css`, przez warstwę semantyczną
  (nie paletę `--palette-*`). Bez wartości arbitralnych (`bg-[#…]`), kolorów w `style` i klas spoza tokenów
  (`bg-black`); ESLint to pilnuje. Zmiana palety to zmiana specyfikacji; można dopisać nowy token semantyczny.
- Focus: globalna reguła `:focus-visible` w `tokens.css`; komponenty jej nie wyłączają (bez `outline-none`).
- Font Inter z repozytorium przez `next/font/local`, bez żądań do hostów fontów.
- Z github.com/vercel/shop (MIT) wolno przenosić komponenty i układy: nagłówek pliku
  `// Adapted from vercel/shop (MIT): <ścieżka>`, wpis z pełnym tekstem licencji w `THIRD_PARTY_NOTICES.md`; dane tylko
  z naszego API, obrazy przez `ProductPhoto`, kolory z naszych tokenów.

## Obrazy

- Zdjęcia wyłącznie z wariantów zwróconych przez API (`image.variants`), przez `ProductPhoto`. Sklep nie podpisuje
  adresów i nie dodaje rozmiarów; nowy rozmiar dopisuje się do listy w API. `<Image>` z `next/image` bez loadera
  wariantów nie zadziała (globalny loader celowo rzuca błąd).
- Banery strony głównej to zdjęcia z API (`content/home`, rozmiar `banner`, 4:5): `<img>` z `srcset` z wariantów,
  `width` i `height` z `aspectRatio`; pierwszy slajd `fetchpriority="high"`.
- Wyjątek: zdjęcia działów strony głównej (kafelki, kółka, karty) to statyczne WebP w `src/home/images/`
  (`images.generated.ts`, nie edytuj ręcznie) wybierane po slugu kategorii (`DEPARTMENT_IMAGE_IDS` w
  `src/home/departments.ts`), renderowane `<img>` z `srcset`, `sizes`, `width` i `height`, `loading="lazy"`, `alt=""`.
  Kategoria spoza mapy jest bez zdjęcia.
- Lista `src/home/marketing-images.ts` jest jedynym miejscem rozmiarów tych zdjęć (kadr, szerokości, budżet KB).
  Dodanie zdjęcia: wpis w liście, w kontenerze `store` `node scripts/marketing-images.mjs`, commit listy, plików
  i `images.generated.ts`. Błąd skryptu przed zapisem niczego nie zapisuje; kody wyjścia w nagłówku skryptu.

## Testy

- Vitest i Testing Library: `*.test.ts(x)` to testy jednostkowe bez usług, `*.integration.test.ts` działają na usługach
  stosu (Redis). Testy Sentry działają bez konta (skill `store-sentry`), wzorce testów BFF: skill `store-bff`.
- Testuj ryzyko na właściwym poziomie, nie każdy przypadek na każdym: gwarancje koszyka i kasy (idempotencja, kwoty,
  kupujący) w BFF i API, a test strony sprawdza, co klient widzi i może zrobić.
- Vitest nie widzi CSS: kolejność fokusu i układ sprawdza E2E.
