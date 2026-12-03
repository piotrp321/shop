# AGENT-SECURITY: zabezpieczenia agentów

Repozytorium jest publiczne, a agenty (sesje Claude Code, skille, subagenty) pracują bez nadzoru człowieka nad każdym
krokiem. Poza zdaniami w promptach i klasyfikatorem trybu auto chronią je zabezpieczenia techniczne: bramka pochodzenia
treści z GitHuba, bramka wdrożenia na produkcję (środowiska GitHub z zatwierdzeniem) i reguły merge'a z obejściem
dostępnym tylko przez workflow `merge-override`.

Agenty działają w uprawnieniach tokenu użytkownika i nie mają sandboxa systemowego. Zabezpieczenia poniżej ograniczają
to, co agent może pozyskać i zmienić w GitHubie, a zasady operacyjne (cele produkcyjne, zapisy w klastrze) są w `CLAUDE.md`.

Zakres: `tools/agent-security/github_trust.py`, `tools/rulesets/`, `.github/workflows/deploy.yml`,
`.github/workflows/merge-override.yml`, `.github/scripts/merge-override.sh`, `infra/k8s/tests/test_deploy_workflow.py`,
`infra/k8s/README.md` (środowiska, „Merge override”), `CLAUDE.md`, `docs/adr/agent-security.md`.

## Cel i zakres

- Treść z GitHuba od autora bez prawa zapisu do repozytorium (issue, tytuł, PR, komentarz) nie trafia do żadnego
  agenta; agent dostaje tylko numer, autora i link. Pochodzenie sprawdza skrypt, nie prompt (R1).
- Zakazu usuwania i force-pusha `main`, `develop` i `epic/*` ani wymogu PR do `epic/*` nie pomija nikt. Wymagane checki
  merge'a do `main` (`checks`, `e2e`) i do `develop` (`quick`) pomija tylko użytkownik: na stronie PR (bypass roli admina)
  albo workflowem `merge-override` po swoim zatwierdzeniu. Agent nie używa bypassu roli admina; zakaz jest zasadą
  w `CLAUDE.md` (R8).
- Wdrożenie na produkcję wymaga zatwierdzenia przez użytkownika; sekrety Actions poza `GITHUB_TOKEN` dostaje tylko kod
  z `main` (R5).
- Model zagrożeń i luki, których ta specyfikacja nie zamyka, są w `docs/adr/agent-security.md`.

## Decyzje użytkownika

- P1. Zaufany autor treści z GitHuba to konto z prawem zapisu do repozytorium (`write`, `maintain`, `admin`).
- P3. Wdrożenie na produkcję wymaga zatwierdzenia użytkownika w środowisku GitHub `production` (tylko gałąź `main`,
  „Prevent self-review” wyłączone, bo każde wdrożenie uruchamia konto użytkownika); każdy sekret Actions poza
  `GITHUB_TOKEN` jest sekretem środowiska dostępnego tylko z `main`.
- P5. Zgłoszenia zewnętrzne agenci i użytkownik widzą jako numer, autora i link; użytkownik, który chce się nimi zająć,
  przepisuje je we własne issue.
- P13. Użytkownik merguje PR do `main` i `develop` z pominięciem wymaganych checków na stronie PR: `main-merge`
  i `develop-merge` mają aktora `RepositoryRole` admin w trybie `pull_request`. Bypass nadaje się roli, nie tokenowi,
  więc dostają go też agenci z tokenem użytkownika; agentom zabrania go zasada w `CLAUDE.md` (bez wyjątku, także na
  polecenie użytkownika) i reguła `deny` dla `gh pr merge --admin` w `.claude/settings.json`. Drugim aktorem obu
  rulesetów jest GitHub App workflowu `merge-override`, z kluczem w sekrecie środowiska `merge-override` (tylko `main`,
  wymagane zatwierdzenie użytkownika, jak P3). `epic-merge` i rulesety zakazu usuwania i force-pusha (`main`, `develop`,
  `epic`) nie mają aktora bypass.

