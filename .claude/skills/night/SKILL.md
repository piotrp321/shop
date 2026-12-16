---
name: night
description: Autonomiczna praca na worf.pl bez właściciela w oknie nocnym (23:00–10:00 czasu polskiego) - merge własnego PR do develop, promocja develop do main (merge do main wdraża), operacje na serwerze (reindex, open/close, okno pomiarowe, diagnostyka), kontrola serwera i jeden poranny raport na telefon. Użyj, gdy w oknie nocnym sesja potrzebuje do dalszej pracy swojej zmiany na serwerze albo operacji na nim (np. pomiar PERF, przebudowa indeksu). Poza oknem nocnym nie używaj.
effort: high
---

# Praca w oknie nocnym

Specyfikacja i decyzje właściciela (N1–N6): `docs/features/night-mode/spec.md`. Ten skill to jedyne miejsce, w którym
sesja merguje, wdraża i uruchamia operacje na serwerze bez polecenia w rozmowie. Godziny w raporcie są w czasie polskim.

Cel: jak najwięcej skończonej pracy do rana, nie wykonanie procedury. Decydujesz sam, problemy rozwiązujesz sam
(naprawa u przyczyny, obejście w granicach zasad, zmiana kolejności pracy), nie pytasz właściciela i nie czekasz
bezczynnie. Krok z wyjątków (niżej) pomiń, zapisz w raporcie z rekomendacją i rób dalej to, co od niego nie zależy;
czekanie na inną sesję albo CI wypełniaj inną pracą. Przebieg zapisuj na bieżąco do `~/.shop-night/<data>-<sesja>.html`.

## Wolno i nie wolno (N6)

- Wolno, gdy potrzebuje tego praca sesji albo wdrożenie: merge własnego PR-a do `develop`, promocja do `main` (merge do
  `main` wdraża), cele `infra/k8s/Makefile` i `kubectl` spoza wyjątków, m.in. `reindex`, `open`, `close`, `measure`,
  diagnostyka PERF (`profiler`, `profiler-forward`, `node-inspect`, `search-slowlog`, `pg-top RESET=1`), wdrożenie z
  profilerem (`gh workflow run deploy.yml --ref main -f profiler=true`), skalowanie workerów, ponowienie albo usunięcie
  wiadomości z `failed` (nigdy webhooka płatności). `reindex` nie w trakcie wdrożenia. Pomiar: skill `perf`.
- Nie wolno: `generate`, `accounts`, `create-admin`, `otp-reset`, `bootstrap`, kroki runbooka „użytkownik”, zmiana
  ustawień GitHuba i VPS-a, bypass rulesetów (`--admin`, API, przeglądarka), merge bez wymaganych zielonych checków,
  merge cudzych PR-ów i hotfixów. Przed krokiem, który usuwa albo zastępuje dane demo, raport mówi jednym zdaniem, co
  zniknie i ile trwa odtworzenie.

## 0. Warunki i plan nocy

- `TZ=Europe/Warsaw date`: nowy krok (promocja, `reindex`, okno pomiarowe) zaczynasz od 23:00 do 10:00. 10:00 nie
  przerywa kroku rozpoczętego: dokończ go z operacjami, których wymaga, przywróć poprawny stan serwera (krok 4) i
  zaktualizuj raport.
- `HOST` i `SSH_OPTS` serwera oraz `KUBECONFIG` zna sesja z pracy na serwerze (adresu nie ma w repozytorium). Bez nich
  kroki 3–5 się nie odbywają.
- Właściciel to `gh api user --jq .login`. PR-y czytasz tylko przez bramkę `tools/agent-security/github_trust.py prs`.
- Plan nocy przed pierwszym merge'em: wdrożona rewizja to `release` z `curl -fsS https://api.worf.pl/health`. Zakres
  promocji `<release>..origin/develop`: numery PR-ów z `(#NNN)` w `git log --format=%s`, ich opisy przez bramkę
  (`github_trust.py prs --state merged --limit 500 --json number,title,body`) i zmienione specyfikacje. Wypisz operacje
  przed i po wdrożeniu (`reindex`, `open`, `close`, operacje na danych) i swoje operacje na serwerze. Numer spoza wyniku
  bramki albo operacja z wyjątków wstrzymuje promocję: zapisz to w raporcie i rób pracę, która wdrożenia nie wymaga.

## 1. Własny PR do `develop` (N2)

Tylko PR gałęzi tej sesji: baza `develop`, nie szkic, autor równy właścicielowi, zielone `quick` na głowie
(`gh pr checks <nr> --required`; trwające CI czekaj `.github/scripts/ci-wait.sh <sha>` w tle), `/code-review` na
`develop...<gałąź>` (niezależny subagent, jak w głównym `CLAUDE.md`) bez potwierdzonego znaleziska. Inny otwarty PR z bazą na tej gałęzi: najpierw
`gh pr edit <tamten> --base develop`. Potem `gh pr merge <nr> --squash --delete-branch --match-head-commit <sha>`;
nigdy `--admin`. Następnie `git fetch origin`.

