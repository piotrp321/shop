# AGENT-SECURITY: zabezpieczenia agentów

Repozytorium jest publiczne, a agenty (sesje Claude Code, skille, subagenty) pracują bez nadzoru człowieka nad każdym
krokiem. Poza zdaniami w promptach i klasyfikatorem trybu auto chronią je zabezpieczenia techniczne: bramka pochodzenia
treści z GitHuba, bramka wdrożenia na produkcję (środowiska GitHub z zatwierdzeniem) i reguły merge'a z obejściem
z bypassem dla użytkownika.

Agenty działają w uprawnieniach tokenu użytkownika i nie mają sandboxa systemowego. Zabezpieczenia poniżej ograniczają
to, co agent może pozyskać i zmienić w GitHubie, a zasady operacyjne (cele produkcyjne, zapisy w klastrze) są w `CLAUDE.md`.

Zakres: `tools/agent-security/github_trust.py`, `tools/rulesets/`, `.github/workflows/deploy.yml`,
`infra/k8s/tests/test_deploy_workflow.py`, `infra/k8s/README.md` (środowiska, rulesety), `CLAUDE.md`,
`.claude/settings.json`, `docs/adr/agent-security.md`.

## Cel i zakres

- Treść z GitHuba od autora bez prawa zapisu do repozytorium (issue, tytuł, PR, komentarz) nie trafia do żadnego
  agenta; agent dostaje tylko numer, autora i link. Pochodzenie sprawdza skrypt, nie prompt (R1).
- Zakazu usuwania i force-pusha `main`, `develop` i `epic/*` ani wymogu PR do `epic/*` nie pomija nikt. Wymagane checki
  merge'a do `main` (`checks`, `e2e`) i do `develop` (`quick`) pomija tylko użytkownik, na stronie PR (bypass roli admina). Agent nie używa bypassu
  roli admina; zakaz jest zasadą w `CLAUDE.md` (R8).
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
  polecenie użytkownika) i reguła `deny` dla `gh pr merge --admin` w `.claude/settings.json`. `epic-merge` i rulesety
  zakazu usuwania i force-pusha (`main`, `develop`, `epic`) nie mają aktora bypass.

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
  w jobie ze środowiskiem z polityką „tylko `main`” (`production`, `sentry` albo inne, opisane w runbooku);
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
| `main-merge.json` | jak `main` | `pull_request` i `required_status_checks` (`checks`, `e2e`) | rola admin (`RepositoryRole` 5), tryb `pull_request` |
| `develop.json` | `refs/heads/develop` | `deletion`, `non_fast_forward` | brak |
| `develop-merge.json` | `refs/heads/develop` | `pull_request` (squash albo merge commit) i `required_status_checks` (`quick`, tylko od GitHub Actions, bez wymogu aktualnej gałęzi) | rola admin (`RepositoryRole` 5), tryb `pull_request` |
| `epic.json` | `refs/heads/epic/*` | `deletion`, `non_fast_forward` | brak |
| `epic-merge.json` | `refs/heads/epic/*` | `pull_request` (squash albo merge commit), bez wymaganych checków (epik jest weryfikowany lokalnie i przy wejściu do `develop`) | brak |

- Pliki są zgodne z rulesetami w GitHubie (`gh api repos/piotrp321/shop/rulesets/<id>`); zmiana pliku wymaga aktualizacji
  rulesetu przez użytkownika.
- Nikt nie wypchnie zmian bezpośrednio na `main` ani `develop` (tryb `pull_request` aktora). Użytkownik może
  zmergować PR z niezielonymi wymaganymi checkami na stronie PR: „Merge without waiting for requirements to be met
  (bypass rules)”; `current_user_can_bypass` rulesetów merge'a to `pull_requests_only`. Agent tej opcji nie używa
  (`CLAUDE.md`): czerwone CI naprawia kolejnym commitem w PR, a obejście zostawia użytkownikowi.
