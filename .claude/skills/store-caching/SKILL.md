---
name: store-caching
description: "Renderowanie i cache stron sklepu: HTML wyłącznie w Varnishu (TTL, grace, xkey, PURGE z API), strony dynamiczne Next.js, `React.cache` i liczba żądań na wejście, ścisły odczyt drzewa kategorii na stronach katalogu. Użyj przy zmianie odczytów katalogu, `load-*.ts`, layoutu, tras, parametrów listingu, VCL stron, unieważniania w API i przy objawach „stara strona”, „strona bez menu”, „za dużo żądań do API”, „503 sklepu”."
---

# Renderowanie i cache sklepu

Zasady: `apps/store/CLAUDE.md`, „Cache stron (decyzja)”. Działanie: `docs/features/frontend-cache/spec.md` (F1–F14),
VCL `infra/varnish/default.vcl`, testy `infra/varnish/tests/*.vtc` (`make varnish-test`).

## Pułapki cache

- Sklep nie trzyma niczego: stara strona to zawsze obiekt Varnisha (nagłówek `X-Cache`: `HIT`, `STALE`, `MISS`).
  W compose Varnish nie ma portu na hoście: `docker compose exec varnish varnishlog -g request -q 'ReqURL ~ "^/p[0-9]"'`,
  z sieci compose `curl -sI http://varnish/p<publicId>-<slug>`. `STORE_PORT` to sklep bez cache.
- Strona katalogu nigdy nie łapie błędu odczytu, żeby pokazać stronę „bez ceny”, „bez listy” albo „bez menu”: 200
  zostałoby w Varnishu na 24 h. Błąd ma dać 5xx (Varnish poda starą kopię z grace albo 503). Puste wyniki to 200.
- Drzewo kategorii: strony katalogu czekają na `loadCategoryTreeForRequest()` (ścisły), layout używa łagodnego
  `loadMenuCategories()` (koszyk i konto działają bez menu i nie są cache'owane).
- Klucz Varnisha to znormalizowany adres z listy parametrów F2; sklep dostaje adres po normalizacji. Strona nie może
  czytać ciasteczek ani nagłówków; zmienne wdrożenia (przełączniki, `readSiteSwitches` w layoucie) tak, bo są takie same
  dla wszystkich i zmienia je purge `pages` po wdrożeniu.
- „Stara strona” po zmianie produktu: najpierw `failed` i kolejki `scheduled`/`events` (skill `messaging`), potem
  log `storefront cache` workera; listing odświeża się dopiero w następnym oknie (30 s) po zapisie w indeksie,
  lista wszystkich produktów i wyszukiwarka tylko po TTL 30 s.
- Trasy katalogu: `app/page.tsx` (`/`), `app/[...path]` (produkt, strony listy, kategoria i jej strony, stare adresy
  kategorii), `app/szukaj/[phrase]/[[...page]]`. Statyczne trasy `app/` mają pierwszeństwo przed `[...path]`, więc
  kategoria główna nie może mieć ich nazwy (`CategorySlug::RESERVED_AT_ROOT`).
- Po wdrożeniu Job `purge-caches` (`storefront:cache:purge-all --pages`) usuwa cały HTML; strony z grace sprzed
  wdrożenia odwołują się do starych plików `/_next/static`.

## Jedno wejście, jedno żądanie na endpoint

- `generateMetadata` i strona czytają te same dane przez funkcje w `React.cache` (`loadCatalogForRequest`,
  `loadCategoryTreeForRequest`, `loadProductForRequest`); nie wołaj loaderów bez `ForRequest` z dwóch miejsc jednego
  renderu.
- Kluczem `loadCatalogForRequest` jest JSON zapytania API: `toApiQuery` musi budować klucze w stałej kolejności,
  niezależnej od kolejności parametrów URL, inaczej to samo wejście da dwa żądania.
- Liczbę żądań wejścia pilnuje `app/page.requests.test.tsx`; nowy odczyt w layoucie albo stronie dopisz tam.

## Unieważnianie (API)

- Zmiana widoczna w sklepie idzie wyłącznie przez `StorefrontCatalogCache::invalidateProducts()` po zapisie w indeksie
  (`apps/api/CLAUDE.md`, „Infrastruktura”); tagi tylko z `CacheTags`, tagi stron liczy VCL z adresu.
- Nowy rodzaj strony w cache: rodzaj w VCL (`X-Shop-Page`), TTL i grace, tagi xkey, lista parametrów, test VTC i wiersz
  w specyfikacji.
- `app/robots.ts` i trasy mapy strony są dynamiczne (`check-dynamic-routes`).
