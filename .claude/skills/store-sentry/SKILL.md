---
name: store-sentry
description: "Sentry w sklepie (Next.js): inicjalizacja serwera, powody ustawień trace'ów (`ignoreTransactions`, `traceLifecycle`, cele propagacji, odcinanie przychodzących nagłówków), przebieg wysyłki map źródeł w buildzie obrazu `prod`, testy bez konta Sentry. Użyj przy zmianie `src/observability/`, `instrumentation.ts`, `next.config.ts` (Sentry, mapy źródeł), etapu `build` w `apps/store/Dockerfile` i testów Sentry."
---

# Sentry w sklepie

Zasady (co jest zdarzeniem, trace'y, przeglądarka, filtr i maski, warunki buildu z mapami źródeł, sekret tokenu,
brak `.map` w obrazie) są w `apps/store/CLAUDE.md`, „Sentry”; tu ich nie powtarzamy. Specyfikacja:
`docs/features/sentry/spec.md` (P3, P4, D4, D7, D8, D10). Tu są mechanizmy i powody.

## Serwer

- `register` w `instrumentation.ts` (tylko runtime `nodejs`) uruchamia `initServerSentry` (`src/observability/server.ts`);
  `onRequestError` woła `captureRequestError` z SDK.
- Favicon wycina `ignoreTransactions` (spec P4), bo `GET /favicon.ico` to sonda gotowości Kubernetesa i healthcheck
  compose co 5 s.
- Jedną transakcję na żądanie daje `traceLifecycle: "static"`. Domyślne w tej wersji SDK strumieniowanie pojedynczych
  spanów omija `beforeSendTransaction`, czyli filtr; nie zmieniaj tej opcji bez sprawdzenia, że filtr nadal działa.
- Cele propagacji to `apiPropagationTargets`: wyrażenia zakotwiczone, bo cel tekstowy SDK pasuje w dowolnym miejscu
  adresu.
- Nagłówki przychodzących trace'ów są usuwane przy `http.server.request.start` (`node:diagnostics_channel`
  w `src/observability/server.ts`), czyli przed SDK i Next.js.

## Przebieg wysyłki map źródeł

Kod: `sentryBuildOptions` i `withSourceMaps` w `next.config.ts`.

- Przy `SENTRY_UPLOAD=true` w budowaniu `prod` (Turbopack) build zapisuje mapy przeglądarki i debug ID
  (`productionBrowserSourceMaps`, `turbopack.debugIds`), a hook `compiler.runAfterProductionCompile` z `@sentry/nextjs`
  wysyła mapy serwera i przeglądarki dopasowane przez debug ID, bez tworzenia release'u.
- Hook usuwa mapy z `.next/static` (`deleteSourcemapsAfterUpload`, domyślne usuwanie Turbopacka) i zdejmuje komentarze
  `sourceMappingURL`. `filesToDeleteAfterUpload` nie jest używane: hook działa przed śladami tras i kopiowaniem
  `standalone`, a usunięte wcześniej mapy serwera mogłyby je zepsuć.
- `withSentryConfig` (`@sentry/nextjs/config`) jest ładowany tylko przy wysyłce, bo ciągnie SDK Node.js do każdego
  procesu czytającego config, i działa na kopii configu.
- Dockerfile: flaga, organizacja i projekt to `ARG` etapu `build` (przed budowaniem, więc w kluczu cache).

## Testy

- `src/observability/*.test.ts`, `tests/instrumentation.test.ts`, `tests/sentry-lazy.test.ts`,
  `tests/sentry-source-maps.test.ts` (konfiguracja map źródeł), `app/error.test.tsx`.
- Test serwera uruchamia `register` z fałszywym DSN wskazującym lokalny serwer, który zbiera koperty, i z lokalnymi
  atrapami API i Keycloaka.
- Test przeglądarki działa na buildzie przeglądarkowym `@sentry/nextjs` z transportem testowym. Vitest bierze inaczej
  build serwerowy, dlatego `vitest.config.ts` przetwarza pakiet przez Vite.
