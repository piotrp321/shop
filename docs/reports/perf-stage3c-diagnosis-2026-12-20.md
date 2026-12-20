# PERF etap 3c – diagnoza kosztów W10 na worf.pl (2026-12-20)

Raport niezmienny. Uzupełnia diagnozę przed etapem 4 (polecenie właściciela 2026-12-20): rzeczywisty pomiar W10
przez Varnish, profile API, natywne narzędzia PostgreSQL i ES, event loop Node.js, rozbicie CPU węzła, podział
32 GB i korekta W15. Pomiar W10 opisuje `docs/reports/perf-stage3b-data-2026-12-20.md` (przebiegi `s025`, `s05`,
`s05b`). Ten raport wylicza koszty z tamtych danych i dokłada pomiary bez obciążenia z 2026-12-20, 19:30–20:15
czasu polskiego, na wydaniu 7e5a8a4b6 (worf.pl, 8 vCPU, 32 GB, 10 mln produktów).

## Źródła

| Co | Narzędzie | Kiedy |
|---|---|---|
| CPU i pamięć kontenerów, tryby CPU węzła | sampler cAdvisor i node-exporter (`analysis-sampler.txt`) | `s025`, `s05`, `s05b` |
| Zapytania PostgreSQL | `pg_stat_statements` po 16 min `s05` (`pg-top.txt`) | `s05` |
| Wątki i wolne zapytania ES | `hot_threads` ×2, slowlog ≥ 500 ms | `s05` |
| Statystyki ES: cache, segmenty, grupy wyszukiwań | `_stats`, `_nodes/stats` | 19:30–20:10 |
| Rozmiary tabel PostgreSQL | `pg_total_relation_size` | 19:40 |
| Liczniki Varnisha | `varnishstat` | przed i po przebiegach, 20:00 |
| Zapytania SQL, pamięć i czas na trasę API | Symfony Profiler, `api-profiler`, 30 żądań | 20:08 |
| Czas funkcji PHP | SPX (`wt`, `ct`, `zm`), 4 trasy | 20:10 |
| Czas trasy API w trybie produkcyjnym (worker) | `curl` z klastra do Service `api`, 6 powtórzeń | 20:12 |
| Event loop i profil CPU sklepu | `perf_hooks` ELU i opóźnienie, profil CPU 60 s | `s025`, `s05b` |

Sentry Tracing nie był zbierany. Włączenie próbkowania (`traces RATE=`) restartuje pody aplikacji, a profile
i statystyki baz dały już rozkład czasu na trasę i zapytanie. Surowe dane leżą poza repozytorium
(`~/perf-out/stage3b-2026-12-20/`), bo zawierają tokeny i dane osobowe.

## 1. Wnioski

1. **Węzeł zużywa ok. 220 ms CPU na odsłonę**, czyli dwa razy więcej niż szacunek etapu 3 (87–114 ms). Przy
   `s025` (33,4 odsłony/s ze wszystkimi ścieżkami w 1/4 tempa) to 7,39 rdzenia realnej pracy, a przy `s05b`
   (37,6 odsłony/s) 7,9 rdzenia. Węzeł jest nasycony już przy 1/4 wymaganego ruchu.
2. **Budżet W15 przy obciążeniu nominalnym to ok. 75 ms CPU na odsłonę**, nie 37 ms (sekcja 2). Luka jest
   ok. trzykrotna i nie zamyka jej jedna poprawka. Lista poprawek z pomiarów daje razem szacunkowo ok. 70–100 ms
   na odsłonę (sekcja 10). Ocenę osiągalności W10 da dopiero pomiar po wdrożeniu poprawek, nie ten raport.
3. **Najdroższy jest Elasticsearch: 65 ms na odsłonę, z czego ok. 35 ms to fasety.** Zapytanie faset kosztuje
   średnio 85 ms czasu fazy query ES (strona wyników 34,5 ms). Gorące wątki to agregacje `terms` po pełnym zbiorze
   kategorii. Cache zapytań ES się przelewa (5% trafień), a cache wyników żyje najwyżej 5 s.
4. **PostgreSQL czeka na dysk przy indeksowaniu po zmianach cen, nie przy stronach.** Cztery najdroższe zapytania
   (1,81 mln ms w 16 min) to odczyty `ProductIndexing::reindexEach` po `VariantPriceChanged`
   i `StockLevelChanged`: dane produktu, warianty z kategoriami, ceny i stany ok. 6 produktów naraz, po 10–19 ms,
   z odczytem z dysku. Listing API nie czyta PostgreSQL poza drzewem kategorii (Symfony Profiler: 4 zapytania,
   z czego 3 to ustawienia sesji).
