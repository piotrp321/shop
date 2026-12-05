# PERF-6: mieszanka wyszukiwania, 64 wątki PHP, wyścig ISR i 2 h stabilności (2026-12-05)

Rewizja: obrazy API i sklepu `79c3586f` (gałąź `perf/perf6-stability`). Linia bazowa:
`docs/reports/perf-6-batching-2026-12-04.md`.

**Warunki pomiaru:**

- lokalny stos `perf-server`, dane profilu `server` (10 mln produktów), ten sam indeks co w linii bazowej
  (`products_20261204092150068_b36a05`, `document_version` 2);
- obrazy `prod`, API i sklep na 8 vCPU (cpuset 0–7), 4 repliki sklepu, 4 repliki `worker-notifications`, FrankenPHP
  w trybie worker;
- scenariusz `load/` w profilu `capacity` z nową mieszanką wyszukiwania (niżej).

Host był współdzielony ze stosami innych sesji (load average 10–15), więc wszystkie czasy są **porównawcze**.

## Co się zmieniło

1. **Scenariusz `load/`** (`load/lib/mix.js`):
   - frazy: popularne 60%, rzadkie 25%, z literówką 10%, bez wyników 5%;
   - kategorie według poziomu drzewa: korzenie 20%, środek 30%, liście 50%;
   - strony: pierwsza 70%, 2–5 20%, głęboka (od 20 do końca okna wyników) 10%;
   - listing API z 24 albo 48 wynikami na stronę, wyszukiwanie z filtrem łączy 1–3 filtry;
   - kolumna `cache hit`: udział odpowiedzi 200 z `HIT` albo `STALE` w `x-nextjs-cache` lub `x-cache`.
2. **Wyścig ISR** (`apps/store/cache-handler.mjs`): wpis zapisany w ciągu 2 s po rewalidacji jego tagu jest
   chybieniem (niżej).
3. **Kolejka `failed`**: usunięte 2210 wiadomości z lokalnych testów z 1–4.12 (2206 to „Could not resolve host: store”
   przy wyłączonym sklepie, 2 to stary mapping indeksu, 1 to zerwane połączenie).

## Nowa mieszanka a odmowy wyszukiwania

Przebieg A (kroki 1,0 / 1,25 / 1,5 po 120 s, browse, api_listing, checkout, zimny Redis sklepu), 32 wątki i 16 slotów,
dwa powtórzenia:

| | Przy kroku 1,0 i 1,5 (linia bazowa, stara mieszanka) | Nowa mieszanka |
|---|---|---|
| api_listing 5xx (`no_slot`) | 1,15% | 13,3% / 16,9% |
| category p99 | – | 1482 / 1623 ms |
| search p99, z filtrem p99 | 414, 543 ms | 1349 / 1460, 1606 / 1950 ms |
| złożenie zamówienia p99 | 222 ms | 531 / 502 ms |
| CPU Elasticsearcha | 1,19 rdzenia | 1,93 / 2,02 rdzenia |
| trafienia cache: category, search, search_filtered, product | – | 44%, 40–41%, 2%, 7% |

Rzadkie frazy, literówki, głębokie strony i kombinacje filtrów chybiają cache i trafiają do Elasticsearcha. Przy kroku
1,0 i zimnym cache W1 (p99 1000 ms) nie jest spełnione na stronach kategorii i wyszukiwania, a odmowy wyszukiwania
panelu są kilkanaście razy częstsze niż przy starej mieszance. Zgodnie z decyzją właściciela Elasticsearch nie był
zmieniany: to materiał do osobnego audytu.

## 64 wątki PHP i 32 sloty a 32 i 16

Przebieg A naprzemiennie, dwa razy na konfigurację, obrazy tej samej rewizji. Konfiguracja 64/32 przez osobny plik
Caddy (`num 64`) i `SEARCH_SLOTS=32`, bez zmian w repozytorium.

