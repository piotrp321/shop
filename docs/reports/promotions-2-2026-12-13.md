# PROMOTIONS-2: pomiar na 10 mln produktów (2026-12-13)

Pomiar epiku #1363 (`docs/features/promotions/spec.md`): propagacja promocji kategorii do indeksu (R9), koszt
listingów i wyszukiwania po zmianie dokumentów, odczyt cen i wycena koszyka. Narzędzia: `load/baseline.py`, API
Elasticsearcha i Postgresa, `cpu.stat` kontenera ES. Linia bazowa: `docs/reports/search-completeness-2026-12-13.md`
(ten sam stos, dane i indeks).

## Środowisko

- Lokalny Mac: Apple M4 Max, 16 rdzeni, 128 GB RAM, Docker Desktop. Elasticsearch 9.6.0.
- Host był obciążony: ok. 210 kontenerów stosów innych sesji, load average ok. 10, a w czasie M1 biegły też testy
  tej gałęzi (suity `demo-data` i `functional` na stosie `promotions-2-8e4577`). Czasy są tylko porównawcze.
- Stos `esidx` (dane i indeks raportu ES-INDEX), ES z limitami serwera (sterta 1 GB, limit 2 GiB, 8 CPU,
  `docs/reports/es-index-2026-12-12/measure.override.yaml`). API i workery z kodem gałęzi przez bind mount
  `apps/api` tego worktree; sklep i panel bez zmian (kod `develop` z SEARCH-COMPLETENESS), sklep w trybie `dev`.
  Jedna replika `worker-indexing`, chyba że wariant mówi inaczej.
