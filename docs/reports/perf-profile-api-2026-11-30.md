# Profil żądań API przed PERF-4 wariant A (2026-11-30)

Cel: rzeczywiste hotspoty reprezentatywnych żądań API przed implementacją wariantu A PERF-4 (trwałe połączenie PDO,
`docs/features/api-runtime/spec.md`) i ocena, czy zmieniają zasadność epików programu PERF.

## Metoda

- **Rewizja:** obraz `prod` gałęzi #992 `6eea19c3`, czyli `main` `a29e291f` plus jedno trwałe połączenie Redisa
  limiterów. Dziś #992 jest na `main`. Zmiana dotyczy tylko tras z limitem (tworzenie koszyka, dodanie do koszyka,
  zamówienie; kubełek `redis` niżej, ok. 0,8 ms). FrankenPHP 1.13.6 w trybie klasycznym (ZTS, 16 wątków),
  PHP 8.5.13, `APP_ENV=prod`.
- **Profiler:** SPX 0.4.22 z obrazu deweloperskiego dołożony do obrazu `prod` (`measurement/Containerfile`), raport
  `full`, metryki `wt,ct,io,zm`. SPX jest jedynym profilerem projektu i działa z ZTS i FrankenPHP, więc nie
  szukaliśmy innego narzędzia.
- **Dane:** istniejący lokalny profil `server` (stos `perf-server`, 10 mln produktów), bez generowania danych.
- **Ruch:** `measurement/drive.py`, jeden klient sekwencyjnie, w sieci stosu, 8 scenariuszy na iterację:
  - listing kategorii (24 na stronę);
  - strona produktu (`/products/{slug}`);
  - utworzenie koszyka gościa, dodanie pozycji, odczyt koszyka;
  - złożenie zamówienia z `Idempotency-Key`;
  - panel: lista zamówień i lista produktów (25 na stronę, bez filtrów).
- **Przebiegi:** kalibracja bez SPX, 2 × N=100 (`calib.txt`), i przebieg z SPX, N=40, czyli 320 profili.
  - SPX wydłuża czas po stronie klienta ok. 4 razy, więc czasy bezwzględne podajemy z kalibracji.
  - Udziały w czasie żądania liczymy z profili. Suma czasu ściennego SPX na żądanie odpowiada p50 kalibracji.
- **Analiza:** skrypty, bez czytania surowych profili.
  - `fold.py` liczy czas własny funkcji: flame graphy i `top.txt`.
  - `buckets.py` liczy kubełki i czas CPU (`ct`): `buckets.txt`.
- **Warunki:** host bez innych pomiarów, okno uzgodnione z sesjami PERF-3 i PERF-2B. Pomiar jednego klienta pokazuje
  koszt żądania, nie zachowanie pod obciążeniem. Wynik nie potwierdza żadnego budżetu W1–W20.

## Wyniki

Czas ścienny i CPU na żądanie (SPX) oraz czas własny w kubełkach (ms na żądanie, `buckets.txt`):

| scenariusz | p50 bez SPX | ściana | CPU | połączenie PG | SQL | ES | ORM | Symfony¹ | autoload | aplikacja |
|---|---|---|---|---|---|---|---|---|---|---|
| listing | 23–27 | 24,4 | 12,5 | 4,0 | 1,7 | **9,1** | 2,3 | 3,7 | 0,8 | 1,9 |
| produkt | 10–11 | 10,4 | 6,1 | **4,0** | 2,5 | – | 0,2 | 2,4 | 0,6 | 0,3 |
| koszyk: utworzenie | 10–13 | 11,1 | 6,8 | **4,1** | 1,9 | – | 0,4 | 2,7 | 0,6 | 0,1 |
| koszyk: dodanie | 15–19 | 19,8 | 11,5 | **4,0** | **6,2** | – | 1,3 | 4,8 | 1,3 | 0,7 |
| koszyk: odczyt | 12–14 | 12,9 | 7,4 | **4,0** | 3,8 | – | 0,5 | 2,9 | 0,7 | 0,5 |
| zamówienie | 26–31 | 30,2 | 16,6 | 3,8 | **12,5** | – | 3,6 | 6,4 | 1,3 | 1,1 |
| panel: zamówienia | 11–13 | 11,8 | 7,3 | **4,0** | 2,6 | – | 0,2 | 3,7 | 0,7 | 0,2 |
| panel: produkty | 162–168 | 155,2 | 11,0 | 4,0 | 2,7 | **141,5** | 0,2 | 4,1 | 0,9 | 0,7 |

