# Pomiar kontrolny worf.pl, 2026-12-03 wieczór

Wdrożona rewizja: `main` 5073de0a (promocja #1114: #1110 dieta sklepu, #1111 Sentry tracing off, #1112 k6 urealniony,
#1113 cache HTML `/` i `/szukaj`). Narzędzia pomiaru: d2a296cf, `load/` równe wdrożonej rewizji. Dane: profil `server`
(10 mln produktów, 5 mln zamówień). Węzeł: 8 vCPU. Godziny w czasie polskim.

## Przebiegi

| # | Czas | Parametry | Wynik |
| - | ---- | --------- | ----- |
| c | 16:57–17:04 | `nominal`, token (z zapisami), `DISCOVER_PRODUCTS=600` | k6 zabity OOM (3Gi), brak wyniku |
| d | 17:04–17:15 | jak c, `DISCOVER_PAGE_PRODUCTS=0` | k6 zabity OOM (3Gi), brak wyniku |
| e | 17:23–17:26 | jak c, `SHOP_VUS_PER_RATE=2` | token wygasł w `setup`, brak wyniku |
| f | 17:28–17:39 | `nominal`, `SHOP_SCENARIOS=browse,api_listing,checkout`, `DISCOVER_PRODUCTS=600`, `SHOP_VUS_PER_RATE=2` | kompletny, **niespełnione** |

W13: pełna weryfikacja (`demo-data:verify`, 17:18–17:22) nie przeszła: 4660 zamówień scenariusza z przebiegów c i d
w stanie „nowe” oraz 2 zamówienia spoza generatora i scenariusza (R-5100166, R-5100167, gość, example.com, 2026-12-02).
Zawężona weryfikacja nie ma więc punktu odniesienia. W13 nie wpływa na czasy.

## Przyczyna OOM k6 (c, d)

Metryki Grafany (testid `perf-measure-20261203160411-shop`): węzeł 7.75 z 8 rdzeni, odpowiedzi po kilka sekund, 624
żądania z limitem 60 s, 33 tys. pominiętych iteracji. k6 trzymał 340–501 aktywnych VU (maksimum 536, `SHOP_VUS_PER_RATE=4`)
po ok. 6 MB, więc RSS doszedł do 3061Mi przy limicie 3Gi. Pula stron z #1112 nie jest przyczyną: przebieg d bez niej
skończył się tak samo. `SHOP_VUS_PER_RATE=2` (ok. 278 VU) trzyma k6 w 1.55Gi (przebieg f).

## Wynik przebiegu f

| Ścieżka | tempo osiągnięte / wymagane | p50 | p95 | próg p50 |
| ------- | --------------------------- | --- | --- | -------- |
| `browse` (iteracje) | 26.4/s / 75/s (35%) | – | – | – |
| kategoria | 7.8/s | 3053 ms | 5462 ms | 200 ms |
| wyszukiwanie | 8.1/s | 2990 ms | 5866 ms | 200 ms |
| produkt | 7.8/s | 3143 ms | 5486 ms | 80 ms |
| `api_listing` | 14.9/s / 15/s | 123 ms | 397 ms | – |
| checkout (zamówienia) | 8.3/s / 10/s | 665 ms | 2367 ms | 150 ms |
| `/auth/session`, `/api/cart/summary` | 23.7/s | 64–77 ms | 17–20 s | – |

CPU (średnia 8 min): API 1.84, Elasticsearch 1.94, sklep 1.80 (dwa pody po ok. 0.9), Postgres 0.54, k6 0.20; węzeł
7.27 z 8 (91%). Bez limitów CPU na podach aplikacji.

## Budżet CPU

Szacunek liniowy z przebiegu f (jeden przebieg, rząd wielkości, nie wynik):

- `api_listing`: ok. 90 ms CPU na żądanie (ES ok. 63 ms), 15/s, czyli ok. 1.3 rdzenia;
- checkout: ok. 0.6 rdzenia;
- `browse`: pozostałe ok. 4.2 rdzenia na 26.4 iteracji/s, czyli ok. 160 ms CPU na iterację (strona i trzy żądania BFF).

Tempo `nominal` (75 iteracji `browse`/s) wymaga ok. 12 rdzeni na `browse`, razem ok. 14 rdzeni aplikacji i ok. 1
rdzeń systemu, wobec 8. Brakuje ok. 2×: iteracja `browse` musiałaby kosztować najwyżej ok. 65 ms CPU (−60%).

## Wniosek

Na 8 vCPU wymagania `nominal` nie są osiągalne przy obecnym koszcie stron. Dzisiejsze zmiany tego nie zmieniły.
Jedyna dźwignia tej skali bez zmiany serwera to odsetek trafień cache stron. Przy W16 (wpis najwyżej 6 s), bez cache
`/c/` (błąd Next.js, vercel/next.js#95913) i przy ruchu rozłożonym na tysiące produktów i fraz jest on niski. Decyzja
należy do właściciela: zmiana wymagań (`nominal` albo W16 dla listingów) albo zasobów.
