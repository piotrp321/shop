---
name: perf
description: Weryfikacja założeń wydajności i skali. Użyj, gdy zmiana dotyka dużego zbioru albo gorącej ścieżki (zapytanie SQL albo Elasticsearch, indeks, mapowanie, agregacja, paginacja, operacja masowa, cache, kolejka i worker, blokady i pule, pamięć, wywołania sieciowe) albo gdy projekt wybiera model danych zależny od skali 10 mln produktów; także przed każdym pomiarem czasu i testem obciążeniowym.
effort: high
---

# Wydajność i skala

Cel: istotne założenie wydajności jest zweryfikowane najtańszym sposobem, który naprawdę je potwierdza, zanim praca
zostanie uznana za skończoną, a przy wyborze konstrukcji zanim powstanie implementacja.

## Wymagania

- Skala docelowa i zasady pomiaru: `docs/vision.md`, „Wymagania niefunkcjonalne”. Budżety gorących ścieżek są w
  wizji, a do czasu ich przeniesienia tam obowiązują W1–W20 z `docs/features/performance-program/plan.md`.
- Ścieżka bez budżetu: zaproponuj liczbę z uzasadnieniem i przynieś ją właścicielowi razem z wynikiem.

## Trzy szczeble weryfikacji

Wybierz najniższy, który rozstrzyga założenie.

1. **Plan albo profil na danych w skali.** `EXPLAIN (ANALYZE, BUFFERS)` zapytania, Profile API Elasticsearcha, SPX
   i Symfony Profiler dla PHP, inspektor Node (sekcja „Diagnostyka”). Wystarcza, gdy zmiana dodaje albo zmienia zapytanie na istniejącym modelu. Na
   danych `make seed` wynik niczego nie dowodzi: planer na małej tabeli wybiera inny plan.
2. **Eksperyment na samej technologii przed implementacją.** Gdy zadanie wybiera model danych, mapowanie, strategię
   indeksu, cache albo kolejki: sama usługa (Postgres, Elasticsearch, Redis, RabbitMQ) z danymi w skali i zapytaniami
   reprezentującymi warianty, bez kodu aplikacji. Wzór: `docs/reports/perf-2-search-model-2026-11-25.md`. Wynik
   trafia do specyfikacji. Dane bierz najpierw z generatora projektu (sekcja „Dane w skali”). Dane syntetyczne
   (np. `generate_series`) są uzasadnione, gdy generator nie ma potrzebnego rozmiaru albo rozkładu wartości: napisz
   wtedy, czego mu brakuje, odwzoruj szerokość wiersza i rozkłady, a wynik potwierdź na danych generatora w
   największym dostępnym profilu.
3. **Pomiar całej ścieżki** na lokalnym stosie `perf-server` (M4 Max, profil `server`, host bez innych stosów) pętlą
   programu PERF: `docs/features/performance-program/plan.md`, „Zasady” 3 i 7, „Proces” i „Scenariusz”. Potrzebny,
   gdy wynik zależy od współdziałania warstw (cache, Varnish, pule, kolejki) albo gdy trzeba potwierdzić budżet.
   worf.pl to środowisko demo o słabszym CPU: pomiar na nim nie weryfikuje W1–W20. Klaster k3d
   (`make -C infra/k8s load`) sprawdza scenariusz i porównuje warianty.

## Dane w skali

- Profile generatora: `small`, `medium` (1 mln produktów, 1 mln zamówień), `server` i `full` (10 mln produktów).
  Lokalnie `make seed-scale PROFILE=<profil>`; cel kasuje dane modułów, a `make seed` przywraca dane testów E2E.
  Opis: `docs/features/demo-data/spec.md`.
- Profil inny niż `small` generuje się godzinami, zajmuje dziesiątki do setek GB i pobiera zdjęcia z prywatnego
  bucketu danymi z pliku właściciela (`DEMO_PHOTOS_ENV_FILE`), którego nie czytasz ani nie wypisujesz. Taki przebieg
  uzgodnij z właścicielem; `make -C infra/k8s load` z `LOAD_DATA` innym niż `seed` wolno uruchomić tylko po jego
  zgodzie w rozmowie (`infra/k8s/CLAUDE.md`, „Cele Makefile”). Najpierw sprawdź, czy dane w potrzebnym profilu już
  gdzieś są.
