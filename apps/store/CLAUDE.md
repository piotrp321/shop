# CLAUDE.md – apps/store

Next.js (App Router), React, TypeScript, Tailwind CSS 4, shadcn/ui. Sklep dla klientów.
Zasady wspólne dla całego repo są w głównym `CLAUDE.md`, opis domeny i kierunek wyglądu w `docs/vision.md`.

## Wersja Next.js

Ta wersja Next.js ma zmiany łamiące: API, konwencje i struktura plików mogą się różnić od tego, co znasz.
Przed pisaniem kodu przeczytaj odpowiedni przewodnik w `node_modules/next/dist/docs/` (w kontenerze `store`,
`make -C apps/store shell`) i zwracaj uwagę na ostrzeżenia o wycofywanych funkcjach.
`next dev` nie generuje `AGENTS.md`, bo `next.config.ts` ma `agentRules: false`. Nie usuwaj tej opcji.
`next dev` nie zapisuje cache Turbopacka na dysku (`experimental.turbopackFileSystemCacheForDev: false`). `.next` leży
w zamontowanym katalogu źródeł, więc przeżywa kontener, a serwer uruchomiony na cache zapisanym dla innych źródeł
(nowy stos po zmianie gałęzi) wysyła w pętli komunikat HMR `restart`. Nie usuwaj
tej opcji.
Poprawki zależności leżą w `patches/` (patch-package, `postinstall` w `npm ci`; npm nie ma własnego mechanizmu). Łatka
jest przypięta do wersji pakietu: podbicie Next.js wymaga nowej łatki albo jej usunięcia, gdy poprawka weszła upstream.
`next+16.5.0.patch` pomija `JSON.stringify` całego wpisu przy każdym zapisie ISR, gdy cache ma własny handler (rozmiar
i tak nie jest wtedy sprawdzany; ok. 10% CPU sklepu pod obciążeniem). Po zmianie łatki: `npm ci` w kontenerze.

## Cache stron (decyzja)

Docelowy cache stron to wariant B: HTML wyłącznie w Varnishu, RSC renderowane przy każdym żądaniu, bez cache stron
w sklepie (`docs/adr/storefront-framework.md`, `docs/features/frontend-cache/spec.md`). Wdrożenie jest osobnym
zadaniem; do niego działa ISR w Redisie cache opisany niżej: utrzymuj go i poprawiaj, ale nie rozbudowuj.
Bez wyraźnej zgody właściciela nie wprowadzaj:
- ISR w Redisie ani innego wspólnego cache stron;
- Cache Components (`use cache`, `cacheComponents`);
- drugiej warstwy cache stron obok Varnisha;
- własnego handlera cache (`cacheHandler`, `cacheHandlers`) ani biblioteki cache dla Next;
- nowej łatki Next.js.

Nie zaczynaj też bez tej zgody benchmarku ani researchu takich wariantów. Istniejące `cache-handler.mjs`
i `next+16.5.0.patch` znikają z wdrożeniem B.

## Nagłówki bezpieczeństwa

- `next.config.ts` (`headers()`, źródło `/:path*`, czyli każda trasa, także handlery API sklepu i `/_next/`) dodaje
  do każdej odpowiedzi: `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`,
  `X-Frame-Options: DENY`, `Permissions-Policy: camera=(), microphone=(), geolocation=()` i `Content-Security-Policy:
  frame-ancestors 'none'; object-src 'none'; base-uri 'self'`. CSP nie ma `script-src` (ani `default-src`): CSP z nonce
  wymusza renderowanie dynamiczne, co wyłączyłoby ISR stron produktów. Nie dodawaj dyrektywy skryptów ani nonce.
  Nagłówki nie zmieniają `Cache-Control` ani tagów cache. HSTS ustawia ingress (middleware Traefika przy `ingress.tls`),
  nie sklep. Test: `tests/security-headers.test.ts`.

## Komendy

Uruchamiaj z katalogu głównego przez `make -C apps/store <cel>`:
- `check` – ESLint, `tsc --noEmit` (po `next typegen`, który generuje typy tras do `.next/types`) i `audit`
- `audit` – `npm audit --omit=dev --audit-level=high`: podatność wagi high lub critical w pakiecie produkcyjnym
  kończy cel błędem, błąd narzędzia i brak sieci też; bez wyjątków, podatny pakiet się aktualizuje
- `test` – wszystkie testy (Vitest), także integracyjne na usługach stosu
- `test-unit` – tylko testy jednostkowe, bez usług
- `shell` – powłoka w kontenerze `store`
- `check-dynamic-routes` – na buildzie produkcyjnym (`STORE_MODE=production make up`) czyta w kontenerze `store`
  `.next/prerender-manifest.json` (`scripts/check-dynamic-routes.mjs`) i kończy się kodem skryptu 1, gdy `/robots.txt`,
  `/sitemap.xml` albo trasa `/sitemaps/…` jest prerenderowana, a kodem 2, gdy `STORE_MODE` kontenera nie jest `production`
  (manifest po wcześniejszym buildzie zostaje na bind moucie także w trybie `dev`) albo manifestu brak lub jest
  nieczytelny; `make` pokazuje kod skryptu w wierszu `Error N` (sam kończy się kodem 2 przy każdym błędzie przepisu). CI
  uruchamia go w jobie `e2e` po starcie stosu.
- `check-isr-memory-cache` – na buildzie produkcyjnym z danymi (`make seed`) odwiedza strony produktów i unikalne
  nieistniejące slugi, aż wpisy przepełnią `maxmemory` Redisa cache (`scripts/check-isr-memory-cache.mjs`, kilka minut);
  kod 1, gdy w `.next/server` albo `.next/cache` zmienił się choć jeden plik, żaden stary wpis nie został wypchnięty
  albo Redis cache nie ma `maxmemory`, `allkeys-lru` lub zapisuje na dysk, kod 2, gdy nie da się tego sprawdzić (tryb
  inny niż `production`, brak Redisa cache, API albo nieoczekiwany status strony). Nie biegnie
  w standardowym CI: `make store-checks` (`store-checks.yml`) przed wdrożeniem i na żądanie.

Klienta API generuje `make api-client` z katalogu głównego.

## Obraz produkcyjny

- `apps/store/Dockerfile` ma etapy `node` (wspólna baza), `build`, `prod` i `dev`; `dev` jest ostatni, bo compose buduje
  sklep bez `target`. `docker build --target prod apps/store` działa bez stosu i bez sekretów.
- `build` uruchamia `next build` z `STORE_STANDALONE=1` (mapy źródeł: patrz „Sentry”, w obrazie nie zostaje żaden `.map`). Tylko ta zmienna włącza w `next.config.ts` `output:
  "standalone"`; lokalny `STORE_MODE=production` (`next build` i `next start` w compose) buduje jak dotąd, bez standalone.
  Nie ustawiaj `STORE_STANDALONE` nigdzie poza Dockerfile.
- `prod` zawiera tylko serwer standalone (prześledzone zależności, `.next/static`, `public`), działa jako użytkownik
  `node` i startuje `node server.js` (`HOSTNAME=0.0.0.0`, `PORT=3000`). Konfigurację (`API_CATALOG_URL`,
  `API_INTERNAL_URL`, `STORE_URL`, `REDIS_URL`, `KEYCLOAK_*`, sekrety) czyta ze zmiennych środowiska przy starcie, nic
  nie jest wbudowane w obraz.
