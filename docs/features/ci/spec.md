# CI: gałęzie i poziomy weryfikacji

Jak zmiana przechodzi od gałęzi roboczej do wdrożenia i co na każdym etapie sprawdza GitHub Actions. Dane i źródła,
z których wynika ten model: `docs/reports/ci-architecture-review-2026-11-30.md`. Kolejność wprowadzania i stan
migracji: `plan.md`.

## Cel

GitHub Actions jest końcową, niezależną bramką jakości, a nie środowiskiem każdej iteracji. Sesje pracują i pushują
bez CI, pełne testy biegną raz na wsad zmian wchodzący do `main`, a żaden test nie jest usunięty: każdy biegnie, zanim
zmiana trafi do `main` albo na serwer.

## Poziomy

| Poziom | Gdzie | Kiedy biegnie | Co sprawdza |
|---|---|---|---|
| 0. Lokalnie | gałęzie robocze i `epic/*` | sesja, przed PR | `make check`, testy zmienianych aplikacji, weryfikacja na stosie według zasad pracy (`CLAUDE.md`, „Sposób pracy”) |
| 1. `quick` | PR do `develop`, niebędący szkicem (`quick.yml`) | otwarcie PR, `gh pr ready`, push do gotowego PR | dla aplikacji, które zmiana dotyka: analiza statyczna i lint, audyty zależności, testy jednostkowe API, Vitest sklepu i panelu; świeżość kontraktu, testy VCL, testy skryptów, kontrola typów pakietu E2E |
| 2. `checks` i `e2e` | ręcznie na gotowym epiku przed merge'em do `develop`; PR kandydata `promote/*` i hotfixu do `main` (`ci.yml`) | epik: sesja epiku; `main`: promocja na polecenie właściciela albo w trybie nocnym | poziom 1 w całości oraz testy integracyjne i funkcjonalne API, E2E w 2 częściach, kontrole na stosie po E2E, `make -C infra/k8s check` według zakresu |
| 3. Wdrożenie | `deploy.yml` z `main` | polecenie wdrożenia | potwierdzenie pełnego CI wdrażanej rewizji, obrazy, smoke chartu, `make -C infra/k8s check`, Lighthouse i pamięć ISR |

- Gałęzie robocze i `epic/*` nie mają automatycznego CI ani wymaganych checków. Pełne CI na dowolnej gałęzi uruchamia
  się ręcznie: `gh workflow run ci.yml --ref <gałąź>`. Gotowy epik przechodzi je raz, przed merge'em do `develop`; wynik
  trafia do opisu PR epiku. PR pojedynczej zmiany do `develop` ma tylko `quick`.
- Po merge'u do `develop` nic nie biegnie. Po merge'u do `main` biegnie pełne CI tylko wtedy, gdy drzewo commita nie
  ma potwierdzenia (D3).
- Zakres według zmienionych plików (`.github/scripts/scope.sh`) działa wewnątrz poziomów 1 i 2. W `quick.yml` jest
  per aplikacja (`scope.sh --quick`: `apps/api`, `apps/store`, `apps/admin`, `infra/varnish`, `e2e`; dokumentacja
  i `infra/k8s` nic nie uruchamiają, `.claude/**` i `tools/**` tylko testy skryptów, każdy inny plik, np. `Makefile`,
  Dockerfile, compose, workflow, uruchamia wszystko; zmiana aplikacji dokłada kontrakt). W `ci.yml` zakres to
  dokumentacja, narzędzia repo, `infra/k8s` albo pełny; PR z gałęzi `promote/*` zawsze biegnie w pełnym zakresie.
- `quick` to jedno zadanie na jednym runnerze; zadania aplikacji idą w tle, a log każdego kończy czas jego trwania
  (`background.sh`). Cel: mediana poniżej 5 minut, bez wydłużania względem poprzedniego układu.

## Gałęzie i merge

| Gałąź | Co przyjmuje | Metoda merge'a | Wymagane checki |
|---|---|---|---|
| robocze, `epic/*` | commity i PR-y zadań | dowolna | brak |
| `develop` | PR epiku albo samodzielnej zmiany; PR synchronizacji z `main` po hotfixie | squash; merge commit tylko dla synchronizacji | `quick` (gałąź nie musi być aktualna względem `develop`) |
| `promote/<data>` | nic: wskazuje commit `develop` | | |
| `main` (domyślna, źródło wdrożeń) | PR z `promote/*`; PR hotfixu | merge commit; squash tylko dla hotfixu | `checks`, `e2e`, gałąź aktualna względem `main` |