- `medium` nie rozstrzyga o 10 mln tam, gdzie koszt nie rośnie liniowo: agregacje i facety, głęboka paginacja,
  sortowanie bez indeksu, indeks większy niż pamięć, liczba shardów, współczynnik trafień cache, zaległość kolejki.
  Wtedy potrzebny jest szczebel 2 na 10 mln albo pomiar na serwerze, a nie ekstrapolacja.
- Wspólny lokalny profil `server` (stos `perf-server`) zostaje między epikami. Przed pomiarem, który czyta wyszukiwarkę,
  sprawdź, że indeks aliasu `products` jest w wersji kodu mierzonej rewizji: `bin/console catalog:search-index:setup`
  bez ostrzeżenia o indeksie nieaktualnym, a `_meta.definition_hash` i `_meta.document_version` z `GET /products/_mapping`
  równe `ProductIndexDefinition`. Rewizja z inną definicją albo wersją dokumentu wymaga najpierw przebudowy
  (`catalog:reindex --async --no-debug`, 10 mln ok. 40 min lokalnie); przebieg na starym indeksie nie jest wynikiem, bo
  zapisy produktów do niego są odrzucane (mapping `strict`), a lista panelu idzie ścieżką awaryjną. Raport podaje nazwę
  indeksu, skrót i wersję.
- Wynik opisuje maszynę i dane, na których powstał. Nie pisz, że system spełnia wymaganie, którego nie potwierdził
  pomiar.

## Nie tylko zapytania

- **Cache:** ścieżka zimna i ciepła osobno; dowodem zimnej są tylko żądania z chybieniem warstwy, którą mierzysz;
  co się dzieje przy jednoczesnym wygaśnięciu wielu wpisów.
- **Kolejki i workery:** przepustowość względem tempa napływu, zaległość przy operacji masowej, kolejka `failed`.
- **Współbieżność:** czas trzymania blokad, pule połączeń, liczba workerów PHP, kolejność blokowania.
- **Pamięć:** sterta Elasticsearcha i JVM, limity kontenerów, ładowanie zbioru do pamięci zamiast strumieniowania.
- **Sieć:** liczba żądań na stronę, żądania sekwencyjne zamiast równoległych, rozmiar odpowiedzi.

## Diagnostyka

Pytanie wybiera narzędzie; zaczynaj od metryk, profiler dopiero dla wskazanej ścieżki. Pokrycie warstw i braki: `docs/stack.md`. Cele klastra potrzebują
`KUBE_DIR` (`make -C infra/k8s kubeconfig`), opis przy celach.

| Pytanie | Lokalnie | worf.pl |
|---|---|---|
| Które zapytania SQL kosztują najwięcej | `make pg-top` (`RESET=1` przed przebiegiem) | `make -C infra/k8s pg-top` |
| Gdzie czas jednego żądania PHP (SQL, zdarzenia, serializer, cache) | `?_profile=1` i `/_profiler` w `APP_ENV=dev` | `make -C infra/k8s profiler ON=1`, `profiler-forward`, `ON=0` |
| Gdzie CPU w PHP (funkcje, flame graph) | SPX w obrazie `dev` | SPX w `api-profiler` (`/?SPX_KEY=profiler&SPX_UI_URI=/`) |
| Gdzie czas i CPU komendy konsoli albo workera Messengera | SPX w CLI obrazu `dev` (niżej) | brak celu; tylko lokalnie |
| Gdzie CPU i pamięć w Node sklepu | `node --cpu-prof` / `--heap-prof` w kontenerze sklepu | `make -C infra/k8s node-inspect APP=store` i chrome://inspect |
| Wolne zapytania Elasticsearcha | Profile API (`"profile": true`) | `make -C infra/k8s search-slowlog ON=1`, wpisy w Loki, `ON=0` na koniec okna |
| Wątki API, kolejka żądań, p95/p99 API, kolejki RabbitMQ, Redis, PG, ES, k6 | `curl` na porcie 9180 API i 15692 RabbitMQ w sieci stosu | Grafana Cloud (metryki Alloy, `argocd/apps/monitoring.yaml`) |
| Pętla zdarzeń, GC i pamięć Node sklepu; trafienia, chybienia i wyrzucenia Varnisha | `curl` na porcie 9464 kontenera `store` (Varnish: tylko w klastrze) | Grafana Cloud (`job` `shop/store`, `shop/varnish`) |
| Błędy i ślady rozproszone | lokalny Sentry nie istnieje: logi | Sentry (bez płatnego Profiling) |

