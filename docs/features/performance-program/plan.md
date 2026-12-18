# Program wydajności – plan

Program odpowiada na audyt [`docs/reports/performance-audit-2026-11-25.md`](../../reports/performance-audit-2026-11-25.md).
Prowadzi go jedna sesja odpowiedzialna za wydajność całego systemu, z jednym backlogiem problemów i jednym wspólnym
scenariuszem obciążenia. Plan jest dokumentem roboczym: po spełnieniu wymagań usuń go, a wymagania zostają
w `docs/vision.md` i specyfikacjach funkcji.

## Zasady (decyzje właściciela)

1. Wydajność i skala (10 mln produktów, 1 mln klientów, 5 mln zamówień) są wymaganiem projektu od początku.
2. Najpierw pomiar, potem poprawka. Poprawka ma wynik przed i po z tego samego scenariusza.
3. Pełne wymagania W1–W20 weryfikuje się lokalnie na komputerze deweloperskim (Apple M4 Max), na stosie `perf-server`
   z pełnym profilem `server`. Czasy są wynikiem tylko z przebiegu bez obciążenia hosta innymi stosami (sprawdzenie
   `docker ps`, okno uzgodnione z sesjami); przebieg spod obciążenia jest porównawczy. worf.pl: zasada 7.
4. Funkcji nie ograniczamy po to, żeby poprawić wynik pomiaru. Odpowiedź zdegradowana, odrzucona albo błędna nie jest
   sukcesem.
5. Rzeczywista optymalizacja architektury i zapytań ma pierwszeństwo; natywne mechanizmy technologii są pożądane,
   kolejne warstwy cache na nieoptymalnym zapytaniu nie.
6. Do pomiaru i diagnozy używamy natywnych mechanizmów istniejącego stosu (k6, Prometheus, Grafana, Loki, Alloy,
   Sentry, `pg_stat_statements`, Elasticsearch, RabbitMQ, Symfony Profiler, SPX, profilery Node.js). Własny scheduler,
   generator ruchu, sampler albo narzędzie dla jednego raportu nie powstaje.
7. worf.pl jest środowiskiem demonstracyjnym z budżetem najwyżej 150 zł brutto miesięcznie (dziś 8 współdzielonych
   vCPU, 22,9 GiB, 193 GB). Jego CPU nie wystarcza do pełnych wymagań
   (`docs/reports/perf-cpu-benchmark-2026-12-05.md`), więc nie weryfikuje się na nim W1–W20. Optymalizacje i testy PERF
   są wstrzymane; stos i architektura zostają bez zmian.
8. Wymagań nie obniżamy bez uzasadnienia pomiarem i zgody właściciela.
9. Wdrożenie i każde okno pomiarowe na worf.pl wymagają zgody właściciela w rozmowie; jedna zgoda na okno (host,
   czas, profile obciążenia) obejmuje wiele przebiegów w tym oknie. W oknie nocnym (23:00–10:00) sesja wdraża i otwiera
   okno pomiarowe sama (`docs/features/night-mode/spec.md`). Wdrożenie nie pociąga przebudowy indeksu, jeśli
   zmiana jej nie wymaga. Konta testowe panelu (logowanie pomiarów i profilowania) sesja włącza na początku okna
   (`test-accounts ON=1`) i wyłącza na końcu (`ON=0`), także po przerwanym albo nieudanym pomiarze; zgoda na okno to
   obejmuje (`docs/features/admin-totp/spec.md`, „Konta testowe”).
10. Celem jest wydajny i poprawnie działający sklep, nie platforma pomiarowa ani realizacja planu.

## Stan

