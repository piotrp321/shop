# NIGHT-MODE: autonomiczna praca sesji w oknie nocnym

Codziennie od 23:00 do 10:00 czasu polskiego (okno nocne) sesja Claude Code pracuje bez właściciela i bez czekania na
jego zgodę (skill `night`): sama merguje swój PR do `develop`, promuje `develop` do `main`, wdraża `main`, uruchamia na
serwerze demo cele `infra/k8s/Makefile`, których potrzebuje jej praca albo wdrożenie (przebudowa indeksu, okno
pomiarowe, diagnostyka, otwarcie i zamknięcie sklepu), i rano zostawia właścicielowi jeden raport. Celem jest jak
najwięcej skończonej pracy do rana, nie realizacja procedur: sesja sama decyduje i rozwiązuje problemy, a krok, którego
nie może wykonać, zapisuje do raportu i robi dalej to, co od niego nie zależy. Poza oknem nocnym merge, wdrożenie i operacje na serwerze zostają na polecenie właściciela
(`CLAUDE.md`, „Merge”, „Serwer, GitHub i bezpieczeństwo agentów”). Przebiegu bez żądania sesji (zadania cyklicznego)
nie ma.

Zakres: skill `.claude/skills/night/SKILL.md` (przebieg), `CLAUDE.md`, `docs/adr/agent-security.md`,
`docs/features/agent-security/spec.md` (P3, R5), `docs/features/deploy/spec.md` (D4), `docs/features/ci/spec.md`
(„Promocja”), `docs/features/performance-program/plan.md` (zasada 9), `infra/k8s/CLAUDE.md` („Cele Makefile”),
`infra/k8s/README.md` (środowisko `production`, eksploatacja), `.github/workflows/deploy.yml` (komentarze).

## Decyzje właściciela

- N1. Wdrożenie nie wymaga zatwierdzenia: środowisko GitHub `production` nie ma wymaganego recenzenta; zostaje polityka
  gałęzi „tylko `main`” i sekret `DEPLOY_KEY` tylko w tym środowisku.
- N2. W oknie nocnym sesja może sama: zmergować do `develop` własny PR (ten, nad którym pracuje), promować `develop` do
  `main` i wdrożyć `main`. Cudzych PR-ów do `develop` nie merguje.
- N3. Po wdrożeniu sesja sprawdza serwer. Przy błędzie wysyła od razu powiadomienie na telefon z diagnozą i naprawia
  przyczynę zwykłą drogą (PR do `develop` albo revert własnej zmiany, promocja, wdrożenie); wersji nie cofa ręcznie
  (wdraża się tylko czubek `main`).
- N4. Okno nocne: codziennie 23:00–10:00 czasu polskiego. Poza nim zasady dzienne.
- N5. Raport: jedna prywatna strona (artefakt Claude) na sesję i noc, uzupełniana w trakcie, skończona rano (najpóźniej
  o 10:00 albo gdy sesja kończy nocną pracę), i powiadomienie na telefon z linkiem. Wcześniejsze powiadomienie tylko
  przy awarii serwera (N3).
- N6. W oknie nocnym zgodę właściciela na operację na serwerze (`CLAUDE.md`, `infra/k8s/CLAUDE.md`, „Cele Makefile”,
  kroki runbooka „zgoda użytkownika”) zastępuje potrzeba pracy sesji albo wdrożenia: sesja sama uruchamia na worf.pl
  `reindex`, `indexing-scale`, `open`, `close`, okno pomiarowe (`measure`, cele diagnostyki PERF, `search-cache-clear`), `failed-retry`, `failed-remove` (nigdy webhooka płatności) i inne cele za zgodą, a skryptom,
  które pytają o `tak`, podaje je sama. Wyjątki w „Czego sesja w oknie nocnym nie robi”.

## Przebieg

1. **Warunki.** Jest okno nocne, a sesja potrzebuje do dalszej pracy zmiany na serwerze albo operacji na nim. Nowy krok
   (promocja, wdrożenie, przebudowa indeksu, okno pomiarowe) zaczyna się przed 10:00. 10:00 nie przerywa kroku
   rozpoczętego: sesja kończy go z operacjami, których wymaga, przywraca poprawny stan serwera i aktualizuje raport.