Rulesety są w `tools/rulesets/` (test struktury: `test_rulesets.py`); na GitHubie zakłada i zmienia je wyłącznie
właściciel (`docs/features/agent-security/spec.md`, R8).

## Decyzje

**D1. Kandydat do `main` jest zamrożonym commitem `develop`.** Gałąź `promote/<data>` powstaje poleceniem
`git push origin origin/develop:refs/heads/promote/<data>` i nikt do niej nie commituje. `develop` przyjmuje w tym
czasie kolejne zmiany i nie unieważnia trwającej weryfikacji. Poprawka regresji trafia zawsze do `develop`, po niej
powstaje nowy kandydat. Odrzucone: poprawki na kandydacie (wymagają synchronizacji wstecz).

**D2. Historia epików zostaje na `main`.** Epik wchodzi do `develop` squashem (jeden commit na epik), kandydat wchodzi
do `main` merge commitem. `git log --first-parent main` pokazuje promocje, `git log main` commity epików; winnego
regresji szuka się wśród kilku commitów. Odrzucone: squash promocji (gubi historię i rozjeżdża gałęzie).

**D3. Pełne CI nie biegnie drugi raz na potwierdzonym drzewie.** Przebieg `ci.yml` w pełnym zakresie, w którym
bramki `checks` i `e2e` zakończyły się sukcesem, zapisuje artefakt `ci-verified-<sha drzewa>` dla drzewa commita, który
testował (dla PR to commit połączenia z bazą). Skrypt `.github/scripts/ci-verified.sh <commit>` potwierdza drzewo tylko
wtedy, gdy znajdzie niewygasły artefakt o tej nazwie z zakończonego sukcesem przebiegu `ci.yml` tego repozytorium (nie
forka). Każdy inny wynik, także błąd narzędzia, sieci albo odpowiedzi API, oznacza „niepotwierdzone”. Po pushu na `main`
potwierdzone drzewo kończy przebieg bez testów i bez wyniku bramek; niepotwierdzone uruchamia pełne CI.
Porównywane jest drzewo, nie commit, bo merge commit promocji ma inny identyfikator niż commit testowany w PR, a tę
samą zawartość. Odrzucone: wnioskowanie z wyniku checków PR (nie mówi, na jakiej bazie PR był testowany).

**D4. Wdrożenie wymaga potwierdzonego pełnego CI wdrażanej rewizji.** `deploy.yml` ma job, który woła
`ci-verified.sh` dla wdrażanego commita i od którego zależy job `deploy`. Rewizję bez potwierdzenia odblokowuje
wyłącznie prawdziwy pełny przebieg: `gh workflow run ci.yml --ref main`.

**D5. Wymagany check istnieje tylko tam, gdzie testy naprawdę biegły.** GitHub liczy job pominięty warunkiem `if`
jako spełniony wymagany check, a wynik checku należy do commita, nie do PR. Dlatego `quick` jest osobnym workflowem
(`quick.yml`), a `checks` i `e2e` są w `ci.yml`, który nie biegnie dla PR do `develop`. Job nosi nazwę wymaganego checku
tylko w przebiegu, w którym jego testy biegły albo w którym raportuje błąd; w pozostałych (szkic PR do `develop`, push
na `main` z potwierdzonym drzewem) wykonuje się pod inną nazwą i niczego nie sprawdza (nie jest pomijany, bo nazwa
pominiętego joba z wyrażeniem nie jest udokumentowana). Skutki:

- PR do `develop` nie ma na commicie checków `checks` ani `e2e`, więc zmiana bazy takiego PR na `main` nie spełnia
  wymagań `main`. Zmiana bazy nie uruchamia przebiegu; uruchamia go kolejny push albo zamknięcie i ponowne otwarcie PR.
- Na szkicu PR do `develop` testy nie biegną i check `quick` nie powstaje, więc szkicu nie da się zmergować;
  `gh pr ready` uruchamia właściwy przebieg. Sesja otwiera PR do `develop` po zakończeniu pracy.
- Po pushu na `main` z potwierdzonym drzewem commit nie dostaje wyniku `checks` ani `e2e`.