- Okno pomiarowe uzgodnione z sesją CLUSTER-ISOLATION (#773): nic z jej pracy nie działało na `esidx`, klaster k3d
  był usunięty; do ok. 17:30 na jej stosie compose `catstree` biegły testy API i `make -C apps/api check` (pierwsze
  ok. 15 min M1), potem stos stał bezczynnie.
- Migracje wykonane na `esidx` na czas pomiaru: `Version20261214090000AddPromotionKinds`,
  `Version20261214090100ValidatePromotionOrderChecks` (VALIDATE CHECK zamówień 16 s). Po pomiarze cofnięte do
  `Version20261213100000AddParameterReindexRuns` (schemat `develop`).

## Dane

Indeks `products_20261212170504955_63e614`, wersja dokumentu 6, `definition_hash`
`6720f41af80a979ce98f98f09bb0c2db439f92d013187e8e45ed2e0fbce25048` (mapping v6 bez zmian:
`catalog:search-index:setup` bez ostrzeżenia na kodzie gałęzi).

| Moment | Dokumenty (`_count`) | Dokumenty Lucene | Usunięte | Segmenty | Rozmiar (store) |
|---|---|---|---|---|---|
| przed pomiarem (17:00) | 10 000 191 | 40 073 198 | 0 | 14 | 11,33 GB |
| po M1 r1 (17:29) | 10 000 191 | 40 073 198 | 4 478 660 | 27 | 12,52 GB |
| po pomiarze (17:44) | 10 000 191 | 40 073 198 | 5 711 384 | 20 | 13,95 GB |

Alias `products` wskazuje ten sam indeks, `definition_hash` bez zmian, bez force merge i przebudowy. Dwa przebiegi
odświeżenia po 1,08 mln dokumentów (każdy produkt to 1 dokument i ok. 3 zagnieżdżone) zostawiły ok. 5,7 mln
usuniętych dokumentów Lucene (14% wszystkich) i +2,6 GB; scali je polityka łączenia segmentów. Wobec stanu z raportu
ES-INDEX to jedyna różnica indeksu, do uwzględnienia w linii bazowej #781.

Próbka cen (produkt, ES `from_gross`/`max_gross`, oferta API): `8be6063d` przed 8999/8999, przy promocji 8100/8100,
po 8999/8999; `3a3fe8d2` przed 12000/14000, przy promocji 10800/12600 (oferta: `fromPromotion` z ceną sprzed
promocji 12000), po 12000/14000. Ceny w `pricing_variant_price` nie zmieniały się (promocja ich nie zapisuje).

## Metoda

- **M1 (propagacja, R9):** promocja katalogowa 10% na kategorię-korzeń „Sporty wodne” (1 076 227 produktów)
  założona przez API panelu; co 5 s odczyt przebiegu `catalog_category_reindex`, kolejek RabbitMQ i Doctrine,
  `failed` i `index_total` ES. Koniec: przebieg zakończony, pusta kolejka `indexing`, brak `jobs`, dwa odczyty z rzędu.
  Wariant z 4 replikami `worker-indexing` zmierzony na zakończeniu tej samej promocji („Zakończ teraz”, PUT z końcem
  w przeszłości): ten sam przebieg odświeżenia na tych samych produktach.
- **M2 (listingi):** te same 5 listingów i skrypt co w SEARCH-COMPLETENESS (lista i fasety równolegle, zimny
  i ciepły odczyt, CPU ES z `cpu.stat`), 5 przebiegów, mediana; przy aktywnej promocji po propagacji.
- **M3 (wyszukiwanie równoległe):** mieszanka `tb.json` z SEARCH-COMPLETENESS, `baseline.py --mode open` 10, 20
  i 40 listingów/s.
- **M4 (sklep i Varnish):** 160 adresów sklepu (listingi, frazy, filtry, strony produktów) z `baseline.py urls`
  (ziarno 1363), `--mode single`, liczniki `varnishstat` przed i po.
- **M5 (ceny i koszyk):** 50 koszyków gościa po 4 linie w poddrzewie promocji i 200 odczytów
  `GET /api/v1/product-offers`, `--mode single` po 3 razy. Kontrakt `baseline.py` nie zna tych rodzajów odpowiedzi,
  więc czasy policzone z próbek ze statusem 200. Porównanie A/B kolejno: kod gałęzi, potem kod es-index (`develop`)
  na tym samym stosie, bez aktywnej promocji, w jednym oknie kilku minut.

## Wyniki

### M1: propagacja promocji kategorii (cel: 1 mln produktów w 15 min)

| Wariant | Partie `jobs` (215) | Dokumenty w ES | Czas do ostatniego | Średnio | CPU ES | `failed` |
|---|---|---|---|---|---|---|
| start promocji, 1 replika | 30 s | 1 076 227 | 831 s (13,9 min) | 1 295/s | 418 s (0,5 rdzenia) | 0 |
| koniec promocji, 4 repliki | ok. 25 s | 1 076 227 | 295 s (4,9 min) | 3 650/s | 344 s (1,2 rdzenia) | 0 |

Przebieg 1 repliki (dokumenty od startu): 1 min 15 tys., 3 min 104 tys., 5 min 261 tys., 7,5 min 483 tys., 10 min
768 tys., 13,2 min 1,02 mln. Pierwsze minuty są wolne: worker ok. 80% czasu czeka na Postgresa (`DataFileRead`,
zapytania stanów, stron produktów i cen), bo produkty poddrzewa są rozrzucone po identyfikatorach i strony idą
z dysku; CPU ES 15–50%, workera 8–16%, pula zapisu ES bez kolejki. Wariant 4 replik szedł już po rozgrzaniu cache
Postgresa tymi samymi stronami, więc jego przewaga to suma dwóch czynników, nie samo skalowanie.

### M2: listingi (`--mode single`, mediana 5 przebiegów, ms)

| Listing | Fasety zimne: baza → gałąź | Pełny zimny: baza → gałąź | Pełny ciepły | CPU ES ms: baza → gałąź |
|---|---|---|---|---|
| cały katalog | 466 → 564 | 466 → 564 (546–793) | 31 → 33 | 1189 → 1847 |
| kat. 2,0 mln | 107 → 126 | 107 → 126 | 14 → 17 | 355 → 678 |
| kat. 685 tys. | 45 → 46 | 45 → 46 | 22 → 22 | 254 → 438 |
| kat. 101 tys. | 17 → 18 | 17 → 18 | 13 → 12 | 121 → 249 |
| `kurtka` | 48 → 55 | 48 → 55 | 15 → 18 | 193 → 504 |

Lista zimna bez zmian (14–34 ms po obu stronach). Gałąź nie zmienia zapytań ani mappingu; różnica idzie za stanem
indeksu: 4,5 mln usuniętych dokumentów i 27 segmentów zamiast 14 (agregacje faset przechodzą więcej segmentów
i pomijają usunięte), oraz obciążeniem hosta (w czasie M2 biegły testy tej gałęzi). Nie rozdzieliłem tych czynników
(force merge był poza zakresem).

### M3: wyszukiwanie równoległe (`tb.json`, listingi, s)

| Tempo | CPU ES (rdzenie): baza → gałąź | Lista p50/p95/p99: baza | gałąź | Fasety p50/p95/p99: gałąź |
|---|---|---|---|---|
| 10/s | 0,98 → 1,00 | 0,039/0,168/0,218 | 0,023/0,161/0,548 | 0,011/0,093/0,448 |
| 20/s | 1,72 → 1,15 | 0,035/0,169/0,196 | 0,014/0,147/0,170 | 0,010/0,051/0,164 |
| 40/s | 3,64 → 2,26 | 0,061/0,249/1,209 | 0,016/0,155/0,176 | 0,012/0,082/0,293 |

Wszystkie 2400 odpowiedzi pełne. Bez pogorszenia wobec bazy; niższe CPU przy 20 i 40/s to najpewniej cache zapytań
ES rozgrzany przez M2 tuż przed (te same frazy częściowo się powtarzają), więc to nie jest zysk gałęzi.

### M4: strony sklepu i Varnish (sklep w trybie `dev`)

| Strony | Zimne p50/p95 (ms) | Ciepłe p50/p95 (ms) |
|---|---|---|
| listingi działów i głębokie | 317–350 / 373–421 | 281–287 / 318–376 |
| liście i filtry | 292–302 / 338–379 | 269–275 / 290–332 |
| frazy | 201–322 / 337–935 | 174–285 / 285–312 |
| strony produktu | 233 / 340 | 196 / 263 |

Varnish (odczyty katalogu przez serwer sklepu): +920 trafień, +486 chybień (65% trafień), 0 wyrzuceń LRU, 0 PURGE
w czasie przebiegu (propagacja zakończyła się wcześniej; opóźnione PURGE kolejki `scheduled` doszły przed M4).
8 z 320 próbek to 404: głębokie strony fraz poza liczbą wyników, ta sama odpowiedź na zimno i ciepło. Czas strony
w trybie `dev` to głównie render Next.js w trybie deweloperskim, więc M4 potwierdza tylko poprawne odpowiedzi
i działanie cache, nie budżet W1.

### M5: odczyt cen i koszyka (A/B na spokojnym stosie, ms)

| Odczyt | Gałąź p50 / p95 (3 przebiegi) | `develop` p50 / p95 (3 przebiegi) |
|---|---|---|
| koszyk gościa, zimny | 7,8–8,6 / 10,5–16,7 | 5,4–7,4 / 6,7–20,1 |
| koszyk gościa, ciepły | 7,5–8,4 / 11,4–15,2 | 5,3–7,6 / 6,7–33,4 |
| oferty produktu, zimne | 4,8–6,0 / 7,0–15,7 | 4,1–5,2 / 5,3–11,1 |
| oferty produktu, ciepłe | 4,8–6,1 / 7,6–18,6 | 4,0–5,3 / 5,7–10,8 |

Przy aktywnej promocji (ten sam host, równolegle z testami) gałąź: koszyk p50 8,3–12,1, oferty p50 8,1–11,2.

## Wnioski

- **Cel R9 spełniony na granicy:** 1,08 mln produktów w 13,9 min przy 1 replice `worker-indexing`, bez błędów,
  na obciążonym hoście. Wąskim gardłem jest odczyt Postgresa z dysku przy budowie dokumentów, nie ES ani partie
  `jobs` (30 s). Więcej replik pomaga (4,9 min w wariancie 4 replik, z rozgrzanym cache), więc zapas jest w skalowaniu
  workera, bez zmiany kodu. Nie sprawdzałem 10 mln produktów naraz ani serwera produkcyjnego.
- **Listingi i wyszukiwanie:** zapytania bez zmian; fasety na zimno +4–21% i więcej CPU ES po masowym odświeżeniu,
  co przypisuję usuniętym dokumentom i segmentom (nierozdzielone od obciążenia hosta). Masowa promocja zostawia
  w indeksie usunięte dokumenty proporcjonalne do liczby produktów; strojenie łączenia segmentów to #781.
- **Koszyk:** wycena kombinacji promocji dla każdej metody dostawy (R13) kosztuje ok. +2,5 ms na odczyt koszyka
  (p50 ok. 8 ms wobec 5,5 ms); budżet W5 to p50 50 ms. Odczyt ofert bez mierzalnej różnicy.
- **Nie zmierzone:** budżety stron sklepu (sklep w trybie `dev`), test obciążeniowy k6 całego ruchu (W10) i wpływ
  propagacji na listingi w trakcie jej trwania.

## Polecenia

Skrypty pomocnicze leżały poza repo (`/tmp`) i składały wyłącznie wywołania istniejących narzędzi.

```text
# M1 (z worktree es-index, kod gałęzi przez bind mount)
docker compose -f compose.yaml -f docs/reports/es-index-2026-12-12/measure.override.yaml -f <override z apps/api tej gałęzi> \
  up -d --no-deps --no-build api worker worker-indexing worker-jobs worker-notifications worker-payments worker-relay worker-scheduled
bin/console doctrine:migrations:migrate                     # w esidx-api-1
POST /api/v1/admin/promotions  {"type":"catalog","benefitKind":"percent","benefitValue":10,"categoryId":"6f62a979-…",…}
… up -d --no-deps --no-build --scale worker-indexing=4 worker-indexing
PUT /api/v1/admin/promotions/{id}  (endsAt = teraz)
# M2, M3: skrypty SEARCH-COMPLETENESS (listings.sh 5×, tput.sh tb.json 2 10 20 40)
# M4
python3 load/baseline.py urls http://localhost:48302 http://localhost:48300 mix.json --listings 120 --products 40 --seed 1363
python3 load/baseline.py run mix-store.json m4.jsonl --mode single;  varnishstat -1 przed i po
# M5
python3 load/baseline.py run m5.json m5.jsonl --mode single          # 3× na kodzie gałęzi, 3× na kodzie es-index
# powrót
bin/console doctrine:migrations:migrate 'DoctrineMigrations\Version20261213100000AddParameterReindexRuns'
docker compose -f compose.yaml -f docs/reports/es-index-2026-12-12/measure.override.yaml up -d --no-deps --no-build --scale worker-indexing=1 <usługi>
```

Wspólny `var/cache` przez bind mount: po przełączeniu kodu `bin/console cache:pool:clear cache.global_clearer`
(pula `cache.oidc` trzymała klucze Keycloaka innego stosu i logowanie do panelu dawało 401).