## Bramka pochodzenia treści (R1)

`tools/agent-security/github_trust.py` (Python 3.9+, biblioteka standardowa, `gh` jako jedyne narzędzie) to jedyne miejsce,
w którym skrypty i skille pobierają treść issues, PR i komentarzy dla agentów.

- Zaufany autor (P1) to konto z uprawnieniem `admin`, `maintain` albo `write` do repozytorium, z którego pochodzi treść:
  `gh api repos/<repo>/collaborators/<login>/permission` (`role_name` `admin`, `maintain` albo `write`, a starsze pole
  `permission` `admin` albo `write`). `404` (brak dostępu), `read`, `triage`, inne role, konta botów (`is_bot`, login
  `…[bot]` albo `app/…`), konta usunięte (`ghost`), brak autora i login, który nie jest loginem GitHuba, są niezaufane
  (boty, `ghost` i błędne loginy bez zapytania o uprawnienia). Wynik dla loginu jest zapamiętany na czas jednego wywołania.
- Rekord niezaufany ma tylko `number`, `author`, `url` i `trusted: false`; bez tytułu, treści, etykiet i komentarzy.
  Rekord zaufany ma pola jak w `gh` i `trusted: true`. Rekord komentarza ma `author`, `url` i `trusted`, a zaufany także
  `body` i `createdAt`.
- Komentarze issue są oceniane każdy osobno, po autorze komentarza. Treść issue zaufanego autora jest zaufana (edytować ją
  może tylko autor albo konto z prawem zapisu). Polecenie `comments` nie ocenia samego issue: zaufane komentarze wracają
  z treścią także pod issue niezaufanego autora. Komentarze review PR nie są pobierane.
- Błąd `gh` (sieć, limit API, odpowiedź inna niż `200`/`404`) kończy wywołanie kodem 1 i komunikatem na stderr, bez wyniku
  na stdout; bramka nigdy nie przepuszcza treści, gdy nie zna uprawnień. Błąd wywołania (kod 2) też nie wypisuje wyniku.
- Interfejs: podkomendy `issues` (`--state`, `--label`, `--limit`, `--json`), `issue <nr>`, `prs` (`--state`, `--base`,
  `--head`, `--limit`, `--json`), `comments <nr>`, każda z `--repo` (domyślnie `piotrp321/shop`), wynik JSON w jednej linii
  na stdout; moduł do importu w skryptach Pythona (klasa `Gate`).
- Miejsca używające bramki: sesja, skille (`qa`, `ui`, `debugging`), agent `verifier`. Bezpośrednie `gh … --json body,title,comments`
  w miejscach, które podają treść agentom, jest błędem.

## Operacje produkcyjne (R5)

- `deploy.yml`: job `deploy` (jedyny, który używa `DEPLOY_KEY`) ma `environment: production`; środowisko wymaga zatwierdzenia
  przez użytkownika i przyjmuje tylko gałąź `main` (P3). `DEPLOY_KEY` jest sekretem środowiska; sekret repozytorium o tej
  nazwie użytkownik usuwa po merge'u (runbook). Zmiana workflowu usuwająca środowisko traci dostęp do `DEPLOY_KEY`.
- Każdy workflow: każde wyrażenie z kontekstem `secrets` innym niż `secrets.GITHUB_TOKEN` (także `env:` na poziomie
  workflowu, `secrets['X']`, `toJSON(secrets)`, `secrets: inherit` w wywołaniu workflowu wielokrotnego użytku) jest tylko
  w jobie ze środowiskiem z polityką „tylko `main`” (`production`, `sentry`, `merge-override` albo inne, opisane w runbooku);
  na poziomie workflowu i w `secrets: inherit` jest zabronione. Test w `infra/k8s/tests/test_deploy_workflow.py` obejmuje
  wszystkie pliki `.github/workflows/*.yml`, z przypadkami obejścia jako atrapami, które muszą nie przejść. Środowiska
  z polityką „tylko `main`” wymienia stała `MAIN_ONLY_ENVIRONMENTS` testu; kolejny sekret stosuje tę zasadę: środowisko
  bez zatwierdzenia, tylko `main`, wpis w stałej i w runbooku. Środowisko `production` ma tylko job `deploy`.
