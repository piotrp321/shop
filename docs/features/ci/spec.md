# CI: gałęzie i poziomy weryfikacji

Jak zmiana przechodzi od gałęzi roboczej do wdrożenia i co na każdym etapie sprawdza GitHub Actions. Dane i źródła,
z których wynika ten model: `docs/reports/ci-architecture-review-2026-11-30.md`.

## Cel

GitHub Actions jest końcową, niezależną bramką jakości, a nie środowiskiem każdej iteracji. Sesje pracują i pushują
bez CI, pełne testy biegną raz na wsad zmian wchodzący do `main`, a żaden test nie jest usunięty: każdy biegnie, zanim
zmiana trafi do `main` albo na serwer.

## Poziomy

| Poziom | Gdzie | Kiedy biegnie | Co sprawdza |
|---|---|---|---|
| 0. Lokalnie | gałęzie robocze i `epic/*` | sesja, przed PR | `make check`, testy zmienianych aplikacji, weryfikacja na stosie według zasad pracy (`CLAUDE.md`, „Epik, testy, przegląd”) |
| 1. `quick` | PR do `develop`, niebędący szkicem (`quick.yml`) | otwarcie PR, `gh pr ready`, push do gotowego PR | dla aplikacji, które zmiana dotyka: analiza statyczna i lint, audyty zależności, testy jednostkowe API (suita `unit` z pięcioma strażnikami list zamkniętych, które czytają router i OpenAPI bez usług: `phpunit.dist.xml`), Vitest sklepu i panelu; świeżość kontraktu, testy VCL, testy skryptów, kontrola typów pakietu E2E |
| 2. `checks` i `e2e` | PR kandydata `promote/*` i hotfixu do `main` (`ci.yml`); ręcznie na dowolnej gałęzi | `main`: promocja na polecenie właściciela albo w trybie nocnym; ręcznie: przy rzeczywistej potrzebie albo na polecenie właściciela | poziom 1 w całości oraz testy integracyjne i funkcjonalne API, E2E w 2 częściach, kontrole na stosie po E2E, `make -C infra/k8s check` i smoke chartu na k3d według zakresu, Lighthouse |
| 3. Wdrożenie | `deploy.yml` z `main` | push do `main` (albo ręcznie) | obrazy, render `prod`, publikacja snapshotu i oczekiwanie na `release` z `/health`; testów nie powtarza (`docs/features/deploy/spec.md`) |

- Gałęzie robocze i `epic/*` nie mają automatycznego CI ani wymaganych checków. Pełne CI na dowolnej gałęzi uruchamia
  się ręcznie (`gh workflow run ci.yml --ref <gałąź>`), tylko przy rzeczywistej potrzebie albo na polecenie
  właściciela. PR do `develop`, także epiku, ma tylko `quick` i jego zielony wynik wystarcza do merge'a.
- Po merge'u do `develop` nic nie biegnie. Po merge'u do `main` biegnie tylko wdrożenie (`deploy.yml`): `main` przyjmuje
  wyłącznie PR z zielonym pełnym CI, więc testy nie biegną drugi raz.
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
| robocze, `epic/*` | commity i pushe (bez PR-ów do `epic/*`) | dowolna | brak |
| `develop` | PR epiku albo samodzielnej zmiany; PR synchronizacji z `main` po hotfixie | squash; merge commit tylko dla synchronizacji | `quick` (gałąź nie musi być aktualna względem `develop`) |
| `promote/<data>` | nic: commit `develop` z domergowanym czubkiem `main` (D1) | | |
| `main` (domyślna, źródło wdrożeń) | PR z `promote/*`; PR hotfixu | merge commit; squash tylko dla hotfixu | `checks`, `e2e`, gałąź aktualna względem `main` |

Rulesety są w `tools/rulesets/` (test struktury: `test_rulesets.py`); na GitHubie zakłada i zmienia je wyłącznie
właściciel (`docs/features/agent-security/spec.md`, R8).

## Decyzje

**D1. Kandydat do `main` jest zamrożonym commitem `develop`.** Gałąź `promote/<data>` to commit `develop`
z domergowanym czubkiem `main` (sekcja „Promocja”): jej drzewo jest drzewem tego commita `develop` i nikt do niej nie
commituje. `develop` przyjmuje w tym czasie kolejne zmiany i nie unieważnia trwającej weryfikacji. Poprawka regresji trafia zawsze do `develop`, po niej
powstaje nowy kandydat. Odrzucone: poprawki na kandydacie (wymagają synchronizacji wstecz).

**D2. Historia epików zostaje na `main`.** Epik wchodzi do `develop` squashem (jeden commit na epik), kandydat wchodzi
do `main` merge commitem. `git log --first-parent main` pokazuje promocje, `git log main` commity epików; winnego
regresji szuka się wśród kilku commitów. Odrzucone: squash promocji (gubi historię i rozjeżdża gałęzie).

