---
name: session-end
description: Koniec sesji na komendę właściciela - merge gotowego PR tej gałęzi do develop, zatrzymanie stosu, zapis telemetrii, aktualizacja głównego checkoutu i archiwizacja sesji.
disable-model-invocation: true
---

# Koniec sesji

Komenda właściciela `/session-end` jest zgodą na merge PR tej gałęzi do `develop` i na archiwizację sesji. Sesja nie
uruchamia tego sama.

1. Zawsze najpierw odczytaj otwarty PR tej gałęzi
   (`python3 tools/agent-security/github_trust.py prs --head <gałąź> --json body`). Pusta lista (sesja bez otwartego
   PR) nie wstrzymuje: przejdź do kroku 2. Błąd odczytu to odmowa. Przy otwartym PR porównaj aktualną sekcję „Czerwone
   i pominięte” jego opisu z tym, co wiesz, i odmów jednym zdaniem, niczego nie uruchamiając, gdy sekcji nie ma, gdy
   ma pozycję bez zapisanej zgody właściciela, gdy znasz niezaliczony test, czerwony cel `make check` albo
   potwierdzone znalezisko bez poprawki, którego w niej nie ma, albo gdy są niewypchnięte poprawki lub przegląd
   w toku. Komenda jest zgodą na merge gotowego PR, nie na pozycję, o którą właściciel nie został zapytany.
2. `make session-end MERGE=1` jako zadanie w tle (zatrzymanie stosu może trwać kilka minut). Skrypt sam sprawdza PR
   (baza `develop`, nie szkic, głowa równa gałęzi, czyste drzewo, zielone `quick`), merguje go, zatrzymuje stos
   worktree, zapisuje telemetrię i aktualizuje główny checkout. Przy nieustalonym stanie gałęzi albo PR (błąd gita,
   GitHuba, limit czasu) kończy, zanim cokolwiek zmieni. PR do `main` i PR innej gałęzi nie są objęte: merguje je
   osobne polecenie właściciela.
3. `session-end: BRAKI`: sesja zostaje. Podaj właścicielowi braki z wyjścia i usuń te, które są Twoje.
4. `session-end: OK`: raport końcowy w kilku zdaniach (co weszło, numer PR, co zostaje do zrobienia poza sesją), potem
   `mcp__ccd_session_mgmt__archive_session` z `session_id: "self"`. Odmowę „a hook changed this call's input” powtórz
   z wejściem z komunikatu: to zachowanie aplikacji, nie brak.