- Cele `infra/k8s`, które zapisują albo montują `KUBE_DIR` (kubeconfig produkcji), działają wyłącznie po zgodzie użytkownika
  w rozmowie, która nazywa operację i host (`CLAUDE.md`); cel nie sprawdza procesów agentów. `kubeconfig` zapisuje
  `KUBE_DIR` poza repozytorium (sprawdzenie w `infra/k8s/scripts/kubeconfig.sh`, bez rejestru katalogów). Potwierdzenie
  `tak` zostaje na stdin.
- Runbook: `KUBE_DIR` tworzony na operację (`mktemp -d`) i usuwany po niej. Zatwierdzanie wdrożeń w GitHubie (także w
  aplikacji mobilnej). Przebieg czekający na zatwierdzenie blokuje nowsze (`concurrency` dla `main`), więc odrzucenie
  starszego przepuszcza najnowszy, a niezatwierdzony wygasa po 30 dniach.

## Merge i obejście (R8)

Rulesety `main`, `develop` i `epic` dzielą się po dwa: zakaz usuwania i force-pusha osobno od wymagań merge'a. Aktora
bypass mają tylko `main-merge` i `develop-merge`:

| Plik w `tools/rulesets/` | Wzorzec | Reguły | Aktor bypass |
|---|---|---|---|
| `main.json` | `~DEFAULT_BRANCH` | `deletion`, `non_fast_forward` | brak |
| `main-merge.json` | jak `main` | `pull_request` i `required_status_checks` (`checks`, `e2e`) | GitHub App workflowu `merge-override` (`Integration`) i rola admin (`RepositoryRole` 5), oba w trybie `pull_request` |
| `develop.json` | `refs/heads/develop` | `deletion`, `non_fast_forward` | brak |
| `develop-merge.json` | `refs/heads/develop` | `pull_request` (squash albo merge commit) i `required_status_checks` (`quick`, tylko od GitHub Actions, bez wymogu aktualnej gałęzi) | GitHub App workflowu `merge-override` (`Integration`) i rola admin (`RepositoryRole` 5), oba w trybie `pull_request` |
| `epic.json` | `refs/heads/epic/*` | `deletion`, `non_fast_forward` | brak |
| `epic-merge.json` | `refs/heads/epic/*` | `pull_request` (squash albo merge commit), bez wymaganych checków (epik jest weryfikowany lokalnie i przy wejściu do `develop`) | brak |

- Pliki są zgodne z rulesetami w GitHubie (`gh api repos/piotrp321/shop/rulesets/<id>`); zmiana pliku wymaga aktualizacji
  rulesetu przez użytkownika.
- Nikt nie wypchnie zmian bezpośrednio na `main` ani `develop` (tryb `pull_request` obu aktorów). Użytkownik może
  zmergować PR z niezielonymi wymaganymi checkami na stronie PR: „Merge without waiting for requirements to be met
  (bypass rules)”; `current_user_can_bypass` rulesetów merge'a to `pull_requests_only`. Agent tej opcji nie używa
  (`CLAUDE.md`): czerwone CI naprawia kolejnym commitem w PR, a obejście zostawia użytkownikowi albo workflowowi
  `merge-override` na jego wyraźne polecenie.
