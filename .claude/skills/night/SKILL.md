---
name: night
description: Autonomiczna praca na worf.pl bez właściciela w oknie nocnym (23:00–10:00 czasu polskiego) - merge własnego PR do develop, promocja develop do main, wdrożenie main, operacje na serwerze (reindex, indexing-scale, open/close, okno pomiarowe, diagnostyka), kontrola serwera i jeden poranny raport na telefon. Użyj, gdy w oknie nocnym sesja potrzebuje do dalszej pracy swojej zmiany na serwerze albo operacji na nim (np. pomiar PERF, przebudowa indeksu). Poza oknem nocnym nie używaj.
effort: high
---

# Praca w oknie nocnym

Specyfikacja i decyzje właściciela (N1–N6): `docs/features/night-mode/spec.md`. Ten skill to jedyne miejsce, w którym
sesja merguje, wdraża i uruchamia cele `infra/k8s` za zgodą bez polecenia w rozmowie. Godziny w raporcie są w czasie
polskim.

Cel: jak najwięcej skończonej pracy do rana, nie wykonanie procedury. Decydujesz sam, problemy rozwiązujesz sam (naprawa
u przyczyny, obejście w granicach zasad, zmiana kolejności pracy), nie pytasz właściciela i nie czekasz bezczynnie na
zgodę. Krok z wyjątków (niżej) pomiń,
zapisz w raporcie z rekomendacją i rób dalej wszystko, co od niego nie zależy; czekanie na inną sesję albo CI wypełniaj
inną pracą. Zapisuj przebieg na bieżąco do `~/.shop-night/<data>-<sesja>.html` (poza repozytorium i scratchpadem, który
bywa czyszczony), żeby przerwana praca też go zostawiła.

## Wolno i nie wolno (N6)

- Wolno bez zgody, gdy potrzebuje tego praca sesji albo wdrożenie: każdy cel `infra/k8s/Makefile` za zgodą spoza
  wyjątków, m.in. `reindex`, `indexing-scale`, `open`, `close`, `measure`, cele diagnostyki PERF
  (`profiler`, `profiler-forward`, `node-inspect`, `search-slowlog`, `pg-top RESET=1`), `search-cache-clear`,
  `failed-retry`, `failed-remove` (nigdy webhooka płatności), i kroki runbooka „zgoda użytkownika” spoza wyjątków.
  Skryptom, które pytają o `tak`, podajesz je sam. Zasady samych celów zostają (`infra/k8s/CLAUDE.md`, „Cele
  Makefile”: `KUBE_DIR` na jedną operację, `reindex` nie w trakcie wdrożenia, gotowa replika `worker-indexing`, pełna
  weryfikacja W13 przed pierwszym i po ostatnim pomiarze okna, wyłączenie diagnostyki na końcu okna). Pomiar: skill
  `perf` (sprawdzenie obciążenia hosta, przebieg spod obciążenia jest porównawczy).
- Nie wolno bez zgody w rozmowie: `generate`, `accounts`, `create-admin`, `otp-reset`, `bootstrap`, kroki runbooka „użytkownik”, zmiana ustawień GitHuba i VPS-a, bypass
  rulesetów (`--admin`, API, przeglądarka), merge bez wymaganych zielonych checków, merge cudzych PR-ów i hotfixów.
  Przed krokiem, który usuwa albo zastępuje dane demo, raport mówi jednym zdaniem, co zniknie i ile trwa odtworzenie.

## 0. Warunki i plan nocy

- `TZ=Europe/Warsaw date`: nowy krok (promocja, wdrożenie, `reindex`, okno pomiarowe) zaczynasz od 23:00 do 10:00.
  10:00 nie przerywa kroku już rozpoczętego: dokończ go razem z operacjami, których wymaga (np. `reindex` po wdrożeniu),
  przywróć poprawny stan serwera (kontrola z kroku 5, diagnostyka wyłączona, sklep w zastanym stanie) i zaktualizuj
  raport. Szacowany czas kroku (np. `reindex` 10 mln produktów trwa godziny) trafia do planu nocy i raportu.
- `HOST` i `SSH_OPTS` serwera zna sesja z pracy na serwerze (adresu nie ma w repozytorium). Bez nich kroki 3–6 się
  nie odbywają.
- Właściciel to `gh api user --jq .login`. PR-y czytasz tylko przez bramkę `tools/agent-security/github_trust.py prs`
  (zawsze dodaje `number`, `author` jako login i `url`).