- Sklep nie kompresuje odpowiedzi (`compress: false`): robi to Cloudflare (`docs/adr/k3s-argo-cd.md`). Bez Cloudflare
  przed sklepem kompresję trzeba włączyć z powrotem po stronie serwera.
- Build nie woła API. Strony prerenderowane w buildzie bez menu i komunikat o drzewie kategorii w logu buildu: skill
  `store-caching`.

## Struktura

- Trasy są w `app/`, a komponenty, BFF i ładowanie danych obszaru w `src/<obszar>/` (`account`, `auth`, `cart`,
  `catalog`, `checkout`, `home`, `observability`, `seo`).
- `src/api/` – `client.ts` (jedyne miejsce rozmowy z API i jedyne miejsce wywołań `/auth/session`, `/api/cart/*`,
  `/api/checkout`, `/api/checkout/payment`, `/api/account/orders*`, `/api/account/billing-details`, `/api/orders/*`, `/api/site` i `/api/menu` z przeglądarki) i wygenerowany
  `schema.d.ts` (nie edytuj ręcznie).
- `src/home/` – strona główna w stanie domyślnym listingu (patrz „Strona główna `/`”): `HomeIntro` (`Hero`
  i `DepartmentTiles`), `home-content.ts` (tekst hero i przypisanie zdjęć do działów po slugu kategorii głównej),
  `departments.ts`, `home-images.ts`, `marketing-images.ts` (lista zdjęć marketingowych: jedyne miejsce ich rozmiarów),
  `images.generated.ts` i `images/*.webp` (wynik skryptu, commitowany; nie edytuj ręcznie).
- `src/site.ts` – `STORE_NAME`, jedyne miejsce nazwy sklepu: znak słowny w `SiteHeader`, `title` i `description`
  w `app/layout.tsx`, tytuły i opisy w `page-metadata.ts` i `product-metadata.ts` oraz JSON-LD strony głównej. Nie wpisuj
  nazwy w komponentach ani w metadanych.
- `src/components/ui/` – komponenty shadcn/ui.
- `src/styles/tokens.css` – jedyne miejsce tokenów wyglądu; `src/styles/fonts.ts` (`next/font/local`) i
  `src/styles/fonts/` – pliki WOFF2 fontu Outfit (`latin`, `latin-ext`); `THIRD_PARTY_NOTICES.md` – licencja OFL
  fontu i lista plików (przy przeniesieniu plików z vercel/shop także pełny tekst MIT).

## Dane i API

- Dane wyłącznie z API przez wygenerowanego klienta (`src/api/client.ts`). ESLint blokuje globalny `fetch`
  poza tym plikiem.
- Żadnej logiki biznesowej: ceny, sumy, dostępność i filtrowanie liczy API, sklep je wyświetla.
- `ProductTile` pokazuje etykietę według `level` z API („Dostępny”, „Ostatnie sztuki”, „Niedostępny”), bez liczenia na
  froncie (API nie zwraca liczby sztuk); liczba wariantów, ich kolejność i etykiety pochodzą tylko z oferty.
- Sklep woła API tylko z serwera, pod jednym z dwóch adresów w sieci compose:
  - `API_CATALOG_URL` (`http://varnish`): odczyty katalogu `loadCatalog` (lista, oferty) i `loadCategoryTree` (drzewo kategorii), `loadCategoryRedirect` (przekierowanie starego adresu kategorii) oraz `loadProduct` (szczegóły i oferta
    strony produktu) idą przez Varnish,
    który trzyma je według `Cache-Control` API; brak zmiennej to błąd, bez obejścia na adres bezpośredni; te odczyty mają
    limit czasu `CATALOG_READ_TIMEOUT_MS` klienta API (bez mapy strony; `docs/features/overload-protection/spec.md`, R3);
  - `API_INTERNAL_URL` (`http://api`): koszyk, kasa, scalanie koszyka i odczyt klienta (`/api/v1/me`) idą do API
    bezpośrednio (klient z `getAuthDeps()`), nigdy przez Varnish.
- Odczyty dostają tagi cache Next.js wyłącznie przez opcję `tags` klienta API (`createApiClient`); mechanizm: skill
  `store-caching`.
- Nazwy tagów cache Next.js powstają wyłącznie w `src/catalog/isr-tags.ts` (typ `NextCacheTag`, jedyny przyjmowany
  przez `tags`; test typów w `src/api/client.test.ts`); to nazwy z API bez zmian, także z identyfikatorem i slugiem.
  Rewalidacja idzie wyłącznie przez `revalidateSharedCache` (`cache-handler.mjs`): `revalidateTag`, `revalidatePath`
  i `updateTag` z `next/cache` blokuje ESLint, bo Next trzyma każdy tag rewalidowany nimi w pamięci do restartu
  procesu, więc lista tagów z identyfikatorem rosłaby bez granicy. Rzutowania `as NextCacheTag` poza modułem typ
  nie zablokuje: nie używaj go.
- Domyślnie Server Components. Client Component tylko tam, gdzie potrzebna jest interakcja.
- Jedno wejście to jedno żądanie na endpoint: `generateMetadata` i strona czytają dane przez loadery owinięte
  w `React.cache`. Loadery, klucze cache i test liczby żądań: skill `store-caching`.
- HTML katalogu nie zależy od sesji. To, co zależy od zalogowania, ładuje Client Component w przeglądarce: nagłówek
  jednym żądaniem `/api/cart/summary` (liczba sztuk i sesja konta; po jego błędzie innym niż 401 albo
  odpowiedzi bez `session` konto osobno z `/auth/session`, żeby awaria koszyka albo odczytu konta nie zabierała
  logowania ani licznika), kasa przez `/auth/session`. Nowa rzecz nagłówka
  zależna od sesji dochodzi do tej odpowiedzi, nie do osobnego żądania na każdej stronie.

## Listing `/`, `/c/[...path]` i `/szukaj`

