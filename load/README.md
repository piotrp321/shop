# Testy obciążeniowe (k6)

Skrypty k6 krytycznych ścieżek sklepu. Specyfikacja: `docs/features/hardening/spec.md` (sekcja „Testy obciążeniowe”).
k6 działa w kontenerze, obraz jest przypięty tagiem i digestem w `k6.sh` (jedyne miejsce); na hoście nic się nie instaluje.

## Uruchamianie

- `make load-smoke` – jeden użytkownik, jedna iteracja każdego scenariusza (strony katalogu, kategoria i wyszukiwarka z filtrem i bez,
  koszyk, checkout gościa na 1 sztukę) na działającym stosie compose (`make up`, `make seed`). Bez progów wydajności, ale
  niepowodzenie scenariusza (odpowiedź inna niż oczekiwana, żądanie z błędem, checkout bez zamówienia i rozpoczętej płatności)
  kończy się kodem niezerowym (99; 108 – odrzucone zamówienie przerywa przebieg; 2 – stos nie działa). k6 biegnie
  w sieci stosu i woła `http://store:3000` oraz `http://api`; `Origin` zapisów to publiczny adres sklepu (`STORE_URL`
  kontenera sklepu), którego BFF wymaga. CI uruchamia ten cel po testach E2E. Z `CHECKOUT_URL=http://store-checkout:3000`
  (usługa profilu `checkout` przy `STORE_MODE=production`) koszyk, kasa, logowanie i paczki JS idą do drugiego
  serwera sklepu, jak w klastrze (`lib/config.js`, `docs/features/overload-protection/spec.md`, R6).
- `make load-cookies` – test klienta k6 (`lib/http.js`) na serwerze, który ustawia ciasteczko z `Secure`, w Dockerze, bez stosu
  (`test/cookies.sh`). Sklep za ingressem z TLS (klaster) ustawia ciasteczka z `Secure`, a k6 woła go po `http://store:3000`, gdzie
  takich ciasteczek nie odsyła; gdy `STORE_URL` jest `http:`, a `STORE_ORIGIN` `https:`, klient odsyła je mimo to, jak przeglądarka.
  CI uruchamia ten cel po testach E2E.
- `make load-panel` – W7 panelu (program wydajności, PERF-7): mieszanka żądań panelu administracyjnego w tempie jego użytkowników,
  na działającym stosie z danymi profilu (`make seed-scale`); `make load-panel PANEL_MODE=p4 SHOP_URLS_FILE=…` – P4 (wpływ
  panelu na sklep). Opis: „Panel (W7 i P4)” niżej. `make load-panel-check` – testy narzędzi na ścieżkach błędu, bez stosu
  (należy do `make test`).
- `make load-logic` – test stanu scenariusza zapisów (`lib/write-state.js`: ceny zmiany, stany oczekiwane po zapisach
  potwierdzonych, odrzuconych i bez odpowiedzi, porównanie z indeksem, dobór próby) w kontenerze k6, bez sieci i bez stosu
  (`test/write-state.sh`). CI uruchamia ten cel po testach E2E.
- `sh load/writes.sh` – scenariusz zapisów (niżej, „Scenariusz zapisów”), lokalnie albo wobec serwera.
- `make load-unit-cost UNIT_OUT=<katalog>` – koszt jednostkowy każdej ścieżki na stosie compose tego worktree
  (`unit-cost.sh`, niżej „Koszt jednostkowy”); w klastrze etap `unit` w `make -C infra/k8s measure`. `make load-unit-check` –
  test tabeli na licznikach zapisanych ręcznie, odrzucanych ustawień i ścieżki klastra na zaślepce `docker`, bez stosu
  (należy do `make test`).
- `make -C infra/k8s load LOAD_OUT=<katalog poza repo>` – pomiar (`infra/k8s/scripts/load.sh`): rozgrzanie (`warmup.js`),
  przebieg rosnący do nasycenia (`saturate.js`), przebieg stały (`steady.js`), na danych z seeda albo z generatora
  (`LOAD_DATA=seed|medium|server|full`). Opis, kody wyjścia i ustawienia są w nagłówku skryptu i w `CLAUDE.md`.

## Skrypty

| Plik | Rola |
|---|---|
| `smoke.js` | jedna iteracja każdego scenariusza, progi: wszystkie sprawdzenia, brak błędów, 1 zamówienie z rozpoczętą płatnością |
| `pool.js` | pula stron pomiaru (adresy produktów, frazy i fasety listingów) z mapy strony i API do pliku `/out/pool.json`, raz przed rozgrzewką („Pula i powtarzalność”) |
| `warmup.js` | niskie stałe tempo odczytu i koszyka oraz kilka checkoutów przed pomiarem, na puli i modelu ruchu pomiaru |
| `saturate.js` | tempo iteracji rośnie schodkami (`RAMP_*`) aż p95 odpowiedzi schodka przekroczy 2 s albo błędy 5xx i sieci 1%; wynik: `ramp.json` i `steady-rate` (70% przepustowości) |
| `steady.js` | stałe tempo odczytu i koszyka (`STEADY_RATE`) oraz checkout o stałej, ograniczonej równoległości (`CHECKOUT_VUS`); wynik: `steady.json`; pominięte iteracje odczytu (generator nie zdążył w zadanym tempie) dają kod 99 i werdykt „nie jest pomiarem” |
| `baseline.py` | pomiar zimnej i ciepłej ścieżki katalogu samymi GET (program wydajności, PERF-0: W1–W4, W8), także na worf.pl: mieszanka adresów z danych, tryby pojedynczy, otwarty (stałe tempo) i skok; czasy klienta, szacunek sieci, nagłówki cache, kontrakt odpowiedzi; dowodem zimnej ścieżki są tylko wiersze raportu `cache=miss` (chybienie warstwy własnego celu). Python i curl na hoście; w klastrze (sklep może być zamknięty) woła go `make -C infra/k8s measure`: Job w namespace sklepu, przez Servicey `varnish` i `store`, etapy single, open (tempo rośnie osobno dla stron produktów i listingów), burst i w1 (osobny przebieg na rodzaj adresu); raport ma wiersz na cel, rodzaj i stan cache, a kolumna `p99_basis` mówi, czy p99 opiera się na 1000 pełnych próbkach (`1000+`), czy tylko na całym przebiegu (`whole-run-<n>`); `run --reuse N` i `--fit` dla kosztu jednostkowego; użycie i kody wyjścia w nagłówku |
| `unit-cost.sh` | koszt jednostkowy: każda ścieżka osobno w stałym tempie, liczniki stosu przed i po wierszu, tabela `unit.md` („Koszt jednostkowy”) |
| `unit.js` | wiersze `cart` i `checkout` kosztu jednostkowego (koszyk gościa; zamówienie gościa na 1 sztukę z rozpoczęciem płatności) w stałym tempie |
| `panel.sh` | `make load-panel`: jedno polecenie dla W7 i P4: sesja konta testowego `test-admin`, mieszanka z danych, k6, trzy przebiegi, raport |
| `panel.js` | scenariusz k6 panelu (mieszanka w modelu otwartym, wątki najgorszych przypadków, ruch sklepu dla P4) |
| `panel_mix.py` | mieszanka żądań panelu z danych przez API (klasy: listy, strony głębokie, frazy według częstości, kategorie według rozmiaru, kombinacje, zamówienia, klienci, kody, dashboard) |
| `panel_report.py` | mediana przebiegów i rozrzut, werdykt względem W7, różnica z panelem i bez dla P4, obciążenie PostgreSQL |
| `writes.js`, `writes.sh` | scenariusz zapisów: zmiany cen i przyjęcia stanu przez API panelu w modelu otwartym, świeżość indeksu (W16) i kontrola zgodności (W13); wynik: `writes.json` |
| `lib/` | konfiguracja z `ENV`, dane z publicznego API (`setup()`), przepływy, metryki, podsumowania; dla zapisów: API i sesja panelu (`admin.js`), zapytanie wariantu (`variant-query.js`), próba (`write-sample.js`), stan wariantów (`write-state.js`) |

## Scenariusze i dane

