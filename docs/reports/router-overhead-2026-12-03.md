# Narzut renderu: App Router, Pages Router i React SSR

- Rewizja: `f919d3ad` (develop z łatką Next.js z #1128), Next.js 16.4.6, React z `apps/store/package-lock.json`.
- Kod eksperymentu: gałąź `exp/router-overhead` (commit `807442db`). Tymczasowe trasy `/exp-app`, `/exp-pages`,
  `/api/exp-react`, dane w `src/exp/data.json`. Gałąź nie wchodzi do `develop`.
- Pomiar lokalny (Mac, Docker 16 CPU) na obciążonym hoście: inne stosy zajmowały ok. 880% z 1600% CPU. Czasy są więc
  porównawcze. Najpewniejszą miarą jest CPU na żądanie z cgroup kontenera.
- Decyzja właściciela (2026-12-03): sklep zostaje na App Routerze, bez migracji frontendu.

## Metoda

- Ten sam listing kategorii „Bieganie”: 24 produkty z ofertami i drzewo kategorii, pobrane raz z lokalnego API.
  Dane są w pamięci, bez API i Elasticsearch.
- Te same komponenty: `SiteHeader`, `CatalogListing`, `SiteFooter`, `SiteSwitchesProvider`.
- Warianty:
  - **App Router:** strona `force-dynamic` z `app/layout.tsx`; drzewo menu pochodzi z pamięci.
  - **Pages Router:** `getServerSideProps` i `_app` z tym samym CSS i fontami.
  - **React:** `renderToString` w trasie API tego samego serwera. Konteksty `next/navigation` są zastąpione atrapami.
    Wysyła sam HTML, bez skryptów i danych hydratacji, więc jest punktem odniesienia, a nie alternatywą.
- Warunki dla wszystkich wariantów:
  - obraz produkcyjny standalone (`docker build --target prod`);
  - bez cache HTML (`Cache-Control: no-store`), kompresja gzip Next w każdym wariancie.
- Przebieg każdego wariantu: świeży kontener `--cpus=1`, rozgrzewka 15 s przy 8 VU, potem 20 s przy 1 VU i 30 s przy
  8 VU (k6 2.3.0, `Accept-Encoding: gzip`).
- CPU na żądanie to `cpu.stat usage_usec` cgroup w fazie 8 VU, podzielone przez liczbę żądań. Pamięć to
  `memory.current` i `memory.peak` cgroup.
- 3 rundy, warianty na zmianę. W tabeli mediana; 0 błędów.

## Wyniki

| | App Router | Pages Router | React `renderToString` |
|---|---|---|---|
| CPU na żądanie | 9,2 ms | 6,4 ms | 2,2 ms |
| żądania/s (1 CPU, 8 VU) | 109 | 157 | 450 |
| p50 / p95, 1 VU | 8,8 / 19,5 ms | 5,8 / 12,7 ms | 2,2 / 4,0 ms |
| p50 / p95, 8 VU | 73 / 104 ms | 51 / 75 ms | 13 / 40 ms |
| pamięć po przebiegu / szczyt | 402 / 438 MB | 441 / 461 MB | 303 / 359 MB |
| odpowiedź gzip / bez kompresji | 27,7 / 248 KB | 24,1 / 209 KB | 8,0 / 109 KB |

CPU na żądanie w kolejnych rundach:

| Wariant | Runda 1 | Runda 2 | Runda 3 |
|---|---|---|---|
| App | 9,7 ms | 9,2 ms | 8,5 ms |
| Pages | 8,9 ms | 6,4 ms | 6,1 ms |
| React | 3,4 ms | 2,2 ms | 2,2 ms |

## Wnioski

- App Router kosztuje ok. 2,8 ms CPU na render tego listingu więcej niż Pages Router (+45%). Był droższy w każdej
  rundzie. Narzut pochodzi z dwóch źródeł:
  - render RSC i SSR z jego wyniku;
  - ładunek Flight w HTML: +39 KB bez kompresji, +3,6 KB gzip.
- Render listingu to ok. 9 ms CPU na żądanie, a listing na worf.pl miał p50 326 ms (pomiar `c663291f`). Sam render nie
  jest więc głównym kosztem strony. Przy nasyceniu CPU węzła różnica przekłada się na przepustowość jednej repliki
  (109 wobec 157 żądań/s na rdzeń).
- `renderToString` bez hydratacji jest 3–4 razy tańszy, ale strona nie byłaby interaktywna.
- Wynik dotyczy tego jednego listingu, bez pobierania danych, metadanych i cache. Nie jest pomiarem serwera.

## Odtworzenie

Na gałęzi `exp/router-overhead`:

1. `docker build --target prod -t shop-exp-router:tmp apps/store`.
2. Kontener z `EXP_MEMORY=1` i `STORE_URL`, a obok k6 w tej samej sieci Dockera.
3. Surowe wyniki leżą poza repo, w `shop-audits/perf-raw-2026-12-03/router-overhead/`.