- Wszystkie trzy są Server Components ze wspólnym widokiem `CatalogListing`. HTML wszystkich trzech jest w cache ISR:
  `proxy.ts` przepisuje adres na wewnętrzną trasę ISR `app/listing-cache/[query]/...` (`src/catalog/listing-cache.ts`), której
  segment niesie wszystkie parametry adresu, więc wpis w Redisie cache ma klucz z adresu i każdego filtra, sortowania,
  strony i frazy. Adres z parametrem, którego strona nie czyta (`utm_*`, `gclid`, `q` na `/` i `/c/`), renderuje się przy
  żądaniu bez cache: nowy parametr listingu dopisz do `LIST_PARAMS` albo `SEARCH_PARAMS`. Przekierowanie nigdy nie trafia do wpisu, bo renderowane
  dla wpisu ISR ma w Next.js podwójny `Location` (vercel/next.js#95913): `/?category=<id>` renderuje się przy żądaniu,
  a `/c/...` idzie do cache tylko dla ścieżki z bieżącego drzewa (`isCurrentCategoryAddress`; stary i nieznany adres
  przy żądaniu), a trasa cache kategorii rzuca błąd zamiast przekierować. Nie zmieniaj tego, dopóki E2E przekierowań
  (`catalog.spec.ts`, `catalog-admin.spec.ts`) nie przejdą w `STORE_MODE=production` z przekierowaniem w cache. Świeżość daje tylko czas (`revalidate = 4`, wpis ma najwyżej 6 s, W16), bez tagów produktów; nie
  dodawaj stronom listingu `revalidateTag` ani dłuższego `revalidate`. Trasa ma `force-static`: `cookies()`
  i `headers()` są w niej puste, więc nic zależnego od klienta nie trafia do wpisu. Nowa trasa listingu potrzebuje
  wpisu w `listingCachePath`, w matcherze `proxy.ts` i trasy pod `app/listing-cache/` (test
  `app/listing-cache/listing-cache.test.tsx`).
- Odczyty listy i ofert (`loadCatalog`) mają `cache: "no-store"` (bez `next.revalidate` i tagów), więc nie trafiają
  do data cache Next; pod renderem listę cache'uje Varnish.
- Kolejność kategorii w drzewie (a więc w menu, stopce i kafelkach działów) daje API: pozycja rodzeństwa ustawiona
  w panelu, potem nazwa `pl_PL`, potem id. Sklep jej nie zmienia ani nie sortuje.
- Ścieżki kategorii, przekierowania starych adresów, widok listingu i SEO `/c/`: `docs/features/search/spec.md`,
  `docs/features/catalog-unknown-category/spec.md`, `docs/features/admin-features/spec.md`
  i `docs/features/catalog-page-metadata/spec.md`.
- Wszystkie adresy strony (paginacja, linki kategorii, chipy) buduje `listingHref(basePath, state, patch)` z adresu
  listingu bez parametrów (`basePath`) i jego parametrów (`state`).
- Linki i formularze nagłówka, listingu, strony głównej i stopki (`Link`, `Form` z `next/form`) mają `prefetch={false}`:
  automatyczny prefetch na buildzie produkcyjnym pyta serwer o render każdego widocznego celu, więc jedno wejście na
  listing dawało kilkanaście dodatkowych renderów. Nowy link na tych stronach dostaje `prefetch={false}`.

## Strona główna `/`

- Hero, kafelki działów i stan domyślny listingu: `docs/features/visual-design/spec.md`.
- Priorytet ładowania ma tylko zdjęcie hero, kafelki produktów w tym stanie nie mają `priority`. Siatka produktów ma
  `data-testid="product-grid"`: testy E2E (`gridTiles` w `e2e/support/listing.ts`) znajdują kafelki po nim, nie po
  poziomie nagłówka.

## Wyszukiwanie `/szukaj` i parametry URL

- Parametry URL, wyszukiwanie, panel filtrów, aktywne filtry i ich SEO: `docs/features/search/spec.md`
  i `docs/features/catalog-page-metadata/spec.md`.
- Jedyne, co front liczy, to złote na grosze: napis z samych cyfr dostaje `00` (`100` →
  `10000`), każda inna wartość idzie bez zmian, więc API odpowiada 400. Liczby, zakresy cen, liczby przy wartościach
  i dostępność pochodzą z `facets` API; podpowiedź zakresu ceny to kwoty z API sformatowane `formatPrice`.

## Nagłówek i mega menu

- Wyszukiwarka, mega menu i układ nagłówka: `docs/features/visual-design/spec.md`, `docs/features/search/spec.md`
  i komentarze w `app/@search/`, `app/layout.tsx` i `src/catalog/SearchBox.tsx` (slot `@search`).
- Układ (CSS grid, jedno `SiteHeader` bez zdublowanego formularza): kolejność elementów w dokumencie jest kolejnością
  wizualną na każdej szerokości (WCAG 2.4.3), więc tabulator idzie tak samo w każdej przeglądarce, bez żadnej
  właściwości CSS zmieniającej kolejność fokusu, bez `order` i bez obszarów siatki przestawiających elementy względem
  dokumentu (nie dodawaj ich).
- Zmieniając układ sprawdź wymiary na 1024 px po zalogowaniu (zapas paska działów to kilkanaście pikseli przy siedmiu
  działach demo). Brak poziomego przewijania przy 375 px sprawdza `e2e/tests/site-header.spec.ts`; kolejność
  w dokumencie względem położenia, sekwencję tabulatora, jeden wiersz i wysokość poniżej 100 px na 1024–1920 px (gość
  i `jan`) oraz kompaktową wyszukiwarkę `e2e/tests/visual-foundation.spec.ts` (pomocnik `e2e/support/focus-order.ts`).
- Do `MegaMenu` i innych Client Componentów layoutu trafiają tylko działy (`menuDepartments`), nigdy drzewo: props
  Client Componentu idą do HTML i RSC każdej strony. Poziomy 2 i 3 menu czyta przeglądarka z `GET /api/menu`.
- Trasa, która czyta z data cache Next, ma `revalidate = 0`, nie `dynamic = "force-dynamic"`: ten ustawia
  `fetchCache = "force-no-store"` i odczyt szedłby do API przy każdym żądaniu.
- Błąd odczytu drzewa w layoucie: `console.error` na serwerze, nagłówek bez menu, strona renderuje się dalej (koszyk
  działa).
- Tag `catalog` odczytu drzewa, menu na stronie produktu (ISR) i na stronach prerenderowanych w buildzie: skill
  `store-caching`.

## Stopka

- Wygląd i treść stopki: `docs/features/visual-design/spec.md`.
- `SiteFooter` (Server Component w `app/layout.tsx`, `<footer>`) dostaje to samo drzewo co nagłówek (`loadMenuCategories`,
  jeden odczyt na żądanie, bez własnego żądania; testuje to `app/page.requests.test.tsx`). Znak „Worf” prowadzi do `/`,
  a nazwa sklepu pochodzi ze `STORE_NAME`. Nawigacja stopki to `nav` „Linki w stopce”: nazwa nie zawiera „Działy”, bo
  e2e szuka nawigacji „Działy” po części nazwy. Bez linków do stron, których nie ma.

## Strona produktu `/p/[slug]`

- ISR, dane, tagi i obsługa błędów strony: `docs/features/product-page/spec.md` („Strona `/p/[slug]`”). HTML nie
  zależy od sesji. Wzorce odczytu, tagi i pułapki cache: skill `store-caching`; wczytaj przed zmianą odczytów,
  tagów albo błędów strony produktu.
- Cache ISR (strony, także 404, i cache `fetch`) jest wspólny dla replik w Redisie cache (`REDIS_CACHE_URL`,
  `cache-handler.mjs`), bez cache w pamięci procesu (`cacheMaxMemorySize: 0`) i bez zapisu na dysk
  (`experimental.isrFlushToDisk: false`); cache w jednym procesie nie dostałby rewalidacji wysłanej do innej repliki.
  Wpisy cache nigdy nie trafiają do Redisa sesji i limiterów (`REDIS_URL`, `noeviction`). Sklep działa, gdy Redis cache
  nie odpowiada (każdy błąd odczytu to `MISS`, limit wywołania 200 ms także przy Redisie zawieszonym); zmiana handlera albo jego klienta wymaga testu
  tej ścieżki. `maxmemory` zmieniasz w compose i w chartcie razem (test charta). Działanie, rozmiary wpisów i ryzyka:
  `docs/features/product-page/spec.md`, „Cache ISR”. Pilnują tego `tests/isr-cache.test.ts`,
  `tests/cache-handler*.test.ts` i `check-isr-memory-cache` (opcja `isrFlushToDisk` jest eksperymentalna: jej zmianę
  przy podbiciu Next wykrywa test w CI).
- Tagi cache Next strony to tagi z `src/catalog/isr-tags.ts` dla nazw, które API wystawia w `xkey`.
- 404 szczegółów → `notFound()` (strona 404 z `noindex`; `generateMetadata` zwraca wtedy `{}`). Każdy inny błąd
  szczegółów albo oferty (status, sieć, nieoczekiwana treść, brak oferty produktu) to wyjątek, czyli `app/error.tsx`,
  którego ISR nie cache'uje; strona bez ceny nigdy nie powstaje.
- Widok, wybór wariantu (reguły w czystych funkcjach `variant-choice.ts`, z testami), metadane i JSON-LD:
  `docs/features/product-page/spec.md`, `docs/features/variants/spec.md` i `docs/features/promotions/spec.md`.
- Wartości pochodzą z oferty, front niczego nie liczy. Cena to zawsze cena skuteczna z API (bez przekreślonej ceny
  katalogowej). `PromotionNotice` pokazuje oznaczenie „Promocja” zawsze razem z linią „Najniższa cena z 30 dni przed
  obniżką: X zł” (Omnibus, `lowestPriorGross` przez `formatPrice`); `lowestPriorGross = null` albo brak promocji to
  żadne z dwóch.
- Galeria (`ProductGallery`, Client Component renderowany też na serwerze, z `usePhotoStrip` w `use-photo-strip.ts`; pełny
  opis i testy: `docs/features/product-page/spec.md`, „Galeria i powiększenie”). HTML z serwera działa bez JavaScriptu
  i jest taki sam przed hydratacją i po niej. Kolejność w dokumencie jest kolejnością wizualną (bez właściwości CSS
  zmieniających kolejność fokusu i bez `order`; nie dodawaj ich), dlatego lista miniatur (`Thumbnails`) jest w HTML dwa
  razy. Testy Vitest w jsdom (bez CSS) widzą więc dwie listy; kolejność w dokumencie względem położenia i sekwencję Tab
  sprawdza `e2e/tests/product-gallery.spec.ts` (`e2e/support/focus-order.ts`).
  Rozmiary obrazów pochodzą tylko z API
  (`buildImageProps`, `buildZoomImageProps`, `smallestVariant` w `image-props.ts`); `STAGE_SIZES_SEVERAL` i `STAGE_SIZES_ONE` opisują tylko
  szerokość sceny galerii w układzie strony (z kolumną miniatur i bez niej). Test E2E dotyku używa `Input.dispatchTouchEvent`: `Input.synthesizeScrollGesture`
  z `gestureSourceType: "touch"` niczego nie przewija w tym Chromium.
- Wariant ze szczegółów jest możliwy do kupienia tylko, gdy oferta ma go (po `variantId`) z `purchasable = true`; cena,
  poziom i `purchasable` pochodzą z oferty, front tylko dopasowuje wybrane wartości do wariantu. Wariant możliwy do
  kupienia, jeśli jest jedyny (także spośród wielu), jest wybrany od pierwszego renderu (stan początkowy zależy tylko od
  danych, więc HTML ISR jest taki sam dla każdego). Wariantu nie ma w URL.
- `serializeJsonLd` zamienia każdy `<` na ucieczkę Unicode, więc tekst produktu nie zamknie elementu `script`.

## Mapa strony i `robots.txt`

- Trasy i działanie mapy strony oraz reguły `robots.txt` (także dlaczego `app/robots.ts` jest dynamiczny):
  `docs/features/seo/spec.md`.
- Mapę strony generuje API do bucketu, a serwuje Varnish; sklep jej nie buduje. Trasy mapy w sklepie tylko podają
  plik z Varnisha (`API_CATALOG_URL`) tam, gdzie nie ma ingressu (compose, E2E): bez data cache Next.js
  (`force-dynamic`, `cache: "no-store"`), brak pliku to 404, a błąd Varnisha 503, nigdy pusta mapa.
- `robots.txt` nie blokuje stron z `noindex, follow`, żeby robot widział ich dyrektywę. Reguły są takie same w każdym
  środowisku.
- Nowa trasa mapy albo `robots.txt` musi być dynamiczna; build produkcyjny pilnuje tego `check-dynamic-routes`
  (patrz „Komendy”).

## Rewalidacja (`POST /api/revalidate`)

- Woła ją tylko worker API (`StorefrontCache`) po purge Varnisha: po zmianie ceny albo poziomu dostępności z tagiem
  `product-<id>`, po edycji, publikacji albo wycofaniu produktu z tagami `product-<id>` i `product-slug-<slug>`,
  w `storefront:cache:purge-all` (koniec `make seed`) z tagiem `catalog`. Przeglądarka jej nie woła.
- Uwierzytelnienie, treść, odpowiedzi i zamiana tagów treści na tagi cache Next: `docs/features/product-page/spec.md`,
  „Rewalidacja”. `STORE_REVALIDATE_SECRET` pochodzi z `.env.local` i jest porównywany w stałym czasie, bez zdradzania
  długości (sposób porównania i rewalidacja w cache wspólnym: skill `store-caching`).
- Odpowiedź 2xx tylko po potwierdzeniu rewalidacji przez cache wspólny; bez potwierdzenia 503, żeby API ponowiło
  wiadomość. Nie wracaj do `revalidateTag` z `next/cache` w tej trasie: Next wykonuje go po odpowiedzi.
- Wszystkie odpowiedzi `private, no-store`. Sekret nie trafia do logów.

## Koszyk

- Przeglądarka rozmawia z koszykiem wyłącznie przez BFF (`/api/cart`, `/api/cart/summary`, `/api/cart/items`,
  `/api/cart/items/[variantId]`); API woła serwer sklepu. Szkielet route handlerów (`withCartDeps`, `runCartCommand`),
  dublery testowe i kolejka zapisów: skill `store-bff`; wczytaj przed zmianą koszyka, kasy, logowania albo konta.
- Koszyk wybiera sesja: zalogowany klient ma koszyk `/api/v1/me/cart` z tokenem z `freshAccessToken`, gość koszyk
  z ciasteczka `store_cart`. Ciasteczko zawiera id koszyka gościa podpisane (HMAC, `STORE_SESSION_SECRET`), nie
  szyfrowane; `HttpOnly`, `SameSite=Lax`, 30 dni odnawiane przy udanym zapisie. Niepoprawny podpis lub wartość spoza
  UUID jest usuwana jak brak ciasteczka (także przy sesji, wtedy bez scalania).
- Scalanie koszyka gościa, komunikat o obcięciu scalenia, podgląd kodu rabatowego i widoki koszyka:
  `docs/features/cart/spec.md`, `docs/features/visual-design/spec.md`, `docs/features/variants/spec.md`
  i `docs/features/discount-codes/spec.md`.
- Żądania zmieniające (`POST`, `PATCH`, `DELETE`) wymagają `Origin` równego `STORE_URL`, a `POST` i `PATCH` także
  `Content-Type: application/json`; inaczej 403 bez wywołania API.
- `variantId` spoza UUID w `/api/cart/items/[variantId]` (PATCH i DELETE) dostaje 404 „Tej pozycji nie ma w koszyku.”
  bez wywołania API i bez ruszania ciasteczek (API też odpowiedziałoby 404, który wyglądałby jak zniknięty koszyk).
- 404 w koszyku gościa może znaczyć „koszyk zniknął”, „brak pozycji” albo „brak wariantu”. BFF nie zgaduje po tekście
  `detail`.
- Zapisy koszyka z przeglądarki (`addCartItem`, `changeCartItemQuantity`, `removeCartItem` w `src/api/client.ts`) idą
  jeden po drugim we wszystkich kartach (kolejka karty i blokada Web Locks API: skill `store-bff`); funkcje zapisu
  nigdy nie odrzucają obietnicy. Bez `navigator.locks` (kontekst bez HTTPS poza
  `localhost`) działa sama kolejka karty i ta gwarancja obejmuje tylko jedną kartę. Odczyty nie czekają ani w kolejce,
  ani na blokadę.
- Licznik koszyka bierze `itemCount` z odpowiedzi po każdej zmianie. Front niczego nie liczy: kwoty, sumy i stany
  linii pochodzą z ostatniej odpowiedzi API, a odrzucona zmiana zostawia ostatni widok.
- Odpowiedzi: 200 z danymi API, 404/409/422 z `{ detail }` API, 401 (sesja się skończyła: usunięta z Redisa i
  ciasteczka), 403, 503 (chwilowy błąd API, Redisa lub Keycloaka; sesja zostaje). Wszystkie z `private, no-store`.

## Kasa

- Kasa, płatność zamówienia, kod rabatowy w kasie i strona potwierdzenia (odpowiedzi, komunikaty, klucz idempotencji):
  `docs/features/checkout/spec.md`, `docs/features/payment/spec.md` i `docs/features/discount-codes/spec.md`.
- `POST /api/checkout` składa zamówienie całego koszyka i rozpoczyna jego płatność. Te same zabezpieczenia
  co zapisy koszyka (`Origin` równy `STORE_URL` i `Content-Type: application/json`, inaczej 403 bez API). Nagłówek
  `Idempotency-Key` wybiera przeglądarka; jego brak albo treść, która nie jest obiektem JSON, daje 422
  „Nieprawidłowe dane.” bez API. BFF przekazuje klucz do API bez zmian, także do rozpoczęcia płatności. Przeglądarka
  woła BFF przez `placeOrder` w `src/api/client.ts`, która nigdy nie odrzuca obietnicy (wyniki: skill `store-bff`).
- Adres klienta: BFF kasy, płatności i koszyka owijają klienta API w `forwardingClientIp` (`src/checkout/client-ip.ts`),
  który do każdego wywołania API kopiuje nagłówek nazwany w `CLIENT_IP_HEADER` z żądania przeglądarki (w `prod`
  `CF-Connecting-IP` od Cloudflare). Wartość idzie bez zmian: API bierze ją tylko jako jeden poprawny adres IP
  (`docs/features/hardening/spec.md`, D2).
- Do API trafiają tylko pola kontraktu (`pickFields` w `src/checkout/api.ts`: gość `email`, `fullName`, `phone`,
  `street`, `postalCode`, `city`, `expectedTotalGross`, `deliveryMethodId`, `expectedLines`, `discountCode`,
  `billingDetails`, klient bez `email`), z wartościami, jakie przysłała przeglądarka: sprawdza je API. `cartId` pochodzi wyłącznie z ciasteczka;
  ceny i inne pola przeglądarki są pomijane. Pozycje i ilości (`expectedLines`, linie podsumowania pokazanego w kasie)
  API tylko porównuje z koszykiem; zamówienie powstaje z koszyka (`docs/features/checkout/spec.md`, P2a).
- Pole `buyer` (kupujący pokazany w kasie: `"guest"` z `src/checkout/buyer.ts` przy polu e-mail albo znacznik z
  `/auth/session`, z którego pochodzi pokazany adres konta) BFF sprawdza przed listą dostawców, scaleniem koszyka
  i API (`checkBuyer` w `src/checkout/bff.ts`) i nigdy nie przekazuje do API: konto zamówienia wynika wyłącznie z sesji.
  Brak albo nie-tekst: 422. Bez sesji kasa konta dostaje 401, nigdy zamówienie gościa. Przy sesji BFF zostawia
  odświeżanie tokenu bez zmian (`freshAccessToken`), potem czyta `sub` tej samej sesji i porównuje znacznik w stałym
  czasie (`isBuyerOf` w `src/auth/buyer.ts`); inny kupujący to własny 409 `checkout-buyer-changed`
  (`CHECKOUT_BUYER_CHANGED_TYPE`, poza mapą typów API w `src/checkout/problems.ts`). Tabela przypadków:
  `docs/features/checkout/spec.md`, „BFF”.
- Sukces (201 albo 200 przy powtórzeniu z tym samym kluczem): ciasteczko `store_order_confirmation` z `{orderId,
  number, email, totalGross, currency, accessToken}` z `OrderView` (gość ma `accessToken`, klient `null`; JSON
  w base64url, podpisany jak `store_cart`, `HttpOnly`, `SameSite=Lax`, `Path=/`, `Max-Age` 1 godzina; stare ciasteczko
  bez `orderId` jest niepoprawne). Potem BFF rozpoczyna płatność tym samym `Idempotency-Key` i odpowiada
  `{ number, redirectUrl }`. Każdy błąd rozpoczęcia płatności (przypadki: skill `store-bff`) daje
  `redirectUrl: null` i wpis w logu bez tokenu: zamówienie stoi, a klient płaci ze strony potwierdzenia. `POST /auth/logout` usuwa to ciasteczko razem z sesją (zawiera e-mail zamówienia
  i token dostępu).
- Wszystkie odpowiedzi z `private, no-store`.
- `Idempotency-Key` (`crypto.randomUUID`, więc kasa wymaga bezpiecznego kontekstu: HTTPS albo `localhost`) to klucz
  jednej logicznej próby. Formularz ma `noValidate`: dane sprawdza API, a komunikaty 422 (`violations`) są przy polach, także komunikat o dostawcy przy
  grupie.
- Przyczynę 409 wyznacza wyłącznie `type` (`placeOrder` zwraca `reason` z `conflictReason`, mapa typów
  w `src/checkout/problems.ts` jest sprawdzana kompilatorem względem schematu), nigdy tekst `detail`. Żadne odrzucenie
  nie ponawia zamówienia samo. Po odrzuceniu fokus idzie na komunikat (`role="alert"`, `tabIndex={-1}`), a po 422
  z błędami pól na pierwsze błędne pole, zawsze, także gdy klient przeniósł go w trakcie żądania. Niepewną próbę
  (błąd sieci, 403, 5xx) kasa trzyma w `sessionStorage` karty (`src/checkout/pending-order.ts`: tylko klucz i dane
  formularza, bez tokenu), więc po przeładowaniu ponowienie wysyła to samo żądanie tym samym kluczem.
- `/checkout/confirmation` (`noindex, nofollow`, Server Component): czyta `store_order_confirmation` (`cookies()`
  i `readOrderConfirmation`, sekret z `readAuthConfig`). Bez ciasteczka, z niepoprawnym podpisem albo treścią:
  „Nie znaleźliśmy informacji o zamówieniu.” i link „Wróć do sklepu”. Inaczej czyta status płatności (`readPaymentStatus`:
  gość tokenem z ciasteczka, klient sesją) i listę dostawców, a do Client Componentu `PaymentConfirmation`
  przekazuje numer, e-mail, kwotę, status, dostawców i link strony statusu zamówienia; `orderId` i `accessToken`
  trafiają do przeglądarki wyłącznie w tym linku, a token gościa tylko we fragmencie adresu (`#`). Strona nie
  używa zegara przeglądarki do stanów; godzinę terminu formatuje `formatDeadlineTime` jawnie w `Europe/Warsaw`.

## Logowanie

- Tokeny OIDC nigdy nie trafiają do przeglądarki. Są tylko w sesji w Redisie, a ciasteczko zawiera wyłącznie
  id sesji podpisane kluczem `STORE_SESSION_SECRET`.
- Route handlery `/auth/*` są owinięte w `withAuthDeps`, które przy braku zależności odpowiada 503 z `no-store`
  (zależności i dublery testowe: skill `store-bff`).
- `GET /auth/session` zwraca obok `name` i `email` znacznik kupującego `buyer` (jak powstaje: skill `store-bff`).
  Znacznik niczego nie otwiera i służy tylko porównaniu w BFF kasy. Klucz znaczników jest inny niż klucz podpisów
  ciasteczek (`signValue` podpisuje samym sekretem): żaden znacznik nie jest podpisem żadnej wartości ciasteczka. Nie licz znaczników ani innych wartości
  pokazywanych przeglądarce samym `STORE_SESSION_SECRET` (poza podpisami ciasteczek z `signValue`). Odpowiedź nie zawiera `sub`, identyfikatora sesji ani
  tokenów; znacznika, `sub` ani tokenów nie zapisuj w logach.
- Nie loguj obiektów błędów openid-client (ich `cause` zawiera odpowiedzi z tokenami). Użyj `logFailure`.
- `returnTo` przechodzi zawsze przez `sanitizeReturnTo`.
- Limit `GET /auth/login` (`src/auth/login-rate-limit.ts`; licznik, klucz i okno: `docs/features/hardening/spec.md`,
  D4 i D5). Powyżej `STORE_LOGIN_RATE_LIMIT` (domyślnie 30 na klucz; dodatnia liczba całkowita,
  inna wartość to błąd konfiguracji, czyli 503; compose ustawia 100000, bo w stosie deweloperskim i E2E wszystkie
  żądania mają jeden adres; chart jej nie ustawia) trasa odpowiada 429 z `Retry-After` (sekundy do końca okna) i tekstem
  „Zbyt wiele prób logowania. Spróbuj ponownie za kilka minut.”, `private, no-store`, bez ciasteczka i bez zapisu
  w Redisie poza licznikiem. Błąd licznika (Redis niedostępny) daje to samo 503 co reszta trasy.
- Odpowiedzi `/auth/*` mają `Cache-Control: private, no-store`.

## Przełączniki wdrożenia (`GET /api/site`)

- Przełączniki (`demoNotice`, `customerAccounts`, `sentry`) i ich wartości domyślne: `app/api/site/route.ts`
  i `docs/features/deploy/spec.md`. Wartości ustawia chart (`environments/prod/values.yaml`). `sentry` to
  `{ dsn, environment, release }` Sentry dla przeglądarki z `SENTRY_DSN`, `SENTRY_ENVIRONMENT` i `SENTRY_RELEASE`
  (puste: `null`) albo `null` bez DSN; nigdy próbkowanie (patrz „Sentry”).
- Przełączniki czyta tylko przeglądarka: `SiteSwitchesProvider` w `app/layout.tsx` woła `loadSiteSwitches()`
  (`src/api/client.ts`) raz na stronę i rozdaje wynik przez `useSiteSwitches()`. Layout i strony nie czytają tych
  zmiennych na serwerze, więc HTML stron statycznych i ISR jest taki sam w każdym wdrożeniu. Nie czytaj ich w kodzie
  serwera stron.

## Sentry

Spec: `docs/features/sentry/spec.md`. Inicjalizacja, powody ustawień trace'ów, przebieg wysyłki map źródeł i testy
bez konta: skill `store-sentry`; wczytaj przed zmianą `src/observability/`, `instrumentation.ts`, konfiguracji Sentry
w `next.config.ts` albo etapu `build` w `Dockerfile`.

- Serwer: błędy żądań (renderowanie, route handlery, server actions) zgłasza wyłącznie `onRequestError`:
  jeden błąd to jedno zdarzenie. Obsłużone błędy BFF (odpowiedź 502 i `console.error`) nie są zdarzeniami, a logi
  konsoli nie trafiają do Sentry także jako breadcrumbs. SDK nie owija komponentów ani tras. `withSentryConfig` jest
  używany tylko do map źródeł (patrz „Mapy źródeł”) i tylko w budowaniu obrazu z wysyłką.
- Trace'y serwera: próbkowanie `SENTRY_TRACES_SAMPLE_RATE`, bez transakcji `GET /favicon.ico`, jedna transakcja na
  żądanie; `sentry-trace` i `baggage` dostają tylko wywołania do originów `API_INTERNAL_URL` i `API_CATALOG_URL`,
  nigdy Keycloak ani Redis. Serwer nie kontynuuje trace'ów z przychodzących żądań: nagłówki `sentry-trace`, `baggage`,
  `traceparent` i `tracestate` znikają z żądania, więc każde żądanie zaczyna nowy trace, a nagłówek z internetu nie
  wymusza śledzenia.
- Przeglądarka: tylko błędy, bez trace'ów (bez `browserTracingIntegration` i `tracesSampleRate`, więc żądania
  przeglądarki nie niosą `sentry-trace`), bez Replay, sesji i Feedback. Tylko `browser.ts` i `server.ts` importują SDK, a oba są importowane wyłącznie przez `import()`
  (`tests/sentry-lazy.test.ts`); inne moduły biorą z `@sentry/nextjs` tylko typy. CSP i nagłówki z `next.config.ts` są
  bez zmian: SDK jest w chunku z `/_next/`, a CSP nie ma `connect-src`.
