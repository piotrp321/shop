# Zasoby i konfiguracja uruchomieniowa usług

## Kontekst

Cały sklep działa na jednym węźle (8 vCPU, 22,9 GiB RAM, bez swapu, 207 GB dysku; `docs/adr/k3s-argo-cd.md`). Domyślne
ustawienia Postgresa, Redisa i imgproxy, a także limity bez zasady, nie chronią węzła przed OOM i eksmisją, a baza
(63 GB, ok. 9,5 GB gorących indeksów) pracuje na buforach z domyślnych 128 MB. Specyfikacja i decyzje D1–D7:
`docs/features/runtime-config/spec.md`. Liczby i źródła: [raport pomiaru](../reports/runtime-config-baseline-2026-11-27.md)
(dalej „raport”): `medium` na stosie lokalnym z zasobami `prod` i dane `server` z Grafany; to, co zamyka pomiar na
worf.pl, jest oznaczone jako otwarte.

## Decyzja

### Zasady

- **Z1 (D1, wariant A).** `requests.memory` to szczyt pamięci nieodzyskiwalnej (`anon`, `shmem`, jądro) z zapasem 25%,
  nie mniej niż wymaga konfiguracja. `limits.memory` to request plus zmierzone chwilowe alokacje; cache plików w limicie
  mają tylko Postgres i Elasticsearch. Suma limitów wszystkich podów, które mogą istnieć naraz, plus system (2,8 GiB)
  i rezerwa węzła (1 GiB) mieści się w 22,9 GiB. Pilnuje tego `infra/k8s/tests/budget.py`. W15 mierzy pamięć
  nieodzyskiwalną względem requestu, cache plików bez progu (D4).
- **Z2.** Requesty CPU to wagi, bez limitów CPU na ścieżce żądania. Suma requestów ≤ 7 vCPU.
- **Z3.** Ustawienie różni się od domyślnego tylko wtedy, gdy pomiar pokazuje problem, który usuwa, albo domyślna
  wartość jest sprzeczna z limitem kontenera lub zależy od liczby CPU.
- **Z4.** Ustawienia Postgresa niezależne od pamięci są w `infra/postgres/postgresql.conf` (compose i chart); zależne od
  pamięci (`shared_buffers`, `effective_cache_size`) przekazuje `-c` z wartości środowiska.
- **Z5.** `num_threads` FrankenPHP i `IMGPROXY_WORKERS` są zapisane jawnie.
- **Z6.** Bez nowych usług: bez PgBouncera, huge pages, eksportera Varnisha i Redisa. Pomiar natywnymi widokami
  i komponentami Alloy (D7).

### Budżet pamięci (limity, GiB)

Węzeł 22,9, system 2,8, rezerwa 1 (raport §9). Wartości z `infra/k8s/environments/prod/values.yaml`. Pod liczy się jak
w Kubernetesie (większy z sumy kontenerów i największego init containera), a scenariusze to zbiory podów, które mogą istnieć
naraz (`infra/k8s/tests/budget.py`): `ordinary` (pody stałe, monitoring i CronJoby, które mogą biec naraz według harmonogramów),
`reindex`, `generator` (limit Joba 4) i `deployment wave N` (Joby wersji fali i `maxSurge` jej Deploymentów).

| Scenariusz | Suma z systemem i rezerwą | Wobec węzła |
|---|---|---|
| pody stałe 16,375 + monitoring 1,375 + system i rezerwa 3,8 (bez CronJobów) | 21,55 | zapas 1,35 |
| `ordinary` (+ 4 CronJoby po 1) | 25,55 | +2,65 |
| `reindex` | 26,55 | +3,65 |
| `generator` | 29,55 | +6,65 |
| `deployment wave -1`, `0`, `1`, `2`, `3` | 25,80; 28,55; 32,17; 26,55; 27,55 | +2,90; +5,65; +9,27; +3,65; +4,65 |

Requesty pamięci: ok. 3,9 GiB usług poza Postgresem i Elasticsearchem (raport §5.1; Varnish 320 Mi: cache 256M i narzut)
plus Postgres 1 GiB i Elasticsearch 3 GiB.

### Budżet CPU

Requesty (raport §5.4): Elasticsearch 2,4, Postgres 1,25, API 1, sklep 0,5, Keycloak, imgproxy i generator po 0,25,
workery, RabbitMQ, Varnish i Garage po 0,1, Redis, Mailpit i admin po 0,05; razem 6,55, z monitoringiem 0,36 to 6,91 z 7 vCPU.
Limitów CPU nie ma. Szczyty z `server`: Postgres 2,3 rdzenia i Keycloak 3,8 przy generatorze (raport §1.3).

### Budżet połączeń Postgresa

