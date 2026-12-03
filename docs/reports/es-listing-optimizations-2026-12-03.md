# Optymalizacje listingu Elasticsearch, 2026-12-03

Rewizja: gałąź `claude/elasticsearch-shop-audit-364d4c` (commity `d438b681`, `3d2f7784`, `13f31ec4`, `f1be736c`).
Dane: lokalny stos `perf-server`, profil `server` (10 mln produktów, 9,8 mln dokumentów), indeks
`products_20261129173556540_f487e9`, `document_version` 2, `definition_hash` `e0c55aeb…9de36`; `isCurrent` dla kodu tej
rewizji: prawda (zmiany nie dotykają mappingu ani formatu dokumentu). ES 9.4, 1 shard, sterta 2 GB, kontener 8 GB / 16
rdzeni.

## Metoda i ograniczenia

- Szczebel 2 (`perf`): zapytania `_msearch` budowane przez kod starej i nowej rewizji (83 listingi: kategorie, filtry
  osi, ceny, sorty, frazy, głębokie strony), wysyłane wprost do ES stosu `perf-server`. CPU z cgroup kontenera ES
  (`cpu.stat` `usage_usec`, `nr_throttled`), request cache z `_nodes/stats`. Pomiar przez API (Symfony + PHP) nie był
  możliwy: uruchomienie kontenera z sekretami stosu `perf-server` zostało odrzucone przez zabezpieczenie sesji.
- Host współdzielony z innymi sesjami: wyniki są **porównawcze** (stara i nowa wersja naprzemiennie, po 2–3
  powtórzenia, rozrzut podany zakresem). Nie są pomiarem budżetu W1–W20 ani wynikiem serwera.
- Poprawność: `total` i fasety wszystkich 83 listingów identyczne w starej i nowej wersji, 0 błędów.

## Wdrożone zmiany i wyniki

| Zmiana | Wynik |
|---|---|
| `total` liczony w grupie faset o warunkach strony (albo w osobnym wyszukiwaniu `size: 0`), strona bez `track_total_hits` (pozwala na przycinanie sortu) | zimny przebieg sekwencyjny 83 listingów: CPU ES 10,3–11,0 s → 9,1–9,35 s (−12%) |
| Strona wyników `request_cache: false`, fasety `true` | razem z powyższym: CPU 8,9–9,1 s (−15…−18%), czas 5,6–5,7 s → 4,6 s (−17%), request cache po przebiegu 2,65 MB → 0,16 MB |
| Scenariusz presji cache (popularne listingi, crawl 357 różnych głębokich stron P8, znów popularne) | popularne po crawlu 8,1–8,4 s → 3,8 s (−54%), evictions 474 → 0, cały scenariusz 87,8–90,8 s → 85,1–85,8 s |
| Kompromis: ta sama mieszanka ×3, 8 równolegle (powtórki identycznych stron w oknie odświeżenia) | CPU 11,6–12,0 s → 17,3–18,0 s, czas 1,6–1,9 s → 2,4–2,5 s; powtórki stron trzyma Varnish (60 s), więc do ES trafiają rzadko |
| Brak reindeksacji przy zmianie poziomu, która nie zmienia „możliwy do kupienia” (in ↔ low) | dokument byłby identyczny (cena „od” i dostępność liczone tylko z wariantów kupowalnych); mniej zapisów ES i odczytów PG po stronie workera; nie mierzono przepustowości workera |

CPU throttling: 0 we wszystkich przebiegach. RAM ES bez zmian (zmiany nie dotykają sterty ani mappingu).

## Zbadane, niewdrożone

- **Klucz remisu liczbowy zamiast UUID** (`id` keyword): głębokie strony (`from` 4752) −36…−52% (wszystko/nazwa 306 →
  212 ms, wszystko/cena 301 → 156, dział/nazwa 244 → 117, dział/cena 86 → 49), strona 1 ok. −10%. Trzeci klucz `id`
  zabiera cały zysk; dwa pola `long` (zastępczo `version` + `product_version`) go zachowują. Ścisła unikalność wymaga
  UUID w dwóch polach `long` (`id_hi`, `id_lo`): zmiana mappingu, `DOCUMENT_VERSION` i pełna przebudowa, także na
  worf.pl → **decyzja właściciela**.
- **Uproszczenie modelu i faset**: koszt zimnego listingu (suma `took` 8,8 s): grupy tokenów 52,7% (grupa całego
  katalogu ok. 315 ms na listing, wspólna dla stron i sortów, w cache do odświeżenia), strona + top-1 ceny 23,8%,
  `nested` 15,6%, fraza 7,6%, pary 0,3%. Nie znaleziono tańszego modelu o tej samej semantyce: OR w osi wymaga
  deduplikacji, liczby wartości przy cenie wymagają `nested`; materializowane liczniki odłożone decyzją właściciela.
- **Sortowanie indeksu**: `[sort_path, name.sort, id]` pomogłoby tylko stronom liścia po nazwie, które już kosztują
  7–37 ms; sort po nazwie na początku traci lokalność kategorii. Weryfikacja wymaga przebudowy 10 mln → nie wykonano.
- **1/2/4 shardy**: nie wykonano (3 przebudowy 10 mln po ok. 40 min i 11 GB przy pracy innych sesji); jeden shard jest
  zasadą specyfikacji z warunkami właściciela.
- **Symfony**: ścieżka listingu nie czyta PostgreSQL; `getMapping` panelu z `filter_path` jest tani. Bez zmian.
- **Zasoby**: page cache 3,5 GB wobec indeksu 11 GB (1,6 mln refaultów stron plików od startu): indeks nie mieści się
  w pamięci, więc zimne przebiegi czytają dysk. Throttling 0; konkurencji ES z PG na ścieżce listingu brak.
