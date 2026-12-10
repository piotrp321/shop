# Agentic Software House: skonfigurowany Claude Code zamiast własnego procesu

## Kontekst

Większość kodu sklepu piszą agenci Claude Code. Shop jest demo: pokazuje architekturę, wydajność, skalowalność
i jakość techniczną, bez realnej sprzedaży i otoczki operacyjnej prawdziwego sklepu. Wcześniejsze wersje procesu
(własny orkiestrator, role agentów, obowiązkowe etapy, wielokrotne przeglądy, TDD i testy na każdym poziomie)
kosztowały więcej czasu i tokenów, niż dawały jakości; historia jest w gicie. Audyt z 2026-12-09 zakończył się
decyzjami właściciela D1–D13, które ta decyzja zapisuje. Obowiązuje ASH 2.2; wersje oznaczają tagi `ash-v<wersja>`.

## Decyzja

1. **ASH to konfiguracja Claude Code, nie framework**: główny `CLAUDE.md` (zasady uniwersalne i zasady Shop),
   `CLAUDE.md` obszarów, skille z wiedzą spoza kodu, jeden agent `verifier`. Bez orkiestratora, ról, własnego
   schedulera ani hooków.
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
6. **Modele** (D8): model i effort proporcjonalne do trudności; najdroższe tylko z uzasadnieniem.
7. **Komunikacja** (D12): jedna decyzja na wiadomość, z rekomendacją; po zatwierdzeniu zakresu praca samodzielna;
   polecenia właściciela mają pierwszeństwo przed procedurami ASH, w granicach bezpieczeństwa i uprawnień.
8. **Twarde granice** zostają technicznie wymuszone: CI z rulesetami, bramka pochodzenia treści z GitHuba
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

## Konsekwencje

- Jakość poza CI zależy od instrukcji i jednego przeglądu; regres widać w poprawkach po merge'u.
- Sesja w worktree aplikacji desktopowej czyta skille, agentów i `.claude/settings.json` z głównego checkoutu: zmiana
  działa po jego aktualizacji i od razu dla wszystkich sesji.
