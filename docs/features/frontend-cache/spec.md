# Cache HTML sklepu w Varnishu

Specyfikacja wariantów cache stron katalogu sklepu, porównywanych benchmarkiem przed wyborem docelowej architektury.
Punkt wyjścia: audyt `docs/reports/frontend-cache-audit-2026-12-06.md` (raport jest niezmienny; decyzje właściciela
podjęte po nim są tutaj). Decyzja `docs/adr/storefront-framework.md` (ISR w Redisie, bez HTML w Varnishu) obowiązuje,
dopóki benchmark nie wybierze wariantu; zmiana ADR jest ostatnim krokiem planu.

## Warianty

| Wariant | HTML stron katalogu | RSC (nawigacja klienta) | Redis ISR |
|---|---|---|---|
| A (obecny) | ISR w Redisie cache | ISR w Redisie cache | tak |
| B | Varnish | renderowane przy każdym żądaniu | wyłączony (`STORE_ISR_CACHE=off`) |
| C (hybryda) | Varnish | ISR w Redisie cache, jak dziś | tak |
| D | Varnish | Cache Components, lokalny cache Next każdej repliki | nie |
| E | lokalny cache Next każdej repliki (Varnish tylko rozkłada ruch) | jak D | nie |

Framework i App Router bez zmian, bez łatek Next.js (w D i E też bez własnego handlera cache). Dynamiczne odpowiedzi RSC nie trafiają do Varnisha w żadnym
wariancie: przy awarii API render RSC potrafi dać 200 z błędem w treści (PoC E9–E12), a ISR takiego wyniku nie zapisuje.

## Wymagania

