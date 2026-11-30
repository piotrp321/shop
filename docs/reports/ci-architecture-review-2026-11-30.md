# Przegląd architektury CI/CD i strategii gałęzi (2026-11-30)

Stan: **rekomendacja do akceptacji właściciela, nic nie wdrożone.** Rewizja `main`: `5999f523`. Dane: GitHub Actions
API, przebiegi `ci.yml` z 16–30.11.2026 (799 przebiegów). Realizacja planu CI-DURATION jest wstrzymana; zmergowane
optymalizacje zostają. Kierunek (gałąź `develop` i trzy poziomy CI/CD) wskazał właściciel; ten dokument go
uszczegóławia.

## 1. Rekomendacja

| Poziom | Gdzie | Kiedy biegnie | Co sprawdza | Czas |
|---|---|---|---|---|
| 0. Lokalnie | gałęzie robocze i `epic/*` | sesja, przed PR | `make check`, testy zmienianych aplikacji, weryfikacja ASH 2.0 | bez GitHub Actions |
| 1. `quick` | PR gotowy do merge'a do `develop` | otwarcie albo `gh pr ready`, push do gotowego PR | analiza statyczna, lint, testy jednostkowe, kontrakt, audyty | 4,7 min zmierzone |
| 2. `checks` + `e2e` | kandydat do `main` (`promote/*`) | promocja na polecenie właściciela | wszystko z poziomu 1 oraz testy API, E2E i kontrole na stosie | 14–19 min |
| 3. Wdrożenie | `deploy.yml` z `main` | polecenie wdrożenia | obrazy, smoke chartu, k8s, pełne demo-data, Lighthouse, ISR | bez zmian |

Zasady, które trzymają całość prostą:

1. **Kandydat do `main` to zamrożony commit `develop`**, wskazany gałęzią `promote/<data>`. Nikt do niej nie
   commituje. `develop` przyjmuje w tym czasie kolejne epiki i nic nie unieważnia trwającej weryfikacji.
2. **Poprawka regresji zawsze trafia do `develop`**, a po niej powstaje nowy kandydat. Nie ma poprawek „na
   kandydacie”, więc nie ma czego synchronizować.
3. **Epik wchodzi do `develop` squashem** (jeden commit na epik), **kandydat wchodzi do `main` merge commitem**.
   Historia epików zostaje na `main`, a winnego regresji szuka się wśród kilku commitów.
4. **Żadnego CI po merge'u do `develop`.** Na `main` pełne CI po merge'u biegnie tylko wtedy, gdy zmergowane drzewo
   różni się od drzewa sprawdzonego kandydata (czyli po hotfixie).
5. **Wymagane checki istnieją tylko tam, gdzie testy naprawdę biegną**: `quick` dla `develop`, `checks` i `e2e` dla
   `main`, żadne dla `epic/*`.

Zastrzeżenie, które właściciel powinien znać: `develop` nie ma testów integracyjnych, funkcjonalnych ani E2E, więc
błąd zachowania API albo interfejsu wychodzi dopiero przy promocji, we wsadzie epików. Dane (sekcja 2) mówią, że to
rzadkie; koszt ogranicza częsta promocja (sekcja 6).

## 2. Co pokazuje historia CI (16–30.11, 15 dni)

