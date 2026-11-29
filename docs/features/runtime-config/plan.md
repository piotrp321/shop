# PERF-1 (RUNTIME-CONFIG) – plan zadań

Specyfikacja: `docs/features/runtime-config/spec.md`. Epik prowadzi główna sesja Claude Code z natywnymi subagentami,
z jedną gałęzią epiku (poza `epic/*`) i szkicem PR do `main` od początku. Zadania jednej fali z listą `parallel_with`
mogą iść naraz. Plan jest dokumentem roboczym: po ukończeniu epiku usuń go.

**Warunki startu.** Raport PERF-0 na `main` (linia bazowa `server`: pamięć, CPU i dysk usług z Grafany, wynik
generatora i reindeksu). D1–D5 i D7 są przyjęte (D1, D2, D3: 2026-11-29); D6 jest otwarta (według zmierzonego szczytu dysku). Kolejność merge'ów chartu
i compose z PERF-2 B i ASYNC-INDEXING sesja uzgadnia przed zadaniami 2 i 4. Wdrożenie na worf.pl i każda operacja na
serwerze wyłącznie za osobną zgodą właściciela.

## Status

| Fala | Zadania | Status |
|---|---|---|
| – | linia bazowa | właściciel 2026-11-27: zadanie 1 startuje na częściowej linii bazowej, czyli raporcie PR #972 (`server-profile-baseline-worf-2026-11-26.md`) bez czekania na jego merge; brakuje W5–W7, trzech powtórzeń, k6, zasobów usług z Grafany (uzupełnia je raport zadania 1, sekcja 1), odsetka trafień bufora, `pg_stat_checkpointer` i szczytu `pg_wal` na `server` (brak metryk: zadanie 5 i #976) |
| – | kolejność | właściciel 2026-11-27: PERF-2B (#974) merguje pierwszy, PERF-1 robi rebase zadań 2 i 4; na worf.pl: model R i przebudowa → odczyt modelu R i W8 przy obecnych limitach → D2/D3 i wdrożenie → pomiar akceptacyjny PERF-2B; każdy krok na worf.pl za osobną zgodą |
| 1 | RUNTIME-CONFIG-1 | pomiar zrobiony 2026-11-27: raport `runtime-config-baseline-2026-11-27.md` (PR #975), dane `server` z Grafany i Lokiego, `medium` na stosie `perf1` (dane zachowane, stos zatrzymany; kopia dla PERF-2B w `perf2b-8`); weryfikator: #980 |
| – | wartości oraz decyzje D2, D3, D6 | właściciel 2026-11-27: ustawienia Postgresa z raportu zadania 1, sekcja 5.3, jako konfiguracja startowa, nie ostateczna; `maintenance_work_mem` 256 MB przyjęte; `statement_timeout` API 3 s pod warunkiem sprawdzenia wszystkich objętych ścieżek: nie przerywa poprawnych operacji panelu, eksportów, generatora, indeksowania ani zadań asynchronicznych, a zmierzony endpoint dłuższy dostaje własny wyjątek (3 s wszędzie, wyjątki); wariant startowy Postgres 3,75 GiB z `shared_buffers` 1 GiB do zmierzenia na `medium` (wynik 6 GiB go nie potwierdza); limity pozostałych usług z sekcji 5.1 to kandydaci do zadania 4; limit Joba generatora zostaje 4 GiB do reprezentatywnego pomiaru; zadanie 4 liczy budżet w dwóch wariantach (sklep bez generatora i z generatorem na pełnym limicie), z replikami, równoległymi Jobami, workerami, autovacuum, chwilowymi alokacjami i zapasem, bez stałego zmniejszania Postgresa i Elasticsearcha z powodu generatora i bez ograniczania funkcji ani współbieżności; ostateczne D2/D3 po PERF-2B i zadaniu 4; lokalny profil `server` nie powstaje, pomiary na `medium`; #980 z wysokim priorytetem, przed kolejnym pełnym generowaniem i weryfikacją `server` |
| 2 | RUNTIME-CONFIG-2, RUNTIME-CONFIG-3 | zrobione 2026-11-28, scalone do gałęzi epiku po przeglądzie (2: PASS; 3: CHANGES_REQUIRED → poprawka `CONCURRENTLY` bez `lock_timeout` → PASS); `make check`, `make -C apps/api test`, `postgres-config-test` i smoke `ci` na k3d przechodzą; otwarte: `pg_stat_statements` na k3d `load` (niezweryfikowane), E2E z limitem w CI; `prod` ma bufory 1 GB przy limicie 2Gi do zadania 4, gałęzi nie wdrażamy bez niego |
| 3 | RUNTIME-CONFIG-4, RUNTIME-CONFIG-5 | 5: zrobione 2026-11-28, scalone po przeglądzie (CHANGES_REQUIRED: liczba sesji, maskowanie klasy 22, Alloy przy `shop-closed` → poprawione → DELTA: selftest poprawiony przez sesję); osobny sekret `shop-exporter`, bo Alloy nie czyta `shop-secrets`; 139 nowych serii; niezweryfikowane: `monitoring-smoke` na k3d, eksportery i PSI na worf.pl po wdrożeniu; 4: czeka na merge #974 i pomiar PERF-2B na worf.pl (D2, D3), potem budżet w dwóch wariantach (bez generatora i z generatorem 4 GiB) |
| – | uproszczenie | właściciel 2026-11-29: koniec lokalnych eksperymentów doboru pamięci; konfiguracja startowa z dotychczasowych pomiarów: Elasticsearch 5 GiB ze stertą 2 GiB, Postgres 4 GiB z `shared_buffers` 1 GB, autovacuum `catalog_product`, pozostałe usługi z zapasem; reguła budżetu na requestach z kontrolowanym overcommitem limitów (D1); W1 i W8 na `server` do optymalizacji wyszukiwarki i PERF-9; po merge'u i wdrożeniu strojenie na worf.pl pod ruchem k6 (zadanie 6); pełna akceptacja w PERF-9 |
| 3 | RUNTIME-CONFIG-4 | zrobione 2026-11-29 w PR #975 (wartości, reguła budżetu, migracja autovacuum); pomiary na lokalnym profilu `server`: raport, sekcja 10 |
| 4 | RUNTIME-CONFIG-6 | czeka na merge PR #975 i zgodę na wdrożenie na worf.pl |

## TDD i pomiar w zadaniach

TDD obowiązuje zadanie 3 (mapowanie przerwanego zapytania na 503, zakres limitu na procesy): RED i GREEN w raporcie.
Zadania konfiguracji (2, 4, 5) weryfikują się testami renderu chartu w `infra/k8s/tests`, `make -C infra/k8s check`
i komendami z kryteriów, także na ścieżce błędu, bez sztucznej fazy RED; migracja parametrów autovacuum (zadanie 4) też:
jej SQL sprawdza zapytanie `pg_class.reloptions` przed i po, a test integracyjny biegnie w CI. Pomiary lokalne (zadanie 1)
nie zamykają kryteriów bezpieczeństwa zasobów `server`; zadanie 6 to strojenie na worf.pl (spec, „Pomiar”).

## Zadania

```json
{
  "schema_version": 1,
  "epic": "RUNTIME-CONFIG",
  "spec": "docs/features/runtime-config/spec.md",
  "tasks": [
    {
      "id": "RUNTIME-CONFIG-1",
      "title": "Pomiar przed zmianą i wartości do decyzji D1–D6",
      "scope": "Lokalny stos `medium` z obrazów produkcyjnych i zasobami `prod` (nadpisanie compose poza repo, jak w audycie z 2026-11-25), z `pg_stat_statements` i `track_io_timing` włączonymi tylko w nadpisaniu. Scenariusze i mieszanka z PERF-0, jednocześnie z generatorem albo reindeksem. Wartości W1–W20 i zasoby `server` bierze z raportu PERF-0, a Elasticsearcha z etapu B PERF-2; nie mierzy ich ponownie. Zbiera natywnymi widokami tylko to, czego PERF-0 nie ma: szczyt pamięci nieodzyskiwalnej każdej usługi z `memory.stat` (`anon`, `shmem`, `slab_unreclaimable`, `kernel_stack`, `pagetables`, `sock`) porównany z `container_memory_rss` i `container_memory_cache` tego samego kontenera, top `pg_stat_statements` (czasy, `temp_blks_written`, `jit_*_time`), `pg_stat_database`, `pg_statio_user_indexes`, `pg_stat_checkpointer`, szczyt `pg_wal` (`pg_ls_waldir()`) przy generatorze, połączenia według ról w generatorze kont i przy logowaniach, `varnishstat`, `INFO` Redisa (`used_memory`, `mem_fragmentation_ratio`, `rdb_last_cow_size`) i `MEMORY USAGE` sesji i kluczy limiterów, pamięć API przy 16 równoległych najcięższych żądaniach, pamięć imgproxy przy 16 zimnych przetworzeniach, `pg_test_timing`. Wynik: raport w `docs/reports/` z propozycjami D1–D6 (budżet pamięci, CPU, połączeń i dysku w liczbach). Bez zmian w repo poza raportem.",
      "acceptance_criteria": [
        "Raport odwołuje się do wartości PERF-0 i PERF-2 B zamiast je powtarzać; każda liczba ma źródło (lokalny `medium`, PERF-0 `server`, PERF-2 B).",
        "Dla każdej usługi `prod` raport podaje szczyt pamięci nieodzyskiwalnej przy jednoczesnym obciążeniu, chwilowe alokacje i źródło oraz proponowany request i limit według Z1; różnicę metod `memory.stat` i cAdvisor dla tego samego kontenera.",
        "Raport podaje odsetek trafień bufora Postgresa przy W3 i budżet połączeń z pomiaru szczytu połączeń według ról.",
        "Każda wartość oznaczona „kandydat” w specyfikacji ma w raporcie pomiar albo powód, dla którego czeka na `server` lub PERF-2B.",
        "Komendy pomiaru są w raporcie i dają się powtórzyć."
      ],
      "risk": "FAST",
      "depends_on": [],
      "paths": [
        "docs/reports/"
      ],
      "parallel_with": []
    },
    {
      "id": "RUNTIME-CONFIG-2",
      "title": "Postgres: plik ustawień stałych, pamięć z wartości środowiska, `/dev/shm`, `pg_stat_statements`",
      "scope": "`infra/postgres/postgresql.conf` z ustawieniami stałymi ze specyfikacji (sekcja „Postgres”, „Kiedy: teraz”, w tym ustawienia logów i `pg_stat_statements.track_utility`, oraz rozstrzygnięte w D2 i zadaniu 1: `jit`, `max_wal_size`, `checkpoint_timeout`), montowany w compose i dowiązaniem w chartcie, z sumą kontrolną w adnotacji poda; wartości pamięci (`shared_buffers`, `effective_cache_size`) jako `-c` z `values.yaml` dla `prod`, `load` i `ci`; `emptyDir` `Memory` na `/dev/shm` w chartcie i `shm_size` w compose; rozszerzenie `pg_stat_statements` w bazie `postgres` dla nowej bazy (skrypt init) i dla istniejącej (krok istniejącej ścieżki z uprawnieniami superużytkownika); `KC_DB_POOL_MAX_SIZE` w chartcie i compose; budżet połączeń w komentarzu `values.yaml`; rola eksportera tylko z `pg_monitor` (D7; skrypt init i istniejąca baza) i jej sekret w `init-env.sh` i chartcie. Dokumentacja: `infra/k8s/CLAUDE.md` tylko jeśli zmienia się zasada.",
      "acceptance_criteria": [
        "Kryterium 1 specyfikacji: `SHOW` każdego ustawienia w compose i w renderze `prod`, `load` i `ci` daje wartość z tabeli; `SELECT count(*) FROM pg_stat_statements` działa w compose i k3d `load`.",
        "Test renderu chartu sprawdza obecność pliku ustawień, `-c` z wartości środowiska, `/dev/shm` i `KC_DB_POOL_MAX_SIZE`; zmiana pliku zmienia sumę kontrolną w adnotacji poda.",
        "Ścieżka błędu: błędna nazwa ustawienia w pliku zatrzymuje start Postgresa z czytelnym błędem w logu, a `make -C infra/k8s check` albo test wyłapuje brak dowiązania pliku w chartcie.",
        "Zapytanie równoległe z dużym hash join nie kończy się błędem `could not resize shared memory segment` (test na compose).",
        "Kryterium 5 specyfikacji (logi): na compose naruszenie unikalności, zakleszczenie, czekanie na blokadę i przerwane zapytanie nie zostawiają w logu Postgresa linii DETAIL, CONTEXT ani STATEMENT, wartości ani tekstu zapytania (test). Test zapisuje też linie głównego komunikatu błędów danych (klasa 22: `invalid input syntax` dla liczby, UUID i JSON, `invalid input value for enum`, `value \"…\" is out of range`, data poza zakresem) z wartością wrażliwą do korpusu `infra/k8s/tests/log-corpus/postgres.log` dla zadania 5.",
        "`make check` i `make -C apps/api test` przechodzą."
      ],
      "risk": "STANDARD",
      "depends_on": [
        "RUNTIME-CONFIG-1"
      ],
      "paths": [
        "infra/postgres/",
        "infra/scripts/init-env.sh",
        "infra/docker-compose.yml",
        "infra/k8s/charts/shop/",
        "infra/k8s/environments/",
        "infra/k8s/tests/test_workloads.py",
        "infra/k8s/tests/test_secrets.py",
        "infra/k8s/tests/test_files.py",
        "infra/k8s/tests/log-corpus/postgres.log"
      ],
      "parallel_with": [
        "RUNTIME-CONFIG-3"
      ]
    },
    {
      "id": "RUNTIME-CONFIG-3",
      "title": "Limity czasu w bazie dla procesów i 503 po przerwanym zapytaniu",
      "scope": "Limity z tabeli „Limity czasu w bazie” (wartości z zadania 1) mechanizmem wybranym według warunku ze specyfikacji (`PGOPTIONS` w podach albo ustawienie sesji zależne od `PHP_SAPI`); `lock_timeout` w migracjach; mapowanie `SQLSTATE 57014` w API na 503 z `Retry-After` i komunikatem po polsku w formacie błędów API. Jeśli mechanizm wymaga zmiennej w podach, ta sama zmiana w chartcie i compose (wtedy ta część przechodzi do zadania 4, a zadanie 3 dostarcza wartości i test zakresu). Dokumentacja: `apps/api/CLAUDE.md` tylko przy nowej zasadzie.",
      "acceptance_criteria": [
        "Kryterium 2 specyfikacji, testy integracyjne: żądanie HTTP z zapytaniem `pg_sleep` dłuższym niż limit daje 503 z komunikatem po polsku w czasie limitu (z tolerancją), połączenie i wątek obsługują kolejne żądanie; RED przed zmianą i GREEN po niej w raporcie.",
        "Komenda konsoli w kontenerze API (np. `dbal:run-sql \"SHOW statement_timeout\"`) widzi 0, worker widzi swój limit, żądanie HTTP swój.",
        "Transakcja bezczynna dłużej niż `idle_in_transaction_session_timeout` traci połączenie, a blokada `FOR UPDATE` jest zwolniona (test).",
        "Migracja czekająca na blokadę dłużej niż `lock_timeout` kończy się błędem zamiast zatrzymywać ruch (test albo komenda z wynikiem w raporcie).",
        "`make -C apps/api check` i `make -C apps/api test` przechodzą; E2E w CI przechodzi z limitem włączonym."
      ],
      "risk": "STANDARD",
      "depends_on": [
        "RUNTIME-CONFIG-1"
      ],
      "paths": [
        "apps/api/config/",
        "apps/api/src/Shared/Infrastructure/",
        "apps/api/tests/",
        "apps/api/CLAUDE.md"
      ],
      "parallel_with": [
        "RUNTIME-CONFIG-2"
      ]
    },
    {
      "id": "RUNTIME-CONFIG-4",
      "title": "Zasoby usług według Z1 i Z2 oraz jawne ustawienia usług",
      "scope": "Requesty i limity pamięci oraz requesty CPU w `prod` (i `load`, które je odzwierciedla) według D1, D2, D3 i pomiarów raportu zadania 1 (sekcje 5, 9 i 10); test `test_prod_fits_the_server*` według reguły węzła z D1: requesty pamięci każdego scenariusza z monitoringiem, systemem i rezerwą ≤ pamięć węzła, requesty CPU ≤ 7 vCPU dla podów stałych i ≤ 8 vCPU ze scenariuszem, limit poda między requestem a pamięcią dla podów (overcommit limitów dozwolony); Elasticsearch sterta 2 GiB i limit 5 GiB, Postgres limit 4 GiB, `shared_buffers` 1 GB, `effective_cache_size` 3 GB, autovacuum `catalog_product` (migracja); zasoby `check` dla CronJobów sprawdzających i `init` dla kontenerów startowych; `num_threads` 16 w `Caddyfile`; `IMGPROXY_WORKERS`, `VARNISH_SIZE`, `maxmemory` 512 MB i `maxmemory-policy noeviction` Redisa (D5) w chartcie i compose. Dokumentacja: komentarz nagłówka `environments/prod/values.yaml`, ADR `docs/adr/runtime-resources.md`.",
      "acceptance_criteria": [
        "Kryterium 3 i 4 specyfikacji: test renderu `prod` sprawdza regułę budżetu z D1, w tym przypadki obejścia (limit poniżej requestu, limit ponad pamięć dla podów, requesty ponad pamięć węzła, repliki, pominięty pod albo kontener pomocniczy, init container, CronJob, Job wersji, `maxSurge`, reindeks, generator), dopuszczony overcommit limitów i jawne wartości usług.",
        "Ścieżka błędu: wartość `values.yaml` łamiąca budżet daje czytelny błąd `make -C infra/k8s check` z nazwą usługi i sumą.",
        "Lokalnie z zasobami `prod`: 16 równoległych najcięższych żądań API i 16 zimnych przetworzeń imgproxy bez OOM. Redis z małym `maxmemory` (test): żaden klucz nie znika, zapis daje błąd, API przepuszcza żądanie bez limitu z ostrzeżeniem, sklep daje 503 przy logowaniu i czyta istniejącą sesję, `rate-limit-check` kończy się błędem.",
        "Compose i chart mają te same jawne wartości usług (`num_threads`, `IMGPROXY_WORKERS`, `VARNISH_SIZE`, Redis).",
        "`catalog_product` ma parametry autovacuum z migracji (test integracyjny).",
        "`make check` i testy dotkniętych aplikacji przechodzą."
      ],
      "risk": "STANDARD",
      "depends_on": [
        "RUNTIME-CONFIG-2",
        "RUNTIME-CONFIG-3"
      ],
      "paths": [
        "apps/api/docker/frankenphp/Caddyfile",
        "apps/api/migrations/",
        "apps/api/tests/Integration/Catalog/",
        "docs/adr/runtime-resources.md",
        "infra/docker-compose.yml",
        "infra/k8s/charts/shop/",
        "infra/k8s/environments/",
        "infra/k8s/tests/budget.py",
        "infra/k8s/tests/support.py",
        "infra/k8s/tests/test_workloads.py"
      ],
      "parallel_with": [
        "RUNTIME-CONFIG-5"
      ]
    },
    {
      "id": "RUNTIME-CONFIG-5",
      "title": "Metryki pamięci, PSI, Postgresa i Elasticsearcha w Grafanie",
      "scope": "Według D7, jeśli PERF-0 ich nie dodał: `container_memory_rss` i `container_memory_cache` (jeśli brak na liście dozwolonych), `node_pressure_*` węzła, komponenty Alloy `prometheus.exporter.postgres` (rola i sekret z zadania 2, DSN jako wartość typu `secret`, bez kolektora `stat_statements`) i `prometheus.exporter.elasticsearch` (statystyki klastra i węzła) i reguła maskowania wartości w głównym komunikacie błędu Postgresa, z listą dozwolonych serii (ok. 40); liczba aktywnych serii po zmianie w planie darmowym. Dokumentacja: `docs/adr/backups-observability.md` i spec `deploy-ops` w części metryk.",
      "acceptance_criteria": [
        "Test monitoringu (jak `test_log_masking.py` i testy listy metryk) sprawdza listę dozwolonych serii i ich etykiet nowych komponentów (żadna etykieta z tekstem zapytania), wyłączony `stat_statements` i DSN spoza ConfigMapy; liczba nowych serii w raporcie zadania.",
        "Kryterium 5 specyfikacji (główny komunikat): reguła Alloy maskuje literał w cudzysłowie po dwukropku i po `value` w liniach Postgresa; `test_log_masking.py` z liniami z zadania 2 sprawdza, że żadna wartość wrażliwa nie przechodzi, a nazwa ograniczenia i kolumny zostaje; obejścia: cudzysłów i ukośnik wsteczny w wartości, polskie znaki, wartość wielowierszowa.",
        "Rola eksportera Postgresa ma tylko `pg_monitor`, bez prawa odczytu tabel sklepu (test albo komenda z wynikiem).",
        "Ścieżka błędu: niedostępny Postgres albo Elasticsearch nie zatrzymuje Alloy ani zbierania pozostałych metryk (`monitoring-smoke` albo test komponentu).",
        "`make check` przechodzi."
      ],
      "risk": "STANDARD",
      "depends_on": [
        "RUNTIME-CONFIG-2"
      ],
      "paths": [
        "infra/k8s/argocd/apps/monitoring.yaml",
        "infra/k8s/tests/test_monitoring.py",
        "infra/k8s/tests/test_log_masking.py",
        "infra/k8s/tests/log-corpus/",
        "infra/k8s/tests/test_argocd.py",
        "docs/adr/backups-observability.md",
        "docs/features/deploy-ops/spec.md"
      ],
      "parallel_with": [
        "RUNTIME-CONFIG-4"
      ]
    },
    {
      "id": "RUNTIME-CONFIG-6",
      "title": "Strojenie na worf.pl pod ruchem k6 i ostateczna konfiguracja",
      "scope": "Po merge'u PR #975 i wdrożeniu za zgodą właściciela: istniejący ruch k6 (`make -C infra/k8s measure`, zgoda nazywa operację i host) na pełnym profilu `server`, obserwacja podów w Kubernetesie i Grafanie (pamięć, CPU, I/O, restarty, OOM, PSI), propozycja korekt zasobów, wdrożenie po zgodzie, krótkie powtórzenie ruchu, zapis ostatecznych wartości w `environments/prod/values.yaml` (Argo CD) i w ADR. Bez nowych narzędzi pomiarowych, rozbudowanych raportów i lokalnych pomiarów doboru pamięci; bez ograniczania funkcji i liczby workerów. Pełna akceptacja W1–W20 w PERF-9.",
      "acceptance_criteria": [
        "Kryterium 6 specyfikacji: wartości po strojeniu są w repo, a krótkie powtórzenie ruchu k6 po korekcie nie ma OOM ani restartów.",
        "Kryterium 7 specyfikacji: ADR z budżetem requestów i wartościami po strojeniu.",
        "`make check` przechodzi."
      ],
      "risk": "FAST",
      "depends_on": [
        "RUNTIME-CONFIG-2",
        "RUNTIME-CONFIG-3",
        "RUNTIME-CONFIG-4",
        "RUNTIME-CONFIG-5"
      ],
      "paths": [
        "infra/k8s/environments/prod/values.yaml",
        "infra/k8s/environments/load/values.yaml",
        "docs/adr/runtime-resources.md",
        "docs/features/performance-program/plan.md"
      ],
      "parallel_with": []
    }
  ]
}
```
