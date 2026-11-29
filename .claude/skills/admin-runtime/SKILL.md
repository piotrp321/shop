---
name: admin-runtime
description: "Konfiguracja uruchomieniowa, obraz produkcyjny i Sentry panelu administracyjnego: readUrl i window.__ADMIN_CONFIG__, /config.js i docker/40-admin-config.sh, etapy Dockerfile, nginx.conf, nagłówki bezpieczeństwa i CSP, opcje SDK, trace'y, mapy źródeł, testy Sentry na transporcie testowym. Użyj przy zmianie apps/admin/src/config, src/observability, Dockerfile, docker/, vite.config.ts, index.html albo nowej zmiennej VITE_* lub SENTRY_*."
---

# Panel: konfiguracja, obraz produkcyjny i Sentry

Zasady, które obowiązują zawsze (warunki startu kontenera, cache, lista nagłówków i CSP, prywatność zdarzeń,
aktywacja z DSN, warunki budowania map źródeł), są w `apps/admin/CLAUDE.md`, „Konfiguracja i obraz produkcyjny”
i „Sentry”; tu ich nie powtarzamy. Spec Sentry: `docs/features/sentry/spec.md`.

## Adresy i `/config.js`

- Panel czyta cztery adresy: `VITE_API_URL`, `VITE_KEYCLOAK_URL`, `VITE_ADMIN_URL` i `VITE_STORE_URL` (adres sklepu,
  cel linku „Sklep” w topbarze). `readUrl` (`src/config`) bierze wartość najpierw z `window.__ADMIN_CONFIG__`, a gdy
  nie ma tam klucza (albo jest pusty), z `import.meta.env`. Brak klucza w obu źródłach to błąd z nazwą klucza.
  Końcowe `/` jest obcinane.
- `index.html` ładuje `/config.js` przed modułem aplikacji. Lokalnie `public/config.js` jest pusty (komentarz), więc
  `vite dev` nie daje 404, a adresy idą ze zmiennych `VITE_*` kontenera `admin` (compose).

## Obraz produkcyjny

- `apps/admin/Dockerfile` ma etapy `node`, `build` (`npm run build`: `vue-tsc` i `vite build`), `prod` i `dev`.
  `docker build --target prod apps/admin` działa bez stosu.
- `prod` to `nginxinc/nginx-unprivileged` (przypięta wersja, port 8080, użytkownik `nginx`) z `dist`. Przy starcie
  kontenera `docker/40-admin-config.sh` (hook `/docker-entrypoint.d`) zapisuje `/tmp/admin-config/config.js` ze
  zmiennych środowiska `VITE_API_URL`, `VITE_KEYCLOAK_URL`, `VITE_ADMIN_URL` i `VITE_STORE_URL` jako
  `window.__ADMIN_CONFIG__ = {...}` (wartości jako napisy JSON).
- Opcjonalne `SENTRY_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_RELEASE` i `SENTRY_TRACES_SAMPLE_RATE` dostają w pliku klucz
  o tej samej nazwie tylko wtedy, gdy są ustawione i niepuste (bez nich plik jest taki jak z czterema adresami).
  Warunki, przy których start kończy się błędem: `apps/admin/CLAUDE.md`, „Konfiguracja i obraz produkcyjny”.
- Test `infra/k8s/tests/test_admin_config.py` uruchamia skrypt w `sh` z katalogiem wyjścia z `ADMIN_CONFIG_DIR`
  w katalogu tymczasowym; biegnie w `make -C infra/k8s check`.
- `docker/nginx.conf`: `/config.js` z zapisanego pliku, fallback SPA na `index.html` (np. `/auth/callback`);
  nagłówki cache: `apps/admin/CLAUDE.md`.

## Nagłówki bezpieczeństwa

- `docker/security-headers.conf` jest kopiowany do `/etc/nginx/security-headers.conf`. Lista nagłówków i CSP:
  `apps/admin/CLAUDE.md`, „Konfiguracja i obraz produkcyjny”.
- Obraz deweloperski (Vite) nagłówków nie ma; nagłówki i załadowanie panelu bez naruszeń CSP sprawdza test dymny
  chartu (`make -C infra/k8s smoke`, obraz produkcyjny).

## Sentry: jak jest zbudowane

- `readSentryConfig` (`src/config`) czyta klucze Sentry tylko z `window.__ADMIN_CONFIG__`: w `vite dev` Sentry nie
  działa (pusty `config.js`, `import.meta.env` nie jest czytany).
- `buildSentryOptions` (`src/observability/options.ts`): `sendDefaultPii` nie istnieje w tej wersji SDK, odpowiada
  mu `dataCollection`. Transakcja powstaje na stronę albo nawigację; `browserTracingIntegration({ router })` daje
  transakcje nawigacji.
- `tracePropagationTargets` to wyrażenie zakotwiczone na adresie z `VITE_API_URL`, bo cel tekstowy SDK pasuje
  w dowolnym miejscu adresu. CORS api dopuszcza nagłówki `sentry-trace` i `baggage`.
- `setSentryUser` bez zainicjowanego SDK nic nie robi.
- Co filtr (`src/observability/filter.ts`, `filterEvent` i `filterBreadcrumb`) usuwa i maskuje, opisuje komentarz na
  początku tego pliku.

## Mapy źródeł

- `sentrySourceMaps` w `vite.config.ts` (test `tests/vite-config.test.ts`; spec: P3, D10): wtyczka
  `@sentry/vite-plugin` (zależność deweloperska) jest dodawana do `plugins` tylko przy `SENTRY_UPLOAD=true`
  w budowaniu `prod`. Wtedy build zapisuje mapy „hidden” (bez komentarza `sourceMappingURL` w bundlu), wtyczka
  wysyła je dopasowane przez debug ID (bez tworzenia release'u) i usuwa (`deleteSourcemapsAfterUpload`,
  `filesToDeleteAfterUpload`).
- Telemetria wtyczki wyłączona (`telemetry: false`), telemetria CLI Sentry pod nią przez
  `ENV SENTRY_CLI_NO_TELEMETRY=1` w etapie `build`.
- Flaga i `SENTRY_ORG`, `SENTRY_PROJECT` to `ARG` etapu `build` (domyślnie `false`, puste). Token, błąd wysyłki
  i zachowanie bez flagi: `apps/admin/CLAUDE.md`, „Sentry”.

## Testy Sentry

- Pliki: `tests/sentryFilter.test.ts`, `tests/sentry.test.ts`, `tests/sentryTracing.test.ts`, `tests/config.test.ts`,
  `tests/vite-config.test.ts` (konfiguracja wysyłki map).
- Prawdziwe SDK z fałszywym DSN i transportem testowym zbierającym koperty (opcja `transport` w trzecim argumencie
  `initSentry`).
- SDK opakowuje `fetch`, `history`, `console` i `window.onerror` raz na stronę, więc `fetch` testu jest podmieniony
  raz przed pierwszym `init` (`vi.stubGlobal`), a testy śladów są w osobnym pliku z jednym klientem (próbkowanie 1).
- Nawigacje routera z `code`, `state` i `q` w `sentryTracing.test.ts` idą na fałszywych zegarach, bo spany nawigacji
  kończą się po bezczynności.
- Czyszczenie po teście: tylko zakres izolacji (`getIsolationScope().setUser(null)`), bo użytkownik „wyczyszczony”
  na bieżącym zakresie nadpisuje id w kolejnych zdarzeniach.
