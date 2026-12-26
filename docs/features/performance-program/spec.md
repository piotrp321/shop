# Program wydajności – wymagania i metoda

Wymagania wydajności i skali sklepu (W1–W20), zasady ich pomiaru, wspólny scenariusz obciążenia i proces programu.
Program odpowiada na audyt [`docs/reports/performance-audit-2026-11-25.md`](../../reports/performance-audit-2026-11-25.md)
i prowadziła go jedna sesja odpowiedzialna za wydajność całego systemu.

**Program jest zakończony** (decyzja właściciela 2026-12-23), a wymagania W1–W20 nie są na serwerze demo spełnione.
Wymagań nie obniżono: pozostają celem projektu i miarą każdej przyszłej zmiany wydajności. Wynik, stan każdego
wymagania i ograniczenia infrastruktury: sekcja „Wynik programu”. Backlog programu (zgłoszenie
[#781](https://github.com/piotrp321/shop/issues/781)) jest zamknięty.

## Zasady (decyzje właściciela)

1. Wydajność i skala (10 mln produktów, 1 mln klientów, 5 mln zamówień) są wymaganiem projektu od początku.
2. Najpierw pomiar, potem poprawka. Poprawka ma wynik przed i po z tego samego scenariusza.
3. Wynik W1–W20 obowiązuje z przebiegów na worf.pl w nocnym oknie pomiarowym (zasady 7 i 9), z wyłączonym symulatorem
   ruchu demo. Lokalny stos `perf-server` (Apple M4 Max, pełny profil `server`) służy do diagnozy i porównań przed
   i po. Porównaniem jest tylko przebieg bez obciążenia hosta innymi stosami (sprawdzenie `docker ps`, okno uzgodnione
   z sesjami).
4. Funkcji nie ograniczamy po to, żeby poprawić wynik pomiaru. Odpowiedź zdegradowana, odrzucona albo błędna nie jest
   sukcesem.
5. Rzeczywista optymalizacja architektury i zapytań ma pierwszeństwo; natywne mechanizmy technologii są pożądane,
   kolejne warstwy cache na nieoptymalnym zapytaniu nie.
6. Do pomiaru i diagnozy używamy natywnych mechanizmów istniejącego stosu (k6, Prometheus, Grafana, Loki, Alloy,
   Sentry, `pg_stat_statements`, Elasticsearch, RabbitMQ, Symfony Profiler, SPX, profilery Node.js). Własny scheduler,
   generator ruchu, sampler albo narzędzie dla jednego raportu nie powstaje.
7. worf.pl jest środowiskiem demonstracyjnym z budżetem najwyżej 150 zł brutto miesięcznie: 8 współdzielonych vCPU
   (Ryzen 9 9900X), 32 GB RAM, dysk NVMe. Hiperwizor zabiera część CPU (`steal`: nocą 0,3–0,6 vCPU, wieczorem do 2,3;
   `docs/reports/es-tuning-2026-12-19.md`), dlatego wynik pochodzi z okna nocnego, a raport przebiegu podaje `steal`
   z jego czasu.
8. Wymagań nie obniżamy bez uzasadnienia pomiarem i zgody właściciela.
9. Wdrożenie i każde okno pomiarowe na worf.pl wymagają zgody właściciela w rozmowie; jedna zgoda na okno (host,
   czas, profile obciążenia) obejmuje wiele przebiegów w tym oknie. W oknie nocnym (23:00–10:00) sesja wdraża i otwiera
   okno pomiarowe sama (`docs/features/night-mode/spec.md`). Wdrożenie nie pociąga przebudowy indeksu, jeśli
   zmiana jej nie wymaga. Konta testowe panelu (logowanie pomiarów i profilowania) sesja włącza na początku okna
   (`test-accounts ON=1`) i wyłącza na końcu (`ON=0`), także po przerwanym albo nieudanym pomiarze; zgoda na okno to
   obejmuje (`docs/features/admin-totp/spec.md`, „Konta testowe”). Tak samo symulator ruchu demo: `demo-traffic ON=0`
   na początku okna, `ON=1` na końcu.
10. Celem jest wydajny i poprawnie działający sklep, nie platforma pomiarowa ani realizacja planu.

## Wymagania W1–W20

Wartości są celem programu. Zmiana wartości wymaga pomiaru, uzasadnienia i zgody właściciela.

### Metodologia

- **Środowisko obowiązujące:** worf.pl w nocnym oknie pomiarowym, profil `server`, symulator ruchu demo wyłączony
  (zasada 3); raport podaje `steal` węzła z czasu przebiegu. Przebiegi lokalne na `perf-server` służą do diagnozy,
  porównań przed i po w epikach oraz do eksperymentów.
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
- **W10 przez Varnish z modelem `realistic`** (decyzja właściciela 2026-12-20): strony sklepu idą Service'em `varnish`
  z nagłówkiem `Host` publicznego adresu sklepu, jak ruch z ingressu, trasy kasy i BFF (`CHECKOUT_PATHS`) do
  `store-checkout`, model ruchu `TRAFFIC=realistic`. Budżet W10 dotyczy więc średniej z trafieniami cache HTML, a zimną
  ścieżkę renderu pilnują W1 i W9. Raport przebiegu podaje trafienia Varnisha (`varnishstat`, `shop-varnish.txt`).
- **Poziomy celów przepustowości** (decyzja właściciela 2026-12-21): *podstawowy* to 50 odsłon/s (W10), 5 zamówień/s
  (W11), 50 zmian cen i stanów/s (W11) i 15 zimnych listingów API/s (W9); *ambitny* to 150 odsłon/s, 20 zamówień/s, 50 zmian
  cen i stanów/s i 30 zimnych listingów/s. Pozostałe kryteria (progi czasów W1–W8, W12–W20, brak niepowodzeń, W15, W16,
  gwarancje biznesowe i świeżość danych) są te same na obu poziomach. Profile `nominal`, `overload`, `spike` i `soak` liczą
  stawki od wybranego poziomu (`SHOP_LEVEL` w `load/shop.js`, domyślnie `ambitious`; `measure` zapisuje go jako `shop_level`
  w `run-parameters.txt`, a `shop.json` i werdykt podają poziom). Poziom mierzy się przy równoczesnym obciążeniu wszystkich
  scenariuszy: jeden przebieg `capacity` ze skalą 1 na stawkach poziomu, nie osobne przebiegi ścieżek.
- **Przepustowość (W9–W11)** to najwyższe stałe tempo modelu otwartego utrzymane przez 30 minut, przy którym czasy
  mieszczą się w W1–W7 i nie ma niepowodzeń. Liczba żądań w toku wynika z tempa i czasu (tempo × średni czas) i nie
  jest osobnym parametrem.
- **Współbieżność (W8)** to osobny test skoku: N żądań wysłanych jednocześnie na różne zimne adresy, przy tle równym
  obciążeniu nominalnemu. Kryterium ma własny próg czasu, bo przy skoku żądania z natury czekają na CPU.
- **Zimne:** adres niewidziany przez żaden cache HTTP ani aplikacyjny, request cache Elasticsearcha opróżniony;
  dane rozgrzane w cache plików (stan ustalony).
- **Ziarna ruchu:** `LOAD_SEED` jest ziarnem stanu sklepu (pula adresów, jej kolejność, czyli ranking popularności
  rozkładu Zipfa) i w całym oknie pomiarowym się nie zmienia; `RUN_SEED` (etap `shop` celu `measure`, domyślnie czas
  startu przebiegu w sekundach, zapisany w `run-parameters.txt`) decyduje wyłącznie o losowaniach iteracji. Inny
  `RUN_SEED` to inna próbka tych samych rozkładów na tym samym rankingu, więc cache rozgrzany jednym `RUN_SEED` jest
  rozgrzany dla drugiego. Zmiana `LOAD_SEED` unieważnia rozgrzanie.
- **Rozgrzewanie (W10 akceptacyjne i `capacity`):** Varnish nie jest restartowany, a wdrożenie czyści jego cache, więc
  po wdrożeniu i przed pomiarem idzie rozgrzewanie tym samym profilem i skalą, co pomiar, z innym `RUN_SEED`: co najmniej
  15 i najwyżej 60 minut, do chwili, gdy trafienia stron produktu z ostatnich 5 minut różnią się od poprzednich 5 minut
  o mniej niż 2 punkty procentowe (po 60 minutach bez tego warunku przebieg nie jest akceptacyjny). Przebieg mierzony ma
  nowy `RUN_SEED`, bo ten sam powtarza dokładnie te same adresy (zawyżone trafienia), a inny `LOAD_SEED` zmienia ranking
  (zimny cache, zaniżony wynik); żaden z tych stanów nie jest stanem ustalonym sklepu. Raport podaje oba ziarna, trafienia
  Varnisha per rodzaj strony z końca rozgrzewania i z przebiegu, liczbę obiektów, zajętość magazynu i `n_lru_nuked`.
- **Próba i powtarzalność:** percentyle z co najmniej 1000 pomiarów na ścieżkę (p99) albo z całego przebiegu; wynikiem
  akceptacyjnym jest środkowy z trzech przebiegów (każdy z nowym `RUN_SEED`, po tym samym rozgrzaniu); rozrzut między
  przebiegami podajemy w raporcie. Porównanie przed i po to przebiegi przeplatane (A, B, A, B) w tym samym oknie i z tym
  samym rozgrzaniem, co najmniej dwa na wariant. Różnicę przed i po uznajemy za efekt tylko wtedy, gdy przekracza ten
  rozrzut. Przebieg, którego średni `steal` przekracza 8% czasu węzła, jest tylko porównawczy.
- **W15:** mierzone w profilu `nominal` (połowa wymaganej przepustowości wybranego poziomu), nie przy pełnej skali W10. CPU węzła to 100%
  minus `idle` minus `iowait` z `/proc/stat` wszystkich vCPU, czyli łącznie ze `steal` (`steal` zabiera zapas tak samo
  jak własne obciążenie); raport podaje osobno zajętość własną i `steal`. Przy pełnej skali W10 nie ma osobnego progu CPU:
  obowiązują czasy W1–W7 i brak niepowodzeń.
- **W1 dla rodzaju strony:** progi W1 obowiązują osobno dla każdego rodzaju adresu mieszanki (`load/baseline.py`:
  strona główna, dział, liść, fraza, ich głębokie strony i listingi z filtrem), nie dla całej mieszanki. W1 jest
  spełnione, gdy mieści się w nich każdy rodzaj; raport podaje percentyle każdego rodzaju.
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
| W9 | zimne listingi z mieszanki: co najmniej 15 (poziom podstawowy) albo 30 (ambitny) na sekundę przez 30 minut |
| W10 | ruch mieszany sklepu (listing 60%, strona produktu 30%, koszyk i zamówienia 10%): co najmniej 50 (podstawowy) albo 150 (ambitny) stron na sekundę przez 30 minut |
| W11 | zamówienia: co najmniej 5 (podstawowy) albo 20 (ambitny) na sekundę przez 30 minut, równolegle z 50 zmianami (na obu poziomach) cen i stanów na sekundę i pracą w panelu |
| W12 | tempo 2 razy wyższe od zmierzonej przepustowości przez 5 minut: pełne odpowiedzi co najmniej 80% przepustowości, koszyk i zamówienia w normie W5–W6, powrót do normy w 60 s po ustaniu, 0 restartów |

Z W8 wynika budżet: 100 zimnych listingów w 2 s na 8 vCPU to najwyżej ok. 160 ms CPU serwera na jeden listing
łącznie we wszystkich usługach. Tą miarą porównuje się warianty.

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
indeksie po zamianie aliasu. Zmiany istniejących produktów to spełniają (alias przebudowy w każdym zapisie; sprawdzone
na serwerze w `docs/reports/es-tuning-2026-12-19.md`, etap 3), a utworzenie produktu w trakcie przebudowy jest odrzucane
kodem 409 (`docs/features/async-indexing/spec.md`, F1). Pomiaru akceptacyjnego W19a nie było: do tego czasu pełny
reindeks wykonujemy wyłącznie przy zamkniętym sklepie albo bez równoległych zapisów katalogu; reindeks pod normalnym
ruchem jest niedopuszczony.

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

## Wynik programu

Stan na worf.pl po zakończeniu programu (2026-12-23):
- wydanie `19d36a196`, profil danych `server` (10 mln produktów);
- indeks produktów na 4 shardach z `dfs_query_then_fetch` i `shard_size` marek (`docs/features/search/spec.md`);
- repliki chartu: 4 `store`, 2 `store-checkout`, 1 `api`, 4 `worker-indexing`.

Źródło: [`docs/reports/perf-root-cause-2026-12-22.md`](../../reports/perf-root-cause-2026-12-22.md), sekcje 9 i 10.
Wcześniejsze wydania opisują [`perf-final-2026-12-21.md`](../../reports/perf-final-2026-12-21.md) i raporty, do których
odsyła.

### Stabilna pojemność

Pojemność to ułamek poziomu podstawowego, przy którym wszystkie scenariusze naraz (odsłony, zimne listingi API,
zamówienia, zmiany cen i stanów) przechodzą progi czasu, bez niepowodzeń i bez traconych iteracji. Przebiegi trwały
10 minut, nie 30 minut wymaganych przez W9–W11.

| Skala | Odsłony/s | Zimne listingi/s | Zamówienia/s | Zmiany/s | Wynik |
|---|---|---|---|---|---|
| 0,3 | 15 | 4,5 | 1,5 | 15 | stabilnie: 3 z 3 przebiegów w bramce przeszły, węzeł zajęty w 47% |
| 0,4 | 20 | 6 | 2 | 20 | tylko na cichym hoście (`steal` do ok. 2%): 3 przebiegi przeszły; przy `steal` 3,7% przebieg nie przeszedł, a w porównaniu shardów (23.12) żaden przebieg 0,4 nie przeszedł |
| 0,6 | 30 | 9 | 3 | 30 | nie przechodzi: węzeł zajęty w 77–91%, 2,5% błędów przeglądania w przebiegu Q06-1 (`perf-root-cause`, §9) |

Przy 0,4 zapas jest mały: mediana strony produktu wynosi 72–89 ms przy progu 80 ms i to ona najczęściej łamie próg.
Poziomu ambitnego, trzy razy cięższego od podstawowego, nie mierzono.

### Stan wymagań

| Wymaganie | Stan | Dowód |
|---|---|---|
| W9, W10, W11 | niespełnione na obu poziomach: stabilnie 30% poziomu podstawowego, 40% na cichym hoście | „Stabilna pojemność” |
| W1, W3, W5, W6 | progi przebiegu spełnione przy 0,3 i przy 0,4 na cichym hoście; przy obciążeniu nominalnym (0,5 poziomu podstawowego) bez przebiegu, a przy 0,6 przekroczone | raport, 9.2 i 10.2 |
| W16 | p95 7,1–7,6 s przy 15 i 20 zmianach na sekundę (próg 10 s); przy wymaganych 50 zmianach na sekundę razem z resztą ruchu bez wyniku, bo węzeł się nasyca | raport, 9.5 |
| W15 | bez przebiegu przy obciążeniu nominalnym; przy 0,4 węzeł zajęty w 55–62%, przy 0,6 w 77–91% (próg 70%) | raport, 9.2 i 10.2 |
| W13 | na wydaniu programu niespełnione: w `failed` było 227 wiadomości (36 `SubmitToKsef`, #1566; 191 zmian cen z 22.12) i 64 zamówienia generatora z niezgodną dostawą (#1567); indeks wyszukiwarki przebudowany z bazy 2026-12-23. Po odtworzeniu danych 2026-12-25 (`generate PROFILE=server`, wydanie `0b8882828`) kontrola danych W13 (`demo-data:verify`) przeszła bez naruszeń i z pustą `failed` | raport, 9.7 i 10.1; #1566, #1567 |
| W19 | 47 min (2026-12-23) i 54 min (2026-12-22): 4 shardy, 24 workery na czas przebudowy (limit 60 min); wcześniej 60–86 min zależnie od `steal` | raport, 9.1 i 10.5 |
| W18 | 21,3 min przy 4 replikach `worker-indexing` (limit 30 min); pomiar wydania sprzed 4 shardów | [`indexing-replicas-2026-12-20.md`](../../reports/indexing-replicas-2026-12-20.md) |
| W2, W4, W7, W8, W12, W14, W17, W20 | bez pomiaru akceptacyjnego na tym wydaniu; W12 i W14 wymagają najpierw spełnionej przepustowości | – |
| Kryteria dodatkowe (K1–K10, tryb API, panel, wyprzedaż wariantu) | bez pomiaru akceptacyjnego na worf.pl | – |

### Ograniczenia infrastruktury

- **CPU jednego węzła:** 8 współdzielonych vCPU obsługuje cały stos (sklep, API, Elasticsearch, PostgreSQL, Varnish,
  workery, k3s, monitoring) i generator k6. Progi czasu łamią się powyżej ok. 62% zajętości węzła, przez serie
  żądań i kolejki. Od skali 0,6 węzeł jest nasycony.
- **Host współdzielony:** `steal` zmienia koszt tej samej pracy o 25–40% w ciągu jednej nocy. Przy `steal` 6–9% nie
  przechodzi nawet 0,4, a w porównaniu shardów (23.12, `steal` 1,8–9,4%) nie przeszedł żaden przebieg 0,4. Wynik
  jednego przebiegu nie jest więc pojemnością.
- **Koszt odczytu:** fasety szerokich fraz kosztowały na 1 shardzie 250–900 ms Elasticsearcha także na wolnym węźle;
  4 shardy skracają je 2,5–3,5 raza, ale nie zmniejszają zużycia CPU. Ruch z długim
  ogonem 10 mln produktów trafia w cache HTML Varnisha tylko w 32–33% stron. Render Next.js kosztuje 42–45 ms CPU na
  wyrenderowaną stronę; przy 100% chybień cache wyniósłby 63,5 ms (ekstrapolacja).
- **Shardy:** 1 i 4 shardy porównano na tym samym wydaniu i w jednym oknie (2026-12-23). 1 shard zużył ok. 0,4–0,6
  rdzenia Elasticsearcha mniej, ale CPU węzła było równe, a czasy stron gorsze. Według kryterium zapisanego przed
  oknem 1 shard nie ma przewagi, więc indeks zostaje na 4 shardach.
- **Skala docelowa:** 60 tys. jednocześnie aktywnych użytkowników (`docs/vision.md`) wymaga wielu węzłów. Wynik
  opisuje jeden serwer demo i profil `server`, nie skalę docelową.

Spełnienie poziomu podstawowego wymaga więcej CPU niż ten serwer albo tańszej ścieżki odczytu: zmiany architektury
cache albo frontendu, których program nie wprowadzał (decyzje właściciela 2026-12-20/21). Te kierunki należą do
właściciela.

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
| `nominal` | W1–W7, W15, W16 przy połowie wymaganej przepustowości każdej ścieżki wybranego poziomu |
| `capacity` | W9–W11: tempo rośnie schodkami do progu W1–W7, potem 30 min przy najwyższym utrzymanym |
| `overload` | W12: 2 × zmierzona przepustowość przez 5 min, potem powrót |
| `spike` | W8: 100 jednoczesnych zimnych listingów przy tle `nominal` |
| `soak` | W14: 2 h przy 70% przepustowości z zapisami |

Dowodem utrzymania tempa jest `dropped_iterations == 0`; progi W1–W7 są `thresholds` k6 według tagów. Poprawność
(W13) sprawdza po przebiegu etap `shop` celu `measure`: `demo-data:verify --scoped` (zamówienia i stany tylko z danych,
które zmienił przebieg, na podstawie zapisu pełnej weryfikacji stanu początkowego; bez zapisu odmawia; zmiany znajduje po
czasach wierszy bez indeksów, więc czyta sekwencyjnie ok. 10 GB tabel na profilu `server`) i
`app:messaging:check` (`failed`). Pełną weryfikację (`MEASURE_STAGES=w13`) robi się przed pierwszym przebiegiem okna
pomiarowego i po jego końcu. Zgodność indeksu wyszukiwarki z bazą na próbie produktów i podwójne płatności (dwie udane płatności
jednego zamówienia bez oznaczenia do zwrotu) sprawdza `demo-data:verify` w każdej postaci, także `--scoped`
(`docs/features/demo-data/spec.md`). Spójny stan danych dla porównań daje snapshot
PostgreSQL i Elasticsearcha, używany tylko wtedy, gdy porównanie go wymaga; przebieg nie wymaga przywracania danych.
Zapisy podnoszą cenę o 1 gr (nigdy poniżej ceny z początku, więc najniższa cena z 30 dni się nie zmienia) i przyjmują
stan, bez wariantów z rezerwacją.

Tempo trzyma executor (`dropped_iterations`), zapisy mają własne tagi czasu odpowiedzi i powodu odrzucenia, sonda
świeżości zapisuje stan z chwili porażki, a wątki API, połączenia i blokady Postgresa oraz kolejki RabbitMQ są
w Grafanie z tego samego zakresu czasu.

## Koszt jednostkowy

Każda ścieżka osobno, w stałym tempie bez nasycenia, osobno chybienie i trafienie cache: listing kategorii,
wyszukiwanie, listing z filtrem, głęboka strona, strona produktu, odczyt i zmiana koszyka, zamówienie, mieszanka
panelu. Wynik to różnica liczników sprzed i po przebiegu podzielona przez liczbę odsłon:

| Wielkość | Źródło |
|---|---|
| zapytania SQL i ich czas | `pg_stat_statements` (różnica liczników, bez resetu) |
| zapytania ES i ich czas według rodzaju | `_stats/search` z grupami |
| polecenia Redisa | `INFO commandstats` |
| wywołania API na stronę | licznik żądań Caddy |
| ms CPU na usługę | CPU kontenerów (cAdvisor, lokalnie licznik cgroup kontenera, ten sam co w `docker stats`) |
| trafienia cache HTML | `varnishstat` |

Narzędzie: `load/unit-cost.sh` (`make load-unit-cost` lokalnie, etap `unit` w `make -C infra/k8s measure`), opis
w `load/README.md`, „Koszt jednostkowy”. Ta sama tabela służy do porównania przed i po poprawce.

## Proces

1. Wspólny przebieg (`load/`, profil obciążenia z „Scenariusz”): diagnostyczny i porównawczy lokalnie na stosie
   `perf-server`, akceptacyjny na worf.pl (zasada 3).
2. Obserwacja wszystkich komponentów naraz w Grafanie z tagiem przebiegu (`testid`), plus `pg_stat_statements`
   przebiegu, slowlog Elasticsearcha w Loki i trace'y Sentry wolnych żądań.
3. Problemy i wąskie gardła trafiają do backlogu z dowodem i wpływem (do zakończenia programu zgłoszenie #781).
4. Przyczynę niepewną potwierdza profilowanie wybranej ścieżki (Symfony Profiler i SPX w `api-profiler`, profile
   CPU i sterty Node.js) albo eksperyment, który zmienia jeden czynnik. Ciężkie profilery nie działają w przebiegu,
   którego czasy są wynikiem.
5. Poprawki: kilka niezależnych problemów o potwierdzonych przyczynach może wejść w jedną iterację, jeśli wynik
   każdej da się ocenić (osobna metryka albo ścieżka) i regresję da się przypisać.
6. Ten sam przebieg po zmianie; backlog dostaje wynik.
7. Akceptacja to pełny zestaw W1–W20: trzy przebiegi każdego profilu na jednej rewizji, wynik w `docs/vision.md`
   i specyfikacjach. Program zakończono przed akceptacją (sekcja „Wynik programu”).

Każda poprawiona gorąca ścieżka (listing, strona produktu, koszyk, zamówienie) ma test, że liczba zapytań SQL i ES nie
rośnie z liczbą elementów (np. 24 i 48 produktów, 1 i 5 linii koszyka). Test pilnuje własności, nie dokładnej liczby
zapytań.

Raport przebiegu (`docs/reports/`) zawiera: rewizję i wersję indeksu, profil obciążenia, podsumowanie k6, zakres czasu
w Grafanie, top `pg_stat_statements`, wynik kontroli poprawności i wnioski dla backlogu. Bez skryptów w katalogu raportu.

## Sentry

Plan darmowy (sentry.io/pricing, 2026-12-20): 5 mln spanów miesięcznie na organizację, czyli na trzy projekty razem;
tracing jest w planie, profiling nie. Po wyczerpaniu limitu spany są odrzucane do końca okresu rozliczeniowego, a błędy
mają osobny limit. Profilujemy istniejącymi narzędziami (SPX, inspektor Node).

Zużycie w 30 dni przy stawce próbkowania `r`. SDK PHP ucina transakcję na 1000 spanach, więc długie komendy mają
górną granicę:

| Źródło | Transakcje | Spany | Przy `r` = 0,05 |
|---|---|---|---|
| `demo-traffic:run` (co 5 min, ok. 50 zamówień na przebieg) | 8640 | do 8,64 mln × `r` | do 432 tys. |
| `order-expiry` (co 5 min, 4 komendy) | 34 560 | do 34,6 mln × `r`; rzeczywista liczba niezmierzona | do 1,73 mln |
| `sitemap-generate`, `cart-purge` (co godzinę) | 1440 | do 1,44 mln × `r` | do 72 tys. |
| workery (`messenger:consume`) | – | poza trace'ami konsoli | 0 |
| żądania HTTP (odwiedzający, roboty, panel) | niezmierzone | szacunek 50–100 na odsłonę | niezmierzone |
| przebieg diagnostyczny W10 (37 stron/s, 10 min) | 22 tys. odsłon | 1,1–2,2 mln × `r` | 55–110 tys. na przebieg |

Wnioski:

- Sam symulator ruchu demo przy stawce 0,05 zużywa do 9% limitu na trace'y bez wartości dla diagnozy, więc
  `demo-traffic:run` jest wykluczony z trace'ów konsoli (`sentry.tracing.console.excluded_commands`, razem
  z `messenger:consume`).
- Stałe zużycie wyznaczają wtedy `order-expiry` i ruch HTTP, oba niezmierzone. Stałą stawkę ustawia się po 24 h
  pracy przy 0,05 na podstawie zużycia z Sentry („Stats & Usage”), tak żeby stałe zużycie nie przekraczało 2 mln
  spanów miesięcznie; reszta limitu jest na okna diagnostyczne.
- Pod obciążeniem stawka 0,02–0,05: przy 1,0 jeden przebieg zużywa 1–2 mln spanów.
- Trace'y mają narzut CPU, więc nigdy nie działają w przebiegu akceptacyjnym.

Potwierdzone w etapie 0 w kodzie SDK z `composer.lock` (`sentry/sentry` 4.39.0, `sentry/sentry-symfony` 5.17.0):

- transakcja PHP zapisuje najwyżej 1000 spanów (domyślny `maxSpans` rejestratora, który zakłada `Hub::startTransaction`),
  nadmiarowe są odrzucane, więc górne granice w tabeli obowiązują;
- domyślna lista wykluczeń konsoli to `['messenger:consume']`; lista z konfiguracji ją zastępuje, dlatego
  `apps/api/config/packages/sentry.yaml` powtarza `messenger:consume` obok `demo-traffic:run` (test
  `SentryConsoleTracingTest`).

Narzędzia: `make -C infra/k8s traces RATE=0.05` na okno bez wdrożenia (`RATE=0` wraca do chartu, wdrożenie też),
środowisko `perf-local` dla stosu lokalnego (`docs/features/sentry/spec.md`, „Trace'y diagnostyczne”).

Niepotwierdzone (wymaga konta Sentry, „Stats & Usage” po pierwszym oknie): czy limit liczy transakcję jako span obok
jej spanów potomnych oraz dostępność widoku „Insights” i wykrywania N+1 w planie darmowym.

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

## Ryzyka

- 60 tys. jednocześnie aktywnych użytkowników (`docs/vision.md`) przekracza możliwości jednego węzła 8 vCPU; program
  mierzy przepustowość węzła i usuwa przeszkody w skalowaniu poziomym.
- Gdy pomiar potwierdzi, że wymaganie jest nieosiągalne na obecnym serwerze bez ograniczenia funkcji, pozycja kończy
  się wariantami i decyzją właściciela.