| Wielkość | Wartość |
|---|---|
| PR-y | 224 (średnio 15 dziennie, maksimum 36); 183 do `main`, 39 do `epic/*` |
| PR-y z pełnym CI (zmiana kodu) | 91 (41%); reszta to dokumentacja i narzędzia, ok. 0,5 min |
| Pełne przebiegi razem | 463 (ok. 31 dziennie): 285 w PR-ach, 139 po pushu na `main`, 39 po pushu na `epic/*` |
| Pełne przebiegi na PR z kodem do `main` | 3,5 (266 przebiegów, 75 PR-ów) |
| Pełne przebiegi `main` na drzewie już zielonym w PR | **101 ze 138 (73%)**: ostatni zielony przebieg PR wystartował po poprzednim commicie `main` |
| Czerwone pełne przebiegi | PR: 23 z 246 zakończonych (9%); `main`: 15 ze 139 (11%) |
| Czerwone `main` na drzewie identycznym z zielonym PR | 11 z 15: z definicji nie regresja kodu (flaky, audyt zależności, awaria runnera) |
| Czerwone `main` po merge'u na nieaktualnej bazie | 4 (górna granica rzeczywistych regresji integracyjnych w 15 dni) |
| Czerwone przebiegi z udziałem E2E | 11 z 463 (2,4%), w większości jeden shard |
| Najczęstsza przyczyna czerwieni | `checks part apps` (14 przebiegów), potem `k8s` (9) |
| Koszt pełnego przebiegu dziś | ok. 73–77 runner-min, 14,5–19 min zegara; E2E to ok. 57% runner-minut |
| Rozliczane minuty | **0**: repozytorium jest publiczne (`/actions/runs/<id>/timing` zwraca `total_ms: 0`) |

Obserwacje:

- E2E zajmuje ponad połowę kosztu, a sygnał dało w 2,4% przebiegów. Błędy iteracji wychodzą w tanich jobach.
- Trzy czwarte przebiegów na `main` powtarza sprawdzone drzewo. To czysta praca do usunięcia.
- Czerwony `main` to dziś głównie niestabilność, nie konflikty integracyjne. `retries` Playwrighta to 0 i nie ma
  procedury flaky.
- Ograniczeniem nie są pieniądze, tylko czas informacji zwrotnej i limit 20 jednoczesnych jobów konta (pełny
  przebieg zajmuje 9–10 jobów, więc trzeci równoległy czeka).

## 3. Research: co robią inni

| Wzorzec | Kto i jak | Źródło |
|---|---|---|
| Trunk-based | DORA: najwyżej 3 aktywne gałęzie, merge do trunk co najmniej raz dziennie, „don't have integration phases”; testy przed commitem | https://dora.dev/capabilities/trunk-based-development/ |
| Szybki pre-submit, pełny post-submit | Google: w presubmit „only fast, reliable ones”; zmiana po presubmit przechodzi resztę w ponad 95%; post-submit dzieli wsad i szuka winnego; podstawowe narzędzie to rollback | https://abseil.io/resources/swe-book/html/ch23.html |
| Kolejka z ograniczonym zestawem testów | Chromium CQ: „limited & curated set of tests”, ponowienie i przebieg bez łatki dla odróżnienia flaky; gardener wycofuje podejrzane zmiany | https://chromium.googlesource.com/chromium/src/+/main/docs/infra/cq.md , https://chromium.googlesource.com/chromium/src/+/main/docs/gardener.md |
| Presubmit, postsubmit, periodic i wsady | Kubernetes Prow i Tide: test na aktualnej bazie przed merge'em, wsady PR-ów, przy błędzie wsadu merge pojedynczych | https://docs.prow.k8s.io/docs/jobs/ , https://docs.prow.k8s.io/docs/components/core/tide/ |
| Wsady przy bardzo wolnym CI | Rust: CI ok. 3 h, rollupy PR-ów niskiego ryzyka; po błędzie „find the offending PR and throw it out” | https://forge.rust-lang.org/release/rollups.html |
| Revert to green | LLVM: „We strongly encourage 'revert to green' as opposed to 'fixing forward'” | https://llvm.org/docs/DeveloperPolicy.html |
| Kolejka merge'a | GitHub: tylko repozytoria organizacji (publiczne) albo Enterprise Cloud; **niedostępna na koncie osobistym** | https://github.blog/changelog/2023-07-12-pull-request-merge-queue-is-now-generally-available/ |
| Kolejka u dużych | Shopify: wsady po 8, tolerancja 3 błędów przed usunięciem PR (flaky), ok. 400 commitów dziennie | https://shopify.engineering/successfully-merging-work-1000-developers |
| Gałąź `develop` (git-flow) | Autor git-flow (2020): przy ciągłym dostarczaniu „adopt a much simpler workflow” | https://nvie.com/posts/a-successful-git-branching-model/ |
| Gałęzie integracyjne, które działają | git (`seen` → `next` → `master`, tematy awansują pojedynczo), nixpkgs (`staging` → `staging-next` → `master`, bo przebudowy tysięcy paczek), linux-next | https://git-scm.com/docs/gitworkflows , https://github.com/NixOS/nixpkgs/blob/master/CONTRIBUTING.md |
| Promocja długiej gałęzi na GitHubie | squash i rebase rozjeżdżają historię gałęzi; zostaje merge commit | https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/configuring-pull-request-merges/about-merge-methods-on-github |
| Wybór testów | job pominięty warunkiem `if` liczy się jako sukces wymaganego checku, filtr `paths` workflowu zostawia check w „Pending”; Playwright `--only-changed` to heurystyka, „always run the full test suite after” | https://docs.github.com/en/pull-requests/collaborating-with-pull-requests/collaborating-on-repositories-with-code-quality-features/troubleshooting-required-status-checks , https://playwright.dev/docs/ci |
| Flaky | Kubernetes: bez automatycznych ponowień, zgłoszenie `kind/flake` i kwarantanna; Playwright: „flaky” = pada, a po ponowieniu przechodzi, jest `--fail-on-flaky-tests` | https://github.com/kubernetes/community/blob/master/contributors/devel/sig-testing/flaky-tests.md , https://playwright.dev/docs/test-retries |

