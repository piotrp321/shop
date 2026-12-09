---
name: store-caching
description: "Renderowanie i cache stron sklepu (Next.js): ISR strony produktu, tagi Next, rewalidacja `POST /api/revalidate`, `React.cache` i liczba żądań na wejście, menu z drzewa kategorii na stronach statycznych. Użyj przy zmianie odczytów katalogu, `isr-tags.ts`, `load-product.ts`, layoutu, tras dynamicznych, mapy strony i przy objawach „stara strona”, „strona bez menu”, „za dużo żądań do API”."
---

# Renderowanie i cache sklepu

Zasady: `apps/store/CLAUDE.md` (w tym „Cache stron (decyzja)”: docelowo HTML tylko w Varnishu, wariant B,
`docs/adr/storefront-framework.md`; poniższy ISR się utrzymuje, nie rozbudowuje). Działanie ISR i rewalidacji:
`docs/features/product-page/spec.md`.

## Pułapki cache

- ISR istnieje tylko w buildzie produkcyjnym (`STORE_MODE=production`); `next dev` renderuje przy każdym żądaniu,
  więc w `dev` nie zobaczysz ani starej strony, ani skutku rewalidacji. Wpisy:
  `docker compose exec redis-cache redis-cli --scan --pattern 'store:*'`.
- Redis cache niedostępny: odczyt to `MISS`, a rewalidacja w tym czasie przepada (log `did not reach the shared
  cache`); strona zostaje do końca `revalidate`. Log `did not finish within` to rewalidacja po limicie czasu, której
  polecenia mogły jeszcze dojść.
- Klucze mają prefiks buildu (`store:<buildId>:`): w trakcie wdrożenia rewalidacja do poda starego buildu nie czyści
  wpisów nowego (domyka to `purge-caches`).
- Klient API (`createApiClient`) przekazuje `tags` przez `requestInitExt` openapi-fetch (fetch dostaje gotowy
  `Request`, zwykłe opcje `next` by zginęły). Strona dziedziczy sumę tagów odczytów; rewalidacja unieważnia też 404
  sluga, który właśnie został opublikowany.
- `isProductSlug` (`src/catalog/load-product.ts`) jest też w `app/api/revalidate/route.ts`: zmiana formatu sluga
  zmienia oba miejsca.
- `GET /api/menu` ma `revalidate = 0` w trasie i `next.revalidate` 3600 s w odczycie: `force-dynamic` to
  `force-no-store` i odczyt szedłby do API przy każdym żądaniu.
- Błędów strony produktu nie łap w komponencie, żeby pokazać stronę „bez ceny”: trafiłaby do cache.
- `app/robots.ts` jest domyślnie statyczny, więc potrzebuje `force-dynamic`.

## Jedno wejście, jedno żądanie na endpoint

- `generateMetadata` i strona czytają te same dane przez funkcje w `React.cache` (`loadCatalogForRequest`,
  `loadCategoryTreeForRequest`, `loadProductForRequest`); nie wołaj loaderów bez `ForRequest` z dwóch miejsc jednego
  renderu.
- Kluczem `loadCatalogForRequest` jest JSON zapytania API: `toApiQuery` musi budować klucze w stałej kolejności,
  niezależnej od kolejności parametrów URL, inaczej to samo wejście da dwa żądania.
- Liczbę żądań wejścia pilnuje `app/page.requests.test.tsx`; nowy odczyt w layoucie albo stronie dopisz tam.

## Menu na stronach statycznych i ISR

- Build nie woła API: strony prerenderowane (`/cart`, 404) powstają bez menu, a komunikat o drzewie kategorii w logu
  buildu jest oczekiwany. Menu dostają przy pierwszej rewalidacji `catalog` (`storefront:cache:purge-all`, koniec
  `make seed`).
- Po błędzie odczytu drzewa strona produktu w ISR może zostać zapisana bez menu do następnej rewalidacji. „Bez menu”
  na buildzie produkcyjnym to zwykle brak rewalidacji `catalog` po starcie, nie błąd layoutu.

## Rewalidacja

- `/api/revalidate` woła `revalidateSharedCache` z `cache-handler.mjs`, nie `revalidateTag`: Next rewaliduje po
  odpowiedzi trasy, a biblioteka handlera połyka błąd, więc rewalidacja utracona przy awarii Redisa wyglądałaby na
  udaną. Funkcja czeka na potwierdzenie (błąd albo limit: 503, API ponawia).
- Nowy rodzaj tagu treści dotyka słownika tagów API, `src/catalog/isr-tags.ts` i walidacji w route handlerze.
