# Cache odpowiedzi API w Redisie (TTL 5 min) dla zimnej strony produktu: jak to sprawdzić przed implementacją

Niczego nie uruchamiałem. Plan opiera się na tym, co jest w repo: linia bazowa
`docs/reports/server-profile-baseline-worf-2026-11-26.md` (§5, §8), program `docs/features/performance-program/plan.md`
(„Rodzaje cache”, W3/W4/W16), `docs/features/product-page/spec.md` (Varnish, xkey, ISR),
`apps/store/src/catalog/load-product.ts`, `infra/varnish/default.vcl` oraz konfiguracja Redisa w compose i chartcie.

## 1. Co już wiemy (dane, nie hipotezy)

- **W3 (zimna strona produktu, 80/250/500 ms) nie przechodzi tylko na p50 i tylko w sklepie:** HTML p50 92–95 ms,
  p95 119–129 ms, p99 143–147 ms; **API p50 ok. 30 ms**. p95 i p99 mieszczą się w normie z dużym zapasem.
  Brakuje ok. 12–15 ms na p50.
- **Ok. 60–65 ms z zimnego p50 to sklep, nie API:** Next.js renderuje stronę i wysyła dwa odczyty jeden po drugim
  (`loadProduct`: najpierw `GET /api/v1/products/{slug}`, potem `GET /api/v1/product-offers?productId=…`, bo do
  drugiego potrzebne jest `id` z pierwszego).
- **Ciepła ścieżka już działa (W4 PASS, sklep p50 10–11 ms, API 3 ms):** obie odpowiedzi API cache'uje Varnish
  (`s-maxage=3600`, tagi xkey, purge po zdarzeniach ceny i stanu), a HTML cache'uje ISR.
- **Pod skokiem (W8) strony produktu zwalniają do kilku sekund**, bo CPU i Elasticsearcha zajmują listingi. Przyczyny
  w raporcie nie rozdzielono (hipoteza: kolejka na CPU/wątkach sklepu i API).

## 2. Dlaczego Redis z TTL 5 min najpewniej nie poprawi W3

1. **Według definicji pomiaru nie może.** W programie „zimne” oznacza adres, którego nie widział żaden cache HTTP
   ani aplikacyjny. W3 mierzymy z wyłączonym cache aplikacyjnym. Tabela „Rodzaje cache” mówi o cache aplikacyjnym
   z TTL: „nie jako osłona wolnego zapytania”, a zasada 5: kolejne warstwy cache na nieoptymalnym zapytaniu nie.
   Trafienie w Redisie to w tej metodologii ścieżka ciepła, a ciepłą już załatwia Varnish.
2. **Redis stałby za Varnishem, który cache'uje te same odpowiedzi dłużej (1 h) i umie je unieważniać.** Odczyt
   trafia do API, i do Redisa, tylko wtedy, gdy Varnish nie ma odpowiedzi: pierwsze wejście (wtedy Redis też jest
   pusty) albo zaraz po purge. Po purge Redis podałby **starą** odpowiedź.
3. **Nawet idealny cache skraca tylko część API (ok. 30 ms → ok. 3 ms na odczyt).** Większość czasu jest w sklepie.

## 3. Co by zepsuł (do sprawdzenia, zanim ktoś napisze kod)

- **Świeżość ceny i stanu (W16: p95 do 10 s; P7; testy E2E `price-change`, `stock-receipt`, `product-page-freshness`).**
  Przebieg po zmianie ceny: konsument wysyła purge xkey do Varnisha, potem rewaliduje ISR, sklep pyta Varnisha
  (pudło), Varnish pyta API, API podaje odpowiedź z Redisa (stara cena). Varnish zapisuje ją na 1 h, a ISR zapisuje
  stronę. Stara cena zostaje więc do następnego zdarzenia albo do końca `s-maxage`, a nie tylko na 5 minut. Koszyk
  i zamówienie liczy API z bazy, więc klient zobaczy inną cenę na stronie produktu niż w koszyku. To błąd
  poprawności, nie kompromis wydajnościowy.
