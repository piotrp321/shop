# Profil CPU sklepu (Next.js) na worf.pl i lokalnie (2026-12-05)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Profilowana rewizja: `main` 9232782c (promocja #1170, wdrożona na worf.pl; `apps/store` bez zmian względem `develop`
6ee752ad). Pod `store-5854dc6dbb-5r7tz` (Node v24.22.3, Next.js 16.4.6, `@sentry/nextjs` 11.12.0), dane profilu
`server` (10 mln produktów). Okno na worf.pl ok. 13:58–14:06, uzgodnione z sesją programu PERF (sklep otwarty, bez
innego pomiaru; pod dostawał też ok. 1/4 ruchu publicznego, który w tym czasie był znikomy: 0,07% CPU poza żądaniami).
Godziny w czasie polskim.

Lokalnie obraz tej samej rewizji (`next build`, `node server.js`, `--cpus=1`) na danych stosu `perf-server` (10 mln
produktów, API 28224a55, indeks `products_20261204092150068_b36a05` bez sprawdzenia wersji definicji). Host był obciążony
innymi stosami, więc czasy lokalne są wyłącznie porównawcze. Wnioski opierają się na proporcjach profili i liczbie
wywołań, a liczby CPU na odsłonę pochodzą z worf.pl.

Wyniki i narzędzia: `store-profiling-2026-12-05/`.

## Metoda

- **Inspektor Node.** Na worf.pl: `make -C infra/k8s node-inspect APP=store`. Na końcu okna inspektor zamknięto
  (`process._debugEnd()`) i potwierdzono, że port 9229 odrzuca połączenia. Lokalnie: `node --inspect` w kontenerze
  sklepu. Profiler V8 był sterowany przez CDP (`tools/cdp.mjs`) z próbkowaniem co 250 µs. Tracingu Sentry nie
  włączano.
- **Pojedyncze odsłony** wysyłane z wnętrza procesu sklepu do `127.0.0.1:3000` (`tools/batch.template.js`), po kolei,
  bez innego ruchu z naszej strony. Każda odsłona ma CPU procesu (`process.cpuUsage`) od wysłania żądania do 300 ms po
  ostatnim bajcie, więc liczy się też zapis do cache ISR. Do tego czas, nagłówek `x-nextjs-cache` i bajty (gzip).
- **Strony** (`tools/mkplan.py`):
  - 20 kategorii z różnych poziomów drzewa;
  - 20 fraz wyszukiwania;
  - 20 listingów z filtrem `o=Kolor:czarne&cena-od=…`;
  - 20 produktów;
  - strona główna.
- **Przebiegi:**
  - **A** (dwa powtórzenia na różnych adresach, A1 i A2): dla każdego adresu najpierw MISS, zaraz potem HIT.
  - **B**: profil 10 odsłon MISS danego typu.
  - **H**: profile samych trafień, kilkanaście HIT w ok. 2 s, bo wpis listingu żyje 6 s.
- **Wywołania API** zliczono przez `diagnostics_channel` undici w procesie sklepu (`tools/calls.template.js`): ścieżka,
  `x-cache` Varnisha i czas.
- **Porównanie API i strony** dla 6 fraz: API wołane wprost (`API_INTERNAL_URL`), API przez Varnisha i ta sama strona
  renderowana dynamicznie (`?utm_source=perf` omija cache HTML) przy ciepłym Varnishu.
- **Przypisanie CPU do kodu** (`tools/analyze.mjs`):
  - Pozycje w chunkach `.next` są mapowane mapami źródeł z lokalnego buildu tej samej rewizji z
    `experimental.serverSourceMaps`. Chunki tego buildu są identyczne bajt w bajt z obrazem produkcyjnym; to była
    zmiana tylko w kopii lokalnej, bez commita.
  - „Właściciel” próbki to najbliższa ramka spoza rdzenia Node na stosie, więc np. zapis do gniazda z handlera cache
    liczy się jako koszt handlera.
- **Pojemność cache ISR:** lokalnie wyrenderowano po kolei 2232 różne strony produktu na pustym Redisie cache o tej
  samej konfiguracji co worf.pl (`maxmemory 256mb`, `allkeys-lru`), notując `evicted_keys` i `dbsize`.