**D5. Wymagany check istnieje tylko tam, gdzie testy naprawdę biegły.** GitHub liczy job pominięty warunkiem `if`
jako spełniony wymagany check, a wynik checku należy do commita, nie do PR. Dlatego `quick` jest osobnym workflowem
(`quick.yml`), a `checks` i `e2e` są w `ci.yml`, który nie biegnie dla PR do `develop`. Job nosi nazwę wymaganego checku
tylko w przebiegu, w którym jego testy biegły albo w którym raportuje błąd; w pozostałych (szkic PR do `develop`)
wykonuje się pod inną nazwą i niczego nie sprawdza (nie jest pomijany, bo nazwa
pominiętego joba z wyrażeniem nie jest udokumentowana). Skutki:

- PR do `develop` nie ma na commicie checków `checks` ani `e2e`, więc zmiana bazy takiego PR na `main` nie spełnia
  wymagań `main`. Zmiana bazy nie uruchamia przebiegu; uruchamia go kolejny push albo zamknięcie i ponowne otwarcie PR.
- Na szkicu PR do `develop` testy nie biegną i check `quick` nie powstaje, więc szkicu nie da się zmergować;
  `gh pr ready` uruchamia właściwy przebieg. Sesja otwiera PR do `develop` po zakończeniu pracy (implementacja,
  testy, przegląd, poprawki), od razu jako gotowy, i czeka na `quick` raz: na commit, który idzie do merge'a.
  Kolejne poprawki pushuje jednym wsadem; każdy push do gotowego PR anuluje poprzedni przebieg (`concurrency`).
- PR w konflikcie z bazą nie dostaje przebiegu, a przebieg rozpoczęty przed konfliktem sprawdza merge, którego już
  nie ma. `.github/scripts/ci-wait.sh <sha>` sprawdza stan PR-a tego repozytorium z tą głową (PR z forka
  może mieć tę samą głowę, ale nie zatrzymuje czekania) przy każdym odczycie, przed rejestracją
  przebiegu i w jego trakcie: przy `CONFLICTING` anuluje niezakończone przebiegi commitów tego PR-a i kończy kodem 5. Sesja rozwiązuje
  konflikt na tej samej gałęzi (`git merge origin/develop`), kończy poprawki, pushuje i dopiero wtedy czeka; nowego
  PR-a nie otwiera. Kody skryptu: 0 sukces, 1 inny wynik, 2 złe użycie, 3 brak przebiegu w czasie oczekiwania, 4 błąd
  `gh`, 5 konflikt.

**D6. `main` wymaga gałęzi aktualnej względem bazy, `develop` nie.** PR do `develop` wchodzi po zielonym `quick` bez
aktualizacji gałęzi, gdy w międzyczasie wszedł inny PR: bez konfliktu nie ma kolejnego przebiegu `quick` ani wyścigu
z innymi merge'ami. Kompromis: drzewo commita `develop` nie musiało przejść `quick`, więc dwa niezależnie zielone PR-y
mogą razem zepsuć gałąź; wyjdzie to w `quick` następnego PR-a (biegnie na połączeniu z aktualnym `develop`) albo
w pełnym CI kandydata, a naprawa idzie zwykłym PR-em („Zepsuty `develop`”). Na `main` wymóg robi z każdej zmiany `main` w trakcie weryfikacji
kandydata (hotfix, wcześniejsza promocja) unieważnienie weryfikacji: PR nie da się zmergować, dopóki jego głowa nie
zawiera czubka `main`, a wynik pełnego CI dotyczy połączenia głowy z `main`, więc po zmianie bazy jest nieaktualny.
Kandydat spełnia wymóg sam: przy tworzeniu dostaje merge commit z czubkiem `main` (D1). Po promocji ten merge nie
wnosi treści, bo drzewo `main` jest drzewem wcześniejszego commita `develop`, więc promocja nie wymaga PR-a
synchronizacji do `develop`. Treść spoza `develop` wnosi do `main` tylko hotfix: po nim synchronizacja (sekcja „Hotfix
i synchronizacja”), a utworzenie kandydata sprawdza, że jej nie brakuje. Zmiana `main` w trakcie weryfikacji: nowy
kandydat, nowe pełne CI. Odrzucone: PR synchronizacji po każdej promocji (pusty PR i jedno czekanie na `quick` na
promocję), wymóg aktualności na
`develop` (każdy merge innego PR-a wymagał aktualizacji gałęzi i ponownego `quick`).

**D7. Gałąź domyślna zostaje `main`.** Push do niej uruchamia `deploy.yml`, a słowa `Closes #N`
zamykają zgłoszenie przy promocji, czyli gdy zmiana jest wydana. PR otwiera się z `--base develop`.

