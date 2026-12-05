# PERF-6: cache sklepu po tagach, paczki zdarzeń, 32 wątki i 16 slotów wyszukiwania (2026-12-04)

Rewizja: obraz API `c7d8644c`, obraz sklepu `eeff3bf7` (gałąź `perf/perf6-cache-batching`). Późniejszy commit
`95b314ad` zmienia tylko ścieżkę błędu trwałego indeksu, której pomiar nie wywołuje. Linia bazowa („przed”):
`docs/reports/perf-6-verification-2026-12-04.md`, rewizja `220fc20d`.

**Warunki pomiaru:**

- lokalny stos `perf-server`, dane profilu `server` (10 mln produktów);
- indeks `products_20261204092150068_b36a05`, `document_version` 2, `definition_hash` `86ed0c42…a0bc`, zgodny
  z kodem;
- obrazy `prod`, API i sklep na 8 vCPU (cpuset 0–7), 4 repliki sklepu, 4 repliki `worker-notifications`, FrankenPHP
  w trybie worker;
- scenariusz `load/` w profilu `capacity`, ta sama rewizja narzędzia co w linii bazowej.

Host był współdzielony ze stosami innych sesji. Load average hosta wynosił 5–10 w przebiegach „po” i 9–14
w przebiegach „przed”, więc wszystkie czasy są **porównawcze**. Zmiany strukturalne (świeżość, zaległość kolejek,
409) nie zależą od obciążenia hosta.

## Co się zmieniło

1. **Cache sklepu.**
   - Handler Next.js zapisuje czas rewalidacji każdego tagu w jednym hashu Redisa (`HSETEX`, TTL pola równy
     maksymalnemu wiekowi wpisu).
   - Odczyt wpisu porównuje jego czas z czasami jego tagów (`HMGET`).
   - Rewalidacja to jedno polecenie, bez skanowania wpisów i bez indeksu tag → klucze.
   - Tagi to `product-<id>`, takie same jak tagi Symfony i Varnisha.
2. **Paczki zdarzeń cen i stanów.**
   - Natywny `BatchHandlerInterface` Messengera: do 100 zdarzeń, najstarsze czeka najwyżej 1 s.
   - Deduplikacja produktów i tagów, jeden odczyt wariantów z PostgreSQL, zapis do Elasticsearcha przez `_bulk`
     i unieważnienie tagów częściami po 100.
   - Outbox bez zmian.
3. **Zasoby.**
   - 32 wątki PHP i `SEARCH_SLOTS` 16.
   - 4 repliki `worker-notifications`.
   - `max_connections` PostgreSQL 150; budżet połączeń: API 32, w trakcie wdrożenia 2 × 32, razem 111 ze 150.

## Paczka 100 a 200

Pomiar polegał na zatrzymaniu `worker`, wygenerowaniu 240 s zapisów (50/s) i ponownym uruchomieniu workera.

| Paczka | Zaległość `events` | Po 6 s | Po 12 s |
|---|---|---|---|
| 100 | 5989 | 38 | 0 |
| 200 | 6079 | 35 | 0 |

- Oba rozmiary opróżniają zaległość z prędkością co najmniej 500 zdarzeń/s. Wcześniej 1 replika robiła 14–16
  zdarzeń/s.
- Przy próbkowaniu co 6 s rozmiary się nie różnią, więc zostaje 100 (mniejsza paczka do ponowienia po błędzie).
- 18 tys. zapisów dało tylko ok. 6 tys. zdarzeń w `events`. Prawdopodobnie relay outboxa nie nadąża w trakcie
  zapisów. To hipoteza, niesprawdzona zmianą jednego czynnika.

## Przebieg A: pojemność 1,0 / 1,25 / 1,5

Przebieg po 120 s na krok (browse, api_listing, checkout), z zimnym Redisem sklepu. Porównanie z `SEARCH_SLOTS` 16
przy 16 wątkach z linii bazowej.