¹ Kernel, kontener, routing, zdarzenia, serializacja i walidacja, logi (Monolog, Sentry), bezpieczeństwo (JWT).

Różnica czasu ściennego i CPU (czekanie na PostgreSQL, Elasticsearch i Redis) to 38–50% żądania, a na liście
produktów panelu 93%.
Czas CPU PHP wynosi 6–17 ms na żądanie.

Flame graphy czasu własnego: [`flame/`](perf-profile-api-2026-11-30/flame/), po jednym na scenariusz:

- [listing](perf-profile-api-2026-11-30/flame/flame-listing.svg)
- [produkt](perf-profile-api-2026-11-30/flame/flame-product.svg)
- koszyk: [utworzenie](perf-profile-api-2026-11-30/flame/flame-cart_create.svg),
  [dodanie](perf-profile-api-2026-11-30/flame/flame-cart_add.svg),
  [odczyt](perf-profile-api-2026-11-30/flame/flame-cart_read.svg)
- [zamówienie](perf-profile-api-2026-11-30/flame/flame-order.svg)
- panel: [zamówienia](perf-profile-api-2026-11-30/flame/flame-admin_orders.svg),
  [produkty](perf-profile-api-2026-11-30/flame/flame-admin_products.svg)

## Hotspoty

1. **Nawiązanie połączenia PostgreSQL** (`PgSQL\Driver::doConnect`): stałe 3,8–4,1 ms w każdym żądaniu.
   - To 31–38% żądań odczytu (produkt, koszyk, lista zamówień panelu) i 13–20% zapisów.
   - Największy pojedynczy koszt wspólny dla wszystkich ścieżek poza dwoma wyszukiwaniami.
2. **Lista produktów panelu bez filtrów:** 140 ms na żądanie w odpowiedzi Elasticsearcha
   (`ElasticsearchBackofficeProductSource::search`, 99% czasu ES), 90% żądania.
   - p50 162–168 ms przekracza p50 W7 (100 ms) przy jednym kliencie.
   - Profil PHP nie wyjaśnia przyczyny: koszt leży w zapytaniu po stronie Elasticsearcha. To obserwacja; przyczyny
     nie badaliśmy.
3. **Listing:** `multiSearch` Elasticsearcha 8–9 ms (ok. 35%). Hydratacja ORM ok. 2,3 ms.
4. **Złożenie zamówienia:** 12,5 ms SQL (41%), czyli liczba instrukcji w transakcji, i ORM 3,6 ms. Mieści się
   w p50 W6 z dużym zapasem.
5. **Symfony, serializacja, autoload i JWT** razem: 3–8 ms na żądanie.
   - Ładowanie kontenera ok. 0,1 ms, autoload 0,6–1,3 ms, weryfikacja JWT panelu ok. 0,13 ms.
   - Brak pojedynczego hotspotu frameworka. Tryb worker (wariant B PERF-4) usunąłby najwyżej tę część.

## Wpływ na epiki

- **PERF-4 wariant A:** profil go potwierdza.
  - Trwałe PDO usuwa ok. 4 ms z każdego żądania, czyli 30–38% czasu odczytów produktu, koszyka i list panelu.
  - Kolejność bez zmian: wariant A przed rozważaniem trybu worker.
- **Tryb worker (wariant B):** do uzyskania najwyżej 3–8 ms na żądanie (bootstrap frameworka, autoload) przy
  wyższym ryzyku stanu między żądaniami. Profil nie uzasadnia przyspieszenia go.
- **PERF-7 / W7, lista produktów panelu:** 140 ms w Elasticsearchu dla listy bez filtrów przekracza p50 W7. Do
  sprawdzenia, czy to ta sama ścieżka, którą PERF-7 zmierzył jako spełnioną (P1, P2), czy regresja po PERF-2B lub
  PERF-3.
  - Rekomendacja: jedno zapytanie Profile API Elasticsearcha na profilu `server`, bez zmian kodu, w ramach PERF-3
    albo PERF-7.
- **PERF-2 (listing):** 8–9 ms ES przy jednym kliencie; profil nie wskazuje nowego problemu.
- **PERF-8 (zapisy):** koszt zamówienia to głównie liczba instrukcji SQL (12,5 ms), nie CPU PHP. Profil nie zmienia
  zakresu PERF-8.
- **PERF-5, PERF-6:** poza zakresem tego profilu (Next.js, kolejki).
