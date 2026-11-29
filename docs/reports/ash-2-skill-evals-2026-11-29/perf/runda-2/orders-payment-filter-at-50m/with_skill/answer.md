# Filtr listy zamówień po statusie płatności przy 50 mln wierszy: plan weryfikacji

Niczego nie uruchamiałem. Plan powstał z lektury kodu (`DbalBackofficeOrderReader`, `BackofficeOrderListQuery`, migracje
indeksów `ordering_order`, `payment_payment`), `docs/vision.md` („Wymagania niefunkcjonalne”), budżetu W7
w `docs/features/performance-program/plan.md`, specyfikacji generatora `docs/features/demo-data/spec.md` i audytu
`docs/reports/performance-audit-2026-11-25/` (`results/admin/orders-list*.sql`).

## 0. Najpierw rozstrzygnij, co filtrujesz, bo od tego zależy rodzaj weryfikacji

Status płatności można rozumieć na dwa sposoby. Koszt i sposób sprawdzenia są w obu wariantach zupełnie inne:

- **A. Status wyliczany z kolumn `ordering_order`** (`status` new/paid/…, `paid_at`, `refund_*`). Lista już ma filtr
  `status=paid` i indeksy `(status, placed_at DESC, id DESC)` oraz `(status, total_gross, id)`. Jeśli nowy filtr da się
  wyrazić tymi kolumnami, to zmieniasz tylko zapytanie na istniejącym modelu. Wystarcza wtedy **szczebel 1**:
  `EXPLAIN (ANALYZE, BUFFERS)` na danych w skali.
- **B. Status z modułu Payment** (`payment_payment.status`: pending/succeeded/failed/cancelled). Jedno zamówienie może
  mieć kilka płatności, więc trzeba też ustalić, która z nich się liczy (ostatnia? jakakolwiek?). Filtr wymaga
  `EXISTS`/`JOIN` do tabeli innego modułu albo kopii statusu w `ordering_order` (kolumna aktualizowana zdarzeniem
  albo model odczytu). Tu wybierasz model danych, więc potrzebny jest **szczebel 2**: eksperyment na samym
  Postgresie przed implementacją, z wynikiem zapisanym w specyfikacji. To jest też decyzja o granicy modułów
  i persystencji, którą przedstawia się właścicielowi przed kodem.

Dalsza część planu dotyczy obu wariantów. Różnice zaznaczam.

## 1. Lista zapytań do sprawdzenia (macierz kombinacji)

Filtr łączy się z tym, co lista już przyjmuje. Każdą dopuszczoną kombinację trzeba sprawdzić osobno:

- sortowanie: `-placedAt`, `placedAt`, `-total`, `total`;
- z filtrem statusu zamówienia i bez niego;
- z `q` (fraza, indeks trigramowy) i z zakresem `placedFrom`/`placedTo`, które dziś łączą się tylko z sortowaniem po
  dacie (`validateSortWithFilters`);
- z `refund` (indeks częściowy `ordering_order_pending_refund_idx`, własna kolejność);
- z `customerId` (indeks częściowy klienta, dziś łączy się tylko ze statusem);
- strona pierwsza i strona kursorem `after` głęboko w wynikach;
- **zapytanie liczące** (`BoundedCounter`, limit 10 001) dla pierwszej strony. Często ono jest najdroższe.

Najgorszym przypadkiem nie jest wartość częsta, tylko **rzadka** (np. `failed`, `pending`) przy sortowaniu, którego
nie obsługuje indeks złożony. Planer idzie wtedy wstecz po `(placed_at DESC, id DESC)` albo `(total_gross, id)`
i odrzuca wiersze, dopóki nie zbierze 26. Przy 50 mln wierszy i wartości występującej w 0,1% to miliony odczytanych
wierszy. Druga pułapka to licznik dla rzadkiej wartości bez indeksu: nie dojdzie do 10 001, więc przeczyta całą tabelę.

Każda kombinacja, której żaden indeks nie obsługuje, wymaga decyzji: albo indeks, albo odrzucenie jej walidacją
(422 z polskim komunikatem na polu `sort`/filtra, jak dziś przy kwocie z zakresem dat).

## 2. Dane w skali

