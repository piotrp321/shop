# TELEMETRY: telemetria Claude Code w lokalnym stosie na Macu

Komponent „Metryki i evale” z `docs/adr/agentic-software-house.md`. Pomiar epików z rekordów METRICS (`tools/metrics`)
to osobny komponent. Telemetria podłącza do lokalnego stosu na Macu sesje interaktywne Claude Code: sesje CLI
i aplikację desktop. Stos (Docker Compose: kolektor OpenTelemetry, Prometheus, Loki, Grafana z dashboardem „Claude
Code: surowa telemetria”) jest w prywatnym repo `piotrp321/agent-observability` i nie należy do tego repo. Stroną
startową Grafany jest dashboard epików natywnych z rekordów METRICS (`docs/features/ash-dashboard/spec.md`).

Zakres: `tools/telemetry` (`telemetry.py`, `README.md`, `test_telemetry.py`), ten dokument.

## Cel i zasady

- Sesja interaktywna trafia do stosu po wklejeniu bloku z `telemetry.py snippet` do `~/.claude/settings.json`: sesje
  CLI z `shop.source=interactive`, sesje aplikacji desktop bez tego atrybutu (sekcja „Powiązanie z epikami
  natywnymi”).
- Do stosu nie trafia treść: promptów, odpowiedzi, poleceń, argumentów i wyników narzędzi ani surowe ciała żądań API.
  Zostają długości, nazwy narzędzi, wynik (`success`, `error_type`) i liczby.
- Eksport jest staraniem (best effort), a nie gwarancją. Krótki proces eksportuje przed końcem, a punkt pod zamkniętym
  portem nie wydłuża przebiegu (eksperymenty E1 i E2 poniżej). Dane przepadają, gdy stos nie działa. Nowa wersja
  Claude Code może zmienić zachowanie eksportu; epik tego nie sprawdza automatycznie.
- Kompletność telemetrii sesji interaktywnej nie jest gwarantowana. Zmienne `OTEL_*` i `CLAUDE_CODE_ENABLE_TELEMETRY`
  z powłoki, ustawienia zarządzane albo ustawienia projektu mogą wyłączyć albo zmienić eksport
  (`tools/telemetry/README.md`, „Ograniczenia sesji interaktywnych”).
- Eksport idzie wyłącznie na adres pętli zwrotnej Maca. Dane zostają na Macu, także `user.email`, który Claude Code
  dołącza do każdego punktu i którego nie da się wyłączyć.
- Dane w stosie nie są gwarantowane co do integralności. Liczby z dashboardu są obrazem pomocniczym, a nie dowodem.
  Źródłem prawdy o przebiegach epików są rekordy METRICS (baza i wyniki pomiaru, a dla epiku natywnego plik przebiegu
  i transkrypty sesji).

## Zachowanie Claude Code

Stan potwierdzony eksperymentami na Claude Code 2.1.311 (`claude -p`, model Haiku):

- Zdarzenia (logi OTLP, eksport co 5 s) są dokładniejszym źródłem kosztu na zadanie niż metryki (eksport co 60 s).
  `api_request` ma `cost_usd`, tokeny, `duration_ms` i `query_source`. Koszt to szacunek według cen API, nie faktura.
- E1: proces `claude -p` trwający 5 s eksportuje metryki i zdarzenia przed końcem, przy interwałach domyślnych
  i skróconych. Atrybuty z `OTEL_RESOURCE_ATTRIBUTES` są etykietami `shop_*` w Prometheusie i Lokim. `prompt`,
  `prompt_text` i `response` mają wartość `<REDACTED>`, a `tool_result` nie ma treści polecenia. W danych są
  `user_email` i `session_id`.
- E2: punkt OTLP pod zamkniętym portem (stos wyłączony) nie wydłuża przebiegu (5,0 s wobec 4,9 s) i nie pisze niczego
  na stderr.
- Od wersji 2.1.282 zmienne `OTEL_*` w ustawieniach projektu nie mogą włączać telemetrii, przekierowywać endpointów
  ani włączać eksportu treści (dokumentacja Claude Code). Projekt może natomiast wyłączyć niektóre eksportery.
- Konwencje `gen_ai.*` OpenTelemetry mają status Development. Claude Code używa własnego schematu `claude_code.*`.
- Wynik zadania (merge, CI, rundy review) nie występuje w telemetrii. Łączy się go po `shop.task` i czasie z rekordami
  METRICS.

## Decyzje

- Telemetria obejmuje sesje interaktywne. Dashboard jest w repo `agent-observability`.
- Telemetria trafia do lokalnego stosu na Macu, nie do Grafana Cloud (darmowy plan usuwa dane po 14 dniach). Stos
  przechowuje dane przez 400 dni; OTLP na `127.0.0.1:4318`, Grafana na `127.0.0.1:3030`.
