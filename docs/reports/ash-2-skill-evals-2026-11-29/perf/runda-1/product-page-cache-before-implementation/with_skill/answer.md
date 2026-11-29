# Cache odpowiedzi API w Redisie (TTL 5 min) dla zimnej strony produktu: plan weryfikacji przed implementacją

Niczego nie uruchamiałem. Plan opiera się na kodzie i na raportach w `docs/reports/`.

## Krótko

Zanim cokolwiek zmierzysz, ten pomysł przegrywa z trzema faktami z repozytorium:

1. **Z definicji nie poprawi W3.** `docs/features/performance-program/plan.md` każe mierzyć zimną ścieżkę (W1, W3, W8, W9) „z wyłączonym cache HTTP i aplikacyjnym”. W tabeli warstw cache aplikacyjny z TTL dopuszcza tylko „dla danych rzadko zmiennych i tanich w unieważnieniu; nie jako osłona wolnego zapytania”. Plan mówi też wprost, że warstwa cache dodana po to, żeby ukryć zapytanie niespełniające wymagania, „nie jest rozwiązaniem”. Cena i dostępność zmieniają się często (W11 zakłada 50 zmian cen i stanów na sekundę), więc dane produktu nie spełniają tego warunku.
2. **Te odpowiedzi już są w cache, i to z unieważnianiem.** Sklep czyta `GET /api/v1/products/{slug}` i `GET /api/v1/product-offers` przez Varnisha. Varnish kasuje je po tagach xkey przy każdej zmianie ceny, stanu i produktu (`infra/varnish/default.vcl`, `docs/features/product-page/spec.md`, A1–A4). HTML trzyma ISR (`apps/store/app/p/[slug]/page.tsx`, `revalidate = 3600`). Redis byłby trzecią warstwą. Pomógłby tylko wtedy, gdy Varnish chybi, a Redis trafi.
3. **Czas zimnej strony to głównie nie API.** Linia bazowa `server` na worf.pl (`docs/reports/server-profile-baseline-worf-2026-11-26.md`, §5 i tabela W1–W20):
   - sklep p50 92–99 ms przy budżecie W3 równym 80 ms (FAIL tylko na p50; p95 119–134 ms i p99 mieszczą się w normie);
   - API p50 około 30 ms;
   - zapytania Postgresa na tej ścieżce trwają 0,05–3 ms (`performance-audit-2026-11-25.md`);
   - według raportu PERF-4 dużą część czasu API zabiera rozruch jądra Symfony i połączenie z Postgresem przy każdym żądaniu (P7).

   Redis nie usuwa żadnego z tych kosztów: jądro i tak się uruchamia, a przy chybieniu dochodzi jeszcze jedno odwołanie do Redisa.

To są obserwacje z raportów plus hipoteza o przyczynie. Przyczynę potwierdzi dopiero pomiar opisany niżej. Najpierw trzeba ustalić, gdzie idzie czas, a dopiero potem pytać, czy Redis ma sens.

## Co by się zepsuło (sprawdzone w kodzie)

- **Nieaktualna cena na godzinę, nie na 5 minut.** Po zmianie ceny konsument kasuje wpis w Varnishu i rewaliduje ISR. Rewalidacja czyta przez Varnisha z API, a API odda wtedy starą wartość z Redisa. ISR zapisze więc stary HTML z `revalidate = 3600`. Do tego W16 wymaga, żeby zmiana była widoczna w sklepie w p95 do 10 s. Sam TTL bez kasowania wpisu z tego samego zdarzenia łamie oba te warunki. Dochodzi niespójność: strona pokazuje inną cenę niż koszyk i checkout, które idą do API bezpośrednio.
- **Wycofany produkt dalej widoczny.** Wycofanie i szkic dają 404 (`ProductChanged` kasuje `product-<id>` i `product-slug-<slug>`). Przez TTL Redis oddawałby 200.
- **Wspólny Redis z `noeviction`.** W `infra/docker-compose.yml` i w chartcie Redis ma `maxmemory 512mb` i politykę `noeviction`. Sesje i limitery (`rate_limiter.yaml`, `lock.yaml`) trzymają w nim stan. Cache stron 10 mln produktów zapełni tę pamięć. Pełny Redis odrzuca zapisy, więc użytkownicy zostają wylogowani, limitery się wyłączają i odpala się alert. Taki cache wymaga osobnej instancji albo osobnej polityki pamięci. To zmiana compose i chartu w tym samym PR i decyzja dla właściciela.
- **Awaria Redisa.** Przy niedziałającym Redisie odczyt musi przejść do bazy z krótkim limitem czasu, tak jak pula limiterów. Nie może kończyć się 500.
- **Jednoczesne wygaśnięcie wielu wpisów.** Po `purge-all` albo `make seed`, czy po masowej zmianie cen (W17: 100 tys. zmian), wiele kluczy wygasa naraz. Wtedy wszystkie żądania trafiają do bazy jednocześnie.