Ok. 50 ze 100 (`max_connections` bez zmiany): API 16 (najwyżej jedno na wątek), workery 2, `worker-indexing` według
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
| Postgres `shared_preload_libraries`, `pg_stat_statements.track_utility` | `pg_stat_statements`, off | koszt zapytań bez logowania parametrów; polecenia użytkowe mogłyby nieść literały | raport §5.3 |
| Postgres `track_io_timing` | on | odróżnia brak pamięci od kosztu CPU; narzut 15,4 ns na pomiar | raport §4.3, §5.3 |
| Postgres `log_lock_waits`, `log_error_verbosity`, `log_min_error_statement` | on, `terse`, `panic` | blokady widoczne w logu, a wartości kluczy, wiersze `COPY` i tekst zapytań poza logiem | spec, „Dane w logach i metrykach” |
| Postgres `wal_compression`, `max_wal_size`, `checkpoint_timeout` | `lz4`, 8 GB, 15 min | 81 z 89 checkpointów wymuszonych na `medium`, ok. 2 815 w 10 h na `server` | raport §1.5, §2.3, §5.3 |
| Postgres `maintenance_work_mem`, `autovacuum_work_mem` | 256 MB, 128 MB | indeksy i VACUUM tabel 10 mln wierszy; 4 procesy generatora wchodzą w request (z konfiguracji, bez pomiaru budowy indeksu) | raport §5.3 |
| Postgres `shared_buffers`, `effective_cache_size` | 1 GB, 3 GB (start) | −82% odczytów bloków i weryfikator 2,8–5 razy krótszy na `medium`; ostateczne w D2 | raport §3.1, §8 |
| Postgres `/dev/shm` | 1 GiB | zapytania równoległe używają `posix`; domyślne 64 MB kończy je błędem | spec, „Postgres” |
| `statement_timeout` API | 3 s; 90 s dla sześciu tras (lista w `apps/api/config/services.yaml`) | `max_exec_time` ścieżek sklepu ≤ 4 ms; trasy panelu i mapy strony rosną z tabelą | raport §5.3, spec |
| `statement_timeout` workerów | 60 s | najdłuższe zapytanie reindeksu 100 ms; każdy handler pracuje na jednej encji albo partii | raport §4.2, §6 |
| `idle_in_transaction_session_timeout` | 60 s (API, workery) | zabity proces nie trzyma blokad `FOR UPDATE` | spec |
| `lock_timeout` migracji | 5 s, bez limitu dla `CONCURRENTLY` | DDL czekający na blokadę nie zatrzymuje ruchu; limit zostawiłby nieważny indeks | spec |
| Redis `maxmemory`, `maxmemory-policy` | 128 mb, `noeviction` | żaden klucz (sesja, licznik limitera) nie jest cache; bez limitu OOM kasuje wszystkie | raport §5.1, §9 |
| `num_threads` FrankenPHP | 16 | domyślnie 2 × CPU; jawne, żeby `prod`, `load` i compose działały tak samo | raport §9 |
| `IMGPROXY_WORKERS` | 4 | 248 MiB przy 16 równoległych zimnych przetworzeniach, domyślne 16 przy limicie 512 MiB | raport §4.1, §9 |
| `VARNISH_SIZE` | 256M | szczyt `SMA.s0.g_bytes` 0,9 MB; wartość jawna, niezależna od obrazu; request poda 320 Mi (cache i narzut) | raport §4.3, §9 |
| `KC_DB_POOL_MAX_SIZE` | 20 | pula domyślnie do 100 połączeń przy `max_connections` 100; zmierzony szczyt 6 | raport §4.2, §5.4 |

Przerwane zapytanie (`SQLSTATE 57014`) daje w API 503 z `Retry-After: 5`. Przy pełnym Redisie API przepuszcza żądanie
bez limitu (alert `RateLimitsOff`), a sklep odpowiada 503 na nowe logowanie.

## Uzasadnienie

- Suma limitów w węźle zamiast nadprzydziału (wariant B): każda cgroupa odzyskuje własny cache, a kubelet nie dochodzi do
  progu eksmisji. Wariant B wymaga rezerw kubeleta i zmiany k3s, więc wchodzi tylko, gdy pomiar na `server` pokaże za mało cache.
- Brak limitów CPU zostawia ścieżkę żądania bez throttlingu; wagi z requestów rozstrzygają rywalizację z workerami i Jobami.
- `statement_timeout` zwalnia wątek API i połączenie, bo zapytanie, którego klient już nie czeka, inaczej biegnie
  w bazie bez końca. Wyjątek 90 s to limit jednej instrukcji, nie żądania.

## Konsekwencje

- Zmiana pamięci usługi, liczby wątków albo puli połączeń zmienia budżet w tym ADR i test `budget.py` w tym samym PR.
- Zmiana `postgresql.conf` restartuje Postgresa; wdrożenie za zgodą właściciela.
- Wartości Postgresa i Elasticsearcha i okno generatora są otwarte:
  - **D2/D3:** limit i request Postgresa (dziś 2 GiB i 1 GiB), sterta i limit Elasticsearcha (dziś `-Xmx2g`, 4 GiB) czekają
    na pomiar PERF-2B na worf.pl; wariant startowy Postgresa 3,75 GiB zmierzono tylko na `medium` (raport §8).
    Do tego czasu test budżetu zgłasza, że Postgres ma poniżej tego, co bierze jego konfiguracja (ok. 2,6 GiB).
  - **Scenariusze z Jobami:** reguła sumy limitów jest niespełniona w każdym scenariuszu z CronJobami, reindeksem, generatorem
    i wdrożeniem (tabela wyżej), także w `ordinary`; testy `test_prod_fits_the_server*` zostają czerwone do decyzji właściciela razem
    z D2/D3, bez mechanizmu zatrzymywania podów. Ochrona generatora to request 384 Mi, który ustawia go jako pierwszego do eksmisji,
    nie gwarancja z reguły (raport §9).
  - **Limity Joba generatora i zadań cyklicznych:** 4 GiB (szczyt `anon` 182 MiB na `server`) i 1 GiB czekają na
    reprezentatywny pomiar.
  - **Niepotwierdzone na `server`:** W15 w definicji D4, szczyt dysku, W14 i pomiar W3, W5, W6 po zmianie czekają na
    wdrożenie i zgodę właściciela; wynik `medium` ich nie zamyka.
