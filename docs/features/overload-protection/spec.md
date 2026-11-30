# PERF-3: odporność na przeciążenie i izolacja ścieżek

Epik PERF-3 programu wydajności (`docs/features/performance-program/plan.md`). Przeciążenie i awaria wyszukiwarki mają
przestać być awarią całego sklepu: nadmiar listingów czeka w krótkiej kolejce albo jest szybko odrzucany, koszyk,
zamówienia i `/health` mają wolne wątki, a błąd wyszukiwarki nie daje HTTP 500 strony.

Podstawa: audyt `docs/reports/performance-audit-2026-11-25.md` (P2, P3, część P8, Varnish w „Średnie i niskie”), linia
bazowa `docs/reports/server-profile-baseline-worf-2026-11-26.md` (§5–7: 22–33% zimnych listingów to 503 w API i 500
w sklepie, w skoku W8 strony produktów 6–7 s). Twierdzenia o kodzie dotyczą `main` `7fd4d9d2` (model R z PERF-2B).

Zamyka: W12; zatrzymanie Elasticsearcha nie daje 500 i nie zatrzymuje zamówień; P4 przeciążeniowe PERF-7 (K8, K9). Każda odpowiedź z kopii, zdegradowana
(także 200 z komunikatem zamiast listy) albo odrzucona jest w W1–W12 niepowodzeniem (zasada 8 programu). Mechanizmy
epiku chronią użytkownika i resztę sklepu, nie poprawiają wyniku benchmarku. Niespełnione kryterium K1–K9 oznacza, że
epik nie jest przyjęty; raport zapisuje wynik, dalszy krok wybiera właściciel.

**Stan: decyzje D1–D9 czekają na akceptację właściciela. Implementacja dopiero po jego decyzji o kolejnych epikach
programu.**

## Granice

| Poza PERF-3 | Epik |
|---|---|
| limity czasu bazy (`statement_timeout` 5 s dla API i pozostałe), 503 z `Retry-After` dla przerwanego zapytania, budżet pamięci, `num_threads` 16 i `VARNISH_SIZE` jawnie, metryki Postgresa i Elasticsearcha (D7 PERF-1) | PERF-1 |
| model wyszukiwania, klient Elasticsearcha (limit 2 s bez ponowień zostaje) | PERF-2 |
| tryb worker FrankenPHP, liczba wątków ponad 16 | PERF-4 |
| repliki sklepu, API, Varnisha i Traefika; przy zmianie liczby replik PERF-5 przelicza limity PERF-3 regułą z „Budżet współbieżności” | PERF-5 |
| grupowanie purge i rewalidacji, reindeks kategorii | PERF-6 |

Pule wątków Elasticsearcha zostają domyślne: limit stoi przed nimi, a pomiar (K5) potwierdza pustą kolejkę `search`.

## Stan wyjściowy (kod)

| Obszar | Dziś |
|---|---|
| FrankenPHP | tryb klasyczny, 16 wątków wspólnych dla wszystkich tras, kolejka na wątek bez limitu (`Caddyfile`) |
| Wejścia do API | (1) sklep → Varnish → API: odczyty katalogu przy renderze; (2) Traefik, host `api` → API: publiczne trasy (lista, produkt, oferty, drzewo, webhooki płatności), panel (`/api/v1/admin`), przesyłanie zdjęć; (3) BFF sklepu → `API_INTERNAL_URL`: koszyk, zamówienie, płatność, logowanie, konto; (4) sondy `/health`. Przeglądarka sklepu nie woła hosta `api`, Varnish nie ma ingressu |
| Varnish | jeden backend `api` (Service) bez limitów połączeń i czasów; purge twardy; grace domyślne 10 s; po 503 z API (`private, no-store`) builtin VCL tworzy hit-for-miss na 120 s, więc przez 2 minuty nie łączy żądań o ten adres |
| API | `ListProductsController` zamienia `SearchUnavailable` na 503 bez `Retry-After`; `ServerErrorReporter` wysyła każde 5xx synchronicznie do Sentry (limit 2 s) |
| Sklep | listingi `/`, `/c/...`, `/szukaj` renderowane przy każdym żądaniu, odczyty listy i ofert `no-store` (bez cache Next); strona produktu ISR (`revalidate` 3600, tagi), jej odczyty i drzewo kategorii też przez Varnish; odczyty bez limitu czasu; `loadCatalog` rzuca dla każdego statusu poza 400 i 404, więc `app/error.tsx` daje 500; rewalidacja `revalidateTag(..., { expire: 0 })` dla każdego tagu |
| Purge | tagi produktu (`product-<id>`, `product-slug-<slug>`) przy zmianie produktu (także statusu i publikacji), ceny, stanu i promocji (także jej początku i końca); `catalog` przy zmianie drzewa (`Created`, `Revised`, `Moved`, `Reordered`, `Deleted`) i w `storefront:cache:purge-all`. Listy niosą tagi swoich produktów. Zmiana drzewa purguje `catalog` dwa razy (zdarzenie i koniec reindeksu poddrzewa), oba potrzebne |
| Obserwowalność | logi podów w Loki (Grafana Cloud), metryki kube-state-metrics i node-exporter; bez metryk Traefika, Varnisha i FrankenPHP; `WorkloadNotReady` widzi tylko gotowość podów, nie wolny albo odrzucający Elasticsearch |
| Elasticsearch | jedyna publiczna ścieżka żądania z wyszukiwarką to `GET /api/v1/products`; koszyk, zamówienie, strona produktu, oferty i drzewo czytają Postgresa |

