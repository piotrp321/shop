# Agentic Software House: skonfigurowany Claude Code zamiast własnego procesu

## Kontekst

Większość kodu sklepu piszą agenci Claude Code. Shop jest demo: pokazuje architekturę, wydajność, skalowalność
i jakość techniczną, bez realnej sprzedaży i otoczki operacyjnej prawdziwego sklepu. Wcześniejsze wersje procesu
(własny orkiestrator, role agentów, obowiązkowe etapy, wielokrotne przeglądy, TDD i testy na każdym poziomie)
kosztowały więcej czasu i tokenów, niż dawały jakości; historia jest w gicie. Audyt z 2026-12-09 zakończył się
decyzjami właściciela D1–D13, a audyt z 2026-12-13 (`docs/reports/ash-v2.3-audit-2026-12-13.md`) zmianami Z1–Z8;
ta decyzja zapisuje jedne i drugie. Obowiązuje ASH 2.4; wersje oznaczają tagi `ash-v<wersja>`.

## Decyzja

1. **ASH to konfiguracja Claude Code, nie framework**: główny `CLAUDE.md` (zasady uniwersalne i zasady Shop),
   `CLAUDE.md` obszarów, skille z wiedzą spoza kodu, agenci `verifier` i `implementer` oraz jeden hook. Bez
   orkiestratora, ról i własnego schedulera; kolejny hook tylko za zgodą właściciela.
2. **Epik** (D2–D4): najpierw cała implementacja (w jej trakcie celowane testy i sprawdzanie wyglądu
   w przeglądarce), potem pełne testy, `make check` i jedna sesja poprawek, po której powtarza się tylko niezbędne
   sprawdzenia; domyślnie jeden PR do `develop`. TDD nie jest obowiązkiem; testy proporcjonalne do ryzyka, nie na każdym poziomie.
3. **Przegląd** (D9): jeden `/code-review` całego epiku na `medium` (`high` przy rzeczywiście ryzykownej zmianie),
   wykonany przez niezależnego subagenta w świeżym kontekście zamiast sesji autora; po poprawkach najwyżej przegląd
   diffu poprawek; `verifier` na Sonnecie tylko przy ryzykownej zmianie.
4. **Migracje** (D1): tylko schematu, potem regeneracja danych demo; bez backfilli i zgodności wstecznej.
   Migrację, której nie ma jeszcze w `develop`, poprawia się na gałęzi epiku, bez migracji naprawczej.
5. **CI** (D5, D6): szybkie `quick` dla PR do `develop`, także epiku; pełne CI obowiązkowe dopiero przed wydaniem na
   `main`, wcześniej tylko przy rzeczywistej potrzebie albo na polecenie właściciela.
6. **Koszt** (D8, Z4): domyślnie wariant oszczędny bez utraty jakości. Sesja epiku w pierwszej wiadomości podaje
   plan kosztów (model i effort, co dostaje tańszy model, ile pełnych biegów testów) i nie czeka na akceptację.
   Effort `medium`; `high` i najdroższy model tylko z uzasadnieniem. Rutynową pracę wykonuje agent `implementer`
   na Sonnecie, a wynik sprawdza zlecający.
7. **Komunikacja** (D12): jedna decyzja na wiadomość, z rekomendacją; po zatwierdzeniu zakresu praca samodzielna;
   polecenia właściciela mają pierwszeństwo przed procedurami ASH, w granicach bezpieczeństwa i uprawnień.
8. **Czerwone i pominięte** (Z3): niezaliczony test, czerwony cel `make check` i potwierdzone znalezisko, którego
   sesja nie naprawia, wstrzymują merge do zgody właściciela i są pierwszą sekcją opisu PR. `flaky` wymaga dowodu:
   ten sam commit raz czerwony, raz zielony.
9. **Długie polecenia** (Z2): wyłącznie jako natywne zadanie w tle Claude Code, które budzi sesję po zakończeniu;
   nigdy `&`.
10. **`quick` raz** (Z7): w trakcie implementacji na CI się nie czeka; PR powstaje po zakończeniu pracy, a sesja
    czeka raz, na commit, który idzie do merge'a. Przy konflikcie z bazą `ci-wait.sh` anuluje trwający `quick`
    i kończy od razu; konflikt rozwiązuje się na tej samej gałęzi.
