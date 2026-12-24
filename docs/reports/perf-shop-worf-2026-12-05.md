# Wydajność sklepu na worf.pl po PERF-6 (2026-12-05)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Wdrożona rewizja: `main` 5d41e19e (promocja #1152: PERF-6, etapy 1–2 listingu z Elasticsearcha #1121 i #1126,
FrankenPHP w trybie worker, cache ISR na tagach, 32 wątki PHP i 16 slotów wyszukiwania). Narzędzia pomiaru: 28224a55
(`dirty_tools=0`; `load/` i `infra/k8s/scripts` takie jak na `develop` 750604d8). Dane: profil `server` (10 mln
produktów, 5 mln zamówień). Indeks `products_20261205084749416_905a00` (1 shard, przebudowa 09:47–10:55, 10 000 191
dokumentów, 2481 dok./s na 8 replikach `worker-indexing`). Okno pomiarowe za zgodą właściciela z 2026-12-04. Godziny
w czasie polskim.

Przebieg jest pojedynczy, więc liczby są obserwacjami, a nie wynikiem akceptacyjnym (metodologia planu wymaga trzech).
Wyniki surowe: `perf-shop-worf-2026-12-05/` (`shop.jsonl`, `top.log` co ok. 20 s, `run-parameters.txt`).

## Przebieg

| Godzina | Cel | Parametry |
|---|---|---|
| 10:59–11:19 | `measure` etap `shop`, profil `capacity` | `SHOP_SCENARIOS=browse,api_listing,checkout`, kroki 0,25 / 0,5 / 0,75 / 1 / 1,25 / 1,5 wymaganego tempa po 180 s |

Pominięte scenariusze `writes` (zmiany cen i stanów przez panel) i `freshness` (W16): wymagają tokenu sesji panelu
właściciela na serwerze (`load/README.md`, „Token”). Sklep był otwarty dla ruchu publicznego (ruch publiczny
pomijalny wobec generatora).

## Wyniki

### Przepustowość i błędy według kroków

| Krok (zadane tempo) | Zadane żądania stron/s (browse + api_listing + checkout) | Osiągnięte żądania/s | p50 ms | p95 ms | p99 ms | Błędy serwera i sieci |
|---|---|---|---|---|---|---|
| 0,25 | 37,5 + 7,5 + 5 zam./s | 141 | 304 | 52 736 | 60 000 | 16,0% |
| 0,5 | 75 + 15 + 10 | 146 | 253 | 3 605 | 60 000 | 19,3% |
| 0,75 | 112,5 + 22,5 + 15 | 134 | 238 | 1 895 | 58 953 | 23,8% |
| 1 | 150 + 30 + 20 | 139 | 331 | 40 517 | 60 000 | 21,8% |
| 1,25 | 187,5 + 37,5 + 25 | 151 | 307 | 3 392 | 60 000 | 21,8% |
| 1,5 | 225 + 45 + 30 | 144 | 229 | 1 542 | 57 913 | 22,8% |

Osiągnięte tempo stoi w miejscu (134–151 żądań/s) od pierwszego kroku. Generator odrzucił 117 273 iteracji
`browse` i 3914 iteracji `checkout` (`dropped_iterations`), bo wirtualni użytkownicy czekali po 60 s na odpowiedzi
`store-checkout` (niżej).

### Ścieżki (cały przebieg)

| Ścieżka | req/s | p50 ms | p95 ms | p99 ms | 5xx i sieć | Trafienia cache |
|---|---|---|---|---|---|---|
| category | 6,6 | 332 | 1 943 | 4 043 | 0% | 14,5% |
| search | 3,3 | 315 | 1 838 | 3 719 | 0% | 11,8% |
| search_filtered | 3,2 | 635 | 2 328 | 3 758 | 0% | 0,2% |
| product | 6,6 | 166 | 1 259 | 3 738 | 0% | 20,3% |
| api_listing (API bez Varnisha) | 26,1 | 157 | 841 | 1 849 | 14,3% | – |
| cart_add / cart_read / cart_page | 2,2 | 987 / 525 / 677 | 52 815–57 967 | 60 000 | 34–39% | – |
| page_site, page_session, page_cart_summary (BFF) | 19,6 każda | 148–170 | 56 923–57 961 | 60 000 | 38–39% | – |
| checkout_cart (koszyk przed zamówieniem) | 27,5 | 792 | 2 036 | 3 272 | 2,1%, 9927 × 409 | – |
| checkout (złożenie zamówienia) | 4,3 | 1 413 | 2 922 | 3 701 | 0%, 15 × 409 | – |

Złożono 4586 zamówień gości (4,2/s).

### Błędy `store-checkout`: replika poza Service przez połowę przebiegu

