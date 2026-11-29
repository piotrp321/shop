# Stara cena „od” na listingu po zmianie ceny wariantu

Niczego nie uruchamiałem i nie zmieniałem. Poniżej jest to, co wynika z kodu i specyfikacji (`docs/features/search/spec.md`, `docs/features/product-page/spec.md`, „Unieważnianie” i „Ryzyka”).

## Jak to ma działać

1. **Zapis ceny.** `SetVariantPriceHandler` zapisuje cenę z kontrolą wersji (`PriceModifiedConcurrently`). `VariantPriceChanged` trafia do outboxa w tej samej transakcji. Dwie szybkie zmiany nie mogą więc zgubić się w bazie: druga albo dostaje nową wersję, albo jest odrzucona.
2. **Dostarczenie.** Outbox (Doctrine, polling) przekazuje zdarzenie do RabbitMQ, a stamtąd do transportu `events`. Konsument startuje dopiero po commicie. Na `VariantPriceChanged` działają dwa niezależne handlery:
   - `Pricing/Infrastructure/Storefront/InvalidateStorefrontOnPriceChange` robi twardy `PURGE` tagu `product-<id>` w Varnishu (`xkey.purge`, nie softpurge), a potem rewalidację ISR sklepu.
   - `Pricing/Infrastructure/Search/ReindexProductOnPriceChange` woła `Catalog/Application/Search/ProductIndexing::reindex`. Ta metoda czyta aktualny stan (Catalog i `ProductOfferFacts`, czyli Cart `GetProductOffers`) i zapisuje dokument z wersją `external_gte`. Wersja to mikrosekundy zegara PHP pobrane **przed** odczytem. Starszy zapis kończy się 409, czyli `Stale`, i jest poprawnie potwierdzany.
3. **Skąd listing bierze dane.** To ważne przy szukaniu błędu:
   - **Cena „od” na kafelku** pochodzi z `GET /api/v1/product-offers` (`Cart/UI/Http/ProductOffersController`), a nie z indeksu. Sklep czyta ją przez Varnisha (`apps/store/src/catalog/load-catalog.ts`, `cache: "no-store"`). Odpowiedź ma `s-maxage=3600` i tagi `catalog` oraz `product-<id>` każdego produktu strony.
   - **`from_gross` w ES** służy tylko do sortowania po cenie i do filtra ceny. Listy `GET /api/v1/products` żyją w Varnishu do 60 s (S11).
4. **Dopuszczalne opóźnienia według specyfikacji:**
   - kilka sekund między commitem a purge (outbox, RabbitMQ, konsument). W tym czasie Varnish oddaje poprzednią ofertę.
   - `refresh_interval` indeksu (1 s, w `prod` warunkowo 5 s) oraz do 60 s TTL list dla kolejności i przynależności do filtrów.

**Wniosek:** to, że po jednej zmianie listing przez chwilę (sekundy) pokazuje poprzednią cenę, jest zachowaniem zgodnym ze specyfikacją. Nie jest zgodne, gdy kafelek trzyma starą cenę dłużej niż kilka sekund po obsłużeniu zdarzenia, albo gdy sortowanie i filtr ceny są stare dłużej niż ok. 60 s plus czas reindeksacji.

## Gdzie szukać błędu

Najpierw ustal, **która warstwa** trzyma starą wartość. Proponowane odczyty (nie uruchamiałem ich):

- **Baza:** wiersz ceny wariantu (`gross_amount`, `version`).
- **API z pominięciem Varnisha:** `product-offers` przez `API_INTERNAL_URL`.
- **Przez Varnisha:** ten sam adres, nagłówki `X-Cache` i `Age`.
- **ES:** `_source.from_gross` i `_version` dokumentu produktu.

### A. Varnish oddaje starą ofertę (HIT, `Age` większy niż czas od zmiany)

To najbardziej prawdopodobna przyczyna objawu „zostaje”.

- **Znany, zaakceptowany wyścig** (`product-page/spec.md`, „Ryzyka”). Odczyt oferty rozpoczęty przed commitem zmiany i zapisany w Varnishu już po purge zostaje do `s-maxage`, czyli do 1 h, „bez drugiego purge”.
  - Przy dwóch szybkich zmianach okno jest większe. Fetch wywołany po purge pierwszej zmiany może odczytać bazę przed commitem drugiej i zostać zapisany po purge drugiej.
  - Prawdopodobieństwo rośnie, gdy `product-offers` (do 48 produktów) odpowiada wolno pod obciążeniem, a klienci czekają na waiting liście Varnisha.