- Filtr zdarzeń (`src/observability/filter.ts`, `filterEvent` i `filterBreadcrumb`) to jedna funkcja dla serwera
  i przeglądarki, wołana z `beforeSend`, `beforeSendTransaction` i `beforeBreadcrumb`. Teksty (komunikaty, wartości wyjątków, breadcrumbs, opisy spanów, tagi, wartości kontekstów) maskują te same
  wzorce co Alloy i filtr api (`SentryEventFilter`): e-mail (także `%40`), JWT, `Bearer`, hasło w adresie URL,
  klucz=wartość z sekretami, `Failing row contains (…)`, `Key (…)=(…)`, `DETAIL`/`STATEMENT`, `with params [...]`,
  adresy IP. Wzorce działają w czasie liniowym (adres e-mail zaczyna się tylko po znaku,
  którego w nim nie ma).
- Mapy źródeł (spec: P3, D10; test `tests/sentry-source-maps.test.ts`): błąd wysyłki przerywa build (`errorHandler`
  rzuca), telemetria wtyczki jest wyłączona (`telemetry: false`), a telemetrię CLI Sentry, przez które wtyczka wysyła,
  wyłącza `ENV SENTRY_CLI_NO_TELEMETRY=1` w etapie `build` Dockerfile. Z wyniku `withSentryConfig` bierze się tylko te
  trzy ustawienia (`productionBrowserSourceMaps`, `turbopack.debugIds`, `compiler.runAfterProductionCompile`):
  poza nimi dodaje m.in. meta tagi śladu w HTML (`experimental.clientTraceMetadata`), zewnętrzne pakiety, loadery i zmienne
  wbudowane w bundle, więc to nie wchodzi do sklepu (test porównuje wynik z wejściowym configiem). Budowanie bez Turbopacka z flagą
  kończy się błędem. Flaga bez `SENTRY_AUTH_TOKEN`, `SENTRY_ORG` albo `SENTRY_PROJECT` też. Bez flagi `next.config.ts` jest jak
  dotąd i nic nie idzie do Sentry. Token to sekret budowania `sentry_auth_token` (`RUN --mount=type=secret`, nigdy `ARG` ani `ENV`); po budowaniu
  `find .next -name '*.map' -delete` usuwa każdy `.map` (serwera, `standalone` i puste pliki wejściowe tras, które Next zapisuje zawsze), więc etap
  `prod` nigdy ich nie ma; test dymny (`infra/k8s/smoke/checks.py`) sprawdza, że sklep ich nie serwuje. Flagę ustawia tylko job
  `images` workflowu `deploy.yml` (`docs/features/sentry/spec.md`, D10).
