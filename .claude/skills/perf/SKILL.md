---
name: perf
description: Weryfikacja założeń wydajności i skali. Użyj, gdy zmiana dotyka dużego zbioru albo gorącej ścieżki (zapytanie SQL albo Elasticsearch, indeks, mapowanie, agregacja, paginacja, operacja masowa, cache, kolejka i worker, blokady i pule, pamięć, wywołania sieciowe) albo gdy projekt wybiera model danych zależny od skali 10 mln produktów; także przed każdym pomiarem czasu i testem obciążeniowym.
---

# Wydajność i skala

Istotne założenie wydajności weryfikuj najtańszym sposobem, który je naprawdę potwierdza. Skala i budżety: `docs/vision.md`,
„Wymagania niefunkcjonalne”, oraz W1–W20 w `docs/features/performance-program/spec.md`.
Ścieżka bez budżetu: zaproponuj liczbę z uzasadnieniem właścicielowi.

## Trzy szczeble (wybierz najniższy, który rozstrzyga)

1. **Plan albo profil na danych w skali:** `EXPLAIN (ANALYZE, BUFFERS)`, Profile API Elasticsearcha, SPX, Symfony Profiler,
   inspektor Node. Na danych `make seed` wynik niczego nie dowodzi (planer na małej tabeli wybiera inny plan).
2. **Eksperyment na samej usłudze** (Postgres, ES, Redis, RabbitMQ) z danymi w skali, bez kodu aplikacji, gdy wybierasz
   model danych, mapowanie, indeks, cache albo kolejki. Wzór: `docs/reports/perf-2-search-model-2026-11-25.md`. Dane
   najpierw z generatora projektu; syntetyczne tylko gdy generator nie ma rozmiaru albo rozkładu (wynik potwierdź na jego danych).
3. **Pomiar całej ścieżki** pętlą programu PERF (`docs/features/performance-program/spec.md`), gdy wynik zależy od
   współdziałania warstw: diagnoza i porównanie przed i po na lokalnym stosie `perf-server` (M4 Max, profil `server`,
   host bez innych stosów), wynik W1–W20 z nocnego okna na worf.pl. Klaster k3d (`make -C infra/k8s load`) sprawdza
   scenariusz i porównuje warianty.

## Dane w skali

- Profile generatora: `small`, `medium` (1 mln produktów), `server` i `full` (10 mln). `make seed-scale PROFILE=<profil>`
  kasuje dane modułów, `make seed` przywraca dane E2E. Opis: `docs/features/demo-data/spec.md`.
- Profil większy niż `small` generuje się godzinami, zajmuje dziesiątki do setek GB i pobiera zdjęcia danymi z pliku
  właściciela (`DEMO_PHOTOS_ENV_FILE`; nie czytasz go ani nie wypisujesz). Uzgodnij z właścicielem; `make -C infra/k8s load`
  z `LOAD_DATA` innym niż `seed`: `infra/k8s/CLAUDE.md`, „Serwer”. Najpierw sprawdź, czy dane już gdzieś są.
- `medium` nie rozstrzyga o 10 mln tam, gdzie koszt nie rośnie liniowo (agregacje, facety, głęboka paginacja, sort bez
  indeksu, indeks większy niż pamięć, liczba shardów, trafienia cache, zaległość kolejki): potrzebny szczebel 2 na 10 mln
  albo pomiar na serwerze, nie ekstrapolacja.
- Przed pomiarem czytającym wyszukiwarkę na `perf-server` sprawdź, że indeks aliasu `products` ma wersję kodu
  (`bin/console catalog:search-index:setup` bez ostrzeżenia; `_meta.definition_hash` i `_meta.document_version` z
  `GET /products/_mapping` równe `ProductIndexDefinition`). Inaczej najpierw `catalog:reindex --async --no-debug`
  (10 mln ok. 40 min): na starym indeksie zapisy są odrzucane (mapping `strict`), więc przebieg nie jest wynikiem.
- Wynik opisuje maszynę i dane. Nie pisz, że system spełnia wymaganie, którego pomiar nie potwierdził.

## Nie tylko zapytania

- Cache: ścieżka zimna i ciepła osobno (zimną dowodzi tylko chybienie mierzonej warstwy); jednoczesne wygaśnięcie wielu wpisów.
- Kolejki i workery: przepustowość wobec napływu, zaległość przy operacji masowej, `failed`.
- Współbieżność: czas trzymania blokad, pule połączeń, liczba workerów PHP, kolejność blokowania.
- Pamięć: sterta ES i JVM, limity kontenerów, ładowanie zbioru zamiast strumieniowania.
- Sieć: liczba żądań na stronę, sekwencyjne zamiast równoległych, rozmiar odpowiedzi.

## Diagnostyka

Zaczynaj od metryk, profiler dopiero dla wskazanej ścieżki. Pokrycie warstw: `docs/stack.md`. Cele klastra łączą się przez
`KUBECONFIG`.