**D9. Czemu ufa potwierdzenie.** Dowodem jest przebieg, a nie treść artefaktu, i liczy się tylko przebieg, który
wykonał `ci.yml` potwierdzanego drzewa: przebieg zdarzenia `push` albo `workflow_dispatch` musi dotyczyć commita o tym
samym drzewie, a przebieg `pull_request` musi mieć na głowie PR ten sam plik `ci.yml` co potwierdzany commit. Gałąź ze
zmienionym `ci.yml` nie potwierdzi więc cudzego drzewa. Zostaje to samo zaufanie, na którym stoi wymagany check: wynik
przebiegu PR nie mówi, z jaką bazą GitHub połączył głowę. Przed nadużyciem tego chroni przegląd i zatwierdzenie
wdrożenia przez właściciela w środowisku `production`. Wymagane checki w rulesetach przyjmują wynik tylko od GitHub
Actions (`integration_id`), nie status wystawiony tokenem. Potwierdzenie wymaga zakończonego przebiegu, więc merge
kandydata następuje po zakończeniu całego przebiegu PR, nie tylko bramek; wcześniejszy merge kończy się pełnym CI na
`main`.

**D6. `main` wymaga gałęzi aktualnej względem bazy, `develop` nie.** PR do `develop` wchodzi po zielonym `quick` bez
aktualizacji gałęzi, gdy w międzyczasie wszedł inny PR: bez konfliktu nie ma kolejnego przebiegu `quick` ani wyścigu
z innymi merge'ami. Kompromis: drzewo commita `develop` nie musiało przejść `quick`, więc dwa niezależnie zielone PR-y
mogą razem zepsuć gałąź; wyjdzie to w `quick` następnego PR-a (biegnie na połączeniu z aktualnym `develop`) albo
w pełnym CI kandydata, a naprawa idzie zwykłym PR-em („Zepsuty `develop`”). Na `main` wymóg robi z każdej zmiany `main` w trakcie weryfikacji
kandydata (hotfix, wcześniejsza promocja) unieważnienie weryfikacji: PR nie da się zmergować, dopóki jego głowa nie
zawiera czubka `main`, a wynik pełnego CI dotyczy połączenia głowy z `main`, więc po zmianie bazy jest nieaktualny.
Kandydat jest zamrożony i nie przyjmuje merge commitu z `main` (D1), więc kandydat zawiera czubek `main` tylko wtedy,
gdy `develop` go zawiera. Stąd synchronizacja `main` → `develop` po każdej promocji i hotfixie oraz sprawdzenie
przed utworzeniem kandydata (sekcje „Promocja” i „Hotfix i synchronizacja”). Zmiana `main` w trakcie weryfikacji:
synchronizacja do `develop`, nowy kandydat, nowe pełne CI. Zostaje drugie zabezpieczenie, D3: drzewo `main` bez
potwierdzenia uruchamia pełne CI, a D4 blokuje wdrożenie do jego zielonego wyniku. Odrzucone: wymóg aktualności na
`develop` (każdy merge innego PR-a wymagał aktualizacji gałęzi i ponownego `quick`).

**D7. Gałąź domyślna zostaje `main`.** `deploy.yml` działa bez zmian, a słowa `Closes #N`
zamykają zgłoszenie przy promocji, czyli gdy zmiana jest wydana. PR otwiera się z `--base develop`.

**D8. Poza standardowym CI:** pełne testy generatora danych demo tylko na żądanie (`demo-data.yml`; standardowe CI ma
ich smoke), Lighthouse i kontrola pamięci ISR przed wdrożeniem i na żądanie (`store-checks.yml`). `make -C infra/k8s check`
biegnie w poziomie 2 przy zmianie `infra/k8s/**`, `.github/workflows/**`, `.github/actions/**` albo `infra/docker-compose.yml`, a przed
wdrożeniem zawsze.

## Promocja

Wykonuje ją zwykła sesja na polecenie właściciela albo sesja w trybie nocnym (`docs/features/night-mode/spec.md`), która
w kroku 4 merguje sama; przy aktywnej pracy co najmniej raz dziennie, bo mały wsad to tania
diagnoza.

1. `git fetch origin`, potem sprawdzenie, że `develop` zawiera czubek `main`:
   `git merge-base --is-ancestor origin/main origin/develop`. Gdy nie (po poprzedniej promocji albo hotfixie bez
   synchronizacji): najpierw synchronizacja (niżej), bo PR kandydata, który nie zawiera czubka `main`, nie da się
   zmergować (D6).
2. `git push origin origin/develop:refs/heads/promote/<data>`, potem `gh pr create --base main --head promote/<data>`.
3. Pełne CI na PR; sesja czeka skryptem `.github/scripts/ci-wait.sh <sha>`. Jeśli w tym czasie zmieni się `main`,
   weryfikacja jest nieaktualna: sesja zamyka PR, synchronizuje `main` do `develop` i tworzy nowego kandydata.
