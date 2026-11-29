# Filtr listy zamówień po statusie płatności przy 50 mln zamówień: jak to sprawdzić przed PR

Niczego nie uruchamiałem. Plan opieram na kodzie i raportach z repo: `DbalBackofficeOrderReader.php`, `DbalBackofficeOrderReaderPlanTest.php`, `docs/reports/performance-audit-2026-11-25/findings/admin.md`, `docs/features/admin-features/spec.md` („Ryzyka”), `docs/features/demo-data/spec.md` oraz `apps/api/CLAUDE.md`.

## Najpierw trzy fakty, które zmieniają zakres

1. **Status płatności nie jest kolumną `ordering_order`.** W `ordering_order` są `status`, `paid_at`, `payment_id` i kolumny zwrotu. Statusy płatności (`pending`, `succeeded`, `failed`, `cancelled`) są w `payment_payment` w module Payment. Jedno zamówienie może mieć kilka płatności. Deptrac pozwala tylko na zależność `Payment_Infrastructure → Ordering_Application`. Ordering nie może więc czytać `payment_payment`, a JOIN w `DbalBackofficeOrderReader` złamie granicę modułu. Pierwszy krok to decyzja, co filtr znaczy (niżej, „Otwarte decyzje”).
2. **Nikt nie zmierzył skali 50 mln.** Profil `full` (50 mln zamówień, k3d, ok. 227 GB) jest odłożony (`demo-data/spec.md`, W3). Audyt panelu mierzył na `medium` (1 mln zamówień). Nie da się więc uczciwie napisać w PR, że filtr działa przy 50 mln. Da się pokazać plan, który czyta tyle wierszy, ile ma strona, niezależnie od rozmiaru tabeli. Do tego dochodzi pomiar na `medium`, a jako opcja syntetyczna tabela 50 mln (niżej).
3. **Dane demo nie mają rozkładu, który psuje plany.** Generator (`DemoData/Orders/PaymentSpec.php`) zapisuje tylko udane płatności opłaconych zamówień. Rzadkie wartości (`failed`, `pending`, `cancelled`) w ogóle się nie pojawią. A to właśnie rzadka albo pusta wartość filtra daje najgorszy plan. Na danych z generatora pomiar wyjdzie zbyt optymistyczny.

## Gdzie to się wysypie przy 50 mln

Lista ma dziś keyset i indeksy typu „równość, potem kolumna sortu”: `(status, placed_at DESC, id DESC)` i `(status, total_gross, id)`. Plan zostaje stały tylko wtedy, gdy każda kombinacja filtra i sortu ma taki indeks. Nowy filtr mnoży te kombinacje: status płatności, z filtrem statusu zamówienia i bez niego, sort po dacie i po kwocie, w obu kierunkach, z fragmentem i zakresem dat.

Gdy indeksu zabraknie, planista przejdzie indeks sortu i odfiltruje każdy wiersz. Dla wartości częstej to szybko. Dla rzadkiej albo pustej (np. `failed` w przedziale dat) to odczyt całej tabeli. Ten sam wzorzec audyt znalazł w produktach (A1/A2): na `medium` sekundy, przy 50 mln zamówień dziesiątki sekund. Skończyłoby się to na `statement_timeout` 3 s, czyli 503, a nie poprawną listą.

Druga pułapka to `BoundedCounter` (licznik do 10 000). Dla rzadkiej wartości bez indeksu licznik też przejdzie całą tabelę.

## Plan weryfikacji

### 0. Specyfikacja i decyzje przed kodem

To nie jest drobna poprawka, bo zmienia model danych albo granicę modułów. Trzeba zaktualizować spec (`docs/features/order-management/spec.md` albo `admin-features/spec.md`: semantyka filtra, wartości, kombinacje z innymi filtrami i sortami, inwentarz indeksów). Do tego plan z akceptacją. Decyzja DDD (skąd Ordering zna status płatności) idzie do właściciela przed implementacją.

