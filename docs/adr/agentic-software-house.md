# Agentic Software House: skonfigurowany Claude Code zamiast własnego procesu

## Kontekst

Większość kodu sklepu piszą agenci Claude Code. Shop jest demo: pokazuje architekturę, wydajność, skalowalność
i jakość techniczną, bez realnej sprzedaży i otoczki operacyjnej prawdziwego sklepu. Wcześniejsze wersje procesu
(własny orkiestrator, role agentów, obowiązkowe etapy, wielokrotne przeglądy, TDD i testy na każdym poziomie)
kosztowały więcej czasu i tokenów, niż dawały jakości; historia jest w gicie. Audyt z 2026-12-09 zakończył się
decyzjami właściciela D1–D13, a audyty z 2026-12-13 i 2026-12-17 zmianami zatwierdzonymi przez właściciela; ta
decyzja zapisuje ich obowiązujący stan. Obowiązuje ASH 2.5; wersje oznaczają tagi `ash-v<wersja>`.

## Decyzja

1. **ASH to konfiguracja Claude Code, nie framework**: główny `CLAUDE.md` (zasady uniwersalne i zasady Shop),
   `CLAUDE.md` obszarów, skille z wiedzą spoza kodu, agenci `verifier` i `implementer` oraz dwa hooki (punkt 11).
   Bez orkiestratora, ról i własnego schedulera; kolejny hook tylko za zgodą właściciela.
2. **Epik** (D2–D4): najpierw cała implementacja (w jej trakcie celowane testy i sprawdzanie wyglądu w przeglądarce),
   potem pełne testy i `make check` raz, przed otwarciem PR, i jedna sesja poprawek. Po poprawkach, także po
   przeglądzie, tylko sprawdzenia, których poprawka dotyczy; pełny `make check` ponownie tylko wtedy, gdy uzasadnia to
   ich zakres. Domyślnie jeden PR do `develop`. TDD nie jest obowiązkiem; testy proporcjonalne do ryzyka, nie na
   każdym poziomie.
3. **Przegląd** (D9): jeden `/code-review` całego epiku na `medium` (`high` przy rzeczywiście ryzykownej zmianie),
   wykonany przez niezależnego subagenta w świeżym kontekście zamiast sesji autora; po poprawkach najwyżej przegląd
   diffu poprawek; `verifier` na Sonnecie tylko przy ryzykownej zmianie.
   Skuteczność przeglądu mierzy eval na znanych błędach repo (`docs/features/review-eval/spec.md`): wbudowany
   `claude code-review eval` recenzuje na `medium` zmiany sprzed poprawki (błędy znalezione przeglądem przed merge'em
   i błędy, które uciekły do `develop`) oraz zdrowe PR-y, a sędzia liczy recall i fałszywe alarmy; wynik w
   `docs/reports/review-eval-<data>.md`. Zmiana poziomu przeglądu, modelu albo `REVIEW.md` przechodzi przez dwa
   przebiegi evalu bez zmian i porównanie (`make review-eval`), zanim zmieni tę zasadę.
4. **Migracje** (D1): tylko schematu, potem regeneracja danych demo; bez backfilli i zgodności wstecznej.
   Migrację, której nie ma jeszcze w `develop`, poprawia się na gałęzi epiku, bez migracji naprawczej.
5. **CI** (D5, D6): szybkie `quick` dla PR do `develop`, także epiku; pełne CI obowiązkowe dopiero przed wydaniem na
   `main`, wcześniej tylko przy rzeczywistej potrzebie albo na polecenie właściciela.
6. **Koszt** (D8): domyślnie wariant oszczędny bez utraty jakości. Model i effort sesja dobiera i ustawia sama na
   starcie zadania, także odziedziczone po poprzednim zadaniu albo sesji uruchamiającej: `medium`, a `high` dla
   trudnego zadania (gwarancje, współbieżność, diagnoza bez znanej przyczyny); wybór z jednym zdaniem uzasadnienia
   podaje w pierwszej wiadomości i nie czeka na akceptację. Rutynową pracę wykonuje agent `implementer` na Sonnecie, a
   wynik sprawdza zlecający.
