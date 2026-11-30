# Przegląd architektury CI/CD i strategii gałęzi (2026-11-30)

Stan: **kierunek do akceptacji właściciela, nic nie wdrożone.** Rewizja `main`: `5999f523`. Dane: GitHub Actions API,
przebiegi `ci.yml` z 16–30.11.2026 (799 przebiegów). Realizacja planu CI-DURATION jest wstrzymana; zmergowane
optymalizacje zostają.

## 1. Wniosek

Rekomenduję **trunk-based z dwoma poziomami CI przełączanymi stanem PR (draft → ready)**, bez gałęzi `develop`:

1. **Poziom szybki** przy każdym pushu do PR: analiza statyczna, lint, testy jednostkowe, kontrakt, testy API tylko
   przy zmianie API. Bez E2E.
2. **Poziom pełny** raz, na kandydacie do merge'a: gdy PR do `main` przechodzi z draftu w „ready” (`gh pr ready`).
   Dzisiejsze pełne CI bez zmian, wymagane checki `checks` i `e2e` bez zmian, rulesety bez zmian.
3. **Po merge'u do `main`** pełne CI biegnie tylko wtedy, gdy zmergowane drzewo nie było jeszcze sprawdzone
   (PR nie był aktualny względem `main`). Czerwony `main`: najpierw wycofanie zmiany.
4. **Epiki** zostają jak dziś (`epic/*` to już gałęzie integracyjne): PR zadania do epiku dostaje poziom szybki,
   PR epiku do `main` poziom pełny.
5. **Wdrożenie**: bramki `deploy.yml` bez zmian.

Model `develop` daje mniej pełnych przebiegów, ale w tym projekcie kupuje to za coś, co nic nie kosztuje (sekcja 4),
a dokłada grupowe szukanie winnego, synchronizację gałęzi i zmianę rulesetów.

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

## 4. Porównanie wariantów

Założenia rachunku (z sekcji 2): 41% PR-ów zmienia kod; 3,5 przebiegu na taki PR; pełny przebieg 73 runner-min;
poziom szybki 24 runner-min w wariancie ostrożnym (job `apps` 7,5 min plus testy API 16 min przy każdym przebiegu);
w B dwie promocje dziennie i 30% powtórek. To szacunek z historii, nie pomiar.

| | A. Dziś | B. `develop` + promocja | **C. Trunk, draft → ready** | D. Trunk, pełne tylko po merge'u |
|---|---|---|---|---|
| Informacja zwrotna po pushu | 15–19 min | 7,5 min (cel 5) | 7,5 min (cel 5) | 7,5 min (cel 5) |
| Pełne przebiegi na PR z kodem | 4,5 | 0 (na promocję) | ok. 1,5 | ok. 1 |
| Runner-min dziennie: 5 / 10 / 20 / 30 PR | 670 / 1350 / 2700 / 4040 | 360 / 530 / 880 / 1220 | 390 / 780 / 1570 / 2350 | 320 / 640 / 1290 / 1930 |
| Stabilny `main` | tak (11% czerwieni z flaky) | tak | tak | nie: błąd wychodzi po merge'u |
| Szukanie winnego | PR | wsad kilku epików, bisect po 15 min na krok | PR (squash = jeden commit) | commit na `main` |
| Koszt naprawy regresji | niski | wysoki: `develop` czerwony blokuje wszystkich, naprawa po czasie i w cudzym kontekście | niski: naprawia sesja, która ma kontekst | średni: revert na `main` |
| Równoległe sesje | czekają na E2E przy każdej poprawce | szybkie, ale dzielą ryzyko zepsutego `develop` | szybkie, niezależne | szybkie |
| Złożoność | bazowa | trzecia warstwa gałęzi, back-merge, hotfixy, sesja integracyjna, promocja merge commitem | warunek w `ci.yml` i jedna komenda w procesie | mała, ale wdrożenie musi wybierać zielony commit |
| Rulesety i uprawnienia | bez zmian | nowy ruleset `develop`, zmiana metody merge'a do `main` | bez zmian | zmiana wymaganych checków |
| Migracja przy trwających PERF | brak | przepięcie wszystkich otwartych PR-ów i epików | brak: otwarte PR-y nie są draftami, działają jak dziś | średnia |

Dlaczego nie B, mimo najmniejszej liczby runner-minut:

- Różnica B wobec C to 30–1100 runner-min dziennie, które w publicznym repozytorium kosztują 0. Zysk w czasie
  informacji zwrotnej jest identyczny.
- „Kolejne epiki korzystają ze zmian w `develop`” w C znaczy: korzystają ze zmian w `main` kwadrans później, już
  sprawdzonych.
