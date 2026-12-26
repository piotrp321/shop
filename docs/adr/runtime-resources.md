# Zasoby i konfiguracja uruchomieniowa usług

## Kontekst

Cały sklep działa na jednym węźle (8 vCPU, 22,9 GiB RAM, bez swapu, 207 GB dysku; `docs/adr/k3s-argo-cd.md`). Domyślne
ustawienia Postgresa, Redisa i imgproxy, a także limity bez zasady, nie chronią węzła przed OOM i eksmisją, a baza
(63 GB, ok. 9,5 GB gorących indeksów) pracuje na buforach z domyślnych 128 MB. Specyfikacja i decyzje D1–D7:
`docs/features/runtime-config/spec.md`. Liczby i źródła: [raport pomiaru](../reports/runtime-config-baseline-2026-11-27.md)
(dalej „raport”): `medium` na stosie lokalnym z zasobami `prod` i dane `server` z Grafany. Strojenie na worf.pl pod
ruchem k6: [raport strojenia](../reports/runtime-config-tuning-worf-2026-11-29.md); to, czego nie zamknął pomiar
akceptacyjny, jest oznaczone jako otwarte.

## Decyzja

### Zasady

- **Z1 (D1).** `requests.memory` to zmierzony szczyt zużycia z zapasem, nie mniej niż wymaga konfiguracja (sterta JVM,
  `shared_buffers` z `maintenance_work_mem` × procesy Postgresa, `maxmemory` Redisa, cache Varnisha). `limits.memory` to
  pułap jednej usługi z zapasem nad szczytem; Postgres i Elasticsearch mają w nim cache plików. Requesty wszystkich podów,
  które mogą istnieć naraz, z monitoringiem, systemem (2,8 GiB) i rezerwą węzła (1 GiB) mieszczą się w 22,9 GiB.
  Suma limitów może przekroczyć węzeł (kontrolowany overcommit): limit poda jest co najmniej requestem i najwyżej
  pamięcią, którą węzeł daje podom (19,1 GiB). Pilnuje tego `infra/k8s/tests/budget.py`. Skutek overcommitu obserwujemy
  w metrykach (restarty i OOM kontenerów, `container_memory_rss` i `container_memory_cache`, PSI pamięci węzła), nie liczymy go.
  W15 mierzy pamięć nieodzyskiwalną względem requestu, cache plików bez progu (D4).
- **Z2.** Requesty CPU to wagi typowego zużycia, nie szczytu, bez limitów CPU na ścieżce żądania. Pody stałe i generator
  ≤ 7 vCPU, z Jobami i podami `maxSurge` wdrożenia ≤ 8 vCPU, więc każdy scenariusz da się zaplanować.
- **Z3.** Ustawienie różni się od domyślnego tylko wtedy, gdy pomiar pokazuje problem, który usuwa, albo domyślna
  wartość jest sprzeczna z limitem kontenera lub zależy od liczby CPU.
- **Z4.** Ustawienia Postgresa niezależne od pamięci są w `infra/postgres/postgresql.conf` (compose i chart); zależne od
  pamięci (`shared_buffers`, `effective_cache_size`) przekazuje `-c` z wartości środowiska.
- **Z5.** Liczba wątków żądań FrankenPHP (w każdym trybie API) i `IMGPROXY_WORKERS` są zapisane jawnie.
- **Z6.** Bez nowych usług: bez PgBouncera, huge pages, eksportera Varnisha i Redisa. Pomiar natywnymi widokami
  i komponentami Alloy (D7).

### Budżet requestów

Wartości z `infra/k8s/environments/prod/values.yaml`, scenariusze z `infra/k8s/tests/budget.py`: `ordinary` (pody stałe,
monitoring i CronJoby, które mogą biec naraz według harmonogramów), `reindex`, `generator` i `deployment wave N` (Job
`make reindex`, Joby wersji fali i `maxSurge` jej Deploymentów). Pod liczy się jak w Kubernetesie (większy z sumy kontenerów i największego init
containera).

