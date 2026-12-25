# PERF-3: odporność na przeciążenie i izolacja ścieżek

Epik programu wydajności (`docs/features/performance-program/spec.md`).

**Cel:** przeciążenie albo awaria wyszukiwarki i ciężkie zapytania panelu nie zatrzymują koszyka, składania zamówień
ani `/health`, a błąd wyszukiwarki nie daje HTTP 500 strony sklepu.

**Źródła**

- audyt `docs/reports/performance-audit-2026-11-25.md` (P2, P3, część P8);
- raport PERF-7 `docs/reports/admin-queries-final-2026-11-29.md` (§6 P4 przeciążeniowe, §7, §9);
- raport PERF-1 `docs/reports/runtime-config-tuning-worf-2026-11-29.md`;
- eksperymenty `docs/reports/overload-protection-experiments-2026-11-30.md` (E1–E9, plany licznika i koszt magazynów
  miejsc).

Twierdzenia o kodzie dotyczą `main` `ca64acce`.

**Zasady przyjęcia**

- Epik zamyka K4 (zatrzymany Elasticsearch), K5 i K7 (zawieszony), K8 (P4 przeciążeniowe PERF-7) i część W12
  o koszyku i zamówieniach (D16).
- Odpowiedź R3 (stary obiekt Varnisha albo 503) albo odrzucona jest w W1–W12 niepowodzeniem
  (zasada 8 programu).
- Mechanizmy epiku chronią resztę sklepu, nie poprawiają wyniku benchmarku.
- Niespełnione kryterium K1–K10: epik nie jest przyjęty, raport zapisuje wynik, a dalszy krok wybiera właściciel.

