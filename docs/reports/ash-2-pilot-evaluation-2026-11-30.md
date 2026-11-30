# Ocena pilotażu ASH 2.0: #968 i #806 (2026-11-30)

Rewizja: `main` `ca64acce` (tag `ash-v2.0`); #806 na gałęzi PR #1010, `51ecb71e`.

Ocena na żądanie właściciela według `docs/features/ash-2/spec.md`, sekcja 6, „Ocena ASH 2.0”: jakość, czas do
gotowości, wartość tokenów, wiadomości właściciela, poprawki po merge'u i skuteczność niezależnej weryfikacji. Źródła:
transkrypt sesji (`05b20973`), metryki Claude Code w Prometheusie (`claude_code_cost_usage_USD_total`, wartość według
cennika API, nie rachunek), GitHub (PR, przebiegi CI). Dwa małe zadania to za mało, żeby wnioskować o trendzie;
porównanie z ASH 1.0 jest przybliżone. Raport niczego nie zmienia w procesie, skillach ani ASH.

## 1. Podsumowanie

| Miara | #968 (PR #1007) | #806 (PR #1010) | ASH 1.0 (odniesienie) |
|---|---|---|---|
| Rodzaj zmiany | panel: `maxlength` liczy punkty kodowe jak API | API + panel: endpoint limitu, odmowa pliku przed wysłaniem | epiki 7–11 zadań |
| Start → PR otwarty | 9 min | 1 h 12 min, w tym ~54 min czekania na okno hosta | 0,46–1,03 h na zadanie (3 epiki serii v1), mediana AO 1,73 h |
| Start → zielone CI (gotowy do merge'a) | 24 min | 1 h 32 min | — |
| Czas pracy bez czekania | ~9 min | ~25 min (z poprawką CI) | — |
| CI | zielone za pierwszym razem, 15 min | czerwone raz (`make e2e-check`), po poprawce zielone, 16 min | 14,8–23,0 min (ostatni push) |
| Wartość tokenów (cennik) | ≈ 3,54 USD | ≈ 12,1 USD do zielonego CI (z kompaktowaniem kontekstu i częścią pracy nad tą oceną) | 8,2–16,5 USD na zadanie |
| Tokeny wyjściowe / odczyt cache | 49 tys. / 9,1 mln | ≥ 70 tys. / ≥ 22,7 mln (do otwarcia PR) | — |
| Wiadomości właściciela | 2 (start, merge) | 3 (start, polecenie z oceną, polecenie domknięcia) + merge | 2–11 na epik |
| Przegląd niezależny | `/code-review` w tym samym kontekście | `/code-review` medium w świeżym kontekście (subagent) | Codex + review agentów |
| Znaleziska: ważne / drobne | 1 / 2 | 0 / 5 | — |
| QA na stosie przed merge'em | nie | tak (`make e2e-agent`, axe, 1280 i 375 px) | tak |
| Poprawki po merge'u | 0 (QA po merge'u przy #806: zgodne) | — (nie zmergowany) | 10 z 29 ucieczek to odroczenia |

## 2. #968 (PR #1007)

- **Jakość:** przegląd znalazł jeden ważny błąd (pola bez ograniczenia mogły przekroczyć limit 1 MiB treści i dostać
  413), naprawiony przed PR. Dwie drobne uwagi pominięto: licznik ponad limitem bez wskazówki przed zapisem i test
  wysyłki emoji, który przechodzi bez poprawki. Druga stoi w sprzeczności z zasadą „test ma padać, gdy zachowanie jest
  zepsute” (główny `CLAUDE.md`, „Testy”); pozostałe testy poprawki padają bez niej, więc luka dotyczy jednego testu.
- **Weryfikacja na stosie:** przed merge'em jej nie było; zachowanie sprawdzono po merge'u, przy QA #806 (marka z 60
  emoji zapisuje się, 61. emoji pole nie przyjmuje, 61 znaków ASCII daje polskie naruszenie przy polu). Wynik zgodny,
  ale kolejność odwrotna od „Kiedy praca jest skończona”.