- Plan nocy, zanim cokolwiek zmergujesz: zakres `origin/deploy..origin/develop` (to, co wdroży promocja). Numery PR-ów
  z `(#NNN)` w `git log --format=%s origin/deploy..origin/develop` (także hotfixy i PR-y z wnętrza epików), opisy przez
  bramkę (`github_trust.py prs --state merged --limit 500 --json number,title,body`, bez `--base`, bo PR-y epików mają
  bazę `epic/*`) i zmienione specyfikacje. Wypisz operacje przed i po wdrożeniu (kroki wdrożenia, kolejność, `reindex`,
  `indexing-scale`, `open`, `close`, zmiana kształtu wiadomości, operacje na danych) i swoje operacje na serwerze.
  Numer, którego nie ma w wyniku bramki, albo operacja z wyjątków wstrzymuje wdrożenie: zapisz to od razu w raporcie
  i rób pracę, która wdrożenia nie wymaga. Po promocji (krok 2) zakres jest już pewny: powtórz plan dla
  `origin/deploy..origin/main` i popraw w raporcie operacje i szacowany czas.

## 1. Własny PR do `develop` (N2)

Tylko PR gałęzi, nad którą pracuje ta sesja: baza `develop`, nie szkic, autor równy właścicielowi, zielone `quick` na
głowie (`gh pr checks <nr> --required`; trwające CI czekaj `.github/scripts/ci-wait.sh <sha>` w tle), przegląd
`/code-review` na `develop...<gałąź>` bez potwierdzonego znaleziska (`CLAUDE.md`, „Epik, testy, przegląd”). Inny otwarty PR z bazą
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

## 3. Okno serwera i warunki wdrożenia

Okno serwera to plik `~/.shop-server-window` z jedną linią `<sesja>, <co>, do <godzina>`, gdzie `<sesja>` to unikalna
nazwa sesji (nazwa worktree). Te same zasady stosuje skill `perf`.

- **Zajęcie** przed pierwszą operacją na serwerze (wdrożenie albo cel `infra/k8s`), atomowo, bez osobnego sprawdzenia:
  `(set -C; printf '%s\n' "<sesja>, <co>, do <godzina>" > ~/.shop-server-window)` (`noclobber` tworzy plik tylko, gdy
  go nie ma).
- **Własne okno:** gdy zajęcie się nie uda, a plik zaczyna się od `<sesja>, `, okno już masz: pracuj dalej, a nową
  godzinę albo zakres wpisz zwykłym `printf … > ~/.shop-server-window` (nadpisujesz tylko swój plik).
- **Cudze okno:** zacytuj plik, napisz do tej sesji albo ponów później i w tym czasie rób inną pracę.
- **Przeterminowane cudze okno** (godzina minęła, a jego sesja nie pracuje): usuwasz je tylko pod blokadą sprzątania
  i tylko, gdy plik jest dalej tym samym, przeterminowanym, jednym poleceniem:
  `(set -C; : > ~/.shop-server-window.cleanup) && { [ "$(cat ~/.shop-server-window)" = "<przeczytana treść>" ] && mv
  ~/.shop-server-window ~/.shop-night/stale-window-$(date +%s); rm -f ~/.shop-server-window.cleanup; }`, potem zajęcie
  jak wyżej. Aktywnego okna to nie usunie: nowego pliku nikt nie założy, dopóki stary istnieje, a sprawdzenie treści
  i przeniesienie robi tylko posiadacz blokady sprzątania.
- **Zwolnienie:** usuń plik po ostatniej operacji (tylko własny).

`git fetch origin`. Wdrażasz, gdy drzewo `origin/main` różni się od drzewa `origin/deploy`
(`git diff --quiet origin/deploy origin/main` kończy się kodem 1). Wstrzymaj (powód do raportu), gdy:

- plan nocy (krok 0, dla zakresu `origin/deploy..origin/main`) zawiera operację z wyjątków albo numer PR-a spoza wyniku
  bramki;
- `make -C infra/k8s status HOST=… SSH_OPTS=…` pokazuje niezdrowy klaster albo niezsynchronizowane aplikacje Argo CD,
  chyba że to skutek wcześniejszego wdrożenia, a `main` niesie naprawę: wtedy wdrożenie naprawcze idzie i opisuje to
  raport;
- `gh run list --workflow deploy.yml --branch main --status in_progress` albo `--status waiting` nie jest puste.

## 4. Wdrożenie

