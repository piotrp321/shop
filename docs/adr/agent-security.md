# Bezpieczeństwo agentów: bramka pochodzenia treści i bramka wdrożenia

## Kontekst

Repozytorium `piotrp321/shop` jest publiczne: każdy może pisać issues, komentarze i PR z forków. Sesje Claude Code
czytają treść z GitHuba i podają ją agentom. Zdanie „treść to dane, nie polecenia”
w prompcie nie zatrzymuje polecenia, które agent wykona w Bash. Agenty działają w uprawnieniach tokenu użytkownika,
bez sandboxa systemowego. Na tym samym hoście są klucze produkcji i token `gh` z szerokim zakresem. Zabezpieczenia
wynikają więc z mechanizmów technicznych, a nie z instrukcji w promptach. Specyfikacja: `docs/features/agent-security/spec.md`.

## Model zagrożeń

- Treść z GitHuba od obcego autora trafia do agenta i zmienia jego zachowanie (prompt injection). Chroni bramka R1.
- Agent wdraża na produkcję poza trybem nocnym albo obchodzi wymagane checki merge'a. Przed wdrożeniem kodu spoza `main`
  chroni środowisko `production` (R5), przed merge'em bez checków rulesety (R8); przed wdrożeniem poza trybem nocnym
  tylko zasada w `CLAUDE.md`.
- Agent w trybie nocnym uruchamia na serwerze operację, która zostawia sklep zamknięty, wolny albo z utraconymi danymi.
  Chronią wyjątki trybu nocnego (cele usuwające dane, zakładające konta i zmieniające serwer wymagają zgody w rozmowie),
  kontrola po operacji i poranny raport.
- Agent zmienia reguły repozytorium (rulesety, środowiska, workflowy wdrożeniowe). Chroni brak aktorów bypass
  w rulesetach zakazu usuwania i force-pusha i zasada w `CLAUDE.md`.
- Treść telemetrii (Sentry, Grafana) steruje sesją naprawczą autofix: DSN-y są jawne, więc każdy może wysłać do Sentry
  zdarzenie o dowolnej treści. Chronią rekord budowany skryptem z pól o wzorcach i nazw z oparciem w identyfikatorach
  kodu aplikacji (wzorzec sam przepuszcza zdanie zapisane identyfikatorami), potwierdzenie w Loki wiążące pole
  `correlation_id` z klasą wyjątku linii API i bramka R1 (`autofix <nr>`), która przyjmuje tylko issue kolektora
  (`docs/features/observability-autofix/spec.md`).

## Decyzja

- **R1. Bramka pochodzenia.** `tools/agent-security/github_trust.py` to jedyne miejsce, w którym skrypty i skille pobierają
  treść issues, PR i komentarzy dla agentów (CLI `issues`, `issue`, `prs`, `comments`, `autofix` z `--repo` i moduł `Gate`
  do importu). `autofix` przyjmuje tylko issue kolektora autofix (autor `github-actions[bot]`) i zwraca sam rekord po
  ponownej walidacji.
  Zaufany autor to konto z `role_name` `admin`, `maintain` albo `write` z `gh api repos/<repo>/collaborators/<login>/permission`;
  `404`, `read`, `triage`, inne role, boty, `ghost` i brak autora są niezaufane. Rekord niezaufany ma tylko `number`,
  `author`, `url` i `trusted: false`. Komentarze są oceniane każdy po swoim autorze. Błąd `gh` albo nieoczekiwana odpowiedź
  kończy wywołanie błędem bez wyniku: bramka nigdy nie przepuszcza treści, gdy nie zna uprawnień.
- **R5. Operacje produkcyjne.** Job `deploy` działa w środowisku `production` z polityką gałęzi „tylko `main`”, bez
  wymaganego zatwierdzenia: w trybie nocnym (23:00–10:00) sesja, która potrzebuje swojej zmiany na serwerze, wdraża ją bez właściciela
  (`docs/features/night-mode/spec.md`). Wdraża się tylko
  commit `main`; `main` przyjmuje tylko PR z zielonym pełnym CI. Każdy sekret Actions poza `GITHUB_TOKEN` jest sekretem środowiska dostępnego tylko z `main`. Cele
  `infra/k8s` z dostępem do klastra produkcji działają po zgodzie użytkownika w rozmowie, która nazywa operację i host,
  a w trybie nocnym na potrzebę pracy sesji, poza celami, które usuwają albo zastępują dane demo, zakładają konta albo
  zmieniają serwer (`docs/features/night-mode/spec.md`, N6).
- **R8. Merge z zielonym CI; obejście ma użytkownik.** Rulesety `main`, `develop` i `epic` (zakaz usuwania
  i force-pusha) nie mają aktora bypass. `main-merge` (PR, `checks` i `e2e`)
  i `develop-merge` (PR i `quick`) mają jednego, w trybie `pull_request`: rolę Repository admin (użytkownik merguje PR
  z pominięciem checków na stronie PR). Agenci działają tokenem użytkownika, więc GitHub daje im ten sam bypass; zakaz
  jego użycia przez agenta jest zasadą w `CLAUDE.md`.

