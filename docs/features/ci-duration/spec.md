# CI-DURATION: czas i koszt standardowego CI

Stan: projekt do akceptacji (nic nie wdrożone). Pomiary i przyczyny: `docs/reports/ci-duration-2026-11-30.md`. Plan:
`plan.md`.

## Cel i ograniczenia

- **Cel docelowy:** pełne standardowe CI (`checks` + `e2e`, zakres `full`) w medianie do 5 min ściany przy jednym
  przebiegu naraz. 10 min to etap pośredni, nie budżet docelowy.
- **Najwyższy priorytet:** całkowite zużycie runner-minut (dziś 88,6 min na pełny przebieg), potem czas ściany
  i ścieżka krytyczna. Nie rozkładamy rosnącej pracy na kolejne joby.
- **Bez zmian:** testy i ich zakres (żaden test nie jest usuwany ani osłabiany), izolacja testów, wymagane checki
  `checks` i `e2e`, rulesety, uprawnienia GitHuba, repozytorium zostaje w obecnym koncie (bez kolejki merge'a),
  runnery standardowe, brak nowych zależności (bez ParaTest).
- Żadna obecna wartość (czas przygotowania, układ jobów, organizacja testów) nie jest przyjęta za ograniczenie
  fundamentalne bez pomiaru. Stan wiedzy: raport, sekcja 3.

## Kolejność projektowa (decyzja właściciela)

Przed każdą optymalizacją ustalamy, czy operacja jest potrzebna, czy musi biec z obecną częstotliwością i czy można ją
bezpiecznie wyeliminować albo przenieść. Kolejność wyboru: (1) eliminacja zbędnej pracy, (2) uproszczenie istniejącego
rozwiązania, (3) optymalizacja istniejącego, (4) nowy mechanizm wyłącznie w ostateczności; architektury nie rozbudowuje
się, gdy problem usuwa prostsza decyzja projektowa. Zastosowanie do pracy z raportu:

| Praca | 1. Eliminacja albo przeniesienie | 2. Uproszczenie | 3. Optymalizacja | 4. Nowy mechanizm (tylko po pomiarze) |
|---|---|---|---|---|
| Demo-data (30 runner-min) | poza standardowym CI, tylko smoke (D1) | | | szablony baz odrzucone |
| Logowania E2E (ok. 450 s) | zamówienia i konta przez API tam, gdzie logowanie nie jest testowane (D5) | sesja z pamięci (D5) | | |
| Stałe oczekiwania E2E (130–200 s) | test limitu ciała żądania bez 60 s oczekiwania, jeśli limit da się ustawić w teście (D5) | | | |
| Nierówne shardy (840 s vs 282 s) | | wagi statyczne policzone raz z kilku przebiegów (D9, krok 1) | | automatyczne z historii (D9, krok 2) tylko gdy wagi się starzeją |
| Przygotowanie jobów (110/186 s) | `next build` raz na przebieg zamiast w każdym shardzie, o ile A3 się potwierdzi (D6) | | równoległy start usług, obrazy w GHCR (D6) | |
| k8s (923 s) | | `-SI`, brak `execvp` (D7) | podział plików, jeden kontener (D7) | atrapa w procesie (D7) tylko gdy pomiar wykaże |
| API integration (424 s szeregowo) | | | | procesy z `TEST_TOKEN` (D3) tylko gdy po etapie 1 ściana API przekracza budżet |
| E2E szeregowe | | | | workery i projekt `global` (D4) tylko gdy po D5, D6 i D9 ściana E2E przekracza budżet |
| `ci-after-e2e` (ok. 200 s) i audyty zależności w `apps` | **do zbadania w etapie 0 (Z1, Z2):** które kroki muszą biec przy każdym PR, a które przy wdrożeniu albo na żądanie; decyzja wraca do właściciela z czasami kroków | | | |

D3 i D4 są więc nowymi mechanizmami warunkowymi: wchodzą do realizacji dopiero po etapie 1 i tylko jeśli pomiar
pokaże, że tańsze kroki nie wystarczą do budżetu (cel 5 min).

## Stan wyjściowy i dolne granice (z pomiarów)

88,6 runner-min na pełny przebieg, 16–17 min ściany. Struktura pracy: api 2020 s, e2e 2998 s, apps 298 s, k8s
(warunkowo) 1127 s. Stały koszt przed pierwszym testem: ok. 110 s w jobie API, ok. 186 s w shardzie E2E, ok. 47 s
w `apps`. Dolne granice, które da się wykazać, a nie założyć: nie ma ich; wszystkie szacunki poniżej pochodzą
z kodu i logów, a każdy etap kończy się pomiarem na pełnym przebiegu `main` i dopiero on aktualizuje tę tabelę.

## Decyzje

D1. **Pełne testy generatora demo-data poza standardowym CI (wariant C właściciela).** Demo-data to funkcja pomocnicza:
tworzy dane demo na worf.pl (`generate`) i dane w skali do pomiarów (`seed-scale`); `make seed` i E2E go nie używają.
Zestawy `demo-data` i `demo-data-orders` (ok. 30 z 88,6 runner-min, dziś najdłuższy job: 23,5 min) uruchamiają się
wyłącznie (a) w `deploy.yml` przed wdrożeniem, gdzie job wdrożenia ich wymaga, więc błąd blokuje wdrożenie, i (b) na
żądanie (`workflow_dispatch` ręcznie albo z `deploy.yml`). Standardowe CI (PR, push) uruchamia tylko **smoke**: 3–4
istniejące testy oznaczone grupą `demo-data-smoke` (po jednym na rodzinę kroków: katalog, ceny, zamówienia, konta; wybór
po pomiarze czasu, cel ≤ 60 s), w jobie API obok `functional`. Żaden test nie jest usunięty. Mechanizm wyboru to
osobny workflow `demo-data.yml` (`workflow_dispatch` i `workflow_call` z `deploy.yml`; jobów nie nazywa `checks` ani
`e2e`, więc nie zastąpi wymaganych checków), a nie reguła ścieżek: **brak** nocnego CI, brak wykrywania zależności generatora, brak nowych reguł w `scope.sh`. Przebieg
Świadomie akceptowane ryzyko (decyzja właściciela):
regresja generatora spoza zasięgu smoke wychodzi dopiero przed wdrożeniem albo przed `generate` na serwerze, a nie w PR.
Odrzucone: szablony baz (dodatkowy mechanizm i zależności testów dla funkcji pomocniczej), nocne pełne CI, zakres z
domknięcia importów (utrzymywana lista zależności).

D2. **Weryfikacja generatora przed `generate` na serwerze.** `make -C infra/k8s generate` wymaga pozytywnej weryfikacji
pełnych zestawów demo-data dla **rewizji wdrożonej na serwerze** (tag obrazu CronJoba `demo-data`): skrypt
`.github/scripts/demo-data-verified.sh <sha>` zwraca 0 tylko, gdy w jakimkolwiek przebiegu Actions tej rewizji (wdrożenie
albo `demo-data.yml` na żądanie) oba joby pełnego demo-data zakończyły się sukcesem; w przeciwnym razie kod ≠ 0 i komunikat
podaje, jak uruchomić weryfikację (`gh workflow run demo-data.yml --ref <gałąź>`). Po zwykłym wdrożeniu jest zielone bez
dodatkowej pracy. Brak sieci albo błąd `gh` to odmowa, nie przepuszczenie. **Lokalny `make seed-scale` niczego nie
weryfikuje** (decyzja właściciela: generowanie lokalne na niezacommitowanym kodzie ma działać bez GitHuba). Skrypt ma testy
(rewizja zweryfikowana, niezweryfikowana, nieudana, brak danych, błąd `gh`).

D3. **(Warunkowo, etap 2) Jeden job API z kilkoma procesami PHPUnit zamiast osobnych jobów.** Każdy proces ma własne zasoby wskazane przez
`TEST_TOKEN` (format bez wiodącego `_`, bo `orphans()` w `ElasticsearchSearchIndexMaintenance` szuka po wzorcu
`<alias>_*` i alias `test_products` skasowałby indeksy `test_products_1`): baza `shop_test<token>` kopiowana z szablonu po
migracjach, alias ES `test_products<token>` (5 testów z twardym aliasem czyta parametr), vhost albo kolejka RabbitMQ
z tokenem (DSN w `config/packages/test_messaging/messenger.yaml`) i prefiks katalogu w buckecie Garage. Powód: `purge()`
w `FlysystemProductImageStorage` kasuje cały katalog `originals`, a `MessagingKernelTestCase` (30 plików, także
funkcjonalny `ExpireOverdueOrdersCommandTest`) opróżnia i liczy wspólną kolejkę `test/events`; unikalne klucze tego nie
chronią. Redis i Mailpit zostają wspólne (limitery testowe mają `InMemoryStorage`, Mailpit filtruje po odbiorcy).
Zasób, którego izolacji nie da się tanio rozdzielić, kwalifikuje klasę do grupy szeregowej. Zysk wynika z zapełnienia
bezczynnych rdzeni (PHPUnit używa ≤ 1 vCPU) i jednego przygotowania zamiast czterech. Odrzucone: ParaTest (decyzja
właściciela), testy API na runnerze E2E (zaburzają Playwrighta i Lighthouse). Zestawy demo-data nie biegną w tym jobie (D1), więc ich testy czasowe i zasoby nie są tu
problemem. Testy czasowe, które zostają (`DashboardTimingTest`, limity czasu bazy), trafiają do grupy szeregowej
uruchamianej po pozostałych; to mierzy etap 2.

D4. **(Warunkowo, etap 2) E2E: równoległość wewnątrz shardu zamiast kolejnych shardów, jeśli pomiar po D5, D6 i D9 to uzasadni.** Szeregowość nie jest
ograniczeniem technicznym (raport, sekcja 3). Zmiany: konta pracowników i klientów per worker zakładane lokalnie
w `globalSetup` (przez `partialImport` Keycloaka z ustalonymi sekretami TOTP; nie w realmach w `infra/keycloak/realms`,
bo trafiłyby do chartu i na worf.pl), wybór konta po `testInfo.parallelIndex`; projekt `global` dla specyfikacji
zmieniających globalny stan (metody dostawy; na początku też promocje, ceny i stany seedowanych produktów, a po
refaktorach na unikalne produkty zostaje para testów dostaw); osobna kategoria dla produktów tworzonych w testach.
Konfiguracja shardy × workery jest wynikiem pomiaru (E2), nie z góry. Odrzucone: zwiększanie liczby shardów jako jedyna
droga (każdy shard to ok. 186 s stałego kosztu).

D5. **E2E: tańsze logowanie i dane.** Sesja pracownika z pamięci podręcznej w `loginStaff`/`openPanelAs` (ciasteczko SSO wystarcza, panel sam przekierowuje do Keycloaka; `ssoSessionIdleTimeout` realmu backoffice to 900 s, a shard trwa dziś do 14 min, więc pamięć podręczna sesji odnawia się po wygaśnięciu; jeden test
nadal przechodzi pełne logowanie hasłem i TOTP; logowania klientów w `customer-login`, `registration`,
`cart-order-consistency` zostają przez UI); zamówienia „zapłacone”, „do zwrotu”, „wysłane” w specach, które nie
testują kasy, przez API albo seed. Szacunek: ok. −400 s Playwrighta.

D6. **Mniejszy stały koszt jobów.** Obraz produkcyjny sklepu budowany raz na przebieg (`next build` nie w każdym shardzie,
dziś wykonywany w trybie `production` przy starcie kontenera), usługi startują równolegle z pobraniem obrazów, Keycloak
`start --optimized` z zapieczonymi realmami, obraz Elasticsearcha z wtyczką w GHCR, `vendor` w obrazie API, `api init`
nie czeka na budowę sklepu. Najpierw pomiar: znaczniki czasu zdrowia każdego kontenera w kroku „Wait for the stack”
(dziś log nie pokazuje, która usługa jest ostatnia). Każdy punkt wchodzi, gdy pomiar potwierdza zysk.

D7. **k8s: najpierw pomiar i tanie kroki, atrapa w procesie tylko jeśli pomiar ją uzasadni.** Testy już biegną równolegle
po plikach (`check.sh`, `run_parallel.py`), a krok trwa tyle co najdłuższy plik (`test_generate_script.py`, 923 s); ten
plik sam używa puli wątków. Kolejność: (1) `vmstat` w jobie k8s (0.3), czy CPU jest wysycone startami Pythona; (2)
`python3 -SI` i brak `execvp` w atrapie restore (dziś `#!/usr/bin/env python3` i `os.execvp`, tania zmiana bez zmiany
semantyki); (3) podział najdłuższych plików na procesy po klasach w `run_parallel.py`; (4) `render.sh` i schema w
jednym kontenerze z `xargs -P`, niezależne kroki w tle, obrazy pobierane na starcie; (5) atrapa jako serwer w procesie
testu dopiero, gdy kroki 1–4 nie wystarczą, i z projektem wierności sygnałów: atrapa generate wysyła przerwania z
`atexit` do własnej grupy procesów i sama ignoruje sygnał (`test_generate_script.py:136-148`), więc zastępnik musi to
odtworzyć, a kanał powłoka–serwer nie może być klientem Pythona (zjadłby zysk). Asercje nie zmieniają się; zwinięcie INT
i TERM odrzucone. Szacunek 3–4 min nie jest zmierzony. Dowód równoważności: ta sama lista testów i asercji, uruchomienie
liczące wywołania przed i po.

D8. **Zakres kontroli nie jest dalej zawężany.** 80 z 200 PR-ów to sama dokumentacja i już kosztuje ok. 0,5 min;
dalsze zawężanie według ścieżek ryzykuje przepuszczenie błędu na styku aplikacji.

D9. **Podział na shardy i części z historii (krok 1: wagi statyczne policzone z kilku przebiegów; krok 2 tylko gdy się starzeją).** `scope` oblicza przydział plików E2E (i, gdy potrzeba, klas API)
z mediany czasów z ostatnich 5 pełnych przebiegów `main` (nie z jednego), algorytmem „najdłuższe najpierw”. Czasy
pochodzą z małego artefaktu `ci-timings` (JSON: plik/klasa → sekundy) dołączanego przez każdy job testowy. Gdy
artefaktów brakuje albo są niekompletne, CI używa statycznych wag z repozytorium (jak dziś) i to jest widoczne w
podsumowaniu. Nowy plik bez historii dostaje medianę. Wagi statyczne są aktualizowane skryptem; test sprawdza, że
nieaktualne wagi dają ostrzeżenie w raporcie, nie błąd.

D12. **Lighthouse i `check-isr-memory-cache` poza standardowym CI (decyzja właściciela).** Oba sprawdzenia biegły po testach
E2E na shardzie 4 (ok. 114 s i 75 s z 221 s kroku `ci-after-e2e`). Biegną teraz tylko przed wdrożeniem i na żądanie:
workflow `store-checks.yml` (`workflow_call` z `deploy.yml`, od którego zależy `deploy`, i `workflow_dispatch`), który stawia
stos z buildem produkcyjnym, sieje dane i woła `make store-checks`. Bez wykrywania zakresu zmian. K6 smoke, trasy robots
i sitemap, testy `init-env.sh` i audyty zależności zostają w standardowym CI. Przyjęte: regresja wyniku SEO albo cache ISR
wychodzi dopiero przed wdrożeniem albo przy ręcznym uruchomieniu.

D10. **Wykrywanie regresji: jeden skrypt, bez nowej usługi.**
- `.github/scripts/ci-budget.py` (testy: `test_ci_budget.sh`, jak pozostałe skrypty w tym katalogu) działa w **osobnym,
  niewymaganym jobie `ci-report`** z `needs: [checks, e2e]` i `if: always()`; job `checks` czeka tylko na `scope` i
  `checks-part`, więc nie widzi shardów E2E, które wyznaczają ścianę i ścieżkę krytyczną. Job raportu nie jest wymaganym
  checkiem, nie wpływa na `checks` i `e2e` (R8) i w trybie raportu nigdy nie kończy się błędem. Dane: czasy jobów bieżącego przebiegu i ostatnich 10 pełnych
  przebiegów `main` z GitHub Actions API (bez magazynu danych), czasy klas i plików z `ci-timings`.
- Mierzy trzy wielkości: czas ściany, ścieżkę krytyczną (które joby ją wyznaczają, z podziałem na przygotowanie i pracę)
  i sumę runner-sekund, dla jednego, dwóch i trzech równoległych przebiegów (model w rozdziale „Pojemność”).
- Szum: współczynnik szybkości runnera to mediana ilorazów czasów testów wspólnych z linią bazową; wartości tej samej
  pracy mierzone w jobie dzielone są przez ten współczynnik. Test historii (raport, sekcja 4) pokazuje, że reguła względna
  na jednym przebiegu daje 3–19% fałszywych alarmów, więc: (a) bezwzględny budżet porównywany z **medianą 10 ostatnich
  przebiegów `main`** wykrywa wzrost powolny, (b) w PR raport pokazuje, które testy i pliki dodały czas względem
  linii bazowej (atrybucja na poziomie klas i plików), (c) próg PR jest wysoki (k ≥ 1,5 po korekcie szybkości).
- **Tryb raportowania.** Na początku skrypt tylko pisze podsumowanie i adnotację `::warning::`; nic nie jest
  czerwone. Bramka blokująca (czerwony `checks`/`e2e`) wymaga potwierdzenia właściciela po spełnieniu kryteriów:
  co najmniej 30 pełnych przebiegów `main` i 30 PR w trybie raportu, 0 alarmów na przebiegach bez zmiany kodu
  testów i aplikacji (powtórzenia tego samego commita na wolnym i szybkim runnerze), PR zmniejszający czas nigdy
  nie jest blokowany, brak blokady pracy przy awarii API GitHuba (brak danych = raport bez bramki).
- Budżety są w jednym pliku konfiguracji (`.github/ci-budget.json`) i zmienia je tylko właściciel; agent nie podnosi
  budżetu, nie przenosi testów poza wymagane checki ani nie pomija bramki. Po tym, jak CI w PR przekroczy budżet,
  poprawka zmniejsza koszt (testy tańsze, dane raz), a nie budżet.
- Skille ASH 2.0: `testing` dostaje punkt „koszt testu w CI” (dane raz na przebieg, sesja z pamięci, dane przez API,
  bez stałych oczekiwań, każdy test mierzony w podsumowaniu), `perf` odsyła do niego przy zmianie testów, `debugging`
  opisuje czytanie podsumowania. Główny `CLAUDE.md` („CI”) dostaje jedno zdanie o budżecie.

## Pojemność: jeden, dwa, trzy równoległe przebiegi

Limit 20 jednoczesnych jobów na konto ([limity](https://docs.github.com/en/actions/reference/limits)) dzieli się
między przebiegi. Model: czas ściany przebiegu = max(ścieżka krytyczna, suma runner-sekund / przydzielone sloty).

| Układ docelowy (etap 3, nie zmierzony) | Jobów | Runner-min | Ściana: 1 przebieg | 2 przebiegi | 3 przebiegi |
|---|---|---|---|---|---|
| scope, apps, api (1 job), E2E 4 shardy, `checks`, `e2e` (+ k8s warunkowo) | 9 (+1) | ok. 40–46 (szacunek z rachunku poniżej) | 5–6 min tylko jeśli stały koszt jobów ≤ ok. 90 s | jw. | ok. 8–9 min |

Rachunek z liczb tej specyfikacji (nie pomiar): E2E 4 × 186 s + (1950 − 400) s / 1,6 ≈ 1700 s; API ok. 650 s pracy (integration, functional, smoke) plus ok. 110 s przygotowania; apps ok. 300 s: razem ok. 46 min przed zyskiem z D6. R2 (≤ 44 min) i 5 min zależą więc
od stałego kosztu jobów (D6) i od `ci-after-e2e` (160–200 s po Playwrighcie w ostatnim shardzie: lokalna sekwencja
`make/*.mk`, w tym Lighthouse, którego nie uruchamia się obok workerów), dlatego **D6 i A3 przechodzą do etapu 1**, a 5. shard
E2E nie wchodzi, dopóki pomiar nie pokaże, że runner-minuty spadają. Waga ostatniego shardu w D9 zawiera czas
`ci-after-e2e`. Jeżeli pomiar po etapie 2 pokaże, że 5 min nie jest osiągalne bez zwiększenia liczby jobów albo zasobów,
raportuję to właścicielowi z liczbami zamiast zmieniać cel po cichu.

Zmniejszenie liczby jobów (np. E2E 4 shardy) obniża czas przy trzech przebiegach kosztem czasu przy jednym; wybór
w etapie 3 z pomiaru. Obecny układ ma 13 jobów (do 14 z k8s).

## Wymagania i sprawdzenie

| # | Wymaganie | Sprawdzenie |
|---|---|---|
| R1 | Pełne CI: mediana ≤ 10 min ściany po etapie 2, ≤ 5 min po etapie 3 (gdy pomiar to wykaże) | mediana 10 pełnych przebiegów `main` z API, raport etapu |
| R2 | Runner-minuty pełnego przebiegu ≤ 50% linii bazowej (≤ 44 min) po etapie 3 | suma czasów jobów, ta sama metoda co linia bazowa |
| R9 | Pełne demo-data blokuje wdrożenie: job wdrożenia wymaga ich zielonego wyniku; standardowe CI uruchamia tylko smoke (≤ 60 s) | test `test_deploy_workflow.py` (`needs`) z próbą psującą, czas smoke w podsumowaniu |
| R10 | `generate` odmawia bez weryfikacji wdrożonej rewizji; `seed-scale` jej nie wymaga | testy `demo-data-verified.sh`, próba na rewizji niezweryfikowanej |
| R3 | Liczba i identyfikatory testów bez zmian | porównanie `phpunit --list-tests`, `playwright test --list` i testów k8s przed i po etapie; zero usuniętych, zero osłabionych asercji |
| R4 | Izolacja: testy przechodzą w dowolnej kolejności i w obu trybach (seria, równolegle) | 3 przebiegi z losową kolejnością plików; zero flaky w 30 przebiegach |
| R5 | Bramka budżetu nie blokuje przy zmiennej wydajności GitHuba | kryteria z D10 przed włączeniem blokowania |
| R6 | Każdy etap kończy się pomiarem na pełnym przebiegu `main` i aktualizacją liczb w tym dokumencie i raporcie | opis PR etapu |
| R7 | Brak nowej zależności, brak zmian w uprawnieniach GitHuba i rulesetach | przegląd diffu |
| R8 | Żadna zmiana nie pogarsza `checks` i `e2e` jako wymaganych checków (zawsze zgłaszają wynik, także przy zakresie dokumentacji) | nowy test workflowu (obecne testy w `infra/k8s/tests` nie dotyczą `checks-part`, `e2e-shard` ani raportowania `checks`/`e2e`) z próbą psującą: job raportu padający przy zakresie dokumentacji nie zmienia wyniku wymaganych checków |

## Założenia do zweryfikowania (kolejność pomiarów w planie)

- A0: eksperymenty (0.4) wymagają `workflow_dispatch` w `ci.yml` na `main` (dziś go nie ma; osobny mały PR, bez wpływu na
  wymagane checki) i omijają `cancel-in-progress` (powtórzenia jako przebiegi `workflow_dispatch` o różnych kluczach).
- A1: runner API jest w połowie bezczynny (mierzyć `vmstat`/`docker stats` w jobie testowym). Bez tego D3 jest hipotezą.
- A2: 2 workery na 4 vCPU z pełnym stosem dają ok. 1,6× (nie zmierzone) i nie psują testów czasowych ani Lighthouse.
- A3: `next build` w każdym shardzie to znaczna część ok. 100 s `make up`.
- A4: dobór testów smoke (cel ≤ 60 s) i potwierdzenie, że `ci.yml` wywołany z `deploy.yml` przez `workflow_call` działa z
  uprawnieniami i grupą współbieżności wywołującego; jeśli nie, część demo-data przenosi się do osobnego pliku
  workflowu z tym samym zestawem kroków przygotowania. Przyczyna wzrostu 9 → 18,5 s (E1) nie blokuje niczego w
  standardowym CI; eksperyment E1 jest opcjonalny i biegnie przebiegiem `demo-data.yml`.
- A5: atrapa k8s jako proces w teście jest równoważna wobec sygnałów i grup procesów (testy sygnałów zabijają grupy
  procesów; atrapa nie może być zabijana razem ze skryptem). Sprawdza ją uruchomienie liczące wywołania i ten sam
  zestaw wyników testów przed i po.
- A6 (zweryfikowane 2026-11-30, PR #1015, przebieg 46393506735): obecny blok `permissions` (`actions` = none) wystarcza, żeby
  job `ci-report` w repozytorium publicznym odczytał joby tego przebiegu i ostatnich przebiegów `main`. Zmiana uprawnień
  nie jest potrzebna.
- Równoległość E2E na jednym runnerze: wysycenie CPU zmieni zachowanie testów czasowych; zabezpieczenie: pomiar (E2),
  `--workers=2`, nie 3.
- Szablonowa baza danych: `CREATE DATABASE … TEMPLATE` wymaga uprawnienia `CREATEDB` roli `shop` w CI albo wykonania
  w kontenerze Postgresa jako superużytkownik; konfiguracja tylko środowiska testowego.
- Nowy wspólny kod testów (atrapa k8s, dane demo-data) jest sam testowany, w tym ścieżką błędu i próbą obejścia
  (brak szablonu, uszkodzony szablon, dwa procesy na jednej bazie, `TEST_TOKEN` pusty).

## Praca równoległa z epikami PERF

Zmiany dotykają `ci.yml`, `e2e/`, `apps/api/tests/Integration/DemoData`, `apps/api/config/packages/doctrine.yaml`,
`infra/k8s/tests` i skryptów w `.github/scripts`. Epiki PERF zmieniają kod aplikacji, chart i `load/`; nakładanie się
jest w testach (nowe testy i migracje PERF trafiają do tych samych części). Zasady: małe PR-y mergowane po kolei do
`main`, każdy etap rebasowany; sesje PERF nie czekają na ten program; nowy test PERF automatycznie trafia do podziału
z D9 (wagi z historii), a w trybie raportu dostaje atrybucję czasu. Pomiary PERF na hoście i worf.pl nie zależą od
CI; pomiary CI (eksperymenty E1–E3) biegną na runnerach GitHuba i nie zajmują hosta.