- **Redis jest wspólny i ma `maxmemory 512mb` z `noeviction`** (`infra/docker-compose.yml`, `values.yaml`, test
  `infra/k8s/tests/test_workloads.py`). Trzyma sesje oraz liczniki i blokady limiterów. Przy 10 mln produktów cache
  zapełni Redisa. Wtedy Redis odrzuca zapisy, więc sesje i limitery przestają działać. Zmiana polityki usuwania
  kluczy zepsułaby z kolei gwarancję „żaden klucz sesji ani limitera nie znika”.
- **Awaria Redisa:** odczyt katalogu nie może wtedy dawać 500 (lista jakości, PERF-3). Każdy odczyt dostaje
  dodatkowe wywołanie sieciowe z limitem czasu.
- **Odpowiedzi 503/404:** Redis nie może zapisać błędu (P7, 503 z `no-store`). Przy 404 cache musi unieważniać tag
  `product-slug-<slug>`, inaczej opublikowany produkt dalej daje 404.
- **Lawina pudeł po purge `catalog` (`purge-all`, seed):** wszystkie klucze wygasają naraz.
- **Skala:** klucz na produkt dla 10 mln produktów to cache, który z definicji nie mieści się w pamięci przy
  rozproszonym ruchu. Trafienia będą dotyczyć tylko gorących produktów, a te już obsługuje Varnish.

## 4. Plan weryfikacji (kolejność; każdy krok rozstrzyga, czy iść dalej)

**Krok 0. Warunki pomiaru (`CLAUDE.md`, metodologia programu).**
`docker ps` (także kontenery jednorazowe), okno uzgodnione z sesjami na tym hoście, lokalny pełny profil `server`,
`STORE_MODE=production`, ta sama rewizja i ta sama mieszanka adresów przed i po. Trzy przebiegi, wynikiem jest
środkowy, co najmniej 1000 próbek na ścieżkę, w raporcie rozrzut. Różnica mniejsza od rozrzutu nie jest efektem.
Przebieg spod obciążenia oznaczam jako porównawczy. Pomiar na worf.pl tylko za osobną zgodą właściciela.

**Krok 1. Rozłożenie zimnych ~93 ms na składniki (bez zmian w kodzie, `load/baseline.py` i logi).**
Osobno: czas każdego z dwóch odczytów w API z pominięciem Varnisha (`/products/{slug}` i `/product-offers`), narzut
Varnisha przy pudle, czas renderu Next.js i odstęp między dwoma odczytami. W API dla obu endpointów: liczba zapytań
SQL na żądanie (N+1?), `EXPLAIN (ANALYZE, BUFFERS)` najwolniejszego zapytania, koszt nawiązania połączenia z
Postgresem (to obszar PERF-4, wariant A: trwałe połączenia PDO). Wynik: tabela „ile ms, gdzie”.

**Krok 2. Górna granica zysku z każdego cache API: eksperyment, który nic nie implementuje.**
Rozgrzać w Varnishu odpowiedzi API dla próby adresów (bezpośrednie żądania do `API_CATALOG_URL`), przy pustym ISR
dla tych stron, i zmierzyć pierwsze wejście na `/p/<slug>`. To dokładnie przypadek „API odpowiada z cache w ~3 ms”,
czyli najlepszy wynik, jaki Redis mógłby dać. Rozstrzygnięcie:
- p50 sklepu nadal powyżej 80 ms: cache API nie naprawi W3, pomysł odpada, a szukamy w sklepie (krok 3);
- p50 poniżej 80 ms: problemem jest czas API, a rozwiązaniem jest szybsze API na zimno (zapytania, połączenia),
  bo cache i tak nie liczy się do W3.

**Krok 3. Porównanie z wariantami, które skracają ścieżkę zimną (każdy mierzony tak samo jak w kroku 2).**
- Równoległe albo połączone odczyty strony produktu: oferta po slugu albo w jednej odpowiedzi ze szczegółami
  (zmiana kontraktu API, `openapi.json`, klient TS, wołający w `load/`, `e2e/`, `infra/k8s/smoke/`).
  W programie to zakres PERF-5 („równoległe odczyty zimnej ścieżki”).
