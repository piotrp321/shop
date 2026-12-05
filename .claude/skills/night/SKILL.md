---
name: night
description: Wdrożenie własnej zmiany na worf.pl bez właściciela w oknie nocnym (23:00–10:00 czasu polskiego) - merge własnego PR do develop, promocja develop do main, wdrożenie main, kontrola serwera i raport na telefon. Użyj, gdy w oknie nocnym sesja potrzebuje swojej zmiany na serwerze, żeby pracować dalej (np. pomiar PERF). Poza oknem nocnym nie używaj.
effort: high
---

# Wdrożenie w oknie nocnym

Specyfikacja i decyzje właściciela (N1–N5): `docs/features/night-mode/spec.md`. Ten skill to jedyne miejsce, w którym
sesja merguje i wdraża bez polecenia w rozmowie. Godziny w raporcie są w czasie polskim.

Nie pytaj właściciela i nie czekaj na zgodę. Krok, który wymaga zgody, pomiń i opisz w raporcie. Zapisuj przebieg na
bieżąco do `~/.shop-night/<data>-<godzina>.html` (poza repozytorium i scratchpadem, który bywa czyszczony), żeby
przerwana próba też go zostawiła.

## 0. Warunki

- `TZ=Europe/Warsaw date`: tylko od 23:00 do 10:00. Przed promocją i wdrożeniem sprawdź, czy zdążysz przed 10:00;
  jeśli nie, zostaw krok na dzień i przejdź do raportu.
- `HOST` i `SSH_OPTS` serwera zna sesja z pracy na serwerze (adresu nie ma w repozytorium). Bez nich kroki 3–5 się
  nie odbywają.
- Właściciel to `gh api user --jq .login`. PR-y czytasz tylko przez bramkę `tools/agent-security/github_trust.py prs`
  (zawsze dodaje `number`, `author` jako login i `url`).

## 1. Własny PR do `develop` (N2)

Tylko PR gałęzi, nad którą pracuje ta sesja: baza `develop`, nie szkic, autor równy właścicielowi, zielone `quick` na
głowie (`gh pr checks <nr> --required`; trwające CI czekaj `.github/scripts/ci-wait.sh <sha>` w tle), przegląd
`/code-review` na `develop...<gałąź>` bez potwierdzonego znaleziska (`CLAUDE.md`, „Przegląd”). Inny otwarty PR z bazą
na tej gałęzi: najpierw `gh pr edit <tamten> --base develop`. Potem
`gh pr merge <nr> --squash --delete-branch --match-head-commit <sha>`; nigdy `--admin`. Następnie `git fetch origin`.
Cudzych PR-ów nie mergujesz.

## 2. Promocja (`docs/features/ci/spec.md`, „Promocja”)

`git fetch origin`. Otwarty PR `promote/*` innej sesji: czekaj na jego koniec (`ci-wait.sh`), potem znów `git fetch`.
Gdy drzewa się różnią (`git diff --quiet origin/main origin/develop` kończy się kodem 1; porównujesz drzewa, bo merge
commit synchronizacji jest tylko na `develop`):

1. `git merge-base --is-ancestor origin/main origin/develop`; gdy nie, najpierw synchronizacja (krok 2.4) i jej merge;
   otwarty PR `sync/*` (po hotfixie) mergujesz tak samo zamiast zakładać nowy.
2. `git push origin origin/develop:refs/heads/promote/<data>`, `gh pr create --base main --head promote/<data>` z listą
   epików (`git log --first-parent --oneline origin/main..origin/develop`) w opisie.
3. Czekaj w tle `.github/scripts/ci-wait.sh <sha>`. Zielone `checks` i `e2e`: `gh pr merge <nr> --merge --delete-branch
   --match-head-commit <sha>`, potem `git fetch origin`. Czerwone z powodu Twojej zmiany: zamknij kandydata, naprawa
   zwykłym PR-em do `develop` (krok 1) i nowy kandydat. Czerwone z innego powodu: kandydat zostaje otwarty, padające
   joby (`gh run view --log-failed`, tylko nazwa joba i testu) do raportu, bez wdrożenia.
4. Synchronizacja `main` → `develop` jak w specyfikacji CI („Hotfix i synchronizacja”, gałąź `sync/<data>`), merge
   commitem po zielonym `quick` (`gh pr merge <nr> --merge --delete-branch`), potem `git fetch origin`.
