# Filtr zamówień po statusie płatności przy 50 mln wierszy: plan weryfikacji

Nic nie uruchamiałem. Przeczytałem tylko `DbalBackofficeOrderReader`, `OrderRecord`, `PaymentRecord`,
`DbalBackofficeOrderReaderPlanTest`, `docs/features/admin-features/spec.md` (§3), `docs/features/runtime-config/spec.md`
(inwentarz tras), `docs/features/demo-data/spec.md`, `docs/features/performance-program/plan.md` (W7) i raport
`server-profile-baseline-worf-2026-11-26.md`.

## Wynik w skrócie

- O tym, jak to sprawdzać, decyduje najpierw to, skąd weźmiesz „status płatności”. `ordering_order` nie ma takiej
  kolumny. Status płatności (`pending`, `succeeded`, `failed`, `cancelled`) jest w module Payment
  (`payment_payment`, kilka płatności na zamówienie, indeks `(order_id, created_at)`), a Ordering nie może zależeć od
  Payment (Deptrac). Jeśli to nowa kolumna, wybierasz model danych, więc pomiar musi być przed implementacją
  (szczebel 2). Jeśli filtr da się złożyć z istniejących kolumn, wystarczy plan zapytania na danych w skali (szczebel 1).
- Danych z 50 mln zamówień nigdzie nie ma: pomiar profilu `full` jest odłożony (demo-data, W3). Na worf.pl jest profil
  `server` z 5 mln zamówień, a lokalny `medium` ma 1 mln. Żaden z nich nie rozstrzyga najgorszych przypadków przy
  50 mln, bo ich koszt rośnie liniowo z tabelą. Najtańszy przebieg, który naprawdę coś rozstrzyga, to eksperyment na
  samym Postgresie z 50 mln wierszy.
- Obecne dane mają zły rozkład: generator nie tworzy zamówień nieopłaconych (P8), a opłacone mają płatność `succeeded`.
  Rzadkich wartości (`pending`, `failed`) w praktyce tam nie ma, więc rozkład trzeba ustawić w eksperymencie.
- Uwaga na limit czasu: trasa `ordering_backoffice_orders` jest już w `long_routes`, więc zapytanie ma 90 s zamiast 3 s.
  Zły plan nie skończy się szybkim 503. Będzie przez dziesiątki sekund trzymać wątek PHP wspólny ze sklepem.
  Limit czasu tu nie chroni, chroni tylko indeks.

## 1. Decyzja przed kodem: skąd jest status płatności

To decyzja dla właściciela: zmienia model i granice modułów (główny `CLAUDE.md`, „Epiki, agenci i przegląd”).

| Wariant | Co to jest | Konsekwencje dla skali | Szczebel weryfikacji |
|---|---|---|---|
| A. Pochodna danych Ordering | np. „opłacone” = `paid_at IS NOT NULL`, „oczekuje na płatność” = `status = 'new'`, „zwrot należny” = obecny filtr `refund` | brak nowej kolumny; potrzebne indeksy pod każdą parę filtr × sort | 1: `EXPLAIN (ANALYZE, BUFFERS)` w skali |
| B. Kopia statusu płatności w `ordering_order` | nowa kolumna aktualizowana przez port Ordering, który woła Payment (jak `MarkOrderPaid`); indeksy `(payment_status, placed_at, id)` i `(payment_status, total_gross, id)` | dodatkowe indeksy na tabeli 50 mln (rozmiar, koszt `PlaceOrder` i każdej zmiany płatności; zmiana indeksowanej kolumny wyłącza HOT update) | 2: eksperyment przed implementacją, wynik do specyfikacji |
| C. Zapytanie przez `payment_payment` | `EXISTS`/`JOIN` do tabeli płatności w zapytaniu listy | łamie granicę Ordering → Payment; przy sortowaniu po dacie albo kwocie żaden indeks nie obsługuje jednocześnie filtru i sortu; przy rzadkiej wartości to skan | odrzucić; nie mierzyć |

