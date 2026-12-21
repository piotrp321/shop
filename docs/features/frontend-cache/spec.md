# Cache HTML sklepu w Varnishu

Varnish jest jedynym cache odpowiedzi stron sklepu (wariant B, decyzja i pomiary: `docs/adr/storefront-framework.md`).
Sklep nie ma własnego cache stron ani danych: każda odpowiedź, która nie przyszła z Varnisha, jest renderem przy
żądaniu. Odczyty katalogu sklepu idą do API przez ten sam Varnish (cache API, `docs/features/product-page/spec.md`,
„Varnish”). VCL: `infra/varnish/default.vcl`, testy: `infra/varnish/tests/*.vtc`.

## Układ

- W klastrze cały ruch hosta sklepu poza BFF (`/api/`), kasą, logowaniem i `/_next/static` idzie przez
  Varnish (`ingress.yaml`); Varnish przekazuje do usługi `store` wszystko, czego nie trzyma. W compose Varnish nie jest
  wystawiony na hosta: testy E2E i sprawdzenia sięgają sklepu z cache pod `http://varnish` w sieci compose, a
  `STORE_PORT` to sklep bez cache.
- Cache HTML mają strony katalogu (adresy: `docs/features/storefront-urls/spec.md`): lista wszystkich produktów,
  produkt, kategoria i wyszukiwarka z frazą, każda z kolejnymi stronami, oraz powłoka koszyka `/cart` (ten sam HTML
  dla każdego; pozycje czyta przeglądarka z BFF, F1). Nawigacja klienta (RSC),
  kasa, konto, logowanie i odpowiedzi zależne od użytkownika idą do sklepu bez cache.
- Strony są dynamiczne (`dynamic = "force-dynamic"` w głównym layoucie): bez ISR, `revalidate`, tagów Next,
  `cacheHandler`, łatek Next.js i Cache Components (ADR).

## Wymagania

