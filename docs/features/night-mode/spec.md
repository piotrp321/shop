# NIGHT-MODE: nocny merge, promocja i wdrożenie

Raz na dobę, w nocy, sesja Claude Code bez udziału właściciela merguje gotowe PR-y do `develop`, promuje `develop`
do `main`, wdraża `main` na serwer demo i zostawia właścicielowi raport do porannego przejrzenia. Za dnia merge
i wdrożenie zostają na polecenie właściciela (`CLAUDE.md`, „Merge”, „Serwer, GitHub i bezpieczeństwo agentów”).

Zakres: skill `.claude/skills/night/SKILL.md` (przebieg), zadanie cykliczne aplikacji desktopowej Claude Code,
`CLAUDE.md`, `docs/adr/agent-security.md`, `docs/features/agent-security/spec.md` (P3, R5),
`docs/features/deploy/spec.md` (D4), `docs/features/ci/spec.md` („Promocja”), `infra/k8s/CLAUDE.md`,
`infra/k8s/README.md` (środowisko `production`, eksploatacja), `.github/workflows/deploy.yml` (komentarze).

## Decyzje właściciela

- N1. Tryb pełny: nocna sesja merguje, promuje i wdraża bez zatwierdzenia. Środowisko GitHub `production` nie ma
  wymaganego recenzenta; zostaje polityka gałęzi „tylko `main`” i sekret `DEPLOY_KEY` tylko w tym środowisku.
- N2. Do `develop` noc merguje PR, który: ma bazę `develop`, nie jest szkicem, jego autorem jest właściciel repozytorium
  (login konta `gh api user`), ma zielone `quick` na bieżącej głowie, nie ma konfliktów i przeszedł nocne `/code-review`
  na poziomie `medium` bez potwierdzonego znaleziska. PR od innego autora (także Dependabot, forki, boty) noc pomija
  i wymienia w raporcie.
- N3. Po wdrożeniu noc sprawdza serwer. Przy błędzie nie cofa wersji: wysyła od razu powiadomienie na telefon
  z diagnozą i opisuje stan w raporcie.
- N4. Uruchomienie: zadanie cykliczne aplikacji desktopowej na Macu właściciela, codziennie o 23:00 czasu polskiego.
  Bez włączonego Maca i otwartej aplikacji przebieg się nie odbywa.
- N5. Raport: prywatna strona (artefakt Claude) i powiadomienie na telefon z linkiem.

## Przebieg

Każdy krok zależy od poprzedniego tylko tam, gdzie to wynika z treści; krok, który się nie odbył, raport wymienia
z powodem. Noc nie wykonuje niczego, co wymaga zgody właściciela poza N1 i N2 (niżej, „Czego noc nie robi”).

1. **Stan wejściowy.** `git fetch`; lista otwartych PR-ów do `develop` i `main` przez bramkę pochodzenia
   (`tools/agent-security/github_trust.py prs`). Otwarty PR `promote/*` z poprzedniej nocy albo dnia: noc go kończy
   (krok 3) zamiast tworzyć nowego kandydata.
2. **Merge do `develop`** (N2), PR-y po kolei od najstarszego. Dla każdego `/code-review medium` na
   `develop...<głowa PR>`; znalezisko noc weryfikuje jak każda sesja. Potwierdzone znalezisko: PR zostaje otwarty, noc
   nie naprawia kodu, raport podaje znalezisko. Bez znaleziska: `gh pr merge <nr> --squash --delete-branch`; gdy inny
   otwarty PR ma bazę na gałęzi tego PR, najpierw jego retarget na `develop`. `quick` liczy się na głowie PR: `develop`
   nie wymaga gałęzi aktualnej, więc merge innego PR go nie unieważnia. PR-y `sync/*` merguje tylko krok 3, merge commitem.
3. **Promocja** (`docs/features/ci/spec.md`, „Promocja”), gdy drzewo `develop` różni się od drzewa `main` (porównanie
   drzew, bo merge commit synchronizacji jest tylko na `develop`): kandydat
   `promote/<data>`, pełne CI (`checks`, `e2e`), czekanie `.github/scripts/ci-wait.sh`. Zielone: merge commitem
   i synchronizacja `main` → `develop` (PR `sync/<data>`, merge commitem po zielonym `quick`). Czerwone: noc nie naprawia,
   zostawia PR otwarty i opisuje padające joby w raporcie; dalej bez wdrożenia.
4. **Wdrożenie**, gdy drzewo `main` różni się od drzewa gałęzi `deploy` i żaden warunek wstrzymania nie zachodzi:
   `gh workflow run deploy.yml --ref main`, czekanie na wynik przebiegu.
5. **Kontrola po wdrożeniu** (N3): Argo CD zsynchronizowane na wdrożonym commicie i pody gotowe (`make -C infra/k8s status`,
   tylko odczyt), sklep, panel i API odpowiadają (strona główna, strona kategorii, strona produktu, `/health` API) bez
   błędów 5xx. Błąd: powiadomienie na telefon od razu.