- Na `make seed` plan niczego nie dowodzi, bo planer na małej tabeli wybiera inny plan.
- Generator ma profil `full` z 50 mln zamówień, ale **nie ma potrzebnego rozkładu**. Według specyfikacji (P8)
  nie tworzy zamówień `new`, a opłacone zamówienie ma jedną płatność `succeeded`. Statusów `pending`, `failed`
  i `cancelled` płatności, czyli właśnie rzadkich wartości z najgorszego przypadku, w danych generatora praktycznie
  nie ma. Ponadto `full` (dziesiątki do setek GB, generowanie godzinami) jest odłożony i nikt go nie zmierzył.
- Dlatego dla 50 mln **uzasadnione są dane syntetyczne** (`generate_series`) w osobnej instancji Postgresa:
  - Szerokość wiersza jak `ordering_order`: przy `medium` tabela ma ok. 439 MB na 1 mln zamówień, czyli ok. 22 GB
    sterty przy 50 mln (szacunek liniowy).
  - Te same indeksy co dziś (12 indeksów, 752 MB na 1 mln, czyli ok. 37 GB przy 50 mln, szacunek) i ten sam
    `shared_buffers` oraz limit pamięci co w chartcie po PERF-1.
  - Rozkład `placed_at` rosnący przez 3 lata z sezonowością, jak w generatorze.
  - Rozkład statusu płatności skośny i skorelowany z czasem, np. `pending` tylko w ostatnich godzinach. Konkretne
    udziały to założenie: zapisz je w raporcie i przetestuj co najmniej wartość częstą, rzadką i bardzo rzadką.
  - W wariancie B także `payment_payment` z kilkoma płatnościami na część zamówień i prawdziwym `order_id`.
- Wynik potwierdź na danych generatora w największym dostępnym profilu. Najpierw sprawdź, czy dane w skali już
  gdzieś leżą (lokalny wolumen `medium`, `server` na worf.pl). Generowanie profilu innego niż `small` oraz każdy
  odczyt albo pomiar na serwerze uzgadniasz z właścicielem. Na serwerze działają tylko cele `infra/k8s/Makefile`
  i tylko po zgodzie, która nazywa operację, host i profil.
- `medium` nie rozstrzyga o 50 mln. Koszt nie rośnie tu liniowo: indeksy przestają się mieścić w pamięci, skan
  w poszukiwaniu rzadkiej wartości i licznik rosną z tabelą. Ekstrapolacja z `medium` nie jest wynikiem.

## 3. Eksperyment albo plan (wykonanie)

1. Przed pomiarem: `docker ps` (także kontenery jednorazowe) i uzgodnienie okna z innymi sesjami na hoście.
   Przebieg spod obciążenia jest tylko porównawczy.
2. Wariant A: dla każdej kombinacji z sekcji 1 `EXPLAIN (ANALYZE, BUFFERS)` dokładnie tego SQL, który składa
   `DbalBackofficeOrderReader`, razem z zapytaniem liczącym. Wzór plików: `results/admin/orders-list*.sql` z audytu
   z 2026-11-25. Dopisz do nich nowe przypadki zamiast pisać nowe narzędzie.
3. Wariant B: te same zapytania w 2–3 modelach, bez kodu aplikacji:
   (i) `EXISTS` do `payment_payment` z indeksem `(status, order_id)` lub podobnym;
   (ii) kolumna statusu płatności w `ordering_order` z indeksami `(payment_status, placed_at DESC, id DESC)`
   i `(payment_status, total_gross, id)`;
   (iii) indeksy częściowe tylko dla rzadkich wartości.
   Porównaj czas, `shared read` w `BUFFERS`, rozmiar indeksu i koszt zapisu.
4. Ścieżka zimna i ciepła osobno. Zimna ma `shared read` w `BUFFERS`, nie same trafienia w cache. Przy 50 mln
   indeksy nie zmieszczą się w `shared_buffers`, więc zimny odczyt jest realnym przypadkiem.
5. Każde zapytanie co najmniej 3 razy, z rozrzutem. Różnica mniejsza niż rozrzut nie jest wynikiem.
6. **Koszt dodatkowego indeksu na zapisie.** `ordering_order` ma już 12 indeksów, a audyt odnotował, że aktualizacje
   nie są HOT. Każdy nowy indeks to kilka GB przy 50 mln (szacunek) i wolniejsze złożenie zamówienia oraz zmiana
   statusu (W6, W11, PERF-8). W wariancie B(ii) każda zmiana statusu płatności staje się aktualizacją zamówienia
   z nowymi wpisami w indeksach. Zmierz czas `INSERT` i `UPDATE` z indeksem i bez niego na tych samych danych.
