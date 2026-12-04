---
name: night
description: Nocny przebieg bez właściciela: merge gotowych PR-ów właściciela do develop po przeglądzie, promocja develop do main, wdrożenie main na worf.pl, kontrola po wdrożeniu i raport na telefon. Uruchamia go wyłącznie zadanie cykliczne o 01:00 albo właściciel, wpisując /night; nigdy sesja z własnej inicjatywy.
effort: high
disable-model-invocation: true
---

# Tryb nocny

Specyfikacja i decyzje właściciela (N1–N5): `docs/features/night-mode/spec.md`. Ten skill to jedyne miejsce, w którym
sesja merguje i wdraża bez polecenia w rozmowie. Wszystkie godziny w raporcie są w czasie polskim.

Nikt nie odpowie na pytanie w nocy: nie pytaj, nie czekaj na zgodę. Krok, który wymaga zgody właściciela,
pomiń i opisz w raporcie. Zapisuj przebieg na bieżąco do pliku raportu, żeby przerwany przebieg też go zostawił.

## 0. Przygotowanie

- `date` w `Europe/Warsaw`; koniec okna to 07:00. Przed każdym krokiem, który zaczyna nowy merge, promocję albo
  wdrożenie, sprawdź, czy zdążysz; jeśli nie, pomiń resztę i przejdź do raportu.
- `git fetch origin`; właściciel to `gh api user --jq .login`.
- `HOST` i `SSH_OPTS` serwera podaje polecenie zadania cyklicznego. Bez nich kroki 4 i 5 się nie odbywają.
- Raport piszesz do `<scratchpad>/night-<data>.html` (szablon: sekcja 6).

## 1. Stan wejściowy

- PR-y czytasz tylko przez bramkę: `python3 tools/agent-security/github_trust.py prs --state open --base develop --json number,title,author,isDraft,headRefName,headRefOid,mergeable,createdAt`
  i to samo z `--base main`. Rekord z `trusted: false` pomijasz (w raporcie: numer, autor, link).
- Otwarty PR `promote/*` do `main`: kończysz go w kroku 3 zamiast tworzyć nowego kandydata.

## 2. Merge do `develop` (N2)

Kandydaci, od najstarszego: baza `develop`, nie szkic, `author.login` równy właścicielowi, bez konfliktów, a `quick`
zielone na `headRefOid` (`gh pr checks <nr> --required`; trwające CI czekaj `.github/scripts/ci-wait.sh <sha>` w tle,
najwyżej do końca okna). Gałęzie `sync/*` też przechodzą przegląd (mają wtedy pusty albo mechaniczny diff).

Dla każdego kandydata:

1. `/code-review medium` na `origin/develop...origin/<headRefName>`. Każde znalezisko weryfikuj w kodzie: potwierdzone
   (rzeczywisty błąd, naruszenie gwarancji albo zasady z `CLAUDE.md`) zatrzymuje merge tego PR. Nie naprawiaj kodu
   i nie komentuj PR; znalezisko z plikiem i linią trafia do raportu.
2. Inny otwarty PR z `baseRefName` równym gałęzi tego PR: najpierw `gh pr edit <tamten> --base develop`.
3. `gh pr merge <nr> --squash --delete-branch --match-head-commit <headRefOid>`. Nigdy `--admin`. Odmowa GitHuba
   (checki, konflikt, zmieniona głowa): PR zostaje, powód do raportu.

## 3. Promocja (`docs/features/ci/spec.md`, „Promocja”)

Gdy `git rev-list --count origin/main..origin/develop` > 0 i nie ma otwartego kandydata:

1. `git merge-base --is-ancestor origin/main origin/develop`; gdy nie, najpierw synchronizacja (krok 3.4) i jej merge.
2. `git push origin origin/develop:refs/heads/promote/<data>`, `gh pr create --base main --head promote/<data>` z listą
   epików (`git log --first-parent --oneline origin/main..origin/develop`) w opisie.