- Odczyt i koszyk (udziały w `lib/config.js`, `MIX`): lista `/` 10%, kategoria `/<ścieżka>` 20%, strona produktu
  `/p<id>-<slug>` 35%, wyszukiwarka `/szukaj/<fraza>` 25% (część listingów z filtrami albo sortowaniem, przepływy `category_filtered`
  i `search_filtered`; który produkt, kategoria, strona, fraza, filtr i sortowanie: „Model ruchu”; numer strony listingu jest częścią adresu, `/<ścieżka>/<n>` i `/szukaj/<fraza>/<n>`, a filtry i sortowanie zostają w query), koszyk 10% (dodanie przez `/api/cart/items`, `/api/cart`, strona `/cart`). Skrypty pobierają
  dokumenty HTML i wywołania API sklepu, bez plików statycznych i zdjęć. Przełączniki wdrożenia są w HTML, więc strona katalogu nie
  wysyła już `/api/site`. Jedyne żądanie, które przeglądarka wysyła sama po załadowaniu HTML z layoutu sklepu, to
  `/api/cart/summary` z sesją konta (`HeaderSession`), i tylko przeglądarka z ciasteczkiem `store_present`, które BFF
  ustawia razem z koszykiem albo sesją. Iteracja to nowa przeglądarka z pustym słoikiem, więc po stronie katalogu nie
  wysyła niczego; po przepływie `cart` (dodanie ustawia koszyk i znacznik) strona `/cart` ma już to żądanie
  (`pageLoad` sprawdza znacznik w słoiku iteracji). Ma tag `kind=page` i `flow=page_cart_summary`, więc `kind=read`
  i przepływy stron zostają takie, jak były, a to żądanie da się oddzielić w wynikach. Menu `/api/menu` sklep czyta
  dopiero po otwarciu działu, więc go tu nie ma. Ma te same tagi `step` i `scenario` co strona, więc wchodzi do
  kryterium nasycenia (progi kroków w `saturate.js`) i do raportów kroków i scenariuszy; odróżnia je tylko `kind=page`
  i `flow=page_*`. Próg `http_req_failed` (`rate==0`) w `shop.js` też je obejmuje: to prawdziwe żądanie przeglądarki,
  a 503 to realny błąd. Liczba żądań na odsłonę (`/api/site` i summary na każdej stronie, potem tylko summary z koszykiem
  albo sesją) zmieniła się, więc punktu nasycenia i `steady-rate` nie porównuje się z przebiegami sprzed tej zmiany.
- Nawigacja RSC: `RSC_NAVIGATION_SHARE` (0–1, domyślnie 0) to udział odsłon katalogu, które są nawigacją routera klienta
  (jedno żądanie RSC strony z nagłówkami `RSC` i `Next-Router-State-Tree` oraz parametrem `_rsc` liczonym jak w Next.js),
  zamiast wczytania strony z `page_*`. Tag `kind=rsc`, przepływ jak strona. Losowanie z osobnego strumienia, więc odwiedzane
  strony nie zależą od udziału. Używa go benchmark wariantów cache HTML (`docs/features/frontend-cache/plan.md`).
- Checkout: dodanie losowego wariantu możliwego do kupienia (ilość 1), odczyt koszyka i `POST /api/checkout` z losowym
  dostawcą płatności. Zamówienie z rozpoczętą płatnością (`redirectUrl`) to sukces.
  Zamówienie dostaje listę pozycji odczytanego koszyka i kupującego `buyer: "guest"` (jak kasa gościa); odpowiedź 422
  albo 409 `cart-changed` to błąd skryptu, więc kończy przebieg (kod 108) komunikatem ze statusem, typem i polami
  naruszeń.
- Dane wejściowe czyta `setup()` (`lib/data.js`) z publicznego API; pusty katalog przerywa przebieg. Katalog nie jest
  nigdy listowany w całości: liczba żądań szczegółów produktów zależy od `DISCOVER_PRODUCTS`, a nie od rozmiaru katalogu,
  ale lista porcji w indeksie mapy strony rośnie liniowo (około 1000 kluczy przy 10 mln produktów), a jej wygenerowanie
  po stronie sklepu zależy od rozmiaru katalogu:
  - kategorie: drzewo `GET /api/v1/categories` (ścieżki do stron `/<ścieżka>`) i dostawcy płatności;
  - strony produktów i frazy wyszukiwania: pula stron („Pula i powtarzalność”);
  - produkty koszyka i checkoutu: z porcji mapy strony wybranych losowo (`LOAD_SEED`). Klucze porcji są w indeksie `/sitemap.xml` sklepu (`STORE_URL`, nagłówek
    `STORE_HOST`), a produkty porcji w pliku `/sitemaps/products/<klucz>.xml` (adresy `/p<id>-<slug>`, tylko opublikowane); k6 sam rozpakowuje gzip. Z każdej wybranej porcji losowana jest równa część
    produktów; dla każdego `setup()` czyta `GET /api/v1/products/<publicId>` (publicId z adresu; identyfikator i nazwa) i `product-offers`
    (warianty możliwe do kupienia, używane przez koszyk i checkout);
  - filtry listingów: fasety (`lib/facets.js`) wyszukiwania pierwszych fraz i listingu każdej kategorii, z pliku puli albo,
    bez `POOL_FILE`, czytane przez `setup()` (100 pierwszych fraz i każda kategoria: liczba stron z
    `GET /api/v1/products?…&perPage=1`, fasety z `GET /api/v1/product-facets?…`).
- Opcje wyboru danych (zmienne środowiska k6; `make load-smoke` przekazuje te, które są ustawione):

  | Opcja | Domyślnie | Znaczenie |
  |---|---|---|
  | `DISCOVER_CHUNKS` | brak (losowanie) | klucze porcji oddzielone przecinkami; zastępują losowanie porcji produktów koszyka i checkoutu; nie dotyczą puli stron |
  | `DISCOVER_CHUNK_COUNT` | 3 | ile porcji wylosować, gdy nie podano `DISCOVER_CHUNKS` (nie więcej, niż ma indeks mapy) |
  | `DISCOVER_PRODUCTS` | 60 | ile produktów w sumie (równo z każdej porcji); to liczba żądań szczegółów w `setup()` |
  | `DISCOVER_PAGE_PRODUCTS` | 5000 | pula stron czytana przez `setup()`, gdy nie podano `POOL_FILE` (z najwyżej 50 porcji); 0: tylko produkty z `DISCOVER_PRODUCTS`. Każdy użytkownik wirtualny trzyma jej kopię (około 50 B na adres) |

  Klucz, którego API nie wydało (podpowiedź o kluczu tylko przy 404; 5xx i timeout to błąd sklepu), albo wartość `DISCOVER_CHUNK_COUNT` lub `DISCOVER_PRODUCTS`, która nie jest dodatnią liczbą całkowitą (0 i ułamek też), albo inna opcja, która nie jest liczbą nieujemną, kończy `setup()` czytelnym błędem
  (kod 107), a porcje bez opublikowanych produktów, tak jak pusty katalog, błędem „no products”. `setup()` loguje liczbę
  produktów, porcji, wariantów do kupienia, fraz i kategorii z fasetami, wielkość i źródło puli oraz `LOAD_SEED`. Cel
  `make -C infra/k8s load` przekazuje k6 te opcje, które ustawił wywołujący; z `LOAD_DATA` innym niż `seed` (dane z generatora) sam wybiera porcje
  (`DISCOVER_CHUNKS` wywołującego albo `DISCOVER_CHUNK_COUNT` wylosowanych z `LOAD_SEED` z indeksu mapy strony klastra), podnosi stany tylko wariantów
  produktów z tych porcji i przekazuje k6 ich klucze w `DISCOVER_CHUNKS`, więc checkout kupuje warianty z podniesionym
  stanem.

### Model ruchu

Udziały typów stron (`MIX`, W10 w `shop.js`) są te same w obu modelach. `TRAFFIC` (`lib/mix.js`) wybiera, o co pytają
odwiedzający na stronach sklepu:

| | `realistic` (domyślny) | `uniform` |
|---|---|---|
| produkt | ranga z rozkładu Zipfa z wykładnikiem `ZIPF_S` po całym katalogu; ranga to miejsce w puli (pula jest w losowej kolejności), ranga spoza puli zawija się na nią | każdy produkt puli równie często |
| kategoria | poziom drzewa 20/30/50% (główne, pośrednie, liście), w poziomie Zipf po kolejności wylosowanej w `setup()` | poziom 20/30/50%, w poziomie każda równie często |
| strona listingu (kategoria i wyszukiwarka) | 1.: 80%, 2.: 10%, 3.–5.: 7%, 6.–20.: 3%, nigdy za ostatnią stroną listingu bez filtrów (wtedy 1.; z filtrami wynik bywa krótszy, więc dalsza strona może być pusta); fraza bez odczytanych faset, literówka i fraza bez wyników: 1. | kategoria: 1.: 70%, 2.–5.: 20%, od 20. do ostatniej strony listingu (najwyżej koniec okna 10 000 wyników): 10%; wyszukiwarka: strona jako jeden z filtrów |
| fraza | 92% z Zipfa po frazach (najpierw te, które występują w największej liczbie nazw), 5% z literówką, 3% bez wyników | 60% jedna z 50 pierwszych fraz, 25% reszta, 10% literówka, 5% bez wyników |
| listing z filtrami (kategoria i wyszukiwarka) | 15% wizyt ludzi; wyszukiwanie z filtrami to fraza z odczytanymi fasetami (Zipf po nich); jeden filtr (75%), dwa (20%) albo trzy (5%) z tych, które oferują fasety listingu: cena (40), opcja (40; wartość z Zipfa po wartościach osi, od najliczniejszej; najwyżej dwie osie naraz), dostępne (10), kategoria znalezionych produktów (10, tylko wyszukiwarka) | 50% listingów: fraza z fasetami albo kategoria, jeden do trzech filtrów oferowanych przez fasety (opcja, cena, dostępne, kategoria, sortowanie, w wyszukiwarce strona) równie często |
| przedział ceny | oba końce (50%), tylko „do” (35%) albo tylko „od” (15%); koniec losowany równomiernie na skali logarytmu między najniższą a najwyższą ceną listingu, zaokrąglony do dwóch cyfr znaczących (np. 1234 → 1200 zł) | oba końce równomiernie między najniższą a najwyższą ceną listingu |
| sortowanie | 5% wizyt listingów ludzi (z filtrami i bez): cena rosnąco 40, cena malejąco 25, najnowsze 25, nazwa 10 (nazwa tylko w wyszukiwarce, bo w kategorii jest domyślna; trafność jest domyślna wyszukiwarki) | jeden z filtrów: każde sortowanie listingu równie często |
| roboty | `BOT_SHARE` wizyt produktów i kategorii: każdy produkt puli, każda kategoria i każda jej strona do ostatniej równie często, bez filtrów | brak |

Filtry pochodzą z faset tego listingu, odczytanych przed przebiegiem (`lib/facets.js`): wartości, które sklep na tej
stronie pokazuje (do 10 najliczniejszych wartości osi i 10 kategorii), zakres cen i liczba stron. Każdy filtr osobno daje
więc wynik, a kilka naraz zawęża go razem i czasem do zera, jak u ludzi; na danych seed sondą 400 zapytań wyszło
7% pustych wyszukiwań w modelu `realistic` (bez wyników, literówki i kombinacje filtrów) i 20% w `uniform`.

Listingi API (`api_listing`, W9) mają w obu modelach mieszankę równomierną: to zimne listingi z definicji wymagania.

Parametry nie są dobrane pod trafienia w cache. Opublikowanych pomiarów ruchu dużych sklepów jest mało, więc wartości są
założeniami z zakresów niżej, a trafienia w cache są wynikiem pomiaru, nie celem:

