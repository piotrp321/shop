---
name: store-caching
description: "Renderowanie i cache stron sklepu (Next.js): ISR strony produktu, data cache i tagi Next, rewalidacja `POST /api/revalidate`, Varnish przed API, `React.cache` i liczba żądań na wejście, menu z drzewa kategorii na stronach statycznych. Użyj przy zmianie odczytów katalogu, `isr-tags.ts`, `load-product.ts`, layoutu, tras dynamicznych, mapy strony i przy objawach „stara strona”, „strona bez menu”, „za dużo żądań do API”."
---

# Renderowanie i cache sklepu

Zasady (tagi tylko z `src/catalog/isr-tags.ts`, cache ISR tylko w Redisie cache, HTML listingów w krótkim ISR bez tagów produktów, trasy mapy dynamiczne,
kto woła rewalidację) są w `apps/store/CLAUDE.md`. Działanie cache ISR, tagi strony produktu i rewalidacja:
`docs/features/product-page/spec.md` („Strona `/p/[slug]`”, „Rewalidacja”, „Cache ISR”, P5) i
`docs/features/isr-tag-limit/spec.md`. Tu są wzorce i pułapki.

## Gdzie jest cache

- Listing, mapa strony i `robots.txt`: zasady ich cache są w `apps/store/CLAUDE.md` („Listing”, „Mapa strony
  i `robots.txt`”).
- Strona produktu `/p/[slug]`: ISR w Redisie cache (`redis-cache`, wspólny dla replik `store` i `store-checkout`)
  plus Varnish pod spodem. Cache ISR istnieje tylko w buildzie produkcyjnym (`STORE_MODE=production`); `next dev`
  renderuje przy każdym żądaniu, więc w trybie `dev` nie zobaczysz ani starej strony, ani skutku rewalidacji.
  Zachowanie cache sprawdzaj na buildzie produkcyjnym; wpisy zobaczysz w
  `docker compose exec redis-cache redis-cli --scan --pattern 'store:*'`.
- Strony prerenderowane w buildzie (`/cart`, 404) nie trafiają do Redisa cache przy starcie: pierwsze wejście je
  renderuje i zapisuje.
- Redis cache niedostępny: każdy odczyt to `MISS` (strona renderuje się jak bez cache), a rewalidacja wysłana w tym
  czasie przepada z logiem `did not reach the shared cache`; strona zostaje do końca `revalidate`. Log
  `did not finish within` to rewalidacja po limicie czasu, której polecenia mogły jeszcze dojść.
- Klucze mają prefiks buildu (`store:<buildId>:`): w trakcie wdrożenia rewalidacja do poda starego buildu nie czyści
  wpisów nowego (domyka to `purge-caches`), a po przebudowie lokalnej wpisy poprzedniego buildu są niewidoczne.

## Tagi Next w odczycie

- Klient API (`createApiClient`) przyjmuje `tags`: trafiają do fetch jako `next: { tags }` przez `requestInitExt`
  openapi-fetch, bo biblioteka wywołuje fetch gotowym `Request` i zwykłe opcje `next` by się zgubiły.
- Strona dziedziczy sumę tagów swoich odczytów. Odczyt szczegółów produktu ma `catalog` i kubełek nazwy
  `product-slug-<slug>` (id nie jest jeszcze znane), oferta `catalog` i kubełek nazwy `product-<id>` (UUID małymi
  literami). Rewalidacja tych nazw unieważnia HTML strony, także strony 404 sluga, który właśnie został opublikowany,
  i wpisy innych produktów z tego samego kubełka (koszt świadomy: lista tagów ma stałą długość).
- `isProductSlug` z `src/catalog/load-product.ts` sprawdza slug na stronie produktu (slug spoza formatu daje 404 bez
  wywołania API) i jest importowana przez `app/api/revalidate/route.ts` do walidacji tagu `product-slug-<slug>`: zmiana
  formatu sluga w tej funkcji zmienia oba miejsca naraz.
- Odczyt drzewa w layoucie (`loadCategoryTree`) ma tag `catalog` i nie ustawia trybu cache: na stronie produktu (ISR)
  menu rewaliduje się razem z katalogiem, strony dynamiczne (`/checkout/confirmation`) czytają drzewo przy każdym
  żądaniu, strony kategorii `/c/...` przy każdym żądaniu, a `/` i `/szukaj` (HTML w ISR najwyżej 6 s) przy każdym renderze.