2. **Plan nocy.** Przed pierwszym krokiem sesja zbiera wszystko, czego noc wymaga: zakres `deploy..main` i tego, co
   doniesie promocja (opisy PR-ów i zmienione specyfikacje: kroki wdrożenia, kolejność, przebudowa indeksu, zmiana
   kształtu wiadomości, operacje na danych), swoje operacje na serwerze, ich kolejność i szacowany czas. Krok z wyjątków N6 trafia do
   raportu od razu, a reszta nocy idzie bez niego. Po promocji sesja powtarza plan dla rzeczywistego zakresu
   `deploy..main` i poprawia operacje i czas.
3. **Własny PR do `develop`:** baza `develop`, nie szkic, autor to właściciel repozytorium, zielone `quick` na głowie,
   przegląd całości (`/code-review`, jak przed każdym PR) bez potwierdzonego znaleziska;
   `gh pr merge <nr> --squash --delete-branch`.
4. **Promocja** (`docs/features/ci/spec.md`, „Promocja”), gdy drzewo `develop` różni się od drzewa `main`: kandydat
   `promote/<data>`, pełne CI (`checks`, `e2e`), merge commitem, synchronizacja `main` → `develop`. Promocja niesie też
   zmiany innych sesji, które już są w `develop`. Czerwone CI z powodu zmiany sesji: naprawa u przyczyny i nowy
   kandydat; z innego powodu: kandydat zostaje, raport go opisuje, bez wdrożenia. Otwarty kandydat innej sesji: sesja
   czeka na jego koniec zamiast tworzyć drugiego.
5. **Okno serwera.** Na czas wdrożenia i operacji sesja zajmuje plik `~/.shop-server-window` (kto, co, do której
   godziny) atomowo (`set -C`, tworzenie tylko, gdy pliku nie ma) i usuwa go na końcu; okno, które już ma, wykorzystuje dalej.
   Przeterminowany plik sesji, która nie pracuje, usuwa tylko pod blokadą sprzątania i po sprawdzeniu, że to dalej ten
   sam plik, więc aktywnego okna nie usunie (skill `night`, krok 3).
6. **Wdrożenie**, gdy drzewo `main` różni się od drzewa gałęzi `deploy` i żaden warunek wstrzymania nie zachodzi:
   operacje przed wdrożeniem z opisów PR-ów, `gh workflow run deploy.yml --ref main`, czekanie na wynik przebiegu,
   operacje po wdrożeniu (np. `reindex` po zmianie definicji indeksu albo formatu dokumentu) w kolejności z opisów.
7. **Kontrola po wdrożeniu i po każdej operacji zmieniającej serwer** (N3): Argo CD zsynchronizowane na wdrożonym
   commicie i pody gotowe (`make -C infra/k8s status`, tylko odczyt), sklep, panel i API odpowiadają bez błędów 5xx,
   a `/health` API zwraca `"status":"ok"`. Zamknięty sklep (`shop: closed` w `status`) odpowiada 502 z założenia: wtedy
   sprawdzenia HTTP się nie odbywają, a raport to podaje.
8. **Praca sesji na serwerze** (N6): pomiary, diagnostyka, przebudowa indeksu i inne operacje, których potrzebuje jej
   zadanie, z zasadami tych celów (`infra/k8s/CLAUDE.md`, „Cele Makefile”; pomiar: skill `perf` i program PERF).
9. **Raport** (N5).

### Warunki wstrzymania wdrożenia

Wdrożenie nie startuje, a raport podaje powód, gdy:

- istnieje plik okna serwera `~/.shop-server-window` innej sesji; sesja czeka na jego usunięcie albo pisze do jego
  właściciela i w tym czasie robi inną pracę;
- zakres `deploy..main` wymaga operacji z wyjątków N6 (sesja czyta opisy wszystkich PR-ów z zakresu, numery
  z komunikatów commitów, także hotfixy, i zmienione specyfikacje); operacje spoza wyjątków (`reindex`,
  `indexing-scale`, `open`, `close` i inne) sesja wykonuje sama;
- `make -C infra/k8s status` przed wdrożeniem pokazuje niezdrowy klaster, chyba że to skutek wcześniejszego wdrożenia,
  a `main` niesie naprawę (wdrożenie naprawcze idzie);
- przebieg `deploy.yml` na `main` już trwa albo czeka.

## Czego sesja w oknie nocnym nie robi