Najpierw operacje „przed wdrożeniem” z planu nocy. Zapisz czas (`date -u +%FT%TZ`), `gh workflow run deploy.yml --ref
main`, a numer przebiegu weź z `gh run list --workflow deploy.yml --branch main --event workflow_dispatch --json
databaseId,createdAt` jako pierwszy przebieg utworzony po zapisanym czasie (ponawiaj co 10 s do 2 minut; nigdy
wcześniejszy). Czekaj w tle (`gh run watch <id> --exit-status`). Czerwony przebieg: nic nie zostało opublikowane;
padający job do raportu, naprawa u przyczyny, jeśli to Twoja zmiana. Brak potwierdzenia pełnego CI (`ci-verified`):
`gh workflow run ci.yml --ref main`, po zielonym wyniku jedno ponowienie wdrożenia, jeśli zdążysz. Po synchronizacji
Argo CD (krok 5) operacje „po wdrożeniu” z planu nocy w opisanej kolejności (np. `reindex` po zmianie definicji indeksu
albo formatu dokumentu, z `KUBE_DIR` i `tak`).

## 5. Kontrola po wdrożeniu i po operacji zmieniającej serwer (N3)

Do 15 minut na synchronizację Argo CD (`status` co 2 minuty): aplikacja `shop` `Synced` i `Healthy` na wdrożonym
commicie, pody gotowe, bez restartów. Gdy `status` pokazuje `shop: closed`, sklep i API odpowiadają 502 z założenia:
pomiń sprawdzenia HTTP i zapisz to w raporcie. Inaczej `curl -sS -o /dev/null -w '%{http_code}'` na `https://worf.pl/`,
stronę kategorii i stronę produktu wziętą z odpowiedzi strony głównej i `https://admin.worf.pl/` (każdy kod poza 5xx),
a `curl -fsS https://api.worf.pl/health` osobno, z treścią: odpowiedź ma `"status":"ok"`. Po `reindex` także koniec Joba
i alias na nowym indeksie (wyjście celu). Błąd albo brak synchronizacji: od razu powiadomienie na telefon („worf.pl
po <operacja/sha>: <objaw>”), krótka diagnoza (`status`, `failed`, Sentry i Grafana tylko do odczytu) do raportu
i naprawa u przyczyny zwykłą drogą (PR do `develop` albo revert własnej zmiany, promocja, wdrożenie), jeśli zdążysz.
Ręcznie wersji nie cofasz.

## 6. Praca sesji na serwerze (N6)

Pomiary, diagnostyka, przebudowa indeksu, otwarcie albo zamknięcie sklepu i inne operacje spoza wyjątków, których
potrzebuje zadanie sesji, z zasadami celów i skillem `perf`. Każdą operację (cel, parametry, czas startu i końca, wynik)
dopisz do kopii raportu. Na końcu okna: diagnostyka wyłączona (`profiler ON=0`, `search-slowlog ON=0`), konta testowe
panelu wyłączone (`test-accounts ON=0`, także po przerwanym pomiarze), Joby i `KUBE_DIR`
usunięte, sklep w stanie, w jakim go zastałeś, chyba że zadanie wymagało zmiany (wtedy raport to podaje), plik okna
serwera usunięty.

## 7. Raport poranny (N5)

Jedna strona na sesję i noc. Wczytaj skill `artifact-design` i opublikuj stronę narzędziem Artifact po pierwszym kroku
(tytuł „Noc <data>: <sesja>”, ikona `moon`) i od razu zapisz jej adres w kopii w `~/.shop-night/`. Potem aktualizuj ją
po każdym kroku pod tym adresem (publikacja z `url`, po kompaktowaniu albo restarcie sesji najpierw `read`), żeby noc
miała jedną stronę.
Gdy kończysz nocną pracę, najpóźniej o 10:00: ostatnia aktualizacja i powiadomienie na telefon z jednym zdaniem stanu
i linkiem. Wcześniej powiadamiasz tylko o awarii serwera (krok 5). Gdy publikacja albo powiadomienie się nie uda, podaj
ścieżkę kopii w `~/.shop-night/`. Sekcje:

1. Podsumowanie: co sesja zrobiła w nocy i po co, stan worf.pl rano (rewizja, sklep otwarty czy zamknięty, zdrowie,
   konta testowe panelu wyłączone według `status`; włączone bez zajętego okna sesja wyłącza i podaje).
2. Zmergowane PR-y: numer i link, tytuł, wynik przeglądu.
3. Promocja: kandydat, wynik `checks` i `e2e`, merge commit, synchronizacja, zmiany innych sesji w kandydacie.
4. Wdrożenia i kontrola: link do przebiegu, wynik każdego sprawdzenia.
5. Operacje na serwerze: cel, czas, wynik; wyniki pomiarów i wnioski (przebieg porównawczy oznaczony).
6. Do decyzji właściciela: każdy pominięty krok, czego potrzebuje i rekomendacja.
