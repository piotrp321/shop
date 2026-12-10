# tools/telemetry

Telemetria Claude Code w lokalnym stosie na Macu (specyfikacja: `docs/features/telemetry/spec.md`). Python 3.9+, tylko
biblioteka standardowa. Skrypt `telemetry.py` nie zależy od plików stosu, tylko od jego adresów i uid źródła danych (niżej). Adres i zmienne
eksportu są stałymi w `telemetry.py`.

## Polecenia

```
python3 tools/telemetry/telemetry.py snippet [--endpoint URL]
python3 tools/telemetry/telemetry.py check [--endpoint URL] [--grafana URL] [--timeout S]
python3 tools/telemetry/telemetry.py session [--epic NAME] [--session ID] [--grafana URL] [--timeout S]
```

Kody wyjścia: `0` sukces, `1` niepowodzenie sprawdzenia (jedna linia z przyczyną na stderr), `2` błąd użycia (zły adres
albo limit czasu, nieznana opcja). Adresy (`--endpoint`, `--grafana`) to wyłącznie
`http://127.0.0.1:<port>` (port 1–65535, bez ścieżki, użytkownika, zapytania i fragmentu): dane zostają na Macu.

- `snippet`: wypisuje blok JSON z kluczem `env` do wklejenia do `~/.claude/settings.json`. Dzięki niemu sesje
  interaktywne wysyłają telemetrię do stosu z `shop.source=interactive`. Blok ma zmienne eksportu i `OTEL_LOG_*=0`
  (bez treści promptów, odpowiedzi, poleceń i wyników narzędzi), bez interwałów eksportu. Niczego nie zapisuje.
- `check`: wysyła przez OTLP/HTTP (JSON) gauge `shop_telemetry_check` z losową wartością i co 2 s pyta Prometheusa przez
  proxy źródła danych Grafany (`GET <grafana>/api/datasources/proxy/uid/prometheus/api/v1/query`, anonimowy Viewer),
  aż wartość będzie widoczna albo minie `--timeout` (domyślnie 60 s). Kod `0`, gdy wartość jest widoczna. Kod `1`
  z linią „który adres i co nie odpowiada” przy zamkniętym porcie OTLP albo odpowiedzi z błędem, niedostępnej Grafanie,
  braku źródła `prometheus` (odpowiedź 404) i braku punktu po czasie. Wartość odróżnia przebiegi, bo Prometheus promuje do
  etykiet tylko atrybuty zasobu z listy stosu.
  Dwa `check` uruchomione naraz mogą dać fałszywy kod `1`: oba piszą do tej samej serii (te same etykiety), więc
  późniejszy punkt zastępuje wcześniejszy, a wcześniejszy `check` nie zobaczy swojej wartości. Uruchamiaj je po kolei.

- `session`: polecenie, które sesja uruchamia przed archiwizacją. Sesja to `CLAUDE_CODE_SESSION_ID` (albo `--session`),
  jej transkrypt to `~/.claude/projects/*/<id>.jsonl`. Epik to `--epic`, a bez niego ostatnia gałąź robocza z transkryptu
  (`gitBranch`: `claude/<nazwa>-<hash>` i `epic/<nazwa>` dają `<nazwa>`; `main`, `develop`, `promote/*` i odłączony HEAD
  nie są gałęziami roboczymi), na końcu nazwa worktree bez hasha (aplikacja potrafi uruchomić sesję w worktree innego
  zadania, więc nazwa katalogu jest ostatnia).
  Zapisuje `sessions/<id>.json` w katalogu stanu `shop-metrics` (epik oraz policzone z transkryptu i transkryptów
  subagentów: tokeny na model i źródło, czas pierwszej i ostatniej wiadomości, czas pracy jako suma odstępów między
  kolejnymi wpisami nie dłuższych niż 10 minut, czyli najdłuższe polecenie na pierwszym planie; wiadomość strumieniowana
  liczy się raz), robi to samo dla sesji z ostatnich 45 dni bez pliku (epik już zapisany zostaje; sesja innego projektu
  Claude, czyli z katalogu transkryptu, który nie zaczyna się od ścieżki głównego checkoutu tego repozytorium, dostaje
  plik bez epiku), po czym do `--timeout`
  sprawdza w Grafanie: epik, zgodność tokenów
  sesji głównej i subagentów z transkryptem (±10%; telemetria sumowana `increase(... anchored)`, bo ostatnia wartość
  licznika zaniża sesję po restarcie), aktualność (ostatnia próbka nie wcześniej niż 10 minut przed ostatnią wiadomością),
  obecność modelu, wartości i effortu. Wartość USD pochodzi z liczników Prometheusa i nie ma niezależnego źródła: komenda
  ją pokazuje i pisze, że nie jest zweryfikowana. Licznika czasu aktywnego klienta komenda nie czyta, bo dolicza czas
  uśpienia komputera. Danych Prometheusa nie da się uzupełnić wstecz: brak albo rozbieżność kończy komendę
  kodem 1, a dashboard pokazuje tokeny takiej sesji z transkryptu (bez wartości USD).