4. Zielone: powiadomienie „gotowe do merge'a”. Na polecenie właściciela wskazujące PR:
   `gh pr merge <nr> --merge --delete-branch`.
5. Przebieg po pushu na `main` potwierdza drzewo (D3) i kończy się bez testów. Jeśli uruchomił pełne CI, sesja czeka
   na wynik jak przy każdym czerwonym albo trwającym CI `main`.
6. Synchronizacja `main` → `develop` (niżej), żeby następny kandydat zawierał merge commit tej promocji.

## Czerwony kandydat

| Krok | Reguła |
|---|---|
| Powtórka | jedno `gh run rerun --failed`. Pada drugi raz: regresja |
| Test przeszedł po powtórce | nie jest przez to nieszkodliwy. Sesja zakłada zgłoszenie z etykietą `flaky` (test, przebieg, komunikat). Jeśli test dotyczy obszaru zmienionego w tym wsadzie, jest podejrzeniem regresji: przed merge'em sesja wyjaśnia przyczynę (kod wsadu, powtórzenie testu lokalnie) i podaje ją właścicielowi razem z prośbą o merge. Test, który ma już otwarte zgłoszenie `flaky`, wymaga naprawy przyczyny, nie kolejnej powtórki. Testu nie osłabia się ani nie pomija |
| Który epik | `git log --first-parent main..promote/<data>` daje listę epików; padający test zwykle wskazuje obszar |
| `git bisect` | gdy test nie wskazuje epiku: po commitach pierwszego rodzica, z padającym testem uruchamianym lokalnie |
| Poprawić czy wycofać | przyczyna oczywista i mała: poprawka przez PR do `develop`. Inaczej revert commita epiku przez PR do `develop` i naprawa w gałęzi epiku |
| Kto naprawia | sesja promocji, gdy poprawka jest mała; inaczej zgłoszenie z etykietą `integration-regression` (przebieg, test, commit epiku), które właściciel przekazuje sesji epiku |
| Dalej | nowy kandydat z aktualnego `develop`; stary PR zamknięty, gałąź `promote/*` usunięta |

Praca w `develop` trwa w tym czasie bez przerwy: `quick` nie zależy od stanu kandydata.

## Hotfix i synchronizacja

Po każdej zmianie `main` (promocja, hotfix) `develop` dostaje jej czubek, żeby kolejny kandydat go zawierał (D6).
PR aktualizacji bezpieczeństwa Dependabota (alert) GitHub otwiera zawsze do `main`: to hotfix, więc przechodzi pełne CI, po
merge'u wymaga synchronizacji; sesja może go zamknąć i wnieść tę samą zmianę do `develop`.
Głową PR do `develop` jest gałąź `sync/<data>`, nie `main`: konflikty rozwiązuje się na niej, a merge z `--delete-branch`
usuwa gałąź głowy.

```bash
git fetch origin
git switch -c sync/<data> origin/develop
git merge --no-ff origin/main
git push -u origin sync/<data>
gh pr create --base develop --head sync/<data> --title "chore: sync main into develop"
```

PR dostaje `quick` (drzewo jest drzewem `develop` albo `develop` z hotfixem) i wchodzi merge commitem, na polecenie
właściciela jak każdy merge.

- Hotfix: gałąź z `main`, PR do `main` z pełnym CI, squash (awaryjnie merge z bypassem użytkownika). Zaraz potem
  synchronizacja. Trwający kandydat jest po hotfixie nieaktualny (D6): nowy kandydat po synchronizacji.
- Po promocji synchronizacja nie wnosi treści, tylko merge commit promocji do historii `develop`.
- Zepsuty `develop`: revert ostatniej zmiany przez PR, naprawa w gałęzi autora.

## Czasy i raport

Job `ci-report` zapisuje w podsumowaniu pełnego przebiegu czasy jobów i kroków oraz porównanie z medianą ostatnich pełnych
przebiegów `main`; czas z pojedynczego przebiegu na wspólnych runnerach nie jest pomiarem wydajności. Jest to
(`.github/scripts/ci-budget.py`, testy `test_ci_budget.sh`) niewymagany job z `needs: [checks, e2e]`
i `if: always()`, tylko w pełnym CI; nie wpływa na `checks` ani `e2e`, a przekroczony budżet jest tylko ostrzeżeniem. Dane bierze z GitHub
Actions API (czasy jobów bieżącego przebiegu i ostatnich 10 pełnych przebiegów `main`) i z `ci-timings`; budżety są
w `.github/ci-budget.json`, zmienia je tylko właściciel, a agent ich nie podnosi. Bramki blokującej nie ma.

