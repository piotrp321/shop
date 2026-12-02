# AGENT-SECURITY: techniczne zabezpieczenia agentów

Krok 16 planu Agentic Software House. Repozytorium jest publiczne, a sesje Claude Code czytają treść z GitHuba
i działają z tokenem użytkownika. Poza zdaniami w promptach chronią je zabezpieczenia techniczne wynikające z modelu
zagrożeń: bramka pochodzenia treści z GitHuba, bramka wdrożenia na produkcję i rulesety merge'a.

Issues: #494
Zakres: `tools/agent-security`, `.github/workflows/deploy.yml`, `infra/k8s/tests`, `infra/k8s/README.md`, `infra/k8s/CLAUDE.md`, `CLAUDE.md`, `docs/adr/agentic-software-house.md`, `docs/features/deploy/spec.md`

## Cel i zakres

- Treść z GitHuba od autora bez prawa zapisu do repozytorium (issue, tytuł, PR, komentarz) nie trafia do żadnego
  agenta; agent dostaje tylko numer, autora i link. Pochodzenie sprawdza skrypt, nie prompt.
- Wymagań merge'a do `main` (PR, checki `checks` i `e2e`), do `develop` (PR, check `quick`) i `epic/*` (PR) ani zakazu usuwania i force-pusha nie pomija
  własnym tokenem nikt, także użytkownik: rola admin nie jest aktorem bypass. Merge do `main` z pominięciem checków
  robi tylko workflow `merge-override`, po zatwierdzeniu użytkownika (R8).
- Wdrożenie na produkcję wymaga zatwierdzenia przez użytkownika; sekrety Actions poza `GITHUB_TOKEN` dostaje tylko
  kod z `main`.
- Model zagrożeń trafia do ADR `docs/adr/agent-security.md`, razem z lukami, których zabezpieczenia świadomie nie
  zamykają.

## Decyzje użytkownika

Decyzje zatwierdzone przez użytkownika przy akceptacji specyfikacji.

- P1. Zaufany autor treści z GitHuba to konto z prawem zapisu do repozytorium (`write`, `maintain`, `admin`).
- P3. Wdrożenie na produkcję wymaga zatwierdzenia użytkownika w środowisku GitHub `production` (tylko gałąź `main`,
  „Prevent self-review” wyłączone, bo każde wdrożenie uruchamia konto użytkownika); każdy sekret Actions poza
  `GITHUB_TOKEN` jest sekretem środowiska dostępnego tylko z `main`.
- P5. Zgłoszenia zewnętrzne agenci i użytkownik widzą jako numer, autora i link; użytkownik, który chce się nimi zająć,
  przepisuje je we własne issue (bez nowego mechanizmu przejęcia).
- P7. Potwierdzenie `tak` celów `create-admin`, `restore`, `reinitialize` zostaje na stdin (bez `/dev/tty`).
- P13. Nikt, także użytkownik, nie zmerguje PR do `main` bez zielonych `checks` i `e2e` ani PR do `develop` bez
  zielonego `quick` własnym tokenem: rulesety merge'a (`main-merge`, `develop-merge`, `epic-merge`) i rulesety zakazu
  usuwania i force-pusha (`main`, `develop`, `epic`) nie mają aktora roli ani konta. Bypass nadaje się roli albo
  kontu, a sesje agentów działają z tokenem użytkownika: ruleset merge'a z aktorem `RepositoryRole` admin dałby
  bypass (`current_user_can_bypass` = `pull_requests_only`) każdej sesji. Bez takiego aktora token ma `never`. Przy
  jednej tożsamości bypass może więc mieć tylko osobny aktor, którego użycie zatwierdza użytkownik: GitHub App
  workflowu `merge-override` w `main-merge`, z kluczem w sekrecie środowiska `merge-override` (tylko `main`, wymagane
  zatwierdzenie użytkownika, jak P3). Użytkownik merguje nim wskazany PR do `main` z pominięciem checków (R8).

## Poza zakresem