Narzut profilera podnosi CPU w przebiegach B i H, więc CPU na odsłonę podają przebiegi A (bez profilera), a profile
służą tylko do proporcji.

## Wyniki

### CPU jednej odsłony na worf.pl (przebiegi A1 i A2, mediana, n=10 na typ, strona główna n=3+3)

| Strona | MISS: CPU ms | MISS: czas ms | HIT: CPU ms | HIT: czas ms | Lokalnie MISS / HIT CPU ms |
|---|---|---|---|---|---|
| kategoria | 93 / 86 | 132 / 135 | 21 / 21 | 18 / 19 | 30 / 12 |
| wyszukiwanie | 97 / 78 | 263 / 145 | 22 / 19 | 19 / 18 | 30 / 10 |
| listing z filtrem | 92 / 102 | 270 / 285 | 22 / 29 | 21 / 22 | 32 / 11 |
| produkt | 54 / 56 | 52 / 61 | 13 / 13 | 11 / 12 | 23 / 5 |
| strona główna | 176 / 307 (120–360) | 97 / 91 | 38 / 27 | 30 / 28 | 48 / – |

- **Obserwacja:** MISS listingu kosztuje sklep ok. 80–100 ms CPU, a HIT ok. 20 ms, czyli 4–5 razy mniej. Produkt:
  55 i 13 ms. Strona główna przy MISS 2–3 razy więcej niż listing, z dużym rozrzutem.
- **Obserwacja:** worf.pl zużywa na tę samą odsłonę ok. 3 razy więcej CPU niż kontener lokalny. Przyczyna (wolniejszy
  vCPU, współdzielenie węzła) nie jest ustalona.
- Strona HIT ma 22–32 KB gzip (220–240 KB HTML) dla listingów i 11 KB dla produktu.

### Wywołania API i Elasticsearcha na odsłonę (worf.pl, `calls-worf.txt`)

| Odsłona | Wywołania sklepu (Varnish) |
|---|---|
| listing MISS (kategoria) | `GET /api/v1/categories` ×2 (HIT, 2–5 ms), `GET /api/v1/products?…` (MISS, 100–135 ms), `GET /api/v1/product-offers?productId=…` (HIT, ok. 1 ms) |
| listing MISS (wyszukiwanie, filtr, strona główna) | to samo z jednym odczytem drzewa; strona główna bez cache Varnisha drzewa: 17 ms |
| wyszukiwanie bez wyników | drzewo i `products` (28 ms), bez ofert |
| produkt MISS | drzewo (HIT, 3–14 ms), `GET /api/v1/products/{slug}` (MISS, 10–15 ms), `product-offers` (MISS, 8–12 ms) |
| każda odsłona HIT (listing i produkt) | 0 |
| listing z dowolnym parametrem spoza listy (`?utm_source=…`) | render dynamiczny bez cache HTML: 3 wywołania (HIT Varnisha), 56 ms |

- Drugi odczyt drzewa przy kategorii pochodzi z `proxy.ts` (`isCurrentCategoryAddress`, co 4 s na proces). Pierwszy to
  render strony (`loadCategoryTree`, przy każdym renderze listingu). Drzewo ma 27 KB JSON.
- Nie ma powtórzonych zapytań w obrębie jednego renderu (`React.cache` działa) ani odczytów sekwencyjnych ponad
  potrzebę: oferty czekają na listę produktów, bo potrzebują ich identyfikatorów.
- **Elasticsearch:** `GET /api/v1/products` to jedno `_msearch`. Grupa faset ponad limit terms dodaje dwa zapytania,
  a fraza bez dokładnego trafienia jest szukana drugi raz z literówkami (`ElasticsearchProductSearch`). Strona produktu
  nie czyta Elasticsearcha.
  - Lokalne liczniki `_stats/search` mają tło innych zapytań (kilkanaście co kilka sekund przy braku ruchu sklepu),
    więc liczby zapytań na odsłonę nie da się z nich odczytać wiarygodnie. Podana liczba pochodzi z kodu, nie z pomiaru.
- **Prefetch:** linki katalogu mają `prefetch={false}`. Najechanie i dotknięcie linków na `/c/bieganie` nie wysłało ani
  jednego żądania `_rsc`. Prefetch nie obciąża serwera.