- **Przegląd:** `/code-review` uruchomiony skillem w kontekście autora, nie w świeżym kontekście, jak wymaga główny
  `CLAUDE.md` („Przegląd”). Mimo to znalazł ważny błąd.
- **Czas i koszt:** najkrótszy przebieg w historii projektu dla zmiany z testem przed kodem i przeglądem; koszt poniżej
  dolnej granicy zadania ASH 1.0. Zakres był jednak mały i dobrze opisany w zgłoszeniu.

## 3. #806 (PR #1010)

- **Jakość:** decyzja z „Niewiadomych” zgłoszenia podjęta samodzielnie i opisana w PR (osobny endpoint, jedno źródło
  limitu). Testy przed kodem na trzech poziomach (funkcjonalny API, Vitest, E2E na prawdziwych limitach proxy), QA na
  stosie z axe i zrzutami 1280 i 375 px.
- **Przegląd:** świeży kontekst, 5 drobnych uwag, 0 ważnych. Cztery poprawione; jedna wartościowa merytorycznie
  (zawieszony odczyt limitu blokowałby kolejkę wysyłek). Jedna poprawka (usuwanie plików testu E2E od razu po wyborze)
  sama wprowadziła błąd, który złapał dopiero ponowny przebieg E2E: przeglądarka czyta wybrany plik przy wysyłce. To
  dowód, że uruchomienie testów po poprawkach z przeglądu jest potrzebne, nie formalność.
- **Błędy złapane dopiero w CI:** pierwszy push był czerwony na kroku `make e2e-check` (sprawdzanie typów testów
  E2E): test importował `node:fs`, a testy E2E nie mają typów Node. Lokalnie test przechodził, bo Playwright nie
  sprawdza typów, a `make e2e-check` nie jest częścią `make check` ani lokalnej weryfikacji, której wymaga główny
  `CLAUDE.md`. Poprawka: pliki budowane w stronie, bez dysku (to usunęło też potrzebę sprzątania 137 MiB).
- **Strażnik konfiguracji:** test limitów sprawdzono mutacją (Caddy 64 MiB → test czerwony).
- **Czas:** 75% czasu do PR to czekanie na okno hosta (PERF-3 i PERF-4 mierzyły na tym samym hoście). Praca sama w sobie
  zajęła ~18 min.
- **Koszt:** wyższy niż #968 głównie przez długi kontekst sesji (trzecie zadanie z rzędu, kompaktowanie): odczyt
  cache 22,7 mln tokenów przy 70 tys. wyjściowych.

## 4. Tagi, migracja i telemetria

