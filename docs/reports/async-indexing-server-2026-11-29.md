# Asynchroniczna przebudowa indeksu na worf.pl, 10 mln produktów, 4 repliki (2026-11-29)

Rewizja: `f632d312` (main z #996: `workers.indexing.replicas: 4`), wdrożona 2026-11-29 przez `deploy.yml` (przebieg
46241357117). Zgoda właściciela na wdrożenie i pełną przebudowę asynchroniczną: rozmowa z 2026-11-28 i 2026-11-29.
Sklep zamknięty (`shop-closed`), bez ruchu. Zakres to ASYNC-INDEXING, zadanie 7, tylko dla R = 4. Porównania 1 i 2 replik
na tej samej wersji nie wykonano.

## Metoda

- `make -C infra/k8s reindex` → Job `reindex-20261129083848` (`catalog:reindex --async --wait`, paczka 500), od 08:38:48 do
  10:34:50 UTC.
- Tempo: log Joba (`--wait`) oraz linie `Search index rebuild progress` workerów w Loki. Tempo jednej repliki to liczba jej
  rozliczonych paczek × 500 na minutę. Mediana ze środkowych 80% minut przebiegu (miara z kryterium 12).
- Zasoby: Grafana Cloud (Prometheus), w oknie przebiegu, krok 60 s, `rate` z 2 min. Zapytania niżej.
- Nie da się zmierzyć istniejącymi narzędziami: opóźnień dysku i IOPS całego urządzenia (`node_disk_*` jest poza listą
  dozwolonych metryk), czasów zapytań Postgresa (brak `pg_stat_statements`/eksportera), czasów bulk Elasticsearcha (brak
  w logach i metrykach), głębokości kolejki RabbitMQ (brak eksportera), PSI pamięci (`node_pressure_*` poza listą).

## Wynik

| Miara | Wartość |
|---|---|
| Czas przebiegu (start Joba → `succeeded`) | **1 h 56 min** (6962 s), cel 1 h nieosiągnięty |
| Tempo łącznie | 1437 dok./s średnio; mediana środkowych 80% minut **1450** (min 1342, max 1525) |
| Tempo na replikę (mediana środkowych 80%) | 358, 358, 367, 367 dok./s (paczka co ok. 1,4 s) |
| Paczki na replikę | 4967, 5005, 5010, 5019 (razem 20 001) |
| Przebudowa synchroniczna 2026-11-28, ta sama baza | 390,5 dok./s, 7 h 7 min |
| Kryterium 12 (R ≤ 4, B = 500: T ≥ 800, C ≤ 3 h 45 min; cel ambitny 1200) | **spełnione** dla R = 4 (bez porównania 1 i 2 replik) |

Poprawność: alias `products` wskazuje `products_20261129083853349_773055`. `verify` przeszło z dokładną liczbą
10 000 191 dokumentów, równą liczbie produktów w bazie (log Joba i `Search index rebuild finished`). Stary indeks
`products_20261128120041339_8d46c1` został zastąpiony („was replaced”), a jego usunięcie w finalizacji nie dało ostrzeżenia. Producent wysłał wszystkie 20 001 paczek w 5 min 6 s (08:43:54, wtedy
rozliczonych 856), więc do końca w kolejce czekało do ok. 19 tys. wiadomości, a 4 konsumenci (`prefetch_count` 1) byli zajęci
cały czas. Po przebiegu kolejki Doctrine mają `ready 0`, a `failed` ma 0 (`queue-check` 10:35). W logach `worker-indexing`
nie ma ostrzeżeń, ponowień ani błędów. Restarty i OOM: 0 we wszystkich podach.

## Zasoby (okno przebiegu: szczyt / mediana)

| Pod | CPU (rdzenie) | Working set | RSS | Limit pamięci |
|---|---|---|---|---|
| `worker-indexing` × 4 | 0,115–0,120 / 0,107–0,109 | 57,8–63,3 / 55,7–58,9 MiB | 54,8–59,8 / 53,3–55,9 MiB | 384 Mi |
| `postgres-0` | 1,26 / 1,05 | 425 / 316 MiB | 137 / 83 MiB | 2 Gi |
| `elasticsearch-0` | 1,17 / 0,51 | 3825 / 3216 MiB | (sumowane serie, niewiarygodne) | 4 Gi |
| `rabbitmq-0` | 0,36 / 0,32 | 225 / 150 MiB | 184 / 117 MiB | 1 Gi |
| Job `reindex` | 0,09 / 0 | 33 MiB | 31 MiB | 1 Gi |
| `api` | 0,002 / 0,001 | 49 MiB | 31 MiB | 2 Gi |

| Węzeł i dysk | Szczyt / mediana |
|---|---|
| CPU zajęte poza iowait | 3,33 / 2,84 z 8 rdzeni |
| iowait | 1,68 / 1,41 rdzenia |
| `MemAvailable` | min 13,84 GiB, mediana 14,29 GiB (z 22,9) |
| Postgres: odczyty z dysku | 20 155 / 14 915 operacji/s, 192 / 126 MB/s (średnio 8,5 KB na odczyt) |
| Postgres: zapisy | 148 / 7 operacji/s |
| Elasticsearch: zapisy | 70 / 31 operacji/s, 24 / 10 MB/s |
| Elasticsearch: odczyty | 1573 / 15 operacji/s |

## Co ogranicza tempo

Potwierdzone pomiarem:

- Workery nie są ograniczone przez CPU. Każdy zużywa ok. 0,11 rdzenia, więc przez ok. 90% czasu paczki czeka na Postgresa
  albo Elasticsearch.
- Tempo rośnie prawie liniowo z liczbą procesów: 390,5 dok./s przy jednym procesie synchronicznym, 1450 przy 4 replikach
  (3,7×), czyli ok. 360 dok./s na proces w obu trybach.
- Postgres czyta z dysku ok. 87 KB na dokument w obu przebiegach: 33,6 MB/s przy 390 dok./s (2026-11-28) i 126 MB/s przy
  1450 dok./s, w odczytach po 8,5 KB, czyli pojedynczych stronach. Odczyt rośnie razem z tempem, więc koszt jednego
  dokumentu się nie zmienił, a więcej procesów to po prostu więcej równoległych odczytów stron.
- Węzeł ma zapas: 4,7 rdzenia wolne, ok. 14 GiB dostępnej pamięci. Elasticsearch zużywa ok. 0,5 rdzenia przy 10 MB/s zapisu,
  a RabbitMQ ok. 0,3 rdzenia.

Hipotezy (bez pomiaru):

- H1, wąskie gardło: losowy odczyt stron Postgresa przy budowie dokumentu (`findMany` z faktami ofert: warianty, ceny i stany
  30 mln wierszy, które nie leżą obok produktu). Zestaw danych nie mieści się w pamięci podręcznej, więc strony idą z dysku.
  Brak `pg_stat_statements` i metryk opóźnień dysku nie pozwala wskazać zapytania ani ocenić nasycenia dysku.
- H2: dysk nie jest nasycony przy 20 tys. odczytów/s, skoro przejście z 1 na 4 procesy dało 3,7×. Granicy IOPS VPS-a nie
  znamy; iowait 1,4 rdzenia rośnie z tempem.
- H3: 8 replik (PR #997, `make -C infra/k8s indexing-scale`) dałoby ok. 2800 dok./s i ok. 1 h, jeśli dysk wytrzyma ok. 40 tys.
  odczytów/s. Jeśli nie, tempo stanie wcześniej, i to rozstrzygnie H2.

## Możliwości bez zwiększania zasobów serwera

1. Więcej konsumentów: 8 replik po scaleniu #997 (budżet węzła je mieści), skalowanie w trakcie przebiegu 4 → 6 → 8
   i odczyt tempa oraz iowait po każdym kroku. To jedyny pomiar, który rozstrzygnie H2 i H3.
2. Mniej odczytów na dokument (H1): `EXPLAIN (ANALYZE, BUFFERS)` zapytań jednej paczki (`findMany`, fakty ofert) na lokalnej
   kopii profilu `server`. Potem jedno z dwóch: większa paczka (`--batch-size 1000–2000`, mniej zapytań i szansa na odczyty
   sekwencyjne zamiast stron pojedynczo) albo kolejność paczek zgodna z fizycznym układem tabel cen i stanów.
3. Pamięć Postgresa dla pamięci podręcznej (decyzja PERF-1, D2): węzeł ma ok. 14 GiB dostępne, a Postgres używa ok. 0,4 GiB
   ze swoich 2 GiB. To zmiana zasobów podów, a nie serwera. Ten raport jej nie dokonuje.

## Inne obserwacje

- Joby `queue-check` i `rate-limit-check` (CronJoby co 5 min) co jakiś czas kończą się „Connection refused” do usług
  `postgres` (5432) i `redis`. Działo się to także ok. 3 h przed przebudową, bez restartu podów Postgresa i Redisa, a kolejne
  przebiegi przechodzą. Na węźle widać jednocześnie `failed to create fsnotify watcher: too many open files` (limit inotify).
  Przyczyna nieustalona; do osobnego zgłoszenia.
- Skrypt `reindex.sh` zakończył się błędem składni po końcu Joba, bo sesja edytowała jego plik w tym samym worktree w trakcie
  przebiegu (`sh` czyta skrypt w trakcie wykonania). Job, blokada `demo-data-lock` (zwolniona) i indeks nie ucierpiały, a
  sprawdzenie aliasu po Jobie zastąpił odczyt logu Joba.

## Zapytania

```
sum by (pod) (rate(container_cpu_usage_seconds_total{namespace="shop",container!="",container!="POD",pod=~"worker-indexing.*|postgres-0|elasticsearch-0|api-.*|reindex-.*|rabbitmq-0"}[2m]))
sum by (pod) (container_memory_working_set_bytes{...})           # i container_memory_rss
container_memory_working_set_bytes{namespace="shop",container="elasticsearch"}
node_memory_MemAvailable_bytes
sum(rate(node_cpu_seconds_total{mode="iowait"}[2m]))
sum(rate(node_cpu_seconds_total{mode!~"idle|iowait"}[2m]))
sum(rate(container_fs_reads_total{namespace="shop",container="postgres"}[2m]))        # i _bytes_total, writes
sum(rate(container_fs_writes_total{namespace="shop",container="elasticsearch"}[2m]))  # i _bytes_total, reads
sum by (pod) (increase(kube_pod_container_status_restarts_total{namespace="shop"}[6962s]))
kube_pod_container_status_last_terminated_reason{namespace="shop",reason="OOMKilled"}
Loki: sum by (pod) (count_over_time({namespace="shop", container="worker-indexing"} |= "rebuild progress" [1m]))
Loki: {namespace="shop", container="reindex"}
```
