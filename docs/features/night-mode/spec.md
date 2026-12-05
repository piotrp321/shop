# NIGHT-MODE: wdrożenie na żądanie sesji w oknie nocnym

Codziennie od 23:00 do 10:00 czasu polskiego (okno nocne) sesja Claude Code, która do dalszej pracy potrzebuje swojej
zmiany na serwerze demo (np. pomiar programu PERF), sama merguje swój PR do `develop`, promuje `develop` do `main`,
wdraża `main` i sprawdza serwer, bez polecenia właściciela (skill `night`). Właściciel dostaje raport każdego takiego
wdrożenia. Poza oknem nocnym merge i wdrożenie zostają na polecenie właściciela (`CLAUDE.md`, „Merge”, „Serwer, GitHub
i bezpieczeństwo agentów”). Przebiegu bez żądania sesji (zadania cyklicznego) nie ma.

Zakres: skill `.claude/skills/night/SKILL.md` (przebieg), `CLAUDE.md`, `docs/adr/agent-security.md`,
`docs/features/agent-security/spec.md` (P3, R5), `docs/features/deploy/spec.md` (D4), `docs/features/ci/spec.md`
(„Promocja”), `infra/k8s/CLAUDE.md`, `infra/k8s/README.md` (środowisko `production`, eksploatacja),
`.github/workflows/deploy.yml` (komentarze).

## Decyzje właściciela

- N1. Wdrożenie nie wymaga zatwierdzenia: środowisko GitHub `production` nie ma wymaganego recenzenta; zostaje polityka
  gałęzi „tylko `main`” i sekret `DEPLOY_KEY` tylko w tym środowisku.
- N2. W oknie nocnym sesja może sama: zmergować do `develop` własny PR (ten, nad którym pracuje), promować `develop` do
  `main` i wdrożyć `main`. Cudzych PR-ów do `develop` nie merguje.
- N3. Po wdrożeniu sesja sprawdza serwer. Przy błędzie nie cofa wersji: wysyła od razu powiadomienie na telefon
  z diagnozą i opisuje stan w raporcie.
- N4. Okno nocne: codziennie 23:00–10:00 czasu polskiego. Poza nim zasady dzienne.
- N5. Raport: prywatna strona (artefakt Claude) po każdym wdrożeniu albo przerwanej próbie i powiadomienie na telefon
  z linkiem.

## Przebieg

1. **Warunki.** Jest okno nocne, a sesja potrzebuje zmiany na serwerze do dalszej pracy. Krok, który by wyszedł poza
   10:00 (promocja, wdrożenie), się nie zaczyna.
2. **Własny PR do `develop`:** baza `develop`, nie szkic, autor to właściciel repozytorium, zielone `quick` na głowie,
   przegląd całości (`/code-review`, jak przed każdym PR) bez potwierdzonego znaleziska;
   `gh pr merge <nr> --squash --delete-branch`.
3. **Promocja** (`docs/features/ci/spec.md`, „Promocja”), gdy drzewo `develop` różni się od drzewa `main`: kandydat
   `promote/<data>`, pełne CI (`checks`, `e2e`), merge commitem, synchronizacja `main` → `develop`. Promocja niesie też
   zmiany innych sesji, które już są w `develop`. Czerwone CI z powodu zmiany sesji: naprawa u przyczyny i nowy
   kandydat; z innego powodu: kandydat zostaje, raport go opisuje, bez wdrożenia. Otwarty kandydat innej sesji: sesja
   czeka na jego koniec zamiast tworzyć drugiego.
4. **Wdrożenie**, gdy drzewo `main` różni się od drzewa gałęzi `deploy` i żaden warunek wstrzymania nie zachodzi:
   `gh workflow run deploy.yml --ref main`, czekanie na wynik przebiegu.
5. **Kontrola po wdrożeniu** (N3): Argo CD zsynchronizowane na wdrożonym commicie i pody gotowe (`make -C infra/k8s status`,
   tylko odczyt), sklep, panel i API odpowiadają bez błędów 5xx, a `/health` API zwraca `"status":"ok"`. Zamknięty sklep
   (`shop: closed` w `status`) odpowiada 502 z założenia: wtedy sprawdzenia HTTP się nie odbywają, a raport to podaje.
