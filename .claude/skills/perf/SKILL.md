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
   dla PHP (obraz deweloperski API). Wystarcza, gdy zmiana dodaje albo zmienia zapytanie na istniejącym modelu. Na
   danych `make seed` wynik niczego nie dowodzi: planer na małej tabeli wybiera inny plan.
2. **Eksperyment na samej technologii przed implementacją.** Gdy zadanie wybiera model danych, mapowanie, strategię
   indeksu, cache albo kolejki: sama usługa (Postgres, Elasticsearch, Redis, RabbitMQ) z danymi w skali i zapytaniami
   reprezentującymi warianty, bez kodu aplikacji. Wzór: `docs/reports/perf-2-search-model-2026-11-25.md`. Wynik
   trafia do specyfikacji. Dane bierz najpierw z generatora projektu (sekcja „Dane w skali”). Dane syntetyczne
   (np. `generate_series`) są uzasadnione, gdy generator nie ma potrzebnego rozmiaru albo rozkładu wartości: napisz
   wtedy, czego mu brakuje, odwzoruj szerokość wiersza i rozkłady, a wynik potwierdź na danych generatora w
   największym dostępnym profilu.
3. **Pomiar całej ścieżki** istniejącym k6 na klastrze k3d z obrazami produkcyjnymi. Potrzebny, gdy wynik zależy od
   współdziałania warstw (cache, Varnish, pule, kolejki) albo gdy trzeba potwierdzić budżet.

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

Pomiar albo operacja na serwerze demo wyłącznie celami `infra/k8s/Makefile`, po zgodzie właściciela w rozmowie,
która nazywa operację, host i profil danych. Najpierw lokalnie.

## Koniec pracy

- W opisie PR jedna linia: czym sprawdzono i z jakim wynikiem, albo „nie dotyczy”. Pomiar całej ścieżki ma raport
  w `docs/reports/` przypięty do rewizji.
- Budżet niespełniony albo istotne ryzyko nierozstrzygnięte: przynieś je właścicielowi z liczbą i wariantami. Nie
  odraczasz go sam, żeby zamknąć zadanie.