- Każda odsłona w przeglądarce wysyła z klienta `GET /auth/session` i `GET /api/cart/summary` (`no-store`) oraz
  `GET /api/site`, który przeglądarka trzyma 5 min.
  - k6 (`load/lib/flows.js`) wysyła wszystkie trzy przy każdej odsłonie, bo nie ma cache przeglądarki, więc zawyża
    ruch BFF o jedno żądanie na odsłonę.
  - Lokalnie każde z nich bez ciasteczek kosztuje 2,4–2,8 ms CPU. To razem więcej niż lokalny HIT strony (7 ms) i trafia
    do `store-checkout`, którego CPU ten raport nie profilował.

### Koszt warstwy Next względem samego API (worf.pl, wyszukiwanie, `api-vs-page-worf.txt`)

| | Czas ms | CPU sklepu ms |
|---|---|---|
| API wprost: drzewo / lista produktów / oferty | 10–18 / 25–83 / 3–16 | – |
| API przez Varnisha (ciepły) | 2–7 każde | – |
| strona renderowana dynamicznie przy ciepłym Varnishu | 36–66 | 51–94 |
| ta sama strona, ISR MISS (API zimne) | 84–235 | 55–314 |
| ta sama strona, ISR HIT | 18–19 | 19–22 |

- **Obserwacja:** sam render Next (RSC, SSR, HTML, zapis do cache) to ok. 50–90 ms CPU na listing. To tyle, ile zajmuje
  API z Elasticsearchem: lista produktów to 100–135 ms czasu na MISS Varnisha. Frontend jest więc ok. połową kosztu
  MISS listingu.
  - Szacunek B22 w planie programu (sklep ok. 40 ms CPU) był za niski dla worf.pl. Lokalnie wychodzi 30 ms.

### Gdzie idzie CPU (profile worf.pl, `flamegraphs/`, `profiles/`)

Udział „właściciela” w CPU procesu: 50 odsłon MISS wszystkich typów i ok. 200 odsłon HIT. Na kolejnych liniach
przeliczenie na typowy listing: MISS ok. 90 ms CPU, HIT ok. 21 ms.

| Właściciel | MISS | ok. ms na listing MISS | HIT | ok. ms na listing HIT |
|---|---|---|---|---|
| Next.js + React, runtime `app-page` (RSC, SSR, Flight) | 31,0% | 28 | 3,6% | 1 |
| Next w chunkach aplikacji (vendored RSC, runtime Turbopack, metadane) | 12,8% | 12 | 12,8% | 3 |
| handler cache ISR + klient Redis (`cache-handler.mjs`, `@redis/client`) | 13,4% | 12 | 22,2% | 5 |
| serwer Next (router, `base-server`, kompresja odpowiedzi, `tracer`) | 8,2% | 7 | 17,8% | 4 |
| GC | 5,6% | 5 | 19,6% | 4 |
| instrumentacja Sentry / OpenTelemetry (przy wyłączonym tracingu) | 5,5% | 5 | 7,3% | 1,5 |
| nasz kod (`src/`, `app/`) | 4,3% | 4 | 0% | 0 |
| rdzeń Node bez wywołującego z aplikacji (gniazda, pętla zdarzeń, parser HTTP) | 11,7% | 11 | 8,1% | 2 |
| lucide-react, reszta, klient pomiaru | ok. 7% | 6 | ok. 8% | 2 |

Najdroższe pojedyncze funkcje:

- **MISS** (`profiles/worf-all-miss.txt`):
  - `set` w `cache-handler.mjs`: 7,7% łącznie, z czego 6,9% własne. To `JSON.stringify` wpisu ok. 520 KB i kodowanie
    base64 jego części.
  - Zapis do gniazda Redisa (`@redis/client` `#write`): 5%.
  - Funkcje runtime `app-page-turbo.runtime.prod.js` (render Flight i Fizz): po 2–10% łącznie.
  - Kodowanie UTF-8 (`utf8Write`, `decodeUTF8`): ok. 3%.
  - Budowa żądania klienta API (`src/api/client.ts`, `new Request` z `AbortSignal.any` i `AbortSignal.timeout`): do
    4,8% łącznie, razem z wywołaniem fetch.
  - Ikony `lucide-react` (`toLucideIconData`): 1,1%.