Wniosek z researchu: gałąź integracyjna utrzymuje się tam, gdzie sprawdzenie pojedynczej zmiany jest niewykonalne
(godziny CI, masowe przebudowy, tysiące drzew). Nikt z przejrzanych nie używa jej, żeby ominąć 15-minutowe CI.
Przy takim CI normą jest trunk i poziomy testów. Nie zweryfikowano ze źródła pierwotnego: liczb Google o flaky,
szczegółów Uber SubmitQueue, warunków darmowych planów Mergify i Aviator.

## 4. Macierz testów i kontroli

Czasy z pełnego przebiegu `main` 46446107183 (po #1018). „Koszt” to czas kroku albo jobu na runnerze.

| Kontrola | Koszt | Przeznaczenie | 0. Lokalnie | 1. `quick` (→ `develop`) | 2. Kandydat (→ `main`) | 3. Wdrożenie |
|---|---|---|---|---|---|---|
| `make check-code`: PHPStan, Deptrac, PHP CS Fixer, ESLint, tsc sklepu i panelu, digesty obrazów bazowych | w tle, do 131 s | błędy typów, granice modułów, styl | tak | **tak** | tak | |
| Audyty zależności (`composer audit`, `npm audit`) | w `check-code` | znane podatności | tak | **tak** | tak | |
| Testy jednostkowe API | 57 s | logika domeny i aplikacji | tak | **tak** | tak | |
| Vitest sklepu i panelu | w tle, do 131 s | logika i komponenty frontów | tak | **tak** | tak | |
| Świeżość kontraktu (OpenAPI i klienci TS) | 11 s | zgodność API i frontów | tak | **tak** | tak | |
| Testy VCL (`varnish-test`) | 30 s | reguły cache Varnisha | przy zmianie | **tak** | tak | |
| Testy skryptów CI i skilli | w tle | narzędzia repozytorium | przy zmianie | **tak** | tak | |
| Kontrola typów testów E2E (`tsc`) | 16–23 s | testy E2E się kompilują | przy zmianie | **tak** (nowe w tym jobie) | tak | |
| API functional i demo-data smoke | 231 s (job) | endpointy na usługach stosu | zmieniany obszar | nie | **tak** | |
| API integration | 471 s (job) | baza, kolejki, wyszukiwarka, magazyn plików | zmieniany obszar | nie | **tak** | |
| E2E Playwright, 4 shardy | 605–811 s na shard | całe ścieżki użytkownika na pełnym stosie | zmieniany obszar | nie | **tak** | |
| `ci-after-e2e`: trasy dynamiczne sklepu, `init-env`, k6 smoke, ciasteczka i logika `load`, konfiguracja Postgresa | 158 s | kontrole na działającym stosie | przy zmianie | nie | **tak** | |
| `make -C infra/k8s check` (chart, skrypty serwera, testy workflowów i sekretów) | 723 s | wdrożenie i bezpieczeństwo workflowów | przy zmianie | nie | **tak**, gdy kandydat zmienia `infra/k8s`, workflowy albo compose (jak dziś) | **tak, zawsze** |
| Budowa i publikacja obrazów | | artefakty wdrożenia | | | | **tak** |
| Smoke chartu na k3d | ok. 20 min | stos wstaje z obrazów produkcyjnych | | | | **tak** |
| Pełne demo-data i demo-data-orders | do 45 min | generator danych demo | na żądanie | | | **tak** |
| Lighthouse i pamięć ISR (`store-checks`) | 5,5 min | SEO i cache buildu produkcyjnego | na żądanie | | | **tak** |

Uwagi:

- Poziom 1 to dokładnie dzisiejszy job `apps` plus kontrola typów E2E. Zmierzony czas jobu: 282 s, na wolnym
  runnerze 450 s. Limit 5 min jest więc spełniony w typowym przebiegu, ale nie w każdym; jeśli mediana po migracji
  przekroczy 5 min, job dzieli się na dwa równoległe (analiza statyczna, testy). Tego nie robię z góry.
- Poziom 2 powtarza poziom 1, bo sprawdza wynik połączenia z `main` (po hotfixie różny od `develop`) i kosztuje
  niecałe 5 min z ok. 75 runner-min.
- Zmiana wyłącznie dokumentacji albo narzędzi działa jak dziś (`scope.sh`): job naprawdę nie ma czego sprawdzać
  i kończy się w kilkanaście sekund.
- `k8s check` jest poza poziomem 1, bo trwa 12 min. Sesja zmieniająca `infra/k8s` albo workflowy uruchamia go lokalnie
  (już dziś wymóg ASH); bramką są poziomy 2 i 3.
- Ręcznie: `gh workflow run ci.yml --ref <gałąź>` uruchamia pełne CI na dowolnej gałęzi (istnieje), `demo-data.yml`
  i `store-checks.yml` tak samo.
- Żaden test nie jest usuwany. Każdy biegnie przed wejściem zmiany do `main`.

## 5. Gałęzie, wymagane checki i ustawienia GitHuba

| Gałąź | Skąd przyjmuje | Metoda merge'a | Wymagane checki | CI po merge'u |
|---|---|---|---|---|
| robocze, `epic/*` | commity i PR-y zadań | dowolna | brak | brak |
| `develop` | PR epiku albo samodzielnej zmiany; PR synchronizacji z `main` | squash; merge commit tylko dla synchronizacji | `quick` | brak |
| `promote/<data>` | nic (wskaźnik na commit `develop`) | | | |
| `main` (domyślna, źródło wdrożeń) | PR z `promote/*`; PR hotfixu | merge commit; squash tylko dla hotfixu | `checks`, `e2e` | tylko gdy drzewo różni się od sprawdzonego |

**Bez fikcyjnych zielonych checków.** Workflow uruchamia się tylko dla PR-ów do `develop` i `main`. PR-y do `epic/*`
nie mają żadnego przebiegu i żadnego wymaganego checku. Dla draftu PR do `develop` check `quick` nie może pojawić się
jako zielony: implementacja ma to zapewnić (nazwa checku powstaje tylko wtedy, gdy testy biegną), a test workflowu
sprawdza próbę obejścia. Najprościej sesja otwiera PR do `develop` dopiero po zakończeniu pracy.

**Zmiany ustawień GitHuba (wykonuje właściciel; ja ich nie wykonuję).** Pliki `tools/rulesets/*.json` i ich test
zmienia PR, zastosowanie na GitHubie należy do właściciela (procedura: `docs/features/agent-security/spec.md`, R8):

1. Utworzyć gałąź `develop` z aktualnego `main`.
2. Nowy ruleset `develop` (cel `refs/heads/develop`): zakaz usunięcia i zakaz force-push.
3. Nowy ruleset `develop-merge`: wymagany PR, 0 zatwierdzeń, metody `squash` i `merge`, wymagany check `quick`,
   bez wymogu aktualności gałęzi, bez aktorów bypass.
4. Ruleset `epic-merge`: usunąć regułę `required_status_checks` (`checks`, `e2e`). Reguła PR i ruleset `epic`
   bez zmian.
5. Ruleset `main-merge`: metody `merge` i `squash` (usunąć `rebase`). Wymagane `checks` i `e2e` bez zmian. Aktor
   bypass `merge-override` bez zmian.
6. Gałąź domyślna zostaje `main`. Uprawnienia, sekrety, środowiska `production` i `merge-override` bez zmian.

Skutki pozostawienia `main` jako domyślnej: `gh pr create` wymaga `--base develop` (zasada w `CLAUDE.md`); słowa
`Closes #N` zamykają zgłoszenie dopiero przy promocji, co jest właściwym momentem; `deploy.yml` i `merge-override`
działają bez zmian. Dependabot dostaje `target-branch: develop` w pliku konfiguracji. Promocji nie merguje się
z `--delete-branch` na `develop`; gałąź `promote/*` usuwa się po merge'u.

## 6. Promocja, regresje, synchronizacja, hotfixy

**Promocja** (na polecenie właściciela, zalecana co najmniej raz dziennie przy aktywnej pracy, bo mały wsad to tania
diagnoza). Wykonuje ją zwykła sesja Claude Code uruchomiona do tego zadania („sesja integracyjna”), bez nowego
narzędzia:

1. `git push origin origin/develop:refs/heads/promote/<data>` i PR `promote/<data>` → `main`.
2. Pełne CI (poziom 2) na PR. `develop` w tym czasie przyjmuje kolejne epiki; kandydat się nie zmienia.
3. Zielone: powiadomienie „gotowe do merge'a”, właściciel wydaje polecenie, merge commit, usunięcie `promote/*`.
4. Na `main` przebieg po merge'u porównuje drzewo commita z drzewem sprawdzonego kandydata. Identyczne: koniec,
   bez testów. Różne albo błąd ustalenia: pełne CI.

**Czerwony kandydat:**

| Krok | Reguła |
|---|---|
| Flaky czy regresja | jedno `gh run rerun --failed`. Przechodzi: flaky, zgłoszenie z etykietą `flaky` i nazwą testu, test nie jest osłabiany. Pada drugi raz: regresja |
| Który epik | `git log --first-parent main..promote/<data>` daje listę epików (jeden commit na epik). Padający test zwykle wskazuje obszar i epik |
| Kiedy `git bisect` | gdy test nie wskazuje epiku: bisect po commitach pierwszego rodzica, padający test uruchamiany lokalnie; przy kilku epikach to 2–3 kroki |
| Poprawić czy wycofać | przyczyna oczywista i mała: poprawka przez PR do `develop`. W pozostałych przypadkach revert commita epiku na `develop` (PR, `quick`) i naprawa w gałęzi epiku |
| Kto naprawia | sesja integracyjna, jeśli poprawka jest mała. Inaczej zakłada zgłoszenie z etykietą `integration-regression` (przebieg, test, commit epiku), a właściciel przekazuje je sesji epiku albo nowej sesji |
| Co dalej | po poprawce albo revercie nowy kandydat z aktualnego `develop`; stary `promote/*` zamknięty i usunięty |
| Development w tym czasie | bez przerwy: `develop` jest otwarty, `quick` nie zależy od stanu kandydata |

**Zepsuty `develop`** (konflikt semantyczny dwóch PR-ów, widoczny w `quick` kolejnych PR-ów): revert ostatniej zmiany
przez PR, potem naprawa w gałęzi autora. Wzorzec „revert to green” (LLVM, Chromium).

**Synchronizacja.** W zwykłym trybie nie jest potrzebna: `main` zmienia się tylko promocją, a merge commit promocji
nie niesie treści spoza `develop`. Jedyny przypadek to hotfix.

**Hotfix:** gałąź z `main`, PR do `main` z pełnym CI (awaryjnie istniejący `merge-override`), squash. Zaraz potem PR
`main` → `develop` z merge commitem i checkiem `quick`. Trwający kandydat jest po hotfixie testowany ponownie, bo
zmieniła się baza.

## 7. Szacowane oszczędności

Rachunek z historii (sekcja 2), nie pomiar. Założenia: 41% PR-ów zmienia kod; 1,3 przebiegu `quick` po 5 min na taki
PR; dwie promocje dziennie i 30% powtórek po 73 runner-min.

| PR-ów dziennie | Dziś (runner-min) | Model docelowy | Pełne przebiegi dziennie: dziś → docelowo |
|---|---|---|---|
| 5 | ok. 670 | ok. 200 | 9 → 2–3 |
| 10 | ok. 1350 | ok. 220 | 18 → 2–3 |
| 20 | ok. 2700 | ok. 240 | 37 → 2–3 |
| 30 | ok. 4040 | ok. 270 | 55 → 2–3 |

Na danych z 15 dni: z 463 pełnych przebiegów do ok. 30–40 (−90% i więcej), z ok. 34 tys. do ok. 3–4 tys. runner-min.
Koszt nie rośnie już z liczbą PR-ów, tylko z liczbą promocji. Informacja zwrotna dla sesji: lokalna w trakcie pracy,
ok. 5 min przy wejściu do `develop`. Kilka równoległych epików nie konkuruje o limit 20 jobów: `quick` to jeden job,
pełny przebieg biegnie jeden naraz.

## 8. Plan migracji

Bez przerywania pracy; każdy krok odwracalny do kroku 3.

| # | Krok | Kto | Uwagi |
|---|---|---|---|
| 1 | PR do `main` (stare zasady): `ci.yml` z poziomami (`quick` dla PR-ów do `develop`, `checks` i `e2e` dla PR-ów do `main`, bez przebiegów po pushu na `epic/**` i `develop`, porównanie drzewa na `main`), pliki rulesetów i ich test, testy workflowu z próbami obejścia, Dependabot, `ci-wait.sh`, dokumentacja | sesja | do merge'a nic się nie zmienia w działaniu |
| 2 | Utworzenie `develop` i zastosowanie rulesetów z sekcji 5 | właściciel | od tej chwili model obowiązuje |
| 3 | Otwarte PR-y: `gh pr edit <nr> --base develop`; `develop` równa się `main`, więc bez rebase'u i konfliktów. Gałęzie `epic/*` zostają, ich PR końcowy celuje w `develop` | sesje, na polecenie | PR-y PERF blisko końca można zmergować do `main` przed krokiem 2 |
| 4 | Pierwsza promocja jako próba generalna całej ścieżki, w tym czerwony kandydat na celowo zepsutej gałęzi testowej poza `develop` | sesja integracyjna | potwierdza brak powtórnego CI na `main` |
| 5 | Aktualizacja instrukcji i skilli (sekcja 9); przepisanie `docs/features/ci-duration/spec.md` na nowy model i usunięcie planu | sesja | po akceptacji architektury |

Epiki PERF: nie zmieniają gałęzi ani sposobu pracy; zmienia się tylko cel PR końcowego i moment pełnej weryfikacji.
Pomiary PERF na hoście i worf.pl nie zależą od CI. Wdrożenia nadal idą wyłącznie z `main`, więc zmiana PERF trafia
na serwer dopiero po promocji; kolejność wdrożeń PERF trzeba planować z promocjami.

## 9. Wpływ na ASH 2.0

| Etap | Zmiana |
|---|---|
| Gałęzie i worktree | gałęzie od `develop`, nie od `main`; `/code-review` na `develop...<gałąź>` |
| Start epiku, zależności | epik zależny startuje z `develop`, gdy poprzedni jest tam zmergowany; nie czeka na promocję |
| Implementacja | commity i pushe bez CI; PR do `develop` otwierany po zakończeniu pracy |
| Testowanie | lokalna weryfikacja staje się jedyną przed `develop` dla testów integracyjnych, funkcjonalnych i E2E zmienianego obszaru; opis PR podaje, co uruchomiono |
| Przegląd | bez zmian (`/code-review`, `verifier`), przed otwarciem PR albo `gh pr ready` |
| Merge | do `develop`: zielony `quick`, polecenie właściciela, squash. Do `main`: tylko promocja i hotfix |
| Zamknięcie epiku | „zakończony” = w `develop`; „wydany” = po promocji (wtedy zamykają się zgłoszenia) |
| Regresje integracyjne | sekcja 6; nowa etykieta `integration-regression`, bez nowej roli ani skilla |
| Dokumenty do zmiany po akceptacji | główny `CLAUDE.md` („CI”, „Merge”, „Kiedy praca jest skończona”, „Serwer, GitHub…” o rulesetach), `e2e/CLAUDE.md`, `docs/features/ash-2/spec.md`, `docs/features/agent-security/spec.md` (R8), skille `debugging` (flaky, czerwony kandydat) i `testing` (co lokalnie przed `develop`) |

## 10. CI-DURATION: co zostaje

| Element | Decyzja | Powód |
|---|---|---|
| Zmergowane: wariant C demo-data, wagi shardów, sesja Keycloaka, `store-checks`, raport `ci-report` | zostaje | działa |
| #1019 (race w smoke), procedura flaky | realizować | czerwień bez regresji to główny koszt powtórek, a przy promocji każda powtórka to cały wsad |
| 1.6 Obraz produkcyjny sklepu raz na przebieg | opcjonalnie, po pomiarze | skraca pełny przebieg, który biegnie już tylko kilka razy dziennie |
| 3.2 Podział jobu `apps` | tylko gdy mediana `quick` przekroczy 5 min | |
| Cel „pełne CI w 5 min”, etap 2 (`TEST_TOKEN`, konta per worker, projekt `global`), atrapa k8s w procesie, 1.3 | **zrezygnować** | pełne CI nie blokuje już pracy; ryzyko dla izolacji testów bez korzyści |
| 0.2 `ci-timings`, D9 krok 2, 3.4 bramka budżetu | zrezygnować | nowe mechanizmy bez potrzeby; raport zostaje |

## 11. Ryzyka i czego nie sprawdzono

- **Późne wykrycie.** Błąd widoczny tylko w testach API albo E2E wychodzi przy promocji. Z historii: E2E brało udział
  w 2,4% czerwonych przebiegów, ale wtedy testy integracyjne biegły przy każdym PR; po zmianie udział wzrośnie
  i nie umiem go oszacować z danych. Ograniczenie: lokalna weryfikacja ASH i częsta promocja.
- **`develop` bez CI po merge'u i bez wymogu aktualności** może się zepsuć po dwóch niezależnie zielonych PR-ach;
  wychodzi w następnym `quick`.
- **Wdrożenie.** `deploy.yml` nie sprawdza sam, że wdrażany commit `main` ma zielone CI; po zmianie każdy commit
  `main` pochodzi z zielonego kandydata albo hotfixu, więc ryzyko maleje, ale warunek warto dodać.
- **Szacunki** z sekcji 7 to rachunek z historii. Udział przebiegów „na sprawdzonym drzewie” policzyłem z czasów
  przebiegów, nie z porównania drzew gita. Zachowanie checku `quick` na drafcie i porównanie drzew na `main` są do
  zaprojektowania i przetestowania w kroku 1 migracji.
- **Rozbieżność z researchem.** Przejrzane źródła odradzają gałąź integracyjną przy ciągłym dostarczaniu (sekcja 3).
  Ten model świadomie wybiera mniejszą liczbę pełnych przebiegów i brak CI w trakcie pracy; zamrożony kandydat
  i poprawki wyłącznie przez `develop` (wzorzec `staging-next` z nixpkgs i `next` z gita) usuwają większość kosztów
  synchronizacji.
