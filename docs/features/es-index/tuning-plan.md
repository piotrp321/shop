# ES-TUNING: plan strojenia indeksu produktów i konfiguracji Elasticsearcha (#781)

Plan do akceptacji właściciela; usuwa się po ukończeniu strojenia (wynik trafia do `docs/features/es-index/spec.md`,
„Podział strojenia”, i do raportu w `docs/reports/`). Zasada: strojenie jak w dużym e-commerce, bez overengineeringu.
Parametr domyślny, który spełnia wymagania i nie ma wykazanego problemu, zostaje bez zmian i trafia do raportu jako
„sprawdzone, bez zmiany”. Krótkie pomiary przesiewowe, pełne benchmarki tylko dla obiecujących konfiguracji, bez pełnej
macierzy kombinacji.

Poza zakresem: mapping, dokument v7 i liczba shardów (zamrożone); nowe narzędzia, zależności, procedury operacyjne,
bramki CI i mechanizmy skalowania; nowy serwer (wybiera właściciel); rutynowy force merge aktywnego indeksu; `translog`
(zostaje `request`, także przy przebudowie).

**Wersja ES.** Repo przypina Elasticsearch 9.6.0 (`infra/elasticsearch/Dockerfile`, tak samo raport ES-INDEX), nie 9.4.10.
Wartości domyślne i zakresy ustawień weryfikujemy dla **wersji faktycznie uruchomionej na stosie pomiarowym** (odczyt
`GET /` i `GET _cluster/settings?include_defaults=true&flat_settings=true`, `GET <indeks>/_settings?include_defaults=true`),
nie z pamięci i nie z dokumentacji innej wersji. Pytanie 1 w sekcji 6.

## Punkt wyjścia

Dane z `docs/reports/es-index-2026-12-12.md` i `docs/features/es-index/spec.md`:

- Indeks 10 mln produktów, 1 shard, ok. 40 mln dokumentów Lucene (`nested`), 11,3 GB po przebudowie.
- Dziś: `refresh_interval` 1 s (chart `elasticsearch.refreshInterval`, `SEARCH_REFRESH_INTERVAL`), translog `request`,
  scalanie i cache domyślne, sterta 1 GB / limit 2 GiB (chart), prod worf: sterta 2 GiB / limit 8 GiB (komentarz w
  `environments/prod/values.yaml`: większa sterta niczego nie zmieniła, liczył się cache plików; limit 4 GiB zabity przez
  pamięć w PERF-7), `SEARCH_INDEX_BATCH_SIZE` 500 produktów, `rebuildReplicas` 2, `maxReplicas` 4.
