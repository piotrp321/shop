# Cache HTML sklepu: porównanie A/B/C i rekomendacja (2026-12-07)

Podsumowanie dla właściciela do wyboru wariantu z `docs/features/frontend-cache/spec.md`. Pomiary są w raporcie
`docs/reports/frontend-cache-benchmark-2026-12-07.md` (PR #1251). Implementacja B i C: gałąź `perf/frontend-cache-c`
(mierzony commit `f53ffad7`; poprawki po przeglądzie w `687c8fb0` nie zmieniają ścieżki odczytu). Niczego nie
wdrażano na worf.pl.

## Wyniki w skrócie

Lokalny stos, dane 10 mln produktów. Wartości są porównawcze, z jednego hosta i jednego przebiegu na wariant.

| | A (ISR w Redisie) | B (HTML w Varnishu, bez ISR) | C (HTML w Varnishu + ISR) |
|---|---|---|---|
| CPU sklepu, ms/odsłonę (25 it/s, rozgrzany) | 40,7 | 33,9 | 33,1 |
| HTML p50 / p95 ms | 57 / 292 | 0,8 / 184 | 0,9 / 215 |
| RSC p95 ms | 300 | 208 | 227 |
| p95 na kroku 40 it/s | 1611 | 272 | 597 |
| maks. przepustowość | ok. 40 it/s | ok. 40 it/s | ok. 40 it/s |
| HTML p95 przy 40 zapisach/s | 1039 | 382 | 346 |
| świeżość indeksu p95 przy 40 zapisach/s | 5,6 s | 7,3 s | 12,0 s (do powtórzenia) |
| pamięć cache | Redis 270 MiB + Varnish 230 MiB | Varnish 540 MiB | Varnish 520 MiB + Redis 270 MiB |
| zaległość kolejki `scheduled` | 10 | 10 | 2 |

- Przepustowości nie zmienia żaden wariant: wszystkie kończą się na ok. 40 it/s, bo ogranicza Elasticsearch
  (listingi i wyszukiwanie). Cache HTML daje niższe czasy odpowiedzi, mniej CPU sklepu i duży zapas przed progiem
  saturacji, ale nie podnosi samego progu.
- B i C są wyraźnie lepsze od A pod obciążeniem i przy zapisach. Różnica między B a C mieści się w szumie, z dwoma
  wyjątkami na korzyść B: p95 na kroku 40 it/s (272 wobec 597 ms) i świeżość (C 12 s p95, jeden przebieg).
- RSC bez cache w B nie podnosi CPU sklepu względem C przy 60% nawigacji RSC: ISR w Redisie przy 256 MB i puli
  miliona stron trafia tylko w 44–46% i ciągle wypycha wpisy.
- Zimny start (pusty Varnish) nie daje zysku w żadnym wariancie; po wdrożeniu (purge `catalog`) wszystkie warianty
  zaczynają od zimnego cache.

## Złożoność i kod do usunięcia

| | A | B | C |
|---|---|---|---|
| warstwy cache stron | 1 (ISR) | 1 (Varnish) | 2 (Varnish + ISR) |
| usługi | `redis-cache` | bez `redis-cache` | `redis-cache` |
| unieważnianie | ISR | Varnish (xkey) + grupowanie listingów | Varnish + ISR + grupowanie listingów |
| nowy kod (B/C) | — | VCL stron, tag w `proxy.ts`, w API ok. 450 wierszy (klucze stron, `ListingPurges`, drugi PURGE) | jak B |

B pozwala usunąć (etap 4 planu):

- `apps/store/cache-handler.mjs` (280 wierszy), jego testy (`cache-handler*.test.ts`, `isr-cache.test.ts`)
  i `scripts/check-isr-memory-cache.mjs` (179) z celem `check-isr-memory-cache` i jobem `store-checks`;
- usługę `redis-cache` w compose i chartcie (`templates/redis-cache.yaml`, NetworkPolicy, test charta);
- łatkę `patches/next+16.5.0.patch` (dotyczy tylko zapisu ISR z własnym handlerem);
- trasę `POST /api/revalidate`, `STORE_REVALIDATE_SECRET` i część rewalidacji w `HttpStorefrontCache`
  (zostaje PURGE Varnisha);
- zasady i sekcje dokumentacji o cache ISR (`apps/store/CLAUDE.md`, skill `store-caching`,
  `docs/features/product-page/spec.md`, „Cache ISR”).

Zostają w B trasy `app/listing-cache/` i przepisanie w `proxy.ts` (203 + 29 wierszy): Varnish zapisuje tylko odpowiedź
z `x-nextjs-cache`, a ten nagłówek daje statyczna trasa listingu. Usunięcie ich wymagałoby innego sygnału „render
cache'owalny” ze sklepu; to decyzja na etap 4, nie warunek wyboru.

C nie pozwala usunąć niczego: dokłada Varnish do istniejącego ISR, więc ma najwięcej ruchomych części (dwie warstwy,
kolejność PURGE i rewalidacji, drugi PURGE z rewalidacją).

## Rekomendacja: wariant B

1. Daje te same zyski co C (CPU sklepu, czasy odpowiedzi, odporność przy zapisach), a pod obciążeniem bliskim progu
   wypada najlepiej.
2. Jest najprostszy: jedna warstwa cache stron zamiast dwóch, bez `redis-cache`, bez własnego handlera ISR, łatki
   Next.js i rewalidacji w sklepie. Kod z B i C (VCL, tagi, grupowanie listingów) zostaje, a znika cała warstwa ISR.
3. Nawigacja RSC zawsze renderuje się świeżo, więc nie ma rozjazdu HTML i RSC (w C RSC może pochodzić ze starszego
   wpisu ISR niż HTML).

Ryzyko B: każda nawigacja RSC to render w sklepie i odczyt API (przez Varnish API). Przy ruchu z dużym udziałem
nawigacji klienta sklep skaluje się replikami; przy 60% RSC zmierzone CPU nie było wyższe niż w C.

Warunki przed wdrożeniem B (etap 4 planu, osobny PR):

- powtórzyć świeżość przy zapisach (2–3 przebiegi B i C) i zmierzyć świeżość samych stron HTML (produkt ok. 3 s,
  listing ok. 33 s zmierzone tylko ręcznie na małym stosie);
- przebudować indeks `perf-server` do wersji dokumentu 3 przed kolejnymi pomiarami;
- port PURGE z NetworkPolicy, ingress stron przez Varnish, chart zgodny z compose;
- zmiana wymagań W16 (listing do ok. 60 s), S4 i ADR `storefront-framework.md`.

## Do decyzji właściciela

1. **Wariant docelowy:** B (rekomendacja), C albo zostanie przy A.
2. **Strona R3 przy awarii API** (spec F12): trasy listingu w cache rzucają błąd, więc klient dostaje 500 zamiast
   strony z komunikatem, gdy nie ma wcześniejszej kopii w Varnishu. Akceptacja albo komunikat R3 z innym statusem.
3. **Świeżość listingu kategorii:** do ok. 30 s od zapisu w indeksie plus drugi PURGE (dziś do 6 s).
4. **Stary slug i stare kategorie** produktu po zmianie: ich HTML schodzi z TTL (24 h) albo z `catalog`, dopóki
   zdarzenie `ProductChanged` ich nie niesie.
5. **Wyczerpane ponowienia PURGE** zostawiają stary HTML do 24 h (dziś do 1 h w ISR).

## Nieukończone pomiary

- liczba PURGE do Varnisha, świeżość stron HTML, rozbicie hit ratio Varnisha na HTML i API, odsetek trafień ISR w A;
- przebiegi długie (soak) i 35 zmian/s;
- świeżość C przy zapisach (12 s p95) z jednego przebiegu.
