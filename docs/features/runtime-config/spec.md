# PERF-1: konfiguracja uruchomieniowa i zasoby

Epik PERF-1 programu wydajności (`docs/features/performance-program/spec.md`). Ustawia pamięć, CPU, połączenia,
wątki, limity czasu i wolumeny usług tak, żeby obecny serwer (8 vCPU, 32 GiB RAM, 480 GB dysku) był wykorzystany
możliwie w całości, bez zwiększania jego zasobów i bez ryzyka OOM. Każde ustawienie odbiegające od domyślnego ma
uzasadnienie liczbowe albo regułę z dokumentacji technologii; reszta zostaje domyślna.

Podstawa: audyt `docs/reports/performance-audit-2026-11-25.md` (P4, P5, P14 i „Średnie i niskie”), raporty obszarów
`performance-audit-2026-11-25/findings/infra.md` i `postgres.md`, raport generowania `medium` na worf.pl
`docs/reports/demo-scale-medium-worf-2026-11-20.md`, pomiar #928 `docs/reports/search-shards-worf-2026-11-25.md`,
raport etapu A PERF-2 `docs/reports/perf-2-search-model-2026-11-25.md` (wartości Elasticsearcha mierzy etap B, [PERF-2B]). Twierdzenia o kodzie dotyczą `main`
`9d061e73`. Oznaczenia: **[PERF-0]** decyzja wymaga wyniku linii bazowej, **[server]** wymaga danych z generowania
profilu `server` na worf.pl, **[PERF-2B]** wymaga pomiaru Elasticsearcha z kryterium 2 etapu B PERF-2 (model R,
1 shard).

Wymagania programu, które epik zamyka: W15 (zasoby), warunek „zapytanie ponad limit czasu jest przerywane i zwalnia
wątek”, W3, W5 i W6 przed i po; ADR z liczbami.

Zakres: `infra/k8s/charts/shop`, `infra/k8s/environments`, `infra/k8s/tests`, `infra/k8s/argocd/apps/monitoring.yaml`,
`infra/docker-compose.yml`, `infra/postgres`, `infra/scripts/init-env.sh`, `apps/api/docker/frankenphp`, `apps/api/config`,
`apps/api/src/Shared/Infrastructure`, `apps/api/migrations` (autovacuum `catalog_product`), `apps/api/tests`,
`docs/adr/runtime-resources.md`, `docs/reports/`.

## Granice z innymi epikami

| Poza PERF-1 | Epik |
|---|---|
| linia bazowa W1–W20, zasoby `server` z Grafany, wynik generowania i reindeksu `server`; PERF-1 ich nie powtarza | PERF-0 |
| model, mapping, liczba shardów, zapytania, request cache i `refresh_interval` Elasticsearcha; pomiar sterty, pamięci i gorących danych modelu R przy docelowym limicie (kryterium 2 etapu B), z którego PERF-1 ustala limit i stertę | PERF-2 |
| `max_wait_time` FrankenPHP, pule i kolejki wątków Elasticsearcha, limit współbieżności wyszukiwarki, grace, purge i obsługa 503 w Varnishu, limit czasu w sklepie, `inFlightReq` Traefika | PERF-3 |
| tryb worker FrankenPHP, trwałe połączenia z bazą | PERF-4 |
| repliki sklepu i API | PERF-5 |
| przetwarzanie wsadowe, równoległy reindeks (`worker-indexing`, `docs/features/async-indexing/`), usuwanie starego indeksu po zamianie aliasu | PERF-6 |
| plany zapytań i nowe indeksy panelu i mapy strony (ich rozmiar wchodzi w gorące dane D2) | PERF-7 |
| indeksy zapisu, autovacuum innych tabel, retencja tabel kolejek i historii | PERF-8 |

PERF-1 nie zmienia liczby wątków FrankenPHP (zapisuje ją jawnie, Z5) ani pul wątków Elasticsearcha. Repliki
`worker-indexing` liczy w budżecie pamięci i połączeń z wartością z chartu. PERF-7 korzysta ze `statement_timeout`
i odpowiedzi 503 z PERF-1. Chart i compose zmieniają też PERF-2 B i ASYNC-INDEXING: kolejność merge'ów wspólnych plików
(`values.yaml`, `docker-compose.yml`) sesje uzgadniają przed zadaniami 2 i 4.

## Stan wyjściowy