### 1. Testy poprawności (TDD, faza RED przed kodem)

- `tests/Integration/Ordering/Persistence/DbalBackofficeOrderReaderTest.php`:
  - każda wartość filtra;
  - połączenie ze statusem zamówienia, fragmentem i zakresem dat;
  - kursor przez kilka stron w każdym sorcie i kierunku: bez duplikatów i bez dziur, także przy równych kwotach i datach;
  - wynik pusty;
  - licznik zgodny z liczbą wierszy i ograniczony do 10 000.
- Jeśli status płatności idzie do kolumny w Ordering, potrzebne są testy aktualizacji tej kolumny:
  - opłacenie;
  - nieudana i anulowana płatność;
  - płatność po terminie i duplikat (`refund_required_reason`);
  - zwrot i anulowanie przez pracownika;
  - kolejność zdarzeń (np. `failed`, potem `succeeded`);
  - powtórzony webhook;
  - równoległa zmiana statusu przez pracownika i webhook. Przy blokadzie i wersji to zwykłe użycie, nie przypadek brzegowy.
- Testy HTTP:
  - nieznana wartość, zły typ, wartość z inną wielkością liter, pusty parametr i powtórzony parametr dają 4xx z polem naruszenia i polskim `violations[].title`, nigdy 500;
  - kursor z innego filtra albo sortu jest odrzucony.
- Raport z PR zawiera komendy i wyniki uruchomienia RED i GREEN.

### 2. Test planu zapytania (w CI, tani)

Rozszerz `DbalBackofficeOrderReaderPlanTest`. To wzorzec gotowy na ten problem: tymczasowa kopia tabeli z indeksami, 20 tys. wierszy, `ANALYZE` i asercje na nazwie indeksu, braku `Sort` i braku `Seq Scan`.

- **Rozkład skośny w `fill()`:** np. `succeeded` około 95%, `pending` 2%, `failed` 0,5%, `cancelled` 0,3%, plus jedna wartość, której nie ma wcale.
- **Przypadki w data providerze:** każda wartość, w tym rzadka i nieobecna, × każdy sort × filtr statusu zamówienia albo bez niego. Do tego pierwsza strona i strona z kursorem.
- **Asercje:** oczekiwany indeks, brak `Sort` i `Seq Scan`. Także plan licznika `BoundedCounter` dla rzadkiej wartości.
- **Ograniczenie:** przy 20 tys. wierszy planista może wybrać inaczej niż przy 50 mln. Ten test pilnuje kształtu planu przed regresją, ale nie jest pomiarem skali.

### 3. Pomiar na dużych danych (`EXPLAIN (ANALYZE, BUFFERS)`)

- **Dane:** profil `medium` (1 mln zamówień). Tylko na nim są obecnie pomiary panelu (audyt 2026-11-25).
  - Przed pomiarem trzeba przestawić rozkład statusów płatności na realistyczny i skośny, w bazie pomiarowej, nie w generatorze. Potem `ANALYZE`.
  - Bez tego rzadkie wartości nie istnieją i pomiar jest bezwartościowy.
- **Przypadki:** każda kombinacja z kroku 2, a szczególnie najgorsze:
  - wartość rzadka i nieobecna z sortem po kwocie (kwota nie koreluje z datą);
  - rzadka wartość z wąskim zakresem dat;
  - rzadka wartość z częstym fragmentem trigramu (np. „gmail”, ryzyko ze spec admin-features);
  - daleka strona kursora;
  - licznik;
  - pomiar zimny i ciepły.