7. **Komunikacja** (D12): jedna decyzja na wiadomość, z rekomendacją; po zatwierdzeniu zakresu praca samodzielna;
   polecenia właściciela mają pierwszeństwo przed procedurami ASH, w granicach bezpieczeństwa i uprawnień.
8. **Czerwone i pominięte**: niezaliczony test, czerwony cel `make check` i potwierdzone znalezisko, którego
   sesja nie naprawia, wstrzymują merge do zgody właściciela i są pierwszą sekcją opisu PR. `flaky` wymaga dowodu:
   ten sam commit raz czerwony, raz zielony.
9. **Długie polecenia**: wyłącznie jako natywne zadanie w tle Claude Code, które budzi sesję po zakończeniu;
   nigdy `&`.
10. **`quick` raz**: w trakcie implementacji na CI się nie czeka; PR powstaje po zakończeniu pracy, a sesja
    czeka raz, na commit, który idzie do merge'a. Przy konflikcie z bazą `ci-wait.sh` anuluje trwający `quick`
    i kończy od razu; konflikt rozwiązuje się na tej samej gałęzi.
11. **Koniec sesji i główny checkout**: sesja sama się nie kończy: po zielonym `quick` pisze „PR #N gotowy do review”
    i czeka, a poprawki po review robi sama. Kończy ją komenda właściciela `/session-end` (skill `session-end`,
    `make session-end MERGE=1`, `tools/session/session_end.py`), która jest zgodą na merge PR gałęzi sesji do `develop`.
    Narzędzie merguje PR tylko gotowy (baza `develop`, nie szkic, czubek równy commitowi gałęzi, zielony `quick` na
    tym commicie, bez niezacommitowanych plików i commitów poza PR), potem zatrzymuje stosy worktree (tylko projekt
    Compose, którego wszystkie kontenery uruchomiono z tego worktree; nigdy stos głównego checkoutu), zapisuje sesję w
    telemetrii i aktualizuje główny checkout, a sesja się archiwizuje. Przy niegotowym PR odmawia i niczego nie
    zatrzymuje; tak samo kończy się `make session-end` bez zgody, gdy PR jest otwarty, i każde uruchomienie, w którym
    nie dało się ustalić stanu gałęzi albo PR (błąd gita, GitHuba, limit czasu). Przed uruchomieniem narzędzia sesja
    z otwartym PR zawsze czyta aktualną sekcję „Czerwone i pominięte” jego opisu: zgoda na merge nie obejmuje pozycji,
    o którą właściciel nie został zapytany. Sesja bez PR kończy się bez tego kroku. Hooki są dwa. `PreToolUse` na
    narzędziu archiwizacji aplikacji desktopowej sprawdza ten sam stan, niczego nie zatrzymując: działający stos
    worktree to odmowa, pozostałe braki to pytanie do właściciela (archiwizacja czeka na jego odpowiedź na karcie,
    także w trybie auto); dotyczy archiwizacji własnej sesji (`self`). `SessionStart` przy starcie sesji aktualizuje
    główny checkout: tylko `git pull --ff-only` i tylko gdy stoi on na `develop`, więc lokalnych zmian nic nie
    nadpisuje; nieudaną aktualizację sesja dostaje jako ostrzeżenie. Stanu sesji poza tym nikt nie prowadzi.
12. **Telemetria**: epik sesji to praca z jej gałęzi: nazwa gałęzi `epic/<nazwa>`, bez niej ostatnia inna gałąź
    robocza, bez niej gałąź samej sesji; sesja bez własnej gałęzi roboczej, uruchomiona przez sesję epiku, liczy się
    do tego epiku, a każda inna zostaje osobno. Epik, projekt, czas i kompakcje pochodzą z transkryptu. Zapis robi
    `make session-end`, a zgodność z transkryptem pokazują panele Grafany. Kwota w telemetrii to wycena według cennika
    API, nie rachunek. Sesja telemetrii nie sprawdza (`docs/features/telemetry/spec.md`). Sesja czyta metryki epików
    (czas, tokeny, subagenty, wycena, porównanie wersji ASH) narzędziami serwera MCP `ash-metrics`, który tylko czyta
    (`docs/features/ash-mcp/spec.md`).
