# CI: plan migracji na gałąź `develop` i poziomy weryfikacji

Dokument roboczy do `spec.md`; po zakończeniu migracji do usunięcia. Kolejność jest tak ułożona, żeby w żadnym momencie
gałąź nie miała wymaganego checku, którego nic nie raportuje, ani merge'a bez bramki, która obowiązuje dziś.

Zasady na czas migracji: ustawienia GitHuba (gałęzie chronione, rulesety) zmienia wyłącznie właściciel poleceniami
z tego planu; nic nie jest wdrażane na worf.pl; trwające epiki pracują bez zmian do kroku 3.

## Kroki

| # | Krok | Kto | Stan po kroku |
|---|---|---|---|
| 1 | PR A do `main` (stare zasady): poziom `quick` w `ci.yml`, artefakt potwierdzenia i `ci-verified.sh`, pominięcie powtórnego CI na `main`, bramka w `deploy.yml`, pliki rulesetów `develop`, `develop-merge`, `main-merge`, testy, ta specyfikacja | sesja; merge na polecenie | nic się nie zmienia dla PR-ów do `main` i `epic/*`; `quick` jest uśpiony, bo `develop` nie istnieje; pierwszy zielony pełny przebieg `main` zapisuje potwierdzenie |
| 2 | Utworzenie `develop` i rulesety `develop`, `develop-merge`, `main-merge` (polecenia niżej, część A) | właściciel | model działa dla nowych PR-ów; `epic/*` nadal ma stare bramki |
| 3 | Otwarte PR-y: `gh pr edit <nr> --base develop` (`develop` równa się `main`, więc bez konfliktów). Epiki bliskie końca można wcześniej zmergować do `main` po staremu | sesje, na polecenie | nowe PR-y celują w `develop` |
| 4 | PR B do `develop`: `ci.yml` bez przebiegów dla `epic/**`, plik `epic-merge.json` bez wymaganych checków, Dependabot z `target-branch: develop`, `ci-wait.sh` i `scope.sh` dla nowego modelu, zasady pracy (`CLAUDE.md`, `e2e/CLAUDE.md`, `docs/features/ash-2/spec.md`, `docs/features/agent-security/spec.md` R8, skille `debugging` i `testing`), usunięcie `docs/features/ci-duration/` z przeniesieniem obowiązujących decyzji do `spec.md` | sesja | pierwszy prawdziwy przebieg `quick` (C2 ze specyfikacji) |
| 5 | Ruleset `epic-merge` bez wymaganych checków (część B), **przed** merge'em PR B do `develop` | właściciel | `epic/*` bez CI i bez wymaganych checków |
| 6 | Merge PR B, potem pierwsza promocja jako próba całej ścieżki; osobno próba czerwonego kandydata na gałęzi testowej spoza `develop` (PR zamknięty bez merge'a) | sesja; merge na polecenie | potwierdzone punkty „Do potwierdzenia na GitHubie”; zasady pracy obowiązują po aktualizacji głównego checkoutu |
| 7 | Usunięcie tego planu | sesja | |

Dlaczego krok 5 jest przed merge'em PR B, a nie przed promocją: `ci.yml` dla PR bierze się z gałęzi PR, więc od chwili,
gdy gałąź epiku zawiera PR B (odgałęzienie od `develop` albo jego wmergowanie), PR-y do tej gałęzi nie raportują
`checks` ani `e2e`. Ruleset musi przestać ich wymagać wcześniej.

## Instrukcja dla właściciela

Wymaga uprawnień administratora repozytorium. Każde polecenie `PUT` zastępuje ruleset treścią pliku z repozytorium
i nie zmienia nic poza nim.

### Część A (krok 2, po zmergowaniu PR A)

```bash
git fetch origin
git push origin origin/main:refs/heads/develop
```

```bash
gh api -X POST repos/piotrp321/shop/rulesets --input tools/rulesets/develop.json
```

```bash
gh api -X POST repos/piotrp321/shop/rulesets --input tools/rulesets/develop-merge.json
```

```bash
gh api -X PUT repos/piotrp321/shop/rulesets/27257292 --input tools/rulesets/main-merge.json
```

Co się zmienia:

- `develop` (nowy): zakaz usunięcia i force-push gałęzi `develop`, bez aktora bypass.
- `develop-merge` (nowy): tylko przez PR, 0 zatwierdzeń, metody `squash` i `merge`, wymagany check `quick` z aplikacji
  GitHub Actions, gałąź aktualna względem `develop`, bez aktora bypass.
- `main-merge` (id 27257292): metody `merge` i `squash` zamiast `merge`, `squash`, `rebase`; wymagane `checks` i `e2e`
  przyjmują wynik tylko od aplikacji GitHub Actions (`integration_id` 15368; dziś ruleset przyjmuje status o tej
  nazwie z dowolnego źródła), a PR do `main` musi być aktualny względem `main` (dziś nie musi: po każdym merge'u do
  `main` otwarte PR-y do niego trzeba zaktualizować, `gh pr update-branch <nr>`). Jedyny aktor bypass (GitHub App `merge-override`) bez zmian.

Bez zmian: gałąź domyślna (`main`), rulesety `main`, `epic`, `epic-merge`, `deploy`, `deploy-push`, środowiska
`production` i `merge-override`, sekrety i uprawnienia.

Kontrola:

```bash
gh api repos/piotrp321/shop/rulesets --jq '.[] | "\(.id) \(.name) \(.enforcement)"'
```

Oczekiwane: osiem rulesetów w stanie `active`, w tym `develop` i `develop-merge`.

### Część B (krok 5, przed merge'em PR B)

Plik `tools/rulesets/epic-merge.json` w nowej treści jest w gałęzi PR B, więc polecenie uruchamia się w jej checkoucie
(sesja poda gałąź i commit):

```bash
gh api -X PUT repos/piotrp321/shop/rulesets/27257518 --input tools/rulesets/epic-merge.json
```

Co się zmienia: z `epic-merge` znika reguła wymaganych checków `checks` i `e2e`; wymóg PR i brak aktora bypass
zostają.

### Wycofanie

Do kroku 4 wystarczy przywrócić `main-merge` z poprzedniej rewizji pliku i wyłączyć albo usunąć rulesety `develop`
i `develop-merge`; `ci.yml` z PR A działa poprawnie także bez gałęzi `develop`.

## Program CI-DURATION

Zakończony. Zostają zmergowane zmiany (testy generatora danych demo przed wdrożeniem, wagi części E2E, sesja Keycloaka
kont testowych, Lighthouse i pamięć ISR przed wdrożeniem) i raport czasów `ci-report`. Nie będą realizowane: cel
„pełne CI w 5 minut”, etap 2 (równoległe workery E2E), atrapa klastra w procesie, osobny zapis czasów i bramka budżetu.
Otwarte zostaje zgłoszenie #1019 (wyścig w smoke): czerwień bez regresji kosztuje przy promocji powtórkę całego wsadu.

## Epiki PERF

Gałęzie i sposób pracy bez zmian; zmienia się cel PR końcowego (`develop`) i moment pełnej weryfikacji (promocja).
Wdrożenia idą wyłącznie z `main`, więc zmiana PERF trafia na serwer dopiero po promocji i kolejność wdrożeń planuje się
razem z promocjami. Pomiary na hoście i na serwerze nie zależą od CI.
