# Cache HTML sklepu: porównanie A–E i rekomendacja (2026-12-07)

Podsumowanie dla właściciela do wyboru wariantu z `docs/features/frontend-cache/spec.md`. Dopełnia raport
`frontend-cache-recommendation-2026-12-07.md` (A/B/C) o warianty D i E. Pomiary:
`frontend-cache-benchmark-2026-12-07.md` (A/B/C, PR #1251) i `frontend-cache-benchmark-de-2026-12-07.md` (D/E,
PR #1258). Implementacja D i E: gałąź `perf/frontend-cache-d` (`fad9fa70`, wersja tylko do benchmarku). Niczego nie
wdrażano na worf.pl.

## Warianty

| | HTML stron katalogu | RSC (nawigacja klienta) | cache stron w sklepie |
|---|---|---|---|
| A (obecny) | ISR w Redisie cache | ISR w Redisie cache | wspólny Redis 256 MB |
| B | Varnish | render przy każdym żądaniu | brak |
| C | Varnish | ISR w Redisie cache | wspólny Redis 256 MB |
| D | Varnish | Cache Components | lokalny w każdej replice, 2 × 128 MB |
| E | lokalny cache Next (Varnish tylko rozkłada ruch) | jak D | jak D |

## Wyniki w skrócie

Lokalny stos, 10 mln produktów, pula 1 mln stron, 1 replika sklepu, bez limitu CPU. Wartości porównawcze, po jednym
przebiegu na tryb. D i E mierzono przy 10 it/s, bo przy 25 it/s (punkt pomiaru A/B/C) się przeciążają.

| | A | B | C | D | E |
|---|---|---|---|---|---|
| CPU sklepu, ms/odsłonę (pierwszy przebieg po rozgrzewce) | 40,2 | 39,8 | 39,0 | 89,6 | 83,6 |
| CPU sklepu, ms/odsłonę (rozgrzany, 25 it/s) | 40,7 | 33,9 | 33,1 | — | — |
| maks. przepustowość | 39,8 it/s | 39,8 it/s | 39,8 it/s | 19,8 it/s | 19,8 it/s |
| granica przepustowości | Elasticsearch | Elasticsearch | Elasticsearch | sklep (Node) | sklep (Node) |
| p95 na kroku 40 it/s | 1611 ms | 272 ms | 597 ms | przeciążony | przeciążony |
| 25 it/s | działa | działa | działa | 39% błędów | przeciążony |
| trafienia cache stron w sklepie | ISR 46% | — | ISR 44% | HTML 3–12%, RSC 13% | HTML 13%, RSC 14% |
| unieważnianie na wszystkich replikach | tak (wspólny Redis) | tak (Varnish) | tak | tak, 1,4–2,8 s (2 repliki) | jak D |
| pamięć przy rewalidacji tagów | stała | stała | stała | +205 MiB na milion różnych tagów, bez zwalniania | jak D |
| warstwy cache stron | 1 | 1 | 2 | 2 | 1 |

## Dlaczego D i E są słabe

1. **Lokalny cache w procesie prawie nie trafia.** Wpis strony produktu to ok. 106 KiB (HTML i RSC), listingu
   220–250 KiB. 128 MB mieści ok. 1,2 tys. produktów przy puli miliona stron: trafienia 3–13% wobec ok. 45% wspólnego
   Redisa w A i C. Każda replika ma własną kopię i rozgrzewa się osobno, więc z liczbą replik trafień nie przybywa.
2. **Chybienie kosztuje tyle samo co w C** (produkt 67 wobec 58 ms CPU), a trafienie 6–9 ms. O wyniku decyduje więc
   liczba chybień, a nie sam koszt renderu.
3. **RSC listingów nigdy nie trafia do cache** i kosztuje ok. 2× render w B (96–108 wobec 50–61 ms). Ok. 9% CPU sklepu
   to ścieżka błędu przerwanego prerenderu (`onError`, `DetermineComponentFrameRoot`). To słabość wersji do benchmarku,
   którą można by poprawić, ale nie zmienia wniosku: nawet bez niej D zostaje przy trafieniach ok. 12% wobec 45% w C.
4. **Pamięć rośnie z każdym nowym tagiem.** `revalidateTag` zostawia w procesie każdy rewalidowany tag do restartu
   (ok. 215 B na tag). Przy 10 mln produktów i stałych zmianach cen i stanów replika rośnie do restartu. Obejściem jest
   własny handler cache, który zadanie dla D i E wykluczyło.
5. **E ≈ D**, bo HTML w Varnishu w D trafia tylko w ok. 17% odsłon HTML (pula miliona stron, tak samo w C). O wyniku
   B i C decyduje nie sam Varnish, tylko to, że chybienie Varnisha kończy się jednym tanim renderem albo trafieniem
   we wspólny ISR, a nie w mały cache jednego procesu.

Co działa w D i E: unieważnianie na każdej replice (nowa cena na obu replikach i w Varnishu po 1,4–2,8 s, 12/12 prób),
świeżość indeksu jak w A/B/C (p95 5,9–6,8 s), kolejki bez zaległości.

## Rekomendacja: wariant B (bez zmian)

Kolejność według obu raportów: **B ≈ C > A > D ≈ E.**

- B ma przepustowość i CPU C przy jednej warstwie cache stron i bez `redis-cache`; pozwala usunąć własny handler ISR,
  łatkę Next.js i rewalidację w sklepie (lista w `frontend-cache-recommendation-2026-12-07.md`).
- D i E odpadają: o połowę mniejsza przepustowość, ok. 2× CPU sklepu na odsłonę i nieograniczony wzrost pamięci przy
  rewalidacji tagów. Cache Components z natywnym cache w procesie nie pasują do katalogu z długim ogonem stron na
  kilku replikach; dają zysk dopiero ze wspólnym handlerem (`cacheHandlers`), czyli z warunkami ADR
  `storefront-framework.md` (zgłoszenie #1188), które dalej nie są spełnione.
- Gałąź `perf/frontend-cache-d` nie jest do merge'a; po wyborze wariantu można ją usunąć.

Warunki przed wdrożeniem B i decyzje właściciela są takie jak w `frontend-cache-recommendation-2026-12-07.md`
(R3, świeżość listingu, stary slug i kategorie, 24 h starego HTML po wyczerpanych ponowieniach).

## Nieukończone pomiary

- D i E na 4 replikach i soak 30–60 min (pominięte: wyniki jednej repliki nie były obiecujące; soak trwał 15 min);
- licznik renderów i podział profilu na React i Flight (runtime zminifikowany), rozmiar wpisów `use cache`;
- z raportu A/B/C: liczba PURGE, świeżość samych stron HTML, przebiegi długie i 35 zmian/s, powtórka świeżości C.
