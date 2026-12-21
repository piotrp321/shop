# Adresy sklepu i SEO

Struktura adresów stron sklepu, publiczne ID produktu, slug produktu liczony z nazwy, adresy kategorii z historią,
indeksowanie i ich związek z cache Varnisha. Mapa strony: `docs/features/seo/spec.md`; cache HTML:
`docs/features/frontend-cache/spec.md`; przekierowania kategorii i drzewo: `docs/features/admin-features/spec.md`.

## Adresy

| Strona | Wzorzec | Przykład | Indeksowana |
|---|---|---|---|
| Strona główna (wszystkie produkty) | `/` | `/` | tak |
| Kolejna strona listy wszystkich produktów | `/{strona}` | `/2` | tak |
| Kategoria i podkategoria | `/{ścieżka slugów}` | `/elektronika/smartfony` | tak |
| Kolejna strona kategorii | `/{ścieżka slugów}/{strona}` | `/elektronika/smartfony/2` | tak |
| Produkt | `/p{publicId}-{slug}` | `/p123456-samsung-galaxy-s25` | tak (opublikowany) |
| Wyszukiwarka | `/szukaj/{fraza}` | `/szukaj/samsung` | nie |
| Kolejna strona wyszukiwarki | `/szukaj/{fraza}/{strona}` | `/szukaj/samsung/2` | nie |

- **Strona** to liczba całkowita od 2 (`[1-9][0-9]*`, najwyżej 9 cyfr). Pierwsza strona nie ma numeru: `/1` na końcu
  adresu daje 308 na adres bez numeru z tymi samymi parametrami. Strona za ostatnią (`page > pageCount` z API), zero,
  wiodące zera albo inna postać segmentu: 404. Pusta kategoria i wyszukiwanie bez trafień na pierwszej stronie: 200.
- **Filtry i sortowanie** zostają w query stringu z dotychczasowymi nazwami (`o`, `sort`, `cena-od`, `cena-do`,
  `dostepne`, w wyszukiwarce także `kategoria`). Parametru `page` nie ma: nieznany parametr sklep pomija, a Varnish nie
  trzyma takiej strony (F2 cache HTML).
- **Fraza** to jeden segment ścieżki zakodowany `encodeURIComponent` (spacja `%20`, `/` `%2F`, `?` `%3F`, `#` `%23`,
  `%` `%25`, `+` `%2B`, polskie znaki jako UTF-8). Next.js podaje parametr w postaci zakodowanej (znormalizowanej do
  wielkich liter szesnastkowych), sklep go dekoduje (`decodeURIComponent`); segment, którego nie da się zdekodować, to
  404. Fraza jest przycinana (białe znaki i NUL na końcach) i obcinana do 100 znaków; adres, którego zdekodowana fraza
  różni się od znormalizowanej, daje 308 na adres kanoniczny. Fraza krótsza niż 2 znaki: strona „Wpisz co najmniej
  2 znaki” (200, `noindex`). Pole wyszukiwarki z JavaScriptem przechodzi od razu na
  `/szukaj/{fraza}`. Formularz bez JavaScriptu wysyła `GET /szukaj?q=…`: ta trasa odpowiada 307 na `/szukaj/{fraza}`
  (to cel formularza, nie stary adres; formularz nie ma innych parametrów); `/szukaj` bez frazy to ta sama strona
  „Wpisz co najmniej 2 znaki”.
- **Routing**: standardowe trasy dynamiczne App Routera. `app/[...path]/page.tsx` rozpoznaje produkt (jeden segment
  `p<cyfry>` z opcjonalnym `-<slug>`), numer strony (ostatni segment z samych cyfr) i ścieżkę kategorii; trasy
  statyczne (`/szukaj`, `/konto`, `/cart` …) mają w Next.js pierwszeństwo. Wyszukiwarka:
  `app/szukaj/[phrase]/[[...page]]` (więcej niż jeden segment po frazie to 404); pole wyszukiwarki z frazą daje slot
  `@search` tej samej ścieżki. Rozbiór ścieżek: `src/catalog/catalog-href.ts` i `src/catalog/search-path.ts`.
- Brak kompatybilności wstecz: adresy `/p/{slug}`, `/c/{ścieżka}`, `?page=n` i `/?category=<id>` nie istnieją (404 albo
  zwykła strona bez parametru), bez przekierowań migracyjnych.