## Zachowanie zależności (sprawdzone eksperymentem)

Eksperymenty w kontenerach obrazów z repo, 2026-11-28; zadania zamieniają je w testy.

1. Varnish 9.1.0: backend z `.max_connections`, `.wait_limit` i `.wait_timeout` trzyma nadmiar w kolejce Varnisha
   (bez wątku PHP), a po zapełnieniu kolejki odpowiada od razu 503 (`MAIN.backend_wait`, `MAIN.backend_busy`). Parametry
   `backend_wait_*` mają w 9.1 flagę „experimental”.
2. `xkey.softpurge` z `req.grace = 0s`: następne żądanie po purge czeka na świeżą odpowiedź (tak jak po twardym
   purge). 5xx z `return (abandon)` nie tworzy obiektu (brak hit-for-miss), a `restart` z dłuższym `req.grace` oddaje
   zachowaną kopię.
3. `return (abandon)` szereguje żądania czekające na ten sam adres (każde idzie do backendu po kolei).
4. FrankenPHP 1.13.6, `max_wait_time` ogranicza tylko czekanie na wątek, nie wykonanie: po przekroczeniu 503
   `text/plain` („maximum request handling time exceeded”), bez wpisu w logu; `handle_errors` Caddy go nie przechwytuje;
   dotyczy każdej trasy, także `/health`.
5. Next.js 16.4.6: strona ustawia tylko 404, 403 i 401 (oraz przekierowanie); wyjątek renderu to 500.
6. FrankenPHP: klient rozłączony w trakcie wykonania nie przerywa PHP (skrypt 4 s doszedł do końca, wątek zajęty,
   `connection_aborted()` 0); żądanie, którego klient rozłączył się w kolejce, nie zostaje wykonane.
7. Varnish: po rozłączeniu klienta pobranie z backendu trwa dalej (miss i pass) i liczy się do `max_connections`
   do odpowiedzi albo `first_byte_timeout`; obiekt z missu trafia do cache.
8. Elasticsearch 9.4.0: zamknięcie połączenia HTTP anuluje wyszukiwanie (zadanie oznaczone `cancelled`, zniknęło
   w ciągu 1 s, przy 4 s pozostałej pracy).

## Budżet współbieżności

Wątki PHP jednego poda API (`N` = `num_threads`, dziś 16) dzielą wszystkie wejścia:

| Wejście | Granica | Co trzyma limit |
|---|---|---|
| sklep → Varnish, `api_search` (`GET /api/v1/products`) | `max_connections` S | Varnish trzyma miejsce do odpowiedzi PHP, także po rozłączeniu sklepu (eksp. 7), o ile `first_byte_timeout` ≥ T; nadmiar w kolejce Varnisha, potem 503 bez wątku |
| sklep → Varnish, `api` (pozostałe odczyty katalogu) | `max_connections` C | jak wyżej |
| Traefik → `/api/v1/products` | `inFlightReq` I (globalny, `requestHost`) | do odpowiedzi; klient, który się rozłącza, zwalnia miejsce, a PHP pracuje dalej (eksp. 6): nadmiar ≤ tempo rozłączeń × T. `max_wait_time` tego nie ogranicza: dotyczy tylko żądań w kolejce, nie przerywa PHP, a gdy wątki się skończą, w kolejce czekają też koszyk i `/health`. Skutek mierzy K7 |
| Traefik → pozostałe trasy hosta `api` (publiczne, panel, przesyłanie) | bez limitu współbieżności (D9); każde żądanie ograniczają `statement_timeout` i limitery; dla tras panelu D9 obowiązuje tylko, jeśli spełnia K8 | – |
| BFF sklepu → `API_INTERNAL_URL` (koszyk, zamówienia, płatność, logowanie) | bez limitu: to chroniona reszta | – |
| `/health` | sonda co 5 s, milisekundy | – |