Liczby dla `prod` (requesty z `environments/prod/values.yaml`, test `test_workloads.py`; węzeł ma 30 GiB, więc z systemem i rezerwą
mieści się do 30 GiB i 8 vCPU):

| Scenariusz | Pamięć z systemem i rezerwą (z 30 GiB) | CPU (z 8 vCPU) |
|---|---|---|
| `ordinary` | 23,33 | 5,97 |
| `reindex` | 23,61 | 6,08 |
| `generator` | 23,83 | 6,22 |
| `deployment wave -1`, `0`, `1`, `2`, `3` (z przebudową) | 23,64; 24,36; 28,50; 23,86; 23,86 | 6,12; 6,38; 7,73; 6,18; 6,18 |

Główne requesty pamięci: Elasticsearch 5 GiB (sterta 3 GiB i pamięć poza nią), Varnish 3200 MiB (cache 2G i narzut 1152 MiB), Postgres 2,75 GiB (`shared_buffers` 1 GB, 4 × 256 MB,
3 × 128 MB i procesy), Keycloak 1,75 GiB, osiem replik `worker-indexing` 1,5 GiB (po 192 MiB), API, sklep, RabbitMQ i Redis po 0,5 GiB.
Limity: Elasticsearch 12 GiB, Postgres 10 GiB, API 2 GiB, Redis 1152 MiB (2 × `maxmemory` + narzut); limity podów stałych
dają razem ok. 37 GiB (Varnish 3,75 GiB zamiast 0,75). Requesty CPU: Elasticsearch 1,5 (szczyt 2,2 rdzenia pod obciążeniem PERF-2B), Postgres 1, API 0,75,
sklep 0,5, Keycloak, imgproxy i generator po 0,25, `worker-indexing` po 0,05 (szczyt 0,12 przy przebudowie, poza nią bezczynne),
pozostałe 0,02–0,1.

### Wartości po strojeniu na worf.pl

Strojenie na `server` (10 mln produktów, rewizja `77d84840`) nie zmieniło żadnej wartości; właściciel przyjął je 2026-11-29.
Przy nasyceniu mieszanki odczytu k6 (ok. 35 iteracji/s) zapas był w każdej usłudze:

| Usługa | Szczyt pod ruchem | Request i limit |
|---|---|---|
| Elasticsearch | working set 5,9 GiB; sterta do 66% z 2 GiB (przed zmianą na 3 GiB), tylko młode GC, 0 zadziałań wyłączników | 5 GiB, 12 GiB (pomiar przy requeście 4 GiB) |
| Postgres | working set 1,2 GiB; 12 ze 100 połączeń, bez plików tymczasowych | 2,75 GiB, 10 GiB |
| Węzeł | dostępne co najmniej 13,7 GiB, PSI pamięci ≤ 0,07%, 0 OOM i restartów, CPU do 60% | – |

p95 mieszanki odczytu rośnie od 30 iteracji/s bez błędów i bez wyczerpania pamięci ani CPU węzła; przyczyna nie należy
do zasobów tego ADR; wynik programu PERF: `docs/features/performance-program/spec.md`, „Wynik programu”.

### Budżet połączeń Postgresa

79 ze 150, 111 podczas wdrożenia API (`max_connections` 150): API 32 (trwałe, jedno na wątek przez całe życie poda; 2 × 32 przy wdrożeniu), workery 7, `worker-indexing` według
liczby replik, CronJoby 3, reindeks albo generator 4, kopia 1, eksporter Alloy 1, Keycloak 20 (`KC_DB_POOL_MAX_SIZE`),
rezerwa superużytkownika 3. Zmierzone szczyty: `shop` 6, `keycloak` 6 przy imporcie kont (raport §5.4).

### Budżet dysku

Rozmiary wolumenów (10Gi Postgres i Elasticsearch) zostają: `volumeClaimTemplates` są niezmienne, więc ich zmiana blokuje wdrożenie,
a `local-path` rozmiaru i tak nie egzekwuje. Zmierzony szczyt `/` przy generowaniu i reindeksie `server`: 103,1 z 207 GB (50%) przy
`max_wal_size` 1 GB; przy 8 GB ok. 53% (szacunek); granica 80% (raport §1.6, §5.4).