Program jest wstrzymany do zmiany VPS-a (decyzja właściciela, 2026-12-06), poza częścią dotyczącą Elasticsearcha,
którą właściciel wznowił 2026-12-12: indeks produktów projektuje się i stroi raz dla wszystkich znanych epików według
kontraktu `docs/features/es-index/spec.md`, w kolejności ES-INDEX (#1388), #1213, #1363, #773, #781. Pomiary tej
części biegną lokalnie na limitach Elasticsearcha z chartu (sterta 1 GB, limit pamięci 2 GiB), istniejącymi
narzędziami (`load/`, `SearchFacetsPerformanceTest` z `SEARCH_PERF=1`, slowlog i Profile API); wstępny baseline
powstaje w ES-INDEX, a końcowe strojenie ustawień indeksu i konfiguracji ES, baseline wymagań lokalnie na M4 Max
(zasada 3) oraz przebieg kontrolny na nowym serwerze w #781. Pozycje backlogu B1, B18 i B22 należą do tej części.

Poza częścią Elasticsearcha: do zmiany VPS-a bez testów wydajnościowych, optymalizacji i wdrożeń z powodu PERF. Po
zmianie VPS-a: pełna weryfikacja W13 (dane profilu `server` muszą zgadzać się
z profilem; dziś zamówień jest 5 mln, a profil oczekuje 10 mln, więc wymaga to zgody na `generate`) i W14 (`soak`
z `ADMIN_REFRESH_TOKEN`, żeby przebieg miał zapisy i sondę świeżości). Ostatni przebieg `soak` na worf.pl:
`docs/reports/perf-soak-worf-2026-12-05.md` (W14 niespełnione: próg k6 padł na starcie, tempo wynosiło 0,126 wymaganego,
bez zapisów). Metryki Varnisha z #1192 działają dopiero po wdrożeniu poprawki #1224; ich weryfikacja jest w #1194.

## Proces

1. Wspólny przebieg na lokalnym stosie `perf-server` (`load/`, profil obciążenia z „Scenariusz”; zasada 3).
2. Obserwacja wszystkich komponentów naraz w Grafanie z tagiem przebiegu (`testid`), plus `pg_stat_statements`
   przebiegu, slowlog Elasticsearcha w Loki i trace'y Sentry wolnych żądań.
3. Problemy i wąskie gardła trafiają do backlogu z dowodem i wpływem.
4. Przyczynę niepewną potwierdza profilowanie wybranej ścieżki (Symfony Profiler i SPX w `api-profiler`, profile
   CPU i sterty Node.js) albo eksperyment, który zmienia jeden czynnik. Ciężkie profilery nie działają w przebiegu,
   którego czasy są wynikiem.
5. Poprawki: kilka niezależnych problemów o potwierdzonych przyczynach może wejść w jedną iterację, jeśli wynik
   każdej da się ocenić (osobna metryka albo ścieżka) i regresję da się przypisać.
6. Ten sam przebieg po zmianie; backlog dostaje wynik.
7. Powtarzamy do spełnienia wszystkich wymagań. Ostatnia iteracja to pełny zestaw W1–W20: trzy przebiegi każdego
   profilu na jednej rewizji, wynik w `docs/vision.md` i specyfikacjach.

Raport przebiegu (`docs/reports/`) zawiera: rewizję i wersję indeksu, profil obciążenia, podsumowanie k6, zakres czasu
w Grafanie, top `pg_stat_statements`, wynik kontroli poprawności i wnioski dla backlogu. Bez skryptów w katalogu raportu.

## Scenariusz

Jeden skrypt k6 (`load/shop.js`), natywne executory `constant-arrival-rate` i `ramping-arrival-rate`, równoległe
scenariusze z tagiem `scenario`. Udział ruchu i tempa wynikają z wymagań:

| Scenariusz | Ruch |
|---|---|
| `browse` | W10: listing 60% (z mieszanki W1), strona produktu 30%, koszyk 10%; strony sklepu; który produkt, kategoria, strona, fraza, filtry i sortowanie: model ruchu `TRAFFIC` (`realistic` z rozkładem Zipfa i robotami albo `uniform`) na puli z `load/pool.js` (z fasetami listingów) i ziarnie `LOAD_SEED` (`load/README.md`, „Model ruchu”) |
| `api_listing` | zimne listingi API z mieszanki (W1, W9) |
| `checkout` | zamówienia gości (W6, W11) |
| `writes` | zmiany cen i przyjęcia stanu przez API panelu (W11, W16) |
| `panel` | mieszanka panelu (W7) |
| `freshness` | sondy świeżości (W16): zapis, potem odczyt wariantu do zobaczenia zmiany |

| Profil | Co mierzy |
|---|---|
| `nominal` | W1–W7, W15, W16 przy połowie wymaganej przepustowości każdej ścieżki |
| `capacity` | W9–W11: tempo rośnie schodkami do progu W1–W7, potem 30 min przy najwyższym utrzymanym |
| `overload` | W12: 2 × zmierzona przepustowość przez 5 min, potem powrót |
| `spike` | W8: 100 jednoczesnych zimnych listingów przy tle `nominal` |
| `soak` | W14: 2 h przy 70% przepustowości z zapisami |

Dowodem utrzymania tempa jest `dropped_iterations == 0`; progi W1–W7 są `thresholds` k6 według tagów. Poprawność
(W13) sprawdza po przebiegu etap `shop` celu `measure`: `demo-data:verify --scoped` (zamówienia i stany tylko z danych,
które zmienił przebieg, na podstawie zapisu pełnej weryfikacji stanu początkowego; bez zapisu odmawia; zmiany znajduje po
czasach wierszy bez indeksów, więc czyta sekwencyjnie ok. 10 GB tabel na profilu `server`) i
`app:messaging:check` (`failed`). Pełną weryfikację (`MEASURE_STAGES=w13`) robi się przed pierwszym przebiegiem okna
pomiarowego i po jego końcu; zgodności indeksu wyszukiwarki z bazą ani podwójnych płatności (dwie udane płatności
jednego zamówienia) nie sprawdza żadne polecenie. Spójny stan danych dla porównań daje snapshot
PostgreSQL i Elasticsearcha, używany tylko wtedy, gdy porównanie go wymaga; przebieg nie wymaga przywracania danych.
Zapisy podnoszą cenę o 1 gr (nigdy poniżej ceny z początku, więc najniższa cena z 30 dni się nie zmienia) i przyjmują
stan, bez wariantów z rezerwacją.

Ustalenia z generatora zapisów #1025 (`perf-writes-z2-2026-12-01.md`), którego nie naprawiamy: przy 50/s wypuścił
39,8/s (opóźnienie wysyłki p50 25 s) przez własny harmonogram i synchroniczne odczyty w jednej pętli VU, a wyniku nie
dało się rozstrzygnąć bez danych. Scenariusz więc: tempo trzyma executor (`dropped_iterations`), zapisy mają własne
tagi czasu odpowiedzi i powodu odrzucenia, sonda świeżości zapisuje stan z chwili porażki, a wątki API, połączenia
i blokady Postgresa oraz kolejki RabbitMQ są w Grafanie z tego samego zakresu czasu.

## Rodzaje cache i zasady ich użycia

| Rodzaj | Przykłady w projekcie | Zasada |
|---|---|---|
| cache systemu operacyjnego (pliki) | indeks Elasticsearcha, tabele i indeksy Postgresa w pamięci | zawsze pożądany; usługi mają mieć pamięć na gorące dane. Pomiar „zimny” nie oznacza pustego cache plików: mierzymy stan ustalony po rozgrzaniu danych |
| natywne mechanizmy silnika | request cache i query cache Elasticsearcha, `shared_buffers`, opcache, cache HTML w Varnishu | pożądane, gdy silnik sam unieważnia wynik przy zmianie danych; konfigurujemy je świadomie i mierzymy trafienia |
| materializowany model odczytu | `ordering_sales_hour`, `ordering_customer`; ewentualnie liczniki facetów | dopuszczalny, gdy jest utrzymywany przy zapisie, ma zdefiniowaną świeżość i test zgodności z wynikiem liczonym na żywo; to decyzja architektoniczna z pomiarem, nie domyślne lekarstwo |
| cache HTTP | Varnish przed API, Cloudflare dla obrazów | dla odpowiedzi niezależnych od użytkownika; chroni przed powtórzeniami, nie zastępuje szybkiej ścieżki zimnej |
| cache aplikacyjny z TTL | pule Symfony Cache | tylko dla danych rzadko zmiennych i tanich w unieważnieniu; nie jako osłona wolnego zapytania |

Zasada wspólna: wymagania zimnej ścieżki (W1, W3, W8, W9) mierzymy z wyłączonym cache HTTP i aplikacyjnym dla
mierzonych adresów i z opróżnionym request cache Elasticsearcha. Natywny cache silnika i model odczytu mogą być
częścią rozwiązania, jeśli wynik jest poprawny także tuż po zmianie danych, a pierwsze zapytanie po unieważnieniu
mieści się w wymaganiu. Warstwa cache dodana po to, żeby ukryć zapytanie niespełniające wymagania, nie jest
rozwiązaniem.

## Wymagania W1–W20

Wartości są celem programu. Zmiana wartości wymaga pomiaru, uzasadnienia i zgody właściciela.

### Metodologia

- **Środowisko obowiązujące:** lokalny stos `perf-server` na M4 Max, profil `server`, host bez innych stosów w czasie
  przebiegu (zasada 3). Przebiegi na obciążonym hoście służą do porównań przed i po w epikach oraz do eksperymentów.
  Pomiary na worf.pl opisują środowisko demo, nie wymagania.
- **Wersja indeksu:** pomiar, który czyta wyszukiwarkę, biegnie na wspólnym indeksie w wersji kodu mierzonej rewizji:
  `catalog:search-index:setup` nie zgłasza indeksu nieaktualnego, a `_meta.definition_hash` i `_meta.document_version`
  indeksu aliasu `products` są równe wartościom kodu (`ProductIndexDefinition`). Inaczej najpierw przebudowa
  (`catalog:reindex --async`), a przebieg na starym indeksie nie jest wynikiem. Raport podaje nazwę indeksu, skrót i wersję.
- **Co liczymy:** wyłącznie pełne odpowiedzi 2xx zgodne z kontraktem (listing z kompletem facetów i liczbą wyników).
  Odpowiedź zdegradowana, odrzucona, przerwana albo 5xx to niepowodzenie. Żądanie, którego generator nie zdążył
  wysłać w zadanym tempie, też.
- **Czas:** po stronie serwera, od przyjęcia żądania do ostatniego bajtu, bez sieci klienta (generator w sieci
  klastra albo czas z logu serwera brzegowego). Dla stron sklepu mierzymy HTML strony, osobno czas samego API.
- **Czasy odpowiedzi (W1–W7) mierzymy w modelu otwartym:** żądania przychodzą w stałym tempie, niezależnie od tego,
  czy poprzednie się skończyły. Tempo pomiaru czasów to obciążenie nominalne: połowa przepustowości wymaganej dla
  danej ścieżki (np. W1 przy 15 zimnych listingach na sekundę, W6 przy 10 zamówieniach na sekundę).
- **Przepustowość (W9–W11)** to najwyższe stałe tempo modelu otwartego utrzymane przez 30 minut, przy którym czasy
  mieszczą się w W1–W7 i nie ma niepowodzeń. Liczba żądań w toku wynika z tempa i czasu (tempo × średni czas) i nie
  jest osobnym parametrem.
- **Współbieżność (W8)** to osobny test skoku: N żądań wysłanych jednocześnie na różne zimne adresy, przy tle równym
  obciążeniu nominalnemu. Kryterium ma własny próg czasu, bo przy skoku żądania z natury czekają na CPU.
- **Zimne:** adres niewidziany przez żaden cache HTTP ani aplikacyjny, request cache Elasticsearcha opróżniony;
  dane rozgrzane w cache plików (stan ustalony).
- **Próba:** percentyle z co najmniej 1000 pomiarów na ścieżkę (p99) albo z całego przebiegu; trzy przebiegi, wynikiem
  jest środkowy; rozrzut między przebiegami podajemy w raporcie. Różnicę przed i po uznajemy za efekt tylko wtedy,
  gdy przekracza ten rozrzut.
- **Mieszanka adresów:** generowana z danych (strona główna, działy, liście, frazy z nazw produktów, filtry opcji,
  ceny i dostępności, sortowania, strony głębokie), zapisana razem z wynikiem, ta sama przed i po.

### Czasy odpowiedzi (profil `server`, obciążenie nominalne)

| ID | Ścieżka | p50 | p95 | p99 |
|---|---|---|---|---|
| W1 | listing, wyszukiwanie, filtrowanie (z facetami): zimne | 200 ms | 500 ms | 1000 ms |
| W2 | listing: ciepłe | 30 ms | 100 ms | 200 ms |
| W3 | strona produktu: zimna | 80 ms | 250 ms | 500 ms |
| W4 | strona produktu: ciepła | 15 ms | 50 ms | 100 ms |
| W5 | koszyk: odczyt i zmiana | 50 ms | 150 ms | 300 ms |
| W6 | złożenie zamówienia | 150 ms | 500 ms | 1000 ms |
| W7 | panel: listy, wyszukiwanie, filtry | 100 ms | 500 ms | 2000 ms (maksimum) |

### Przepustowość, współbieżność, przeciążenie

| ID | Wymaganie |
|---|---|
| W8 | skok 100 jednoczesnych zimnych wejść na listing (różne adresy z mieszanki): 100 pełnych odpowiedzi, najwolniejsza do 2 s; w tym czasie W5 i W6 w normie |
| W9 | zimne listingi z mieszanki: co najmniej 30 na sekundę przez 30 minut |
| W10 | ruch mieszany sklepu (listing 60%, strona produktu 30%, koszyk i zamówienia 10%): co najmniej 150 stron na sekundę przez 30 minut |
| W11 | zamówienia: co najmniej 20 na sekundę przez 30 minut, równolegle ze 50 zmianami cen i stanów na sekundę i pracą w panelu |
| W12 | tempo 2 razy wyższe od zmierzonej przepustowości przez 5 minut: pełne odpowiedzi co najmniej 80% przepustowości, koszyk i zamówienia w normie W5–W6, powrót do normy w 60 s po ustaniu, 0 restartów |

Z W8 wynika budżet: 100 zimnych listingów w 2 s na 8 vCPU to najwyżej ok. 160 ms CPU serwera na jeden listing
łącznie we wszystkich usługach. To miara, którą PERF-2 porównuje modele.

### Poprawność, trwałość, zasoby

| ID | Wymaganie |
|---|---|
| W13 | po każdym pomiarze z zapisami: stan magazynowy nieujemny i zgodny z ruchami, brak podwójnych zamówień i płatności, sumy zamówień zgodne z liniami, indeks wyszukiwarki zgodny z bazą dla próby produktów, 0 wiadomości w `failed` |
| W14 | bieg 2 h przy 70% zmierzonej przepustowości z zapisami: brak trendu wzrostu p95, pamięci, zaległości i rozmiaru tabel kolejek; 0 restartów i OOM |
| W15 | przy obciążeniu nominalnym: CPU węzła do 70%, iowait do 5%, żaden kontener powyżej 85% limitu pamięci |

### Operacje asynchroniczne i masowe (`server`)

| ID | Wymaganie |
|---|---|
| W16 | zmiana ceny albo stanu widoczna w sklepie: p95 do 10 s, p99 do 60 s przy 50 zmianach na sekundę |
| W17 | 100 tys. zmian cen: sklep zgodny w 15 minut; e-mail zamówienia złożonego w trakcie w 60 s |
| W18 | zmiana nazwy albo przeniesienie działu (20% katalogu): zakończone w 30 minut, W1 spełnione w trakcie |
| W19 | pełny reindeks do 60 minut |
| W20 | generator `server` do 6 h w limitach pamięci zadania |

**W19a (poprawność, nie wydajność):** zmiana zapisana w trakcie pełnej przebudowy indeksu jest obecna w nowym
indeksie po zamianie aliasu. Dziś tak nie jest (audyt, P13). Do czasu spełnienia W19a pełny reindeks wykonujemy
wyłącznie przy zamkniętym sklepie albo bez równoległych zapisów katalogu; reindeks pod normalnym ruchem jest
niedopuszczony.

Te same identyfikatory mierzymy też na `medium` (szybkie porównania w epikach); obowiązuje wynik na `server`.


## Kryteria dodatkowe

Poza W1–W20 obowiązują kryteria przyjęte przy wcześniejszych pracach programu:

- Model wyszukiwania (`docs/features/search/spec.md`): W1, W8 i W9 na worf.pl przy 10 mln produktów i docelowym limicie
  pamięci Elasticsearcha, także przy 50 zmianach cen i stanów na sekundę; zimna ścieżka także pierwszym zapytaniem po
  odświeżeniu indeksu.
- Izolacja ścieżek (`docs/features/overload-protection/spec.md`): K1–K10, koszyk i zamówienia w W5 i W6 przy
  zawieszonym i zatrzymanym Elasticsearchu, zawieszonym Redisie, przeciążeniu panelu i 2 × K1; pełne odpowiedzi
  ≥ 80% i 0 restartów `store` przy 2 × K1.
- Tryb uruchomienia API: przepustowość strony produktu i koszyka w API co najmniej 3 razy większa niż na linii bazowej
  (D7 `docs/features/api-runtime/spec.md`), W13 i W14 spełnione.
- Sklep: zmiana ceny widoczna na wszystkich replikach w czasie W16; W1 spełnione także z wyłączonym cache HTML.
- Panel (`docs/features/admin-queries/spec.md`): W7 dla najgorszych przypadków z audytu; P8 zmierzone i przyjęte przez
  właściciela; równoległe zapytania panelu nie zmieniają W1 i W5.
- Zapis: wyprzedaż jednego wariantu z kodem z limitem bez nadsprzedaży i zakleszczeń.

## Backlog

Kolejność według wpływu na wymagania; aktualizowana po każdym przebiegu. Dowody: raporty w `docs/reports/`.

| # | Problem | Dowód | Hipoteza (niepotwierdzona) |
|---|---|---|---|
| B1 | W1 API: p95 666 ms, strona główna dalsza p50 781 ms | `perf-2b-worf-2026-11-30.md` | koszt zapytań głębokiej paginacji i faset w ES |
| B2 | sklep załamuje się między 20 a 30 listingami/s, proces ok. 1 rdzeń; W1–W3 sklepu niespełnione | jw. | pętla zdarzeń Node albo pula połączeń do API |
| B3 | W8: najwolniejsza odpowiedź 1,4–3,5 s | jw. | 16 wątków PHP FrankenPHP |
| B4 | W9: 2 × 503 (PERF-2B), 10 × 503 przy 30 listingach/s i równoległych zapisach (Z2) | `perf-2b-worf-2026-11-30.md`, `perf-writes-z2-2026-12-01.md` | limit miejsc wyszukiwania albo wątków PHP; rozstrzygnie wykorzystanie wątków FrankenPHP i miejsc w Grafanie |
| B5 | W16: kolejka `events` ok. 4900 przy 40 zapisach/s, świeżość indeksu p95 131 s (ceny) i 126 s (dostępność) | `perf-writes-z2-2026-12-01.md`, surowe: `perf-results/perf-writes-2026-12-01/` | workery `events` przetwarzają mniej niż 2 zdarzenia na zapis przy 40/s |
| B6 | W19: pełny reindeks 63 min | `perf-2b-worf-2026-11-30.md` | tempo liniowe 333 dok./s na replikę |
| B7 | W15: working set ES 87% limitu 8 GiB | jw. | sterta i cache plików |
| B8 | tryb API: trwałe połączenia z PostgreSQL (wariant A) i trwałe połączenie HTTP z Elasticsearchem (R6) w jednym PR do `develop`: P1 ×3,2–7,5, W13 0 rozbieżności, P10 PostgreSQL (odmowa, stop, pause, DROP) i Elasticsearch bez utraty procesu, kody w awarii jak classic; po R6 lista bez awarii 0 × 5xx i 0 `TIME_WAIT` do Elasticsearcha (przed: 42 tys. × 503 z wyczerpania portów), P10 Elasticsearch (odmowa, stop, DROP) po powrocie 0 × 5xx | `perf-4-variant-a-2026-12-01.md` | W14 z profilu `soak` i kody po powrocie (0 × 5xx) z profilu `overload` na worf.pl |
| B9 | K1–K10 niezmierzone | `docs/features/overload-protection/plan.md`, PR 4 | – |
| B10 | P4 przy przeciążeniu, 55 GB odczytów PG | `admin-queries-final-2026-11-29.md` | nieznane zapytania; `pg_stat_statements` przebiegu rozstrzygnie |
| B11 | błędy CronJobów (`sitemap-cut`, `cart-purge`, „Connection refused” w starych podach) | `perf-writes-z2-2026-12-01.md` | – |
| B12 | niezmierzone na serwerze: W5, W6, W7, W10–W14, W16–W18, W20 | – | – |
| B13 | strona sklepu: w każdym HTML-u całe drzewo kategorii (poziomy 1–3 mega-menu) w RSC; render strony to ok. 1 rdzeń przy 20–30 stronach/s (B2) | profil CPU Node (`make node-inspect`), 2026-12-02 | rozmiar drzewa w RSC i jego serializacja; decyzja: w HTML tylko działy, panele ładowane przy pierwszym otwarciu z trasy z cache (zmiana SEO przyjęta) |
| B14 | sklep ma jedną replikę; cache stron przy replikach musi być wspólny | `apps/store/next.config.ts`, `StorefrontCache` | decyzja: ≥ 2 repliki (requesty CPU: `environments/prod/values.yaml`) i cache HTML wyłącznie w Varnishu, wspólnym dla replik (`docs/features/frontend-cache/spec.md`); Redis sesji zostaje `noeviction` |
| B15 | wyszukiwanie „buty”: handler 731 ms, ES 587 ms | Symfony Profiler + SPX, `api-profiler`, 2026-12-02 | zrobione (#1055): fraza najpierw dokładnie, fuzzy tylko, gdy dokładne nie ma wyników; na `perf-server` (porównawczo) „buty” ok. 334 ms zamiast ok. 587 ms; reszta to dopasowanie, scoring i agregacje nad ok. 1,4 mln trafień, W1 niepotwierdzone |
| B16 | stały koszt każdego żądania API: połączenie PDO 13–20 ms | SPX, 2026-12-02 | to B8 (wariant A) |
| B17 | panel: wyszukiwanie zamówień 1,5 s (5 mln), klientów 550 ms (1 mln), filtr zwrotów po terminie 335 ms | Symfony Profiler, 2026-12-02; EXPLAIN na `perf-server` | zamówienia: nieaktualne statystyki planera po zapisach testów (ta sama strona po indeksie sortu 0,8 ms); klienci: zimne IO przy poprawnym planie; zwroty po terminie: 0,13 ms na indeksie częściowym, nie odtwarza się; bez zmian w kodzie, ocena po przebiegu kontrolnym |
| B18 | panel: listy produktów, cen i stanów bez filtra 0,5–1,2 s | SPX, 2026-12-02; ES na `perf-server` | sort po nazwie ok. 160 ms (`name_order` bez `index`), po `updated_at` 6 ms, licznik ok. 0 ms; reszta to tryb debug i obciążenie; ES-INDEX: `name_order` z `index: true` (wariant N2), pierwsza strona 108 → 68 ms na 10 mln (`docs/reports/es-index-2026-12-12.md`); reszta: ocena po przebiegu kontrolnym |
| B19 | panel: dashboard ok. 1 s | Symfony Profiler, 2026-12-02; składniki na `perf-server` | nie odtwarza się: SQL każde < 6 ms, liczniki ES 0–7 ms, sondy zdrowia równoległe 1–9 ms; bez zmian |
| B20 | listing API: osobny odczyt kategorii po id obok drzewa | `pg_stat_statements`, Symfony Profiler | zrobione (#1058): istnienie kategorii z drzewa, jedno zapytanie mniej; odczyt drzewa (180 kategorii, 0,4 ms) zostaje |
| B21 | W13 po etapie `shop` pomiaru | `infra/k8s/scripts/measure.sh` | zrobione (#1057): Job `demo-data:verify --only-orders --wait-load-orders` (zamówienia spoza zakresu generatora, np. ze scenariusza, nie są naruszeniem z powodu pochodzenia; przechodzą sprawdzenia spójności) i `failed: 0`; nie sprawdza zgodności indeksu z bazą ani podwójnych płatności |
| B22 | `nominal` sklepu: węzeł ok. 85% CPU, oba pody `store` nasycone, strony p50 ok. 9 s; odczyty osobno do 60 it/s i checkout osobno w normie | `perf-control-run-worf-2026-12-03.md` | koszt listingu ok. 100 ms CPU (sklep ok. 40, ES ok. 50, API ok. 8); W10 na 8 vCPU wymaga ok. 50 ms; decyzja właściciela (2026-12-03): cache HTML listingów w Varnishu (W16, poprawność filtrów, izolacja danych klientów, zimne listingi bez zmian; zmierzyć trafienia i CPU) oraz niższy koszt zapytań i agregacji ES (natywnie, bez ograniczania faset i ich dokładności bez zgody); bez obniżania W1–W20; podział CPU requests w ramach 8 vCPU według zużycia |
| B23 | W13 na `server` trwa ok. 2 h i czyta ok. 365 GB z dysku (zapytanie ostatniego ruchu wariantu) | jw. | decyzja właściciela (2026-12-03): po przebiegu kontrola danych zmienionych w pomiarze przy wcześniej zweryfikowanym stanie początkowym, pełna weryfikacja na końcu; zamówienia spoza zakresu generatora (numer za zakresem profilu) przechodzą te same sprawdzenia spójności, a ich pochodzenie nie jest naruszeniem |
| B24 | `demo-data:verify` na `server` nie kończy się (ok. 6,8 h do limitu Joba); lokalnie `medium` 280–536 s, 22 mln odczytów bloków dla wyników z 0 wierszy (#980) | `runtime-config-baseline-2026-11-27.md` sekcje 1.7 i 3 | pętla zagnieżdżona po całej tabeli w porządku `ORDER BY … LIMIT 11` z `NOT EXISTS` / `JOIN LATERAL … LIMIT 1` (`PricingVerifier`, `OrdersVerifier`, `CatalogVerifier`); po #1173 zapytania bez zmian, niezmierzone |

Iteracja 1 (2026-12-02): poprawki B13–B21 i B8 w jednej iteracji, osobne PR-y do `develop`. Zgody właściciela w rozmowie:
merge PR-ów tej iteracji do `develop` po zielonym `quick` i przeglądzie, promocja do `main` i uruchomienie wdrożenia
(zatwierdzenie `production` zostaje u właściciela). Przebieg kontrolny po wdrożeniu: `nominal` i `capacity`; pełny
zestaw profili (trzy przebiegi) dopiero, gdy przebieg kontrolny pokaże wymagania w zasięgu. Przy zamkniętym sklepie
logowanie do panelu (token zapisów i profilowania panelu) umożliwia polityka `public-entry` (po `make -C infra/k8s close`
Traefik sięga tylko do panelu, Keycloaka i imgproxy).

Prace przygotowane wcześniej (`docs/features/async-indexing/plan.md` zadania PERF-6, `overload-protection/plan.md`)
są materiałem dla pozycji backlogu, nie osobnymi epikami.

## Ryzyka

- 60 tys. jednocześnie aktywnych użytkowników (`docs/vision.md`) przekracza możliwości jednego węzła 8 vCPU; program
  mierzy przepustowość węzła i usuwa przeszkody w skalowaniu poziomym.
- Gdy pomiar potwierdzi, że wymaganie jest nieosiągalne na obecnym serwerze bez ograniczenia funkcji, pozycja kończy
  się wariantami i decyzją właściciela.

## Wnioski dla ASH

Ustalenia o procesie są w audycie (sekcja 6) i w
`docs/reports/performance-audit-2026-11-25/findings/ash-process-backlog.md`; decyzja o zmianach po programie.