- Evale prób prompt injection (krok 17) i bezpieczeństwo funkcji AI w sklepie (krok 20).
- Sandbox sesji Claude Code.
- Łańcuch dostaw (zależności npm i Composer, obrazy Dockera, wtyczki Claude Code).
- Zakres tokenu `gh` użytkownika w sesjach (dziś `repo`, `admin:public_key`, `gist`, `project`, `read:org`) i hasło
  do klucza `~/.ssh/id_rsa`: zalecenia w ADR, bez zmian w repo.
- Potwierdzenie celów serwera z terminala (`/dev/tty`): agent obchodzi je pseudoterminalem (`script`, `pty`), a
  zmiana psuje test dymny i selftest, które podają `tak` na stdin (P7).

## Wymagane przed startem

- Środowisko GitHub `production` (P3): wymagane zatwierdzenie przez użytkownika, „Prevent self-review” wyłączone,
  polityka gałęzi wdrożenia „tylko `main`”, sekret środowiska `DEPLOY_KEY`. Po co: job `deploy` czeka na
  zatwierdzenie i tylko w tym środowisku ma klucz (R5). Źródło: użytkownik: Settings → Environments. Sekret
  repozytorium `DEPLOY_KEY` użytkownik usuwa (runbook `infra/k8s/README.md`).
- Środowisko GitHub `sentry` (R5): polityka gałęzi „tylko `main`”, bez wymaganego zatwierdzenia, sekret środowiska
  `SENTRY_AUTH_TOKEN` (job `images` ma `environment: sentry`). Sekret repozytorium o tej nazwie użytkownik usuwa.
  Źródło: użytkownik (runbook `infra/k8s/README.md`).
- Każdy kolejny sekret Actions poza `GITHUB_TOKEN`: środowisko GitHub z polityką gałęzi „tylko `main`” (bez
  zatwierdzenia, gdy ma działać bez niego) z sekretem środowiska i wpisem w `MAIN_ONLY_ENVIRONMENTS` testu
  workflowów (R5). Źródło: użytkownik (runbook).
- Rulesety z R8 w GitHubie zgodne z `tools/rulesets/` (aktualizacja przez `-X PUT` z plików): `main`, `epic`
  i `epic-merge` bez aktora bypass, `main-merge` z jednym aktorem, GitHub App workflowu `merge-override`. Po co:
  odbiór (kryterium 5). Źródło: użytkownik (wymaga uprawnień admina repozytorium).
- GitHub App workflowu `merge-override` (uprawnienia Contents RW, Pull requests RW, Workflows RW; instalacja tylko na
  `piotrp321/shop`) i środowisko GitHub `merge-override`: wymagane zatwierdzenie przez użytkownika, „Prevent
  self-review” wyłączone, polityka gałęzi „tylko `main`”, sekret środowiska `MERGE_APP_PRIVATE_KEY`, zmienna
  środowiska `MERGE_APP_CLIENT_ID`. Po co: job `merge` czeka na zatwierdzenie i tylko w tym środowisku ma klucz (R8).
  Źródło: użytkownik (runbook `infra/k8s/README.md`, „Merge override”).

## Model zagrożeń

**Aktywa.**

- A1 Produkcja: klucz SSH serwera `~/.ssh/shop`, kubeconfig klastra (`~/.kube/*` i `KUBE_DIR` operacji, cluster-admin),
  wdrożenie (`deploy.yml` uruchomiony przez `workflow_dispatch` na `main` sekretem `DEPLOY_KEY` przesuwa gałąź `deploy`).
- A2 GitHub: token `gh` użytkownika w Keychain (`repo`, `admin:public_key`, `gist`), klucz `~/.ssh/id_rsa` (git przez
  SSH do wszystkich repozytoriów), rulesety `main`, `main-merge`, `develop`, `develop-merge`, `epic`, `epic-merge`, `deploy`
  (merge do `main` tylko z zielonym `checks` i `e2e`, do `develop` z zielonym `quick`, R8), sekrety Actions
  (`DEPLOY_KEY`, `SENTRY_AUTH_TOKEN`), `GITHUB_TOKEN` workflowów.