- Niezmiennik dla poda: `V × (S + C) + T_r × I ≤ N − Z`, gdzie V i T_r to liczby replik Varnisha i Traefika, a Z to
  zapas (kandydat 4). Limity są lokalne dla instancji (Varnish liczy połączenia do Service `api`, Traefik w pamięci
  repliki), a Service rozdziela połączenia, nie żądania, więc niezmiennik zakłada najgorszy przypadek: wszystkie
  połączenia z limitem trafiają do jednego poda. Dziś V = T_r = 1. PERF-5 przelicza wartości przy replikach.
- Gwarancja: ścieżki z limitem nigdy nie zajmują więcej niż `N − Z` wątków poda, dopóki ich klienci czekają na
  odpowiedź. Zapas Z nie jest zarezerwowany dla koszyka: dzielą go BFF, `/health` i trasy bez limitu (D9).
- Czas wykonania: T to oszacowanie budżetu wykonania trasy listy, nie gwarantowany limit czasu całego żądania PHP.
  Żaden mechanizm nie kończy żądania po T: ograniczone są tylko wywołania z własnym limitem czasu, a czas CPU
  i pozostała praca PHP nie. T = limit Elasticsearcha 2 s (klient zamyka połączenie, a Elasticsearch anuluje
  wyszukiwanie, eksp. 8) + `statement_timeout` 5 s × liczba zapytań SQL trasy (pomiar w PERF-3-5) + zapas.
  `first_byte_timeout(api_search)` ≥ T, więc Varnish nie zwalnia miejsca, gdy PHP jeszcze pracuje. Limit czasu sklepu
  (R5) ogranicza tylko czekanie użytkownika: rozłączenie sklepu nie zwalnia miejsca w Varnishu (eksp. 7), a dokończone
  pobranie zasila cache. `max_wait_time` ogranicza tylko czekanie w kolejce FrankenPHP.

## Rozwiązanie

### R1. Limit współbieżności w Varnishu (D1)

- Dwa backendy do tego samego `api:80`: `api_search` dla `GET /api/v1/products` i `api` dla pozostałych odczytów
  katalogu z VCL. Każdy ma `.max_connections`, `.wait_limit`, `.wait_timeout`, `.connect_timeout` i
  `.first_byte_timeout` według „Budżet współbieżności”.
- S: współbieżność, przy której przepustowość zimnych listingów przestaje rosnąć, a p99 mieści się w W1 (kolano
  krzywej z pomiaru), w granicy niezmiennika. `wait_limit(api_search)` mieści skok W8 (100) z tłem.
- Nadmiar: 503 z Varnisha z `Retry-After: 1`, bez wątku PHP, a potem kopia (R2), jeśli wolno.
- Wartości są w VCL (atrybuty backendu nie czytają zmiennych środowiska), takie same w compose i w chartcie.

### R2. Kopia zapasowa tylko dla odczytów, których Next nie zapisuje (D2)

- Obiekty katalogu mają `beresp.grace` = 1 h. Przy zdrowej odpowiedzi `req.grace = 0s`: Varnish nigdy nie oddaje
  starej treści, gdy API działa, także po TTL (dziś do 10 s).
- Kopię dostaje tylko żądanie z nagłówkiem `X-Allow-Stale: 1`. Wysyła go wyłącznie `loadCatalog` (lista i oferty
  listingu: `no-store`, render przy każdym żądaniu, więc kopia nie trafia do żadnego cache sklepu). Odczyty z tagami
  Next (strona produktu, drzewo, mapa strony) go nie wysyłają: przy błędzie dostają 503 i render ISR się nie udaje. Po
  rewalidacji czasowej albo miękkiej (R3) Next zostawia wtedy ostatnią poprawną wersję i ponawia przy następnym wejściu
  (dokumentacja Next). Po twardej rewalidacji produktu (`expire: 0`) stara wersja jest niedozwolona, więc wynik to
  świeża strona albo błąd jak dziś. Oba przypadki sprawdza test awarii. Varnish usuwa nagłówek przed backendem.
