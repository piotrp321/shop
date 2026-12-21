# PRODUCT-PAGE: strona produktu i cache katalogu w Varnishu

Punkt 4 „Zakresu MVP” z `docs/vision.md`: strona produktu w sklepie (SEO) i Varnish przed publicznymi
endpointami katalogu z unieważnianiem po tagach (xkey) po zdarzeniach domenowych. Cache HTML stron sklepu (TTL, grace,
awaria, unieważnianie listingów): `docs/features/frontend-cache/spec.md`.

Issues: #93
Zakres: `apps/api/src/Catalog`, `apps/api/src/Pricing`, `apps/api/src/Inventory`, `apps/api/src/Shared`, `apps/api/src/Cart/UI/Http/ProductOffersController.php`, `apps/api/src/Cart/Infrastructure/Catalog`, `apps/api/src/Review/Infrastructure/Catalog`, `apps/api/tests`, `apps/api/config`, `apps/api/openapi.json`, `apps/store/src/api/schema.d.ts`, `apps/store/src/catalog`, `apps/store/src/api/client.ts`, `apps/store/app`, `infra/docker-compose.yml`, `infra/scripts/init-env.sh`, `Makefile`, `.github/workflows/ci.yml`, `e2e/tests/price-change.spec.ts`, `e2e/tests/stock-receipt.spec.ts`, `e2e/tests/product-data.spec.ts`, `e2e/support`, `infra/varnish`, `docs/vision.md`, `CLAUDE.md`, `apps/api/CLAUDE.md`, `apps/store/CLAUDE.md`, `docs/features/variants/spec.md`, `docs/features/cart/spec.md`, `docs/features/pricing/spec.md`, `docs/features/inventory/spec.md`, `docs/features/walking-skeleton/spec.md`

Funkcja opiera się na wariantach produktu w Catalog i na ofercie produktów `GET /api/v1/product-offers` w Cart
(`docs/features/variants/spec.md`).

## Cel i zakres

- Strona `/p<publicId>-<slug>` w sklepie: marka, nazwa, ścieżka kategorii, zdjęcia, krótki opis, cena, dostępność, wybór wariantu
  z kodem produktu i EAN, dodanie do koszyka, sekcje „Opis” i „Parametry”. HTML renderuje serwer przy żądaniu, a cache'uje go Varnish (`docs/features/frontend-cache/spec.md`); metadane, adres kanoniczny i JSON-LD `Product`
  oraz `BreadcrumbList`.
- Kafelek listy prowadzi do strony produktu.
- Varnish (usługa w `infra`) przed publicznymi `GET` katalogu: `/api/v1/products`, `/api/v1/products/{publicId}`,
  `/api/v1/product-views/{publicId}`, `/api/v1/categories`, `/api/v1/product-offers`. Odpowiedzi mają jawny `Cache-Control` i tagi xkey.
- Zmiana ceny wariantu (Pricing) i poziomu dostępności wariantu (Inventory) publikuje zdarzenie domenowe; konsument
  po zapisie dokumentu produktu do indeksu unieważnia w Varnishu odpowiedzi API i HTML strony z tagiem produktu.
  Edycja, publikacja i wycofanie produktu (`ProductChanged`, CATALOG-ADMIN) unieważniają tak samo tag produktu i tag
  jego strony `product-page-<publicId>` (strona 404 numeru odwiedzonego przed publikacją).
- Szkic (produkt nieopublikowany) nie ma strony: `GET /api/v1/products/{publicId}` szkicu to 404 jak nieznany numer.
- `make seed` kończy się pełnym unieważnieniem Varnisha (tag `catalog`).

