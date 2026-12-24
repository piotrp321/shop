# ASH-MCP: serwer MCP z metrykami epików ASH

Serwer MCP `ash-metrics` daje sesji Claude Code odczyt metryk epików ASH (Agentic Software House) z plików sesji
telemetrii (`docs/features/telemetry/spec.md`, „Sesje i epiki”) i wycenę z Prometheusa lokalnego stosu. Sesja może
odpowiedzieć z liczb na pytania typu „ile kosztował epik X”, „jak zmieniła się praca między wersjami ASH” albo „ile
pracy zrobiły subagenty”, bez otwierania Grafany i bez pisania zapytań.

Zakres: `tools/ash-mcp` (`metrics.py`, `server.py`, `run.sh`, `Dockerfile`, `requirements.in`, `requirements.txt`,
testy), `.mcp.json`, `make/ash-mcp.mk`, ten dokument.

## Decyzje właściciela

- **M1 (2026-12-22):** oficjalny SDK Pythona `mcp` (wariant A), uruchamiany w kontenerze z przypiętym digestem obrazu
  i zależnościami przypiętymi hashami, zarejestrowany w `.mcp.json`. To zgoda na nową zależność.
- **M2:** serwer tylko czyta. Nie zapisuje plików, nie zmienia stosu i nie łączy się z niczym poza Prometheusem
  stosu.

## Działanie

- **Transport:** stdio. `.mcp.json` uruchamia `tools/ash-mcp/run.sh`. Skrypt buduje obraz przy pierwszym użyciu i po
  zmianie jego plików (tag to suma kontrolna plików) i uruchamia kontener. Cały tekst poza protokołem idzie na stderr.
- **Kontener:**
  - system plików tylko do odczytu, bez uprawnień (`--cap-drop ALL`, `no-new-privileges`), uid i gid użytkownika hosta (pliki sesji mają uprawnienia 0600, a Docker na Linuksie
    nie przemapowuje właściciela);
  - katalog `sessions/` stanu telemetrii zamontowany tylko do odczytu;
  - sieć stosu (`agent-observability_default`), gdy istnieje; bez niej kontener nie ma sieci, a wycena jest pusta
    z powodem. Sieć stosu nie jest wewnętrzna: kontener widzi usługi stosu i ma wyjście do internetu, więc kod
    serwera i jego zależności (przypięte hashami) są granicą zaufania.
- **Dane:**
  - Liczą się wyłącznie sesje projektu ASH `shop` (blok `ash` pliku sesji).
  - Pomijane są sesje innego projektu, pliki bez bloku `ash` i pliki nieczytelne. Ich liczbę podaje wynik
    `list_epics` (`source`).
  - Epik to nazwa z pliku sesji, czyli nazwa epiku albo gałęzi roboczej (ta sama reguła co w telemetrii). Sesja bez
    epiku nie należy do żadnego.
- **Zaufanie:** wynik niesie tylko liczby, czasy, identyfikatory sesji i nazwy gałęzi z lokalnych transkryptów,
  bez treści z GitHuba, stron i promptów, więc nie jest nowym kanałem treści spoza repo
  (`docs/adr/agent-security.md`).
- **Narzędzia** (wszystkie z adnotacjami `readOnlyHint`, bez `destructiveHint`, `idempotentHint`, bez
  `openWorldHint`; wynik strukturalny):

| Narzędzie | Parametry | Wynik |
|---|---|---|
| `list_epics` | `ash_version`, `since` (`YYYY-MM-DD`), `limit` 1–200 (30) | epiki od najnowszego: sesje, pierwsza i ostatnia chwila, czas realizacji, czas pracy, kompakcje, tokeny, udział subagentów w tokenach wyjściowych, wersje ASH; liczba sesji bez epiku i statystyka plików |
| `epic_metrics` | `epic` | to samo dla jednego epiku oraz tokeny na model i źródło (`main`, `subagent`), lista sesji z gałęzią i sesją uruchamiającą, `cost_usd` z `cost_note` |
| `compare_ash_versions` | brak | na wersję ASH: liczba epików, które się pod nią zaczęły (wersja pierwszej sesji epiku), mediany na epik czasu pracy, czasu realizacji, tokenów wyjściowych i kompakcji oraz udział subagentów |

- **Wycena:**
  - Jest to przyrost licznika `claude_code_cost_usage_USD_total` od 10 minut przed pierwszą sesją epiku do teraz,
    zsumowany po sesjach epiku. Łączenie z `ash_session_epic` po `session_id` działa tak samo jak w dashboardzie
    „ASH: sesje”.
  - Zapytanie liczy się w chwili bieżącej, bo eksporter wystawia `ash_session_epic` z bieżących plików sesji: we
    wcześniejszej chwili serii może jeszcze nie być. Liczniki sesji rosną tylko w czasie jej trwania, więc otwarty
    koniec okna nie dolicza innej pracy.
  - Kwota to wycena według cennika API, nie rachunek. Sesje sprzed telemetrii nie mają kwoty.
- **Błędy:**
  - nieznany epik i zły parametr dają błąd narzędzia z polskim komunikatem;
  - Prometheus niedostępny, z błędem albo bez próbek daje `cost_usd: null` z powodem w `cost_note`;
  - nazwa epiku spoza wzorca eksportera nie trafia do zapytania PromQL.

## Uruchomienie

- Serwer działa w sesjach Claude Code tego repo po jednorazowym zatwierdzeniu serwera projektu w Claude Code
  (pytanie przy pierwszym użyciu). Wymaga Dockera, a do wyceny działającego stosu telemetrii.
- W sesjach aplikacji desktop konfigurację projektu, w tym `.mcp.json`, Claude Code czyta z głównego checkoutu, więc
  serwer działa tam po merge'u do `develop`.

## Testy

- `tools/ash-mcp/test_metrics.py` (biblioteka standardowa, `script-tests.sh` na hoście):
  - filtr projektu i pomijane pliki, sumy epiku, filtry i limit, tokeny na model i źródło, nieznany epik;
  - przypisanie epiku do wersji i sortowanie wersji;
  - zapytanie wyceny na atrapie API Prometheusa, brak próbek, błąd, brak odpowiedzi, niebezpieczna nazwa epiku.
- `tools/ash-mcp/check_server.py` (`make ash-mcp-test`, w obrazie serwera, bez sieci): lista trzech narzędzi
  z adnotacjami, wywołania w pamięci, błąd nieznanego epiku i jedna sesja przez prawdziwe stdio (proces
  `python server.py`), co sprawdza też, że na stdout trafia tylko protokół.

## Zależności

- Obraz `python:3.13.18-slim` z digestem indeksu multi-arch. Kontrola digestów obrazów bazowych
  (`tools/base-images/`) obejmuje ten `Dockerfile` automatycznie.
- `requirements.txt` powstaje z `requirements.in` (`mcp==2.4.0`) komendą `pip-compile --generate-hashes
  --strip-extras` w tym samym obrazie i jest instalowany z `--require-hashes --no-deps`.
- To narzędzie deweloperskie, nie część aplikacji: nie wchodzi do obrazów produkcyjnych ani do audytu zależności
  produkcyjnych. Aktualizacja polega na zmianie `requirements.in`, ponownej kompilacji i `make ash-mcp-test`.