13. **Twarde granice** zostają technicznie wymuszone: CI z rulesetami, bramka pochodzenia treści z GitHuba
   ([`agent-security.md`](agent-security.md)), sekrety środowisk, merge i wdrożenie po stronie właściciela poza
   trybem nocnym (D13), bez Auto-fix, `/ship` i `/steward`.

**Backlog** to GitHub Issues: etykiety `epic`, `bug`, `ux`, `tech-debt`; pole „Backlog” `app` albo `ash`; zgłoszenie
agenta ma etykietę `agent` i czeka na triage właściciela; zgłoszenie z brakami dostaje `needs-info` (formularze
w `.github/ISSUE_TEMPLATE/`). Kolejność ustala właściciel na tablicy „Backlog sklepu”.

**Autofix** (`docs/features/observability-autofix/spec.md`): błędy Sentry i alerty Grafany zakłada jako issues
z etykietami `bug`, `agent`, `autofix` kolektor w GitHub Actions (skrypt bez modelu), a potwierdzony błąd API dostaje
sesję Claude Code w chmurze (skill `autofix`). To jedyna sesja uruchamiana bez właściciela: kończy się na PR do
`develop` z zielonym `quick` albo diagnozie z `needs-info`, bez `/session-end`; merge robi właściciel jak przy każdym PR.

## Uzasadnienie

Instrukcje rosły po każdej retrospektywie, a nie były wymuszane; to, co musi zdarzyć się zawsze, należy do CI.
Ucieczki błędów wynikały z odroczeń i niedokończonego uogólnienia poprawki, nie z braku kolejnej rundy przeglądu.
Przegląd robi subagent w świeżym kontekście, bo sesja autora ocenia kod przez własne założenia: w audycie dwóch epików
taki przegląd znalazł za podobny koszt potwierdzone błędy, które przepuściły dwa przeglądy autora na `high`.

Merge i koniec sesji to jedna komenda właściciela, bo zgoda na merge i polecenie zakończenia były dwiema osobnymi
wiadomościami na każdą sesję, a sesja kończąca się sama zamykała pracę przed review. Bramka archiwizacji jest hookiem,
bo pominięcie tego kroku zostawia działające stosy i niedokończoną pracę bez śladu, a sama instrukcja tego nie
wymuszała. Zdarzenia `SessionEnd` i `Stop` odrzucono: kończą też turę albo proces sesji, która będzie wznowiona, więc
zatrzymywałyby stos w trakcie pracy. Aktualizacja głównego checkoutu jest hookiem, bo nieaktualny checkout daje sesjom
stare skille, agentów i hooki bez żadnego objawu. Wybór modelu i effortu jest w pierwszej wiadomości, bo decyzja ma
zapaść przed wydaniem tokenów.

## Konsekwencje

- Jakość poza CI zależy od instrukcji i jednego przeglądu; regres widać w poprawkach po merge'u.
- Przegląd na `medium` łapie część znanych błędów, nie wszystkie (`docs/reports/review-eval-2026-12-23.md`: 8 z 25,
  w tym 4 z 6 błędów, które uciekły do `develop`), więc gwarancje pilnują testy i CI, a nie sam przegląd.
- Sesja w worktree aplikacji desktopowej czyta skille, agentów, hooki i `.claude/settings.json` z głównego
  checkoutu: zmiana działa po jego aktualizacji i od razu dla wszystkich sesji. Hook dostaje katalog worktree sesji
  w polu `cwd` wejścia. Główny checkout na innej gałęzi niż `develop` albo z lokalną zmianą kolidującą z `develop`
  nie jest aktualizowany, dopóki właściciel tego nie rozstrzygnie.
- Bramka archiwizacji działa w aplikacji desktopowej i w CLI przy archiwizacji narzędziem aplikacji; archiwizację kliknięciem
  w interfejsie i sesję CLI zamykaną bez archiwizacji obejmuje tylko zasada z `CLAUDE.md`.
- **Pilotaż Sonneta:** dwa kolejne porównywalne epiki, jeden z rutynową pracą na agencie `implementer`, drugi
  bez delegowania. Porównanie: koszt epiku z telemetrii (panel „Epiki”, w tym kolumny subagentów) i liczba
  potwierdzonych znalezisk przeglądu oraz poprawek po merge'u. Po drugim epiku właściciel decyduje, czy delegowanie
  zostaje domyślne.