- 5xx z API albo błąd backendu (kolejka pełna, limit czasu) na trasie katalogu: `abandon` (bez hit-for-miss); z
  nagłówkiem `restart` z `req.grace` = 1 h i kopia z `X-Cache: STALE`, bez kopii albo bez nagłówka 503 z `Retry-After`.
- 400, 401 i 404 bez zmian.

### R3. Purge twardy albo miękki według rodzaju zmiany (D3)

- Twardy (usuwa kopię w Varnishu, `expire: 0` w Next) dla każdego tagu produktu: zmiana produktu, w tym statusu,
  publikacji i wycofania, ceny, stanu i promocji. Stara treść łamałaby reguły (wycofany produkt, nieaktualna cena
  albo dostępność), więc nie zostaje nawet na awarię. Twardy także dla `catalog` przy `Deleted` i w
  `storefront:cache:purge-all`.
- Miękki (`xkey.softpurge`, `revalidateTag(tag, "max")`) tylko dla `catalog` przy `Created`, `Revised`, `Moved`
  i `Reordered`: zmiana nazw i układu drzewa. `Revised` to wyłącznie nowa nazwa i slug (`ReviseCategoryHandler`;
  stary adres przekierowuje), a kategoria nie ma widoczności ani innego atrybutu, którego zmiana wymaga
  natychmiastowego usunięcia danych. Zmiana, która taki atrybut wprowadzi, i każdy nowy rodzaj zmiany drzewa
  dostają twardy purge; miękki tylko tam, gdzie stara treść nie łamie reguły biznesowej. Przy zdrowym API świeżość bez zmian (R2); kopia z poprzednimi nazwami
  zostaje na awarię, a produkty w niej nadal pilnują twarde purge ich tagów. Strona ISR po takiej zmianie raz
  oddaje poprzednią wersję i renderuje się w tle.
- Rodzaj wybiera API (`StorefrontCache`): VCL przyjmuje `xkey-purge` (twardy) i `xkey-softpurge` (miękki) z tym samym
  tokenem i ACL, a `POST /api/revalidate` sklepu dostaje `{ tags, mode }` z opcjonalnym `mode: "soft"` (brak = twardy,
  inna wartość = 400; kontrakt API → sklep, obie strony w epiku). Liczba purge przy zmianie drzewa bez zmian.

### R4. API (D5)

- `SearchUnavailable` → 503 z `Retry-After: 5` i problemem bez szczegółów technicznych. OpenAPI i klienci TS bez
  zmian (nagłówek nie zmienia kształtu odpowiedzi).
- Ten 503 nie trafia do Sentry przy każdym żądaniu: zdarzenie `search_unavailable` w logu (R7) z przyczyną
  (`timeout`, `connection`, `rejected` dla 429 Elasticsearcha, `error`). Pozostałe 5xx bez zmian.
- `max_wait_time` FrankenPHP ogranicza tylko czekanie w kolejce na wątek: długie czekanie zamienia w 503, a nie chroni
  przed pracą PHP po rozłączeniu klienta ani nie skraca wykonania. Kandydat 2 s (powyżej p99 W6), wartość z pomiaru. Odpowiedź po jego
  przekroczeniu to 503 `text/plain` (eksp. 4); jawny wyjątek od formatu problemu, bo żaden klient nie pokazuje treści
  503 z API (sklep i panel mapują status).
- `/health` zostaje w PHP.

### R5. Sklep (D4, D7)

- Odczyty przez `API_CATALOG_URL` mają limit czasu (`AbortSignal.timeout`, kandydat 5 s). Bez ponowień. Zapisy
  i odczyty BFF przez `API_INTERNAL_URL` bez limitu po stronie sklepu: przerwanie zapisu, który może się zatwierdzić,
  dałoby fałszywy błąd; czekanie na wątek ogranicza `max_wait_time`, zapytania SQL `statement_timeout` (PERF-1).