### Ustawienia inne niż domyślne

Każde ma jedną przyczynę; pozostałe ustawienia zostają domyślne. „Spec” to `docs/features/runtime-config/spec.md`.

| Ustawienie | Wartość | Powód | Źródło |
|---|---|---|---|
| Postgres `shared_preload_libraries`, `pg_stat_statements.track_utility` | `pg_stat_statements,auto_explain`, off | koszt zapytań bez logowania parametrów; polecenia użytkowe mogłyby nieść literały | raport §5.3 |
| Postgres `auto_explain.log_min_duration`, `auto_explain.log_parameter_max_length` | 500 ms, 0 | plan wolnego zapytania z tym samym progiem co jego tekst, bez `log_analyze` i bez linii parametrów | `docs/stack.md`, „PostgreSQL” |
| Postgres `track_io_timing` | on | odróżnia brak pamięci od kosztu CPU; narzut 15,4 ns na pomiar | raport §4.3, §5.3 |
| Postgres `log_lock_waits`, `log_error_verbosity`, `log_min_error_statement` | on, `terse`, `panic` | blokady widoczne w logu, a wartości kluczy, wiersze `COPY` i tekst zapytań poza logiem | spec, „Dane w logach i metrykach” |
| Postgres `wal_compression`, `max_wal_size`, `checkpoint_timeout` | `lz4`, 8 GB, 15 min | 81 z 89 checkpointów wymuszonych na `medium`, ok. 2 815 w 10 h na `server` | raport §1.5, §2.3, §5.3 |
| Postgres `maintenance_work_mem`, `autovacuum_work_mem` | 256 MB, 128 MB | indeksy i VACUUM tabel 10 mln wierszy; 4 procesy generatora wchodzą w request (z konfiguracji, bez pomiaru budowy indeksu) | raport §5.3 |
| Postgres `shared_buffers`, `effective_cache_size`, limit | 1 GB, 8 GB, 10 GiB | −82% odczytów bloków i weryfikator 2,8–5 razy krótszy na `medium` (D2) | raport §3.1, §8 |
| autovacuum `catalog_product` | 1% wierszy (vacuum, insert, analyze) zamiast 20% | po generatorze próg 20% nie przyszedł, mapa widoczności 75%, ścieżki index-only 85–118 s zamiast 1,3 s po VACUUM | raport §10.4 (PERF-7) |
| autovacuum `inventory_stock_item`, `pricing_variant_price` | 0,1% martwych wierszy, `vacuum_index_cleanup = on`, opóźnienie kosztu 10 ms zamiast 20% | aktualizacje stanów i cen nie są HOT, więc odczyty index-only ofert czytały stertę (40% i 27% sięgnięć na worf.pl); przebieg czyta indeksy tabeli (3,1 i 3,6 GB) | spec `runtime-config` |
| Elasticsearch sterta, limit | 3 GiB, 12 GiB, cache zapytań 20% sterty | cache plików 2,3 zamiast 1,4 GiB usunął błędy burstu W8 lokalnie, sterta 3 GiB nic nie zmieniła; przy 4 GiB OOM pod samym ruchem sklepu W1 (PERF-7) (D3) | raport §10.1 |
| Postgres `/dev/shm` | 1 GiB | zapytania równoległe używają `posix`; domyślne 64 MB kończy je błędem | spec, „Postgres” |
| `statement_timeout` API | 3 s; 90 s dla trzech tras (lista w `apps/api/config/services.yaml`) | `max_exec_time` ścieżek sklepu ≤ 4 ms; trasy panelu i mapy strony rosną z tabelą | raport §5.3, spec |
| `statement_timeout` workerów | 60 s | najdłuższe zapytanie reindeksu 100 ms; każdy handler pracuje na jednej encji albo partii | raport §4.2, §6 |
| `idle_in_transaction_session_timeout` | 60 s (API, workery) | zabity proces nie trzyma blokad `FOR UPDATE` | spec |
| `lock_timeout` migracji | 5 s, bez limitu dla `CONCURRENTLY` | DDL czekający na blokadę nie zatrzymuje ruchu; limit zostawiłby nieważny indeks | spec |
| Redis `maxmemory`, `maxmemory-policy` | 512 mb, `noeviction` | żaden klucz (sesja, licznik limitera) nie jest cache; sesja 3,6 KB przez 30 min bezczynności, więc 60 tys. aktywnych użytkowników (`docs/vision.md`) to ok. 216 MB sesji | raport §10.2 |
| wątki żądań FrankenPHP (`num` workera albo `num_threads`, `docker/frankenphp/php-*.caddy`) | 32 | domyślnie 2 × CPU; jawne, żeby `prod`, `load` i compose działały tak samo | raport §9 |
| `IMGPROXY_WORKERS` | 4 | 248 MiB przy 16 równoległych zimnych przetworzeniach, domyślne 16 przy limicie 512 MiB | raport §4.1, §9 |
| `VARNISH_SIZE` | 2G | wartość jawna, niezależna od obrazu; pełny magazyn 1G trzymał 90 tys. obiektów, napływ nowej treści ok. 36 MB/min przy 22,5 strony/s (zmierzone), czyli pełny 1G to ok. 28 minut napływu, a przy 150 stronach/s (ok. 240 MB/min, wyliczenie, nie pomiar) ok. 4 minuty; `n_lru_nuked` rósł (worf.pl, 2026-12-21); kontener zużył 1525 MiB, czyli 501 MiB ponad magazyn (11 KB na obiekt), więc narzut to 128 MiB i połowa magazynu (1152 MiB), request 3200 Mi, a limit 3840 Mi trzyma zużycie w 85% (W15); 512M z limitem 768 Mi zabijał OOM killer | pomiar PERF |
| `KC_DB_POOL_MAX_SIZE` | 20 | pula domyślnie do 100 połączeń przy `max_connections` 150; zmierzony szczyt 6 | raport §4.2, §5.4 |