6. **Raport** (N5), zawsze, także gdy nic się nie wydarzyło albo przebieg się przerwał. Kopia robocza raportu leży poza
   repozytorium (`~/.shop-night/`), więc przerwany przebieg też ją zostawia.

### Warunki wstrzymania wdrożenia

Wdrożenie nie startuje, a raport podaje powód, gdy:

- istnieje plik okna serwera `~/.shop-server-window` (sesja, która ma okno pomiarowe albo inną operację na serwerze,
  zakłada go na początku okna i usuwa na końcu; treść: kto, co i do której godziny);
- promowany zakres wymaga przed albo po wdrożeniu operacji za zgodą właściciela (`reindex`, `restore`, `reinitialize`,
  `indexing-scale`, `generate`, `bootstrap` i inne cele z listy w `CLAUDE.md`): noc czyta opisy wszystkich PR-ów z zakresu
  `deploy..main` (numery z komunikatów commitów, także hotfixy) i zmienione specyfikacje i szuka kroków wdrożenia, kolejności albo operacji na serwerze;
- `make -C infra/k8s status` przed wdrożeniem pokazuje niezdrowy klaster;
- przebieg `deploy.yml` na `main` już trwa albo czeka.

### Okno

Przebieg kończy się do 10:00 czasu polskiego. Krok, który by je przekroczył (kolejny PR, promocja, wdrożenie), się nie
zaczyna; przebieg CI rozpoczęty przed końcem okna zostaje do dokończenia za dnia.

## Czego noc nie robi

- Nie używa bypassu rulesetów (`--admin`, API, przeglądarka) i nie merguje niczego bez wymaganych zielonych checków.
- Nie naprawia kodu, nie pisze commitów poza synchronizacją `main` → `develop`, nie osłabia testów.
- Nie uruchamia celów `infra/k8s` za zgodą (lista w `CLAUDE.md`) ani kroków runbooka „zgoda użytkownika” i „użytkownik”;
  z celów serwera używa tylko `status` i odczytu.
- Nie cofa wdrożenia (N3) i nie zmienia ustawień GitHuba (środowiska, rulesety, sekrety).
- Nie czyta treści z GitHuba z pominięciem bramki pochodzenia.

## Raport

Strona (artefakt Claude, prywatna), jeden plik na noc pod tym samym tytułem z datą, i powiadomienie na telefon z linkiem
i jednym zdaniem stanu. Treść:

- zmergowane PR-y (numer, tytuł, wynik przeglądu), pominięte PR-y z powodem;
- promocja: kandydat, wynik CI, merge commit, synchronizacja;
- wdrożenie: rewizja przed i po, link do przebiegu `deploy.yml`, wynik kontroli po wdrożeniu;
- wstrzymane albo przerwane kroki z powodem i tym, czego potrzebują od właściciela.

## Wymagane przed startem

- Środowisko `production` bez wymaganego recenzenta (N1). Źródło: użytkownik (Settings → Environments → `production`).
- Zadanie cykliczne aplikacji desktopowej (N4) w trybie uprawnień, który nie czeka na zgodę w oknie: przebieg nocny
  nie ma kogo zapytać; pierwsza noc potwierdza, że publikacja raportu i powiadomienie nie czekają na zgodę. Źródło: użytkownik zatwierdza utworzenie zadania.
- Skill `night` w głównym checkoucie (`.claude/skills` czytane są z głównego checkoutu, czyli z `main`); po promocji noc
  aktualizuje główny checkout, gdy jest czysty i stoi na `main`.

## Ryzyka

- Bez zatwierdzenia w środowisku `production` każda sesja z tokenem właściciela technicznie może wdrożyć o dowolnej
  porze; dziennym sesjom zabrania tego tylko zasada w `CLAUDE.md` (`docs/adr/agent-security.md`).
- Zmiana zmergowana w nocy trafia na serwer bez spojrzenia człowieka; zabezpieczeniem jest pełne CI kandydata,
  smoke test wdrożenia, przegląd `/code-review` i kontrola po wdrożeniu. Błąd po wdrożeniu czeka na właściciela do rana
  (etap demo dopuszcza przestój).
- Uśpiony Mac albo zamknięta aplikacja: przebieg się nie odbywa i raport nie powstaje.

## Kryteria akceptacji

1. Pierwsza noc z co najmniej jednym gotowym PR-em: PR zmergowany do `develop`, kandydat zmergowany do `main`,
   synchronizacja zmergowana, `deploy` równe czubkowi `main`, kontrola po wdrożeniu zielona, raport z linkiem na telefonie.
2. PR innego autora, szkic i PR z czerwonym `quick` zostają otwarte i są w raporcie z powodem.
3. Plik `~/.shop-server-window` wstrzymuje wdrożenie, a raport to podaje.