- Lista nieosiągalna (5xx, 429, limit czasu, sieć) na `/`, `/c/...` i `/szukaj`: `loadCatalog` zwraca `unavailable`
  zamiast wyjątku. Strona renderuje nagłówek, nazwę i ścieżkę kategorii (gdy drzewo jest), komunikat w `aria-live`
  „Nie udało się teraz wczytać produktów. Spróbuj ponownie za chwilę.” i odnośnik ponowienia osiągalny klawiaturą; bez
  listy, filtrów i stronicowania. Status 200 (eksp. 5), bez `noindex`, metadane z nazwą kategorii, ekran 375 px. Strona
  jest dynamiczna (`Cache-Control` bez zapisu), więc żaden cache jej nie utrwala; następne wejście po powrocie API
  dostaje pełną listę.
- Znacznik dla pomiarów: element listingu ma `data-catalog-state` = `ok`, `stale` (lista z kopii Varnisha) albo
  `unavailable`. Strona nie ustawia nagłówków odpowiedzi, więc znacznik jest w HTML.
- Błąd drzewa kategorii i strony produktu bez zmian (R2).

### R6. Wejście bezpośrednie na API (D1)

- Osobny ingress hosta `api` dla ścieżki `/api/v1/products` (`Exact`) z middleware `inFlightReq` Traefika,
  `sourceCriterion.requestHost` (limit globalny, nie per klient); kandydat 2. Nadmiar: 429 z Traefika. Ingress ma
  middleware polityki hosta (allow list, HSTS, noindex, buffering) jak pozostałe.

### R7. Zbiorcza obserwowalność (D5)

- Jedno zdarzenie w logu (JSON, stała nazwa, przyczyna, ścieżka bez zapytania) na każdy przypadek, w istniejących
  logach w Loki:
  - API: `search_unavailable` (R4).
  - Sklep: `catalog_degraded` z rodzajem `stale`, `unavailable` albo `read_failed` (także nieudany odczyt z tagami
    i render ISR) i przyczyną (`rejected` dla 503 i 429, `timeout`, `network`, `error`). Sklep jest jedynym klientem
    Varnisha, więc te zdarzenia obejmują odrzucenia Varnisha i `max_wait_time` na ścieżce katalogu.
  - Traefik: dziennik dostępu tylko dla 429 i 5xx (filtr w `infra/k8s/argocd/install/traefik.yaml`), więc widać
    odrzucenia wejścia bezpośredniego, `max_wait_time` na hoście `api` i 5xx sklepu.
- Grafana: zapytania LogQL (zdarzenia na minutę według rodzaju i przyczyny) w runbooku, część „Eksploatacja”.
- Alert `CatalogDegraded` (warning): zdarzenia z R7 powyżej progu przez 5 min. Wykrywa wolny i odrzucający
  Elasticsearch, przeciążenie i kopie, których nie widzi `WorkloadNotReady`. Reguła idzie istniejącą synchronizacją
  reguł do Grafana Cloud; jeśli ta nie przyjmuje reguły LogQL, licznik ze zdarzeń w istniejącym potoku logów Alloy
  i reguła w `00-alerts.yaml`.

## Decyzje do akceptacji właściciela