- A3 Host: `~/.config/shop/demo-photos.env`, poświadczenia rejestrów Dockera (`credsStore: desktop`), Keychain,
  `~/.claude`, pliki innych projektów.
- A4 Sekrety lokalnego stosu (`.env.local` w worktree): generowane na stos, bez wartości poza nim; akceptowane.

**Strony.**

- S1 Każdy, kto może pisać w publicznym repozytorium: issues, tytuły, komentarze, PR z forków.
- S2 Treść spoza repozytorium czytana przez agenta w trakcie pracy: strony WWW, logi CI z wyjściem zależności.
- S3 Pomyłka agenta bez ataku.

**Drogi w zakresie** (każda z kryterium, które ją zamyka, i sprawdzeniem):

1. Treść issue, PR lub komentarza od S1 w danych sesji, skilli i agenta `verifier` → bramka pochodzenia (R1).
   Sprawdzenie: testy bramki z atrapą `gh`: treść autora bez prawa zapisu nie występuje w wyniku, są numer, autor
   i link.
2. Uruchomienie `deploy.yml` na `main` przez agenta (`workflow_dispatch` albo merge, a potem dispatch) uruchamia
   wdrożenie → job `deploy` w środowisku `production` z wymaganym zatwierdzeniem (R5). Sprawdzenie: test `deploy.yml`
   (`test_deploy_workflow.py`). Sesja z tokenem użytkownika może zatwierdzić wdrożenie (luka).
3. Workflow z gałęzi roboczej sięga po sekret Actions albo prosi o zatwierdzenie wdrożenia, które wygląda jak zwykłe
   → każdy sekret poza `GITHUB_TOKEN` jest sekretem środowiska z polityką gałęzi „tylko `main`” (P3, R5).
   Sprawdzenie: test workflowów (żaden job bez takiego środowiska nie używa `secrets.*` poza `GITHUB_TOKEN`)
   i ustawienie środowisk (pozycja użytkownika, runbook; test workflowu go nie widzi).
4. Merge z pominięciem wymagań rulesetu (`gh pr merge --admin`, REST albo GraphQL) do `main` albo `develop` bez
   zielonego CI → rola admin bez bypassu w rulesetach merge'a; jedyny aktor bypass to App, której klucz leży
   w środowisku `merge-override` z zatwierdzeniem użytkownika (R8, P13). Sprawdzenie: test struktury rulesetów
   z próbami dodania aktora, test workflowu `merge-override` i odbiór: `current_user_can_bypass` rulesetów
   `main-merge`, `develop-merge` i `epic-merge` z tokenem użytkownika to `never`, puste `bypass_actors`
   w `epic-merge` i wyłącznie App w `main-merge` w GitHubie.

**Luki, które zabezpieczenia świadomie zostawiają** (każda z powodem):

- Sesje nie mają sandboxa: ich Bash i narzędzia czytają sekrety hosta (A1–A3) i mogą wywołać `gh` z pominięciem
  bramki. Cele produkcyjne `infra/k8s` uruchamiają tylko po zgodzie użytkownika (zasada w `CLAUDE.md`): granica
  promptu.
- Sesje mają token użytkownika z rolą admin, więc technicznie mogą zmergować PR z zielonym CI, zmienić rulesety
  (dodać aktora bypass) albo zatwierdzić wdrożenie lub merge z pominięciem checków (środowiska `production`
  i `merge-override`). Chroni zasada w `CLAUDE.md` (agent nie merguje bez polecenia, nie zmienia rulesetów i nie
  zatwierdza środowisk): granica promptu. Zamyka ją dopiero osobna tożsamość dla agentów, z której token użytkownika
  nie trafia do ich środowiska.
- Sesja może zmienić instrukcje procesu (`CLAUDE.md`, skille, agentów) w gałęzi; ogranicza to przegląd PR przez
  użytkownika.
- Logi CI i wyjście zależności czytane przez sesje nie przechodzą przez bramkę (treść z kodu repozytorium i jego
  zależności): granica promptu.