- Dane zostają na Macu, także `user.email`. Epik go nie usuwa; usuwanie w kolektorze jest poza zakresem.
- Rekordy METRICS nie trafiają do stosu w tym epiku.
- `telemetry.py check` zależy od adresu Grafany i uid źródła `prometheus`.
- `telemetry.py` nie sprawdza, czy Claude Code ignoruje `OTEL_*` z ustawień projektu. Od wersji 2.1.282 ustawienia
  projektu nie mogą tego robić, a test przez ustawienia projektu nie sprawdziłby rzeczywistej luki.

## Poza zakresem

- Pomiar epiku, alarmy i decyzje optymalizacyjne: METRICS.
- Zmiany stosu `agent-observability` (kolektor, dashboard, retencja, hasło Grafany) należą do tamtego repo.
- Monitoring klastra demo (Grafana Cloud), dostęp do dashboardu spoza Maca, monitoring produkcji.
- Ślady (traces, w Claude Code beta) i `TRACEPARENT`. Złączenie z METRICS daje `shop.task` z czasem próby.
- Alerty Grafany, także `absent()` na brak danych.
- Inne agenty (Codex, Gemini CLI).
- Ochrona danych stosu przed procesami na Macu (zapis przez Docker, zapis i odczyt przez HTTP na pętli zwrotnej).
  Zgłoszenie: piotrp321/agent-observability#3 (domyślne hasło admina Grafany, priorytet wysoki). Odczyt przez
  anonimowego Viewera jest zaakceptowanym ryzykiem; dane to metadane i wzorce pracy, nie treść.

## Wymagane przed startem

- Działający stos `agent-observability` na Macu (`make up` w tamtym repo) z punktem OTLP `http://127.0.0.1:4318`
  i Grafaną `http://127.0.0.1:3030` ze źródłem danych `prometheus` dostępnym dla anonimowego Viewera. Potrzebne tylko
  przez `telemetry.py check`. Testy `test_telemetry.py` używają atrap odbiorników i nie potrzebują stosu.

## Model zagrożeń

Aktywa: treść pracy (prompty, odpowiedzi, polecenia, pliki) i dane konta (`user.email`) wobec każdego odbiorcy spoza
Maca; poprawność danych w stosie.

Drogi w zakresie:

1. Ustawienia projektu (`.claude/settings.json`, `.claude/settings.local.json`) przekierowują eksport albo włączają
   treść. Claude Code od wersji 2.1.282 tego nie dopuszcza.
2. Adres eksportu spoza Maca. `telemetry.py` przyjmuje tylko `http://127.0.0.1:<port>` (port 1–65535, bez ścieżki,
   użytkownika, zapytania i fragmentu), także w `snippet` i `check`. Testy obejmują próby obejścia (`localhost.evil`,
   `127.0.0.1.nip.io`, `http://127.0.0.1@host`, `https://`, `[::1]`, port `0` i `65536`, ścieżka `/v1`).
3. Odziedziczone środowisko powłoki (`OTEL_*`, `CLAUDE_CODE_ENABLE_TELEMETRY`) może nadpisać blok z `snippet`.
   To ograniczenie sesji interaktywnych, opisane w `tools/telemetry/README.md`.

## Rozwiązanie

### `tools/telemetry/telemetry.py`

Python 3.9+, wyłącznie biblioteka standardowa. Adres domyślny (`DEFAULT_TELEMETRY_ENDPOINT`, `http://127.0.0.1:4318`),
adres Grafany, uid źródła `prometheus` i lista zmiennych eksportu są stałymi w tym pliku. Kody wyjścia: 0 sukces,
1 niepowodzenie sprawdzenia, 2 błąd użycia.

- `snippet [--endpoint URL]` wypisuje blok JSON z kluczem `env` do wklejenia do `~/.claude/settings.json` sesji
  interaktywnej. Zawiera zmienne eksportu, `OTEL_EXPORTER_OTLP_ENDPOINT`, `OTEL_LOG_*=0` (treść wyłączona) i
  `OTEL_RESOURCE_ATTRIBUTES=shop.source=interactive`. Nie ma interwałów eksportu. Niczego nie zapisuje.
- `check [--endpoint URL] [--grafana URL] [--timeout S]`:
  - wysyła przez OTLP/HTTP (JSON) gauge `shop_telemetry_check` z losową wartością przebiegu. Etykiety zasobu Prometheus
    promuje tylko z listy stosu, więc rozróżnia wartość, nie etykieta;
  - co 2 s odpytuje Prometheus przez proxy źródła danych Grafany (`/api/datasources/proxy/uid/prometheus/api/v1/query`,
    anonimowy Viewer), aż do `--timeout` (domyślnie 60 s);
  - kod 0, gdy wartość jest widoczna. Niedostępny punkt OTLP, niedostępna Grafana, brak źródła `prometheus` albo brak
    punktu po czasie: kod 1 i jedna linia z przyczyną (który adres i co nie odpowiada).