| ID | Wymaganie |
|---|---|
| F1 | Rodzaj strony ustala VCL z adresu: produkt `/p<publicId>[-<slug>]`, lista wszystkich produktów `/` i `/<n>`, kategoria `/<slug>[/<slug>…]` (do 4 slugów w formacie `CategorySlug`, z `/<n>` strony), wyszukiwarka `/szukaj/<fraza>[/<n>]`, powłoka koszyka `/cart` (bez parametrów: każdy parametr, którego VCL nie usuwa jak marketingowe, daje stronę bez cache, a `/cart/` i inne pisownie idą do sklepu). Powłoka renderuje się jak strona katalogu: czeka na drzewo kategorii (`loadCategoryTreeForRequest`), więc nieudany odczyt kończy render błędem i Varnish nie zapisuje powłoki bez menu; treści zależnej od klienta w niej nie ma (pozycje, liczniki i sesję czyta przeglądarka). Numer strony to `[1-9][0-9]{0,8}`. Ścieżka kategorii nie zaczyna się od trasy sklepu (`api`, `auth`, `cart`, `checkout`, `konto`, `o-demo`, `polityka-prywatnosci`, `sitemaps`, `szukaj`, `zamowienie`, lista `CategorySlug::RESERVED_AT_ROOT` w API): te strony zależą od sesji i idą do sklepu z ciasteczkami. Fraza trafia do cache tylko w zapisie `encodeURIComponent` z wielkimi literami kodów `%` (tak linkuje sklep); inny zapis tej samej frazy, inna pisownia ścieżki (wielkie litery, końcowy `/`) i `/szukaj` bez frazy idą do sklepu bez cache. Do cache trafia tylko `GET`/`HEAD` bez nagłówków nawigacji klienta (`RSC`, `Next-Router-State-Tree`, `Next-Router-Prefetch`, `Next-Router-Segment-Prefetch`, `Next-Action`) i parametru `_rsc`. |
| F2 | Parametry zapytania: z adresu znikają parametry marketingowe (`utm_*`, `gclid`, `fbclid`, `msclkid`, `gbraid`, `wbraid`, `_ga`), domyślne sortowanie (`sort=nazwa` na liście i kategorii, `sort=trafnosc` w wyszukiwarce) i puste wartości; reszta jest sortowana (`std.querysort`). Strona produktu nie czyta parametrów. Lista dozwolonych: lista wszystkich produktów i kategoria: `o`, `marka`, `parametr`, `sort`, `cena-od`, `cena-do`, `dostepne`; wyszukiwarka: te same oraz `kategoria`. Numer strony i fraza są w ścieżce, więc `page` i `q` w zapytaniu to parametry nieznane. Adres z innym parametrem albo z parametrem powtórzonym (poza `o`, `marka` i `parametr`) idzie do sklepu bez cache. Sklep dostaje adres znormalizowany, więc renderuje dokładnie to, co jest kluczem. |
| F3 | Klucz to znormalizowany adres, bez hosta: strony biorą adresy z `STORE_URL`, więc nagłówki `Host` i `X-Forwarded-Host` nie mnożą obiektów ani nie zmieniają treści. Varnish usuwa z żądania strony katalogu `Cookie`, `Authorization` i `X-Forwarded-Host`, a z obiektu `Vary` (RSC nigdy nie trafia do cache). |
| F4a | Przełączniki wdrożenia (pasek demo, konta klientów, konfiguracja Sentry przeglądarki) layout wpisuje do HTML strony przy renderze; są takie same dla każdego klienta, więc strona w Varnishu się od klienta nie różni, a zmianę zmiennych wprowadza purge tagu `pages` po wdrożeniu (F13). Przeglądarka nie robi osobnego żądania. |
| F4 | Varnish zapisuje odpowiedź strony katalogu tylko ze statusem 200, `Content-Type: text/html` i bez `Set-Cookie`; obiekt jest kompresowany gzipem. Strona katalogu odpowiada 200 wyłącznie po pełnym renderze: brak listy, ofert choć jednego produktu strony, drzewa kategorii albo danych produktu kończy render wyjątkiem (500). Puste wyniki (lista bez produktów, wyszukiwanie bez trafień) są poprawnym renderem. Przekierowania, 404 i błędy nie są zapisywane. |
| F5 | TTL i grace: strona produktu, listing kategorii i powłoka koszyka 24 h, grace 10 s; lista wszystkich produktów i wyszukiwarka (z kolejnymi stronami) 30 s, grace 2 s. Obiekt żyje w grace do 1 h, ale zwykłe żądanie dostaje go tylko w krótkim grace; dłużej tylko przy awarii (F6). Wyjątek: wyszukiwarka z filtrem albo sortowaniem innym niż domyślne żyje tylko 2 s po TTL, bo ponowne żądanie takiej strony jest rzadkie, a przez godzinę zajmowałaby magazyn Varnisha. PURGE jest twardy: usunięty obiekt nie wraca jako stary. Klient dostaje `Cache-Control: no-cache` i nagłówek `X-Cache`. |
| F6 | Awaria: gdy sklep nie odpowiada (błąd połączenia, przekroczony czas) albo render strony katalogu kończy się 5xx (awaria API, Elasticsearcha), Varnish porzuca odpowiedź (bez sondy backendu) i serwuje ostatni zapisany obiekt tej strony, jeśli jest w grace do 1 h (wyszukiwarka z filtrem albo sortowaniem: do 2 s po TTL, F5); bez niego odpowiada 503 z komunikatem „Sklep jest chwilowo niedostępny” i `Retry-After`. Odświeżenie w tle zakończone błędem zostawia stary obiekt. |
| F7 | Tagi xkey obiektu HTML liczy VCL z adresu: każdy ma `catalog` i `pages`; strona produktu `product-page-<publicId>`, listing kategorii `listing-<ścieżka slugów>` (np. `listing-bieganie/buty`; ten sam tag mają wszystkie strony i warianty filtrów kategorii), lista wszystkich produktów `home`, wyszukiwarka `search`, powłoka koszyka `cart`. Listing nie ma tagów produktów. Lista API z filtrem `category` ma tag `category-<id>`. |
| F8 | Zmiana produktu (edycja, publikacja, wycofanie, cena, poziom dostępności pokazywany w sklepie, promocja) unieważnia od razu `product-<id>` i `product-page-<publicId>` (obiekty API i HTML strony produktu jednym PURGE), a po `STOREFRONT_SECOND_PURGE_DELAY_MS` (30 s) drugi raz (`PurgeStorefrontTags` na transporcie `scheduled`). Strona produktu nie pochodzi z indeksu, więc unieważnia ją także nieudany zapis do indeksu (ponowienie wiadomości unieważnia ponownie). Przyjęte ryzyko (decyzja właściciela): odczyt API rozpoczęty przed zapisem zmiany i zapisany w Varnishu po pierwszym PURGE może trafić do renderu zakończonego po drugim; taka strona zostaje do końca TTL. Bez trzeciego PURGE i znaczników czasu. |
| F9 | Listingi kategorii: po zapisie dokumentu produktu do indeksu (indeksowanie zmiany produktu, ceny, stanu, promocji) kategorie produktu i ich przodkowie, przy edycji także kategorie, które produkt opuścił (`leftCategoryIds` zdarzenia `ProductChanged`, także gdy zapis do indeksu przegrał z nowszym), trafiają do zbioru oczekujących w Redisie API (`ListingPurges`). Pierwszy wpis okna planuje opróżnienie za `STOREFRONT_LISTING_PURGE_WINDOW_MS` (30 s, `SET NX PX`); opróżnienie przejmuje zbiór atomowo i wysyła jeden PURGE z tagami `category-<id>` i `listing-<ścieżka>` każdej kategorii, a drugi po 30 s. Kategoria zmieniona wiele razy w oknie jest unieważniana raz. |
| F10 | Nie unieważniają niczego: zmiana stanu, która nie zmienia poziomu w sklepie (zdarzenie `StockLevelChanged` powstaje tylko przy zmianie poziomu), zmiany z seedów (`make seed` kończy `storefront:cache:purge-all`, który usuwa też twardo pliki mapy strony: po wymianie katalogu stara mapa w grace wskazywałaby nieistniejące produkty). Wyszukiwarka i `/` nie mają unieważniania zdarzeniem produktu (TTL 30 s plus wiek listy API, `max-age=60`). |
| F11 | Zmiana drzewa kategorii i przebudowa indeksu (`catalog:reindex`, synchroniczna i asynchroniczna, po przełączeniu aliasu) unieważniają `catalog` (cały cache API i HTML), bez drugiego PURGE. Numer publiczny produktu (tag `product-page-<publicId>`) się nie zmienia. |
| F12 | PURGE: `xkey-purge` z tagami (w częściach do 4 KB nagłówka, połowy limitu nagłówka Varnisha `http_req_hdr_len`), token `X-Purge-Token`, ACL i osobny port Varnisha `8090` (nazwa gniazda `purge`); na porcie ruchu (`80`) PURGE dostaje 405. W klastrze port PURGE przyjmuje NetworkPolicy tylko od podów API, workerów i jobów. Ponowienia, kolejka `failed`, alerty i ręczny `storefront:cache:purge-all` zostają. |
| F13 | Wdrożenie: Job `purge-caches` po rolloucie `store` i `store-checkout` usuwa tag `pages` (`storefront:cache:purge-all --pages`), czyli cały HTML; cache API zostaje. Cache rozgrzewa ruch. Zasoby `/_next/static` mają w nazwie hash treści, a `deploymentId` (rewizja obrazu) w buildzie: klient ze starą wersją przy nawigacji RSC do nowej wersji przeładowuje stronę. |
| F14 | Ochrona przed mnożeniem obiektów: klucz tylko z dozwolonych parametrów, bez hosta; strony z nieznanymi parametrami nie są zapisywane; rozmiar cache ogranicza `VARNISH_SIZE` (LRU). |