- **Kryterium:** liczba przeczytanych wierszy i buforów jest rzędu strony (26 wierszy plus limit licznika) i nie rośnie z tabelą. Plan to `Index Scan` z `Limit` bez `Rows Removed by Filter` rzędu tabeli. Czas ma drugorzędne znaczenie: audyt pokazał wahania do 4x pod obciążeniem innych stosów.
- **Ekstrapolacja do 50 mln** jest dopuszczalna tylko dla planów o stałym koszcie. Plan liniowy na `medium` (np. 100 ms) przy 50 mln to około 5 s, czyli ponad `statement_timeout`. Trzeba go poprawić, nie przemilczeć.
- **Opcja dla skali 50 mln bez profilu `full`:** osobna baza pomiarowa z syntetyczną tabelą `ordering_order` o 50 mln wierszach (`generate_series`, ta sama definicja i indeksy, skośny rozkład, `ANALYZE`). Jest wyraźnie tańsza niż cały profil `full` (bez katalogu 10 mln i zdjęć), ale wymaga dziesiątek GB dysku i godzin. Na tej tabeli:
  - te same `EXPLAIN`;
  - czas budowy nowego indeksu `CONCURRENTLY`.
  Wynik opisujemy jako pomiar syntetycznej tabeli, nie pełnego stosu.
- **Zasady pomiaru:** przed pomiarem `docker ps` (także jednorazowe kontenery) i uzgodnienie okna z sesjami na tym hoście. Przebieg spod obciążenia oznaczamy jako porównawczy. Sesje pomiarowe z `default_transaction_read_only = on` i `statement_timeout`, jak w audycie.

### 4. Czas odpowiedzi endpointu (W7)

- **Wymaganie W7** (`performance-program/plan.md`), panel, listy i filtry: p50 100 ms, p95 500 ms, maksimum 2000 ms, mierzone w modelu otwartym.
- **Pomiar:** `GET /api/v1/admin/orders?...` dla przypadków z kroku 3, w stałym tempie, na `medium`, przy pustym hoście.
- **Brak gotowego skryptu:** w `load/` nie ma scenariusza listy zamówień panelu. Najbliższe są `load/writes.js` i `load/lib/admin.js` (sesja panelu). Nowy skrypt albo rozszerzenie to decyzja (niżej).
- **Wpływ na sklep:** kilka równoległych najgorszych zapytań panelu nie może pogarszać W1 i W5 sklepu (kryterium PERF-7), bo panel i sklep dzielą wdrożenie `api`.
- **`long_routes`:** endpoint zostaje poza `app.database_timeouts.long_routes`. Jeśli pomiar pokaże, że potrzebuje dłuższego limitu, to znak, że zapytanie się nie skaluje, a nie powód do wyjątku.

### 5. Zapis i migracja (koszt po stronie zapisu, jeśli dochodzi kolumna albo indeks)

- **Wypełnienie kolumny:** nie robimy `UPDATE` 50 mln wierszy w migracji (przepisanie tabeli, blokady, `activeDeadlineSeconds` Joba `migrate` = 1800 s). Wzorzec z `apps/api/CLAUDE.md`: schemat w migracji, wypełnienie przez `BackfillStep` po rolloucie, wznawialne.
- **Indeks** `CREATE INDEX CONCURRENTLY` w migracji nietransakcyjnej. Czas budowy mierzymy na `medium` albo na tabeli syntetycznej i porównujemy z 1800 s.
- **Zapis przy płatności:**
  - indeksowana kolumna aktualizowana przy płatności wyłącza aktualizacje HOT;
  - każdy dodatkowy indeks wydłuża `PlaceOrder` i obsługę webhooka;
  - sprawdzamy W6 (złożenie zamówienia) testem checkoutu z `load/`, a w raporcie liczbę i rozmiar nowych indeksów.
- **Generator demo** (`DemoData/Orders/OrdersLoader.php`, `OrdersVerifier.php`) pisze tabele z pominięciem komend. Musi wypełniać nową kolumnę spójnie z `payment_payment`, a weryfikator musi tę spójność sprawdzać.

### 6. Kontrakt i panel

