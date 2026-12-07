# Cache HTML sklepu w Varnishu (wariant B)

Specyfikacja docelowego cache stron katalogu sklepu, wybranego po benchmarku wariantów A–E (decyzja i uzasadnienie:
`docs/adr/storefront-framework.md`). Nie jest jeszcze wdrożona: do wdrożenia sklep działa na ISR w Redisie cache
(`docs/features/product-page/spec.md`, „Cache ISR”). Kod pomiarowy B: gałąź `perf/frontend-cache-c` (PR #1252),
z przełącznikiem `STORE_ISR_CACHE=off`, który wdrożenie zastępuje usunięciem ISR. Nazwy, których nie ma jeszcze
w `develop` (`x-store-xkey`, `PurgeStorefrontTags`, `STOREFRONT_SECOND_PURGE_DELAY_MS`, `src/catalog/cached-render.ts`,
zbiór oczekujących tagów kategorii), pochodzą z tej gałęzi.

## Układ

- Varnish jest jedynym cache odpowiedzi stron sklepu. Trzyma HTML stron `/`, `/p/<slug>`, `/c/<ścieżka>` i `/szukaj`.
- Nawigacja klienta (RSC) renderuje się w sklepie przy każdym żądaniu i nie trafia do żadnego cache. Przy awarii API
  render RSC potrafi dać 200 z błędem w treści (PoC E9–E12), więc nie może trafić do Varnisha.
- Sklep nie ma cache stron: bez ISR w Redisie, `redis-cache`, `cache-handler.mjs`, łatki Next.js i trasy
  `POST /api/revalidate`.
- Varnish przed API zostaje bez zmian. Odczyty sklepu, także RSC, idą do API przez niego.
- Poza zakresem bez zgody właściciela (ADR): Cache Components, własne handlery cache Next, druga warstwa cache stron,
  łatki Next.js.

## Wymagania

| ID | Wymaganie |
|---|---|
| F1 | Varnish trzyma tylko HTML `GET`/`HEAD` stron `/`, `/p/<slug>`, `/c/<ścieżka>` i `/szukaj` ze statusem 200, bez `Set-Cookie`, ze statycznego renderu sklepu (nagłówek `x-nextjs-cache` równy `HIT` albo `MISS`). `STALE`, brak nagłówka (render dynamiczny), inny status i każde żądanie RSC (`RSC`, `Next-Router-Prefetch`, `Next-Router-State-Tree`, parametr `_rsc`) idą do sklepu bez zapisu. |
| F2 | Klucz to ścieżka i parametry z listy strony (`LIST_PARAMS`/`SEARCH_PARAMS` z `apps/store/src/catalog/listing-cache.ts`; strona produktu bez parametrów), posortowane `std.querysort`. Host nie wchodzi do klucza (strony biorą adresy z `STORE_URL`), więc dowolny nagłówek `Host` nie mnoży obiektów. Parametry marketingowe (`utm_*`, `gclid`, `fbclid`, `msclkid`, `_ga`) są usuwane przed kluczem i nie dochodzą do sklepu; `page=1` jest usuwane. Adres z innym parametrem idzie do sklepu bez zapisu. Sklep dostaje adres znormalizowany. |
| F3 | Ochrona przed zatruciem: na tych ścieżkach Varnish usuwa `Cookie` i `Authorization` żądania (strony ich nie czytają, trasy listingu są statyczne), zapisuje obiekt bez `Vary` (żądanie RSC nigdy nie trafia do cache), a klientowi wysyła `Cache-Control: no-cache` i bez `xkey`. Nagłówki `X-Forwarded-Host` i `Host` nie zmieniają treści strony (adresy z `STORE_URL`). |
| F4 | TTL w Varnishu: strona produktu i listing kategorii 24 h; `/` i `/szukaj` 30 s z grace 2 s. Strona produktu i listing kategorii mają grace 10 s (tylko po wygaśnięciu TTL, nigdy po PURGE, który jest twardy). |
| F5 | Tagi xkey obiektu HTML liczy Varnish z adresu i nagłówka `x-store-xkey` sklepu. Każdy obiekt ma `catalog` (purge-all, zmiany drzewa kategorii, wdrożenie). Do tego: strona produktu `product-slug-<slug>`; listing kategorii `category-<id>` (id z drzewa, które `proxy.ts` czyta w `isCurrentCategoryAddress`); `/` `home`; `/szukaj` `search` (tylko do ręcznego unieważnienia). Listing kategorii bez nagłówka z tagiem nie trafia do cache. Listing nie ma tagów produktów. Odpowiedź API listy z filtrem `category` ma tag `category-<id>`, więc jeden PURGE usuwa listę z Varnisha API i HTML listingu. |
| F6 | Zmiana produktu (edycja, publikacja, wycofanie, cena, poziom dostępności, promocja) unieważnia od razu tagi `product-<id>` i `product-slug-<slug>` w Varnishu (API i HTML). Po `STOREFRONT_SECOND_PURGE_DELAY_MS` (30 s) idzie drugi PURGE (wiadomość `PurgeStorefrontTags` z opóźnieniem na transporcie `scheduled`); usuwa obiekt pobierany w chwili pierwszego PURGE, którego `xkey.purge` nie widzi. Unieważnienie tagu `catalog` nie ma drugiego PURGE. |
| F7 | Ta sama zmiana dopisuje tagi `category-<id>` kategorii produktu i ich przodków (przy zmianie przypisania także kategorii poprzednich) do zbioru oczekujących w Redisie liczników API. Pierwszy wpis planuje opróżnienie za 30 s (`SET NX EX`), więc w oknie 30 s jedna kategoria jest unieważniana raz. Opróżnienie robi PURGE w Varnishu i drugi po 30 s. Zbiór jest przejmowany atomowo, więc tag dopisany w trakcie trafia do następnego okna. Zbiór dopisuje się po zapisie dokumentu do indeksu, więc opóźnienie 30 s pokrywa odświeżenie Elasticsearch (1 s) bez `refresh=wait_for`. |
| F8 | Zmiana poziomu dostępności, która nie zmienia poziomu pokazywanego w sklepie, nie unieważnia niczego (zdarzenie `StockLevelChanged` powstaje tylko przy zmianie poziomu). |
| F9 | Zmiana drzewa kategorii unieważnia tag `catalog`, więc cały HTML w Varnishu. Zmiana kategorii nie dotyka produktów osobno. |
| F10 | PURGE: ten sam token `X-Purge-Token`, ACL i nagłówek `xkey-purge` z wieloma tagami. W klastrze osobny port PURGE z NetworkPolicy (tylko pody API i workerów). |
| F11 | Wdrożenie: Job `purge-caches` po rolloucie unieważnia `catalog`, więc stary HTML (odwołujący się do starych zasobów `/_next/static`) znika z Varnisha. Do tego czasu stare zasoby serwują stare pody (rolling update `maxUnavailable: 0`). |
| F12 | Awaria API: Varnish nie zapisuje strony błędu ani pustego listingu (F1); obiekt zapisany wcześniej jest serwowany do końca TTL. Trasy listingu w cache (`app/listing-cache/`) przy liście nieosiągalnej albo bez ofert rzucają wyjątek (`src/catalog/cached-render.ts`), więc Varnish nie zapisuje takiego renderu, a klient dostaje stronę błędu 500 zamiast strony R3 (`docs/features/overload-protection/spec.md`, R3: 200 z komunikatem). Odstępstwo od R3 do decyzji właściciela. |

## Świeżość

- **Strona produktu (HTML):** unieważniana w tej samej obsłudze zdarzenia co dziś, więc W16 się nie zmienia.
  Na małym stosie ręcznie zmierzono ok. 3 s od zapisu ceny.
- **Listing kategorii:** zmiana widoczna najpóźniej ok. 30 s od zapisu do indeksu, plus drugi PURGE (30 s) dla
  obiektu pobranego w tym oknie. Ręcznie zmierzono ok. 33 s od zapisu ceny.
  - Zmienia to W16 dla listingów (dziś do 6 s) i S4 w `docs/features/search/spec.md` (HTML listingu kategorii do
    24 h, unieważniany zdarzeniem).
  - Zmiany wymagań wchodzą razem z wdrożeniem.
- **`/` i `/szukaj`:** do 30 s (+2 s grace) bez unieważniania zdarzeniem, plus wiek listy w Varnishu API
  (`max-age=60`, bez tagu kategorii przy wyszukiwaniu), czyli do ok. 90 s.
- **Drugi PURGE:** wypada po limitach backendu `store` w Varnishu (`first_byte_timeout` 15 s, `between_bytes_timeout`
  5 s), więc obiekt zapisany po nim pochodzi z renderu po zmianie.
- **Ryzyko:** wyczerpane ponowienia unieważnienia (ok. 26 min) zostawiają stary HTML do 24 h (dziś do 1 h w ISR).

## Do usunięcia przy wdrożeniu

- `apps/store/cache-handler.mjs`, jego testy (`apps/store/tests/cache-handler*.test.ts`,
  `apps/store/tests/isr-cache.test.ts`) i `apps/store/scripts/check-isr-memory-cache.mjs` z celem
  `check-isr-memory-cache` i jobem `store-checks`;
- usługa `redis-cache` w compose i chartcie (`templates/redis-cache.yaml`, NetworkPolicy, test charta);
- łatka `patches/next+16.5.0.patch`;
- trasa `POST /api/revalidate`, `STORE_REVALIDATE_SECRET` i rewalidacja w `HttpStorefrontCache` (zostaje PURGE
  Varnisha);
- zasady i sekcje dokumentacji o cache ISR (`apps/store/CLAUDE.md`, skill `store-caching`,
  `docs/features/product-page/spec.md`, „Cache ISR”, `docs/vision.md`, „Cache HTTP i unieważnianie”).

Zostają trasy `app/listing-cache/` i przepisanie w `proxy.ts`: Varnish zapisuje tylko odpowiedź z `x-nextjs-cache`,
a ten nagłówek daje statyczna trasa listingu.

## Otwarte decyzje właściciela (przed wdrożeniem)

1. Strona R3 przy awarii API (F12): akceptacja 500 albo komunikat R3 z innym statusem.
2. Świeżość listingu kategorii do ok. 60 s.
3. Stary slug i stare kategorie produktu po zmianie: ich HTML schodzi z TTL (24 h) albo z `catalog`, dopóki zdarzenie
   `ProductChanged` ich nie niesie.
4. Stary HTML do 24 h po wyczerpanych ponowieniach PURGE.

## Pomiary

Wyniki i ograniczenia: ADR `docs/adr/storefront-framework.md`, „Uzasadnienie”, i raporty `docs/reports/frontend-cache-*`.
Kolejne benchmarki i research wariantów cache HTML tylko za zgodą właściciela.
