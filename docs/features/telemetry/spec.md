# TELEMETRY: telemetria Claude Code w lokalnym stosie na Macu

Krok 18 planu Agentic Software House (pod tagiem `ash-v1-final`), część 2, komponent „Metryki
i evale” ADR `docs/adr/agentic-software-house.md`. Część 1 (pomiar epiku, alarmy, decyzje optymalizacyjne) to
METRICS (#496). Epik podłącza do lokalnego stosu telemetrii na Macu sesje Claude Code. Stos
(Docker Compose: kolektor OpenTelemetry, Prometheus, Loki, Grafana z dashboardem „Claude Code: surowa telemetria”) jest
w prywatnym repo `piotrp321/agent-observability` i nie należy do tego epiku. Stroną startową Grafany jest dashboard
epików natywnych z rekordów METRICS (`docs/features/ash-dashboard/spec.md`).

Issues: #577
Zakres: `tools/telemetry`, `docs/adr/agentic-software-house.md`

## Cel i kryteria sukcesu

- Sesje użytkownika trafiają do stosu po wklejeniu bloku z `telemetry.py snippet` do `~/.claude/settings.json`:
  metryki (koszt, tokeny według typu, czas aktywny, sesje) i zdarzenia (`api_request`, `tool_result`,
  `tool_decision`, `api_error` i pozostałe); sesje CLI z `shop.source=interactive`, sesje aplikacji desktop bez tego
  atrybutu (R8).
- Eksport jest staraniem (best effort), a nie gwarancją. Eksperymenty E1–E2 potwierdzają zachowanie Claude Code
  2.1.311 w zwykłych warunkach: krótki proces eksportuje przed końcem, a wyłączony stos nie wydłuża przebiegu. Dane
  mogą jednak przepaść, gdy:
  - proces zostanie zabity;
  - stos jest przeciążony albo restartuje;
  - Claude Code zmieni zachowanie w kolejnej wersji.

  Opóźnienie przy stosie, który przyjmuje połączenie, ale nie odpowiada, nie zostało zmierzone.
- Do stosu nie trafia treść: promptów, odpowiedzi, poleceń, argumentów i wyników narzędzi ani surowe ciała żądań API.
  Zostają długości, nazwy narzędzi, wynik (`success`, `error_type`) i liczby.
- Brak danych telemetrii niczego nie zatrzymuje: dane z tego okresu przepadają.
- Dane w stosie nie są gwarantowane co do integralności (model zagrożeń). Liczby z dashboardu to obraz pomocniczy,
  a nie dowód. Źródłem prawdy o przebiegach epików zostaje METRICS (dla epiku natywnego plik przebiegu i transkrypty
  sesji).
- Eksport idzie wyłącznie na adres pętli zwrotnej Maca. Dane zostają na Macu, także `user.email`, który Claude Code
  dołącza do każdego punktu i którego nie da się wyłączyć.

## Ustalenia researchu i eksperymentów

Research (raport „Telemetria agentów kodujących”, 2026-11-17) i eksperymenty przy przygotowaniu, na Claude Code
2.1.311, `claude -p`, model Haiku, z blokiem `env` w `--settings`:

- Zdarzenia (logi OTLP, eksport co 5 s) są dokładniejszym źródłem kosztu na zadanie niż metryki (eksport co 60 s).
  `api_request` ma `cost_usd`, tokeny, `duration_ms` i `query_source`. Koszt to szacunek CLI według cen API, nie
  faktura: przy subskrypcji jest to tylko wartość równoważna. Taką samą definicję ma `value` w METRICS.
- Konwencje `gen_ai.*` OpenTelemetry mają status Development. Claude Code używa własnego schematu `claude_code.*`,
  więc epik ich nie wprowadza.
- Praktycy (Willison, Huntley, Pocock, Yegge, Emanuel, zespół Claude Code) publicznie mierzą niewiele: szacowany koszt
  z lokalnych logów (ccusage) i pojedyncze szacunki kosztu na godzinę. Gotowy wzorzec do skopiowania nie istnieje,
  a wskaźnik „koszt na zmergowany PR” promują głównie dostawcy narzędzi.
- Eksperyment E1: proces `claude -p` trwający 5 s eksportuje metryki i zdarzenia przed końcem. Działa to przy
  interwałach domyślnych i skróconych, w trzech przebiegach na trzech.
  - Atrybuty z `OTEL_RESOURCE_ATTRIBUTES` są etykietami `shop_*` w Prometheusie i Lokim.
  - `prompt`, `prompt_text` i `response` mają wartość `<REDACTED>`, a `tool_result` nie ma treści polecenia.
  - W danych są `user_email` i `session_id`.
- Eksperyment E2: punkt OTLP pod zamkniętym portem (stos wyłączony) nie wydłuża przebiegu (5,0 s wobec 4,9 s) i nie
  pisze niczego na stderr.
- Eksperymenty przy METRICS (2.1.311): `.claude/settings.json` projektu z `OTEL_EXPORTER_OTLP_ENDPOINT`,
  `OTEL_LOG_USER_PROMPTS=1` i `OTEL_LOG_TOOL_DETAILS=1` nie zmienia eksportu. Zgodnie z dokumentacją Claude Code od
  wersji 2.1.282 zmienne `OTEL_*` w ustawieniach projektu nie mogą włączać telemetrii, przekierowywać endpointów ani
  włączać eksportu treści; projekt może natomiast wyłączyć niektóre eksportery.

## Decyzje użytkownika

- 2026-11-15: telemetria obejmuje także sesje interaktywne. Dashboard jest w repo (w `agent-observability`).
- 2026-11-15: telemetria trafia do lokalnego stosu na Macu zamiast do Grafana Cloud, bo darmowy plan usuwa dane po
  14 dniach. Stos jest w osobnym prywatnym repo `piotrp321/agent-observability` (stos zmergowany, retencja 400 dni,
  OTLP `127.0.0.1:4318`, Grafana `127.0.0.1:3030`).
- 2026-11-15: dane zostają na Macu, także `user.email`. Epik go nie usuwa.
- 2026-11-17 (przy przygotowaniu):
  - Q1: rekordy epików z METRICS nie trafiają do stosu w tym epiku. Osobne zgłoszenie powstaje po merge'u METRICS
    do `main`.
  - Q5: `telemetry.py check` zależy od adresu Grafany i uid źródła `prometheus` (R4).
  - Q6: propozycje researchu odrzucone (sekcja „Poza zakresem”).
- 2026-11-17 (przy realizacji): `telemetry.py` nie sprawdza, czy Claude Code ignoruje `OTEL_*` z ustawień projektu.
  Od wersji 2.1.282 ustawienia projektu nie mogą włączać telemetrii, przekierowywać endpointów ani włączać eksportu
  treści, a test przez ustawienia projektu nie sprawdziłby rzeczywistej luki (R4).

## Poza zakresem

- Pomiar epiku, alarmy i decyzje optymalizacyjne: METRICS (#496).
- Zmiany stosu `agent-observability` (kolektor, dashboard, retencja, hasło Grafany) należą do tamtego repo.
- Monitoring klastra demo (Grafana Cloud), dostęp do dashboardu spoza Maca, monitoring produkcji i dyżur agenta
  (krok 11).
- Ślady (traces, w Claude Code beta) i `TRACEPARENT`.
- Alerty Grafany, także `absent()` na brak danych.
- Inne agenty (Codex, Gemini CLI).
- Propozycje z researchu, których epik nie przyjmuje:
  - `TRACEPARENT` i ślady;
  - usuwanie `user.email` w kolektorze: decyzja 2026-11-15, zresztą to zmiana w `agent-observability`.

## Wymagane przed startem

- Działający stos `agent-observability` na Macu (`make up` w tamtym repo), z punktem OTLP `http://127.0.0.1:4318`
  i Grafaną `http://127.0.0.1:3030` ze źródłem danych `prometheus` dostępnym dla anonimowego Viewera. Po co:
  `telemetry.py check`. Testy go nie potrzebują: używają atrap. Źródło: istnieje: `piotrp321/agent-observability`
  (merge 2026-11-16), sprawdzone przy przygotowaniu.

## Model zagrożeń

Aktywa: treść pracy sesji (prompty, odpowiedzi, polecenia, pliki) i dane konta (`user.email`) wobec każdego odbiorcy
spoza Maca.

Drogi ataku w zakresie:

1. Ustawienia projektu (`.claude/settings.json`, `.claude/settings.local.json`) przekierowują eksport albo włączają
   treść. Zamyka to Claude Code, który od wersji 2.1.282 nie pozwala ustawieniom projektu włączać telemetrii,
   przekierowywać endpointów ani włączać eksportu treści (dokumentacja produktu; eksperyment METRICS). Osobnego
   sprawdzenia tego nie ma (R4). Projekt może wyłączyć niektóre eksportery, więc telemetria sesji nie ma gwarancji
   kompletności.
2. Adres eksportu spoza Maca. Zamyka to `telemetry.py snippet`, który przyjmuje tylko `http://127.0.0.1:<port>`
   (R4). Sprawdzenie: `test_telemetry.py`, w tym próby obejścia (`localhost.evil`, `127.0.0.1.nip.io`,
   `http://127.0.0.1@host`, `https://`, `[::1]`, port spoza 1–65535).

Poza zakresem (świadomie otwarte, założenia):

- Integralność danych: każdy proces na Macu może wysłać punkty OTLP na `127.0.0.1:4318` albo przez Dockera usunąć
  wolumeny `agent-observability_*`, a Grafana ma domyślne hasło admina (piotrp321/agent-observability#3).
- `user.email` i identyfikatory konta w danych: decyzja użytkownika 2026-11-15 (dane zostają na Macu).

## Rozwiązanie

### R4. `tools/telemetry/telemetry.py`

Python 3.9+, wyłącznie biblioteka standardowa. Kody wyjścia: 0 sukces, 1 niepowodzenie sprawdzenia, 2 błąd użycia.

- `snippet [--endpoint URL]` wypisuje blok JSON z kluczem `env` do wklejenia do `~/.claude/settings.json` sesji
  interaktywnych: `CLAUDE_CODE_ENABLE_TELEMETRY=1`, `OTEL_METRICS_EXPORTER=otlp`, `OTEL_LOGS_EXPORTER=otlp`,
  `OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf`, `OTEL_EXPORTER_OTLP_ENDPOINT=<adres>`, jawne `0` dla
  `OTEL_LOG_USER_PROMPTS`, `OTEL_LOG_ASSISTANT_RESPONSES`, `OTEL_LOG_TOOL_DETAILS`, `OTEL_LOG_TOOL_CONTENT`
  i `OTEL_LOG_RAW_API_BODIES` oraz `OTEL_RESOURCE_ATTRIBUTES=shop.source=interactive`, bez interwałów eksportu.
  Adres to dokładnie `http://127.0.0.1:<port>` z portem 1–65535 bez zer wiodących, ścieżki, użytkownika, zapytania
  i fragmentu (sprawdzany wyrażeniem w całości, nie parserem adresów; domyślnie `DEFAULT_ENDPOINT`,
  `http://127.0.0.1:4318`). Niczego nie zapisuje.
- `check [--endpoint URL] [--grafana URL] [--timeout S]`:
  - wysyła przez OTLP/HTTP (JSON) gauge `shop_telemetry_check` z unikalną wartością przebiegu (liczba losowa). Etykiety
    zasobu Prometheus promuje tylko z listy stosu, więc rozróżnia wartość, nie etykieta;
  - co 2 s odpytuje Prometheus przez proxy źródła danych Grafany (`/api/datasources/proxy/uid/prometheus/api/v1/query`,
    anonimowy Viewer), aż do `--timeout` (domyślnie 60 s);
  - kod 0, gdy wartość jest widoczna. Niedostępny punkt OTLP, niedostępna Grafana, brak źródła `prometheus` albo
    brak punktu po czasie: kod 1 i jedna linia z przyczyną (który adres i co nie odpowiada).
  - Domyślne adresy to `http://127.0.0.1:4318` i `http://127.0.0.1:3030`. Sklep zależy od adresów stosu i uid źródła
    `prometheus` (zapisane w `tools/telemetry/README.md`), nie od jego plików.
- Nie ma sprawdzenia, że Claude Code ignoruje `OTEL_*` z ustawień projektu; `--project-override` i `--claude-bin`
  są nieznanymi opcjami (kod 2). Powody:
  - od wersji 2.1.282 (dokumentacja Claude Code) zmienne `OTEL_*` w ustawieniach projektu nie mogą włączać telemetrii,
    przekierowywać endpointów ani włączać eksportu treści, więc tej drogi nie trzeba sprawdzać po każdej zmianie wersji;
  - endpointy per sygnał (`OTEL_EXPORTER_OTLP_METRICS_ENDPOINT`, `OTEL_EXPORTER_OTLP_LOGS_ENDPOINT`) mają w standardzie
    OTel pierwszeństwo przed `OTEL_EXPORTER_OTLP_ENDPOINT`, ale Claude Code ignoruje je w ustawieniach projektu tak
    samo, więc ich test przez te ustawienia też nie sprawdziłby rzeczywistej luki.
- Konfigurację z `snippet` może nadpisać środowisko uruchomieniowe (zmienne `OTEL_*`
  i `CLAUDE_CODE_ENABLE_TELEMETRY` powłoki) albo ustawienia zarządzane (managed settings), a projekt może wyłączyć
  niektóre eksportery, więc telemetria sesji nie ma gwarancji kompletności. Opisuje to `tools/telemetry/README.md`
  („Ograniczenia sesji interaktywnych”).
- Testy `test_telemetry.py` działają bez modelu i bez stosu, z atrapami punktu OTLP i Grafany (lokalne serwery HTTP).
  Pokrywają ścieżki sukcesu i błędu każdego polecenia: zamknięty port, Grafana bez źródła `prometheus`, limit czasu,
  niepoprawny adres (komunikat podaje nazwę podanej opcji) oraz nieznane opcje `--project-override` i `--claude-bin`
  (kod 2).

### R6. Dokumentacja (w zadaniach implementacji)

- `docs/adr/agentic-software-house.md`: komponent „Metryki i evale” wskazuje telemetrię w lokalnym stosie.
- `tools/telemetry/README.md`: polecenia, adresy i uid źródła danych, ograniczenia sesji interaktywnych, związek
  z `agent-observability`.

### R8. Sesja natywna: epik, zadanie, model i subagent

Epik prowadzony natywnie (ASH 1.0, tag `ash-v1-final`) eksportuje przez blok z `telemetry.py snippet`
w `~/.claude/settings.json` (krok użytkownika, sprawdzany `telemetry.py check`). Eksportuje sesja uruchomiona po
wklejeniu bloku; sesja otwarta wcześniej nie ma punktów w stosie. Punkty nie mają `shop.epic` ani `shop.task`:
ustawienie użytkownika objęłoby wszystkie równoległe sesje, a subagenci działają w procesie sesji prowadzącej, więc
nie mają własnych atrybutów zasobu. Sesja CLI (`claude`) ma `service_name="claude-code"` i `shop_source="interactive"`.
Sesja aplikacji desktop (karta Code) ma `service_name="claude-code-desktop"` (`job` tak samo) i nie ma `shop_source`:
atrybutów z `OTEL_RESOURCE_ATTRIBUTES` ustawień jej zasób nie dostaje, więc filtr po `service_name="claude-code"` albo
`shop_source` jej nie obejmuje, a epik rozpoznaje się wyłącznie po `session_id`. Powiązanie daje rekord METRICS epiku
(`tools/metrics` pod tagiem `ash-v1-final`):

- **Epik:** `session_id` sesji z pliku przebiegu `~/.local/state/shop-metrics/runs/<epik>.json` (`sessions[].id`, sesja
  prowadząca i sesje wznowione), wymienione też w rekordzie jako `sessions`; przedział czasu to `started_at` do
  `merged_at` rekordu. Metryki i zdarzenia epiku to punkty z tymi `session_id` w tym przedziale.
- **Zadanie i subagent:** wpis `attempts` rekordu natywnego ma `agent_id` (z nazwy pliku `agent-<id>.jsonl`), `task`,
  `role`, `model` i `effort`. Zdarzenia subagenta w Lokim mają `agent_id` równy temu identyfikatorowi; po nim łączy
  się je z zadaniem i rolą z rekordu. `agent_type` zdarzeń nie jest rolą z `meta.json` (zwykle pusty albo `custom`),
  więc rolę daje tylko rekord. Zdarzenia sesji z pliku przebiegu bez `agent_id` to sesja prowadząca (rola
  `orchestrator`, bez zadania).
- **Model:** `model` jest etykietą metryk i polem zdarzeń, bez łączenia z rekordem; rekord ma model każdego przebiegu
  subagenta w `attempts` i przekrój `value.by_model`.
- **Subagent w metrykach:** `agent_id` nie jest etykietą metryk w Prometheusie (tokeny i koszt są tam na sesję
  i model); podział na subagenta i zadanie dają tylko zdarzenia w Lokim i rekord METRICS.

Powiązanie jest sprawdzone na stosie (2026-11-19, sesja aplikacji desktop z dwoma subagentami): `session_id` z pliku
przebiegu jest etykietą metryk w Prometheusie, a `agent_id` zdarzeń w Lokim jest równy `attempts[].agent_id` rekordu.

Z tego powiązania korzysta dashboard „ASH: epiki natywne” (`docs/features/ash-dashboard/spec.md`): miary epiku bierze
z rekordu METRICS, a surową telemetrię sesji epiku (złączenie po `session_id`) pokazuje tylko jako diagnostykę pracy
w toku, bez sum i kosztu.

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| Stos wyłączony albo port zamknięty | w E2 sesja działała bez zmian, dane przepadają; `telemetry.py check` kod 1 |

## Kryteria akceptacji

Kryterium 1 sprawdzają testy bez modelu i bez stosu.

1. `telemetry.py snippet` i `check` działają według R4. Testy obejmują ścieżki błędu.
2. Testy skryptów (`.github/scripts/script-tests.sh`) przechodzą w CI. Dokumentacja z R6 jest zaktualizowana
   w zadaniach, które zmieniają opisane zachowanie.

## Ryzyka

- Integralność danych: każdy proces na Macu może dopisać albo usunąć dane stosu (model zagrożeń,
  piotrp321/agent-observability#3). Wnioski o kosztach i przebiegach opieramy na METRICS, a dashboard służy do
  przeglądu.
- Zachowanie eksportu potwierdzono eksperymentami na jednej wersji i w zwykłych warunkach. Kolejna wersja Claude Code
  albo inne warunki (zabity proces, przeciążony stos, punkt, który przyjmuje połączenie i nie odpowiada) mogą dać
  utratę danych albo opóźnienie końca procesu.
- Liczba serii w Prometheusie rośnie z `session_id` (domyślnie włączone w Claude Code). Przy jednym użytkowniku to
  dziesiątki tysięcy serii rocznie, co mieści się w możliwościach lokalnego Prometheusa. Wyłączenie `session_id` na
  metrykach łączyłoby strumienie równoległych procesów w procesorze `delta_to_cumulative` stosu, więc epik go nie
  wyłącza.
