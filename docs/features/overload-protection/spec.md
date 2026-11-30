# PERF-3: odporność na przeciążenie i izolacja ścieżek

Epik programu wydajności (`docs/features/performance-program/plan.md`).

**Cel:** przeciążenie albo awaria wyszukiwarki i ciężkie zapytania panelu nie zatrzymują koszyka, składania zamówień
ani `/health`, a błąd wyszukiwarki nie daje HTTP 500 strony sklepu.

**Źródła**

- audyt `docs/reports/performance-audit-2026-11-25.md` (P2, P3, część P8);
- raport PERF-7 `docs/reports/admin-queries-final-2026-11-29.md` (§6 P4 przeciążeniowe, §7, §9);
- raport PERF-1 `docs/reports/runtime-config-tuning-worf-2026-11-29.md`;
- eksperymenty `docs/reports/overload-protection-experiments-2026-11-30.md` (E1–E4).

Twierdzenia o kodzie dotyczą `main` `ca64acce`.

**Zasady przyjęcia**

- Epik zamyka W12, K4 (zatrzymany Elasticsearch) i K8 (P4 przeciążeniowe PERF-7).
- Odpowiedź zdegradowana (także 200 z komunikatem zamiast listy) albo odrzucona jest w W1–W12 niepowodzeniem
  (zasada 8 programu).
- Mechanizmy epiku chronią resztę sklepu, nie poprawiają wyniku benchmarku.
- Niespełnione kryterium K1–K8: epik nie jest przyjęty, raport zapisuje wynik, a dalszy krok wybiera właściciel.

**Stan:** właściciel 2026-11-30 przyjął D2, D3, D10, D12 i D13, D11 kierunkowo; D1 wymaga weryfikacji eksperymentem,
D14 czeka na E5. Implementacja dopiero po jego decyzji (zasada 13 programu).

## Granice

| Poza PERF-3 | Epik |
|---|---|
| limity czasu bazy (`statement_timeout` 3 s dla `http`, 90 s dla `http_long`), 503 z `Retry-After` dla przerwanego zapytania, budżet pamięci (także sterta Elasticsearcha), `num_threads` 16 | PERF-1 (zakończony) |
| model wyszukiwania; klient Elasticsearcha (połączenie 1 s, żądanie 2 s, bez ponowień) | PERF-2 |
| tryb wykonania API: wariant A, czyli trwałe połączenia PDO w trybie klasycznym, 16 wątków bez zmian | PERF-4 |
| repliki i HTML listingów renderowany raz; przy zmianie liczby replik PERF-5 przelicza limity PERF-3 | PERF-5 |
| P3 PERF-7, czyli plany całej macierzy na profilu `server` (D12) | PERF-7, kontynuacja |
| grupowanie purge i rewalidacji | PERF-6 |

## Stan wyjściowy (kod)

