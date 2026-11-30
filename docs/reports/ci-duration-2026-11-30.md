# Czas CI: pomiary (2026-11-30)

Rewizja: `main` na `ca64acce`. Rekomendacje i projekt: `docs/features/ci-duration/spec.md`.

Źródła: GitHub Actions API (1486 udanych przebiegów `ci.yml` od 2026-10-28, czasy jobów i kroków), logi przebiegów
46367707566 i 46255948552, 46377510926 (linia bazowa runner-minut) oraz zapisane przez agentów analizy kodu testów.
Runnery `ubuntu-24.04`, repozytorium publiczne (4 vCPU, minuty bez opłat, limit 20 jednoczesnych jobów planu Free;
[limity](https://docs.github.com/en/actions/reference/limits)). „Hipoteza” oznacza przyczynę niepotwierdzoną zmianą
jednego czynnika. Szacunki oznaczone „nie zmierzone” nie są wynikami.

## 1. Historia

| Okres | Mediana czasu pełnego CI | Mediana runner-minut na przebieg | Jobów |
|---|---|---|---|
| 28–31.10 | 7,0 min | 12,7 | 2 |
| 1–7.11 | 7,9 min | 14,4 | 3 |
| 8–14.11 | 10,1 min | 19,2 | 3 |
| 15–21.11 | 13,2 min | 50,9 | 10 |
| 22–30.11 | 16,1 min | 88,2 | 13 |

Pełne CI ostatniego tygodnia: mediana 17,2 min (p90 23,7) na `main`, 15,9 min (p90 22,6) w PR. Linia bazowa
runner-minut (przebieg 46377510926): api 2020 s, e2e 2998 s, apps 298 s, razem 5316 s = 88,6 min (bez części k8s,
która biegnie tylko przy zmianach w `infra/k8s`, workflowach i compose; jej job trwał 1127 s). Dotychczasowe
optymalizacje zrównoleglały tę samą pracę; praca rosła dalej.

## 2. Gdzie jest czas (przebieg 46367707566, 29,6 min)

| Job | Czas | Przygotowanie przed pracą | Praca |
|---|---|---|---|
| api demo data | 23,5 min | ok. 95 s | 1284 s (158 testów); `VerifyStepTest` 1017 s, 55 testów |
| k8s | 18,7 min | ok. 8 s | 923 s testów skryptów |
| e2e shard 2 | 18 min | ok. 175 s | 840 s Playwrighta |
| e2e shard 1/3/4 | 10–11 min | ok. 175 s | 280–455 s; shard 4 + `ci-after-e2e` 160–200 s |
| api demo data orders | 6,7 min | ok. 95 s | 299 s |
| apps | 4,7–6,3 min | ok. 47 s | ok. 230 s (Vitest panelu 227 s, sklepu 145 s) |
| api integration | 8,8 min | ok. 95 s | 424 s (1849 testów, szeregowo) |
| api functional | 3,9 min | ok. 95 s | 126 s |

Przygotowanie części API (ok. 110 s): checkout i obraz 15–30 s, `composer install` 12–21 s, czekanie na usługi
44–75 s, `make test` ok. 13 s. Obraz aplikacji był budowany w ok. 3% przebiegów (cache GHCR działa).

## 3. Przyczyny

**Demo-data: 9 → 18,5 s na test (pewność ok. 75%).** Dwa efekty pomnożone, nie jeden skok:
- Realny wzrost ok. +20% w `0139627c` (PRODUCT-DATA, 26.11). Generator zapisuje szersze wiersze (marka, opis,
  parametry, SKU, EAN) i utrzymuje dodatkowy unikalny indeks SKU. Wszystkie klasy generujące dane wzrosły w tym
  samym przebiegu: Pricing 5,3 → 6,5 s, OrderVerify 10,4 → 12,9 s, Verify 9,0 → 10,9 s. Commit mierzył na profilu
  `medium` +14%. `VerifyStepTest` miał też 26 testów, a po tym commicie 55.
- Szybkość runnerów zmienia się dwumodalnie: na niezmienionym kodzie ten sam test trwa ok. 9 albo ok. 14,5 s
  (współczynnik 1,65). Wolny tryb wystąpił w 4 z 6 próbek z 29–30.11. 9,0 × 1,2 × 1,65 ≈ 17,8 s.
- Niewiadoma: udział szybkości runnera w wolnych przebiegach. Rozstrzyga powtórzenie tego samego commita
  i wycofanie samego indeksu SKU (eksperyment z jednym czynnikiem, plan, E1).
- Osobno test `PricingStepsTest::testThePromotionsAre…` trwa 56 s, bo pomija `analyze()` (pętla zagnieżdżona
  opisana w komentarzu `RunsDemoDataSteps`).

**k8s.** Job miał 5,4 min 15.11. Krok testów skryptów: 213 s → 923 s. Nowe i rosnące pliki: `test_generate_script.py`
(#788, 923 s), `test_restore_script.py` (763 s), `test_load_script.py` (135 s), `test_reindex_script.py` (98 s). Każde
wywołanie `kubectl`/`curl` w atrapie `docker` to nowy proces Pythona (ok. 25 tys. startów w generate, ok. 8–10 tys.
w restore; liczone z kodu, nie zmierzone, bo uruchomienie liczące zablokował klasyfikator uprawnień). `sleep` jest
atrapą, więc czasy nie wynikają z oczekiwania. Poza testami: `render.sh` 74 starty kontenerów (97 s), schema ok.
95 kontenerów (25 s), promtool 50 s.

**E2E.** 510 testów, 1912–1972 s, `workers: 1`.
- Wagi shardów (105:129:126:124) liczą testy, nie czas: shard 2 ma 840 s, shard 4 282 s.
- Logowania pracowników ok. 450 s (23%), w tym ok. 220 s czekania na kolejne okno TOTP (konta mają jednorazowe kody).
- Stałe oczekiwania 130–200 s (test limitu ciała żądania czeka 60 s z założenia). Zamówienia przez UI kasy w specach,
  które jej nie testują: ok. 80 s.
- Przygotowanie shardu ok. 186 s: obrazy 30–60 s, `make up` 72–124 s (sklep w trybie `production` wykonuje `next build`
  w każdym shardzie, hipoteza), seed 17–28 s, migracje 126 ms.
- Szeregowość wynika ze sposobu pisania testów, nie z ograniczenia technicznego. Współdzielone są: 4 konta
  pracowników z TOTP, 2 konta klientów z koszykiem na serwerze, 4 seedowane produkty, lista aktywnych metod dostawy.
  Limity nadużyć są w dev podniesione, Mailpit filtrowany po odbiorcy. Ok. 1640 s można uruchamiać równolegle,
  272 s (14%) wymaga projektu „global”; po refaktorach na unikalne produkty zostaje ok. 71 s (4%).
- Nie zmierzone: zapas CPU runnera (brak `vmstat`/`docker stats` w logach); wzrost przepustowości przy 2 workerach
  (założone 1,6×).

**API.** `integration` ma 424 s szeregowo (≤ 1 vCPU na proces PHPUnit): runner jest prawdopodobnie w połowie
bezczynny (nie zmierzone). Zasoby testowe: baza `shop_test`, alias ES `test_products`, vhost RabbitMQ `test`, bucket
Garage `product-images-test`; baza i alias są stałe w konfiguracji (`doctrine.yaml:62-65`, `services.yaml:433`).

**Kolejka i zakres.** Joby czekały do 5,7 min, gdy obok biegły dwa inne przebiegi i wdrożenie; w ostatnim tygodniu
8 z 95 pełnych przebiegów czekało ponad 1 min, 5 ponad 3 min. Ze 200 PR-ów zmergowanych od 16.11: 80 tylko
dokumentacja (CI ok. 0,5 min), 41 tylko narzędzia, 12 tylko `infra/k8s`, 8 jedna aplikacja frontowa.

## 4. Szum pomiaru i test detektora na historii

Względne MAD czasu tego samego joba w jednym dniu: 3–10%; p90/p50: 1,15–1,58.

Reguła „czas przebiegu > k × mediana 10 poprzednich pełnych przebiegów `main`” oznaczyłaby (247 przebiegów, stare
przebiegi mają prawdziwy wzrost, więc to górne oszacowanie fałszywych alarmów):

| k | czas ściany | runner-sekundy |
|---|---|---|
| 1,25 | 19% | 10% |
| 1,4 | 9% | 4% |
| 1,5 | 7% | 3% |
| 1,7 | 3% | 2% |

Wniosek: reguła względna na pojedynczym przebiegu nie nadaje się do bramki blokującej, a wzrost powolny (kilka
procent dziennie) nigdy nie przekroczy progu względem poprzednich przebiegów. Dlatego projekt używa budżetu
bezwzględnego na mediany oraz atrybucji na poziomie testów.