- `GITHUB_TOKEN` workflowu z gałęzi roboczej (Workflows RW) może dostać `packages: write` i wypchnąć obraz do GHCR.
  Wdrożenie bierze obraz pod tagiem SHA commita `main`, którego przed merge'em nie da się poznać (squash), więc
  podmiana wymaga zgadnięcia SHA; test pliku workflowu nie zatrzyma workflowu, który już działa na gałęzi. Opis w ADR.
- Binarka Claude Code i wtyczki z `~/.claude/plugins` są zaufane (łańcuch dostaw).
- Przejęcie GitHuba, Anthropic, Dockera, macOS albo hosta; złośliwa wtyczka Claude Code.

## Rozwiązanie

### R1. Bramka pochodzenia treści z GitHuba

`tools/agent-security/github_trust.py` (Python 3.9+, biblioteka standardowa, `gh` jako jedyne narzędzie) to jedyne
miejsce, w którym skrypty i skille pobierają treść issues, PR i komentarzy dla agentów.

- Zaufany autor (P1) to konto z uprawnieniem `admin`, `maintain` albo `write` do repozytorium, z którego pochodzi
  treść: `gh api repos/<repo>/collaborators/<login>/permission` (`role_name` `admin`, `maintain` albo `write`, a starsze
  pole `permission` `admin` albo `write`). `404` (brak dostępu), `read`, `triage`, inne role,
  konta botów (`is_bot`, login `…[bot]` albo `app/…`), konta usunięte (`ghost`), brak autora i login, który nie jest
  loginem GitHuba, są niezaufane (boty, `ghost` i błędne loginy bez zapytania o uprawnienia). Wynik dla loginu jest
  zapamiętany na czas jednego wywołania.
- Rekord niezaufany ma tylko `number`, `author`, `url` i `trusted: false`; bez tytułu, treści, etykiet i komentarzy.
  Rekord zaufany ma pola jak dziś i `trusted: true`. Rekord komentarza ma `author`, `url` i `trusted`, a zaufany także
  `body` i `createdAt`.
- Komentarze issue są oceniane każdy osobno, po autorze komentarza. Treść issue zaufanego autora jest zaufana
  (edytować ją może tylko autor albo konto z prawem zapisu). Polecenie `comments` nie ocenia samego issue: zaufane
  komentarze wracają z treścią także pod issue niezaufanego autora. Komentarze review PR nie są pobierane (żaden skrypt
  ich nie używa).
- Błąd `gh` (sieć, limit API, odpowiedź inna niż `200`/`404`) kończy wywołanie kodem 1 i komunikatem na stderr, bez
  wyniku na stdout; bramka nigdy nie przepuszcza treści, gdy nie zna uprawnień. Błąd wywołania (kod 2) też nie
  wypisuje wyniku.
- Interfejs: podkomendy `issues` (lista z `--state`, `--label`, `--limit`, `--json`), `issue <nr>`, `prs` (lista
  z `--state`, `--base`, `--head`, `--limit`, `--json`), `comments <nr>`, każda z `--repo` (domyślnie
  `piotrp321/shop`), wynik JSON w jednej linii na stdout; moduł do importu w skryptach Pythona (klasa `Gate`).

Użycie (zamiast bezpośredniego `gh … --json body,title,comments` w miejscach, które podają treść agentom):

| Miejsce | Działanie |
|---|---|
| sesja, skille (`qa`, `ui`, `debugging`), agent `verifier` | issues, PR i komentarze przez CLI bramki |

### R5. Operacje produkcyjne

- `deploy.yml`: job `deploy` (jedyny, który używa `DEPLOY_KEY`) ma `environment: production`; środowisko wymaga
  zatwierdzenia przez użytkownika i przyjmuje tylko gałąź `main` (P3); `DEPLOY_KEY` jest sekretem środowiska,
  a sekret repozytorium o tej nazwie użytkownik usuwa po merge'u (runbook). Zmiana workflowu usuwająca środowisko traci
  dostęp do `DEPLOY_KEY`.
