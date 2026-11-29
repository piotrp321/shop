# Blok „Często kupowane razem” na `/p/[slug]`: jak go dodać bez psucia cache

Przeczytałem: `apps/store/CLAUDE.md`, `app/p/[slug]/page.tsx`, `src/catalog/load-product.ts`, `src/catalog/isr-tags.ts`, `src/api/client.ts`, `app/page.requests.test.tsx` i `docs/features/product-page/spec.md` (tagi, Varnish, ISR, rewalidacja, „Cache ISR”). Niczego nie uruchamiałem i nie zmieniałem żadnego pliku.

## Jak strona działa dziś

- `/p/[slug]` to ISR z `revalidate = 3600` i pustym `generateStaticParams`. HTML nie zależy od sesji.
- Na jedno wejście przypadają dwa odczyty, jeden po drugim, oba przez Varnish (`API_CATALOG_URL`):
  - `GET /api/v1/products/{slug}` z tagami `catalog` i kubełkiem `product-slug-<slug>`,
  - `GET /api/v1/product-offers?productId=<id>` z tagami `catalog` i kubełkiem `product-<id>`.
- `generateMetadata` i strona dzielą te odczyty przez `loadProductForRequest` (`React.cache`). Layout czyta jeszcze drzewo kategorii.
- Unieważnianie: worker API robi purge Varnisha po `xkey`, a potem `POST /api/revalidate`. Ten endpoint zamienia tag API na tag Next (`nextCacheTagOf`) i woła `revalidateTag(..., { expire: 0 })`.

## Zalecany sposób

### 1. Endpoint w API (najpierw spec i plan, to nie jest drobna poprawka)

- **Wynik policzony wcześniej, nie przy żądaniu.** Endpoint publiczny, np. `GET /api/v1/products/{id}/bought-together`, w `openapi.json`. Czyta gotową tabelę albo projekcję (zadanie w tle, worker). Nie liczy współwystąpień z zamówień w trakcie żądania, bo docelowa skala to dziesiątki milionów zamówień.
- **Stała, mała liczba pozycji** (np. najwyżej 8). Ogranicza to rozmiar odpowiedzi, wpisu ISR i liczbę tagów.
- **Gotowe dane do wyświetlenia w odpowiedzi:** nazwa, slug, zdjęcie z podpisanym adresem imgproxy w rozmiarze z listy rozmiarów oraz cena i poziom dostępności. Front niczego nie liczy. Najlepiej, żeby cena była w tej samej odpowiedzi, bo wtedy nie trzeba osobnego odczytu ofert dla polecanych.
- **Nagłówki cache jak przy pozostałych odczytach katalogu:**
  - `Cache-Control: public, max-age=60, s-maxage=3600`,
  - `xkey`: `catalog`, `product-<id>` produktu strony i `product-<id>` każdego polecanego produktu (przez `CacheTags`).
  - Dzięki temu zmiana ceny albo dostępności polecanego produktu czyści też tę odpowiedź w Varnishu, tak jak dziś przy `/api/v1/product-offers` z wieloma id.
  - Odpowiedzi 400, 401 i 503 dostają `no-store`.
- **Varnish:** dopisz ścieżkę do listy cache'owanych w `infra/varnish/default.vcl` (dziś regex `products(/[^/?]+)?|categories…|product-offers`). Bez tego odczyt idzie `pass` prosto do API przy każdym renderze, a test `.vtc` powinien to wyłapać.
- **Kontrakt:** `make -C apps/api openapi` i `make api-client` w tym samym commicie. Wołających spoza klientów (`load/`, `infra/k8s/smoke/`, `e2e/`) szukasz przez `git grep`.

### 2. Odczyt w sklepie

- **Gdzie:** nowy loader w `src/catalog/`, np. w `load-product.ts` albo obok niego. Owinięty w `React.cache` tak jak `loadProductForRequest`. Klient przez `API_CATALOG_URL`, nigdy przez `API_INTERNAL_URL`, bo ten omija Varnish.
- **Tagi:** wyłącznie z `isr-tags.ts`, czyli `CATALOG_TAG` i `nextCacheTagOf("product-<id>")` produktu strony oraz każdego polecanego.
  - Nie twórz tagu z id ani slugiem, nie używaj `as NextCacheTag` i nie dodawaj nowego rodzaju tagu bez stałej liczby nazw (patrz zasada kubełków).
  - Kubełki ograniczają listę rewalidowanych tagów do 65 537. Jeden odczyt ma najwyżej ok. 10 tagów.
  - Jeśli tagi mają objąć polecane produkty, muszą być znane przed `fetch`, a znamy je dopiero z odpowiedzi. Możliwe są dwie drogi:
    - (a) odczyt niesie tylko `catalog` i kubełek produktu strony, a świeżość polecanych zapewniają purge Varnisha (xkey z ich id) i `revalidate = 3600`;
    - (b) API przy zmianie produktu unieważnia też strony, które go polecają. To wymaga odwrotnego indeksu i jest bardziej złożone.
  - Na start zalecam (a) i zapisanie tego w specyfikacji jako przyjętego opóźnienia (do 1 h nieaktualnej ceny polecanego produktu w HTML strony). To decyzja dla właściciela, bo dotyczy pokazywanej ceny.