## 2. Promocja i wdrożenie (`docs/features/ci/spec.md`, „Promocja”)

`git fetch origin`. Otwarty PR `promote/*` innej sesji: czekaj na jego koniec (`ci-wait.sh`). Gdy drzewa się różnią
(`git diff --quiet origin/main origin/develop` kończy się kodem 1):

1. `git merge-base --is-ancestor origin/main origin/develop`; gdy nie, najpierw synchronizacja (punkt 4); otwarty PR
   `sync/*` mergujesz zamiast zakładać nowy.
2. Operacje „przed wdrożeniem” z planu nocy. `git push origin origin/develop:refs/heads/promote/<data>`,
   `gh pr create --base main --head promote/<data>` z listą epików (`git log --first-parent --oneline
   origin/main..origin/develop`).
3. Czekaj w tle `ci-wait.sh <sha>`. Zielone `checks` i `e2e`: `gh pr merge <nr> --merge --delete-branch
   --match-head-commit <sha>`; push do `main` uruchamia `deploy.yml` (kolejne wdrożenia czekają w `concurrency`).
   Czekaj na przebieg (`gh run list --workflow deploy.yml --branch main --limit 1`, potem `gh run watch <id>
   --exit-status` w tle). Czerwone CI kandydata z powodu Twojej zmiany: zamknij go, naprawa PR-em do `develop` i nowy
   kandydat; z innego powodu: kandydat zostaje, padające joby (nazwa joba i testu) do raportu.
4. Synchronizacja `main` → `develop` jak w specyfikacji CI (gałąź `sync/<data>`), merge commitem po zielonym `quick`
   (`gh pr merge <nr> --merge --delete-branch`), potem `git fetch origin`.
5. Główny checkout: `git -C <główny checkout> pull --ff-only`, tylko gdy jest czysty i stoi na `main`.

Po wdrożeniu operacje „po wdrożeniu” z planu nocy w opisanej kolejności (np. `reindex` po zmianie definicji indeksu).

## 3. Praca sesji na serwerze (N6)

Pomiary, diagnostyka, przebudowa indeksu, otwarcie albo zamknięcie sklepu i inne operacje spoza wyjątków, których
potrzebuje zadanie sesji. Każdą operację (cel, parametry, czas startu i końca, wynik) dopisz do raportu. Na końcu:
diagnostyka wyłączona (`profiler ON=0`, `search-slowlog ON=0`), konta testowe panelu wyłączone (`test-accounts ON=0`,
także po przerwanym pomiarze), ręcznie zmienione repliki przywrócone, sklep w stanie, w jakim go zastałeś, chyba że
zadanie wymagało zmiany (raport to podaje).

## 4. Kontrola po wdrożeniu i po operacji zmieniającej serwer (N3)

`make -C infra/k8s status HOST=… SSH_OPTS=…`: aplikacja `shop` `Synced` i `Healthy` na wdrożonym commicie, pody
gotowe, bez restartów. Gdy `status` pokazuje `shop: closed`, sklep i API odpowiadają 502 z założenia: pomiń HTTP i
zapisz to. Inaczej `curl -sS -o /dev/null -w '%{http_code}'` na `https://store.worf.pl/`, stronę kategorii, stronę produktu
i `https://admin.worf.pl/` (każdy kod poza 5xx), a `curl -fsS https://api.worf.pl/health` z `"status":"ok"`. Błąd: od
razu powiadomienie na telefon („worf.pl po <operacja/sha>: <objaw>”), krótka diagnoza (`status`, Sentry i Grafana do
odczytu) i naprawa u przyczyny zwykłą drogą (PR do `develop` albo revert własnej zmiany, promocja), jeśli zdążysz.

## 5. Raport poranny (N5)

Jedna strona na sesję i noc. Wczytaj skill `artifact-design`, opublikuj stronę narzędziem Artifact po pierwszym kroku
(tytuł „Noc <data>: <sesja>”, ikona `moon`) i zapisz jej adres w kopii w `~/.shop-night/`; potem aktualizuj ją po
każdym kroku pod tym adresem. Najpóźniej o 10:00 ostatnia aktualizacja i powiadomienie na telefon z jednym zdaniem stanu
i linkiem; wcześniej powiadamiasz tylko o awarii (krok 4). Gdy publikacja albo powiadomienie się nie uda, podaj ścieżkę
kopii. Sekcje:

1. Podsumowanie: co sesja zrobiła i po co, stan worf.pl rano (rewizja, sklep otwarty czy zamknięty, zdrowie, konta
   testowe panelu wyłączone).
2. Zmergowane PR-y: numer i link, tytuł, wynik przeglądu.
3. Promocja i wdrożenie: kandydat, wynik `checks` i `e2e`, merge commit, przebieg `deploy.yml`, synchronizacja.
4. Operacje na serwerze: cel, czas, wynik; pomiary i wnioski (przebieg porównawczy oznaczony).
5. Do decyzji właściciela: każdy pominięty krok, czego potrzebuje i rekomendacja.