- Testy: `tools/rulesets/test_rulesets.py` sprawdza, że rulesety bez reguł merge'a mają `deletion` i `non_fast_forward`,
  rulesety merge'a ich nie mają; `main`, `develop`, `epic` i `epic-merge` mają puste `bypass_actors`, a `main-merge`
  i `develop-merge` dokładnie jednego aktora: `RepositoryRole` 5 (admin) w trybie `pull_request`. Test łapie próby
  osłabienia (inna rola, App, inny typ aktora, tryb `always` albo `exempt`, drugi aktor, brak aktora w `main-merge`
  albo `develop-merge`, aktor w `epic-merge` albo w `develop`, brak `checks`, `e2e` albo `quick`). `infra/k8s/tests/test_deploy_workflow.py` (`ApprovalEnvironments`) pilnuje, że
  środowisko `production` używa tylko job `deploy` w `deploy.yml`.
- Zakładanie i aktualizacja (pozycja użytkownika, wymaga admina repozytorium; najpierw rulesety merge'a, potem pary):
  `gh api repos/piotrp321/shop/rulesets -X POST --input tools/rulesets/<plik>.json` albo `-X PUT
  repos/piotrp321/shop/rulesets/<id>` dla istniejącego (runbook `infra/k8s/README.md`, krok 6).

## Wymagane przed startem

- Środowisko GitHub `production` (P3): wymagane zatwierdzenie przez użytkownika, „Prevent self-review” wyłączone, polityka
  gałęzi wdrożenia „tylko `main`”, sekret środowiska `DEPLOY_KEY`. Źródło: użytkownik (Settings → Environments).
- Środowisko GitHub `sentry` (R5): polityka gałęzi „tylko `main`”, bez wymaganego zatwierdzenia, sekret środowiska
  `SENTRY_AUTH_TOKEN` (job `images` ma `environment: sentry`). Źródło: użytkownik (runbook `infra/k8s/README.md`).
- Rulesety z R8 w GitHubie zgodne z `tools/rulesets/`: `main`, `develop`, `epic` i `epic-merge` bez aktora bypass,
  `main-merge` i `develop-merge` z jednym aktorem: rola Repository admin. Źródło: użytkownik (wymaga uprawnień admina repozytorium).

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| `gh` w bramce zwraca błąd albo limit API | wywołanie kończy się błędem; wołający zgłasza błąd, bez treści |
| Autor issue zmienił login albo usunął konto (`ghost`) | rekord niezaufany |
| Wdrożenie czeka na zatwierdzenie | GitHub pokazuje oczekujące wdrożenie; użytkownik zatwierdza w GitHubie |
| Ruleset `main-merge`, `develop-merge` albo `epic-merge` nie jest założony | merge nie jest wymuszony; użytkownik zakłada rulesety (R8) |
| PR do `main` albo `develop` z czerwonym CI | zwykły merge jest zablokowany; agent naprawia kolejnym commitem w PR; użytkownik może zmergować z bypassem na stronie PR (R8) |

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
   w GitHubie jest puste w `epic-merge` i równe roli admin w `main-merge` i `develop-merge`; wynik w raporcie odbioru.

## Ryzyka

- Koszt zatwierdzania: każde uruchomienie `deploy.yml` na `main` wymaga czynności użytkownika w GitHubie.
- PR z czerwonym CI z przyczyn zewnętrznych (awaria GitHuba, rejestru) czeka na zielony przebieg; zwykłą drogą jest
  ponowienie CI albo poprawka w PR, a użytkownik może zmergować z bypassem na stronie PR.
- Bypass roli admina obejmuje też token agenta (ta sama tożsamość): przed agentem chroni zasada w `CLAUDE.md` i reguła
  `deny` dla `gh pr merge --admin`, nie GitHub (`docs/adr/agent-security.md`).
- Brak sandboxa: agent z tokenem użytkownika może zmienić pliki lokalnie i wysłać je w sieć; te ryzyka pokrywają zasady w `CLAUDE.md`
  i przegląd PR, nie ta specyfikacja. Pełna izolacja agentów nie jest w zakresie.