| | 32 wątki, 16 slotów | 64 wątki, 32 sloty |
|---|---|---|
| p99 wszystkich, krok 1,0 | 526 / 447 ms | 1112 / 1289 ms |
| p99 wszystkich, krok 1,5 | 1175 / 1243 ms | 1822 / 2721 ms |
| złożenie zamówienia p99 | 531 / 502 ms | 710 / 1212 ms |
| api_listing 5xx (`no_slot`) | 13,3% / 16,9% | 11,2% / 16,2% |
| pominięte iteracje k6 | 0 / 0 | 185 / 1094 |
| pamięć API (maks.) | 369 / 294 MiB | 489 / 563 MiB |
| połączenia PostgreSQL | 51 / 52 | 84 / 84 |
| CPU: Elasticsearch / sklep / API | 1,93–2,02 / 3,2 / 0,79 rdzenia | 2,04–2,20 / 3,2–3,3 / 0,78 rdzenia |

- 64 wątki nie zmniejszają odmów w granicach rozrzutu powtórzeń: wąskim gardłem jest Elasticsearch, nie pula PHP.
- Więcej równoległych zapytań do Elasticsearcha wydłuża czasy wszystkich żądań, także kasy.
- Zostaje 32 wątki i `SEARCH_SLOTS` 16; budżet połączeń PostgreSQL bez zmian.

**Wdrożenia i zalecenia (research):** FrankenPHP domyślnie startuje 2 × liczba CPU wątków i zaleca dobór liczby testem
obciążeniowym, przy `max_threads` × `memory_limit` poniżej pamięci. Publicznych raportów z 64 i więcej wątkami nie
znaleziono; benchmark Syliusa użył 36. Pomiar wyżej jest zgodny z tym zaleceniem.

## Wyścig ISR

