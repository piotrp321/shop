# Blok „często kupowane razem” na stronie produktu: jak go dodać, nie psując cache i liczby żądań

Strona `/p/[slug]` to ISR w pamięci procesu `store` (`revalidate = 3600`, `generateStaticParams` zwraca `[]`), a pod spodem jest Varnish. Każdy nowy odczyt zmienia trzy rzeczy: tagi strony (strona dziedziczy sumę tagów swoich odczytów), wynik zapisany w cache po błędzie i liczbę żądań na jedno wejście. Poniżej idę po kolei przez każdą warstwę. Zasady pochodzą z `apps/store/CLAUDE.md` („Strona produktu”, „Rewalidacja”), `docs/features/product-page/spec.md` („Strona `/p/[slug]`”, „Cache ISR”, „Tagi i nagłówki cache (API)”) i `docs/features/isr-tag-limit/spec.md`. Niczego nie uruchamiałem i nie zmieniałem żadnych plików.

## 0. Decyzje do podjęcia przed planem

To zmiana większa niż drobna poprawka. Potrzebuje specyfikacji w `docs/features/<funkcja>/` i planu, a od API nowego modułu albo odczytu. Te decyzje zmieniają kształt rozwiązania:

1. **Czy blok pokazuje ceny i dostępność polecanych produktów?** Od tego zależą tagi i to, jak długo blok może pokazywać stare dane (punkt 3).
2. **Skąd API bierze powiązania.** Liczenie ich w czasie żądania z zamówień nie skaluje się (`docs/vision.md`, 10 mln produktów). Powiązania powinny być policzone wcześniej, np. zadaniem w workerze zapisującym tabelę `product_id → [related_id]` z górnym limitem N. Ta decyzja należy do DDD i persystencji, więc idzie do Ciebie przed implementacją.
3. **Co strona robi po błędzie odczytu bloku** (punkt 4): czy brak bloku jest akceptowalny, czy ma to być błąd strony.
4. **Czy zmiana powiązań wywołuje unieważnienie** (zdarzenie, potem `StorefrontCache`), czy wystarcza siatka bezpieczeństwa 3600 s.

## 1. API: endpoint, który da się cache'ować

- Nowy publiczny endpoint katalogu, np. `GET /api/v1/products/{id}/related` (nazwa do ustalenia). Musi zwracać od razu wszystko, czego blok potrzebuje: nazwę, slug, `image.variants` i ewentualnie ofertę. Inaczej sklep musiałby robić dodatkowy odczyt `product-offers` na każdy polecany produkt.
- Nagłówki zgodne z tabelą w „Tagi i nagłówki cache (API)”:
  - `Cache-Control: public, max-age=60, s-maxage=3600`;
  - `xkey` budowany wyłącznie przez `CacheTags` (`apps/api/src/Shared/Infrastructure/Http/Cache/CacheTags.php`): `catalog`, `product-<id>` produktu głównego i `product-<id>` każdego polecanego produktu, którego dane są w odpowiedzi. Bez tego purge po zmianie ceny polecanego produktu nie usunie odpowiedzi z Varnisha;
  - błędy 400, 401 i 503 mają `no-store`.
- **Varnish:** ścieżki spoza listy idą w `pass`, a lista jest jawna w `infra/varnish/default.vcl` (wyrażenie `^/api/v1/(products(/[^/?]+)?|categories(/redirect)?|product-offers)(\?|$)`). Ścieżka `/api/v1/products/{id}/related` się do niego nie łapie, bo ma drugi segment. Trzeba ją dopisać do VCL i dodać test `.vtc` w `infra/varnish/tests`. Lepiej trzymać id w ścieżce niż w query, bo każdy query string to nowy obiekt w cache.
- Kontrakt: `make -C apps/api openapi`, potem `make api-client`. Sklep używa wyłącznie wygenerowanego typu i nie ma ręcznie pisanych typów odpowiedzi. Wszystko w tym samym commicie co zmiana w API.

## 2. Sklep: gdzie umieścić odczyt