- Wszystkie błędy ścieżek BFF i koszyka to błędy połączenia z `store-checkout:3000`: `dial: i/o timeout` 22 577 razy,
  `request timeout` (60 s) 5060 razy, `connection reset by peer` 6 razy.
- Pod `store-checkout` (jedna replika) nie restartował się, ale `kube_pod_status_ready` był 0 w 24 z 49 próbek
  co 30 s: cyklicznie 2–3 min poza Service, 1 min w nim (10:02–10:04, 10:07–10:09, 10:11–10:13, 10:16–10:18).
  Bez gotowej repliki Service nie ma punktu końcowego, więc nowe połączenia czekają do limitu.
- CPU poda w tym czasie 0,45–0,63 rdzenia przy węźle zajętym w 92–98%. Pamięć maks. 164 MiB z limitu 512 MiB.
- **Hipoteza (niepotwierdzona):** pętla zdarzeń Node jednego poda nie nadąża przy wywłaszczaniu przez resztę węzła
  (waga CPU `store-checkout` 200m wobec 1500m Elasticsearcha), więc sonda gotowości przekracza swój limit czasu.
  Potwierdzić może zmiana jednego czynnika (druga replika albo wyższa waga CPU) w kolejnym przebiegu.
- Skutek dla użytkownika w tym stanie: koszyk i kasa sklepu są niedostępne przez połowę czasu, także przy 0,25
  wymaganego ruchu. Ruch publiczny idzie do tych samych tras przez ingress.

### CPU i pamięć usług

CPU z `kubectl top` (średnia z próbek kroków 0,25–1,5, 10:01–10:17 UTC); pamięć to maksimum working set z Grafany.

| Składnik | CPU (rdzenie) | Pamięć maks. | Uwagi |
|---|---|---|---|
| węzeł (8 vCPU) | 7,3–7,9 (Grafana: 7,66 średnio, iowait 0,01) | 16,9 GiB z ok. 23,5 GiB | nasycony od pierwszego kroku |
| `elasticsearch-0` | 3,0–4,1 (Grafana: 3,61) | 7,0 GiB z 8 GiB (sterta 1,6 GiB) | ok. 47% węzła |
| `store` (4 repliki razem) | 0,5–2,0 (spada w trakcie) | 206–231 MiB na replikę | |
| `store-checkout` | 0,45–0,63 | 164 MiB | niegotowy przez połowę przebiegu |
| `api` | 0,52–0,96 | 387 MiB | 32 z 32 wątków FrankenPHP zajęte przez cały przebieg |
| `postgres-0` | 0,29–0,48 | 1,5 GiB | iowait węzła pomijalny |
| `redis-cache` | 0,01–0,03 | 291 MiB | cache ISR sklepu |
| `rabbitmq-0`, `worker*`, `varnish`, `redis`, `keycloak` | po < 0,07 | – | |

Wątki API są zajęte przy CPU API poniżej 1 rdzenia, więc czekają na usługi (Elasticsearch przez sloty wyszukiwania).
Odmowy `api_listing` (14,3% 5xx) to przy tym obrazie najpewniej odmowy `no_slot`, jak w lokalnym przebiegu z nową
mieszanką (`perf-6-stability-2026-12-05.md`). Wynik k6 nie rozróżnia kodów, więc to hipoteza.

### Elasticsearch i request cache: regresja CPU?

Porównanie z przebiegiem kontrolnym 2026-12-03 01:39–01:49 (`perf-control-run-worf-2026-12-03.md`, rewizja
9ee8ff91, przed etapem 1 listingu, w którym strona wyników wyszła z request cache). Źródło: Grafana Cloud,
`container_cpu_usage_seconds_total` poda i `elasticsearch_indices_search_query_total` (zapytania shardu).

| | 3.12 (przed etapem 1) | 5.12 (po etapach 1–2) |
|---|---|---|
| CPU Elasticsearcha | 2,65 rdzenia | 3,61 rdzenia |
| zapytania wyszukiwania/s | 65,2 | 97,5 |
| **CPU na zapytanie** | **40,7 ms** | **37,0 ms** |
| czas zapytania (średnio) | 39 ms | 69 ms |
| request cache: pamięć maks., wyrzucenia | 1,8 MB, 0 | 4,9 MB, 0 |
| query cache: wyrzucenia w oknie | 12 405 / 9 min | 24 598 / 17 min |

- **Obserwacja:** CPU na zapytanie nie wzrosło (−9%). Wyższe CPU Elasticsearcha wynika z liczby zapytań (+50%), nie
  z ich kosztu. Dłuższy czas zapytania przy niższym CPU na zapytanie to kolejka na nasyconym węźle.