Doprecyzuj też, którą płatność rozumiemy przy kilku płatnościach jednego zamówienia (ostatnią? jakąkolwiek
udaną?). Od tego zależy, czy wariant B w ogóle odwzorowuje to, czego chce panel.

## 2. Macierz przypadków, które musisz pokryć

Dziś każda dozwolona para filtr × sort ma indeks, a pary bez indeksu dają 400 na polu `sort` (admin-features §3,
`apps/api/CLAUDE.md`, „Listy panelu”). Nowy filtr musi trzymać się tej samej reguły:

- sorty: `-placedAt`, `placedAt`, `-total`, `total`;
- łączenie z istniejącymi filtrami: `status`, `q`, `placedFrom`/`placedTo`, `customerId`, `email`, `number`, `refund`;
- dla każdej pary: albo indeks, który obsługuje pierwszą stronę bez węzła `Sort` i bez `Seq Scan`, albo 400. Za mało
  indeksów to skan, za dużo to koszt zapisu przy W6/W11. Moja propozycja do decyzji: filtr płatności z dwoma sortami
  przez indeksy `(payment_status, placed_at, id)` i `(payment_status, total_gross, id)`, a połączenie ze `status`, `q`
  i zakresem dat odrzucone (400), jak dziś przy `sort=total`.

Najgorsze przypadki, których nie widać na średnich danych:

1. **Wartość rzadka albo pusta przy sortowaniu bez pasującego indeksu**, np. `failed` z `-total`, kiedy planer
   wybierze `(total_gross, id)` i odrzuca wiersze filtrem. Przy 0 trafień przeczyta cały indeks 50 mln.
2. **Wartość skorelowana z czasem**: `pending` dotyczy tylko najnowszych zamówień, `placedAt` rosnąco zaczyna od
   najstarszych. Indeks bez kolumny filtru przejdzie przez lata historii, zanim znajdzie 50 wierszy.
3. **Sprzeczna kombinacja**, jeśli zostanie dozwolona: np. `status=delivered` + `payment=pending` daje 0 wierszy, więc
   cały zakres indeksu.
4. **Licznik** (`BoundedCounter`, do 10 001 wierszy, tylko na pierwszej stronie): przy częstej wartości kończy się
   szybko, przy rzadkiej idzie po indeksie filtru. Bez indeksu to skan aż do końca tabeli.
5. **Głęboka strona** (kursor w środku zakresu) i oba kierunki sortu.
6. **Statystyki planera**: przy rozkładzie 95/5 planer może wybrać indeks bez filtru. Właśnie dlatego
   `DbalBackofficeOrderReaderPlanTest` wypełnia 20 000 wierszy z udziałem 2% dla jednej wartości.

## 3. Kroki weryfikacji, od najtańszego

### 3.1 Test planu w repo (kontrakt, nie dowód skali)

- Dopisz przypadki filtru do `DbalBackofficeOrderReaderPlanTest` (wyłączone `enable_seqscan` i `enable_sort`,
  `RecordingConnection`, asercje: nazwa indeksu, brak `Sort`, brak `Seq Scan`) z rzadką wartością w rozkładzie, jak
  test robi to już ze statusem. Do tego testy funkcjonalne na 400 dla niedozwolonych par i wiersz w tabeli kontraktu
  wejścia (`tests/Functional/Shared/InputContract`) dla nowego parametru.
- Ten test chroni regułę przed regresją, ale niczego nie mówi o 50 mln: wymusza plan i biegnie na 20 tys. wierszy
  (skill perf: „Na danych `make seed` wynik niczego nie dowodzi”).
- Indeksy (wariant B albo nowe w A) to migracja nietransakcyjna `CREATE INDEX CONCURRENTLY` według wzoru
  `Version20261115120100IndexStockLevels` z wpisem `#[ORM\Index]`.