- Nowy format danych klienta w logach albo wyjątkach wymaga wzorca w filtrze Sentry (`MASKS` w
  `src/observability/filter.ts`, w filtrze panelu `apps/admin/src/observability/filter.ts` i
  `SentryEventFilter::MASKS` w api) i w Alloy (`infra/k8s/argocd/apps/monitoring.yaml`,
  korpus `infra/k8s/tests/log-corpus`) w tym samym PR. Test filtra ma kopię wierszy korpusu `store.log`, `api.log`
  i `postgres.log` (kontener sklepu widzi tylko `apps/store`): zmiana korpusu zmienia też kopię.

## Konto: historia zamówień

- Widoki i odpowiedzi historii zamówień: `docs/features/order-management/spec.md`.
- `/konto/zamowienia` i `/konto/zamowienia/[orderId]` to Server Components tylko z metadanymi (`noindex`, tytuł)
  i Client Componentem, który ładuje dane w przeglądarce: HTML strony nie zależy od sesji i nie zawiera danych zamówień.
- BFF historii zamówień (`/api/account/orders*`, `withAuthDeps`) i zamówienia gościa (`/api/orders/*`) woła API przez
  `API_INTERNAL_URL` (nigdy Varnish), odpowiedź `private, no-store`. Trasy i przebieg: skill `store-bff`.