5. **API samo w sobie jest tanie:** produkcyjne trasy odpowiadają w 5–20 ms przy ciepłym cache baz, a zimne zapytanie
   faset w 126 ms. Za 503 (`no_slot`) stoją sloty zajęte czekaniem na wolny ES, nie praca PHP.
6. **Varnish przegrywa przez pamięć i purge listingów:** dwa OOMKill przy `malloc` 512 MB i limicie 768 MiB
   wyczyściły cache w trakcie pomiaru, a zapisy cen co 30 s czyszczą prawie wszystkie listingi kategorii (sekcja 7). Strony produktu trafiają w 8–11%, bo w 10 mln produktów każda odsłona to inny adres. Tak
   będzie przy każdym cache.
7. **Sklep jest głodzony, nie przeciążony własną pracą:** pętla zdarzeń jest zajęta w 100% (ELU 1,0) przy
   0,35–0,42 rdzenia na replikę. Proces więc ponad połowę czasu czeka w kolejce CPU. W profilu sklepu GC to 14–15%.
8. **CPU spoza aplikacji to ok. 0,65 rdzenia** (sekcja 3): k3s, kontener runtime i kernel (softirq). `steal`
   i `iowait` to dalsze 0,27 rdzenia, a generator k6 na tym samym węźle 0,19–0,23 rdzenia.

## 2. Korekta W15 i budżet CPU na odsłonę

W15 („CPU węzła do 70%”) obowiązuje przy obciążeniu nominalnym, czyli scenariuszu `nominal`: połowa wymaganej
przepustowości każdej ścieżki, 75 stron/s razem z listingiem API, zamówieniami i zapisami w połowie tempa. Budżet to
70% × 8 vCPU = 5,6 rdzenia, czyli **ok. 75 ms CPU na odsłonę**, wliczając zapisy, zamówienia i pracę w tle.
Plan (`plan.md`, „Stan”) dzielił 70% przez 150 stron/s i liczył 37 ms. To błąd: przy pełnym tempie (W10) W15 nie
ogranicza CPU. Ogranicza je W1: przy nasyceniu rosną kolejki, więc realny budżet pełnego tempa to ok. 45–53 ms na
odsłonę (85–100% z 8 vCPU przez 150 stron/s).

Zmierzony koszt przy `s025` (33,4 odsłony/s, 7,39 rdzenia bez `steal` i `iowait`):

| Usługa | rdzenie | ms CPU na odsłonę |
|---|---|---|
| Elasticsearch | 2,18 | 65 |
| sklep (4 repliki) | 1,57 | 47 |
| API (1 replika) | 1,01 | 30 |
| PostgreSQL | 0,78 | 23 |
| `store-checkout` (2 repliki) | 0,50 | 15 |
| Varnish | 0,25 | 7 |
| workery, RabbitMQ, Redis, inne pody | ok. 0,25 | 7 |
| generator k6 (artefakt pomiaru) | 0,19 | 6 |
| k3s, runtime, kernel (sekcja 3) | ok. 0,66 | 20 |
| **razem** | **7,39** | **ok. 220** |

Koszt na odsłonę przy nasyceniu jest zawyżony (kolejka CPU, GC, przełączanie kontekstu), więc przy 70% obciążenia
będzie niższy. Ile niższy, pokaże dopiero pomiar po poprawkach.

## 3. CPU poza kontenerami aplikacji

Przy `s025` węzeł był zajęty w 95,7% (7,66 vCPU): `user` 77,0%, `system` 13,4%, `softirq` 2,0%, `iowait` 1,6%,
`steal` 1,7%. Suma kontenerów to 6,73 rdzenia. Różnica 0,93 rdzenia rozkłada się tak:

- `steal` 0,14 i `iowait` 0,13: to nie praca węzła, tylko czas liczony jako zajęty;
- `softirq` 0,16: obsługa sieci w kernelu, nieprzypisana do cgroup podów (ruch między podami: Varnish, sklep, API,
  ES, PostgreSQL po sieci overlay);
- k3s (serwer API, kubelet, containerd, flannel, iptables): ok. 0,3 rdzenia także bez ruchu (`kubectl top`: węzeł
  557m przy podach ok. 250m);
- reszta ok. 0,2 rdzenia: monitoring (Alloy 20–29m) i kernel pod obciążeniem.

Pozostałe koszty CPU są więc zidentyfikowane. Część zależna od ruchu (softirq, część kernela) maleje razem z liczbą
żądań między usługami.

## 4. API: profile

Symfony Profiler (30 żądań, `api-profiler`, tryb `classic` z debugiem):

