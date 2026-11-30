# PERF-3 (OVERLOAD-PROTECTION) – plan zadań

Specyfikacja: `docs/features/overload-protection/spec.md`. Epik prowadzi główna sesja Claude Code z natywnymi
subagentami. Epik ma jedną gałąź (poza `epic/*`) z PR-em do `main` otwartym od początku jako szkic. Każde zadanie
realizuje subagent we własnym worktree na gałęzi zadania; sesja orkiestrująca merguje gotowe gałęzie zadań do gałęzi
epiku i wypycha ją. Zadania nie mają własnych PR. Zadania jednej fali z listą `parallel_with` mogą iść naraz. Plan jest
dokumentem roboczym: po ukończeniu epiku usuń go.

**Warunki startu.** Decyzja właściciela o realizacji epiku (po wynikach bieżących optymalizacji) i akceptacja D1–D9;
PERF-1 zmergowany do `main` (wspólne `Caddyfile`, mapowanie 503, `values.yaml`); lokalny stos z pełnym profilem
`server` i klaster k3d `load` dostępne dla zadania 5. Bez operacji na worf.pl.

TDD obowiązuje zadania 2 i 3 (RED i GREEN w raporcie); zadanie 1 pisze `varnishtest` przed zmianą VCL; zadanie 4
weryfikuje się testami chartu i alertów oraz `make -C infra/k8s check`. Niespełnione kryterium K1–K9 w zadaniu 5
oznacza, że epik nie jest przyjęty: raport zapisuje wynik, sesja zatrzymuje się przed końcowym przeglądem i pyta
właściciela.

## Status

| Fala | Zadania | Status |
|---|---|---|
| 1 | PERF-3-1, PERF-3-2, PERF-3-3, PERF-3-4 | |
| 2 | PERF-3-5 | |

Kolumnę „Status” (zmergowane do gałęzi epiku, commit) uzupełnia sesja orkiestrująca po merge'u gałęzi zadania.

## Zadania