| ID | Decyzja | Rekomendacja | Alternatywa |
|---|---|---|---|
| D1 | miejsce limitu | kolejka w Varnishu (R1), `inFlightReq` na wejściu bezpośrednim (R6), `max_wait_time` jako granica czekania w kolejce, wartości z niezmiennika | semafor w API na Redisie: czekanie zajmuje wątek PHP, więc bez kolejki, a W8 (100 naraz) się nie mieści; wejście bezpośrednie przez Varnish: ścisły limit, ale publiczny ruch do Varnisha, którego purge chroni tylko token |
| D2 | kopia zapasowa | najwyżej 1 h, tylko przy błędzie albo odrzuceniu i tylko dla odczytów listingu (`X-Allow-Stale`) | kopia dla wszystkich odczytów: ISR zapisałby ją jako świeżą na godzinę |
| D3 | purge | twardy domyślnie i dla każdej zmiany produktu; miękki tylko dla zmian nazw i układu drzewa | miękki dla wszystkich (wycofany produkt albo stara cena w kopii) albo twardy dla wszystkich (cały sklep bez kopii po zmianie drzewa) |
| D4 | strona bez listy | 200 z komunikatem, bez `noindex` | 200 z `noindex` (Google może usunąć adres do następnej wizyty robota) |
| D5 | obserwowalność | zdarzenia w logu, zapytania w Grafanie, alert `CatalogDegraded`; 503 wyszukiwarki bez Sentry | każde 503 do Sentry (do 2 s na wątku, zalanie limitu przy awarii) |
| D6 | weryfikacja | lokalny pełny profil `server` (K1–K6) i lokalny klaster k3d `load` dla obu wejść (K7); pomiar akceptacyjny na worf.pl w PERF-9 | – |
| D7 | limit czasu w sklepie | tylko odczyty katalogu | także zapisy (fałszywe błędy przy zatwierdzonym zapisie) |
| D8 | start | po decyzji właściciela o kolejnych epikach i po merge'u PERF-1 (wspólne `Caddyfile`, mapowanie 503, `values.yaml`) | – |
| D9 | pozostałe trasy hosta `api` | bez limitu współbieżności: to odczyty Postgresa w milisekundach z `statement_timeout`, a zajęcie 16 wątków wymaga zalewu, którego nie zatrzyma limit w aplikacji | wspólny `inFlightReq` dla publicznych tras hosta `api` (bez panelu i webhooków) |

## Weryfikacja

Na istniejącym lokalnym stosie z pełnym profilem `server` (generuje go sesja PERF-7), bez ponownego generowania danych
i bez reindeksu (epik nie zmienia indeksu; indeks w wersji kodu według metodologii programu, „Wersja indeksu”), obraz produkcyjny sklepu (`STORE_MODE=production`). Narzędzia istniejące:
`load/baseline.py` (`open`, `burst`), `load/steady.js` (listingi, koszyk, zamówienia) i `make -C infra/k8s load`
(klaster k3d z Traefikiem). Oba skrypty `load` liczą jako niepowodzenie 429, 5xx, `data-catalog-state` inne niż `ok`,
brak `data-catalog-state` w odpowiedzi listingu (także 200 z pełną listą) i `X-Cache: STALE`; raport dodaje liczbę zdarzeń `catalog_degraded` i `search_unavailable` z logów przebiegu. Przed
i po na tej samej rewizji danych; trzy przebiegi, wynik środkowy z rozrzutem. Czasy lokalne to porównanie, nie wynik
serwera.

| ID | Kryterium |
|---|---|
| K1 | przepustowość zimnych listingów i ruchu mieszanego zmierzona przed zmianą (wejście W12) |
| K2 | W12: tempo 2 × K1 przez 5 min z koszykiem i zamówieniami (`steady.js`): pełne odpowiedzi ≥ 80% K1, W5 i W6 w normie, powrót do normy w 60 s, 0 restartów i 0 utraty gotowości podów |
| K3 | W8 bez regresji wobec stanu przed (kolejka nie odrzuca skoku 100) |
| K4 | zatrzymany Elasticsearch przez 5 min ruchu: 0 odpowiedzi 500 sklepu, listingi z kopią albo stroną R5, zamówienia W6, W13 po przebiegu; po starcie Elasticsearcha powrót w 60 s |
| K5 | w K2 i K4: połączenia Varnisha do backendów (`VBE.*.conn`) ≤ S i C, zadania wyszukiwania (`_tasks`) ≤ S + I, kolejka puli `search` bliska zeru; po limicie czasu sklepu brak zadań dłuższych niż T; najdłuższy zmierzony czas wykonania trasy listy w PHP ≤ T (inaczej T i `first_byte_timeout` są źle oszacowane) |
| K6 | raport w `docs/reports/` z wartościami limitów i regułą każdej, pomiarem przed i po i komendami do powtórzenia |
| K8 | P4 przeciążeniowe PERF-7 (`docs/features/admin-queries/spec.md`, „Wpływ na sklep”, kryterium D7) spełnione tym samym scenariuszem (`load/panel.sh`, tryb `p4`) na tych samych danych; wyjście: raport `docs/reports/admin-queries-final-2026-11-29.md`, sekcja 6 (przed zmianą niespełnione: listingi p95 378 ms, p99 693 ms, 0 błędów). Bez limitu tras panelu (D9), jeśli spełnia; inaczej sesja przynosi właścicielowi warianty izolacji (`inFlightReq` na `/api/v1/admin`, limit w API) z liczbami z K9 i niczego nie wybiera sama |
| K9 | przyczyna ok. 55 GB odczytów PostgreSQL na przebieg P4 przeciążeniowego przypisana do zapytań (`pg_stat_statements`: `shared_blks_read`, `temp_blks_*` według zapytania, z resetem przed przebiegiem) i plany tych zapytań (`EXPLAIN (ANALYZE, BUFFERS)`); przy okazji P3 PERF-7 na `server` (plany przypadków macierzy z klasą kosztu, `admin-queries/spec.md`); wynik w raporcie K6 |
| K7 | k3d `load`, dwa przebiegi: (a) jednoczesny ruch przez sklep (Varnish) i bezpośrednio na `/api/v1/products` (Traefik) ponad limity z koszykiem i zamówieniami: wejście bezpośrednie dostaje 429 ponad I, Varnish nie przekracza S i C; (b) to samo, a klienci wejścia bezpośredniego rozłączają się w trakcie wykonania (limit czasu klienta krótszy niż czas odpowiedzi), więc PHP pracuje dalej ponad I. W obu: koszyk i zamówienia W5 i W6 bez odpowiedzi 503, `/health` bez utraty gotowości, a raport podaje najwięcej zajętych wątków PHP. Rozłączenia ustawia parametr limitu czasu klienta w istniejących skryptach. Niespełnione (b) to niespełnione kryterium, nie wynik do opisania |