- Strona statusu zamówienia gościa `/zamowienie/[orderId]` ma token dostępu we fragmencie adresu, nigdy w ścieżce ani
  w zapytaniu: przeglądarka nie wysyła fragmentu do serwera, więc token nie trafia do logów, Cloudflare ani `Referer`.
  Przeglądarka wysyła go do BFF w nagłówku `Order-Access-Token` (wymagania: `docs/features/checkout/spec.md`, P11).
- Front niczego nie liczy i nie porównuje z zegarem przeglądarki.

## Wygląd

- Wybrany kierunek: „Granit” (opis i wymagania: `docs/features/visual-design/spec.md`, makieta wskazówką wdrożenia:
  `docs/features/visual-design/mockups/`). Jasne tło, grafit, jeden pomarańczowy akcent (przycisk główny, plakietka
  koszyka, podkreślenie działu; ciemniejszy odcień dla linków i pierścienia fokusu), ostre kształty (promień 4 px) bez
  cieni, kontrast WCAG 2.2 AA i widoczny fokus.
- Komponenty na shadcn/ui. Nowy komponent dodawaj CLI shadcn w kontenerze (`make -C apps/store shell`,
  potem `npx shadcn@latest add <komponent>`) i od razu dopasuj go do tokenów. CLI wpisuje w nowych plikach import
  `cn` z pakietu `cn` (i dopisuje go do `package.json`): popraw na `@/lib/utils` i cofnij zmianę w `package.json` i
  `package-lock.json`. Klasy `data-open:` i `dark:` z szablonów nie działają (Radix ustawia `data-state`, ciemnego
  motywu nie ma).