## Publiczne ID produktu

- `catalog_product.public_id BIGINT GENERATED ALWAYS AS IDENTITY (START 1, MAXVALUE 9007199254740991)` z ograniczeniem
  unikalności `catalog_product_public_id_key` (jego indeks obsługuje odczyt sklepu). UUID zostaje kluczem głównym
  i identyfikatorem w API panelu, zdarzeniach i relacjach.
- Numer nadaje PostgreSQL przy wstawieniu (ORM: kolumna generowana przy `INSERT`, odczytywana po zapisie; generator
  danych i `COPY` jej nie podają). `ALWAYS` odrzuca podanie wartości, kolumna nie jest aktualizowana, a sekwencja
  nie cofa się (seedy nie używają `RESTART IDENTITY`), więc numer jest niezmienny i nie wraca do użytku.
- **Bezstratność**: górna granica sekwencji to `Number.MAX_SAFE_INTEGER`, więc liczba w JSON jest dokładna w PHP
  (`int` 64-bitowy), w Elasticsearchu (`long`) i w TypeScript (`number`). Sklep przekazuje numer z adresu do API jako
  tekst cyfr (`[1-9][0-9]{0,15}`); API odrzuca wartość spoza zakresu (404 jak nieznany produkt).
- Odczyt sklepu: `GET /api/v1/product-views/{publicId}` i `GET /api/v1/products/{publicId}` (tylko opublikowany produkt; inny i nieistniejący: 404). Odpowiedzi
  sklepu (szczegóły, lista) i panelu (lista produktów, edycja) mają `publicId` i `slug`.

## Slug produktu

- Liczony przy każdym odczycie z bieżącej nazwy przez `ProductSlug::of()` w Catalog (Symfony `AsciiSlugger`, małe
  litery: transliteracja polskich i innych znaków, myślniki między słowami, bez znaków specjalnych); nazwa bez litery
  i cyfry daje `produkt`. Jedyna implementacja: API podaje `slug` w odpowiedziach, mapa strony liczy go tą samą klasą,
  fronty tylko składają adres (`productHref` sklepu, podgląd w panelu).
- Nie jest przechowywany w bazie ani w indeksie, nie musi być unikalny i nie ma edycji w panelu ani kolumny w imporcie
  i eksporcie CSV.
- Adres produktu z poprawnym ID i innym slugiem (także bez sluga) daje 308 na adres kanoniczny (pusta query). Zmiana
  nazwy zmienia adres kanoniczny; stare adresy przekierowuje ten sam mechanizm, bez historii slugów.

## Kategorie

- Adres to pełna ścieżka slugów od korzenia (`CategoryNode.path`). Slug jest zapisany w bazie i edytowalny w panelu;
  zmiana nazwy go nie zmienia. Unikalność wśród rodzeństwa, także korzeni: indeksy unikalne
  `catalog_category_parent_slug_key` i częściowy `catalog_category_root_slug_key`.
- **Zarezerwowane slugi**:
  - na każdym poziomie: same cyfry (segment numeru strony) — format `CategorySlug`, 422 z naruszeniem pola `slug`;
  - w korzeniu (utworzenie, zmiana sluga, przeniesienie do korzenia): wzorzec adresu produktu `p<cyfry>` i
    `p<cyfry>-…` oraz trasy sklepu `CategorySlug::RESERVED_AT_ROOT` (`api`, `auth`, `cart`, `checkout`, `konto`,
    `o-demo`, `polityka-prywatnosci`, `sitemaps`, `szukaj`, `zamowienie`; inne ścieżki systemowe, jak `_next`
    i `sitemap.xml`, nie mają formatu slugu) — 409 `category-slug-reserved` z komunikatem, który panel pokazuje przy
    polu slugu, jak `category-slug-taken`. Nowa trasa najwyższego poziomu w `apps/store/app` dopisuje się do tej listy
    i do VCL (`page_recv`).
