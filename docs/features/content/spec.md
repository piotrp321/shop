# CONTENT: treści sklepu edytowane w panelu

Issue: #1361. Operator zmienia z panelu banery strony głównej, sekcje produktowe i wyróżnione kategorie strony głównej
oraz treść sześciu stron informacyjnych sklepu. Bez CMS-a, page buildera, biblioteki mediów, nowych ról i zadań
harmonogramu. Wygląd sklepu: Framo, Megastore 1 (`docs/features/store-design/spec.md`); panel: Paces, Minimal.

## Model (kontekst `Content`, `apps/api/src/Content`)

- **Baner** (`content_banner`): kolejność (`position`), zdjęcie (`image_key` z Garage, `image_alt`), etykieta
  (`eyebrow`, do 60 znaków), tytuł (do 80), tekst (do 200), link wewnętrzny (`link_path`: ścieżka sklepu zaczynająca się
  od `/`, bez `//` i znaków sterujących; do 200 znaków) z etykietą przycisku (`link_label`, do 40; link wymaga etykiety, etykieta bez linku jest zapisywana i nie jest pokazywana), `active`, okno
  wyświetlania `visible_from` / `visible_until` (opcjonalne, `visible_until` po `visible_from`), `version`. Najwyżej 10
  banerów (11. to 409; usunięcie banera zwalnia miejsce, a `active` tylko go ukrywa). Widoczny jest baner aktywny, którego okno obejmuje „teraz”; lista banerów w panelu niesie `display` (`visible`, `scheduled`, `ended`, `inactive`), liczone przy odczycie tą samą regułą (`Banner::displayAt`); kolejność rosnąco po `position`, potem po `id`.
- **Sekcja strony głównej** (`content_home_section`): `kind` ∈ `new` (najnowsze produkty, `sort=newest`), `promotions`
  (produkty w promocji), `category` (produkty wybranej kategorii, `category_id`), `title` (do 80), `position`, `active`,
  `version`. Najwyżej 8 sekcji (9. to 409; usunięcie zwalnia miejsce). Produkty sekcji `new` i `category` sklep czyta istniejącym odczytem katalogu (bez zmian w Elasticsearch);
  sekcja `category` bez istniejącej kategorii jest pomijana. Sekcja bez produktów nie jest renderowana. Produkty sekcji
  `promotions` dostarcza `GET /api/v1/content/home` w polu `products` sekcji (dla pozostałych rodzajów `null`): do 8
  kafli w kształcie `ProductListItem` listy, bez Elasticsearch. Pricing zwraca warianty promocji aktywnych teraz
  (`ListPromotedVariantIds`: do 200, najnowszy start promocji pierwszy, po indeksie `pricing_promotion_starts_at_id_idx`),
  Catalog z Postgresa opublikowane produkty tych wariantów w tej kolejności, każdy raz (`ListPromotedProducts`; szkic
  pominięty), a Content łączy oba zapytania adapterem na `query.bus`. Sekcja obejmuje wyłącznie warianty wskazane w promocji katalogowej; promocja na całą kategorię (zasięg liczony dynamicznie) nie wchodzi do niej, bo dokument indeksu niesie tylko cenę efektywną (`docs/features/es-index/spec.md`, D1), więc „produkt obniżony” nie da się odfiltrować w Elasticsearch bez nowych pól ani liczenia promocji przy zapytaniu. Formularz sekcji mówi to wprost. Odpowiedź zostaje `no-store`, stronę `/` trzyma
  Varnish 30 s bez tagu; ceny i promocje kafli sklep dociąga istniejącym `product-offers`.
- **Wyróżnione kategorie** (`content_featured_category`): uporządkowana lista (do 12) identyfikatorów kategorii,
  zapisywana w całości jednym wierszem (bez zapisu: lista pusta w wersji 0, pierwszy zapis idzie z `version` 0); zastępuje działy zapisane w kodzie (`departments.ts`), brak wpisów = brak sekcji kart działów.
- **Strona informacyjna** (`content_page`): stały zbiór slugów `kontakt`, `dostawa-i-platnosci`,
  `zwroty-i-reklamacje`, `regulamin`, `o-demo`, `polityka-prywatnosci` (trasy, ikony i karty linków zostają w kodzie
  sklepu; nowych stron się nie zakłada ani nie usuwa). Pola: `title` (do 120), `lead` (do 400), `sections` (lista do 20
  `{heading ≤120, body ≤4000}`), `version`. Strony tworzy seed (migracja schematu nie wypełnia danych); brakująca strona to 404.
- **Format tekstu bez HTML-a:** `lead` i `body` to czysty tekst. Pusta linia rozdziela akapity; adresy `http(s)://…`
  i e-maile sklep zamienia w linki (`rel="noopener"`), reszta jest tekstem (React escapuje). Znaczniki nie mają
  znaczenia, więc XSS jest wykluczony z konstrukcji. Tekst przechodzi przez `App\Shared\Domain\Text` (znaki sterujące
  i same białe znaki Unicode odrzucone).
- Usunięcie banera i sekcji: zwykły `DELETE` wiersza (bez soft delete i archiwum), sprawdzony wersją jak zapis. Zdjęcie baneru zostaje w Garage (bez sprzątania, jak oryginały produktów).
- Edycja: optimistic locking (`version`) każdego wiersza; lista banerów i sekcji ma zmianę kolejności przez `position`
  w edycji wiersza (bez osobnego endpointu przestawiania).

## Obrazy