## Plan weryfikacji

Kolejność wynika ze skilla `perf`: najpierw najtańszy szczebel, który rozstrzyga sprawę.

### Krok 0. Warunki pomiaru (bez nich wynik nic nie znaczy)

- Dane: lokalny pełny profil `server` (zasada 3 programu), bez ponownego generowania. Najpierw sprawdź, czy już leży na tym hoście. Na `make seed` planer i cache zachowują się inaczej. Dla współczynnika trafień `medium` niczego nie rozstrzyga: przy 10 mln produktów i rozproszonym ruchu trafień będzie mniej. Generowanie danych albo `make -C infra/k8s load` z `LOAD_DATA` innym niż `seed` wymaga zgody właściciela. Pomiar na worf.pl też, i dopiero po pomiarze lokalnym.
- Okno: przed każdym pomiarem czasu `docker ps` (także kontenery jednorazowe) i uzgodnienie okna z sesjami na tym hoście. Przebieg spod obciążenia jest tylko porównawczy.
- Narzędzia: istniejące `load/baseline.py` w trybach `single` i `open`, dla stron produktów, przez `make -C infra/k8s measure` na k3d z obrazami produkcyjnymi. Dowodem zimnej ścieżki są tylko wiersze z `cache=miss` dla warstwy, którą mierzysz. Nie pisz nowego skryptu. Brakujący wariant dopisz do `baseline.py`.
- Metoda: ta sama mieszanka adresów przed i po, co najmniej 1000 pomiarów, trzy przebiegi. Wynikiem jest środkowy przebieg, a rozrzut podajesz. Różnica mniejsza niż rozrzut nie jest wynikiem.

### Krok 1. Rozkład zimnych 92–99 ms (szczebel 1: profil, bez zmian w kodzie)

Cel: wiedzieć, ile czasu zabiera każdy składnik. Bez tego nie wiadomo, czy Redis w ogóle trafia w problem.

- **Czas API dla obu odczytów osobno**, przy chybieniu Varnisha:
  - `GET /api/v1/products/{slug}`;
  - `GET /api/v1/product-offers`.

  Ważne: w `apps/store/src/catalog/load-product.ts` drugi odczyt czeka na `details.id` z pierwszego, więc idą jeden po drugim. Strona płaci więc dwa razy po około 30 ms API i dodatkowo dwa przejścia przez Varnisha.
- **Profil SPX tych dwóch endpointów** (obraz deweloperski API) na danych `server`. Rozdziela czas na jądro, połączenie, zapytania, serializację i nagłówki xkey. To pokaże, ile w ogóle mógłby zaoszczędzić Redis, czyli tylko część „zapytania i serializacja”.
- **Czas sklepu bez czasu API.** Różnica HTML minus suma odczytów API daje render Next.js. Z liczb linii bazowej wychodzi około 30–60 ms, ale to szacunek. Potwierdzi go dopiero pomiar.

Kryterium wyjścia: tabela składników z liczbami. Jeśli „zapytania i serializacja” to kilka ms z około 30 ms API, Redis odpada już na tym etapie.

### Krok 2. Porównanie wariantów, po jednym czynniku naraz (szczebel 2/3)

Każdy wariant mierzony tym samym `baseline.py`, na tych samych adresach, z jedną zmianą względem linii bazowej:

| Wariant | Co zmienia | Uwagi |
|---|---|---|
| A. PERF-4 wariant A (trwałe PDO) | usuwa koszt połączenia przy każdym żądaniu | właściciel już go wybrał; raport PERF-4 zmierzył przepustowość strony produktu w API ×7–11, ale nie czas pojedynczego zimnego żądania na `server` |
| B. Jeden odczyt zamiast dwóch po kolei | jedno przejście sklep → Varnish → API | zmiana kontraktu API/BFF: OpenAPI, klient TS i wołający w `load/` i `e2e/` w tym samym zadaniu |
| C. Render Next.js | koszt samego renderu | PERF-5 („równoległe odczyty zimnej ścieżki”) |
| D. Redis (prototyp poza repo albo na gałęzi roboczej) | cache odpowiedzi API z unieważnianiem z tego samego konsumenta co Varnish | mierzony tylko wtedy, gdy krok 1 pokaże, że zapytania i serializacja to istotna część czasu |

Dla wariantu D mierz osobno:

- zimne: chybia Varnish i Redis. To jest W3 i musi się zmieścić w budżecie bez Redisa;
- Varnish chybia, Redis trafia: jedyny przypadek, w którym D coś daje;
- ciepłe (W4);
- współczynnik trafień przy mieszance z 10 mln produktów;
- skok po `purge-all` (jednoczesne wygaśnięcie wielu wpisów) przy tle nominalnym, z obserwacją CPU Postgresa i wątków PHP;
- zajętość pamięci Redisa po przebiegu, przeliczona na cały katalog.

### Krok 3. „Niczego nie zepsuje”: sprawdzenia poprawności przed decyzją

Dotyczą wariantu D, a częściowo też B.

- Zmiana ceny i stanu widoczna na stronie produktu w czasie W16 (p95 ≤ 10 s, p99 ≤ 60 s przy 50 zmianach na sekundę), w tym po rewalidacji ISR. HTML po rewalidacji nie może mieć starej ceny.
- Wycofanie i szkic dają 404 natychmiast, bez TTL.
- Testy E2E, które to sprawdzają: `e2e/tests/price-change.spec.ts`, `stock-receipt.spec.ts`, `product-data.spec.ts`, na `STORE_MODE=production`.
- W13 po przebiegu z zapisami: cena na stronie zgodna z koszykiem i zamówieniem, 0 wiadomości w `failed`.
- Redis zatrzymany: strona produktu działa, bez 500 i z ograniczonym czasem odpowiedzi.
- Redis pełny: sesje i limitery działają dalej, czyli osobna instancja albo osobna pula.
- Test idempotencji konsumenta przy ponowieniu w kolejności: kasowanie wpisu w Redisie → purge Varnisha → rewalidacja ISR.

## Co przynieść właścicielowi, z liczbami

- Tabelę rozkładu z kroku 1 i wynik wariantów z kroku 2 (mediana z trzech przebiegów plus rozrzut), z dopiskiem o maszynie i danych.
- Jeśli wygrywa D: odstępstwo od zasady programu (cache aplikacyjny z TTL dla często zmiennych danych). Do tego osobna instancja Redisa w compose i chartcie oraz pamięć dla 10 mln produktów. To decyzja architektoniczna: specyfikacja albo ADR przed implementacją.

## Otwarte decyzje

1. Czy wariant D w ogóle wchodzi w grę wobec zasady programu, czy tylko A, B i C. Moja rekomendacja: zacząć od kroku 1, a potem od A i B, które już są w planie programu albo nie dodają usług.
2. Jeśli D: czy kasowanie wpisu ze zdarzenia (wtedy TTL to tylko bezpiecznik), czy sam TTL. Sam TTL łamie W16 i spójność ceny, więc go nie rekomenduję.
3. Osobny Redis na cache czy osobna polityka pamięci. Obecny wspólny Redis z `noeviction` się do tego nie nadaje.
4. Gdzie mierzyć: lokalnie na pełnym `server` (domyślnie, zasada 3). Pomiar na worf.pl tylko po osobnej zgodzie, ze wskazaną operacją i profilem.

W PR z ewentualną zmianą jedna linia: czym sprawdzono i z jakim wynikiem. Raport pomiaru całej ścieżki ląduje w `docs/reports/`, przypięty do rewizji. Dopóki nie ma pomiaru, nie twierdzę, że cokolwiek z tego spełni W3.