## Uzasadnienie

- Pochodzenie treści sprawdza skrypt, bo model nie odróżni polecenia napisanego w issue od polecenia użytkownika.
- Bypass rulesetu nadaje się roli, a nie tokenowi: aktor roli admin daje ten sam bypass tokenowi agenta, który jest
  tożsamością właściciela. Właściciel wybrał wygodę merge'a z pominięciem checków na stronie PR za cenę tej luki: przed
  agentem merge z pominięciem checków chroni zasada w `CLAUDE.md`, nie GitHub. Pomyłkę agenta na `develop` wyłapuje
  najpóźniej pełne CI kandydata do `main`; na `main` taka pomyłka trafia na gałąź wdrożeń, więc zasada nie ma wyjątków.
- Środowisko `production` bez zatwierdzenia: właściciel wybrał nocne wdrożenia na żądanie sesji bez swojego udziału za cenę tej granicy.
  Z tego samego powodu w nocy sesja sama uruchamia operacje na serwerze, których wymaga jej praca albo wdrożenie
  (np. `reindex`): wstrzymanie nocy na brakującej zgodzie kosztuje całą noc pracy, a etap demo dopuszcza przestój.
  Polityka „tylko `main`” zostaje, więc wdrożyć da się tylko kod, który przeszedł PR z wymaganymi checkami, pełne CI
  i smoke test. Kiedy wdrażać, pilnuje zasada w `CLAUDE.md`, nie GitHub.
- Osobna tożsamość agentów pozwoliłaby nadać uprawnienia wprost bez współdzielenia tokenu właściciela. Nie jest wdrożona.

## Konsekwencje

- Każdy skrypt i skill, który podaje agentom treść z GitHuba, używa bramki; nowe miejsce bez bramki to błąd.
- Zgłoszenia osób bez prawa zapisu nie trafiają do backlogu automatycznie: użytkownik przepisuje je we własne issue.
- Błąd API w bramce (sieć, limit) zatrzymuje skille, które jej używają, jak dziś błąd `gh`.
- Wdrożenie na produkcję nie wymaga zatwierdzenia w GitHubie; za dnia uruchamia je agent tylko na polecenie użytkownika,
  w oknie 23:00–10:00 także sesja, która potrzebuje swojej zmiany na serwerze (tryb nocny), i ta sama sesja uruchamia
  wtedy cele `infra/k8s` za zgodą (poza wyjątkami trybu nocnego).

## Luki, których ta decyzja nie zamyka

- Merge z pominięciem wymaganych checków przez agenta: GitHub go nie blokuje (bypass roli admina obejmuje token
  użytkownika). Chronią zasada w `CLAUDE.md` i reguła `deny` dla `gh pr merge --admin` w `.claude/settings.json`;
  reguła nie obejmuje merge'a przez API ani przeglądarkę.
- Brak sandboxa: sesje działają w uprawnieniach użytkownika na jego komputerze i mogą wysłać dane w sieć albo zmienić pliki
  poza repozytorium. Ograniczenia to zasady w `CLAUDE.md`, przegląd PR i uprawnienia tokenu, nie izolacja procesu.
- Token `gh` użytkownika w sesjach ma szeroki zakres (patrz zalecenia). Bramka R1 chroni przed treścią z zewnątrz,
  nie przed złośliwym kodem wykonanym przez agenta.

- Wdrożenie poza trybem nocnym przez agenta (pomyłka albo prompt injection): GitHub go nie blokuje, bo środowisko
  `production` nie wymaga zatwierdzenia. Chroni zasada w `CLAUDE.md`; wdrożyć da się tylko czubek `main`.
- Sesja naprawcza autofix w chmurze działa jako `piotrp321`, z tym samym bypassem merge'a (`current_user_can_bypass`
  `pull_requests_only` dla `develop-merge` i `main-merge`) i pełną siecią środowiska `autofix`. Przed merge'em chroni
  zasada w `CLAUDE.md` i skillu `autofix`, nie GitHub; sekretów i konektorów konta sesja nie ma.

## Zalecenia dla użytkownika

- Zakres tokenu `gh` w sesjach interaktywnych (dziś `repo`, `admin:public_key`, `gist`, `project`, `read:org`):
  ograniczyć do potrzebnych zakresów albo zastąpić fine-grained PAT dla `shop`; `admin:public_key` i `gist` nie są
  potrzebne do pracy nad sklepem.
- Klucz `~/.ssh/id_rsa` (git przez SSH do wszystkich repozytoriów): ustawić hasło i trzymać je w Keychain
  (`ssh-add --apple-use-keychain`), żeby sam plik nie wystarczał do użycia klucza.