Jeden mechanizm: upload `POST /api/v1/admin/product-images` (te same limity i walidacja treści; klucz `originals/<sha>.<ext>`),
potem `image_key` w banerze; `ProductImageStorage::exists` sprawdza klucz przy zapisie (422 dla nieznanego). Adres
podpisuje API (`ImageUrlGenerator`, nowy rozmiar `ImageSize::Banner`: kadr 4:5, szerokości 320/480/768, WebP);
klucz imgproxy nie trafia do frontów. Panel pokazuje podgląd `Thumbnail`.

## API

- Publiczne (sklep, bez uwierzytelnienia, `/api/v1/content/…`, nie przechodzą przez cache Varnisha API):
  `GET /content/home` → `{banners[{id, eyebrow, title, text, linkPath, linkLabel, image: ImageView}], sections[{id,
  kind, title, categoryId?}], featuredCategoryIds[]}` (tylko widoczne i aktywne); `GET /content/pages/{slug}` →
  `{slug, title, lead, sections[{heading, body}], updatedAt}` (404 dla nieznanego albo niezałożonego slugu).
- Panel (`/api/v1/admin/content/…`, rola `admin` albo `marketing`, głosowanie `MANAGE_CONTENT`): `banners` (GET lista,
  POST, GET/PUT/DELETE `{id}`; `DELETE …/{id}?version=` → 204, zła `version` 409, brak 404, brak `version` 400), `home-sections` (jak banery), `featured-categories` (GET, PUT `{categoryIds[], version}`),
  `pages` (GET lista pełnych stron, GET/PUT `{slug}`). Błędy: 4xx z polem naruszenia, komunikaty po polsku, nigdy 500.
  Wartość odrzucona przez domenę (reguła tekstu, limit, link, okno wyświetlania, nieistniejące zdjęcie albo kategoria) to
  422 przy swoim polu (`sections[i].heading`, `categoryIds[i]`); zły kształt treści to 422 przed domeną. Zapis ze starą
  `version` to 409 (`ContentModifiedConcurrently`), nieznany identyfikator 404.
  Wersja jest sprawdzana przed zdjęciem: przy zmianie baneru istnienie zdjęcia w Garage jest sprawdzane tylko dla
  nowego klucza (wyłączenie baneru działa przy niedostępnym Garage). Identyfikator kategorii (wyróżnione kategorie i
  sekcja) to UUID w dowolnej wielkości liter, zapisywany małymi literami (`ContentRules::categoryId`).

## Cache (wariant B)

- Strona `/` jest w Varnishu (TTL 30 s, tag `home` nadaje VCL); każdy zapis i usunięcie treści strony głównej (banery, sekcje,
  wyróżnione kategorie) wywołuje po zatwierdzeniu transakcji `StorefrontCache::invalidateTags(['home'])` (`CacheTags::HOME`, podwójny PURGE) przez port
  `HomeStorefrontCache`; błąd Varnisha jest tylko logowany (bez zdarzenia i ponowień jak w katalogu), więc strona starzeje się najwyżej o TTL. Okna
  `visible_from/until` zaczynają działać najpóźniej po 30 s (TTL), bez zadań workera.
- Strony informacyjne nie są w Varnishu (VCL przepuszcza je na sklep) i sklep renderuje je przy każdym żądaniu z odczytu
  API: zmiana jest widoczna od razu, bez purge. Błąd Varnisha po zapisie nie cofa zapisu (jak w katalogu).

## Dane demo

`content:seed-demo` (w `bin/seed-demo`, po katalogu) wgrywa zdjęcia z `apps/api/fixtures/images/` do Garage i tworzy z
`fixtures/content.yaml`: trzy banery hero (jak slajdy Megastore 1) oraz banery o innym stanie (zaplanowany: `startsInDays` z `days`,
wyłączony: `active: false`), kilka sekcji (jedna wyłączona: `active: false`) (nowości, promocje, wybrana kategoria),
wyróżnione kategorie (działy z drzewa po slugach) i komplet sześciu stron informacyjnych o treści zgodnej z demo.
Cały plik (treść, kategorie, zdjęcia, powtórzone wyróżnione kategorie) jest sprawdzany i zdjęcia są wgrane przed
kasowaniem treści: błąd kończy polecenie komunikatem bez zmian w danych.
Po `regenerate` sklep wygląda jak gotowy projekt pokazowy.

## Sklep i panel

- Sklep: hero to karuzela banerów (dostępna z klawiatury, pauza przy najechaniu i fokusie, `prefers-reduced-motion`
  bez animacji; pierwszy slajd z priorytetem ładowania), kafle boczne i lista działów z wyróżnionych kategorii,
  sekcje produktowe pod tablicą w układzie sekcji Megastore (`SectionHead` + siatka kart, 8 produktów, istniejący odczyt
  listy `sort=newest` albo `category`); 375 px sprawdzone. Brak banerów = sama lista działów i listing. Zdjęcia działów są statyczne
  w sklepie, wybierane po slugu kategorii (kategoria bez zdjęcia w mapie jest bez zdjęcia), a banery są w Garage. Sekcja `promotions` bierze produkty z pola `products` odpowiedzi treści, nie z odczytu listy (oferty: jedno żądanie `product-offers`; sekcja bez linku „Zobacz wszystkie”). Strona `/` czyta treść tylko w stanie domyślnym. Strony informacyjne renderują treść z API w
  istniejącym `LegalPage`.
- Panel: pozycja menu „Treści” z ekranami: banery, sekcje strony głównej (z wyróżnionymi kategoriami), strony
  informacyjne; formularze na istniejących komponentach, upload zdjęcia jak w produkcie. Listy banerów i sekcji mają akcję „Usuń” z potwierdzeniem (`ConfirmDialog`); po usunięciu lista jest czytana ponownie, a fokus wraca na nagłówek.