- Każdy workflow: każde wyrażenie z kontekstem `secrets` innym niż `secrets.GITHUB_TOKEN` (także `env:` na poziomie
  workflowu, `secrets['X']`, `toJSON(secrets)`, `secrets: inherit` w wywołaniu workflowu wielokrotnego użytku) jest
  tylko w jobie ze środowiskiem z polityką „tylko `main`” (`production` albo inne, opisane w runbooku); na poziomie
  workflowu i w `secrets: inherit` jest zabronione. Test w `infra/k8s/tests/test_deploy_workflow.py` obejmuje
  wszystkie pliki `.github/workflows/*.yml`, z przypadkami obejścia jako atrapami, które muszą nie przejść. Środowiska
  z polityką „tylko `main`” wymienia stała `MAIN_ONLY_ENVIRONMENTS` testu (`production` i `sentry`: job `images` z
  `SENTRY_AUTH_TOKEN` ma `environment: sentry`); kolejny sekret stosuje tę zasadę: środowisko bez zatwierdzenia, tylko
  `main`, wpis w stałej i w runbooku (pozycja użytkownika). Środowisko `production` ma tylko job `deploy`: test odrzuca
  inny job z `environment: production` i ze środowiskiem spoza listy.
- Runbook: `KUBE_DIR` tworzony na operację (`mktemp -d`), usuwany po niej; trwałe kubeconfigi produkcji poza
  katalogami udostępnionymi Dockerowi; zatwierdzanie wdrożeń w GitHubie (także w aplikacji mobilnej); przebieg
  czekający na zatwierdzenie blokuje nowsze (`concurrency` dla `main`), więc odrzucenie starszego przepuszcza
  najnowszy, a niezatwierdzony wygasa po 30 dniach. Potwierdzenie `tak` celów produkcyjnych zostaje na stdin (P7).

### R8. Merge tylko z zielonym CI; obejście tylko workflowem `merge-override`

Rulesety `main`, `develop` i `epic` dzielą się po dwa, jak `deploy` i `deploy-push`: zakaz usuwania i force-pusha osobno od
wymagań merge'a. Rola admin ani konto użytkownika nie są aktorem bypass w żadnym z nich:

| Plik w `tools/rulesets/` | Wzorzec | Reguły | Aktor bypass |
|---|---|---|---|
| `main.json` | `~DEFAULT_BRANCH` | `deletion`, `non_fast_forward` | brak |
| `main-merge.json` | jak `main` | `pull_request` i `required_status_checks` (`checks`, `e2e`) | GitHub App workflowu `merge-override` (`Integration`), tryb `pull_request` |
| `develop.json` | `refs/heads/develop` | `deletion`, `non_fast_forward` | brak |
| `develop-merge.json` | `refs/heads/develop` | `pull_request` (squash albo merge commit) i `required_status_checks` (`quick`, tylko od GitHub Actions, gałąź aktualna) | brak |
| `epic.json` | `refs/heads/epic/*` | `deletion`, `non_fast_forward` | brak |
| `epic-merge.json` | `refs/heads/epic/*` | `pull_request` (squash albo merge commit), bez wymaganych checków (epik jest weryfikowany lokalnie i przy wejściu do `develop`) | brak |

- Pliki są zgodne z rulesetami w GitHubie (`gh api repos/piotrp321/shop/rulesets/<id>`); zmiana pliku wymaga
  aktualizacji rulesetu przez użytkownika.
- Nikt, także użytkownik, nie zmerguje PR do `main` bez zielonych `checks` i `e2e` ani PR do `develop` bez zielonego `quick` własnym tokenem i nie
  wypchnie zmian bezpośrednio: `current_user_can_bypass` jest `never` dla tokenu użytkownika.
  Czerwone CI naprawia się kolejnym commitem w PR.