7. Czas budowy indeksu `CREATE INDEX CONCURRENTLY` na 50 mln wierszy. Migracja musi przeżyć przerwanie: wzór
   `Version20261115130100IndexOrderTotals` usuwa INVALID indeks przed ponowną próbą.

Szczebel 3 (k6 na k3d) nie jest potrzebny, o ile chodzi o jedno zapytanie panelu. Byłby potrzebny, gdyby trzeba było
potwierdzić W7 pod równoległym ruchem albo W11 („praca w panelu” równolegle z zamówieniami). Scenariusza listy
zamówień panelu w `load/` dziś nie ma. W razie potrzeby dopisz go do istniejących skryptów (sesja panelu jest
w `load/lib/admin.js`).

## 4. Kryterium akceptacji

- Budżet W7 (panel: listy, wyszukiwanie, filtry): p50 100 ms, p95 500 ms, maksimum 2000 ms. Obowiązuje wynik na
  `server`, a 50 mln to `full`, więc podaj wynik dla danych, na których powstał.
- Kombinacja, która przekracza 2 s w najgorszym przypadku, nie trafia do PR bez decyzji. Możliwości: indeks, zakaz
  kombinacji walidacją albo zmiana modelu. Niespełniony budżet albo nierozstrzygnięte ryzyko przynosisz właścicielowi
  z liczbami i wariantami. Nie odraczasz go sam.
- Nie piszesz, że filtr działa przy 50 mln, jeśli zmierzyłeś go na danych syntetycznych albo na `medium`. Piszesz,
  na czym i z jakim wynikiem.

## 5. Poza wydajnością (żeby PR przeszedł listę jakości)

- Nowy parametr przyjmowany jako `mixed` i walidowany tak jak `sort`/`refund`. `paymentStatus[]=…`, nieznana wartość
  i niedozwolona kombinacja dają 4xx z polskim komunikatem na polu, nigdy 500.
- Kursor stronicowania z innym filtrem niż strona, na której powstał.
- `make -C apps/api openapi` i `make api-client`, potem wołający spoza wygenerowanego klienta (`git grep` ścieżki
  `/api/v1/admin/orders`).
- TDD dla logiki filtra (walidacja, warunek zapytania).
- Panel: kontrolka z etykietą i klawiaturą, stany loading/empty/error, 375 px. Zmiana filtra w trakcie trwającego
  żądania nie może nadpisać nowszego wyboru.

## 6. Linia w opisie PR

Na przykład: „Wydajność: EXPLAIN (ANALYZE, BUFFERS) N kombinacji filtra na 50 mln wierszy syntetycznych (rozkład …),
potwierdzone na `medium`; najgorszy przypadek X ms zimny / Y ms ciepły, W7 spełnione / niespełnione dla …”. Raport
w `docs/reports/` potrzebny jest tylko przy pomiarze całej ścieżki. Wynik eksperymentu modelu (wariant B) trafia do
specyfikacji funkcji.

## Otwarte decyzje

1. Definicja statusu płatności: wariant A (kolumny zamówienia, czyli w dużej mierze to, co daje już `status=paid`/`new`)
   czy B (status z `payment_payment`). Jeśli B, to także która płatność się liczy i czy kopiować status do Ordering.
   To decyzja DDD dla właściciela.
2. Które kombinacje z sortowaniem po kwocie, frazą, zakresem dat, zwrotami i klientem są dopuszczone, a które
   odrzucone walidacją. Każda dopuszczona to potencjalnie kolejny indeks na 50 mln wierszy.
3. Czy dodatkowe indeksy są akceptowalne kosztem zapisu i dysku na tabeli, która już ma 12 indeksów.
4. Rozkład statusów płatności przyjęty w danych syntetycznych, bo generator go nie ma. Ewentualnie: czy dopisać ten
   rozkład do generatora.
5. Gdzie potwierdzić wynik na danych generatora: lokalny `medium` czy `server`/`full`. Generowanie i serwer wymagają
   zgody właściciela.
