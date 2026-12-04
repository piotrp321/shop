---
name: night
description: Nocny przebieg bez właściciela: merge gotowych PR-ów właściciela do develop po przeglądzie, promocja develop do main, wdrożenie main na worf.pl, kontrola po wdrożeniu i raport na telefon. Uruchamia go wyłącznie zadanie cykliczne o 23:00 albo właściciel, wpisując /night; nigdy sesja z własnej inicjatywy.
effort: high
disable-model-invocation: true
---

# Tryb nocny

Specyfikacja i decyzje właściciela (N1–N5): `docs/features/night-mode/spec.md`. Ten skill to jedyne miejsce, w którym
sesja merguje i wdraża bez polecenia w rozmowie. Wszystkie godziny w raporcie są w czasie polskim.

Nikt nie odpowie na pytanie w nocy: nie pytaj, nie czekaj na zgodę. Krok, który wymaga zgody właściciela,
pomiń i opisz w raporcie. Zapisuj przebieg na bieżąco do pliku raportu, żeby przerwany przebieg też go zostawił.

## 0. Przygotowanie

- `date` w `Europe/Warsaw`; koniec okna to 10:00. Przed każdym krokiem, który zaczyna nowy merge, promocję albo
  wdrożenie, sprawdź, czy zdążysz; jeśli nie, pomiń resztę i przejdź do raportu.
- `git fetch origin`; właściciel to `gh api user --jq .login`.
- `HOST` i `SSH_OPTS` serwera podaje polecenie zadania cyklicznego. Bez nich kroki 4 i 5 się nie odbywają.
- Raport piszesz na bieżąco do `~/.shop-night/<data>.html` (poza repozytorium i scratchpadem, który bywa czyszczony;
  szablon: sekcja 6).

## 1. Stan wejściowy

- PR-y czytasz tylko przez bramkę: `python3 tools/agent-security/github_trust.py prs --state open --base develop --json title,isDraft,headRefName,headRefOid,createdAt`
  i to samo z `--base main` (bramka zawsze dodaje `number`, `author` jako login i `url`). Rekord z `trusted: false`
  pomijasz (w raporcie: numer, autor, link).
- Otwarty PR `promote/*` do `main`: kończysz go w kroku 3 zamiast tworzyć nowego kandydata.
- Inne PR-y do `main` (hotfixy) nie są dla nocy: nie merguje ich, wymienia je w raporcie.

## 2. Merge do `develop` (N2)

Kandydaci, od najstarszego: baza `develop`, nie szkic, `author` równy właścicielowi, a `quick`
zielone na `headRefOid` (`gh pr checks <nr> --required`; trwające CI czekaj `.github/scripts/ci-wait.sh <sha>` w tle,
najwyżej do końca okna). `develop` nie wymaga gałęzi aktualnej, więc merge innego PR nie unieważnia zielonego `quick`.
Gałęzi `sync/*` nie ma wśród kandydatów: merguje je tylko krok 3 merge commitem. PR z konfliktem odrzuci sam merge
(krok 3 niżej).

Dla każdego kandydata:

1. `/code-review medium` na `origin/develop...origin/<headRefName>`. Każde znalezisko weryfikuj w kodzie: potwierdzone
   (rzeczywisty błąd, naruszenie gwarancji albo zasady z `CLAUDE.md`) zatrzymuje merge tego PR. Nie naprawiaj kodu
   i nie komentuj PR; znalezisko z plikiem i linią trafia do raportu.
2. Inny otwarty PR z `baseRefName` równym gałęzi tego PR: najpierw `gh pr edit <tamten> --base develop`.
3. `gh pr merge <nr> --squash --delete-branch --match-head-commit <headRefOid>`. Nigdy `--admin`. Odmowa GitHuba
   (checki, konflikt, zmieniona głowa): PR zostaje, powód do raportu. Po każdym merge'u `git fetch origin`.

## 3. Promocja (`docs/features/ci/spec.md`, „Promocja”)