Poza zakresem:
- biblioteka karuzeli, lupa i powiększenie gestem szczypnięcia (galeria z powiększeniem jest zrobiona, patrz „Galeria”);
- wyszukiwarka i filtry (SEARCH #94);
- tagi i unieważnianie po zmianie kategorii: kategorie powstają tylko w danych demo (`make seed` z pełnym
  unieważnieniem); listingi kategorii unieważnia dopiero zmiana produktu (`docs/features/frontend-cache/spec.md`, F9);
- `sitemap.xml`, `robots.txt`, JSON-LD `Organization`, pomiar Lighthouse w CI;
- zdjęcia per wariant (decyzja E2 VARIANTS);
- adres wariantu w URL (`?variant=`);
- Varnish w panelu „Stan systemu” (dashboard).

## Decyzje

| # | Decyzja |
|---|---|
| P1 | Wybór wariantu na stronie: osobny wybór wartości dla każdej osi (np. „Kolor”, potem „Rozmiar”); dostępność wartości liczona hierarchicznie w kolejności osi (oś liczy się względem wyborów na osiach wcześniejszych, zmiana wcześniejszej osi czyści niezgodne wybory późniejszych); wybranej wartości nie da się odznaczyć, można wybrać inną. |
| P2 | Bez wyboru domyślnego (jak D8 VARIANTS), z wyjątkiem: produkt, który ma dokładnie jeden wariant możliwy do kupienia, ma go wybranego od razu (także gdy ma więcej wariantów). |
| P3 | „Do koszyka” dodaje 1 sztukę wybranego wariantu (jak kafelek); ilość zmienia się w koszyku. |
| P4 | Wszystkie zdjęcia produktu w kolejności z API w galerii (pasek przewijany poziomo, miniatury, powiększenie); pierwsze jest główne (`priority`). Szczegóły: „Galeria”. |
| P5 | Po purge pierwszy odwiedzający dostaje już nową stronę: PURGE usuwa obiekt HTML i obiekty API jednym żądaniem, więc następne wejście renderuje stronę od nowa z danych po zmianie; sprawdza to E2E. |
| P6 | Produkt bez wariantu możliwego do kupienia: „Niedostępny”, bez ceny, wyboru i przycisku (jak E3). |
| P7 | Błąd oferty na stronie produktu to błąd renderu (500), którego Varnish nie zapisuje (podaje stary obiekt albo 503), nie strona bez ceny. |
| A1 | Sklep czyta katalog przez Varnish pod osobnym adresem (`API_CATALOG_URL`); koszyk, checkout i logowanie idą do API bezpośrednio. |
| A2 | Tagi i purge bez FOSHttpCacheBundle: własny nagłówek `xkey` i własny klient purge (bez nowych zależności PHP). Varnish z `vmod_xkey`; `PURGE` wymaga sekretu, nie tylko adresu z ACL. |
| A3 | Zdarzenia przez istniejący outbox: `VariantPriceChanged` przy każdym zapisie ceny; `StockLevelChanged` tylko przy zmianie poziomu dostępności wariantu; oba ze źródłem zmiany, a zdarzenia ze źródła `seed` nie unieważniają cache (robi to `purge-all`). |
| A4 | Konsumenci w `Infrastructure` contextu, który publikuje zdarzenie: handlery odświeżające indeks (`RefreshProductOnPriceChange`, `RefreshProductOnStockLevelChange`, `ReindexProductOnPromotionChange`, `IndexProduct`) po zapisie do indeksu wołają port `StorefrontCatalogCache`; ponowienia Messengera, obsługa idempotentna. Unieważnienie produktu obejmuje stronę produktu i obiekty API z jego tagiem; listingi kategorii w oknie 30 s (F8, F9). |
| A5 | E2E: przeglądarkowe testy sięgają sklepu bez cache (`STORE_PORT`), testy cache Varnisha pod `http://varnish` w sieci compose; działają w trybie `dev` i `production`. |
| A6 | Sklep nie ma własnego cache stron ani danych: Varnish jest jedynym cache HTML (`docs/features/frontend-cache/spec.md`). Redis sesji i limiterów (`REDIS_URL`) zostaje `noeviction` i nie trzyma cache. |

## Przepływ danych

```
przeglądarka → Varnish (HTML stron katalogu) → sklep (Next.js, render przy żądaniu) → Varnish (API_CATALOG_URL) → API
                                                 │ koszyk, logowanie → API (API_INTERNAL_URL)
panel → API: zmiana ceny / stanu / promocji / edycja produktu → outbox → RabbitMQ → handler (worker):
        1. zapis dokumentu produktu do indeksu
        2. PURGE xkey product-<productId> product-page-<publicId> w Varnishu (port 8090): obiekty API i HTML strony produktu
        3. po 30 s drugi PURGE; listingi kategorii produktu w oknie 30 s
```

## Tagi i nagłówki cache (API)

- Słownik tagów Varnisha: `catalog` (każda odpowiedź katalogu i każda strona katalogu), `pages` (każda strona HTML),
  `product-<productId>` (UUID małymi literami) dla każdego produktu, którego dane zawiera odpowiedź API,
  `product-page-<publicId>` (numer publiczny produktu) dla odpowiedzi 404 szczegółów i strony produktu, `category-<id>`
  dla listy API z filtrem kategorii oraz `listing-<ścieżka>`, `home` i `search` dla HTML (tagi HTML liczy VCL z adresu,
  `docs/features/frontend-cache/spec.md`, F7).
- Nazwy tagów buduje jedna klasa w `Shared_Infrastructure` (`CacheTags`: `product(id)` z UUID małymi literami,
  `productPage(publicId)` tylko dla liczby od 1 do 2^53 - 1, inna to wyjątek, i stała `catalog`); używają jej
  nagłówki odpowiedzi i `StorefrontCache` (`invalidateTags(tags)`, `purgeTags(tags)`, `purgeAll()` dla tagu `catalog`
  i `purgePages()` dla tagu `pages`), konsumenci nie składają napisów, więc nagłówek i purge nie mogą się rozjechać.
- Nagłówek odpowiedzi `xkey: <tag> <tag> …` (spacje). Ustawia go mały serwis tagów w `Shared_Infrastructure`
  (A2), wołany z kontrolerów. Varnish usuwa nagłówek przed wysłaniem odpowiedzi.

| Endpoint | `Cache-Control` | Tagi |
|---|---|---|
| `GET /api/v1/products` | `public, max-age=60` (bez zmian) | `catalog`, `product-<id>` każdego produktu strony, `category-<id>` przy filtrze kategorii |
| `GET /api/v1/categories` | `public, max-age=60` (bez zmian) | `catalog` |
| `GET /api/v1/products/{publicId}` 200 | `public, max-age=60, s-maxage=3600` | `catalog`, `product-<id>` |
| `GET /api/v1/products/{publicId}` 404 | `public, max-age=60` | `catalog`, `product-page-<publicId>` (numer do 2^53 - 1; większy: tylko `catalog`) |
| `GET /api/v1/product-offers` 200 | `public, max-age=60, s-maxage=3600` | `catalog`, `product-<id>` każdego żądanego id |
| `GET /api/v1/product-views/{publicId}` 200 | `public, max-age=60, s-maxage=3600` | `catalog`, `product-<id>` |
| `GET /api/v1/product-views/{publicId}` 404 | `public, max-age=60` | `catalog`, `product-page-<publicId>` (jak szczegóły) |

- `s-maxage=3600` to siatka bezpieczeństwa dla zmian bez zdarzenia (np. koniec okresu stawki VAT, utracone
  unieważnienie) w odpowiedziach API. Zmiany ze zdarzeniem są widoczne po purge, bez czekania na TTL.
- Odpowiedzi 400, 401 i 503 tych endpointów nie są cache'owane (`no-store`).

## Catalog: szczegóły produktu

- Zapytanie `GetProductByPublicId(publicId)` (`query.bus`, DBAL, odczyt z PostgreSQL, nie z Elasticsearch) → `ProductDetails`
  albo `null`:
  `{id, publicId, slug, name, shortDescription, brand, description, parameters: [{name, value}], breadcrumb: [{id, name, path}], images: [ImageView],
  zoomImages: [ZoomImageView], variantAxes: [string], variants: [{variantId, label, values: [string], sku, ean, gtin}]}`.
  - `brand`, `description` (zwykły tekst, akapity rozdzielone pustym wierszem), `parameters` (w kolejności prezentacji)
    i `sku`, `ean`, `gtin` wariantu są puste, gdy produkt albo wariant ich nie ma; `gtin` to `ean`, gdy jest globalnym
    numerem towaru, a puste dla numeru obiegu ograniczonego (reguły i pola: `docs/features/product-data/spec.md`).
  - `breadcrumb`: ścieżka od korzenia do kategorii głównej produktu (`ProductCategories::main`), z `CategoryPath`;
    `path` elementu to slugi kategorii od korzenia do niego połączone `/` (jak `path` w drzewie kategorii).
  - `images`: wszystkie zdjęcia produktu w kolejności pozycji (0–10), w rozmiarze `product`.
  - `zoomImages`: te same zdjęcia w tej samej kolejności i liczbie (produkt bez zdjęć: pusta lista), w rozmiarze `zoom`,
    zbudowane z tych samych kluczy i opisów, bez dodatkowego odczytu. `ZoomImageView` to `{alt, size, variants}` bez
    `aspectRatio` (schemat OpenAPI `ZoomImage`).
  - `variants` w kolejności pozycji; `label` z `ProductVariant::label()`, `values` w kolejności osi.
  - `publicId` to niezmienny numer produktu nadany przez bazę; `slug` liczy `ProductSlug::of()` z bieżącej nazwy (nie
    jest zapisany), adres strony produktu to `/p<publicId>-<slug>`.
- Rozmiar `product` (karta produktu) w `ImageSize`: 1:1, szerokości 640, 960, 1280, 1600, WebP, `fill`, `sm`.
- Rozmiar `zoom` (powiększenie): całe zdjęcie bez przycinania (`fit`), bez stałych proporcji (wysokość wynika z
  szerokości, w adresie imgproxy `rs:fit:<szerokość>:0`), szerokości 1280, 1920, 2560, WebP, bez powiększania ponad oryginał.
- `GET /api/v1/products/{publicId}` (`Catalog_UI`, `PUBLIC_ACCESS`; wymaganie trasy `[1-9][0-9]{0,15}`, inny segment
  to 404 routera bez cache): 200 `ProductDetails` opublikowanego produktu; szkic, nieznany numer albo numer powyżej
  2^53 - 1: ta sama odpowiedź 404 „Produkt nie istnieje.” (problem details). Nagłówki z tabeli wyżej: 200 ma tagi
  `catalog` `product-<id>`, 404 numeru do 2^53 - 1 dodatkowo `product-page-<publicId>`, więc publikacja produktu
  z tym numerem usuwa zapamiętane 404. Kontrakt w `openapi.json`, klient sklepu wygenerowany.

- `GET /api/v1/product-views/{publicId}` (Catalog, `PUBLIC_ACCESS`; to samo wymaganie trasy co szczegóły): jedna
  odpowiedź dla strony produktu `{details, offer, reviews}`, czyli ciała `GET /api/v1/products/{publicId}`, elementu
  `GET /api/v1/product-offers` tego produktu (z ceną Omnibus promocji) i pierwszej strony `GET /api/v1/products/{productId}/reviews`.
  Kontroler Catalog bierze ofertę i opinie przez porty `ProductPageOffers` i `ProductPageReviewsSource` (Catalog_Application,
  własne widoki `ProductPage*`), a adaptery `QueryBusProductPageOffers` (Cart_Infrastructure, `GetProductOffers`) i
  `QueryBusProductPageReviews` (Review_Infrastructure, `GetProductReviews`) pytają `query.bus`, bo Catalog nie zależy od
  Cart ani Review; `ProductPageJson` serializuje je do schematów `ProductOfferResponse` i `ProductReviews` (`$ref` w
  `openapi.json`), więc ciało każdej części jest to samo co w jej własnym endpoincie (test porównuje je wprost, także z promocją i opinią).
  Odpowiedź ma tagi `catalog` `product-<id>` jak szczegóły, oferta i opinie, więc zmiana ceny, stanu, produktu albo ocen purge'uje ją tak samo jak je (świeżość bez zmian); 404 jak szczegóły. Nieoczekiwany brak oferty
  opublikowanego produktu to 500, którego Varnish nie zapisuje. Trzy osobne endpointy zostają: oferta służy listom,
  półce „Podobne” i BFF, opinie kolejnym stronom („Pokaż więcej”).

## Pricing: zdarzenie zmiany ceny

- `VariantPriceChanged {variantId, occurredAt}` (`Pricing_Domain`, `DomainEvent`) rejestruje agregat `VariantPrice`
  przy każdej zapisanej zmianie: nowa cena, `changeGross`, `reprice` (zmiana z panelu, seed, przeliczenie po zmianie klasy).
- Zdarzenie niesie też źródło zmiany (`PriceChangeSource`: `staff`, `seed`, `tax_reconciliation`).
- Publikuje je `DoctrineVariantPriceRepository::save` (outbox) w tej samej transakcji co zapis ceny i historii, jedno
  zdarzenie na zapis. To jedno miejsce obejmuje każdą ścieżkę zapisu, także przeliczenie po zmianie klasy, które woła `save` bez
  `command.bus`. Zapis odrzucony (konflikt wersji, rollback) nie zostawia zdarzenia w outboxie.

## Inventory: zdarzenie zmiany poziomu dostępności

- `StockLevelChanged {variantId, level, occurredAt}` (`Inventory_Domain`) rejestruje `StockItem`, gdy operacja
  (przyjęcie, korekta, rezerwacja, zwolnienie, zatwierdzenie) zmienia `AvailabilityLevel::of(available)` wariantu.
  Operacja bez zmiany poziomu nie publikuje zdarzenia (zatwierdzenie rezerwacji nie zmienia `available`).
  `level` to poziom po zmianie. Poziom w pełni opisuje to, co widzi sklep: `purchasable` wymaga `available > 0`,
  czyli poziomu innego niż `out_of_stock`.
- Zdarzenie niesie też źródło zmiany (`StockChangeSource`: `staff`, `seed`, `system`).
- Publikuje je `DoctrineStockItemRepository::save` (outbox na tym samym połączeniu DBAL) w transakcji `command.bus`,
  razem z zapisem stanu i ruchów; rollback (także do savepointu przy zagnieżdżonym dispatchu) wycofuje je razem ze
  zmianą stanu.

## Unieważnianie (konsumenci zdarzeń)

- `StorefrontCache` w `Shared_Infrastructure` (interfejs; implementacja `HttpStorefrontCache`): `invalidateTags(tags)`
  (co najmniej jeden tag z alfabetu `CacheTags`, inaczej wyjątek bez żadnego żądania) wysyła `PURGE` z nagłówkami
  `xkey-purge: <tagi>` i `X-Purge-Token: <VARNISH_PURGE_SECRET>` na port 8090 Varnisha (twarde usunięcie, `xkey.purge`,
  nie `softpurge`, żeby regenerowana strona nie dostała starej odpowiedzi), częściami, w których nagłówek mieści się
  w 4 KB (tag powtórzony wysyła raz), a po 30 s powtarza purge (`PurgeStorefrontTags` na transporcie `scheduled`, F8).
  Błąd (status inny niż 200, sieć, timeout) to wyjątek; limit czasu żądania Varnisha 5 s.
- Konsumenci (transport `events`, idempotentni, A4); każdy unieważnia po zapisie dokumentu do indeksu przez
  `StorefrontCatalogCache::invalidateProducts` (purge `product-<id>` od razu i po 30 s, listingi kategorii w oknie 30 s):
  - `Pricing_Infrastructure` (`RefreshProductOnPriceChange`): `VariantPriceChanged` (wsadowo, do 100 zdarzeń) →
    `productId` z Catalog `GetVariants` (jedno zapytanie), odświeżenie dokumentów, jedno unieważnienie produktów wsadu;
    wariant nieznany Catalogowi: nic do unieważnienia, zdarzenie obsłużone.
  - `Inventory_Infrastructure` (`RefreshProductOnStockLevelChange`): `StockLevelChanged` → to samo.
  - `Pricing_Infrastructure` (`ReindexProductOnPromotionChange`): `PromotionPricesChanged` (granica okresu promocji
    albo przesunięty koniec aktywnej, jedno na produkt; wsadowo, do 100 zdarzeń) → reindeks i unieważnienie produktów
    ze zdarzeń, bez pytania Catalog.
  - `Catalog_Application` (`IndexProduct`): integracyjne `ProductChanged` (edycja, publikacja, wycofanie) → reindeks
    i unieważnienie `product-<productId>` i `product-page-<publicId>` (numer czytany z bazy po id) oraz kategorii
    produktu, także tych, które opuścił.
  - Zdarzenie ze źródła `seed` konsument potwierdza bez unieważnienia (A3): seed kończy się `purge-all`, a ok. 2 tys.
    wywołań HTTP po każdym `make seed` opóźniałoby zdarzenia testów E2E w kolejce jednego workera.
- Dostarczenie: istniejący outbox. Wiersz outboxu powstaje w transakcji zapisu ceny albo stanu i jest widoczny dla
  workera dopiero po jej commicie; wycofana transakcja nie zostawia zdarzenia. Worker przekazuje go do RabbitMQ
  (ponowienia transportu `outbox`: 200 prób, najwyżej co 60 s, około 3 godzin), a konsument czyta z transportu `events`. Unieważnienie nigdy nie startuje przed
  commitem zmiany, więc regenerowana strona czyta już nowe dane.
- Ponowienia: wyjątek konsumenta (Varnish niedostępny, status inny niż 200, timeout) to ponowienie
  Messengera (transport `events`: 10 prób po 1, 3, 9, 27, 81 i 243 s, potem cztery razy po 300 s, razem około 26 minut), potem `failed` (`messenger:failed:retry`). Do udanego
  ponowienia dane są najwyżej tak stare jak TTL obiektu w Varnishu.
- Idempotencja: purge tagu nie zależy od stanu ani od liczby powtórzeń. Powtórzone, spóźnione albo
  przestawione zdarzenie powoduje najwyżej dodatkowe odświeżenie z bieżących danych (wyjątek: wyścig w „Ryzykach”).
- Zakres: tag `product-<id>` mają szczegóły produktu, oferta (`/api/v1/product-offers`, także oferta strony listy
  z wieloma produktami), strona listy produktów w API i HTML strony produktu (przez `product-page-<publicId>` i ofertę).
  Purge tagu usuwa więc z Varnisha każdą odpowiedź API, w której produkt występuje. HTML listingów nie ma tagów
  produktów: unieważniają je tagi kategorii w oknie 30 s (`docs/features/frontend-cache/spec.md`, F9).
- Komenda `bin/console storefront:cache:purge-all` (`Shared_UI`) unieważnia tag `catalog` (cały cache API i HTML),
  z `--pages` tag `pages` (sam HTML). Woła ją `make seed` na końcu, a po wdrożeniu Job `purge-caches` z `--pages`.
  Próbuje do 5 razy co 5 s (startujący Varnish). Kod wyjścia 0 – gotowe, 2 – błąd po ostatniej próbie (np. niedostępny
  Varnish), z komunikatem.

## Varnish (`infra/varnish`)

- Usługa `varnish` w `infra/docker-compose.yml`: oficjalny obraz `varnish` z przypiętą wersją (gałąź 9.x). Obraz od
  wersji 7.1 zawiera zestaw varnish-modules, w tym `vmod_xkey`. VCL importuje `xkey`, więc obraz bez modułu kończy
  się błędem kompilacji VCL przy starcie. Healthcheck, bez portu na hoście
  (tylko sieć compose), backend `api:80`. Plik `infra/varnish/default.vcl`.
- `PURGE` ma cztery zabezpieczenia: Varnish nie ma portu na hoście; osobny port 8090 (gniazdo `purge`), który
  przyjmuje tylko `PURGE` (w klastrze NetworkPolicy wpuszcza na niego tylko pody API, workerów i jobów); ACL (prywatne
  zakresy RFC 1918 i `localhost`, bo podsieć compose różni się między projektami; to tani dodatek, nie zabezpieczenie);
  nagłówek `X-Purge-Token` równy sekretowi `VARNISH_PURGE_SECRET`. Realnie chronią osobny port i token. VCL czyta sekret przez `std.getenv("VARNISH_PURGE_SECRET")` (standardowe polecenie obrazu,
  statyczny `default.vcl`); brak albo pusty sekret: `vcl_init` kończy się `fail`, kontener nie startuje (sprawdza
  to `init_secret.vtc`).
- VCL stron HTML sklepu (rodzaje stron, normalizacja adresu, TTL, grace, awaria): `docs/features/frontend-cache/spec.md`.
  Dla odczytów API VCL dokłada do wbudowanego VCL Varnisha tylko: `PURGE`, listę ścieżek, usuwanie `xkey` i `X-Cache`, oraz
  `default_ttl = 0` (`-t 0`) dla odpowiedzi bez `Cache-Control`. `pass` przy `Authorization` i `Cookie` oraz TTL
  z `s-maxage`/`max-age` daje wbudowany VCL; własny `vcl_recv` nie robi `return (hash)` przed jego sprawdzeniami.
- Zachowanie VCL:
  - `PURGE` z adresu w ACL i z poprawnym `X-Purge-Token`: z `xkey-purge` usuwa obiekty z tagami (`xkey.purge`)
    i odpowiada 200 z liczbą usuniętych; spoza ACL albo bez tokenu lub ze złym tokenem 403, bez `xkey-purge` 400;
    `PURGE` nigdy nie trafia do API;
  - `GET`/`HEAD` bez `Authorization` i bez `Cookie`, na ścieżce z listy (`/api/v1/products`, `/api/v1/products/*`,
    `/api/v1/categories`, `/api/v1/product-offers`, `/api/v1/product-views/*`): cache po pełnym URL (z query); każde inne żądanie: `pass`;
  - TTL wyłącznie z `Cache-Control` API (`s-maxage`, potem `max-age`); `private`, `no-store` albo brak nagłówka:
    bez cache;
  - przed wysłaniem usuwa `xkey`, dodaje `X-Cache: HIT|MISS`.
- Testy VCL: `varnishtest` (pliki `.vtc` w `infra/varnish/tests`) uruchamiane przez `make test` i w CI: cache
  i HIT, `pass` przy `Authorization`, `Cookie`, `POST` i ścieżce spoza listy, brak cache bez `Cache-Control`
  i przy `private`/`no-store`, purge po tagu (usuwa tylko obiekty z tagiem), odrzucony `PURGE` spoza ACL (konkretny
  adres spoza zakresów), bez tokenu i ze złym tokenem, brak `xkey` w odpowiedzi.

## Sklep (`apps/store`)

### Adresy API

- `API_CATALOG_URL` (`http://varnish`): odczyty katalogu (lista, kategorie, oferty, szczegóły produktu).
  `API_INTERNAL_URL` (`http://api`) bez zmian dla koszyka, logowania i scalania (A1).

### Strona `/p<publicId>-<slug>`

- Render przy żądaniu (`dynamic = "force-dynamic"` w głównym layoucie), bez `generateStaticParams` i prerenderu
  produktów. HTML nie zależy od sesji: licznik koszyka i konto ładują Client Components, więc Varnish może go
  zapisać dla wszystkich.
- Dane: `GET /api/v1/product-views/{publicId}` (szczegóły, oferta i opinie w jednym odczycie) przez
  `API_CATALOG_URL`, wspólne dla `generateMetadata` i strony (`React.cache`). Numer spoza `[1-9][0-9]{0,15}` to
  strona 404 bez odczytu API. Slug inny niż bieżący (także brak) daje 308 na adres kanoniczny
  `/p<publicId>-<slug>` (bez cache). Odczyty nie trafiają do data cache Next (`no-store`); cache jest w Varnishu. Layout czyta też drzewo
  kategorii dla menu działów w nagłówku (`GET /api/v1/categories`); gdy odczyt zawiedzie, render kończy się
  wyjątkiem (500), którego Varnish nie zapisuje.
- 404 API → `notFound()` (strona 404 z `noindex`). Inny błąd odczytu (status, sieć, nieoczekiwana
  treść szczegółów, oferty albo opinii) → wyjątek (P7): Varnish nie zapisuje odpowiedzi 500 i podaje ostatni zapisany obiekt strony (grace do 1 h)
  albo 503 (`docs/features/frontend-cache/spec.md`, F6); następne wejście renderuje stronę od nowa.
- Treść (tokeny i komponenty shadcn/ui, wygląd: `docs/features/store-design/spec.md`; na desktopie galeria obok danych, na telefonie nad danymi):
  - ścieżka: „Wszystkie produkty” › kategorie z `breadcrumb`, linki `/<ścieżka>` (`path` elementu);
  - marka (`brand`, zwykły tekst) nad nazwą, gdy niepusta; `h1` z nazwą, galeria zdjęć (`ProductGallery`, P4; patrz
    „Galeria”; produkt bez zdjęć: `PhotoPlaceholder` jak na kafelku, bez powiększenia), krótki opis;
  - cena i dostępność: bez wyboru „od X zł” (gdy `hasPriceRange`) albo „X zł” i etykieta `level` produktu; po
    wyborze wariantu jego cena i etykieta `level`;
  - cena promocyjna i Omnibus (`docs/features/promotions/spec.md`, Q11): cena jest zawsze skuteczną ceną z API
    (`fromGross` albo `gross` wariantu), bez przekreślonej ceny katalogowej. Oznaczenie „Promocja” pojawia się zawsze
    razem z linią „Najniższa cena z 30 dni przed obniżką: X zł” (`lowestPriorGross` sformatowane `formatPrice`), jako
    tekst, nie tylko kolor (`PromotionNotice`). Bez wyboru wariantu pokazuje je oferta `fromPromotion` (promocja
    wariantu ceny „od”), po wyborze wariantu jego `promotion`, z jego `lowestPriorGross`; wariant bez promocji nie ma
    ani oznaczenia, ani linii. `lowestPriorGross = null` (albo brak `fromPromotion`) pokazuje cenę promocyjną bez
    oznaczenia i bez linii;
  - wybór wariantu (Client Component, P1): dla każdej osi lista wartości w kolejności pierwszego wystąpienia
    w wariantach; dostępność wartości liczona hierarchicznie, w kolejności osi:
    - pierwsza oś: wartość jest wyłączona (z dopiskiem „niedostępny”) tylko wtedy, gdy żaden wariant możliwy do
      kupienia jej nie ma;
    - każda kolejna oś: wartość jest wyłączona, gdy żaden wariant możliwy do kupienia nie ma jej razem z wartościami
      wybranymi na osiach wcześniejszych (wybory na osiach późniejszych się nie liczą);
    - oś późniejsza jest wyłączona, dopóki nie wybrano wartości wszystkich osi wcześniejszych;
    - zmiana wartości osi czyści wybory na osiach późniejszych, które stały się z nią niezgodne (cena i przycisk
      wracają wtedy do stanu bez pełnego wyboru); wybór nie może się zablokować, bo pierwszą oś zawsze da się zmienić
      na każdą wartość możliwą do kupienia;
    - kliknięcie wybranej wartości niczego nie zmienia (bez odznaczania, P1);
    „Do koszyka” (`AddToCartButton`) aktywne po wybraniu wartości wszystkich osi, dodaje 1 sztukę (P3);
  - produkt z dokładnie jednym wariantem możliwym do kupienia (spośród wielu): ten wariant jest wybrany od
    pierwszego renderu (wartości jego osi zaznaczone, jego cena i poziom, przycisk aktywny); inne wartości są
    dostępne według reguły wyżej (P2);
  - produkt z jednym wariantem: wartości osi jako tekst (bez wyboru), przycisk dodaje ten wariant;
  - produkt bez wariantu możliwego do kupienia (`fromGross = null`): „Niedostępny”, bez ceny, wyboru i przycisku (P6);
  - wariant ze szczegółów, którego nie ma w ofercie, jest niemożliwy do kupienia;
  - „Kod produktu: <SKU>” i „EAN: <EAN>” (`VariantCodes`) pod wyborem wariantu, każdy tylko gdy niepusty: dla produktu
    z jednym wariantem zawsze, także niedostępnego (`fromGross = null`, bez wyboru), dla produktu z wieloma wariantami
    po wybraniu wariantu (także wybranego od pierwszego renderu jako jedyny możliwy do kupienia: stan początkowy
    zależy tylko od danych, więc HTML jest taki sam dla każdego). EAN jest pokazany bez oceny, także numer obiegu
    ograniczonego, który nie ma `gtin`;
  - pod zdjęciami i danymi zakupu, na całą szerokość: sekcja „Opis” (`h2`, `ProductDescription`: akapity z pustego
    wiersza, pojedynczy koniec wiersza to złamanie wiersza, tekst dosłownie, bez interpretacji znaczników i bez
    `dangerouslySetInnerHTML`) i sekcja „Parametry” (`h2`, lista opisowa `dl` nazwa–wartość w kolejności z API,
    `ProductParameters`); każda tylko wtedy, gdy ma treść (opis z samych białych znaków API oddaje jako pusty).
    Produkt bez marki, opisu, parametrów i kodów nie ma na karcie tych elementów ani sekcji „Opis” i „Parametry”. 375 px bez poziomego przewijania strony.
  Front niczego nie liczy poza dopasowaniem wybranych wartości do wariantu: ceny, poziomy i `purchasable` z oferty.
- Metadane (`generateMetadata`): tytuł `<nazwa> | Worf`, opis = krótki opis, kanoniczny `<STORE_URL>/p<publicId>-<slug>`,
  Open Graph: tytuł, opis, obraz = pierwsze zdjęcie w największej szerokości (bez zdjęć: bez obrazu).
- JSON-LD (`<script type="application/ld+json">`; każdy znak `<` w treści zakodowany jako ucieczka Unicode U+003C,
  jak w przewodniku JSON-LD Next.js):
  - `Product`: `name`, `brand` (`{"@type": "Brand", "name": …}`, tylko przy niepustej marce), `description` (krótki
    opis, nie długi), `image` (największa szerokość każdego zdjęcia), `url` (kanoniczny), `offers`:
    `Offer` dla każdego wariantu z ceną (`gross` ≠ `null`): `name` = etykieta, `sku` z pola `sku` i `gtin` z pola `gtin`
    szczegółów (każde tylko przy niepustym polu; sklep nie ocenia kodu EAN, więc numer obiegu ograniczonego, który ma
    puste `gtin`, nie trafia do danych strukturalnych), `price` (złote z groszy, kropka
    dziesiętna), `priceCurrency: PLN`, `availability` (`in_stock` → `InStock`, `low_stock` → `LimitedAvailability`,
    `out_of_stock` → `OutOfStock`), `url`. `price` to cena skuteczna z API (przy promocji cena promocyjna); wariant
    w promocji ma też `priceValidUntil`: data `YYYY-MM-DD` chwili `endsAt − 1 s` w strefie `Europe/Warsaw` (promocja
    trwa do chwili przed `endsAt`, więc koniec o 00:00 czasu warszawskiego daje poprzedni dzień); to formatowanie
    daty z API, nie logika cenowa. Wariant bez promocji nie ma `priceValidUntil`;
  - `BreadcrumbList`: „Wszystkie produkty” i kategorie ścieżki z bezwzględnymi adresami `/<ścieżka>`.
- Kafelek listy: nazwa to jedyny link do `/p<publicId>-<slug>`, którego obszar obejmuje też zdjęcie; reszta kafelka bez zmian.

### Cache stron

Cache HTML strony produktu (TTL 24 h, grace, awaria, unieważnianie) opisuje `docs/features/frontend-cache/spec.md`.
Sklep nie ma własnego cache stron ani danych, więc nie rewaliduje niczego: unieważnia wyłącznie API purge'em Varnisha.
Cache odczytów katalogu przez Varnish (sekcja „Tagi i nagłówki cache (API)”) zostaje bez zmian.

## Infrastruktura i środowisko

- Sekret w `infra/scripts/init-env.sh` (generowany jak inne): `VARNISH_PURGE_SECRET` (czytają go `api`, `worker` i
  `varnish`), z `.env.local`. `VARNISH_URL` (`http://varnish`) w środowisku API (nie sekret). `API_CATALOG_URL`
  w środowisku sklepu.
- Tryb sklepu: zmienna `STORE_MODE` (`dev` domyślnie: `next dev`; `production`: `next build`, potem `next start`)
  w usłudze `store`. Healthcheck `store` i jego `start_period` obejmują w trybie `production` także `npm ci`
  i `next build`, więc `make up` (`--wait`) kończy się dopiero, gdy sklep przyjmuje żądania.
- Varnish dostaje healthcheck; `api` i `worker` nie zależą od jego startu (worker przy niedostępnym Varnishu
  ponawia wiadomość).
- `make seed`: po seedach katalogu, cen, zamówień i stanów i po `catalog:reindex` `storefront:cache:purge-all` (tag `catalog`).

## Scenariusze błędów

| Sytuacja | Wynik |
|---|---|
| Nieznany numer produktu | API 404; sklep: strona 404 z `noindex` |
| Numer spoza zakresu | strona 404 z `noindex` bez odczytu API |
| Zły albo brakujący slug przy poprawnym numerze | 308 na adres kanoniczny |
| Błąd oferty albo szczegółów na stronie produktu | render kończy się wyjątkiem (500), Varnish podaje stary obiekt (grace do 1 h) albo 503, bez zapisu błędu |
| Varnish niedostępny | strony katalogu niedostępne (ingress idzie przez Varnish), BFF i koszyk działają |
| Purge nie powiódł się | ponowienia Messengera, potem `failed`; do tego czasu dane do końca TTL obiektu stare |
| Wariant ze zdarzenia nieznany Catalogowi | wiadomość obsłużona bez unieważnienia |
| `PURGE` bez `X-Purge-Token`, ze złym albo spoza ACL | 403, nic nie jest usuwane |
| Wariant wykupiony po wyrenderowaniu strony | dodanie do koszyka: 409 jak dziś; strona odświeżona po zdarzeniu (purge) |

## Koszyk i checkout: weryfikacja ceny i dostępności

Cache nie wpływa na koszyk ani checkout. Backend weryfikuje cenę i dostępność przy każdej operacji, niezależnie od cache:
- dodanie do koszyka (`AddCartItemHandler` → `Cart::add` z ofertą wariantu z portów `CartPrices` i
  `StockAvailability`, czyli Pricing `GetCurrentPrices` i Inventory `GetStockLevels` z bazy): wariant bez aktualnej
  ceny albo z `available = 0` daje 409 `ProductNotPurchasable`;
- widok koszyka (`CartViewBuilder`) liczy kwoty i stany linii z bieżących cen i stanów;
- złożenie zamówienia (`PlaceOrderHandler`, `docs/features/checkout/spec.md`): bieżące ceny (`OrderPrices`),
  409 `OrderTotalChanged`, gdy kwota różni się od widzianej przez klienta, i rezerwacja zapasu (`ReserveStock`,
  409 `InsufficientStockForOrder`).
Koszyk i checkout idą do API bezpośrednio (`API_INTERNAL_URL`, A1), nigdy przez Varnish.

## Galeria i powiększenie

Wygląd i układ: `docs/features/store-design/spec.md` („Strona produktu”). Komponent `ProductGallery` (`apps/store/src/catalog/`, Client
Component renderowany też na serwerze) dostaje `images` (rozmiar `product`) i `zoomImages` (rozmiar `zoom`) z API,
zdjęcia w kolejności z API; zdjęcie bez wariantu WebP jest pomijane razem ze swoim odpowiednikiem `zoom`.

- **HTML z serwera** (także z cache Varnisha) zawiera całą galerię: pasek zdjęć z przewijaniem poziomym i przyciąganiem (CSS
  `scroll-snap`, każde zdjęcie z `id="zdjecie-n"`, `alt` z API, pierwsze `priority`, reszta `loading="lazy"`), miniatury
  jako linki `#zdjecie-n` z nazwą „Pokaż zdjęcie n z m” (obraz z `alt=""`, najmniejsza szerokość rozmiaru `product`,
  `loading="lazy"`) i licznik „1 / m” (`aria-live="polite"`). Bez JavaScriptu zdjęcia przewija się palcem, miniatury
  przewijają pasek kotwicą (przeglądarka może dopisać `#zdjecie-n` do adresu). HTML nie zależy od sesji ani stanu galerii;
  pierwszy render w przeglądarce jest taki sam jak na serwerze (`useSyncExternalStore` z migawką serwera `false` dla
  tego, co dodaje JavaScript), więc nazwa, cena i „Do koszyka” nie przesuwają się przy hydratacji.
- **Po hydratacji** (JavaScript): `aria-current="true"` przy miniaturze widocznego zdjęcia; licznik podąża za paskiem
  (także za przesunięciem palcem; pozycja liczy się, gdy pasek przestanie się przewijać na 100 ms, żeby czytnik nie
  ogłaszał zdjęć mijanych w trakcie przewijania; pozycję czyta też raz po hydratacji, więc pasek przewinięty przed nią pokazuje właściwe zdjęcie); przyciski „Poprzednie zdjęcie” i „Następne zdjęcie” (ułożone
  bezwzględnie nad paskiem, więc bez przesunięcia układu; przechodzą w kółko od aktualnej pozycji paska albo od celu trwającego
  przewijania, więc dwa szybkie kliknięcia przesuwają o dwa zdjęcia); kliknięcie miniatury przewija pasek
  płynnie (bez animacji przy `prefers-reduced-motion: reduce`), z `preventDefault`, więc bez zmiany adresu i bez wpisu
  w historii; ← → w pasku (fokus na zdjęciu) przechodzą do sąsiedniego zdjęcia i przenoszą na nie fokus.
- **Powiększenie:** zdjęcie paska jest w przycisku z nazwą „Powiększ zdjęcie n z m: <alt>” (z napisem „Powiększ”
  w rogu). Przycisk otwiera shadcn `dialog` na całe okno (nazwa produktu jako tytuł, ciemne tło): licznik „n / m”
  i „Zamknij” u góry, pasek zdjęć `zoomImages` z `scroll-snap` (całe zdjęcie, `object-fit: contain`), przyciski
  „Poprzednie zdjęcie” i „Następne zdjęcie”, `alt` zdjęcia pod nim. Obrazy mają `srcset` ze wszystkich szerokości
  rozmiaru `zoom` (1280, 1920, 2560) i `sizes="100vw"`, więc telefon nie pobiera pliku 2560 px; widoczne zdjęcie jest
  `eager`, pozostałe `lazy`; okno nie istnieje w DOM, dopóki nie zostanie otwarte. Okno otwiera się na zdjęciu, z którego
  je otwarto (pasek jest przewijany do niego przy pojawieniu się elementu). Escape i „Zamknij” zamykają, fokus wraca na przycisk, który otworzył okno (też w Safari, które nie fokusuje
  przycisku przy kliknięciu), ← → i przyciski zmieniają zdjęcie (w kółko), przesunięcie palcem zmienia je natywnie.
- **Jedno zdjęcie:** bez miniatur, licznika i strzałek, z powiększeniem (bez licznika i strzałek w oknie). Bez zdjęć:
  `PhotoPlaceholder` bez powiększenia. Gdy `zoomImages` nie ma odpowiednika każdego zdjęcia, zdjęcia są w pasku bez
  przycisków powiększenia.
- **Cele dotyku** miniatur, strzałek i przycisków co najmniej 44×44 px; miniatura ma 72 px (telefon) albo 84 px (desktop).
  Kolejność tabulatora jest kolejnością wizualną w każdej przeglądarce, bo kolejność w dokumencie jest kolejnością na
  ekranie (bez właściwości CSS zmieniających kolejność fokusu i bez `order`): lista miniatur jest w HTML dwa razy, kolumna po lewej od zdjęcia
  (`hidden lg:flex`) przed paskiem i rząd pod paskiem (`lg:hidden`) po nim; ukryta ma `display: none` (poza Tab i drzewem
  dostępności), jej obrazy mają `loading="lazy"` i te same adresy co obrazy widocznej listy, obie są w HTML z serwera, mają tę samą etykietę „Miniatury zdjęć”
  i ten sam stan `aria-current`. Od `lg` Tab idzie: miniatury, zdjęcia paska, strzałki; poniżej `lg`: zdjęcia paska,
  strzałki, miniatury.
- **Testy:** Vitest (`ProductGallery.test.tsx`, `ProductGallery.server.test.tsx` na HTML serwera) i E2E
  (`e2e/tests/product-gallery.spec.ts`, produkt demo „Narty skiturowe Stavro Grań 95” z trzema zdjęciami): ta sama
  pozycja nazwy i „Do koszyka” z JavaScriptem i bez oraz hydratacja bez błędu, axe (także z otwartym powiększeniem) na
  1440 px; kolejność elementów galerii w dokumencie równa ich położeniu na 1440 i 375 px. Mysz, klawiaturę, dotyk,
  adres po miniaturze i pobranie pliku sprawdzają `ProductGallery.test.tsx` i `ProductGallery.server.test.tsx`.

## Kryteria akceptacji

1. `/p<publicId>-<slug>` pokazuje nazwę, ścieżkę kategorii, galerię zdjęć z powiększeniem, krótki opis, cenę, dostępność i wybór wariantu; gość
   i klient dodają wybrany wariant do koszyka.
2. Strona ma tytuł, opis, kanoniczny adres, Open Graph i JSON-LD `Product` (oferty wariantów z ceną) oraz
   `BreadcrumbList`; nieznany numer daje 404, zły slug 308.
2a. Karta pokazuje markę, sekcje „Opis” i „Parametry” oraz kod produktu i EAN wariantu; JSON-LD ma `brand`, `sku` i `gtin`
   według sekcji „Strona `/p<publicId>-<slug>`”; produkt bez tych danych nie ma na karcie marki, sekcji „Opis” i „Parametry” ani kodów, a jego JSON-LD nie ma `brand`, `sku` ani `gtin`.
3. Strona produktu jest serwowana z cache Varnisha (drugie wejście przez Varnish: `X-Cache: HIT`).
4. Odczyty katalogu sklepu przechodzą przez Varnish; koszyk, logowanie i żądania z `Authorization` lub `Cookie`
   nigdy nie są cache'owane.
5. Zmiana ceny w panelu jest widoczna na stronie produktu i na liście w ciągu 20 s mimo `s-maxage=3600`
   (purge xkey). Pierwsze wejście po obsłudze zdarzenia na stronę produktu pokazuje już nową cenę, lista kategorii po
   oknie 30 s.
6. Przyjęcie towaru zmieniające poziom dostępności jest widoczne na stronie produktu w ciągu 20 s.
7. Po `make seed` sklep nie pokazuje danych sprzed seeda (pełne unieważnienie).
8. Catalog nie zależy od Pricing ani Inventory; konsumenci są w contextach publikujących (Deptrac).
9. `PURGE` bez poprawnego tokenu albo spoza ACL nic nie usuwa; obraz Varnisha ma `vmod_xkey` (pokazane komendą).

## Testy

- Jednostkowe: `VariantPrice` rejestruje `VariantPriceChanged` przy każdej zmianie; `StockItem` rejestruje
  `StockLevelChanged` tylko przy zmianie poziomu (przejścia `out_of_stock`↔`low_stock`↔`in_stock`, operacje bez
  zmiany, zatwierdzenie); konsumenci z dublerem `StorefrontCache` (kolejność, wariant nieznany, źródło `seed` bez
  unieważnienia, błąd).
- Integracyjne: `GetProductByPublicId` (ścieżka kategorii, zdjęcia w kolejności i w rozmiarze `zoom`, warianty i wartości, numer i slug, szkic, nieznany numer);
  zdarzenia trafiają do outboxu w transakcji i znikają przy rollbacku (także savepoint w Inventory); `StorefrontCache`
  wobec dublera HTTP (nagłówki, kolejność, błąd purge zatrzymuje rewalidację, błąd rewalidacji to wyjątek).
- Funkcjonalne API: `GET /api/v1/product-views/{publicId}` (ciało równe trzem odczytom, które zastępuje, tagi jak ich suma, 404 szkicu i nieznanego numeru); `GET /api/v1/products/{publicId}` (200, 404, numer poza zakresem, zły format, 401 przy złym tokenie, nagłówki
  `Cache-Control` i `xkey`); nagłówki `xkey` listy, kategorii i ofert; `storefront:cache:purge-all` (0 i 2 przy
  niedostępnym Varnishu).
- VCL: `varnishtest` (sekcja „Varnish”).
- Vitest: strona produktu (cena „od”/„X zł”, oznaczenie „Promocja” i linia Omnibus przed i po wyborze wariantu oraz ich brak
  bez promocji i przy `lowestPriorGross = null`, wybór osi i wyłączone wartości według kolejności osi, oś późniejsza wyłączona przed wyborem wcześniejszej, czyszczenie niezgodnego wyboru późniejszej osi, przypadek „czarne, 42” i „białe, 44” bez blokady, brak
  odznaczania drugim kliknięciem, automatyczny wybór jedynego wariantu możliwego do kupienia, jeden wariant, brak
  wariantu możliwego do kupienia, wariant spoza oferty), widok karty (marka, sekcje „Opis” i „Parametry”, kody wariantu: jeden wariant także niedostępny, wiele po wyborze, pierwszy render bez kodów), strażnik kształtu odpowiedzi szczegółów z nowymi polami, metadane i JSON-LD (`brand`, `sku`, `gtin` tylko przy niepustym polu, wariant z `ean` i pustym `gtin`, produkt bez marki i kodów bez `brand`, `sku` i `gtin`; oferty tylko z ceną, `priceValidUntil` promocji także dla końca o 00:00 czasu warszawskiego, mapowanie dostępności, ucieczka `<`), 404,
  błąd oferty; kafelek z linkiem; odczyty katalogu idą pod
  `API_CATALOG_URL`, a koszyk i logowanie pod `API_INTERNAL_URL`.
- Funkcjonalne/integracyjne `StorefrontCache` i `purge-all`: sklep odpowiadający po kilku sekundach (mieści się
  w limicie), ponowienia `purge-all` i kod 2 po ostatniej próbie.
- E2E (`make e2e`; w CI na buildzie produkcyjnym):
  - `product-page.spec.ts`: z listy do strony „Buty szosowe Tarvik Asfalt 200”, ścieżka, zdjęcie, JSON-LD, wybór
    „czarny” i „42”, cena i poziom wariantu, dodanie do koszyka jako gość, linia z etykietą; to samo jako zalogowany
    klient; nieznany numer → 404, zły slug → 308; drugie wejście
    na stronę z `X-Cache: HIT` przez Varnish;
  - `product-gallery.spec.ts`: galeria i powiększenie (patrz „Galeria i powiększenie”);
  - `product-data.spec.ts`: produkt utworzony w panelu z marką, opisem (akapity, znacznik `<script>` pokazany dosłownie),
    parametrami i dwoma wariantami (EAN globalny i EAN z prefiksem „2”), z ceną i zapasem; po publikacji karta
    pokazuje nowe pola, kody wariantu dopiero po jego wyborze, a JSON-LD ma `brand`, `sku` obu wariantów i `gtin` tylko
    pierwszego; 375 px bez poziomego przewijania; przechodzi w trybie dev i na buildzie produkcyjnym;
  - `price-change.spec.ts`: nowa cena widoczna na stronie produktu i na liście w ciągu 20 s;
  - `stock-receipt.spec.ts`: po przyjęciu strona produktu pokazuje „Dostępny” w ciągu 20 s;
  - `product-page-freshness.spec.ts` sprawdza P5 przez Varnish (`http://varnish`): produkt z wariantem domyślnym
    („Hantle regulowane Lumora Para 10”); dwa wejścia na `/p<publicId>-<slug>`, drugie z `X-Cache: HIT`; zmiana ceny w panelu;
    test odpytuje stronę, dopóki odpowiedź jest `HIT` ze starą ceną, najwyżej 20 s; pierwsza odpowiedź inna niż `HIT`
    ma już nową cenę w treści i w JSON-LD; listing kategorii pokazuje nową cenę na kafelku po oknie 30 s. Żadna
    odpowiedź po pierwszej nowej cenie nie wraca do starej.

## Ryzyka i ograniczenia

- Wyścigi unieważnienia strony HTML (render w toku w chwili purge) i drugi purge po 30 s: `docs/features/frontend-cache/spec.md`,
  „Świeżość”.
- Między zapisem a unieważnieniem mijają sekundy (outbox → RabbitMQ → konsument); w tym czasie strona i Varnish
  pokazują poprzedni stan. Dodanie do koszyka i tak sprawdza cenę i stan w API.
- Rezerwacje składanych zamówień zmieniają poziom dostępności i publikują `StockLevelChanged` (więcej purge przy
  dużym ruchu).
- Lokalny `.env.local` bez `VARNISH_PURGE_SECRET` zatrzymuje `make up` z komunikatem.
  Ten sekret nie wymaga świeżych wolumenów: wystarczy dopisać go ręcznie (losowa wartość hex), mimo że komunikat
  skryptu proponuje odtworzenie stosu.
- Wyścig: odczyt API rozpoczęty przed commitem zmiany i zapisany w Varnishu już po purge zostaje jako stara wersja do
  drugiego purge po 30 s (F8); starszy niż to odczyt zapisany po drugim purge zostaje do `s-maxage` (1 h), ryzyko przyjęte.
- Nieudany seed przerywa `make seed` przed `purge-all`: Varnish może trzymać dane sprzed seeda do końca TTL (albo do
  ponownego `make seed` lub ręcznego `purge-all`).
- Sekret `PURGE` jest porównywany w VCL zwykłym porównaniem napisów (nie w stałym czasie); Varnish jest dostępny
  tylko w sieci compose, a ACL zawęża nadawców.
- Cache HTML w Varnishu ma limit `VARNISH_SIZE` (LRU): przy katalogu w skali wejście na rzadko odwiedzaną stronę
  renderuje ją od nowa, a seria unikalnych adresów wypycha z cache strony odwiedzane rzadziej (przekierowania, nieznane numery i 404 nie są
  zapisywane). Koszt CPU renderu pod ruchem robotów: PERFORMANCE (#781).
- Seed publikuje zdarzenie dla każdej ceny i zmiany poziomu (ok. 2 tys. wiadomości); konsument potwierdza je bez
  wywołań HTTP.
- Wydajność nie jest potwierdzona testami obciążeniowymi.