### 3.2 Eksperyment na Postgresie z 50 mln wierszy (rozstrzyga)

To jest pomiar, który odpowiada na Twoje pytanie. Wzór metody: `docs/reports/perf-2-search-model-2026-11-25.md`.

- Sam Postgres w tej samej wersji i konfiguracji co stos (obraz z `infra/docker-compose.yml`, ustawienia z PERF-1),
  bez kodu aplikacji.
- Tabela `ordering_order` z 50 mln wierszy z `generate_series`. Wystarczą kolumny, których dotyka zapytanie
  (`id` UUID v7 z czasem, `placed_at` z 3 lat z rosnącym ruchem, `status` w proporcjach z worf.pl, `total_gross`,
  `paid_at`, kolumny zwrotu i kandydat `payment_status`) plus wypełniacz do szerokości prawdziwego wiersza. Bez
  wypełniacza fetch z sterty jest tańszy niż w rzeczywistości. Istniejące indeksy z `OrderRecord` i warianty nowych.
  `ANALYZE` po załadowaniu.
- Rozkład statusu płatności ustawiony jawnie, a nie wzięty z generatora: przypadek realistyczny (np. `succeeded` ok.
  97%, `cancelled` 1–2%, `failed` 0,5%, `pending` 0,1–0,5%, i to tylko w ostatnich dniach) plus przypadek graniczny
  (wartość z 0 trafień, wartość obecna tylko w najstarszych zamówieniach). Proporcje są moją hipotezą, nie
  pomiarem; przyjmij je razem z właścicielem.
- Dla każdej komórki macierzy z §2 (dozwolonej i takiej, którą proponujesz odrzucić, żeby uzasadnić 400):
  `EXPLAIN (ANALYZE, BUFFERS)` pierwszej strony, strony z kursorem w środku i licznika. Zapisz węzły planu, `Rows
  Removed by Filter`, bufory (`shared hit/read`) i czas. Każde zapytanie na zimnym cache (po restarcie albo z
  `shared_buffers` mniejszym niż indeks) i na ciepłym, po 3 przebiegi z rozrzutem.
- Rozmiar każdego nowego indeksu przy 50 mln wobec pamięci Postgresa (limit 5Gi z PERF-1): indeks większy niż pamięć
  zmienia czas zimnej ścieżki.
- Czas `CREATE INDEX CONCURRENTLY` na 50 mln wobec `activeDeadlineSeconds` Joba `migrate` (1800 s; ryzyko zapisane
  w admin-features „Migracje na dużych tabelach”).
- Tylko wariant B: koszt zapisu. Seria `INSERT` zamówień i `UPDATE payment_status` z indeksami i bez, porównanie
  czasu i rozrostu (HOT vs nie-HOT). Jeśli różnica okaże się istotna wobec W6 (p95 500 ms) albo W11 (20 zamówień/s),
  potwierdź ją k6 (§3.4).
- Kryterium: W7 (panel: p50 100 ms, p95 500 ms, maksimum 2000 ms). Mierzysz pojedyncze zapytanie SQL, więc zostaw
  zapas na PHP i sieć. Proponuję, żeby SQL pierwszej strony i licznika mieścił się w ok. 50 ms na ciepło i 300 ms na
  zimno w najgorszej dozwolonej komórce. Ta liczba to moja propozycja do zatwierdzenia przez właściciela, nie
  istniejący budżet.

Koszt: tabela z wypełniaczem i indeksami to rząd kilkudziesięciu GB i godzina lub dwie ładowania. To mniej niż
profil `full` (ok. 227 GB, godziny generowania, zdjęcia z prywatnego bucketu), ale przed startem sprawdź wolne miejsce.

### 3.3 Kontrola na `medium` przez prawdziwy kod (opcjonalnie, tani dodatek)