| Trasa | SQL | czas SQL | wywołania ES |
|---|---|---|---|
| `/api/v1/categories` | 4 (1 drzewo + 3 ustawienia sesji) | 2,0–2,3 ms | 0 |
| `/api/v1/products?category=…`, `?q=…` | 4 (drzewo kategorii + 3 ustawienia) | 1,1–1,6 ms | 1 |
| `/api/v1/product-facets?…` | 4 (jw.) | 1,2–1,9 ms | 1 |
| `/api/v1/product-offers?productId=…` | 9 (produkt, ceny, promocje, stany) | 2,7–10,7 ms | 0 |
| `/api/v1/products/{id}/similar` | 0 | 0 | 1 |

- **Brak N+1** na ścieżkach sklepu: liczba zapytań nie zależy od liczby produktów.
- **Drzewo kategorii przy każdym listingu i fasetach:** `SELECT … FROM catalog_category ORDER BY path` (180
  kategorii) idzie 32 115 razy w 16 min (33,6/s, 3,6 ms, 116 s czasu bazy), choć `/categories` trafia w Varnishu
  w 100%. W SPX budowa drzewa (`CategoryTreeBuilder`, `CategoryTree::index`, `CategoryId::fromString` ×832) to
  ok. 2–3 ms na żądanie.
- **SPX w trybie debug** pokazuje 70% czasu w sprawdzaniu świeżości kontenera (`ResourceCheckerConfigCache::isFresh`).
  To koszt profilera, nieobecny w trybie worker produkcji.
- **Produkcja (worker, Service `api`, 6 powtórzeń):** kategorie 5–7 ms, listing kategorii 14–22 ms, wyszukiwanie
  12–14 ms, fasety 7–15 ms (pierwsze zimne 126 ms), `product-offers` 6 ms (zimne 28 ms), `similar` 13–18 ms,
  `reviews` 3–7 ms.

API odpowiada za 30 ms CPU na odsłonę, bo jedna odsłona listingu woła 2–3 trasy, a 503 i ponowienia dokładają pracy.
Zysk w samym PHP jest mały. Koszt siedzi w ES i w liczbie wywołań.

## 5. Elasticsearch

- **Grupy wyszukiwań** od startu węzła (44 h): `store-facets` 69 987 zapytań, średnio 85,4 ms fazy query;
  `store-page` 128 890, 34,5 ms; `store-similar` 43 051, 14,4 ms. Fasety to 54% czasu zapytań sklepu.
- **Gorące wątki (`s05`):** 10 najgorętszych to wątki `search`. Stos to
  `GlobalOrdinalsStringTermsAggregator` → `FiltersAggregator` → `DenseConjunctionBulkScorer`, czyli liczenie faset
  po wszystkich dokumentach kategorii. Wątki są na CPU w 13–27%, resztę czasu czekają (kolejka CPU nasyconego węzła
  i strony z dysku).
- **Slowlog ≥ 500 ms (`s05`):** 2037 wpisów, z czego fasety 1460 (p50 864 ms, p95 1733 ms) i strony wyników 541.
- **Cache zapytań:** 213,9 MB z 10% sterty 2 GB, 700 wpisów, 328 819 dodanych i 328 119 usuniętych. Trafienia
  615 tys. na 12,1 mln chybień, czyli 5%. Przy 40,07 mln dokumentów Lucene (produkty z zagnieżdżonymi wariantami)
  cache mieści naraz ułamek filtrów, więc się przelewa.
- **Cache wyników:** 0 B, 76,8 tys. trafień na 379 tys. chybień. Jeden shard i odświeżanie co 5 s przy ciągłych
  zapisach cen unieważniają go przy każdym odświeżeniu.
- **Indeks:** 12,5 GB, 14 segmentów, 7,91 mln usuniętych dokumentów (20%) po aktualizacjach, które wyszukiwanie
  nadal przegląda. Kontener ma 4,9 GB cache plików przy limicie 8 GiB, więc indeks nie mieści się w pamięci.

## 6. PostgreSQL

Najdroższe zapytania `s05` (16 min):

| Zapytanie | wywołania | razem | średnio | wiersze na wywołanie | bloki z dysku |
|---|---|---|---|---|---|
| stany `inventory_stock_item … = ANY` | 25 590 | 481 s | 18,8 ms | 17,7 | 732 tys. |
| produkt z wariantami (`DbalVariantSource::ofProducts`) | 28 735 | 477 s | 16,6 ms | 17,9 | 456 tys. |
| warianty z kategoriami (`GetVariantCategoriesHandler`) | 42 915 | 432 s | 10,1 ms | 15,5 | 424 tys. |
| ceny `pricing_variant_price … = ANY` | 42 857 | 422 s | 9,9 ms | 11,6 | 479 tys. |
| drzewo kategorii | 32 115 | 116 s | 3,6 ms | 180 | 0 |