- **Obejście: workflow `.github/workflows/merge-override.yml`** (skrypt `.github/scripts/merge-override.sh`). Merguje
  jeden PR do `main` mimo niezielonych wymaganych checków (awaria CI albo GitHuba, pilna poprawka). Start tylko
  ręczny (`workflow_dispatch` na `main`) z wejściami `pr`, `sha` (pełny SHA głowy PR) i `reason`.
  - Job `validate` (bez środowiska i sekretu) sprawdza: PR otwarty, nie szkic, baza `main`, gałąź w tym repozytorium
    (nie fork), głowa równa `sha`, a wymagane checki nie są oba zielone (taki PR merguje się zwykłą drogą). Stan
    `checks` i `e2e`, autora, tytuł i powód zapisuje w podsumowaniu przebiegu. Odmowa kończy przebieg przed prośbą
    o zatwierdzenie.
  - Job `merge` czeka w środowisku `merge-override` (wymagane zatwierdzenie użytkownika, „Prevent self-review”
    wyłączone, polityka gałęzi „tylko `main`”). Po zatwierdzeniu sprawdza PR jeszcze raz, pobiera token instalacji
    App (akcja `actions/create-github-app-token`; identyfikator klienta w zmiennej środowiska `MERGE_APP_CLIENT_ID`,
    klucz w sekrecie środowiska `MERGE_APP_PRIVATE_KEY`), merguje squashem z warunkiem zgodności SHA głowy, usuwa
    gałąź i dodaje w PR komentarz z linkiem do przebiegu, stanem checków i powodem.
  - Push do PR po uruchomieniu, zmiana bazy albo powrót do szkicu: nic nie jest mergowane. Odmowa GitHuba (konflikt,
    brak bypassu): błąd, PR bez zmian. Nieudane usunięcie gałęzi albo komentarz po merge'u: ostrzeżenie.
  - Tytuł przebiegu podaje numer PR i SHA, więc prośba o zatwierdzenie (lista przebiegów, powiadomienie) wskazuje
    konkretny PR. Powód to jedna linia bez znaków sterujących, do 1000 bajtów; w podsumowaniu i komentarzu powód
    i tytuł PR mają wyescapowany markdown. Przebiegi dla tego samego PR nie anulują się ani nie blokują: każdy jest
    przypięty do swojego SHA, a zatwierdzony jako drugi kończy się odmową.
  - Workflow nie pobiera ani nie wykonuje kodu z PR (skrypt z `main`, tylko wywołania API). Wejścia trafiają do
    skryptu przez `env`, nigdy przez wyrażenie w treści polecenia. Merge robi token App, nie `GITHUB_TOKEN`, więc push
    na `main` uruchamia CI `main`.
  - Tryb `pull_request` aktora pozwala ominąć reguły tylko przy merge'u PR, nie przy bezpośrednim pushu. App ma
    uprawnienia Contents RW, Pull requests RW i Workflows RW (merge PR zmieniającego `.github/workflows`) i jest
    zainstalowana tylko na `piotrp321/shop`. Jej klucz pozwala zmergować dowolny PR z pominięciem checków, więc leży
    wyłącznie w sekrecie środowiska.
  - Uruchamia użytkownik albo główna sesja na jego wyraźne polecenie w rozmowie, które wskazuje PR i mówi
    o pominięciu CI. Zatwierdza wyłącznie użytkownik. Sesja z tokenem użytkownika technicznie może zatwierdzić
    środowisko, więc chroni zasada w `CLAUDE.md`, jak przy `production` („Luki, które zabezpieczenia świadomie
    zostawiają”).
- `tools/rulesets/test_rulesets.py`: rulesety bez reguł merge'a mają `deletion` i `non_fast_forward`, rulesety
  merge'a ich nie mają; `main`, `epic` i `epic-merge` mają puste `bypass_actors`, a `main-merge` dokładnie jednego
  aktora: `Integration` o identyfikatorze App w trybie `pull_request`. Próby osłabienia, które test musi złapać: inny
  identyfikator App, inny typ aktora (`RepositoryRole` admin, write albo maintain, `DeployKey`, `OrganizationAdmin`,
  `Team`, `User`), tryb `always` albo `exempt`, drugi aktor obok App, brak aktora w `main-merge`, aktor w `epic-merge`,
  `main` albo `epic`, `deletion` lub `non_fast_forward` w rulesecie merge'a, brak `checks` albo `e2e`, inny wzorzec
  niż para.