Testy w zadaniach:

- `varnishtest`:
  - każda reguła R1–R3 i miejsce trzymane po rozłączeniu klienta;
  - kopia tylko z `X-Allow-Stale`;
  - obejścia: inna kolejność parametrów, `HEAD`, adres spoza listy, purge bez tokenu.
- Test integracyjny API z nieosiągalnym Elasticsearchem: 503, `Retry-After`, zdarzenie `search_unavailable` w logu,
  brak zdarzenia Sentry. Testy rodzaju purge dla każdego zdarzenia.
- Testy sklepu:
  - `unavailable` dla 5xx, 429, limitu czasu i sieci;
  - render strony i znacznik;
  - nagłówek `X-Allow-Stale` tylko w `loadCatalog`;
  - tryb rewalidacji według rodzaju.
- Test awarii i odzyskania na buildzie produkcyjnym (`make store-catalog-outage`, w CI po E2E):
  - zatrzymany Elasticsearch: listing daje znacznik `unavailable` i nagłówek bez zapisu, a strona produktu jest bez
    zmian;
  - zatrzymane API: po miękkiej rewalidacji `catalog` strona produktu to ostatnia poprawna wersja, a po twardej
    rewalidacji tagu produktu nigdy jego stara wersja;
  - po starcie usług: pełny listing w 60 s, a strona produktu odświeża się przy następnej rewalidacji;
  - cel przywraca usługi także po błędzie.
- Testy chartu:
  - render ingressu z `inFlightReq`;
  - filtr dziennika Traefika;
  - reguła `CatalogDegraded` w testach alertów.

## Ryzyka

- Flaga „experimental” kolejki backendu w Varnishu 9.1: aktualizacja Varnisha może zmienić zachowanie; pilnują go
  testy `varnishtest`.
- Klient, który celowo się rozłącza, przekracza `inFlightReq` (eksp. 6): każde rozłączenie zostawia pracę PHP do
  końca żądania, a `max_wait_time` jej nie przerywa. Skalę sprawdza K7 (b); jeśli koszyk albo `/health` tracą, epik nie
  jest przyjęty i decyzję podejmuje właściciel.
- Wartości limitów z pomiaru lokalnego trzeba potwierdzić na serwerze (PERF-9); CPU serwera jest ok. 3 razy wolniejsze.
- Szeregowanie po `abandon` (eksp. 3) przy wolnym błędzie gorącego adresu: ogranicza je limit czasu sklepu,
  mierzy K2.

## Dokumentacja razem z kodem

- `apps/store/CLAUDE.md` („Rewalidacja”), `docs/features/product-page/spec.md` (P5, Varnish),
  `docs/features/isr-tag-limit/spec.md`: rodzaje purge i rewalidacji.
- Komentarze `infra/varnish/default.vcl` i `Caddyfile`; runbook `infra/k8s/README.md` (alert, zapytania);
  `docs/features/performance-program/plan.md` („Status”).
