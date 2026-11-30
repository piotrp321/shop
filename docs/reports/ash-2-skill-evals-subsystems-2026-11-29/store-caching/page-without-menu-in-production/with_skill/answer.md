Najpewniej to nie błąd layoutu, tylko cache ISR. W `next dev` każda strona renderuje się przy każdym żądaniu, więc menu zawsze jest. Na buildzie produkcyjnym (`STORE_MODE=production`) `/cart` i `/p/[slug]` są serwowane z cache, a w cache siedzi HTML wyrenderowany wtedy, gdy odczyt drzewa kategorii się nie udał.

## Jak powstaje strona bez menu

- `app/layout.tsx` woła `loadMenuCategories()` (`apps/store/src/catalog/category-tree.ts`). Gdy `GET /api/v1/categories` zawiedzie, funkcja zapisuje `console.error("The category tree could not be read (...), the header is rendered without the menu.")` i zwraca `null`. Nagłówek renderuje się wtedy bez menu, a reszta strony działa dalej. Tak ma być, żeby koszyk nie zależał od katalogu.
- Odczyt drzewa ma tag `catalog` i nie ustawia trybu cache. Strona ISR dziedziczy ten tag i trzyma się wersji z ostatniego renderu.

## Dwa przypadki z objawu

**1. `/cart` (i 404) – strony prerenderowane w buildzie.**
Build nie woła API. `/cart` (`app/cart/page.tsx`, `revalidate = 3600`) i 404 powstają w `next build` bez menu, a komunikat o drzewie kategorii w logu buildu to stan oczekiwany. Te strony dostają menu dopiero przy pierwszej rewalidacji tagu `catalog` albo po wygaśnięciu `revalidate` (godzina, odświeżenie w tle). Jeśli po starcie `next start` nikt nie zrewalidował `catalog`, koszyk zostaje bez menu.

**2. Część stron produktu `/p/[slug]`.**
Strony produktu powstają przy pierwszym wejściu (`generateStaticParams` zwraca pustą listę) i trafiają do cache ISR w pamięci procesu. Jeśli w chwili tego renderu odczyt drzewa zawiódł (API albo Varnish jeszcze nie wstały, `API_CATALOG_URL` nie jest ustawiony, timeout, 5xx), strona zapisuje się bez menu. Zostaje tak do rewalidacji `catalog` albo wygaśnięcia po `revalidate = 3600`. Dlatego objaw dotyczy tylko części produktów: tych wyrenderowanych w złym oknie. Przy wygaśnięciu czasowym kolejny błąd drzewa znowu da wersję bez menu. Jeśli błąd jest stały, strona ma ją cały czas.

## Gdzie szukać, w tej kolejności

1. **Log serwera sklepu (`store`)**: szukaj komunikatu `The category tree could not be read (...)`. Powód w nawiasie pokaże, czy to status API, błąd sieci, czy brak `API_CATALOG_URL`. Ten sam komunikat w logu `next build` dotyczy `/cart` i 404 i niczego nie oznacza.
2. **Czy po starcie sklepu była rewalidacja `catalog`**: menu na stronach prerenderowanych i ISR przychodzi z `storefront:cache:purge-all` (`apps/api/src/Shared/UI/Console/PurgeAllStorefrontCacheCommand.php`; lokalnie koniec `make seed`, w klastrze job `purge-caches` w `infra/k8s/charts/shop/templates/jobs.yaml`). To polecenie najpierw czyści Varnish, potem woła `POST /api/revalidate`. Jeśli purge Varnisha się nie uda, sklep nie zostanie zrewalidowany. Jeśli sklep wystartował albo zrestartował się po seedzie lub purge'u, cache w pamięci jest pusty, a `/cart` wraca do wersji z dysku bez menu. W logu API szukaj wyniku `store revalidation`. W logu sklepu szukaj odpowiedzi `/api/revalidate` (401/503 oznaczają zły albo brakujący `STORE_REVALIDATE_SECRET`).
3. **Kolejność startu usług**: czy sklep obsłużył pierwsze wejścia na `/p/...`, zanim Varnish i API były gotowe (np. smoke test albo E2E zaraz po `make up STORE_MODE=production`).
4. **Kilka instancji**: cache ISR jest osobny w każdym procesie i podzie, a rewalidacja trafia tylko do jednej instancji (`docs/features/product-page/spec.md`, „Ryzyka i ograniczenia”, A6). Przy więcej niż jednej replice `store` część wejść może trafiać na pod bez menu.
5. **Nagłówek `x-nextjs-cache`** odpowiedzi strony (`HIT`/`STALE`/`MISS`) i czas powstania wpisu pomogą odróżnić stary wpis z cache od błędu w bieżącym renderze. Sprawdza się to bez zmiany kodu, samym żądaniem do działającego stosu.

## Czego nie robić

- Nie „naprawiaj” tego w layoucie, np. przez rzucanie błędu albo `force-dynamic` w `app/layout.tsx`. Wymuszenie renderu dynamicznego wyłączyłoby ISR stron produktów. Zachowanie „nagłówek bez menu, strona działa” jest zamierzone (`apps/store/CLAUDE.md`, „Nagłówek i mega menu”).
- Nie traktuj komunikatu o drzewie w logu `next build` jako błędu do naprawy.
- Nie diagnozuj tego w `next dev`: tam nie ma cache ISR, więc objaw się nie pojawi.

## Szybkie potwierdzenie (do zrobienia przez ciebie, ja niczego nie uruchamiałem)

Na stosie w trybie `production`, gdy API i Varnish już działają, uruchom rewalidację `catalog` (`storefront:cache:purge-all` przez cel Makefile API albo `make seed`). Potem wejdź na `/cart` i na stronę produktu, która była bez menu. Jeśli menu wróciło, przyczyną był brak rewalidacji po starcie albo chwilowy błąd odczytu drzewa w czasie renderu, a nie kod. Jeśli menu nie wraca, a log sklepu przy nowym renderze znowu pokazuje `The category tree could not be read`, problem leży w odczycie `GET /api/v1/categories` przez `API_CATALOG_URL` (Varnish, API, zmienna środowiska).

## Otwarte decyzje

- Jeśli wymaganie brzmi „menu zawsze, także zaraz po starcie”, trzeba coś zmienić w procesie, np. uruchamiać purge/rewalidację `catalog` po każdym starcie `store`, a nie tylko po seedzie albo wdrożeniu. Inna opcja to krótszy `revalidate` dla wersji bez menu. To zmiana zachowania, która wymaga decyzji i planu. Nie proponuję jej jako poprawki bez potwierdzenia przyczyny w logach.