- Nie używa bypassu rulesetów (`--admin`, API, przeglądarka) i nie merguje niczego bez wymaganych zielonych checków.
- Nie merguje cudzych PR-ów do `develop` ani hotfixów do `main`.
- Bez zgody właściciela w rozmowie nie uruchamia celów, które usuwają albo zastępują dane demo, zakładają konta albo
  zmieniają sam serwer: `reinitialize`, `restore`, `generate`, `accounts`, `create-admin`, `otp-remove`, `bootstrap`. Dane profilu
  `server` (10 mln produktów) generują się ok. doby. Kroków runbooka „użytkownik” nie wykonuje nigdy.
- Nie zmienia ustawień GitHuba (środowiska, rulesety, sekrety) ani rozmiaru i konfiguracji VPS-a.
- Nie czyta treści z GitHuba z pominięciem bramki pochodzenia.

## Raport

Jedna strona na sesję i noc (artefakt Claude, prywatny), aktualizowana po każdym kroku pod tym samym adresem (zapisanym w kopii roboczej),
i powiadomienie na telefon z linkiem i jednym zdaniem stanu, gdy sesja kończy nocną pracę (najpóźniej o 10:00).
Treść: co sesja zrobiła w nocy i z jakim wynikiem, zmergowane PR-y, kandydat i wynik CI, rewizja worf.pl przed i po,
linki do przebiegów `deploy.yml`, wyniki kontroli po wdrożeniu, każda operacja na serwerze (cel, czas, wynik), wyniki
pomiarów, a na końcu to, czego sesja nie zrobiła i czego potrzebuje od właściciela (każde z rekomendacją). Kopia
robocza leży w `~/.shop-night/` (poza repozytorium), więc przerwana praca też ją zostawia.

## Wymagane przed startem

- Środowisko `production` bez wymaganego recenzenta (N1). Źródło: użytkownik (Settings → Environments → `production`).
- Skill `night` w głównym checkoucie (`.claude/skills` czytane są z głównego checkoutu, czyli z `main`).
- Sesja pracująca w nocy działa w trybie uprawnień, który nie czeka na zgodę; pierwsze nocne wdrożenie potwierdza, że
  publikacja raportu i powiadomienie nie czekają na zgodę.

## Ryzyka

- Bez zatwierdzenia w środowisku `production` każda sesja z tokenem właściciela technicznie może wdrożyć o dowolnej
  porze; poza oknem nocnym zabrania tego tylko zasada w `CLAUDE.md` (`docs/adr/agent-security.md`). To samo dotyczy
  celów `infra/k8s`: kubeconfig produkcji ma każda sesja, która zna host i klucz SSH.
- Operacja na serwerze w nocy (np. `reindex`, `close`, pomiar pod obciążeniem) bez spojrzenia człowieka może zostawić
  sklep zamknięty albo wolniejszy do rana; etap demo dopuszcza przestój, a raport i kontrola po operacji podają stan.
- Zmiana trafia na serwer bez spojrzenia człowieka; zabezpieczeniem jest pełne CI kandydata, smoke test wdrożenia,
  przegląd i kontrola po wdrożeniu. Błąd po wdrożeniu sesja naprawia zwykłą drogą (N3); czego nie naprawi, czeka na
  właściciela do rana (etap demo dopuszcza przestój).
- Dwie sesje w jednej nocy: promocja jednej niesie zmiany drugiej, a wdrożenie jednej może unieważnić pomiar drugiej;
  chroni przed tym plik okna serwera.

## Kryteria akceptacji

1. Pierwsze nocne wdrożenie na żądanie sesji: jej PR w `develop`, kandydat w `main`, synchronizacja zmergowana,
   `deploy` równe czubkowi `main`, kontrola po wdrożeniu zielona, raport z linkiem na telefonie.
2. Zakres wdrożenia, który wymaga `reindex`, nie wstrzymuje nocy: sesja wdraża, uruchamia `reindex`, sprawdza serwer
   i opisuje to w raporcie.
3. Plik `~/.shop-server-window` innej sesji wstrzymuje wdrożenie, a raport to podaje.
4. Operacja z wyjątków N6 (np. `generate`) się nie odbywa, a raport podaje ją z rekomendacją.
5. Poza oknem nocnym sesja nie merguje, nie wdraża i nie uruchamia celów za zgodą bez polecenia właściciela.