- p95 i p99 API po stronie serwera: `histogram_quantile(0.95, sum by (le, method) (rate(caddy_http_request_duration_seconds_bucket[5m])))`.
  Kubełki są tylko dla zewnętrznego handlera `srv0`, GET i POST z kodem 2xx; błędy i inne metody mają tylko sumę i liczbę.
  Kubełki Caddy kończą się na 10 s, więc percentyl powyżej tej granicy to tylko „ponad 10 s”.
- Każdy przebieg obciążeniowy (pętla PERF, `load`, `measure`) zapisuje obok wyniku k6 metryki serwera z tego samego
  okna, a raport je podaje; bez nich wynik k6 nie mówi, która warstwa kosztuje:
  - **p95/p99 API po stronie serwera** wobec p95/p99 k6: duża różnica to kolejka przed API (Varnish, ingress, sieć
    generatora), nie PHP. Lokalnie nie ma Prometheusa: zrzut `curl` z portu 9180 API przed i po przebiegu, percentyl
    z różnicy kubełków (liczniki).
  - **Pętla zdarzeń, GC i sterta Node sklepu** (`nodejs_eventloop_*`, `nodejs_gc_duration_seconds_total`,
    `nodejs_heap_used_bytes`): wykorzystanie bliskie 1 albo opóźnienie p99 rzędu dziesiątek ms przy wolnym API to
    sklep nasycony CPU; rosnąca sterta w biegu długim (W14) to wyciek. Okno opóźnienia i wykorzystania to czas od
    poprzedniego odczytu: lokalnie `curl` portu 9464 każdej repliki tuż przed i tuż po przebiegu daje wartość całego
    przebiegu; w klastrze odczytuje Alloy co minutę, więc nie czytaj portu ręcznie.
  - **Varnish:** współczynnik trafień `hits / (hits + misses)` i `lru_nuked` z różnicy liczników; lokalnie
    `docker compose exec varnish varnishstat -1` przed i po. Spadek trafień albo wyrzucenia pod obciążeniem zmieniają
    ścieżkę z ciepłej na zimną i unieważniają porównanie z linią bazową.
  - Na serwerze te same serie w Grafana Cloud (`job` `shop/api`, `shop/store`, `shop/varnish`) dla przedziału przebiegu;
    zapytanie o p95 zakresem `rate` nie dłuższym niż przebieg.
- Komenda albo worker w SPX: `docker compose exec -e SPX_ENABLED=1 -e SPX_REPORT=full api php bin/console <komenda>`;
  raport jest w interfejsie SPX tego samego kontenera (`/?SPX_KEY=dev&SPX_UI_URI=/`), `SPX_REPORT=flat` drukuje profil płaski
  na stderr. Worker profiluje się ograniczonym `messenger:consume <transport> --limit=<n> --time-limit=<s>` w kontenerze
  `api`; najpierw zatrzymaj kontener workera tego transportu, inaczej wiadomości trafią do niego. SPX profiluje cały
  proces, więc start kernela wchodzi do wyniku (w `dev` kilka sekund ładowania klas): porównuj funkcje handlera, nie czas
  całości. `bin/console --profile -vvv <komenda>` podaje tylko czas i pamięć całej komendy.
- Profiler, SPX, inspektor Node i slowlog mają narzut: nigdy w przebiegu akceptacyjnym. `api-profiler` nie dostaje
  ruchu sklepu, ale pisze do tych samych baz; odpowiada tylko z poda (port-forward, poza `/health`), a `measure`
  odmawia, gdy ma replikę. Profile zawierają tokeny i dane osobowe z odpowiedzi (środowisko procesu z sekretami jest
  z nich usuwane): leżą 48 h na jego wolumenie (`profiler ON=1|0` kasuje starsze, `CLEAN=1` wszystkie) i nie trafiają
  do raportu w całości, tylko wnioski i liczby.