- Pierwsze cztery wołają handlery odświeżania indeksu (`RefreshProductOnPriceChange`,
  `RefreshProductOnStockLevelChange`) przez `ProductIndexing::reindexEach`. Każda zmiana ceny jednego wariantu
  przebudowuje cały dokument produktu, więc czyta produkt, wszystkie warianty, ich kategorie, ceny i stany. Przy
  37,6 zapisu/s to ok. 1,9 s czasu bazy na sekundę, w większości oczekiwanie na odczyt (`DataFileRead`) przy CPU
  PostgreSQL 0,8–0,9 rdzenia.
- **Gorące tabele z indeksami mają ok. 34 GB:** `catalog_product` 13 GB + 3,9 GB, `catalog_product_variant`
  3,7 + 6,3 GB, `pricing_variant_price` 2,7 + 1,1 GB, `inventory_stock_item` 2,4 + 1,4 GB. PostgreSQL ma limit
  10 GiB, a jego cache plików jest przy limicie (10,2 GB). Zapisy w modelu ruchu trafiają w losowe warianty z 30 mln,
  więc żaden realny przydział pamięci nie zmieści tego zbioru. Pomaga tylko czytanie mniejszej liczby stron
  na zapis.

## 7. Varnish

- Dwa OOMKill kontenera w trakcie przebiegów (`restartCount` 2, `OOMKilled`). Każdy wyczyścił cache, co łamie też
  W15 („żaden kontener powyżej 85% limitu pamięci”). Przyczyna: `malloc` 512 MB plus narzut obiektów, wątków i xkey
  przekracza 768 MiB.
- Trafienia (`s025` / `s05`): strony ogółem 28 / 33%, kategoria 46 / 53%, wyszukiwanie 40 / 52%, z filtrami 2–7%,
  produkt 8–11%.
- **Listingi żyją w praktyce najwyżej ok. 30 s, choć mają TTL 24 h.** Każda zmiana ceny albo stanu dopisuje kategorie
  produktu i ich przodków do okna grupowanych purge (F9, `docs/features/frontend-cache/spec.md`, 30 s). Przy 19–38
  zapisach/s na losowych produktach okno 30 s obejmuje 570–1130 produktów, czyli praktycznie każdą ze 133 kategorii
  liści i wszystkich przodków. Każdy purge czyści więc prawie wszystkie listingi kategorii. Stąd trafienia kategorii
  46–53% zamiast wyższych w rozkładzie Zipfa. Wyszukiwarka ma TTL 30 s z założenia.
- `/api/site` (taki sam dla wszystkich, stały dla wdrożenia, `Cache-Control: public, max-age=300`) i
  `/api/cart/summary` (z sesją konta) idą z Ingressu prosto do `store-checkout`, po jednym na odsłonę (33,4/s każde).
  Razem z koszykiem i kasą to ok. 82 żądania/s, ok. 6 ms CPU na żądanie, czyli 15 ms `store-checkout` na odsłonę.

## 8. Node.js (sklep)

- ELU 1,0 i opóźnienie pętli p99: mediana 85 ms przy 0,25, 329–351 ms przy 0,5. Replika zużywa 0,35–0,42 rdzenia
  przy zajętej w 100% pętli, więc czeka na CPU węzła. Więcej replik tego nie zmieni, dopóki węzeł jest nasycony.
- Profil CPU sklepu: `next-server` 34–36%, wewnętrzne funkcje Node 19%, GC 14–15%. Bez zmiany frameworka zostaje
  strojenie GC (`--max-semi-space-size`) i mniej żądań do procesu.

## 9. Podział 32 GB

Stan pod obciążeniem: cache plików węzła 17–18 GB, z czego PostgreSQL 10,2 GB (przy limicie) i ES 4,9 GB; wolne
0,3–1,9 GB. Suma limitów podów `shop` to 38,1 GiB (przy rzeczywistym zużyciu poniżej), a pozostałe pody i system
zajmują ok. 6–7 GB.

Rekomendacja, do zmierzenia przed i po w jednym przebiegu:

| Usługa | teraz | rekomendacja | uzasadnienie |
|---|---|---|---|
| Varnish | `malloc` 512 MB, limit 768 MiB | `malloc` 1 GB, limit 1,5 GiB | usuwa OOMKill (W15) i czyszczenie cache; więcej listingów i wyszukiwań mieści się w Zipfie |
| ES | sterta 2 GB, limit 8 GiB, cache zapytań 10% | sterta 3 GB, cache zapytań 20% (600 MB), limit 12 GiB | indeks 12,5 GB (ok. 10 GB po scaleniu usuniętych) prawie mieści się w cache plików; cache zapytań się przelewa |
| PostgreSQL | limit 10 GiB, `shared_buffers` 1 GB | bez zmian (najwyżej 9 GiB) | zbiór gorący 34 GB nie zmieści się w żadnym wariancie; odczyty zmniejsza poprawka indeksowania (sekcja 10, P3) |
| reszta | ok. 6–7 GB | bez zmian | — |

Bilans: ES +4 GiB i Varnish +0,75 GiB biorą się z wolnych 0,3–1,9 GB i z cache plików innych procesów. Tę zmianę
trzeba zmierzyć: jeśli cache plików PostgreSQL spadnie poniżej ok. 8 GB, odczyty indeksowania wydłużą się.
Zmiana limitów to zmiana chartu w PR, bez zmiany serwera.

## 10. Backlog z pomiarów (od największego zysku)

Zysk w ms CPU na odsłonę wobec 220 ms; szacunek z udziałów zmierzonych wyżej, do potwierdzenia pomiarem przed i po.

| # | Poprawka | Dowód | Szacowany zysk | Rodzaj decyzji |
|---|---|---|---|---|
| P1 | Cache odpowiedzi faset (kategoria albo fraza i filtry) w API albo Varnishu, unieważniany jak strony listingu | fasety ok. 35 ms ES na odsłonę, 85 ms na zapytanie, cache ES bezużyteczny przy zapisach | 18–25 ms | architektura: nowy cache (wymaga zgody) |
| P2 | Pamięć Varnisha (sekcja 9) | 2 OOMKill, cache czyszczony w pomiarze | 8–15 ms (wyższe trafienia) i W15 | chart |
| P3 | Odświeżenie indeksu po zmianie ceny lub stanu bez czytania całego produktu (częściowa aktualizacja dokumentu albo odczyt tylko zmienionych pól) | 4 zapytania, 1,81 mln ms w 16 min, odczyt z dysku | 12–18 ms (PostgreSQL i I/O) | architektura indeksowania |
| P4 | Sterta i cache zapytań ES (sekcja 9) oraz scalenie usuniętych dokumentów (`expunge_deletes` przy niskim ruchu) | cache zapytań 5% trafień, 20% usuniętych dokumentów | 5–15 ms (niepewne, do pomiaru) | chart / operacja |
| P5 | `/api/site` w Varnishu (stały dla wdrożenia, purge z tagiem `pages`) | 33,4/s do `store-checkout`, ok. 6 ms na żądanie | 3–6 ms | zmiana VCL i Ingressu |
| P10 | Dłuższe okno purge listingów po zmianach cen i stanów (F9, dziś 30 s) albo purge tylko listingów, w których zmieniona cena zmienia stronę | przy 19–38 zapisach/s purge co 30 s czyści prawie wszystkie listingi; trafienia kategorii 46–53% | 8–15 ms | zmiana specyfikacji F9 i świeżości listingów (decyzja właściciela) |
| P6 | Drzewo kategorii w pamięci procesu API (wersja jak w cache drzewa) zamiast odczytu i budowy przy każdym żądaniu | 33,6/s × 3,6 ms PostgreSQL + 2–3 ms PHP | 5–7 ms | kod API |
| P7 | Strojenie GC Node (`--max-semi-space-size`) | GC 14–15% profilu sklepu | 3–5 ms | konfiguracja obrazu |
| P8 | Generator k6 poza węzłem albo odejmowany w ocenie W15 | 0,19–0,23 rdzenia | 6 ms (artefakt pomiaru) | metoda pomiaru |
| P9 | Druga replika API przy 16 slotach (odporność, nie CPU) | 2257 `no_slot` przy zajętych slotach | 0 ms CPU, mniej 503 | chart |

Razem P1–P8 i P10 to ok. 70–100 ms, czyli 120–150 ms na odsłonę przed zmniejszeniem kosztów nasycenia. Kolejność wdrażania:
najpierw P2, P5, P6, P7 i P9 (chart, VCL i drobny kod, bez decyzji architektury), potem pomiar `s025`. Następnie P1,
P3 i P10 po decyzji właściciela (architektura albo specyfikacja), P4 z pomiarem. Warianty sprzętowe nie wracają, dopóki
poprawki nie są wdrożone i zmierzone.

Poza listą: strona produktu nie zyska na cache HTML (8–11% trafień w 10 mln produktów), a praca samego Next.js jest
poza zakresem (decyzja właściciela).