| ID | Wymaganie |
|---|---|
| F1 | Varnish trzyma tylko HTML `GET`/`HEAD` stron `/`, `/p/<slug>`, `/c/<ścieżka>` i `/szukaj` ze statusem 200, bez `Set-Cookie`, z `x-nextjs-cache` równym `HIT` albo `MISS` (odpowiedź z wpisu ISR albo świeży render zapisany do ISR). `STALE`, brak nagłówka (render dynamiczny), inny status i każde żądanie RSC (`RSC`, `Next-Router-Prefetch`, `Next-Router-State-Tree`, parametr `_rsc`) idą do sklepu bez zapisu. |
| F2 | Klucz: host, ścieżka i parametry z listy strony (`LIST_PARAMS`/`SEARCH_PARAMS` z `apps/store/src/catalog/listing-cache.ts`; strona produktu bez parametrów) posortowane `std.querysort`; host nie wchodzi do klucza (strony biorą adresy z `STORE_URL`), więc dowolny nagłówek `Host` nie mnoży obiektów. Parametry marketingowe (`utm_*`, `gclid`, `fbclid`, `msclkid`, `_ga`) są usuwane przed kluczem i nie dochodzą do sklepu; `page=1` jest usuwane. Adres z innym parametrem idzie do sklepu bez zapisu (jak dziś renderuje się bez cache). Sklep dostaje adres znormalizowany. |
| F3 | Ochrona przed zatruciem: na tych ścieżkach Varnish usuwa `Cookie` i `Authorization` żądania (strony ich nie czytają, trasy listingu są `force-static`), zapisuje obiekt bez `Vary` (żądanie RSC nigdy nie trafia do cache), a klientowi wysyła `Cache-Control: no-cache` i bez `xkey`. Nagłówki `X-Forwarded-Host` i `Host` nie zmieniają treści strony (adresy z `STORE_URL`). |
| F4 | TTL w Varnishu: strona produktu i listing kategorii 24 h; `/` i `/szukaj` 30 s z grace 2 s. Strona produktu i listing kategorii mają grace 10 s (tylko po wygaśnięciu TTL, nigdy po PURGE, który jest twardy). |
| F5 | Tagi xkey obiektu HTML liczy Varnish z adresu i nagłówka `x-store-xkey` sklepu: każdy ma `catalog` (purge-all, zmiany drzewa kategorii, wdrożenie); strona produktu `product-slug-<slug>`; listing kategorii `category-<id>` (id z drzewa, które `proxy.ts` i tak czyta w `isCurrentCategoryAddress`); `/` `home`, `/szukaj` `search` (tylko do ręcznego unieważnienia). Listing kategorii bez nagłówka z tagiem nie trafia do cache. Listing nie ma tagów produktów. Odpowiedź API listy z filtrem `category` ma tag `category-<id>`, więc jeden PURGE usuwa listę z Varnisha API i HTML listingu. |
| F6 | Zmiana produktu (edycja, publikacja, wycofanie, cena, poziom dostępności, promocja) unieważnia od razu tagi `product-<id>` i `product-slug-<slug>` w Varnishu (API i HTML), potem w ISR (jak dziś), a po `STOREFRONT_SECOND_PURGE_DELAY_MS` (30 s) drugi raz: najpierw ISR, potem Varnish (wiadomość `PurgeStorefrontTags` z opóźnieniem na transporcie `scheduled`). Unieważnienie tagu `catalog` (purge-all, zmiana drzewa) nie ma drugiego PURGE: opróżniłby oba cache jeszcze raz. |
| F7 | Ta sama zmiana dopisuje tagi `category-<id>` kategorii produktu i ich przodków (przy zmianie przypisania także kategorii poprzednich) do zbioru oczekujących w Redisie liczników API; pierwszy wpis planuje opróżnienie za 30 s (`SET NX EX`), więc w oknie 30 s jedna kategoria jest unieważniana raz. Opróżnienie robi PURGE w Varnishu i drugi po 30 s; zbiór jest przejmowany atomowo, więc tag dopisany w trakcie trafia do następnego okna. Zbiór dopisuje się po zapisie dokumentu do indeksu, więc opóźnienie 30 s pokrywa odświeżenie Elasticsearch (1 s) bez `refresh=wait_for`. |
| F8 | Zmiana poziomu dostępności, która nie zmienia poziomu pokazywanego w sklepie, nie unieważnia niczego (zdarzenie `StockLevelChanged` powstaje tylko przy zmianie poziomu). |
| F9 | Zmiana drzewa kategorii unieważnia tag `catalog` (jak dziś), więc także cały HTML w Varnishu. Zmiana kategorii nie dotyka produktów osobno. |
| F10 | PURGE: ten sam token `X-Purge-Token`, ACL i nagłówek `xkey-purge` z wieloma tagami. W klastrze osobny port PURGE z NetworkPolicy (tylko pody API i workerów) jest krokiem planu przed wdrożeniem (`plan.md`, etap 4). |
| F11 | Wdrożenie: Job `purge-caches` po rolloucie unieważnia `catalog`, więc stary HTML (odwołujący się do starych zasobów `/_next/static`) znika z Varnisha; do tego czasu stare zasoby serwują stare pody (rolling update `maxUnavailable: 0`). |
| F12 | Awaria API: Varnish nie zapisuje strony błędu ani pustego listingu (F1); obiekt zapisany wcześniej jest serwowany do końca TTL. Trasy listingu w cache (`app/listing-cache/`) przy liście nieosiągalnej albo bez ofert rzucają wyjątek (`src/catalog/cached-render.ts`), więc ani ISR, ani Varnish nie zapisuje takiego renderu; klient dostaje stronę błędu 500 zamiast strony R3 (`docs/features/overload-protection/spec.md`, R3: 200 z komunikatem). Odstępstwo od R3 do decyzji przy wyborze wariantu. |

## Świeżość

- Strona produktu (HTML): Varnish i ISR unieważnione w tej samej obsłudze zdarzenia co dziś, więc W16 dla strony
  produktu się nie zmienia; drugi PURGE usuwa obiekt pobrany z ISR między PURGE a rewalidacją albo pobierany w chwili
  PURGE (`xkey.purge` nie widzi obiektu w trakcie pobierania).
- Listing kategorii: zmiana widoczna najpóźniej ok. 30 s od zapisu do indeksu, plus drugi PURGE (30 s) dla obiektu pobranego
  w tym oknie; zmierzone na stosie lokalnym: strona produktu ok. 3 s, listing kategorii ok. 33 s od zapisu ceny. To zmienia W16 dla listingów (p95 10 s dotyczy strony produktu; listing: do 30 s
  od widoczności w indeksie plus 30 s) i S4 w `docs/features/search/spec.md` (HTML listingu kategorii do 24 h,
  unieważniany zdarzeniem). Zmiana wymagań wchodzi razem z wariantem wybranym po benchmarku.
- `/` i `/szukaj`: do 30 s (+2 s grace) bez unieważniania zdarzeniem, plus wiek listy w Varnishu API (`max-age=60`, bez
  tagu kategorii przy wyszukiwaniu), czyli do ok. 90 s; zmiany produktów zostają przy TTL.