| Obszar | Dziś |
|---|---|
| FrankenPHP | 1.13.6, tryb klasyczny, 16 wątków wspólnych dla wszystkich tras, kolejka bez limitu i bez `max_wait_time` (`Caddyfile`) |
| Wejścia do API | (1) sklep → Varnish → API: odczyty katalogu przy renderze; (2) Traefik, host `api` → API: publiczne trasy, panel (`/api/v1/admin`), przesyłanie zdjęć; (3) BFF sklepu → `API_INTERNAL_URL`: koszyk, zamówienie, płatność, logowanie, konto; (4) sondy `/health`; (5) API → API: dostawca płatności demo pod `PAYMENT_PROVIDER_BASE_URL` `http://api`, czyli drugi wątek tego samego zbioru podów (`templates/api.yaml`) |
| Sonda gotowości API | `/health` co 5 s, limit 5 s, `failureThreshold` 20: pod traci gotowość po około 100 s nieodpowiadania |
| Limity bazy | profil `http`: `statement_timeout` 3 s; profil `http_long`: 90 s dla `ordering_backoffice_orders`, `ordering_backoffice_customers` i `catalog_sitemap_product_chunks`; przerwane zapytanie daje 503 z `Retry-After` |
| Miejsca w API | `PostgresFallbackSlots`: dwa miejsca dla całego API na blokadach doradczych PostgreSQL, bez czekania (brak miejsca = odmowa), dziś dla awaryjnej listy produktów panelu |
| Redis | limitery i ich blokady (`rate_limiter.yaml`, `lock.yaml`), limit 1 s, przy awarii przepuszcza (fail open) |
| Varnish | 9.1.0, jeden backend `api` bez limitów, purge twardy (xkey); 503 z API (`private, no-store`) nie trafia do cache |
| API | `ListProductsController` zamienia `SearchUnavailable` na 503 bez `Retry-After`; `ServerErrorReporter` wysyła każde 5xx synchronicznie do Sentry |
| Sklep | jeden proces Node (`node server.js`), jedna replika; w tym samym procesie rendery listingów i BFF koszyka, kasy i płatności. Listingi renderowane przy każdym żądaniu, odczyty bez limitu czasu; `loadCatalog` rzuca dla każdego statusu poza 400 i 404, więc `app/error.tsx` daje 500 |
| Panel | listy przerywają żądanie w toku przy nowej frazie, stronie i opuszczeniu widoku (`useCursorPager`, `abort()`); nie obsługuje 429 osobno |
| Elasticsearch | 9.4.0; sterta 2 GiB lokalnie, 1 GiB na worf.pl; jedyna publiczna ścieżka żądania z wyszukiwarką to `GET /api/v1/products` |

## Co pokazały pomiary

Lokalny profil `server`, jeden przebieg na wariant, ruch bezpośrednio do API (sklep w trybie `dev`, bez Varnisha).
Szczegóły i ograniczenia są w raporcie eksperymentów.

| Ryzyko | Wynik | Wniosek |
|---|---|---|
| przeciążenie zimnymi listingami (W12), wątki PHP | 40/s bez błędów, koszyk p95 29 ms. 80/s: 9,8% odpowiedzi 503 z bezpiecznika pamięci Elasticsearcha (429), w milisekundach; koszyk p95 34 ms (E1) | po PERF-2B przeciążenie wyszukiwarki nie trzyma wątków PHP. Zostają: 500 sklepu dla każdego 503 (P3 audytu, kod) i niższy próg bezpiecznika przy stercie 1 GiB na worf.pl (niezmierzony) |
| zawieszony Elasticsearch | przy 15 listingach/s koszyk i `/health` odpowiadały do 20 s przez całą 60-sekundową pauzę; powrót 10 s po wznowieniu (E2) | **potwierdzone**: brak izolacji. Listing trzyma wątek do 3 s (połączenie i żądanie), czyli potrzeba λ × 3 s wątków wobec N = 16, a kolejka FrankenPHP rośnie bez limitu. Gotowość pod traci dopiero po około 100 s, więc sonda tego nie ujawnia: użytkownik czeka |
| zatrzymany Elasticsearch | API odpowiada 503 w około 20 ms i nie trzyma wątku (E3) | ryzyko tylko w sklepie (500 strony) i w Sentry (każde 503 wysyłane synchronicznie) |
| proces sklepu przy przeciążeniu | niezmierzone. PERF-1 na worf.pl przy około 40 listingach/s: CPU sklepu 1,16 rdzenia, API 0,32 | **otwarte (E5)**: jeśli rendery wysycają jedyny proces Node, BFF koszyka i kasy czeka w tej samej pętli zdarzeń, a K2 nie przejdzie niezależnie od mechanizmów w API |
| panel przy ruchu sklepu (K8) | 8 wątków najgorszych przypadków: koszyk p95 22 → 43 ms, listingi p95 180 → 214 ms, 0 błędów; D7 niespełnione, W1 i W5 w normie (E4) | pogorszenie przy około 10 z 16 zajętych wątków i przy CPU API 2,3 oraz PostgreSQL 2,6 rdzenia; jeden przebieg nie rozdziela udziału wątków, CPU i dysku |
| odczyt PostgreSQL P4 (K9) | 94% z około 50 GB pochodzi z licznika pierwszej strony listy zamówień z frazą przez GIN (`orders_punct`), około 60 MB na wywołanie (E4) | **przypisane**. Na worf.pl to odczyt dysku wspólnego z koszykiem, który wypycha jego strony z `shared_buffers` |
| długie trzymanie wątku przez panel | `http_long` pozwala na 90 s na zapytanie listy zamówień i klientów; przerwane przez panel żądanie liczy dalej (eksp. 6) | kilka ciężkich żądań panelu może zająć większość z 16 wątków na dziesiątki sekund. Wniosek z kodu, niezmierzony |

