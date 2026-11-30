# CI-DURATION: plan

Dokument roboczy; po ukończeniu funkcji usuń. Specyfikacja: `spec.md`. Każdy PR to jedna logiczna zmiana, mergowana
squashem po zielonym CI i zgodzie właściciela; po każdym etapie pomiar na pełnym przebiegu `main` i aktualizacja
liczb w specyfikacji (R6). Zmiany nie wymagają zmiany rulesetów ani uprawnień.

## Etap 0. Pomiary i raportowanie (bez zmiany zachowania testów)

| Zadanie | Zakres | Gotowe, gdy |
|---|---|---|
| 0.1 `ci-budget.py` w trybie raportu | skrypt, testy (ścieżka błędu: brak API, brak danych, pusta historia), niewymagany job `ci-report` (`needs: [checks, e2e]`, `if: always()`), test workflowu R8, `.github/ci-budget.json` z budżetami z linii bazowej | podsumowanie pokazuje ścianę, ścieżkę krytyczną (przygotowanie vs praca), runner-sekundy, modele 1/2/3 przebiegów; nic nie jest czerwone |
| 0.2 `ci-timings` | każdy job testowy dołącza JSON czasów klas i plików (PHPUnit JUnit, Playwright reporter JSON) | artefakt jest na przebiegach `main` i PR |
| 0.3 Instrumentacja | `workflow_dispatch` w `ci.yml` (osobny mały PR), próba odczytu API jobów i artefaktów z obecnym `permissions` (A6), `vmstat 5` i `docker stats` w tle w jobie API, k8s i shardzie E2E (artefakt), znaczniki zdrowia kontenerów w „Wait for the stack”, czasy kroków generatora demo-data | dane A1, A3 w jednym pełnym przebiegu |
| 0.4 Eksperymenty z jednym czynnikiem (gałąź robocza, `workflow_dispatch`, 3 powtórzenia przeplatane) | E1: wycofanie samego indeksu SKU w bazie testowej i ponowny przebieg tego samego commita; E2: jeden shard E2E z `--workers=2`; E3: dwa procesy PHPUnit na jednej bazie z `TEST_TOKEN` | rozstrzygnięte A1, A2, A4; wyniki w raporcie |

## Etap 1. Mniej runner-minut (niskie ryzyko, bez zmiany architektury)

| Zadanie | Zakres | Szacunek |
|---|---|---|
| 1.1 `analyze()` w teście 56 s, plus pomiar | `PricingStepsTest` | −50 s |
| 1.2 Szablon danych demo-data (D1) | `RunsDemoDataSteps`, klasy tylko do odczytu i z uszkodzeniami na kopii z DAMA; reszta bez zmian | −600 s testów |
| 1.3 k8s (D7) | po `vmstat` z 0.3: restore `-SI`, podział plików na procesy po klasach, `render.sh`/schema w jednym kontenerze, kroki w tle; atrapa w procesie tylko jeśli pomiar ją uzasadni | k8s 18,7 → ? (nie zmierzone) |
| 1.4 Wagi shardów z historii (D9) | `scope` liczy przydział plików E2E z 5 przebiegów `main`; fallback na wagi statyczne | najdłuższy shard 840 → ok. 520 s |
| 1.5 Sesje pracowników i dane przez API w E2E (D5) | `loginStaff`/`openPanelAs`, zamówienia przez API | ok. −400 s Playwrighta |
| 1.6 Sklep: obraz produkcyjny raz (D6, A3) | etap `prod` budowany raz na przebieg, shardy go pobierają; przed zmianą układu shardów | zależnie od A3 |

Szacunek po etapie: ok. 65–70 runner-min; ściana ok. 10–12 min. Pierwszy PR etapu 0 poprzedza pozostałe, żeby kolejne
miały linię bazową z raportu.

## Etap 2. Mniej jobów, więcej zapełnienia

| Zadanie | Zakres | Szacunek |
|---|---|---|
| 2.1 `TEST_TOKEN` (D3) | `doctrine.yaml`, alias ES, vhost/kolejka i prefiks bucketu z tokenem, asercje w 5 testach, szablon `shop_test`, grupa szeregowa dla klas bez izolacji, testy ścieżki błędu (pusty token, dwa procesy na jednej bazie) | warunek 2.2 |
| 2.2 Jeden job API z procesami (D3) | zastępuje 4 części; grupa szeregowa dla testów czasowych | −3 × ok. 110 s przygotowania i zapełnienie CPU |
| 2.3 E2E: konta per worker i projekt `global` (D4) | `globalSetup`, `partialImport`, wybór konta po `parallelIndex`, kategoria testowa, refaktory na unikalne produkty | warunek 2.4 |
| 2.4 E2E: shardy × workery z pomiaru | konfiguracja według E2 i 0.3 | najdłuższy shard ok. 350 s |

Szacunek po etapie: ok. 45–55 runner-min; ściana ok. 6–8 min.

## Etap 3. Dojście do 5 min i bramka

| Zadanie | Zakres |
|---|---|
| 3.1 Stały koszt jobów (D6) | Keycloak `--optimized`, obraz ES w GHCR, `vendor` w obrazie, równoległy start usług |
| 3.2 Podział `apps` | Vitest i analiza statyczna rozłożone według czasów, jeśli job przekracza budżet |
| 3.3 Układ jobów dla 1/2/3 przebiegów | wybór liczby shardów i procesów z pomiaru, zgodnie z modelem pojemności |
| 3.4 Bramka blokująca (D10) | po kryteriach R5 i zgodzie właściciela; zmiana `ci-budget.json` w trybie `enforce` |
| 3.5 Skille i `CLAUDE.md` | `testing`, `perf`, `debugging`, jedno zdanie w „CI”; usunięcie tego planu |

## Weryfikacja i przegląd

- Przed implementacją: niezależny przegląd projektu agentem `verifier` (`opus`), uwagi rozstrzygnięte w specyfikacji.
- Każdy PR: test przed kodem dla logiki (skrypt budżetu, przydział shardów, atrapa k8s), ścieżka błędu i próba obejścia
  dla skryptów; `/code-review` na `medium`, przy zmianach izolacji testów (2.1, 2.2, 2.3) na `high`; agent `verifier`
  przy 2.3 (współbieżność i konta). R3 (lista testów bez zmian) sprawdzana w każdym PR dotykającym testów.
- Zadania 2.x wymagają potwierdzenia w pomiarze 0.4 (A1, A2); jeśli się nie potwierdzą, wracam do właściciela
  z liczbami, nie dobieram rozwiązania z rozpędu.