11. **Koniec sesji** (Z1): `make session-end` (`tools/session/session_end.py`) zatrzymuje stosy worktree (tylko
    projekt Compose, którego wszystkie kontenery uruchomiono z tego worktree; nigdy stos głównego checkoutu), zapisuje
    sesję w telemetrii i wypisuje braki (niezacommitowane pliki, commity poza PR, otwarty PR). Sesja uruchamia je
    sama przed archiwizacją. Hook `PreToolUse` na narzędziu archiwizacji aplikacji desktopowej (dodany decyzją Z1)
    sprawdza ten sam stan, niczego nie zatrzymując: działający stos worktree to odmowa z poleceniem uruchomienia
    `make session-end`, pozostałe braki to pytanie do właściciela: archiwizacja czeka na jego odpowiedź na karcie, także w trybie auto.
    Dotyczy archiwizacji własnej sesji (`self`); stanu
    sesji poza tym nikt nie prowadzi.
12. **Telemetria** (Z8): epik sesji to nazwa gałęzi `epic/<nazwa>` z transkryptu; zapis robi `make session-end`,
    a zgodność z transkryptem pokazują panele Grafany. Sesja telemetrii nie sprawdza
    (`docs/features/telemetry/spec.md`).
13. **Twarde granice** zostają technicznie wymuszone: CI z rulesetami, bramka pochodzenia treści z GitHuba
   ([`agent-security.md`](agent-security.md)), sekrety środowisk, merge i wdrożenie po stronie właściciela poza
   trybem nocnym (D13), bez Auto-fix, `/ship` i `/steward`.

**Backlog** to GitHub Issues: etykiety `epic`, `bug`, `ux`, `tech-debt`; pole „Backlog” `app` albo `ash`; zgłoszenie
agenta ma etykietę `agent` i czeka na triage właściciela; zgłoszenie z brakami dostaje `needs-info` (formularze
w `.github/ISSUE_TEMPLATE/`). Kolejność ustala właściciel na tablicy „Backlog sklepu”.

## Uzasadnienie

Instrukcje rosły po każdej retrospektywie, a nie były wymuszane; to, co musi zdarzyć się zawsze, należy do CI.
Ucieczki błędów wynikały z odroczeń i niedokończonego uogólnienia poprawki, nie z braku kolejnej rundy przeglądu.
Przegląd robi subagent w świeżym kontekście, bo sesja autora ocenia kod przez własne założenia: w audycie dwóch epików
taki przegląd znalazł za podobny koszt potwierdzone błędy, które przepuściły dwa przeglądy autora na `high`.

Hook jest jeden, bo tylko archiwizacja jest krokiem, którego pominięcie zostawia działające stosy i niedokończoną
pracę bez śladu, a sama instrukcja tego nie wymuszała. Zdarzenia `SessionEnd` i `Stop` odrzucono: kończą też turę
albo proces sesji, która będzie wznowiona, więc zatrzymywałyby stos w trakcie pracy. Plan kosztów jest w pierwszej
wiadomości, bo model i effort ustawia się raz, na starcie sesji: decyzja ma zapaść przed wydaniem tokenów.

## Konsekwencje

- Jakość poza CI zależy od instrukcji i jednego przeglądu; regres widać w poprawkach po merge'u.
- Sesja w worktree aplikacji desktopowej czyta skille, agentów, hooki i `.claude/settings.json` z głównego
  checkoutu: zmiana działa po jego aktualizacji i od razu dla wszystkich sesji. Hook dostaje katalog worktree sesji
  w polu `cwd` wejścia.
- Hook działa w aplikacji desktopowej i w CLI przy archiwizacji narzędziem aplikacji; archiwizację kliknięciem
  w interfejsie i sesję CLI zamykaną bez archiwizacji obejmuje tylko zasada z `CLAUDE.md`.
- **Pilotaż Sonneta (Z4):** dwa kolejne porównywalne epiki, jeden z rutynową pracą na agencie `implementer`, drugi
  bez delegowania. Porównanie: koszt epiku z telemetrii (panel „Epiki”, w tym kolumny subagentów) i liczba
  potwierdzonych znalezisk przeglądu oraz poprawek po merge'u. Po drugim epiku właściciel decyduje, czy delegowanie
  zostaje domyślne.
