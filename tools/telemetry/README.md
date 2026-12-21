# tools/telemetry

Telemetria Claude Code w lokalnym stosie na Macu (specyfikacja: `docs/features/telemetry/spec.md`). Python 3.9+, tylko
biblioteka standardowa. Skrypt `telemetry.py` nie zależy od plików stosu, tylko od jego adresów i uid źródła danych (niżej). Adres i zmienne
eksportu są stałymi w `telemetry.py`.

## Polecenia

```
python3 tools/telemetry/telemetry.py snippet [--endpoint URL]
python3 tools/telemetry/telemetry.py check [--endpoint URL] [--grafana URL] [--timeout S]
python3 tools/telemetry/telemetry.py session [--session ID]
```

Kody wyjścia: `0` sukces, `1` niepowodzenie (jedna linia z przyczyną na stderr; w `session`: nie ustalono sesji albo jej transkryptu), `2` błąd użycia (zły adres
albo limit czasu, nieznana opcja). Adresy (`--endpoint`, `--grafana`) to wyłącznie
`http://127.0.0.1:<port>` (port 1–65535, bez ścieżki, użytkownika, zapytania i fragmentu): dane zostają na Macu.

- `snippet`: wypisuje blok JSON z kluczem `env` do wklejenia do `~/.claude/settings.json`. Dzięki niemu sesje
  interaktywne wysyłają telemetrię do stosu z `ash.source=interactive` (atrybut źródła wspólny dla wszystkich projektów
  ASH w stosie; projekt i wersję ASH sesji daje jej plik sesji, niżej). Blok ma zmienne eksportu i `OTEL_LOG_*=0`
  (bez treści promptów, odpowiedzi, poleceń i wyników narzędzi), bez interwałów eksportu. Niczego nie zapisuje.
- `check`: wysyła przez OTLP/HTTP (JSON) gauge `shop_telemetry_check` z losową wartością i co 2 s pyta Prometheusa przez
  proxy źródła danych Grafany (`GET <grafana>/api/datasources/proxy/uid/prometheus/api/v1/query`, anonimowy Viewer),
  aż wartość będzie widoczna albo minie `--timeout` (domyślnie 60 s). Kod `0`, gdy wartość jest widoczna. Kod `1`
  z linią „który adres i co nie odpowiada” przy zamkniętym porcie OTLP albo odpowiedzi z błędem, niedostępnej Grafanie,
  braku źródła `prometheus` (odpowiedź 404) i braku punktu po czasie. Wartość odróżnia przebiegi, bo Prometheus promuje do
  etykiet tylko atrybuty zasobu z listy stosu.
  Dwa `check` uruchomione naraz mogą dać fałszywy kod `1`: oba piszą do tej samej serii (te same etykiety), więc
  późniejszy punkt zastępuje wcześniejszy, a wcześniejszy `check` nie zobaczy swojej wartości. Uruchamiaj je po kolei.

- `session`: polecenie, które uruchamia się przy końcu sesji (cel `make session-end` repozytorium); nie wymaga stosu.
  Sesja to `CLAUDE_CODE_SESSION_ID` (albo `--session`), jej transkrypt to `~/.claude/projects/*/<id>.jsonl`. Epik to
  praca, do której liczy się sesja, z gałęzi transkryptu (`gitBranch`): `<nazwa>` ostatniej gałęzi `epic/<nazwa>`, bez
  niej nazwa ostatniej innej gałęzi roboczej (`fix/*`, `chore/*`, `docs/*`), bez niej gałąź samej sesji (`claude/*`);
  `main`, `develop`, `promote/*`, `sync/*` i odłączony HEAD nie nazywają pracy (`"epic": null`). Sesja bez własnej
  gałęzi roboczej, uruchomiona przez sesję z gałęzią `epic/<nazwa>` (wpis `derived-from` transkryptu), liczy się do
  tego epiku; każda inna zostaje pod własną gałęzią.
  Zapisuje `sessions/<id>.json` w katalogu stanu `shop-metrics` (epik oraz policzone z transkryptu i transkryptów
  subagentów: projekt, tokeny na model i źródło, czas pierwszej i ostatniej wiadomości, liczba kompakcji, czas pracy
  jako suma odstępów między kolejnymi wpisami nie dłuższych niż 10 minut, czyli najdłuższe polecenie na pierwszym
  planie; wiadomość strumieniowana liczy się raz). Sesja, która wystartowała w tym repo (główny checkout albo worktree,
  także poza katalogiem repo; przynależność ustala `realpath` i git), dostaje też blok `"ash": {"project": "shop",
  "version": "ash-v2.5"}`: wersja to ostatni tag `ash-v<x.y>` repo utworzony przed pierwszą wiadomością (`null` przed
  pierwszym tagiem), projekt to stała `ASH_PROJECT` w `telemetry.py`; sesja innego projektu dostaje `"ash": null`. Gdy
  git nie potrafi tego ustalić (nie odpowiada, nie podaje tagów albo katalog startowy poza głównym checkoutem już nie
  istnieje), plik nie ma klucza `ash`; plik bez klucza jest zapisywany ponownie, gdy git już to potrafi. Następnie robi
  to samo dla sesji z ostatnich 45 dni, które nie mają pliku, mają plik starszy od transkryptu albo bez którejś z tych
  wartości, w każdym projekcie. Wypisuje jedną linię, np. `telemetry: sesja 76a05f0d, epik wishlist; uzupełniono pliki 3
  sesji`,
  i kończy kodem `0`; kod `1` (jedna linia na stderr) tylko wtedy, gdy nie da się ustalić sesji albo jej transkryptu.
  Zgodności tokenów z telemetrią komenda nie sprawdza: pokazują ją panele „Zgodność tokenów” i „Sesje bez telemetrii”
  dashboardu „ASH: sesje”. Licznika czasu aktywnego klienta komenda nie czyta, bo dolicza czas uśpienia komputera.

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

- Każdy punkt z sesji CLI ma atrybut `ash.source=interactive`. Treści w stosie nie ma.
- Projekty ASH i ich wersje stos rozróżnia po bloku `ash` plików sesji, nie po atrybucie punktów: blok ze `snippet`
  jest globalny (`~/.claude/settings.json`), więc nie może nazwać projektu.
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
