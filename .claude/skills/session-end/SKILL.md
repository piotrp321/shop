---
name: session-end
description: Koniec sesji na komendę właściciela - merge gotowego PR tej gałęzi do develop, zatrzymanie stosu, zapis telemetrii, aktualizacja głównego checkoutu i archiwizacja sesji.
disable-model-invocation: true
---

# Koniec sesji

Komenda właściciela `/session-end` jest zgodą na merge PR tej gałęzi do `develop` i na archiwizację sesji. Sesja nie
uruchamia tego sama.

1. Jeśli wiesz o czymś, co wstrzymuje merge (pozycja „Czerwone i pominięte” bez zgody właściciela, potwierdzone
   znalezisko bez poprawki, niewypchnięte poprawki, przegląd w toku), odmów: podaj to w jednym zdaniu i niczego nie
   uruchamiaj.
2. `make session-end MERGE=1` jako zadanie w tle (zatrzymanie stosu może trwać kilka minut). Skrypt sam sprawdza PR
   (baza `develop`, nie szkic, głowa równa gałęzi, czyste drzewo, zielone `quick`), merguje go, zatrzymuje stos
   worktree, zapisuje telemetrię i aktualizuje główny checkout. PR do `main` i PR innej gałęzi nie są objęte:
   merguje je osobne polecenie właściciela.
3. `session-end: BRAKI`: sesja zostaje. Podaj właścicielowi braki z wyjścia i usuń te, które są Twoje.
4. `session-end: OK`: raport końcowy w kilku zdaniach (co weszło, numer PR, co zostaje do zrobienia poza sesją), potem
   `mcp__ccd_session_mgmt__archive_session` z `session_id: "self"`. Odmowę „a hook changed this call's input” powtórz
   z wejściem z komunikatu: to zachowanie aplikacji, nie brak.