## Zweryfikowane założenia

| Założenie | Stan |
|---|---|
| zachowanie Varnisha, FrankenPHP, Next i Elasticsearcha z eksperymentów 1–8 | ważne: wersje (Varnish 9.1.0, FrankenPHP 1.13.6, Next 16.4.6, Elasticsearch 9.4.0) i VCL bez zmian od `7fd4d9d2` |
| `statement_timeout` 5 s | nieaktualne: 3 s dla `http` i 90 s dla `http_long` (PERF-1) |
| 22–33% zimnych listingów to 503 (linia bazowa 2026-11-26) | nieaktualne po modelu R z PERF-2B (lokalnie 40/s bez błędów); 503 przy przeciążeniu pochodzi z bezpiecznika pamięci (E1) |
| przeciążenie Elasticsearcha wyczerpuje wątki PHP | nieaktualne dla przeciążenia (szybkie 429); prawdziwe dla zawieszonej wyszukiwarki (E2) |
| wolna wyszukiwarka wymaga kolejki przed API, a nie odcięcia | nieaktualne: zdrowa wyszukiwarka przy przeciążeniu odrzuca szybko, a jedyny potwierdzony przypadek trzymania wątków (E2) to seria przekroczeń limitu czasu, którą odcina bezpiecznik |
| nasycenie worf.pl przy 40 listingach/s wynika z API | niepotwierdzone; dane PERF-1 wskazują na proces sklepu (E5) |
| anulowanie | rozłączony klient nie przerywa PHP (eksp. 6); Elasticsearch anuluje wyszukiwanie po zamknięciu połączenia (eksp. 8), więc limit klienta zwalnia wyszukiwarkę, ale wątek dopiero po swoim upływie |
| unieważnianie cache | purge twardy; przy rekomendacji bez kopii (D2, D3) epik go nie zmienia |

## Zachowanie zależności (sprawdzone eksperymentem)

Eksperymenty w kontenerach obrazów z repo, 2026-11-28; wersje bez zmian.

1. **Varnish 9.1.0, kolejka backendu.**
   - Backend z `.max_connections`, `.wait_limit` i `.wait_timeout` trzyma nadmiar w kolejce Varnisha, bez wątku PHP.
   - Po zapełnieniu kolejki odpowiada od razu 503.
   - Parametry `backend_wait_*` mają w wersji 9.1 flagę „experimental”.
2. **Varnish, purge i kopia.**
   - `xkey.softpurge` z `req.grace = 0s`: następne żądanie czeka na świeżą odpowiedź.
   - 5xx z `return (abandon)` nie tworzy obiektu.
   - `restart` z dłuższym `req.grace` oddaje kopię.
3. **Varnish, `return (abandon)`.** Szereguje żądania czekające na ten sam adres.
4. **FrankenPHP 1.13.6, `max_wait_time`.**
   - Ogranicza tylko czekanie na wątek. Po przekroczeniu odpowiada 503 `text/plain`, bez wpisu w logu.
   - `handle_errors` Caddy go nie przechwytuje.
   - Dotyczy każdej trasy.
