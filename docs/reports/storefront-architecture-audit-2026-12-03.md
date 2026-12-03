# Audyt architektury i wydajności storefrontu (apps/store), 2026-12-03

Rewizja kodu: `develop` 8a297a9c. PR-y: #1059, #1066, #1070, #1096 (zmergowane), #1101 (otwarty, gałąź
`perf/listing-html-cache`). Audyt i research, bez uruchamiania stosu i bez pomiarów własnych: wszystkie liczby
pochodzą z raportów projektu i opisów PR-ów, a wyliczenia z nich są oznaczone.

Oznaczenia: **[K]** fakt z kodu albo dokumentacji projektu, **[P]** pomiar z raportu albo PR-a (nie mój),
**[D]** fakt z oficjalnej dokumentacji albo publicznego repozytorium, **[H]** moja hipoteza albo wyliczenie, do
potwierdzenia wskazanym, tanim sprawdzeniem.

## 1. Werdykt

1. **Architektura storefrontu jest poprawna co do zasady i nie wymaga zmiany frameworka ani przepisania.** Podział
   (listingi renderowane na serwerze z parametrami w URL, strona produktu w ISR, koszyk i sesja przez BFF, HTML bez
   danych użytkownika) jest tym samym podziałem, który stosują referencyjne storefronty na Next.js.
2. **Koszt CPU listingu nie wynika z błędu w kodzie aplikacji, tylko z ilości tego, co strona wysyła, i z tego, że
   nic z wyrenderowanego wyniku nie jest używane ponownie.** Profil jest płaski, kod `src/` to poniżej 3% czasu,
   a 34% to środowisko renderujące Next/React [P]. App Router renderuje drzewo dwa razy (RSC, potem HTML)
   i dokleja do HTML drugi zapis tej samej strony (payload RSC). Listing 24 kafelków waży 134–256 KB HTML [P].