**Stan:** D1–D18 przyjęte 2026-11-30; R1–R6 zaimplementowane (#1024, #1029, #1033). Pomiar K1–K10 nie był wykonany
i nie został wykonany do zakończenia programu PERF (`docs/features/performance-program/spec.md`, „Wynik programu”).

Lokalny profil `server`, jeden przebieg na wariant, ruch bezpośrednio do API (sklep w trybie `dev`, bez Varnisha).
Szczegóły i ograniczenia są w raporcie eksperymentów.

| Ryzyko | Wynik | Wniosek |
|---|---|---|
| przeciążenie zimnymi listingami (W12), wątki PHP | 40/s bez błędów, koszyk p95 29 ms. 80/s: 9,8% odpowiedzi 503 z bezpiecznika pamięci Elasticsearcha (429), w milisekundach; koszyk p95 34 ms (E1) | po PERF-2B przeciążenie wyszukiwarki nie trzyma wątków PHP. Zostają: 500 sklepu dla każdego 503 (P3 audytu, kod) i niższy próg bezpiecznika przy stercie 1 GiB na worf.pl (niezmierzony) |
| zawieszony Elasticsearch | przy 15 listingach/s koszyk i `/health` odpowiadały do 20 s przez całą 60-sekundową pauzę; powrót 10 s po wznowieniu (E2) | **potwierdzone**: brak izolacji. Listing trzyma wątek do 3 s (połączenie i żądanie), czyli potrzeba λ × 3 s wątków wobec N = 16, a kolejka FrankenPHP rośnie bez limitu. Gotowość pod traci dopiero po około 100 s, więc sonda tego nie ujawnia: użytkownik czeka |
| zatrzymany Elasticsearch | API odpowiada 503 w około 20 ms i nie trzyma wątku (E3) | ryzyko tylko w sklepie (500 strony) i w Sentry (każde 503 wysyłane synchronicznie) |
| zawieszony Elasticsearch, mechanizmy w API | miejsca wykonań wyszukiwania w podzie (`flock`, S = 8, bez czekania) w scenariuszu E2: koszyk bezpośredni p95 15 ms, maks. 33 ms; zamówienia przez sklep produkcyjny maks. 190 ms, 0 błędów, przez całą pauzę. Bez miejsc: koszyk p95 17,5 s, zamówienia maks. 17,6 s, o 25% mniej złożonych (E7). Najgorszy budżet wątków (S + A + F = 12 zawieszonych naraz) bez czekania przy 40/s: koszyk maks. 77 ms, zamówienia maks. 102 ms (E10) | **izolacja potwierdzona** bez fazy wykrycia. Bezpiecznik nie zadziała przed pierwszym przekroczeniem limitu (3 s), a wątki kończą się po około 1 s (E2), więc sam nie izoluje (E6) |
| skok W8 z miejscami | 100 jednoczesnych zimnych listingów: S = 8 bez czekania odrzuca 58 i 65; S = 8 z czekaniem 500 ms: 100 pełnych, najwolniejszy 0,85 i 0,97 s; bez miejsc 100 i 99 pełnych (E8). Czekanie tylko przy obrocie miejsc (M): 300 z 300; tylko po niedawnym szybkim sukcesie (H): 199 z 200 (E10) | bez czekania W8 na jednym podzie nie przechodzi |
| czekanie na miejsce przy awarii | M przy zawieszeniu i 40/s: koszyk 0,64–0,78 s w każdym 5-sekundowym przedziale pauzy, bo zwolnienie po limicie klienta wygląda jak obrót. H: pierwsza sekunda pauzy do 0,7 s, potem w normie; przy spowolnieniu Elasticsearcha (0,5 rdzenia, 40/s) koszyk p95 186 ms, maks. 584 ms przez całą degradację. Bez czekania w tych samych scenariuszach: maks. 39–77 ms przy prawie tej samej liczbie odrzuconych listingów (1760 wobec 1783) (E10) | **czekanie w wątkach PHP łamie izolację** w każdej zmierzonej regule: przy działającej, ale wolnej wyszukiwarce nie da się go odróżnić od zdrowego skoku (D18) |
| koszt miejsc na zdrowej ścieżce | `flock` 2 µs na pobranie i zwolnienie, Redis 103–203 µs, PostgreSQL 0,2–3,3 ms; 40 listingów/s: różnica p95 w rozrzucie dwóch przebiegów bez miejsc (E9) | brak regresji zdrowego systemu dla każdego magazynu |
| zawieszony Redis | limitery dodają do każdego żądania koszyka limit 1 s: koszyk p95 1012 ms przez całą pauzę. Miejsca w Redisie: listingi p95 7,3 s i koszyk p95 6,9 s (E9) | Redis odpada jako magazyn miejsc. Istniejący limit limiterów łamie W5 przy awarii Redisa (D15) |
| opóźnienie Redisa limiterów bez awarii | 106 tys. wywołań jak w limiterze przy 40 listingach/s, koszykach i kasie, z `BGSAVE` w trakcie: p99,9 3,3 ms, maks. 8,6 ms, 0 powyżej 10 ms (E10) | limit 50 ms nie przepuściłby lokalnie żadnego wywołania; sieć klastra potwierdza K9 |
| sklep rozdzielony (`store-checkout`) | kasa na osobnym procesie tej samej budowy: przy 169/s zamówienia p95 134 ms, przy 338/s p95 64 ms, 0% błędów, choć `store` w obu przebiegach zabił limit pamięci. `store-checkout`: 107–109 MiB w spoczynku, 201–218 MiB w szczycie (E10) | **izolacja potwierdzona** (D14) |
| proces sklepu przy przeciążeniu | przepustowość ruchu mieszanego przez sklep produkcyjny około 169 iteracji/s; sklep zużywa 1,1–1,2 rdzenia (jeden proces), API 0,6–0,7, Elasticsearch 1,5. Przy 169/s zamówienia p50 1,4 s, p95 2,5 s; przy 338/s p95 4,1 s. Przy 338/s proces sklepu w 2 z 4 przebiegów zabity przez limit pamięci 1 GiB, a z nim koszyk i kasa (E5) | **potwierdzone**: BFF czeka w tej samej pętli zdarzeń co rendery i umiera razem z nimi. Mechanizmy w API tego nie zmienią (D14, D16) |
| panel przy ruchu sklepu (K8) | 8 wątków najgorszych przypadków: koszyk p95 22 → 43 ms, listingi p95 180 → 214 ms, 0 błędów; D7 niespełnione, W1 i W5 w normie (E4) | pogorszenie przy około 10 z 16 zajętych wątków i przy CPU API 2,3 oraz PostgreSQL 2,6 rdzenia; jeden przebieg nie rozdziela udziału wątków, CPU i dysku |
| odczyt PostgreSQL P4 (K9) | 94% z około 50 GB pochodzi z ograniczonego licznika pierwszej strony listy zamówień z frazą, około 60 MB na wywołanie (E4). Plany: częste krótkie fragmenty (`wojc`, `gąsi`, nazwisko) czytają przez indeks trygramowy 70–75 MB stron tabeli, żeby zebrać 10 001 pasujących wierszy (124–226 ms); fraza bez użytecznego trygramu (`a.b`) czyta całą tabelę, 144 MB (186 ms). Rzadkie fragmenty i strona listy: poniżej 25 ms (E4, plany) | **przypisane**. Koszt wynika z limitu 10 001 rozproszonych wierszy, nie z indeksu; tańszy licznik bez zmiany tego, co widzi operator, nie istnieje (D17). Na worf.pl to odczyt dysku wspólnego z koszykiem |
| długie trzymanie wątku przez panel | `http_long` pozwala na 90 s na zapytanie listy zamówień i klientów; przerwane przez panel żądanie liczy dalej (eksp. 6) | kilka ciężkich żądań panelu może zająć większość z 32 wątków na dziesiątki sekund. Wniosek z kodu, niezmierzony |

## Zweryfikowane założenia

| Założenie | Stan |
|---|---|
| zachowanie Varnisha, FrankenPHP, Next i Elasticsearcha z eksperymentów 1–8 | ważne: wersje (Varnish 9.1.0, FrankenPHP 1.13.6, Elasticsearch 9.4.0) i VCL bez zmian od `7fd4d9d2`; obraz API ma teraz FrankenPHP 1.14.1, którego informacje o wydaniu nie zmieniają `max_wait_time` ani wątków; sklep ma Next 16.5.0, na którym eksperyment 5 powtórzono (2026-12-05: wyjątek renderu strony produktu 500, nieznany slug 404) |
| `statement_timeout` 5 s | nieaktualne: 3 s dla `http` i 90 s dla `http_long` (PERF-1) |
| 22–33% zimnych listingów to 503 (linia bazowa 2026-11-26) | nieaktualne po modelu R z PERF-2B (lokalnie 40/s bez błędów); 503 przy przeciążeniu pochodzi z bezpiecznika pamięci (E1) |
| przeciążenie Elasticsearcha wyczerpuje wątki PHP | nieaktualne dla przeciążenia (szybkie 429); prawdziwe dla zawieszonej wyszukiwarki (E2) |
| wolna wyszukiwarka wymaga kolejki przed API, a nie odcięcia | nieaktualne: zdrowa wyszukiwarka przy przeciążeniu odrzuca szybko, a jedyny potwierdzony przypadek trzymania wątków (E2) ograniczają miejsca wykonań w API (E7) |
| bezpiecznik izoluje koszyk od zawieszonej wyszukiwarki | nieaktualne: wykrycie wymaga pierwszych przekroczeń limitu (≥ 3 s), a wątki kończą się wcześniej (E6) |
| nasycenie przy ruchu mieszanym wynika z API | nieaktualne lokalnie: wąskim gardłem jest jedyny proces sklepu (E5); na worf.pl wskazują na to dane PERF-1 |
| miejsca wymagają wspólnego magazynu (Redis, PostgreSQL) | nieaktualne: chroniony zasób to wątki jednego poda, więc licznik w podzie (`flock`) wystarcza i nie ma zależności sieciowej (E9) |
| blokady miejsc a trwałe połączenia PDO (PERF-4) | `flock` nie zależy od połączenia z bazą: system zwalnia blokadę przy zamknięciu uchwytu, także po błędzie krytycznym. Blokada sesji PostgreSQL przeżyłaby żądanie na trwałym połączeniu, więc PERF-4 przenosi `PostgresFallbackSlots` na blokadę transakcyjną we własnym PR |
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
5. **Next.js 16.4.6 i 16.5.0, status strony.** Strona ustawia tylko 404, 403 i 401 (oraz przekierowanie). Wyjątek renderu daje
   500.
6. **FrankenPHP, rozłączony klient.**
   - Klient rozłączony w trakcie wykonania nie przerywa PHP.
   - Żądanie rozłączone w kolejce nie zostaje wykonane.
7. **Varnish, rozłączony klient.** Pobranie z backendu trwa dalej i liczy się do `max_connections`.
8. **Elasticsearch 9.4.0, zamknięte połączenie.** Zamknięcie połączenia anuluje wyszukiwanie w ciągu 1 s.

## Budżet współbieżności

Wątki PHP jednego poda API (`N` = `num_threads`, dziś 32) dzielą wszystkie wejścia, także zagnieżdżone wywołanie
płatności demo.

- **Prawo Little'a.** Zapotrzebowanie na wątki = tempo × czas trzymania.
- **Zawieszona wyszukiwarka.** Czas trzymania to 3 s, więc 32 wątki kończą się przy około 11 listingach/s (16 wątków: 5).
- **Krótszy limit klienta.** Tylko przesuwa próg.
- **Wniosek.** Trzeba ograniczyć albo liczbę równoczesnych wywołań wyszukiwarki, albo czas, przez który seria błędów
  trzyma wątki.

**Ograniczenia mechanizmów przed API**

- Kolejka Varnisha (D1, wariant b) i `inFlightReq` Traefika liczą połączenia klientów, nie wykonania PHP.
  - Klient, który się rozłącza, zwalnia miejsce, a PHP liczy dalej (eksp. 6 i 7).
  - Panel rozłącza się z założenia (`abort()`).
- Niezmiennik dla kolejki Varnisha to `V × (S + C) + T_r × I ≤ N − Z`, gdzie Z to zapas.
  - Przy N = 32 i Z = 4 zostawia S ≤ 21, bo każdy listing woła też oferty przez backend `api` (przy N = 16: S ≤ 5).
  - Wartości maleją z każdą repliką Varnisha i nie rosną z replikami API.
  - `first_byte_timeout` musiałby wynosić co najmniej `max_wait_time` + połączenie + T, inaczej Varnish zwalnia miejsce,
    zanim PHP skończy.

**Mechanizmy w API**

- Miejsca liczą wykonania w PHP, więc przerwanie po stronie klienta ich nie omija.
- Niezmiennik wątków przy awarii wyszukiwarki: `S + A + F + λ × t_odmowy ≤ N − Z`.
  - S to miejsca wyszukiwania, A miejsca panelu (R4).
  - F to istniejące miejsca awaryjnej listy produktów panelu (`PostgresFallbackSlots`, dwa dla całego API, więc w podzie
    najwyżej dwa). Przy awarii wyszukiwarki lista panelu przechodzi do bazy, a strona i licznik mają po 3 s
    `statement_timeout`, więc F trzyma wątek do około 6 s.
  - t_odmowy to czas odrzucenia listingu bez miejsca (około 20–50 ms, E3).
  - Z to zapas dla koszyka, kasy, `/health` i zagnieżdżonej płatności demo (dwa wątki na jedno rozpoczęcie płatności).
  - Przy N = 32, S = 16, A = 2, F = 2 i 40 listingach/s (λ × t_odmowy ≈ 1,4) zostaje około 10 wątków dla Z: niezmiennik
    jest spełniony, a koszyk i kasa mają zarezerwowane co najmniej tyle wątków, ile przy S = 8 na N = 16 (około 3). Największe S,
    które zostawia Z = 4, to 22; przyjęte jest 16, żeby zostawić zapas. E10 sprawdził ten przypadek dla N = 16 i S = 8
    (prototyp z 12 miejscami zawieszonymi naraz: koszyk maks. 77 ms, zamówienia maks. 102 ms przez całą pauzę przy 40/s); dla
    N = 32 i S = 16 przebiegu nie powtórzono.
- Czekanie na miejsce psuje niezmiennik: czekający trzymają wątki (λ × T), a nadmiar ponad N stoi w kolejce FrankenPHP
  razem z koszykiem. E10 sprawdził dwie reguły, które miały czekać tylko w zdrowym skoku. Żadna nie odróżnia skoku od
  wyszukiwarki działającej, ale wolnej, i przy 40/s obie łamią W5: reguła M przy zawieszeniu, reguła H przy
  spowolnieniu (D18).
- Bezpiecznik zmniejsza liczbę wątków dopiero po wykryciu, a wykrycie trwa co najmniej limit klienta (3 s). Wątki
  kończą się wcześniej (E2: około 1 s przy 15/s), więc bezpiecznik nie spełnia niezmiennika w fazie wykrycia.
- Licznik w podzie (`flock`) chroni zasób, który jest w podzie (wątki). Z replikami API (PERF-5) liczba wywołań
  wyszukiwarki rośnie z liczbą podów; tę liczbę przelicza PERF-5 razem z pozostałymi limitami.

## Rozwiązanie (wariant rekomendowany)

### R1. Miejsca wykonań wyszukiwania w podzie (D1)

- Każde wywołanie Elasticsearcha z gorących ścieżek wykonuje się w jednym z S miejsc poda:
  - `GET /api/v1/products` (`ElasticsearchProductSearch`): brak miejsca daje `SearchUnavailable`, czyli 503 (R2);
  - lista produktów panelu (`ElasticsearchBackofficeProductSource`, przez `IndexFirstBackofficeProductSource`): brak
    miejsca działa jak błąd wyszukiwarki, czyli przejście na istniejącą ścieżkę awaryjną z jej dwoma miejscami.
    Bez tego zawieszona wyszukiwarka trzyma do 3 s wątek każdego żądania listy panelu, bez limitu liczby.
- Miejsce to blokada `flock(LOCK_EX | LOCK_NB)` na jednym z S plików w katalogu z konfiguracji (domyślnie w katalogu
  tymczasowym poda, w testach osobny). Każde pobranie otwiera plik własnym `fopen`, bo `flock` wyklucza tylko osobne
  otwarcia; zwolnienie w `finally`. Przy błędzie krytycznym (np. `memory_limit`) wątek FrankenPHP żyje dalej, a blokadę
  zwalnia zamknięcie zasobów strumieni na końcu żądania PHP; potwierdza to test w zadaniu. Bez sieci, Redisa i bazy, więc
  trwałe połączenia PDO tego nie dotyczą.
- **Bez czekania (D18).** Gdy wszystkie miejsca są zajęte, żądanie dostaje odmowę od razu. Przyjęte S = 16 (N = 32).
  Najgorszy budżet wątków (S + A + F) zmierzony w E10 mieści koszyk i kasę w W5 i W6.
- **Skutek dla W8 (D18).** Na jednym podzie skok 100 jednoczesnych zimnych listingów daje 35–42 pełne odpowiedzi
  (E8), a reszta dostaje odpowiedź R3.
  - To stan przejściowy, a nie docelowe zachowanie zdrowego sklepu. PERF-3 go dopuszcza, bo izolacja koszyka i kasy ma
    pierwszeństwo, a czekanie w wątkach PHP jej nie zachowuje (E10).
  - W8 bez obniżenia wymagań (100 pełnych odpowiedzi, najwolniejsza do 2 s) jest obowiązkowym kryterium akceptacji
    PERF-5 (`docs/features/performance-program/spec.md`).
  - Sposób spełnienia wybiera PERF-5 pomiarem. Same repliki API nie są założonym rozwiązaniem: każdy pod dzieli ten sam
    Elasticsearch i te same rdzenie serwera.
  - Kandydaci PERF-5: koszt zimnego listingu, liczba wątków i miejsc wobec CPU, HTML renderowany raz, repliki.
- Wartości są w konfiguracji (zmienne środowiska), bo zależą od N i od PERF-5.
- **Czego nie obejmuje:** innych tras i zależności. Zawieszony PostgreSQL trzyma wątki na wszystkich ścieżkach (Ryzyka).
  Rzadkie odczyty stanu indeksu na pulpicie panelu (`ElasticsearchProductIndexStatus`, `ElasticsearchProbe`) zostają bez
  miejsc i liczą się do Z.
- **Interfejs:** dekoratory portów w infrastrukturze `Catalog`, bez zmiany aplikacji i Deptrac.

### R2. API: odpowiedź i zdarzenia (D5)

- `SearchUnavailable` listingu → 503 z `Retry-After: 5` i problemem z polskim `detail` („Lista produktów jest chwilowo
  niedostępna. Spróbuj ponownie za chwilę.”), bez szczegółów technicznych. OpenAPI opisuje nagłówek `Retry-After`
  odpowiedzi 503; kształt odpowiedzi i klienci TS bez zmian.
- Ten 503 nie trafia do Sentry: wyjątki `TryAgainLater` (także 503 miejsc awaryjnych panelu) nie są zgłaszane. W logu
  powstaje zdarzenie `search_unavailable` (`surface` `listing`) z przyczyną: `timeout`, `connection`, `rejected`
  (429 Elasticsearcha), `unavailable` albo `no_slot` (R1). Lista panelu (`surface` `admin_products`) ma też
  `outdated_index` i `error`. Pozostałe 5xx bez zmian (trwały błąd indeksu listingu: 500 i zdarzenie Sentry).
- Zdarzenie `search_unavailable` (listing i lista panelu, która wróciła do bazy z odpowiedzią 200) ma własny kanał logu
  `search_availability`, w `prod` zapisywany zawsze, poza buforem `fingers_crossed`. Framework loguje wyjątek
  `TryAgainLater` na poziomie `info`, więc odmowa nie wyzwala zrzutu bufora z każdym
  odrzuconym żądaniem.

### R2a. Limit czasu Redisa limiterów (D15)

- Połączenie i odczyt Redisa limiterów (`rate_limiter.yaml`): limit 1 s → kandydat 50 ms. Pierwsze dodanie do
  koszyka przez BFF to jedno wywołanie API z limiterem (`apps/store/src/cart/api.ts`), ale kolejne dodania to znowu
  jedno, więc przy 100 ms zawieszony Redis dodałby około 100 ms do każdego, powyżej p95 W5 (E9: 1 s przy dzisiejszym limicie). Przy awarii nadal przepuszcza.
- Za krótki limit wyłączałby limitery przy chwilowo wolnym Redisie bez awarii. Lokalnie najwolniejsze ze 106 tys.
  wywołań przy zdrowym ruchu z `BGSAVE` trwało 8,6 ms (E10), więc 50 ms ma ponad pięciokrotny zapas. K9 mierzy oba
  skutki w sieci klastra: rozkład według operacji i odsetek przepuszczeń bez awarii (wymagane: 0 przy 2 × K1).
  Połączenie na żądanie (#992, PERF-4) zostaje poza epikiem; K9 mierzy stan z `main`.

### R3. Sklep (D4, D7)

- Odczyty stron przez `API_CATALOG_URL` (lista, oferty, drzewo, przekierowanie kategorii, produkt) mają limit czasu
  5 s na żądanie (`AbortSignal.timeout` w kliencie API), bez ponowień. Mapa strony go nie ma: czyta ją robot, mapa jest
  cała albo 503, a jej duże strony nie mieszczą się w budżecie strony.
- Zapisy i odczyty BFF przez `API_INTERNAL_URL` są bez limitu po stronie sklepu.
- Gdy lista jest nieosiągalna (5xx, 429, limit czasu, sieć, odpowiedź 200, której treść nie jest stroną produktów
  z kontraktu OpenAPI w polach, które listing renderuje: liczby strony, produkty ze zdjęciem albo `null`, fasety
  kategorii, opcji, ceny i dostępności) na `/`, w kategorii i w wyszukiwarce, render strony kończy się wyjątkiem (500). Tak
  samo, gdy brakuje oferty albo oferta jest niezgodna z kontraktem dla choć jednego produktu strony (API odpowiada
  jedną ofertą na każdy żądany produkt), gdy drzewo kategorii (menu) albo dane produktu nie wczytują się. Varnish nie
  zapisuje takiej odpowiedzi: serwuje ostatni zapisany obiekt tej strony (grace do 1 h) albo odpowiada 503
  z komunikatem „Sklep jest chwilowo niedostępny” i `Retry-After` (`docs/features/frontend-cache/spec.md`, F4, F6).
  Pusty wynik (lista bez produktów, wyszukiwanie bez trafień) jest poprawnym renderem. Tę odpowiedź nazywa „odpowiedzią
  R3” reszta dokumentu.
- Znacznik dla pomiarów na elemencie listingu, `data-catalog-state="ok"`, oznacza stronę listingu z pełnym renderem.
  Odpowiedź R3 (stary obiekt albo 503) nie jest sukcesem pomiaru (zasada 8 programu PERF).

### R4. Miejsca dla drogich zapytań panelu (D11)

- Lista zamówień i lista klientów z frazą (strona i licznik pierwszej strony), czyli trasy `http_long`, wykonują
  zapytanie w jednym z A miejsc poda, bez czekania, tym samym mechanizmem `flock` co R1 (kandydat A = 2). Fraza to każde
  `q` (numer, e-mail albo fragment); w miejscu biegnie osobno strona i osobno licznik pierwszej strony. A to
  `PANEL_QUERY_SLOTS` (compose i chart, `search.panelQuerySlots`), pliki `panel-<i>.lock` w katalogu miejsc R1.
- Brak miejsca daje 503 z `Retry-After: 5` i problemem po polsku („Lista jest chwilowo przeciążona. Spróbuj ponownie
  za chwilę.”), bez zdarzenia Sentry. Panel pokazuje ten sam komunikat przy każdym 503 list zamówień, klientów
  i produktów, w komunikacie błędu listy (`role="alert"`) z przyciskiem „Spróbuj ponownie”, także po zmianie filtra.
- Miejsce trzyma wykonanie PHP, więc przerwanie żądania przez panel go nie zwalnia przedwcześnie.
- `flock` nie zależy od połączenia PDO, więc trwałe połączenia (PERF-4) go nie dotyczą. `PostgresFallbackSlots`
  przenosi na blokadę transakcyjną PERF-4 we własnym PR; epik ich nie zmienia.
- A ustala pomiar K8 (przebiegi z A = 1, 2 i 4 według D10): najmniejsze A, przy którym K8 przechodzi, a odmowy panelu
  przy mieszance PERF-7 nie przekraczają progu podanego w raporcie.
- Listy bez frazy i pozostałe trasy panelu bez limitu.
- Przy licznikach z D17 R4 ogranicza też odczyt PostgreSQL: najwyżej A naraz po 70–144 MB.

### R6. Osobny Deployment BFF sklepu (D14)

- Drugi Deployment tego samego obrazu sklepu (`store-checkout`), w `prod` dwie repliki (`storeCheckout.replicas`), bez
  zmiany kodu, i ta sama usługa
  w compose, żeby K2 i K5 mierzyły go lokalnie (`load/lib/config.js` dostaje osobny adres dla tras koszyka i kasy).
- Do `store-checkout` idą:
  - `/checkout` (z potwierdzeniem), `/api/cart`, `/api/checkout` (z płatnością) i `/auth`; powłoka koszyka `/cart` nie,
    bo jest stroną Varnisha (`docs/features/frontend-cache/spec.md`, F1): trafienie nie dotyka żadnego sklepu, a po jej
    wygaśnięciu albo purge renderuje ją `store`, więc martwy `store` zatrzymuje `/cart` dopiero po wyczerpaniu grace
    (1 h starej kopii), a BFF koszyka (`/api/cart`) działa dalej;
  - `/_next/static`, bo strony kasy są komponentami klienta bez `assetPrefix`. Bez tego martwy `store` zatrzymałby
    kasę mimo osobnego procesu.
  - Przełączniki wdrożenia są w HTML każdej strony i kasy (każdy z dwóch serwerów czyta je ze swoich zmiennych), więc
    martwy `store` nie dotyka przełączników kasy.
- Trasy `/api/` zachowują middleware `buffering` z dzisiejszego ingressu `store-api`.
- Oba serwery Node mają `KEEP_ALIVE_TIMEOUT` 120 s (chart i compose), więcej niż bezczynność ich klientów (Traefik i k6 90 s,
  Varnish 60 s), bo domyślne 5 s zrywało pojedyncze żądania (także POST koszyka) wysłane w połączenie, które serwer właśnie zamykał.
- Rendery listingów nie zajmują jego pętli zdarzeń ani pamięci, więc przeciążenie albo zabicie `store` przez limit
  pamięci nie zatrzymuje koszyka i kasy. Za to pierwsza wizyta na każdej stronie pobiera paczki JS z `store-checkout`;
  pliki są niezmienne i cache'owane przez przeglądarkę, a ich koszt mierzy K2.
- **Pamięć (E10, profil `prod`).** Requesty odpowiadają zmierzonemu zużyciu, a limity chronią węzeł przed jednym
  procesem.

  | Deployment | zużycie zmierzone (E10, E5) | request przed | request z R6 | limit przed | limit z R6 |
  |---|---|---|---|---|---|
  | `store` (rendery) | 748 MiB w spoczynku po ruchu, szczyt 1015 MiB i OOM przy przeciążeniu | 512 Mi | 768 Mi | 1 Gi | 1 Gi |
  | `store-checkout` (BFF, paczki JS) | 107–109 MiB w spoczynku, szczyt 201–218 MiB przy około 45 zamówieniach/s | – | 256 Mi | – | 512 Mi |
  | razem | spoczynek około 0,85 GiB, szczyt około 1,2 GiB (przed: jeden proces do 1 GiB) | 512 Mi | 1 Gi | 1 Gi | 1,5 Gi |

  - Request `store` rośnie do zmierzonego zużycia w spoczynku. Dzisiejsze 512 Mi jest poniżej niego, więc przy braku
    pamięci węzła kubelet usuwałby najpierw sklep.
  - Request `store-checkout` pokrywa zmierzony szczyt. Limit to jego dwukrotność, bo OOM tego procesu zatrzymuje
    koszyk i kasę.
  - Tabela wyżej to zmierzone wartości z R6; obecny limit `store` to 1,5 Gi (zob. niżej, `NODE_OPTIONS`). Przeciążenie
    renderów i jego pamięć należą do PERF-5 (D16).
  - `store` ma `NODE_OPTIONS=--max-old-space-size=2048` (`store.maxOldSpaceMiB` w chartcie; `store-checkout` bez niego). V8
    wylicza limit starej przestrzeni z limitu pamięci kontenera (536 MB przy 1 Gi) i przy niskim limicie mniej rozszerza
    stertę, więc GC (wątki `node-V8Worker`) zabiera 20–30% CPU renderu; 2048 MB daje zachowanie jak bez limitu. Koszt:
    szczyt pamięci o ok. 110 MB pod obciążeniem (64 równoległe żądania: 540–575 → 656–685 MB). Przy przeciążeniu
    (400 równoległych żądań na jeden pod) sterta rośnie do limitu kontenera, dlatego limit `store` to 1,5 Gi (request 512 Mi):
    szczyt 881–1330 MiB bez zdarzeń `max` i OOM, czyli zapas co najmniej ok. 200 MiB (z limitem 1 Gi i bez flagi szczyt
    783–935 MiB, zapas od ok. 90 MiB).
    Limity nie wchodzą do budżetu węzła (`tests/budget.py` liczy requesty), więc budżet się nie zmienia; 4 repliki po
    +512 Mi to +2 GiB limitów (nadmiar, który kontroluje Grafana: restarty, OOM kill, PSI pamięci).
    `store-checkout` (512 Mi) przy tej wartości dochodziło do limitu, dlatego jej nie dostaje.
  - Budżet węzła mieści zmianę bez zmiany serwera. Test `tests/budget.py` (`make -C infra/k8s check`) liczy requesty
    każdego scenariusza z podem `maxSurge` każdego Deploymentu fali. Przechodzi na kopii renderu `prod` z requestem
    `store` do 2 Gi, a R6 dodaje 512 Mi.
  - PR 3 dopisuje `store-checkout` do profilu `prod` i do tego testu. K2 potwierdza zużycie na k3d.
- **CPU.** `store` ma w `prod` dwie repliki po 500m (renderowanie katalogu, ok. 0,75–0,9 rdzenia na replikę pod ruchem
  mieszanym), `store-checkout` dwie repliki po 200m: oddaje kasę, statyczne paczki i żądania nagłówka
  (`/api/cart/summary` z sesją konta, tylko przeglądarki ze znacznikiem obecności; pomiar ok. 0,4–0,65 rdzenia pod ruchem mieszanym
  powstał, gdy każda strona wołała jeszcze `/api/site` i summary). Na worf.pl jedna replika
  z wagą 200m przy nasyconym węźle przestawała odpowiadać sondzie gotowości na 100 s i wypadała z Service na połowę
  przebiegu (`docs/reports/perf-shop-worf-2026-12-05.md`); pętla zdarzeń jednej repliki nie obsłuży ruchu BFF całego
  sklepu na wolniejszych rdzeniach serwera, a dwie repliki podwajają jej wagę; Elasticsearch ma 1300m, poniżej zużycia, żeby fala wdrożenia mieściła się w budżecie węzła. Requesty CPU są wagami
  przy nasyceniu węzła; test budżetu (każdy Deployment fali z podem `maxSurge` i Job przebudowy indeksu) pilnuje, że
  mieszczą się w 8 vCPU. K2 sprawdza oba procesy pod ruchem.
- **Unieważnienie.** API purguje Varnish (osobny port 8090, `docs/features/frontend-cache/spec.md`); sklep nie ma
  własnego cache stron, więc repliki `store` i `store-checkout` niczego nie rewalidują. Strony `store-checkout` (kasa
  i logowanie) są renderowane przy żądaniu i nie trafiają do cache; powłoka `/cart` jest w Varnishie.
- **Menu na stronach `store-checkout`.** Poziomy 2 i 3 menu przeglądarka czyta z `GET /api/menu`, a ingress kieruje
  `/api/` na `store`. Gdy `store` jest przeciążony albo leży, koszyk i kasa działają, a panel działu pokazuje błąd
  z „Spróbuj ponownie” (linki działów są w HTML). Przyjęte: menu nie jest częścią zakupu.
- **Compose.** Usługa `store-checkout` startuje tylko z profilem `checkout` i tylko przy `STORE_MODE=production`:
  uruchamia `next start` na buildzie `store` (dwa `next dev` albo `next build` na jednym `.next` nadpisywałyby się), bez
  portu na hoście. Compose nie ma routera, więc przeglądarka i E2E używają `store`; skrypty k6 kierują trasy kasy pod
  `CHECKOUT_URL` (`http://store-checkout:3000`) według tej samej listy ścieżek co ingress.
- **Pliki statyczne przy wdrożeniu.**
  - Nazwy paczek `/_next/static` zawierają skrót treści, a każdy pod ma tylko paczki swojej budowy.
  - Dziś, przy jednym Deploymencie (`maxSurge: 1`), stary i nowy pod są przez chwilę w tej samej usłudze. Strona
    z jednego może wtedy prosić o paczkę, której drugi nie ma (404); przeładowanie strony to naprawia.
  - Z R6 HTML katalogu idzie z `store`, a paczki z `store-checkout`, więc niezgodność trwa też tyle, ile różnica między
    końcami obu wdrożeń. Oba Deploymenty są w tej samej fali Argo CD i wdrażają się równolegle.
  - Kierowanie `/_next/static` do obu Deploymentów nie pomaga: martwy `store` traci gotowość dopiero po około 100 s,
    a część paczek kasy szłaby do niego.
  - Etap demo dopuszcza krótką degradację przy wdrożeniu, więc epik nie dodaje wersjonowania paczek. Okno mierzy K10;
    dłuższe od dopuszczonego wraca do właściciela przed scaleniem PR 3.

### R5. Obserwowalność (D5)

- Jedno zdarzenie w logu (JSON, stała nazwa, przyczyna, ścieżka bez zapytania) na przypadek, w istniejących logach
  w Loki:
  - `search_unavailable` (R2) z przyczyną, także `no_slot`;
  - odmowa miejsca panelu: `panel_query_refused` z listą (`orders`, `customers`) i przyczyną `no_slot`, we własnym
    kanale `panel_availability`, w `prod` zapisywanym zawsze, poza buforem `fingers_crossed`;
  - w sklepie, przed wyjątkiem renderu, `catalog_degraded` z rodzajem `unavailable` (lista nieosiągalna) albo `read_failed` (lista bez ofert),
    przyczyną (`timeout`, `network`, `body`, `status_<kod>`) i ścieżką endpointu API (`endpoint`).
- Zapytania LogQL w runbooku, w części „Eksploatacja”.
- Alert `CatalogDegraded` (warning, zdarzenia powyżej progu przez 5 min) jest poza tym epikiem (#1034): synchronizacja
  reguł przyjmuje tylko PromQL, a licznik zdarzeń z logów w Alloy da się sprawdzić dopiero na serwerze.

### Odrzucone po pomiarach i przeglądzie

- **Bezpiecznik wyszukiwarki (dawne R1, D1 a).**
  - Wykrywa dopiero po przekroczeniach limitu (≥ 3 s), a wątki kończą się po około 1 s (E2), więc w fazie wykrycia
    koszyk czeka tak jak bez ochrony (E6).
  - Razem z miejscami tylko skraca czas odpowiedzi 503 listingu w czasie awarii (z 3 s do milisekund), czego
    W1–W12 nie wymagają, i dodaje stan w Redisie.
- **Miejsca w Redisie.** Zawieszony Redis zatrzymuje listingi i koszyk na sekundy (E9).
- **Miejsca w PostgreSQL** (wzór `PostgresFallbackSlots`). Działają (E9), ale dodają do każdego listingu transakcję
  w bazie wspólnej z koszykiem i chronią zasób globalny, gdy chroniony jest zasób poda.
- **`max_wait_time` FrankenPHP.** Odrzuca też koszyk i kasę (eksp. 4); żaden zmierzony przypadek go nie wymaga po R1.

- **Kopia zapasowa w Varnishu i miękki purge (dawne R2, R3; D2, D3).**
  - Zatrzymany Elasticsearch daje 503 w 20 ms (E3), więc kopia nie chroni wątków.
  - W W1–W12 kopia liczy się jako niepowodzenie.
  - Odpowiedź R3 obsługuje użytkownika.
  - Koszt: `abandon` i `restart` w VCL, nagłówek `X-Allow-Stale`, zmiana kontraktu unieważnienia, cel awarii.
- **Kolejka w Varnishu i `inFlightReq` dla listingów (dawne R1, R6, dawne D1).**
  - Chronią przed przeciążeniem, które po PERF-2B kończy się szybkim odrzuceniem (E1).
  - Przy zawieszonej wyszukiwarce wymagają S ≤ 5 i `first_byte_timeout` dłuższego niż suma czekania
    i wykonania.
  - Nie liczą wykonań PHP po rozłączeniu.
  - Używają eksperymentalnych parametrów Varnisha.
- **`inFlightReq` na `/api/v1/admin`.**
  - Panel przerywa żądania (`abort()`), więc limit połączeń nie ogranicza wątków PHP.
  - Wspólne 4 miejsca odrzucałyby zwykłe zapisy innych operatorów (formularz produktu wysyła około 5 żądań naraz).

## Decyzje

| ID | Decyzja | Stan | Rekomendacja | Alternatywa |
|---|---|---|---|---|
| D1 | ochrona wątków przed wyszukiwarką | przyjęta 2026-11-30 po E6–E9 | miejsca wykonań w podzie na `flock` dla listingów i listy produktów panelu (R1): izolacja zmierzona przez całą pauzę, koszt 2 µs, bez zależności. Czekanie na miejsce: D18 | (a) bezpiecznik w Redisie: nie izoluje w fazie wykrycia (E6); (a + R1): bez zysku dla kryteriów, dodaje Redis; miejsca w Redisie: awaria Redisa zatrzymuje sklep (E9); miejsca w PostgreSQL: transakcja na listing w bazie koszyka; (b) kolejka w Varnishu: S ≤ 5, nie liczy pracy po rozłączeniu |
| D2 | kopia zapasowa listingu | przyjęta 2026-11-30 | bez kopii: odpowiedź R3 | kopia 1 h tylko dla listingu (`X-Allow-Stale`) |
| D3 | purge | przyjęta 2026-11-30 | wyłącznie twardy, jak dziś | miękki dla nazw i układu drzewa (sens tylko z kopią) |
| D4 | render katalogu bez listy | przyjęta | wyjątek (500): Varnish podaje stary obiekt albo 503, bez zapisu | 200 z komunikatem |
| D5 | obserwowalność | przyjęta | zdarzenia w logu, zapytania, alert; 503 wyszukiwarki bez Sentry | każde 503 do Sentry |
| D6 | weryfikacja | przyjęta | lokalny profil `server` z obrazem produkcyjnym sklepu; bez pomiaru akceptacyjnego na worf.pl | – |
| D7 | limit czasu w sklepie | przyjęta | tylko odczyty katalogu | także zapisy |
| D8 | start | przyjęta, spełniona | PERF-1 na `main` | – |
| D10 | kryterium panelu (K8) | przyjęta 2026-11-30 | K8 z D7 PERF-7 bez zmian, mierzone z R4. Jeśli z R4 nadal niespełnione, raport rozdziela udział wątków, CPU i dysku (przebiegi z 2 i 8 wątkami), a właściciel wybiera między D13 i zmianą kryterium | K8 = W1, W5 i W6 w normie: dziś spełnione bez zmian (E4), więc kryterium niczego nie sprawdza |
| D11 | ochrona przed drogimi zapytaniami panelu | przyjęta 2026-11-30 (liczba miejsc z pomiaru) | miejsca w podzie na `flock` jak R1, A z pomiaru K8 (R4): ten sam mechanizm, bez zależności od trwałych połączeń PDO | blokady transakcyjne PostgreSQL dla całego API: niezależne od liczby podów, ale wymagają transakcji wokół zapytania `http_long` i drugiego mechanizmu obok R1; osobny deployment API dla panelu (PERF-5): więcej infrastruktury |
| D12 | P3 PERF-7 (plany całej macierzy na `server`) | przyjęta 2026-11-30 | poza PERF-3, jako dokończenie PERF-7: to koszt wszystkich klas, nie odporność | w PERF-3 |
| D13 | koszt licznika listy zamówień z frazą | przyjęta 2026-11-30 | w PERF-3: `EXPLAIN (ANALYZE, BUFFERS)` licznika i strony na `server` przed implementacją R4. Jeśli tańszy wariant licznika istnieje bez zmiany tego, co widzi operator, wchodzi do epiku. Zmiana wyglądu (np. „ponad N” zamiast liczby) wraca do właściciela | całość poza epikiem: koszt odczytu wspólnego z koszykiem zostaje bez właściciela |
| D14 | izolacja BFF sklepu od renderów | przyjęta 2026-11-30 po E5 | osobny Deployment tego samego obrazu dla koszyka, kasy, logowania i paczek JS (R6), także w compose, w PERF-3, budżet pamięci z R6 | `inFlightReq` na trasach renderów sklepu: chroni pamięć `store`, ale limit połączeń nie odróżnia kupującego od ruchu listingów; przeniesienie do PERF-5 (cykl zależności) |
| D15 | zawieszony Redis limiterów | przyjęta 2026-11-30 | limit połączenia i odczytu 50 ms zamiast 1 s (R2a), w PERF-3, wartość potwierdzona w K9 | bez zmiany: przy awarii Redisa koszyk p95 około 1 s, poza W5; limitery bez Redisa (pamięć procesu): tryb klasyczny jej nie ma |
| D16 | przepustowość renderów sklepu (W12, część K2) | przyjęta 2026-11-30 | w PERF-3 tylko część K2 o koszyku i zamówieniach (z R6); pełne odpowiedzi ≥ 80% i 0 restartów `store` przy 2 × K1 w PERF-5 (repliki, HTML raz) | w PERF-3 ograniczenie współbieżności renderów: nowy mechanizm, który PERF-5 i tak zastąpi |
| D17 | licznik listy zamówień z frazą | przyjęta 2026-11-30 | bez zmiany licznika w PERF-3: ogranicza go R4 (A naraz), a zmiana tego, co widzi operator, idzie do backlogu jako osobne zgłoszenie | licznik z limitem 1000 („ponad 1000”) albo bez licznika dla fraz: 5–10 razy mniej odczytu, zmiana panelu i specyfikacji `admin-queries` |
| D18 | czekanie na miejsce a W8 | przyjęta 2026-11-30 po E10 | bez czekania, odmowa od razu (R1). Odrzucanie listingów w zdrowym skoku to stan przejściowy: W8 bez obniżenia wymagań jest obowiązkowym kryterium PERF-5, bez założenia, że wystarczą repliki API. Izolacja koszyka i kasy zmierzona w każdej awarii: zawieszenie i spowolnienie przy 15 i 40/s, najgorszy budżet wątków | czekanie po niedawnym szybkim sukcesie (H): W8 199 z 200, ale przy spowolnionej wyszukiwarce i 40/s koszyk p95 186 ms przez całą degradację, a w pierwszej sekundzie zawieszenia do 0,7 s; czekanie przy obrocie miejsc (M): łamie W5 przy zawieszeniu i 40/s |

## Eksperyment E5 (D14)

Wynik w raporcie eksperymentów. Lokalny profil `server`, sklep `STORE_MODE=production`, `load/saturate.js`
i `load/steady.js` z zamówieniami i rozpoczęciem płatności, `CLIENT_IP_HEADER` sklepu ustawione jak w chartcie.
Przepustowość około 169 iteracji/s, wąskie gardło: jeden proces sklepu. Powtórzenia 2 × K1: 4 przebiegi (dwa z
nieważną kasą przez limiter sklepu, dwa z zabitym procesem).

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
| K2 | tempo 2 × K1 przez 5 min z koszykiem, zamówieniami i rozpoczęciem płatności (`steady.js`). Wymagane: koszyk i zamówienia w W5 i W6, 0 restartów i 0 utraty gotowości `store-checkout` i API, powrót do normy w 60 s. Pełne odpowiedzi i restarty `store` raport podaje, a wymaga ich (≥ 80% K1, 0 restartów) PERF-5 (D16) |
| K3 | W8 przed zmianą i po niej, w raporcie: pełne odpowiedzi, odmowy z odpowiedzią R3 i najwolniejsza odpowiedź. Według D18 bez wymogu pełnych odpowiedzi w PERF-3 (wymaga ich PERF-5). Wymagane: 0 odpowiedzi 5xx innych niż 503 miejsc, koszyk i zamówienia w W5 i W6 w czasie skoku |
| K4 | zatrzymany Elasticsearch przez 5 min ruchu. Wymagane: 0 odpowiedzi 500 do klienta (Varnish podaje stary obiekt albo 503), listingi z odpowiedzią R3, zamówienia w W6; po starcie Elasticsearcha powrót w 60 s |
| K5 | zawieszony Elasticsearch (`docker pause`, 60 s) przy 15 listingach/s przez sklep (poniżej nasycenia sklepu z E5, żeby mierzyć wyszukiwarkę, a nie rendery), z koszykiem, zamówieniami i rozpoczęciem płatności (`steady.js` przez `store-checkout`) i z równoległym `load/panel.sh p4`. Wymagane przez całą pauzę, od pierwszej sekundy, bez wyjątku: koszyk i zamówienia w W5 i W6, 0 odpowiedzi 5xx i 0 niewysłanych iteracji kasy, liczba złożonych zamówień nie mniejsza niż 95% przebiegu bez pauzy; listingi 503 albo odpowiedź R3 najpóźniej po 3 s; po wznowieniu listingi pełne w 10 s. Raport podaje rozkład w 5-sekundowych przedziałach i maksimum, nie tylko percentyle przebiegu, oraz najwięcej zajętych wątków. Przed zmianą: koszyk do 20 s (E2), zamówienia do 17,6 s (E7) |
| K6 | raport w `docs/reports/` z wartościami (S, A, limit Redisa limiterów, limit czasu sklepu, zasoby `store-checkout`) i regułą każdej, pomiarem przed i po, komendami do powtórzenia |
| K7 | wejście bezpośrednie: K5 powtórzone z ruchem listingów bezpośrednio na API przy 15 i 40 listingach/s (40/s to najwyższe tempo bez błędów z E1), w każdym także z klientami, którzy rozłączają się po 1 s. Wymagane te same warunki co w K5 dla koszyka i zamówień |
| K8 | P4 przeciążeniowe PERF-7 (`load/panel.sh p4`) według D10; wyjście: raport `admin-queries-final-2026-11-29.md`, §6, i E4; raport podaje odczyt PostgreSQL na przebieg według zapytań |
| K9 | zawieszony Redis (`docker pause`, 45 s) przy 15 listingach/s i ruchu kasy: koszyk i zamówienia w W5 i W6 przez całą pauzę, rozkład według operacji; odsetek przepuszczeń limiterów bez awarii przy 2 × K1 (D15) |
| K10 | wdrożenie nowej budowy sklepu przy ruchu, na k3d z obrazami produkcyjnymi i chartem `prod`, osobno przed R6 (jeden Deployment) i z R6, po trzy przebiegi. Dwie budowy różnią się treścią paczek JS, więc mają inne nazwy plików `/_next/static`; `helm upgrade` chartu z nowym obrazem zmienia `store` (i `store-checkout`) w jednym wydaniu, tak jak na k3d robią `load.sh` i `smoke.sh`; na serwerze Argo CD wdraża oba Deploymenty w tej samej fali. Przez cały czas, co 0,5 s, przez Traefika: strona katalogu i strona kasy, a dla każdej z nich wszystkie paczki z jej HTML; równolegle koszyk i zamówienia (`steady.js` przez `store-checkout`). Mierzone: okno niezgodności, czyli czas od pierwszej do ostatniej świeżo pobranej strony, której paczka daje 404; liczba takich stron; odpowiedzi 5xx koszyka i kasy. Wymagane: najdłuższe okno z R6 nie dłuższe niż najdłuższe przed R6 powiększone o 30 s; 0 stron z 404 od 10 s po zakończeniu `helm upgrade --wait`; 0 odpowiedzi 5xx i 0 niewysłanych iteracji koszyka i kasy. Stara karta przeglądarki z paczkami poprzedniej budowy jest poza kryterium: po wdrożeniu daje 404 tak samo jak dziś |

**Testy w zadaniach**

- Miejsca (R1, R4; testy integracyjne na prawdziwym systemie plików):
  - odmowa bez czekania, gdy S miejsc jest zajętych, i bez wołania Elasticsearcha;
  - pobranie miejsca zwolnionego przez poprzednie żądanie;
  - dwa równoległe żądania przy S = 1 przez FrankenPHP: drugie dostaje odmowę (osobne otwarcia pliku);
  - zwolnienie po wyjątku wyszukiwarki i po błędzie krytycznym w FrankenPHP: żądanie z miejscem przekracza
    `memory_limit`, następne pobiera to miejsce;
  - lista produktów panelu bez miejsca przechodzi na ścieżkę awaryjną bez wołania Elasticsearcha.
- API: 503 z `Retry-After`, zdarzenie z przyczyną, brak zdarzenia Sentry.
- Limitery: DSN z limitem z D15 (test konfiguracji kontenera).
- Miejsca panelu: odmowa przy zajętych miejscach, zwolnienie po błędzie i po przekroczeniu `statement_timeout`.
- Sklep:
  - wyjątek renderu dla 5xx, 429, limitu czasu i sieci oraz dla braku oferty produktu strony;
  - znacznik `ok` na stronie z pełnym renderem;
  - limit czasu tylko dla `API_CATALOG_URL`.
- Panel: komunikat przeciążenia w `aria-live` i ponowienie.
- Chart: reguły Traefika `store-checkout` (render i test szablonu).

## Ryzyka

- **W8 na jednym podzie.** Bez czekania skok 100 jednoczesnych zimnych listingów daje około 60% odmów (odpowiedź R3).
  To stan przejściowy do spełnienia W8 w PERF-5 (D18).
- **`store-checkout` serwuje paczki JS wszystkich stron.** Koszt dla jego pętli zdarzeń mierzy K2.
- **Miejsca są w podzie.** Z replikami API liczba równoczesnych wywołań wyszukiwarki rośnie z podami; PERF-5 przelicza
  S i A.
- **Wartości lokalne nie mają potwierdzenia pomiarem akceptacyjnym na serwerze.** CPU serwera jest około 3 razy wolniejsze, a sterta
  Elasticsearcha 1 GiB obniża próg bezpiecznika pamięci z E1.
- **Zawieszony PostgreSQL trzyma wątki do `statement_timeout` także na ścieżce koszyka.** Epik tego nie izoluje, bo baza
  jest wspólna dla wszystkich ścieżek.
- **Budżet pamięci sklepu.** Requesty sklepu rosną z 512 Mi do 1 Gi, a limity z 1 Gi do 1,5 Gi (R6). Rzeczywiste użycie
  rośnie o drugi proces Node, około 0,1–0,2 GiB, a test budżetu węzła ma zapas. `store` nadal pada przy przeciążeniu
  renderów (D16, PERF-5).
- **Niezgodne paczki JS przy wdrożeniu.** Okno niezgodności między Deploymentami mierzy K10; dłuższe okno wraca do
  właściciela.

## Dokumentacja razem z kodem

- komentarze `Caddyfile`;
- `docs/features/admin-queries/spec.md` (miejsca panelu);
- `apps/store/CLAUDE.md` i `infra/k8s/CLAUDE.md`, jeśli zasada o jednym procesie sklepu w nich jest;
- runbook `infra/k8s/README.md` (zapytania);
- backlog programu wydajności (zgłoszenie #781).
