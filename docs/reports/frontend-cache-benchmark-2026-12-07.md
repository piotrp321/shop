# Benchmark wariantów cache HTML sklepu A/B/C (2026-12-07)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Porównanie trzech wariantów cache stron katalogu ze specyfikacji `docs/features/frontend-cache/spec.md`
(gałąź `perf/frontend-cache-c`). Mierzone na lokalnym stosie z danymi profilu `server` (10 mln produktów).
Niczego nie wdrażano na worf.pl, w kodzie nie było zmian.

| | |
|---|---|
| A, obecny cache | `8c2aa218` (`develop`): HTML i RSC z ISR w `redis-cache` (256M); Varnish 256M tylko przed API |
| B, HTML w Varnishu | `f53ffad7`, `STORE_ISR_CACHE=off`, `VARNISH_SIZE=512M`, `redis-cache` zatrzymany: HTML stron `/`, `/p`, `/c`, `/szukaj` w Varnishu, RSC bez cache |
| C, hybryda | `f53ffad7`, ustawienia domyślne: HTML w Varnishu (256M), RSC z ISR w `redis-cache` (256M) |
| Skrypty k6 | `load/` z `f53ffad7` we wszystkich wariantach (nawigacja RSC), `TRAFFIC=realistic`, wspólna pula 1 mln stron (`pool.js`, `LOAD_SEED=1`) |
| Adresy k6 | A: `STORE_URL=http://store:3000`; B i C: `STORE_URL=http://varnish`; wszędzie `CHECKOUT_URL=http://store:3000`, `API_URL=http://api` |
| Dane | stos compose `perf-server`: 10 000 191 produktów, indeks 40 mln dokumentów Lucene, 1 shard; Elasticsearch ze stertą 2 GiB, Postgres z `shared_buffers` 1 GB (nadpisanie lokalne jak w `prod`) |
| Maszyna | Intel Core i9-9880H, Docker Desktop: VM 16 CPU, 31 GiB; poza pomiarem na Dockerze nic nie działało; brak limitów CPU w compose (te same dla wszystkich wariantów) |
| Materiał | `frontend-cache-benchmark-2026-12-07/`: `results/` (podsumowanie każdego przebiegu), `scripts/` (skrypty pomiaru) |

## Wnioski

1. **CPU sklepu na rozgrzanym stosie: B i C zużywają o ok. 17–19% mniej niż A** (34 i 33 ms na odsłonę wobec
   41 ms przy 25 it/s). Mediana HTML spada z 57 ms do ok. 1 ms, bo HTML wraca z Varnisha. Zysk na RSC jest mniejszy:
   p95 spada z 300 ms do 208–227 ms.
2. **Maksymalna przepustowość się nie zmienia.** Każdy wariant pada na kroku 50 it/s, a maksimum to ok. 40 it/s.
   Wąskim gardłem jest Elasticsearch (listingi i wyszukiwanie), którego cache HTML nie odciąża przy tej puli stron.
   Na kroku 40 it/s widać jednak duży zapas: p95 wynosi w A 1,6 s, w C 0,6 s, a w B 0,27 s.
3. **Unieważnianie przy 40 zmianach/s: B i C są odporniejsze od A.** p95 odsłon w A rośnie do 1,0–1,1 s, a w B i C
   do 0,35–0,48 s. Zapisy tak samo obciążają Elasticsearch i API we wszystkich wariantach (ES 2,4–2,8 rdzenia,
   API ok. 1,3 rdzenia). Różnica bierze się z tego, że w B i C część odsłon nie dochodzi do sklepu i ES.
4. **Świeżość indeksu jest podobna** (mediana ok. 5 s w każdym wariancie). p95 dla cen: A 5,6 s, B 7,3 s, C 12,0 s.
   To jeden przebieg na wariant, a próba ma ok. 100 cen, więc wynik C może być szumem. Przed decyzją warto go powtórzyć.
5. **Pamięć:** w B jeden Varnish 512M zajmuje ok. 540 MiB. W C Varnish ok. 520 MiB i `redis-cache` ok. 270 MiB.
   W A `redis-cache` zajmuje ok. 270 MiB, a Varnish ok. 150–230 MiB, bo trzyma tylko API. ISR w `redis-cache` (A i C)
   przy 256M ciągle wypycha wpisy (ok. 1,2–2,2 tys. na przebieg, trafienia ok. 40–46%), bo pula miliona stron się nie
   mieści.
6. **Kolejność wariantów według tych pomiarów: B ≈ C > A.** B ma najlepsze opóźnienia pod obciążeniem i zużywa tyle
   samo CPU sklepu co C, a nie potrzebuje `redis-cache`. RSC w B nie ma cache, ale przy 60% nawigacji RSC nie
   przekłada się to na wyższe CPU sklepu niż w C. Przewaga C nad B jest w granicach szumu, z wyjątkiem gorszego p95
   świeżości w C, który wymaga powtórzenia.