3. Czekaj w tle `.github/scripts/ci-wait.sh <sha>`. Zielone `checks` i `e2e`: `gh pr merge <nr> --merge --delete-branch
   --match-head-commit <sha>`. Czerwone: PR zostaje otwarty, w raporcie padające joby (`gh run view --log-failed`,
   tylko nazwa joba i testu); dalej bez wdrożenia. Zmiana `main` w trakcie: zamknij PR, synchronizacja, nowy kandydat,
   jeśli zdążysz.
4. Synchronizacja `main` → `develop` jak w specyfikacji CI („Hotfix i synchronizacja”, gałąź `sync/<data>`), merge
   commitem po zielonym `quick` (`gh pr merge <nr> --merge --delete-branch`).

## 4. Wdrożenie

Gdy `git rev-parse origin/main` różni się od `origin/deploy`. Wstrzymaj (powód do raportu), gdy:

- istnieje `~/.shop-server-window` (zacytuj jego treść w raporcie);
- zakres `origin/deploy..origin/main` wymaga operacji za zgodą: przeczytaj opisy zmergowanych PR-ów z zakresu (przez
  bramkę: `github_trust.py prs --state merged --base develop --json number,title,body`) i zmienione specyfikacje;
  wzmianka o kroku wdrożenia, kolejności, `reindex`, `restore`, `reinitialize`, `indexing-scale`, `generate`,
  `bootstrap`, `create-admin` albo innej operacji na serwerze wstrzymuje wdrożenie;
- `make -C infra/k8s status HOST=… SSH_OPTS=…` (wartości z polecenia zadania cyklicznego; adresu serwera nie ma
  w repozytorium) pokazuje niezdrowy klaster albo
  niezsynchronizowane aplikacje Argo CD;
- `gh run list --workflow deploy.yml --branch main --status in_progress` albo `--status waiting` nie jest puste.

Inaczej `gh workflow run deploy.yml --ref main`, numer przebiegu z `gh run list --workflow deploy.yml --limit 1`
i czekanie w tle (`gh run watch <id> --exit-status`). Czerwony przebieg: nic nie zostało opublikowane; do raportu
padający job. Brak potwierdzenia pełnego CI (`ci-verified`): `gh workflow run ci.yml --ref main`, po zielonym wyniku
jedno ponowienie wdrożenia, jeśli zdążysz.

## 5. Kontrola po wdrożeniu (N3)

Po zielonym przebiegu czekaj do 15 minut na synchronizację Argo CD (`status` co 2 minuty): aplikacja `shop` `Synced`
i `Healthy` na wdrożonym commicie, pody gotowe, bez restartów. Potem `curl -fsS -o /dev/null -w '%{http_code}'`
na `https://worf.pl/`, stronę kategorii i stronę produktu wziętą z odpowiedzi strony głównej, `https://api.worf.pl/health`
(`"status":"ok"`) i `https://admin.worf.pl/` (każdy kod poza 5xx). Błąd albo brak synchronizacji: od razu
powiadomienie na telefon („Wdrożenie <sha> na worf.pl: <objaw>”), krótka diagnoza (`status`, `failed`, Sentry
i Grafana tylko do odczytu) do raportu. Wersji nie cofasz.

## 6. Raport (N5)

Zawsze, także gdy nic się nie wydarzyło. Wczytaj skill `artifact-design` i opublikuj stronę narzędziem Artifact
(tytuł „Noc <data>”, ikona `moon`), potem powiadomienie na telefon: jedno zdanie stanu i link. Sekcje:

1. Podsumowanie: jedno zdanie i stan worf.pl (rewizja przed i po).
2. Zmergowane do `develop`: numer i link, tytuł, wynik przeglądu.
3. Pominięte PR-y: numer, link, powód (obcy autor, szkic, czerwone `quick`, potwierdzone znalezisko z plikiem i linią).
4. Promocja: kandydat, wynik `checks` i `e2e`, merge commit, synchronizacja.
5. Wdrożenie i kontrola: link do przebiegu, wynik każdego sprawdzenia.
6. Do decyzji właściciela: każdy wstrzymany krok i czego potrzebuje (zgoda na operację, naprawa, merge).