6. **Raport** (N5).

### Warunki wstrzymania wdrożenia

Wdrożenie nie startuje, a raport podaje powód, gdy:

- istnieje plik okna serwera `~/.shop-server-window` innej sesji (sesja, która ma okno pomiarowe albo inną operację na
  serwerze, zakłada go na początku okna i usuwa na końcu; treść: kto, co i do której godziny); sesja czeka na jego
  usunięcie albo pisze do jego właściciela;
- zakres `deploy..main` wymaga przed albo po wdrożeniu operacji za zgodą właściciela (`reindex`, `restore`, `reinitialize`,
  `indexing-scale`, `generate`, `open`, `close`, `bootstrap` i inne cele z listy w `CLAUDE.md`): sesja czyta opisy wszystkich
  PR-ów z zakresu (numery z komunikatów commitów, także hotfixy) i zmienione specyfikacje;
- `make -C infra/k8s status` przed wdrożeniem pokazuje niezdrowy klaster;
- przebieg `deploy.yml` na `main` już trwa albo czeka.

## Czego sesja w oknie nocnym nie robi

- Nie używa bypassu rulesetów (`--admin`, API, przeglądarka) i nie merguje niczego bez wymaganych zielonych checków.
- Nie merguje cudzych PR-ów do `develop` ani hotfixów do `main`.
- Nie uruchamia celów `infra/k8s` za zgodą (lista w `CLAUDE.md`) ani kroków runbooka „zgoda użytkownika” i „użytkownik”;
  okno pomiarowe na serwerze dalej wymaga zgody (`docs/features/performance-program/plan.md`).
- Nie cofa wdrożenia (N3) i nie zmienia ustawień GitHuba (środowiska, rulesety, sekrety).
- Nie czyta treści z GitHuba z pominięciem bramki pochodzenia.

## Raport

Strona (artefakt Claude, prywatna) i powiadomienie na telefon z linkiem i jednym zdaniem stanu: sesja i powód
wdrożenia, zmergowany PR, kandydat i wynik CI, rewizja przed i po, link do przebiegu `deploy.yml`, wynik kontroli po
wdrożeniu, wstrzymane kroki i to, czego potrzebują od właściciela. Kopia robocza leży w `~/.shop-night/` (poza
repozytorium), więc przerwana próba też ją zostawia.

## Wymagane przed startem

- Środowisko `production` bez wymaganego recenzenta (N1). Źródło: użytkownik (Settings → Environments → `production`).
- Skill `night` w głównym checkoucie (`.claude/skills` czytane są z głównego checkoutu, czyli z `main`).
- Sesja pracująca w nocy działa w trybie uprawnień, który nie czeka na zgodę; pierwsze nocne wdrożenie potwierdza, że
  publikacja raportu i powiadomienie nie czekają na zgodę.

## Ryzyka

- Bez zatwierdzenia w środowisku `production` każda sesja z tokenem właściciela technicznie może wdrożyć o dowolnej
  porze; poza oknem nocnym zabrania tego tylko zasada w `CLAUDE.md` (`docs/adr/agent-security.md`).
- Zmiana trafia na serwer bez spojrzenia człowieka; zabezpieczeniem jest pełne CI kandydata, smoke test wdrożenia,
  przegląd i kontrola po wdrożeniu. Błąd po wdrożeniu czeka na właściciela do rana (etap demo dopuszcza przestój).
- Dwie sesje w jednej nocy: promocja jednej niesie zmiany drugiej, a wdrożenie jednej może unieważnić pomiar drugiej;
  chroni przed tym plik okna serwera.

## Kryteria akceptacji

1. Pierwsze nocne wdrożenie na żądanie sesji: jej PR w `develop`, kandydat w `main`, synchronizacja zmergowana,
   `deploy` równe czubkowi `main`, kontrola po wdrożeniu zielona, raport z linkiem na telefonie.
2. Plik `~/.shop-server-window` innej sesji wstrzymuje wdrożenie, a raport to podaje.
3. Poza oknem nocnym sesja nie merguje i nie wdraża bez polecenia właściciela.