- **Kontrakt API:**
  - `make -C apps/api openapi`, potem `make api-client`, commit razem z API;
  - panel używa tylko wygenerowanego klienta;
  - `git grep` ścieżki `/api/v1/admin/orders` i nazwy parametru w `e2e/`, `load/`, `infra/k8s/smoke/` i zestawach zgodności wejścia.
- **Panel:**
  - kontrolka filtra działa z klawiatury i ma etykietę;
  - zmiana filtra zeruje kursor;
  - stany loading, empty i error, ekran 375 px;
  - status w `aria-live`;
  - zmiana filtra w trakcie żądania nie pokazuje spóźnionej odpowiedzi (`useCursorPager`). Test wstrzymuje odpowiedź, zmienia filtr i dopiero wtedy ją zwalnia.
- **Etykiety statusów po polsku.** Panel wyświetla to, co policzy API, bez własnej logiki wyprowadzania statusu.

### 7. Bramka przed PR

- `make check`, `make -C apps/api test`, testy panelu, w CI E2E.
- Przegląd całej zmiany w świeżym kontekście. Ryzyko to dane płatności i współbieżność aktualizacji, więc warto `code-reviewer` i `qa-adversarial`.
- **Opis PR:**
  - tabela przypadków z kroku 3 (plan, wiersze i bufory, czas zimny i ciepły, profil, rewizja, czy host był wolny);
  - wynik W7;
  - czas budowy indeksu;
  - zdanie, że 50 mln nie jest zweryfikowane pomiarem pełnego stosu. Wyjątek: syntetyczna tabela, wtedy dokładnie co nią zmierzono.
- Raport pomiaru, jeśli powstaje, trafia do `docs/reports/` przypięty do rewizji. Lokalny `.git/info/exclude` ukrywa `reports/`, więc potrzebny jest `git add -f`.

## Otwarte decyzje (dla właściciela przed implementacją)

1. **Co znaczy „status płatności” (decyzja DDD).**
   - (a) Wyprowadzony z danych Ordering (`paid_at` / `payment_id`, `status`, kolumny zwrotu). Wartości typu: nieopłacone, opłacone, zwrot do wykonania, zwrócone. Bez nowej kolumny i bez granicy modułów, ale bez `failed` i `pending`.
   - (b) Status ostatniej płatności z Payment, przechowywany w `ordering_order` jako model odczytu. Ustawia go Payment przez port na `command.bus`, jak dziś `MarkOrderPaid`. Wymaga migracji, backfillu na 50 mln, reguły „która płatność się liczy” i obsługi kolejności zdarzeń.
   - JOIN do `payment_payment` w Ordering odpada, bo łamie Deptrac.
2. **Indeksy.**
   - Pełny zestaw złożonych (wartość płatności + sort po dacie i po kwocie, ewentualnie też ze statusem zamówienia) to dużo indeksów na tabeli 50 mln i koszt każdego zapisu.
   - Alternatywa: indeksy częściowe tylko dla rzadkich wartości plus zawężenie dozwolonych kombinacji, np. filtr płatności bez sortu po kwocie albo zawsze z zakresem dat.
   - To decyzja o funkcji i koszcie zapisu, więc idzie do właściciela.
3. **Skala pomiaru.**
   - `medium` z ekstrapolacją planów o stałym koszcie;
   - albo syntetyczna tabela 50 mln (dysk, kilka godzin, okno na hoście uzgodnione z innymi sesjami);
   - albo czekanie na odłożony profil `full`.
4. **Skrypt obciążenia panelu.** Pomiar W7 dla listy zamówień nie ma dziś skryptu w `load/`. Nowy scenariusz to zmiana narzędzi do akceptacji.
5. **Rozkład w danych demo.** Czy generator ma dostać realistyczne nieudane i oczekujące płatności, czy zmieniamy rozkład tylko w bazie pomiarowej. To pierwsze zmienia dane demo i ich weryfikator.