3. **Sesja PERF naprawiała dotąd głównie prawdziwe przyczyny (#1059, #1096) i konieczne warunki skalowania (#1066),
   ale #1101 jest krokiem w złą stronę:** to najdroższy możliwy wariant cache listingu, z niskim współczynnikiem
   trafień poza stroną główną, z nieograniczoną przestrzenią kluczy i z ryzykiem, którego scenariusz k6 nie pokaże.
4. **Sam cache nie zamknie W10 na 8 vCPU.** Przy świeżości 4–6 s (W16) i losowych kombinacjach scenariusza trafia
   mniejszość listingów. Brakującą połowę trzeba zdjąć z kosztu jednego renderu (sklep) i jednego zapytania (ES).
5. **Największy nieobsłużony problem nie jest w renderze, tylko w modelu obciążenia:** domyślny prefetch linków
   Next.js generuje z prawdziwej przeglądarki wielokrotnie więcej żądań do Node niż mierzy k6, a wskazały to już
   dwa wcześniejsze audyty. To jest zmiana na godziny, nie na tygodnie.

## 2. Skąd bierze się koszt: arytmetyka

- Przebieg kontrolny na worf.pl (`docs/reports/perf-control-run-worf-2026-12-03.md`) [P]: jeden listing kosztuje
  ok. 100 ms CPU: sklep ok. 40, Elasticsearch ok. 50, API ok. 8. W profilu `nominal` węzeł ma ok. 85% CPU, a strony
  sklepu p50 9–10 s (kolejka w Node), choć API wprost odpowiada w p50 87 ms.
- W10 to 150 stron/s, z czego 60% listingów, czyli 90 listingów/s. Bez cache: 90 × 40 ms = 3,6 rdzenia na sam render
  listingów i 90 × 50 ms = 4,5 rdzenia ES. Razem ponad 8 rdzeni, przy limicie W15 5,6 rdzenia (70% z 8) na wszystko
  [H, wyliczenie]. Wniosek z raportu („potrzeba ok. 50 ms łącznie”) jest poprawny.
- Dlaczego 40 ms w Node [P + K]:
  - HTML strony głównej po #1059 to 256 KB, z czego ok. 105 KB to payload RSC wklejony w HTML. Każdy element
    strony jest serializowany dwa razy i renderowany w dwóch przebiegach. To cecha App Routera, nie nasz błąd.
  - Trasa jest w całości dynamiczna: nagłówek, stopka i layout renderują się przy każdym żądaniu razem z siatką
    (`app/layout.tsx:23`, brak `loading.tsx`, brak `Suspense` wokół listingu).
  - Komponenty klienckie dostają całe obiekty danych w propsach, więc te dane są w odpowiedzi dwa razy (HTML
    i payload): `ListingFilters` całe `facets` (`CatalogListing.tsx:59`, `ListingFilters.tsx:25`), `TileOffer` całą
    ofertę (`ProductTile.tsx:57`).
  - Kafelek ma dwa `next/link` do tego samego produktu (`ProductTile.tsx:41` i `:46`) i `srcset` z czterech
    podpisanych adresów imgproxy; razy 24 i razy dwa zapisy.
  - Sentry/OpenTelemetry ok. 6,5% zajętego CPU, GC 6,6% (skutek ilości alokacji), undici 5% [P].
- Rząd wielkości nie jest anomalią. Publiczne testy App Routera pokazują przepustowość rzędu dziesiątek do kilkuset
  żądań/s na rdzeń dla stron znacznie lżejszych niż nasza (źródła w rozdz. 9; pochodzą od stron trzecich,
  częściowo konkurentów Vercela, różnią się wersją i sprzętem, więc traktuję je tylko jako potwierdzenie rzędu
  wielkości, nie jako punkt odniesienia).

## 3. Potwierdzone problemy

| # | Problem | Dowód | Skutek |
|---|---|---|---|
| P1 | Domyślny prefetch na wszystkich linkach; w kodzie jest jedno `prefetch={false}` (`CatalogUnavailable.tsx:24`). | [K] `git grep prefetch`. [D] Next: trasa statyczna (ISR) jest prefetchowana w całości, gdy link wejdzie w obszar widoku. [P] Audyt 2026-11-18: „4 + 8–24 prefetche” na widok listingu. | Każdy widok listingu w przeglądarce to do 24 żądań RSC stron produktu. Cache ISR mieści ok. 1600 stron produktu z 10 mln (`product-page/spec.md:337`) [K], więc dla długiego ogona prefetch to pełny render strony produktu, dwa odczyty API i zapis 160 KB do Redisa [H]. |
| P2 | Scenariusz k6 pobiera tylko dokument HTML: nie wykonuje JS, więc nie robi prefetchy ani trzech żądań BFF na widok; strony produktu losuje z małej puli (`load/shop.js:27`, `load/lib/flows.js:24`). | [K] | Pomiar zaniża obciążenie Node względem prawdziwego ruchu i zawyża trafienia ISR stron produktu. „W10 spełnione w k6” nie znaczy „150 stron/s od użytkowników”. |
| P3 | HTML listingów nie jest nigdzie cache'owany, a nie zależy od użytkownika (koszyk, sesja i przełączniki są dociągane z przeglądarki właśnie po to). | [K] `load-catalog.ts:66`, `:114` (`no-store`); Varnish stoi tylko przed API. Wskazane już w audycie 2026-11-25 (F1). | Projekt zapłacił koszt „HTML bez użytkownika” (3 żądania BFF na widok), ale nie odebrał korzyści. |
| P4 | Strona wysyła dane dwa razy przez propsy komponentów klienckich (facety, oferta). | [K] jak w rozdz. 2. | Większy HTML, payload i czas renderu; #1059 pokazał, że zdjęcie ok. 80 KB HTML dało ok. 30% CPU mniej [P]. |
| P5 | Brak streamingu i statycznej powłoki: pierwszy bajt czeka na drzewo kategorii, listę i oferty po kolei. | [K] `app/layout.tsx:23`; `load-catalog.ts:101` → `:126` (oferty po liście). | Dotyczy opóźnienia (W1), nie CPU. |
| P6 | Dwa równoległe systemy unieważniania: xkey w Varnishu (API) oraz tagi ISR z 65 536 kubełkami, `/api/revalidate`, potwierdzeniem i ponowieniami (sklep). | [K] `cache-handler.mjs` (181 linii), `isr-tags.ts`, `app/api/revalidate/route.ts`, PR #1066 i #1070. | Dużo własnego kodu wokół cache, który przy 10 mln produktów mieści 0,016% stron. To koszt utrzymania, nie błąd. |
| P7 | Przy nasyceniu Node nie ma ograniczenia kolejki: p50 rośnie do 9–10 s zamiast szybkiej odmowy albo starej kopii. | [P] przebieg kontrolny. | Przeciążenie degraduje wszystkich naraz. |
| P8 | Śledzenie Sentry na serwerze sklepu kosztuje ok. 6,5% CPU przy próbkowaniu 0,1. | [P] profil; [K] `src/observability/server.ts:17`. | Tani do odzyskania procent. |

Czego **nie** potwierdzam jako problemu: wyboru Next.js, SSR listingów z parametrami w URL, ISR strony produktu,
BFF, własnego `<img>` z imgproxy, leniwego mega menu. Liczba komponentów klienckich (21 plików) jest umiarkowana.

## 4. Ocena działań sesji PERF

| Działanie | Ocena | Uzasadnienie |
|---|---|---|
| #1059 odchudzenie menu i payloadu RSC | **Trafia w przyczynę.** | Usunięto pracę, nie dodano warstwy: HTML 335 → 256 KB, CPU 22,5–30 → 15,5–19 ms na żądanie [P]. To jest wzór dla dalszych kroków. |
| #1096 request cache ES | **Trafia w przyczynę** po stronie większego składnika (ES ok. 50 ms). | Natywny mechanizm technologii, bez nowej warstwy. |
| #1066 wspólny cache ISR, 2 repliki | **Konieczne, ale nie obniża kosztu strony.** | Node jest jednowątkowy: jedna replika to najwyżej ok. 25 listingów/s przy 40 ms. Repliki pozwalają zużyć więcej rdzeni, ale węzeł ma ich 8 i jest na 85%. Dalsze repliki bez obniżenia kosztu nic nie dadzą. |
| #1070 potwierdzenie rewalidacji, 503 i ponowienia | **Poprawne domknięcie skutku własnej architektury.** | Potrzebne, bo unieważnianie HTML idzie osobnym kanałem przez aplikację. Kod jest poprawny; złożoność jest ceną P6. |
| #1101 cache HTML listingów w ISR przez przepisanie w `proxy.ts` | **Maskuje skutek, i to najdroższym wariantem.** Nie merge'ować w obecnym kształcie. | Szczegóły niżej. |

### #1101 szczegółowo

Fakty z PR-a i kodu gałęzi:

- Wpis to ok. 790 KB (HTML, RSC i dane segmentów) [P]; TTL 4 s, wpis żyje do 6 s [K, `listing-cache.ts`].
- Lokalny współczynnik trafień: strona główna 0,9, kategoria 0,3, wyszukiwanie ok. 0,05 [P].
- Kluczem jest każda kombinacja parametrów adresu (segment base64) [K]; wpisy dzielą 256 MB Redisa ze stronami
  produktu (`allkeys-lru`) [K].

Wnioski:

1. **Trafienie nadal przechodzi przez Node:** proxy, odczyt 790 KB z Redisa, parsowanie JSON, wysyłka. Chybienie
   jest droższe niż dziś: render plus serializacja i zapis 790 KB. Przy trafieniach 0,05 (wyszukiwanie) bilans CPU
   jest niemal na pewno ujemny, przy 0,3 (kategoria) niepewny [H].
2. **Pamięć:** 256 MB mieści ok. 320 takich wpisów, a jeden wypiera ok. 5 stron produktu. Przy 90 listingach/s
   i ok. 70% chybień to ok. 50 MB/s zapisu do Redisa i ok. 300 MB żywych wpisów naraz, więcej niż cały limit [H,
   wyliczenie z liczb PR-a]. Cache stron produktu będzie stale wypierany.
3. **Nieograniczona przestrzeń kluczy:** dowolna permutacja parametrów tworzy wpis 790 KB. Kilkaset żądań z różnymi
   parametrami (robot, skaner, złośliwy klient) czyści cały cache stron produktu. To nowa powierzchnia nadużyć.
4. **Listing staje się trasą statyczną.** Według dokumentacji Next trasy statyczne są prefetchowane w całości,
   a dynamiczne bez `loading.js` nie [D]. Po #1101 linki do listingów (działy w nagłówku, kategorie w filtrach
   i stopce, paginacja) mogą zacząć wywoływać pełne rendery listingów z każdej przeglądarki [H]. PR tego nie
   adresuje (brak słowa `prefetch` w diffie) [K], a k6 tego nie zobaczy (P2).