## Wyniki

Ruch ustalony: `steady.js`, 25 it/s (ok. 22,5 odsłony/s: 9 HTML i 13,5 RSC), `RSC_NAVIGATION_SHARE=0.6`, 300 s,
`CHECKOUT_VUS=1`. CPU to przyrost `usage_usec` cgroup w oknie przebiegu podzielony przez liczbę odsłon (HTML + RSC).
„Rozgrzany” to drugi przebieg ustalonego ruchu po rozgrzewce; „zimny” to pierwszy po rozgrzewce (Varnish i ISR
dopiero się zapełniają).

### Ruch ustalony (rozgrzany)

| | A | B | C |
|---|---|---|---|
| Przebieg | `A-steady-rsc06-2` | `B-steady-rsc06-2` | `C-steady-rsc06-2` |
| sklep, ms CPU/odsłonę | 40,7 | 33,9 | 33,1 |
| API, ms CPU/odsłonę | 28,3 | 29,2 | 29,5 |
| Elasticsearch, ms CPU/odsłonę | 53,4 | 53,0 | 50,8 |
| Varnish, ms CPU/odsłonę | 1,4 | 2,1 | 2,1 |
| HTML (`read`) p50 / p95 / p99 ms | 57 / 292 / 471 | 0,8 / 184 / 348 | 0,9 / 215 / 397 |
| RSC p50 / p95 / p99 ms | 56 / 300 / 525 | 41 / 208 / 407 | 43 / 227 / 418 |
| produkt p95 ms | 160 | 53 | 71 |
| kategoria p95 ms | 363 | 231 | 272 |
| wyszukiwanie p95 ms | 309 | 216 | 219 |
| Varnish hit / (hit + miss) | 86% (samo API) | 84% (HTML + API) | 80% (HTML + API) |
| ISR `redis-cache`: trafienia, wyrzucone klucze | 46%, 2169 | — | 44%, 1227 |
| pamięć: Varnish / `redis-cache` / sklep MiB | 230 / 269 / 1729* | 536 / — / 739 | 519 / 268 / 572 |
| błędy 5xx | 0 | 0 | 0 |

\* Sklep A po kilku godzinach pracy; po świeżym starcie (`A-steady-rsc06-3`) 668 MiB. Pamięć sklepu zależy od czasu
pracy procesu, więc między wariantami nie jest porównywalna.

### Ruch ustalony (zimny, pierwszy po rozgrzewce)

| | A (`steady-rsc06-3`) | B (`steady-rsc06`) | C (`steady-rsc06`; `-3`) |
|---|---|---|---|
| sklep, ms CPU/odsłonę | 40,2 | 39,8 | 39,0; 38,4 |
| HTML p95 / RSC p95 ms | 330 / 327 | 292 / 298 | 378 / 373; 298 / 296 |
| Varnish hit / (hit + miss) | 49% | 52% | 44%; 44% |

Zaraz po starcie B i C nie dają zysku: Varnish zaczyna pusty i zapełnia się dopiero w trakcie przebiegu.

### Rampa do saturacji (`saturate.js`, RSC 0.6, krok 10 it/s co 30 s)

| krok | A p50 / p95 ms | B p50 / p95 ms | C p50 / p95 ms |
|---|---|---|---|
| 10 it/s | 12 / 222 | 17 / 122 | 10 / 186 |
| 20 it/s | 12 / 229 | 17 / 141 | 11 / 203 |
| 30 it/s | 16 / 254 | 22 / 178 | 15 / 270 |
| 40 it/s | 107 / 1611 | 31 / 272 | 39 / 597 |
| 50 it/s | 1124 / 3890 (koniec) | 267 / 2219 (koniec) | 327 / 2818 (koniec) |
| maks. utrzymana | 39,8 it/s | 39,8 it/s | 39,8 it/s |

W każdej rampie Elasticsearch zużywa 1,1–1,4 rdzenia i to on wyznacza próg. Rampa była po jednym przebiegu na wariant.

### Unieważnianie: 40 zapisów/s (ceny i przyjęcia stanów) w trakcie ruchu ustalonego

`writes.js` (`WRITE_RATE=40`, 180 s, próbka 40 wariantów) uruchomiony 60 s po starcie `steady.js` (25 it/s,
RSC 0.6, 300 s). CPU i opóźnienia dotyczą całego okna, a zapisy trwały w nim 180 z 300 s.