- **Obejście: workflow `.github/workflows/merge-override.yml`** (skrypt `.github/scripts/merge-override.sh`). Merguje jeden
  PR do `main` albo `develop` mimo niezielonych wymaganych checków (awaria CI albo GitHuba, pilna poprawka). Start tylko
  ręczny (`workflow_dispatch` na `main`: `gh workflow run` albo formularz Actions → Merge override → Run workflow)
  z wejściami `pr`, `base` (lista: `main` albo `develop`), `sha` (pełny SHA głowy PR) i `reason`.
  - Job `validate` (bez środowiska i sekretu) sprawdza: PR otwarty, nie szkic, baza równa `base`, gałąź w tym repozytorium
    (nie fork), głowa równa `sha`, a wymagane checki bazy (`main`: `checks` i `e2e`; `develop`: `quick`) nie są wszystkie
    zielone (taki PR merguje się zwykłą drogą). Stan wymaganych checków, bazę, autora, tytuł i powód zapisuje
    w podsumowaniu przebiegu. Odmowa kończy przebieg przed prośbą o zatwierdzenie.
  - Job `merge` czeka w środowisku `merge-override` (wymagane zatwierdzenie użytkownika, „Prevent self-review” wyłączone,
    polityka gałęzi „tylko `main`”). Po zatwierdzeniu sprawdza PR jeszcze raz, pobiera token instalacji App (akcja
    `actions/create-github-app-token`; identyfikator klienta w zmiennej środowiska `MERGE_APP_CLIENT_ID`, klucz w sekrecie
    środowiska `MERGE_APP_PRIVATE_KEY`), merguje z warunkiem zgodności SHA głowy (kandydat `promote/*` do `main` i synchronizacja `sync/*` do
    `develop` merge commitem, jak zwykły merge tych PR, pozostałe squashem), usuwa gałąź i dodaje w PR komentarz
    z linkiem do przebiegu, stanem checków i powodem.
  - Push do PR po uruchomieniu, zmiana bazy (także między `main` a `develop`) albo powrót do szkicu: nic nie jest mergowane. Odmowa GitHuba (konflikt, brak
    bypassu): błąd, PR bez zmian. Nieudane usunięcie gałęzi albo komentarz po merge'u: ostrzeżenie.
  - Tytuł przebiegu podaje numer PR, bazę i SHA. Powód to jedna linia bez znaków sterujących, do 1000 bajtów; w podsumowaniu
    i komentarzu powód i tytuł PR mają wyescapowany markdown. Przebiegi dla tego samego PR nie anulują się ani nie blokują:
    każdy jest przypięty do swojego SHA, a zatwierdzony jako drugi kończy się odmową.
  - Workflow nie pobiera ani nie wykonuje kodu z PR (skrypt z `main`, tylko wywołania API). Wejścia trafiają do skryptu przez
    `env`, nigdy przez wyrażenie w treści polecenia. Merge robi token App, nie `GITHUB_TOKEN`, więc push na `main` uruchamia CI `main` (push na `develop` nie ma CI).
  - Tryb `pull_request` aktora pozwala ominąć reguły tylko przy merge'u PR, nie przy bezpośrednim pushu. App ma uprawnienia
    Contents RW, Pull requests RW i Workflows RW i jest zainstalowana tylko na `piotrp321/shop`. Jej klucz pozwala zmergować
    dowolny PR z pominięciem checków, więc leży wyłącznie w sekrecie środowiska.
  - Uruchamia użytkownik albo główna sesja na jego wyraźne polecenie w rozmowie, które wskazuje PR i mówi o pominięciu CI.
    Zatwierdza wyłącznie użytkownik. Agent nie zatwierdza środowiska `merge-override` ani nie dodaje aktora bypass; to chroni
    zasada w `CLAUDE.md`, bo sesja z tokenem użytkownika technicznie mogłaby kliknąć zatwierdzenie.
  - Dla użytkownika workflow jest drogą bez strony PR (np. z telefonu przez formularz); zwykle wystarcza merge z bypassem
    na stronie PR.
