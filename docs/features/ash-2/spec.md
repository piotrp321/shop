# ASH 2.0

Sposób pracy agentów w tym repozytorium, zaakceptowany przez właściciela 2026-11-29 i wdrażany według sekcji 9
(stan wdrożenia jest tam). Podstawa: research
`docs/reports/ash-2-0-research-2026-11-29.md`, analiza ofert `docs/reports/ai-engineering-job-market-2026-11-18.md`,
aktualna dokumentacja Claude Code i ustalenia z dyskusji z 2026-11-29. Efekty oznaczone [H] to hipotezy do sprawdzenia
na realnych funkcjach, nie wyniki pomiaru.

## 1. Architektura

ASH 2.0 to skonfigurowany Claude Code, nie framework. Główna sesja projektuje, implementuje i weryfikuje. Nie ma
orkiestratora, ról ani obowiązkowego przebiegu.

| Warstwa | Co zawiera | Kto wymusza |
|---|---|---|
| Zawsze | `CLAUDE.md` główny i plików aplikacji: zasady i fakty spoza kodu | instrukcja |
| Na żądanie | skille z wiedzą „jak”: siedem przekrojowych i osiem podsystemów od PR 1, `retro` z PR sprzątającym | model ładuje według opisu; `CLAUDE.md` mówi, kiedy którego użyć |
| Niezależność | natywne `/code-review` i jedna definicja agenta `verifier` | instrukcja |
| Twarde bramki | CI z rulesetami, bramka pochodzenia treści z GitHuba, merge i wdrożenie po stronie właściciela | platforma |
| Stan pracy | git, specyfikacja albo plan funkcji, opis PR | — |

Docelowa struktura plików:

```
CLAUDE.md                              zasady obowiązujące zawsze, wskaźnik skilli, „Compact Instructions”
apps/{api,store,admin}/CLAUDE.md       zasady obszaru; ładują się przy pracy w katalogu
e2e/CLAUDE.md                          stos, konta, pułapki Playwrighta (wspólne dla skilli qa i ui)
infra/k8s/CLAUDE.md                    bez zmian
.claude/settings.json                  próg kompaktowania 300 tys. tokenów
.claude/agents/verifier.md             jedyna definicja agenta
.claude/skills/design/                 projekt złożonej zmiany
.claude/skills/qa/                     weryfikacja na działającej aplikacji
.claude/skills/perf/                   wydajność i skala
.claude/skills/ui/                     projektowanie, implementacja i weryfikacja interfejsu
.claude/skills/testing/                strategia i jakość testów
.claude/skills/security/               bezpieczeństwo aplikacji: tożsamość, wejście, dane osobowe, nadużycia
.claude/skills/debugging/              diagnoza w tym stosie i objawy, które mylą
.claude/skills/{persistence,messaging,search}/        podsystemy API
.claude/skills/{store-caching,store-bff,store-sentry}/  podsystemy sklepu
.claude/skills/{admin-patterns,admin-runtime}/        podsystemy panelu
.claude/skills/retro/                  analiza na żądanie, tylko odczyt (wchodzi z PR sprzątającym, w miejsce `/retro` ASH 1.0)
.claude/skills/<skill>/evals/          kilka przypadków ewaluacji dla najważniejszych skilli
docs/vision.md                         + budżety wydajności gorących ścieżek (z wyników PERF)
docs/adr/agentic-software-house.md     decyzje ASH 2.0 i ich uzasadnienie (zamiast „Przebiegu epiku”)
docs/adr/agent-security.md             bez zmian
docs/features/<funkcja>/               specyfikacja i plan proporcjonalnie do zadania
docs/reports/                          historia: research, audyty, pomiary, wyniki EVALS 2.0
tools/agent-security, tools/rulesets   bez zmian
.github/                               bez zmian, w tym `scripts/ci-wait.sh`
~/.claude/CLAUDE.md                    język i czas polski (Europe/Warsaw) w komunikacji
```

## 2. Skille

Skill zawiera wyłącznie to, czego model nie wie o tym projekcie: narzędzia, środowiska, pułapki, klasy błędów, które
tu uciekały, i opinie właściciela. Nie zawiera bramek, szablonów raportów ani wag. Liczba skilli nie jest limitem;
nowy skill wymaga konkretnej wartości ponad natywne możliwości.

