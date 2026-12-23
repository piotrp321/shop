# Audyt bezpieczeństwa ASH 2026-12-23

## Nagłówek

- **Przedmiot:** konfiguracja Claude Code w repozytorium Shop (ASH), z naciskiem na dwie najnowsze zmiany:
  - OBSERVABILITY-AUTOFIX (#1540, `7b128aa28`): `tools/autofix/`, `.github/workflows/autofix.yml`, skill `autofix`
    z `session-start.sh`;
  - serwer MCP `ash-metrics` (#1615, `39e16b8ee`): `tools/ash-mcp/`, `.mcp.json`.
- **Bramki ASH w zakresie:**
  - bramka treści z GitHuba `tools/agent-security/github_trust.py`, z podkomendą `autofix`;
  - hooki i uprawnienia w `.claude/settings.json` oraz agenci `.claude/agents/`;
  - rulesety `tools/rulesets/`;
  - sekrety i środowiska workflowów `.github/`, w tym `.github/scripts/ci-wait.sh`.
- **Rewizja:** `origin/develop` = `a38d3dd67`.
- **Model zagrożeń:** `docs/adr/agent-security.md`. Napastnik nie ma prawa zapisu do repozytorium, ale ma:
  - jawne DSN-y Sentry;
  - publiczne repozytorium, z SHA wdrożenia;
  - publiczne API sklepu;
  - możliwość otwarcia PR-a z forka.
  Celem napastnika jest sterowanie agentem, najgroźniej sesją naprawczą w chmurze. Ta działa jako konto właściciela
  i ma bypass merge'a rulesetów.
- **Niezależność:** audyt nie opiera się na wcześniejszych przeglądach #1540 i #1615 (oba na `medium`).
- **Czego nie robiono:**
  - żadnych żądań do serwera demo, Sentry ani Grafany;
  - żadnych zmian w rulesetach, środowiskach ani sekretach na GitHubie;
  - treść z GitHuba czytana wyłącznie przez bramkę.

## Metoda

1. **Skill `security-review` na zmianach autofix i MCP.** Wynik przeszedł osobny filtr fałszywych alarmów
   w subagencie: zostały tylko znaleziska z pewnością co najmniej 8/10.
2. **Ręczny przegląd klas zagrożeń:**
   - wstrzyknięcie z Sentry i alertów do issue, rekordu i sesji;
   - obejście bramki: issue spoza kolektora, edycja po założeniu, autor bez prawa zapisu, blok maszynowy w komentarzu;
   - nadużycie wyzwalacza routine: powtórzenia, limity, wyścig przebiegów;
   - zakres tokenów i wyciek przez logi Actions;
   - działania sesji naprawczej poza PR-em;
   - kontener MCP: montowanie, sieć, parametry narzędzi, łańcuch dostaw;
   - ścieżki treści z GitHuba do agenta z pominięciem bramki.
3. **Weryfikacja hipotez:**
   - próby na atrapach w testach kolektora (atrapy Sentry, Loki i GitHuba, prawdziwe pliki checkoutu);
   - odczyt formatu logów API (Monolog JSON, korpus `infra/k8s/tests/log-corpus`) i ścieżki logów do Loki (Alloy);
   - inspekcja sieci Dockera kontenera MCP.
4. **Dowód skuteczności poprawek:** każdą poprawkę sprawdzono próbą mutacyjną. Nowe testy uruchomione na kodzie
   sprzed poprawki padają.

## Znaleziska potwierdzone (naprawione w tej zmianie)

### A1. Tekst napastnika w rekordzie autofix i w sesji naprawczej (High)

**Klasa:** wstrzyknięcie poleceń do agenta przez telemetrię.

**Przyczyna:**
- Rekord przepuszczał nazwę funkcji ramki i typ wyjątku po samym wzorcu znaków. Wzorzec dopuszcza identyfikatory
  rozdzielone kropkami, dwukropkami albo `\`, więc przepuszcza zdanie zapisane identyfikatorami (z podkreśleniem
  zamiast spacji).
- Zdarzenie z jawnego DSN API z takim tekstem, z prawdziwym SHA wdrożenia i z `correlation_id` widocznym w logach
  przechodziło kwalifikację.
- Potwierdzenie w Loki szukało identyfikatora jako podciągu w dowolnej linii przestrzeni `shop`. Identyfikator, który
  napastnik zna albo sam wybierze, trafia do takiej linii na kilka sposobów:
  - klient dostaje go w nagłówku `X-Correlation-ID` własnej odpowiedzi;
  - linie żądań zapisują URI wybrany przez klienta;
  - access log zapisuje nagłówki wybrane przez klienta.
- Efekt: sesja w chmurze dostawała do kilku KB tekstu napastnika jako ramki i typ wyjątku.

**Poprawka** (`tools/autofix/record.py`, `tools/autofix/collector.py`):
- Ścieżka ramki musi być istniejącym plikiem kodu w katalogach kodu projektu (`src`, w sklepie też `app`), który nie
  jest testem. Dokumenty, pliki lock i testy odpadają.
- Nazwa funkcji zostaje tylko wtedy, gdy każdy jej identyfikator jest nazwą zadeklarowaną w pliku ramki (przestrzeń
  nazw, klasa, funkcja, metoda, stała, zmienna). Reszta słów pliku, czyli komentarze, napisy, teksty interfejsu
  i wywołania, może być prozą, więc się nie liczy. Wyjątki to `closure` i `anonymous`, które dodaje środowisko
  uruchomieniowe. Wcześniejszy wariant, który usuwał komentarze i napisy wyrażeniem regularnym, odrzucił przegląd
  poprawek: literał wyrażenia regularnego albo napis wieloliniowy odwracał wtedy kod i napisy.
- Typ wyjątku zostaje w trzech przypadkach:
  - Loki potwierdza tę klasę w żądaniu zdarzenia;
  - jest typem wbudowanym PHP albo JavaScriptu;
  - każdy jego identyfikator jest zadeklarowany w pliku którejś ramki.
- Potwierdzenie w Loki wiąże pole JSON `"correlation_id":"<id>"` i, gdy zdarzenie ma wyjątek, pole
  `"class":"<typ>"` jednej linii. W linii JSON sekwencja `"klucz":"` występuje tylko jako struktura, bo cudzysłów
  w wartości jest poprzedzony `\`.
- Wynik Loki jest używany ponownie tylko dla tego samego identyfikatora i typu.
- Bramka `github_trust.py autofix` waliduje rekord tą samą funkcją, więc reguły obowiązują też przy odczycie.

**Testy** (`tools/autofix/test_collector.py`):
- instrukcja zapisana identyfikatorami w funkcji i typie nie trafia do rekordu, tytułu ani treści;
- identyfikator obecny tylko w URI albo w linii innego wyjątku nie potwierdza zdarzenia;
- klasa zapisana w wartości, a nie jako klasa, nie potwierdza;
- typ potwierdzony w Loki trafia do rekordu, niepotwierdzony nie trafia;
- zmiana typu pod tym samym identyfikatorem wymusza ponowne zapytanie;
- plik, który nie jest kodem aplikacji (dokument, plik lock, test), nie jest ramką;
- słowa z komentarzy, napisów (także za literałem wyrażenia regularnego i w napisie wieloliniowym), tekstu JSX,
  szablonu Vue i wywołań nie dają oparcia nazwie.

### A2. Tekst napastnika w tytule publicznego issue (Low)

**Klasa:** ta sama co A1, inna droga. Typ wyjątku z dowolnego jawnego DSN (api, store, admin) trafiał do tytułu
i treści issue zakładanego przez bota, także dla błędów, które nie kwalifikują się do sesji automatycznej. Sesję
ręczną (`workflow_dispatch`) dla takiego issue uruchamia właściciel, więc tekst docierał do agenta i jego wywołaniem.

**Poprawka i testy:** wspólne z A1. Typ bez oparcia jest pomijany, a tytuł pokazuje wtedy „błąd <projekt>”.

### A3. PR z forka myli `ci-wait.sh` (Low)

**Klasa:** zaufanie do danych PR-a z forka.

**Przyczyna:** PR z forka może mieć tę samą głowę co nasz, bo SHA jest publiczny po pushu, a do tego dowolną bazę
i nazwę gałęzi. `ci-wait.sh` rozpoznawał PR i przebieg po samej głowie:
- PR z forka zatrzymywał czekanie fałszywym konfliktem (kod 5) i podsuwał agentowi nazwę gałęzi wybraną przez
  napastnika;
- nowszy przebieg PR-a z forka (czekający na zatwierdzenie albo czerwony na innej bazie) był brany za przebieg
  naszego commita. Ta część istniała przed audytowanymi zmianami; znalazł ją niezależny przegląd.

**Poprawka** (`.github/scripts/ci-wait.sh`):
- PR liczy się tylko z `isCrossRepository == false`;
- przebieg liczy się tylko z głową w tym repozytorium (`head_repository`). `gh run list` tego pola nie podaje, więc
  przebiegi pochodzą z REST API, z największej strony (100).

**Testy:** przypadki `jq-fork-pr` i `jq-fork-run` w `.github/scripts/test_ci_wait.sh`.

## Odrzucone hipotezy

| Hipoteza | Dlaczego odrzucona |
|---|---|
| Wstrzyknięcie LogQL przez `correlation_id` albo typ | identyfikator przechodzi wzorzec UUID; typ ma wzorzec bez backticka, a zapytanie używa surowego łańcucha |
| Wstrzyknięcie PromQL w MCP | nazwa epiku ma wzorzec bez `"` i `\` i musi istnieć w plikach sesji |
| Path traversal w MCP | narzędzia nie mają parametrów ścieżki; katalog sesji jest zamontowany tylko do odczytu |
| Łańcuch dostaw obrazu MCP | obraz bazowy przypięty digestem, zależności `pip --require-hashes --no-deps` |
| Automatyczne uruchomienie serwera MCP z `.mcp.json` | serwer projektowy wymaga zgody użytkownika; brak `enableAllProjectMcpServers` |
| Podrobienie issue kolektora | tylko `autofix.yml` ma `issues: write`; brak `pull_request_target` i `issue_comment`; PR z forka dostaje token tylko do odczytu; bramka wymaga autora `github-actions[bot]` typu `Bot` i etykiety |
| Edycja treści issue po założeniu | treść może zmienić tylko autor albo konto z prawem zapisu |
| Blok maszynowy w komentarzu | ani bramka, ani kolektor nie czytają komentarzy |
| Ucieczka z komentarza HTML bloku maszynowego | `<`, `>` i `&` są zapisane jako `\uXXXX` |
| Wyciek tokenów w logach Actions | tokeny tylko w nagłówkach; adres wyzwalacza walidowany do `api.anthropic.com`; zapytania w logach obcięte |
| Wejście `workflow_dispatch` | wzorzec i liczba; uruchomić może tylko konto z prawem zapisu |
| Treść w wyzwalaczu routine | wyzwalacz niesie tylko dwie liczby; sesja kończy się bez zmian przy próbie innej niż bieżąca |
| Etykiety alertów Grafany | lista dozwolonych etykiet i wzorzec wartości; reguły należą do repozytorium |
| Hook `session_end.py` jako droga treści | czyta tylko pola strukturalne PR, bez tytułu i treści |
| Zatruwanie obrazów GHCR z PR | ograniczone wcześniej (N2 z audytu 2026-12-02) |
| Sekrety środowisk dla gałęzi roboczych | środowiska `production`, `sentry` i `autofix` mają politykę „tylko `main`” |

## Ryzyka rezydualne

- **Tożsamość sesji naprawczej.** Sesja w chmurze działa jako konto właściciela z bypassem merge'a rulesetów
  `develop-merge` i `main-merge`. Przed merge'em chroni ją zasada w `CLAUDE.md` i skillu, nie GitHub. Zmiana wymaga
  rulesetu albo osobnego konta, czyli decyzji właściciela.
- **Nazwy zadeklarowane w kodzie.** Nazwa w rekordzie składa się tylko z nazw zadeklarowanych w jednym pliku aplikacji
  (klasy, metody, funkcje, stałe, zmienne), rozdzielonych znakami interpunkcji, do 200 znaków. Zdania tak się nie
  zapisze, ale krótki ciąg istniejących nazw (np. metod `to`, `with`, `all`) tak. Pojedyncze słowa prozy mogą wejść,
  gdy w komentarzu albo napisie w środku linii stoją po słowie kluczowym deklaracji.
- **Wiele PR-ów z forków.** Ponad 100 przebiegów PR-ów z forków z tą samą głową wypycha nasz przebieg ze strony
  odpowiedzi i `ci-wait.sh` kończy brakiem przebiegu (kod 3). To tylko utrudnienie czekania, bez fałszywego wyniku.
- **Zdarzenie bez wyjątku.** Zdarzenie z prawdziwym identyfikatorem żądania kwalifikuje się po samym polu
  `correlation_id`. Nie niesie tekstu napastnika, a koszt ograniczają limity: 3 wywołania na dobę, 3 naprawy naraz.
- **Spam issue.** Zdarzenia z jawnych DSN-ów nadal zakładają issue, bez tekstu napastnika w nazwach.
- **Ponowne wywołanie.** Ponowne wywołanie dla próby, która nie wystartowała, nie sprawdza kwalifikacji drugi raz.
  Skutek ogranicza się do kosztu w ramach limitów.
- **Sieć kontenera MCP.** Sieć `agent-observability_default` nie jest wewnętrzna: kontener widzi usługi stosu
  telemetrii (także Grafanę) i ma wyjście do internetu. Granicą są kod serwera i zależności przypięte hashami.

## Liczby

- 3 znaleziska potwierdzone (1 High, 2 Low), wszystkie naprawione u przyczyny z testami.
- 16 hipotez odrzuconych z uzasadnieniem.
- 7 ryzyk rezydualnych.