Przerwane zapytanie (`SQLSTATE 57014`) daje w API 503 z `Retry-After: 5`. Przy pełnym Redisie API przepuszcza żądanie
bez limitu (`warning` w logu), a sklep odpowiada 503 na nowe logowanie.

## Uzasadnienie

- Budżet requestów zamiast sumy limitów: harmonogram planuje pody według requestów, więc requesty w węźle gwarantują,
  że każdy scenariusz się uruchomi. Suma limitów w węźle wymagała limitów bliskich szczytom i zatrzymywania podów przy
  generatorze; overcommit z obserwacją presji pamięci jest typową praktyką Kubernetesa i nie ogranicza funkcji ani workerów.
- Brak limitów CPU zostawia ścieżkę żądania bez throttlingu; wagi z requestów rozstrzygają rywalizację z workerami i Jobami.
- `statement_timeout` zwalnia wątek API i połączenie, bo zapytanie, którego klient już nie czeka, inaczej biegnie
  w bazie bez końca. Wyjątek 90 s to limit jednej instrukcji, nie żądania.

## Konsekwencje

- Zmiana zasobów usługi, liczby replik, wątków albo puli połączeń zmienia ten ADR i przechodzi test `budget.py` w tym samym PR.
- Zmiana `postgresql.conf` restartuje Postgresa; wdrożenie za zgodą właściciela.
- Przy overcommicie pod ponad swoim requestem może dostać OOM albo eksmisję, gdy węzłowi zabraknie pamięci; widać to
  w restartach, OOM i PSI pamięci. Korektę wartości daje pomiar epiku, który zmienia obciążenie.
- Otwarte na `server`: W8, W15 w definicji D4, szczyt dysku (D6), W14 i W3, W5, W6 po zmianie; program wydajności
  zakończył się 2026-12-23 bez ich pomiaru akceptacyjnego (`docs/features/performance-program/spec.md`, „Stan
  wymagań”). Strony głębokie i frazy (W1) nie zależą lokalnie od pamięci: należą do optymalizacji wyszukiwarki.