| Skill | Kiedy | Co wnosi | Źródło wiedzy w ASH 1.0 |
|---|---|---|---|
| `design` | zmiana złożona albo ryzykowna: nowy moduł, model danych, kontrakt, decyzja zależna od skali | docelowa skala i budżety; typy założeń, które zawiodły (facety na 10 mln, test planu na kilku wierszach, ustawienia domyślne bez decyzji); pytania o spójność danych, idempotencję, współbieżność i awarie; wymagania w formie sprawdzalnej; które założenie sprawdzić eksperymentem przed implementacją; decyzje dla właściciela zebrane razem z rekomendacją; przegląd projektu przez `verifier` | `/brainstorm`, `/planner`, `architecture-reviewer` |
| `qa` | zmiana zachowania aplikacji | każde wymaganie sprawdzone na działającym stosie; brak, utrata i uszkodzenie wejścia; powtórne uruchomienie; równoległe żądania; zasada przekrojowa sprawdzana także poza diffem; integracje i awarie; pułapki środowiska; znalezisko staje się testem regresji | `qa-adversarial`, `tester` |
| `perf` | zmiana dotyka dużego zbioru albo krytycznego elementu: zapytania, indeksy, mapowania, operacje masowe, cache, kolejki, współbieżność, pamięć, sieć | profile danych i środowiska; istniejące narzędzia (k6 w `load/`, Grafana, skrypty pomiarowe); nieobciążony host; odróżnianie wyniku od szumu; trzy szczeble weryfikacji (sekcja 6) | program PERF, raporty wydajności |
| `ui` | projektowanie, implementacja i weryfikacja interfejsu | system projektowy, tokeny i istniejące komponenty; rozmiary ekranów, klawiatura, fokus, dostępność, stany błędów i ładowania, najdłuższe wartości, żądanie w toku; `make e2e-agent` i jego pułapki | `ux-reviewer` |
| `testing` | projektowanie testów nietrywialnej zmiany, poprawka błędu | jakość ponad liczbę; bez nadmiernego mockowania, testów szczegółów implementacji i powielania scenariusza na kilku poziomach; przypadki z kontraktu, nie tylko z tabeli wymagań; test pada, gdy zachowanie jest zepsute; wskaźniki do wzorców w `CLAUDE.md` aplikacji i zestawu nietypowych wartości wejścia | `developer`, `code-reviewer`, `CLAUDE.md` aplikacji |
| `retro` | na żądanie właściciela | gdzie są transkrypty, telemetria i dane PR; techniki analizy przyczyn, kontekstu, czasu i tokenów; wynik: przyczyny i propozycje, w pierwszej kolejności test albo kontrola w CI; tylko odczyt, wiele analiz naraz, żadnych zmian procesu | `retro-analyst`, metoda researchu z 2026-11-29 |
| `security` | zmiana uwierzytelniania, uprawnień, trasy publicznej, wejścia, danych osobowych, sekretów, limitów | dwa realmy i role, granice zaufania BFF i API, klasy dziur i nadużyć z audytów, przepływ sekretów i danych osobowych, istniejące mechanizmy do użycia, sprawdzenie na stosie; przegląd robi natywne `/security-review` | audyty bezpieczeństwa, specyfikacje `hardening` i `abuse-limits` |
| `debugging` | test pada bez powodu, nieoczekiwany błąd, nieobsłużona wiadomość, stare dane, stos nie wstaje, czerwone CI | mapa od objawu do pierwszego miejsca i komendy, śledzenie po identyfikatorze korelacji, objawy tego środowiska, które mylą | wizja, runbook, pliki `CLAUDE.md`, Makefile |
| `persistence`, `messaging`, `search` | praca w podsystemie API | wykonanie migracji na dużych tabelach i testy planów; droga zdarzenia, transporty, ponowienia, łańcuch partii i testy kolejek; model indeksu, zapytania, zapis z wersją, przebudowa | `apps/api/CLAUDE.md` |
| `store-caching`, `store-bff`, `store-sentry` | praca w podsystemie sklepu | ISR, tagi, rewalidacja, liczba żądań, menu na stronach statycznych; szkielet route handlerów, dublery, kolejka zapisów koszyka, kasa; mechanizmy Sentry i map źródeł | `apps/store/CLAUDE.md` |
| `admin-patterns`, `admin-runtime` | praca w podsystemie panelu | budowa istniejących elementów ekranów, okien i list oraz testy komponentów; konfiguracja uruchomieniowa, obraz produkcyjny, mechanizmy Sentry | `apps/admin/CLAUDE.md` |

`design`, `qa` i `perf` podnoszą effort do `high` na czas swojej tury (pole `effort` w nagłówku skilla).

**Ewaluacje skilli.** Przy tworzeniu i istotnej zmianie skilla, natywnym narzędziem Anthropic do testowania skilli
(`skill-creator`): kilka przypadków na skill, wynik ze skillem i bez niego, trafność automatycznego wyboru, koszt
tokenów. Przypadki mają wszystkie skille poza `testing` i `retro`. Nie są krokiem dostarczania ani warunkiem PR. Przypadki i wyniki
EVALS 2.0 zostają jako materiał historyczny i źródło przypadków tam, gdzie pasują.

Narzędzie: `claude plugin eval` z zainstalowanego Claude Code (sprawdzone w wersji 2.1.323) albo skill
`skill-creator`, który czyta ten sam układ. Przypadek to katalog `evals/<nazwa>/` z `prompt.md`, `case.yaml`
i `graders/*.md`; układ i pola zgadzają się z szablonem, który narzędzie samo generuje (`claude plugin eval init
--bare`), i ze schematem `skill-creator`. Uruchomienie z katalogu skilla:
`claude plugin eval . --runs 1 --no-publish`. Bez `--runs 1` narzędzie robi trzy przebiegi na przypadek, każdy ze
skillem i bez niego; bez `--no-publish` wysyła raport na claude.ai. Pierwsze uruchomienie w katalogu wymaga
potwierdzenia zaufania przez właściciela (w terminalu albo jego wyraźną zgodą na `--trust-plugin`). Wyniki trafiają do
`evals/results/`, poza gitem.

Pierwsza ewaluacja (2026-11-29, `skill-creator`, Opus, jeden przebieg na wariant, odpowiedzi tylko do odczytu repo;
oba warianty miały główny `CLAUDE.md` i kod). Spełnione asercje ze skillem i bez niego; raport z surowymi
odpowiedziami: `docs/reports/ash-2-skill-evals-2026-11-29.md`:

| Skill | Ze skillem | Bez skilla | Tokeny ze skillem względem wariantu bez |
|---|---|---|---|
| `design` | 9/9 | 6/9 | +32% |
| `qa` | 17/17 | 16/17 | −7% |
| `perf` | 10/10 (9/10 przed poprawką skilla) | 8/10 | +9% |
| `ui` | 11/11 | 6/11 | +2% |

Bez skilla brakowało m.in. weryfikacji skali przed implementacją i rekomendacji przy decyzjach (`design`) oraz
najdłuższych wartości, szerokości 768 i 320 px i oglądania zrzutów (`ui`). W `qa` różnica jest mała: listę
scenariuszy model układa dobrze z samego `CLAUDE.md` i kodu, a przy pułapkach środowiska skill dał tę samą treść
szybciej (84 s wobec 157 s) i krócej. Przy drobnej zmianie tekstu oba warianty ograniczyły się do celowanego
sprawdzenia, więc skill nie wymusza pełnej weryfikacji na stosie.
Próba jest mała (jeden przebieg, ocena przez model, w jednym przypadku dwie oceny tej samej odpowiedzi różniły się
jedną asercją), więc wynik pokazuje kierunek, nie wielkość efektu. Trafność automatycznego wyboru skilla nie była
mierzona: skille załadują się dopiero z głównego checkoutu.

Ewaluacja dziesięciu skilli dodanych w drugim kroku (ta sama metoda, 17 przypadków; raport:
`docs/reports/ash-2-skill-evals-subsystems-2026-11-29.md`): ze skillem 68 z 73 asercji, bez skilla 62 z 73. Wyraźną
różnicę jakości dał `debugging` (8/8 wobec 5/8), niewielką `persistence`, `search` i `admin-runtime` (po jednej
asercji), żadnej `security`, `messaging` i pozostałe skille sklepu i panelu. Wariant bez skilla znajdował wiedzę
wydzieloną z `CLAUDE.md` w kodzie, konfiguracji i specyfikacjach, więc niezaładowanie takiego skilla kosztuje mało
jakości. Ze skillem odpowiedź powstawała za to taniej i szybciej we wszystkich dziesięciu skillach: łącznie 13% mniej
tokenów i 30% krócej. Zastrzeżenia te same: jeden przebieg na wariant, ocena przez model, zadania typu plan.

Ewaluacja `design` sprawdza rzeczy weryfikowalne: czy projekt wychwytuje pułapki znane z historii tego repo
(założenie skali bez weryfikacji, brak budżetu, skutek poza transakcją, decyzja biznesowa ukryta w projekcie) i czy
nie dokłada zbędnych mechanizmów. Ogólnej „jakości architektury” kilka przypadków nie zmierzy; tę ocenia przegląd
projektu i właściciel.

## 3. Zakres `CLAUDE.md`

Główny plik zawiera to, co obowiązuje w każdej sesji. Zalecenie 200 linii jest wskazówką; wiedzy nie usuwamy dla
samego rozmiaru, tylko przenosimy do skilla, gdy jest potrzebna czasem.

Zostaje bez zmian merytorycznych: język, struktura repo, środowisko (Docker, Makefile), „Serwer, GitHub
i bezpieczeństwo agentów”, „Kontrakt API, obrazy, skala”, „Lista jakości”, „Dokumentacja”, „Czego nie robić”.

Nowa, krótka sekcja „Sposób pracy” zastępuje obecne „Sposób pracy” i „Epiki, agenci i przegląd”:

- **Autonomia.** Sesja sama analizuje, planuje, implementuje, testuje i doprowadza PR do gotowości. Pyta tylko o
  decyzję produktową, biznesową, istotną architektoniczną albo zmianę przyjętych wymagań; pytania zbiera razem,
  z rekomendacją, i dalej robi to, co od odpowiedzi nie zależy.
- **Kiedy praca jest skończona.** Wymagania są sprawdzalne i sprawdzone; testy przechodzą; zmiana zachowania
  przećwiczona na działającej aplikacji; nietrywialna zmiana przeszła niezależny przegląd całości; potwierdzona
  konkretna ścieżka błędu jest naprawiona, a ta sama wada wyszukana w całym kodzie; istotne założenie wydajności jest
  zweryfikowane albo przyniesione właścicielowi; CI jest zielone.
- **Odstępstwa.** Sesja nie odracza sama potwierdzonego błędu ani nierozstrzygniętego ryzyka wydajności. Uzasadniony
  powód, by czegoś nie naprawiać, podaje właścicielowi w jednym zdaniu w PR.
- **Dokumenty proporcjonalnie.** Proste zadanie bez dokumentu; większa funkcja z jednym dokumentem; złożona ze
  specyfikacją, planem przy pracy na kilka PR-ów i przeglądem projektu. Decyzja z rozmowy trafia do pliku od razu.
- **Testy.** Test przed kodem dla logiki domeny i poprawek błędów; test ma realnie wykrywać naprawiany błąd; bez
  dokumentowania przebiegu. Osłabiony albo wyłączony istniejący test bez podstawy w wymaganiach jest błędem.
- **Istniejące narzędzia najpierw.** Przed nowym skryptem, narzędziem albo mechanizmem sprawdź, czy projekt albo
  używana technologia już go nie ma. Dotyczy zwłaszcza pomiarów, testów, telemetrii i infrastruktury.
