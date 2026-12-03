# PRODUCT-PAGE: strona produktu z ISR i Varnish

Punkt 4 „Zakresu MVP” z `docs/vision.md`: strona produktu w sklepie (ISR, SEO) i Varnish przed publicznymi
endpointami katalogu z unieważnianiem po tagach (xkey) oraz rewalidacją ISR po zdarzeniach domenowych.

Issues: #93
Zakres: `apps/api/src/Catalog`, `apps/api/src/Pricing`, `apps/api/src/Inventory`, `apps/api/src/Shared`, `apps/api/src/Cart/UI/Http/ProductOffersController.php`, `apps/api/tests`, `apps/api/config`, `apps/api/openapi.json`, `apps/store/src/api/schema.d.ts`, `apps/store/src/catalog`, `apps/store/src/api/client.ts`, `apps/store/app`, `infra/docker-compose.yml`, `infra/scripts/init-env.sh`, `Makefile`, `.github/workflows/ci.yml`, `e2e/tests/price-change.spec.ts`, `e2e/tests/stock-receipt.spec.ts`, `e2e/tests/product-data.spec.ts`, `e2e/support`, `infra/varnish`, `docs/vision.md`, `CLAUDE.md`, `apps/api/CLAUDE.md`, `apps/store/CLAUDE.md`, `docs/features/variants/spec.md`, `docs/features/cart/spec.md`, `docs/features/pricing/spec.md`, `docs/features/inventory/spec.md`, `docs/features/walking-skeleton/spec.md`

Funkcja opiera się na wariantach produktu w Catalog i na ofercie produktów `GET /api/v1/product-offers` w Cart
(`docs/features/variants/spec.md`).

## Cel i zakres

- Strona `/p/<slug>` w sklepie: marka, nazwa, ścieżka kategorii, zdjęcia, krótki opis, cena, dostępność, wybór wariantu
  z kodem produktu i EAN, dodanie do koszyka, sekcje „Opis” i „Parametry”. HTML renderuje serwer i cache'uje ISR; metadane, adres kanoniczny i JSON-LD `Product`
  oraz `BreadcrumbList`.
- Kafelek listy prowadzi do strony produktu.
- Varnish (usługa w `infra`) przed publicznymi `GET` katalogu: `/api/v1/products`, `/api/v1/products/{slug}`,
  `/api/v1/categories`, `/api/v1/product-offers`. Odpowiedzi mają jawny `Cache-Control` i tagi xkey.
- Zmiana ceny wariantu (Pricing) i poziomu dostępności wariantu (Inventory) publikuje zdarzenie domenowe; konsument
  unieważnia w Varnishu odpowiedzi z tagiem produktu, a potem rewaliduje strony sklepu z tym tagiem. Edycja,
  publikacja i wycofanie produktu (`ProductChanged`, CATALOG-ADMIN) unieważniają tak samo tag produktu i tag jego
  sluga (strona 404 sluga odwiedzonego przed publikacją).
- Szkic (produkt nieopublikowany) nie ma strony: `GET /api/v1/products/{slug}` szkicu to 404 jak nieznany slug.
- `make seed` kończy się pełnym unieważnieniem (Varnish i ISR).

