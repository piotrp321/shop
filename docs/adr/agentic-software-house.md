# Agentic Software House 2.0: skonfigurowany Claude Code zamiast własnego procesu

## Kontekst

Większość kodu sklepu piszą agenci Claude Code. Do 2026-11-29 pracę prowadził ASH 1.0: główna sesja jako
orkiestrator epiku, siedem definicji agentów z rolami, skille proceduralne (`/brainstorm`, `/planner`,
`/integration`, `/sweep`, `/retro`), opisany krok po kroku przebieg epiku i własny pomiar (`tools/metrics`).
Wcześniej to samo robił zewnętrzny orkiestrator AO. Ostatnią rewizję ASH 1.0 oznacza tag `ash-v1-final`
(`docs/features/ash-2/spec.md`, „Migracja”).

Research z 2026-11-29 (`docs/reports/ash-2-0-research-2026-11-29.md`) ustalił m.in.:

- Z 29 potwierdzonych znalezisk zewnętrznego przeglądu w 12 epikach dziesięć wewnętrzny przegląd widział, a sesja
  prowadząca odroczyła, trzy to kolejne wystąpienie wady naprawionej w jednym miejscu, szesnastu nie zauważono.
  Regułę o odroczeniach dopisywano co najmniej pięć razy i wzorzec wracał.
- Ryzyka wydajności były zapisywane wcześnie i odraczane; proces nie miał niczego, co zamienia zapisane ryzyko
  w tani eksperyment na danych w skali.
- Około 26% wartości tokenów szło na pracę nad samym procesem, a 60% zmergowanych PR-ów zmieniało tylko proces albo
  dokumentację. Jedynym mechanizmem wymuszanym przez platformę było CI z rulesetami; reszta to instrukcje.
- 34% wiadomości właściciela w sesjach prowadzących to pytania o postęp, blisko 30% zgody wymagane regułą
  i przekazywanie informacji między sesjami i narzędziami.

## Decyzja

1. **ASH to konfiguracja Claude Code, nie framework.** Główna sesja projektuje, implementuje i weryfikuje. Nie ma
   orkiestratora, ról, obowiązkowego przebiegu, akceptacji planu, wag znalezisk ani własnego pomiaru jako kroku
   pracy. Zasady są w głównym `CLAUDE.md` („Sposób pracy”), opis całości w `docs/features/ash-2/spec.md`.
2. **Wiedza o projekcie w skillach ładowanych na żądanie**: przekrojowe (`design`, `testing`, `qa`, `ui`, `perf`,
   `security`, `debugging`) i podsystemów API, sklepu i panelu. Zasady, które muszą obowiązywać zawsze, zostają
   w plikach `CLAUDE.md`; do skilla przechodzi wiedza „jak”, wzorce i pułapki. Skill zawiera
   to, czego model nie wie o tym projekcie (narzędzia, środowiska, pułapki, klasy błędów, które tu uciekały), bez
   bramek, szablonów raportów i wag. Nowy skill wymaga konkretnej wartości ponad natywne możliwości.
3. **Niezależność w dwóch miejscach.** Natywne `/code-review` całej zmiany w świeżym kontekście oraz jedna definicja
   agenta `verifier` do QA zmian ryzykownych, weryfikacji interfejsu i przeglądu projektu. `verifier` nie ma narzędzi
   edycji plików i nie przyjmuje ocen autora.
4. **Potwierdzone naruszenie gwarancji jest naprawiane** niezależnie od etykiety wagi, razem z tą samą wadą
   w pozostałym kodzie; uproszczenie zachowania i usunięcie zbędnego kodu albo testu jest pełnoprawną naprawą.
   Sesja nie odracza sama potwierdzonego błędu ani istotnego ryzyka wydajności; wyjątek zatwierdza właściciel.
5. **Założenia skali weryfikuje się wcześnie**, najtańszym sposobem, który je potwierdza; przy wyborze konstrukcji
   eksperymentem na samej technologii przed implementacją (skill `perf`). Budżety gorących ścieżek są w
   `docs/vision.md`.
6. **Najpierw natywne, własne na końcu**, w pracy agentów i w kodzie aplikacji. Bez własnego schedulera,
   orkiestratora, frameworka ani hooków. Nowy komponent powstaje tylko dla powtarzalnego, istotnego, zaobserwowanego problemu, którego nie rozwiązuje test,
   kontrola w CI ani funkcja natywna.
7. **Autonomia z twardymi granicami.** Właściciel rozstrzyga decyzje produktowe, biznesowe i istotne architektoniczne,
   merguje (albo wyraźnie poleca merge wskazanego PR), zatwierdza wdrożenie i operacje na serwerze. Zabezpieczenia
   agentów są techniczne i wynikają z modelu zagrożeń ([`agent-security.md`](agent-security.md)): CI z rulesetami,
   bramka pochodzenia treści z GitHuba, sekrety środowisk, `merge-override`. Agent nie wykonuje samodzielnie
   destrukcyjnych operacji produkcyjnych, w tym rollbacku.