| Obszar | Dziś | Dowód |
|---|---|---|
| Węzeł | 32 GiB (budżet testów 30 GiB), `allocatable` = pojemność (brak `system-reserved`, próg eksmisji domyślny 100 Mi), bez swapu; system, k3s i jądro ok. 2,1 GiB; pody ok. 5,9 GiB; dostępne minimum 14,0 GiB z 7 dni; cache plików węzła 13,8 GiB | Grafana 2026-11-25 (audyt 2.6, sekcja 4; `server-bootstrap.sh` bez rezerw) |
| Suma limitów `prod` | sklep 16,9 GiB + monitoring 1,4 GiB = 18,3 GiB z 20 GiB dopuszczonych testem; requesty CPU 4,9 + 0,36 z 7 vCPU | `environments/prod/values.yaml`, `test_workloads.py` `test_prod_fits_the_server` |
| Limity CPU | brak; 0 throttlingu, szczyt CPU węzła 64%, iowait do 18%; przy generowaniu `server` iowait do 23%, Postgres 2,3 rdzenia, Keycloak 3,8 | Grafana (audyt 2.6); [`runtime-config-baseline-2026-11-27.md`](../../reports/runtime-config-baseline-2026-11-27.md) §1.3–1.4 |
| Elasticsearch | sterta 2 GiB w limicie 4 GiB, request 1 vCPU; working set do 3589 MiB (88%) przy indeksie 1 GB. Model R przy 10 mln: gorące dane ok. 4,5 GB [SZACUNEK etapu A], nie mieszczą się w limicie 4 GiB. Na `server` (10 mln, 4 shardy, indeks 9,6 GB): working set 3,7–4,1 GiB z 4 GiB, RSS 2,9 GiB, a każdy zimny listing czyta 1–4 GiB z dysku | #928, audyt P5, raport etapu A sekcja 8, `server-profile-baseline-worf-2026-11-26.md`, `runtime-config-baseline-2026-11-27.md` §1.2 |
| Postgres | wyłącznie wartości domyślne PG 18 (`shared_buffers` 128 MB, `work_mem` 4 MB, `max_wal_size` 1 GB, `jit` on, bez `pg_stat_statements`, bez limitów czasu); limit 2 GiB; proces do 70 MiB, reszta limitu to cache plików; `/dev/shm` 64 MB; `max_connections` 100; bez archiwizacji WAL i slotów | audyt P4, `postgres.md` K1–K3 |
| Postgres przy generowaniu `medium` | 2,52 rdzenia, working set 357 MiB; lokalnie (nadpisanie `prod`): pamięć nieodzyskiwalna 242 MiB, cache plików 1983 z 2048 MiB, szczyt `pg_wal` 1056 MiB, 81 checkpointów wymuszonych i 8 czasowych w 58 min | raport z 2026-11-20; [`runtime-config-baseline-2026-11-27.md`](../../reports/runtime-config-baseline-2026-11-27.md) §2 |
| Postgres przy generowaniu `server` | cache plików cgroupy 1,83–1,99 GiB przez 24 h, czyli przy limicie, przy `MemAvailable` węzła 13,3–14,7 GiB; ok. 2 815 checkpointów wymuszonych rozmiarem WAL w ok. 10 h generowania (w szczycie co ok. 8 s); w reindeksie i weryfikacji pojedyncze strony 8 KB (4–10 tys. IOPS) przy 0,2–0,4 rdzenia; `demo-data:verify` miał ok. 6,8 h (limit 24 h liczy cały Job) i się nie skończył; bez eksportera Postgresa i metryk dysku urządzenia (`node_disk_*`, `node_pressure_*`, #976) | [`runtime-config-baseline-2026-11-27.md`](../../reports/runtime-config-baseline-2026-11-27.md) §1, §3 |
| API | tryb klasyczny, `num_threads` domyślne 2 × CPU = 16 (w k3d `load` 20), `memory_limit` 256M × 16 = 4 GiB przy limicie 2 GiB; 87 MiB w spoczynku | `Caddyfile`, `docker/php/conf.d`, raport z 2026-11-20 |
| Redis | bez `maxmemory` (polityka domyślna `noeviction` nie działa bez limitu), RDB domyślne, limit 512 MiB; zastosowania w sekcji „Redis” | `templates/redis.yaml`, kod (sekcja „Redis”) |
| Varnish | `malloc` 100 MB (domyślne obrazu), Transient bez limitu, limit poda 512 MiB | `templates/varnish.yaml` |
| Keycloak | sterta 512m–1g w 2 GiB, pula bazy domyślnie do 100 połączeń, 3,9 rdzenia przy generatorze kont; RSS 0,94 GiB przed importem i 1,36 GiB po imporcie 1 mln kont `server`; lokalnie szczyt 6 połączeń przy imporcie 100 tys. kont | `templates/keycloak.yaml`, audyt, [`runtime-config-baseline-2026-11-27.md`](../../reports/runtime-config-baseline-2026-11-27.md) §1.2, §2.3 |
| imgproxy | `IMGPROXY_WORKERS` domyślne 2 × CPU = 16 przy źródłach do 50 MP i limicie 1 GiB | `templates/imgproxy.yaml` |
| Wolumeny | `local-path` (rozmiar nieegzekwowany): Postgres 10Gi, Elasticsearch 10Gi; zmierzony szczyt użycia `/` przy generowaniu i reindeksie `server` (4 shardy, `max_wal_size` 1 GB) 103,1 GB z 207 GB (192,9 GiB), czyli 50%; przed generowaniem 34,2 GB | `charts/shop/values.yaml`, [`runtime-config-baseline-2026-11-27.md`](../../reports/runtime-config-baseline-2026-11-27.md) §1.6 |

## Zasady konfiguracji

**Z1. Pamięć: request to zmierzony szczyt z zapasem, limit to pułap usługi; requesty mieszczą się w węźle, limity mogą go
przekroczyć.** Reguła węzła to decyzja **D1**.

Fakty, na których stoi zasada (cgroup v2, dokumentacja jądra i Kubernetesa):

- `memory.current` kontenera obejmuje pamięć anonimową, `shmem` (tmpfs, `/dev/shm`, `shared_buffers` Postgresa), cache
  plików i pamięć jądra przypisaną do cgroupy (slab, bufory gniazd, tablice stron). Przy limicie jądro odzyskuje cache
  plików i odzyskiwalny slab; OOM następuje, gdy reszta nie mieści się w limicie. Bez swapu `shmem` jest nieodzyskiwalny.
- cAdvisor na cgroup v2: `container_memory_rss` = `anon` (bez `shmem`), `container_memory_cache` = `file` (z `shmem`),
  `container_memory_working_set_bytes` = `memory.current` − `inactive_file` (z aktywnym cache i pamięcią jądra). Żadna
  seria nie podaje pamięci nieodzyskiwalnej wprost: lokalnie liczymy ją z `memory.stat` (`anon` + `shmem` +
  `slab_unreclaimable` + `kernel_stack` + `pagetables` + `sock`), na serwerze jako `rss` + `shmem` znany z konfiguracji
  (`shared_buffers`, zajętość `/dev/shm`) + zmierzony lokalnie narzut jądra. Zadanie 1 porównuje obie metody na tym
  samym kontenerze.
- Kubelet liczy `memory.available` węzła z `working_set`, więc aktywny cache plików liczy się jako zajęty. Poniżej progu
  `evictionHard` eksmituje najpierw pody, których zużycie najbardziej przekracza request, zanim jądro odbierze im cache.
  Pod z dużym cache ponad requestem (Postgres, Elasticsearch) jest pierwszym kandydatem. To udokumentowane zachowanie
  Kubernetesa (node-pressure eviction).

Reguła (D1, decyzja właściciela 2026-11-29):

- `requests.memory` = zmierzony szczyt zużycia usługi (pomiary zadania 1 i raportu, sekcje 5, 9 i 10) z zapasem, nie mniej
  niż wynika z konfiguracji (sterta JVM, `shared_buffers` + `maintenance_work_mem` × procesy + `autovacuum_work_mem`
  × workery, `maxmemory` Redisa, `VARNISH_SIZE`);
- `limits.memory` = pułap jednej usługi z zapasem nad szczytem; Postgres i Elasticsearch mają w nim cache plików;
- warunek węzła (test chartu): suma **requestów** pamięci wszystkich podów, które mogą istnieć naraz (scenariusze
  w „Budżet węzła”), z monitoringiem + system (k3s, jądro poza cgroupami podów, Argo CD, kube-system; zmierzone 2,8 GiB)
  + rezerwa węzła (próg eksmisji i zapas, 1 GiB) ≤ pamięć węzła. Harmonogram planuje pody według requestów, więc każdy
  scenariusz się uruchomi;
- suma **limitów** może przekroczyć pamięć węzła (kontrolowany overcommit). Limit poda jest co najmniej requestem i najwyżej
  pamięcią, którą węzeł daje podom (pamięć węzła − system − rezerwa). Kosztu overcommitu nie liczymy, tylko go obserwujemy:
  restarty i OOM kontenerów (`kube_pod_container_status_restarts_total`), `container_memory_rss`
  i `container_memory_cache`, PSI pamięci węzła (`node_pressure_memory_*`). Gdy węzłowi zabraknie pamięci, kubelet
  eksmituje najpierw pody najbardziej ponad requestem; wynik strojenia na worf.pl: „Pomiar”.

**Z2. CPU: requesty jako wagi pierwszeństwa, bez limitów na ścieżce żądania.** Bez limitów CPU nie ma throttlingu, a przy
rywalizacji udział w CPU wyznacza `cpu.weight` z requestu. Usługi ścieżki żądania (Elasticsearch, Postgres, API, sklep)
mają wysokie requesty; usługi wsadowe i hałaśliwe (Keycloak, workery, joby, imgproxy) niskie. Limit CPU tylko tam,
gdzie pomiar pokaże, że sama waga nie chroni ścieżki żądania (kandydat: imgproxy). Requesty to typowe zużycie, nie szczyt:
pody stałe i generator ≤ 7 vCPU, z Jobami i podami `maxSurge` wdrożenia ≤ 8 vCPU, więc pody wdrożenia też się mieszczą.

**Z3. Domyślne, chyba że pomiar albo dokumentacja mówią inaczej.** Ustawienie zmieniamy, gdy (a) pomiar pokazuje
problem, który ono usuwa, albo (b) domyślna wartość jest sprzeczna z limitem kontenera (np. `memory_limit` × wątki >
limit poda) albo zależy od liczby CPU widzianych przez proces. Każde zmienione ustawienie ma w ADR wartość, powód
i pomiar.

**Z4. Jedno miejsce na ustawienie.** Ustawienia Postgresa niezależne od pamięci są w jednym pliku
`infra/postgres/postgresql.conf` montowanym w compose i (dowiązaniem jak `default.vcl`) w chartcie; wartości zależne od
pamięci przekazuje `-c` z `values.yaml` środowiska. Zmiana pliku restartuje pod (suma kontrolna w adnotacji jak
w Varnishu).

**Z5. Jawne wartości tam, gdzie domyślne zależą od liczby CPU.** `num_threads` FrankenPHP i `IMGPROXY_WORKERS` są
zapisane w konfiguracji, więc `prod`, `load` (k3d z ≥ 10 CPU) i compose działają tak samo.

**Z6. Bez nowych usług i własnych narzędzi.** Bez PgBouncera, huge pages, eksportera Varnisha i Redisa, własnych
skryptów diagnostycznych. Pomiar natywnymi widokami (`pg_stat_*`, `_nodes/stats`, `varnishstat`, `memory.stat`,
`INFO`) lokalnie i natywnymi komponentami Alloy na serwerze (**D7**).

## Ustawienia

Kolumna „Kiedy”: **teraz** – wartość wynika z kodu i dokumentacji, zadanie ją wprowadza; **[…]** – zadanie ustala
wartość po wskazanym pomiarze; podana wartość to kandydat, punkt startu pomiaru.

### Postgres

| Ustawienie | Dziś | Proponowane | Uzasadnienie | Kiedy |
|---|---|---|---|---|
| `shared_preload_libraries` | – | `pg_stat_statements,auto_explain` | `pg_stat_statements`: jedyne natywne źródło kosztu zapytań bez logowania parametrów; warunek pomiaru W3, W5, W6; `auto_explain`: plan wolnego zapytania (niżej) | teraz |
| `pg_stat_statements.track_utility` | on | off | polecenia użytkowe (np. `ALTER ROLE … PASSWORD`) mogą trafić do widoku z literałami; koszt zapytań ich nie potrzebuje | teraz |
| `track_io_timing` | off | on | czas odczytów w `pg_stat_statements` i `pg_stat_database` odróżnia brak pamięci od kosztu CPU; narzut zależy od zegara, zadanie sprawdza go `pg_test_timing` lokalnie | teraz |
| `log_lock_waits` | off | on | blokady dłuższe niż `deadlock_timeout` (1 s) widoczne w logu; sam komunikat ma tylko numery procesów i typ blokady | teraz |
| `log_error_verbosity` | default | `terse` | bez linii DETAIL, HINT, QUERY i CONTEXT, które niosą wartości kluczy, wiersze `COPY` i treść zapytań zakleszczenia (sekcja „Dane w logach i metrykach”) | teraz |
| `log_min_error_statement` | `error` | `panic` | bez tekstu zapytania przy błędzie; zapytanie identyfikuje `pg_stat_statements` | teraz |
| `log_min_duration_statement` | -1 | 500 ms | tekst zapytania dłuższego niż 500 ms w logu (`docs/features/ops-guards/spec.md`, D1); literały w tekście maskuje Alloy | teraz |
| `log_parameter_max_length` | -1 | 0 | log wolnego zapytania przygotowanego bez wartości jego parametrów | teraz |
| `auto_explain.log_min_duration`, `auto_explain.log_parameter_max_length` | -1, -1 | 500 ms, 0 | plan szacunkowy (bez `log_analyze`, który mierzyłby każdy węzeł każdego zapytania) zapytania wolniejszego niż próg `log_min_duration_statement`; linie planu zaczynają się tabulatorem i mogą nieść wartości parametrów planu niestandardowego, więc Alloy zastępuje je w całości, a plan czyta się w logu poda (`docs/stack.md`, „PostgreSQL”) | teraz |
| `wal_compression` | off | `lz4` | mniej zapisu WAL z pełnymi obrazami stron przy generatorze i reindeksie, mniej I/O na wspólnym dysku | teraz |
| `max_wal_size` | 1 GB | 8 GB (start) | rzadsze checkpointy wymuszone rozmiarem przy generatorze (4 procesy COPY; `medium`: 81 wymuszonych wobec 8 czasowych, raport zadania 1); miara: `pg_stat_checkpointer.num_requested` wobec `num_timed`. Limit miękki: przy ciężkim zapisie WAL rośnie ponad niego, dopóki checkpoint nie nadąży; budżet dysku liczy zmierzony szczyt `pg_wal` (D6) | wartość startowa; potwierdza ją pomiar na `server` |
| `checkpoint_timeout` | 5 min | 15 min (start) | razem z `max_wal_size`; dłuższe odtwarzanie po awarii jest dopuszczalne na etapie demo | wartość startowa; potwierdza ją pomiar na `server` |
| `shared_buffers` | 128 MB | `prod` i `load`: 1 GB przy limicie 10 GiB (D2), `ci` i compose: 128 MB | gorące indeksy sklepu `server` to ok. 9,5 GB; bufory są `shmem` (nieodzyskiwalne), więc wchodzą w request; reszta gorących danych w cache plików; wariant zmierzony na `medium` (raport zadania 1, sekcja 8) | teraz; potwierdzone strojeniem na worf.pl |
| `effective_cache_size` | 4 GB | `prod` i `load`: 8 GB (`shared_buffers` + cache plików w limicie) | tylko informacja dla planera, musi odpowiadać Z1 | razem z D2 |
| autovacuum `catalog_product` | 20% wierszy (`*_scale_factor` 0,2, insert 0,2, analyze 0,1) | 1% wierszy dla vacuum, wstawień i analyze (parametry tabeli, migracja) | na `server` po generatorze tabela nie doszła do progu 20%, mapa widoczności spadła do 75%, a ścieżki index-only panelu czytały stertę: 85–118 s zamiast 1,3 s po VACUUM (PERF-7, raport, sekcja 10.4) | teraz |
| autovacuum `inventory_stock_item`, `pricing_variant_price` | 20% wierszy (6 mln przy 30 mln wierszy) | 0,1% martwych wierszy (`autovacuum_vacuum_scale_factor` 0,001, ok. 30 tys.), `vacuum_index_cleanup = on`, `autovacuum_vacuum_cost_delay` 10 ms (parametry tabel, migracja) | aktualizacje stanów i cen nigdy nie są HOT, więc tylko vacuum sprząta martwe wersje i przywraca bity mapy widoczności, a do tego odczyty index-only ofert czytają stertę (na worf.pl 40% i 27% sięgnięć); `auto` pomija sprzątanie indeksów, gdy mniej niż 2% stron ma martwe pozycje, i te strony zostają poza mapą; jeden przebieg czyta indeksy tabeli (3,1 i 3,6 GB), więc próg ogranicza częstość: stany co ok. 45 min (skala 0,2) albo 9 min (skala 1,0), ceny co ok. 2 h albo 25 min, W17 co ok. 4,5 min; opóźnienie 10 ms ogranicza przebieg do ok. 80 MB/s | teraz |
| `work_mem` | 4 MB | bez zmiany, chyba że `pg_stat_statements.temp_blks_written` pokaże sortowania na dysku w ścieżkach W3–W6 | ścieżki sklepu sortują setki wierszy; `work_mem` × połączenia × węzły planu to ryzyko OOM | [PERF-0] |
| `maintenance_work_mem` | 64 MB | 256 MB | budowa indeksów i VACUUM na tabelach 10 mln wierszy; używane przez 1–4 procesy naraz; 512 MB × 4 procesy generatora zajęłoby sam request Postgresa | teraz (wchodzi w request) |
| `autovacuum_work_mem` | -1 (`maintenance_work_mem`) | 128 MB | `autovacuum_max_workers` (3) × 128 MB zamiast × 256 MB; VACUUM tabel 10 mln wierszy mieści listę martwych krotek | teraz (wchodzi w request) |
| `jit` | on | decyzja z `pg_stat_statements.jit_*_time` | wyłączamy, jeśli czas kompilacji JIT jest istotną częścią zapytań API; inaczej domyślne | [PERF-0] |
| `random_page_cost` | 4 | bez zmiany | zmienia plany; zmieniamy tylko po planie `EXPLAIN` pokazującym zły wybór (PERF-7, PERF-8) | – |
| `max_connections` | 100 | 150 | API 32 na pod (2 × 32 przy wdrożeniu) z workerami i Keycloakiem to 111 połączeń; procesy połączeń to ok. 384 MB w requeście Postgresa (2,5 MB × 150) | teraz (wchodzi w request) |
| `/dev/shm` | 64 MB | `emptyDir` `Memory` 1 GiB (chart), `shm_size` (compose) | zapytania równoległe używają `dynamic_shared_memory_type=posix`; za mały segment kończy zapytanie błędem; zajętość jest `shmem` poda i wchodzi w request | teraz |

Plik `infra/postgres/postgresql.conf` zastępuje plik katalogu danych (`config_file`), więc powtarza też to, co
zapisuje w nim initdb obrazu i co różni się od wartości domyślnych Postgresa: `listen_addresses`,
`default_text_search_config`, `timezone`, `log_timezone` i `lc_*`.

**Budżet połączeń** (zapisany w ADR i w komentarzu `values.yaml`): API 32 (trwałe połączenie na
wątek przez całe życie poda, w trakcie wdrożenia 2 × 32; `docs/features/api-runtime/spec.md`, R5), workery 7 (relay 1, events 1, notifications 4, commands 1), `worker-indexing` × repliki z chartu (do 8 w `prod`), joby cykliczne 3, reindeks albo generator 4, kopia
zapasowa 1, eksporter Alloy 1, Keycloak `KC_DB_POOL_MAX_SIZE` (kandydat 20; zmierzony szczyt w generatorze kont
i przy logowaniach lokalnie), rezerwa superużytkownika 3. Razem 79 ze 150 przy 8 replikach `worker-indexing`, 111 podczas wdrożenia API.

### Limity czasu w bazie

| Proces | `statement_timeout` | `idle_in_transaction_session_timeout` | `lock_timeout` |
|---|---|---|---|
| API (żądania HTTP) | 3 s | 60 s | – (ograniczony przez `statement_timeout`) |
| API, trasy z wyjątkiem (lista niżej) | 90 s | 60 s | – |
| workery Messengera | 60 s | 60 s | – |
| migracje (`doctrine:migrations:*`) | 0 | 0 | 5 s (DDL czekający na blokadę nie zatrzymuje ruchu); bez limitu dla instrukcji `CONCURRENTLY` (niżej) |
| generator, reindeks, kopia, pozostałe komendy konsoli | 0 | 0 | – |

Wartości przyjął właściciel 2026-11-27 (wariant „3 s wszędzie, wyjątki”); limit nie może przerywać poprawnych operacji
panelu, eksportów, generatora, indeksowania ani zadań asynchronicznych i nie ogranicza funkcji ani współbieżności.

- `statement_timeout` dotyczy jednej instrukcji, nie całego żądania: żądanie złożone z wielu krótkich zapytań nie
  przekracza limitu, a instrukcja czekająca na blokadę kończy się tym samym limitem.
- Wartość 3 s: powyżej maksimum W7 z zapasem i powyżej 2,5 × najdłuższe `max_exec_time` ścieżek sklepu W3–W6 (≤ 4 ms na
  `medium`, [`runtime-config-baseline-2026-11-27.md`](../../reports/runtime-config-baseline-2026-11-27.md) §5.3). Wartość
  wyjątku 90 s to limit jednej instrukcji, nie żądania: żądanie może wykonać kilka instrukcji z limitem (lista zamówień
  wykonuje dwie, stronę i licznik), więc 90 s nie gwarantuje odpowiedzi przed limitem Cloudflare (100 s), a jedynie
  ogranicza czas, przez który jedna instrukcja zajmuje połączenie i wątek. Zapytanie, którego klient już nie czeka, biegnie
  w Postgresie do swojego limitu, więc limit 0 nie zwalnia połączenia.
- Mechanizm: middleware sterownika DBAL (`App\Shared\Infrastructure\Persistence\Timeout`) ustawia na sesji
  `statement_timeout`, `idle_in_transaction_session_timeout` i `lock_timeout` przed następną instrukcją połączenia
  (i przed rozpoczęciem transakcji), jeśli sesja ma inne wartości niż wynikają z bieżącego profilu procesu. Profil
  wybierają zdarzenia: żądanie główne (po routerze, z nazwą trasy; koniec w `kernel.terminate`), `WorkerStartedEvent` i
  `WorkerStoppedEvent` Messengera, polecenie `doctrine:migrations:*` (`console.command`). Bez zdarzenia profil to
  `console`: 0. Profil żądania jest wybierany przy każdym żądaniu, więc połączenie używane przez kolejne żądania (tryb
  worker FrankenPHP) nie zachowuje limitu poprzedniego, także trasy z wyjątkiem. Ta sama reguła działa w compose,
  w podach i w testach, bez zmiennych środowiska i zmian chartu. Wartości, lista tras z wyjątkiem i profile są w jednym
  miejscu: parametry `app.database_timeouts*` w `apps/api/config/services.yaml`.
- Instrukcje `CONCURRENTLY` (`CREATE`/`DROP INDEX`, `REINDEX`, `DETACH PARTITION`) nie mają `lock_timeout`: czekają na
  każdą transakcję starszą od siebie (zapytanie panelu do 90 s, worker do 60 s, generator, reindeks i `pg_dump` bez limitu),
  a w czasie czekania nikogo nie blokują, więc limit zakończyłby je tylko błędem 55P03 z nieważnym (`INVALID`) indeksem,
  a ponowienia Joba `migrate` kończyłyby się tak samo (zmierzone: transakcja otwarta z `SELECT` na tabeli i
  `CREATE INDEX CONCURRENTLY` z `lock_timeout` 5 s kończy się po 5 s błędem i zostawia indeks `indisvalid = f`).
  Middleware rozpoznaje taką instrukcję po tekście SQL (`TimeoutConnection::isConcurrentDdl`), wysyła ją bez
  `lock_timeout` i przywraca limit przy następnej instrukcji, więc reguła obejmuje każdą obecną i przyszłą migrację,
  niezależnie od tego, kto ją uruchamia. Test przegląda wszystkie migracje i wymaga, żeby każda instrukcja
  `CONCURRENTLY` z `addSql()` była rozpoznana; test integracyjny sprawdza budowę indeksu czekającą na starszą
  transakcję dłużej niż `lock_timeout` migracji.
- Przerwana instrukcja (`SQLSTATE 57014`) daje w API 503 z `Retry-After: 5` i komunikatem po polsku w formacie błędów API
  (`detail`: „Zapytanie trwało zbyt długo i zostało przerwane. Spróbuj ponownie za chwilę."); także gdy wyjątek jest
  w łańcuchu `previous`. Transakcja bezczynna dłużej niż limit traci połączenie i blokady
  (następna instrukcja dostaje błąd połączenia).

**Inwentarz tras HTTP.** Wyjątek (90 s) dostaje trasa, której zapytanie ma koszt rosnący z rozmiarem tabeli (pełny skan,
agregat bez ograniczenia, operacja masowa bez stałego limitu partii) albo zmierzona powyżej 1/2,5 limitu (1,2 s).
Trasa ograniczona stałym limitem albo indeksem wyjątku nie dostaje. Źródło: PM = pomiar PERF-7
(`admin-queries-baseline-2026-11-27.md`, ZM na `medium`, SZ szacunek dla `server`), K = odczyt kodu.

| Trasa | Wyjątek | Uzasadnienie |
|---|---|---|
| `catalog_backoffice_products` (`GET /api/v1/admin/products`), `inventory_backoffice_stock` (`GET /api/v1/admin/stock`), `pricing_backoffice_prices` (`GET /api/v1/admin/prices`) | nie | K: strona i licznik idą z indeksu wyszukiwania (`filter`, `search_after`, `track_total_hits` 10001), reszta zapytań po id strony (`summaries`, klasy VAT, warianty, ceny i stany wariantów strony) albo po indeksie częściowym (tryb `level` stanów: `inventory_stock_item_*_stock_idx`, strona i licznik z limitem). Ścieżka awaryjna do bazy (indeks niedostępny, wolny albo starszej definicji) ma najwyżej 2 jednoczesne zapytania na całe API i limit 3 s żądania; przerwane dają 503 z `Retry-After` (`docs/features/admin-queries/spec.md`, D14) |
| `ordering_backoffice_orders` (`GET /api/v1/admin/orders`) | tak | PM: fragment bez liter i cyfr (`#!#`, `---`) bierze kandydatów z indeksu bigramów, a pozostałe fragmenty z indeksu trygramów; koszt rośnie z liczbą trafień i długością list pozycji (fragment gęsty, np. `a.b` licznik ZM 258 ms), nie z tabelą. Wyjątek zostaje do pomiaru PERF-7-7 na `server` (przed zmianą skan dla `#!#`: SZ 1,2–1,5 s) |
| `ordering_backoffice_customers` (`GET /api/v1/admin/customers`) | tak | PM: fragment bez liter i cyfr bierze kandydatów z indeksów bigramów, pozostałe z indeksów trygramów; koszt rośnie z liczbą trafień, nie z tabelą (przed zmianą skan `ordering_customer`: ZM 25 ms, SZ 0,22 s). Wyjątek zostaje do pomiaru PERF-7-7 na `server` |
| `ordering_sales_report` (`GET /api/v1/admin/reports/sales`) | tak | K: sumy z `ordering_sales_hour` (do 16 wierszy na godzinę obu okresów) i ranking z `ordering_sales_product_day` (wiersze produktów dni okresu, 10 lat to dziesiątki milionów); koszt rośnie z długością zakresu (`docs/features/sales-reports/spec.md`, „Pomiar”) |
| `backoffice_audit_entries` (`GET /api/v1/admin/audit-entries`) | tak | K: aktor i zasób mają własne indeksy, ale filtr samej czynności albo typu zasobu czyta indeks `(occurred_at, id)` z filtrem, więc rzadka wartość przegląda wpisy całego roku (do ok. 36 mln przy górnym wolumenie, `docs/features/audit-log/spec.md`) |
| `backoffice_dashboard` | nie | K: liczniki z limitem (do 1000), sprzedaż z `ordering_sales_hour` (stała liczba wierszy), liczba produktów z `pg_class`; limit dotyczy każdej instrukcji osobno. Nie mierzone przez PERF-7 |
| `catalog_backoffice_category_tree`, `catalog_category_tree`, `catalog_category_redirect`, `catalog_backoffice_tax_classes` | nie | K: tabele kategorii i klas VAT (rozmiar nie rośnie z produktami); liczniki produktów kategorii z limitem (`DbalCategoryProductCounts`, PM: ZM 10 ms) |
| `catalog_product_list`, `cart_product_offers` | nie | K: wyszukiwanie w Elasticsearchu |
| `catalog_product_details`, `storefront_product_view`, `catalog_backoffice_product`, edycja, tworzenie, publikacja, wycofanie, zdjęcia produktu, kategorie (tworzenie, edycja, przeniesienie, usunięcie) | nie | K: jedna encja po kluczu albo indeksie unikalnym; przeindeksowanie poddrzewa kategorii idzie asynchronicznie partiami po 500 (`ReindexCategoryBatchHandler`, id produktów z Elasticsearcha) |
| `pricing_promotion*`, `pricing_discount_code*`, `pricing_price_history`, `pricing_change_price` | nie | K: listy stronicowane z `LIMIT` i licznikiem z limitem; licznik wariantów promocji i użyć kodu po indeksie (PM: kody ZM 3 ms, SZ 16 ms); promocja ma najwyżej 1000 wariantów (`Promotion::MAX_VARIANTS`) |
| `inventory_stock_history`, `inventory_correct_stock`, `inventory_receive_stock` | nie | K: jeden wariant, stronicowanie kursorem |
| `ordering_backoffice_order`, `ordering_backoffice_customer`, zmiana statusu, numer przesyłki, zwrot | nie | K: jedno zamówienie albo klient po kluczu; historia zamówień klienta z indeksu po kliencie |
| `ordering_customer_*`, `ordering_guest_place`, koszyki (`cart_*`), płatności (`payment_*`), webhook, symulator płatności, `delivery_*`, `customer_me`, `backoffice_me`, `health` | nie | K: operacje na jednym koszyku, zamówieniu albo płatności po kluczu; zamówienie to jedna transakcja z blokadą rekordów stanu koszyka (rozmiar koszyka) |

Eksportów i operacji masowych o rozmiarze zależnym od tabeli nie ma w API HTTP (panel nie ma tras eksportu, a promocje
mają limit wariantów); komendy o takim rozmiarze (generator, reindeks, kopia, `ordering:expire-overdue`) są poleceniami
konsoli z limitem 0. Nowa trasa, która czyta całą tabelę, dopisuje się do `app.database_timeouts.long_routes`, ta
ograniczona limitem albo indeksem nie.

**Workery.** Każdy handler Messengera pracuje na jednej encji albo na partii o stałym rozmiarze, więc oba workery mają
limit 60 s: `outbox` i `events` (przekazanie zdarzenia, `IndexProduct` jednego produktu, wiadomości e-mail, odświeżenie
cache sklepu, `SyncStockRecordsOnProductChange` i `RepriceOnTaxClassChange` jednego produktu), `payment_simulator`,
`scheduled` (`ExpireUnpaidOrder` jednego zamówienia), `promotions` (`PromotionBoundaryReached` i
`RefreshPromotionProducts` do 1000 wariantów) i `jobs` (`ReindexCategoryBatch`: partia 500 produktów, a id podzbioru
dostarcza Elasticsearch). Żaden transport nie dostaje 0. Pomiar czasu najdłuższego zapytania workera po zmianie: zadanie 6.

### Elasticsearch

| Ustawienie | Dziś | Proponowane | Kiedy |
|---|---|---|---|
| sterta | 3 GiB (`-Xms3g -Xmx3g`), cache zapytań 20% sterty | 3 GiB (D3, PERF P4): cache zapytań przy 10% z 2 GiB przelewał się na 40 mln dokumentów Lucene (5% trafień) | teraz; do potwierdzenia pomiarem na worf.pl |
| limit pamięci | 12 GiB | 12 GiB, request 5 GiB (sterta i pamięć poza nią, szczyt 2,9 GiB na `server`): reszta limitu to cache plików indeksu; lokalnie cache 2,3 zamiast 1,4 GiB usunął błędy burstu W8 (raport, sekcja 10.1), a przy limicie 4 GiB sam sklep w tempie nominalnym W1 zakończył się OOM (PERF-7) | teraz; potwierdzone strojeniem na worf.pl, W8 bez pomiaru akceptacyjnego |
| request CPU | 1 | 1,5 (Z2: typowe zużycie; szczyt 2,2 rdzenia pod obciążeniem PERF-2B) | teraz |
| `node.processors`, pule wątków | domyślne | bez zmiany (brak limitu CPU; pule to PERF-3) | – |
| `bootstrap.memory_lock` | – | bez zmiany (węzeł bez swapu) | – |

Elasticsearch zaleca stertę najwyżej połowę pamięci i resztę dla cache systemu plików; przy limicie kontenera ta reszta
musi być w limicie (Z1). Presja sterty na worf.pl (1,4–1,85 z 2 GiB po GC, wymuszone GC przy wyłączniku) różni się od
lokalnej (0,6–0,7 GiB) przy tych samych zapytaniach W8; przyczyny lokalny pomiar nie pokazuje, więc wynik W8 z profilu
lokalnego nie jest spełnieniem kryterium na `server`. Strony głębokie i frazy (W1) lokalnie nie zależą od pamięci
(ok. 0,3 s już przy 4 GiB): należą do optymalizacji wyszukiwarki, nie do PERF-1.

### API (FrankenPHP)

- 32 wątki żądań jawnie w każdym trybie (`num` workera albo `num_threads`, pliki `docker/frankenphp/php-*.caddy`,
  `docs/features/api-runtime/spec.md`, R7) (Z5); zmiana liczby to PERF-3 albo PERF-4.
- Pamięć: request 512 MiB (szczyt 511 MiB przy 16 równoległych najcięższych żądaniach, raport, sekcja 10.2; przy 32 wątkach
  szacunek ok. 1 GiB, niezmierzony, a budżet węzła nie mieści większego requestu podczas wdrożenia), limit 2 GiB poniżej
  32 × `memory_limit` 256M; `memory_limit` 256M zostaje jako limit pojedynczego żądania. Eksportów panelu
  i długiego obciążenia osobno nie mierzymy: należą do W14, które nie ma pomiaru akceptacyjnego.
- Klienci HTTP API (`config/packages/framework.yaml`): wspólny `http_client` ma 2 s bezczynności i 5 s łącznie, bez
  ponowień; używa go discovery i JWKS OIDC (pakiet security bierze zawsze `http_client`) i krótkie wywołania w żądaniu
  (Keycloak admin, RabbitMQ, sondy). Garage (`app.s3_client`) ma własny klient `garage.client`: 30 s bezczynności,
  300 s na całe wywołanie razem z ponowieniami (pliki do 64 MB) i do 3 ponowień po 0,5, 1 i 2 s, tylko dla GET, HEAD, PUT i DELETE (błąd transportu,
  500, 502, 503, 504); POST (`CreateMultipartUpload`, `CompleteMultipartUpload`) nie jest ponawiany. Klient puli zdjęć
  demo i administracji Keycloaka w generatorze mają własne limity (`config/services.yaml`).

### Redis

Zastosowania (kod `main`; cache OIDC i granic mapy strony są w puli plikowej API, nie w Redisie):

| Klucze | Kto | TTL | Skutek usunięcia |
|---|---|---|---|
| `session:<id>` | sklep, sesja klienta | czas życia refresh tokena | wylogowanie |
| `login:<id>` | sklep, transakcja logowania | 600 s | nieudane logowanie w toku |
| `login-rate:<klucz>`, blokada odświeżenia tokena | sklep | okno limitu, kilka sekund | otwarcie limitu logowań, podwójne odświeżenie |
| liczniki limiterów (`cache.rate_limits`) | API | okno limitera | otwarcie limitu zamówień, płatności, webhooków, koszyków gościa, podglądu kodu |
| blokady limiterów | API | 5 s | równoległe żądania ponad limit |

Każdy klucz ma TTL, ale żaden nie jest cache: usunięcie dowolnego łamie gwarancję. Dlatego polityka usuwająca
(`volatile-lru` i każda inna) jest niedopuszczalna.

- `maxmemory-policy noeviction` jawnie i `maxmemory`. Bez `maxmemory` zapełnienie kończy się OOM-kill procesu: znikają
  wszystkie klucze, a po restarcie wraca ostatni zrzut RDB. Z `maxmemory` Redis odrzuca zapisy, a odczyty działają.
- Zachowanie aplikacji przy odrzuconym zapisie (z kodu; zadanie 4 sprawdza je testem z małym `maxmemory`): API nie
  zakłada blokady limitera i przepuszcza żądanie bez limitu z ostrzeżeniem (fail open, ta sama ścieżka co niedziałający
  Redis, decyzja D7 `hardening`); sklep odpowiada 503 na nowe logowanie, odświeżenie tokena i licznik logowań,
  a istniejące sesje czyta dalej. Stan ten widać w ostrzeżeniach limiterów w logach (Grafana Cloud); na żądanie
  sprawdza go `bin/console rate-limit:check`.
- Żadna polityka nie chroni liczników przy zalaniu Redisa kluczami (wiele adresów). Ochroną jest `maxmemory`
  z dużym zapasem: 512 MB. Sesja zajmuje 3,6 KB i żyje 30 min bez aktywności, transakcja logowania 270 B, licznik
  logowań 44 B (raport, sekcja 10.2), więc 60 tys. jednocześnie aktywnych użytkowników (`docs/vision.md`) to ok. 216 MB
  sesji; reszta to transakcje logowania, liczniki i fragmentacja.
- RDB zostaje (sesje przeżywają restart). Zapis forkuje proces, a strony zmieniane w trakcie zapisu kopiują się
  (copy-on-write), w najgorszym razie do rozmiaru danych. Limit poda ≥ 2 × `maxmemory` + narzut (fragmentacja,
  bufory klientów); szczyt z `INFO` (`rdb_last_cow_size`, `mem_fragmentation_ratio`) w zadaniu 1.
  `stop-writes-on-bgsave-error yes` zostaje domyślne: nieudany zrzut daje tę samą ścieżkę co `maxmemory`.

### Varnish

- `VARNISH_SIZE` jawnie: 2G przy limicie 3840 MiB (request 3200 MiB). Narzut ponad cache (obiekty, wątki, VCL, alokator)
  rośnie z liczbą obiektów: 501 MiB ponad pełny magazyn 1G z 90 tys. obiektów po 11 KB (`varnishstat`: `SMA.s0.g_bytes`,
  `n_object`, pamięć kontenera, worf.pl), więc budżet liczy 128 MiB plus połowę magazynu (1152 MiB przy 2G), a limit
  trzyma zużycie pełnego magazynu w 85% (W15); pilnuje tego `infra/k8s/tests/budget.py`. Pełny magazyn 1G wystarczał
  na ok. 28 minut napływu przy 22,5 strony/s (zmierzone: ok. 36 MB/min nowej treści); przy skali W10 ok. 240 MB/min (wyliczenie, nie pomiar) to ok. 4 minuty.
- Transient: `SMA.Transient.g_bytes` w tym samym pomiarze; ograniczamy go tylko, gdy szczyt zagraża limitowi poda.

### Keycloak i imgproxy

- Keycloak: `KC_DB_POOL_MAX_SIZE` (kandydat 20), niski request CPU (Z2). Sterta bez zmiany, limit pamięci według
  zmierzonej pamięci procesu.
- imgproxy: `IMGPROXY_WORKERS` jawnie, kandydat 4; zmierzona pamięć przy 16 równoległych zimnych przetworzeniach
  największego źródła z puli zdjęć demo mieści się w limicie; zadanie dodaje limit CPU tylko, jeśli pomiar pokaże wpływ
  na ścieżkę żądania (Z2).

### Wolumeny i dysk

- Rozmiary PVC w `prod` zostają (10Gi): `volumeClaimTemplates` StatefulSetu są niezmienne, więc zmiana blokuje wdrożenie,
  a `local-path` rozmiaru nie egzekwuje.
- Budżet dysku (ADR): system i obrazy, baza, zmierzony szczyt `pg_wal` z zapasem (nie sama wartość `max_wal_size`),
  indeks × 2 przy przebudowie aliasu, Garage. Szczyt ≤ 80% dysku (próg
  `low` Elasticsearcha to 85%). Jeśli szczyt reindeksu `server` przekracza 80%, decyzja **D6**. **[server]**

## Dane w logach i metrykach

- Dziś Postgres loguje błędy z liniami DETAIL (wartości kluczy, np. adres e-mail przy naruszeniu unikalności), CONTEXT
  (np. wiersz `COPY`) i STATEMENT (tekst zapytania; parametry jako `$n`, wartości tylko w literałach). Alloy usuwa
  linie zaczynające się od `DETAIL:` i `STATEMENT:` i maskuje `Key (…)=(…)` (`test_log_masking.py`), ale przepuszcza
  CONTEXT i linie kontynuacji wielowierszowego DETAIL (zakleszczenie: `Process N: <zapytanie>`) oraz STATEMENT.
- PERF-1 dodaje takie wpisy (`log_lock_waits`, przerwania `statement_timeout`), więc usuwa je u źródła:
  `log_error_verbosity = terse` i `log_min_error_statement = panic`; `log_parameter_max_length_on_error` zostaje 0
  (domyślne). Maskowanie Alloy zostaje drugą warstwą.
- `terse` zostawia główny komunikat, a błędy danych (SQLSTATE klasy 22, np.
  `invalid input syntax for type uuid: "…"`, `invalid input value for enum`, `value "…" is out of range`) niosą w nim
  wartość wejścia. Alloy maskuje w liniach Postgresa (i w komunikacie Doctrine w logu API) każdy literał w cudzysłowie poza tym,
  który stoi po nazwie obiektu (`constraint`, `column`, `relation`, `table`, `index`, `type`, ...); formatów z wartością w serwerze
  jest ponad dwa tysiące, więc nieznany format maskuje się. Nazwy ograniczeń i kolumn zostają.
- `pg_stat_statements` trzyma tekst znormalizowany (stałe jako `$n`); `track_utility = off` wyłącza polecenia użytkowe.
  Widok czyta tylko rola z `pg_read_all_stats` (eksporter, superużytkownik); tekst zapytań nie trafia do metryk.
- Eksportery Alloy (D7): `prometheus.exporter.postgres` bez kolektora `stat_statements` i bez tekstu zapytań, DSN
  z sekretu Kubernetesa `shop-exporter` (osobnego od `shop-secrets`, bo Role nie dają dostępu do jednego klucza, a Alloy nie
  czyta haseł baz) jako wartość typu `secret`, rola tylko z `pg_monitor`; `prometheus.exporter.elasticsearch` tylko
  statystyki klastra i węzła. Etykiety serii to nazwy baz, nazwy węzłów i grupy sesji `pg_stat_activity_count` (rola, aplikacja, rodzaj backendu, stan,
  oczekiwanie: bez nich wiersze grup się zlewają i liczba sesji, z której liczy się budżet połączeń według ról, jest za niska);
  lista dozwolonych serii i ich etykiet jest w teście, który liczy też serie (ok. 140 przy trzech bazach, jednym węźle i 40
  grupach sesji). Wiersze tabeli przepływów chartu przepuszczają Alloy z `monitoring` na porty jego celów (5432, 9200,
  6379, 15692, 9180 i 9464) także przy zamkniętym sklepie, żeby okno generatora, reindeksu i pomiaru było widoczne w metrykach.

## Budżet węzła

Requesty wszystkich podów, które mogą istnieć naraz, z monitoringiem, systemem i rezerwą (test `infra/k8s/tests/budget.py`,
liczby w `docs/adr/runtime-resources.md`). Scenariusze: `ordinary` (pody stałe, monitoring, CronJoby, które mogą biec naraz
według harmonogramów), `reindex` (Job `make reindex`), `generator` (Job generatora; sklep zamknięty, pody działają) i `deployment
wave N` (Job `make reindex`, bo wdrożenie może biec w trakcie przebudowy, Joby wersji fali i pody `maxSurge` jej Deploymentów). Dla `prod` pamięć: 23,3–28,5 z 30 GiB (fala 1 liczy drugi pod Varnisha, `maxSurge`); CPU: 5,97–6,22 pod stałych z 7
vCPU, najwyżej 7,73 z 8 vCPU w fali 1 wdrożenia w trakcie przebudowy. Limity podów stałych dają razem ok. 37 GiB (overcommit).

## Ryzyka

| Ryzyko | Mechanizm | Zabezpieczenie i pomiar |
|---|---|---|
| OOM węzła | usługi naraz ponad swoimi requestami (overcommit limitów), pamięć jądra i system > pamięć węzła | Z1: requesty z systemem i rezerwą ≤ pamięć węzła (test), limit poda ≤ pamięć dla podów; restarty, OOM i PSI pamięci w metrykach; strojenie na worf.pl pod ruchem k6 |
| OOM kontenera | sterta JVM, `work_mem` × połączenia, 16 × `memory_limit`, imgproxy 16 × 50 MP, fork RDB | requesty i limity z pomiaru szczytu, `maxmemory` z zapasem na copy-on-write, `IMGPROXY_WORKERS` |
| eksmisja przez kubelet | udokumentowane: `working_set` z aktywnym cache liczy się jako zajęty; pod najbardziej ponad requestem idzie pierwszy | requesty ze zmierzonych szczytów, więc usługa bez cache plików w swoim zwykłym zużyciu nie jest ponad requestem; Postgres i Elasticsearch z aktywnym cache są ponad nim i są pierwszymi kandydatami; obserwacja eksmisji i PSI przy strojeniu; W14 bez pomiaru akceptacyjnego |
| W15 a cache plików | `working_set` obejmuje aktywny cache, więc pełny cache (cel Z1) wygląda jak przekroczenie | **D4** |
| Redis pełny | odrzucone zapisy: limity API otwarte, logowania 503 | `maxmemory` z zapasem, `noeviction`, ostrzeżenia limiterów w logach |
| dane osobowe w logach | DETAIL, CONTEXT i STATEMENT Postgresa, wartość w głównym komunikacie błędu danych | `terse`, `log_min_error_statement = panic`, maskowanie Alloy |
| blokady | zabity proces w transakcji zamówienia trzyma `FOR UPDATE` | `idle_in_transaction_session_timeout`; `log_lock_waits` |
| przeciążenie bazy | wolne zapytanie panelu trzyma wątek API i backend | `statement_timeout` dla API; 503 zamiast 500 |
| `too many clients` | pula Keycloaka do 100 przy `max_connections` 150 | `KC_DB_POOL_MAX_SIZE`, budżet połączeń |
| dysk | WAL ponad `max_wal_size` przy ciężkim zapisie, indeks × 2 przy reindeksie | budżet ze zmierzonego szczytu, alert `NodeDiskFull`, sprawdzenie miejsca przed generatorem |
| restart Postgresa przy wdrożeniu | `shared_preload_libraries` i `/dev/shm` wymagają restartu | dopuszczalne na etapie demo; wdrożenie za zgodą |

## Czego nie robimy (uproszczenia)

- Bez PgBouncera, replik odczytu, huge pages, partycjonowania (audyt: niepotrzebne przy jednej replice API).
- Bez limitów CPU dla Elasticsearcha, Postgresa, API i sklepu (throttling na ścieżce żądania).
- Bez zmian `random_page_cost` i `work_mem` bez pomiaru.
- Bez pliku `postgresql.conf` w ConfigMapie dla wartości pamięci: jeden plik dla ustawień stałych, `-c` dla zależnych
  od środowiska.
- Bez zmian k3s (`system-reserved`, progi eksmisji) i bez własnych mechanizmów zarządzania zasobami (zatrzymywanie podów, skalowanie).
- Bez kolejnych lokalnych pomiarów doboru pamięci: wartości potwierdziło strojenie na worf.pl.
- Bez eksportera Redisa i alertu Redisa: stan „Redis nie przyjmuje zapisu” widać w ostrzeżeniach limiterów w logach.
- Bez własnych pomiarów Elasticsearcha i linii bazowej: dane z PERF-2 B i PERF-0.

## Pomiar

- Konfiguracja startowa stoi na pomiarach zadania 1 i raportu (sekcje 5, 9 i 10: `medium` i lokalny profil `server`)
  oraz PERF-0 i PERF-2B na worf.pl. Kolejnych lokalnych pomiarów doboru pamięci nie ma.
- Strojenie po wdrożeniu: ruch k6 (`make -C infra/k8s measure`, mieszanki odczytu) na pełnym profilu `server` na worf.pl
  z obserwacją podów w Kubernetesie i Grafanie. Wynik: raport
  [`runtime-config-tuning-worf-2026-11-29.md`](../../reports/runtime-config-tuning-worf-2026-11-29.md). Pamięć ma zapas
  w każdej usłudze, bez OOM, restartów, wyłączników i GC starej generacji, więc wartości z repo zostają (D2, D3).
  Wzrost p95 mieszanki odczytu od 30 iteracji/s bez błędów i bez wyczerpania pamięci ani CPU węzła ma nieustaloną
  przyczynę i należy do programu PERF (`docs/features/performance-program/spec.md`).
- Pełnego pomiaru akceptacyjnego (W1–W20, W14) ten epik nie robi; stan wymagań po zakończeniu programu wydajności:
  `docs/features/performance-program/spec.md`, „Stan wymagań”. Wynik lokalny nie zamyka kryteriów bezpieczeństwa zasobów
  `server`.

## Decyzje właściciela

| ID | Decyzja | Rekomendacja | Wymaga |
|---|---|---|---|
| D1 | Reguła węzła dla Z1 | przyjęta 2026-11-29: requesty pamięci i CPU w zasobach węzła, limity z kontrolowanym overcommitem i obserwacją restartów, OOM i PSI (zastępuje sumę limitów w węźle) | – |
| D2 | Pamięć Postgresa | przyjęta 2026-11-29, limit podniesiony 2026-12-05: limit 10 GiB, `shared_buffers` 1 GB, `effective_cache_size` 8 GB, request bez zmian; limit ponad request to cache plików, który w 5 GiB był pełny przy odczycie indeksów przez generator (Grafana Cloud, 2026-12-04), autovacuum `catalog_product` po 1% wierszy; bez zmian po strojeniu na worf.pl (2026-11-29) | – |
| D3 | Sterta i limit Elasticsearcha | przyjęta 2026-11-29, zmieniona 2026-12-20 (PERF P4, `docs/reports/perf-stage3c-diagnosis-2026-12-20.md`, 9): sterta 3 GiB, limit 12 GiB, request 5 GiB, `indices.queries.cache.size` 20% (przy 10% cache zapytań przelewał się: 5% trafień, 328 tys. wstawień); do potwierdzenia pomiarem na worf.pl | – |
| D4 | Pamięć w W15 mierzona osobno: pamięć nieodzyskiwalna kontenera ≤ request; cache plików bez progu. Kontrole zostają: 0 OOM, eksmisji i restartów, minimum dostępnej pamięci węzła ≥ rezerwa, PSI pamięci `full` nie wyżej niż w linii bazowej, iowait ≤ 5% | przyjęta 2026-11-26; zmienia się tylko miara pamięci w W15, wymagania wydajnościowe W1–W14 zostają; gdy nie da się ich spełnić w budżecie, decyzja właściciela (program, zasada 7) | zmiana definicji wymagania (program, zasada 10) |
| D5 | Redis: `noeviction` z `maxmemory`, RDB z limitem poda ≥ 2 × `maxmemory` + narzut | przyjęta 2026-11-26; `maxmemory` 512 MB z rozmiaru kluczy i 60 tys. aktywnych użytkowników (sekcja „Redis”); alternatywa bez RDB usuwa ryzyko copy-on-write, ale restart wylogowuje wszystkich i zeruje limity | – |
| D6 | Dysk, jeśli zmierzony szczyt reindeksu `server` (z `pg_wal` ponad `max_wal_size`) przekroczy 80%: mniejszy `max_wal_size`, reindeks bez równoległego generatora, albo usunięcie starego indeksu tuż po zamianie aliasu (PERF-6) | otwarta: program wydajności zakończył się bez pomiaru akceptacyjnego tego szczytu | [server] |
| D7 | Metryki Postgresa i Elasticsearcha na serwerze komponentami Alloy, jeśli nie dodał ich PERF-0 | przyjęta 2026-11-26 | – |

## Kryteria akceptacji

1. Postgres w `prod`, `load`, `ci` i compose ma ustawienia z tabeli (wartości z D2), `pg_stat_statements` działa
   (`SELECT count(*) FROM pg_stat_statements`), `/dev/shm` ma ustawiony rozmiar; `make -C infra/k8s check` i test
   renderu chartu to sprawdzają.
2. Zapytanie API dłuższe niż jego `statement_timeout` (test integracyjny z `pg_sleep`) kończy się 503 z komunikatem
   po polsku w czasie limitu, a wątek i połączenie są wolne dla kolejnego żądania; komenda konsoli w kontenerze API nie ma
   tego limitu; transakcja bezczynna dłużej niż limit traci połączenie i blokady (test).
3. Każda usługa `prod` ma request pamięci ze zmierzonego szczytu i nie mniejszy niż wymaga jej konfiguracja oraz limit
   między requestem a pamięcią dla podów; test `infra/k8s/tests` sprawdza regułę węzła z D1 (requesty pamięci z systemem
   i rezerwą w każdym scenariuszu, requesty CPU ≤ 7 vCPU dla podów stałych i ≤ 8 vCPU ze scenariuszem, bez sumy limitów).
4. `num_threads`, `IMGPROXY_WORKERS`, `VARNISH_SIZE`, `KC_DB_POOL_MAX_SIZE`, `maxmemory` i `maxmemory-policy noeviction`
   Redisa są jawne w chartcie i compose; budżet połączeń w ADR. Redis przy `maxmemory` nie usuwa kluczy, a API i sklep
   zachowują się jak w sekcji „Redis” (test).
5. Na compose naruszenie unikalności, zakleszczenie, czekanie na blokadę i przerwane zapytanie nie zostawiają w logu
   Postgresa wartości ani tekstu zapytania; wartość wejścia z głównego komunikatu błędu danych (klasa 22) nie przechodzi
   przez Alloy; seria eksporterów nie ma etykiety z tekstem zapytania (test).
6. Po wdrożeniu za zgodą właściciela: strojenie na worf.pl pod istniejącym ruchem k6 na profilu `server` (sekcja „Pomiar”)
   kończy się wartościami zapisanymi w repo, bez OOM i restartów w krótkim powtórzeniu ruchu. W15 w definicji z D4, szczyt
   dysku, W8, W14 oraz W3, W5, W6 po zmianie na `server` wynik lokalny nie zamyka; ich stan po zakończeniu programu
   wydajności: `docs/features/performance-program/spec.md`, „Stan wymagań”.
7. ADR `docs/adr/runtime-resources.md` z budżetem requestów pamięci i CPU, połączeń i dysku oraz uzasadnieniem każdego
   ustawienia innego niż domyślne, z wartościami po strojeniu.