- Testy: `tools/rulesets/test_rulesets.py` sprawdza, że rulesety bez reguł merge'a mają `deletion` i `non_fast_forward`,
  rulesety merge'a ich nie mają; `main`, `develop`, `epic` i `epic-merge` mają puste `bypass_actors`, a `main-merge`
  i `develop-merge` dokładnie dwóch aktorów w tej kolejności: `Integration` o identyfikatorze App i `RepositoryRole` 5
  (admin), oba w trybie `pull_request`. Test łapie próby osłabienia (inny identyfikator App, inna rola, inny typ aktora,
  tryb `always` albo `exempt`, trzeci aktor, brak któregoś z dwóch w `main-merge` albo `develop-merge`, aktor
  w `epic-merge` albo w `develop`, brak `checks`, `e2e` albo `quick`). `infra/k8s/tests/test_deploy_workflow.py` (`MergeOverride`): jedyny wyzwalacz to `workflow_dispatch`, klucz App
  czyta jeden krok jobu `merge`, token App trafia tylko do skryptu, żaden skrypt nie zawiera wyrażenia, checkout nie wskazuje
  innego refa. `ApprovalEnvironments` pilnuje, że środowisko `merge-override` używa tylko job `merge` tego workflowu, a
  `production` tylko job `deploy` w `deploy.yml`. Skrypt ma testy z atrapą `gh` (`.github/scripts/test_merge_override.sh`).