- Adresy są tylko `http://127.0.0.1:<port>`; inny adres to błąd użycia z nazwą podanej opcji.
- Testy `test_telemetry.py` działają bez modelu i bez stosu, z atrapami punktu OTLP i Grafany (lokalne serwery HTTP).
  Pokrywają ścieżki sukcesu i błędu każdego polecenia: zamknięty port, Grafana bez źródła `prometheus`, limit czasu,
  niepoprawny adres i nieznane opcje (kod 2).

### Powiązanie z epikami natywnymi

Epik prowadzony natywnie eksportuje przez blok z `telemetry.py snippet` w `~/.claude/settings.json` (krok użytkownika,
sprawdzany `telemetry.py check`). Eksportuje sesja uruchomiona po wklejeniu bloku; sesja otwarta wcześniej nie ma
punktów w stosie. Punkty nie mają `shop.epic` ani `shop.task`: ustawienie użytkownika objęłoby wszystkie równoległe
sesje, a subagenci działają w procesie sesji prowadzącej, więc nie mają własnych atrybutów zasobu. Sesja CLI (`claude`)
ma `service_name="claude-code"` i `shop_source="interactive"`. Sesja aplikacji desktop (karta Code) ma
`service_name="claude-code-desktop"` (`job` tak samo) i nie ma `shop_source`: atrybutów z `OTEL_RESOURCE_ATTRIBUTES`
ustawień jej zasób nie dostaje, więc filtr po `service_name="claude-code"` albo `shop_source` jej nie obejmuje, a epik
rozpoznaje się wyłącznie po `session_id`. Powiązanie daje rekord METRICS epiku (`tools/metrics` pod tagiem
`ash-v1-final`):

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
- **Subagent w metrykach:** `agent_id` nie jest etykietą metryk w Prometheusie (tokeny i koszt są tam na sesję i model);
  podział na subagenta i zadanie dają tylko zdarzenia w Lokim i rekord METRICS.

Powiązanie jest sprawdzone na stosie (2026-11-19, sesja aplikacji desktop z dwoma subagentami): `session_id` z pliku
przebiegu jest etykietą metryk w Prometheusie, a `agent_id` zdarzeń w Lokim jest równy `attempts[].agent_id` rekordu.

Z tego powiązania korzysta dashboard „ASH: epiki natywne” (`docs/features/ash-dashboard/spec.md`): miary epiku bierze
z rekordu METRICS, a surową telemetrię sesji epiku (złączenie po `session_id`) pokazuje tylko jako diagnostykę pracy
w toku, bez sum i kosztu.

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| Stos wyłączony albo port zamknięty | punkty przepadają, Claude Code działa bez zmian; `telemetry.py check` kod 1 z przyczyną |
| Nowa wersja Claude Code przestaje eksportować | brak punktów w dashboardzie; epik tego nie wykrywa automatycznie |
| `--endpoint` spoza `http://127.0.0.1:<port>` | błąd użycia (kod 2) z nazwą opcji, bez wyjścia na stdout |

## Kryteria akceptacji

1. `telemetry.py snippet` daje blok z zmiennymi eksportu, adresem podanym w `--endpoint` i `OTEL_LOG_*=0`; niepoprawny
   adres kończy się błędem użycia. Testy w `test_telemetry.py`.
2. `telemetry.py check` przechodzi testy ścieżek sukcesu i błędu (zamknięty port, Grafana bez źródła `prometheus`,
   limit czasu).
3. Testy skryptów (`.github/scripts/script-tests.sh`) przechodzą w CI.

## Ryzyka

- Integralność danych: lokalny proces na Macu może dopisać albo usunąć dane stosu (piotrp321/agent-observability#3).
  Wnioski o kosztach i przebiegach opieramy na METRICS, a dashboard służy do przeglądu.
- Zachowanie eksportu potwierdzono eksperymentami na jednej wersji Claude Code i w zwykłych warunkach. Kolejna wersja
  albo inne warunki (zabity proces, przeciążony stos) mogą dać utratę danych albo opóźnienie końca procesu.
- Claude Code może zmienić nazwy zmiennych `OTEL_LOG_*` albo atrybutów między wersjami.
- Liczba serii w Prometheusie rośnie z `session_id` (domyślnie włączone w Claude Code), a nie z `shop.task`: każda
  sesja ma jedno zadanie. Przy jednym użytkowniku to dziesiątki tysięcy serii rocznie, co mieści się w możliwościach
  lokalnego Prometheusa. Wyłączenie `session_id` na metrykach łączyłoby strumienie równoległych procesów w procesorze
  `delta_to_cumulative` stosu, więc epik go nie wyłącza.
