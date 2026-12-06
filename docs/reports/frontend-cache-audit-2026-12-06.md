# Audyt cache frontendu sklepu: przyczyny niskiego hit ratio i wariant Varnish z xkey (2026-12-06)

Rewizja kodu: `develop` 6ed069dd. Raport jest analizą kodu, istniejących raportów i dokumentacji zewnętrznej. Nie było
nowych pomiarów ani zmian na worf.pl: program PERF jest wstrzymany do zmiany VPS-a
(`docs/features/performance-program/plan.md`, PR #1225). Godziny w czasie polskim.

Oznaczenia: **[kod]** to fakt z kodu (ścieżka i linia w tej rewizji), **[pomiar]** to liczba z wskazanego raportu,
**[szacunek]** to wyliczenie autora z podanych założeń, a **[?]** to rzecz niepotwierdzona, do sprawdzenia.

Źródła pomiarów:
- `perf-shop-worf-2026-12-05.md`: trafienia na worf.pl, 18 min, zimny start;
- `store-profiling-2026-12-05.md`: CPU odsłony, rozmiar wpisu, symulacja LRU;
- `store-next-optimizations-2026-12-05.md`: Next 16.5, mniejszy wpis;
- `perf-6-stability-2026-12-05.md`: W14 lokalnie, 2 h z zapisami;
- `perf-soak-worf-2026-12-05.md`: pamięć Varnisha, brak jego metryk;
- pomiar przekazany przez właściciela: wyłączenie zapisu ISR nie obniżyło CPU sklepu i pogorszyło opóźnienia. W repozytorium
  nie ma raportu tego pomiaru, więc analiza przyjmuje tylko ten kierunek wyniku, bez liczb.

## Streszczenie

1. **Niskie hit ratio to w większości własność scenariusza k6, a nie awaria cache.** Pule adresów są płaskie i za
   małe albo za duże. Produkty to 5000 losowanych równomiernie slugów, a ok. 1900 wpisów Redisa to górny limit trafień
   ok. 30–40%. Do tego dochodzą adresy listingów, które się nie powtarzają: głębokie strony, literówki, frazy bez
   wyników, kombinacje filtrów. Liczby z k6 nie mówią więc, jakie hit ratio miałby prawdziwy ruch.
2. **Realna wada pojemności jest jedna: wpis ISR jest duży i drogi w obsłudze.** Wpis produktu zajmuje ok. 131 KB jako
   JSON z base64. Trafienie kosztuje `GET` i `HMGET`, `JSON.parse`, dekodowanie base64 i GC: 13 ms CPU na worf.pl.
   256 MB mieści ok. 1900 stron produktu.
3. **Listingi wydłużają kolejkę LRU wpisami, które prawie nigdy nie trafiają.** Każdy MISS listingu zapisuje ok. 270 KB
   wpisu żyjącego 6 s, który dla unikalnych adresów nie trafi nigdy. Kosztuje to CPU `set` i przepustowość Redisa, a przy
   leniwym wygasaniu wypycha też strony produktu [?]. Tego nie zmierzono: Redis cache nie ma metryk w Grafanie.
4. **Unieważnianie jest poprawne, ale miejscami szersze niż trzeba:**
   - zmiana stanu bez zmiany poziomu dostępności;
   - promocje bez paczek;
   - każda zmiana drzewa kategorii (także zmiana kolejności) czyści wszystkie strony produktu;
   - lista produktów w Varnishu jest czyszczona przez zmianę dowolnego produktu z danej strony.

   W k6 z zapisami to istotne, w ruchu bez zapisów mało.
5. **Pomiar z wyłączonym zapisem ISR jest zgodny z tym modelem.** Zapis to ok. 13% CPU MISS. Przy hit ratio 15–20%
   rezygnacja z zapisu zamienia trafienia (13–21 ms CPU) na rendery (55–90 ms CPU), a oszczędność na MISS mniej więcej
   to równoważy. CPU się więc nie zmienia, a opóźnienie rośnie, bo każde dawne trafienie robi render i 2–3 wywołania API.
   Wniosek: kosztem nie jest zapis do cache, tylko render przy chybieniu. Każde rozwiązanie wygrywa wyłącznie wyższym
   hit ratio albo tańszym trafieniem.
6. **Varnish z xkey jako cache HTML nie jest dziś lepszy.** Daje tańsze trafienie (mikrosekundy zamiast 13–21 ms),
   większą pojemność na MB i jedno miejsce unieważniania. Za to wymaga:
   - kluczy HTML i RSC poza mechanizmem Next (`Vary`, `_rsc`, ciasteczka, normalizacja parametrów w VCL);
   - sposobu na podanie tagów `product-<id>` w odpowiedzi strony;
   - obsługi rozjazdu wersji przy wdrożeniu.

   Jednocześnie zostawia ISR w Next, bo bez niego Next nie wysyła `s-maxage`. ADR `storefront-framework.md` odrzucił ten
   układ z tych samych powodów. Nowych faktów, które by to zmieniały, nie znalazłem.
7. **Rekomendacja:** ISR w Redisie zostaje. Najpierw trzy tanie zmiany bez zmiany architektury:
   - kompaktowy wpis w handlerze (binarny i skompresowany);
   - polityka dopuszczania listingów do cache;
   - realistyczny scenariusz k6 z metrykami każdej warstwy.

   Do tego zawężenie unieważnień. Varnish dla HTML wraca do oceny tylko wtedy, gdy po tych krokach koszt trafienia ISR
   nadal będzie istotną częścią CPU sklepu przy realistycznym rozkładzie. Plan porównania: sekcja 6.

## 1. Warstwy cache i ich skuteczność osobno

| Warstwa | Co trzyma | Klucz | Życie wpisu | Unieważnianie | Pojemność | Skuteczność (pomiar) |
|---|---|---|---|---|---|---|
| ISR stron produktu (Redis cache) | HTML + `rscData` + `segmentData` jako JSON z base64 | `store:<buildId>:` + ścieżka `/p/<slug>` | `revalidate` 3600 s, wpis do 1,5 h, potem STALE | `HSETEX` czasów tagów `catalog`, `product-<id>`, `product-slug-<slug>`; wpis zapisany ≤ 2 s po rewalidacji tagu to MISS [kod] `apps/store/cache-handler.mjs:156-201` | 256 MB `allkeys-lru`, wpis ok. 131 KB [pomiar], czyli ok. 1900 stron | worf.pl 20,3%, W14 lokalnie 11,8% [pomiar] |
| ISR listingów (ten sam Redis) | jak wyżej, wpis ok. 270 KB po Next 16.5 | ścieżka + parametry z białej listy, posortowane po nazwie (`listingCachePath`) [kod] `apps/store/src/catalog/listing-cache.ts:36-45` | `revalidate` 4 s, wpis do 6 s | tylko czas (bez tagów) [kod] | wspólna z produktami | worf.pl kategoria 14,5%, wyszukiwanie 11,8%, z filtrem 0,2%; W14 36,8% / 34,7% [pomiar] |
| Data cache `fetch` (ten sam Redis) | `/api/menu` (drzewo kategorii) | URL fetch + tag `catalog` | 3600 s | tag `catalog` | pomijalna | nie mierzono |
| Varnish przed API | JSON katalogu: lista, szczegóły, oferty, drzewo | pełny URL, bez normalizacji [kod] `infra/varnish/default.vcl` | lista `max-age=60` (bez `s-maxage`), szczegóły i oferty `s-maxage=3600`, drzewo 60 s | `xkey.purge`: lista ma tag `catalog` + `product-<id>` każdego produktu strony | malloc 256 MB; zajętość nieznana (metryki nie działały do #1224) | profil: drzewo i oferty HIT, lista i szczegóły przy MISS ISR prawie zawsze MISS [pomiar] |
| Request cache Elasticsearcha | fasety (`size: 0`) | ciało zapytania | do odświeżenia shardu (1 s przy zapisach) | odświeżenie shardu | 4,9 MB, 0 wyrzuceń | trafień nie zbierano [pomiar] |

Wnioski z tabeli:
- **Warstwy są skorelowane.** Chybienie ISR strony produktu zwykle trafia na zimny Varnish tego samego produktu, bo
  obie warstwy mają ten sam czas życia (3600 s) i dostają ten sam ruch. Varnish pomaga dopiero wtedy, gdy ISR wyrzucił
  stronę z braku miejsca. Jego wpisy (kilka do kilkunastu KB JSON) są dużo mniejsze, więc to się zdarza, ale
  skuteczności Varnisha osobno nie da się dziś podać, bo jego liczniki nie trafiały do Grafany (#1217, poprawka #1224
  czeka na wdrożenie).
- **Lista produktów w Varnishu prawie nie trafia.** Zapytania listingów rzadko się powtarzają, a strona żyje
  najwyżej 60 s i znika przy zmianie ceny albo stanu dowolnego z 24 produktów.
- **Hit ratio Redisa cache nie jest mierzone.** Grafana nie zbiera `keyspace_hits`, `evicted_keys` ani `expired_keys`
  dla `redis-cache`. Jedynym źródłem jest nagłówek `x-nextjs-cache` po stronie k6.

## 2. Przyczyny niskiego hit ratio

### 2.1 Scenariusz k6 nie odwzorowuje popularności (największy wpływ na liczby)

[kod] `load/lib/data.js:70-90`, `load/lib/flows.js:40-95`, `load/lib/mix.js:11-66`, `load/shop.js:281-297`:

- **Produkty:** pula 5000 slugów z 50 losowych porcji mapy strony, wybór równomierny, nowa pula przy każdym
  uruchomieniu k6 (`Math.random`, bez ziarna). Warmup, rampa i pomiar mają różne pule (wspólnych produktów
  średnio 2–3) [szacunek], więc warmup nie rozgrzewa cache produktów.
- **Kategorie:**
  - 50% ruchu na liście drzewa, 30% na środkowe poziomy, 20% na korzenie, równomiernie w poziomie;
  - 10% wejść to strony 20–416, czyli ok. 400 adresów na kategorię, prawie zawsze unikalnych.
- **Wyszukiwanie:**
  - 60% fraz z 50 popularnych, równomiernie;
  - 25% fraz z ok. 2000 rzadkich;
  - 10% to literówki, a 5% losowe frazy bez wyników: oba zawsze unikalne.
- **Wyszukiwanie z filtrem:** połowa ruchu wyszukiwania, 1–3 losowe filtry z iloczynu kartezjańskiego, więc adresy
  prawie się nie powtarzają.
- **Nawigacja:** k6 nie wysyła żądań RSC (nawigacji klienta), nie ma powrotów w sesji ani ruchu robotów.

Górne limity wynikające z samego scenariusza (18 min, tempo z worf.pl) [szacunek]:

| Strona | Odsłony | Różne adresy | Hit przy nieskończonym cache | Hit przy obecnym cache | Zmierzone |
|---|---|---|---|---|---|
| produkt | ok. 7130 | ok. 3800 | 47% | 26–30% (LRU ok. 1500–1900 wpisów z puli 5000) | 20,3% |
| kategoria | ok. 7130 | ok. 1300–1400 | ok. 80% | ok. 15% (TTL 6 s) | 14,5% |
| wyszukiwanie | ok. 3560 | ok. 1290 | ok. 64% | ok. 11,5% (TTL 6 s, tylko popularne frazy) | 11,8% |
| z filtrem | ok. 3460 | prawie tyle samo | < 5% | ok. 0,1–0,2% | 0,2% |

Zgodność z pomiarem jest bardzo dobra. **Na tym scenariuszu każde rozwiązanie cache dostanie podobne liczby**, bo
ogranicza je rozkład adresów, a nie mechanizm.

Rzeczywisty ruch sklepu jest zwykle skoszony (rozkład zbliżony do Zipfa), co silnie zmienia wynik. Model LRU (aproksymacja
Che) dla 10 mln produktów [szacunek]:

| Pojemność cache (strony produktu) | Zipf s = 0,8 | s = 1,0 | s = 1,1 |
|---|---|---|---|
| 1 500 (dziś ok. 1 900) | 6% | 36% | 58% |
| 8 000 | 11% | 47% | 69% |
| 20 000 | 15% | 53% | 74% |
| 200 000 | 31% | 69% | 85% |

Wniosek: przy realnym ruchu hit ratio zależy głównie od skośności, a od pojemności tylko logarytmicznie. Pięciokrotny
wzrost pojemności daje ok. +10 pp. Pojemność warto zwiększać tanio (kompresja), a nie przez dokładanie RAM. Skośności
ruchu worf.pl nie znamy, bo ruch publiczny jest znikomy.

### 2.2 Pojemność i koszt wpisu ISR

- **Rozmiar:**
  - wpis produktu ma 131 KB (`MEMORY USAGE`), z czego HTML 66 KB i Flight 39 KB w base64;
  - wpis listingu ok. 270 KB [pomiar];
  - Next 16.5 usunął zduplikowane `segmentData./_full`, co dało −20–25%.
- **Format:** JSON z base64 jest wymuszony przez sposób zapisu w naszym handlerze, a nie przez Next [kod]
  `cache-handler.mjs:225-240`:
  - HTML i Flight to tekst, który kompresuje się 5–8×;
  - base64 dokłada +33% do części binarnych.
- **Koszt trafienia na worf.pl:**
  - produkt: 13 ms CPU;
  - listing: ok. 21 ms CPU, w tym `get` i JSON 11%, dekoder RESP 10%, GC 20% [pomiar].
- **Redis:** `maxmemory` 256 MB to decyzja właściciela (P1a odrzucone), więc pojemność można zwiększyć tylko
  mniejszym wpisem.

### 2.3 Listingi zajmują Redis wpisami jednorazowymi

- Każdy render listingu z białej listy parametrów jest zapisywany do ISR, także strona 300, literówka i kombinacja
  trzech filtrów. Przy tempie z worf.pl to ok. 10 zapisów/s po ok. 270 KB, czyli ok. 2,7 MB/s [szacunek]. Ok. 70–99%
  tych wpisów nigdy nie zostanie odczytanych.
- **Koszt pewny:** `JSON.stringify` i transport 270 KB przy każdym takim renderze (ok. 12 ms CPU, część z 13% udziału
  handlera w MISS) [pomiar].
- **Koszt możliwy [?]:** Redis usuwa wygasłe klucze aktywnym cyklem próbkowania, a `allkeys-lru` przy zapełnieniu wyrzuca
  przybliżony najstarszy klucz. Jeśli wygasłe wpisy listingów nie znikają szybciej, niż napływają nowe, LRU wyrzuca
  strony produktu. Spadek trafień produktu z 20,3% (18 min) do 11,8% (2 h) w W14 jest z tym zgodny, ale ma też inne
  wyjaśnienia (zapisy, inna pula). Rozstrzyga odczyt `INFO stats` i `INFO keyspace` (`evicted_keys`, `expired_keys`,
  `expires`) w pomiarze.

### 2.4 Klucze cache

- **Produkt:** jeden klucz na ścieżkę. HTML i RSC (nawigacja klienta) leżą w jednym wpisie, więc nawigacja nie tworzy
  osobnych kluczy. Wpis 404 nieistniejącego sluga też trafia do ISR (49 KB); zalew adresów `/p/<losowe>` wypiera strony
  (znane z SA-13, dziś ograniczone formatem sluga) [kod].
- **Listingi:** normalizacja jest prawie pełna. Brakuje:
  - kolejności wartości powtórzonego parametru (`o=A&o=B` i `o=B&o=A` to dwa wpisy; świadomie, bo kolejność może
    zmienić render);
  - wartości domyślnych (`page=1` i brak `page`, domyślny `sort` i jego brak to osobne wpisy).

  Na k6 to marginalne (< 1 pp).
- **Parametry spoza białej listy** (`utm_*`, `gclid`, `fbclid`) wyłączają cache całkowicie [kod] `listing-cache.ts:28-34`.
  W k6 ich nie ma, w ruchu z kampanii i social mediów są i mogą stanowić znaczną część wejść na listingi. To jedyna
  realna strata klucza w prawdziwym ruchu. Usunięcie tych parametrów z klucza (strona ich nie czyta) podniosłoby trafienia
  tego ruchu do poziomu adresu bez nich.
- **Varnish przed API:** pełny URL bez sortowania parametrów. Sklep buduje zapytania deterministycznie (`toApiQuery`),
  więc to nie problem.

### 2.5 Częstotliwość i zakres unieważniania

Przepływ [kod]: outbox → relay → `events` → `worker`; `HttpStorefrontCache::invalidateTags` w paczkach po 100 tagów
wykonuje synchronicznie PURGE w Varnishu, a potem `POST /api/revalidate` sklepu.

| Zdarzenie | Tagi | Paczki | Uwagi |
|---|---|---|---|
| zmiana ceny wariantu | `product-<id>` | tak, `BoundedWaitBatch` (100 / 1 s) | poprawne |
| zmiana stanu | `product-<id>` | tak | **unieważnia także wtedy, gdy poziom dostępności się nie zmienił** (ES nie jest wtedy ruszany) [kod] `RefreshProductOnStockLevelChange.php:82-83, 109-111`. Do sprawdzenia, czy strona albo oferta pokazuje liczbę sztuk; jeśli tylko poziom, to unieważnienie zbędne |
| zmiana promocji | `product-<id>` | **nie**: 1 PURGE i 1 POST na produkt | promocja na 100 tys. produktów to 200 tys. żądań HTTP zamiast ok. 2000 [kod] `InvalidateStorefrontOnPromotionChange.php` |
| zmiana produktu | `product-<id>`, `product-slug-<slug>` | nie | rzadkie, poprawne |
| zmiana drzewa kategorii (każda, także `Reordered`, `Created`) | `catalog` | – | `catalog` jest na **każdej** stronie produktu (menu w layoucie), więc każda zmiana drzewa zeruje cały cache produktów; przy `Revised`/`Moved` dwa razy (zdarzenie i koniec reindeksu poddrzewa) |
| wdrożenie | `catalog` + nowy prefiks buildu | – | nowy build i tak nie widzi starych wpisów |

Do tego **okno 2 s** (`RENDER_WINDOW_MS`): wpis zapisany ≤ 2 s po rewalidacji tagu jest chybieniem. Produkt zmieniany
częściej niż co 2 s nigdy nie zostaje w cache. To świadomy koszt poprawności (wyścig renderu z rewalidacją), który
dotyczy tylko produktów z bardzo częstymi zmianami.

Wpływ na hit ratio: w scenariuszach bez zapisów (`browse`, worf.pl 2026-12-05) zerowy. W W11/W14 (35–50 zmian/s) jest
umiarkowany dla ISR (pula zapisów to inne produkty niż pula `browse`), ale duży dla listy produktów w Varnishu, bo
24 produkty na stronie dają 24 szanse na purge w ciągu 60 s życia.

### 2.6 Dlaczego wyłączenie zapisu ISR nie obniżyło CPU i pogorszyło opóźnienia

Model na liczbach z worf.pl (`store-profiling-2026-12-05.md`, CPU sklepu na odsłonę) [szacunek]:

| | Produkt (h = 20%) | Listing (h = 15%) |
|---|---|---|
| MISS z zapisem / HIT | 55 / 13 ms | 90 / 21 ms |
| udział zapisu i handlera w MISS | ok. 7 ms | ok. 12 ms |
| średnio dziś: (1 − h)·MISS + h·HIT | 46,6 ms | 79,7 ms |
| średnio bez zapisu (wszystko render bez `set`) | ok. 48 ms | ok. 78 ms |

- **CPU zostaje w granicach rozrzutu.** Oszczędność na `set` przy 80–85% chybień równoważy zamiana 15–20% trafień
  w rendery.
- **Opóźnienie rośnie.** Dawne trafienia (11–19 ms) stają się renderami z 2–3 wywołaniami API (52–285 ms), więc
  rosną p50 i ogon.
- **Wniosek dla obu wariantów:** zysk CPU daje tylko większy udział trafień albo tańsze trafienie. Sam koszt zapisu ani
  sama warstwa, w której leży HTML, tego nie zmieniają.

## 3. Jak podnieść hit ratio bez zmiany architektury

Uszeregowane według stosunku zysku do kosztu. Każda pozycja to zmiana w istniejącym kodzie, bez nowej usługi.

| # | Zmiana | Szacowany efekt | Koszt i ryzyko |
|---|---|---|---|
| C1 | **Kompaktowy wpis w `cache-handler.mjs`:** HTML, `rscData` i `segmentData` jako bufory skompresowane (gzip poziomu 1 z `node:zlib`; zstd tylko, jeśli jest stabilne w używanej wersji Node), metadane jako małe pole, zapis binarny bez base64 i bez JSON całego wpisu. Format zmienia się tylko w naszym handlerze, nie w Next (zgodne z ADR). | Wpis produktu z ok. 131 KB do ok. 20–30 KB, czyli 4–6× więcej stron w tych samych 256 MB. Na k6 trafienia produktu z ok. 20% do ok. 45% (limit puli). Przy Zipfie s = 1: z ok. 38% do ok. 48–50%. Trafienie tańsze: mniej RESP, brak `JSON.parse` 130–270 KB i base64, mniej GC; kompresja ok. 1–3 ms przy zapisie, dekompresja < 1 ms [szacunek] | Mała zmiana w jednym pliku z testami. Zmiana formatu unieważnia stare wpisy (prefiks buildu i tak to robi). |
| C2 | **Polityka dopuszczania listingów do ISR** w `listingCachePath`: bez cache dla stron > 5, dla ≥ 2 filtrów naraz i dla fraz dłuższych niż N (opcjonalnie). Takie adresy renderują się na żądanie, jak dziś adresy z `utm_*`. | Mniej zapisów 270 KB (ok. 30–50% zapisów listingów w mieszance k6), mniej CPU `set` (ok. 12 ms na taki render) i mniej presji na LRU stron produktu. Hit ratio listingów bez zmian, bo te adresy i tak nie trafiają | Jedna funkcja i test. Ryzyko: próg za nisko odcina adresy, które się powtarzają (do kalibracji na ruchu). |
| C3 | **Parametry kampanii** (`utm_*`, `gclid`, `fbclid`, `msclkid`) usuwane z klucza listingu zamiast wyłączania cache | Ruch z kampanii trafia w te same wpisy co adres bez parametrów | Strona nie czyta tych parametrów. Lista nazw do utrzymania. |
| C4 | **Wartości domyślne w kluczu:** `page=1` i domyślny `sort` usuwane przy normalizacji | < 1 pp na k6, więcej przy linkach z interfejsu, które je dodają [?] | trywialne |
| C5 | **Zawężenie unieważnień:** zmiana stanu bez zmiany poziomu dostępności bez purge (jeśli strona nie pokazuje liczby sztuk); paczki dla `PromotionPricesChanged` jak dla cen; zmiana drzewa poza poziomem 1 bez `catalog` dla stron produktu (HTML ma tylko działy, panele menu idą z `/api/menu`; okruszki zmienia `Revised`/`Moved`, więc te dwa zostają) [?] | Przy zapisach: mniej purge listy w Varnishu i mniej rewalidacji ISR. W17: 100× mniej żądań HTTP przy masowej promocji | Zmiany w handlerach API z testami (skill `messaging`). Ryzyko starej strony, jeśli założenie o treści strony jest błędne. |
| C6 | **Długość życia listingu** (dziś 4/6 s) | Na k6 mały zysk (adresy się nie powtarzają). Przy prawdziwym ruchu popularne listingi rosną proporcjonalnie do TTL | Decyzja właściciela (W16: listing bez tagów pokazuje cenę starą o TTL). |
| C7 | **Varnish przed API: `s-maxage` i grace dla listy produktów**; obecne 60 s z `max-age` dotyczy też przeglądarki | Niewielki, bo zapytania listy się nie powtarzają | Opisane już w `perf-6-stability` (grace po audycie ES). |

Wszystkie pozycje poza C6 może wykonać sesja. C6 wymaga decyzji właściciela.

## 4. Wariant: HTML i RSC w Varnishu z xkey zamiast ISR w Redisie

### 4.1 Co już jest

- Varnish 9.1 z `vmod_xkey` działa przed API. Purge jest twardy (`xkey.purge`), a mapa strony używa `softpurge`.
- Nazwy tagów API (`xkey`) są identyczne z tagami ISR (`catalog`, `product-<id>`, `product-slug-<slug>`) [kod]
  `apps/store/src/catalog/isr-tags.ts`.
- `HttpStorefrontCache` już wysyła ten sam zestaw tagów do Varnisha i do sklepu jednym przebiegiem, z ponowieniami
  w Messengerze.

Istniejące zdarzenia i workery wystarczą: wariant Varnish usuwa tylko drugi krok (POST do sklepu), nie dodaje nowego.

### 4.2 Porównanie

| Kryterium | ISR w Redisie (dziś) | ISR po C1–C3 | HTML/RSC w Varnishu z xkey |
|---|---|---|---|
| CPU trafienia | 13 ms (produkt), 21 ms (listing) na worf.pl, w Node | ok. 3–8 ms [szacunek] | dziesiątki µs w Varnishu, 0 w Node [?] |
| CPU chybienia | render + `set` (7–12 ms) | render + `set` z kompresją | render (bez `set`); stampede łączone globalnie (request coalescing) |
| Pojemność na 256 MB | ok. 1900 produktów | ok. 8–12 tys. [szacunek] | gzip HTML ok. 11 KB + RSC tylko dla stron faktycznie nawigowanych (ok. 8 KB): ok. 12–20 tys. [szacunek]; narzut obiektu Varnisha i xkey niezmierzony [?] |
| RAM | Redis 320–384 MiB | bez zmian | Varnish +256 MB magazynu albo wspólny magazyn z JSON API; Redis cache zostaje dla data cache (`/api/menu`), chyba że i to przejdzie do Varnisha |
| Koszt unieważnienia | `HSETEX` O(liczba tagów), bez skanowania; okno 2 s chroni przed wyścigiem | bez zmian | `xkey.purge` liniowy względem obiektów pod kluczem i pod blokadą expiry; tag `catalog` na wszystkich obiektach = purge całego cache pod jedną blokadą; moduł w trybie utrzymania, z „known performance issues” [źródło niżej]. Wyścig render/purge jak dziś bez okna 2 s, do rozwiązania osobno (np. krótki TTL w grace albo ponowny purge) |
| Poprawność HTML i RSC | jeden wpis, Next sam wybiera HTML albo RSC | bez zmian | klucz musi uwzględnić `RSC`, `_rsc`, `Next-Router-Prefetch`, `Next-Router-Segment-Prefetch`; `Next-Router-State-Tree` trzeba normalizować, inaczej RSC fragmentuje się per stan klienta. Historia błędów pomylenia RSC z HTML w CDN: CVE-2025-49005, CVE-2025-49826 |
| Tagi strony | Next zbiera tagi z `fetch` automatycznie | bez zmian | odpowiedź strony musi nieść `xkey` z `product-<id>`; App Router nie pozwala stronie ustawić nagłówka, a `proxy.ts` zna tylko slug. Potrzebne `x-next-cache-tags` (czy Next 16.5 wysyła je przy self-hostingu: [?]) albo przepisanie tagów w VCL. Zdarzenia cen i stanów dziś nie wysyłają `product-slug-<slug>` |
| Wiele replik | wspólny Redis, rewalidacja potwierdzana | bez zmian | jeden Varnish dla wszystkich replik, poprawne z definicji; jedna instancja to pojedynczy punkt awarii (dziś też Redis cache) |
| Wdrożenie | prefiks buildu, stare wpisy niewidoczne | bez zmian | HTML wskazuje chunki starego buildu: potrzebny purge całości przy wdrożeniu albo build id w kluczu; skew RSC (`deploymentId`) |
| Ciasteczka | strona bez danych klienta, cache niezależny od ciasteczek | bez zmian | wbudowany VCL omija cache przy `Cookie`: trzeba je usuwać dla tras katalogu i pilnować braku `Set-Cookie` (powierzchnia bezpieczeństwa: skill `security`) |
| Nagłówki Next | ISR ustawia `s-maxage` i `stale-while-revalidate` | bez zmian | bez ISR (`force-dynamic`) Next wysyła `private, no-store`; nadpisanie nagłówkiem nie jest udokumentowanym wzorcem. Zostaje ISR z handlerem „bez zapisu”, czyli Next dalej renderuje w trybie ISR, a cache leży gdzie indziej |
| Zgodność z ADR | tak | tak | wymaga zmiany ADR `storefront-framework.md` |

Źródła: Next.js „CDN caching” i „How revalidation works” (nextjs.org/docs/app/guides/cdn-caching,
.../how-revalidation-works), dokumentacja `vmod_xkey` (github.com/varnish/varnish-modules, `src/vmod_xkey.vcc`),
Varnish Software „Secondary keys” (docs.varnish-software.com/book/invalidation/secondary-keys/), Vinyl Cache 9.0
(vinyl-cache.org/docs/9.0/), NVD CVE-2025-49005 i CVE-2025-49826. Odczyt 2026-12-06.

### 4.3 Czy Varnish uprości architekturę

Częściowo. Odpadłby nasz handler (ok. 275 linii), trasa `/api/revalidate` z sekretem i drugi krok unieważniania.
Doszłyby jednak:
- VCL dla HTML i RSC z normalizacją parametrów (duplikat `listingCachePath` po stronie VCL albo `proxy.ts` przed nim);
- usuwanie ciasteczek;
- emisja i mapowanie tagów strony;
- obsługa wdrożenia;
- ISR z handlerem bez zapisu;
- dalej Redis albo Varnish dla data cache.

Mechanizmów nie ubywa, przesuwają się z kodu, który testujemy w Vitest, do VCL i konfiguracji Next poza
udokumentowanym wzorcem.

Aktualność danych da się zachować w obu wariantach. W ISR gwarantuje ją potwierdzona rewalidacja z oknem 2 s, w Varnishu
twardy `xkey.purge`, tyle że bez ochrony przed wyścigiem render/purge.

### 4.4 Ocena

- **Zysk Varnisha nad ISR po C1 to głównie różnica kosztu trafienia** (kilka ms CPU na trafienie) i ok. 1,5–2×
  pojemności. Przy hit ratio 15–50% daje to ok. 5–15% CPU sklepu na odsłonę [szacunek], przy dużym ryzyku poprawności
  i zmianie ADR.
- **Przy realnym ruchu z wysokim hit ratio (s ≥ 1,1) różnica byłaby większa:** tańsze trafienie mnoży się przez
  większy udział trafień. To jedyny scenariusz, w którym Varnish może wygrać istotnie. Trzeba go zmierzyć na
  realistycznym rozkładzie, nie na obecnym k6.
- **Uproszczenie architektury jest pozorne** (sekcja 4.3).

## 5. Rekomendacja

1. **ISR w Redisie zostaje** (zgodnie z ADR).
2. **Najpierw pomiar zdolny cokolwiek rozstrzygnąć:**
   - scenariusz k6 z rozkładem Zipfa po całej mapie strony;
   - wspólne ziarno dla warmupu i pomiaru;
   - realistyczny udział głębokich stron, literówek i filtrów;
   - metryki Redisa cache (`keyspace_hits`/`misses`, `evicted_keys`, `expired_keys`, `used_memory`) i Varnisha (#1224)
     w każdym przebiegu.

   Bez tego żadna liczba hit ratio nie przenosi się na produkcję.
3. **C1, C2 i C3 jako jedna mała zmiana sklepu, C5 jako osobna zmiana API.** Obie bez nowej usługi.
4. **Varnish dla HTML dopiero, gdy po krokach 2–3 pomiar pokaże**, że trafienia ISR stanowią ponad ok. 30% CPU sklepu
   przy realistycznym rozkładzie i W16 nadal jest spełnione. Wtedy prototyp tylko dla `/p/[slug]` (bez listingów i bez
   RSC na start) i porównanie według sekcji 6.

## 6. Plan benchmarków porównawczych (po wznowieniu programu PERF)

Miejsce i dane: lokalny stos `perf-server` (M4 Max, profil `server`, 10 mln produktów), host bez innych stosów,
indeks zgodny z rewizją (skill `perf`). worf.pl tylko do potwierdzenia kierunku, nie do akceptacji.

**Warianty:**

| Wariant | Opis |
|---|---|
| A | stan obecny (linia bazowa) |
| B | A + C1, C2, C3 |
| C | B + HTML stron produktu w Varnishu z xkey (prototyp na gałęzi, handler ISR bez zapisu dla `/p/`, purge z istniejących zdarzeń). Tylko, jeśli spełniony jest warunek z sekcji 5, punkt 4 |

**Obciążenia:**

1. Obecna mieszanka `browse` (porównywalność z raportami 12-05).
2. Mieszanka realistyczna: produkty Zipf s ∈ {0,8; 1,0; 1,2} po całej mapie strony, kategorie ważone liczbą produktów,
   80% pierwszych stron, frazy Zipf, filtry z puli popularnych kombinacji; 10% odsłon jako nawigacja RSC (`RSC: 1`) dla
   wariantu C.
3. Jak 2, plus zapisy 50/s (W11) i sonda świeżości (W16).
4. Masowa zmiana cen 100 tys. produktów (W17) w trakcie obciążenia 2: czas purge, blokady Varnisha (C), opóźnienie
   stron.
5. Zimny start i stan ustalony osobno: najpierw 15 min rozgrzewania tą samą pulą i ziarnem, potem 30 min pomiaru.

**Metryki każdego przebiegu:**
- trafienia każdej warstwy osobno: `x-nextjs-cache` i `X-Cache` po stronie k6, `keyspace_hits`/`misses`,
  `evicted_keys`, `expired_keys` Redisa cache, `cache_hit`/`cache_miss`/`n_lru_nuked` Varnisha, trafienia request cache
  ES;
- CPU sklepu na odsłonę (cgroup) i na trafienie;
- CPU Varnisha, Redisa, API i ES;
- p50, p95 i p99 ścieżek k6 oraz p95 i p99 API po stronie serwera;
- RAM usług, średni rozmiar wpisu i obiektu;
- świeżość W16 (p95, p99), czas W17;
- liczba wywołań API na odsłonę.

**Metoda:** trzy powtórzenia każdego wariantu na przemian (A, B, C, A, B, C…). Za wynik uznaje się tylko różnicę, w której
zakresy powtórzeń są rozłączne. Raport w `docs/reports/` przypięty do rewizji.

**Kryteria wyboru:**
- B zastępuje A, gdy CPU sklepu na odsłonę spada, a p99 i W16 nie są gorsze.
- C zastępuje B tylko wtedy, gdy jednocześnie:
  - CPU sklepu na odsłonę spada o co najmniej 20% przy obciążeniu 2 lub 3;
  - p99 i W16/W17 nie są gorsze;
  - purge przy W17 nie blokuje Varnisha (p99 trafień w trakcie bez wzrostu);
  - test poprawności HTML i RSC przechodzi: nawigacja klienta, przycisk wstecz, wdrożenie w trakcie, klient z koszykiem.

## Ograniczenia

- Liczby CPU pochodzą z pojedynczych przebiegów na worf.pl (rozrzut do 20%). Model z sekcji 2.6 jest więc szacunkiem
  kierunku, nie wynikiem.
- Pomiar z wyłączonym zapisem ISR nie ma raportu w repozytorium. Przyjęto tylko jego kierunek podany przez właściciela.
- Rozmiary po kompresji (C1) i narzut obiektu Varnisha i xkey są szacunkami. Wymagają pomiaru na prawdziwych wpisach.
- Skośności prawdziwego ruchu sklepu nie znamy. Tabela Zipfa pokazuje wrażliwość wyniku, nie prognozę.
- Hipoteza o wypieraniu stron produktu przez wygasłe wpisy listingów (2.3) nie jest potwierdzona.