5. Główny checkout (skille czytane są z niego): `git -C <główny checkout> pull --ff-only`, tylko gdy jest czysty i stoi
   na `main`; inaczej zapisz to w raporcie.

## 3. Warunki wdrożenia

`git fetch origin`. Wdrażasz, gdy drzewo `origin/main` różni się od drzewa `origin/deploy`
(`git diff --quiet origin/deploy origin/main` kończy się kodem 1). Wstrzymaj (powód do raportu), gdy:

- istnieje `~/.shop-server-window` innej sesji: zacytuj go, czekaj na usunięcie albo napisz do tej sesji; własne okno
  nie wstrzymuje;
- zakres wymaga operacji za zgodą: numery PR-ów z `(#NNN)` w `git log --format=%s origin/deploy..origin/main` (także
  hotfixy i PR-y z wnętrza epików), opisy przez bramkę (`github_trust.py prs --state merged --limit 500 --json
  number,title,body`, bez `--base`, bo PR-y epików mają bazę `epic/*`; numer, którego nie ma w wyniku, wstrzymuje
  wdrożenie) i zmienione specyfikacje; wzmianka o kroku wdrożenia, kolejności, `reindex`, `restore`, `reinitialize`,
  `indexing-scale`, `generate`, `open`, `close`, `bootstrap`, `create-admin` albo innej operacji na serwerze wstrzymuje wdrożenie;
- `make -C infra/k8s status HOST=… SSH_OPTS=…` pokazuje niezdrowy klaster albo niezsynchronizowane aplikacje Argo CD;
- `gh run list --workflow deploy.yml --branch main --status in_progress` albo `--status waiting` nie jest puste.

## 4. Wdrożenie

Zapisz czas (`date -u +%FT%TZ`), `gh workflow run deploy.yml --ref main`, a numer przebiegu weź z
`gh run list --workflow deploy.yml --branch main --event workflow_dispatch --json databaseId,createdAt` jako pierwszy
przebieg utworzony po zapisanym czasie (ponawiaj co 10 s do 2 minut; nigdy wcześniejszy). Czekaj w tle
(`gh run watch <id> --exit-status`). Czerwony przebieg: nic nie zostało opublikowane; padający job do raportu. Brak
potwierdzenia pełnego CI (`ci-verified`): `gh workflow run ci.yml --ref main`, po zielonym wyniku jedno ponowienie
wdrożenia, jeśli zdążysz.

## 5. Kontrola po wdrożeniu (N3)

Do 15 minut na synchronizację Argo CD (`status` co 2 minuty): aplikacja `shop` `Synced` i `Healthy` na wdrożonym
commicie, pody gotowe, bez restartów. Gdy `status` pokazuje `shop: closed`, sklep i API odpowiadają 502 z założenia:
pomiń sprawdzenia HTTP i zapisz to w raporcie. Inaczej `curl -sS -o /dev/null -w '%{http_code}'` na `https://worf.pl/`,
stronę kategorii i stronę produktu wziętą z odpowiedzi strony głównej i `https://admin.worf.pl/` (każdy kod poza 5xx),
a `curl -fsS https://api.worf.pl/health` osobno, z treścią: odpowiedź ma `"status":"ok"`. Błąd albo brak synchronizacji:
od razu powiadomienie na telefon („Wdrożenie <sha> na worf.pl: <objaw>”), krótka diagnoza (`status`, `failed`, Sentry
i Grafana tylko do odczytu) do raportu. Wersji nie cofasz.

## 6. Raport (N5)

Po każdym wdrożeniu albo przerwanej próbie. Wczytaj skill `artifact-design` i opublikuj stronę narzędziem Artifact
(tytuł „Wdrożenie nocne <data> <godzina>”, ikona `moon`), potem powiadomienie na telefon: jedno zdanie stanu i link.
Gdy publikacja albo powiadomienie się nie uda, podaj ścieżkę kopii w `~/.shop-night/`. Sekcje:

1. Podsumowanie: sesja, po co wdrożenie, stan worf.pl (rewizja przed i po).
2. Zmergowany PR: numer i link, tytuł, wynik przeglądu.
3. Promocja: kandydat, wynik `checks` i `e2e`, merge commit, synchronizacja, zmiany innych sesji w kandydacie.
4. Wdrożenie i kontrola: link do przebiegu, wynik każdego sprawdzenia.
5. Do decyzji właściciela: każdy wstrzymany krok i czego potrzebuje.
