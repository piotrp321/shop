# Framework i cache HTML sklepu

## Kontekst

Sklep (`apps/store`) renderuje katalog na serwerze pod SEO i działa na jednym węźle razem z API, Elasticsearchem
i resztą stosu. Pomiary sklepu: narzut routera na jednym listingu ([PR #1129](https://github.com/piotrp321/shop/pull/1129):
App Router 9,2 ms CPU, Pages Router 6,4 ms, sam `renderToString` 2,2 ms), pojemność worf.pl
([raport](../reports/perf-shop-worf-2026-12-05.md): węzeł nasycony, największy odbiorca CPU to Elasticsearch, sklep
0,5–2,0 rdzenia z 8) i profil CPU sklepu na worf.pl ([raport](../reports/store-profiling-2026-12-05.md): listing
bez cache ok. 90 ms CPU, z cache ok. 20 ms; nasz kod ok. 4%, reszta to runtime Next, wpis ISR, GC, kompresja i Sentry).

## Decyzja

- **Next.js App Router** zostaje frameworkiem sklepu, na bieżącej wspieranej wersji minor Next 16 (poprawki
  bezpieczeństwa dostaje tylko najnowsza minor).
- **Cache HTML** zostaje w ISR Next we wspólnym Redisie cache (`cache-handler.mjs`), z tagami i rewalidacją z API.
  Varnish zostaje przed API.
- **Optymalizacje** robimy wyłącznie oficjalnymi mechanizmami Next i we własnym kodzie, bez flag eksperymentalnych
  i bez ingerencji w wewnętrzny format Next:
  - pojemność Redisa cache dobrana do wpisów stron produktu (P1a z raportu profilu CPU);
  - kompresja odpowiedzi poza Node (`compress: false`, kompresja na ingressie; P3);
  - Sentry bez instrumentacji tworzącej spany, gdy tracing jest wyłączony (P4);
  - jedno żądanie BFF na odsłonę zamiast dwóch (P5);
  - mniejszy payload kafelka listingu (P6).
  Każda zmiana ma lokalny pomiar przed i po metodą z #1129.

## Uzasadnienie

- Next.js i App Router to najpopularniejszy framework i główny kierunek rozwoju Next: nowe funkcje, poprawki wydajności
  i najdłuższe wsparcie. Inne frameworki (React Router 8, Astro, Nuxt, SvelteKit, TanStack Start) nie mają ISR z tagami
  i wymagałyby przepisania warstwy stron bez zmierzonego zysku na naszych stronach.
- Pages Router jest tańszy w renderze (−30% CPU na listingu), ale nie dostaje nowych funkcji, a zysk to kilka procent
  kosztu strony bez cache.
- ISR we wspólnym Redisie to wzorzec z dokumentacji self-hostingu Next dla wielu replik. HTML App Routera w Varnishu albo
  w Cloudflare zamiast ISR wymagałby nadpisywania nagłówków cache Next, tagów liczonych z adresu i osobnej obsługi
  żądań nawigacji (RSC); nie ma opisanych wdrożeń produkcyjnych takiego układu. Cloudflare Free czyści po tagu najwyżej
  5 razy na minutę, co nie mieści W16 przy masowej zmianie cen.
- Układ zgadza się z zaleceniem Vercela dla sklepów (2026): strona produktu w ISR z rewalidacją na żądanie tagiem
  encji, listingi z filtrami bez trwałego cache kombinacji (u nas 4 s), cena i dostępność w pierwszym HTML pod SEO.
- Cache Components (`"use cache"`, PPR) są stabilne od Next 16 i mają być domyślne w Next 17, ale przy wielu replikach
  self-hosted wymagają współdzielonego handlera `cacheHandlers` (stan z grudnia 2026):
  - `@fortedigital/nextjs-cache-handler` go nie obsługuje;
  - oficjalny przykład Next (`examples/cache-handler-redis`) to punkt wyjścia do skopiowania, czyli własny adapter,
    i czyta wszystkie tagi z Redisa przy każdym żądaniu, co nie mieści W17;
  - `@trieb.work/nextjs-turbo-redis-cache` oznacza obsługę Cache Components jako eksperymentalną;
  - `@mrjasonroy/cache-components-cache-handler` ma jednego opiekuna i otwarty błąd ponownego cache'owania po
    `revalidateTag`.
- Cache Components nie obniżają kosztu chybienia, które dominuje przy 10 mln produktów (strona spoza buildu i tak
  renderuje się i zapisuje per ścieżka), a domyślny cache `use cache` w pamięci ma otwarty problem rozmiaru wpisów
  (vercel/next.js#100492). W16 daje dziś tyle samo nasz handler. Przejście zmienia całą aplikację (route segment config
  przestaje działać). Klasyczny ISR z `cacheHandler` nie jest wycofany.

## Konsekwencje

- Koszt renderu RSC i SSR App Routera zostaje; dalsze zyski przepustowości są poza frontendem (Elasticsearch,
  dostępność `store-checkout`).
- Usunięcie kopii `segmentData` z wpisu ISR (P2 z raportu profilu CPU) odpada: to ingerencja w wewnętrzny format Next.
- Krótki cache dokumentów HTML w Cloudflare przed obecnym ISR (kilka sekund, bez żądań nawigacji `_rsc`, bez czyszczenia)
  jest dopuszczalną osobną optymalizacją: nie zmienia architektury, wymaga reguły cache konta Cloudflare i pomiaru
  na rzeczywistym ruchu.
- Do Cache Components wracamy, gdy spełnione są wszystkie trzy warunki (pilnuje ich
  [zgłoszenie #1188](https://github.com/piotrp321/shop/issues/1188)):
  1. utrzymywany handler Redis ma stabilną (nie eksperymentalną) obsługę `cacheHandlers` na bieżącej wersji Next,
     z unieważnianiem tagów między replikami bez odczytu wszystkich tagów przy każdym żądaniu;
  2. problem rozmiaru wpisów cache `use cache` w pamięci (vercel/next.js#100492, poprawka #100503) jest naprawiony
     w wydanej wersji;
  3. lokalny pomiar na naszych stronach (CPU, pamięć, trafienia cache, W16 i W17) pokazuje zysk względem ISR.

  Next 17, jeśli wycofa klasyczny ISR, wymusza powrót niezależnie od tych warunków.
- Zmiana frameworka, routera albo warstwy cache HTML wymaga zmiany tej decyzji.