5. **Problemy z przekierowaniami** mają znaną przyczynę: Next odpowiada 307 na żądanie RSC z niezgodnym `_rsc` [D],
   a przepisywanie adresu z zachowaniem `_rsc` jest pracą przeciw temu mechanizmowi. To objaw, że ISR jest tu
   używany niezgodnie z przeznaczeniem.
6. Zasada 5 programu PERF („prawdziwa optymalizacja przed kolejną warstwą cache”) i wcześniejsza rekomendacja
   audytu z 2026-11-25 („nie przenosić listingów do ISR: parametry i długi ogon kluczy”) mówią to samo.

Wartościowa część #1101, którą warto zachować niezależnie: odchudzenie propsów `TileOffer` (`tileOffer()`).

## 5. Porównanie z profesjonalnymi storefrontami

Fakty [D], sprawdzone w kodzie repozytoriów w tej sesji:

- **Vercel Commerce** (`vercel/commerce`): `experimental: { ppr, inlineCss, useCache }`; strona wyszukiwania
  dynamiczna po `searchParams`, dane przez `"use cache"` z tagami; `loading.tsx` i `Suspense`; kafelek to sam link,
  bez wyboru wariantu i bez „do koszyka”.
- **vercel/shop** (szablon Shopify, opisany w repozytorium jako produkcyjny): `cacheComponents: true`,
  `partialPrefetching: true`; nagłówek kolekcji w statycznej powłoce, wyniki w `Suspense`. Cache'owany jest tylko
  widok domyślny kolekcji (`"use cache: remote"`, tagi, unieważnianie webhookiem). Widoki filtrowane i sortowane są
  zawsze żywe, z komentarzem w kodzie: „a cache entry per combination would rarely be reused”
  (`lib/collections/server.ts`).