```json
{
  "schema_version": 1,
  "epic": "PERF-3",
  "spec": "docs/features/overload-protection/spec.md",
  "tasks": [
    {
      "id": "PERF-3-1",
      "title": "Varnish: limit i kolejka, kopia tylko dla listingu, purge twardy i miękki",
      "scope": "infra/varnish: R1, R2 i część Varnisha z R3 specyfikacji. Backendy api_search i api z max_connections, wait_limit, wait_timeout, connect_timeout i first_byte_timeout według „Budżet współbieżności” (wartości kandydujące, ostateczne ustala PERF-3-5); grace 1 h, req.grace 0 s przy zdrowej odpowiedzi; abandon po 5xx i restart z kopią tylko dla żądań z X-Allow-Stale (nagłówek usuwany przed backendem); X-Cache STALE; Retry-After na 503 Varnisha; xkey-purge twardy i xkey-softpurge miękki z tym samym tokenem i ACL. Bez zmian chartu (VCL jest dowiązany) i sklepu.",
      "acceptance_criteria": [
        "varnishtest: ponad max_connections żądania czekają w kolejce do wait_limit, nadmiar dostaje od razu 503 z Retry-After; limit api_search nie dotyczy pozostałych odczytów katalogu i odwrotnie",
        "varnishtest: rozłączony klient nie zwalnia miejsca w max_connections przed odpowiedzią backendu (eksperyment 7)",
        "varnishtest: 5xx albo błąd backendu przy kopii młodszej niż 1 h daje 200 z kopii i X-Cache STALE tylko z X-Allow-Stale; bez nagłówka albo bez kopii 503 z Retry-After; X-Allow-Stale nie dociera do backendu; po 503 następne żądanie znów idzie do backendu (brak hit-for-miss)",
        "varnishtest: po xkey-purge kopii nie ma także przy błędzie backendu; po xkey-softpurge następne żądanie dostaje świeżą odpowiedź, a przy błędzie kopię; przy zdrowym backendzie nigdy STALE, także po TTL",
        "varnishtest: istniejące testy (pass, ACL i token purge, sitemap, przekierowanie, correlation id, TTL) przechodzą; obejścia: HEAD, inna kolejność parametrów, adres spoza listy VCL, oba rodzaje purge bez tokenu i spoza ACL",
        "komentarze default.vcl opisują reguły; make varnish-test i make check przechodzą"
      ],
      "risk": "STANDARD",
      "depends_on": [],
      "paths": [
        "infra/varnish/"
      ],
      "parallel_with": [
        "PERF-3-2",
        "PERF-3-3",
        "PERF-3-4"
      ]
    },
    {
      "id": "PERF-3-2",
      "title": "API: rodzaj purge, Retry-After i zdarzenie zamiast Sentry dla 503 wyszukiwarki, max_wait_time",
      "scope": "apps/api: R3 (strona API) i R4 specyfikacji. StorefrontCache z rodzajem purge (twardy domyślnie; miękki tylko dla catalog przy Created, Revised, Moved, Reordered) w Varnishu (xkey-purge albo xkey-softpurge) i w treści POST /api/revalidate sklepu (mode soft albo brak); ListProductsController (503 z Retry-After 5); zdarzenie search_unavailable z przyczyną w logu zamiast Sentry; max_wait_time w Caddyfile (kandydat 2 s). OpenAPI i klienci TS bez zmian. Bez zmiany limitu klienta Elasticsearcha i num_threads.",
      "acceptance_criteria": [
        "testy: każda zmiana produktu, ceny, stanu i promocji oraz Deleted i purge-all dają purge twardy; Created, Revised, Moved i Reordered drzewa miękki, w Varnishu i w treści do sklepu; RED przed zmianą",
        "test integracyjny z nieosiągalnym Elasticsearchem: GET /api/v1/products daje 503 z Retry-After 5, problemem bez szczegółów technicznych i private, no-store; RED przed zmianą",
        "test: 503 z SearchUnavailable nie wywołuje zdarzenia Sentry i zapisuje search_unavailable z przyczyną timeout, connection, rejected albo error; inne 5xx nadal trafiają do Sentry",
        "Caddyfile ma max_wait_time z komentarzem, że ogranicza tylko czekanie na wątek, i o odpowiedzi 503 text/plain (eksperymenty 4 i 6)",
        "make -C apps/api check i testy API przechodzą"
      ],
      "risk": "STANDARD",
      "depends_on": [],
      "paths": [
        "apps/api/src/Catalog/UI/Http/ListProductsController.php",
        "apps/api/src/Catalog/Infrastructure/Search/",
        "apps/api/src/Catalog/Infrastructure/Storefront/",
        "apps/api/src/Shared/Infrastructure/Http/Cache/",
        "apps/api/src/Shared/Infrastructure/Observability/",
        "apps/api/config/packages/sentry.yaml",
        "apps/api/docker/frankenphp/Caddyfile",
        "apps/api/tests/"
      ],
      "parallel_with": [
        "PERF-3-1",
        "PERF-3-3",
        "PERF-3-4"
      ]
    },
    {
      "id": "PERF-3-3",
      "title": "Sklep: limit czasu katalogu, lista niedostępna bez 500, znacznik, rodzaj rewalidacji, test awarii",
      "scope": "apps/store: R2 (strona sklepu), R3 (strona sklepu), R5 i zdarzenia sklepu z R7 specyfikacji. Limit czasu (kandydat 5 s) dla odczytów przez API_CATALOG_URL; X-Allow-Stale tylko w odczytach loadCatalog; wynik unavailable i jego render na /, /c/... i /szukaj (także metadane); data-catalog-state ok, stale albo unavailable; zdarzenie catalog_degraded; POST /api/revalidate z mode soft (revalidateTag max) albo bez (expire 0). Test awarii i odzyskania na buildzie produkcyjnym jako cel make store-catalog-outage w CI_AFTER_E2E. Bez limitu czasu dla API_INTERNAL_URL. Dokumentacja rewalidacji.",
      "acceptance_criteria": [
        "testy: loadCatalog zwraca unavailable dla 5xx, 429, przekroczenia limitu czasu i błędu sieci, a stale przy X-Cache STALE; 400 i 404 bez zmian; każdy przypadek zapisuje catalog_degraded z rodzajem i przyczyną; RED przed zmianą",
        "testy renderu: /, /c/... i /szukaj przy unavailable dają 200 z komunikatem ze specyfikacji w aria-live, odnośnikiem ponowienia osiągalnym klawiaturą, nazwą kategorii, bez listy i filtrów, bez noindex, z data-catalog-state; ekran 375 px",
        "test: odczyty przez API_CATALOG_URL mają limit czasu, X-Allow-Stale wysyłają tylko odczyty loadCatalog, odczyty i zapisy przez API_INTERNAL_URL są bez limitu",
        "test: POST /api/revalidate woła revalidateTag z max przy mode soft, z expire 0 bez mode, a inna wartość mode daje 400",
        "make store-catalog-outage na buildzie produkcyjnym: przypadki z „Weryfikacja” specyfikacji przechodzą; cel przywraca usługi także po błędzie; ścieżka błędu (tryb inny niż production, brak stosu) daje kod błędu z komunikatem",
        "apps/store/CLAUDE.md, docs/features/product-page/spec.md i docs/features/isr-tag-limit/spec.md opisują rodzaje rewalidacji",
        "make -C apps/store check i testy sklepu przechodzą"
      ],
      "risk": "STANDARD",
      "depends_on": [],
      "paths": [
        "apps/store/src/",
        "apps/store/app/",
        "apps/store/tests/",
        "apps/store/scripts/",
        "apps/store/CLAUDE.md",
        "make/store.mk",
        "docs/features/product-page/spec.md",
        "docs/features/isr-tag-limit/spec.md"
      ],
      "parallel_with": [
        "PERF-3-1",
        "PERF-3-2",
        "PERF-3-4"
      ]
    },
    {
      "id": "PERF-3-4",
      "title": "Chart i monitoring: inFlightReq, dziennik Traefika dla 429 i 5xx, alert CatalogDegraded",
      "scope": "infra/k8s: R6 i część R7 specyfikacji. Ingress hosta api dla /api/v1/products (Exact) z middleware inFlightReq (requestHost, kandydat 2, wartość w values.yaml) i middleware polityki hosta; filtr dziennika dostępu Traefika (429 i 5xx) w HelmChartConfig; alert CatalogDegraded na zdarzeniach search_unavailable i catalog_degraded oraz dzienniku Traefika (istniejąca synchronizacja reguł, a jeśli nie przyjmuje LogQL, licznik w potoku logów Alloy i reguła w 00-alerts.yaml); zapytania LogQL i alert w runbooku. Zastosowanie HelmChartConfig na serwerze to krok runbooka ze zgodą właściciela, poza epikiem. Bez zmian compose (lokalnie nie ma Traefika).",
      "acceptance_criteria": [
        "test renderu: ingress /api/v1/products ma inFlightReq z requestHost i middleware allow list, HSTS, noindex i buffering jak host api; inne ścieżki hosta api, /api/v1/products/{slug} i host sklepu bez inFlightReq",
        "test: HelmChartConfig Traefika włącza dziennik dostępu JSON tylko dla 429 i 5xx i zachowuje externalTrafficPolicy Local",
        "test alertów: CatalogDegraded ma wyrażenie, próg, czas 5 min i opis po polsku z odnośnikiem do runbooka; make -C infra/k8s monitoring-smoke albo równoważne sprawdzenie potwierdza, że synchronizacja przyjmuje regułę",
        "runbook infra/k8s/README.md (Eksploatacja): zapytania LogQL zdarzeń według rodzaju i przyczyny, postępowanie przy CatalogDegraded, krok zastosowania HelmChartConfig oznaczony „zgoda użytkownika”",
        "make -C infra/k8s check przechodzi"
      ],
      "risk": "STANDARD",
      "depends_on": [],
      "paths": [
        "infra/k8s/charts/shop/templates/ingress.yaml",
        "infra/k8s/charts/shop/templates/middlewares.yaml",
        "infra/k8s/charts/shop/templates/00-alerts.yaml",
        "infra/k8s/charts/shop/values.yaml",
        "infra/k8s/argocd/install/traefik.yaml",
        "infra/k8s/argocd/apps/monitoring.yaml",
        "infra/k8s/tests/",
        "infra/k8s/README.md"
      ],
      "parallel_with": [
        "PERF-3-1",
        "PERF-3-2",
        "PERF-3-3"
      ]
    },
    {
      "id": "PERF-3-5",
      "title": "Pomiar lokalny (profil server i k3d load), wartości limitów, akceptacja",
      "scope": "Weryfikacja K1–K9 specyfikacji (K8 i K9: P4 przeciążeniowe, odczyty PostgreSQL i P3 z PERF-7, na tym samym lokalnym profilu server): K1–K6 na lokalnym pełnym profilu server bez generowania danych i bez reindeksu, K7 na klastrze k3d load, istniejącymi narzędziami (load/baseline.py, load/steady.js, make -C infra/k8s load). Oba skrypty load liczą jako niepowodzenie 429, 5xx, data-catalog-state inne niż ok, brak data-catalog-state w odpowiedzi listingu (także 200 z pełną listą) i X-Cache STALE. K7 w dwóch przebiegach: (a) oba wejścia ponad limity, (b) dodatkowo klienci wejścia bezpośredniego rozłączają się w trakcie wykonania (parametr limitu czasu klienta w istniejących skryptach). Ustala wartości limitów z pomiaru według reguł i niezmiennika specyfikacji i wpisuje je do konfiguracji; raport w docs/reports/.",
      "acceptance_criteria": [
        "load/baseline.py i load/steady.js liczą odpowiedzi zdegradowane i odrzucone jako niepowodzenia; ich testy (make load-logic) obejmują każdy rodzaj, także 200 bez data-catalog-state; RED przed zmianą",
        "K1 zmierzone przed zmianami (rewizja main), K2–K5 po, na tej samej rewizji danych; trzy przebiegi, wynik środkowy z rozrzutem; liczby zdarzeń catalog_degraded i search_unavailable z logów każdego przebiegu",
        "K7 (b): koszyk i zamówienia bez 503 i w W5 i W6, /health bez utraty gotowości, w raporcie najwięcej zajętych wątków PHP; K5: najdłuższe wykonanie trasy listy w PHP ≤ T",
        "K8: P4 przeciążeniowe PERF-7 spełnione (load/panel.sh p4, trzy przebiegi); K9: odczyty PostgreSQL P4 przeciążeniowego przypisane do zapytań z planami, P3 PERF-7 (plany macierzy na server) w raporcie; przed pomiarem indeks w wersji kodu (metodologia programu, „Wersja indeksu”)",
        "K2–K5, K7 i K8 spełnione; niespełnione kryterium = epik nieprzyjęty: raport zapisuje wynik i przyczynę, sesja pyta właściciela przed dalszą pracą",
        "wartości max_connections, wait_limit, wait_timeout, first_byte_timeout, max_wait_time, limit czasu sklepu i inFlightReq wynikają z pomiaru, spełniają niezmiennik i są w raporcie z regułą każdej",
        "raport z komendami do powtórzenia; make check i testy dotkniętych aplikacji przechodzą"
      ],
      "risk": "STANDARD",
      "depends_on": [
        "PERF-3-1",
        "PERF-3-2",
        "PERF-3-3",
        "PERF-3-4"
      ],
      "paths": [
        "load/",
        "infra/varnish/default.vcl",
        "apps/api/docker/frankenphp/Caddyfile",
        "apps/store/src/",
        "infra/k8s/charts/shop/values.yaml",
        "docs/reports/",
        "docs/features/overload-protection/spec.md"
      ],
      "parallel_with": []
    }
  ]
}
```