Jeśli masz lokalnie stos z `medium` (1 mln zamówień), pierwsza strona przez API panelu i `EXPLAIN` zapytania, które
naprawdę składa `DbalBackofficeOrderReader`. Sprawdzasz, że kod wysyła zapytanie z eksperymentu i że planer wybiera
ten sam indeks. O 50 mln to nic nie mówi i nie ekstrapolujesz z tego czasów. Dane `medium` mają ten sam zły rozkład,
więc rzadką wartość trzeba ustawić ręcznie w kopii bazy, nie przez generator. `make seed-scale` kasuje dane modułów;
uruchamiasz go tylko po uzgodnieniu.

### 3.4 Pomiar całej ścieżki k6 (zwykle niepotrzebny do tego PR)

Szczebel 3 jest potrzebny tylko wtedy, gdy (a) wariant B zmienia koszt zapisu w checkoucie albo płatności (W6, W11:
`steady.js` przed i po, te same dane, ta sama rewizja), albo (b) właściciel chce potwierdzić W7 pod mieszanką.
W `load/` nie ma scenariusza list panelu. Jeśli będzie potrzebny, dopisz go do `load/` na wzór `writes.js` z sesją
z `admin-token.py`, zamiast pisać osobny skrypt.

## 4. Szum i host

- Przed każdym pomiarem czasu: `docker ps` (także kontenery jednorazowe) i uzgodnienie okna z innymi sesjami na tym
  hoście. Pomiary idą po kolei. Przebieg spod obciążenia oznaczasz jako porównawczy i nie wyciągasz z niego wniosków.
- Linia bazowa na tych samych danych i tej samej maszynie: istniejący filtr `status` z tymi samymi sortami. Różnica
  mniejsza niż rozrzut 3 przebiegów nie jest wynikiem.
- Nie na worf.pl: 5 mln zamówień, inny schemat (bez nowego indeksu) i każda operacja tam wymaga zgody właściciela
  w rozmowie z nazwą operacji, hosta i profilu.

## 5. Co wpisać w PR

Jedna linia w opisie, np.: „Wydajność: eksperyment Postgres, 50 mln wierszy `ordering_order`, rozkład …; najgorsza
dozwolona komórka X ms ciepło / Y ms zimno, indeksy Z GB, `CREATE INDEX CONCURRENTLY` T min; niedozwolone pary → 400;
raport `docs/reports/<nazwa>-<data>.md` @ `<rewizja>`”. Raport z eksperymentu przypinasz do rewizji. Nie piszesz, że
lista „działa przy 50 mln”, jeśli zmierzyłeś mniej; piszesz, co i na czym zmierzono.

Jeśli najgorsza dozwolona komórka nie mieści się w proponowanym budżecie albo koszt zapisu w wariancie B jest istotny,
nie odraczasz tego sam. Przynosisz właścicielowi liczby i warianty (mniej dozwolonych par, inny model, wymagany zakres
dat).

## Otwarte decyzje (dla właściciela)

1. Co znaczy „status płatności” na liście (wariant A, B; C odrzucam) i którą płatność bierzemy przy kilku na zamówienie.
2. Które pary filtr × sort × inne filtry są dozwolone, a które dają 400 (każda dozwolona to indeks na 50 mln wierszy).
3. Budżet SQL dla tej trasy (moja propozycja: ok. 50 ms ciepło i 300 ms zimno w najgorszej dozwolonej komórce, w ramach W7).
4. Rozkład wartości do eksperymentu (proporcje z §3.2 to hipoteza, nie dane).
5. Okno na hoście dla eksperymentu z 50 mln wierszy (dziesiątki GB i ok. godziny ładowania).

Uwaga poboczna: `runtime-config/spec.md` powołuje się na raport `admin-queries-baseline-2026-11-27.md` (PERF-7)
jako linię bazową listy zamówień, a tego pliku nie ma w `docs/reports/` ani na tej gałęzi, ani na `main`. Jeśli
istnieje gdzie indziej, to on jest naturalną linią bazową; jeśli nie, linią bazową będzie eksperyment z §3.2.
