# Eksperyment: ciągłe profilowanie Pyroscope przez Alloy `pyroscope.ebpf` (2026-12-05)

Rewizja repo: `ab60eefe` (gałąź `perf/observability-metrics`). Eksperyment lokalny, ok. 16:20–16:45 czasu polskiego.
Na serwerze worf.pl niczego nie uruchamiano i nie łączono się z nim.

Warunki:

- Host: macOS, Docker Desktop, VM LinuxKit, jądro `7.0.14-linuxkit`, **arm64** (aarch64), 16 CPU. BTF jest dostępny
  (`/sys/kernel/btf/vmlinux`); w VM zamontowane są `debugfs` (`/sys/kernel/debug`) z `tracefs` pod
  `/sys/kernel/debug/tracing` i `bpffs` (`/sys/fs/bpf`), a `/sys/kernel/tracing` jest pusty.
- Obrazy: `grafana/alloy:v1.21.3@sha256:8ab87120…` (ten sam digest co `ALLOY_IMAGE` w `infra/k8s/scripts/tools.sh`; Alloy
  zbudowany Go 1.27.3), `grafana/pyroscope:2.5.1` (wydanie z 2026-12-03, tryb jednoinstancyjny, bez trwałego wolumenu).
- Profilowany stos: projekt compose `perf-server` (dane profilu `server`, 10 mln produktów). API: obraz `perf-api:p8`,
  FrankenPHP v1.14.1, PHP 8.5.13 **ZTS**, Caddy 2.11.9, `API_PHP_MODE=worker`, `APP_ENV=prod`. Sklep: `perf-store:dev`
  (`node server.js`, Node v24.22.3), uruchomiony w trakcie przez inną sesję.
- Ruch: kontener `curlimages/curl:8.18.0` w sieci stosu, `xargs -P 8` po 886 adresach API (listingi kategorii, strony
  1–3, 316 kart produktu, 30 fraz wyszukiwania), wprost na `http://api` z pominięciem Varnisha i sklepu. Sklep: 80 + 180
  pojedynczych odsłon `/` i `/szukaj`.
- Host był obciążony: działały stosy innych projektów (`sfopt-*` w całości) i kilkadziesiąt restartujących się
  kontenerów workerów innych projektów. **Wszystkie liczby czasu i przepustowości są porównawcze**, bez wniosków
  o wydajności bezwzględnej.
- Konfiguracja Alloy (poza repo): `discovery.docker` → `discovery.relabel` (zostawia kontenery projektu `perf-server`,
  `service_name` = usługa compose, `container` = nazwa kontenera) → `pyroscope.ebpf` (domyślne `sample_rate = 19`,
  `collect_interval = 15s`, `demangle = "simplified"`) → `pyroscope.write` do lokalnego Pyroscope. Zapytania:
  `GET /pyroscope/render?query=process_cpu:cpu:nanoseconds:cpu:nanoseconds{service_name="…"}&format=json` i agregacja
  ramek skryptem w Pythonie (poza repo).

## Wyniki

### 1. Czy działa w Docker Desktop i jakie uprawnienia są potrzebne

**Działa, bez `privileged`.** Minimalny zestaw, przy którym profilowanie ruszyło
(`pyroscope_ebpf_profiling_sessions_total 1`, `..._failing_total 0`, 35 aktywnych celów):

```
docker run --pid=host --cap-drop ALL \
  --cap-add BPF --cap-add PERFMON --cap-add SYS_PTRACE --cap-add SYS_RESOURCE \
  --cap-add DAC_READ_SEARCH --cap-add SYSLOG --cap-add CHECKPOINT_RESTORE \
  --tmpfs /tmp \
  -v /var/run/docker.sock:/var/run/docker.sock:ro \
  -v /sys/kernel/debug:/sys/kernel/debug:ro \
  -v ./config.alloy:/etc/alloy/config.alloy:ro \
  grafana/alloy:v1.21.3@sha256:8ab87120… run /etc/alloy/config.alloy --storage.path=/tmp/alloy
```

Przebieg dochodzenia do niego:

| Próba | Wynik |
|---|---|
| capabilities jak wyżej, `-v /sys/kernel/tracing:…:ro`, `--cap-drop ALL` bez `--tmpfs` | Alloy nie startuje: `mkdir /var/lib/alloy/data/remotecfg: permission denied` (bez `DAC_OVERRIDE` root nie pisze do katalogu obrazu) |
| j.w. z zapisywalnym `/tmp` | tracer ładuje się (`eBPF tracer loaded`), ale sesja pada: `failed to mount tracefs at /sys/kernel/tracing … operation not permitted` i `neither debugfs nor tracefs are mounted` (w VM `/sys/kernel/tracing` jest pusty) |
| j.w. + `SYS_ADMIN` | działa: Alloy sam montuje tracefs |
| bez `SYS_ADMIN`, z `-v /sys/kernel/debug:/sys/kernel/debug:ro` | **działa** (`Attached tracer program`) |

- `hostPID` jest konieczny (profiler widzi i czyta procesy innych kontenerów); `privileged` nie jest.
- `SYS_ADMIN` nie jest potrzebny, jeśli tracefs (albo debugfs z tracefs) z hosta jest zamontowany do kontenera; na
  serwerze z typowym jądrem tracefs jest pod `/sys/kernel/tracing`.
- Gniazdo Dockera służy tylko do `discovery.docker` (lokalnie). W k3s jego odpowiednikiem jest `discovery.kubernetes`
  (API klastra), bez gniazda containerd.
- Ostrzeżenie bez skutków: `Failed to create '/sys/fs/bpf/otel'` (bez montowania `bpffs` nie ma współdzielenia ID
  śladów z innymi narzędziami OTel; nam niepotrzebne).

**Co trzeba by dopuścić w klastrze.** Polityka `monitoring-no-host-access` (`infra/k8s/argocd/apps/monitoring.yaml`,
ok. linii 708–797) odrzuciłaby pod profilujący z czterema naruszeniami listy `hostAccess`:

- `hostPID`;
- `hostPath` (tracefs `/sys/kernel/tracing` tylko do odczytu, ewentualnie `/sys/kernel/debug`);
- `capabilities`: `BPF`, `PERFMON`, `SYS_PTRACE`, `SYS_RESOURCE`, `DAC_READ_SEARCH`, `SYSLOG`, `CHECKPOINT_RESTORE` (spoza
  listy baseline; `CHECKPOINT_RESTORE` wymaga jądra ≥ 5.9, starsze potrzebują `SYS_ADMIN`);
- `privileged` niepotrzebny (wariant z capabilities).

Do tego wyjątek w samej konstrukcji polityki: dziś jedyny wyjątek to pody DaemonSetu `monitoring-node-exporter`
rozpoznawane po tym, kto je tworzy (`daemon-set-controller`), a operator Alloy z `monitoring` nie może tworzyć
DaemonSetów (Role `monitoring-alloy-operator`). Profilujący Alloy musiałby więc być osobnym workloadem z drugim takim
wyjątkiem i testem w `tests/test_monitoring.py`. Ocena ryzyka: `SYS_PTRACE` + `hostPID` + `BPF` daje odczyt pamięci
każdego procesu na węźle (sekrety w środowisku i w pamięci API, sklepu, Postgresa) – to praktycznie uprawnienia
roota węzła dla obrazu strony trzeciej, czyli dokładnie to, przed czym polityka chroni przestrzeń `monitoring`.

### 2. Obsługa języków

**PHP: nie działa – brak nazw funkcji PHP.** Log Alloy:

```
Failed to load /usr/local/lib/libphp.so (…): PHP 8050d: executor_globals not found: symbol not found
Failed to load /usr/local/bin/php (…): PHP 8050d: executor_globals not found: symbol not found
```

Profil `service_name="api"` z 15 min (ok. 2450 próbek, w tym trzy przebiegi ruchu) – najgorętsze ramki własne:

| self | ramka |
|---|---|
| 40,0% | `execute_ex` |
| 5,9% | `PHP_SHA256Update` |
| 5,8% | `[unknown]` |
| 5,6% | `php_json_decode_ex` |
| 2,3% | `inflate` |
| 1,7% | `crosscall2` |
| 1,4% | `zend_array_destroy` |
| 1,4% | `zend_std_write_property` |

Wśród 603 nazw profilu nie ma ani jednej klasy ani metody PHP (`::`), ani nazwy funkcji Go. Stos to wyłącznie C
silnika Zend (`zend_execute_script` → `execute_ex` → `zend_call_function` → `execute_ex` …) i jądro. Metryk
symbolizacji PHP w Alloy brak (są tylko `agent_hotspot_symbolization_successes_total 2746` i
`agent_v8_symbolization_successes_total 24`).