- **HIT** (`profiles/worf-all-hit.txt`):
  - GC: 19,6%.
  - `get` w `cache-handler.mjs` (`JSON.parse` wpisu i base64 na bufory): 10,7%.
  - Dekoder RESP klienta Redis dla wartości 520 KB: 9,7%.
  - Kompresja gzip odpowiedzi w Next (`compression`): 6,4%.
  - `Buffer.toString` i `utf8Slice`: ok. 7%.
  - `startActiveSpan` i `withScope` Sentry z `tracer` Next: ok. 3% każde.

Nasz kod jest mały: ok. 4 ms na listing MISS. Koszt to mechanika: render RSC i SSR w Next, serializacja wpisu ISR
i transport dużego wpisu do i z Redisa, GC tych buforów, kompresja i instrumentacja.

### Sentry po #1111 (worf.pl)

- **Tracing:** w działającym procesie `tracesSampleRate` jest `null`, nie ma `tracesSampler` ani
  `SENTRY_TRACES_SAMPLE_RATE`. Tracing jest wyłączony.
- **Raportowanie błędów:** klient ma DSN, `environment: demo`, transport i integracje błędów (`OnUncaughtException`,
  `OnUnhandledRejection`, `LinkedErrors`). Dostarczenia zdarzenia nie sprawdzono: wymagałoby to wywołania błędu na
  produkcji albo wglądu w projekt Sentry. Konfiguracja wysyłki jest poprawna.
