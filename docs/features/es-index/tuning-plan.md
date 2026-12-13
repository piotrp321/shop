# ES-TUNING: plan strojenia indeksu produktów i konfiguracji Elasticsearcha (#781)

Plan do akceptacji właściciela; usuwa się po ukończeniu strojenia (wynik trafia do `docs/features/es-index/spec.md`,
„Podział strojenia”, i do raportu w `docs/reports/`). Zakres: ustawienia indeksu bez wpływu na zapytania i konfiguracja
ES z „Podziału strojenia”. Poza zakresem: mapping i dokument v7 (zamrożone; `eager_global_ordinals`, `index.codec` w
mappingu itp. to zmiana definicji, wraca do właściciela z liczbą), kod zapytań, nowy serwer (wybiera właściciel).

Punkt wyjścia (dane z `docs/reports/es-index-2026-12-12.md` i `docs/features/es-index/spec.md`):

- Indeks 10 mln produktów, 1 shard, ok. 40 mln dokumentów Lucene (`nested`), 11,3 GB po przebudowie (v6 z wariantami).
- Dziś: `refresh_interval` 1 s (chart i compose), `number_of_replicas` z definicji, translog i scalanie domyślne,
  sterta 1 GB / limit 2 GiB (chart `elasticsearch.javaOpts`, `resources`), prod worf: sterta 2 GiB / limit 8 GiB
  (komentarz w `environments/prod/values.yaml`: większa sterta niczego nie zmieniła, liczył się cache plików; limit 4 GiB
  zabity przez pamięć w PERF-7), `SEARCH_INDEX_BATCH_SIZE` 500, `rebuildReplicas` 2, `maxReplicas` 4.
- Obserwacja z raportu: indeks po samoistnym scaleniu (14 segmentów) odpowiada na zimno listingi, fasety i sort panelu
  w ok. połowie czasu kopii z 1 segmentem, przy podobnym CPU.

## 1. Parametry i hipotezy

