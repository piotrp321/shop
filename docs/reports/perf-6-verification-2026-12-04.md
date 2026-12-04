# PERF-6: limit wyszukiwania, przebieg 30 minut z zapisami i świeżość (2026-12-04)

Rewizja `220fc20d` (gałąź `perf/perf6-indexing-split`, PR #1149: punkty audytu 8–10). Lokalny stos `perf-server`,
dane profilu `server` (10 mln produktów), obrazy `prod` API i sklepu, API i sklep na 8 vCPU (cpuset 0–7), 4 repliki
sklepu, FrankenPHP w trybie worker, scenariusz `load/` w profilu `capacity`. Host był współdzielony: w czasie
przebiegów działały stosy innych sesji (load average hosta 6–18), więc wszystkie liczby są **porównawcze**. Wnioski
o przyczynie W16 opierają się na pomiarze jednego czynnika i odczycie kodu, nie na czasach pod obciążeniem.

Poza zakresem: mapa strony została wygenerowana raz (`catalog:sitemap:generate`, za zgodą właściciela), bo setup k6
czyta ją po #1140; migracja `DropSitemapCut` nie była uruchomiona (nieużywana tabela nie wpływa na pomiar).

## SEARCH_SLOTS

Przebiegi `capacity` po 120 s na kroku 1,0, 1,25 i 1,5 (browse, api_listing, checkout). Błędy api_listing to
odmowy `no_slot` (503) z D18 (`docs/features/overload-protection/spec.md`).

| Limit | api_listing 5xx | api_listing p99 | kasa p99 | p99 wszystkich na krokach 1 / 1,25 / 1,5 |
|---|---|---|---|---|
| 8 (zimny cache) | 17,9% | 481 ms | 693 ms | 748 / 672 / 1190 ms |
| 8 (ciepły) | 7,5% | 331 ms | 310 ms | 146 / 364 / 278 ms |
| 12 | 3,65% | 322 ms | 245 ms | 121 / 197 / 393 ms |
| 16 | 0,01% | 668 ms | 777 ms | 165 / 166 / 679 ms |

- Wcześniejszy przebieg z limitem 8 na tej samej rewizji dał 3,69% odmów, więc różnica między 8 a 12 mieści się
  w rozrzucie powtórzeń.
- 16 usuwa odmowy, ale zajmuje wszystkie 16 wątków FrankenPHP: kasa ma p99 777 ms przy kroku 1,5, czyli traci
  izolację, którą D18 daje koszykowi i kasie.
- Elasticsearch zużywał 1,4–1,8 rdzenia i nie był nasycony.
- W przebiegu 30 minut przy kroku 1,0 limit 8 dał 2,26% odmów api_listing.

**Wniosek:** pomiary nie uzasadniają zmiany. Limit 8 zostaje: 12 nie różni się ponad szum, a 16 łamie izolację kasy.

## Przebieg 30 minut z zapisami

Profil `capacity` przy kroku 1,0, wszystkie scenariusze (browse, api_listing, checkout, writes, freshness),
SEARCH_SLOTS 8. Zapisy to 25 zmian cen/s i 25 przyjęć stanu/s, czyli 50/s jak w W11 i W16.

| | 1 replika `worker` | 4 repliki `worker` (load hosta do 18) |
|---|---|---|
| browse p99 | 226 ms | 2391 ms |
| api_listing p99, 5xx | 261 ms, 2,26% | –, 15% |
| złożenie zamówienia p99 | 121 ms | 915 ms |
| zamówienia | 24 706 (13,7/s) | 24 393 (13,6/s) |
| zapisy p99 | 24 ms | 686 ms |
| świeżość: sondy, p50 / p95 / p99 | 115; 15,2 / 81,9 / 89,4 s; 6 przekroczeń czasu | 35; 9,2 / 27,1 / 32,9 s |
| zaległość `events` na końcu | 70 274 | ok. 49 tys. |

- **Zamówienia:** 13,7/s zamiast 20/s nie wynika z czasu odpowiedzi. 11 293 odpowiedzi 409 (`ProductNotPurchasable`)
  to wyczerpany stan puli wariantów scenariusza (1135 wariantów do zakupu). Przy tej puli i bez odtworzenia danych
  W11 nie da się potwierdzić ani obalić.
- **Świeżość:** sonda zmienia cenę i czyta wariant przez `GET /api/v1/products` (Elasticsearch). Część sond dostała 503
  (`no_slot`) i została nierozstrzygnięta.

## W13 po przebiegach

| Kontrola | Wynik |
|---|---|
| stan nieujemny, `reserved` ≤ `physical` | 0 naruszeń |
| stan zgodny z ostatnim ruchem (warianty zmienione w przebiegach) | 0 rozbieżności |
| podwójne zamówienia (klucz idempotencji), podwójne płatności | 0 / 0 |
| suma zamówienia = suma linii + dostawa; netto + VAT = brutto | 82 836 zamówień: różnica 0 albo 19,99 zł (dostawa płatna); 0 |
| `failed` | 2210 przed i po: bez przyrostu (stare wiadomości z 2026-12-01, poza tym pomiarem) |
| `app:messaging:check` | kolejki Doctrine puste; `failed` jak wyżej |

Zgodność indeksu z bazą dla próby wariantów jest w sekcji „Zgodność indeksu” poniżej.

## Przyczyna niespełnionego W16

Zdarzenie zmiany ceny albo stanu obsługuje `worker` (kolejka `events`) w trzech krokach: zapis dokumentu do
Elasticsearcha, purge Varnisha i rewalidacja cache ISR sklepu (`POST /api/revalidate`). Kroki idą po kolei, więc
zaległość `events` opóźnia także zapis do Elasticsearcha, który mierzy sonda.

**Pomiar jednego czynnika** (z kontenera workera, bez obciążenia, ten sam tag `product-<id>`):

- purge Varnisha p50 0,3 ms;
- rewalidacja sklepu p50 31,2 ms, p95 43,3 ms.

**Tempo opróżniania `events` bez ruchu klientów:**

| Repliki `worker` | Zdarzenia/s |
|---|---|
| 1 | 14–16 |
| 2 | 44 |
| 4 | 73–92 |
| 6 | 67–83 |

- Napływ w przebiegu wynosi ok. 53 zdarzeń/s.
- Workery czekają na sieć (`ppoll`) i zużywają po ok. 7% rdzenia.
- Przy 6 replikach replika sklepu dochodzi do 123% CPU. Przy opróżnianiu po przebiegu 4 repliki sklepu zużywały
  razem ok. 3,5 rdzenia, Elasticsearch ok. 0,1.

**Mechanizm.** `revalidateTag` handlera `redis-strings` (`@fortedigital/nextjs-cache-handler` 3.4.0):

- pobiera z Redisa cały hash `__sharedTags__` (`HSCAN` do końca);
- parsuje JSON każdego wpisu;
- równolegle przegląda cały hash TTL.

Koszt jednej rewalidacji tagu rośnie więc z liczbą stron, które kiedykolwiek trafiły do cache, a nie z liczbą stron
z tym tagiem. Na `perf-server`:

- hash miał 13 908 wpisów i 5,4 MB przy 621 żywych kluczach;
- LRU (`maxmemory` 256 MB) usuwa strony, ale nie ich wpisy w hashu;
- wpisy znikają dopiero po upływie TTL.

Przy 10 mln produktów i ruchu, który rozgrzewa coraz więcej stron, ten koszt nie ma górnej granicy. Dokładanie
workerów przenosi go na CPU sklepu i spowalnia ruch klientów (drugi przebieg).

## Zgodność indeksu

Wszystkie 428 produktów, których cenę zmieniły przebiegi: multizbiór cen brutto wariantów w dokumencie Elasticsearcha
równy cenom w `pricing_variant_price` po opróżnieniu `events`. Brakujące dokumenty: 0, różnice: 0.

## Warianty naprawy W16 (decyzja właściciela)

1. **Indeks tag → klucze w Redisie** (rekomendowany). Sklep rewaliduje tylko strony z danym tagiem, w koszcie
   proporcjonalnym do ich liczby.
   - Zapis strony dopisuje jej klucz do zbioru każdego tagu.
   - `revalidateTag` czyta jeden zbiór.
   - Własny handler cache w `apps/store/cache-handler.mjs` w miejsce `redis-strings`, bez nowej zależności.
   - Jedyny wariant, który się skaluje. Koszt to własny kod cache i jego testy.
2. **Paczkowanie rewalidacji.** Worker zbiera tagi z wielu zdarzeń i wysyła jedno żądanie, a sklep robi jeden skan
   na paczkę.
   - Mniej pracy w sklepie, ale koszt dalej rośnie z wielkością cache.
   - Potrzebny dodatkowy bufor w workerze.
3. **Rozdzielenie kroków.** Zapis do Elasticsearcha w jednej kolejce, rewalidacja sklepu w drugiej.
   - Świeżość API (to, co mierzy sonda) przestaje czekać na sklep.
   - Strony produktu dalej pozostają w tyle, a W16 mówi o zmianie „widocznej w sklepie”.
   - Nie usuwa przyczyny.
4. **Więcej replik `worker`** (zmiana chartu, którą sprawdzałem: 4 repliki).
   - Bez wariantu 1 sklep staje się limitem, a ruch klientów zwalnia.

## Status wymagań na tej rewizji

| Wymaganie | Status | Podstawa |
|---|---|---|
| W1, W5, W6 (czasy przy kroku 1,0) | w normie w przebiegu 30 min z 1 workerem | porównawczy, host współdzielony |
| W9 (30 zimnych listingów/s, 30 min) | niepotwierdzone: 2,26% odmów `no_slot` przy limicie 8 | D18 |
| W11 (20 zamówień/s) | niepotwierdzone | wyczerpana pula wariantów, 409 |
| W13 | spełnione poza `failed` = 0 | 2210 starych wiadomości, bez przyrostu |
| W14 (2 h) | nie mierzone | najpierw W16, bo zaległość rośnie |
| W16 | **niespełnione** | p95 81,9 s; przyczyna wyżej |
| W17 (e-mail w 60 s) | **zagrożone** przy tempie W11 | sekcja „E-maile” |

## E-maile

`ordering_order_notification` po przebiegach:

- 82 836 potwierdzeń i 59 994 anulowań nieopłaconych zamówień, czyli około dwóch e-maili na zamówienie;
- jedna replika `worker-notifications` wysyłała pod obciążeniem 20–22 e-maile/s (`sent_at` na minutę), przy CPU
  workera kilka procent (czeka na SMTP i bazę);
- przy 13,7 zamówienia/s zaległość `notifications` doszła do 16 035 (przebieg 1) i 9059 (przebieg 2), czyli minut
  opóźnienia e-maila.

Przy 20 zamówieniach/s (W11) potrzeba ok. 40 e-maili/s, więc co najmniej 2 replik `worker-notifications` (3 z zapasem
na wolniejszy SMTP niż Mailpit). Potwierdzenie wymaga przebiegu z zapisami po naprawie W16.