- `develop` nie usuwa pracy, tylko ją odracza i skleja: regresję znajduje się po godzinach, we wsadzie, bisectem
  z 15-minutowym krokiem. Dane mówią, że rzeczywistych regresji integracyjnych jest najwyżej kilka na dwa tygodnie,
  więc nie ma czego grupować.
- Wymaga tego, czego ograniczenia zakazują albo czego nie chcemy: zmiany rulesetów, nowej roli (sesja integracyjna),
  odejścia od squasha przy promocji.

Dlaczego nie D: zdejmuje gwarancję „`main` gotowy do wdrożenia” i wymaga zmiany wymaganych checków.

Kolejka merge'a jest niedostępna. Gdyby liczba PR-ów z kodem przekroczyła pojemność (ok. 20 pełnych przebiegów
dziennie to 5 h potoku), naturalnym wsadem jest istniejący epik: jeden pełny przebieg na PR epiku.

## 5. Macierz testów

| Zestaw | PR draft i każdy push | PR zadania → `epic/*` | PR ready → `main` (także epik → `main`) | Push na `main` | Wdrożenie |
|---|---|---|---|---|---|
| Lint, analiza statyczna, tsc, Deptrac | tak | tak | tak | jeśli drzewo niesprawdzone | |
| Testy jednostkowe API, Vitest sklepu i panelu, testy skryptów, VCL, kontrakt OpenAPI | tak | tak | tak | jw. | |
| API functional, integration, demo-data smoke | przy zmianie `apps/api/**` albo infrastruktury testów | jw. | tak | jw. | |
| `infra/k8s check` | przy zmianie k8s, workflowów, compose (jak dziś) | jw. | jw. | jw. | zawsze |
| Audyty zależności | tak (bez zmian) | tak | tak | jw. | |
| E2E, 4 shardy, i `ci-after-e2e` (w tym k6 smoke) | nie | nie | **tak** | jw. | |
| Pełne demo-data, demo-data-orders, Lighthouse, ISR, smoke chartu, k8s-check | | | | | **tak, bez zmian** |

Zmiana wyłącznie dokumentacji albo narzędzi: jak dziś. Każdy test nadal biegnie przed wejściem zmiany do `main`;
żaden nie jest usuwany.

## 6. Regresje i flaky

- **Czerwony poziom pełny w PR.** Odpowiada sesja, która otworzyła PR. Ma kontekst, zmiana jest jedna, bisect
  niepotrzebny. Dla PR epiku: sesja epiku; `git bisect` po commitach epiku tylko wtedy, gdy padający test nie wskazuje
  zadania.
- **Czerwony `main`.** Commit to jeden PR (squash), więc winny jest znany. Reguła: poprawka w przód, jeśli przyczyna
  jest oczywista i mała; w pozostałych przypadkach revert przez PR i naprawa w gałęzi autora. Robi to sesja, która
  merge wykonała, a gdy merge zrobił właściciel, przekazuje jej link do przebiegu. Pozostałe sesje pracują dalej:
  ich poziom szybki nie zależy od stanu `main`, a poziom pełny pokaże ten sam błąd, co odsyła do zgłoszenia.
- **Flaky czy regresja.** Jedno ponowienie padłych jobów (`gh run rerun --failed`). Przechodzi na tym samym commicie:
  flaky, zgłoszenie z etykietą `flaky` i nazwą testu, bez osłabiania testu. Pada drugi raz: regresja. Czerwień na
  drzewie identycznym z zielonym przebiegiem PR to z definicji flaky albo czynnik zewnętrzny.
- **Sesja integracyjna** nie jest potrzebna: nie ma wspólnej gałęzi do pilnowania.
- **Hotfix**: zwykły PR do `main`.

## 7. Szacowane oszczędności

Na danych z 15 dni (463 pełne przebiegi, ok. 34 tys. runner-min po dzisiejszym koszcie 73 min):

| Krok | Pełne przebiegi | Zmiana |
|---|---|---|
| Brak pełnego CI po merge'u sprawdzonego drzewa | −101 | pewne: te przebiegi niczego nie sprawdzają |
| Brak pełnego CI po pushu na `epic/*` i w PR zadań do epików | do −58 | sprawdza je PR epiku do `main` |
| Pełne CI raz na PR zamiast przy każdym pushu | ok. −170 (z 266 do ok. 95) | zależy od dyscypliny draftu |
| Razem | z 463 do ok. 130–150 | ok. −70% pełnych przebiegów |

Po doliczeniu poziomu szybkiego: ok. −40 do −50% runner-minut. Informacja zwrotna po pushu: z 15–19 min do 7,5 min
bez dalszych zmian i do ok. 5 min po rozdzieleniu jobu `apps` na dwa. 2–3 min nie obiecuję: wymaga pomiaru kroków
jobu `apps`. Mniej pełnych przebiegów to też mniej kolizji z limitem 20 jobów.