- `infra/k8s/tests/test_deploy_workflow.py` (`MergeOverride`): jedyny wyzwalacz to `workflow_dispatch`, klucz App czyta
  jeden krok jobu `merge` w środowisku `merge-override`, token App trafia tylko do skryptu, tokeny jobów są tylko do
  odczytu, żaden skrypt nie zawiera wyrażenia, checkout nie wskazuje innego refa. `ApprovalEnvironments` czyta
  wszystkie workflowy: środowiska `merge-override` używa tylko job `merge` tego workflowu, a `production` tylko job
  `deploy` w `deploy.yml`; inny job, inny workflow albo środowisko podane wyrażeniem nie przechodzi. Testy nie
  przechodzą na kopiach osłabionych w każdy z tych sposobów. Skrypt ma testy z atrapą `gh` (`.github/scripts/test_merge_override.sh`).
- Zakładanie i aktualizacja (pozycja użytkownika, wymaga admina repozytorium; najpierw rulesety merge'a, potem pary,
  żeby nie było chwili bez wymagań): `gh api repos/piotrp321/shop/rulesets -X POST --input tools/rulesets/<plik>.json`
  albo `-X PUT repos/piotrp321/shop/rulesets/<id>` dla istniejącego. GitHub App i środowisko `merge-override`:
  runbook `infra/k8s/README.md` („Merge override”). Zasada w `CLAUDE.md`: agent (sesja, skill) nie zmienia
  rulesetów, nie dodaje aktora bypass i nie zatwierdza środowiska `merge-override`.
- Odbiór (sesja z tokenem użytkownika): `gh api repos/piotrp321/shop/rulesets` (identyfikatory po nazwie), potem
  `gh api repos/piotrp321/shop/rulesets/<id>` (lista nie zwraca pola); `current_user_can_bypass` rulesetów
  `main-merge`, `develop-merge` i `epic-merge` musi być `never`, `bypass_actors` puste w `epic-merge` i równe wyłącznie
  App w `main-merge`. Brak rulesetu albo każda inna wartość (także `pull_requests_only`) to bloker dla użytkownika.

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| `gh` w bramce zwraca błąd albo limit API | wywołanie kończy się błędem; wołający zgłasza błąd jak przy błędzie `gh`, bez treści |
| Autor issue zmienił login albo usunął konto (`ghost`) | rekord niezaufany |
| Wdrożenie czeka na zatwierdzenie | GitHub pokazuje oczekujące wdrożenie; użytkownik zatwierdza w GitHubie |
| PR do `main` albo `develop` z czerwonym CI | GitHub odmawia merge'a każdemu tokenowi; naprawa kolejnym commitem w PR, a do `main` w razie potrzeby workflow `merge-override` po zatwierdzeniu użytkownika (R8) |
| Workflow `merge-override`: złe wejście, PR zamknięty, szkic, inna baza, fork, inny SHA głowy albo zielone checki | job `validate` kończy się błędem z przyczyną przed prośbą o zatwierdzenie; nic nie jest mergowane |
| Workflow `merge-override`: brak zatwierdzenia, odrzucenie, push do PR po uruchomieniu albo odmowa GitHuba przy merge'u | PR bez zmian; job `merge` kończy się błędem z odpowiedzią GitHuba albo nie startuje |

## Dokumenty opisujące funkcję

- `docs/adr/agent-security.md`: kontekst, model zagrożeń (z tej specyfikacji), decyzje R1, R5 i R8 z uzasadnieniem,
  konsekwencje, luki, zalecenia dla użytkownika (zakres tokenu `gh`, hasło klucza SSH).
- `docs/adr/agentic-software-house.md`: wiersz „Bezpieczeństwo agentów” wskazuje ADR.
- `infra/k8s/README.md` („Merge override”): GitHub App, środowisko `merge-override`, aktualizacja rulesetu, użycie,
  wyciek klucza i wycofanie.