- Kolory, typografia, promienie i cienie wyłącznie z tokenów w `src/styles/tokens.css`. Żadnych kolorów
  „na sztywno”: bez wartości arbitralnych (`bg-[#…]`, `text-[rgb(…)]`), bez kolorów w `style` i bez klas spoza
  tokenów (`bg-black`, `text-red-500`). Domyślna paleta Tailwinda jest wyłączona, a ESLint to pilnuje.
- Paleta (`--palette-*`) i istniejące tokeny są ustalone w `docs/features/visual-design/spec.md` („Wybrany kierunek”):
  ich zmiana to zmiana specyfikacji. Zadanie może dopisać nowy token semantyczny wskazujący istniejącą paletę.
- Komponenty używają warstwy semantycznej (zmienne motywu shadcn/ui: `background`, `foreground`, `primary`,
  `muted`, `border` i pozostałe, oraz tokeny kierunku: `link`, `success` („Dostępny”), `warning` („Ostatnie sztuki”),
  `inverse*` (stopka), `hero-overlay`), nigdy palety bezpośrednio. Błędy pól i komunikaty używają `destructive` (to ten
  sam odcień co `warning`: paleta nie ma osobnego koloru błędu).
- Skala typografii to `text-*` z tokenów (`text-ui` = 15 px dla przycisków i pól), odstępy z siatki Tailwinda 4 px.
  Margines boczny strony to `px-gutter` (16 px, od `lg` 48 px), szerokość treści `max-w-content` (1440 px).
- Font: Outfit (SIL OFL), plik zmienny w dwóch podzbiorach (`latin`, `latin-ext` z polskimi znakami) z repozytorium przez
  `next/font/local` (`src/styles/fonts.ts`, zmienna `--font-outfit` w `--font-sans`). Bez żądań do hostów fontów,
  także w buildzie; `e2e/tests/visual-foundation.spec.ts` sprawdza, że przeglądarka pyta tylko o hosty stosu.
  Vitest podmienia `next/font/local` atrapą (`tests/stubs/next-font-local.ts`), bo to transformacja kompilatora.