## 8. Migracja

Trzy małe PR-y, każdy niezależnie odwracalny, bez zmiany gałęzi, rulesetów i uprawnień:

1. **Poziomy w `ci.yml`**: zdarzenie `ready_for_review`, E2E i `ci-after-e2e` tylko poza draftem, testy API według
   zakresu, poziom szybki dla PR do `epic/*`. Testy workflowu z próbami obejścia; do rozstrzygnięcia w projekcie:
   wymagany check `e2e` nie może być zielony na drafcie w sposób, który pozwala zmergować PR w oknie między „ready”
   a startem pełnego przebiegu.
2. **Pełne CI na `main` tylko dla niesprawdzonego drzewa** oraz brak pełnego CI po pushu na `epic/*`. Błąd ustalania
   daje pełne CI.
3. **Flaky i szybki job**: procedura ponowienia i etykieta, rozdzielenie jobu `apps`, aktualizacja instrukcji.

Trwające epiki PERF: otwarte PR-y nie są draftami, więc po kroku 1 działają jak dziś. Nowe PR-y sesje otwierają jako
draft. Żadnego przepinania gałęzi. Efekt każdego kroku mierzę na naturalnych przebiegach.

## 9. Wpływ na ASH 2.0

| Etap | Zmiana |
|---|---|
| Gałęzie i worktree, start epiku, zależności epików | bez zmian |
| Implementacja | PR otwierany jako draft; poprawki dostają wynik w kilka minut |
| Testowanie | lokalnie jak dziś; E2E dotkniętego obszaru lokalnie (`make e2e`) przed „ready” przy zmianie interfejsu |
| Przegląd | `/code-review` i `verifier` na drafcie; `gh pr ready` dopiero po przeglądzie i poprawkach |
| Merge | bez zmian: zielone `checks` i `e2e`, polecenie właściciela, squash |
| Po merge'u | sesja sprawdza wynik `main`, jeśli pełne CI wystartowało; czerwień obsługuje według sekcji 6 |
| Dokumentacja | akapit „CI” i „Kiedy praca jest skończona” w głównym `CLAUDE.md`, `e2e/CLAUDE.md`, skill `debugging` (flaky), specyfikacja ASH 2.0; po akceptacji |

Bez nowych ról, skilli i warstw procesu.

## 10. CI-DURATION: co zostaje

| Element | Decyzja | Powód |
|---|---|---|
| Zmergowane: wariant C demo-data, wagi shardów, sesja Keycloaka, `store-checks`, raport `ci-report` | zostaje | działa |
| 3.2 Rozdzielenie jobu `apps` | **realizować** | wyznacza czas poziomu szybkiego |
| 1.6 Obraz produkcyjny sklepu raz na przebieg | realizować po pomiarze A3 | skraca każdy pełny przebieg i 4 shardy |
| #1019 (race w smoke), procedura flaky | realizować | czerwień bez regresji to dziś główny koszt ponowień |
| 1.3 k8s: tylko `-SI` i brak `execvp` | opcjonalnie | job biegnie tylko przy zmianach k8s |
| Cel „pełne CI w 5 min”, etap 2 (`TEST_TOKEN`, konta per worker, projekt `global`), atrapa k8s w procesie | **zrezygnować** | pełne CI przestaje blokować iterację; duże ryzyko dla izolacji testów |
| 0.2 `ci-timings`, D9 krok 2 (wagi automatyczne), 3.4 bramka blokująca budżetu | zrezygnować | nowe mechanizmy bez potrzeby; raport zostaje |
| `docs/features/ci-duration/` | po akceptacji przepisać specyfikację na nowy model i usunąć plan | dokumentacja opisuje stan obecny |

## 11. Ryzyka i czego nie sprawdzono

- Merge na nieaktualnej bazie może zaczerwienić `main` po fakcie (dziś też; najwyżej 4 przypadki w 15 dni).
  `deploy.yml` nie sprawdza sam zielonego CI wdrażanego commitu; warto to dodać jako warunek, do decyzji w projekcie.
- Dyscyplina draftu: PR otwarty od razu jako „ready” działa jak dziś, czyli drożej, nie groźniej.
- Błąd widoczny tylko w E2E wychodzi przy „ready”, a nie przy pierwszym pushu. Z historii: rzadko.
- Szacunki z sekcji 4 i 7 to rachunek z historii. Udział przebiegów „na sprawdzonym drzewie” policzyłem z czasów
  przebiegów, nie z porównania drzew gita.