- Zakładanie i aktualizacja (pozycja użytkownika, wymaga admina repozytorium; najpierw rulesety merge'a, potem pary):
  `gh api repos/piotrp321/shop/rulesets -X POST --input tools/rulesets/<plik>.json` albo `-X PUT
  repos/piotrp321/shop/rulesets/<id>` dla istniejącego. GitHub App i środowisko `merge-override`: runbook
  `infra/k8s/README.md` („Merge override”).

## Wymagane przed startem

- Środowisko GitHub `production` (P3): wymagane zatwierdzenie przez użytkownika, „Prevent self-review” wyłączone, polityka
  gałęzi wdrożenia „tylko `main`”, sekret środowiska `DEPLOY_KEY`. Źródło: użytkownik (Settings → Environments).
- Środowisko GitHub `sentry` (R5): polityka gałęzi „tylko `main`”, bez wymaganego zatwierdzenia, sekret środowiska
  `SENTRY_AUTH_TOKEN` (job `images` ma `environment: sentry`). Źródło: użytkownik (runbook `infra/k8s/README.md`).
- Rulesety z R8 w GitHubie zgodne z `tools/rulesets/`: `main`, `develop`, `epic` i `epic-merge` bez aktora bypass,
  `main-merge` i `develop-merge` z dwoma aktorami: GitHub App workflowu `merge-override` i rola Repository admin. Źródło: użytkownik (wymaga uprawnień admina repozytorium).
- GitHub App workflowu `merge-override` (Contents RW, Pull requests RW, Workflows RW; instalacja tylko na `piotrp321/shop`)
  i środowisko GitHub `merge-override`: wymagane zatwierdzenie przez użytkownika, „Prevent self-review” wyłączone, polityka
  gałęzi „tylko `main`”, sekret środowiska `MERGE_APP_PRIVATE_KEY`, zmienna środowiska `MERGE_APP_CLIENT_ID`. Źródło:
  użytkownik (runbook `infra/k8s/README.md`, „Merge override”).

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| `gh` w bramce zwraca błąd albo limit API | wywołanie kończy się błędem; wołający zgłasza błąd, bez treści |
| Autor issue zmienił login albo usunął konto (`ghost`) | rekord niezaufany |
| Wdrożenie czeka na zatwierdzenie | GitHub pokazuje oczekujące wdrożenie; użytkownik zatwierdza w GitHubie |
| Ruleset `main-merge`, `develop-merge` albo `epic-merge` nie jest założony | merge nie jest wymuszony; użytkownik zakłada rulesety (R8) |
| PR do `main` albo `develop` z czerwonym CI | zwykły merge jest zablokowany; agent naprawia kolejnym commitem w PR; użytkownik może zmergować z bypassem na stronie PR albo workflowem `merge-override` (R8) |
| Workflow `merge-override`: złe wejście, PR zamknięty, szkic, inna baza, fork, inny SHA głowy albo zielone checki | job `validate` kończy się błędem z przyczyną przed prośbą o zatwierdzenie; nic nie jest mergowane |
| Workflow `merge-override`: brak zatwierdzenia, odrzucenie, push do PR po uruchomieniu albo odmowa GitHuba przy merge'u | PR bez zmian; job `merge` kończy się błędem z odpowiedzią GitHuba albo nie startuje |

## Kryteria akceptacji

1. Bramka: dla autora z `write`/`maintain`/`admin` rekord pełny, dla `read`, `triage`, `404`, bota i `ghost` tylko `number`,
   `author`, `url`, `trusted: false`; komentarze oceniane osobno; błąd API kończy się kodem różnym od 0 bez wyniku. Testy
   z atrapą `gh` (`tools/agent-security/test_github_trust.py`).
2. Sesje, skille i `verifier` pobierają treść z GitHuba tylko przez bramkę (zasada w głównym `CLAUDE.md`).
3. Workflowy: test potwierdza `environment: production` w jobie `deploy` i brak kontekstu `secrets` poza `secrets.GITHUB_TOKEN`
   w jobach bez środowiska ograniczonego do `main`; test nie przechodzi na kopii `deploy.yml` bez środowiska ani na atrapach
   z `env:` workflowu, `secrets['X']`, `toJSON(secrets)` i `secrets: inherit`.
4. Rulesety (R8): test struktury `tools/rulesets/test_rulesets.py` przechodzi. Odbiór: `current_user_can_bypass` z tokenem
   użytkownika to `never` w `epic-merge` i `pull_requests_only` w `main-merge` i `develop-merge`, a `bypass_actors`
   w GitHubie jest puste w `epic-merge` i równe GitHub App workflowu `merge-override` i roli admin w `main-merge`
   i `develop-merge`; wynik w raporcie odbioru.
5. Obejście (R8): testy skryptu `merge-override.sh` z atrapą `gh` i test workflowu przechodzą. Odbiór przy pierwszym użyciu: PR
   z niezielonymi wymaganymi checkami zostaje zmergowany dopiero po zatwierdzeniu użytkownika, z komentarzem (do `main` z uruchomionym CI
   `main`); uruchomienie z błędnym SHA albo złą bazą kończy się w `validate`.

## Ryzyka

- Koszt zatwierdzania: każde uruchomienie `deploy.yml` na `main` wymaga czynności użytkownika w GitHubie.
- PR z czerwonym CI z przyczyn zewnętrznych (awaria GitHuba, rejestru) czeka na zielony przebieg także u użytkownika; zwykłą
  drogą jest ponowienie CI albo poprawka w PR. Workflow `merge-override` jest na przypadki, w których to nie wystarcza; wymaga
  powodu i zostawia komentarz w PR.
- Klucz GitHub App workflowu `merge-override` pozwala zmergować dowolny PR do `main` albo `develop` z pominięciem checków. Leży tylko w sekrecie
  środowiska `merge-override`; test workflowów nie dopuszcza tego środowiska w żadnym innym jobie. Wyciek: runbook
  `infra/k8s/README.md` („Merge override”).
- Działanie obejścia na GitHubie (App jako aktor bypass w repozytorium konta osobistego) potwierdza dopiero odbiór przy
  pierwszym użyciu (kryterium 5).
- Brak sandboxa: agent z tokenem użytkownika może zmienić pliki lokalnie i wysłać je w sieć; te ryzyka pokrywają zasady w `CLAUDE.md`
  i przegląd PR, nie ta specyfikacja. Pełna izolacja agentów nie jest w zakresie.