- **Zastrzeżenia:** mieszanki się różnią. 3.12 szedł profil `nominal` ze starą mieszanką, 5.12 `capacity` z nową
  (rzadkie frazy, literówki, głębokie strony, więcej filtrów: #1151). Grafana nie zbiera liczników trafień i chybień
  request cache (tylko pamięć i wyrzucenia), więc jego skuteczności nie da się podać wprost. Zapytanie shardu to nie
  żądanie listingu (`_msearch` listingu to kilka zapytań).
- **Wniosek:** regresji CPU na zapytanie, którą zapowiadał raport etapu 2 (+37% powtórek strony wyników przy
  pominięciu Varnisha), na całej ścieżce nie widać. Rozstrzygnięcie wymaga tej samej mieszanki w obu wariantach albo
  liczników `_nodes/stats` request cache przed i po przebiegu.

### Skuteczność cache

| Warstwa | Wynik | Lokalnie, W14 przy 0,7 (`perf-6-stability-2026-12-05.md`) |
|---|---|---|
| strony sklepu (`browse`, `x-nextjs-cache` / `x-cache` HIT albo STALE) | 15,5% | 29,9% |
| category / search / search_filtered | 14,5% / 11,8% / 0,2% | 36,8% / 34,7% / – |
| product (ISR) | 20,3% | 11,8% |
| request cache Elasticsearcha | 4,9 MB, 0 wyrzuceń, trafienia niezmierzone | – |

Przebieg zaczynał się od zimnych cache po przebudowie indeksu i trwał 18 min, a W14 2 h przy stałym tempie, więc
trafienia nie są porównywalne wprost. Listingi z filtrem prawie nie trafiają w żadną warstwę.

## Wąskie gardła

1. **`store-checkout` (dostępność, nie przepustowość).** Jedna replika wypada z Service na 2–3 min, cyklicznie, od
   0,25 wymaganego ruchu. To blokuje koszyk i kasę oraz zatrzymuje generator, więc zaniża zmierzoną przepustowość
   całego sklepu. Mechanizm (sonda gotowości) jest obserwacją, przyczyna hipotezą.
2. **CPU węzła.** 7,3–7,9 z 8 rdzeni od pierwszego kroku, iowait pomijalny, dysk nie ogranicza.
3. **Elasticsearch.** Największy pojedynczy odbiorca CPU (3,6 rdzenia, ok. 47% węzła), a przez sloty wyszukiwania
   także przyczyna zajętych wątków API i odmów `api_listing`. Koszt zapytania bez zmian, rośnie ich liczba przy nowej
   mieszance i niskich trafieniach cache.

## Wymagania PERF na tej rewizji

| Wymaganie | Próg | Wynik | Status |
|---|---|---|---|
| W1 listing, wyszukiwanie, filtry zimne | p99 1000 ms | p99 3,7–4,0 s przy nasyceniu | niespełnione |
| W3 strona produktu | p99 500 ms | p99 3,7 s | niespełnione |
| W5 koszyk | p99 300 ms | p99 60 s (limit), 34–39% błędów | niespełnione |
| W6 złożenie zamówienia | p99 1000 ms | p99 3,7 s | niespełnione |
| W9 30 zimnych listingów/s | 30/s przez 30 min | 26/s, 14,3% 5xx (18 min) | niespełnione |
| W10 150 stron/s | 150/s przez 30 min | 85/s `browse`, 29,7% błędów | niespełnione |
| W11 20 zamówień/s | 20/s z zapisami i panelem | 4,2/s bez zapisów i panelu | niespełnione |
| W2, W7, W8, W12, W14, W16, W17 | – | nie mierzono | – |
| W13 | – | nie wykonano (niżej) | – |

## Czego nie zmierzono

- **W13 (spójność danych).** Job W13 skryptu `measure.sh` nie łączy się z Postgresem od wdrożenia polityk sieci
  audytu 2026-12-02 (SA-06): etykieta `perf-measure` nie jest na liście klientów. Pełne W13 przed przebiegiem
  i zawężone po nim padły po 60 s na czekaniu na bazę, niczego nie sprawdzając. Poprawka: PR #1161 (nie wdrożona).
  Zapisy tego przebiegu (4586 zamówień gości, koszyki) czekają na pełne W13 po jej wdrożeniu.
- **Zapisy panelu i świeżość (W11 z zapisami, W16, W17):** brak tokenu sesji panelu na serwerze.
- **Panel (W7), skok (W8), przeciążenie (W12), 2 h (W14):** poza zakresem tego okna.
- **Liczniki trafień request cache Elasticsearcha** i kody odpowiedzi `api_listing`: brak w Grafanie i w wyniku k6.
- **409 w `checkout_cart`** (9927, 33% żądań): przyczyny nie ustalono (możliwe wyczerpanie stanu wariantów puli
  scenariusza po wcześniejszych przebiegach albo konflikt koszyka). Do sprawdzenia przed kolejnym pomiarem W11.
- **Powtórzenia:** przebieg pojedynczy.