Kontrola na czystym obrazie `dunglas/frankenphp:1.13.6-php8.5.13-trixie` z jednym plikiem PHP z funkcją
`burn_cpu_hot()` (pętla `sqrt`/`sin`, 300 żądań): ten sam błąd; w profilu `execute_ex` 34,4%, `sinf64` 31,2%,
`zend_parse_arg_double_weak` 15,6%, nazwy `burn_cpu_hot` brak.

Przyczyna (obserwacja + hipoteza): unwinder PHP szuka symbolu `executor_globals`, którego w kompilacji ZTS nie ma
(globalne silnika są w TLS). FrankenPHP wymaga PHP ZTS, więc problem dotyczy każdej wersji PHP w FrankenPHP, nie tylko
8.5. Hipotezy „PHP NTS 8.5 działałby” nie sprawdzono (nie dotyczy naszego wdrożenia).

**Go (warstwa FrankenPHP/Caddy): nie działa.**

```
Failed to load /usr/local/bin/frankenphp (…): unsupported Go version go1.27.4 (need >= 1.13 and <= 1.26)
```

Dotyczy też obrazu bazowego 1.13.6 (również Go 1.27.4). Ramki Go trafiają do `[unknown]` (5,8%); widoczny jest tylko
symbol cgo `crosscall2`.

**Node 24: działa częściowo.** V8 jest symbolizowany: w profilu sklepu są nazwy JS rdzenia Node
(`Readable.on`, `OutgoingMessage._isLenientHeaderValidation`, `normalizeString`, `slice`, `onconnection`), ramki
Next.js (`globalThis.__next_require__`, `globalThis.__next_chunk_load__`, `el.preloadCallbacks`) oraz V8 C++
(`v8::internal::ConcurrentMarking::RunMajor`, `v8::internal::compiler::…`). Kod bundla produkcyjnego jest zminifikowany
(`eO`, `rZ`, `e4`, `L`, `d`), a profiler nie stosuje map źródeł, więc funkcje naszego kodu sklepu są nieczytelne. Próbek
było mało (ok. 86 przy 19 Hz, 4,5 s CPU), więc udziałów sklepu nie interpretuję.

**Dla porównania, bez dodatkowej pracy:** Elasticsearch (HotSpot) i Postgres (C) są w pełni czytelne. Elasticsearch,
10 min: `GlobalOrdinalsStringTermsAggregator$LowCardinality$2.collect` 9,3% (fasety), `DisiPriorityQueueN.topList`
4,6%, `Lucene104PostingsReader$BlockPostingsEnum.nextDoc` 3,4%, `LZ4.decompress` 3,2%. Postgres: `strcoll_l` 38,7%
własnego CPU (porównywanie tekstu z kolacją przy sortowaniu), `tuplesort_performsort` 3,5%.

### 3. Czytelność i rozróżnienie usług

- Usługi da się rozróżnić: etykiety `service_name` (usługa compose: `api`, `store`, `elasticsearch`, `postgres`,
  `worker-notifications` …) i `container` (`perf-server-store-3`, `perf-server-worker-notifications-2`) z relabelingu
  `discovery.docker`. W k3s domyślne `service_name` to `ebpf/<namespace>/<kontener>`.
- Profil API wskazuje tylko klasy kosztu na poziomie C: dekodowanie JSON (`php_json_decode_ex` 6,5% łącznie –
  prawdopodobnie odpowiedzi Elasticsearcha), SHA-256 (`PHP_SHA256Update` + `PHP_SHA256Final` 6,1% – hipoteza: podpisy
  adresów imgproxy albo klucze cache), `inflate` 2,4% i `curl_multi_perform` 2,9% (klient HTTP), `PQgetResult` 1,3%
  (Postgres). Wołających nie da się ustalić: rodzicem każdej z tych ramek jest anonimowe `execute_ex`. Udziału
  serializera Symfony, Doctrine (hydracji) ani klienta ES jako kodu PHP **nie da się odczytać** – do tego potrzebny jest
  SPX.
- Profil Elasticsearcha i Postgresa jest od razu użyteczny (fasety, sortowanie z kolacją).

### 4. Narzut (porównawczy)

Alloy z eBPF, `docker stats`:

| stan | CPU | RAM |
|---|---|---|
| spoczynek (3 odczyty) | 0,9–1,3% | 189–190 MiB |
| ruch na API (12 odczytów, API 58–134% CPU) | 2,8–8,8% (zwykle 3–5%) | 174–228 MiB |
| po ruchu | 0,6% | 229 MiB |

Lokalny Pyroscope (tylko eksperyment): 0,4–0,7% CPU, 108–126 MiB.

Przepustowość API, ten sam ruch, profilowanie wyłączone (`docker stop` Alloy) i włączone, na zmianę. Czas przebiegu
z dokładnością do 1 s (busybox `date` bez ułamków).

Seria A (6 przejść listy, 5316 żądań, `-P 8`):

| powt. | wył. | wł. |
|---|---|---|
| 1 | 221,5 req/s, p95 79 ms | 147,7 req/s, p95 134 ms |
| 2 | 143,7 req/s, p95 149 ms | 312,7 req/s, p95 62 ms |
| 3 | 265,8 req/s, p95 71 ms | 332,2 req/s, p95 55 ms |

Rozrzut powtórzeń (144–332 req/s) jest wielokrotnie większy niż jakakolwiek różnica: seria nic nie rozstrzyga.

Seria B (4 przejścia, 3544 żądania) z CPU cgroup kontenera API (`usage_usec` z `cpu.stat`) na żądanie:

| powt. | wył. µs CPU/żądanie | wł. µs CPU/żądanie |
|---|---|---|
| 1 | 3759 (322 req/s) | 3745 (295 req/s) |
| 2 | 3542 (394 req/s) | 3619 (354 req/s) |
| 3 | 3975 (322 req/s) | 3678 (354 req/s) |

Średnio 3759 vs 3681 µs: różnica w granicach rozrzutu powtórzeń (433 µs). Wniosek ograniczony do tego, co pomiar
pokazuje: przy 19 Hz narzutu na CPU API nie da się odróżnić od szumu tego hosta. Ani zero, ani górnej granicy narzutu
na serwerze ten pomiar nie wyznacza.

### 5. Wolumen danych

Metryki Alloy `pyroscope_write_sent_bytes_total` i `pyroscope_write_sent_profiles_total` (cały projekt `perf-server`,
35 kontenerów-celów, z czego CPU zużywało ok. 10–15 procesów):

| okno | bajty wysłane | profile | B/s | na 30 dni |
|---|---|---|---|---|
| ruch na API, 82 s (277 req/s, API ok. 1 rdzeń, ES i PG pod obciążeniem) | 496 424 | 66 | 6054 | ok. 15,7 GB |
| spoczynek, 180 s | 73 440 | 49 | 408 | ok. 1,1 GB |
| sam `api` pod ruchem (`pyroscope_ebpf_pprof_bytes_total`) | 82 468 | – | 1006 | ok. 2,6 GB |

Pyroscope po stronie odbioru (`pyroscope_distributor_received_*_bytes_sum{type="process_cpu"}`): 2,08 MB
skompresowane, 5,17 MB po dekompresji, czyli współczynnik ok. 2,5. Jeśli Grafana Cloud liczy ingest po dekompresji,
górne oszacowanie pod ciągłym pełnym obciążeniem to ok. 39 GB/miesiąc.

Realistyczny zakres dla worf.pl (ruch przez większość czasu niski, okresowe pomiary PERF): ok. 1–16 GB/miesiąc
skompresowane (3–39 GB po dekompresji). Wolumen rośnie z liczbą procesów zużywających CPU i z różnorodnością stosów,
a w k3s doszłyby procesy systemowe (k3s, containerd, Traefik), o ile cele nie zostaną zawężone do przestrzeni `shop`.

### 6. Limity darmowego planu Grafana Cloud

Strona cennika: <https://grafana.com/pricing/>, odczyt 2026-12-05. Plan Free, Profiles: „Limited to 50 GB ingested per
month”, retencja 14 dni (te same 50 GB i 14 dni dla logów i śladów, limit osobny dla każdego sygnału).

Wolumen z p. 5 mieści się w 50 GB z zapasem w każdym scenariuszu poza ciągłym nasyceniem całego stosu liczonym po
dekompresji (ok. 39 GB, blisko limitu). Strona nie mówi, czy ingest liczy się przed, czy po kompresji.