- Koszt renderu Next.js (profil renderu `/p/<slug>` w trybie production).
- Trwałe połączenia PDO (PERF-4, wariant A wybrany przez właściciela) i optymalizacja zapytań z kroku 1.
- Osobno pod skokiem (W8): ograniczenie współbieżności i izolacja ścieżek (PERF-3). Cache stron produktu nie
  rozwiązuje kolejki na CPU wysyconym przez listingi.

**Krok 4. Tylko gdy po krokach 1–3 cache aplikacyjny nadal ma uzasadnienie: kryteria, że niczego nie psuje.**
Najpierw specyfikacja w `docs/features/<funkcja>/` i decyzja właściciela (zasady programu), potem TDD. Warunki
wejścia do projektu:
- unieważnianie tymi samymi zdarzeniami co Varnish (`StorefrontCache::invalidateProduct`/`invalidateTags`, kolejność
  purge: Redis, potem Varnish, potem ISR), z TTL tylko jako siatką bezpieczeństwa; bez tego wariant jest
  niedopuszczalny (sekcja 3);
- osobna instancja albo pula z polityką usuwania kluczy (np. `allkeys-lru`), nigdy wspólny Redis `noeviction`;
  nowa usługa oznacza zmianę compose i chartu w tym samym PR oraz szacunek pamięci (rozmiar odpowiedzi × gorący
  zbiór) z pomiaru;
- przy niedziałającym Redisie odczyt idzie do bazy, bez 500 i z krótkim limitem czasu (test ścieżki błędu);
- 404, 503 i odpowiedzi niepełne nie trafiają do cache.

Weryfikacja:
- testy jednostkowe i integracyjne kolejności unieważnień, w tym utracone albo powtórzone zdarzenie (Messenger
  ponawia, obsługa idempotentna);
- E2E: `price-change`, `stock-receipt`, `product-page-freshness`, `product-page`;
- W16 przy 50 zmianach na sekundę (cena widoczna w 10 s), W13 po przebiegu z zapisami;
- W3 i W4 według metodologii (W3 z wyłączonym cache aplikacyjnym, więc bez zmian), osobno odsetek trafień i zysk
  na ścieżce ciepłej oraz pierwsze żądanie po unieważnieniu;
- zużycie pamięci Redisa po W14 (2 h), bez wzrostu i bez odrzuconych zapisów sesji i limiterów;
- `make check` i testy API, sklepu i E2E w CI.
Raport w `docs/reports/`, przypięty do rewizji.

## 5. Moja ocena i otwarte decyzje

Ocena: przed implementacją wykonałbym kroki 1 i 2. Są tanie i bez zmian w kodzie, a krok 2 najpewniej pokaże, że
cache API nie zamknie brakujących ~13 ms na p50 sklepu. Redis z samym TTL 5 min w obecnej architekturze psuje
świeżość cen (stara cena może zostać nawet na godzinę przez Varnisha) i grozi zapełnieniem wspólnego Redisa sesji
i limiterów. Tego nie mierzyłem: to wniosek z kodu i konfiguracji, do potwierdzenia w kroku 2 i w testach z kroku 4.

Otwarte decyzje (właściciel):
- Czy przy zasadach programu (cache aplikacyjny nie jako osłona ścieżki zimnej) cache odpowiedzi strony produktu
  w ogóle jest dopuszczalnym kierunkiem, czy pracę nad W3 łączymy z PERF-4 (połączenia) albo PERF-5 (równoległe
  odczyty)?
- Czy brak ~13 ms na p50 sklepu przy p95 i p99 z dużym zapasem uzasadnia osobny epik teraz, czy W3 czeka na PERF-9
  po PERF-4 i PERF-5 (zasada 13: epik tylko, gdy pomiar pokazuje potrzebę)?
- Czy zmieniamy kontrakt API, żeby strona produktu czytała raz albo równolegle?
- Okno pomiaru na lokalnym profilu `server` (wspólny host) i ewentualna zgoda na pomiar na worf.pl.