- **Liczba żądań:** endpoint potrzebuje id produktu, więc wołasz go po szczegółach, równolegle z ofertą (`Promise.all([offer, boughtTogether])`).
  - Daje to trzy żądania na wejście, ale wciąż dwa kroki jeden po drugim, więc czas renderu rośnie najwyżej o różnicę, a nie o cały odczyt.
  - Jeśli cena polecanych nie jest w odpowiedzi, potrzebny jest jeden zbiorczy `GET /api/v1/product-offers?productId=a&productId=b…` dla wszystkich polecanych, nigdy po jednym na kafelek.
  - Gdyby endpoint brał slug, mógłby iść równolegle już ze szczegółami. Wtedy jednak tag sluga trzeba by uwzględnić w `xkey`.
- **Czego nie robić:**
  - Nie dawaj temu odczytowi `cache: "no-store"` ani `revalidate: 0`. Taki `fetch` na stronie ISR przełącza ją na renderowanie dynamiczne, czyli wyłącza ISR strony produktu.
  - Nie czytaj `cookies()` ani `headers()`. Działałyby tak samo jak `no-store`, a HTML nie może zależeć od sesji.
  - Bloku nie personalizuj w HTML. Jeśli kiedyś ma zależeć od klienta, to Client Component przez BFF, poza ISR.
- **Metadane:** nie wołaj tego odczytu w `generateMetadata`, chyba że trafia do metadanych albo JSON-LD. Wtedy tylko przez ten sam loader z `React.cache`.

### 3. Błąd odczytu bloku: decyzja do podjęcia

- Dziś każdy błąd szczegółów albo oferty jest wyjątkiem (`app/error.tsx`, ISR go nie zapisuje). Blok poleceń nie powinien wyłączać strony produktu, więc naturalne jest „błąd → strona bez bloku + `console.error`”.
- **Pułapka:** taka strona trafi do cache ISR i zostanie bez bloku do rewalidacji tagiem albo do 3600 s.
- Możliwe warianty:
  - (1) akceptujemy to,
  - (2) wyjątek jak przy ofercie: strona błędu, nie zapisana w cache, ale awaria poleceń zabiera stronę produktu,
  - (3) blok ładowany w przeglądarce przez BFF. To dodatkowe żądanie na każde wyświetlenie, bez SEO, i trzeba osobno zadbać o cache odpowiedzi BFF.
- Zalecam (1). Pusta lista z API (brak poleceń) to zwykły stan: brak sekcji, bez błędu.

### 4. Rozmiar wpisu ISR

- Cache ISR ma limit 128 MB w pamięci. Strona produktu to dziś ok. 250 KB, czyli ok. 500 stron.
- Każdy KB bloku (HTML + RSC) zmniejsza liczbę stron w cache. Dlatego potrzebny jest limit pozycji, małe dane kafelka i najlepiej Server Component bez dużych propsów dla klienta.
- Limitu nie zmieniaj bez nowego pomiaru pamięci (`docs/features/product-page/spec.md`, „Cache ISR”).

## Testy i weryfikacja (do planu)

- **Test liczby żądań strony produktu**, na wzór `app/page.requests.test.tsx`. Takiego testu dla `/p/[slug]` dziś nie ma. Layout, `generateMetadata` i strona razem dają dokładnie: categories, products/{slug}, product-offers i nowy endpoint, każdy raz. Zbiorczy odczyt ofert polecanych, jeśli jest, też raz.
- **Testy loadera (TDD, faza RED przed kodem):**
  - tagi odczytu są równe oczekiwanym z `nextCacheTagOf`,
  - adres to `API_CATALOG_URL`,
  - zachowanie przy 404, 5xx, błędzie sieci, niepoprawnej treści i pustej liście.
- **Test strony:** blok obecny, blok pusty, błąd odczytu (strona się renderuje). Etykiety i nagłówek `h2` bloku, 375 px.
- **API:**
  - testy nagłówków `Cache-Control` i `xkey`, także że zawierają id polecanych,
  - 4xx na złe id, nigdy 500,
  - test projekcji i zadania, które ją liczy.
- **Varnish:** `.vtc`, że nowa ścieżka jest cache'owana i purge po `product-<id>` polecanego ją usuwa.
- **Pozostałe:** `check-isr-memory-cache` w CI po E2E, E2E strony produktu na `STORE_MODE=production`, przy zmianie wołających skrypt k6 w `load/`. Na koniec `make check` i testy `api` oraz `store`.
- **Wydajność:** nie twierdzimy, że strona spełnia wymagania, bez testu obciążeniowego, który pokaże, że trzeci odczyt i większy HTML nie psują wyniku.

## Otwarte decyzje dla Ciebie

1. Skąd polecenia: projekcja z zamówień liczona w tle (jak często), czy dane ręczne z panelu.
2. Czy cena i dostępność polecanych są w odpowiedzi endpointu (jedno żądanie), czy w osobnym zbiorczym odczycie ofert.
3. Akceptowane opóźnienie ceny polecanego produktu w HTML (do 1 h przy wariancie (a)) czy unieważnianie stron polecających.
4. Zachowanie przy błędzie odczytu bloku: (1), (2) albo (3) z punktu 3.
5. Liczba pozycji bloku.
