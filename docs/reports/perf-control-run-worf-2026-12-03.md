# Przebieg kontrolny po iteracji 1 programu PERF (worf.pl, 2026-12-03)

Wdrożona rewizja: `main` 9ee8ff91 (promocja #1074). Narzędzia pomiaru: 197834ad (`dirty_tools=0`). Dane: profil `server`
(10 mln produktów, 5 mln zamówień). Sklep zamknięty dla ruchu publicznego, generator w sieci klastra. Okno pomiarowe za
zgodą właściciela z 2026-12-02. Godziny w czasie polskim.

Przebiegi są pojedyncze, nie po trzy (metodologia planu). Wyniki są więc obserwacjami, a nie wynikiem akceptacyjnym.

## Przebiegi

| # | Godzina | Cel | Parametry |
|---|---|---|---|
| 1 | 01:39–01:49 | `measure` etap `shop`, `nominal` | `SHOP_SCENARIOS=browse,api_listing,checkout`, `DISCOVER_PRODUCTS=600`, bez zapisów panelu (brak tokenu) |
| 2 | 04:23–04:31 | `measure` etap `k6` (same odczyty) | mieszanka `home:10,category:20,product:35,search:25`, 10→60 it/s, 60 s na stopień |
| 3 | 04:39–04:49 | `measure` etap `shop`, `nominal` | `SHOP_SCENARIOS=checkout` |

W trakcie przebiegów 2 i 3 zebrano profil CPU poda `store` (`make node-inspect`, 40 s, próbkowanie 1 ms).

## Wyniki

### 1. `nominal`: browse, api_listing, checkout (werdykt: niespełnione)

| Ścieżka | req/s | p50 ms | p95 ms | p99 ms | 5xx/sieć |
|---|---|---|---|---|---|
| category | 9,1 | 10 183 | 12 673 | 26 641 | 1,05% |
| search | 4,6 | 8 886 | 11 889 | 24 525 | 0,04% |
| search_filtered | 4,4 | 9 349 | 12 242 | 13 965 | 0,04% |
| product | 9,1 | 9 154 | 11 323 | 14 385 | 0,24% |
| api_listing (API bez Varnisha) | 15,0 | 87 | 284 | 644 | 2,43% |
| cart_add / cart_read / cart_page | 2,9 | 3 434 / 2 469 / 4 579 | – | – | 0% |
| checkout (złożenie zamówienia) | 3,6 | 4 638 | 5 800 | 6 419 | 0% |

Generator nie utrzymał zadanego tempa. `browse` wymaga 75/s, a osiągnął 36/s, bo wyczerpał limit 300 VU. Wszystkie trzy
scenariusze mają `dropped_iterations`.

CPU w stanie ustalonym (`kubectl top`, co ok. 20 s):

| Składnik | CPU |
|---|---|
| węzeł (8 vCPU) | 6,6–7,0 rdzenia (ok. 85%) |
| `elasticsearch-0` | 2,4–2,8 (szczyt 3,8) |
| `store` (2 repliki) | 0,75–0,90 na replikę |
| `api` | 1,02–1,12 |
| `rabbitmq-0` | 0,36 |
| `postgres-0` | 0,29 |
| `store-checkout`, `varnish`, `keycloak` | < 0,05 |

### 2. Same odczyty: rampa (werdykt: spełnione do 60 it/s)

| Stopień | it/s | p50 ms | p95 ms | p99 ms | 5xx/sieć |
|---|---|---|---|---|---|
| 0 | 10 | 57 | 298 | 550 | 0% |
| 2 | 30 | 39 | 262 | 492 | 0% |
| 3 | 40 | 43 | 288 | 446 | 0% |
| 4 | 50 | 73 | 428 | 662 | 0% |
| 5 | 60 | 123 | 640 | 996 | 0% |

Przy 60 it/s węzeł miał zajęte ok. 5 rdzeni: Elasticsearch ok. 1,9, `store` ok. 0,9 na replikę, API ok. 0,3. Rampa
skończyła się przed nasyceniem.

### 3. Sam checkout przy tempie nominalnym (werdykt: spełnione)

| Ścieżka | req/s | p50 ms | p95 ms | p99 ms | 5xx/sieć |
|---|---|---|---|---|---|
| checkout_cart | 20,0 | 33 | 54 | 65 | 0% |
| checkout | 9,6 | 91 | 116 | 134 | 0% |

Złożono 5758 zamówień. Węzeł był zajęty w ok. 34%, API zużywało ok. 1 rdzeń, `store` 0,15–0,2 na replikę.

## Profil CPU sklepu

- **Odczyty** (przebieg 2, ok. 30 it/s): proces był zajęty przez 45% czasu. Z tego:
  - środowisko renderu Next/React (`app-page-turbo.runtime`): 34%;
  - spany Sentry/OpenTelemetry: ok. 6,5% (włącznie z wywołanymi funkcjami);
  - GC: 6,6%;
  - `undici`: 5%;
  - kod aplikacji (`src/`, w tym klient API): poniżej 3%.

  Profil jest płaski. Żadna pojedyncza funkcja nie zajmuje więcej niż 1,3% czasu własnego.
- **Checkout** (przebieg 3): proces był zajęty przez 14% czasu. Czas BFF to czekanie na API.

## Wnioski

**Obserwacja.** Każdy strumień osobno mieści się w progach. Same odczyty działają do 60 it/s, a sam checkout przy
tempie nominalnym. Razem, w `nominal`, węzeł jest zajęty w ok. 85%, a oba pody `store` są nasycone:

- pętla zdarzeń Node to jeden wątek na pod;
- przy wywłaszczaniu przez inne procesy pod dostaje ok. 0,85 rdzenia.

Żądania czekają w kolejce sklepu, więc strony mają p50 ok. 9 s. To samo API odpytywane bezpośrednio odpowiada
w p50 87 ms.

**Szacunek kosztu jednego listingu** (z przebiegu 2, w którym listingów było ok. 39/s, a strony produktu z ISR
pominięto):

| Składnik | CPU na listing |
|---|---|
| `store` (render) | ok. 40 ms |
| Elasticsearch | ok. 50 ms |
| API | ok. 8 ms |
| **Razem** | **ok. 100 ms** |

To mieści się w budżecie W8 (160 ms), ale nie wystarcza do przepustowości:

- `nominal` to ok. 60 listingów/s (45 z `browse` i 15 z `api_listing`), czyli ok. 6 rdzeni na same listingi. Do tego
  dochodzą checkout, Postgres i RabbitMQ. Zgadza się to z obserwowanymi 85%.
- W10 (150 stron/s, w tym 90 listingów/s) wymagałby przy tym koszcie ok. 9 rdzeni na same listingi, czyli więcej niż
  cały węzeł. Żeby zmieścić W10 na 8 vCPU, średni koszt listingu musiałby spaść do ok. 50 ms łącznie.

Szacunek jest przybliżony. Wynika z `kubectl top` i jednej rampy, a nie z trzech przebiegów.

**Możliwe dźwignie** (do decyzji właściciela, bo każda zmienia przyjętą zasadę, model albo zasoby):

1. **Cache HTML listingów w sklepie.** Kryteria już go zakładają:
   - W2 („listing: ciepłe”, p50 30 ms) nie da się osiągnąć renderem na żądanie;
   - kryterium „W1 spełnione także z wyłączonym cache HTML” przewiduje taki cache.

   Dziś zasada `apps/store/CLAUDE.md` mówi „listingi bez ISR”. Ograniczenie: zimnych W1 i W9 cache nie poprawia. Przy
   50 zmianach cen/s tagi kubełków produktów unieważniałyby listingi co sekundę, więc trzeba wybrać TTL zgodny z W16
   (p95 10 s) i oszacować trafienia na realnej mieszance.
2. **Niższy koszt zapytania listingu w Elasticsearchu** (fasety nad 10 mln). To obszar modelu z PERF-2.
3. **Niższy koszt renderu sklepu.** Nie ma jednego gorącego miejsca. Spany Sentry/OpenTelemetry zajmują ok. 6,5% przy
   `tracesSampleRate` 0,1. Reszta to sam render React, proporcjonalny do liczby elementów strony.
4. **Więcej rdzeni albo zmiana W10.** To zakazane bez zgody właściciela i tylko odnotowane.

## Poboczne ustalenia

- **W13 trwa ok. 2 h na profilu `server` i sam obciąża dysk.** Zapytanie „ostatni ruch wariantu równy jego stanowi”
  (`OrdersVerifier`, `JOIN LATERAL` po `inventory_stock_movement` dla każdego wiersza `inventory_stock_item`) trwało
  1 h 54 min. Odczytało 47,9 mln bloków z dysku (ok. 365 GB). W trakcie W13 kolejny pomiar nie jest czysty. W13 po przebiegu 3 nie skończyło się w limicie `measure.sh` (7800 s), więc przebieg 3 nie ma wyniku W13.
- **W13 po przebiegu 1: exit 1.** Profil ma 5 000 000 zamówień generatora, a tabela 5 000 002, nie licząc 2331 zamówień
  scenariusza. Dwa zamówienia nie pochodzą ani z generatora, ani ze scenariusza. Najpewniej to zamówienia z wcześniejszych
  smoke testów albo prób, ale tego nie sprawdzono. Kolejki były puste, `failed: 0`.
- **#1081 („Connection refused” krótkich Jobów).** Przyczyna jest potwierdzona: kube-router dopisuje IP nowego poda do
  zbioru dozwolonych źródeł ok. 200 ms po jego starcie. Pierwsze połączenie trafia na `REJECT` łańcucha `KUBE-POD-FW-*`,
  a każda polityka Ingress na serwer (od #1062, `shop-closed`) to wyzwala. Poprawka to oczekiwanie na sieć w Jobach
  chartu i w Jobach `measure.sh`: PR #1086 (`quick` zielone, przegląd bez otwartych znalezisk). Nie jest wdrożona.
- **Pierwsza próba `nominal`: k6 setup exit 107.** Domyślne `DISCOVER_PRODUCTS=60` dało za mało wariantów dla
  `checkout`. Przy 600 produktach jest 1605 wariantów.
- **Postgres nie jest wąskim gardłem ścieżek sklepu.** Najdroższe zapytania ścieżki zamówienia to:
  - stany wariantów: 4,5 ms średnio, z odczytami z dysku;
  - produkt z wariantami: 14,6 ms średnio.

  Drzewo kategorii (18 tys. wywołań, 1,9 ms) to odczyt w listingu API z B20.

## Czego nie zmierzono

- `writes` i `freshness` (W16, koszt HSCAN rewalidacji przy 50 zmianach/s): brak tokenu panelu, bo sesja Keycloaka
  wygasła o 01:12. Polecenie właściciela dotyczące HSCAN pozostaje niezweryfikowane.
- `capacity`: pominięty, bo `nominal` nie przeszedł z powodu nasycenia CPU, które pokazał już przebieg 1.
- Wersja indeksu wyszukiwarki (`_meta.definition_hash`, `document_version`) nie została sprawdzona w tym oknie.
- Trzy powtórzenia każdego przebiegu.