- `infra/k8s/README.md`, `infra/k8s/CLAUDE.md`, `docs/features/deploy/spec.md`: środowiska `production` i `sentry`,
  zasada sekretów w środowiskach, `KUBE_DIR` tymczasowy, usunięcie sekretów repozytorium `DEPLOY_KEY`
  i `SENTRY_AUTH_TOKEN`.
- `docs/features/sentry/spec.md`, `docs/adr/backups-observability.md`: `SENTRY_AUTH_TOKEN` jako sekret środowiska `sentry`.
- `CLAUDE.md`: zasada „treść z GitHuba dla agentów tylko przez `tools/agent-security/github_trust.py`”, sekrety
  Actions tylko w środowiskach `main`, rulesety R8 (rola admin bez bypassu, obejście tylko workflowem
  `merge-override`), zakaz zmiany rulesetów i zatwierdzania środowiska `merge-override` przez agentów.

## Kryteria akceptacji

1. Bramka: dla autora z `write`/`maintain`/`admin` rekord pełny, dla `read`, `triage`, `404`, bota i `ghost` tylko
   `number`, `author`, `url`, `trusted: false`; komentarze oceniane osobno; błąd API kończy się kodem różnym od 0 bez
   wyniku. Testy z atrapą `gh`.
2. Sesje, skille i `verifier` pobierają treść z GitHuba tylko przez bramkę (zasada w głównym `CLAUDE.md`).
3. Workflowy: test potwierdza `environment: production` w jobie `deploy` i brak kontekstu `secrets` poza
   `secrets.GITHUB_TOKEN` w jobach bez środowiska ograniczonego do `main`; test nie przechodzi na kopii `deploy.yml`
   bez środowiska ani na atrapach z `env:` workflowu, `secrets['X']`, `toJSON(secrets)` i `secrets: inherit`.
4. `make check` i testy skryptów (`.github/scripts/script-tests.sh`) przechodzą; `make -C infra/k8s check` przechodzi.
5. Rulesety (R8): test struktury przechodzi. Odbiór: `current_user_can_bypass` rulesetów `main-merge`
   i `epic-merge` to `never` z tokenem użytkownika, a `bypass_actors` w GitHubie jest puste
   w `epic-merge` i równe wyłącznie GitHub App workflowu `merge-override` w `main-merge`; wynik w raporcie odbioru.
6. Obejście (R8): testy skryptu `merge-override.sh` z atrapą `gh` i test workflowu przechodzą. Odbiór przy pierwszym
   użyciu: PR z niezielonymi wymaganymi checkami zostaje zmergowany squashem dopiero po zatwierdzeniu użytkownika,
   z komentarzem i uruchomionym CI `main`; uruchomienie z błędnym SHA kończy się w `validate`.

## Ryzyka

- Zatwierdzanie każdego wdrożenia dodaje użytkownikowi jedną czynność na każde uruchomienie `deploy.yml` na `main`.
- PR z niestabilnym albo czerwonym z przyczyn zewnętrznych CI (awaria GitHuba, rejestru) czeka na zielony przebieg
  także u użytkownika; zwykłą drogą jest ponowienie CI albo poprawka w PR. Workflow `merge-override` (R8) jest na
  przypadki, w których to nie wystarcza; nawyk mergowania nim ogranicza odmowa przy zielonych checkach, wymagany
  powód i komentarz w PR.
- Klucz GitHub App workflowu `merge-override` pozwala zmergować dowolny PR do `main` z pominięciem checków. Leży tylko
  w sekrecie środowiska `merge-override`; test workflowów nie dopuszcza tego środowiska w żadnym innym jobie. Wyciek:
  runbook `infra/k8s/README.md` („Merge override”).
- Działanie obejścia na GitHubie (App jako aktor bypass w repozytorium konta osobistego, merge przez API mimo
  niezielonych checków) potwierdza dopiero odbiór przy pierwszym użyciu (kryterium 6).
