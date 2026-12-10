# SEO: mapa strony, robots i dane organizacji

Punkt 4 „Zakresu MVP” (SEO sklepu) i sekcja „Sklep: renderowanie i SEO” w `docs/vision.md`. Funkcja obejmuje mapę strony
z katalogu, `robots.txt` i dane strukturalne organizacji na stronie głównej. Pomiar Core Web Vitals przez Lighthouse
w CI, który issue #266 też obejmuje, jest poza zakresem (LIGHTHOUSE, #289).

Issues: #266
Zakres: `apps/api/src/Catalog`, `apps/api/tests/Integration/Catalog`, `apps/api/tests/Unit/Catalog`, `apps/api/config`, `apps/api/bin`, `apps/store/src/api/client.ts`, `infra/varnish`, `infra/garage`, `infra/docker-compose.yml`, `infra/k8s/charts/shop`, `apps/store/src/seo`, `apps/store/src/site.ts`, `apps/store/src/site.test.ts`, `apps/store/src/catalog`, `apps/store/app/page.tsx`, `apps/store/app/page.test.tsx`, `apps/store/app/szukaj/page.test.tsx`, `apps/store/app/layout.tsx`, `apps/store/app/robots.ts`, `apps/store/app/robots.test.ts`, `apps/store/app/sitemap.xml`, `apps/store/app/sitemaps`, `apps/store/scripts/check-dynamic-routes.mjs`, `apps/store/tests/check-dynamic-routes.test.ts`, `apps/store/Makefile`, `.github/workflows/ci.yml`, `e2e/tests/seo.spec.ts`, `apps/api/CLAUDE.md`, `apps/store/CLAUDE.md`, `docs/vision.md`