| # | Parametr | Hipoteza | Wartości do zmierzenia |
|---|---|---|---|
| P1 | `refresh_interval` | Przy zapisach pod ruchem (W16, W17, propagacja promocji) każdy refresh tworzy małe segmenty i unieważnia ordynały globalne `terms`, więc zimne fasety są droższe. 5–10 s mieści się w W16 (p95 10 s), 1 s nie jest potrzebne. Wariant: ustawienie nieustawione (domyślne), które pomija refresh shardów bez wyszukiwań przez `index.search.idle.after` (30 s); do sprawdzenia, czy zachowanie zgadza się z kodem `setup`, który ustawia wartość jawnie | 1 s (dziś), 5 s, 10 s, domyślne |
| P2 | Scalanie: polityka i `deletes_pct_allowed` | Po masowych promocjach powstają usunięte dokumenty (wg PR #1431 ok. 5,7 mln przy 10 mln produktów, fasety na zimno wolniejsze o 4–21%). Naturalne scalanie nie musi ich odzyskać, bo próg `index.merge.policy.deletes_pct_allowed` to domyślnie 33%. Niższy próg może odzyskiwać je w tle kosztem I/O | 33% (dziś), 20%, 10% |
| P3 | Force merge i liczba segmentów | **Nie do 1 segmentu**: raport pokazuje, że 1 segment kosztuje zimne zapytania ok. 2× (brak równoległości po segmentach). Hipoteza: `only_expunge_deletes` albo `max_num_segments` w przedziale 4–14 daje czas bez usuniętych dokumentów przy zachowanej równoległości. Force merge jest operacją jednorazową po masowej zmianie, nie ustawieniem; ma sens tylko, jeśli zysk fasety/listingi przewyższa koszt (10 GB I/O, blokada indeksu zapisów nie, ale CPU i cache plików tak) | natural, `only_expunge_deletes`, `max_num_segments` 8 i 4, 1 (kontrola) |
| P4 | `request_cache` (`indices.requests.cache.size`) | Domyślnie 1% sterty, czyli ok. 10 MB przy stercie 1 GB; wynik faset ma do 10 000 kubełków na grupę, więc przy mieszance adresów wpisy się wypierają (rosną `evictions`). Podniesienie do 3–5% sterty podnosi trafienia ciepłej ścieżki bez nowego mechanizmu (D2). Unieważnienie przy każdym refreshu zmniejsza korzyść, więc P1 wpływa na P4 | 1% (dziś), 3%, 5% |
| P5 | Query cache (`indices.queries.cache.size`, `index.queries.cache.enabled`) | Filtry `status`, kategoria i `purchasable` na 10 mln dokumentów to wspólne bitsety; domyślne 10% sterty (ok. 100 MB) może wystarczać albo wypierać. Hipoteza: bez efektu, bo segmenty ≥10 tys. dokumentów i filtry używane >2 razy już się cache'ują; zmierzyć trafienia i `evictions` przed zmianą | domyślne, wyłączone, 15% |
| P6 | fielddata | Brak `text` w sortach i agregacjach (doc values), więc fielddata powinno być 0. Tylko weryfikacja `_nodes/stats/indices/fielddata`, bez wariantów | odczyt |
| P7 | Sterta i limit kontenera | Wcześniejszy pomiar (komentarz prod): sterta większa niż 1–2 GiB niczego nie zmienia, liczy się cache plików (indeks 11,3 GB, gorące dane ok. 4,5 GB). Hipoteza: przy stałej stercie 1 GiB czas zimnych zapytań i błędy W8 zależą od limitu (2, 4, 8 GiB), nie od sterty. Wynik to krzywa limit → czas, z której właściciel dobiera limit do serwera | sterta 1 GiB × limit 2/4/8 GiB; kontrola: sterta 2 GiB × limit 4 GiB |
| P8 | Pule wątków (`search`, `write`) | `search` ma domyślnie 1,5×CPU+1 = 13 wątków na 8 CPU, a API dopuszcza 16 jednoczesnych wyszukiwań na kontener (`SEARCH_SLOTS`), więc kolejka `search` jest realna przy dwóch kontenerach API. Hipoteza: domyślne wystarczają; sprawdzić `queue`/`rejected` w `_nodes/stats/thread_pool` przy W8/W9 i przy 24 workerach indeksowania (pula `write`, kolejka 10 000, odrzucenia = 429). Zmiana puli tylko przy zmierzonych odrzuceniach albo kolejce | odczyt przy W8, W9, przebudowie |
| P9 | Repliki `worker-indexing` | Przebudowa 10 mln trwa ok. 16 min na 24 replikach (10,2 tys. dok./s, ES 8 GB sterty); chart ma `rebuildReplicas` 2, `maxReplicas` 4, więc W19 (60 min) dla chartu wymaga pomiaru przy tych liczbach, bo limitem jest PostgreSQL (procesy czekały na bazę, ok. 0,11 rdzenia), nie ES. Hipoteza: tempo rośnie liniowo do ok. 8 replik, potem rozstrzyga Postgres | 2, 4, 8, 12, 24 |
| P10 | Rozmiar paczki `_bulk` (`SEARCH_INDEX_BATCH_SIZE`) | 500 produktów to ok. 2000 dokumentów Lucene na `_bulk`; hipoteza: 250–1000 daje podobne tempo, 2000+ zwiększa ciśnienie na stertę 1 GB i opóźnia rozliczenie paczek | 250, 500, 1000, 2000 |
| P11 | Translog (`index.translog.durability`, `flush_threshold_size`) | Przy przebudowie `request` fsync na każdy `_bulk` może ograniczać tempo; `async` dla indeksu budowanego jest bezpieczne (indeks odtwarza się z bazy), dla indeksu żywego zostaje `request`. Zmiana dla przebudowy to kod `ElasticsearchSearchIndexMaintenance` (osobny epik, jeśli zysk >10%); tu tylko pomiar przez `_settings` na indeksie testowym | `request` (dziś), `async` |

Propagacja promocji (cel 15 min na 1 mln produktów, D1/C) łączy P1, P2, P4, P9 i P10: mierzona jest po każdej
zmianie, która przeszła próg z sekcji 4.

## 2. Co mierzymy i czym (tylko istniejące narzędzia)

| Pytanie | Narzędzie | Wynik |
|---|---|---|
| zimne i ciepłe listingi, fasety, fraza, CPU ES | `load/baseline.py run … --mode single` z mieszanką z #1227 (przepięty alias, `_cache/clear?request=true` przed zimnym), CPU z `cpu.stat` cgroup kontenera, jak w raporcie ES-INDEX | mediana z ≥5 przebiegów, zakres |
| zapytania Z2/Z7/Z8/Z5/Z11 w samym ES | natywne `_search` z `request_cache=false` (jak w raporcie ES-INDEX), `SearchFacetsPerformanceTest` z `SEARCH_PERF=1` dla zgodności faset | `took`, CPU |
| W1, W2, W8, W9, W10, W15 | `load/` (k6: `shop.js`, `steady.js`, `saturate.js`; `load/README.md`) przez `load/k6.sh`, metryki serwera z tego samego okna (skill `perf`, „Diagnostyka”) | zgodnie z metodologią planu PERF (3 przebiegi, środkowy) |
| propagacja promocji, W16, W17 | `load/writes.js` (zapisy cen) równolegle z odczytami; masowa promocja na kategorię generatorem z #1363, zgodność indeksu zapytaniem Z10 | czas do zgodności, p95 listingów w oknie, trafienia Varnisha |
| przebudowa W19, P9, P10 | `catalog:reindex --async --wait --no-debug [--batch-size N]`; dla wariantów tempo z pierwszych ~2 mln produktów, potem `catalog:reindex:abort` (indeks docelowy usuwany, alias bez zmian) zamiast pełnych 16 min; pełna przebudowa tylko dla zwycięzcy | dok./s, czas |
| segmenty, usunięte dokumenty, cache | `GET _cat/segments`, `_stats` (`docs.deleted`, `request_cache`, `query_cache`, `merges`, `refresh`), `_nodes/stats` (`thread_pool`, `jvm.mem`, `fs`) | zrzuty przed i po każdym wariancie |
| wolne zapytania | slowlog (`index.search.slowlog.threshold.query.trace: 0ms`) i Profile API na wskazanych zapytaniach | tylko diagnoza, nigdy w przebiegu akceptacyjnym |

Zmiany ustawień idą dynamicznie (`PUT /<indeks>/_settings`, `PUT /_cluster/settings`) albo przez zmienne ES w
`ES_JAVA_OPTS` i limit kontenera przez override compose (`measure.override.yaml`, wzór z raportu ES-INDEX). Skrypty
pomocnicze leżą poza repo; w katalogu raportu zostają wyniki i polecenia, bez nowych skryptów, frameworków i bramek CI.

## 3. Zasoby pomiaru

- **Baseline lokalnie na M4 Max** (zasada 3 planu PERF): stos `esidx` po przebudowie do v7 (robi sesja koordynująca po
  merge'u #1363), ES na limitach z chartu (sterta 1 GB, limit 2 GiB, 8 CPU), dla P7 dodatkowo większe limity. Warunek
  wiążący: host bez innych stosów w czasie przebiegów akceptacyjnych (`docker ps`, uzgodnione okno z właścicielem);
  przebiegi między wariantami na obciążonym hoście to tylko porównania naprzemienne z podanym rozrzutem.
- Stos `esidx` nie ma jeszcze zmian #773 (uwierzytelnianie ES): pomiar jest bez uwierzytelniania. Różnica kosztu
  zapytań z uwierzytelnianiem jest pomijalna do sprawdzenia jednym przebiegiem kontrolnym na końcu (nie osobnym
  eksperymentem).
- Przebudowa 10 mln: ok. 16 min na 24 replikach `worker-indexing` (ES 8 GB sterty); na limitach chartu dłużej, więc
  przebudowy wariantów P9/P10 skracamy abortem (sekcja 2), a pełne przebiegi (3–4 w całym planie) idą w tle.
- **Kontrola na nowym serwerze** dopiero po wyborze serwera przez właściciela: ten sam zestaw dla wybranych wariantów
  (nie pełna macierz), z oknem pomiarowym uzgodnionym przed operacją (`infra/k8s/CLAUDE.md`, „Serwer”); tam dobór
  limitu pamięci ES z krzywej P7. Pomiar na serwerze nie weryfikuje W1–W20 (skill `perf`).
- Dane: 10 mln produktów profilu `server` istnieją w wolumenach `esidx`; wolumenów ani indeksów `esidx-*` nie usuwamy
  (kopie wariantów tworzymy jako nowe indeksy i usuwamy tylko własne).

## 4. Kryteria przyjęcia

Zmiana ustawienia wchodzi do chartu/kodu tylko, jeśli przechodzi **wszystkie** progi i daje zysk większy niż rozrzut
powtórzeń (skill `perf`, „Wynik a szum”):

- W1 zimne listingi i fasety: p50 200 ms, p95 500 ms, p99 1000 ms; W2 ciepłe: 30/100/200 ms; W8 skok 100 zimnych
  listingów: najwolniejsza do 2 s; W9 ≥30 zimnych listingów/s; W10 ≥150 stron/s przez 30 min; W15 żaden kontener powyżej
  85% limitu pamięci, W14 bez trendu pamięci.
- W16 (p95 zmiany ceny widocznej w sklepie do 10 s, p99 do 60 s przy 50 zmianach/s), W17 (100 tys. zmian cen w 15 min),
  W18, W19 (pełny reindeks do 60 min, dla wariantów chartu: pomiar przy `rebuildReplicas`/`maxReplicas` z chartu).
- Cel D1: indeks zgodny z cenami 1 mln produktów w 15 minut, z p95 listingów w oknie unieważnień Varnisha podanym razem
  z wynikiem. Wynik poniżej celu wraca do właściciela z liczbą (D1: cel, nie limit).
- Do rozstrzygnięcia obserwacje: (a) fasety na zimno wolniejsze o 4–21% po masowej promocji (wg PR #1431, do
  potwierdzenia po jego merge'u): akceptowalne, jeśli P2/P3 sprowadzają je do rozrzutu bez kosztu W1 i bez force mergu
  do 1 segmentu, w przeciwnym razie wraca do właściciela z liczbą; (b) rozmiar v7 ok. +0,9 GB na 10 mln: tu tylko
  sprawdzenie, czy ustawienia (P2, P3) go nie zwiększają i czy mieści się w limicie P7 (nie ma wpływu na mapping).
- Brak 429 i odrzuceń w pulach (P8), 0 wiadomości w `failed` po przebudowie i propagacji (W13), `docs.deleted` po
  procedurze P3 podane w raporcie.
- Wynik końcowy: tabela „ustawienie → wartość → dowód”, ustawienia bez efektu zostają domyślne i są wymienione
  jako sprawdzone.

## 5. Kolejność, czas i koszt

Model i effort wg ASH v2.4: sesja epiku na `medium`; kroki mechaniczne (uruchomienie istniejących poleceń, zrzuty
statystyk, tabele) deleguje agentowi `implementer`; ocena i decyzje zostają w sesji głównej. Czasy to ściana zegara,
bez oczekiwania na okna hosta.

| Krok | Treść | Charakter | Szac. czas |
|---|---|---|---|
| 0 | Stan wyjściowy: `esidx` w v7, zrzut ustawień, segmentów, `docs.deleted`, cache i pul wątków | mechaniczny (`implementer`) | 0,5 h |
| 1 | Baseline na limitach chartu: mieszanka listingów, Z2/Z7, W1/W2 (3 przebiegi), W8/W9 | mechaniczny przebieg, ocena w sesji | 3 h (okno hosta) |
| 2 | P3, P2: wariant segmentów po masowej promocji (kopie `_reindex` albo przebieg promocji z #1363 na żywym indeksie), pomiar zimnych faset przy natural / expunge / 8 / 4 / 1 segmentów | pomiar mechaniczny, wniosek i próg wymagają oceny | 4 h |
| 3 | P1, P4, P5, P6, P8: refresh, cache i pule przy odczycie i zapisie jednocześnie (W16, W17, propagacja 1 mln) | ocena (współdziałanie czynników; zmiana jednego czynnika naraz) | 5 h |
| 4 | P9, P10, P11: przebudowa (abort po ~2 mln, potem jedna pełna dla zwycięzcy) | mechaniczny (`implementer`), wybór zwycięzcy w sesji | 3 h plus jedna przebudowa ok. 20–30 min |
| 5 | P7: krzywa limit pamięci 2/4/8 GiB (restart ES, rozgrzanie cache plików, W8) | mechaniczny przebieg, ocena krzywej w sesji | 3 h |
| 6 | Łączny przebieg wybranej konfiguracji: W1, W2, W8–W10, W15, W16, W17, W19; zgodność indeksu z bazą (W13) | ocena (decyzja, zgodność z progami) | 4 h |
| 7 | Zmiana chartu/kodu (tylko wybrane ustawienia: `values.yaml`, `SEARCH_REFRESH_INTERVAL`, `ElasticsearchSearchIndexMaintenance` jeśli P11/P2 tego wymagają), dokumentacja `spec.md`, raport w `docs/reports/`, usunięcie tego planu | `implementer` wg wzorca, przegląd jeden na `medium` | 2 h |
| 8 | Kontrola na nowym serwerze dla wybranych ustawień (po wyborze serwera przez właściciela) | ocena, za zgodą na okno pomiarowe | osobna zgoda, ok. 4 h |

Razem lokalnie ok. 25 godzin zegarowych, z czego aktywna praca modelu ok. 8–10 h; kroki 1, 4 i 5 można prowadzić
równolegle z przeglądem i analizą wyników kroków 2–3, ale nie równolegle z innymi pomiarami (jedno obciążone ES na
host). Koszt tokenów: około połowa na tańszym modelu (kroki 0, 1, 4, 5, 7), druga połowa na sesji głównej (kroki 2, 3, 6,
decyzje). Pełnych biegów `make check`/testów: jeden, na końcu kroku 7, tylko jeśli zmieniamy kod.

## 6. Ryzyka i pytania do właściciela

Ryzyka:

- Pomiar na hoście współdzielonym z innymi stosami daje tylko porównania; wynik akceptacyjny wymaga okna bez innych
  stosów.
- Cache plików poza cgroup kontenera (Docker Desktop) zaburzał odczyty z dysku w raporcie ES-INDEX; krok 5 restartuje
  ES i podaje stan cache plików przy każdym wariancie, `io.stat` tylko jako dodatek.
- Hipotezy P3 i P2 dotyczą segmentów i usuniętych dokumentów, których liczba zależy od przebiegu masowej promocji z
  #1363: bez jego merge'u i bez przebudowy v7 kroki 2–3 nie mają materiału.
- Zmiana `refresh_interval` na 5–10 s wpływa na świeżość wyszukiwania po zapisie bez unieważnienia Varnisha
  (wyszukiwarka i `/` mają TTL 30–60 s); W16 i W17 muszą to pokryć, inaczej wariant odpada.
- Limit kontenera większy niż w chartcie (P7) musi zmieścić się w budżecie węzła (test `test_prod_fits_the_server`);
  PERF-7 pokazał zabicie ES przy limicie 4 GiB pod ruchem sklepu na tym samym węźle.

Pytania (jedna decyzja na pozycję, rekomendacja):

1. **Okno pomiarowe:** czy uzgadniamy jedno okno (ok. 10 h na hoście bez innych stosów) na kroki 1, 3, 6, a reszta idzie
   obok innych stosów jako porównania? Rekomendacja: tak, w nocy lub weekend, z listą stosów do wyłączenia.
2. **Force merge:** czy ustalamy, że ostatecznym wynikiem może być procedura operacyjna po masowej promocji (np.
   `only_expunge_deletes` z runbooka `infra/k8s`) zamiast ustawienia, jeśli P2 nie wystarczy? Rekomendacja: tak,
   bez automatycznego force mergu do 1 segmentu.
3. **Limit pamięci ES:** czy dobór limitu (P7) ma zostać krzywą do wyboru przy nowym serwerze, bez zmiany chartu przed
   jego wyborem? Rekomendacja: tak.
4. **`translog.durability: async` przy przebudowie (P11):** czy wolno proponować zmianę kodu `setup` przebudowy, jeśli
   zysk >10% tempa? Rekomendacja: tak, tylko dla indeksu budowanego, nie dla żywego.
5. **Zakres kontroli uwierzytelniania:** czy wystarcza jeden przebieg kontrolny z włączonym uwierzytelnianiem ES (#773)
   po przeniesieniu zmian do stosu pomiarowego? Rekomendacja: tak.