5. **Next.js 16.4.6, status strony.** Strona ustawia tylko 404, 403 i 401 (oraz przekierowanie). Wyjątek renderu daje
   500.
6. **FrankenPHP, rozłączony klient.**
   - Klient rozłączony w trakcie wykonania nie przerywa PHP.
   - Żądanie rozłączone w kolejce nie zostaje wykonane.
7. **Varnish, rozłączony klient.** Pobranie z backendu trwa dalej i liczy się do `max_connections`.
8. **Elasticsearch 9.4.0, zamknięte połączenie.** Zamknięcie połączenia anuluje wyszukiwanie w ciągu 1 s.

## Budżet współbieżności

Wątki PHP jednego poda API (`N` = `num_threads`, dziś 16) dzielą wszystkie wejścia, także zagnieżdżone wywołanie
płatności demo.

- **Prawo Little'a.** Zapotrzebowanie na wątki = tempo × czas trzymania.
- **Zawieszona wyszukiwarka.** Czas trzymania to 3 s, więc 16 wątków kończy się przy około 5 listingach/s.
- **Krótszy limit klienta.** Tylko przesuwa próg.
- **Wniosek.** Trzeba ograniczyć albo liczbę równoczesnych wywołań wyszukiwarki, albo czas, przez który seria błędów
  trzyma wątki.

**Ograniczenia mechanizmów przed API**

- Kolejka Varnisha (D1, wariant b) i `inFlightReq` Traefika liczą połączenia klientów, nie wykonania PHP.
  - Klient, który się rozłącza, zwalnia miejsce, a PHP liczy dalej (eksp. 6 i 7).
  - Panel rozłącza się z założenia (`abort()`).
- Niezmiennik dla kolejki Varnisha to `V × (S + C) + T_r × I ≤ N − Z`, gdzie Z to zapas.
  - Przy N = 16 i Z = 4 zostawia S ≤ 5, bo każdy listing woła też oferty przez backend `api`.
  - Wartości maleją z każdą repliką Varnisha i nie rosną z replikami API.
  - `first_byte_timeout` musiałby wynosić co najmniej `max_wait_time` + połączenie + T, inaczej Varnish zwalnia miejsce,
    zanim PHP skończy.

**Mechanizmy w API**

- Miejsca (wzór `PostgresFallbackSlots`) i bezpiecznik liczą wykonania w PHP, więc przerwanie po stronie klienta ich nie
  omija.
- Miejsca na blokadach doradczych są globalne dla API, więc przy replikach (PERF-5) liczba miejsc to decyzja o całym
  API, nie o podzie.

## Rozwiązanie (wariant rekomendowany)

### R1. Bezpiecznik wyszukiwarki w API (D1)

- Wywołanie wyszukiwarki zakończone przekroczeniem limitu czasu albo błędem połączenia otwiera bezpiecznik
  po progu kolejnych błędów w oknie (kandydaci: 5 błędów w 5 s).
- Przez czas otwarcia (kandydat 5 s) API od razu odpowiada `SearchUnavailable` (503 w milisekundach, jak w E3), bez
  wołania Elasticsearcha.
- Po tym czasie jedno żądanie próbne zamyka bezpiecznik albo otwiera go ponownie.
- **Stan:** w Redisie limiterów, z limitem 1 s jak one. Gdy Redis nie działa, bezpiecznik przepuszcza (fail open, jak
  limitery) i pisze ostrzeżenie.
- **Czego nie obejmuje:** 429 bezpiecznika pamięci Elasticsearcha i inne szybkie błędy, bo nie trzymają wątków (E1).
- **Zakres:** chroni oba wejścia (Varnish i bezpośrednie), także klientów, którzy się rozłączają. Nie ogranicza zdrowej
  przepustowości ani skoku W8.