- Kolejność warstw: Varnish (API i HTML jednym PURGE), ISR, drugi PURGE Varnisha. Drugi PURGE wypada po wieku wpisu
  ISR listingu (najwyżej 6 s) i po limitach backendu `store` w Varnishu (`first_byte_timeout` 15 s,
  `between_bytes_timeout` 5 s), a przed PURGE rewaliduje ISR jeszcze raz (render zaczęty przed pierwszą rewalidacją,
  dłuższy niż `RENDER_WINDOW_MS`, mógł zapisać stary wpis), więc obiekt zapisany po nim pochodzi z renderu po zmianie.
- Ryzyko: wyczerpane ponowienia unieważnienia (ok. 26 min) zostawiają stary HTML do 24 h (dziś do 1 h w ISR).

## Benchmark

Wspólne dla wariantów: te same dane, scenariusze k6 (`load/`), limity CPU i łączny budżet RAM cache (A i C:
`redis-cache` 256 MB + Varnish 256 MB; B: Varnish 512 MB), te same wymagania świeżości. Mierzone: CPU i RAM usług,
hit ratio Varnisha i ISR, p50/p95/p99, przepustowość, nawigacja RSC, koszt unieważniania przy 35–50 zmianach produktów na
sekundę. Najpierw krótkie przebiegi, długie i soak tylko przy obiecujących wynikach. Instrukcja: `plan.md`, „Benchmark”.

## Warianty D i E (Cache Components, wersja do benchmarku)

Gałąź `perf/frontend-cache-d` (od C): minimalna wersja do pomiaru, nie migracja produkcyjna. D i E to ten sam commit;
różni je tylko `VARNISH_STORE_HTML_CACHE` (`off` w E).

| ID | Wymaganie |
|---|---|
| CC1 | `cacheComponents: true`, bez `cacheHandler`, `cacheHandlers`, Redisa cache i łatki; tylko stabilne API (`use cache`, `cacheLife`, `cacheTag`, `revalidateTag`, `instant`, `connection`). `partialPrefetching` wyłączone: `params` są czytane poza `<Suspense>`, więc pierwszy adres czeka na render i dostaje własny wpis ISR (jak `fallback: 'blocking'`). |
| CC2 | Każda replika ma dwa cache w pamięci: strony (ISR, HTML i RSC) i `use cache` (dane), każdy do `STORE_CACHE_MAX_MEMORY_MB` (128 MB), bez zapisu na dysk. Budżet D i E: Varnish 256M i 2 × 128 MB na replikę (przy jednej replice jak A). |
| CC3 | Odczyty strony produktu i drzewa: `use cache`, `cacheLife` 1 h (`expire` 30 dni), tagi `catalog`, `product-slug-<slug>`, `product-<id>`. Listingi (`app/listing-cache/`): `cacheLife` 4 s, `expire` 5 min, bez tagów, jak ISR w A; lista bez produktów albo ofert jest rzucana, więc nie trafia do cache. |
| CC4 | `POST /api/revalidate` woła `revalidateTag(tag, { expire: 0 })` w swojej replice; API wysyła rewalidację równolegle do każdej repliki z `STORE_INTERNAL_URL` (lista po przecinku) i ponawia całość, gdy któraś odpowie błędem. |
| CC5 | Strony zależne od żądania (`/`, `/szukaj`, `/c/...` bez cache, kasa, konto, zamówienie, slot wyszukiwarki) mają `instant = false`; trasy mapy i `/api/site`, `/api/menu` wołają `connection()`. Trasy dynamiczne mają w `generateStaticParams` zaślepkę `__build__` (404 bez API), bo Cache Components wymagają co najmniej jednego parametru. |
| CC6 | Repliki w compose: profile `replicas2` (`store`, `store-2`) i `replicas4` (do `store-4`), wszystkie `next start` na jednym `.next`. Varnish rozkłada ruch round-robin (`VARNISH_STORE_BACKENDS=store-2` albo `store-4`), w E w trybie `pass`. |

Odstępstwa wersji do benchmarku: `robots.txt` jest prerenderowany w buildzie; `make -C apps/store check` nie przechodzi
(reguła ESLint zakazuje `revalidateTag`, bo Next trzyma w procesie każdy rewalidowany tag), a testy jednostkowe layoutu,
listingów i strony produktu padają (`cacheLife` poza runtime Next). Pomiar pamięci przy zapisach sprawdza ryzyko tej
reguły.