| Pytanie | Lokalnie | worf.pl |
|---|---|---|
| Najdroższe zapytania SQL | `make pg-top` (`RESET=1` przed przebiegiem) | `make -C infra/k8s pg-top` |
| Plan wolnego zapytania (> 500 ms, `auto_explain`) | `docker compose logs postgres` | `kubectl -n shop logs postgres-0` (w Loki linie planu są zamaskowane) |
| Sesje i blokady w chwili problemu | `make pg-activity` | `make -C infra/k8s pg-activity` |
| Czas jednego żądania PHP | `?_profile=1`, `/_profiler` (`APP_ENV=dev`) | `make -C infra/k8s profiler ON=1`, `profiler-forward`, `ON=0` |
| CPU w PHP (flame graph) | SPX w obrazie `dev` (klucz losowy, wyżej) | SPX w `api-profiler` (`/?SPX_KEY=profiler&SPX_UI_URI=/`) |
| Komenda konsoli albo worker | SPX w CLI (niżej) | brak celu |
| CPU i pamięć Node sklepu | `node --cpu-prof` / `--heap-prof` | `make -C infra/k8s node-inspect APP=store` |
| Wolne zapytania ES | Profile API | `make -C infra/k8s search-slowlog ON=1`, Loki, `ON=0` na koniec |
| Wątki ES w chwili problemu | `_nodes/hot_threads` przez `docker compose exec elasticsearch curl` | `make -C infra/k8s hot-threads` |
| Wątki API, p95/p99, RabbitMQ, Redis, PG, ES, k6 | `curl` portu 9180 API i 15692 RabbitMQ | Grafana Cloud |
| Pętla zdarzeń, GC, pamięć Node; Varnish | `curl` portu 9464 kontenera `store` (Varnish tylko w klastrze) | Grafana Cloud (`job` `shop/store`, `shop/varnish`) |
| Błędy i trace'y | Sentry w środowisku `perf-local` (wiersze `.env.local`: `docs/features/sentry/spec.md`, „Trace'y diagnostyczne”) | Sentry; trace'y `make -C infra/k8s traces RATE=0.05`, na koniec `RATE=0` |

- p95/p99 API: `histogram_quantile(0.95, sum by (le, method) (rate(caddy_http_request_duration_seconds_bucket[5m])))`.
  Kubełki tylko dla handlera `srv0`, GET i POST z 2xx, kończą się na 10 s.
- Każdy przebieg obciążeniowy zapisuje obok wyniku k6 metryki serwera z tego samego okna: p95/p99 API (duża różnica
  wobec k6 to kolejka przed API, nie PHP; lokalnie zrzut `curl` przed i po, percentyl z różnicy kubełków), pętla zdarzeń
  i sterta Node (nasycenie CPU sklepu, wyciek w W14; lokalnie odczyt portu 9464 każdej repliki przed i po), Varnish
  (`hits/(hits+misses)` i `lru_nuked` z `varnishstat -1`; spadek trafień unieważnia porównanie z linią bazową).
- Komenda albo worker w SPX: `docker compose exec -e SPX_ENABLED=1 -e SPX_REPORT=full api php bin/console <komenda>`
  (interfejs `/?SPX_KEY=<klucz>&SPX_UI_URI=/`, klucz losowy z buildu obrazu: `docker compose exec api php -r 'echo ini_get("spx.http_key");'`; `SPX_REPORT=flat` drukuje profil na stderr). Worker: ograniczony
  `messenger:consume <transport> --limit=<n> --time-limit=<s>` po zatrzymaniu kontenera workera tego transportu. SPX
  łapie start kernela: porównuj funkcje handlera, nie całość.
- Profiler, SPX, inspektor Node, slowlog i trace'y Sentry mają narzut: nigdy w przebiegu akceptacyjnym. Trace'y zużywają
  limit 5 mln spanów miesięcznie na trzy projekty: stawka 0,02–0,05, nigdy 1; `traces` i `profiler ON=1` zmieniają
  klaster i wymagają zgody, która nazywa operację i host. `api-profiler` pisze do tych
  samych baz, odpowiada tylko z poda, a `measure` odmawia, gdy ma replikę. Profile zawierają tokeny i dane osobowe:
  leżą 48 h na wolumenie i nie trafiają do raportu w całości.
- Nowa metryka w Grafana Cloud (limit serii): lista dozwolonych metryk i etykiet w `monitoring.yaml` i
  `infra/k8s/tests/test_monitoring.py`; nigdy URL ani zapytanie jako etykieta. Działanie sprawdź na danych, nie konfiguracją.

## Istniejące narzędzia najpierw

W PERF wielokrotnie powstawały duplikaty skryptów pomiarowych. Sprawdź: `load/` i `load/README.md` (k6, `baseline.py`),
`make load-smoke`, `make -C infra/k8s load` i `measure`, raporty w `docs/reports/` (linia bazowa), runbook
`infra/k8s/README.md` sekcja 11. Brakujący scenariusz dopisz do istniejącego narzędzia. Subsystemy: skille
`persistence`, `search`, `store-caching`, `messaging`.

## Wynik a szum

- Przed pomiarem `docker ps` (także kontenery jednorazowe) i uzgodnij okno z sesjami na hoście; przebieg spod
  obciążenia jest porównawczy, bez wniosków o wydajności.
- Linia bazowa na tych samych danych, maszynie i rewizji narzędzia; różnica mniejsza niż rozrzut powtórzeń nie jest wynikiem.
- Przyczynę potwierdza zmiana jednego czynnika, nie korelacja.

## Serwer

Pomiar i diagnostyka na worf.pl celami `infra/k8s/Makefile` albo `kubectl`; zgody i tryb nocny: `infra/k8s/CLAUDE.md`
i skill `night`. Pomiar z logowaniem do
panelu: `make -C infra/k8s test-accounts ON=1`, przed zwolnieniem `ON=0`, także po przerwanym przebiegu. Symulator
ruchu demo przez całe okno wyłączony: `make -C infra/k8s demo-traffic ON=0`, na końcu `ON=1`, także po przerwanym
przebiegu. Najpierw lokalnie.

Budżet niespełniony albo ryzyko nierozstrzygnięte: przynieś właścicielowi z liczbą i wariantami.