8. **Bez Auto-fix, `/ship` i `/steward`.** W aplikacji desktopowej dostarczanie komentarzy z PR jest tym samym
   przełącznikiem co Auto-fix, więc włączenie go omijałoby bramkę pochodzenia. Sesja czeka na CI skryptem
   `ci-wait.sh`.
9. **Modele i kontekst.** Opus z effort `medium` (ustawienia domyślne Claude Code, repo ich nie zmienia), `high` przez skille `design`, `qa`
   i `perf`, tańsze modele do pracy pomocniczej w subagentach, `verifier` na `opus` przy zmianach ryzykownych
   i przeglądzie projektu. Próg kompaktowania 300 tys. tokenów (`.claude/settings.json`). To punkt wyjścia do
   korekty na podstawie realnych funkcji, nie własny routing.
10. **Ocena na realnych funkcjach, na żądanie.** Jakość, czas, tokeny, późniejsze poprawki i udział właściciela
    analizuje się z istniejącej telemetrii Claude Code, statystyk aplikacji, GitHuba i transkryptów. Żaden pomiar
    nie jest krokiem dostarczania ani sekcją opisu PR. Małe ewaluacje skilli natywnym narzędziem `skill-creator`
    robi się przy tworzeniu i istotnej zmianie skilla.

## Stosy równoległej pracy

`.ao/setup` i `.ao/teardown` to wykonywalne skrypty stosu Docker dla pracy w osobnym worktree, uruchamiane z tego worktree (zmienne
`AO_COMPOSE_PROJECT` i `AO_PORT_BASE`, `AO_SETUP_READY_TIMEOUT` opcjonalnie). `setup` zapisuje `.env` (nazwa projektu
i 7 kolejnych portów od `AO_PORT_BASE`), sprawdza, że porty są wolne, uruchamia `make up`, czyści pulę `cache.oidc` API
(cache w `apps/api/var/cache` leży na bind mouncie worktree i przeżywa `teardown`, a nowy Keycloak ma nowe klucze),
uruchamia `make seed`, po czym czeka na `/health` API. Nieudany `make up` ponawia raz. Każdy błąd po starcie stosu
zapisuje `docker compose ps -a` i logi usług do `AO_SETUP_DIAG_DIR` (domyślnie `~/.local/state/ao-setup`, poza
worktree). `teardown` jest idempotentny: `docker compose -p "$AO_COMPOSE_PROJECT" down -v --remove-orphans --rmi local`. Oba
odmawiają pracy bez zmiennych albo bez Dockera. Testy: `python3 -m unittest discover -s .ao -p 'test_*.py'`.

## Uzasadnienie

- Ucieczki błędów wynikały głównie z decyzji o odroczeniu i z niedokończonego uogólnienia poprawki, nie z braku
  kolejnej roli ani rundy. Zasada naprawy i zakaz samodzielnego odroczenia usuwają tę decyzję z sesji, która pracuje
  pod presją czasu.
- Zewnętrzny przegląd różnił się od wewnętrznych warunkami (cały diff, świeży kontekst, brak uzasadnień autora), nie
  modelem. `/code-review` i `verifier` odtwarzają te warunki bez własnego kodu.
- Procedura zapisana w instrukcjach nie była wymuszana i rosła po każdej retrospektywie. Wiedza w skillach kosztuje
  kontekst tylko wtedy, gdy jest potrzebna, a to, co musi się zdarzyć zawsze, należy do CI.
- Dokumentacja Claude Code zaleca krótki plik instrukcji, skille z wiedzą spoza modelu i subagentów do izolacji
  kontekstu oraz niezależnej weryfikacji; każda z tych funkcji istnieje natywnie.

Czy mniejsza liczba warstw przeglądu utrzyma jakość, dane ASH 1.0 nie rozstrzygają. To hipoteza sprawdzana na
realnych funkcjach.

## Konsekwencje

- Jakość poza CI zależy od instrukcji i skilli, tak jak w ASH 1.0; twardych bramek nie przybyło. Regres jakości
  widać w poprawkach po merge'u i w przeglądach zleconych przez właściciela.
- Bez rekordów epików nie ma automatycznej porównywalnej serii czasu i wartości tokenów na funkcję: porównanie
  z ASH 1.0 jest przybliżone i robione na żądanie.
- Sesja w worktree z aplikacji desktopowej czyta skille, agentów i `.claude/settings.json` z głównego checkoutu,
  więc zmiana konfiguracji działa dla wszystkich sesji dopiero po jego aktualizacji i od tej chwili dla wszystkich
  naraz.
- Praca agentów zużywa limity subskrypcji wspólne z pracą interaktywną; równoległa praca potrzebuje osobnych stosów
  Docker, a zasoby jednego hosta ograniczają ich liczbę. Pomiary wydajności na jednym hoście idą po kolei.