## Ograniczenia sesji interaktywnych

Blok z `snippet` w `~/.claude/settings.json` działa tylko tam, gdzie nic go nie nadpisuje. Sesja interaktywna nie ma ochrony przed nadpisaniem ustawień, więc:
- Środowisko uruchomieniowe (zmienne `OTEL_*` i `CLAUDE_CODE_ENABLE_TELEMETRY` w powłoce) albo ustawienia zarządzane
  (managed settings) mogą nadpisać blok z `~/.claude/settings.json`: eksport trafi wtedy gdzie indziej albo go nie będzie.
- Projekt może wyłączyć niektóre eksportery, więc telemetria sesji interaktywnej nie ma gwarancji kompletności.
- Zmienne `OTEL_*` w ustawieniach projektu (`.claude/settings.json` repozytorium) nie mogą włączać telemetrii,
  przekierowywać endpointów ani włączać eksportu treści (od wersji Claude Code 2.1.282, według dokumentacji produktu),
  więc ten kierunek nadpisania nie istnieje i telemetry.py nie ma na to sprawdzenia. Endpointy per sygnał
  (`OTEL_EXPORTER_OTLP_METRICS_ENDPOINT`, `OTEL_EXPORTER_OTLP_LOGS_ENDPOINT`) mają w standardzie OTel pierwszeństwo przed
  `OTEL_EXPORTER_OTLP_ENDPOINT`, ale z ustawień projektu Claude Code też ich nie czyta, więc próba przez te ustawienia nie
  sprawdziłaby rzeczywistej luki.

## Stos i uid źródła danych

Stos jest w prywatnym repo `piotrp321/agent-observability` (Docker Compose: kolektor OpenTelemetry, Prometheus, Loki,
Grafana z dashboardami „ASH: sesje” i „Claude Code: surowa telemetria”), poza tym repo. Skrypt zależy tylko od:

| Co | Adres albo wartość |
|---|---|
| punkt OTLP/HTTP kolektora | `http://127.0.0.1:4318` (`DEFAULT_TELEMETRY_ENDPOINT` w `telemetry.py`) |
| Grafana | `http://127.0.0.1:3030` |
| uid źródła danych Prometheus | `prometheus` |
| dostęp | anonimowy Viewer (bez logowania) |

Zmiana któregokolwiek z nich w stosie wymaga zmiany w `telemetry.py` (`DEFAULT_TELEMETRY_ENDPOINT`, `DEFAULT_GRAFANA`, `PROMETHEUS_UID`).

## Dane w stosie

- Każdy punkt z sesji CLI ma atrybut `shop.source=interactive`. Treści w stosie nie ma.
- Źródłem kosztu (USD) i tokenów są narastające liczniki Prometheusa (`claude_code_cost_usage_USD_total`,
  `claude_code_token_usage_tokens_total`, sumowane `increase(... anchored)`). Zdarzenia w Lokim służą tylko do
  szczegółów pojedynczych żądań: zdarzenie wysłane w czasie uśpienia Maca przepada, więc ich sumy są zaniżone.
- Wyniku zadania (merge, CI, rundy przeglądu) telemetria nie zawiera; jest w opisie PR.
- Dane stosu nie mają gwarancji integralności (lokalny użytkownik może dopisać albo usunąć punkty). Dashboard to obraz
  pomocniczy.

## Testy

```
python3 -m unittest discover -s tools/telemetry -p 'test_*.py'
```

Bez modelu, stosu i sieci poza `127.0.0.1`: punkt OTLP i Grafana to lokalne serwery testowe. Testy obejmują ścieżki
sukcesu i błędu każdego polecenia oraz to, że opcje `--project-override` i `--claude-bin` nie istnieją (kod `2`).