- Liczba serii w Grafana Cloud jest ograniczona (darmowy plan): nowa metryka idzie przez listę dozwolonych metryk
  i etykiet w `monitoring.yaml` i tabelę serii w `infra/k8s/tests/test_monitoring.py`; nigdy URL ani tekst zapytania
  jako etykieta.
- Działanie metryk sprawdza się na danych (seria w Grafanie, wynik `curl`), nie samą obecnością konfiguracji.

## Istniejące narzędzia najpierw

Zanim napiszesz skrypt pomiarowy, sprawdź te (w programie PERF wielokrotnie powstawały ich duplikaty):

- `load/` i `load/README.md`: scenariusze k6 (katalog, wyszukiwarka, koszyk, checkout, zapisy), `baseline.py` do
  ścieżki zimnej i ciepłej, wybór danych do scenariuszy;
- `make load-smoke` (czy skrypty działają), `make -C infra/k8s load` i `make -C infra/k8s measure` (pomiar; opis przy
  celach i w `infra/k8s/CLAUDE.md`);
- Sentry Performance i Grafana Cloud dla serwera demo (tylko odczyt), lokalna Grafana dla telemetrii agentów;
- wcześniejsze raporty w `docs/reports/` jako linia bazowa i wzór metody;
- runbook `infra/k8s/README.md`, sekcja 11 (pomiar na k3d i dane w skali).

Wiedza podsystemów: testy planów zapytań i migracje na dużych tabelach w skillu `persistence`, model indeksu
i przebudowa w `search`, cache stron sklepu w `store-caching`, kolejki i workery w `messaging`.

Brakujący scenariusz dopisz do istniejącego narzędzia.

## Wynik a szum

- Przed pomiarem czasu sprawdź `docker ps` (także kontenery jednorazowe) i uzgodnij okno z innymi sesjami na tym
  hoście. Pomiary na jednym hoście idą po kolei. Przebieg spod obciążenia jest porównawczy: bez wniosków
  o wydajności.
- Porównuj z linią bazową zmierzoną na tych samych danych, tej samej maszynie i tej samej rewizji narzędzia. Powtórz
  przebieg; różnica mniejsza niż rozrzut powtórzeń nie jest wynikiem.
- Odróżniaj obserwację od hipotezy o przyczynie. Przyczynę potwierdza zmiana jednego czynnika, nie korelacja.

## Serwer

Pomiar albo operacja na serwerze demo wyłącznie celami `infra/k8s/Makefile`. Za dnia po zgodzie właściciela
w rozmowie, która nazywa operację, host i profil danych; jedna zgoda na okno pomiarowe obejmuje wszystkie przebiegi
i cele diagnostyczne tego okna, które nazywa, a wdrożenie wymaga osobnego polecenia. W oknie nocnym (23:00–10:00)
pomiar, diagnostyka i wdrożenie nie wymagają zgody: skill `night` (wyjątki N6). Na czas okna na serwerze zajmij okno
serwera `~/.shop-server-window` według skilla `night`, krok 3 (zajęcie atomowe, własne okno wykorzystujesz dalej,
przeterminowane cudze tylko pod blokadą sprzątania) i zwolnij je na końcu: tryb nocny innej sesji wtedy nie wdraża ani
nie uruchamia operacji na serwerze. Pomiar albo profilowanie z logowaniem do panelu: po zajęciu okna
`make -C infra/k8s test-accounts ON=1`, a przed zwolnieniem `ON=0`, także po przerwanym albo nieudanym przebiegu
(zgoda na okno to obejmuje). Najpierw lokalnie.

## Koniec pracy

- W opisie PR jedna linia: czym sprawdzono i z jakim wynikiem, albo „nie dotyczy”. Pomiar całej ścieżki ma raport
  w `docs/reports/` przypięty do rewizji.
- Budżet niespełniony albo istotne ryzyko nierozstrzygnięte: przynieś je właścicielowi z liczbą i wariantami. Nie
  odraczasz go sam, żeby zamknąć zadanie.