- **Historia adresów**: zmiana sluga albo przeniesienie zapisuje stare ścieżki kategorii i jej poddrzewa w
  `catalog_category_redirect (old_path → category_id)`. Wpis wskazuje kategorię, nie adres, więc przekierowanie
  prowadzi zawsze wprost na bieżącą ścieżkę (bez łańcuchów); ścieżka istniejącej kategorii wygrywa i usuwa wpis, więc
  nie ma pętli ani kolizji z bieżącym adresem; zarezerwowane slugi nie mogą trafić do historii, bo nie mogą być
  bieżące. Sklep: ścieżka spoza drzewa → `GET /api/v1/categories/redirect` → 308 na bieżącą ścieżkę z tym samym
  numerem strony i parametrami; brak wpisu → 404.
- Przeniesienie produktu między kategoriami nie zmienia jego adresu.

## SEO

- `noindex, follow`: wyszukiwarka (każda strona), listing z filtrem albo niestandardowym sortowaniem, „Nieprawidłowy
  filtr”, strony techniczne (koszyk, kasa, konto, zamówienie). Te adresy nie są blokowane w `robots.txt` poza
  dotychczasowymi (`/cart`, `/checkout`, `/konto`, `/auth/`, `/api/`), żeby robot czytał dyrektywę.
- **Canonical**: produkt — adres kanoniczny z bieżącym slugiem; listing — własny adres strony (`/elektronika/2`),
  a listing z filtrem albo niestandardowym sortowaniem — jego pierwsza strona bez query (`/elektronika`); wyszukiwarka — bez canonical (`noindex`).
- Linki poprzedniej i następnej strony prowadzą na adresy ścieżkowe; pierwsza strona bez numeru.
- JSON-LD: `Product` i `BreadcrumbList` produktu, `BreadcrumbList` kategorii, `Organization` i `WebSite` na `/`;
  adresy w nich są kanoniczne.
- 404 (`notFound()`, Varnish nie trzyma 404): nieznany i nieopublikowany produkt, ID poza zakresem, nieznana ścieżka
  kategorii bez wpisu historii, strona poza zakresem albo w złej postaci, niedekodowalna fraza.
- Mapa strony: `/`, każda kategoria `/{ścieżka}` i każdy opublikowany produkt `/p{publicId}-{slug}` z `lastmod`;
  bez kolejnych stron, filtrów, wyszukiwarki i adresów historycznych.

## Cache Varnisha

- VCL rozpoznaje rodzaj strony z adresu w postaci kanonicznej (F1 cache HTML): produkt `^/p[1-9][0-9]{0,15}(-<slug>)?`
  (parametry zapytania: bez cache), wyszukiwarka `^/szukaj/<fraza>(/<strona>)?`, listing `^(/<slug>){1,4}(/<strona>)?` poza zarezerwowanymi
  segmentami korzenia, strona główna `^/(<strona>)?`. Segment frazy w cache: tylko znaki niezakodowane
  `encodeURIComponent` i `%XX` wielkimi literami; inaczej strona idzie do sklepu bez cache.
- Tagi (F7): produkt `product-page-<publicId>` (każdy wariant adresu produktu, więc zmiana nazwy unieważnia stary
  adres); listing `listing-<ścieżka slugów>` wspólny dla wszystkich stron i filtrów kategorii; `/` i `/{strona}`
  `home`; wyszukiwarka `search`.
- Zmiana produktu unieważnia `product-<uuid>` (odczyty API) i `product-page-<publicId>` (HTML), dwa razy jak dotąd.
  Zmiana drzewa kategorii (slug, przeniesienie) unieważnia `catalog` (F11). Przekierowania (308) i 404 nie są
  zapisywane, więc błędne warianty sluga nie mnożą obiektów.

## Testy

API: `ProductSlug` (transliteracja, pusta nazwa), rezerwacje slugów kategorii (każdy poziom, korzeń, przeniesienie
do korzenia), odczyt po `publicId` (nieopublikowany, spoza zakresu), `public_id` z bazy po zapisie i w generatorze,
tagi unieważnienia, mapa strony. Sklep: rozbiór adresu (produkt, strona, ścieżka), kodowanie frazy (spacja, `/`, `%`,
`+`, polskie znaki, niedekodowalne), przekierowania (`/1`, zły slug, historia kategorii, formularz), 404 strony poza
zakresem, canonical i robots. VCL: rozpoznanie i tagi nowych adresów, rezerwacje, fraza. E2E: ścieżka zakupu na nowych
adresach, przekierowania i canonicale, mapa strony. Smoke k3d i k6 na nowych adresach.