| | Przed (16 wątków, 16 slotów) | Po (32 wątki, 16 slotów) |
|---|---|---|
| p99 wszystkich na krokach 1 / 1,25 / 1,5 | 165 / 166 / 679 ms | 523 / 96 / 229 ms |
| browse p99 | 380 ms | 235 ms |
| wyszukiwanie p99, z filtrem p99 | 712, 865 ms | 414, 543 ms |
| złożenie zamówienia p99 | 845 ms | 222 ms |
| api_listing p99, odmowy `no_slot` | 668 ms, 0,01% | 220 ms, 1,15% |
| odpowiedzi 409 (koszyk, kasa) | 790 | 0 |
| CPU: sklep / Elasticsearch / API | 2,29 / 1,80 / 0,74 rdzenia | 2,19 / 1,19 / 0,74 rdzenia |

- Krok 1 „po” ma wyższe p99, bo przebieg startuje na świeżo odtworzonych kontenerach i pustym Redisie sklepu.
- Kasa przy kroku 1,5 ma p99 222 ms zamiast 845 ms, więc 32 wątki przywracają jej izolację od wyszukiwania (R1:
  16 slotów + reszta puli zostawia ok. 10 wątków na koszyk i kasę).
- Pamięć API pod obciążeniem: ok. 300 MiB z limitu 2 GiB.

## Przebieg B: kasa przy 20 i 40 zamówieniach/s

Przebieg po 180 s na krok, tylko scenariusz checkout. Pula wariantów scenariusza ma uzupełniony stan, bez ponownego
generowania danych.

| Krok | Zamówienia/s | p99 żądań kroku | 409 |
|---|---|---|---|
| 1 | 20 | 28 ms | 0 |
| 2 | 40 | 25 ms | 0 |

- W całym przebiegu: 10 699 zamówień, p99 złożenia 31 ms, p99 koszyka przed kasą 17 ms, 0 błędów, 0 odmów zapisu.

## Przebieg C: 30 minut, wszystkie scenariusze

Przebieg w profilu `capacity` przy kroku 1,0: browse, api_listing (panel, z tokenem), checkout, writes (50 zmian
cen i stanów/s) i freshness.

| | Przed (8 slotów, 16 wątków) | Po |
|---|---|---|
| browse p99 | 226 ms | 120 ms |
| wyszukiwanie p99, z filtrem p99 | 416, 465 ms | 337, 411 ms |
| api_listing p99, odmowy `no_slot` | 261 ms, 2,26% | 285 ms, 0,54% |
| złożenie zamówienia p99 | 121 ms | 147 ms |
| zamówienia | 24 706 (13,7/s), 11 293 × 409 | 35 988 (20,0/s), 0 × 409 |
| zapisy p99 | 24 ms | 26 ms |
| świeżość: sondy, p50 / p95 / p99 | 115; 15,2 / 81,9 / 89,4 s | 347; 5,1 / 8,1 / 8,2 s |
| sondy nierozstrzygnięte | 236 | 14 |
| maks. zaległość `events` / `notifications` | 70 274 / 16 035 | 132 / 58 |
| CPU: sklep / Elasticsearch / API | 2,81 / 1,46 / 0,70 rdzenia | 1,82 / 1,45 / 0,73 rdzenia |

**Odmowy `no_slot`:**

- Połowa z 870 odmów (436) przypada na pierwsze 2 minuty, przy zimnym cache.
- Potem jest ich ok. 15 na minutę, przy ok. 1800 zapytaniach api_listing na minutę.
- Wszystkie dotyczą powierzchni `listing`.

**Świeżość:** mediana 5 s przy paczce czekającej najwyżej 1 s. Większość czasu przypada więc poza handlerem paczki
(relay outboxa, odświeżanie indeksu). To obserwacja; przyczyny nie rozdzielałem.

**E-maile** (`ordering_order_notification`, zamówienia złożone w przebiegu C):

| Rodzaj | Liczba | Wysłane | Czas od złożenia: p50 / p95 / maks. |
|---|---|---|---|
| potwierdzenie | 36 393 | 36 393 | 1 / 2 / 3 s |
| anulowanie nieopłaconego | 2 582 | 2 582 | 2102 / 2103 / 2103 s (termin płatności) |

## Symfony Mailer

Połączenie SMTP jest utrzymywane między wiadomościami, więc zmiana nie jest potrzebna:

- `SmtpTransport` zamyka połączenie dopiero po `restart_threshold` (100 wiadomości) albo po bezczynności dłuższej niż
  `ping_threshold` (100 s, wtedy najpierw `NOOP`);
- reset usług workera Messengera (`kernel.reset`) nie zamyka transportu, bo ma `on_shutdown=only`.

## W13 po przebiegach

| Kontrola | Wynik |
|---|---|
| stan zgodny z ostatnim ruchem (warianty zmienione w przebiegach) | 0 rozbieżności |
| podwójne zamówienia (klucz idempotencji), podwójne płatności | 0 / 0 |
| suma zamówienia = suma linii + dostawa; netto + VAT = brutto | 55 637 zamówień: różnica 0 albo 19,99 zł (dostawa płatna); 0 |
| indeks zgodny z bazą: ceny brutto wariantów 224 produktów zmienionych w przebiegach | brakujące 0, różnice 0 |
| `failed` | 2210 przed i po: bez przyrostu (stare wiadomości sprzed tego pomiaru) |

## Wyszukiwarka: koszt operacji

Pomiar: Symfony Profiler, SPX i Profile API Elasticsearcha na pojedynczych żądaniach, z hostem pod obciążeniem innych
sesji. Wyniki porównawcze.

**Koszt warstw:**

- Trafienie Varnisha: 0,5 ms.
- Chybienie: 3–370 ms, prawie w całości po stronie Elasticsearcha.
  - PHP zajmuje 2,4–4 ms, w tym jedno zapytanie SQL (drzewo kategorii, ok. 1,5 ms).

**Najdroższe operacje:**

- Fraza bez request cache Elasticsearcha: 170–330 ms, z czego `track_total_hits` ok. 70 ms.
- Głęboka strona: do 268 ms dla całego katalogu przy stronie 416.
- Zimne fasety całego katalogu: 330 ms.

**Luki scenariusza `load/`:**

- frazy losowane równomiernie, więc za dużo rzadkich;
- brak literówek i fraz bez trafień;
- kategorie bez podziału według rozmiaru;
- najwyżej jedna opcja filtra;
- brak głębokich stron i `perPage=48`;
- brak pomiaru trafień cache (`X-Cache`);
- `api_listing` omija Varnisha z założenia (lista panelu).

Zimny i ciepły cache są pokryte tylko przez start przebiegu z pustym Redisem sklepu.

**Propozycje do decyzji właściciela (niewdrożone):**

1. Drzewo kategorii w pamięci procesu: ok. 1,5 ms na chybienie.
2. Okno wyników 10 000 → 1000 (decyzja produktowa): usuwa najdroższe głębokie strony.
3. Fraza: agregacje i liczba wyników osobnym zapytaniem z `request_cache`. Zmiana zapytania, wymaga przeglądu.
4. Limit `track_total_hits` (decyzja produktowa: „ponad N wyników”).
5. `grace` w Varnishu: chybienie przy wygaśnięciu obsługiwane w tle.

## Status wymagań na tej rewizji

| Wymaganie | Status | Podstawa |
|---|---|---|
| W1, W5, W6 (czasy przy kroku 1,0) | w normie | przebieg C, porównawczy |
| W9 (30 zimnych listingów/s, 30 min) | niepotwierdzone: 0,54% odmów `no_slot` | C; połowa odmów w pierwszych 2 minutach |
| W11 (20 zamówień/s z zapisami 50/s i panelem) | spełnione w przebiegu porównawczym | C: 20,0/s, 0 × 409; B: 40/s bez błędów |
| W13 | spełnione poza `failed` = 0 | 2210 starych wiadomości, bez przyrostu |
| W14 (2 h) | nie mierzone | – |
| W16 (p95 ≤ 10 s, p99 ≤ 60 s) | spełnione w przebiegu porównawczym | p95 8,1 s, p99 8,2 s; 14 z 347 sond nierozstrzygniętych |
| W17 (e-mail w 60 s) | spełnione w przebiegu porównawczym (Mailpit) | potwierdzenia p95 2 s, maks. 3 s |