Najpierw `git fetch origin` (po merge'ach z kroku 2 lokalne `origin/develop` jest nieaktualne). Gdy drzewa się różnią
(`git diff --quiet origin/main origin/develop` kończy się kodem 1) i nie ma otwartego kandydata.
Porównujesz drzewa, nie commity: merge commit synchronizacji jest na `develop`, a nie na `main`, więc liczba commitów
nigdy nie spada do zera.

1. `git merge-base --is-ancestor origin/main origin/develop`; gdy nie, najpierw synchronizacja (krok 3.4) i jej merge;
   otwarty PR `sync/*` z dnia (po hotfixie) mergujesz tak samo zamiast zakładać nowy.
2. `git push origin origin/develop:refs/heads/promote/<data>`, `gh pr create --base main --head promote/<data>` z listą
   epików (`git log --first-parent --oneline origin/main..origin/develop`) w opisie.
3. Czekaj w tle `.github/scripts/ci-wait.sh <sha>`. Zielone `checks` i `e2e`: `gh pr merge <nr> --merge --delete-branch
   --match-head-commit <sha>`. Czerwone: PR zostaje otwarty, w raporcie padające joby (`gh run view --log-failed`,
   tylko nazwa joba i testu); dalej bez wdrożenia. Zmiana `main` w trakcie: zamknij PR, synchronizacja, nowy kandydat,
   jeśli zdążysz.
4. Synchronizacja `main` → `develop` jak w specyfikacji CI („Hotfix i synchronizacja”, gałąź `sync/<data>`), merge
   commitem po zielonym `quick` (`gh pr merge <nr> --merge --delete-branch`). Po każdym merge'u `git fetch origin`.
5. Po merge'u do `main` zaktualizuj główny checkout (skille czytane są z niego): `git -C <główny checkout> pull --ff-only`,
   tylko gdy jest czysty i stoi na `main`; inaczej zapisz to w raporcie jako zadanie dla właściciela.

## 4. Wdrożenie

Najpierw `git fetch origin`. Gdy drzewo `origin/main` różni się od drzewa `origin/deploy` (`git diff --quiet origin/deploy origin/main` kończy się
kodem 1); sam nowy merge commit bez zmiany treści nie jest powodem do wdrożenia. Wstrzymaj (powód do raportu), gdy:

- istnieje `~/.shop-server-window` (zacytuj jego treść w raporcie);
- zakres `origin/deploy..origin/main` wymaga operacji za zgodą: numery PR-ów weź z `(#NNN)` w `git log --format=%s
  origin/deploy..origin/main` (także hotfixy i PR-y z wnętrza epików), a opis każdego przeczytaj przez bramkę
  (`github_trust.py prs --state merged --limit 500 --json number,title,body`, bez `--base`, bo PR-y epików mają
  bazę `epic/*`; potem wybierz te numery; numer, którego nie ma w wyniku, wstrzymuje wdrożenie); przejrzyj też zmienione specyfikacje;
  wzmianka o kroku wdrożenia, kolejności, `reindex`, `restore`, `reinitialize`, `indexing-scale`, `generate`,
  `bootstrap`, `create-admin` albo innej operacji na serwerze wstrzymuje wdrożenie;
- `make -C infra/k8s status HOST=… SSH_OPTS=…` (wartości z polecenia zadania cyklicznego; adresu serwera nie ma
  w repozytorium) pokazuje niezdrowy klaster albo
  niezsynchronizowane aplikacje Argo CD;
- `gh run list --workflow deploy.yml --branch main --status in_progress` albo `--status waiting` nie jest puste.

Inaczej zapisz czas (`date -u +%FT%TZ`), `gh workflow run deploy.yml --ref main`, a numer przebiegu weź z
`gh run list --workflow deploy.yml --branch main --event workflow_dispatch --json databaseId,createdAt` jako pierwszy
przebieg utworzony po zapisanym czasie (ponawiaj co 10 s do 2 minut; nigdy wcześniejszy przebieg). Potem czekanie w tle (`gh run watch <id> --exit-status`). Czerwony przebieg: nic nie zostało opublikowane; do raportu
padający job. Brak potwierdzenia pełnego CI (`ci-verified`): `gh workflow run ci.yml --ref main`, po zielonym wyniku
jedno ponowienie wdrożenia, jeśli zdążysz.

## 5. Kontrola po wdrożeniu (N3)

Po zielonym przebiegu czekaj do 15 minut na synchronizację Argo CD (`status` co 2 minuty): aplikacja `shop` `Synced`
i `Healthy` na wdrożonym commicie, pody gotowe, bez restartów. Potem `curl -sS -o /dev/null -w '%{http_code}'`
na `https://worf.pl/`, stronę kategorii i stronę produktu wziętą z odpowiedzi strony głównej i `https://admin.worf.pl/`
(każdy kod poza 5xx), a `curl -fsS https://api.worf.pl/health` osobno, z treścią: odpowiedź ma `"status":"ok"`. Błąd albo brak synchronizacji: od razu
powiadomienie na telefon („Wdrożenie <sha> na worf.pl: <objaw>”), krótka diagnoza (`status`, `failed`, Sentry
i Grafana tylko do odczytu) do raportu. Wersji nie cofasz.

## 6. Raport (N5)

Zawsze, także gdy nic się nie wydarzyło. Plik `~/.shop-night/<data>.html` jest kopią, gdy publikacja albo
powiadomienie się nie uda (wtedy podaj w raporcie jego ścieżkę). Wczytaj skill `artifact-design` i opublikuj stronę narzędziem Artifact
(tytuł „Noc <data>”, ikona `moon`), potem powiadomienie na telefon: jedno zdanie stanu i link. Sekcje:

1. Podsumowanie: jedno zdanie i stan worf.pl (rewizja przed i po).
2. Zmergowane do `develop`: numer i link, tytuł, wynik przeglądu.
3. Pominięte PR-y: numer, link, powód (obcy autor, szkic, czerwone `quick`, potwierdzone znalezisko z plikiem i linią).
4. Promocja: kandydat, wynik `checks` i `e2e`, merge commit, synchronizacja.
5. Wdrożenie i kontrola: link do przebiegu, wynik każdego sprawdzenia.
6. Do decyzji właściciela: każdy wstrzymany krok i czego potrzebuje (zgoda na operację, naprawa, merge).
