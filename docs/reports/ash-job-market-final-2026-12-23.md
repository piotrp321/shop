# ASH wobec ofert pracy: porównanie końcowe (2026-12-23)

| | |
|---|---|
| Rewizja | `origin/develop` = `a38d3dd67` (z #1540 autofix, #1615 serwer MCP `ash-metrics`, #1613 README i case study) |
| Źródła ofert | raport „Rynek pracy: tworzenie oprogramowania z agentami AI” (justjoin.it, odczyt 2026-11-18, 56 przeczytanych ofert O1–O56), usunięty z repozytorium w #1325, w historii: `git show dee783b6b^:docs/reports/ai-engineering-job-market-2026-11-18.md`; [functional-audit-recruitment-2026-12-10](functional-audit-recruitment-2026-12-10.md) (funkcje sklepu wobec platform e-commerce, nie ASH, więc do macierzy nie wnosi wymagań) |
| Inne researche | w historii `docs/reports` nie ma innych raportów o ofertach ani rekrutacji (`git log --all --diff-filter=D` i bieżący katalog) |
| Rola docelowa | Senior albo Tech Lead, AI-augmented engineering; role produktowego LLM (RAG, LangGraph, fine-tuning) są poza zakresem decyzją właściciela |
| Próg istotności | wymaganie z co najmniej ~20% ofert (11 z 56) albo kluczowe dla roli, którego nie da się pokazać istniejącym materiałem |

## 1. Macierz

Liczby ofert pochodzą z raportu z 2026-11-18 (sekcje 3–5); próba jest celowa, nie losowa. „Pokryte” oznacza, że
rekruter znajdzie dowód w publicznym repozytorium.

| Wymaganie z ofert | Ofert | Dowód w repo | Stan |
|---|---|---|---|
| Praktyczna, codzienna praca z agentem kodującym (Claude Code wprost w 38) | 36 | `CLAUDE.md`, `.claude/`, [case study](../ash-case-study.md) (1 101 zmergowanych PR-ów w 57 dni) | pokryte |
| Weryfikacja i przegląd wyniku AI, odpowiedzialność za kod | 16 | `CLAUDE.md` („Przegląd”, „Czerwone i pominięte”), `.claude/agents/verifier.md`, case study: „What the review caught” i „What the process did not catch” | pokryte |
| Code review jako element procesu, przegląd AI przed człowiekiem | 21 | `/code-review` epiku przez subagenta w świeżym kontekście (`CLAUDE.md`), merge u właściciela | pokryte |
| Specyfikacja przed implementacją, dzielenie pracy dla agenta | 16 | `docs/features/<funkcja>/spec.md` (77 specyfikacji), zasada epiku w `CLAUDE.md` | pokryte |
| Budowa agentów, skilli, workflowów wpiętych w repo, CI/CD, review i testy | 13 | `.claude/skills/` (16), `.claude/agents/` (2), hooki w `.claude/settings.json`, `.github/workflows/autofix.yml`, `tools/` | pokryte |
| Kontekst agenta: pliki instrukcji, pamięć projektu, harness | 8 | `CLAUDE.md` w każdej aplikacji i obszarze, skille, [ADR ASH](../adr/agentic-software-house.md) | pokryte |
| MCP (budowa serwera mile widziana w 5) | 25 | `tools/ash-mcp/`, `.mcp.json`, [spec](../features/ash-mcp/spec.md) | pokryte (#1615) |
| Ewaluacje (zbiory testowe, regresja) | 22 | eval `/code-review` na zasianych błędach z historii repozytorium (gałąź `feat/review-eval`, sesja w toku); wcześniejsze evale skilli z i bez skilla (`ash-2-skill-evals-subsystems-2026-11-29`, w historii gita od `f9279ad4a`) | brak na tej rewizji; zamyka go eval z `feat/review-eval`, jeśli trafi do `develop` |
| CI/CD i testy automatyczne | 36 | `.github/workflows/quick.yml`, `ci.yml`, `deploy.yml`, rulesety w `tools/rulesets/`, `make check` | pokryte |
| Bezpieczeństwo, sekrety, dane osobowe | 31 | [ADR agent-security](../adr/agent-security.md) (prompt injection przez treści z GitHuba, czego oferty przy agentach kodujących nie wymieniają), `tools/agent-security/`, reguła `deny` dla `gh pr merge --admin` | pokryte |
| Guardrails i punkty kontroli człowieka | 11 | `CLAUDE.md` („Autonomia”, „Merge”, tryb nocny), hook archiwizacji, rulesety, bramka pochodzenia treści | pokryte |
| Obserwowalność | 17 | Sentry i Grafana aplikacji (`docs/adr/observability.md`), telemetria OpenTelemetry sesji agentów (`docs/features/telemetry/spec.md`) | pokryte |
| Odpowiedzialność do produkcji, incydenty | 18 | deploy po merge'u do `main` (k3s, Argo CD), [autofix](../features/observability-autofix/spec.md): Sentry/Grafana → issue → sesja naprawcza → PR | pokryte; autofix jest w `develop`, jeszcze nie na `main` |
| Kontrola kosztu modeli | 13 | case study, sekcja „Cost and time” (koszt na model, wersję procesu i epik), dobór modelu i effortu w `CLAUDE.md`, narzędzie MCP `epic_metrics` | pokryte |
| Pomiar wpływu AI na dostarczanie (KPI, przepustowość, DORA wprost w 2) | 11 | case study (output, koszt, ucieczki błędów); **brakowało metryk dostarczania typu DORA**, uzupełnione w rozdziale 2 tego raportu z danych gita | pokryte po uzupełnieniu |
| Wiedza o ograniczeniach LLM (halucynacje, kontekst, koszt) | 7 | case study: „What the process did not catch”, „Limits of these numbers”; kompaktowania kontekstu w telemetrii | pokryte |
| Wspólne standardy zamiast indywidualnych preferencji | 9 | konfiguracja w repo, czytana przez każdą sesję z głównego checkoutu | pokryte |
| Zapis decyzji (ADR, RFC) | 6 | `docs/adr/` (9 ADR-ów) | pokryte |
| Równoległe sesje agentów i scalanie wyników | 3 | worktree na sesję, sesje uruchamiane z sesji, osobny `COMPOSE_PROJECT_NAME` (`CLAUDE.md`, „Środowisko”) | pokryte |
| Wersjonowanie promptów i konfiguracji | 3 | tagi `ash-v*` (dziewięć wersji procesu), porównanie wersji w `compare_ash_versions` | pokryte |
| Warsztaty, szkolenia, transfer wiedzy | 14 | materiał pisemny: README („How AI agents build this project”), ADR, case study; warsztatów repozytorium nie pokaże | częściowo; brak nieistotny (rozdział 4) |
| Prowadzenie ludzi, rozmowy z zarządem, zarządzanie zmianą | 8 / 7 / 3 | poza repozytorium | poza zakresem repo |
| Publiczne materiały, portfolio, open source | 4 (+ O28) | publiczne repozytorium, README, case study; brak pliku `LICENSE` | częściowo; decyzja właściciela (rozdział 4) |
| Budowa systemów LLM w produkcji (RAG, LangGraph, LangChain, fine-tuning) | 27 / 17 / 10 | — | poza zakresem decyzją właściciela |
| Obserwowalność LLM (Langfuse, LangSmith) | 6 | telemetria sesji agentów pełni tę rolę dla procesu, nie dla produktu | poza progiem i zakresem (rola produktowego LLM) |
| Migracje i stary kod z agentami | 6 | migracje schematu w epikach, refaktoryzacje ASH 2.x | poza progiem |

## 2. Co uzupełniono: metryki dostarczania z gita

Jedyny istotny brak, który da się pokryć istniejącymi danymi, to pomiar dostarczania w kategoriach, o które pytają
oferty (O17: cycle time, throughput, defect rate, DORA; O27: zmierzony wzrost przepustowości). Case study podaje liczby
wyjścia i kosztu, ale nie podaje częstotliwości wdrożeń, czasu do produkcji ani udziału nieudanych wdrożeń. Liczby
poniżej policzono z `origin/main` i `origin/develop` na rewizji z nagłówka, dla okresu od wprowadzenia przepływu
`develop` → `promote/*` → `main` (2026-12-01) do 2026-12-22.

| Metryka (odpowiednik DORA) | Wartość | Jak policzono |
|---|---|---|
| Częstotliwość wdrożeń | 49 wdrożeń na produkcję w 22 dni (średnio 2,2 dziennie), w 17 różnych dniach; w tym 47 promocji `develop` → `main` | 49 commitów pierwszego rodzica `origin/main` (42 merge commity `promote/*`, 5 squashowanych promocji, 2 hotfixy); każdy push do `main` wdraża |
| Czas od merge'a zmiany do produkcji | mediana 5,0 h, 90. percentyl 67,7 h | dla 387 z 392 commitów pierwszego rodzica `origin/develop` od 2026-12-01: czas od commita w `develop` do pierwszego commita `main`, który go zawiera; 5 commitów z 22–23.12 czeka na promocję i nie jest liczonych |
| Wdrożenia naprawcze (hotfix) | 2 z 49 commitów do `main` (#1045 2026-12-02, #1310 2026-12-08) | commity pierwszego rodzica `origin/main` spoza `promote/*` |

Ograniczenia: udział nieudanych wdrożeń jest zaniżony, bo błąd produkcyjny naprawiony w następnej promocji nie jest
hotfixem; czasu przywrócenia usługi (MTTR) dane gita nie zawierają. Czas od merge'a do produkcji nie obejmuje pracy
na gałęzi epiku przed squashem; czas sesji na epik podaje case study (mediana 1,9 h aktywności). Brak punktu
odniesienia sprzed agentów: projekt od początku powstaje z agentami, więc liczby opisują proces, a nie przyspieszenie
wobec zespołu bez AI.

Proponowane zdanie do case study (sekcja „Output”, wiersz tabeli; dopisuje sesja koordynująca):

> | Delivery (DORA-style), 2026-12-01 to 2026-12-22 | 49 production deploys in 22 days (47 promotions, 2 hotfixes); median 5 h from a merge
> into `develop` to production (p90 68 h). Failed deploys fixed by the next promotion are not counted, and
> git holds no restore times | `git log --first-parent origin/main`, method in `docs/reports/ash-job-market-final-2026-12-23.md` |

## 3. Czego świadomie nie robimy i dlaczego

- **Żadnego nowego komponentu ASH.** Wszystkie wymagania ponad progiem poza ewaluacjami mają dowód w repozytorium albo
  są poza zakresem, a ewaluacje zamyka trwająca sesja evalu; nowy skill, agent, hook, workflow ani narzędzie nie zamyka żadnej luki z ofert.
- **RAG, LangGraph, LangChain, Langfuse, testy bezpieczeństwa GenAI produktu.** Wymagania ról, w których LLM jest
  produktem (klasa B raportu z 2026-11-18); poza zakresem decyzją właściciela.
- **Materiały szkoleniowe i „playbook” wdrożenia ASH w innym repozytorium.** Transfer wiedzy (14 ofert) dotyczy głównie
  ról wdrożeniowych w dużych organizacjach (klasa C), a warsztaty i coaching rekruter oceni w rozmowie, nie w repo.
  README, ADR i case study już pełnią rolę materiału pisemnego; osobny podręcznik byłby dublem.
- **Własny eval w tej sesji.** Eval `/code-review` prowadzi osobna sesja (`feat/review-eval`); dublowanie go nie ma
  sensu. Dopóki nie trafi do `develop`, ewaluacje (22 oferty) są jedynym otwartym istotnym brakiem.
- **Uruchomienie autofixu na produkcji.** Wymaga promocji do `main` i kroków właściciela z sekcji „Wdrażanie”
  specyfikacji; promocja jest poza zakresem tej sesji.
- **Pomiar MTTR i nieudanych wdrożeń.** Wymagałby nowego źródła danych (zdarzeń incydentów); liczby z gita wystarczą
  do pokazania sposobu pomiaru.

## 4. Pozycje dla właściciela poza macierzą

- **`LICENSE`.** Repozytorium jest publiczne, ale bez licencji, więc prawnie nie jest open source. Analiza CV
  z 2026-12-22 wskazała ten brak, a plan zakończenia zostawił go decyzji właściciela. To decyzja prawna i biznesowa,
  nie komponent ASH; ta sesja jej nie podejmuje.

## 5. Werdykt

Na rewizji `a38d3dd67` ASH pokrywa każde wymaganie z ofert dla roli Senior/Tech Lead AI-augmented engineering, które
da się pokazać w repozytorium, z dwoma wyjątkami: pomiar dostarczania uzupełnia ten raport liczbami z gita, bez nowego
komponentu, a ewaluacje pozostają brakiem do czasu merge'a evalu `/code-review` z osobnej sesji.