### 7. Alternatywa bez eBPF (opisowo)

Dla PHP mamy już SPX (obraz `dev` i `api-profiler` na serwerze), który pokazuje klasy i metody Symfony i Doctrine;
nie działa jednak ciągle i ma narzut, więc służy do diagnozy wskazanej ścieżki, nie do stałego podglądu. Dla Node SDK
Pyroscope (`@pyroscope/nodejs`, profiler V8 w procesie, wysyłka push) dałby ciągłe profile CPU i sterty z nazwami
funkcji JS bez uprawnień do hosta, ale to nowa zależność sklepu i ten sam problem minifikacji bez map źródeł. Pyroscope
przyjmuje też pprof z Go (`pyroscope.scrape` endpointu `/debug/pprof` Caddy/FrankenPHP), co dałoby warstwę Go bez
eBPF, ale nadal bez PHP.

## Rekomendacja

**Nie wdrażać teraz** (`pyroscope.ebpf` w Alloy v1.21.3 dla naszego stosu).

1. Uruchomienie: technicznie możliwe bez `privileged`, ale wymaga `hostPID`, `hostPath` i siedmiu capabilities, czyli
   wyłomu w `monitoring-no-host-access` dla obrazu strony trzeciej z dostępem do pamięci wszystkich procesów węzła.
2. Języki: dla API, głównego celu profilowania, nie daje nazw ani PHP (ZTS), ani Go (1.27 > 1.26), więc nie odpowiada
   na pytanie „który kod PHP kosztuje”; Node działa, ale bez map źródeł nazwy naszego kodu są zminifikowane.
3. Czytelność: usługi rozróżnialne, a profile ES i Postgresa wartościowe, ale te same pytania rozstrzygają tańsze
   narzędzia, które już mamy (Profile API ES, `pg-top`, SPX).
4. Narzut: lokalnie niemierzalny wobec szumu przy 19 Hz, Alloy ok. 1% CPU w spoczynku, 3–5% pod ruchem, ok. 200 MiB
   RAM; to nie przesądza, ale RAM jest kosztem na małym serwerze.
5. Wolumen: 1–16 GB/miesiąc (do ok. 39 GB po dekompresji przy ciągłym nasyceniu) – mieści się w limicie.
6. Plan darmowy: 50 GB/miesiąc i 14 dni wystarczają, więc koszt nie jest przeszkodą.
7. Alternatywy: SPX na żądanie pokrywa PHP lepiej; ciągłe profilowanie warto rozważyć ponownie, gdy profiler OTel
   (a za nim Alloy) obsłuży PHP ZTS i Go 1.27, albo w wariancie bez eBPF (scrape pprof Go, SDK Node) – każdy z nich to
   osobna decyzja z nową zależnością.

Warunek, przy którym wróciłbym do tematu: Alloy z profilerem obsługującym PHP ZTS i bieżące Go, sprawdzony takim samym
eksperymentem, i zgoda właściciela na wyjątek w polityce przestrzeni `monitoring` (osobny workload z jawnie wymienionymi
capabilities i testem w `tests/test_monitoring.py`).

## Niewiadome, których lokalny test nie rozstrzyga

- Jądro worf.pl (wersja, BTF, zamontowany tracefs, `kernel.perf_event_paranoid`, `unprivileged_bpf_disabled`, lockdown)
  – nie sprawdzano.
- Architektura: test był na arm64, serwer to x86_64. Błędy PHP ZTS i wersji Go są niezależne od architektury, ale
  unwinding natywny, V8 i narzut mogą się różnić.
- Narzut na serwerze o mniejszej liczbie rdzeni i pod realnym ruchem; lokalny pomiar był pod obciążeniem innych stosów.
- Czy Grafana Cloud liczy ingest profili przed, czy po dekompresji, i jak liczy etykiety/serie profili.
- Zachowanie z chartem `k8s-monitoring` 4.6.0 (funkcja profilowania, osobny instancja Alloy, DaemonSet a operator Alloy
  bez uprawnień do DaemonSetów) – nie testowano w k3d.
- Czy nowsza wersja Alloy (po v1.21.3) obsługuje Go 1.27 i PHP ZTS – nie sprawdzano, zgodnie z założeniem użycia
  przypiętej wersji.
- Udziały w profilu Node: za mało próbek (ok. 86), by wnioskować o kosztach sklepu.