- **Wątki w fazie wykrycia:** około λ × 3 s przez kilka sekund.
  - Raport K5 podaje najwięcej zajętych wątków.
  - Jeśli koszyk w tym czasie wychodzi z W5, wariant (b) z D1 wraca do decyzji.
- **Interfejs:** port w `Catalog` (aplikacja) z adapterem w infrastrukturze, zgodnie z Deptrac.

### R2. API: odpowiedź i zdarzenia (D5)

- `SearchUnavailable` → 503 z `Retry-After: 5` i problemem bez szczegółów technicznych. OpenAPI i klienci TS bez
  zmian.
- Ten 503 nie trafia do Sentry przy każdym żądaniu. W logu powstaje zdarzenie `search_unavailable` z przyczyną:
  `timeout`, `connection`, `rejected` (429 Elasticsearcha), `open` (bezpiecznik) albo `error`.
  - Otwarcie i zamknięcie bezpiecznika to osobne zdarzenia.
  - Pozostałe 5xx bez zmian.
- `max_wait_time` FrankenPHP jako ostatnia granica czekania w kolejce (eksp. 4).
  - Kandydat: wartość z pomiaru, powyżej p99 W6.
  - Zagnieżdżone wywołanie płatności demo czeka w tej samej kolejce, więc K2 obejmuje rozpoczęcie płatności.
  - Odpowiedź 503 `text/plain` to jawny wyjątek od formatu problemu.

### R3. Sklep (D4, D7)

- Odczyty przez `API_CATALOG_URL` mają limit czasu (`AbortSignal.timeout`, kandydat 5 s), bez ponowień.
- Zapisy i odczyty BFF przez `API_INTERNAL_URL` są bez limitu po stronie sklepu.
- Gdy lista jest nieosiągalna (5xx, 429, limit czasu, sieć) na `/`, `/c/...` i `/szukaj`, `loadCatalog` zwraca
  `unavailable` zamiast wyjątku. Strona wtedy:
  - renderuje nagłówek, nazwę i ścieżkę kategorii (gdy drzewo jest dostępne);
  - pokazuje w `aria-live` komunikat „Nie udało się teraz wczytać produktów. Spróbuj ponownie za chwilę.”;
  - ma odnośnik ponowienia osiągalny klawiaturą;
  - nie pokazuje listy, filtrów ani stronicowania;
  - ma status 200 (eksp. 5), bez `noindex`, z metadanymi z nazwą kategorii;
  - mieści się na ekranie 375 px;
  - jest dynamiczna, więc nie trafia do cache.
- Znacznik dla pomiarów: `data-catalog-state` równe `ok` albo `unavailable` na elemencie listingu.
- Błąd drzewa kategorii i strony produktu bez zmian.

### R4. Miejsca dla drogich zapytań panelu (D11)

- Lista zamówień i lista klientów z frazą (strona i licznik pierwszej strony), czyli trasy `http_long`, wykonują
  zapytanie w jednym z A miejsc dla całego API (kandydat 2), według wzoru `PostgresFallbackSlots`, bez czekania.
- Brak miejsca daje 503 z `Retry-After` i problemem po polsku. Panel pokazuje komunikat o chwilowym przeciążeniu
  z ponowieniem, na liście i w filtrze, w `aria-live`.
- Miejsce trzyma wykonanie PHP, więc przerwanie żądania przez panel go nie zwalnia przedwcześnie.
- Blokada jest transakcyjna (`pg_try_advisory_xact_lock`), bo przy trwałych połączeniach PDO (PERF-4) blokada sesji
  przeżyłaby żądanie przerwane błędem krytycznym.
  - Dotyczy to też istniejących `PostgresFallbackSlots`: zadanie przenosi je na ten sam rodzaj blokady.
- Listy bez frazy i pozostałe trasy panelu bez limitu.

### R5. Obserwowalność (D5)