- **Saleor storefront** (`saleor/storefront`): statyczna powłoka, pierwsza strona siatki z cache, wyniki w
  `Suspense` z `loading.tsx`; filtry i paginacja podmieniają wyniki przez nigdy niecache'owane `/api/listing` (JSON),
  bez ponownego renderu strony. Kafelki celowo bez pełnego prefetchu, bo prefetch na kafelek w siatce to duży koszt
  wywołań (komentarz w `categories/[slug]/page.tsx`).
- **Medusa starter** (`medusajs/nextjs-starter-medusa`): listing po `searchParams`, siatka w `Suspense` ze
  szkieletem, 12 produktów na stronę, dane z `fetch` `force-cache` i tagami.
- **Dokumentacja Next.js** (self-hosting, CDN caching, prefetching): strony dynamiczne dostają
  `Cache-Control: private, no-store`; ISR `s-maxage` i `stale-while-revalidate`; wiele instancji wymaga wspólnego
  handlera cache i koordynacji tagów; przed aplikacją można postawić CDN albo reverse proxy pod warunkiem
  uwzględnienia `_rsc` w kluczu i nagłówka `rsc`.
- **Shopify Hydrogen:** nie zweryfikowałem w kodzie w tej sesji (ścieżki szablonu niedostępne przez API), więc nie
  opieram na nim wniosków.

Moje wnioski z porównania:

1. Nikt z referencyjnych projektów nie cache'uje całych stron listingu dla każdej kombinacji parametrów. Wzorzec
   jest jeden: **cache widoku domyślnego, kombinacje filtrów na żywo**. #1101 robi odwrotnie.