**D8. Poza standardowym CI:** pełne testy generatora danych demo tylko na żądanie (`demo-data.yml`; standardowe CI ma
ich smoke), Lighthouse w pełnym CI i na żądanie (`store-checks.yml`), skan podatności obrazów Trivy co tydzień
i na żądanie (`image-scan.yml`, nie jest wymaganym checkiem; `infra/k8s/README.md`, sekcja 7). `make -C infra/k8s check` biegnie
w poziomie 2 przy zmianie `infra/k8s/**`, `.github/workflows/**`, `.github/actions/**` albo `infra/docker-compose.yml`.

## Promocja

Wykonuje ją zwykła sesja na polecenie właściciela albo sesja w trybie nocnym (`docs/features/night-mode/spec.md`), która
w kroku 4 merguje sama; przy aktywnej pracy co najmniej raz dziennie, bo mały wsad to tania
diagnoza.

1. Kandydat, w czystym drzewie roboczym:

   ```bash
   git fetch origin
   git switch --detach origin/develop
   git merge --no-ff origin/main -m "Merge main into promote/<data>" \
     && git diff --quiet origin/develop HEAD \
     && git push origin HEAD:refs/heads/promote/<data>
   ```

   Merge daje kandydatowi czubek `main` (D6); gdy `develop` już go zawiera, nic nie dodaje. Kandydat jest wypychany
   tylko po udanym merge'u i przy drzewie równym `develop`. Konflikt albo różnica drzew (`git diff` kończy się kodem
   1) znaczy, że `main` ma hotfix, którego nie ma w `develop`: po konflikcie `git merge --abort`, najpierw
   synchronizacja (niżej). Na koniec `git switch -`.
2. `gh pr create --base main --head promote/<data>`.
3. Pełne CI na PR; sesja czeka skryptem `.github/scripts/ci-wait.sh <sha>`. Jeśli w tym czasie zmieni się `main`,
   weryfikacja jest nieaktualna: sesja zamyka PR i tworzy nowego kandydata.
4. Zielone: powiadomienie „gotowe do merge'a”. Na polecenie właściciela wskazujące PR:
   `gh pr merge <nr> --merge --delete-branch`.
5. Push na `main` uruchamia wdrożenie (`docs/features/deploy/spec.md`); sesja czeka na jego wynik.

Merge commity promocji zostają tylko w historii `main`, więc GitHub pokazuje `develop` jako gałąź „za `main`”: to nie
jest brak synchronizacji, dopóki `git diff --quiet origin/main <commit develop kandydata>` kończy się kodem 0.

## Czerwony kandydat

| Krok | Reguła |
|---|---|
| Powtórka | jedno `gh run rerun --failed`. Pada drugi raz: regresja |
| Test przeszedł po powtórce | nie jest przez to nieszkodliwy. Ten sam commit raz czerwony, raz zielony to dowód niestabilności: sesja zakłada zgłoszenie z etykietą `flaky` (test, oba przebiegi, komunikat). Bez takiego dowodu czerwony test jest regresją, nie `flaky`. Jeśli test dotyczy obszaru zmienionego w tym wsadzie, jest podejrzeniem regresji: przed merge'em sesja wyjaśnia przyczynę (kod wsadu, powtórzenie testu lokalnie) i podaje ją właścicielowi razem z prośbą o merge. Test, który ma już otwarte zgłoszenie `flaky`, wymaga naprawy przyczyny, nie kolejnej powtórki. Testu nie osłabia się ani nie pomija |
| Który epik | `git log --first-parent main..promote/<data>` daje listę epików; padający test zwykle wskazuje obszar |
| `git bisect` | gdy test nie wskazuje epiku: po commitach pierwszego rodzica, z padającym testem uruchamianym lokalnie |
| Poprawić czy wycofać | przyczyna oczywista i mała: poprawka przez PR do `develop`. Inaczej revert commita epiku przez PR do `develop` i naprawa w gałęzi epiku |
| Kto naprawia | sesja promocji, gdy poprawka jest mała; inaczej zgłoszenie z etykietą `integration-regression` (przebieg, test, commit epiku), które właściciel przekazuje sesji epiku |
| Dalej | nowy kandydat z aktualnego `develop`; stary PR zamknięty, gałąź `promote/*` usunięta |

Praca w `develop` trwa w tym czasie bez przerwy: `quick` nie zależy od stanu kandydata.

## Hotfix i synchronizacja

Po hotfixie `develop` dostaje czubek `main`, bo hotfix wnosi treść, której `develop` nie ma; promocja synchronizacji
nie wymaga (D6). PR aktualizacji bezpieczeństwa Dependabota (alert) GitHub otwiera zawsze do `main`: to hotfix, więc przechodzi pełne CI, po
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

PR dostaje `quick` (drzewo jest drzewem `develop` z hotfixem) i wchodzi merge commitem, na polecenie
właściciela jak każdy merge.