## Świeżość

- **Strona produktu:** PURGE w obsłudze zdarzenia, jak cache API (W16). Drugi PURGE po 30 s usuwa obiekt zapisany
  z danych sprzed zmiany: render albo odczyt API rozpoczęty przed pierwszym PURGE i zapisany po nim, a także odczyt
  listy z Elasticsearcha przed jego odświeżeniem (1 s).
- **Kolejność warstw:** obiekty API i HTML są w jednym Varnishu, więc jeden PURGE usuwa obie warstwy naraz. Obiekt
  API sprzed zmiany może trafić do cache najpóźniej po limicie backendu API (`first_byte_timeout` 10 s) od pierwszego
  PURGE, a render HTML trwa najwyżej `first_byte_timeout` backendu `store` (15 s). HTML zapisany po drugim PURGE
  pochodzi z renderu rozpoczętego po nim albo trwającego w chwili drugiego PURGE; tylko ten drugi przypadek, render
  w toku dokładnie w chwili drugiego PURGE, który przeczytał obiekt API sprzed zmiany, może zostawić stary HTML do
  końca TTL. Ryzyko przyjęte jak wyczerpane ponowienia.
- **Listing kategorii:** zmiana widoczna ok. 30 s po zapisie do indeksu (okno), w razie wyścigu ok. 60 s (drugi PURGE).
  Zmiana przypisania kategorii unieważnia stare i nowe kategorie.
- **`/` i `/szukaj`:** do 30 s HTML (+2 s grace) plus wiek listy w cache API (do 60 s).
- **Wyczerpane ponowienia** unieważnienia zostawiają stary HTML do końca TTL (24 h); ryzyko przyjęte. PURGE wysyłany
  przez konsumenta zdarzeń (transport `events`) jest ponawiany ok. 26 min. Opóźnione PURGE na transporcie `scheduled`
  (drugi PURGE i opróżnienie okna listingów) są ponawiane 5 razy przez ok. 2 min, potem wiadomość trafia do `failed`
  i nic nie wysyła jej ponownie. Kategorie z nieudanego opróżnienia zostają w zbiorze i unieważnia je dopiero okno
  otwarte następną zmianą dowolnego produktu; bez takiej zmiany ich listingi są stare do końca TTL.

## Obserwowalność

- `X-Cache: HIT|MISS` na odpowiedzi, liczniki Varnisha (`varnish-otel`) w Grafanie.
- Zdegradowane odczyty sklepu logują `catalog_degraded` (alert `CatalogDegraded`) przed wyjątkiem.