- **Purge w ogóle nie zaszedł.** Sprawdź:
  - logi i ponowienia workera `events` oraz transport `failed`. Błąd Varnisha albo sklepu oznacza ponowienia przez ok. 26 minut, a do tego czasu dane są stare.
  - czy `GetVariant` nie zwrócił `null` (wtedy wiadomość jest potwierdzana bez purge).
  - czy źródłem zmiany nie jest `Seed` albo `TaxReconciliation`. Te źródła są potwierdzane bez unieważnienia.
- **Tagi odpowiedzi.** Sprawdź, czy odpowiedź oferty ma `xkey` z `product-<id>` tego produktu (`CacheTagger`, `CacheTags::product`). Sprawdź też, czy purge idzie do tej samej instancji Varnisha, z której czyta sklep (w chartcie: liczba replik).

### B. Kafelek jest dobry, a sortowanie i filtr ceny są stare (indeks)

- **Wersja z zegara** (`ProductIndexing::version`). Przy workerach na różnych hostach albo przy cofnięciu zegara (NTP) starszy odczyt może dostać wyższą wersję i wygrać. Dokument zostaje stary do następnej zmiany albo przebudowy. Specyfikacja zna to ryzyko („Ryzyka”: wersja z zegara). Kierunek naprawy jest już zaakceptowany: D10 w `docs/features/async-indexing/spec.md`, wersja z sekwencji Postgresa `CACHE 1` z gwarancją G.
- **Świeżość odczytu w workerze.** Argument poprawności w `ProductIndexing` zakłada READ COMMITTED i świeży snapshot przy każdym odczycie. Sprawdź:
  - czy `reindex` z tego handlera nie biegnie w transakcji o wyższej izolacji albo w transakcji otwartej przed pobraniem wersji (middleware `query.bus` i `event.bus`).
  - czy `ProductSearchSource`, `GetVariant` i `GetProductOffers` (przez `GetCurrentPrices` i `CurrentEffectivePrices`) nie czytają przez identity map Doctrine długo żyjącego workera. Komentarze mówią „never cached”, ale tę ścieżkę warto potwierdzić. Dotyczy to też resetu usług między wiadomościami (`reset_on_message`).
  - Odczyt starej ceny z nowszą wersją daje dokładnie objaw „po dwóch zmianach zostaje starsza”: zapis drugiego zdarzenia wygrywa wersją, a niesie cenę sprzed zmiany.
- **Wynik `Stale`.** Sprawdź, czy wynik `Stale` nie maskuje innego błędu w `ElasticsearchProductIndexer`: 409 tylko dla pozycji `<alias>`. Sprawdź też pozycję `<alias>-rebuild`, jeśli w tym czasie trwała przebudowa.

### C. Sklep

Listing ma być SSR bez data cache Next.js. Sprawdź, czy trasa `/`, `/c/[...path]` albo `/szukaj` nie stała się przypadkiem statyczna lub ISR, i czy żaden odczyt listy nie ma `next.revalidate` albo tagów.

## Decyzje do podjęcia (nie rozstrzygałem ich)

- **Wyścig z punktu A.** Jeśli diagnoza wskaże ten wyścig, usunięcie go zmienia przyjętą decyzję specyfikacji („bez drugiego purge”). Możliwe kierunki:
  - drugi, opóźniony purge (np. `DelayStamp`),
  - krótszy `s-maxage` oferty,
  - unieważnianie po reindeksacji.

  To zmiana specyfikacji `product-page` i `search`, więc decyduje właściciel.
- **Wersja dokumentu z punktu B.** Jeśli przyczyną jest wersja z zegara, właściwą naprawą jest D10 z planu PERF, a nie łatka w handlerze.
- **Naprawa błędu w kodzie.** Zgodnie z TDD zaczyna się od testu, który odtwarza przeplot i nie przechodzi przed poprawką. W A: odczyt przed commitem, zapis do cache po purge. W B: dwie obsługi z odwróconą kolejnością wersji i odczytu, albo odczyt z cache w workerze.