- Nowy loader obok `src/catalog/load-product.ts`, np. `src/catalog/load-related-products.ts`, ten sam klient: `catalogClient(tags)` / `createApiClient({ baseUrl: API_CATALOG_URL, tags })`. Odczyt ma iść przez Varnish, nie przez `API_INTERNAL_URL`.
- **Nie wkładaj go do `loadProduct`.** `loadProduct` rzuca wyjątek przy każdym błędzie szczegółów albo oferty (P7). Blok ma inną obsługę błędów (punkt 4), a `generateMetadata` korzysta z `loadProductForRequest` i bloku nie potrzebuje.
- Nie dokładaj kolejnego kroku sekwencyjnego, którego da się uniknąć. Endpoint potrzebuje id, a id znamy dopiero ze szczegółów. Najprościej: w komponencie strony, po `loadProductForRequest(slug)`, wywołać odczyt bloku z `product.details.id`. Odczyt oferty siedzi wewnątrz `loadProduct`, więc dzisiaj czas renderu to szczegóły, potem oferta, potem blok. Jeśli zmierzony czas renderu okaże się problemem, można przenieść odczyt bloku obok oferty (`Promise.all` w osobnej funkcji). Bez pomiaru tego nie optymalizowałbym (skill `perf`).
- Lepiej: blok jako osobny async Server Component pod `<ProductDetailsView>`. Nadal jest renderowany na serwerze w ramach ISR, więc trafia do HTML i pomaga SEO, a nie jest pobierany przez Client Component po hydratacji.
- **Jedno żądanie na wejście.** Jeśli blok czyta się z jednego miejsca renderu, `React.cache` nie jest potrzebny. Gdy odczyt trafi też gdzie indziej (np. do JSON-LD albo `generateMetadata`), owiń go w `loadRelatedProductsForRequest = cache(...)` jak `loadProductForRequest` i nie wołaj wersji bez `ForRequest` z dwóch miejsc tego samego renderu. Argumentem cache musi być prosty napis (id), żeby klucz był stabilny.
- Walidacja treści odpowiedzi jak `isDetails` w `load-product.ts`: nieoczekiwana treść to błąd, nie pusta lista.

## 3. Tagi Next: tylko z `isr-tags.ts`, o stałej liczbie

- Odczyt bloku przekazuje `tags` przez `createApiClient` (trafiają do `fetch` jako `next: { tags }` przez `requestInitExt`). Wartości wyłącznie z `src/catalog/isr-tags.ts`: `CATALOG_TAG` i `nextCacheTagOf("product-<id>")`. Żadnej nazwy złożonej w komponencie ani tagu z surowym id albo slugiem. Lista rewalidowanych tagów Next ma najwyżej 65 537 wpisów dzięki kubełkom (`docs/features/isr-tag-limit/spec.md`, D1).
- Wariant bez cen (same nazwy i zdjęcia): wystarczą `catalog` i kubełek `product-<id>` produktu głównego. Rewalidacja po edycji produktu głównego odświeży blok. Zmiana nazwy albo zdjęcia polecanego produktu odświeży stronę najpóźniej po 3600 s, albo wcześniej, jeśli przypadkiem trafi do tego samego kubełka. Trzeba to zaakceptować w specyfikacji.
- Wariant z cenami: dodaj kubełek `product-<id>` każdego polecanego produktu (`nextCacheTagOf(\`product-${relatedId.toLowerCase()}\`)`, UUID małymi literami), żeby zmiana ceny polecanego produktu (`invalidateProduct`) unieważniała też HTML stron, które go pokazują. Lista tagów jednego odczytu rośnie wtedy o N, więc N musi mieć górną granicę w API (np. 8). Przy rewalidacji rośnie też liczba stron do przerenderowania: zmiana ceny popularnego produktu unieważnia wszystkie strony, które go polecają. Ten koszt trzeba zapisać w specyfikacji.
- **`app/api/revalidate/route.ts` nie wymaga zmian**, dopóki blok korzysta z istniejących nazw (`catalog`, `product-<id>`). Nowy rodzaj tagu treści (np. `related-<id>`) oznaczałby zmianę w trzech miejscach: słownik `CacheTags` w API, mapowanie w `isr-tags.ts` (stała liczba nazw) i walidację treści w route handlerze. Odradzam, bo istniejące tagi wystarczą.
- Jeśli powiązania zmieniają się w zadaniu przeliczającym, a nie przy zdarzeniu, unieważnienie musi wyjść z API przez `StorefrontCache::invalidateProduct` / `invalidateTags`, w kolejności: najpierw purge Varnisha, potem `POST /api/revalidate`. Bez tego stary blok zostanie na stronie do 3600 s. Przy przeliczeniu całości lepiej zostać przy siatce bezpieczeństwa niż wysyłać miliony wywołań.

## 4. Błędy a cache: najważniejsza pułapka