Next stempluje wpis ISR czasem zapisu, nie startu renderu. Gdy tag produktu zostanie rewalidowany w trakcie renderu,
wpis z ceną sprzed zmiany ma nowszy czas niż rewalidacja i zostaje do następnej zmiany albo wygaśnięcia
(`revalidate` strony produktu, 1 h). Problem jest znany (vercel/next.js #102542, #100826, #102007, zamknięte bez poprawki);
proponowane rozwiązania to stempel startu renderu albo okno w odczycie.

Zastosowane okno: handler traktuje wpis zapisany nie później niż 2 s (`RENDER_WINDOW_MS`) po rewalidacji tagu jako
chybienie. Render trwa zwykle poniżej sekundy, ale pod przeciążeniem dłużej (p99 żądań 1,2–2,7 s w przebiegu A), więc taki
render nadal może zostawić starą stronę. Koszt: tag rewalidowany częściej niż co 2 s nie zostawia strony w cache.
W W14 (35 zmian cen i stanów/s na puli ok. 160 produktów) trafienia stron produktów wyniosły 11,8%, a W16 p95 8,1 s,
jak w linii bazowej.

## W14: 2 h przy 0,7 profilu

Wszystkie scenariusze (browse, api_listing z tokenem, checkout, writes, freshness), krok 0,7, 7200 s, start 22:51.

| | Wynik |
|---|---|
| żądania | 3 783 348 (525/s), 5xx 0,01% |
| browse p99, category p99, search p99, z filtrem p99 | 137, 260, 213, 506 ms |
| api_listing p99, odmowy `no_slot` | 345 ms, 0,27% (1212 w 2 h) |
| koszyk p99, złożenie zamówienia p99 | 77 ms, 74 ms |
| zamówienia | 100 794 (14,0/s), 0 × 409, 0 × 429 |
| zapisy p99 | 18 ms |
| świeżość: sondy, p50 / p95 / p99 | 1413; 5,1 / 8,1 / 8,2 s; 28 nierozstrzygniętych |
| pominięte iteracje | checkout 5, pozostałe 0 |
| trafienia cache: browse, category, search, product | 29,9%, 36,8%, 34,7%, 11,8% |

**Próbki co minutę (115):**

- restarty i OOM: 0;
- `failed`: 0 przez cały przebieg;
- zaległość: `events` maks. 137, `notifications` maks. 69, bez trendu;
- pamięć API ok. 320 MiB od 15. minuty do końca;
- pamięć replik sklepu: 230–235 MiB po 15 minutach, 270–285 MiB na końcu (wzrost ok. 20 MiB/h, w ostatnich 30 minutach
  niejednostajny);
- Varnish rośnie wraz z wypełnianiem cache: 197 → 394 MiB;
- baza: 84,2 → 84,8 GB (zamówienia i ruchy magazynowe przebiegu);
- połączenia PostgreSQL: 51.

Czasów nie próbkowałem w oknach, więc „bez trendu” dotyczy pamięci, kolejek i błędów. Wzrost pamięci sklepu
wymaga dłuższego przebiegu, żeby odróżnić wyciek od wypełniania pamięci podręcznych Node.

**E-maile** (zamówienia z W14):

| Rodzaj | Liczba | Wysłane | Czas od złożenia: p50 / p95 / maks. |
|---|---|---|---|
| potwierdzenie | 100 794 | 100 794 | 1 / 2 / 3 s |
| anulowanie nieopłaconego | 71 933 | 71 933 | 2102 / 2103 / 2103 s (termin płatności) |

**W13 po W14:**

| Kontrola | Wynik |
|---|---|
| stan zgodny z ostatnim ruchem (warianty zmienione w przebiegu) | 0 rozbieżności |
| podwójne zamówienia, podwójne płatności | 0 / 0 |
| suma zamówienia = suma linii + dostawa; netto + VAT = brutto | 100 794 zamówień: różnica 0 albo 19,99 zł; 0 |
| indeks zgodny z bazą: ceny brutto wariantów 159 produktów zmienionych w przebiegu | brakujące 0, różnice 0 |
| `failed` | 0 |

## Research do decyzji (bez implementacji)

**Drzewo kategorii w pamięci PHP.** Dziś drzewo nie jest cache'owane: listing i drzewo kategorii czytają je przy
każdym chybieniu Varnisha jednym zapytaniem SQL (ok. 1,5 ms). Pamięć procesu w trybie worker FrankenPHP jest
osobna dla każdego wątku, więc unieważnienie po zmianie drzewa musiałoby dotrzeć do każdego wątku każdego poda;
w praktyce zostaje krótki TTL. Symfony zaleca do takich danych pulę cache (np. Redis albo APCu), a wzorzec
„w pamięci workera” stosuje się do danych niezmiennych w czasie życia procesu. Zysk to ok. 1,5 ms na chybienie wobec
100–300 ms Elasticsearcha. Rekomendacja: nie wdrażać teraz.

**Varnish grace.** API nie ustawia `beresp.grace` (domyślnie 10 s, `keep` 0). Unieważnianie po tagach (xkey) jest
twarde, więc grace nie przedłuża życia wpisu po zmianie ceny: twardy purge usuwa wpis razem z grace. Grace działa
tylko przy wygaśnięciu TTL (odpowiedź z cache, odświeżenie w tle) i przy niedostępnym backendzie. Wzorzec z
dokumentacji Varnisha: `beresp.grace` rzędu minut i `req.grace` 10 s przy zdrowym backendzie. Miękki purge (soft) dla
cen pokazywałby starą cenę jeszcze przez okres grace, więc dla cen nie jest zalecany. Rekomendacja: grace przy
wygaśnięciu po audycie Elasticsearcha, z pomiarem trafień.

## Status wymagań na tej rewizji (lokalnie, porównawczo)

| Wymaganie | Status | Podstawa |
|---|---|---|
| W1, W5, W6 | przy 0,7 w normie; przy 1,0 z nową mieszanką i zimnym cache W1 niespełnione (p99 kategorii i wyszukiwania 1,3–1,6 s) | W14, A |
| W9 (30 zimnych listingów/s) | niespełnione z nową mieszanką: 13–17% odmów `no_slot` przy 1,0 | A; ograniczeniem jest Elasticsearch |
| W11 | spełnione w linii bazowej (C: 20/s z zapisami i panelem); W14 przy 0,7: 14/s bez błędów | – |
| W13 | spełnione, `failed` 0 | W14 |
| W14 | spełnione dla błędów, restartów, OOM, kolejek i pamięci API; wzrost pamięci sklepu ok. 20 MiB/h do wyjaśnienia | W14 |
| W16 | spełnione: p95 8,1 s, p99 8,2 s | W14 |
| W17 | spełnione: e-mail potwierdzenia maks. 3 s | W14 |
