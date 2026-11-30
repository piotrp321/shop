## Gdzie szukać przyczyny nagłówka bez menu na buildzie produkcyjnym

Krótko: to prawie na pewno nie jest błąd w `SiteHeader`. To skutek tego, że layout po cichu łapie błąd odczytu drzewa kategorii, a cache ISR i prerender zapisują taki wynik jako poprawną stronę. W `next dev` każde żądanie renderuje stronę od nowa, więc tam nie ma czego zapamiętać i objaw się nie pojawia.

### 1. Mechanizm: layout ukrywa błąd

- `apps/store/app/layout.tsx` woła `loadMenuCategories()` (`apps/store/src/catalog/category-tree.ts`).
- Ta funkcja łapie każdy błąd `loadCategoryTree()` (status inny niż 2xx, błąd sieci, zła treść, brak `API_CATALOG_URL`). Wypisuje `console.error("The category tree could not be read (...), the header is rendered without the menu.")` i zwraca `null`.
- `SiteHeader` i `SiteFooter` dostają `null`, więc renderują się bez menu i bez linków działów.
- Strona nie kończy się wyjątkiem, więc Next traktuje ją jako udany render. Zgodnie z `apps/store/CLAUDE.md` („Nagłówek i mega menu”) tak ma to działać, żeby koszyk działał bez katalogu. Ubocznym skutkiem jest to, że wersja bez menu trafia do cache.

### 2. Strona koszyka: prerender w czasie buildu

- `apps/store/app/cart/page.tsx` jest statyczna z `revalidate = 3600`, więc `next build` prerenderuje ją raz.
- Build nie woła API (`apps/store/CLAUDE.md`, „Build nie woła API”), więc odczyt drzewa w buildzie zawsze się nie udaje. HTML `/cart` zapisany w obrazie zawsze ma nagłówek bez menu. Komentarz w samym pliku mówi to wprost.
- Menu wraca dopiero, gdy:
  - po wdrożeniu przyjdzie rewalidacja tagu `catalog` (`storefront:cache:purge-all`: Job `purge-caches` w `infra/k8s/charts/shop/templates/jobs.yaml`, lokalnie koniec `make seed`), albo
  - minie do godziny (`revalidate = 3600`) i zadziała odświeżenie w tle.
- Do sprawdzenia:
  - Log buildu: czy jest tam komunikat „The category tree could not be read …” dla `/cart`. To potwierdza mechanizm.
  - Czy po `STORE_MODE=production make up` ktoś uruchomił `storefront:cache:purge-all` (`make seed` albo ręcznie). Sam `make up` w trybie produkcyjnym go nie uruchamia. Bez tego `/cart` wisi bez menu nawet godzinę.
  - Na serwerze: czy Job `purge-caches` skończył się sukcesem. Kod 2 oznacza, że Varnish albo sklep nie odpowiedział po 5 próbach, a rewalidacji sklepu po nieudanym purge nie ma (`apps/api/src/Shared/UI/Console/PurgeAllStorefrontCacheCommand.php`).
  - Cache ISR jest tylko w pamięci procesu (`isrFlushToDisk: false`). Po restarcie poda albo kontenera `store` Next znów czyta z dysku prerender z buildu, czyli `/cart` bez menu, aż do kolejnej rewalidacji albo upływu godziny. Jeśli objaw wraca po restarcie, to właśnie to.
  - Ten sam wzorzec ma `apps/store/app/konto/zamowienia/page.tsx` (`revalidate = 3600`) i strona 404 prerenderowana w buildzie. Spodziewaj się tam tego samego objawu.

### 3. „Część” stron produktów: ISR zapamiętał render z nieudanym odczytem drzewa

- `apps/store/app/p/[slug]/page.tsx`: ISR (`revalidate = 3600`, `generateStaticParams` zwraca `[]`), więc każda strona produktu renderuje się przy pierwszym wejściu i zostaje w pamięci.
- Gdy przy tym pierwszym renderze (albo przy odświeżeniu w tle) odczyt `GET /api/v1/categories` przez Varnish się nie uda, strona zostaje zapamiętana bez menu na godzinę albo do rewalidacji tagu `catalog`. Odczyt może zawieść, bo API albo Varnish właśnie startuje, był timeout, 503 albo przerwa w trakcie wdrożenia.
- W tym miejscu nie ma ochrony: błąd szczegółów albo oferty produktu kończy się wyjątkiem i `error.tsx`, którego ISR nie zapisuje. Błąd drzewa jest połykany, więc nie chroni przed zapisaniem złej strony. Dlatego dotyczy to tylko produktów wyrenderowanych w „złym” oknie, a nie wszystkich.
- Do sprawdzenia:
  - Logi kontenera `store` w trybie `production`: komunikat „The category tree could not be read (…)” i powód w nawiasie. Powód pokazuje, czy to status (np. 503 z Varnisha albo API), `fetch failed` czy zła treść.
  - Nagłówek `x-nextjs-cache` dla stron produktów bez menu (`HIT` lub `STALE` oznacza wpis z cache) i czas jego powstania na tle restartów oraz wdrożeń API, Varnisha i Elasticsearcha.
  - Czy tag `catalog` faktycznie dociera do strony produktu. `loadCategoryTree()` nadaje go przez `createApiClient({ tags: [CATALOG_TAG] })`, a nazwy pochodzą z `apps/store/src/catalog/isr-tags.ts`. Jeśli rewalidacja `catalog` nie unieważnia tych stron, menu nie wróci po `purge-all`. Sprawdź `/api/revalidate` (`app/api/revalidate/route.ts`) i mapowanie tagu.
  - Gdy `purge-all` działa, a strony dalej są bez menu, sprawdź kolejność. Varnish jest czyszczony przed sklepem, ale jeśli Varnish albo API przez chwilę zwracają 503 tuż po rewalidacji, pierwszy render po rewalidacji znów zapisze stronę bez menu.

### 4. Dlaczego `next dev` tego nie pokazuje

- `next dev` nie ma ISR ani prerenderu: każde żądanie wykonuje layout od nowa, więc chwilowy błąd drzewa psuje jedno żądanie, a następne ma już menu.
- `next dev` w compose startuje, gdy API zwykle już działa.
- `apps/store/CLAUDE.md` i `docs/features/product-page/spec.md` mówią wprost, że ISR działa tylko na buildzie produkcyjnym.

### Otwarte decyzje (nie zmieniałem kodu)

- To nie jest drobna poprawka. Zmiana zachowania wymaga decyzji projektowej i aktualizacji `docs/features/product-page/spec.md`. Możliwe kierunki:
  - **(a)** W renderze ISR błąd drzewa ma kończyć się wyjątkiem, żeby zła strona nie trafiła do cache. Koszt: strona błędu zamiast produktu przy awarii drzewa, a koszyk dalej musi działać bez katalogu.
  - **(b)** Strona bez menu ma dostawać krótki czas życia, a nie 3600 s.
  - **(c)** Menu ma ładować się dynamicznie albo po stronie klienta dla stron prerenderowanych w buildzie.
  - **(d)** Zostawić obecne zachowanie i pilnować, żeby `purge-caches` zawsze przechodził po wdrożeniu i restarcie.
- Przy poprawce błędu obowiązuje TDD: najpierw test, który odtwarza zapisanie strony bez menu i nie przechodzi.
- Zanim cokolwiek zmienisz, potwierdź hipotezę logami (`console.error` z layoutu w buildzie i w runtime) i nagłówkiem `x-nextjs-cache`. Bez tego to hipoteza, nie ustalona przyczyna.