- Jedno zdarzenie w logu (JSON, stała nazwa, przyczyna, ścieżka bez zapytania) na przypadek, w istniejących logach
  w Loki:
  - `search_unavailable` (R2), otwarcie i zamknięcie bezpiecznika;
  - odmowa miejsca panelu;
  - w sklepie `catalog_degraded` z rodzajem `unavailable` albo `read_failed` i przyczyną.
- Zapytania LogQL w runbooku, w części „Eksploatacja”.
- Alert `CatalogDegraded` (warning): zdarzenia powyżej progu przez 5 min. Reguła idzie istniejącą synchronizacją;
  jeśli ta nie przyjmie LogQL, licznik w potoku Alloy i reguła w `00-alerts.yaml`.

### Odrzucone po pomiarach i przeglądzie

- **Kopia zapasowa w Varnishu i miękki purge (dawne R2, R3; D2, D3).**
  - Zatrzymany Elasticsearch daje 503 w 20 ms (E3), więc kopia nie chroni wątków.
  - W W1–W12 kopia liczy się jako niepowodzenie.
  - Strona R3 obsługuje użytkownika.
  - Koszt: `abandon` i `restart` w VCL, nagłówek `X-Allow-Stale`, zmiana kontraktu `POST /api/revalidate`, cel awarii.
- **Kolejka w Varnishu i `inFlightReq` dla listingów (dawne R1, R6, dawne D1).**
  - Chronią przed przeciążeniem, które po PERF-2B kończy się szybkim odrzuceniem (E1).
  - Przy zawieszonej wyszukiwarce wymagają S ≤ 5 (kolizja z W8, K3) i `first_byte_timeout` dłuższego niż suma czekania
    i wykonania.
  - Nie liczą wykonań PHP po rozłączeniu.
  - Używają eksperymentalnych parametrów Varnisha.
- **`inFlightReq` na `/api/v1/admin`.**
  - Panel przerywa żądania (`abort()`), więc limit połączeń nie ogranicza wątków PHP.
  - Wspólne 4 miejsca odrzucałyby zwykłe zapisy innych operatorów (formularz produktu wysyła około 5 żądań naraz).

## Decyzje