| Parametr | Wartość | Podstawa | Pewność |
|---|---|---|---|
| `ZIPF_S` (produkty, kategorie, frazy, opcje) | 0,9 | popularność w sieci zbliżona do Zipfa z wykładnikiem 0,64–0,83 (Breslau i in., 1999), popularność serwisów ok. 1,2 ([CMU](https://www.andrew.cmu.edu/user/alm3/papers/web%20trends.pdf)); dla odsłon produktów brak opublikowanej wartości; czysty Zipf często tylko przybliża ogon ([WWW 2007](https://www.www2007.cpsc.ucalgary.ca/papers/paper056.pdf)) | niska: przebiegi porównawcze z 0,8 i 1,2 |
| głowa zapytań | Zipf po frazach z długim ogonem | 10% najczęstszych zapytań to ok. 87% ruchu wyszukiwarki, ponad połowa unikalnych zapytań to mniej niż 5% ruchu (patenty eBay [US 8954422](https://image-ppubs.uspto.gov/dirsearch-public/print/downloadPdf/8954422), [US 9323811](https://image-ppubs.uspto.gov/dirsearch-public/print/downloadPdf/9323811)) | średnia dla kształtu |
| bez wyników, literówki | 3%, 5% | średnio 6,3% wyszukiwań bez wyników (4,2–9,1% zależnie od branży) w ok. 4000 sklepów ([Luigi's Box](https://www.luigisbox.com/blog/searches-without-results-data/)), cel poniżej 2% ([awesome-search](https://frutik.github.io/awesome-search/Concepts/Zero-Results)); dla literówek brak źródła | średnia dla zakresu |
| strona listingu | 80/10/7/3% | 97% kliknięć w pierwszej dziesiątce wyników Google ([Ahrefs](https://ahrefs.com/blog/almost-all-clicks-happen-in-the-top-10-results/)), 92% na pierwszej stronie w serwisach rządowych ([digital.gov](https://digital.gov/2014/11/12/follow-the-clicks-a-look-at-click-through-rates-on-government-websites)); w sklepie przyjęty dłuższy ogon | niska |
| filtry, sortowanie | 15% wizyt listingów z filtrami, sortowanie 5% | strony filtrów to średnio 6,6% odsłon 21 sklepów ([Smashing Magazine](https://www.smashingmagazine.com/2015/04/the-current-state-of-e-commerce-filtering)), a listingi to 45% odsłon `MIX`, więc ok. 15% listingów; 57% kupujących często używa filtrów ([Forrester](https://www.forrester.com/report/product-search-filters-trump-recommendations-for-us-online-shoppers/RES181463), ankieta); udziału sortowań nie publikuje nikt, Baymard wymienia cenę, ocenę, bestsellery i nowości jako podstawowe ([Baymard](https://baymard.com/research-articles/essential-sort-types)) | niska |
| liczba i rodzaj filtrów | 1/2/3: 75/20/5%; cena i opcje po 40, dostępne i kategoria po 10 | cena to najczęściej używany filtr w testach użyteczności (80% uczestników, [Baymard](https://baymard.com/research-articles/5-essential-filters)); rozkładu liczby filtrów nie opublikowano | niska |
| przedział ceny | okrągłe kwoty, częściej tylko górna granica | 43% filtrów ceny w ok. 62 tys. sesji z zakupem nie obejmowało ceny kupionego produktu ([Walmart](https://arxiv.org/pdf/2002.08577)); kształtu przedziałów nie opublikowano | niska |
| `BOT_SHARE` | 0,3 | boty to ok. 51% ruchu w sieci, złe boty 37% ([Imperva 2025](https://www.imperva.com/blog/2025-imperva-bad-bot-report-how-ai-is-supercharging-the-bot-threat/)); część z nich zatrzymuje ochrona przed nadużyciami, więc przyjęty dolny koniec zakresu 30–50% | niska: przebieg porównawczy z 0 i 0,5 |

Wyniki sprzed wprowadzenia modeli i ziarna (pula 5000 z `setup()`, `Math.random`) i sprzed filtrów z faset listingu
(filtry z faset trzech kategorii, kategorie bez filtrów, bez przepływu `category_filtered`) nie są porównywalne z żadnym
z nich: punkt odniesienia mierzy się na nowo.

Przebiegi porównawcze zmieniają jeden parametr (`ZIPF_S`, `BOT_SHARE`) albo cały model (`TRAFFIC=uniform`: równomierne
obciążenie bez głowy dla cache, górna granica pracy na żądanie). Wynik porównuje się tylko z przebiegiem tego samego
modelu, parametrów, ziarna i puli.

### Pula i powtarzalność

- Każde losowanie skryptów (`lib/random.js`) idzie z generatora z ziarnem i miejscem losowania: krokiem `setup()` albo
  nazwą scenariusza i numerem iteracji w teście (`exec.scenario.iterationInTest`). Ziarna są dwa. `LOAD_SEED` (1) to ziarno
  stanu sklepu: pula, jej kolejność (ranking popularności rozkładu Zipfa) i każde losowanie `setup()`. `RUN_SEED` (0) wchodzi
  wyłącznie do losowań iteracji (`iterationRandom()`, losowanie przejść RSC); przy 0 przebieg jest taki, jakby go nie było.
  Te same oba ziarna na tym samym katalogu dają tę samą pulę i te same żądania w iteracji o tym samym numerze, bez względu
  na użytkownika wirtualnego i przeplot iteracji. Inny `RUN_SEED` to inna próbka tych samych rozkładów na tym samym rankingu
  popularności (rozgrzanie cache innym `RUN_SEED` nie zmienia, które strony są popularne); inny `LOAD_SEED` zmienia też ranking,
  więc cache rozgrzany innym ziarnem stanu jest dla przebiegu zimny. Powtarzalne nie są: kolejność żądań
  w czasie, stany (warianty do kupienia po wcześniejszych zakupach) i adresy klienta.
- Pula stron to adresy `/p<id>-<slug>` z mapy strony w losowej kolejności (miejsce w puli to ranga popularności) i frazy ze
  słów slugów z tych adresów, uporządkowane od występujących w największej liczbie nazw. `pool.js` czyta ją raz do pliku (`POOL_OUT`,
  `/out/pool.json`): `POOL_PRODUCTS` (1 000 000) adresów produktów, równo z najwyżej `POOL_CHUNKS` (200) porcji mapy strony
  wylosowanych z `LOAD_SEED`, najwyżej `POOL_PHRASES` (100 000) fraz i fasety listingów: wyszukiwania 2000 pierwszych fraz
  (przy Zipfie 0,9 po 100 000 frazach ok. połowa wyszukiwań) i każdej kategorii. Skrypty, które przeglądają sklep, wczytują plik
  z `POOL_FILE` do `SharedArray`: jedna kopia w procesie k6, nie w każdym użytkowniku wirtualnym. Plik zapisany z innym
  `LOAD_SEED` niż przebieg kończy start błędem. Bez `POOL_FILE` pulę czyta `setup()` (`DISCOVER_PAGE_PRODUCTS`, kopia
  w każdym użytkowniku wirtualnym), co wystarcza na małym katalogu i w `make load-smoke`.
- Rozgrzewanie i pomiar korzystają z tej samej puli i tego samego rozkładu: `make -C infra/k8s load` uruchamia `pool.js`
  przed `warmup.js` i podaje plik `warmup.js`, `saturate.js` i `steady.js`; `make -C infra/k8s measure` robi to na początku
  Joba k6 i Joba etapu `shop`. Scenariusze rozgrzewki i pomiaru mają inne nazwy, więc losują inne iteracje z tego samego
  rozkładu: rozgrzewka ogrzewa głowę popularności, a nie dokładnie te adresy, o które zapyta pomiar.
- Model `realistic` w skrypcie pomiaru (`warmup.js`, `saturate.js`, `steady.js`, `shop.js` ze scenariuszem `browse`)
  wymaga puli całego katalogu albo co najmniej miliona produktów; mniejsza kończy `setup()` błędem. Milion to kompromis
  generatora: przy Zipfie z wykładnikiem 0,9 na katalogu 10 mln produkty spoza pierwszego miliona dostają ok. 25% wizyt
  ludzi; zawinięte na pulę rozkładają się po milionie adresów, więc przy wymaganym ruchu (W10) każdy adres dostaje z nich
  średnio jedną wizytę na ok. 35 godzin i nie tworzą sztucznej głowy dla cache. Pula 5000 zawijałaby ten ogon na kilka
  tysięcy stron, każdą odwiedzaną co kilka minut, i podnosiła trafienia w cache. Cały katalog 10 mln to ok. 1,2 GB map
  strony do pobrania i parsowania w k6 i kilkaset MB puli w pamięci procesu, bez wpływu na rozkład odsłon w wynikach.
- Koszt generatora: `pool.js` czyta najwyżej 200 porcji (ok. 240 MB XML przy 10 000 produktów w porcji) raz przed
  przebiegiem; plik puli z milionem adresów produktów ma kilkadziesiąt MB, a `SharedArray` trzyma go raz w procesie k6. Losowanie
  rangi Zipfa (rejection-inversion) ma stały koszt i pamięć niezależnie od wielkości katalogu.
- Fasety to 2000 wyszukiwań i po jednym listingu każdej kategorii, każdy jako dwa żądania: lista z `perPage=1` (liczba
  stron) i fasety (`GET /api/v1/product-facets`), po 8 naraz, raz przed rozgrzewką, więc wybór filtrów w trakcie pomiaru
  nie wysyła do sklepu żadnego zapytania. Adres listy z `perPage=1` nie jest adresem, o który pyta sklep. Adres faset jest
  tym samym, o który pyta sklep dla listingu bez filtrów (fasety nie mają strony ani sortu), więc odczyt puli ogrzewa
  te wpisy w Varnishu przed API (TTL 60 s) i cache agregacji Elasticsearcha, tak jak rozgrzewka, która idzie zaraz po
  nim. Plik puli bez faset kończy start błędem: czyta się go na nowo.

- Każda iteracja ma nowy adres w `CF-Connecting-IP` z puli `3fff::/20` (zakres dokumentacyjny RFC 9637; API i sklep liczą adres IPv6 po prefiksie /56, więc adresy różnią się powyżej niego; osobne pule dla odczytu i checkoutu, bez powtórzeń w 16 milionach iteracji scenariusza), własny
  słoik ciasteczek (nowa przeglądarka) i tagi `flow`, `kind`, w przebiegu rosnącym `step`.
- Kolumna `cache hit` raportu to udział odpowiedzi 200 z cache wśród tych, które mają nagłówek `X-Cache` Varnisha (HTML
  sklepu w klastrze i odczyty API; `HIT` i `STALE` to trafienie); `-`, gdy żadna go nie miała (np. `api_listing` omija
  Varnisha, a w compose k6 woła sklep bez cache).
- Wyniki: 409 (`conflicts_409`) i 429 (`rate_limited_429`) są liczone osobno i nie wchodzą do `http_req_failed`; błędem
  (`server_errors`) jest status 5xx albo błąd sieci; inne 4xx liczy `other_4xx`.

## Scenariusz zapisów

Specyfikacja: `docs/features/search/spec.md`, „Weryfikacja wydajności (PERF-2 etap B)”; kryterium 3 PERF-2
w `docs/features/performance-program/spec.md`. Zmiany cen (`PUT /api/v1/admin/variants/{variantId}/price`) i przyjęcia stanu
(`POST /api/v1/admin/variants/{variantId}/stock/receipts`, do magazynu głównego) przez API panelu, czyli pełną ścieżką: transakcja, historia,
zdarzenie, reindeksacja. Jeden użytkownik wirtualny k6 wysyła żądania asynchronicznie, więc stan każdego wariantu (wersja
ceny, możliwe ceny i dostępność) jest w jednym miejscu; model otwarty wysyła zapis co `1/WRITE_RATE` s bez względu na
odpowiedzi.

### Token

Uwierzytelnienie to sesja panelu konta testowego `test-admin` (rola `admin`, wyjątek od TOTP; `docs/features/admin-totp/spec.md`,
T13–T14), bez kont prywatnych i bez wyłączania TOTP. Sesję daje jedno logowanie narzędzi, `e2e/support/kc_login.py staff --json`
(publiczny klient `admin` realmu `backoffice`, kod z PKCE): plik JSON z tokenem dostępu, tokenem odświeżania, adresem
wymiany i ciasteczkami sesji SSO Keycloaka. k6 czyta go ze ścieżki `PANEL_TOKEN` (`lib/admin.js`, `PanelSession`): `setup` i każdy
wirtualny użytkownik biorą ciasteczkami SSO własny kod (`prompt=none`, jak nowa karta panelu) i odnawiają własnym tokenem
odświeżania, bo Keycloak rotuje tokeny odświeżania i kończy sesję po drugim użyciu jednego
(`docs/features/identity-hardening/spec.md`, D3). Plik jest poświadczeniem tak samo jak token odświeżania.
Plik sesji leży w katalogu tymczasowym przebiegu albo poza repo i nie trafia do wyniku ani logu. Sesja wygasa po 15 min bez użycia
i najpóźniej po 8 h; wyłączenie kont testowych (`make -C infra/k8s test-accounts ON=0`) albo wylogowanie kończy ją, a z nią
przebieg (błąd przy następnym odnowieniu; wydany token dostępu działa do swojego wygaśnięcia). Zmiany zapisują się w historii
pod `test-admin`.

- Lokalnie: `writes.sh` i `panel.sh` logują `test-admin` same (hasło z realmu stosu, `Konto-Testowe-1`); stos musi być zasiany
  (`make seed`).
- Klaster: `make -C infra/k8s measure` loguje konto w initContainerze Joba (hasło `PANEL_TEST_PASSWORD` z Secretu
  `shop-secrets`), a przebieg z hosta wobec klastra dostaje plik sesji od `make -C infra/k8s staff-token TOKEN_FILE=<plik poza
  repo>` (hasło z Secretu, nigdy na wyjściu). Oba wymagają kont włączonych na czas okna pomiarowego
  (`make -C infra/k8s test-accounts ON=1`, na końcu `ON=0`).

### Uruchomienie

Przebieg na stosie compose (`infra/docker-compose.yml`, `make up`) sprawdza działanie scenariusza, ale jego tempo, czasy
i świeżość nie są wynikiem W14 ani W16: API działa tam w trybie `dev`. Pomiar wymagań z zapisami biegnie według zasad programu
(`docs/features/performance-program/spec.md`): lokalnie na danych `server` albo `medium`, a na worf.pl tylko za
osobną zgodą właściciela; wyniki trafiają do `docs/reports/`.

```sh
# lokalnie: stos compose tego checkoutu (make up, make seed), k6 w jego sieci, http://api (bez Varnisha), http://keycloak:8080 i mapa strony ze sklepu http://store:3000
WRITE_RATE=5 WRITE_SECONDS=30 WRITE_SAMPLE=20 WRITES_OUT=<istniejący katalog> sh load/writes.sh 2>&1 | tee <plik logu>

# wobec serwera, wyłącznie za zgodą właściciela na ten przebieg (okno pomiarowe, konta testowe włączone) i najpierw lokalnie
make -C infra/k8s staff-token TOKEN_FILE=<plik poza repo>
PANEL_TOKEN=<ten plik> API_URL=https://api.<domena> KEYCLOAK_URL=https://auth.<domena> SITEMAP_URL=https://<domena> WRITE_RATE=50 \
  WRITES_OUT=<katalog> sh load/writes.sh
```

`SITEMAP_URL` (wymagane z `API_URL`) to sklep, z którego `/sitemap.xml` i pliki `/sitemaps/` dają produkty próby. `API_URL` musi prowadzić do samego API (host `api` ingressu omija Varnisha); zapytanie wariantu z nagłówkiem `X-Cache`, `Age`
większym od 0 albo trafieniem `Cf-Cache-Status` przerywa przebieg. Na worf.pl do origin dochodzi tylko Cloudflare, więc
przebieg idzie przez jego publiczne adresy. Wiersze niezgodności są tylko w wyjściu k6 (stąd `tee`), liczby w `writes.json`.

| Zmienna | Domyślnie | Znaczenie |
|---|---|---|
| `WRITE_RATE` | wymagana | zapisy na sekundę modelu otwartego (zmiany cen i przyjęcia części `bulk`) |
| `WRITE_SECONDS` | 60 | czas wysyłania zapisów |
| `WRITE_SAMPLE` | 40 | liczba wariantów próby |
| `WRITE_UNSTOCKED_SHARE` | 0.1 | udział wariantów bez dostępnego stanu na początku (0–1) |
| `WRITE_PRICE_PROBES` | 3 | warianty próbki świeżości ceny (z części możliwej do kupienia) |
| `WRITE_PRICE_SHARE` | 0.5 | udział zmian cen wśród zapisów modelu otwartego |
| `WRITE_MAX_IN_FLIGHT` | 100 | zapisy modelu otwartego czekające naraz na odpowiedź; zapis ponad limit jest pomijany i liczony (`dropped`) |
| `WRITE_TIMEOUT_SECONDS` | 60 | zapis bez odpowiedzi przez ten czas jest „bez odpowiedzi” |
| `WRITE_SEND_TOLERANCE_MS` | 1000 | próg błędu generatora: zapis modelu otwartego wysłany później niż tyle po zaplanowanej chwili jest spóźniony |
| `WRITE_STALL_TOLERANCE_MS` | 100 | przestój pętli modelu otwartego, który nie narusza tempa (pasmo okien i zapisy nadrabiane, „Tempo”) |
| `WRITE_DISCOVER_PRODUCTS` | 3 × `WRITE_SAMPLE`, co najmniej 60 | ile produktów czytać z każdego źródła przy wyborze próby |
| `FRESHNESS_POLL_MS` | 250 | odstęp zapytań wariantu próbki świeżości (rozdzielczość pomiaru) |
| `FRESHNESS_TIMEOUT_SECONDS` | 120 | zmiana niewidoczna tak długo kończy swoją próbkę (`timeouts`) |
| `CHECK_TIMEOUT_SECONDS` | 120 | limit czasu kontroli zgodności |
| `CHECK_POLL_SECONDS` | 2 | odstęp rund kontroli |
| `WRITES_OUT` | brak | katalog wyniku `writes.json` |
| `API_HOST`, `SITEMAP_HOST`, `KEYCLOAK_HOST`, `WRITES_NETWORK` | brak, `bridge` | nagłówek `Host` (adres inny niż domena usługi) i sieć Dockera przy `API_URL` |

Wynikiem pomiaru jest tylko przebieg z kodem 0: zapisy wysłane w zadanym tempie (okna 1 s, niżej „Tempo”), każdy z odpowiedzią, każda zmiana próbek
świeżości zobaczona w limicie czasu i kontrola zgodności ukończona bez niezgodności. Werdykt z przyczynami jest w wierszu
`verdict:` wyjścia i w `verdict` pliku `writes.json` (`passed`, `reasons`). Przebieg, który nie jest pomiarem, kończy się kodem
99, nawet gdy kontrola zgodności przeszła:

- zapis pominięty w tempie (`changes.dropped`: limit `WRITE_MAX_IN_FLIGHT` albo brak wolnego wariantu `bulk`, gdy zmiany cen
  czekają na odpowiedź; wtedy zwiększ `WRITE_SAMPLE` albo limit);
- tempo nieutrzymane (niżej, „Tempo”): okno 1 s z liczbą wysłanych zapisów poza pasmem zadanego tempa albo choć jeden zapis
  nadrabiany;
- zapis wysłany później niż próg błędu generatora (`changes.late`, `WRITE_SEND_TOLERANCE_MS`, domyślnie 1000 ms bez względu
  na tempo). Próg wykrywa generator, który przestał działać (zaległość narasta wtedy bez ograniczenia i szybko go przekracza;
  drgania pętli zdarzeń i planisty są o rzędy mniejsze od sekundy). Nie jest dowodem utrzymania tempa: tym są okna 1 s
  i rozkład opóźnień;
- zapis bez odpowiedzi w `WRITE_TIMEOUT_SECONDS` albo z 5xx (`changes.unanswered`); kontrola zgodności i tak sprawdza takie
  warianty względem każdego możliwego stanu;
- zmiana próbki świeżości niewidoczna w `FRESHNESS_TIMEOUT_SECONDS` (`freshness.timeouts`): nie ma jej w percentylach, więc
  `freshness.percentiles_valid` jest `false`, a p95 i p99 nie są wynikiem W16;
- kontrola zgodności nieukończona (`finished: false`), także ucięta przez `maxDuration` scenariusza; taki przebieg nie ma też
  dowodu tempa (liczby okien powstają na końcu zapisów), więc werdykt podaje jedną przyczynę zamiast reguł tempa.

Kody wyjścia: 0 – pomiar w zadanym tempie z kontrolą zgodności bez niezgodności; 99 – przebieg nie jest takim pomiarem
(przyczyny wyżej), niezgodność indeksu, odrzucony zapis (4xx) albo błąd przebiegu (zapytanie poza oknem, odpowiedź z cache,
token, którego nie da się odnowić); 107 – przebieg nie ruszył (brak albo odrzucony
token, token pracownika bez roli `admin`, API albo Keycloak nie odpowiada, pusta albo za mała próba, zła wartość ustawienia);
105 – przerwany; 2 – środowisko (brak Dockera, `PANEL_TOKEN` z `API_URL`, logowania `test-admin`, stosu albo katalogu `WRITES_OUT`). Każdy przypadek
podaje przyczynę.

### Próba

Próba jest wybierana na początku przebiegu i zapisana w wyniku. Warianty z ceną w opublikowanych produktach, bez promocji
(cena w ofercie równa cenie katalogowej), bez dwukropka w nazwie osi (takiej osi nie da się podać w `option`): możliwe do kupienia
z losowych porcji mapy strony (jeden wariant na produkt), bez dostępnego stanu z tych samych produktów i z listy stanów panelu
(`level=out_of_stock`). Wariant wchodzi do próby, gdy panel zna wersję jego ceny, indeks pokazuje go jak oferta (zapytanie
wariantu przy cenie początkowej znajduje produkt wtedy i tylko wtedy, gdy wariant jest możliwy do kupienia) i zapytanie
przy każdej cenie, którą może dostać, ma `total` poniżej okna 10 000. Pominięte warianty są policzone według przyczyny
(`left_out`). Kandydat pominięty, bo indeks różnił się na początku od oferty, daje ostrzeżenie `WARNING` w setupie
i w podsumowaniu: indeks może mieć zaległość albo niezgodność z bazą (W13), np. po przerwanym przebiegu; sprawdź wtedy kolejkę
i `failed`. Części próby:

- `unstocked` (udział `WRITE_UNSTOCKED_SHARE`): każdy dostaje jedno przyjęcie (1 szt.), rozłożone równo w czasie przebiegu;
  to próbka świeżości dostępności. Brak takich wariantów przy udziale większym od 0 albo mniej niż potrzeba kończy przebieg
  błędem;
- `price_probe` (`WRITE_PRICE_PROBES`): próbka świeżości ceny; kolejna zmiana wariantu rusza dopiero, gdy zapytanie wariantu
  zobaczy poprzednią (ceny ±1 gr się powtarzają, więc wcześniejsza widoczna cena dałaby fałszywie krótki czas);
- `bulk`: reszta możliwych do kupienia; model otwarty zmienia ich ceny (jedna zmiana wariantu naraz) i przyjmuje stan
  u nich i u `price_probe`.

Zmiana ceny wybiera inną z cen początkowa ±1 gr (nigdy poniżej 1 gr), tylko u wariantów możliwych do kupienia na początku.
Scenariusz nigdy nie odbiera dostępności ani nie dotyka rezerwacji.

### Tempo

Model otwarty planuje zapis i na chwilę `start + i / WRITE_RATE` bez względu na odpowiedzi. Dowodem tempa w wyniku
(`changes.rate`) są:

- liczba zapisów faktycznie wysłanych w każdym pełnym oknie 1 s od startu (`windows`: liczba okien, min, p5, p50, p95, max,
  okna poniżej i powyżej pasma `band`) i średnie tempo wysyłania całego przebiegu (`mean_sent_per_second`);
- opóźnienie wysłania każdego zapisu względem zaplanowanej chwili (`changes.send_lag`: p50, p95, p99, p99,9, max)
  z histogramem w kubełkach ≤1, ≤5, ≤20, ≤100, ≤1000 i >1000 ms (`changes.send_lag_histogram`);
- zapisy nadrabiane (`catch_up`): wysłane później niż próg przestoju `WRITE_STALL_TOLERANCE_MS` (domyślnie 100 ms, w wyniku
  `changes.stall_tolerance_ms`) i więcej niż jeden odstęp tempa po swojej chwili. Spóźniona pętla modelu otwartego nie pomija
  zaległych zapisów, tylko wysyła je jeden po drugim bez czekania, czyli serią; wynik podaje ich liczbę i największą serię
  w jednym oknie 1 s.

Reguła: tempo jest utrzymane, gdy nie ma ani jednego zapisu nadrabianego i każde pełne okno 1 s ma od `floor(WRITE_RATE) − k`
do `ceil(WRITE_RATE) + k` wysłanych zapisów, gdzie `k = max(1, ceil(WRITE_RATE × próg przestoju / 1 s))` (przy 100 ms:
`max(1, ceil(WRITE_RATE × 0,1))`; pasmo jest w wyniku jako `band`). Zaplanowane chwile dają w pełnym oknie `floor` albo `ceil`
tempa zapisów, a przestój pętli do progu może przenieść przez granicę okna najwyżej `k` zapisów. Próg przestoju jest stały,
niezależny od tempa: 100 ms jest pomijalne wobec mierzonych wielkości (czasy listingu w setkach milisekund, świeżość
w sekundach) i nie zmienia liczby zapisów w oknach, a większy przestój to seria nadrabiania. Odchylenie ponad to oznacza dziurę
(zapisy pominięte albo wstrzymane) albo serię (wstrzymane zapisy wysłane naraz), czyli przyjścia niezgodne z modelem otwartym
(`docs/features/performance-program/spec.md`, „Co liczymy”). Przebieg z tempem nieutrzymanym kończy się kodem 99 z przyczyną
w `verdict`. Próg błędu generatora 1000 ms (`WRITE_SEND_TOLERANCE_MS`) zostaje osobno.

Token dostępu jest odnawiany w tle w ostatniej minucie ważności, więc zapisy nie czekają na Keycloak, dopóki token jest ważny.
Liczba odnowień jest w `changes.token_renewals` (`background`, `blocking`: żądanie czekało) i w podsumowaniu, a nieudane
odnowienie w tle daje ostrzeżenie z przyczyną przy pierwszej próbie serii.

### Zapytanie wariantu i świeżość

`GET /api/v1/products?category=<główna kategoria produktu>&option=<oś>:<wartość>…&priceMin=<cena>&priceMax=<cena>&perPage=48`,
strona po stronie do ostatniej (`pageCount`). Produkt jest w wynikach wtedy i tylko wtedy, gdy ten wariant jest w indeksie
możliwy do kupienia za tę cenę. Produkt nieznaleziony przy `total` ponad oknem jest błędem przebiegu. Świeżość (W16) to czas
od odpowiedzi zapisu do odpowiedzi pierwszego zapytania wariantu, które widzi nowy stan (`freshness.price`,
`freshness.availability`: liczba, p50, p95, p99, max w ms); rozdzielczość to `FRESHNESS_POLL_MS` plus czas zapytania.

### Kontrola zgodności i `failed`

Po ostatniej odpowiedzi zapisu kontrola liczy oczekiwany stan każdego wariantu próby z potwierdzonych zapisów (cena ostatnia
zapisana albo początkowa, dostępność początkowa albo „tak” po przyjęciu) i powtarza zapytania wariantów, aż każde zgadza się
z oczekiwanym stanem, najdłużej `CHECK_TIMEOUT_SECONDS`. Zapis bez odpowiedzi (brak odpowiedzi w czasie albo 5xx) mógł się
zapisać albo nie: wariant jest sprawdzany względem każdego stanu, który mógł zostawić, i nie dostaje dalszych zapisów;
ich liczba to `consistency.uncertain_variants`; sam taki zapis sprawia jednak, że przebieg nie jest pomiarem (kod 99, wyżej).
Odrzucony zapis (4xx) niczego nie zmienił, ale jest błędem przebiegu.
Każda niezgodność po limicie to wiersz `consistency: mismatch of variant …: expected …, the index shows …` (wariant, stan
oczekiwany i to, przy których cenach ±1 gr indeks pokazuje wariant) i błąd przebiegu; `consistency.seconds_to_consistent` to
czas do zgodności. Kontrola zakłada, że w trakcie przebiegu nikt poza scenariuszem nie zmienia wariantów próby i nie zaczyna się promocja, która je obejmuje (zamówienie
klienta może dać fałszywą niezgodność).

Po przebiegu sprawdź wiadomości w `failed` (W13 wymaga 0): na serwerze ekran „Stan systemu” panelu albo `kubectl -n shop exec deploy/worker-scheduled -- bin/console messenger:failed:show`,
lokalnie `docker compose exec api bin/console messenger:failed:show`. Resztę W13 sprawdza `demo-data:verify` (na serwerze
etap `shop` celu `measure`, lokalnie `docker compose exec api bin/console demo-data:verify --only-orders --scoped`):
zamówienia, płatności (także dwie udane płatności jednego zamówienia), stany i zgodność indeksu wyszukiwarki z bazą na
próbie produktów, w tym produktów zmienionych przez przebieg (cena i możliwość zakupu); różnicę, która nie zniknie w czasie
`--index-wait` (domyślnie 60 s), podaje z produktem i polem (`docs/features/demo-data/spec.md`).

### Trwałe skutki i stan po przerwaniu

Scenariusz niczego nie cofa: każda zmiana zostaje w historii cen i ruchów magazynowych, w zdarzeniach, w wersjach cen, stanów
i dokumentów indeksu; warianty bez stanu, które dostały przyjęcie, są potem możliwe do kupienia, a stan wariantów próby rośnie
o przyjęte sztuki. Kolejny przebieg liczy ceny ±1 gr od cen ze swojego początku. Przerwany przebieg (Ctrl-C, kod 105) zostawia
warianty próby z ceną różną od początkowej o najwyżej 1 gr i wyższym stanem; zapisy w toku w chwili przerwania mogły się
zapisać albo nie i nie są policzone. `writes.json` przerwanego przebiegu ma `finished: false`, listę wariantów próby
(`sample.variants`: wariant, produkt, część, cena i dostępność na początku) i liczbę wykonanych zmian (`changes`), bez
kontroli zgodności.

## W10 w klastrze: strony przez Varnisha

Etap `shop` celu `make -C infra/k8s measure` (decyzja właściciela 2026-12-20) wysyła strony sklepu przez Service `varnish`
z nagłówkiem `Host` publicznego adresu sklepu (`STORE_HOST`), jak ruch z ingressu. Trasy `CHECKOUT_PATHS` (kasa, BFF koszyka,
logowanie, paczki JS) idą do `store-checkout:3000`, a powłoka `/cart` do Varnisha jak strony katalogu, a API do `http://api` (bez Varnisha), tak jak je rozdziela
ingress. Model ruchu to `TRAFFIC=realistic` (domyślny w `shop.js`; zmienia go tylko `MEASURE_SHOP_ENV`). W10 mierzy więc
sklep z cache HTML Varnisha; zimną ścieżkę renderu pilnują W1 i W9. Po przebiegu `shop-varnish.txt` w `MEASURE_OUT` podaje
trafienia i chybienia Varnisha z `varnishstat` (różnica liczników sprzed i po przebiegu).

## Poziomy celów (`SHOP_LEVEL`)

`shop.js` ma dwa poziomy celów przepustowości (`docs/features/performance-program/spec.md`, „Poziomy celów przepustowości”):
`ambitious` (domyślny: browse 150 odsłon/s, `api_listing` 30/s, `checkout` 20/s, `writes` 50/s) i `basic` (browse 50, `api_listing` 15,
`checkout` 5, `writes` 50). Skala 1 oznacza stawki wybranego poziomu; profile, progi, `CAPACITY_SCALE` i pule (`WRITE_VARIANTS`
liczone od stawki) działają jak zawsze względem nich. Nieznana wartość kończy start błędem. Poziom jest w `shop.json` (`level`),
w nagłówku raportu i w werdykcie; `measure` podaje go przez `MEASURE_SHOP_ENV="SHOP_LEVEL=basic"` i zapisuje jako `shop_level`
w `run-parameters.txt`. Oba poziomy mierzy się przy równoczesnym obciążeniu wszystkich scenariuszy (jeden przebieg `capacity`
ze skalą 1).

## Koszt jednostkowy

Program wydajności (`docs/features/performance-program/plan.md`, „Koszt jednostkowy”): ile zasobów stosu kosztuje jedna
odsłona każdej ścieżki. `unit-cost.sh` uruchamia wiersze po kolei w kolejności tabeli niżej (niezależnie od kolejności `UNIT_ROWS`), każdy w stałym tempie `UNIT_RATE` (10/s) przez
`UNIT_SECONDS` (90 s), daleko od nasycenia, i przed oraz po wierszu zapisuje liczniki stosu. Wynik to różnica liczników
podzielona przez liczbę odsłon, po odjęciu tła: wiersz `idle` (ten sam czas bez ruchu) daje tempo każdego licznika na
sekundę, które mnożone przez czas wiersza jest odejmowane. Nic nie jest resetowane.

| Wiersz | Ruch |
|---|---|
| `idle` | brak, tło (zawsze pierwszy) |
| `panel` | mieszanka panelu (`panel.js`, plik z `panel_mix.py`); w klastrze tylko z `MEASURE_UNIT_PANEL_MIX`; zaraz po `idle`, bo sesję panelu w klastrze loguje start poda, a Keycloak kończy ją po 15 min bez użycia |
| `listing-*`, `search-*`, `filter-*`, `deep-*`, `product-*` | strony sklepu przez Varnisha z listy `baseline.py urls` (rodzaje: leaf i department; phrase; leaf_filter i phrase_filter; home_deep, department_deep i phrase_deep; product); `-miss` każdy adres raz z nowej listy (`--fit`), `-hit` `UNIT_HIT_ADDRESSES` (10) adresów na zmianę po jednym przejściu rozgrzewającym (`--reuse`) |
| `cart` | koszyk gościa: dodanie sztuki, odczyt koszyka i jego strony (`unit.js`) |
| `checkout` | zamówienie gościa na 1 sztukę z rozpoczęciem płatności (`unit.js`); zapisuje do sklepu jak scenariusz `shop` |

Liczniki (wyłącznie natywne mechanizmy stosu):

| Kolumna | Źródło |
|---|---|
| SQL zapytań, SQL ms | `pg_stat_statements` bazy `shop` (suma `calls` i `total_exec_time`); `*` przy wartości, gdy w trakcie wiersza wypadły z niego wpisy (`dealloc`), więc liczba jest zaniżona |
| ES zapytań, ES ms i tabela grup | `_stats/search?groups=*` indeksów `products*`, grupy z `docs/features/search/spec.md`, „Grupy statystyk” |
| Redis poleceń | `INFO commandstats` (suma `calls`) |
| Żądania API | `caddy_http_request_duration_seconds_count` handlera `vars` serwera `srv0` (jedno na żądanie), suma podów API |
| Varnish hit, miss | `MAIN.cache_hit`, `MAIN.cache_miss` z `varnishstat`, suma podów (strona sklepu i jej wywołania API przechodzą przez Varnisha) |
| CPU ms i tabela usług | compose: `usage_usec` z `cpu.stat` cgroupy każdego kontenera (ten sam licznik, który pokazuje `docker stats`); klaster: `container_cpu_usage_seconds_total` z cAdvisora każdego węzła, suma podów usługi, bez podów klientów (`perf-measure*`) |

Kolumny Odsłony, Błędy i Chybienia pochodzą z próbek `baseline.py` (udział `cache=miss`) albo z wyniku k6 (iteracje,
nieudane sprawdzenia i pominięte iteracje; panel: żądania, 5xx i inne 4xx). Licznik, który w trakcie wiersza spadł (restart
usługi), nie ma wartości zamiast ujemnej. Krótki wiersz ma szum CPU usług w tle (RabbitMQ, workery); wartości CPU małych
usług poniżej kilku ms na odsłonę nie są wynikiem. Domyślne 900 odsłon na wiersz (10/s × 90 s) bierze się z pomiaru etapu 2 (to oszacowanie przy założeniu, że szum nie rośnie
z długością wiersza; potwierdza je dopiero powtórzony wiersz w pierwszym przebiegu): przy 120 odsłonach (2/s × 60 s) szum wynosił ±15–30 ms CPU na odsłonę, czyli 1,8–3,6 s CPU na wiersz niezależnie od liczby
odsłon, więc przy 900 odsłonach to ok. 2–4 ms, wyraźnie poniżej 10 ms, które odróżnia poprawki etapu 4. Wiersze `cart`
i `checkout` zapisują tyle samo (900 koszyków i zamówień na wiersz); utrzymanie 10/s przez kasę nie było jeszcze mierzone: gdy
`checkout` kończy się kodem 99 (pominięte iteracje), obniż `UNIT_RATE` i wydłuż `UNIT_SECONDS` do tej samej liczby odsłon. Etap `unit` celu `measure` losuje adresy własnym ziarnem
(`MEASURE_SEED` + 100000), więc wiersze `-miss` nie trafiają w adresy rozgrzane w tym samym wywołaniu przez etap `w1`.

```sh
make load-unit-cost UNIT_OUT=/tmp/unit             # wszystkie wiersze, ok. 20 min
make load-unit-cost UNIT_OUT=/tmp/unit UNIT_ROWS="listing-miss listing-hit" UNIT_SECONDS=30
```

Wyniki w `UNIT_OUT`: `<wiersz>/{before,after}/` surowe liczniki z `time.txt`, próbki albo wynik k6 wiersza,
`unit-parameters.txt`, tabela `unit.md` i `unit.json`. Ustawienia i kody wyjścia: nagłówek `unit-cost.sh`. W klastrze skrypt
woła `make -C infra/k8s measure MEASURE_STAGES=unit` (Job klientów z etykietą `perf-measure`, nagłówek
`infra/k8s/scripts/measure.sh`); wynik w `MEASURE_OUT/unit`.

## Ograniczenia

- Checkout ma równoległość ograniczoną poniżej połowy wątków FrankenPHP (`load.sh` bierze ćwierć; D18 w
  `docs/features/hardening/spec.md`): webhook płatności trafia do tego samego API, które obsługuje checkout. Wynik checkoutu przy tej równoległości nie jest ani
  benchmarkiem checkoutu, ani przepustowością systemu.
- Ramp kończy się na nasyceniu przez próg `abortOnFail` danego schodka (po połowie jego długości, najwyżej po 10 s), więc
  kod wyjścia k6 po takim przebiegu to 99 i `load.sh` uznaje go za normalny koniec.

## Panel (W7 i P4)

Wymaganie W7 (`docs/features/performance-program/spec.md`): listy, wyszukiwanie i filtry panelu mają p50 100 ms, p95 500 ms
i maksimum 2000 ms przy pracy użytkowników panelu; P4 (`docs/features/admin-queries/spec.md`, „Wpływ na sklep”): praca panelu nie
pogarsza sklepu. Pomiary biegną po HTTP przez API (`/api/v1/admin/...`), czas to czas klienta k6 w sieci stosu, więc bliski czasowi
serwera.

```sh
make load-panel                                  # W7: 3 przebiegi mieszanki po 300 s, 5 żądań/s
make load-panel PANEL_MODE=p4 SHOP_URLS_FILE=<plik>   # P4: 3 przebiegi bez panelu i 3 z panelem, na przemian
```

- **Token:** sesja konta testowego `test-admin` z `kc_login.py` („Token” wyżej), logowanego przed mieszanką i przed każdym
  przebiegiem. Token dostępu żyje 5 minut, więc k6 odnawia go tokenem odświeżania (każdy wirtualny użytkownik osobno); odmowa
  Keycloaka kończy przebieg (kod 108).
- **Mieszanka:** `panel_mix.py` czyta dane przez API (nazwy produktów z losowych porcji mapy strony sklepu, `--store`, liczby trafień fraz
  i kategorii z pierwszej strony list, kursory stron głębokich z `next`) i zapisuje plik `mix.json` w katalogu wyników razem
  z klasami żądań, wagami i sposobem losowania. `PANEL_MIX=<plik>` używa gotowej mieszanki, więc ta sama jest przed zmianą
  i po niej. Klasy fraz i kategorii wynikają z liczby trafień (brak, rzadka do 20, średnia, częsta ponad limit 10 000, 2 znaki,
  sama interpunkcja, polskie znaki; kategoria pusta, mała do 20, średnia, duża, dział).
- **W7:** żądania mieszanki w stałym tempie (`PANEL_RATE`, domyślnie 5/s, tempo zatwierdzone przez właściciela,
  decyzja D4 specyfikacji) przez `PANEL_SECONDS` (300). Raport: p50, p95, p99 i maksimum całości i każdej klasy (mediana trzech przebiegów
  i najniższy–najwyższy), błędy, werdykt względem W7.
- **P4:** w tle sklep (API): `SHOP_LISTING_RATE` zimnych listingów na sekundę (adresy z `python3 load/baseline.py urls <api>
  <sklep> PLIK --listings N`, każdy raz; N co najmniej `SHOP_LISTING_RATE × PANEL_SECONDS`) i `SHOP_CART_RATE` koszyków na sekundę
  (utworzenie, dodanie, odczyt, zmiana ilości: W5). Przebieg „z panelem” dodaje mieszankę, `PANEL_WORST_VUS` (8) wątków
  najcięższych klas bez przerwy. Przy każdym przebiegu zapisywane są liczniki PostgreSQL przed i po (odczyty z dysku i trafienia
  w bufory, bajty tymczasowe, WAL) oraz próbki co 5 s (aktywne sesje, CPU kontenerów). Raport podaje dwa kryteria: różnica median z panelem i bez nie większa niż rozrzut przebiegów bez panelu oraz D7 (specyfikacja `docs/features/admin-queries/spec.md`: największa z 2 × rozrzut, 10% mediany bez panelu, 5 ms dla p50, 10 ms dla p95 i p99);
  werdykt dotyczy niepowodzeń i opuszczonych żądań sklepu, a niepowodzenia samej mieszanki panelu wypisuje osobno.
- **Tryb `shop`:** sam sklep (bez panelu) w tempie P4, `PANEL_RUNS` przebiegów: do dobrania tempa, które stos utrzymuje przed P4,
  i jako linia bazowa sklepu. P4 zaczyna od rozgrzewki sklepu (`PANEL_WARMUP_SECONDS`, domyślnie 60 s, niezliczana), bo pierwszy
  przebieg po innym obciążeniu bywa kilka razy wolniejszy; każdy przebieg loguje się od nowa (sesja pierwszego logowania nie
  przetrwa sześciu przebiegów). Adresy listingów są zużywane bez powtórzeń (`SHOP_URL_OFFSET` przesuwa początek).
- **Wyniki:** `PANEL_OUT` (domyślnie nowy katalog w `$TMPDIR`): `mix.json`, `token.json` (krótkotrwały, nie commitować),
  `w7-runN/` albo `p4-with(out)-runN/` z `panel.json`, `k6.txt`, `pg-before.json`, `pg-after.json`, `samples.txt`, oraz
  `report.txt`. Kod wyjścia: 0 gotowe; 2 złe ustawienia (brak stosu, tokenu, pliku mieszanki, zły tryb); kod k6 (99, 108) przy
  niepowodzeniu przebiegu.
- **Koszyki sklepu w P4** idą przez API (`/api/v1/guest-carts`), które limituje tworzenie koszyków po adresie klienta. Bez
  `CLIENT_IP_HEADER=CF-Connecting-IP` w kontenerze `api` (w klastrze za Cloudflare jest ustawiony, w compose nie) wszystkie
  żądania k6 mają jeden adres i dostają 429. Lokalnie ustaw tę zmienną nadpisaniem compose poza repo. Krok zmiany ilości (z 1 na 2) dostaje 409 dla wariantu
  z jedną dostępną jednostką, której publiczne API nie podaje, więc `setup()` czyta jednostki z listy zapasów administratora (`/api/v1/admin/stock?productId=`) i zmienia ilość tylko dla wariantów
  z co najmniej 2 jednostkami.
- **Ograniczenia:** czasy zależą od trybu API (pomiar na `APP_ENV=prod`, w trybie `dev` dochodzi ok. 0,4 s na żądanie), od pamięci
  Postgresa i od obciążenia maszyny; pomiar na obciążonym hoście jest porównaniem przed i po (wymagania: `docs/features/performance-program/spec.md`, zasada 3). Pomiar na worf.pl wymaga
  zgody właściciela i tylko żądań GET (mieszanka panelu jest tylko do odczytu; sklep w P4 zakłada koszyki, więc to zapisy).