Poza zakresem:
- biblioteka karuzeli, lupa i powiększenie gestem szczypnięcia (galeria z powiększeniem jest zrobiona, patrz „Galeria”);
- wyszukiwarka i filtry (SEARCH #94);
- przekierowania 301 po zmianie sluga: slug jest stały od pierwszej publikacji produktu (CATALOG-ADMIN #95);
- tagi i unieważnianie po zmianie kategorii: kategorie powstają tylko w danych demo (`make seed` z pełnym
  unieważnieniem);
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
| P5 | Po rewalidacji pierwszy odwiedzający dostaje już nową stronę (rewalidacja blokująca: wpisy z tagiem są usunięte z cache, zanim `/api/revalidate` odpowie); sprawdza to E2E na buildzie produkcyjnym. |
| P6 | Produkt bez wariantu możliwego do kupienia: „Niedostępny”, bez ceny, wyboru i przycisku (jak E3). |
| P7 | Błąd oferty na stronie produktu to błąd strony (nie jest cache'owany przez ISR), nie strona bez ceny. |
| A1 | Sklep czyta katalog przez Varnish pod osobnym adresem (`API_CATALOG_URL`); koszyk, checkout i logowanie idą do API bezpośrednio. |
| A2 | Tagi i purge bez FOSHttpCacheBundle: własny nagłówek `xkey` i własny klient purge (bez nowych zależności PHP). Varnish z `vmod_xkey`; `PURGE` wymaga sekretu, nie tylko adresu z ACL. |
| A3 | Zdarzenia przez istniejący outbox: `VariantPriceChanged` przy każdym zapisie ceny; `StockLevelChanged` tylko przy zmianie poziomu dostępności wariantu; oba ze źródłem zmiany, a zdarzenia ze źródła `seed` nie unieważniają cache (robi to `purge-all`). |
| A4 | Konsumenci w `Infrastructure` contextu, który publikuje zdarzenie; jeden konsument robi kolejno purge Varnisha i rewalidację sklepu; ponowienia Messengera, obsługa idempotentna. Unieważnienie produktu obejmuje stronę produktu i każdą listę z tym produktem. |
| A5 | E2E w CI na buildzie produkcyjnym sklepu (`next build` + `next start`); lokalnie domyślnie `next dev`. |
| A6 | Cache ISR wspólny dla wszystkich instancji sklepu w osobnym Redisie cache (`redis-cache`: `maxmemory` 256 MB, `allkeys-lru`, bez zapisu na dysk) przez `@fortedigital/nextjs-cache-handler` (handler `redis-strings`); Redis sesji i limiterów zostaje `noeviction` i nie trzyma cache („Cache ISR”). |

## Przepływ danych

```
przeglądarka → sklep (Next.js, ISR /p/<slug>) → Varnish (API_CATALOG_URL) → API
                         │ koszyk, logowanie → API (API_INTERNAL_URL)
panel → API: zmiana ceny / stanu → outbox → RabbitMQ → konsument (worker):
        1. PURGE xkey product-<productId> w Varnishu
        2. POST sklep /api/revalidate {tags: [product-<productId>]}
panel → API: edycja / publikacja / wycofanie produktu (ProductChanged) → outbox → RabbitMQ → konsument (worker):
        1. PURGE xkey product-<productId> product-slug-<slug> w Varnishu
        2. POST sklep /api/revalidate {tags: [product-<productId>, product-slug-<slug>]}
```

## Tagi i nagłówki cache (API)

- Słownik tagów, wspólny dla Varnisha i rewalidacji ISR (sklep zamienia tagi produktu na swoje tagi cache Next, patrz
  „Cache ISR”): `catalog` (każda odpowiedź katalogu i każda strona produktu),
  `product-<productId>` (UUID małymi literami) dla każdego produktu, którego dane zawiera odpowiedź, i
  `product-slug-<slug>` (slug w formacie `Slug`) dla odpowiedzi 404 szczegółów i odczytu szczegółów strony produktu.
- Nazwy tagów buduje jedna klasa w `Shared_Infrastructure` (`CacheTags`: `product(id)` z UUID małymi literami,
  `productSlug(slug)` tylko dla sluga w formacie `Slug`, inny napis to wyjątek, i stała `catalog`); używają jej
  nagłówki odpowiedzi i `StorefrontCache` (`invalidateProduct(id)`, `invalidateTags(tags)`; `purgeAll()`
  i `revalidateAll()` dla tagu `catalog`, każda warstwa osobno, żeby `purge-all` ponawiał każdą z nich), konsumenci
  nie składają napisów, więc nagłówek i purge nie mogą się rozjechać.
- Nagłówek odpowiedzi `xkey: <tag> <tag> …` (spacje). Ustawia go mały serwis tagów w `Shared_Infrastructure`
  (A2), wołany z kontrolerów. Varnish usuwa nagłówek przed wysłaniem odpowiedzi.

| Endpoint | `Cache-Control` | Tagi |
|---|---|---|
| `GET /api/v1/products` | `public, max-age=60` (bez zmian) | `catalog`, `product-<id>` każdego produktu strony |
| `GET /api/v1/categories` | `public, max-age=60` (bez zmian) | `catalog` |
| `GET /api/v1/products/{slug}` 200 | `public, max-age=60, s-maxage=3600` | `catalog`, `product-<id>` |
| `GET /api/v1/products/{slug}` 404 | `public, max-age=60` | `catalog`, `product-slug-<slug>` (slug w formacie `Slug`; inny: tylko `catalog`) |
| `GET /api/v1/product-offers` 200 | `public, max-age=60, s-maxage=3600` | `catalog`, `product-<id>` każdego żądanego id |

- `s-maxage=3600` to siatka bezpieczeństwa dla zmian bez zdarzenia (np. koniec okresu stawki VAT, utracone
  unieważnienie). Zmiany ze zdarzeniem są widoczne po purge, bez czekania na TTL.
- Odpowiedzi 400, 401 i 503 tych endpointów nie są cache'owane (`no-store`).

## Catalog: szczegóły produktu

- Zapytanie `GetProductBySlug(slug)` (`query.bus`, DBAL, odczyt z PostgreSQL, nie z Elasticsearch) → `ProductDetails`
  albo `null`:
  `{id, slug, name, shortDescription, brand, description, parameters: [{name, value}], breadcrumb: [{id, name, path}], images: [ImageView],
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
- Rozmiar `product` (karta produktu) w `ImageSize`: 1:1, szerokości 640, 960, 1280, 1600, WebP, `fill`, `sm`.
- Rozmiar `zoom` (powiększenie): całe zdjęcie bez przycinania (`fit`), bez stałych proporcji (wysokość wynika z
  szerokości, w adresie imgproxy `rs:fit:<szerokość>:0`), szerokości 1280, 1920, 2560, WebP, bez powiększania ponad oryginał.
- `GET /api/v1/products/{slug}` (`Catalog_UI`, `PUBLIC_ACCESS`): 200 `ProductDetails` opublikowanego produktu;
  szkic, nieznany slug albo slug niezgodny z formatem `Slug`: ta sama odpowiedź 404 „Produkt nie istnieje.” (problem
  details). Nagłówki z tabeli wyżej: 200 ma tagi `catalog` `product-<id>` (slug zmienia się tylko w szkicu, który nie
  ma zapamiętanej odpowiedzi 200), 404 sluga w formacie `Slug` dodatkowo `product-slug-<slug>`, więc publikacja
  produktu z tym slugiem usuwa zapamiętane 404. Kontrakt w `openapi.json`, klient sklepu wygenerowany.

## Pricing: zdarzenie zmiany ceny

- `VariantPriceChanged {variantId, occurredAt}` (`Pricing_Domain`, `DomainEvent`) rejestruje agregat `VariantPrice`
  przy każdej zapisanej zmianie: nowa cena, `changeGross`, `reprice` (zmiana z panelu, seed, `pricing:reconcile-tax`).
- Zdarzenie niesie też źródło zmiany (`PriceChangeSource`: `staff`, `seed`, `tax_reconciliation`).
- Publikuje je `DoctrineVariantPriceRepository::save` (outbox) w tej samej transakcji co zapis ceny i historii, jedno
  zdarzenie na zapis. To jedno miejsce obejmuje każdą ścieżkę zapisu, także `ReconcileTax`, który woła `save` bez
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
  (co najmniej jeden tag z alfabetu `CacheTags`, inaczej wyjątek bez żadnego żądania) i `invalidateProduct(id)` (to samo
  dla tagu `product-<id>`) robią kolejno, każda warstwa jednym żądaniem dla wszystkich tagów:
  1. Varnish: `PURGE` z nagłówkami `xkey-purge: <tagi>` i `X-Purge-Token: <VARNISH_PURGE_SECRET>` (twarde usunięcie, `xkey.purge`, nie `softpurge`, żeby
     regenerowana strona nie dostała starej odpowiedzi);
  2. sklep: `POST <STORE_INTERNAL_URL>/api/revalidate` z `{tags}` i sekretem `STORE_REVALIDATE_SECRET`.
  Kolejność jest stała: rewalidacja ISR dopiero po udanym purge. Błąd (status inny niż 200, sieć, timeout) to wyjątek.
  Własne limity czasu klienta HTTP (domyślny klient API ma 2 s i 5 s): Varnish 5 s, sklep 30 s (pierwsze wywołanie
  trasy w `next dev` ją kompiluje).
- Konsumenci (transport `events`, idempotentni, A4):
  - `Pricing_Infrastructure`: `VariantPriceChanged` → `productId` z Catalog `GetVariant` → `invalidateProduct(productId)`;
    wariant nieznany Catalogowi: nic do unieważnienia, wiadomość obsłużona.
  - `Inventory_Infrastructure`: `StockLevelChanged` → to samo.
  - `Pricing_Infrastructure` (`InvalidateStorefrontOnPromotionChange`): `PromotionPricesChanged` (granica okresu
    promocji albo przesunięty koniec aktywnej, jedno na produkt) → `invalidateProduct(productId)` ze zdarzenia, bez
    pytania Catalog.
  - `Catalog_Infrastructure` (`InvalidateStorefrontOnProductChange`): integracyjne `ProductChanged` (edycja, publikacja,
    wycofanie) → `invalidateTags([product-<productId>, product-slug-<slug>])`, bez odczytu bazy (zdarzenie ma id
    i slug po zmianie). Id albo slug w złym formacie to `failed` bez ponowień.
  - Zdarzenie ze źródła `seed` konsument potwierdza bez unieważnienia (A3): seed kończy się `purge-all`, a ok. 2 tys.
    wywołań HTTP po każdym `make seed` opóźniałoby zdarzenia testów E2E w kolejce jednego workera.
- Dostarczenie: istniejący outbox. Wiersz outboxu powstaje w transakcji zapisu ceny albo stanu i jest widoczny dla
  workera dopiero po jej commicie; wycofana transakcja nie zostawia zdarzenia. Worker przekazuje go do RabbitMQ
  (ponowienia transportu `outbox`: 200 prób, najwyżej co 60 s, około 3 godzin), a konsument czyta z transportu `events`. Unieważnienie nigdy nie startuje przed
  commitem zmiany, więc regenerowana strona czyta już nowe dane.
- Ponowienia: wyjątek konsumenta (Varnish albo sklep niedostępny, status inny niż 200, timeout) to ponowienie
  Messengera (transport `events`: 10 prób po 1, 3, 9, 27, 81 i 243 s, potem cztery razy po 300 s, razem około 26 minut), potem `failed` (`messenger:failed:retry`). Do udanego
  ponowienia dane są najwyżej tak stare jak siatka bezpieczeństwa (`s-maxage` i `revalidate` 3600 s).
- Idempotencja: purge tagu i rewalidacja tagu nie zależą od stanu ani od liczby powtórzeń. Powtórzone, spóźnione albo
  przestawione zdarzenie powoduje najwyżej dodatkowe odświeżenie z bieżących danych (wyjątek: wyścig w „Ryzykach”).
- Zakres: tag `product-<id>` mają szczegóły produktu, oferta (`/api/v1/product-offers`, także oferta strony listy
  z wieloma produktami) i strona listy produktów w API. Purge tagu usuwa więc z Varnisha każdą odpowiedź, w której
  produkt występuje: stronę produktu (przez jej ofertę) i każdą stronę listy (HTML listingów sklepu jest w cache ISR
  najwyżej 6 s bez tagów produktów, a render czyta ofertę przez Varnish). Rewalidacja ISR dotyczy stron
  produktu z tym tagiem.
- Komenda `bin/console storefront:cache:purge-all` (`Shared_UI`) unieważnia tag `catalog` w obu warstwach. Woła ją
  `make seed` na końcu. Każdą z dwóch warstw próbuje do 5 razy co 5 s (startujący sklep, kompilacja trasy w `next dev`).
  Kod wyjścia 0 – gotowe, 2 – błąd po ostatniej próbie (np. niedostępny Varnish lub sklep), z komunikatem.

## Varnish (`infra/varnish`)

- Usługa `varnish` w `infra/docker-compose.yml`: oficjalny obraz `varnish` z przypiętą wersją (gałąź 9.x). Obraz od
  wersji 7.1 zawiera zestaw varnish-modules, w tym `vmod_xkey`. VCL importuje `xkey`, więc obraz bez modułu kończy
  się błędem kompilacji VCL przy starcie. Healthcheck, bez portu na hoście
  (tylko sieć compose), backend `api:80`. Plik `infra/varnish/default.vcl`.
- `PURGE` ma trzy zabezpieczenia: Varnish nie ma portu na hoście; ACL (prywatne zakresy RFC 1918 i `localhost`,
  bo podsieć compose różni się między projektami; to tani dodatek, nie zabezpieczenie: w sieci compose przepuszcza
  każdą usługę); nagłówek `X-Purge-Token` równy sekretowi `VARNISH_PURGE_SECRET`. Realnie chronią brak portu na
  hoście i token. VCL czyta sekret przez `std.getenv("VARNISH_PURGE_SECRET")` (standardowe polecenie obrazu,
  statyczny `default.vcl`); brak albo pusty sekret: `vcl_init` kończy się `fail`, kontener nie startuje (sprawdza
  to `init_secret.vtc`).
- VCL dokłada do wbudowanego VCL Varnisha tylko: `PURGE`, listę ścieżek, usuwanie `xkey` i `X-Cache`, oraz
  `default_ttl = 0` (`-t 0`) dla odpowiedzi bez `Cache-Control`. `pass` przy `Authorization` i `Cookie` oraz TTL
  z `s-maxage`/`max-age` daje wbudowany VCL; własny `vcl_recv` nie robi `return (hash)` przed jego sprawdzeniami.
- Zachowanie VCL:
  - `PURGE` z adresu w ACL i z poprawnym `X-Purge-Token`: z `xkey-purge` usuwa obiekty z tagami (`xkey.purge`)
    i odpowiada 200 z liczbą usuniętych; spoza ACL albo bez tokenu lub ze złym tokenem 403, bez `xkey-purge` 400;
    `PURGE` nigdy nie trafia do API;
  - `GET`/`HEAD` bez `Authorization` i bez `Cookie`, na ścieżce z listy (`/api/v1/products`, `/api/v1/products/*`,
    `/api/v1/categories`, `/api/v1/product-offers`): cache po pełnym URL (z query); każde inne żądanie: `pass`;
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

### Strona `/p/[slug]`

- ISR: `revalidate = 3600` (siatka bezpieczeństwa), `generateStaticParams` zwraca pustą listę (strony powstają przy
  pierwszym wejściu, bez prerenderu 10 mln produktów przy buildzie). HTML nie zależy od sesji: licznik koszyka
  i konto ładują Client Components.
- Dane: `GET /api/v1/products/{slug}`, potem `GET /api/v1/product-offers?productId=<id>`, oba przez
  `API_CATALOG_URL`, wspólne dla `generateMetadata` i strony (`React.cache`). Tagi przekazuje opcja `tags`
  klienta (`createApiClient` w `src/api/client.ts`, do `fetch` jako `next: { tags }`), wyłącznie tagi cache Next
  z `src/catalog/isr-tags.ts` (patrz „Cache ISR”): odczyt szczegółów ma tagi `catalog` i kubełek nazwy
  `product-slug-<slug>` (id nie jest jeszcze znane), odczyt oferty `catalog` i kubełek nazwy `product-<id>`. Slug spoza
  formatu `Slug` (ten sam wzorzec co w `/api/revalidate`: małe litery i cyfry w grupach łączonych pojedynczym `-`, do
  200 znaków) to strona 404 bez odczytu API, bo żaden produkt nie może go mieć. Strona
  dziedziczy sumę tagów odczytów, także strona 404 sluga, więc rewalidacja `product-<id>`, `product-slug-<slug>` albo
  `catalog` (przez ich tagi cache Next) unieważnia HTML, a następne wejście pobiera od nowa oba odczyty (przez
  Varnish, już po purge).
  Odczyty nie trafiają do data cache Next na dłużej niż HTML strony. Layout czyta też drzewo kategorii dla menu
  działów w nagłówku (`GET /api/v1/categories` z tagiem `catalog`); gdy odczyt zawiedzie, nagłówek jest bez menu,
  a strona renderuje się dalej.
- 404 API → `notFound()` (strona 404 z `noindex`). Inny błąd szczegółów lub oferty (status, sieć, nieoczekiwana
  treść) → wyjątek, `app/error.tsx` (P7), a wynik nie trafia do cache ISR. Po rewalidacji na żądanie (P5) wpisu
  nie ma w cache, więc błąd daje stronę błędu, a następne wejście renderuje stronę od nowa. Przy
  wygaśnięciu czasowym (`revalidate = 3600`, odświeżenie w tle) błąd zostawia poprzednią wersję.
- Treść (tokeny i komponenty shadcn/ui wybranego kierunku wyglądu, `docs/features/visual-design/spec.md`; na desktopie galeria obok danych, na telefonie nad danymi):
  - ścieżka: „Wszystkie produkty” › kategorie z `breadcrumb`, linki `/c/<ścieżka>` (`path` elementu);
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
    zależy tylko od danych, więc HTML ISR jest taki sam dla każdego). EAN jest pokazany bez oceny, także numer obiegu
    ograniczonego, który nie ma `gtin`;
  - pod zdjęciami i danymi zakupu, na całą szerokość: sekcja „Opis” (`h2`, `ProductDescription`: akapity z pustego
    wiersza, pojedynczy koniec wiersza to złamanie wiersza, tekst dosłownie, bez interpretacji znaczników i bez
    `dangerouslySetInnerHTML`) i sekcja „Parametry” (`h2`, lista opisowa `dl` nazwa–wartość w kolejności z API,
    `ProductParameters`); każda tylko wtedy, gdy ma treść (opis z samych białych znaków API oddaje jako pusty).
    Produkt bez marki, opisu, parametrów i kodów nie ma na karcie tych elementów ani sekcji „Opis” i „Parametry”. 375 px bez poziomego przewijania strony.
  Front niczego nie liczy poza dopasowaniem wybranych wartości do wariantu: ceny, poziomy i `purchasable` z oferty.
- Metadane (`generateMetadata`): tytuł `<nazwa> | Worf`, opis = krótki opis, kanoniczny `<STORE_URL>/p/<slug>`,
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
  - `BreadcrumbList`: „Wszystkie produkty” i kategorie ścieżki z bezwzględnymi adresami `/c/<ścieżka>`.
- Kafelek listy: nazwa to jedyny link do `/p/<slug>`, którego obszar obejmuje też zdjęcie; reszta kafelka bez zmian.

### Rewalidacja (`POST /api/revalidate`)

- Route handler: `Authorization: Bearer <STORE_REVALIDATE_SECRET>` (porównanie w stałym czasie); treść
  `{tags: string[]}`, 1–100 tagów, każdy `catalog`, `product-<uuid małymi literami>` albo `product-slug-<slug>`
  (slug w formacie `Slug`: małe litery i cyfry w grupach łączonych pojedynczym `-`, do 200 znaków).
- Każdy tag z treści zamienia na tag cache Next (`src/catalog/isr-tags.ts`, patrz „Cache ISR”) i rewaliduje każdą
  różną nazwę raz, synchronicznie, w cache wspólnym (`revalidateSharedCache` z `cache-handler.mjs`; P5): odpowiada
  dopiero, gdy handler potwierdził usunięcie wpisów z tagiem w Redisie cache. Potwierdzone: 200 `{revalidated:
  <liczba tagów treści>}`. Nazwa kubełka podana wprost (`product-bucket-…`) jest spoza słownika, więc daje 400.
- Rewalidacja, której Redis cache nie potwierdził (błąd, brak połączenia albo przekroczony limit 200 ms,
  `CACHE_TIMEOUT_MS`): 503 `{detail}` i log z przyczyną, nigdy 2xx. Kolejne tagi po pierwszym błędzie nie są
  rewalidowane; robi to ponowienie całej wiadomości.
- Brak lub zły sekret: 401; zła treść lub inny `Content-Type` niż JSON: 400; brak `STORE_REVALIDATE_SECRET`
  w środowisku: 503. Wszystkie odpowiedzi `private, no-store`. Nie loguje sekretu.
- API (`HttpStorefrontCache`) traktuje każdą odpowiedź inną niż 200 jako `StorefrontCacheFailure`; handler zdarzenia
  (`InvalidateStorefrontOn…`) przepuszcza ten wyjątek, więc transport `events` ponawia wiadomość (purge Varnisha
  i rewalidację, obie idempotentne) przez ok. 26 minut, a potem odkłada ją do `failed`.

### Cache ISR

- Cache przyrostowy sklepu (strony ISR, także 404, i cache `fetch`) jest w Redisie cache (`REDIS_CACHE_URL`, usługa
  `redis-cache` w compose i w chartcie), wspólnym dla obu Deploymentów sklepu (`store` w `prod` w dwóch replikach
  i `store-checkout`): `cacheHandler` w `next.config.ts` wskazuje `cache-handler.mjs` (handler `redis-strings`
  z `@fortedigital/nextjs-cache-handler`, prefiks kluczy `store:<buildId>:`), `cacheMaxMemorySize: 0` (bez cache w pamięci
  procesu przed nim) i `experimental.isrFlushToDisk: false`. Rewalidacja po tagach (`/api/revalidate`, P5), która
  trafia do jednego poda, usuwa wpisy z tym tagiem w Redisie, więc następne wejście na każdą instancję renderuje stronę
  od nowa (także stronę 404 sluga, który właśnie został opublikowany). Klucze niosą identyfikator buildu, bo strona
  odwołuje się do chunków JS swojego buildu: nowy build nie serwuje stron poprzedniego. Strony starego buildu wypiera
  LRU albo wygasają, a jego hasze tagów (bez TTL) znikają tylko przez LRU i do tego czasu zajmują część `maxmemory`.
  Serwer bez identyfikatora buildu loguje błąd (`no build id`) i używa wspólnego prefiksu `store:`. Rewalidacja, która
  przychodzi przed pierwszym użyciem cache w procesie, tworzy handler z identyfikatorem z `.next/BUILD_ID`; bez tego
  pliku odpowiada 503 i niczego nie tworzy.
- Redis cache: `maxmemory` 256 MB (`values.yaml`, `redisCache.maxmemory`, ta sama wartość w compose), `allkeys-lru`,
  bez RDB i AOF; restart to pusty cache. Ponad limitem Redis wypiera najdawniej używane klucze (LRU przybliżone,
  z próbki kluczy), a wypchnięta strona renderuje się od nowa przy następnym wejściu (`x-nextjs-cache: MISS`). Redis
  sesji i limiterów (`REDIS_URL`) zostaje `noeviction` i nigdy nie dostaje wpisów cache: bez `REDIS_CACHE_URL` sklep
  loguje błąd i działa bez cache, nie przechodzi na `REDIS_URL`. Redis cache wymaga własnego hasła
  `REDIS_CACHE_PASSWORD` (nie hasła Redisa sesji); bez niego sklep tak samo loguje błąd i działa bez cache.
- Rozmiar wpisu w Redisie (JSON z HTML i RSC): strona produktu ok. 160 KB, strona 404 ok. 80 KB przy danych
  `make seed` (`MEMORY USAGE`), więc 256 MB mieszczą ok. 1600 stron produktu albo ok. 3200 stron 404. Menu w HTML
  i RSC strony to tylko działy (poziomy 2 i 3 wczytuje przeglądarka), więc wpis nie rośnie z drzewem kategorii.
- **Awaria Redisa cache.** Sklep nie czeka na Redis cache przy starcie i nie kolejkuje poleceń, gdy połączenie leży
  (`disableOfflineQueue`); każde wywołanie handlera (odczyt, zapis, rewalidacja) i nawiązanie połączenia ma limit 200 ms
  (`CACHE_TIMEOUT_MS`), tak samo sprzątanie haszu tagów, które biblioteka uruchamia przy tworzeniu handlera
  (`prepare`; przy starcie procesu klient nie jest jeszcze połączony, więc sprzątanie się pomija), także gdy Redis przyjął polecenie i nie odpowiada (zawieszony albo przeciążony: node-redis nie
  przerywa polecenia już wysłanego, więc limit liczy sam handler, a poleceń czekających na odpowiedź jest najwyżej
  1000, `CACHE_QUEUE_MAX_LENGTH`, kolejne kończą się od razu błędem). Odczyt to kilka poleceń po kolei, więc gdy
  render zablokował pętlę zdarzeń i limit odpala spóźniony o ponad 50 ms, wywołanie dostaje 200 ms jeszcze raz (najwyżej
  dwa razy): czas zabrany przez sam sklep nie zamienia trafienia w `MISS` i kolejny render, a zawieszony Redis pod
  obciążeniem i tak kończy wywołanie. Odczyt, który
  się nie uda, jest dla Next brakiem wpisu: strona renderuje się jak bez cache (bez 5xx), zapis przepada. Połączenie
  wraca samo (ponowienia co 0,1–2 s). Log: jedna linia na awarię i jedna na powrót, a każda rewalidacja, która nie
  dotarła do Redisa, osobno (`The revalidation of the tag ... did not reach the shared cache`; rewalidacja, która nie
  skończyła się w limicie, ma w logu `did not finish within`, bo jej polecenia są wysłane i mogą jeszcze dojść), plus
  linia `/api/revalidate` o odpowiedzi 503. Taką rewalidację API ponawia (patrz „Rewalidacja”).
- Build (`next build`) i `next dev` nie używają Redisa cache (handler bez wpisów). Strony prerenderowane w buildzie
  (`/cart`, 404) nie trafiają do Redisa przy starcie: renderują się przy pierwszym wejściu i od tego czasu są w cache.
- Poza cache przyrostowym sklep nie ma rosnących zapisów na dysk: optymalizator obrazów Next (`/_next/image`) nie
  działa przy własnym loaderze (`forbidden-loader`), a logi idą na stdout. Limit `ephemeral-storage` kontenera `store`
  (`docs/features/small-fixes/spec.md`, D4: 2 GiB w `prod`) zostaje zabezpieczeniem dysku węzła.
- **Pamięć podu sklepu.** Cache nie zajmuje sterty procesu sklepu; pamięć podu to renderowania w toku, ograniczone
  liczbą równoległych żądań. Request i limit `store` w `prod` zostają (768 MiB i 1 GiB na replikę), a CPU sklepu
  katalogu to dwie repliki po 500m (`environments/prod/values.yaml`).
- **Tagi cache Next.** Nazwy tagów cache Next tworzy wyłącznie `src/catalog/isr-tags.ts` (typ `NextCacheTag`, jedyny
  przyjmowany przez `tags` w `createApiClient`): `catalog` zostaje `catalog`, a tag produktu z API (`product-<id>`
  albo `product-slug-<slug>`) dostaje nazwę `product-bucket-<4 cyfry szesnastkowe>`, czyli pierwsze 16 bitów SHA-256
  pełnej nazwy z API (65 536 kubełków wspólnych dla identyfikatorów i slugów). Żaden tag cache Next nie zawiera
  identyfikatora ani sluga.
- Next trzyma w pamięci procesu listę tagów rewalidowanych przez `revalidateTag` z `next/cache` (`tagsManifest`;
  dopisuje do niej domyślny handler `use cache` Next) do restartu (ok. 180 B na tag). `/api/revalidate` nie woła
  `revalidateTag`, tylko handler cache wspólnego, więc ta lista się nie zapełnia; gdyby coś ją wołało, kubełki
  ograniczają ją do 65 537 wpisów (65 536 kubełków i `catalog`), niezależnie od liczby produktów i liczby zmian
  (pomiar: `docs/reports/isr-tag-revalidation-2026-11-24.md`).
- Tagi wpisów trzyma handler w haszu `store:<buildId>:__sharedTags__` (pole na wpis), a czas wygaśnięcia wpisów
  (1,5 × `revalidate`) w `store:<buildId>:__sharedTagsTtl__`. Rewalidacja tagu przegląda oba hasze w całości (`HSCAN`) i usuwa przy tym
  pola wpisów po czasie; pole wpisu wypartego przez LRU zostaje do swojego czasu. Koszt rewalidacji rośnie więc
  z liczbą wpisów zapisanych w ostatnich 1,5 × `revalidate` (pomiar w „Ryzyka i ograniczenia”). Odczyt wpisu bez pola
  w haszu albo z tagiem rewalidowanym po jego zapisie usuwa wpis i daje `MISS`, więc wyparty hasz to same `MISS`,
  nigdy stara strona.
- Testy: `tests/isr-cache.test.ts` (konfiguracja), `tests/cache-handler.test.ts` (build, dev, brak adresu, opcje
  klienta, log awarii, prefiks buildu, odczyt, zapis, sprzątanie i rewalidacja przy niedziałającym i zawieszonym
  Redisie w limicie czasu, trafienie, którego polecenia czekały na zajętą pętlę zdarzeń, limit przy pętli zajętej bez końca),
  `tests/cache-handler.integration.test.ts` (dwa handlery jak dwie repliki na Redisie cache stosu: wpis zapisany przez
  jeden czyta drugi, rewalidacja przez drugi usuwa go dla obu, wpis z innym tagiem zostaje) i `make -C apps/store
  check-isr-memory-cache` na buildzie produkcyjnym (`scripts/check-isr-memory-cache.mjs`): Redis cache ma `maxmemory`,
  `allkeys-lru` i nie zapisuje na dysk, po stronach produktów i unikalnych stronach 404 ponad `maxmemory` pliki
  w `.next/server` i `.next/cache` są takie same jak przed nimi, a stary wpis 404 znów daje `MISS`.

## Infrastruktura i środowisko

- Sekrety w `infra/scripts/init-env.sh` (generowane jak inne): `STORE_REVALIDATE_SECRET` (czytają go `api`,
  `worker` i `store`) i `VARNISH_PURGE_SECRET` (czytają go `api`, `worker` i `varnish`), z `.env.local`. `STORE_INTERNAL_URL` (`http://store:3000`) i `VARNISH_URL` (`http://varnish`) w środowisku
  API (nie sekrety). `API_CATALOG_URL` w środowisku sklepu.
- Tryb sklepu: zmienna `STORE_MODE` (`dev` domyślnie: `next dev`; `production`: `next build`, potem `next start`)
  w usłudze `store`. CI uruchamia stos do E2E z `STORE_MODE=production` (A5) i przekazuje tryb do kontenera `e2e`.
  Healthcheck `store` i jego `start_period` obejmują w trybie `production` także `npm ci` i `next build`, więc
  `make up` (`--wait`) kończy się dopiero, gdy sklep przyjmuje żądania; `make seed` (`purge-all`) i rewalidacje
  workera nie trafiają w startujący sklep.
- Varnish dostaje healthcheck; `api` i `worker` nie zależą od jego startu (worker przy niedostępnym Varnishu
  ponawia wiadomość).
- `make seed`: po seedach katalogu, cen, zamówień i stanów i po `catalog:reindex` `storefront:cache:purge-all`.

## Scenariusze błędów

| Sytuacja | Wynik |
|---|---|
| Nieznany slug | API 404; sklep: strona 404 z `noindex` |
| Slug spoza formatu `Slug` | strona 404 z `noindex` bez odczytu API |
| Błąd oferty albo szczegółów na stronie produktu | strona błędu, niecache'owana; przy odświeżeniu w tle (`revalidate = 3600`) zostaje poprzednia wersja |
| Varnish niedostępny | odczyty katalogu sklepu kończą się błędem (lista: `app/error.tsx`); koszyk działa |
| Redis cache niedostępny albo zawieszony | odczyt cache po najwyżej 200 ms to `MISS`: strony renderują się bez cache, bez 5xx; rewalidacja nie dociera (log), wpis zostaje do końca `revalidate` |
| Purge albo rewalidacja nie powiodła się | ponowienia Messengera, potem `failed`; do tego czasu dane do 1 h stare |
| Wariant ze zdarzenia nieznany Catalogowi | wiadomość obsłużona bez unieważnienia |
| `POST /api/revalidate` bez sekretu lub ze złym | 401, bez rewalidacji |
| `PURGE` bez `X-Purge-Token`, ze złym albo spoza ACL | 403, nic nie jest usuwane |
| Wariant wykupiony po wyrenderowaniu strony | dodanie do koszyka: 409 jak dziś; strona odświeżona po zdarzeniu |

## Koszyk i checkout: weryfikacja ceny i dostępności

Cache nie wpływa na koszyk ani checkout. Backend weryfikuje cenę i dostępność przy każdej operacji, niezależnie od cache:
- dodanie do koszyka (`AddCartItemHandler` → `Cart::add` z ofertą wariantu z portów `CartPrices` i
  `StockAvailability`, czyli Pricing `GetCurrentPrices` i Inventory `GetStockLevels` z bazy): wariant bez aktualnej
  ceny albo z `available = 0` daje 409 `ProductNotPurchasable`;
- widok koszyka (`CartViewBuilder`) liczy kwoty i stany linii z bieżących cen i stanów;
- złożenie zamówienia (`PlaceOrderHandler`, `docs/features/checkout/spec.md`): bieżące ceny (`OrderPrices`),
  409 `OrderTotalChanged`, gdy kwota różni się od widzianej przez klienta, i rezerwacja zapasu (`ReserveStock`,
  409 `InsufficientStockForOrder`).
Koszyk i checkout idą do API bezpośrednio (`API_INTERNAL_URL`, A1), nigdy przez Varnish ani ISR.

## Galeria i powiększenie

Wygląd i układ: `docs/features/visual-design/spec.md` („Karta produktu `/p/[slug]`”, decyzja D6) i makieta
`docs/features/visual-design/mockups/kierunek.html`. Komponent `ProductGallery` (`apps/store/src/catalog/`, Client
Component renderowany też na serwerze) dostaje `images` (rozmiar `product`) i `zoomImages` (rozmiar `zoom`) z API,
zdjęcia w kolejności z API; zdjęcie bez wariantu WebP jest pomijane razem ze swoim odpowiednikiem `zoom`.

- **HTML z serwera i ISR** zawiera całą galerię: pasek zdjęć z przewijaniem poziomym i przyciąganiem (CSS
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
  (`e2e/tests/product-gallery.spec.ts`, produkt demo „Narty skiturowe Stavro Grań 95” z trzema zdjęciami): mysz,
  klawiatura, dotyk na 375 px (rzeczywiste zdarzenia dotyku z `Input.dispatchTouchEvent`), brak zmiany adresu po
  miniaturze, ta sama pozycja nazwy i „Do koszyka” z JavaScriptem i bez, brak pobrania pliku 2560 px, axe (także z
  otwartym powiększeniem) na 1440 i 375 px; kolejność elementów galerii w dokumencie równa ich położeniu i sekwencja
  Tab na 1440 i 375 px.

## Kryteria akceptacji

1. `/p/<slug>` pokazuje nazwę, ścieżkę kategorii, galerię zdjęć z powiększeniem, krótki opis, cenę, dostępność i wybór wariantu; gość
   i klient dodają wybrany wariant do koszyka.
2. Strona ma tytuł, opis, kanoniczny adres, Open Graph i JSON-LD `Product` (oferty wariantów z ceną) oraz
   `BreadcrumbList`; nieznany slug daje 404.
2a. Karta pokazuje markę, sekcje „Opis” i „Parametry” oraz kod produktu i EAN wariantu; JSON-LD ma `brand`, `sku` i `gtin`
   według sekcji „Strona `/p/[slug]`”; produkt bez tych danych nie ma na karcie marki, sekcji „Opis” i „Parametry” ani kodów, a jego JSON-LD nie ma `brand`, `sku` ani `gtin`.
3. Strona produktu jest serwowana z cache ISR (na buildzie produkcyjnym drugie wejście: `x-nextjs-cache: HIT`).
4. Odczyty katalogu sklepu przechodzą przez Varnish; koszyk, logowanie i żądania z `Authorization` lub `Cookie`
   nigdy nie są cache'owane.
5. Zmiana ceny w panelu jest widoczna na stronie produktu i na liście w ciągu 20 s mimo `s-maxage=3600`
   (purge xkey i rewalidacja ISR). Na buildzie produkcyjnym pierwsze wejście po obsłudze zdarzenia na stronę produktu
   i na listę pokazuje już nową cenę.
6. Przyjęcie towaru zmieniające poziom dostępności jest widoczne na stronie produktu w ciągu 20 s.
7. Po `make seed` sklep nie pokazuje danych sprzed seeda (pełne unieważnienie).
8. Catalog nie zależy od Pricing ani Inventory; konsumenci są w contextach publikujących (Deptrac).
9. `PURGE` bez poprawnego tokenu albo spoza ACL nic nie usuwa; obraz Varnisha ma `vmod_xkey` (pokazane komendą).

## Testy

- Jednostkowe: `VariantPrice` rejestruje `VariantPriceChanged` przy każdej zmianie; `StockItem` rejestruje
  `StockLevelChanged` tylko przy zmianie poziomu (przejścia `out_of_stock`↔`low_stock`↔`in_stock`, operacje bez
  zmiany, zatwierdzenie); konsumenci z dublerem `StorefrontCache` (kolejność, wariant nieznany, źródło `seed` bez
  unieważnienia, błąd).
- Integracyjne zdarzeń: `ReconcileTax` z odrzuconym zapisem (konflikt) nie zostawia zdarzenia w outboxie.
- Integracyjne: `GetProductBySlug` (ścieżka kategorii, zdjęcia w kolejności i w rozmiarze `zoom`, warianty i wartości, nieznany slug);
  zdarzenia trafiają do outboxu w transakcji i znikają przy rollbacku (także savepoint w Inventory); `StorefrontCache`
  wobec dublera HTTP (nagłówki, kolejność, błąd purge zatrzymuje rewalidację, błąd rewalidacji to wyjątek).
- Funkcjonalne API: `GET /api/v1/products/{slug}` (200, 404, zły format, 401 przy złym tokenie, nagłówki
  `Cache-Control` i `xkey`); nagłówki `xkey` listy, kategorii i ofert; `storefront:cache:purge-all` (0 i 2 przy
  niedostępnym Varnishu).
- VCL: `varnishtest` (sekcja „Varnish”).
- Vitest: strona produktu (cena „od”/„X zł”, oznaczenie „Promocja” i linia Omnibus przed i po wyborze wariantu oraz ich brak
  bez promocji i przy `lowestPriorGross = null`, wybór osi i wyłączone wartości według kolejności osi, oś późniejsza wyłączona przed wyborem wcześniejszej, czyszczenie niezgodnego wyboru późniejszej osi, przypadek „czarne, 42” i „białe, 44” bez blokady, brak
  odznaczania drugim kliknięciem, automatyczny wybór jedynego wariantu możliwego do kupienia, jeden wariant, brak
  wariantu możliwego do kupienia, wariant spoza oferty), widok karty (marka, sekcje „Opis” i „Parametry”, kody wariantu: jeden wariant także niedostępny, wiele po wyborze, pierwszy render bez kodów), strażnik kształtu odpowiedzi szczegółów z nowymi polami, metadane i JSON-LD (`brand`, `sku`, `gtin` tylko przy niepustym polu, wariant z `ean` i pustym `gtin`, produkt bez marki i kodów bez `brand`, `sku` i `gtin`; oferty tylko z ceną, `priceValidUntil` promocji także dla końca o 00:00 czasu warszawskiego, mapowanie dostępności, ucieczka `<`), 404,
  błąd oferty; `/api/revalidate` (401, 400, 503 bez sekretu i bez potwierdzenia cache, 200 dopiero po potwierdzeniu); kafelek z linkiem; odczyty katalogu idą pod
  `API_CATALOG_URL`, a koszyk i logowanie pod `API_INTERNAL_URL`.
- Funkcjonalne/integracyjne `StorefrontCache` i `purge-all`: sklep odpowiadający po kilku sekundach (mieści się
  w limicie), ponowienia `purge-all` i kod 2 po ostatniej próbie.
- E2E (`make e2e`; w CI na buildzie produkcyjnym):
  - `product-page.spec.ts`: z listy do strony „Buty szosowe Tarvik Asfalt 200”, ścieżka, zdjęcie, JSON-LD, wybór
    „czarne” i „42”, cena i poziom wariantu, dodanie do koszyka jako gość, linia z etykietą; to samo jako zalogowany
    klient; nieznany slug → 404; drugie wejście
    na stronę z `x-nextjs-cache: HIT` (tylko przy `STORE_MODE=production`);
  - `product-gallery.spec.ts`: galeria i powiększenie (patrz „Galeria i powiększenie”);
  - `product-data.spec.ts`: produkt utworzony w panelu z marką, opisem (akapity, znacznik `<script>` pokazany dosłownie),
    parametrami i dwoma wariantami (EAN globalny i EAN z prefiksem „2”), z ceną i zapasem; po publikacji karta
    pokazuje nowe pola, kody wariantu dopiero po jego wyborze, a JSON-LD ma `brand`, `sku` obu wariantów i `gtin` tylko
    pierwszego; 375 px bez poziomego przewijania; przechodzi w trybie dev i na buildzie produkcyjnym;
  - `price-change.spec.ts`: nowa cena widoczna na stronie produktu i na liście w ciągu 20 s;
  - `stock-receipt.spec.ts`: po przyjęciu strona produktu pokazuje „Dostępny” w ciągu 20 s;
  - `product-page-freshness.spec.ts` (tylko `STORE_MODE=production`, czyli w CI; w trybie dev pominięty z adnotacją)
    sprawdza P5: produkt z wariantem domyślnym („Hantle regulowane Lumora Para 10”); dwa wejścia na `/p/<slug>`,
    drugie z `x-nextjs-cache: HIT`; zmiana ceny w panelu; test odpytuje `/p/<slug>` żądaniem HTTP, dopóki odpowiedź
    jest `HIT` ze starą ceną (strona w cache przed obsługą zdarzenia), najwyżej 20 s; pierwsza odpowiedź inna niż
    `HIT` (obsłużone zdarzenie) ma już nową cenę w treści i w JSON-LD; zaraz potem pierwsze wejście na listę
    (kategoria produktu) pokazuje nową cenę na kafelku. Żadna odpowiedź po pierwszej nowej cenie nie wraca do starej.

## Ryzyka i ograniczenia

- Rewalidacja przegląda cały hasz tagów Redisa cache (`HSCAN`, „Cache ISR”): przy zwykłym ruchu to kilka tysięcy pól,
  ale seria unikalnych adresów (np. robot na nieznanych slugach) dodaje pole na każdy adres na 1,5 × `revalidate`
  (90 min), także po wyparciu wpisu. Każdy render listingu (`docs/features/search/spec.md`, „Cache HTML listingów”)
  też dodaje pole, które najbliższa rewalidacja po jego wygaśnięciu (6 s) usuwa; bez rewalidacji pola listingów
  rosną z liczbą renderów listingów. Wtedy każda rewalidacja czyta cały hasz do pamięci sklepu, a seria zdarzeń
  (np. zmiana wielu cen) mnoży ten koszt. Pomiar porównawczy (stos Compose pod obciążeniem innych stosów, 2026-12-02):
  jedna rewalidacja trwa 13 ms przy 3 tys. pól, 58 ms przy 30 tys., 189 ms przy 100 tys. i 693 ms przy 300 tys. (hasz
  tagów 34 MiB, drugi tyle samo, oba wliczają się w `maxmemory`). Granicę daje liczba renderów sklepu w 90 min, nie
  konfiguracja. Rewalidacja biegnie przed odpowiedzią `/api/revalidate`, więc wydłuża obsługę zdarzenia w API o swój
  czas i zajmuje CPU sklepu. Od ok. 100 tys. pól przekracza limit 200 ms (log `did not finish within`): sklep
  odpowiada 503, choć polecenia kończą się w tle, a API ponawia wiadomość; przy stale tak dużym haszu każda próba
  kończy się tak samo i wiadomość po ok. 26 minutach trafia do `failed`. Decyzja właściciela (2026-12-02): skan
  zostaje, a jego koszt i limit sprawdzi pomiar programu wydajności; rozwiązaniem przy wzroście byłby osobny, dłuższy
  limit rewalidacji albo indeks tag → klucze zamiast skanu całego hasza. API wysyła w jednym żądaniu najwyżej dwa tagi
  (produkt i jego slug), więc żądanie trwa najwyżej dwa skany.
- Rewalidacja, której Redis cache nie potwierdził (zerwane połączenie, zawieszenie, przekroczony limit), daje 503
  i log w sklepie, a API ponawia wiadomość z `events`; po powrocie Redisa najbliższe ponowienie usuwa wpisy. Po
  wyczerpaniu ponowień (ok. 26 minut) wiadomość jest w `failed`, a strona zostaje do końca swojego `revalidate` (1 h)
  albo do ponowienia z `failed`. Restart Redisa cache to pusty cache. Pierwsza rewalidacja w procesie, który jeszcze
  nie połączył się z Redisem cache (zaraz po starcie), też daje 503 i jest ponawiana.
- W trakcie wdrożenia sklepu działają pody dwóch buildów z osobnymi kluczami; rewalidacja, która trafi do poda starego
  buildu, nie usuwa wpisów nowego. Zamyka to job `purge-caches` (rewalidacja `catalog`), który czeka na rollout `store`
  i `store-checkout`.
- ISR działa tylko na buildzie produkcyjnym; `next dev` renderuje przy każdym żądaniu, więc lokalne E2E w trybie dev
  nie sprawdzają cache ISR (sprawdza je CI).
- Między zapisem a unieważnieniem mijają sekundy (outbox → RabbitMQ → konsument); w tym czasie strona i Varnish
  pokazują poprzedni stan. Dodanie do koszyka i tak sprawdza cenę i stan w API.
- Rezerwacje składanych zamówień zmieniają poziom dostępności i publikują `StockLevelChanged` (więcej purge przy
  dużym ruchu).
- Lokalny `.env.local` bez `VARNISH_PURGE_SECRET` albo `STORE_REVALIDATE_SECRET` zatrzymuje `make up` z komunikatem.
  Te dwa sekrety nie wymagają świeżych wolumenów: wystarczy dopisać je ręcznie (losowa wartość hex), mimo że komunikat
  skryptu proponuje odtworzenie stosu.
- Wyścig: odczyt API rozpoczęty przed commitem zmiany i zapisany w Varnishu już po purge zostaje jako stara wersja do
  `s-maxage` (1 h). Okno jest bardzo małe (dłuższe niż droga outbox → RabbitMQ → konsument); bez drugiego purge.
- Nieudany seed przerywa `make seed` przed `purge-all`: Varnish i ISR mogą trzymać dane sprzed seeda do 1 h (albo do
  ponownego `make seed` lub ręcznego `purge-all`).
- Sekret `PURGE` jest porównywany w VCL zwykłym porównaniem napisów (nie w stałym czasie); Varnish jest dostępny
  tylko w sieci compose, a ACL zawęża nadawców.
- Cache ISR mieści ok. 1600 stron produktu: przy katalogu w skali wejście na rzadko odwiedzaną stronę zwykle renderuje
  ją od nowa (ok. 39 ms CPU zamiast ok. 1 ms, audyt wydajności), a seria unikalnych adresów (ok. 3200 nieznanych
  slugów) wypycha z cache także strony odwiedzane często. Koszt CPU renderu pod ruchem robotów: PERFORMANCE (#781).
- Zbędne unieważnienia przez kubełki tagów (stała lista rewalidowanych tagów Next, „Cache ISR”): zmiana produktu
  unieważnia też wpisy cache, których tag trafił do tego samego kubełka. Cache mieści najwyżej ok. 3200 przypisań do
  65 536 kubełków (ok. 1600 stron produktu po dwa kubełki albo ok. 3200 stron 404 po jednym), więc rewalidowany tag
  trafia w cudzy wpis z prawdopodobieństwem ok. 5%, a zmiana produktu rewalidowana dwoma tagami (identyfikator i slug)
  ok. 10%. Kolizja może unieważnić kilka wpisów naraz (strony kilku produktów i strony 404, razem z odczytami `fetch`
  z tym tagiem); skutek dla każdego to jeden dodatkowy render przy następnym wejściu (ok. 39 ms CPU). Strona nigdy nie
  jest przez to starsza: unieważniane są zawsze co najmniej wpisy z tagami zmienionego produktu.
- Seed publikuje zdarzenie dla każdej ceny i zmiany poziomu (ok. 2 tys. wiadomości); konsument potwierdza je bez
  wywołań HTTP.
- Wydajność nie jest potwierdzona testami obciążeniowymi.