- Koszyk, kasa, potwierdzenie i konto (`/konto/zamowienia`) mają wspólną ramę `ScreenMain` i `ScreenTitle`
  (`src/components/ScreenLayout.tsx`: margines `px-gutter`, szerokość `max-w-content`, wąska kolumna robocza `max-w-3xl`
  przy lewej krawędzi tytułu). Komunikaty `role="alert"` to `Alert`, pozycje list zamówień i podsumowania to `Card`,
  status zamówienia to `Badge`, etykiety pól to `Label`. Wybór płatności zostaje natywnym `<input type="radio">`
  (testy czytają `radio.checked` i `radio.labels`), stylowanym tokenami. Strona błędu (`app/error.tsx`) ma ramę 404.
- Focus: globalna reguła `:focus-visible` w `tokens.css` (3 px, `--ring`); komponenty jej nie wyłączają
  (bez `outline-none`). Na ciemnym tle (`data-surface="inverse"`, np. stopka) pierścień ma kolor `--ring-inverse`.

## Obrazy

- Zdjęcia wyłącznie z wariantów zwróconych przez API (`image.variants`), przez komponent `ProductPhoto` (powiększenie w galerii
  strony produktu: `<img>` z `buildZoomImageProps` z wariantów rozmiaru `zoom`).
  Sklep nie podpisuje adresów i nie dodaje rozmiarów. Nowy rozmiar dopisuje się do listy w API.
- `<Image>` z `next/image` bez loadera wariantów nie zadziała: globalny loader celowo rzuca błąd.
- Wyjątek: zdjęcia marketingowe strony głównej (hero i kafelki działów, nie produktów) to statyczne pliki WebP sklepu
  w `src/home/images/`, importowane statycznie (`src/home/images.generated.ts`, adresy `/_next/static/media/...`
  z hashem) i renderowane zwykłym `<picture>`/`<img srcset>`. Każdy `<img>` ma `srcset`, `sizes`, `width`, `height`; hero
  `fetchpriority="high"`, kafelki `loading="lazy"` i `decoding="async"`; kafelek ma `alt=""` (nazwa działu jest tekstem
  linku), hero `alt` z listy.
- Lista `src/home/marketing-images.ts` (czyste dane, bez importów plików) to jedyne miejsce ich rozmiarów: plik źródłowy
  z `apps/api/fixtures/images/`, kadr (proporcje i punkt), szerokości, budżet każdego pliku w KB i opcjonalna jakość
  WebP (domyślnie `WEBP_QUALITY` 75; hero ma niższą, bo jest bogaty w szczegóły i inaczej nie mieści się w budżecie).
  Budżety: hero 1600 ≤ 250 KB, hero 828 ≤ 120 KB, kafelek 768 ≤ 80 KB.
- `scripts/marketing-images.mjs` czyta listę (Node usuwa typy z `.ts`), a z niej generuje pliki i moduł. Uruchamia się
  w kontenerze `store`: `make -C apps/store shell`, potem `node scripts/marketing-images.mjs`. Źródła są pod
  `/fixtures/images` z montowania tylko do odczytu `./apps/api/fixtures/images:/fixtures/images:ro` usługi `store`
  (`infra/docker-compose.yml`, tylko środowisko deweloperskie: obraz produkcyjny ma commitowane pliki WebP). Używa
  `sharp`, który instaluje Next.js (bez zmiany
  `package.json`). Najpierw sprawdza i koduje wszystko w pamięci, dopiero potem zapisuje (kasuje też stare pliki `.webp`
  spoza listy). Kody wyjścia: 0 gotowe; 1 błędna lista albo wynik (szerokość ponad kadr, czyli powiększanie źródła;
  plik ponad budżet; brak budżetu szerokości; plik źródłowy, którego `sharp` nie czyta albo nie przekonwertuje);
  2 środowisko (brak `sharp`, katalogu źródeł lub pliku źródłowego). Komunikat z nazwą pliku i przyczyną idzie na stderr.
  Błąd walidacji albo kodowania niczego nie zapisuje, bo zdarza się przed zapisem; błąd I/O podczas zapisu (np. pełny
  dysk) może zostawić częściowy wynik, który cofa `git checkout`. Zmienne dla testów: `MARKETING_IMAGES_LIST`, `_SOURCE`, `_OUT`, `_SHARP`. Dodanie
  zdjęcia: wpis w liście, uruchomienie skryptu, commit listy, plików i `images.generated.ts`.
- Vitest: import `.webp` daje napis zamiast `StaticImageData`, więc `vitest.config.ts` ma wspólny mock plików obrazów
  (wtyczka `imageFiles`: adres `/_next/static/media/<plik>` i szerokość z nazwy) dla testów modułu i strony głównej.
  `src/home/images.generated.test.ts` pilnuje, że moduł wygenerowany odpowiada liście (nazwy plików, szerokości,
  wysokości) i że pliki mieszczą się w budżetach; testy skryptu w `tests/marketing-images.test.ts` (potrzebują
  montowania `/fixtures/images`).
- Przeglądarka z emulacją urządzenia mobilnego (`isMobile` w Playwright) pobiera przy `<picture>` także plik szerokiego
  ekranu (skaner ładowania ocenia `media` przy szerszym oknie); test E2E na 375 px używa więc wąskiego okna bez `isMobile`.

## Komponenty i układy z vercel/shop

- Z github.com/vercel/shop (licencja MIT, „Copyright (c) 2025 Vercel, Inc.”) wolno przenosić komponenty i układy.
- Każdy przeniesiony plik ma w nagłówku komentarz `// Adapted from vercel/shop (MIT): <ścieżka w repo źródłowym>`.
  Przy pierwszym przeniesionym pliku dopisz do `THIRD_PARTY_NOTICES.md` w tym katalogu wpis z pełnym tekstem licencji
  MIT i plikiem na liście przeniesionych.
- Przy przenoszeniu: dane tylko z naszego API przez wygenerowanego klienta, bez kodu, typów i zapytań Shopify;
  obrazy przez `ProductPhoto` zamiast `next/image` z CDN Shopify; kolory i odstępy przepisane na nasze tokeny.

## Testy

- Gwarancje koszyka i kasy (idempotencja, zgodność koszyka, kwoty i kupującego) testuje się w BFF i API; test strony
  sprawdza, co klient widzi i może zrobić, nie każdą kombinację stanów. Wzorce testów BFF (dublery, fałszywe zegary,
  `navigateTo`): skill `store-bff`.
- Vitest i Testing Library. `*.test.ts(x)` to testy jednostkowe bez usług, `*.integration.test.ts` działają
  na usługach stosu (Redis).
- Testy Sentry działają bez konta i bez ruchu do Sentry (pliki i sposób: skill `store-sentry`).
- Logika w komponentach (np. budowa `srcset`, mega menu, panel filtrów i sortowanie), `listing-query.ts`, BFF
  (`src/auth/`, `src/cart/`, `src/checkout/`) i strony mają testy; liczba żądań strony głównej i listingów jest
  w `app/page.requests.test.tsx`.