| | A | B | C |
|---|---|---|---|
| zapisy (wykonane / tempo) | 7311 / 40,6/s | 7308 / 40,6/s | 7295 / 40,5/s |
| werdykt `writes.js` | pomiar w tempie, indeks zgodny | pomiar w tempie, indeks zgodny | pomiar w tempie, indeks zgodny |
| świeżość ceny p50 / p95 / p99 s | 5,0 / 5,6 / 6,1 | 5,1 / 7,3 / 8,2 | 5,2 / 12,0 / 15,1 |
| zgodność indeksu po | 4,7 s | 5,0 s | 8,3 s |
| HTML p95 / RSC p95 ms | 1039 / 1115 | 382 / 478 | 346 / 419 |
| produkt p95 / kategoria p95 ms | 892 / 1269 | 242 / 565 | 134 / 506 |
| sklep, ms CPU/odsłonę | 45,7 | 42,6 | 38,1 |
| Elasticsearch, rdzenie | 2,37 | 2,73 | 2,82 |
| API, rdzenie | 1,31 | 1,35 | 1,32 |
| worker (zdarzenia), rdzenie | ≈ 0,05** | ≈ 0,05** | 0,07 |
| Varnish hit / (hit + miss) | 86% (API) | 83% | 78% |
| kolejka `scheduled`: maks. zaległość (`available_at` < now) | 10 | 10 | 2 |
| `redis-cache`: trafienia | 45% | — | 50% |

\*\* Proces `worker` jest odtwarzany w trakcie przebiegu (limit czasu albo pamięci), więc licznik cgroup się zeruje
i różnica wychodzi ujemna. W tabeli jest rząd wielkości z pozostałych próbek.

Zaległość kolejki `scheduled` w żadnym wariancie nie przekroczyła 10 wiadomości. Drugi PURGE w B i C (po 30 s)
nie zatyka transportu przy 40 zmianach/s.

## Warunki i zastrzeżenia

- **Każdy przebieg jest porównawczy, z jednego hosta.** Generator k6, sklep, API, Elasticsearch i Postgres dzielą
  te same 16 CPU VM. Wartości bezwzględne nie przenoszą się na worf.pl (inny procesor, k3s). Różnice między wariantami
  są wiarygodne tylko tam, gdzie są duże (HTML p50, p95 pod obciążeniem, CPU sklepu na rozgrzanym stosie). Każdy
  wariant ma jeden przebieg w danym trybie, więc różnice rzędu 10% traktuj jako szum.
- **Kolejność przebiegów.** A był mierzony jako pierwszy, przed B i C, a A i C miały też powtórkę po świeżym starcie
  stosu (`*-steady-rsc06-3` i unieważnianie). Przed każdym wariantem `docker compose down` (bez wolumenów),
  `STORE_MODE=production make up`, co najmniej 90 s przerwy (drugi PURGE B i C po 30 s) i opróżniona kolejka
  `scheduled`, potem rozgrzewka `warmup.js` (10 it/s, 120 s).
- **Pamięć Postgresa i Elasticsearcha** (`memory.current` cgroup) obejmuje page cache, więc zależy od czasu od startu,
  a nie od wariantu.
- **Naprawa danych przed testem unieważniania.** Indeks `perf-server` był w wersji dokumentu 2 z mapowaniem `strict`,
  a kod od `8c2aa218` zapisuje `published_at` (wersja 3). Każdy `VariantPriceChanged` i `StockLevelChanged` kończył się
  `strict_dynamic_mapping_exception` (ok. 8,3 tys. wiadomości w `failed`). Pierwsze przebiegi unieważniania A i C
  (`*-inval-broken-mapping`) są więc nieważne. Do istniejącego indeksu dodano pole `published_at` (`long`) przez
  `PUT _mapping`, bez przebudowy. Unieważnianie A, B i C zmierzono ponownie po tej zmianie. Odczytów to nie dotyczy:
  sortowanie „najnowsze” ma `unmapped_type`.
- **Stany magazynowe** części wariantów są wyczerpane przez wcześniejsze pomiary. Odpowiedzi 409 dotyczą tylko
  `cart_add` i checkoutu, nie odczytów. Checkout z jednym wirtualnym użytkownikiem nie jest benchmarkiem.

## Czego nie zmierzono

- **Liczba PURGE do Varnisha.** Purge przez `xkey` nie zwiększa `MAIN.n_purges` ani `MAIN.n_obj_purged`, a
  `varnishlog` nie był zapisywany. W logach workera widać `PurgeStorefrontTags` i `FlushListingPurges` wysyłane na
  `scheduled` oraz odpowiedzi 200 Varnisha.
- **Świeżość samych stron HTML** (produkt, listing) po zmianie. `writes.js` mierzy świeżość indeksu (W16), a nie
  stron w Varnishu czy ISR.
- **Rozbicie hit ratio Varnisha na HTML i API.** Liczniki `MAIN.cache_*` są wspólne. Odsetek HTML z Varnisha pośrednio
  pokazuje mediana `read` (ok. 1 ms w B i C).
- **Odsetek `x-nextjs-cache: HIT`** w A. Kolumna „cache hit” k6 jest w tabelach `results/`, ale nie rozróżnia źródła.
- **Długie przebiegi (soak)** i 35 zmian/s. Zmierzono tylko 40/s, bo krótkie przebiegi nie dały powodu do dłuższych.
