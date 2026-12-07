# Framework i cache HTML sklepu

## Kontekst

Sklep (`apps/store`) renderuje katalog na serwerze pod SEO i działa na jednym węźle razem z API, Elasticsearchem
i resztą stosu. Pomiary sklepu: narzut routera na jednym listingu ([PR #1129](https://github.com/piotrp321/shop/pull/1129):
App Router 9,2 ms CPU, Pages Router 6,4 ms, sam `renderToString` 2,2 ms), pojemność worf.pl
([raport](../reports/perf-shop-worf-2026-12-05.md): węzeł nasycony, największy odbiorca CPU to Elasticsearch, sklep
0,5–2,0 rdzenia z 8) i profil CPU sklepu na worf.pl ([raport](../reports/store-profiling-2026-12-05.md): listing
bez cache ok. 90 ms CPU, z cache ok. 20 ms; nasz kod ok. 4%, reszta to runtime Next, wpis ISR, GC, kompresja i Sentry).

Cache HTML wybrano po audycie ([raport](../reports/frontend-cache-audit-2026-12-06.md)) i benchmarku pięciu wariantów
na lokalnym stosie z 10 mln produktów i pulą miliona stron:

| | HTML stron katalogu | nawigacja klienta (RSC) | cache stron w sklepie |
|---|---|---|---|
| A (stan obecny) | ISR w Redisie cache | ISR w Redisie cache | wspólny Redis |
| B | Varnish | render przy każdym żądaniu | brak |
| C | Varnish | ISR w Redisie cache | wspólny Redis |
| D | Varnish | Cache Components | lokalny w każdej replice |
| E | lokalny cache Next (Varnish tylko rozkłada ruch) | Cache Components | lokalny w każdej replice |

Raporty:
- A, B, C: [benchmark](../reports/frontend-cache-benchmark-2026-12-07.md),
  [rekomendacja](../reports/frontend-cache-recommendation-2026-12-07.md);
- D, E i diagnostyka: [benchmark i diagnostyka](../reports/frontend-cache-benchmark-de-2026-12-07.md),
  [porównanie A–E](../reports/frontend-cache-recommendation-a-e-2026-12-07.md);
- powtórki A, B, C: [przebiegi 2 i 3](../reports/frontend-cache-benchmark-abc-repeat-2026-12-07.md),
  [porównanie z trzech przebiegów](../reports/frontend-cache-recommendation-abc-repeat-2026-12-07.md).

Raporty i ich surowe wyniki (`docs/reports/frontend-cache-*`) zostają w repozytorium jako źródło tej decyzji i się
ich nie zmienia.

## Decyzja

- **Next.js App Router** zostaje frameworkiem sklepu, na bieżącej wspieranej wersji minor Next 16 (poprawki
  bezpieczeństwa dostaje tylko najnowsza minor).
- **Cache HTML: wariant B.** Varnish jest jedynym cache odpowiedzi stron sklepu: trzyma HTML stron katalogu
  z tagami xkey i jest unieważniany PURGE z API. Nawigacja klienta (RSC) renderuje się przy każdym żądaniu i czyta API
  przez Varnish. Sklep nie ma własnego cache stron: bez ISR w Redisie, bez `redis-cache`, bez własnego handlera cache
  i bez łatki Next.js. Varnish zostaje też przed API. Wymagania: `docs/features/frontend-cache/spec.md`.
- **Wdrożenie B jest osobnym zadaniem.** Do niego sklep działa na wariancie A (ISR w Redisie cache, `cache-handler.mjs`).
  Ten mechanizm się utrzymuje i poprawia, ale nie rozbudowuje.
- **Nie wracamy bez wyraźnej zgody właściciela** do:
  - ISR w Redisie ani innego wspólnego cache stron w sklepie;
  - Cache Components (`use cache`, `cacheComponents`, `cacheHandlers`) jako cache stron albo danych katalogu;
  - układów hybrydowych, czyli drugiej warstwy cache stron obok Varnisha (C, D);
  - własnych handlerów cache Next (`cacheHandler`, `cacheHandlers`);
  - łatek Next.js.

  Dotyczy to też nowych bibliotek i adapterów cache dla Next. Propozycja takiej zmiany idzie najpierw do właściciela
  z uzasadnieniem i pomiarem; bez jego zgody nie powstaje ani kod, ani benchmark.
- **Optymalizacje sklepu** robimy wyłącznie oficjalnymi mechanizmami Next i we własnym kodzie, bez flag
  eksperymentalnych i bez ingerencji w wewnętrzny format Next:
  - pojemność Redisa cache dobrana do wpisów stron produktu (P1a z raportu profilu CPU; do wdrożenia B);
  - kompresja odpowiedzi poza Node (`compress: false`, kompresja na ingressie; P3);
  - Sentry bez instrumentacji tworzącej spany, gdy tracing jest wyłączony (P4);
  - jedno żądanie BFF na odsłonę zamiast dwóch (P5);
  - mniejszy payload kafelka listingu (P6).
  Każda zmiana ma lokalny pomiar przed i po metodą z #1129.

## Uzasadnienie

Wyniki są porównawcze: jeden host i dane lokalne.
- Przebieg 1 szedł przy stałym zasilaniu.
- W przebiegu 2 B i C szły na baterii podczas awarii zasilania, A zmierzono po powrocie prądu. Przebieg 3 szedł na
  zasilaczu przy rozładowanej baterii. Dlatego rozstrzygają porównania wariantów w obrębie jednego przebiegu,
  a nie wartości bezwzględne.

| | A | B | C | D | E |
|---|---|---|---|---|---|
| CPU sklepu, ms/odsłonę, rozgrzany (mediana z 3 przebiegów; D, E: 1 przebieg) | 46,6 | 33,9 | 33,1 | 89,6* | 83,6* |
| HTML p95, ms (mediana) | 439 | 223 | 215 | — | — |
| maks. przepustowość (przebieg 1, stałe zasilanie) | 39,8 it/s | 39,8 it/s | 39,8 it/s | 19,8 it/s | 19,8 it/s |
| p95 na kroku 40 it/s (przebieg 1) | 1611 ms | 272 ms | 597 ms | przeciążony | przeciążony |
| świeżość ceny p95 przy 40 zapisach/s | 5,6 s (1 przebieg) | 7,3 i 7,2 s | 12,0 i 13,2 s | 5,9–6,8 s | jak D |
| warstwy cache stron | 1 | 1 | 2 | 2 | 1 |

\* pierwszy przebieg po rozgrzewce przy 10 it/s; przy 25 it/s D daje 39% błędów.

**Framework:**
- Next.js i App Router to najpopularniejszy framework i główny kierunek rozwoju Next: nowe funkcje, poprawki wydajności
  i najdłuższe wsparcie. Inne frameworki (React Router 8, Astro, Nuxt, SvelteKit, TanStack Start) wymagałyby
  przepisania warstwy stron bez zmierzonego zysku na naszych stronach.
- Pages Router jest tańszy w renderze (−30% CPU na listingu), ale nie dostaje nowych funkcji, a zysk to kilka procent
  kosztu strony bez cache.

**Dlaczego B:**
- We wszystkich trzech przebiegach B ma o 10–30% mniej CPU sklepu na odsłonę i niższe p95 i p99 HTML i RSC niż A.
- Wobec C: CPU i opóźnienia w granicach rozrzutu, a świeżość ceny powtarzalnie lepsza.
- Ma jedną warstwę cache stron i pozwala usunąć `redis-cache`, własny handler ISR (`cache-handler.mjs`), łatkę Next.js,
  rewalidację w sklepie (`POST /api/revalidate`) i jej sekret.
- HTML i RSC nie rozjeżdżają się, bo RSC zawsze renderuje się świeżo.
- RSC bez cache nie podniosło CPU sklepu przy 60% nawigacji RSC, bo ISR w Redisie przy puli miliona stron trafia
  tylko w 44–51%.

**Dlaczego nie pozostałe:**
- **A:** najwięcej CPU sklepu na odsłonę i najwyższe opóźnienia w każdym przebiegu. Przy 40 it/s p95 1,6 s wobec
  0,3 s w B. Wymaga własnego handlera, łatki Next i osobnej usługi Redis.
- **C:** te same zyski co B, ale dwie warstwy cache stron. Ma kolejność PURGE i rewalidacji, drugi PURGE
  z rewalidacją, RSC ze starszego wpisu niż HTML i gorszą świeżość ceny (p95 12–13 s wobec ok. 7 s). Nie pozwala
  niczego usunąć.
- **D i E:**
  - o połowę mniejsza przepustowość i ok. 2× CPU sklepu na odsłonę;
  - lokalny cache procesu (2 × 128 MB na replikę) mieści ok. 1,2 tys. stron produktu przy puli miliona stron, więc
    trafia w 3–14%, a każda replika rozgrzewa własną kopię;
  - RSC listingów nie trafia do cache;
  - `revalidateTag` zostawia w procesie każdy rewalidowany tag (ok. 205 MiB na milion tagów, bez zwalniania);
  - wspólny handler `cacheHandlers`, który mógłby to zmienić, nie ma stabilnej utrzymywanej implementacji (stan
    z grudnia 2026, przegląd przed benchmarkiem): `@fortedigital/nextjs-cache-handler` go nie obsługuje, przykład
    Next `examples/cache-handler-redis` to adapter do skopiowania czytający wszystkie tagi przy każdym żądaniu,
    `@trieb.work/nextjs-turbo-redis-cache` ma obsługę eksperymentalną, a `@mrjasonroy/cache-components-cache-handler`
    ma jednego opiekuna i otwarty błąd po `revalidateTag`. Własny adapter jest wykluczony.
- **HTML w Cloudflare** (rozważany wcześniej): Cloudflare Free czyści po tagu najwyżej 5 razy na minutę, co nie mieści
  W16 przy masowej zmianie cen.

**Ograniczenia pomiarów** (nie zmieniają kolejności wariantów):
- Przepustowość i p95 przy 40 it/s nie mają wiarygodnego rozrzutu, bo przebiegi 2 i 3 były pod zakłóconym zasilaniem.
- Świeżość A po awarii zasilania (p95 47–65 s) jest nierozstrzygnięta.
- Nie zmierzono:
  - liczby PURGE;
  - świeżości samych stron HTML przy obciążeniu (ręcznie: produkt ok. 3 s, listing ok. 33 s);
  - przebiegów długich (soak);
  - 35 zmian/s;
  - D i E na 4 replikach.
- Próg przepustowości ok. 40 it/s wyznacza Elasticsearch, nie cache HTML. Cache obniża koszt sklepu i opóźnienia,
  ale progu nie podnosi.

## Konsekwencje

- Wdrożenie B to osobne zadanie z planem w `docs/features/frontend-cache/`. Kod pomiarowy B i C jest na gałęzi
  `perf/frontend-cache-c` (PR #1252) jako punkt wyjścia. Gałąź pomiarowa D i E (`perf/frontend-cache-d`) nie jest
  do wdrożenia.
- Przed wdrożeniem B właściciel rozstrzyga otwarte decyzje ze specyfikacji:
  - stronę R3 przy awarii API;
  - świeżość listingu kategorii (do ok. 60 s);
  - stary slug i stare kategorie produktu;
  - stary HTML do 24 h po wyczerpanych ponowieniach PURGE.
- Wymagania W16 i S4 zmieniają się razem z wdrożeniem B, nie wcześniej.
- Koszt renderu RSC i SSR App Routera zostaje. Każda nawigacja klienta to render w sklepie, więc przy dużym udziale
  nawigacji sklep skaluje się replikami. Dalsze zyski przepustowości są poza frontendem (Elasticsearch, dostępność
  `store-checkout`).
- Usunięcie kopii `segmentData` z wpisu ISR (P2 z raportu profilu CPU) odpada: to ingerencja w wewnętrzny format Next.
- Etap badawczy cache HTML jest zamknięty: bez kolejnych benchmarków i researchu wariantów bez zgody właściciela.
- Zmiana frameworka, routera albo warstwy cache HTML wymaga zmiany tej decyzji.