- Obserwacje do rozstrzygnięcia: indeks po samoistnym scaleniu (14 segmentów) odpowiada na zimno w ok. połowie czasu
  kopii z 1 segmentem przy podobnym CPU; po masowej promocji ok. 5,7 mln usuniętych dokumentów i fasety na zimno
  wolniejsze o 4–21% (PR #1431); v7 ok. +0,9 GB na 10 mln.

## 1. Kolejność i parametry

Każdy etap kończy się decyzją „zmiana” albo „domyślne bez zmiany”; etap bez wykazanego problemu kończy się odczytem i
przejściem dalej. Zmieniamy jeden czynnik naraz.

| Etap | Zakres | Hipoteza | Wartości do zmierzenia |
|---|---|---|---|
| 1 | Baseline v7 i diagnostyka | Punkt odniesienia dla wszystkich dalszych etapów; zrzut stanu pokazuje, co faktycznie wymaga strojenia (segmenty, usunięte dokumenty, wypierania cache, kolejki pul, GC) | odczyt, bez zmian ustawień |
| 2 | Pamięć ES: sterta i limit | Przy stałej stercie 1 GiB czas zimnych zapytań i błędy W8 zależą od limitu kontenera (cache plików: indeks 11,3 GB, gorące dane ok. 4,5 GB), nie od sterty; kontrola sterty 2 GiB potwierdza albo obala to z komentarza prod. Wynik to krzywa limit → czas, z której limit dobiera się po wyborze serwera | sterta 1 GiB × limit 2, 4, 6, 8 GiB; kontrola sterta 2 GiB × limit 4, 8 GiB |
| 3 | Workery i bulk | Trzy tryby mają różne cele: normalna praca (opóźnienie zmiany, brak wpływu na p95/p99 wyszukiwania), masowa promocja (cel D1: 1 mln produktów w 15 min), pełny reindeks (W19, 60 min). Liczbę workerów wolno zwiększać (istniejące `replicas`/`rebuildReplicas`/`maxReplicas`); limit wyznacza PostgreSQL albo ES, co pokazuje pomiar | repliki 2, 4, 8, 12, 24; paczka 250/500/1000/2000 produktów, mierzona także w bajtach |
| 4 | `refresh_interval` | Dłuższy refresh zmniejsza liczbę małych segmentów, unieważnień request cache i przebudów ordynałów globalnych pod zapisami. Liczy się pełna propagacja ceny do klienta (zapis dokumentu → refresh → widoczność w odpowiedzi API listingu/Z10 → unieważnienie Varnisha → HTML sklepu), nie sam refresh ES. Przy 1 s refresh jest tylko jednym ze składników opóźnienia; 10 s wchodzi tylko warunkowo | 1 s (dziś), 2 s, 5 s; 10 s tylko gdy 5 s mieści się w W16 z zapasem i wciąż jest zysk |
| 5 | Segmenty, scalanie, usunięte dokumenty | Naturalne scalanie (`TieredMergePolicy`) może wystarczyć do powrotu wydajności po masowej promocji; wiedza o tym wymaga pomiaru w czasie, nie założenia. Rutynowego force mergu aktywnego indeksu nie wprowadzamy | etap diagnostyczny (niżej); eksperyment force merge tylko warunkowo na izolowanej kopii |
| 6 | Request cache, query cache, fielddata | Request cache zwiększamy tylko przy wykazanej niewystarczającej pojemności (rosną `evictions` przy ciepłej mieszance adresów, a nie przez unieważnienia refreshem). Query cache kwalifikuje zapytania wg własnych zasad (segmenty powyżej progu rozmiaru, filtry używane wielokrotnie): diagnostyka trafień, bez zmian bez dowodu. Fielddata: global ordinals `terms` na `keyword` liczą się w pamięci fielddata i przy zmianie segmentów, co wiąże ten etap z etapami 4 i 5 | odczyt; zmiana `indices.requests.cache.size` (domyślnie 1% sterty) tylko po wykazanym problemie |
| 7 | Pule wątków | Domyślne zostają. Diagnostyka `search`, `search_coordination`, `write`, `write_coordination` i indexing pressure (`_nodes/stats/indexing_pressure`): kolejki i odrzucenia (429) przy W8, W9 i masowym zapisie. Przeciążenia nie maskujemy większymi kolejkami; odrzucenia rozstrzyga ograniczenie źródła obciążenia (liczba workerów, `SEARCH_SLOTS`), nie wielkość kolejki | odczyt przy etapach 1, 3, 8 |
| 8 | Końcowy benchmark | Konfiguracja wybrana w etapach 2–6 spełnia wymagania przy jednoczesnych odczytach i zapisach, z uwierzytelnianiem ES (#773) i wszystkimi kryteriami PERF, które mają zastosowanie (sekcja 4) | jeden pełny przebieg wybranej konfiguracji |

Translog: bez eksperymentu; `index.translog.durability` zostaje `request` także dla indeksu budowanego przy przebudowie.

### Etap 5: diagnostyka segmentów i usuniętych dokumentów

1. Odczyt ustawień scalania dla uruchomionej wersji: `index.merge.policy.*` (w tym `deletes_pct_allowed`,
   `segments_per_tier`, `max_merged_segment`), `index.merge.scheduler.*`, i ich zakresy w tej wersji; do planu trafiają
   tylko ustawienia, które istnieją w niej i mają potwierdzony zakres.
2. Przebieg masowej promocji z #1363 (1 mln produktów) na żywym indeksie, bez force mergu: zrzuty `_cat/segments`,
   `_stats` (`docs.deleted`, `merges`, `refresh`) i zimne fasety/listingi po zakończeniu, po 5, 15 i 60 min i po ustaniu
   scalania. Pytanie: czy naturalne scalanie samo wraca do wydajności sprzed promocji i po jakim czasie.
3. Porównania tylko między **równoważnymi stanami**: ta sama liczba segmentów (albo jawnie podana), `docs.deleted`,
   dane i temperatura cache. Rozdzielamy dwa zimne stany: zimny request cache (`_cache/clear?request=true`, cache plików
   rozgrzany) oraz zimny cache systemu plików (restart ES i, tam gdzie możliwe, wyczyszczenie cache poza cgroup:
   na hoście współdzielonym z innymi stosami nie czyścimy cache maszyny wirtualnej Dockera, ograniczenie opisane w
   raporcie ES-INDEX; wtedy odczytów z dysku nie porównujemy).
4. **Warunkowo:** gdy naturalne scalanie nie wraca do wydajności w akceptowalnym czasie (sekcja 4, obserwacja a), jeden
   eksperyment na izolowanej kopii. `_reindex` nie przenosi usuniętych dokumentów Lucene, więc kopia po `_reindex` jest
   czysta i nie nadaje się do porównania. Izolowaną kopię (nowy indeks, aliasy aplikacji nietknięte) przygotowujemy
   więc tak: `_reindex` do nowego indeksu, potem **odtworzenie równoważnej masowej promocji** na tej kopii (te same
   produkty i ten sam zapis dokumentów torem indeksowania, aż `docs.deleted` i liczba segmentów dorównają stanowi z
   etapu 5.2, podane w raporcie). Dopiero na tak przygotowanej kopii: `only_expunge_deletes` i `max_num_segments` w
   przedziale 4–14, porównane ze stanem naturalnym o tej samej liczbie usuniętych dokumentów. Wynik jest wiedzą dla
   właściciela, nie zmianą ustawień ani procedurą.

### Etap 3: pomiary workerów i bulk

- Normalna praca: zapisy cen i stanów (`load/writes.js`, 50 zmian/s, W11/W16) przy ruchu odczytowym; mierzymy p95/p99
  wyszukiwania (listing, W1/W2) z zapisami i bez, opóźnienie zmiany do klienta, CPU i połączenia PostgreSQL, CPU ES.
- Masowa promocja: 1 mln produktów (generator #1363), czas do zgodności indeksu z cenami (Z10), liczba replik
  `worker-indexing`, p95/p99 listingów w oknie unieważnień Varnisha, obciążenie PostgreSQL i ES.
- Pełny reindeks: `catalog:reindex --async --wait --no-debug [--batch-size N]`; przesiew tempa na pierwszych ~2 mln
  produktów i `catalog:reindex:abort` (nowy indeks usunięty, alias bez zmian), pełna przebudowa tylko dla zwycięzcy.
- Rozmiar paczki podajemy w produktach i w bajtach (rozmiar ciała `_bulk`, statystyki `indexing_pressure`); odczyt
  rozmiaru z istniejących statystyk ES, bez nowego kodu. Skalowanie liczbą replik istniejącym mechanizmem, bez nowych.

## 2. Co mierzymy i czym (tylko istniejące narzędzia)

| Pytanie | Narzędzie |
|---|---|
| zimne i ciepłe listingi, fasety, fraza, CPU ES | `load/baseline.py run … --mode single`, mieszanka z #1227, alias przepięty na indeks, `_cache/clear?request=true` przed zimnym, CPU z `cpu.stat` cgroup kontenera (jak w raporcie ES-INDEX) |
| zapytania Z2/Z5/Z7/Z8/Z11 w samym ES | natywne `_search` z `request_cache=false`; zgodność faset: `SearchFacetsPerformanceTest` z `SEARCH_PERF=1` |
| W1, W2, W5, W8–W10, W14, W15 | `load/` (k6: `shop.js`, `steady.js`, `saturate.js`, `writes.js`; `load/README.md`) przez `load/k6.sh`, metryki serwera z tego samego okna (skill `perf`, „Diagnostyka”) |
| propagacja ceny do klienta, W16, W17, promocja 1 mln | `load/writes.js` + odczyty, Z10 do zgodności indeksu, pomiar od zapisu do widoczności w HTML sklepu |
| W18, W19, W19a | zmiana nazwy/przeniesienie działu (generator danych, istniejące polecenia), `catalog:reindex` z zapisem w trakcie i sprawdzeniem obecności zmiany po zamianie aliasu |
| segmenty, usunięte dokumenty, cache, GC, pamięć | `_cat/segments`, `_stats` (`request_cache`, `query_cache`, `fielddata`, `merges`, `refresh`), `_nodes/stats` (`jvm.gc`, `jvm.mem`, `thread_pool`, `indexing_pressure`, `fs`), cgroup `memory.stat`/`memory.events` kontenera |
| wolne zapytania | slowlog i Profile API tylko jako diagnoza, nigdy w przebiegu akceptacyjnym |

Etap 2 dodatkowo odczytuje: pauzy i częstotliwość GC, rozmiar pamięci fielddata (global ordinals), pamięć natywną
(off-heap JVM, bufory) i cache plików względem **faktycznego limitu cgroup kontenera** (`memory.max`, `memory.current`,
`memory.events` z licznikiem `oom_kill`), a nie względem pamięci hosta.

Ustawienia zmieniamy dynamicznie (`PUT /<indeks>/_settings`, `PUT /_cluster/settings`) albo override compose
(`measure.override.yaml`, wzór z raportu ES-INDEX). Skrypty pomocnicze leżą poza repo; w katalogu raportu zostają wyniki
i polecenia, bez nowych skryptów, frameworków i bramek CI.

## 3. Zasoby pomiaru

- **Baseline lokalnie na M4 Max** (zasada 3 planu PERF): stos `esidx` po przebudowie do v7 (robi sesja koordynująca po
  merge'u #1363), ES na limitach z chartu (sterta 1 GB, limit 2 GiB, 8 CPU), dla etapu 2 większe limity.
- **Okno wyłączności hosta:** termin uzgodnimy po przebudowie do v7, przed pomiarami. Potrzebne ok. **11 godzin**
  łącznie, w dwóch blokach: etap 2 (ok. 3,5 h; wynik zależy od cache plików, który inne stosy zaburzają) i etap 8
  (ok. 7,5 h, w tym W14 2 h). Pozostałe etapy to przesiewy porównawcze obok innych stosów, z podanym rozrzutem
  (`docker ps` przed każdym przebiegiem).
- **Wyniki wcześniejszych pomiarów nie są powtarzane:** tempo przebudowy (ok. 16 min na 24 replikach, 63 min na 8
  replikach w B6), wybór wariantów mappingu, porównanie 1 segmentu z 14 i baseline v6 (raport ES-INDEX) są punktem
  odniesienia. Mierzymy tylko to, czego nie ma: v7 (jeden baseline), krzywą limitu pamięci, zapisy pod ruchem,
  masową promocję i okno wyłączności końcowego benchmarku. Liczby replik przesiewamy tylko w zakresie niepokrytym
  dotychczas (2, 4, 12), 8 i 24 bierzemy z pomiarów, o ile warunki (dane, ES) się zgadzają.
- Stos `esidx` nie ma jeszcze zmian #773 (uwierzytelnianie ES): przesiewy bez uwierzytelniania; **etap 8 z
  uwierzytelnianiem**, więc przeniesienie zmian #773 na stos pomiarowy (obraz ES, hasła z `init-env.sh`, zmienne API) jest
  warunkiem etapu 8, nie osobnym eksperymentem.
- Przebudowa 10 mln: ok. 16 min na 24 replikach (ES 8 GB sterty); na limitach chartu dłużej. Przesiewy przez abort po
  ~2 mln produktów, pełne przebudowy (2–3 w całym planie) w tle.
- **Kontrola na nowym serwerze** później, po wyborze serwera przez właściciela: ten sam zestaw dla wybranej
  konfiguracji (nie pełna macierz), z oknem pomiarowym uzgodnionym przed operacją (`infra/k8s/CLAUDE.md`, „Serwer”);
  tam dobór limitu pamięci z krzywej etapu 2. Pomiar na serwerze nie weryfikuje W1–W20 (skill `perf`).
- Wolumenów `esidx` i indeksów `esidx-*` nie usuwamy; kopie do eksperymentów to nowe indeksy, usuwamy tylko własne.

## 4. Kryteria przyjęcia

Zmiana ustawienia wchodzi do chartu lub kodu tylko, gdy przechodzi wszystkie poniższe progi **i** daje zysk większy niż
rozrzut powtórzeń (skill `perf`, „Wynik a szum”; trzy przebiegi, środkowy, rozrzut w raporcie):

- **Odczyt:** W1 (zimne listingi i fasety: p50 200 ms, p95 500 ms, p99 1000 ms), W2 (ciepłe: 30/100/200 ms), W8 (skok 100
  zimnych listingów, najwolniejsza do 2 s, w tym czasie W5 i W6 w normie), W9 (≥30 zimnych listingów/s przez 30 min),
  W10 (≥150 stron/s przez 30 min).
- **Koszyk (W5):** koszyk (odczyt i zmiana) p50 50 ms, p95 150 ms, p99 300 ms także przy zapisach do indeksu i
  obciążeniu ES (strojenie ES nie może go pogorszyć); uzupełnia W6 w tych przebiegach.
- **Zapisy i propagacja:** W16 (p95 zmiany widocznej w sklepie do 10 s, p99 do 60 s przy 50 zmianach/s; pomiar od
  zapisu do HTML u klienta), W17 (100 tys. zmian cen w 15 min), cel D1 (1 mln produktów w 15 min; poniżej celu wraca do
  właściciela z liczbą, nie jest limitem).
- **Operacje masowe:** W18 (zmiana nazwy/przeniesienie działu, 20% katalogu, w 30 min, W1 spełnione w trakcie), W19
  (pełny reindeks do 60 min, dla chartu przy jego liczbie replik), **W19a** (zmiana zapisana w trakcie przebudowy jest
  w nowym indeksie po zamianie aliasu; weryfikacja poprawności, nie wydajności).
- **Trwałość i zasoby:** W14 (bieg 2 h przy 70% przepustowości z zapisami: brak trendu p95, pamięci, zaległości, 0
  restartów i OOM; w tym GC i fielddata ES), W15 (CPU węzła do 70%, iowait do 5%, żaden kontener powyżej 85% limitu
  pamięci), W13 (zgodność indeksu z bazą, 0 wiadomości w `failed`).
- **Pule wątków:** 0 odrzuceń (429) i brak trwałej kolejki w `search`, `search_coordination`, `write`,
  `write_coordination`; odrzucenia rozstrzyga ograniczenie źródła, nie większa kolejka.
- **Obserwacje do rozstrzygnięcia:** (a) fasety na zimno wolniejsze o 4–21% po masowej promocji (PR #1431): akceptowalne,
  jeśli naturalne scalanie wraca do rozrzutu w akceptowalnym czasie (podanym z pomiaru) bez straty W1; w przeciwnym
  razie wraca do właściciela z liczbą i wynikiem eksperymentu z etapu 5.4; (b) v7 ok. +0,9 GB: sprawdzamy, czy
  ustawienia go nie zwiększają i czy mieści się w limicie z etapu 2 (mapping bez zmian).
- **Wynik końcowy:** tabela „ustawienie → wartość → dowód” z oddzielną listą ustawień sprawdzonych i zostawionych
  jako domyślne.

## 5. Kolejność, czas i koszt (ASH 2.4)

Plan kosztów: sesja główna na `medium`, kroki mechaniczne (uruchomienie istniejących poleceń, zrzuty, tabele wyników,
zmiany chartu wg wzorca) na agencie `implementer`; ocena, decyzje i wnioski w sesji głównej. Czas to ściana zegara bez
oczekiwania na okno hosta. Przesiewy są krótkie; pełne benchmarki tylko dla konfiguracji, które przeszły przesiew.

| Etap | Treść | Charakter | Czas |
|---|---|---|---|
| 1 | jeden baseline v7 (mieszanka z #1227, Z2/Z7), zrzut diagnostyczny; reszta z raportu ES-INDEX | mechaniczny, wnioski w sesji | 1,5 h |
| 2 | sterta × limit: 6 konfiguracji, każda ok. 35 min (restart i rozgrzanie 15 min, mieszanka zimna, W8, odczyt GC/cgroup); pełny przebieg tylko dla 1–2 | mechaniczny przebieg, ocena krzywej w sesji | 3,5 h (okno) |
| 3 | workery i bulk: przesiew replik 2/4/12 i paczek (abort po ~2 mln, 3–4 min na przebieg), masowa promocja 1 mln (2–3 przebiegi po ok. 15 min), normalna praca z p95/p99 (30 min) | mechaniczny, wybór w sesji | 3 h |
| 4 | refresh 1/2/5 s (10 s warunkowo): propagacja ceny do klienta pod zapisami razem z przebiegami „normalna praca” z etapu 3 | ocena | 2 h dodatkowo |
| 5 | segmenty: zrzuty w czasie po promocji z etapu 3 (0/5/15/60 min) | pomiar na materiale z etapu 3, wniosek w sesji | 1 h dodatkowo |
| 6–7 | cache, fielddata i pule wątków: odczyt statystyk z przebiegów etapów 1–5, bez osobnych pomiarów | ocena | 0,5 h |
| 8 | końcowy benchmark: W1, W2, W5, W8–W10 (po ok. 30 min), W14 (2 h), W16–W19, W19a, z uwierzytelnianiem ES; przeniesienie #773 na stos (1 h) | ocena, wyniki spisuje `implementer` | 7,5 h (okno) |
| 9 | zmiana chartu/kodu tylko dla wybranych ustawień, dokumentacja, raport, usunięcie planu; jeden przegląd na `medium` | `implementer` wg wzorca | 2 h |
| 10 | kontrola na nowym serwerze | ocena, osobna zgoda na okno | później, ok. 4 h |
| warunkowo | eksperyment force merge na izolowanej kopii z odtworzoną promocją (`_reindex` ok. 7 min, promocja ok. 15–30 min, scalanie i pomiary) | ocena | +2,5 h |

Razem lokalnie ok. **21 godzin** zegarowych (bez etapu 10 i bez eksperymentu warunkowego; z nim ok. 24), z czego
wyłączność hosta ok. 11 godzin. Aktywna praca modelu ok. 6–8 h; ok. połowa kosztu na tańszym modelu (etapy 1–3, 8 w części
mechanicznej, 9), reszta w sesji głównej. Jedno obciążone ES na host naraz; pełny `make check` i testy tylko jeśli
zmieniamy kod.

## 6. Ryzyka i pytania do właściciela

Ryzyka:

- Pomiar na współdzielonym hoście daje tylko porównania; wynik akceptacyjny wymaga okna wyłączności.
- Cache plików poza cgroup kontenera (Docker Desktop) zaburza odczyty z dysku (raport ES-INDEX): etap 2 podaje
  `memory.stat` i `memory.events` kontenera przy każdej konfiguracji, a stany zimny request cache i zimny cache plików
  rozdziela (sekcja 1, etap 5).
- Etapy 5 i 4 wymagają materiału z #1363 (masowa promocja) i przebudowy v7; bez nich nie mają danych.
- Wydłużenie `refresh_interval` odracza widoczność wyszukiwania bez unieważnienia Varnisha (TTL 30–60 s); W16/W17 i
  pełna propagacja ceny muszą to pokryć, inaczej wariant odpada.
- Limit kontenera większy niż w chartcie musi zmieścić się w budżecie węzła (`test_prod_fits_the_server`); PERF-7 pokazał
  zabicie ES przy limicie 4 GiB pod ruchem sklepu na jednym węźle.
- Zwiększanie liczby workerów przenosi wąskie gardło na PostgreSQL (procesy czekały głównie na niego, ok. 0,11 rdzenia na
  proces): pomiar obciążenia PG decyduje o górnej granicy, nie sama przepustowość ES.

Decyzje właściciela (zatwierdzone): Elasticsearch zostaje przy 9.6.0 bez zmiany wersji; termin okna wyłączności hosta
(ok. 11 h) uzgadniamy po przebudowie do v7, przed pomiarami; przesiewy bez uwierzytelniania, końcowy benchmark z
uwierzytelnianiem ES. Pomiary startują dopiero po uzgodnieniu z koordynatorem.