- Dziś każdy błąd szczegółów albo oferty to wyjątek, czyli `app/error.tsx`, którego ISR nie zapisuje. Strona bez ceny nigdy nie powstaje (P7).
- Blok jest dodatkiem. Rzucanie wyjątku przy jego błędzie zamieniłoby awarię rekomendacji w awarię strony produktu (a przy wygaśnięciu czasowym zostałaby stara wersja). Jeśli natomiast błąd złapiesz i wyrenderujesz stronę bez bloku, **taki HTML trafi do cache ISR i zostanie do następnej rewalidacji tagu albo do 3600 s**, dokładnie jak strona „bez menu” po błędzie odczytu drzewa.
- Rekomendacja: łapać błąd tylko w loaderze bloku i nie pokazywać bloku. To jawny, zapisany w specyfikacji kompromis tego samego rodzaju co menu. Wtedy nie ruszaj w tym celu obsługi błędów szczegółów i oferty (`apps/store/CLAUDE.md`: nie łap ich w komponencie, żeby pokazać stronę „bez ceny”). Do decyzji: czy dopuszczasz godzinę bez bloku po chwilowym błędzie API. Alternatywa (krótszy `revalidate` całej strony) podniosłaby obciążenie API dla wszystkich stron, więc jej nie polecam.
- Pusta lista powiązań (`200`, `items: []`) to nie błąd: nie renderuj nagłówka bloku. Zapisany w cache brak bloku jest wtedy poprawny.

## 5. Pamięć cache ISR

- Strona produktu ma około 250 KB, a limit to 128 MB (`cacheMaxMemorySize`, wspólny dla stron i cache `fetch`), czyli około 500 stron w LRU. Blok z kilkoma kafelkami powiększa każdy wpis HTML i RSC, a odpowiedź `fetch` bloku zajmuje dodatkowy wpis w tym samym limicie. Mniej stron zmieści się w pamięci, więc będzie więcej `MISS`.
- Nie zmieniaj limitu ani `isrFlushToDisk` bez nowego pomiaru wobec limitu pamięci kontenera `store` w chartcie. Pomiar rozmiaru wpisu i czasu renderu przed i po: skill `perf`. Pomiar tylko na nieobciążonym hoście, po sprawdzeniu `docker ps`.

## 6. Testy

- `src/catalog/load-related-products.test.ts` na wzór `load-product.test.ts`: odczyt z `API_CATALOG_URL`; tagi równe `["catalog", nextCacheTagOf("product-<id>"), …]` i żaden tag nie zawiera id ani sluga (jak `expectBucketTags`); id małymi literami; zachowanie przy błędzie statusu, sieci i nieoczekiwanej treści zgodne z decyzją z punktu 4; pusta lista.
- `app/p/[slug]/page.test.tsx`: strona renderuje blok; błąd bloku nie trafia do `app/error.tsx` (albo trafia, jeśli tak zdecydujesz); błąd szczegółów albo oferty nadal trafia; `generateMetadata` nie czyta bloku.
- **Liczba żądań:** `app/page.requests.test.tsx` dziś obejmuje listingi. Dopisz przypadek strony produktu: layout (`loadMenuCategories`), `generateMetadata` i strona razem dają dokładnie `/api/v1/categories`, `/api/v1/products/{slug}`, `/api/v1/product-offers` i jedno żądanie bloku. Mock `fetch` w tym teście musi rozpoznawać nową ścieżkę.
- API: test nagłówków `Cache-Control` i `xkey` nowego endpointu; 4xx z polem naruszenia dla złego id (nie 500); test `.vtc` dla nowej ścieżki w Varnishu.
- Zachowanie cache (stara strona, rewalidacja po zmianie ceny polecanego produktu) sprawdzaj wyłącznie na buildzie produkcyjnym (`STORE_MODE=production`). `next dev` renderuje przy każdym żądaniu i nic tam nie zobaczysz. Kandydat na E2E: rozgrzana strona, zmiana ceny polecanego produktu w panelu, pierwsze wejście pokazuje nową cenę w bloku.
- Koniec zadania: `make check` oraz testy `apps/api` i `apps/store` (zmiana dotyka obu), a do tego `make -C infra/k8s check`, jeśli zmieni się compose.

## Podsumowanie

Blok renderuj na serwerze, z osobnego loadera przez Varnish i z tagami tylko z `isr-tags.ts` (kubełki `product-<id>`, przy cenach także polecanych produktów, przy stałym N). Liczba żądań wejścia jest pilnowana testem. Błąd bloku łap tylko w jego loaderze, ze świadomie przyjętym brakiem bloku w cache. Nowa ścieżka musi trafić do listy w VCL. Do Twojej decyzji zostają: ceny w bloku, źródło i sposób przeliczania powiązań, zachowanie po błędzie i sposób unieważnienia po zmianie powiązań.