2. Wszystkie trzy aktualne storefronty na Next 16 mają **statyczną powłokę i strumieniowane wyniki** (Cache
   Components). U nas cała strona jest dynamiczna i blokująca. To różnica w opóźnieniu pierwszego bajtu; wpływ na
   CPU u nas byłby mały, bo po #1059 koszt siedzi w siatce i filtrach, nie w nagłówku [H].
3. Referencyjne kafelki są **prostsze** (link, zdjęcie, cena), a prefetch jest świadomie ograniczany.
4. Te projekty **nie są prostsze infrastrukturalnie**: działają na platformach z CDN i skalowaniem funkcji, gdzie
   koszt CPU renderu jest ukryty w rachunku. Nikt z nich nie pokazuje 150 stron/s z jednego węzła 8 vCPU razem
   z wyszukiwarką i bazą. Nasz problem jest w tym sensie nietypowy i wynika z ograniczenia sprzętu, nie z błędnego
   użycia Next.js.

## 6. Rekomendacje, od najprostszej

**R1. Wyłączyć automatyczny prefetch na linkach masowych. Priorytet 1, godziny pracy.**
`prefetch={false}` na obu linkach kafelka, linkach kategorii w filtrach, paginacji i stopce; w menu zostawić albo
dać prefetch po najechaniu. Najpierw jedno sprawdzenie w przeglądarce na buildzie produkcyjnym: liczba żądań
`_rsc` po wejściu na listing (potwierdza albo obala P1 w kwadrans). Najlepiej scalić przy okazji dwa linki
kafelka w jeden. Koszt UX: nawigacja do produktu o jeden render wolniejsza, zgodnie z praktyką Saleora.

**R2. Urealnić model obciążenia. Priorytet 1.**
Dopóki k6 nie odwzorowuje prefetchy i żądań BFF, wynik W10 opisuje inny system niż ten, którego użyje człowiek.
Po R1 różnica maleje do trzech żądań BFF na widok; wystarczy dopisać je do przepływu `browse` i losować produkty
z puli, która nie mieści się w cache ISR.

**R3. Nie merge'ować #1101 w obecnym kształcie; rozstrzygnąć mechanizm cache listingu eksperymentem lokalnym.
Priorytet 1.**
Porównać na tym samym scenariuszu: (A) #1101, (B) mikro-cache HTTP przed sklepem w istniejącym Varnishu, tylko dla
dokumentów listingów bez nagłówka `rsc`, TTL 4 s i `grace`, ciasteczka pomijane w kluczu (HTML od nich nie zależy).
Mierzyć: CPU Node na trafienie i na chybienie, pamięć na wpis, zachowanie przy zalewie kluczy. Oczekiwanie [H]:
w (B) trafienie nie dotyka Node, wpis to skompresowany HTML rzędu 30 KB zamiast 790 KB, równoczesne chybienia
tego samego adresu są łączone w jeden render (wprost W8), a `grace` daje starą kopię przy przeciążeniu (P7).
(B) nie wymaga żadnej zmiany w Next. Ograniczenie (B): server component nie ustawi nagłówka odpowiedzi, więc
unieważnianie listingu po produkcie (xkey) nie jest dostępne; zostaje TTL, czyli ten sam współczynnik trafień
co w (A).
Niezależnie od wariantu: **cache'ować tylko widoki kanoniczne** (strona główna, kategoria i jej kolejne strony bez
filtrów, czyli dokładnie zbiór indeksowany według S5), a wyszukiwanie i kombinacje filtrów zostawić żywe. To
ogranicza przestrzeń kluczy i usuwa wpisy z trafieniami 0,05.
Jeśli właściciel zostaje przy decyzji B22 w brzmieniu „ISR w Redisie”: minimum to ograniczenie do widoków
kanonicznych, sprawdzenie prefetchu (pkt 4 w rozdz. 4) i osobny limit pamięci, żeby listingi nie wypierały stron
produktu.