- **Koszt:** mimo wyłączonego tracingu instrumentacja (OpenTelemetry API, `@apm-js-collab/code-transformer`,
  integracje `Http`, `NodeFetch`, scope'y Sentry wokół spanów Next) to 5,5% CPU MISS i 7,3% CPU HIT. Na podzie bez
  ruchu daje 17% z bardzo małego CPU tła.

### Niski współczynnik trafień cache HTML na worf.pl (14–20%)

Produkt i listingi mają różne przyczyny.

**1. Produkt (20,3%): za mała pojemność Redisa cache na wpisy tej wielkości.** Mechanizm potwierdzony lokalnie, na
worf.pl zgodny z liczbami.

- **Rozmiar wpisu ISR produktu:** 156–200 KB. Składa się z HTML 63 KB, `rscData` 39 KB (base64) i `segmentData` 44 KB
  (`/_tree`, `/_full`, `/_head`).
- **Pojemność:** Redis cache z `maxmemory 256mb` mieści ok. 1480 stron produktu, potem LRU zaczyna wyrzucać wpisy
  (`redis-capacity-local.txt`: wyrzucenia od 1490 kluczy, 774 wyrzucenia na 2232 strony). Raport
  `perf-shop-worf-2026-12-05` pokazał `redis-cache` na worf.pl na 291 MiB, czyli przy limicie.
- **Symulacja LRU** mieszanki k6 (5000 produktów równomiernie, 7100 odsłon w 18 min od zimnego cache):

  | Pojemność cache | Trafienia |
  |---|---|
  | bez limitu | 47% |
  | 1480 wpisów | 26% |
  | 1200 wpisów (część pamięci zajmują listingi) | 22% |
  | zmierzone na worf.pl | 20,3% |

  W stanie ustalonym 1480 wpisów daje 29% zamiast 92%.
- **Zastrzeżenie:** `evicted_keys` na worf.pl nie odczytano (Grafana go nie zbiera, a okno było już zamknięte).
  Potwierdzi to jeden odczyt `INFO stats` w następnym oknie.

**2. Listingi (kategoria 14,5%, wyszukiwanie 11,8%, filtr 0,2%): krótkie życie wpisu i unikalne adresy w mieszance.**
Tu nie ma błędu.

- **Rozmiar wpisu:** ok. 520 KB. HTML ma 222 KB, z czego 108 KB to wbudowany payload Flight. `rscData` ma 133 KB,
  a `segmentData./_full` 133 KB, czyli drugą, identyczną kopię `rscData`.
- **Czas życia wpisu:** 6 s (`revalidate` 4 s, usunięcie po 1,5×), a strona STALE trafia się tylko do usunięcia.
  Trafienie wymaga więc powtórki tego samego adresu w ciągu 6 s.
- **Mieszanka k6:** prawie każda odsłona listingu ma inny adres. Losowe filtry, rzadkie frazy i literówki, losowe
  frazy i głębokie strony nigdy się nie powtarzają. Kategorie rozkładają się na kilkaset adresów.
- **Parametry spoza listy:** wejście z parametrem spoza listy (np. `utm_*`) zawsze renderuje bez cache HTML. W k6
  takich nie ma, w ruchu publicznym są.
- **Wniosek:** wynik listingów to własność mieszanki i 6 s, nie awaria cache. Zmiana wymaga decyzji o świeżości cen
  i stanów na listingu (W16), nie poprawki.

## Zbędna praca frontendu

1. **Wpis ISR przechowuje payload RSC trzy razy:**
   - w HTML (Flight, 108 KB);
   - w `rscData` (base64, 133 KB);
   - w `segmentData./_full` (ta sama treść co `rscData`, 133 KB).

   Druga kopia to 25% wpisu listingu i ok. 28% wpisu produktu. Każdy HIT czyta, parsuje i dekoduje całość, a GC ją
   sprząta.
2. **Wpis jest trzymany jako JSON z base64**, więc każdy MISS robi `JSON.stringify` 520 KB, a każdy HIT
   `JSON.parse` i dekodowanie base64. Razem z transportem RESP to 13% CPU MISS i 22% CPU HIT, plus większość GC
   przy HIT.
3. **Kompresja gzip każdej odpowiedzi w procesie Node** (`compress` Next), także HIT tej samej strony: ok. 6% CPU HIT.
4. **Instrumentacja Sentry/OpenTelemetry przy wyłączonym tracingu**: 5–7% CPU. Spany i scope'y są tworzone
   i odrzucane.
5. **Dwa odczyty drzewa kategorii na listing MISS kategorii**: render i `proxy.ts` co 4 s na proces. To HIT Varnisha
   i 27 KB JSON, ok. 2–5 ms czasu na odczyt. Mało.
6. **Dwa żądania BFF bez cache na każdą odsłonę** (`/auth/session`, `/api/cart/summary`), każde porównywalne kosztem
   z trzecią częścią HIT strony. Plus `/api/site` przy każdej odsłonie w k6.
7. **Kafelki listingu przekazują do komponentu klienta pełne warianty z ofertami** (`TileOffer`): 76 obiektów
   wariantu na 24 kafelki, ok. 3,4 KB na kafelek. Payload RSC 99 KB trafia 3 razy do wpisu i raz do HTML.

## Propozycje uproszczeń

Szacunki zysku są liczone z udziałów w profilu i z symulacji. Każda zmiana wymaga pomiaru przed i po.

| # | Propozycja | Szacowany zysk | Koszt i ryzyko | Kto decyduje |
|---|---|---|---|---|
| P1 | Pojemność cache ISR dla stron produktu. Warianty: (a) `maxmemory` Redisa cache z 256 MB do 1 GB; (b) kompresja wpisu w `cache-handler.mjs` (np. gzip poziomu 1; HTML i Flight kompresują się kilkukrotnie); (c) oba. | Trafienia produktu w mieszance k6: 20% → ok. 45% w 18 min, do ok. 90% w stanie ustalonym. Każde trafienie oszczędza ok. 40 ms CPU sklepu i 3 wywołania API (dwa z nich to MISS Varnisha po 10–15 ms). Przy 6,6 odsłony/s produktu to ok. 0,07 rdzenia sklepu w 18 min i ok. 0,2 rdzenia w stanie ustalonym, plus odciążenie API. | (a): zmiana konfiguracji, pamięć serwera (PERF-9). (b): kod handlera, CPU kompresji ok. 2–4 ms na zapis i ok. 1 ms na odczyt, mniejszy transport. | właściciel: pamięć serwera albo zmiana handlera |
| P2 | Nie zapisywać `segmentData./_full`, które jest kopią `rscData` (w handlerze cache albo konfiguracją Next, jeśli 16.4 na to pozwala). | Wpis −25% (listing) / −28% (produkt): pojemność +33%, mniej pracy `get`/`set` i GC. Ok. 5% CPU HIT. | Trzeba sprawdzić, czy nawigacja klienta (`router.push` w filtrach, kliknięcie linku) czyta `/_full` przez segment cache. Bez tego to ryzyko pustych nawigacji. | sesja, po teście nawigacji |
| P3 | Kompresja odpowiedzi poza Node: `compress: false` w Next i gzip/brotli na ingressie. | ok. 6% CPU HIT i 2–3% CPU MISS sklepu. Część kosztu przenosi się do Traefika na tym samym węźle. | Konfiguracja ingressu w chartcie i compose. | sesja |
| P4 | Lżejsza inicjalizacja Sentry przy wyłączonym tracingu: bez integracji tworzących spany (`Http` w trybie tylko błędów, bez `NodeFetch`; ocenić `skipOpenTelemetrySetup`), z zachowaniem raportowania błędów i `onRequestError`. | do 5–7% CPU sklepu. | Skill `store-sentry`. Test, że błąd serwera nadal dochodzi. | sesja |
| P5 | Jedno żądanie BFF na odsłonę zamiast `/auth/session` i `/api/cart/summary`; w k6 `/api/site` raz na sesję jak w przeglądarce. | −1 żądanie BFF na odsłonę (ok. 2,5 ms CPU lokalnie, ok. 7 ms na worf.pl). W k6 −2 żądania na odsłonę do `store-checkout`. | Zmiana kontraktu BFF i klienta. Poprawka k6 jest osobna i tania. | sesja |
| P6 | Mniejszy payload kafelka: wariant i oferta liczone na serwerze, do klienta tylko to, czego potrzebuje wybór wariantu. | Payload RSC listingu do ok. −30–50%, wpis i HTML proporcjonalnie mniejsze, krótszy render Flight. | Zmiana komponentów `ProductTile`/`TileOffer` i ich testów. | sesja, UX bez zmian |
| P7 | Drzewo kategorii: jeden odczyt na render listingu, bez drugiego w `proxy.ts` przy każdym odświeżeniu, albo drzewo w data cache z tagiem `catalog` jak `/api/menu`. | ok. 1–2% MISS, mniej żądań do Varnisha. | Świeżość adresów kategorii po zmianie drzewa (rewalidacja `catalog`). | sesja |
| P8 | Dłuższe życie wpisu listingu (np. 30 s zamiast 6 s). | Trafienia popularnych listingów w górę. Na mieszance k6 zysk mały, bo większość adresów się nie powtarza. | Świeżość cen i stanów na listingu (W16). | właściciel |

Kolejność według zysku do kosztu: P1(a) i P2, potem P4 i P3, P5. P6–P8 są mniejsze albo zależą od decyzji
produktowej.

## Ograniczenia

- Jeden przebieg na każdy typ, w dwóch powtórzeniach A na różnych adresach. Rozrzut CPU między A1 i A2 sięga 20%, przy
  stronie głównej więcej. Liczby to obserwacje, nie wynik akceptacyjny.
- `store-checkout` (BFF, koszyk, kasa) nie był profilowany.
- `evicted_keys` Redisa cache na worf.pl nie odczytano. Dostarczenia zdarzenia Sentry nie sprawdzono.
- Mapowanie map źródeł przypisuje część kodu Next z chunków aplikacji do pierwszej linii modułu vendored, więc
  podział wewnątrz „Next w chunkach aplikacji” jest przybliżony. Podział między kategoriami jest dokładny.

## Pliki

- `flamegraphs/`: flame graphy SVG (szerokość = CPU; niebieski nasz kod, pomarańczowy runtime `app-page`, żółty serwer
  Next, zielony rdzeń Node, czerwony handler cache i Redis, szary GC):
  - `worf-all-miss.svg`, `worf-all-hit.svg`: wszystkie odsłony MISS i HIT;
  - `worf-category-miss.svg`, `worf-product-miss.svg`: jeden typ strony.
- `profiles/*.txt` i `*.categories.json`: udziały, najdroższe funkcje i nasz kod na każdy profil. Surowe
  `.cpuprofile` nie są dołączone.
- `pass-a.txt`: CPU i czas na odsłonę (worf.pl A1, A2, lokalnie).
- `calls-worf.txt`: wywołania API na odsłonę.
- `api-vs-page-worf.txt`: porównanie API i strony.
- `redis-capacity-local.txt`: pojemność Redisa cache.
- `tools/`: skrypty pomiaru (klient CDP, plan odsłon, licznik wywołań, analiza profilu). To artefakty raportu, nie
  narzędzia projektu.