| ID | Decyzja | Stan | Rekomendacja | Alternatywa |
|---|---|---|---|---|
| D1 | ochrona wątków przed wyszukiwarką | do decyzji: właściciel 2026-11-30 wymaga weryfikacji, bo sam bezpiecznik nie gwarantuje izolacji w fazie wykrywania; porównanie z limitem wykonań wyszukiwania i ich połączeniem | (a) bezpiecznik w API ze stanem w Redisie (R1) i `max_wait_time` | (b) kolejka w Varnishu z `inFlightReq` na wejściu bezpośrednim: kolejkuje, ale S ≤ 5 przy N = 16, nie liczy pracy po rozłączeniu i używa eksperymentalnych parametrów; (c) miejsca w API dla wyszukiwarki według `PostgresFallbackSlots`: twardy limit wykonań, ale odrzuca nadmiar skoku W8 zamiast go kolejkować i dodaje zapytanie do bazy przy każdym listingu |
| D2 | kopia zapasowa listingu | przyjęta 2026-11-30 | bez kopii: strona R3 | kopia 1 h tylko dla listingu (`X-Allow-Stale`) |
| D3 | purge | przyjęta 2026-11-30 | wyłącznie twardy, jak dziś | miękki dla nazw i układu drzewa (sens tylko z kopią) |
| D4 | strona bez listy | przyjęta | 200 z komunikatem, bez `noindex` | 200 z `noindex` |
| D5 | obserwowalność | przyjęta | zdarzenia w logu, zapytania, alert; 503 wyszukiwarki bez Sentry | każde 503 do Sentry |
| D6 | weryfikacja | przyjęta | lokalny profil `server` z obrazem produkcyjnym sklepu; pomiar na worf.pl w PERF-9 | – |
| D7 | limit czasu w sklepie | przyjęta | tylko odczyty katalogu | także zapisy |
| D8 | start | przyjęta, spełniona | PERF-1 na `main` | – |
| D10 | kryterium panelu (K8) | przyjęta 2026-11-30 | K8 z D7 PERF-7 bez zmian, mierzone z R4. Jeśli z R4 nadal niespełnione, raport rozdziela udział wątków, CPU i dysku (przebiegi z 2 i 8 wątkami), a właściciel wybiera między D13 i zmianą kryterium | K8 = W1, W5 i W6 w normie: dziś spełnione bez zmian (E4), więc kryterium niczego nie sprawdza |
| D11 | ochrona przed drogimi zapytaniami panelu | przyjęta kierunkowo 2026-11-30; liczba miejsc z pomiaru, po analizie optymalizacji licznika zamówień | miejsca w API dla list zamówień i klientów z frazą, A = 2 (R4) | bez limitu: kilka ciężkich żądań może zająć większość wątków na dziesiątki sekund; `inFlightReq` na `/api/v1/admin`: nie liczy pracy po `abort()` i odrzuca zwykłe zapisy; osobny deployment API dla panelu (PERF-5): izolacja wątków i CPU, ale ta sama baza i więcej infrastruktury |
| D12 | P3 PERF-7 (plany całej macierzy na `server`) | przyjęta 2026-11-30 | poza PERF-3, jako dokończenie PERF-7: to koszt wszystkich klas, nie odporność | w PERF-3 |
| D13 | koszt licznika listy zamówień z frazą | przyjęta 2026-11-30 | w PERF-3: `EXPLAIN (ANALYZE, BUFFERS)` licznika i strony na `server` przed implementacją R4. Jeśli tańszy wariant licznika istnieje bez zmiany tego, co widzi operator, wchodzi do epiku. Zmiana wyglądu (np. „ponad N” zamiast liczby) wraca do właściciela | całość poza epikiem: koszt odczytu wspólnego z koszykiem zostaje bez właściciela |
| D14 | izolacja BFF sklepu od renderów | do decyzji po E5 (właściciel 2026-11-30) | najpierw E5. Gdy potwierdzi problem: osobny Deployment tego samego obrazu sklepu dla `/api/cart*`, `/api/checkout*` i płatności, z regułą Traefika po ścieżce, w PERF-3 (bez nowego kodu) | `inFlightReq` na trasach listingów sklepu; przeniesienie do PERF-5, które zależy od PERF-3 (cykl) |

## Eksperyment E5 (przed D14)

- **Pytanie:** czy koszyk i zamówienie przez BFF wychodzą z W5 i W6, gdy listingi przez ten sam sklep idą z tempem
  przepustowości i jej dwukrotnością.
- **Warunki:**
  - lokalny profil `server` ze sklepem `STORE_MODE=production`;
  - `load/steady.js` (listingi, koszyk i zamówienia przez sklep);
  - CPU procesu sklepu z `docker stats`;
  - trzy przebiegi.
- **Ograniczenie:** okno uzgodnione z sesjami na hoście.
- **Wynik trafia do:** raportu eksperymentów i tej specyfikacji.

## Weryfikacja

**Warunki pomiaru**

- Istniejący lokalny stos z profilem `server`, bez generowania danych i bez reindeksu; indeks w wersji kodu.
- Obraz produkcyjny sklepu.

**Narzędzia**

- `load/baseline.py`, `load/steady.js`, `load/panel.sh`.
- Skrypty `load` liczą jako niepowodzenie: 429, 5xx, `data-catalog-state` inne niż `ok` i brak tego znacznika.
- Raport dodaje liczby zdarzeń z R5.

**Zasady**

- Przed zmianą i po niej na tej samej rewizji danych.
- Trzy przebiegi, wynik środkowy z rozrzutem.
- Czasy lokalne to porównanie, nie wynik serwera.