- `GET /api/menu` (poziomy 2 i 3 menu) czyta drzewo z tagiem `catalog` i `next.revalidate` 3600 s (`loadMenuTree`),
  więc odpowiedź pochodzi z data cache do rewalidacji `catalog`, najdłużej godzinę (limit leczy pominiętą rewalidację
  i zapisaną odpowiedź 200, która nie jest drzewem). Trasa ma `revalidate = 0`: `dynamic = "force-dynamic"` to
  `fetchCache = "force-no-store"` i odczyt szedłby do API przy każdym żądaniu.

## Jedno wejście, jedno żądanie na endpoint

- `generateMetadata` i strona czytają te same dane przez funkcje owinięte w `React.cache`: lista przez
  `loadCatalogForRequest`, drzewo przez `loadCategoryTreeForRequest`, produkt przez `loadProductForRequest`
  (`loadProduct` w `src/catalog/load-product.ts`). Nie wołaj loaderów bez `ForRequest` z dwóch miejsc tego samego
  renderu.
- `loadCatalogForRequest` bierze zapytanie API, a kluczem cache jest jego JSON. `toApiQuery` buduje klucze zawsze
  w tej samej kolejności; nowe pole zapytania dopisz tak, żeby kolejność kluczy nie zależała od kolejności
  parametrów URL, inaczej to samo wejście da dwa żądania.
- Liczbę żądań wejścia pilnuje `app/page.requests.test.tsx`; nowy odczyt w layoucie albo komponencie strony dopisz
  tam.
- Metadane katalogu (`src/catalog/page-metadata.ts`) opierają się na `STORE_URL` czytanym przy żądaniu.

## Menu na stronach statycznych i ISR

- Build nie woła API. Strony prerenderowane w buildzie (`/cart`, 404) powstają bez menu: komunikat o drzewie
  kategorii w logu buildu to stan oczekiwany, nie błąd do naprawy.
- Te strony dziedziczą z layoutu odczyt drzewa i tag `catalog`, więc menu dostają przy pierwszej rewalidacji tagu
  `catalog` (`storefront:cache:purge-all`, koniec `make seed`) i mają je z ostatniego renderu.
- Po błędzie odczytu drzewa strona produktu w ISR może zostać zapisana bez menu i tak zostaje do
  następnej rewalidacji. Strona „bez menu” na buildzie produkcyjnym to zwykle brak rewalidacji `catalog` po starcie,
  nie błąd layoutu.

## Rewalidacja

- `/api/revalidate` woła `revalidateSharedCache` z `cache-handler.mjs`, nie `revalidateTag` z `next/cache`: Next
  rewaliduje dopiero po odpowiedzi trasy, a biblioteka handlera połyka błąd, więc rewalidacja utracona przy awarii
  Redisa cache wyglądałaby na udaną. Funkcja czeka na potwierdzenie handlera (błąd albo limit: 503, API ponawia),
  raz dla każdej różnej nazwy tagu Next, nie raz na tag z treści. Usunięty wpis daje świeży render przy następnym
  wejściu (P5).
- Porównanie sekretu w stałym czasie (zasada: `apps/store/CLAUDE.md`, „Rewalidacja”) idzie przez skróty SHA-256 obu
  wartości i `timingSafeEqual` na buforach równej długości.
- Nowy rodzaj tagu treści dotyka słownika tagów API, mapowania w `src/catalog/isr-tags.ts` (stała liczba nazw, jak
  kubełki produktów) i walidacji treści w route handlerze.

## Błędy a cache

- Obsługa 404 i błędów strony produktu jest zasadą w `apps/store/CLAUDE.md` („Strona produktu”). Nie łap tych błędów
  w komponencie, żeby pokazać stronę „bez ceny”: taki wynik trafiłby do cache.
- Błąd przy wygaśnięciu czasowym a przy rewalidacji na żądanie: `docs/features/product-page/spec.md`,
  „Strona `/p/[slug]`”.

## Trasy dynamiczne

- `app/robots.ts` to trasa metadanych: domyślnie statyczna, więc też potrzebuje `force-dynamic` (powód:
  `docs/features/seo/spec.md`, „`robots.txt`”). Reguły `robots.txt` są w `src/seo/robots-rules.ts`.
- Pomiar zajętości Redisa cache albo czasu renderu: skill `perf`.