**Zależności.** Funkcja opiera się na katalogu z PRODUCT-PAGE (#93) i SEARCH (#94) oraz na publikacji i wycofaniu
produktów z CATALOG-ADMIN. Nie zależy od wyglądu sklepu.

## Cel i zakres

- **Mapa strony**: `sitemap.xml` jako indeks map, z mapą stron listingu (`/` i każda kategoria `/<ścieżka>`) oraz
  porcjami map produktów (każdy opublikowany produkt `/p<publicId>-<slug>`). Pliki XML generuje co godzinę komenda API do bucketu
  Garage, a serwuje je Varnish; żadne żądanie nie generuje mapy ani nie czyta bazy, także przy 10 milionach produktów.
- **`robots.txt`**: blokuje strony bez treści do indeksowania (koszyk, kasa, konto, logowanie, route handlery sklepu),
  nie blokuje stron z `noindex, follow` (listing z filtrami, wyszukiwarka), żeby robot widział ich dyrektywę, i wskazuje
  indeks map.
- **Dane strukturalne strony głównej**: JSON-LD `Organization` i `WebSite` na `/`. Nazwa sklepu w jednej stałej.

Poza zakresem:
- wiele języków i `hreflang`, pozycjonowanie treści marketingowych (issue);
- JSON-LD `ItemList` listingu (D4);
- zdjęcia w mapie strony (rozszerzenie `image:`), kolejne strony listingu (`/<n>`, `/<ścieżka>/<n>`) i wyszukiwarka (`/szukaj/<fraza>`) w mapie;
- logo graficzne w `Organization` (marka to znak słowny; D3);
- przełącznik indeksowania środowiska demo (D6): decyzja o indeksowaniu publicznego demo należy do wdrożenia;
- Lighthouse w CI (`@lhci/cli`, mediana z 3 przebiegów, blokuje tylko wynik SEO): LIGHTHOUSE (#289); decyzja
  o blokujących LCP i CLS: #290.

## Decyzje

| ID | Decyzja |
|---|---|
| D1 | Mapa strony to indeks map (`/sitemap.xml`) z mapą listingu (`/sitemaps/listing.xml`) i porcjami produktów (`/sitemaps/products/<klucz>.xml`). Porcja obejmuje N = 10 000 kolejnych `id` wszystkich produktów (opublikowanych i szkiców), więc ma najwyżej N adresów. |
| D2 | Mapę generuje komenda `catalog:sitemap:generate` (CronJob `sitemap-generate` co godzinę, koniec `make seed` i generatora danych demo) do osobnego bucketu Garage `sitemaps`: jedno zapytanie posortowane po `id`, czytane kursorem PostgreSQL partiami (skan sekwencyjny i sortowanie), bez nowego indeksu; porcje tnie generator. Za każdym razem cała mapa; generowanie przyrostowe (zmiany z ostatnich 2 h) i dodatkowe indeksy tylko wtedy, gdy pomiar pokaże, że pełne przejście jest za wolne albo za drogie. Źródłem jest PostgreSQL, nie Elasticsearch: indeks wyszukiwania nie ma szkiców ani produktów wycofanych, a jedno przejście po tabeli trwa przy 10 mln kilkadziesiąt sekund („Pomiar”). |
| D3 || D3 | `Organization`: `name` (nazwa sklepu), `url` (`STORE_URL` ze `/`), bez `logo`, `sameAs` i danych kontaktowych. `WebSite`: `name`, `url`, bez `SearchAction`. Oba tylko na `/`. |
| D4 | Bez JSON-LD `ItemList` na listingu. |
| D5 | `robots.txt`: `Disallow` dla `/cart`, `/checkout`, `/konto`, `/auth/`, `/api/`; reszta dozwolona; linia `Sitemap:` z adresem indeksu. |
| D6 | `robots.txt` i mapa strony są takie same w każdym środowisku (bez przełącznika indeksowania). |
| D7 | `lastmod` produktu to czas ostatniej zmiany produktu w Catalog (`updated_at`); zmiany cen i stanów go nie zmieniają. Listing bez `lastmod`. |
| D8 | Pliki są serwowane bez PHP i Next.js: ingress (Traefik) kieruje `/sitemap.xml` i `/sitemaps/` do Varnisha, a Varnish czyta je z endpointu web Garage (bucket `sitemaps` z dostępem website) i trzyma godzinę z tagiem `sitemap`. Pliki są zapisane jako gzip (`Content-Encoding: gzip`), więc Varnish przechowuje i oddaje skompresowane bajty bez kosztu CPU. Po udanym generowaniu komenda unieważnia w Varnishu wszystkie pliki mapy (tag `sitemap`, także `/sitemap.xml`). |
| D9 | Bez wersjonowania i blokad: każdy plik nadpisuje się atomowo (PUT S3 zastępuje obiekt w całości), indeks zapisuje się na końcu, więc do końca udanego przebiegu obowiązuje poprzedni indeks, a porcje, do których się odwołuje, istnieją. Pliki porcji spoza bieżącego przebiegu usuwa dopiero udany przebieg i tylko te zapisane ponad 3 h przed jego startem; przebieg przerwany błędem zostawia poprzednią mapę w całości. |

## Mapa strony

### Generowanie (API, Catalog)

`catalog:sitemap:generate` (`GenerateSitemapCommand`) woła `SitemapGenerator`, który:

1. zapisuje `sitemaps/listing.xml`: `<STORE_URL>/` i `<STORE_URL>/<path>` każdej kategorii drzewa (wszystkie poziomy,
   kolejność drzewa w głąb, segmenty ścieżki przez `rawurlencode`), bez `lastmod`;
2. czyta wszystkie produkty jednym zapytaniem (`DbalSitemapProductSource`: kursor `SELECT id, public_id, name, status,
   updated_at FROM catalog_product ORDER BY id` w transakcji tylko do odczytu, `cursor_tuple_fraction = 1`, partie po 10 000),
   dzieli je na porcje po N (produkt N + 1 to początek następnej porcji) i zapisuje
   każdą jako `sitemaps/products/<klucz>.xml`: `<STORE_URL>/p<publicId>-<slug>` (slug z nazwy przez `ProductSlug::of()`) z `lastmod` =
   `updated_at` (ISO 8601 z przesunięciem) opublikowanych produktów porcji, rosnąco po `id`; szkice i produkty wycofane
   liczą się do porcji, ale nie trafiają do pliku;
3. zapisuje indeks `sitemap.xml` (`<STORE_URL>/sitemaps/listing.xml`, potem porcje w kolejności `id`), bez `lastmod`;
4. usuwa pliki pod `sitemaps/products/`, których ten przebieg nie zapisał, a które zapisano ponad 3 h przed jego startem (D9);
5. unieważnia mapę w Varnishu (`PURGE` z `xkey-purge: sitemap`, `StorefrontCache::purgeSitemap`).

Porcja `i` obejmuje `id` od swojego początku włącznie (pierwsza: od początku) do początku następnej wyłącznie (ostatnia:
do końca). Przykład: N = 3 i 7 produktów → porcje z produktami 1–3, 4–6 i 7; dokładnie N produktów → jedna porcja.
Klucz (`SitemapChunkKey`: base64url bez dopełnienia z JSON `{"f": id|null, "t": id|null}`) nazywa plik porcji. Pusty
katalog → jedna porcja z obu końcami otwartymi i pustym `urlset`. Produktów się nie usuwa (`ProductStatus`), a nowe `id`
z panelu (UUIDv7) trafiają na koniec, więc granice i adresy porcji są stabilne między przebiegami.

Rozmiar porcji N to parametr kontenera `app.sitemap.chunk_size` (10 000, testy: 3), bucket `app.sitemap_bucket`
(`sitemaps`, testy: `sitemaps-test`), adres sklepu `STORE_URL`. Pamięć przebiegu nie zależy od wielkości katalogu:
w pamięci jest jedna porcja i lista kluczy porcji. Błąd odczytu, zapisu albo unieważnienia kończy komendę kodem różnym
od 0 (CronJob widzi błąd); przerwany przebieg zostawia poprzednią mapę (D9).

Każdy plik: gzip (`gzencode`, poziom 6), `Content-Type: application/xml; charset=utf-8`, `Content-Encoding: gzip`,
`Cache-Control: public, max-age=300`, XML z ucieczką znaków (`&`, `<`, `>`, `"`, `'`).

### Serwowanie

- **Garage**: bucket `sitemaps` (i testowy `sitemaps-test`) zakłada `infra/garage/init.sh`; tylko `sitemaps` ma dostęp
  website, więc endpoint web (`[s3_web]`, port 3902, bucket z nagłówka `Host`) czyta wyłącznie pliki mapy.
- **Varnish** (`infra/varnish/default.vcl`): ścieżki `^/(sitemap\.xml|sitemaps/)` idą do backendu `garage:3902`
  z `Host: sitemaps`, bez query stringu, ciasteczek i `Authorization`, więc każda ścieżka to jeden obiekt niezależnie od
  hosta sklepu i parametrów. Tylko `GET` i `HEAD` (inne metody: 405). 200 → TTL 1 h, grace 24 h, tag `sitemap`; inna
  odpowiedź Garage → TTL 10 s i `Cache-Control: no-store` dla klienta; błąd 5xx albo brak połączenia w odświeżaniu
  w tle zostawia starą kopię. `PURGE` tagu `sitemap` jest miękki (`xkey.softpurge`, tylko ten tag; reszta tagów:
  twarde `xkey.purge`): pliki wygasają, ale zostają w grace, więc pierwsze żądanie po przebiegu dostaje jeszcze
  poprzedni plik i pobiera nowy w tle, a przy niedostępnym Garage Varnish dalej oddaje poprzednią kopię. Klient bez gzip dostaje plik rozpakowany przez Varnisha.
- **Ingress** (chart): na hoście sklepu `/sitemap.xml` (Exact) i `/sitemaps/` (Prefix) idą do usługi `varnish`.
- **Sklep**: bez ingressu (compose, E2E) trasy `app/sitemap.xml/route.ts` i `app/sitemaps/[...path]/route.ts` podają
  plik z Varnisha (`fetchSitemapFile` przez `API_CATALOG_URL`, `src/seo/sitemap.ts`) z jego `Content-Type`
  i `Cache-Control`: 404 Varnisha → 404, inny błąd albo sieć → 503, oba z `Cache-Control: no-store` (503 z wpisem
  w logu). Segment `.`, `..` albo pusty → 404 bez odczytu. Sklep nie buduje XML i nigdy nie wysyła pustej mapy zamiast
  błędu.

Kategorie: istniejący odczyt drzewa (`CategoryRepository`), bez zmian.

## `robots.txt`

`app/robots.ts` (konwencja metadanych Next, `MetadataRoute.Robots`) z wymuszonym renderowaniem przy żądaniu
(`export const dynamic = "force-dynamic"`, tak samo route handlery mapy: `app/sitemap.xml/route.ts`
i `app/sitemaps/[...path]/route.ts`), bo trasa metadanych jest domyślnie
statyczna i utrwaliłaby `STORE_URL` z builda; reguły w `src/seo/robots-rules.ts`. Wynik:

```
User-Agent: *
Disallow: /cart
Disallow: /checkout
Disallow: /konto
Disallow: /auth/
Disallow: /api/

Sitemap: <STORE_URL>/sitemap.xml
```

- Strony z `noindex, follow` (listing z filtrami lub sortowaniem, wyszukiwarka) zostają dozwolone: zablokowany adres
  robot może zindeksować bez treści z linków, a dyrektywy `noindex` nie zobaczy (D5).
- `/cart`, `/checkout` (z `/checkout/confirmation`) i `/konto/…` mają już `noindex`; blokada w `robots.txt` oszczędza
  budżet indeksowania. `/auth/` i `/api/` to route handlery sklepu bez HTML.
- Brak `STORE_URL`: błąd konfiguracji (500).
- Test na buildzie produkcyjnym: `make -C apps/store check-dynamic-routes` (skrypt w kontenerze `store` czyta
  `.next/prerender-manifest.json`) kończy się kodem 1, gdy `/robots.txt`, `/sitemap.xml` albo trasa
  `/sitemaps/…` jest prerenderowana, i kodem 2 bez manifestu albo gdy `STORE_MODE` kontenera nie jest `production`
  (manifest po wcześniejszym buildzie zostaje na bind moucie także w trybie `dev`). CI uruchamia go w jobie
  `e2e` (`STORE_MODE=production`) jako cel `store-dynamic-routes` z listy `CI_AFTER_E2E` (`make/store.mk`), krokiem
  `make ci-after-e2e` po `make e2e`. Testy skryptu: `apps/store/tests/check-dynamic-routes.test.ts`.

## Dane strukturalne strony głównej

`/` dostaje dwa dodatkowe `<script type="application/ld+json">` (ten sam `serializeJsonLd` co strona produktu):

- `{"@context": "https://schema.org", "@type": "Organization", "name": <nazwa sklepu>, "url": "<STORE_URL>/"}`;
- `{"@context": "https://schema.org", "@type": "WebSite", "name": <nazwa sklepu>, "url": "<STORE_URL>/"}`.

Na `/` zawsze, gdy strona pokazuje listing (z wynikami albo pustą listą, także z parametrami filtrów i na kolejnych stronach `/<n>`); nie na
„Nieprawidłowym filtrze” (`noindex`) ani na 404. Nie w kategorii, wyszukiwarce ani na stronie produktu.

Nazwa sklepu to jedna stała `STORE_NAME` (wartość „Worf”) w `apps/store/src/site.ts`. Używają jej tytuły i opisy
w `src/catalog/page-metadata.ts` i `src/catalog/product-metadata.ts`, `title` i `description` w `app/layout.tsx`,
znak słowny w `src/catalog/SiteHeader.tsx` i JSON-LD strony głównej (`src/seo/home-json-ld.ts`).

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| Pusty katalog albo same szkice | jedna porcja; jej mapa to pusty `urlset` (200) |
| Adres porcji bez pliku (zły klucz, bez `.xml`) | Garage 404 → 404 `no-store` |
| Bucket pusty (pierwsze wdrożenie przed pierwszym przebiegiem CronJoba) | `/sitemap.xml` 404 do pierwszego przebiegu (≤ 1 h) |
| Garage niedostępny | Varnish oddaje kopię z cache (także wygasłą, grace 24 h); bez kopii błąd 503 |
| Błąd w trakcie generowania (baza, Garage, Varnish) | komenda kończy się błędem; obowiązuje poprzedni indeks i jego porcje (D9) |
| Brak `STORE_URL` | generowanie i `robots.txt` → błąd konfiguracji |
| Produkt wycofany z publikacji | znika z porcji przy następnym przebiegu (≤ 1 h plus `max-age` klienta 5 min); jego strona to 404 z `noindex` |
| Nowy produkt opublikowany | pojawia się w swojej porcji po tym samym czasie |
| Dwa przebiegi naraz (ręczny i CronJob) | oba piszą te same pliki atomowo; ostatni zapisany indeks jest kompletny (`concurrencyPolicy: Forbid` w CronJobie) |
| Ruch do mapy | Varnish albo Garage; baza i PHP nie biorą udziału |

## Kryteria akceptacji

1. `/sitemap.xml` to poprawny `sitemapindex` z mapą listingu i jedną pozycją na porcję; po `make seed` (około 200
   produktów) jest jedna porcja produktów.
2. `/sitemaps/listing.xml` ma `/` i każdą kategorię drzewa jako `/<ścieżka>`; porcja produktów ma każdy opublikowany
   produkt (`/p<publicId>-<slug>`, `lastmod`) i żadnego szkicu ani wycofanego.
3. Generator dzieli produkty na porcje po N `id` (N = 3 i 7 produktów → porcje 1–3, 4–6, 7; N produktów → jedna
   porcja); porcje są rozłączne i razem obejmują wszystkie opublikowane produkty.
4. Adres porcji bez pliku: 404 `no-store`; błąd Varnisha w sklepie: 503 `no-store`.
5. `/robots.txt` ma dokładnie reguły z D5 i bezwzględny adres indeksu map z `STORE_URL`; na buildzie produkcyjnym
   ani `/robots.txt`, ani trasy mapy nie są prerenderowane (`check-dynamic-routes` w CI).
6. `/` ma JSON-LD `Organization` i `WebSite` z nazwą sklepu (`STORE_NAME`) i `<STORE_URL>/`; kategoria, `/szukaj/<fraza>` i `/p<id>-…`
   ich nie mają; tytuły metadanych i `layout.tsx` biorą nazwę z tej samej stałej.
7. Pliki w buckecie są gzip z nagłówkami z „Generowanie”; indeks zapisuje się po porcjach, a błąd zapisu zostawia
   poprzedni indeks; po udanym przebiegu Varnish dostaje `PURGE` tagu `sitemap`.
8. Varnish trzyma plik mapy godzinę jako jeden obiekt na ścieżkę (bez query, ciasteczek, hosta), nie przepuszcza zapisu
   do Garage, oddaje gzip i unieważnia go miękko tagiem `sitemap`; po unieważnieniu przy błędzie Garage oddaje
   poprzednią kopię, a po jego powrocie nowy plik (testy VCL: `sitemap.vtc`, `sitemap_grace.vtc`).

## Testy

- **API, jednostkowe**: format klucza porcji (`SitemapChunkKeyTest`); `SitemapGeneratorTest` na dublerach: porcje
  i ich XML, pusty katalog, dokładnie N, kolejność listingu, indeks na końcu i unieważnienie, błąd zapisu zostawia
  poprzedni indeks bez unieważnienia, granica usuwania starych porcji (3 h), błąd unieważnienia, ucieczki.
- **API, integracyjne**: `DbalSitemapProductSourceTest` (Postgres: porcje, szkice, następne `id`, pusty katalog);
  `SitemapGenerationTest` (Garage `sitemaps-test`: gzip i nagłówki, lista i usuwanie, komenda na bazie z `PURGE`);
  `HttpStorefrontCacheTest` (`purgeSitemap` tylko w Varnishu, tag `sitemap`).
- **Varnish**: `varnishtest` (`infra/varnish/tests/sitemap.vtc`).
- **Sklep (Vitest)**: `src/seo/sitemap.test.ts` (podanie pliku, 404, 503, segmenty), reguły `robots.txt`, JSON-LD
  `Organization` i `WebSite` na `/`.
- **E2E**: `/robots.txt`, `/sitemap.xml` → mapa listingu i porcja produktów po `make seed` (adres produktu demo jest
  w porcji i otwiera stronę 200), 404 porcji bez pliku, JSON-LD na `/`.
- **Build produkcyjny**: `check-dynamic-routes` w CI (krok `make ci-after-e2e` w jobie `e2e`); testy skryptu pokrywają kod 0, kod 1
  (każda z tras, trasa z parametrami pod `/sitemaps/`, lista wszystkich) oraz kod 2 bez manifestu, przy manifeście bez
  JSON albo bez `routes` i przy `STORE_MODE` innym niż `production`.
- **Chart**: testy `infra/k8s/tests` (CronJob, ingress, polityki sieci, port web Garage).

## Ryzyka i ograniczenia

- Pełny przebieg czyta całą tabelę `catalog_product` raz na godzinę (skan sekwencyjny i sortowanie, przy 10 mln kilka GB
  odczytu) i zapisuje około 1000 plików; czas: „Pomiar”.
- Varnish trzyma pliki mapy w tej samej pamięci (malloc) co odczyty API: przy 10 mln około 1000 plików gzip rzędu
  100 KB każdy; robot czytający całą mapę może wypchnąć część katalogu z cache.
- Produkty demo mają `id` UUIDv5 (losowe), produkty z panelu UUIDv7. Nowy produkt z panelu w katalogu demo trafia do
  środka zakresu i przesuwa późniejsze granice (nowe adresy porcji); poprzednie pliki porcji zostają 3 h (D9).
- Porcja z wieloma szkicami ma mniej niż 10 000 adresów; porcja samych szkiców to pusty `urlset` w indeksie (adresy porcji zostają stałe).
- Po pierwszym wdrożeniu albo odtworzeniu klastra bucket jest pusty: `/sitemap.xml` daje 404 do najbliższego przebiegu
  CronJoba (minuta 20 każdej godziny); wcześniej można uruchomić Job z CronJoba `sitemap-generate`.
- Pierwsze żądanie każdego pliku po przebiegu dostaje jeszcze poprzednią wersję (miękki purge, odświeżenie w tle).
- Transakcja kursora trwa cały przebieg (także zapisy do Garage) i przez ten czas trzyma snapshot, który wstrzymuje
  sprzątanie `catalog_product` przez autovacuum.
- `lastmod` nie odzwierciedla zmian cen i stanów (D7); stronę produktu odświeża i tak purge Varnisha albo koniec TTL.
- Zmiana katalogu trafia do mapy z opóźnieniem do godziny (następny przebieg), bez unieważniania po publikacji.

## Pomiar

Przebieg porównawczy (host obciążony innymi stosami, około 150 kontenerów; bez wniosków o budżecie), 2026-12-04,
lokalny PostgreSQL stosu, kopia bazy z 10 mln syntetycznych produktów (`id` losowe UUID, tabela około 7,1 GB po
`VACUUM`, bez dodatkowych indeksów), pełna komenda `catalog:sitemap:generate -e prod` z zapisem 1001 porcji do Garage
i purge Varnisha:

| Wariant odczytu | Czas pełnego przebiegu |
|---|---|
| zapytanie zakresu na porcję (`WHERE id >= :from ORDER BY id LIMIT N + 1`, indeks klucza głównego) | 678,6 s |
| jedno zapytanie `ORDER BY id` przez kursor (skan sekwencyjny i sortowanie) | 35,4 s i 36,5 s |

Samo zapytanie posortowane (`EXPLAIN ANALYZE`) trwa 4,5 s. Wariant zakresowy czyta stertę w kolejności losowych UUID
(odczyt strony na wiersz), stąd różnica. Przy 36 s co godzinę generowanie przyrostowe, Elasticsearch ani dodatkowy
indeks nie są potrzebne (D2).