| ID | Kryterium |
|---|---|
| K1 | przepustowość zimnych listingów i ruchu mieszanego przez sklep produkcyjny, zmierzona przed zmianą (wejście W12) |
| K2 | W12: tempo 2 × K1 przez 5 min z koszykiem, zamówieniami i rozpoczęciem płatności (`steady.js`). Wymagane: pełne odpowiedzi ≥ 80% K1, W5 i W6 w normie, powrót do normy w 60 s, 0 restartów i 0 utraty gotowości podów |
| K3 | W8 bez regresji wobec stanu przed zmianą |
| K4 | zatrzymany Elasticsearch przez 5 min ruchu. Wymagane: 0 odpowiedzi 500 sklepu, listingi ze stroną R3, zamówienia w W6; po starcie Elasticsearcha powrót w 60 s |
| K5 | zawieszony Elasticsearch (`docker pause`, 60 s) przy tempie K1, przez sklep. Wymagane: koszyk i zamówienia w W5 i W6 bez 503 przez całą pauzę z wyjątkiem fazy wykrycia, której długość i najwięcej zajętych wątków podaje raport; po wznowieniu bezpiecznik zamyka się w 10 s. Przed zmianą: koszyk do 20 s (E2) |
| K6 | raport w `docs/reports/` z wartościami (próg i czas bezpiecznika, A, `max_wait_time`, limit czasu sklepu) i regułą każdej, pomiarem przed i po, komendami do powtórzenia |
| K7 | wejście bezpośrednie: K5 powtórzone z ruchem listingów bezpośrednio na API, także z klientami, którzy rozłączają się po 1 s. Wymagane te same warunki co w K5 |
| K8 | P4 przeciążeniowe PERF-7 (`load/panel.sh p4`) według D10; wyjście: raport `admin-queries-final-2026-11-29.md`, §6, i E4; raport podaje odczyt PostgreSQL na przebieg według zapytań |

**Testy w zadaniach**

- Bezpiecznik (test jednostkowy przejść i test integracyjny z niedostępnym Elasticsearchem):
  - otwarcie po progu;
  - odpowiedź bez wołania Elasticsearcha;
  - próba po czasie;
  - przepuszczenie przy niedostępnym Redisie.
- API: 503 z `Retry-After`, zdarzenia, brak zdarzenia Sentry.
- Miejsca panelu:
  - odmowa przy zajętych miejscach;
  - zwolnienie po błędzie i po przekroczeniu `statement_timeout`;
  - blokada transakcyjna.
- Sklep:
  - `unavailable` dla 5xx, 429, limitu czasu i sieci;
  - render strony i znacznik;
  - limit czasu tylko dla `API_CATALOG_URL`.
- Panel: komunikat przeciążenia w `aria-live` i ponowienie.
- Chart: reguła `CatalogDegraded`.

## Ryzyka

- **Bezpiecznik zależy od Redisa.** Przy awarii Redisa i jednocześnie wyszukiwarki ochrona znika (fail open).
  Rekomenduję to świadomie, jak dla limiterów; alternatywą jest stan w pamięci procesu, którego tryb klasyczny bez APCu
  nie ma.
- **Faza wykrycia trzyma wątki przez kilka sekund.** Mierzy to K5.
- **Wartości lokalne trzeba potwierdzić na serwerze (PERF-9).** CPU serwera jest około 3 razy wolniejsze, a sterta
  Elasticsearcha 1 GiB obniża próg bezpiecznika pamięci z E1.
- **Zawieszony PostgreSQL trzyma wątki do `statement_timeout` także na ścieżce koszyka.** Epik tego nie izoluje, bo baza
  jest wspólna dla wszystkich ścieżek.

## Dokumentacja razem z kodem

- komentarze `Caddyfile`;
- `docs/features/admin-queries/spec.md` (miejsca, rodzaj blokady);
- runbook `infra/k8s/README.md` (alert, zapytania);
- `docs/features/performance-program/plan.md` („Status”).