## Zestawy poza standardowym CI

- **Pełne testy generatora demo-data** (zestawy `demo-data` i `demo-data-orders`) nie biegną w standardowym CI ani przed
  wdrożeniem, tylko na żądanie (`demo-data.yml`, `workflow_dispatch`). Standardowe CI uruchamia smoke (grupa
  `demo-data-smoke`). Workflow nie nazywa jobów `checks` ani `e2e`. Regresja generatora spoza smoke wychodzi dopiero przy
  ręcznym uruchomieniu (przyjęte ryzyko).
- **Lighthouse i `check-isr-memory-cache`** biegną w `store-checks.yml` (`workflow_call` z `deploy.yml`, od którego zależy
  `deploy`, i `workflow_dispatch`), na stosie z buildem produkcyjnym. K6 smoke, trasy robots i sitemap, testy
  `init-env.sh` i audyty zależności zostają w standardowym CI.

## Wymagania i sprawdzenie

| # | Wymaganie | Czym sprawdzane |
|---|---|---|
| C1 | `quick.yml` ma jedno zadanie, które nie uruchamia stosu ani E2E | `infra/k8s/tests/test_ci_workflow.py` |
| C2 | `quick` jest zielone tylko, gdy każde zadanie planu skończyło się sukcesem; na szkicu nie istnieje | test workflowu z próbami obejścia; pierwszy PR do `develop` |
| C3 | Poza przebiegiem, w którym biegły ich testy, nie istnieje job o nazwie `checks`, `e2e` ani `quick`; zmiana bazy PR i push na `develop` nie uruchamiają workflowu | test workflowu z próbami obejścia |
| C4 | PR z `promote/*` biegnie w pełnym zakresie niezależnie od zmienionych plików | test workflowu |
| C5 | Artefakt potwierdzenia powstaje tylko po pełnym zakresie i sukcesie obu bramek | test workflowu |
| C6 | `ci-verified.sh` potwierdza wyłącznie pozytywnie: brak artefaktu, wygasły, inny workflow, nieudany albo trwający przebieg, fork, inne drzewo i błąd narzędzia dają „niepotwierdzone” | `.github/scripts/test_ci_verified.sh` |
| C7 | Push na `main` pomija testy tylko po kodzie 0 skryptu | test workflowu; pierwsza promocja |
| C8 | `deploy` nie rusza bez potwierdzonego pełnego CI rewizji i nie da się tego wyciszyć | `infra/k8s/tests/test_deploy_workflow.py` z próbami obejścia |
| C9 | Rulesety: `develop` wymaga `quick` bez wymogu aktualnej gałęzi, jedynym aktorem bypass jest rola admin (R8 w `docs/features/agent-security/spec.md`); `main` wymaga `checks`, `e2e` i aktualnej gałęzi, metody `merge` i `squash` | `tools/rulesets/test_rulesets.py` z próbami osłabienia |
| C10 | Workflowy nie mają wyzwalacza dla `epic/*` (`ci.yml`: PR tylko do `main`, push tylko na `main`; `quick.yml`: PR tylko do `develop`); `epic-merge` wymaga PR bez żadnego wymaganego checku i bez aktora bypass | `infra/k8s/tests/test_ci_workflow.py`, `tools/rulesets/test_rulesets.py` z próbami dodania wyzwalacza i checku |

## Do potwierdzenia na GitHubie

Potwierdzone na prawdziwych przebiegach: `quick` nie robi nic na szkicu (job `draft (no CI)`) i biegnie po `gh pr ready`;
PR do `develop` ma wynik `quick`; push na `main` z potwierdzonym drzewem nie uruchamia testów ponownie;
odczyt artefaktów i przebiegów w `ci.yml` i `deploy.yml` działa z uprawnieniami tokenu przebiegu.

Czeka na pierwszą promocję (kandydat `promote/<data>` → `main` merge commitem):

- drzewo merge commita promocji jest równe drzewu testowanemu w PR, a przebieg na `main` kończy się bez testów;
- artefakt potwierdzenia jest dostępny przez czas retencji dłuższy niż odstęp między promocją i wdrożeniem;
- próba czerwonego kandydata na gałęzi testowej (PR zamknięty bez merge'a) i synchronizacja `main` → `develop`.
