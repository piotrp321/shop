# Stos i profilowanie

Mapa technologii sklepu i tego, czym każdą warstwę da się zmierzyć albo sprofilować: co mamy, co jest tylko częściowo
i czego brakuje. Wersje są przypięte w `infra/docker-compose.yml`, w `Dockerfile` aplikacji i w ich manifestach
zależności; tu ich nie powtarzamy. Jak uruchomić narzędzie (cele, porty, zgody na okno pomiarowe): skill `perf`,
„Diagnostyka”, i opisy przy celach `make/*.mk` oraz `infra/k8s/Makefile`.

Oznaczenia: ✅ jest i działa, ⚠️ częściowo (tylko na żądanie, bez rozbicia, nieopisane albo tylko lokalnie), ❌ brak.

## Stos

| Warstwa | Technologia | Gdzie |
|---|---|---|
| API | PHP 8.5 na FrankenPHP (tryb worker), Symfony 8, Doctrine ORM, Messenger, Monolog, Nelmio (OpenAPI) | `apps/api` |
| Workery | Symfony Messenger: `worker-relay` (outbox → RabbitMQ), `worker-notifications`, `worker-commands`, `worker-indexing` | `infra/docker-compose.yml`, skill `messaging` |
| Sklep | Next.js (App Router, ISR) na Node, React, TypeScript, Tailwind CSS, shadcn/ui; dwie usługi: `store` i `store-checkout` | `apps/store` |
| Panel | Vue 3, Vite, Pinia, Tailwind CSS, shadcn-vue; statyczny build na nginx | `apps/admin` |
| Baza | PostgreSQL z `pg_stat_statements` i `track_io_timing` | `infra/postgres` |
| Wyszukiwarka | Elasticsearch z wtyczką analizy polskiej | `infra/elasticsearch`, skill `search` |
| Cache i sesje | Redis (aplikacja) i `redis-cache` (cache ISR sklepu) | `infra/docker-compose.yml` |
| Kolejki | RabbitMQ (AMQP) i transport Doctrine Messengera | skill `messaging` |
| Cache HTTP | Varnish przed odczytami katalogu API | `infra/varnish` |
| Tożsamość | Keycloak (realmy sklepu i panelu) | `infra/keycloak` |
| Obrazy | Garage (S3, prywatny bucket) i imgproxy | `infra/docker-compose.yml` |
| Poczta (lokalnie) | Mailpit | `infra/docker-compose.yml` |
| Serwer | k3s na VPS, chart Helm, Argo CD, Sealed Secrets, kopie restic do R2 | `infra/k8s` |
| Obserwowalność | Grafana Cloud (Alloy: metryki, logi do Loki, zdarzenia klastra, alerty), Sentry (błędy, trace'y na żądanie) | `infra/k8s/argocd/apps/monitoring.yaml`, `docs/features/sentry` |
| Testy i pomiary | PHPUnit, Vitest, Playwright, Lighthouse CI, k6 i `baseline.py` | `apps/*`, `e2e`, `load` |

## Profilowanie według warstw

### API (PHP, Symfony)

| Co | Narzędzie | Stan |
|---|---|---|
| Czas jednego żądania rozbity na SQL, zdarzenia, serializer, cache, bezpieczeństwo | Symfony Profiler (`?_profile=1`, `/_profiler`): lokalnie `APP_ENV=dev`, na serwerze `api-profiler` (`profiler ON=1`, `profiler-forward`) | ✅ |
| CPU i pamięć na poziomie funkcji, flame graph | SPX: obraz `dev` lokalnie, `api-profiler` na serwerze | ✅ |
| Przepustowość i kolejka FrankenPHP (zajęte wątki, kolejka workera, żądania w toku, crashe) | metryki Caddy/FrankenPHP z portu 9180 w Grafana Cloud | ✅ |
| Rozkład czasów odpowiedzi API po stronie serwera (p95, p99) | kubełki histogramu Caddy w Grafana Cloud dla odpowiedzi 2xx na GET i POST (zapytanie: skill `perf`, „Diagnostyka”); błędy i inne metody tylko suma i liczba | ✅ |
| Czas żądań w produkcji, próbkowany, z podziałem na spany (SQL, HTTP, ES) | Sentry Performance: wyłączone (`tracesSampleRate: 0`), włączane na diagnozę | ⚠️ |
| Ciągłe profilowanie CPU w produkcji (bez ręcznego włączania) | brak; Alloy `pyroscope.ebpf` sprawdzony lokalnie i odrzucony: bez nazw PHP (FrankenPHP to PHP ZTS) i Go, wymaga `hostPID` i capabilities w przestrzeni `monitoring` (`docs/reports/pyroscope-ebpf-experiment-2026-12-05.md`) | ❌ |
| Komendy konsoli i workery Messengera | SPX w CLI obrazu `dev` (`SPX_ENABLED=1`, worker przez ograniczone `messenger:consume`), `bin/console --profile -vvv` dla czasu i pamięci całej komendy; tylko lokalnie (skill `perf`, „Diagnostyka”) | ✅ |
| Czas obsługi wiadomości przez handler, przepustowość workera | brak metryk per handler; widać tylko długość kolejek RabbitMQ i transportu Doctrine | ❌ |

### Baza (PostgreSQL)

| Co | Narzędzie | Stan |
|---|---|---|
| Najdroższe zapytania (łączny i średni czas, I/O) | `pg_stat_statements`: `make pg-top`, `make -C infra/k8s pg-top`, `RESET=1` przed przebiegiem | ✅ |
| Plan jednego zapytania na danych w skali | `EXPLAIN (ANALYZE, BUFFERS)`, testy planów zapytań list panelu (skill `persistence`) | ✅ |
| Metryki serwera (połączenia, blokady, cache hit, rozmiary) | eksporter Postgres w Alloy, Grafana Cloud (lista dozwolonych metryk) | ✅ |
| Plany wolnych zapytań z produkcji, zapisane automatycznie | `auto_explain`: nie jest włączony; `log_min_duration_statement` celowo wyłączony, bo loguje parametry | ❌ |
| Czekanie na blokady w chwili problemu | `pg_stat_activity` i `pg_locks` ręcznie przez `psql`; bez celu make ani opisu | ⚠️ |

### Elasticsearch

| Co | Narzędzie | Stan |
|---|---|---|
| Koszt jednego zapytania rozbity na fazy i shardy | Profile API (`"profile": true`) | ✅ |
| Wolne zapytania na serwerze | `make -C infra/k8s search-slowlog ON=1`, wpisy w Loki | ✅ |
| Sterta JVM, GC, cache, czasy wyszukiwania | eksporter Elasticsearch w Alloy, Grafana Cloud | ✅ |
| Gdzie CPU węzła w chwili problemu | `_nodes/hot_threads`: natywne API, bez celu make ani opisu | ⚠️ |

### Redis

| Co | Narzędzie | Stan |
|---|---|---|
| Pamięć, trafienia, klienci, polecenia | eksporter Redis w Alloy, Grafana Cloud (`redis`; `redis-cache` sklepu tylko z poda) | ⚠️ |
| Wolne polecenia | `SLOWLOG GET` i `--latency`: natywne w `redis-cli`, bez celu make ani opisu | ⚠️ |

### Kolejki (RabbitMQ i Messenger)

| Co | Narzędzie | Stan |
|---|---|---|
| Długość kolejek, tempo publikacji i potwierdzeń, konsumenci | metryki `/metrics/detailed` RabbitMQ w Grafana Cloud, konsola zarządzania lokalnie | ✅ |
| Wiadomości z błędem | `messenger:failed:show`, `make -C infra/k8s failed`, ekran panelu „Stan systemu” | ✅ |
| Opóźnienie od zapisu do obsługi (outbox → handler) | brak metryki wieku wiadomości i czasu obsługi | ❌ |

### Sklep (Next.js, Node)

| Co | Narzędzie | Stan |
|---|---|---|
| CPU i sterta procesu Node | `node --cpu-prof` / `--heap-prof` lokalnie, `make -C infra/k8s node-inspect APP=store` i chrome://inspect na serwerze | ✅ |
| Trafienia cache ISR i Varnisha w pomiarze | nagłówki cache w raporcie `baseline.py` (wiersze `cache=hit|miss`) | ✅ |
| Wydajność stron w laboratorium (LCP, TBT, CLS) | Lighthouse CI w `e2e/lighthouse` | ✅ |
| Metryki procesu Node w produkcji (opóźnienie i wykorzystanie pętli zdarzeń, czas GC, sterta, pamięć) | wbudowane API Node (`src/observability/process-metrics.ts`) na porcie 9464 każdej repliki `store` i `store-checkout`, Alloy w Grafana Cloud (`job` `shop/store`) | ✅ |
| Czasy renderu tras | brak metryki na trasę; tylko trace'y Sentry na żądanie | ❌ |
| Trace'y renderu i żądań do API | Sentry (`@sentry/nextjs`), wyłączone jak w API | ⚠️ |
| Web Vitals od prawdziwych użytkowników (RUM) | nie zbieramy; zgłoszenie [#1191](https://github.com/piotrp321/shop/issues/1191) | ❌ |
| Rozmiar bundla JS na trasę | analizator bundla Next (wbudowany albo `@next/bundle-analyzer`): nieużywany | ❌ |
| Render komponentów React | React DevTools Profiler: narzędzie przeglądarki, bez konfiguracji w repo | ⚠️ |

### Panel (Vue, Vite)

| Co | Narzędzie | Stan |
|---|---|---|
| Czas zapytań panelu do API pod obciążeniem | `make load-panel` (W7, P4) | ✅ |
| Błędy i trace'y w przeglądarce | Sentry (`@sentry/vue`), trace'y według `SENTRY_TRACES_SAMPLE_RATE` | ⚠️ |
| Rozmiar bundla | `rollup-plugin-visualizer` albo `vite build --mode` z raportem: brak | ❌ |
| Render komponentów | Vue DevTools: narzędzie przeglądarki, bez konfiguracji w repo | ⚠️ |

### Warstwy przed aplikacją i usługi pomocnicze

| Co | Narzędzie | Stan |
|---|---|---|
| Varnish: trafienia, chybienia, wyrzucenia, obiekty, pamięć cache | `varnish-otel` z obrazu Varnisha jako sidecar w klastrze (liczniki `varnishstat`, bez logów żądań), Alloy w Grafana Cloud (`job` `shop/varnish`); lokalnie `varnishstat` w kontenerze | ✅ |
| imgproxy: czas przetwarzania, kolejka | imgproxy ma wbudowane metryki Prometheus; niewłączone i niezbierane | ❌ |
| Keycloak: czasy logowania, sesje | Keycloak ma metryki (`KC_METRICS_ENABLED`); niewłączone i niezbierane | ❌ |
| Garage: opóźnienia S3 | Garage ma endpoint metryk administracyjnych; niezbierany | ❌ |

### Cały system

| Co | Narzędzie | Stan |
|---|---|---|
| Obciążenie i czasy po stronie klienta (scenariusze katalogu, wyszukiwarki, koszyka, kasy, zapisów) | k6 (`load/`), metryki k6 w Grafana Cloud | ✅ |
| Ścieżka zimna i ciepła katalogu | `load/baseline.py`, `make -C infra/k8s measure` | ✅ |
| Zasoby węzła i podów (CPU, pamięć, presja, dysk) | node-exporter, cAdvisor, kube-state-metrics w Grafana Cloud | ✅ |
| Logi wszystkich podów i zdarzenia klastra | Loki w Grafana Cloud (maskowanie w Alloy) | ✅ |
| Ślad rozproszony jednego żądania przez sklep → Varnish → API → PG/ES/Redis | Sentry łączy sklep z API, gdy trace'y są włączone; bez spanów Varnisha i bez stałego próbkowania | ⚠️ |
| Korelacja logów jednego żądania | `correlation_id` w logach i w zdarzeniach Sentry | ✅ |

## Braki według wartości dla programu wydajności

Kolejność według tego, ile pytań pomiaru PERF zostaje dziś bez odpowiedzi; każdy punkt to osobna decyzja (nowa zależność
albo nowe serie w limicie darmowego planu Grafana Cloud wymagają zgody właściciela).

1. **Czas obsługi i wiek wiadomości Messengera.** Opóźnienie indeksowania i powiadomień widać dziś tylko jako
   długość kolejki.
2. **Ciągłe profilowanie albo próbkowane trace'y w produkcji.** SPX i Symfony Profiler odpowiadają tylko na żądanie
   w oknie pomiarowym. Profilowanie eBPF (Pyroscope przez Alloy) nie daje dziś nazw PHP ani Go i wymaga dostępu do
   hosta (raport z 2026-12-05); wrócić do niego, gdy profiler obsłuży PHP ZTS i bieżące Go. Do tego czasu zostaje
   stały niski sampling trace'ów Sentry.
3. **`auto_explain` z progiem i bez parametrów** (`auto_explain.log_parameter_max_length = 0`) jako zamiennik
   wyłączonego `log_min_duration_statement`.
4. **Czasy renderu tras sklepu.** Metryki procesu Node pokazują pętlę zdarzeń i GC, ale nie to, która trasa kosztuje.
5. **Analiza bundli sklepu i panelu oraz Web Vitals z ruchu** ([#1191](https://github.com/piotrp321/shop/issues/1191)).
   Mniej pilne: Lighthouse pokrywa laboratorium, a ruch demo jest mały.
6. **Metryki imgproxy, Keycloaka i Garage.** Na końcu: nie leżą na gorącej ścieżce katalogu, a każda dodaje serie.