- **`ash-v1-final`:** tag lekki na `1477e84b` (#1004), ostatnim commicie `main` przed #1000 (ASH 2.0, `f9279ad4`); jest
  na `origin`. Zgodnie ze spec, sekcja 9.
- **`ash-v2.0`:** tag z adnotacją na `ca64acce` (#1008, PR sprzątający), obecny `HEAD` `main`; jest na `origin`;
  `ash-v1-final` jest jego przodkiem.
- **Migracja (spec, sekcja 9):** zakończona. Główny checkout stoi na `main` `ca64acce`, czysty. `.claude/agents` ma
  tylko `verifier`, `.claude/skills` 15 skilli ASH 2.0, bez skilli ASH 1.0; `autoCompactWindow` 300 000; katalogów
  `tools/metrics`, `tools/evals-pilot`, `tools/ash` nie ma. Odwołania do nich na `main` są tylko w dokumentach
  historycznych, ze wskazaniem tagu. Odstępstwo od kolejności z sekcji 9: PR sprzątający zmergowano po jednej
  funkcji (#968), nie po dwóch, decyzją właściciela (merge z pominięciem checków przez `merge-override`); ocena drugiej
  funkcji (#806) odbyła się już na wyczyszczonym `main`.
- **Telemetria:** działa. Stos `agent-observability` (kolektor, Prometheus, Loki, Grafana) działa od 15 h; Prometheus
  ma próbki z ostatnich 10 min dla 4 sesji, ostatnia próbka tej sesji miała 3,5 min; Loki przyjmuje zdarzenia
  (232–266 na 10 min). Koszty w tym raporcie pochodzą z tej telemetrii.

## 5. CI na `main` po wymuszonym merge'u #1008

Przebieg push na `ca64acce` ([46367707566](https://github.com/piotrp321/shop/actions/runs/46367707566)): zielony,
wszystkie 11 jobów (`checks` w częściach, 4 części E2E), 07:37–08:07 czasu polskiego. Usunięcie agentów, skilli
i narzędzi ASH 1.0 nie zepsuło niczego, co sprawdza CI.

## 6. Problemy

1. **Przegląd #968 w kontekście autora** zamiast w świeżym. Reguła istnieje; sesja jej nie zastosowała przy małej
   zmianie.
2. **Pominięta uwaga o teście, który przechodzi bez poprawki (#968)**, choć dotyczy zasady testu przed kodem; brak
   jednozdaniowego uzasadnienia w PR, jakiego wymaga „Bez samodzielnych odroczeń”.
3. **Brak QA na stosie przed merge'em #968.** Ryzyko małe (zmiana `maxlength`), ale reguła „Kiedy praca jest
   skończona” mówi o weryfikacji przed gotowością.
4. **Bramka pochodzenia:** wcześniej w tej sesji treść zgłoszeń czytano `gh issue view` z pominięciem
   `tools/agent-security/github_trust.py`. Autorem zgłoszeń jest właściciel, więc bez skutku, ale to naruszenie zasady
   z głównego `CLAUDE.md`.
5. **Rywalizacja o host:** jeden host dla stosów kilku sesji i pomiarów PERF. Uzgadnianie okien działa (wiadomości
   „start”/„koniec”), ale wydłuża czas do gotowości (#806: ~54 min czekania) i kosztuje tokeny na koordynację.
6. **Lokalna weryfikacja #806 nie obejmowała `make e2e-check`**, więc błąd typów testu E2E wyszedł dopiero w CI
   (jeden dodatkowy przebieg CI). Poprawka z przeglądu (usuwanie plików testu zaraz po wyborze) też wprowadziła
   błąd, złapany lokalnie ponownym przebiegiem E2E.
7. **PR sprzątający przed drugą funkcją:** odstępstwo od kolejności migracji, za zgodą właściciela; ocena nie pokazała
   jego skutków (CI `main` zielone).
8. **Koszt długiego kontekstu:** trzy zadania w jednej sesji podniosły koszt trzeciego ~3 razy względem pierwszego przy
   podobnej wielkości pracy.

## 7. Rekomendacje (do decyzji właściciela, niewdrożone)

1. Przy następnych zadaniach sprawdzać na końcu punkty 1–3 z sekcji 6 (świeży kontekst przeglądu, uzasadnienie
   pominiętej uwagi, QA przed gotowością). To istniejące reguły; zmiany procesu nie proponuję.
2. Jedno zadanie na sesję, gdy zadania są niezależne: niższy koszt kontekstu, bez kompaktowania w trakcie pracy.
3. Przy zmianie testów E2E uruchamiać lokalnie `make e2e-check` (istniejący cel; to praktyka sesji, nie zmiana
   procesu).
4. Zadania wymagające stosu planować poza oknami pomiarów PERF albo przyjąć czekanie jako koszt znany z góry.
5. Ocenę powtórzyć po kilku zadaniach średniej wielkości (z `verifier` i `perf`), bo dwa małe zadania nie sprawdziły
   tych części ASH 2.0.

## 8. Czego nie zmierzono

- Faktycznego kosztu (abonament): tylko wartość według cennika.
- Czasu właściciela poza liczbą wiadomości.
- Regresji w oknie 14 dni: okno otwarte.
- `verifier` i `perf`: zadania ich nie wymagały (brak pieniędzy, współbieżności, gorącej ścieżki).