- **Prostota.** Najprostsze rozwiązanie spełniające rzeczywiste wymagania, także jakościowe i skali. Bez
  refaktoryzacji kodu niezwiązanego z zadaniem.
- **Subagenci i modele.** Zasady z sekcji 4 i 5 w trzech zdaniach.
- **Komunikacja.** Krótka wiadomość przy zdarzeniu (otwarty PR, wynik przeglądu, blokada, gotowe do merge'a); przed
  długą operacją przewidywana godzina końca; powiadomienie na telefon tylko przy gotowości do merge'a, potrzebnej
  decyzji albo istotnej blokadzie.
- **Wskaźnik skilli** i **„Compact Instructions”**: decyzje właściciela, stan wymagań, otwarte znaleziska, co
  zweryfikowano, następny krok.

Znika: obowiązkowa akceptacja planu, dowód fazy RED, przebieg epiku, kroki pomiaru, stałe sekcje opisu PR, budżet
rund przeglądu, wagi i reguły odroczeń, przekazanie do retro.

**Pliki `CLAUDE.md` obszarów.** Zasada podziału: w pliku zostaje wszystko, co musi obowiązywać zawsze (reguły,
ograniczenia, gwarancje i ich granice, własności bezpieczeństwa i prywatności, warunki budowania, decyzje
niewidoczne w kodzie), w oryginalnym brzmieniu; do skilla przechodzi wiedza „jak”, wzorce i pułapki jednego
podsystemu; nic nie istnieje w dwóch miejscach, a plik ma w miejscu przeniesienia wskaźnik do skilla. Wynik: API
560 → 535 linii, sklep 522 → 471, panel 269 → 228; `infra/k8s/CLAUDE.md` bez zmian, bo to prawie same zasady zgód,
a część zdań przypinają testy. Pliki skróciły się mało, bo ich treść to w większości zasady: w pliku API zostały
m.in. pułapki Doctrine i lista jawnych wyjątków od persystencji przez rekordy ORM, które pierwsza wersja podziału
przeniosła, a niezależne sprawdzenie zakwalifikowało jako reguły spójności danych.

## 4. Agenci i natywne możliwości Claude Code

**Jedna definicja: `verifier`.** Ustala warunki niezależności poza zasięgiem autora zmiany: założenia, uzasadnienia
i oczekiwane wyniki ze zlecenia traktuje jak twierdzenia do sprawdzenia; dostaje wymagania i diff albo dokument
projektu. Wiedzę bierze ze skilla `qa`, `ui`, `design` albo `perf`. Używany przy pieniądzach, zamówieniach,
współbieżności i operacjach na danych, do weryfikacji interfejsu (zrzuty ekranu zostają poza głównym kontekstem) i do
przeglądu projektu złożonej zmiany.

- **Model.** Domyślnie Sonnet z effort `high` (weryfikacja interfejsu, rutynowe sprawdzenie). Sesja wskazuje w
  zleceniu Opus przy przeglądzie projektu oraz przy QA pieniędzy i operacji finansowych, spójności danych,
  współbieżności, uprawnień i innych szczególnie trudnych zmian.
- **Uprawnienia.** Narzędzia ograniczone natywnie w definicji do `Read`, `Grep`, `Glob`, `Bash` i `Skill`: bez `Edit`
  i `Write`, więc kodu aplikacji nie zmieni narzędziami edycji, a testy i skrypty uruchamia. To nie jest techniczna
  gwarancja: `Bash` może zapisać plik. Natywne mechanizmy sprawdzone w dokumentacji 2026-11-29 jej nie dają:
  - pole `tools` przyjmuje tylko nazwy narzędzi, a wpis ze wzorcem w `disallowedTools` usuwa cały `Bash`;
  - `permissionMode: plan` jest ignorowany, gdy sesja działa w trybie auto, a poza nim każde polecenie spoza zbioru
    tylko do odczytu (także `make`) czeka na zgodę;
  - reguły `permissions.deny` obowiązują całą sesję, nie jednego agenta, i nie obejmują skryptów, które same
    otwierają pliki;
  - sandbox ustawia się dla sesji, nie dla agenta, i nie współpracuje z Dockerem, przez który idą wszystkie testy;
  - `isolation: worktree` tworzy kopię z domyślnej gałęzi, czyli bez weryfikowanej zmiany, i nie blokuje zapisu
    z powłoki po ścieżce bezwzględnej.

  Twardą blokadę dałby hook, czyli własny mechanizm, którego nie budujemy. Zostaje wykrywanie natywnym gitem: sesja
  zleca weryfikację na zacommitowanym stanie, więc `git status --porcelain` jest pusty przed nią i ma być pusty po
  niej, a każda zmiana wprowadzona przez `verifier` jest widoczna i odwracalna przed commitem.

**Kiedy subagent.** Decyduje główna sesja: obszerne wyjście (testy, logi, szerokie szukanie, dokumentacja),
niezależna weryfikacja, zadania równoległe bez wspólnych plików w osobnym worktree, praca rutynowa na tańszym modelu.
Nie przy zadaniach sekwencyjnych, małych ani dzielących pliki.

| Potrzeba | Mechanizm natywny |
|---|---|
| niezależny przegląd całej zmiany | `/code-review` na `main...<gałąź>`, poziom środkowy; wyższy przy zmianie ryzykownej |
| uproszczenie kodu | `/simplify`, gdy zmiana jest duża albo przegląd zgłosił powtórzenia; potem testy |
| decyzje właściciela przed pracą | tryb planowania |
| szukanie i czytanie kodu | wbudowany subagent ze wskazanym tańszym modelem |
| praca równoległa | wbudowany subagent ogólny z izolacją worktree |
| kolejna część dużej funkcji | karta zadania po zmergowanym PR, gdy funkcja jest naturalnie podzielona |
| oczekiwanie na CI | istniejący `ci-wait.sh` w tle i odczyt stanu PR z aplikacji |
| komputer nie zasypia | natywna blokada usypiania na czas pracy i oczekiwania, zwalniana po operacji |
| powiadomienie | natywne powiadomienie aplikacji i telefonu |
| ewaluacja skilla | `skill-creator` |

Świadomie nieużywane:

- **Auto-fix, `/ship`, `/steward`.** W aplikacji dostarczanie komentarzy z PR jest tym samym przełącznikiem co
  Auto-fix, więc nie da się go włączyć bez ominięcia `github_trust.py`. Komentarze sesja czyta wyłącznie przez bramkę.
- **Zespoły agentów, skrypty Workflow, sesje chmurowe.** Brak potrzeby; wariant chmurowy wymagałby aplikacji GitHub.
- **Hooki.** Żadnego na start. Kandydat z realnym zastosowaniem to twarde wymuszenie bramki pochodzenia treści;
  wymaga wcześniejszego sprawdzenia, czy hooki działają w sesjach z worktree.
- **Codex.** Poza procesem; właściciel używa go według uznania.

## 5. Kontekst, modele i effort

- **Próg kompaktowania 300 tys. tokenów** zamiast domyślnych około 967 tys. Punkt wyjścia, do korekty.
- **Decyzje w plikach.** Ustalenia z rozmowy przepadają przy kompaktowaniu, więc trafiają do specyfikacji, planu albo
  opisu PR w chwili podjęcia. Żadnych plików wyłącznie dla agentów.
- **Obszerne wyjście w subagentach**, wniosek w głównej sesji.
- **Świeży kontekst** tylko w naturalnej przerwie dużej funkcji. Podział na PR-y wynika z logiki i bezpieczeństwa
  zmian, nie z kontekstu.

| Praca | Model | Effort |
|---|---|---|
| implementacja o jasnym zakresie | Opus | medium (ustawienia domyślne Claude Code; repo ich nie zmienia) |
| projekt złożonej zmiany, QA, wydajność, poprawka trudnego błędu | Opus | high, włączany przez skill |
| przegląd całej zmiany | model sesji | poziom środkowy `/code-review` |
| szukanie w kodzie, logi, pobieranie stron | Haiku albo Sonnet | medium |
| `verifier` | Sonnet; Opus przy projekcie, pieniądzach, spójności danych i współbieżności | high |
| wielogodzinny research albo audyt | Fable, gdy właściciel tak zacznie sesję | high |

Modelu sesji nie zmienia się w trakcie (unieważnia cache). Żadnego własnego routingu.

## 6. Jakość, bezpieczeństwo i skala

| Mechanizm | Co łapie | Wymusza |
|---|---|---|
| CI (`make check`, testy, E2E) i rulesety | regresje, lint, architekturę modułów, podatności zależności | platforma |
| testy pisane ze skillem `testing` | błędy logiki; testy, które niczego nie sprawdzają | CI wykonuje |
| `qa` na działającej aplikacji | ścieżki błędu, współbieżność, integracje | instrukcja |
| `/code-review` całej zmiany | błędy widoczne dopiero w całości, złamane zasady `CLAUDE.md` | instrukcja |
| zasada naprawy konkretnej ścieżki błędu | błędne odroczenia (10 z 29 ucieczek w ASH 1.0) | instrukcja, wyjątki widoczne w PR |
| `perf` | założenia skali i wydajności | instrukcja; brak weryfikacji blokuje gotowość |
| `verifier` | ślepe plamy autora przy zmianach ryzykownych | instrukcja |
| bramka `github_trust.py`, model zagrożeń, sekrety, merge-override | wstrzyknięcie poleceń, nieuprawniony merge | platforma i narzędzie |

**Wydajność.** Budżety gorących ścieżek są raz w `docs/vision.md`, z wyników PERF. Sesja wybiera najtańszą
weryfikację, która naprawdę potwierdza założenie: plan zapytania albo profil na danych w skali; eksperyment na samej
technologii przed implementacją, gdy zadanie wybiera model danych albo konstrukcję; pomiar całej ścieżki istniejącym
k6. Profil 1 mln nie zawsze wystarcza dla 10 mln. Opis PR ma jedną linię: czym sprawdzono i z jakim wynikiem, albo
„nie dotyczy”. Pomiary na jednym hoście idą po kolei; serwer tylko za zgodą właściciela.

**Bezpieczeństwo.** Bez zmian względem ASH 1.0: bramka, rulesety, zasady serwera, merge i wdrożenie po stronie
właściciela, uprawnienia GitHuba nietknięte. Naprawa CI nigdy nie osłabia testów ani zabezpieczeń.

**Ocena ASH 2.0.** Na realnych funkcjach i na żądanie właściciela, nie w każdym PR: jakość, czas do gotowości,
wartość tokenów, liczba wiadomości właściciela i poprawki po merge'u, z istniejącej telemetrii Claude Code, statystyk
aplikacji, GitHuba i transkryptów. Rekordy 15 epików ASH 1.0 są punktem odniesienia; porównanie jest przybliżone.

## 7. Przykładowe przebiegi

**Proste zadanie: błąd 500 przy duplikacie nazwy różniącym się wielkością liter.**

1. Sesja czyta zgłoszenie przez bramkę i kod. Bez dokumentu.
2. Pisze test odtwarzający błąd, widzi, że pada, naprawia, test przechodzi. Szuka tej samej wady w innych endpointach.
3. Testy celowane lokalnie, `/code-review` zmiany.
4. PR, `ci-wait.sh` w tle, po zielonym CI powiadomienie „gotowe do merge'a”.

Właściciel: merge. Subagenci: tylko przegląd.

**Standardowa funkcja: filtr zamówień po statusie płatności w panelu.**

1. Jeden krótki dokument: sprawdzalne wymagania i kolejność prac. Bez akceptacji; pytanie tylko przy decyzji
   produktowej.
2. API z testami przed kodem dla logiki, eksport OpenAPI i klient; ekran ze skillem `ui` na istniejących
   komponentach.
3. `perf`: zapytanie dotyka tabeli zamówień, więc plan zapytania na danych w skali i linia w PR.
4. `qa` na działającym stosie; `verifier` sprawdza ekran na zrzutach, klawiaturę i żądanie w toku.
5. `/code-review` całej zmiany, naprawa ścieżek błędu, w razie potrzeby `/simplify`.
6. PR, CI, powiadomienie.

Właściciel: ewentualna decyzja produktowa i merge.

**Złożona zmiana architektoniczna: nowy model indeksu wyszukiwania dla 10 mln produktów.**

1. `design` z effort `high`: wymagania, budżety z wizji, lista założeń. Decyzje dla właściciela zebrane w trybie
   planowania.
2. `perf`, szczebel drugi: eksperyment na samym Elasticsearchu z danymi w skali, przed implementacją. Wynik trafia do
   specyfikacji. Budżet niespełniony: wraca do właściciela z liczbą, nie jest odraczany.
3. `verifier` na Opus przegląda projekt bez uzasadnień autora.
4. Plan z kolejnością, zależnościami i stanem, bo praca rozkłada się na kilka PR-ów.
5. Każdy PR: testy, `qa` (przy danych przez `verifier`), `/code-review`, pomiar ścieżki. Po merge'u sesja proponuje
   kolejną część kartą zadania.
6. Reindeksacja i pomiar na serwerze tylko za zgodą nazywającą operację i host.

Właściciel: decyzje architektoniczne na początku, zgody na serwer, merge każdego PR.

## 8. ASH 1.0: zachować, zastąpić, usunąć

| Element | Los |
|---|---|
| CI, rulesety, `merge-override`, `scope.sh`, `ci-wait.sh` | zachować |
| `tools/agent-security`, `docs/adr/agent-security.md`, `tools/rulesets` | zachować |
| E2E, `make e2e-agent` z pomocnikami, k6 w `load/` | zachować |
| telemetria Claude Code (eksport OpenTelemetry z `~/.claude/settings.json`), lokalny stos `agent-observability` (kolektor, Prometheus, Loki, Grafana, dashboardy), `tools/telemetry` | zachować w całości; nie zależą od `tools/metrics` |
| wiedza w `CLAUDE.md` aplikacji, „Lista jakości”, zestaw nietypowych wartości wejścia | zachować |
| `docs/reports`, rekordy pomiarów 15 epików, wyniki i przypadki EVALS 2.0 | zachować jako historię i portfolio |
| 7 definicji agentów | zastąpić: `verifier` i skille |
| `/brainstorm`, `/planner` | zastąpić: `design` i tryb planowania |
| `/sweep`, `tester`, `ux-reviewer`, `qa-adversarial` | zastąpić: `qa` i `ui` |
| `code-reviewer` na każde zadanie | zastąpić: `/code-review` całej zmiany |
| `/retro` z blokadą i wspólnym PR | zastąpić: skill `retro` tylko do odczytu |
| „Przebieg epiku” w ADR | zastąpić: krótki ADR z decyzjami ASH 2.0 |
| pomiar przez `metrics.py` jako krok pracy | zastąpić: analiza na żądanie z telemetrii, statystyk aplikacji, GitHuba i transkryptów |
| obowiązkowa specyfikacja, plan i akceptacja planu | zastąpić: dokumenty proporcjonalne |
| dowód fazy RED | zastąpić: realne sprawdzenie bez dokumentowania |
| `retro.py` z testami i fixtures, skill `integration`, `tools/ash` | usunąć |
| kod `tools/metrics` i `tools/evals-pilot` | usunąć z `main` w PR sprzątającym, po sprawdzeniu zależności; tag, rekordy pomiarów, raporty i wartościowe przypadki ewaluacji zostają |
| specyfikacje usuniętych mechanizmów (`retro`, `agent-tester-ux`, `metrics`, `parallel-work`, plan ASH) | usunąć albo skrócić razem z mechanizmem |

## 9. Migracja

Zakres funkcjonalny ASH 2.0 jest zamrożony decyzją właściciela z 2026-11-29: do końca migracji bez nowych skilli,
ewaluacji, researchu i eksperymentów. Merge każdego PR wyłącznie na polecenie właściciela.

**PR wprowadzający** (piotrp321/shop#1000, przygotowany, niezmergowany): piętnaście skilli z sekcji 2 (bez `retro`),
podział plików `CLAUDE.md` API, sklepu i panelu, agent `verifier`, nowy „Sposób pracy” i „Compact Instructions”
w głównym `CLAUDE.md`, ADR, sekcja o skryptach agenta w `e2e/CLAUDE.md`, próg kompaktowania, przypadki ewaluacji
czternastu skilli i raporty z ich wyników. Niczego nie usuwa: definicje agentów, skille i narzędzia ASH 1.0 zostają
na dysku.

Kolejność (migracja nie czeka na koniec PERF-7; decyzja właściciela z 2026-11-29):

1. **Wstrzymanie PERF-7** (PR #973), jedynego epiku w toku według ASH 1.0, w bezpiecznym punkcie: zlecone zadania
   zmergowane do gałęzi epiku albo zostawione na gałęziach zadań z zapisanym stanem, gałąź wypchnięta, stan
   w „Statusie” planu (także stan stosu `perf-server` i jego danych), pomiar wstrzymany (`metrics.py pause`). Jego
   sesja nie merguje `main` i kończy pracę nad epikiem. Kolejnych epików według ASH 1.0 nie zaczynamy; pozostałe
   zadania PERF idą według ASH 2.0.
2. **Aktualizacja PR względem `main`.** Konflikty, zwłaszcza w plikach `CLAUDE.md` i `docs/vision.md`, rozwiązuje się
   tak, żeby każda zasada dodana przez PERF została: w pliku `CLAUDE.md`, jeśli ma obowiązywać zawsze, a nie w skillu.
3. **Końcowy przegląd zmian po aktualizacji** w świeżym kontekście (zasady dodane przez PERF obecne i nieosłabione,
   fakty w skillach zgodne z nowym `main`, brak powtórzeń, wskaźniki aktualne) i zielone CI.
4. **Tag `ash-v1-final`** na ostatnim commicie `main` sprzed migracji, utworzony i wypchnięty bezpośrednio przed
   merge'em.
5. **Merge PR wprowadzającego na polecenie właściciela**, potem aktualizacja głównego checkoutu
   (`git pull --ff-only`) i zdanie o czasie polskim w `~/.claude/CLAUDE.md`. Od aktualizacji checkoutu nowe skille,
   agent i próg kompaktowania widzi każda sesja desktopowa tego repozytorium, także już otwarte.
6. **Sprawdzenie po merge'u** w nowej sesji: skille widoczne i ładowane, agent `verifier` dostępny, próg
   kompaktowania aktywny, lokalna telemetria Claude Code i Grafana zbierają dane jak przed migracją.
7. **Wznowienie PERF-7 według ASH 2.0** w nowej sesji w jego worktree. Pierwszy krok to `git merge origin/main` do
   gałęzi epiku (konflikty w `apps/api/CLAUDE.md`, `docs/vision.md` i dwóch specyfikacjach; zasady dodane przez
   PERF-7 zostają w plikach `CLAUDE.md`, wiedza „jak” w skillach), dopiero potem dalsza praca, żeby sesja czytała
   wyłącznie instrukcje ASH 2.0. Specyfikacja, plan, wykonane zmiany, raporty i dane `perf-server` zostają;
   pozostałe zadania planu sesja realizuje według „Sposobu pracy”. Mieszanki obu wersji nie ma: po merge'u ADR
   i główny `CLAUDE.md` nie mają sekcji starego procesu, więc epiku nie da się kontynuować według ASH 1.0. O rekordzie
   pomiaru PERF-7 decyduje właściciel przy jego merge'u (`tools/metrics` zostaje do PR sprzątającego).
8. **Dwie rzeczywiste funkcje w ASH 2.0** (jedna prosta, jedna standardowa; ocena na żądanie, sekcja 6), a po nich
   i po zmergowaniu PERF-7 **PR sprzątający**: usunięcie agentów, skilli, skryptów i dokumentów ASH 1.0 z tabeli
   w sekcji 8, skill `retro` w miejsce `/retro`. Przed usunięciem `git grep` każdej usuwanej ścieżki w repo
   i w `agent-observability`. W tym samym PR pomocnik tokena pracownika `kc_login.py` przenosi się ze skilla
   `integration` do `e2e/support` (wskazuje go `apps/api/CLAUDE.md`), a `docs/adr/agent-security.md` opisuje ścieżki
   `verifier` i `qa` w miejsce `/sweep`, `/retro` i `/integration`. Historyczne raporty, wyniki ewaluacji, pomiary
   i wartościowe przypadki testowe zostają.
9. **Tag `ash-v2.0`** po zmergowaniu PR sprzątającego.

Osobno, poza migracją: budżety wydajności w wizji po zakończeniu programu PERF.

**Zależności monitoringu od `tools/metrics`** (sprawdzone 2026-11-29). Telemetria Claude Code, kolektor, Prometheus,
Loki, Grafana i `tools/telemetry` nie korzystają z `tools/metrics` i działają dalej bez zmian. Jedna zależność
istnieje: dashboard „ASH: epiki natywne” czyta rekordy epików z `~/.local/state/shop-metrics`, które zapisuje
`metrics.py`. Rekordy są poza repo i zostają, więc dashboard dalej pokazuje historię ASH 1.0; nowych wierszy nie
będzie, bo ASH 2.0 nie ma epików ani kroku pomiaru. Usunięcie `tools/metrics` z repo nie zmienia tego, co dashboard
pokazuje. Właściciel przyjął to 2026-11-29 pod warunkiem zachowania pozostałej automatycznej
telemetrii i dashboardów.

**Zgodność z Claude Code** (sprawdzona 2026-11-29 w dokumentacji, wersja zainstalowana 2.1.323): klucz
`autoCompactWindow` w projektowym `.claude/settings.json`; pola `model`, `effort`, `tools` w definicji agenta i
`Skill` na liście narzędzi jako warunek wczytania skilla przez subagenta; pole `effort` w nagłówku skilla (działa do
końca tury); model w zleceniu ma pierwszeństwo przed definicją. Niesprawdzone w działaniu do merge'a: nowe skille
i agent ładują się dopiero z głównego checkoutu.

**Wycofanie.** Revert PR 1 i aktualizacja głównego checkoutu przywracają ASH 1.0 w całości, razem z pustym
`.claude/settings.json`; po PR 2 dodatkowo revert PR 2 albo stan spod tagu `ash-v1-final`. Poza repo migracja
zmienia jedną rzecz: zdanie o czasie polskim w `~/.claude/CLAUDE.md` (kopia pliku sprzed zmiany obok niego;
wycofanie to jej przywrócenie). Eksport telemetrii w `~/.claude/settings.json`, stos `agent-observability` i rekordy
w `~/.local/state/shop-metrics` nie są zmieniane.

## 10. Wartość dodana względem zwykłego Claude Code

Zwykły Claude Code kończy, gdy testy przechodzą, i zna tylko kod.

| Obszar | Co daje ASH 2.0 |
|---|---|
| projektowanie funkcji i architektury | skill `design`, eksperyment przed implementacją, przegląd projektu w świeżym kontekście |
| jakość implementacji | zasady obszarów i pułapki ładowane przy pracy w katalogu, istniejące narzędzia najpierw |
| testowanie i przegląd | opinie o testach w skillu, ćwiczenie na działającej aplikacji, przegląd całości, naprawa ścieżek błędu bez odroczeń |
| wydajność i skala | budżety w wizji, środowiska i dane w skali, zakaz samodzielnego odroczenia |
| kontekst | wcześniejsze kompaktowanie, decyzje w plikach, obszerne wyjście w subagentach |
| modele i tokeny | Opus `medium` domyślnie, `high` przez skille, tańsze modele do pracy pomocniczej |
| autonomia | pytania tylko o decyzje, PR doprowadzony do gotowości, powiadomienia przy zdarzeniach |
| unikanie nadmiaru | zasada prostoty, `/simplify` gdy warto, żadnych własnych odpowiedników funkcji natywnych |

Żadna z tych przewag nie jest jeszcze zmierzona [H]. Ocena na realnych funkcjach: sekcja 6.

## 11. Dopasowanie do wymagań z ofert pracy

Liczby w nawiasach to oferty z 56 przeczytanych.

| Kompetencja | ASH 2.0 demonstruje | Udokumentowane przez ASH 1.0 | Luka |
|---|---|---|---|
| Harness engineering (3) | konfiguracja harnessu: instrukcje, skille, subagent, ustawienia | własny orkiestrator AO i przejście na natywne | hooki, serwery MCP |
| Context engineering (8) | skille na żądanie, próg kompaktowania, decyzje w plikach | hierarchia instrukcji, pamięć, ADR | brak |
| Orkiestracja agentów (13; równoległość 3) | subagenci z uzasadnieniem, równoległość w worktree | AO, równoległe epiki, role | frameworki agentowe (klasa ról produktowych) |
| Skille, hooki, MCP (MCP 25) | skille z ewaluacją | skille proceduralne | serwer MCP, hooki |
| Dobór modelu i effort (2) | jawna polityka | model w definicjach agentów | brak |
| Tokeny i koszty (11) | kontekst, modele, porównanie przed i po | pomiar epików, analizy kosztu CI i tokenów | brak |
| Ewaluacje (22) | ewaluacje skilli: skuteczność, wybór, koszt | EVALS 2.0, eksperyment oceny odroczeń | ewaluacje funkcji LLM w produkcie |
| Obserwowalność (17) | istniejąca telemetria agentów, Grafana, Sentry | budowa tej telemetrii | narzędzia typu Langfuse |
| Bramki jakości | CI, rulesety, przegląd, weryfikacja skali | to samo plus merge-override | brak |
| Spec-driven development (16) | specyfikacje proporcjonalne z danymi, kiedy się opłacają | specyfikacja i plan każdego epiku | brak |
| Human-in-the-loop (5 wprost) | decyzje, merge, wdrożenie, serwer | akceptacje i zgody | brak |
| Bezpieczeństwo, guardrails, prompt injection (31; guardrails 11) | bramka pochodzenia treści utrzymana także kosztem rezygnacji z Auto-fix | epik AGENT-SECURITY, model zagrożeń | brak; ponad wymagania ofert |
| Integracja z CI/CD (13) | sesja doprowadza PR do zielonego CI | CI, wdrożenie, zakres CI | agent uruchamiany wewnątrz CI |

Luki nie są zamykane na siłę w ASH. Serwer MCP, asystent zakupowy i funkcje LLM w produkcie to osobna decyzja
o rozwoju aplikacji. Historia ASH 1.0 (tag, raporty, pomiary, EVALS 2.0) i sam research z uproszczeniem są materiałem
portfolio: pokazują ocenę, czego nie warto budować, popartą danymi.