**R4. Zejść z kosztu renderu listingu z ok. 40 do ok. 20 ms metodą z #1059. Priorytet 1, główna dźwignia.**
Najpierw przypisać koszt, lokalnie, profilem CPU na żądanie: listing z 0 i z 24 kafelkami, bez filtrów, bez
śledzenia Sentry. Potem ciąć największe pozycje. Kandydaci z kodu [H co do udziału]:
- `ListingFilters`: nie przekazywać całych `facets` do komponentu klienckiego; listy renderować po stronie serwera,
  a po stronie klienta zostawić samą obsługę zmiany;
- kafelek: jeden link zamiast dwóch, węższe `srcset`, mniejsza granica kliencka `TileOffer`;
- oferty w odpowiedzi listy (jedno żądanie API zamiast dwóch po kolei), jeśli profil pokaże udział undici i JSON.
Każdy krok mierzony tak jak #1059: bajty HTML, bajty RSC, ms CPU na żądanie.

**R5. Wyłączyć śledzenie Sentry na serwerze sklepu (zostawić błędy). Priorytet 2.** Do ok. 6% CPU [P], jedna
zmiana konfiguracji; ślady z API zostają.

**R6. Cache Components (statyczna powłoka, strumieniowane wyniki). Priorytet 3, nie teraz.**
To kierunek wszystkich trzech referencyjnych storefrontów, ale migracja dotyka ISR strony produktu, handlera cache
i rewalidacji (#1066, #1070), a zysk CPU dla naszego listingu jest nieudowodniony. Wrócić przy podnoszeniu wersji
Next albo gdy celem stanie się opóźnienie pierwszego bajtu (W1), po R4.

**R7. Jawnie nazwać granicę sprzętu.** Po R1–R5 i dalszej pracy nad ES trzeba ponowić przebieg kontrolny. Jeśli
suma nie zejdzie do ok. 50 ms na listing, to przy W16 i losowych kombinacjach scenariusza W10 nie zmieści się na
8 vCPU niezależnie od frameworka. To będzie decyzja właściciela, nie kolejna warstwa cache.

## 7. Zachować, uprościć, usunąć

- **Zachować:** Next.js App Router; listingi SSR z parametrami w URL; ISR strony produktu ze wspólnym Redisem
  (#1066, #1070); leniwe mega menu (#1059); BFF i HTML bez danych użytkownika; `<img>` z imgproxy; Varnish z xkey
  przed API; request cache ES (#1096).
- **Uprościć:** wynik listingu (R4); politykę prefetchu (R1); trzy żądania BFF na widok do jednego albo dwóch
  (`/api/site` jest globalne i dziś `no-store`: może mieć krótki publiczny cache); zakres cache listingu do widoków
  kanonicznych (R3).
- **Usunąć albo nie dodawać:** mechanizm tras `/listing-cache` z przepisaniem w proxy, jeśli eksperyment R3
  potwierdzi wariant (B); śledzenie Sentry na serwerze sklepu; drugi link w kafelku.
- **Nie ruszać teraz, mimo złożoności (P6):** tagi ISR i `/api/revalidate`. Zastąpienie ich cache HTTP z xkey dla
  strony produktu byłoby prostsze docelowo, ale to wymiana działającego, świeżo dokończonego mechanizmu; rozważyć
  dopiero, gdy R3 wprowadzi Varnish przed sklepem i sprawdzi się w eksploatacji.

## 8. Odpowiedzi na pytania

1. **Czy storefront jest prawidłowo zaprojektowany?** Tak co do podziału odpowiedzialności. Nie co do dwóch rzeczy:
   wynik listingu jest cięższy, niż musi, a jego HTML nie jest nigdzie używany ponownie.
2. **Czy poprawnie używamy Next.js i Reacta?** W większości tak. Odstępstwa od praktyki: brak polityki prefetchu,
   przekazywanie całych obiektów do komponentów klienckich, brak streamingu. #1101 używa ISR niezgodnie
   z przeznaczeniem.
3. **Dlaczego prosta strona kosztuje tyle CPU?** Bo nie jest prosta dla renderera: 134–256 KB wyniku, każdy element
   przetwarzany i zapisywany dwukrotnie, cała strona od nagłówka po stopkę przy każdym żądaniu, na jednym wątku.
   Koszt jest proporcjonalny do rozmiaru wyniku, co #1059 potwierdził pomiarem.
4. **Czy architektura jest niepotrzebnie złożona?** W renderowaniu nie. W cache tak: dwa systemy unieważniania,
   własny handler, kubełki tagów, a #1101 dokłada trzeci mechanizm.
5. **Czy sesja PERF idzie w dobrym kierunku?** Do #1096 tak. #1101 nie: to odejście od własnej zasady 5.
6. **Czy profesjonalne projekty robią to inaczej i prościej?** Inaczej w trzech punktach: cache tylko widoku
   domyślnego, statyczna powłoka ze streamingiem, ograniczony prefetch i prostsze kafelki. Prościej nie: mają za
   sobą platformę, która ukrywa koszt CPU.
7. **Optymalizować czy zmieniać architekturę?** Optymalizować. R1–R5 to zmiany lokalne, mierzalne istniejącą
   metodą. Głębsza zmiana (R6) nie ma dziś wykazanej korzyści.
8. **Jak zaprojektowałbym to dziś od zera?** Tak samo w podziale: Next.js, listingi renderowane na serwerze, strona
   produktu z cache, BFF. Inaczej w czterech punktach: (a) cache HTML jako cache HTTP przed bezstanowym Next
   (Varnish z TTL, `grace` i łączeniem żądań), bez własnego handlera ISR; (b) budżet rozmiaru HTML i payloadu RSC
   listingu jako wymaganie pilnowane testem od pierwszego dnia; (c) prefetch wyłączony domyślnie na siatkach;
   (d) scenariusz obciążenia odwzorowujący żądania przeglądarki. Zmiana frameworka nie dałaby nic, czego nie da
   R4: inny renderer SSR byłby tańszy na stronę, ale koszt przepisania sklepu, BFF, SEO i testów jest
   niewspółmierny do brakujących ok. 20 ms.

## 9. Ograniczenia i źródła

Ograniczenia: nie uruchamiałem stosu ani pomiarów; hipotezy [H] wymagają wskazanych sprawdzeń. Przebieg kontrolny
to pojedyncze przebiegi, bez zapisów i pomiaru świeżości. Udziały kosztu wewnątrz renderu listingu (R4) nie są
zmierzone. Zachowanie prefetchu w Next 16 dla trasy ISR bez wpisu w cache opieram na dokumentacji, nie na obserwacji.

Źródła zewnętrzne:

- Next.js, dokumentacja w repozytorium `vercel/next.js`: `docs/01-app/02-guides/prefetching.mdx`,
  `docs/01-app/02-guides/self-hosting.mdx`, `docs/01-app/02-guides/cdn-caching.mdx`,
  `docs/01-app/03-api-reference/02-components/link.mdx`.
- https://github.com/vercel/commerce (`next.config.ts`, `app/search/`).
- https://github.com/vercel/shop (`next.config.ts`, `app/collections/[handle]/page.tsx`, `lib/collections/server.ts`).
- https://github.com/saleor/storefront (`categories/[slug]/page.tsx`, `search/page.tsx`).
- https://github.com/medusajs/nextjs-starter-medusa (szablon sklepu, `PaginatedProducts`).
- Rząd wielkości kosztu SSR (słabe źródła, różne wersje i sprzęt):
  https://blog.platformatic.dev/react-ssr-framework-benchmark-tanstack-start-react-router-nextjs,
  https://blog.platformatic.dev/ssr-framework-benchmarks-v2-corrected-results,
  https://wivsw.github.io/next.js-stress-testing/reports/index.html,
  https://github.com/vercel/next.js/discussions/67048.

Źródła w projekcie: `docs/features/performance-program/plan.md`,
`docs/reports/perf-control-run-worf-2026-12-03.md`, `docs/reports/performance-audit-2026-11-25/findings/store-next.md`,
`docs/features/product-page/spec.md`, opisy PR #1059, #1066, #1070, #1096, #1101.