- Hotfix: gałąź z `main`, PR do `main` z pełnym CI, squash (awaryjnie merge z bypassem użytkownika). Zaraz potem
  synchronizacja. Trwający kandydat jest po hotfixie nieaktualny (D6): nowy kandydat po synchronizacji.
- Zepsuty `develop`: revert ostatniej zmiany przez PR, naprawa w gałęzi autora.

## Czasy i raport

Job `ci-report` zapisuje w podsumowaniu pełnego przebiegu czasy jobów i kroków oraz porównanie z medianą ostatnich pełnych
przebiegów `main`; czas z pojedynczego przebiegu na wspólnych runnerach nie jest pomiarem wydajności. Jest to
(`.github/scripts/ci-budget.py`, testy `test_ci_budget.sh`) niewymagany job z `needs: [checks, e2e]`
i `if: always()`, tylko w pełnym CI; nie wpływa na `checks` ani `e2e`, a przekroczony budżet jest tylko ostrzeżeniem. Dane bierze z GitHub
Actions API (czasy jobów bieżącego przebiegu i ostatnich 10 pełnych przebiegów `main`) i z `ci-timings`; budżety są
w `.github/ci-budget.json`, zmienia je tylko właściciel, a agent ich nie podnosi. Bramki blokującej nie ma.

## Zestawy poza standardowym CI

- **Pełne testy generatora demo-data** (zestawy `demo-data` i `demo-data-orders`) nie biegną w standardowym CI, tylko na żądanie (`demo-data.yml`, `workflow_dispatch`). Standardowe CI uruchamia smoke (grupa
  `demo-data-smoke`). Workflow nie nazywa jobów `checks` ani `e2e`. Regresja generatora spoza smoke wychodzi dopiero przy
  ręcznym uruchomieniu (przyjęte ryzyko).
- **Lighthouse** biegnie w `store-checks.yml` (`workflow_call` z `ci.yml` w pełnym zakresie, od którego zależy
  `checks`, i `workflow_dispatch`), na stosie z buildem produkcyjnym. K6 smoke, trasy robots i sitemap, testy
  `init-env.sh` i audyty zależności zostają w standardowym CI.

## Wymagania i sprawdzenie

| # | Wymaganie | Czym sprawdzane |
|---|---|---|
| C1 | `quick.yml` ma jedno zadanie, które nie uruchamia stosu ani E2E | `infra/k8s/tests/test_ci_workflow.py` |
| C2 | `quick` jest zielone tylko, gdy każde zadanie planu skończyło się sukcesem; na szkicu nie istnieje | test workflowu z próbami obejścia; pierwszy PR do `develop` |
| C3 | Poza przebiegiem, w którym biegły ich testy, nie istnieje job o nazwie `checks`, `e2e` ani `quick`; zmiana bazy PR i push na `develop` nie uruchamiają workflowu | test workflowu z próbami obejścia |
| C4 | PR z `promote/*` biegnie w pełnym zakresie niezależnie od zmienionych plików | test workflowu |
| C8 | `deploy.yml` buduje obrazy, publikuje snapshot na `deploy-images` i czeka na `release` z `/health`; sekret `DEPLOY_KEY` tylko w środowisku „tylko `main`” | `infra/k8s/tests/test_deploy_workflow.py` z próbami obejścia |
| C9 | Rulesety: `develop` wymaga `quick` bez wymogu aktualnej gałęzi, jedynym aktorem bypass jest rola admin (R8 w `docs/features/agent-security/spec.md`); `main` wymaga `checks`, `e2e` i aktualnej gałęzi, metody `merge` i `squash` | `tools/rulesets/test_rulesets.py` z próbami osłabienia |
| C10 | Workflowy nie mają wyzwalacza dla `epic/*` (`ci.yml`: PR tylko do `main`, push tylko na `main`; `quick.yml`: PR tylko do `develop`); `epic/*` ma tylko ruleset zakazu usuwania i force-pusha, bez wymogu PR | `infra/k8s/tests/test_ci_workflow.py`, `tools/rulesets/test_rulesets.py` z próbami dodania wyzwalacza i checku |

## Do potwierdzenia na GitHubie

Potwierdzone na prawdziwych przebiegach: `quick` nie robi nic na szkicu (job `draft (no CI)`) i biegnie po `gh pr ready`;
PR do `develop` ma wynik `quick`.

Czeka na pierwszą promocję kandydatem z domergowanym `main`:

- PR takiego kandydata spełnia wymóg aktualności względem `main` bez synchronizacji (kolejność commitów i równość
  drzew sprawdzone na lokalnej kopii historii: trzy promocje z rzędu, hotfix bez synchronizacji, hotfix w konflikcie);
- próba czerwonego kandydata na gałęzi testowej (PR zamknięty bez merge'a).
