# ASYNC-INDEXING i PERF-6: asynchroniczne indeksowanie, zdarzenia i operacje masowe

Przebudowa synchroniczna indeksu wyszukiwania (`catalog:reindex` bez `--async`) to jedna pętla w jednym procesie. Na
serwerze demo (profil `server`, 10 mln produktów, pomiar z 2026-11-26) szła z tempem około 391 dokumentów/s, czyli około
7 godzin; przy 1 mln produktów około 880 dokumentów/s. Tryb asynchroniczny (`--async`) przenosi indeksowanie na kolejkę
Symfony Messenger (RabbitMQ): przebudowę dzieli na paczki o konfigurowalnym rozmiarze, które obsługuje dowolna liczba
workerów równolegle, a alias przełącza dopiero po ostatniej udanej paczce.

Status: **zaimplementowana** (zadania 2–6, PR #988). Pomiar przebudowy asynchronicznej przy 4 replikach na worf.pl:
`docs/reports/async-indexing-server-2026-11-29.md`; porównanie 1, 2 i 4 replik na lokalnym profilu `server` to zadanie
PERF-6-1. D1–D5 zaakceptowane pod warunkami: rozwiązanie jest możliwie proste, tryb synchroniczny i asynchroniczny
dzielą logikę indeksowania, a logika domenowa Catalog nie trafia do `Shared`. Wszystko do sekcji „PERF-6” opisuje stan
obecny. Sekcja „PERF-6” jest **częściowo zrealizowana**: działają wsadowe odświeżanie produktów po zmianie ceny i stanu,
partia reindeksu kategorii jednym `_bulk` oraz osobne workery relaya outboxa, zdarzeń i e-maili (#1149, #1150).
Pozostałe decyzje i podsekcje są projektem bez implementacji, oznaczonym w miejscu „Niezrealizowane”. Kierunek i D6,
D7, D9, D11–D14 zaakceptowane (2026-11-29); D8, D10 i D15 nie mają ostatecznej akceptacji.

Zakres: `apps/api` (Catalog, cienka warstwa w Shared), `infra/docker-compose.yml`, `infra/k8s`, `apps/api/bin/generate-demo`,
`docs/features/search/spec.md`, `docs/features/demo-scale/spec.md`, `apps/api/CLAUDE.md`.

## Cel i zakres

- Wiadomość `IndexDocuments` niesie klucz typu dokumentu i listę identyfikatorów (najwyżej tyle, ile wynosi rozmiar
  paczki). Handler wczytuje dane z bazy, buduje dokumenty i zapisuje je jednym bulkiem do Elasticsearcha.
- Rozmiar paczki (liczba elementów w jednej wiadomości) jest konfigurowalny: domyślnie ze zmiennej środowiskowej,
  nadpisywany opcją komendy.
- Osobny transport `indexing` (RabbitMQ) i osobny worker, skalowany niezależnie od `worker` i workerów komend.
- Pełna przebudowa jako przebieg (`SearchRebuildRun`): producent dzieli identyfikatory na paczki i rozsyła je, rejestr
  przebiegu liczy paczki, a alias zmienia się atomowo dopiero po ostatniej udanej paczce. Błąd paczki nie przełącza
  aliasu.
- Pominięcie outboxa: paczki przebiegu idą wprost do RabbitMQ (zob. D2). Jedyna wiadomość przebiegu, która nie może zginąć
  (finalizacja), idzie istniejącym transportem transakcyjnym (zob. „Finalizacja”: transport `indexing_finalize`).
- Poza zakresem: zmiana tego, co jest w dokumencie, zapytań, shardów, ustawień Elasticsearcha i pamięci Postgresa
  (jeśli pomiar wskaże je jako wąskie gardło, to osobne zadanie), indeksowanie pojedynczych zmian produktu (zostaje
  przez zdarzenia i outbox, `docs/features/search/spec.md`, „Wyzwalacze”), przebudowa online (dziś zapis pojedynczy idzie do aliasu i do aliasu przebudowy, więc zmiana produktu, ceny albo stanu
  w trakcie budowy trafia do nowego indeksu: `docs/features/search/spec.md`, „Zapisy w trakcie przebudowy”; produkt
  nie da się utworzyć w trakcie przebudowy, 409 `search-rebuild-running`; tworzenie bez odmowy: #979), nowy framework pomiarowy (pomiar: Grafana, logi i istniejące narzędzia).

## Stan wyjściowy (do zachowania albo zmiany)

- `ProductSearchIndexRebuilder::rebuild` bierze blokadę `SearchIndexRebuildLock` (znika z procesem), tworzy nowy indeks,
  wypełnia go pętlą po kursorze `afterId` (`ProductSearchSource::page`, fakty ofert `ProductOfferFacts::of`, bulk
  `SearchIndexMaintenance::write`), woła `verify` i `activate` jednym żądaniem, usuwa poprzedni indeks.
- Wzorzec asynchronicznych paczek już istnieje: łańcuch `ReindexCategoryBatch` na transporcie `jobs` z rejestrem
  `CategoryReindexRun` (`apps/api/CLAUDE.md`, „Wzorzec łańcucha partii”). Jest to łańcuch **szeregowy** (następna partia
  powstaje dopiero po poprzedniej), więc nie daje równoległości; nowa funkcja potrzebuje wachlarza (fan-out), a nie
  łańcucha.
- Przyczyna tempa 391 dokumentów/s nie jest ustalona. Hipotezy: odczyt produktów (`page`), doliczanie ofert
  (`ProductOfferFacts::of`, wywołanie przez `query.bus`), zapis do Elasticsearcha (w pomiarze bazowym: 4 shardy, heap 2 GiB), pamięć
  Postgresa (2 GiB, ustawienia domyślne). Równoległość pomoże tylko w tej części, która się skaluje na dodatkowe procesy
  (zob. „Skala” i kryterium 12); specyfikacja nie obiecuje żadnego tempa.

## Decyzje (zaakceptowane z warunkami)

D1–D5 zaakceptowane w rekomendowanym wariancie (opcje alternatywne zostają jako uzasadnienie).

### D1. Klucz typu dokumentu zamiast nazwy klasy encji

- (a) **Klucz zarejestrowany w kodzie, np. `product` (rekomendacja).** Wiadomość niesie `documentType: 'product'`.
  Rejestr (`DocumentIndexers`, tagowane usługi) mapuje klucz na implementację. Powody: wiadomość z nazwą klasy
  w kolejce wiąże format wiadomości z nazwą klasy (zmiana nazwy lub przeniesienie klasy psuje wiadomości w kolejce),
  łamie granice contextów (Deptrac: wiadomość i handler ogólny musiałyby znać klasę encji albo rekord ORM innego
  modułu), a klucz z kolejki wskazujący dowolną klasę to wektor ataku (nieznany klucz = odrzucenie, nie
  instancjonowanie). Rekord ORM nie jest dokumentem: to, co indeksujemy, to dokument zbudowany z kilku źródeł
  (produkt, warianty, oferta).
- (b) Pełna nazwa klasy encji w wiadomości: bez rejestru, ale z wadami wyżej; wymagałaby jeszcze listy dozwolonych klas.

Użytkownik mówił o „klasie entity”; klucz `product` jest propozycją, jeszcze niepotwierdzoną.

### D2. Zakres pominięcia outboxa

- (a) **Tylko pełna przebudowa (rekomendacja).** Wiadomości `IndexDocuments` przebiegu idą wprost na transport AMQP
  `indexing`. Przebieg jest powtarzalny: utrata wiadomości (np. utrata kolejki przez broker) zostawia przebieg
  niedokończony, wykrywany po czasie (zob. „Scenariusze błędów”), a `catalog:reindex` zaczyna od nowa. Zmiany
  pojedynczych produktów zostają przez outbox (`DomainEvent`, gwarancja transakcyjna: zmiana i zdarzenie w jednej
  transakcji), bo ich nie da się odtworzyć bez pełnej przebudowy.
- (b) Opcja pominięcia outboxa także dla wiadomości wysyłanych z transakcji domenowej: zysk niewielki (zdarzenia
  produktu są pojedyncze), a koszt to utrata gwarancji, że zmiana i jej indeksowanie są zatwierdzane razem.

W obu wariantach wiadomość `IndexDocuments` nie jest `DomainEvent`, więc nie trafia do routingu `outbox`; różnica to
tylko to, kto ją tworzy.

### D3. Zakres mechanizmu

- (a) **Ogólny mechanizm, jedna implementacja: `product` (rekomendacja).** Wiadomość, rejestr i handler są ogólne (klucz
  typu), ale w tym epiku rejestrujemy tylko `product`; przebieg i rejestr przebiegów są przez to z góry podzielone na
  część ogólną (paczki, kolejka, worker) i część produktową (źródło danych, dokument, indeks). Kategorie, klienci
  i zamówienia panelu nie mają dziś osobnego indeksu Elasticsearcha ani problemu skali, więc dla nich nic nie robimy.
- (b) Tylko produkty, bez rejestru: najmniej kodu, ale dodanie drugiego typu zmieniałoby wiadomość i handler.
- (c) Ogólny mechanizm i od razu drugi typ (kategorie albo inne): kosztuje rozszerzenie bez uzasadnienia pomiarem.

### D4. Domyślny tryb komendy

- (a) **`catalog:reindex` zostaje synchroniczny; asynchroniczny wybiera `--async` (rekomendacja).** Testy, `make seed`
  w compose i lokalna praca nie wymagają workera `indexing`. `bin/generate-demo` i `make -C infra/k8s reindex` wołają
  `--async --wait` (zob. „Integracje”).
- (b) Domyślnie asynchroniczny: jeden tryb, ale komenda bez workera zawiesza się albo wymaga flagi `--sync` wszędzie,
  gdzie dziś działa.

### D5. Granice modułów

W `Shared\Infrastructure\Indexing` tylko cienka, ogólna warstwa: wiadomość `IndexDocuments`, port `DocumentIndexer`
(tag z interfejsu) i `IndexDocumentsHandler`, który jest zarazem rejestrem typów: wybiera indeksator po kluczu i oddaje mu
wiadomość, a nieznany klucz to `UnknownDocumentType` jako błąd trwały. Wszystko, co jest wiedzą o indeksie
wyszukiwania i produkcie, zostaje w Catalog: dokument, budowanie dokumentu, zapis, przebieg przebudowy
(`SearchRebuildRun`), jego rejestr w Postgresie, finalizacja i przełączenie aliasu. `Shared` nie zna Elasticsearcha,
produktu ani przebiegu; implementacja `DocumentIndexer` dla klucza `product` jest w Catalog i sama rozlicza paczkę
w rejestrze przebiegu. Deptrac: `Catalog_Infrastructure` (albo Application) zależy od `Shared`, nie odwrotnie. Projekt ma
przejść reguły bez edycji `deptrac.yaml`; gdy się nie da, zadanie wraca do użytkownika.

### Wspólna logika trybów

Tryb synchroniczny i asynchroniczny używają tego samego kodu zapisu i przełączenia; asynchroniczność zmienia tylko to, kto
woła go i kiedy:

- `ProductBatchIndexer::write(string $index, list<ProductSearchSnapshot>, int $version): int` (Catalog Application): fakty ofert
  (`ProductOfferFacts::of`), wersja dokumentu (czas przed odczytem), budowa dokumentów, zapis jednym bulkiem
  i sprawdzenie `allIndexed()` (błąd, gdy cokolwiek się nie zapisało). To dzisiejsza treść pętli `fill`; `fill` woła ją
  na stronie z `page`, handler paczki woła ją na wyniku `findMany(ids)`.
- **Wersja dokumentu jest wyznaczana przed odczytem.** Dziś `fill` bierze `ProductIndexing::version($clock->now())` przed
  `page`, a wersja przechodzi do `builder->build`. Po wydzieleniu `write` dostaje już odczytane migawki, więc nie może sam
  brać czasu (wersja z chwili po odczycie złamałaby regułę z `ProductIndexing`: odczyt rozpoczęty później widzi co najmniej
  te same dane). Dlatego `write(string $index, list<ProductSearchSnapshot> $snapshots, int $version)` **przyjmuje wersję od
  wołającego**, a ten bierze ją bezpośrednio przed odczytem (`fill` przed `page`, handler paczki przed `findMany`);
  zapisywany jest czas przed odczytem migawek, a fakty ofert czyta `write` po nim. Test porządku: zegar sztuczny, odczyt
  i zapis zapisują kolejność wywołań, wersja dokumentu równa czasowi sprzed `page`/`findMany`, także po ponowieniu paczki
  (nowa wersja przy każdej obsłudze).
- `SearchIndexSwitch` (Catalog Application): `verify`, `activate`, usunięcie poprzedniego indeksu i zbudowanie
  `RebuildReport`, wydzielone z `replaceIndex`; woła je `ProductSearchIndexRebuilder` (synchronicznie) i finalizacja
  przebiegu (zob. niżej, z etapami wznawialnymi).

## Rozwiązanie

### Wiadomość i rejestr typów

```
IndexDocuments {
    documentType: string       // klucz z rejestru, np. "product"
    ids: list<string>          // 1..N identyfikatorów (UUID dla `product`), N = rozmiar paczki
    runId: string              // przebieg, do którego należy paczka
    batch: int                 // numer paczki w przebiegu (0..total-1)
}
```

- Wiadomość niesie tylko klucz, identyfikatory i przebieg; nie niesie nazwy indeksu. Indeks docelowy (`target_index`) handler
  czyta z wiersza przebiegu, więc spreparowana wiadomość nie wskaże aliasu ani cudzego indeksu. Nie ma wiadomości paczki bez
  przebiegu: pojedyncze zmiany produktu zostają przy `ProductIndexing` i zdarzeniach (`docs/features/search/spec.md`).
- Dane dokumentu czyta handler z bazy w chwili obsługi, nigdy z wiadomości, więc powtórzenie i spóźnienie nie zapisują
  nieaktualnych danych.
- `DocumentIndexer`: `type(): string` i `index(IndexDocuments): void`. Rejestr rzuca `UnknownDocumentType` dla klucza
  spoza listy (błąd trwały, `UnrecoverableMessageHandlingException`, od razu `failed`).
- `ProductDocumentIndexer` (Catalog): odrzuca wiadomość ze złym UUID, pustą listą i listą dłuższą niż 5000
  (błąd trwały); czyta przebieg (bez blokady) i kończy bez zapisu, gdy go nie ma albo nie jest `producing`/`running`
  (zob. niżej); wczytuje migawki jednym zapytaniem (`ProductSearchSource::findMany`, ta sama definicja zapytania co `page`
  i `find`), woła `ProductBatchIndexer::write(target_index, …)` i rozlicza paczkę w rejestrze. Rozmiar wiadomości: UUID
  to 36 znaków, paczka 500 to około 20 KB, 5000 około 200 KB.

### Rozmiar paczki

- Zmienna środowiskowa `SEARCH_INDEX_BATCH_SIZE` (parametr `app.search.indexing_batch_size`, domyślnie 500, jak dzisiejszy
  `app.search.batch_size`), dostępna dla wszystkich kontenerów z kodem API (compose, chart). Wartość spoza `1..5000` kończy
  start komendy błędem z nazwą zmiennej (jak `SEARCH_REFRESH_INTERVAL`).
- Opcja `--batch-size` komendy nadpisuje domyślną dla jednego przebiegu i jest zapisana w przebiegu; zmiana zmiennej
  w trakcie przebiegu go nie zmienia. Ten sam parametr i ten sam zakres obowiązują przebudowę synchroniczną.
- To liczba elementów jednej **wiadomości**; jedna wiadomość to jeden bulk do Elasticsearcha. Podział na mniejsze bulki
  w ramach wiadomości jest poza zakresem, dopóki pomiar go nie uzasadni.

### Szyna, transport i worker `indexing`

- **Szyna bez transakcji.** `command.bus` ma middleware `doctrine_transaction` (`config/packages/messenger.yaml`), więc
  handler na niej trzyma otwartą transakcję przez cały zapis do Elasticsearchu. Handler paczki i finalizacji (operacje na
  ES trwają sekundy do minut) nie może na niej działać. Nowa szyna `indexing.bus` ma tylko `CorrelationIdMiddleware`
  (bez `doctrine_transaction`), jak szyny `query.bus` i `event.bus`, i obsługuje `IndexDocuments` oraz
  `FinalizeSearchRebuild`. Rozliczenie paczki w rejestrze i przejścia stanu przebiegu to krótkie transakcje
  (zob. niżej), wykonywane przez komendy na `command.bus` wołane z handlera, już poza operacją na ES, albo jawną transakcją
  DBAL; wybór (komenda czy transakcja DBAL) zapada w zadaniu 3 według tego, co prostsze w teście.
- Transport AMQP `indexing` (kolejka trwała, publikacja z potwierdzeniem `confirm_timeout`, obowiązkowy routing przez
  `RoutedAmqpTransport` jak `events`), serializer `messenger.transport.symfony_serializer`. Ponowienia paczki: błąd
  przejściowy ES albo ofert (`SearchUnavailable`, `OfferFactsUnavailable`) ponawia transport (5 prób po 1, 3, 9, 27 i 81 s),
  potem `failed`. Błąd trwały (`SearchIndexError`, w tym nie zapisany dokument z bulka, nieznany typ, zła wiadomość) idzie od
  razu do `failed`. Routing: `IndexDocuments: indexing` (nie `DomainEvent`, więc poza outboxem).
- Worker `worker-indexing` z tego samego obrazu (compose i chart): `messenger:consume indexing --time-limit=86400
  --memory-limit=...`, `prefetch_count` 1. Liczba replik przy założeniu Deploymentu i między przebudowami to
  `workers.indexing.replicas` chartu (prod 2). Job `make -C infra/k8s reindex` skaluje Deployment na czas pełnej przebudowy:
  kontener init `indexing-scale-up` ustawia `workers.indexing.rebuildReplicas` (prod 12, najwyżej `maxReplicas`), a natywny
  sidecar `indexing-scale-back`, uruchomiony przed nim, w `preStop` przywraca `workers.indexing.replicas`, gdy pod Joba kończy
  się w dowolny sposób (przebieg udany albo nieudany, `activeDeadlineSeconds`, usunięty Job). Tylko te dwa kontenery mają
  token konta `shop-indexing-scale`, które może czytać i skalować wyłącznie `worker-indexing`. Utrata węzła w trakcie
  przebudowy zostawia repliki przebudowy: przywraca je `indexing-scale`. Decyzja właściciela z 2026-12-07: 2 repliki na co
  dzień, domyślnie 12 na czas pełnej przebudowy (konfigurowalne), automatyczny powrót do 2 po końcu albo błędzie,
  natywnymi mechanizmami Kubernetesa. Budżet węzła sprawdzają testy dla 12 replik we wszystkich scenariuszach poza
  wdrożeniem: wdrożenie w trakcie pełnej przebudowy przy największej równoległości nie jest wymagane. Na serwerze liczbę replik zmienia w każdej chwili, także w trakcie przebudowy,
  `make -C infra/k8s indexing-scale REPLICAS=<n>` do `workers.indexing.maxReplicas` (adnotacja `shop/max-replicas`; koniec Joba przebudowy i tak przywraca `workers.indexing.replicas`), a Argo CD tych replik nie
  przywraca (`ignoreDifferences` w `infra/k8s/argocd/apps/shop.yaml`). Wdrożenie, które obniża maksimum albo budżet
  workera, poprzedza zmniejszenie replik; `indexing-scale` po skalowaniu czyta maksimum ponownie, `make status` pokazuje
  `worker-indexing: <repliki>/<maksimum>`, a repliki ponad maksimum zgłasza alert `IndexingReplicasAboveMaximum`. Worker nie
  obsługuje `outbox`, `events` ani transportów Postgresa, więc długa kolejka przebudowy nie opóźnia zdarzeń sklepu
  (webhooków, wygaszania zamówień). Każdy transport poza `failed` ma konsumenta (test chartu); nowy transport i worker trafiają
  do compose i chartu w tym samym PR co definicja transportu w `messenger.yaml` (`infra/k8s/CLAUDE.md`): transporty
  `indexing` i `indexing_finalize`, szyna `indexing.bus`, usługa `worker-indexing` (compose i chart), zmienna
  `SEARCH_INDEX_BATCH_SIZE`, `redeliver_timeout` i test chartu „każdy transport ma konsumenta” (zadanie 2).
- `FinalizeSearchRebuild` idzie własnym transportem Doctrine `indexing_finalize` (Postgres, ta sama baza, `redeliver_timeout`
  ponad najdłuższy etap finalizacji, np. 3600 s; ponowienia 1, 3, 9, 27, 81 s, potem `failed`), konsumowanym przez
  `worker-indexing` (`messenger:consume indexing_finalize indexing`, finalizacja pierwsza). **Nie** idzie przez `jobs`:
  `worker-jobs` obsługuje łańcuchy partii, więc finalizacja
  (`verify` z `refresh` i liczeniem dokumentów oraz usunięcie indeksu 10 mln dokumentów trwają minuty, a przy błędach dłużej)
  wstrzymałaby reindeks kategorii, eksporty i importy. Na `worker-indexing` finalizacja
  nie blokuje niczego poza paczkami tej samej przebudowy, które w tym czasie już się skończyły. Obsługuje ją handler
  na `indexing.bus`: `DbalSearchRebuildRuns` wysyła ją przez `indexing.bus` w jawnej transakcji DBAL przejścia do
  `finalizing`; transport Doctrine zapisuje wiersz na tym samym połączeniu, więc wiadomość istnieje dokładnie wtedy, gdy
  przejście jest zatwierdzone, a `BusNameStamp('indexing.bus')` kieruje ją u workera na szynę bez transakcji
  (`FinalizationTransactionTest`).

### Przebieg (`SearchRebuildRun`) i rejestr

Tabela `catalog_search_rebuild_run` (jeden wiersz na przebieg) i `catalog_search_rebuild_batch` (jeden wiersz na paczkę
wysłaną przez producenta, klucz główny `(run_id, batch)`: `ids_hash` to SHA-256 identyfikatorów paczki złączonych
przecinkami, `documents` jest puste do rozliczenia). Producent zapisuje wiersz paczki przed jej wysłaniem. Przebieg nie ma agregatu ORM: stan i przejścia zmienia `DbalSearchRebuildRuns`
warunkowymi `UPDATE` (rekordy tylko definiują schemat), statusy są w `SearchRebuildStatus`. Przebieg aktywny to wiersz bez
`finished_at` (ustawiany przy statusie końcowym); unikalny indeks częściowy na `document_type` `WHERE finished_at IS NULL`:

| Pole przebiegu | Znaczenie |
|---|---|
| `id`, `document_type` | UUID i klucz typu |
| `status` | `producing`, `running`, `finalizing`, `verified`, `activating`, `activated`, `succeeded`, `failed`, `aborted` |
| `target_index`, `previous_index` | budowany indeks i ten, na który wskazywał alias na początku |
| `batch_size`, `total_batches` | rozmiar paczki i liczba paczek (`null`, dopóki producent nie skończy) |
| `done_batches`, `documents` | liczniki zaktualizowane razem z wierszem paczki |
| `started_at`, `heartbeat_at`, `finished_at`, `failure` | czasy i tekst pierwszego błędu trwałego |

**Wzajemne wykluczanie.** Wszystkie operacje na indeksie (przebudowa synchroniczna, asynchroniczna, `setup`, `reset`
w `DbalCatalogReset`) wykluczają się wzajemnie jedną regułą:

- Każda z nich najpierw bierze dzisiejszą blokadę doradczą Postgresa `SearchIndexRebuildLock` (`pg_try_advisory_lock`,
  znika z procesem), a potem sprawdza, że nie ma aktywnego przebiegu (status inny niż `succeeded`, `failed`, `aborted`).
  Aktywny przebieg to odmowa z jego identyfikatorem. Operacja synchroniczna trzyma blokadę przez całą pracę.
- Start przebiegu asynchronicznego robi to samo, w tej samej kolejności, **zakłada wiersz przebiegu** (`producing`)
  i dopiero wtedy zwalnia blokadę. Unikalny indeks częściowy „jeden aktywny przebieg na typ” jest dodatkowym zabezpieczeniem
  na poziomie bazy.
- Dowód wzajemnego wykluczenia: sprawdzenie „brak aktywnego przebiegu” i założenie wiersza dzieją się pod blokadą, więc
  operacja synchroniczna widzi albo wiersz (odmawia), albo, przy zajętej blokadzie, odmowa blokady; start asynchroniczny przy
  trwającej operacji synchronicznej nie dostaje blokady (odmowa), a po jej końcu widzi stan indeksu po niej. Nie ma kolejności,
  w której obie ruszają.
- `reset` i przebudowa synchroniczna odmawiają również podczas finalizacji (status `finalizing`…`activated` jest
  aktywny), więc nie ścigają się z `activate` ani `deleteIndex`. `setup` (Job `migrate` każdego wdrożenia) przy zajętej
  blokadzie rozstrzyga po aktywnym przebiegu, nie po aliasie przebudowy:
  - aktywny przebieg, którego indeks docelowy ma definicję i wersję formatu dokumentu tego kodu (`isCurrent`), i alias na
    dokładnie jednym indeksie: sukces bez żadnej zmiany i bez sprawdzeń definicji aktywnego indeksu. Wdrożenie zgodne
    przechodzi, a przebieg trwa dalej na nowych podach `worker-indexing`;
  - aktywny przebieg, którego indeksu docelowego ten kod nie potwierdza (inna definicja, inna wersja formatu albo indeksu
    już nie ma): odmowa (kod 1, bez zmian). Job `migrate` jest w fali 0, więc Argo CD nie uruchamia żadnego poda nowej
    wersji, a przebieg kończy stara wersja. Wdrożenie niezgodne wymaga wcześniejszego końca przebiegu albo jego przerwania
    (`catalog:reindex:abort`), potem ponowienia Joba (`make -C infra/k8s rerun JOB=migrate-…`);
  - blokada bez aktywnego przebiegu (przebudowa, która właśnie startuje, zanim zapisze przebieg, a może zanim założy indeks
    i alias przebudowy; przebudowa synchroniczna; inny `setup`; tworzenie produktu): nic nie potwierdza, jaki indeks
    zapisze przebudowa, więc to odmowa, a Job ponawia pod (`backoffLimit`);
  - brak aliasu, alias na innej liczbie indeksów niż jeden i `--recreate`: odmowa.
  Wdrożenie, które restartuje Elasticsearch, może wyczerpać ponowienia paczek i zakończyć przebieg błędem (alias bez zmian,
  przebudowę się ponawia).
- Ograniczenie kolejności: Job `migrate` uruchamia migracje Doctrine przed `setup`, a odwrotna kolejność nie działa na
  pustej bazie (blokada czyta tabelę przebiegów). Przy odmowie wdrożenia niezgodnego schemat nowej wersji jest już w bazie,
  a stara wersja działa na nim do ponowienia Joba. Migracja wdrażana w trakcie przebudowy musi więc działać ze starą
  wersją aplikacji (tylko dodaje: nowa tabela, kolumna z wartością domyślną albo dopuszczająca `NULL`). Migracja, której
  stara wersja nie obsłuży (usunięcie albo zmiana nazwy kolumny, nowa kolumna `NOT NULL` bez wartości domyślnej), czeka na
  koniec przebiegu.
- Nowej przebudowy nie uruchamia się w trakcie wdrożenia (od startu Joba `migrate` do gotowości wszystkich podów nowej
  rewizji): przebieg założony między `setup` a podmianą podów mógłby napisać stary kod. Zasadę egzekwuje runbook, nie
  kod; gdyby przebieg mimo to powstał, paczka i finalizacja innej wersji kończą go błędem.

**Wersja formatu dokumentu.** `ProductIndexDefinition::DOCUMENT_VERSION` (inna rzecz niż pole `version` dokumentu, czas
odczytu) to wersja treści dokumentu, której mapping nie pokazuje (pole, token, wartość pochodna z
`ProductDocumentBuilder` i `ProductIndexDefinition::source()`). Każdą jej zmianę wymusza test wzorcowy
`ProductDocumentVersionTest`: przypięty `_source` produktu wzorcowego w `golden/product-document-v<wersja>.json`
i skróty plików wydanych wersji (pliku wydanej wersji się nie edytuje). Indeks niesie ją w `_meta.document_version` obok
`_meta.definition_hash`; nie wchodzi do skrótu, a indeks bez tego pola (założony, zanim powstało) ma wersję 1, więc dla
kodu w wersji 2 nie jest bieżący: `setup` zgłasza go jako nieaktualny, a przebieg na nim kończy się jak na indeksie innej
wersji. Indeks jest bieżący, gdy skrót i wersja są równe wartościom kodu (`isCurrent`). Wersja 2 to pola listy
produktów panelu (`name_order`, `updated_at`, `has_images`, `product_version`). Wzorzec przypina to, co Elasticsearch
przechowuje w `_source`, czyli dokument z `source()` bez pól z `_source.excludes` mapowania (`name_order` jest tylko
w doc values i ma własne testy). Sprawdzają to:
- `setup` przy aktywnym przebiegu (wyżej): wdrożenie, które nie potwierdza indeksu przebiegu, odmawia, więc kod innej
  wersji nie pracuje obok przebiegu;
- paczka, przed zapisem: indeks docelowy przebiegu innej wersji kończy przebieg `failed` (warunkowo, tylko z `producing`
  albo `running`) i usuwa indeks, bez zapisu i bez rozliczenia;
- finalizacja w `finalizing`: `verify` odrzuca indeks innej wersji, przebieg `failed`, indeks usunięty, alias bez zmian;
- finalizacja wznowiona w `verified` albo `activating` (wdrożenie między etapami): przed przełączeniem aliasu indeks
  docelowy jest czytany ponownie; inna wersja kończy przebieg `failed` (warunkowo, z etapu odczytanego), alias bez zmian
  i oba indeksy zostają: równoległy handler wersji indeksu mógł właśnie przełączyć alias, więc indeksu docelowego się nie
  usuwa (`setup` wypisuje go jako osierocony i zdejmuje z niego alias przebudowy). Gdy alias jest już na indeksie
  docelowym, przebieg idzie dalej do `succeeded` bez względu na wersję: indeksu, na który przełączono alias, nic nie
  oznacza jako nieudanego ani nie usuwa;
- `setup` pod blokadą zgłasza aktywny indeks innej wersji jako nieaktualny.
Zapis pojedynczy (produkt, cena, stan magazynowy, reindeks kategorii) nie sprawdza wersji i nie robi żadnego żądania poza
`_bulk`: obok przebiegu pracuje tylko kod zgodny (odmowa `setup`), a dokument zapisany przez alias przebudowy do indeksu
innej wersji trafia do indeksu, którego przebieg nigdy nie aktywuje. Zapisy nie czekają na przebudowę i z tego powodu nie
trafiają do `failed`. Osierocony alias przebudowy (przebieg zakończony bez jego zdjęcia) zdejmuje `setup` pod blokadą.
Wyścigi: mapping indeksu się nie zmienia, więc sprawdzenie i zapis porównują dwie stałe; paczka sprawdza przed zapisem,
a finalizacja przed przełączeniem aliasu, które oczekuje poprzedniego indeksu. Sprawdzenia nie ma tylko kod sprzed tego
mechanizmu, więc wdrożenie, które go wprowadza razem z wersją 2, nie jest przed przebiegiem trwającym w jego czasie
chronione: nowej przebudowy w czasie wdrożenia się nie uruchamia (wyżej).

**Rozliczenie paczki** (po udanym zapisie do ES, jedna krótka transakcja, bez operacji na ES w środku):

1. `UPDATE` przebiegu: `done_batches = done_batches + 1`, `documents = documents + :n`, `heartbeat_at = now()`, warunek
   `status IN ('producing','running')`; 0 wierszy kończy rozliczenie bez skutku.
2. `UPDATE` wiersza paczki: `documents = :n` z warunkiem `ids_hash` równym odciskowi identyfikatorów wiadomości
   i `documents IS NULL`. 0 wierszy: paczka już rozliczona (ten sam odcisk) kończy rozliczenie bez skutku, a paczka,
   której producent nie wysłał (nieznany numer albo inne identyfikatory, np. poprawny UUID nieistniejącego produktu),
   wycofuje transakcję i trafia od razu do `failed` (`ForeignRebuildBatch`); prawdziwa paczka o tym numerze rozlicza się
   nadal.
3. Jeśli po zmianie `total_batches IS NOT NULL AND done_batches = total_batches` i status `running`, ta sama transakcja
   przestawia `running → finalizing` warunkowym `UPDATE` (`WHERE status = 'running'`) i wysyła `FinalizeSearchRebuild`
   transportem `indexing_finalize`. Wiersz przebiegu jest blokowany przez `UPDATE` (blokada wiersza do końca transakcji), więc współbieżne
   rozliczenia paczek ustawiają się w kolejce; dokładnie jedno widzi komplet. Nie ma `count(*)` po tabeli paczek: licznik
   jest kolumną, więc koszt rozliczenia nie zależy od liczby paczek.

   Koszt: jedna blokada krótkiego wiersza na paczkę (20 000 aktualizacji jednego wiersza przy 10 mln i paczce 500, w skali
   godzin) i `heartbeat_at` w tym samym `UPDATE`, więc nie ma osobnych zapisów heartbeatu z paczek. Wiersz może puchnąć
   od martwych krotek; autovacuum je odzyskuje, a pomiar w zadaniu 4 sprawdza, że rozliczenie nie jest wąskim gardłem.

**Producent kończy po części paczek lub po wszystkich.** Producent czyta same identyfikatory po kursorze i wysyła paczki.
`total_batches` jest nieznane do końca produkcji, więc komplet może pojawić się u któregokolwiek z dwóch uczestników:

- ostatnia rozliczona paczka widzi `total_batches IS NULL` i nic nie robi (krok 3 się nie spełnia);
- producent po wysłaniu ostatniej paczki wykonuje jedną transakcję: blokuje wiersz przebiegu, ustawia `total_batches`
  i `status = 'running'` (warunek `status = 'producing'`), a jeśli `done_batches = total_batches`, od razu przestawia na
  `finalizing` i wysyła `FinalizeSearchRebuild`.

Oba warunki sprawdzane są pod blokadą wiersza przebiegu, więc zawsze dokładnie jeden z nich zauważa komplet, bez względu na
kolejność. Pusty katalog to `total_batches = 0`, `done_batches = 0`: producent od razu przechodzi do finalizacji z 0
dokumentów (indeks pusty, alias przełączony, jak dziś). Producent wysyła paczki bez transakcji z rozliczeniem, więc paczka może
zakończyć się przed końcem produkcji; to ścieżka opisana wyżej.

### Finalizacja i jej wznawianie

Handler `FinalizeSearchRebuild` (na `indexing.bus`, bez transakcji wokół ES) przechodzi przez etapy; po każdym zapisuje status
krótką transakcją, a każdy etap jest idempotentny, więc ponowienie wiadomości (transport `indexing_finalize`; po `failed`
`app:messaging:failed-retry`) albo restart workera wznawia od zapisanego etapu:

| Status przy starcie | Co robi | Stan po awarii w tym miejscu |
|---|---|---|
| `finalizing` | porównuje `documents` z liczbą produktów katalogu (`SELECT count(*)`: w trakcie przebiegu blokada odmawia tworzenia produktów, a usuwania produktów nie ma), potem `verify(target, liczba produktów)` (przywraca `refresh_interval`, `refresh`, zdrowie, liczbę dokumentów, skrót definicji i wersję formatu dokumentu; idempotentne), potem status `verified` | powtórzony `verify`; niepowodzenie weryfikacji to `failed`, nowy indeks usunięty (nie wskazuje go alias), alias bez zmian |
| `verified` | status `activating` (zapis przed wysłaniem żądania) | bez zmiany aliasu |
| `activating` | czyta `activeIndex()`. Równy `previous_index`: woła `activate(target, previous)` (jedno atomowe żądanie), potem czyta alias; nadal `previous_index` (przełączenie odrzucone albo niewysłane): błąd przejściowy, ponowienie etapu, nowy indeks zostaje. Równy `target_index`: alias już przełączony (żądanie zdążyło przed awarią albo zrobił to drugi handler). Inny: `failed`, oba indeksy zachowane, kod wyjścia 2. Nieczytelny: błąd przejściowy, ponowienie wiadomości od tego etapu | `activate` powtórzony nie przełączy dwa razy: oczekuje poprzedniego indeksu |
| `activated` (alias na `target`) | `deleteIndex(previous)`, potem `succeeded`. Błąd usunięcia to ostrzeżenie (indeks osierocony), przebieg i tak `succeeded`, jak dziś | powtórzone usunięcie; brak indeksu (404) liczy się w `deleteIndex` jako usunięty |
| `succeeded`, `failed`, `aborted` | koniec bez skutku | — |

**Dwie wiadomości finalizacji naraz.** Zdarza się to przy zwykłym użyciu: `redeliver_timeout` minął, a pierwszy handler
jeszcze pracuje (długi `verify` albo usuwanie dużego indeksu), albo wiadomość ponowiono ręcznie. Rozwiązanie bez dzierżawy
i bez blokady trzymanej podczas operacji na ES:

- każdy etap jest idempotentny (`verify`, `deleteIndex` z 404 jako sukcesem), a `activate(target, previous)` jest jednym
  atomowym żądaniem z oczekiwanym poprzednim indeksem, po którym zawsze następuje odczyt aliasu: odczyt równy `target`
  to sukces niezależnie od tego, które z dwóch żądań go wykonało;
- **każde przejście statusu to warunkowy `UPDATE … WHERE status = :widziany`**, także przejścia do `failed`: handler, który
  przegrał, zmienia 0 wierszy i kończy się bez skutku (albo przechodzi dalej od aktualnego statusu), więc spóźniony
  handler nie nadpisze `succeeded` przez `failed` ani nie cofnie statusu;
- dwa handlery mogą więc wykonać ten sam etap dwa razy (zbędna praca, nie błąd), ale nigdy nie przełączą aliasu dwa razy
  ani nie zakończą przebiegu dwa razy. Dzierżawy (`lease_until`) nie dodajemy: dałaby tylko oszczędność pracy kosztem
  kolumny, odnawiania i ścieżek wygaśnięcia.

Test: dwa procesy obsługujące tę samą wiadomość w każdym statusie (wstrzymywanie ES w atrapie), atrapa liczy żądania
`activate` i `delete`; końcowy stan `succeeded`, alias na `target`, `previous` usunięty, brak zmiany statusu przez przegranego.

`deleteIndex` już dziś odmawia usunięcia indeksu, na który wskazuje alias (`ElasticsearchSearchIndexMaintenance::deleteIndex`),
więc usunięcie błędnego indeksu nie jest możliwe także przy błędzie logiki.

**Abort** (`catalog:reindex:abort`) działa tylko na przebieg w stanie `producing` albo `running`: warunkowy `UPDATE … WHERE
status IN ('producing','running')` ustawia `aborted` (pod blokadą wiersza, więc nie ściga się z przejściem `running →
finalizing`; jedna z dwóch transakcji wygrywa). Dopiero po zatwierdzeniu `aborted` usuwa `target_index`, i tylko jeśli nie
wskazuje go alias (sprawdza to `deleteIndex`). Przebieg w `finalizing` i dalej: abort odmawia z komunikatem, bo finalizację
dokańcza ponowienie jej wiadomości (jeśli wiadomość jest w `failed`, ponawia ją `app:messaging:failed-retry`). Przebieg
żywy (heartbeat nie starszy niż limit) wymaga `--force`; martwy (limit domyślnie 30 minut) nie.

**Wznowienie finalizacji** (`catalog:reindex:resume`): gdy wiadomość finalizacji zginęła (usunięta z `failed`), komenda
w jednej transakcji odświeża heartbeat przebiegu w etapie finalizacji (`finalizing`, `verified`, `activating`,
`activated`) i zapisuje nową `FinalizeSearchRebuild`; handler rusza od zapisanego etapu. Finalizacja jest idempotentna,
więc kopia w drodze albo powtórzona komenda niczego nie psuje. Dla przebiegu, który przyjmuje paczki, i bez aktywnego
przebiegu kończy się kodem 1.

**Po odtworzeniu bazy z kopii** (`catalog:reindex:abort --restored`, woła go Job `restore` w trybie `reindex` przed
synchronicznym `catalog:reindex`): kopia może mieć przebieg aktywny w chwili backupu, który zablokowałby przebudowę.
Komenda ustawia go na `aborted` w dowolnym etapie (workery są wtedy zatrzymane, kolejki RabbitMQ wyczyszczone)
i usuwa jego nowy indeks, jeśli nie wskazuje go alias. Jego wiadomości odtworzone z bazą (finalizacja, paczki w `failed`)
działają tylko na przebieg niekońcowy, więc nie robią nic. Bez aktywnego przebiegu kończy się kodem 0.

**Paczki a stan przebiegu (paczka w trakcie zapisu podczas abortu lub finalizacji).** Handler paczki ma stałą kolejność:
(1) czyta przebieg bez blokady i kończy bez zapisu, gdy nie jest `producing`/`running`, a paczkę, której producent nie
zarejestrował z tymi identyfikatorami, odrzuca do `failed` bez zapisu (rozliczenie sprawdza to jeszcze raz w swojej
transakcji); (2) zapisuje do `target_index`
(bez transakcji); (3) rozlicza warunkowym `UPDATE … WHERE status IN ('producing','running')` i wiersz paczki w jednej
transakcji; 0 zmienionych wierszy (przebieg już `aborted`, `failed` albo `finalizing`) kończy się bez skutku.
`abort` nie czeka na paczki w trakcie zapisu. Skutki, bez dodatkowego mechanizmu:

- **Abort w trakcie zapisu paczki.** Paczka zapisana już po usunięciu `target_index` odtwarza w Elasticsearchu
  (domyślne `action.auto_create_index`) indeks o tej nazwie. Rozliczenie takiej paczki kończy się bez skutku, a handler,
  który widzi przebieg `aborted` albo `failed` przed kompletem paczek, usuwa `target_index` ponownie (`deleteIndex`
  odmawia, gdy wskazuje go alias). Usuwa po własnym zapisie, więc ostatni piszący sprząta ostatni.
- **Paczka w trakcie zapisu, gdy rusza finalizacja.** Finalizacja startuje dopiero po rozliczeniu wszystkich paczek, więc
  w trakcie zapisu może być tylko **kopia już rozliczonej paczki** (redelivery po restarcie albo ponowieniu). Taka kopia
  czyta aktualny stan produktów, zapisuje te same identyfikatory z nowszą wersją (`external_gte`), więc nie zmienia liczby
  dokumentów, `verify` ani wyniku; po przełączeniu aliasu to zapis do żywego indeksu aktualnych danych, poprawny jak
  zapis `ProductIndexing`. Rozliczenie takiej kopii kończy się bez skutku (paczka już rozliczona, status).
- Po `failed` przebiegu kopie w kolejce kończą się bez zapisu (krok 1).

Testy (prawdziwy ES): abort przed i po żądaniu bulk paczki: rozliczenie bez skutku, nowy indeks nie zostaje, alias
nietknięty; kopia rozliczonej paczki po przełączeniu: liczba dokumentów i alias bez zmian; worker zabity po zapisie,
przed rozliczeniem: paczka liczy się raz po ponownym doręczeniu; nieudana paczka (przejściowo i trwale) i jej ponowienie:
przebieg kończy się `succeeded`; obca paczka i produkt pominięty przez paczki; utracona finalizacja i `resume`; baza
odtworzona z przebiegiem w każdym etapie.

### Przebieg komendy

1. **Start** (`catalog:reindex --async [--batch-size N] [--wait]`): blokada i sprawdzenie aktywnego przebiegu (wyżej),
   `activeIndex`, `createIndex` (z aliasem przebudowy), zapis
   przebiegu `producing`, zwolnienie blokady, produkcja. Indeks osierocony po przerwanym przebiegu wypisuje `setup`; nowy
   start zdejmuje z niego alias przebudowy (jak przebudowa synchroniczna).
2. **Produkcja** jak wyżej; producent odświeża `heartbeat_at` co kilkadziesiąt paczek i co kilkanaście sekund. Błąd publikacji
   do RabbitMQ (potwierdzenie) kończy przebieg jako `failed` (warunkowy `UPDATE`), usuwa nowy indeks i zwraca błąd.
   Producent zabity w trakcie zostawia przebieg `producing` bez heartbeatu: martwy po limicie, usuwa go `abort`. Producent,
   którego przebieg przerwano (`abort --force`), kończy wysyłanie przy najbliższym heartbeacie.
3. **`--wait`** odpytuje wiersz przebiegu aż do stanu końcowego i wypisuje postęp (paczki, dokumenty, tempo); kończy się
   błędem, gdy `heartbeat_at` nie rusza dłużej niż limit (`app.search.rebuild_stall_seconds`, 30 minut; ten sam limit
   uznaje przebieg za martwy w `abort`), np. bez workera. Kody wyjścia jak dziś według stanu aliasu po końcu albo po
   limicie: 0 alias na nowym indeksie, 1 alias bez zmian (także odmowa startu), 2 stan aliasu nieznany.
4. Bez `--async` komenda działa jak dziś (D4), z tą różnicą, że przy aktywnym przebiegu odmawia.

### Integracje i pomiar

- `bin/generate-demo`: krok `catalog:reindex` zastępuje `catalog:reindex --async --wait`. Wymaga działającego
  `worker-indexing` w klastrze i na stosie lokalnym. Cele `generate` i `reindex` w `infra/k8s` skalują go jak `worker`
  i odmawiają przy aktywnym przebiegu (`docs/features/demo-scale/spec.md`).
- **Postęp i pomiar bez nowych narzędzi.** Postęp przebiegu to log `info` kanałem `search_rebuild` (przebieg, paczki zrobione
  i razem, dokumenty, `documents_per_second`), trafiający do Grafany jak dziś log postępu przebudowy; wynik `--wait` na
  konsoli. Głębokość kolejki `indexing` odczytuje się z RabbitMQ (zarządzanie albo metryki, jeśli już są zbierane) i zadanie
  planu sprawdza, co jest dostępne; nowego eksportera, panelu ani frameworka benchmarkowego nie budujemy. Pomiary zadania 1 i PERF-6-1
  używają Grafany, logów przebiegu i czasów z SPX/logów (`docs/reports/`), zgodnie z `apps/api/CLAUDE.md` („Profilowanie”).
- Nadzór kolejki `indexing` w `queue-check`: zadanie 5 ocenia, czy dodać (głębokość i wiek AMQP), czy zapisać decyzję, że jej
  nie obejmuje (przebieg ma własny sygnał: martwy przebieg po heartbeacie i brak postępu w `--wait`).

## Skala (10 mln produktów)

- Przy paczce 500: 20 000 wiadomości, 20 000 wierszy paczek i 20 000 krótkich aktualizacji jednego wiersza przebiegu
  (w skali godzin, nie sekund); producent czyta 10 mln identyfikatorów po kursorze (same klucze, pamięć zależy od rozmiaru
  paczki). Rejestr nie ma zapytań rosnących z liczbą paczek.
- Równoległość zależy od liczby replik i od wąskiego gardła. Zapis do ES (w pomiarze bazowym: 4 shardy, heap 2 GiB), odczyt z Postgresa
  (2 GiB) i doliczanie ofert mogą się nasycić; to hipotezy do zmierzenia, nie fakty. Specyfikacja nie twierdzi, że wymagania
  wydajnościowe są spełnione, dopóki nie potwierdzą tego pomiary.
- Rozmiar paczki dobiera się pomiarem: za mała zwiększa narzut, za duża wydłuża paczkę, pamięć handlera i koszt ponowienia.

## Scenariusze błędów

| Zdarzenie | Skutek |
|---|---|
| Przejściowy błąd ES albo ofert w paczce | Ponowienie transportu (1, 3, 9, 27, 81 s), potem `failed`; przebieg `running`, alias bez zmian |
| Bulk z częściowym błędem (część dokumentów odrzucona) | Przejściowe pozycje ponawia `write`; po wyczerpaniu prób paczka z samymi pozycjami przejściowymi to błąd przejściowy (ponowienie transportu), a z pozycją trwale odrzuconą błąd trwały (`failed`); paczka nie jest rozliczona, ponowienie zapisuje całą paczkę z nową wersją (idempotentne) |
| Błąd trwały paczki (`SearchIndexError`, nieznany typ, zła wiadomość, `ids` ponad limit) | Od razu `failed`; przebieg `running`, alias bez zmian |
| Paczka z `failed` naprawiona przez `app:messaging:failed-retry` | Wykonuje się i jest rozliczona raz |
| Worker zabity po zapisie do ES, przed rozliczeniem albo ack | Wiadomość wraca, paczka zapisuje się ponownie (wersja zewnętrzna), wiersz paczki rozlicza się raz (`documents IS NULL`), licznik rośnie raz |
| Paczka, której producent nie wysłał (inny numer albo inne identyfikatory) | Odrzucona do `failed` bez rozliczenia; prawdziwa paczka o tym numerze rozlicza się nadal |
| Produkt pominięty przez paczki (zapis z pominięciem blokady, błąd licznika) | `verify` porównuje z liczbą produktów katalogu: `failed`, nowy indeks usunięty, alias bez zmian |
| Baza odtworzona z kopii z aktywnym przebiegiem | Job `restore` (tryb `reindex`) woła `catalog:reindex:abort --restored`, potem synchroniczną przebudowę |
| Dwie kopie tej samej paczki naraz | Obie zapisują dokumenty (nieszkodliwe), rozliczenie przechodzi raz |
| Wszystkie paczki rozliczone przed końcem produkcji | Komplet wykrywa producent w swojej końcowej transakcji i wysyła finalizację |
| Pusty katalog | `total_batches = 0`; producent od razu finalizuje, indeks pusty, alias przełączony |
| Dwa rozliczenia ostatnich paczek jednocześnie | Blokada wiersza przebiegu: jedno widzi `done = total` i wysyła finalizację, drugie widzi `finalizing` i nic nie wysyła |
| Utrata finalizacji między commitem a publikacją | Niemożliwa: wiadomość jest wierszem tabeli transportu `indexing_finalize` w tej samej transakcji co przejście `running → finalizing` |
| Awaria w trakcie finalizacji (każdy etap) | Ponowienie wiadomości wznawia od zapisanego statusu (tabela „Finalizacja”); alias przełącza się najwyżej raz |
| Dwie wiadomości finalizacji naraz (redelivery przy długim etapie, ręczne ponowienie) | Etapy idempotentne, przejścia statusu warunkowe; alias przełączony najwyżej raz, `succeeded` nie jest nadpisany; zbędna praca możliwa |
| Paczka w trakcie zapisu podczas abortu | Rozliczenie bez skutku; indeks odtworzony przez ten zapis handler usuwa ponownie |
| Kopia rozliczonej paczki zapisuje się podczas finalizacji | Te same identyfikatory, nowsza wersja; liczba dokumentów i alias bez zmian |
| Długa finalizacja (minuty) | Obsługuje ją `worker-indexing`; workery komend (`worker-payments`, `worker-scheduled`, `worker-jobs`) jej nie widzą |
| Finalizacja w `failed` (po ponowieniach) | Status zostaje etapem (np. `activating`), alias bez zmian albo już przełączony; operator ponawia wiadomość (`app:messaging:failed-retry`) |
| Wiadomość finalizacji usunięta z `failed` | Przebieg czeka w etapie finalizacji (`abort` odmawia, tworzenie produktu też); `catalog:reindex:resume` wysyła finalizację ponownie od zapisanego etapu |
| `verify` nie przechodzi | `failed`, nowy indeks usunięty, alias bez zmian |
| `activate` w stanie nieznanym | `failed`, oba indeksy zachowane, kod wyjścia 2 |
| Abort w trakcie przejścia `running → finalizing` | Warunkowe `UPDATE`: wygrywa jedno; abort przegrany odmawia i nie usuwa niczego; abort nigdy nie usuwa indeksu aliasu |
| Producent zabity w trakcie rozsyłania | Przebieg `producing` bez heartbeatu; martwy po limicie; `abort` usuwa indeks; wysłane paczki kończą się bez zapisu |
| RabbitMQ niedostępny przy produkcji | Przebieg `failed`, nowy indeks usunięty, alias bez zmian |
| Wiadomości paczek utracone w brokerze | Przebieg nie dochodzi do kompletu; martwy po limicie heartbeatu; `abort` i powtórzenie od początku |
| Jednoczesne `catalog:reindex` (sync/async), `setup`, `reset` | Wzajemnie wykluczone blokadą i wierszem przebiegu (wyżej); druga odmawia z przyczyną, poza `setup` przy aliasie na jednym indeksie (sukces bez zmian) |
| Restart całego stosu w trakcie | Kolejka trwała, rejestr i finalizacja w Postgresie; przebieg kończy się, gdy workery wrócą |
| Produkt zmieniony w trakcie przebiegu | Jak dziś (`docs/features/search/spec.md`, „Zapisy w trakcie przebudowy”): zapis pojedynczy idzie do aliasu i do aliasu przebudowy, więc trafia też do nowego indeksu; tworzenie produktu w trakcie przebiegu jest odrzucane (409 `search-rebuild-running`; tworzenie bez odmowy: #979) |

## Model zagrożeń

- Klucz typu z kolejki nigdy nie wskazuje klasy: nieznany klucz to odrzucenie wiadomości. Identyfikatory są walidowane jako
  UUID przed zapytaniem i idą jako parametry zapytania. Lista `ids` ma limit długości.
- Wiadomość nie niesie nazwy indeksu; indeks docelowy pochodzi z wiersza przebiegu, a `deleteIndex` odmawia indeksów spoza
  aliasu i tego, na który wskazuje alias.
- Logi nie zawierają danych produktów, tylko identyfikatory przebiegu, numery paczek i liczby.

## Poza zakresem

- Indeksowanie pojedynczych zmian przez paczki, przebudowa online, zmiana tego, co jest w dokumencie, dodatkowe typy
  dokumentów (D3), skalowanie Elasticsearcha i Postgresa na serwerze demo (zmiany zasobów wskazane pomiarem to osobne
  zadanie), komenda `status` i nowy eksporter metryk (postęp w logach i `--wait`).

## Kryteria akceptacji

1. Przebieg `--async` na stosie z workerem `indexing` kończy się `succeeded`, alias wskazuje nowy indeks, liczba dokumentów
   równa się liczbie produktów, poprzedni indeks jest usunięty.
2. Liczba wiadomości równa `ceil(produkty / rozmiar)` (także 0, 1, rozmiar ± 1); rozmiar spoza `1..5000` kończy się błędem.
3. Przebieg z paczką w `failed` nie przełącza aliasu; po ponowieniu kończy się `succeeded`. Częściowy błąd bulka też.
4. Powtórzenie paczki nie zmienia liczby dokumentów ani liczników.
5. Dwa procesy kończące ostatnie paczki jednocześnie dają dokładnie jedną finalizację; paczki kończące się przed końcem
   produkcji i pusty katalog kończą się finalizacją.
6. Zła wiadomość trafia do `failed` bez zapisu.
7. Wiadomość finalizacji nie ginie: nie istnieje bez zatwierdzonego przejścia statusu i istnieje po jego zatwierdzeniu.
   Przerwanie w każdym etapie finalizacji i jego ponowienie, a także dwie wiadomości finalizacji obsługiwane równocześnie,
   kończą przebieg poprawnie; alias zmienia się najwyżej raz, a `succeeded` nie jest nadpisany.
   Finalizacja nie opóźnia wiadomości workerów komend. Wersja dokumentu jest czasem sprzed odczytu migawek także w paczce.
8. `abort` nie usuwa indeksu aliasu, nie ściga się z finalizacją, odmawia po `finalizing`.
9. Przebudowa synchroniczna, asynchroniczna, `setup` i `reset` wykluczają się w obu kolejnościach startu; wyjątek: `setup`
   przy aktywnym przebiegu, którego indeks ma definicję i wersję formatu tego kodu, i aliasie na jednym indeksie kończy się
   sukcesem bez zmian (wdrożenie zgodne nie czeka na przebudowę). Wdrożenie niezgodne w trakcie przebiegu odmawia
   w `setup`, także gdy blokada jest zajęta bez aktywnego przebiegu. Przebieg nie aktywuje indeksu, do którego pisał kod
   innej definicji albo wersji formatu dokumentu: paczka i finalizacja (także wznowiona w `verified` albo `activating`)
   odrzucają indeks docelowy innej wersji; indeks bez `_meta.document_version` ma wersję 1.
10. `catalog:reindex` bez `--async` działa jak dziś; zdarzenia sklepu nie czekają na `indexing`.
11. `make check` i testy API przechodzą; chart i compose mają `worker-indexing`; `generate-demo` przebudowuje indeks `--async --wait`.
12. **Kryterium wydajnościowe** (zatwierdzone 2026-11-26 na podstawie
    `docs/reports/async-indexing-measurement-2026-11-26.md`): na profilu `server` przy ≤ R = 4 replikach `worker-indexing`
    i paczce B = 500 stałe tempo ≥ T = 800 dokumentów/s (mediana ze środkowych 80% przebiegu), czas przebiegu 10 mln
    produktów ≤ C = 3 godz. 45 min. Cel ambitny: T = 1200 dokumentów/s. Punkt odniesienia: 391 dokumentów/s i 7,27 godz.
    (przebieg 2026-11-26 przed zmianą). Pomiar PERF-6-1 porównuje 1, 2 i 4 repliki na tym samym zbiorze 10 mln i tej samej
    konfiguracji infrastruktury (lokalny pełny profil `server`), i podaje spełnienie wprost; do pomiaru nie twierdzimy, że wydajność jest osiągnięta. Odczyt z
    dysku Postgresa jest dobrze poparta, ale nie udowodnioną przyczyną niskiego tempa (raport, pkt 6): jeśli skalowanie
    liczby replik nie podnosi tempa, użytkownik decyduje, czy kontynuować, a przyczyną zajmują się zadania PERF.

## Dokumentacja

- `docs/features/search/spec.md`: „Zapis i kolejność”, „Infrastruktura” (przebieg, `--async`, transport, `SEARCH_INDEX_BATCH_SIZE`).
- `docs/features/demo-scale/spec.md`: krok indeksowania generatora i cel `reindex`.
- `apps/api/CLAUDE.md`: transport `indexing`, worker `worker-indexing`, szyna `indexing.bus` bez transakcji, wzorzec wachlarza
  paczek obok łańcucha.
- `infra/k8s/CLAUDE.md` i runbook `infra/k8s/README.md`: worker, repliki, kolejka.
- Po ukończeniu funkcji plan jest usuwany; ta specyfikacja zostaje i opisuje stan obecny.

## Ryzyka

- **Wąskie gardło niezależne od liczby workerów.** Plan zaczyna od pomiaru przyczyny i ma bramkę po nim.
- **Obciążenie sklepu na serwerze demo.** Równoległa przebudowa konkuruje ze sklepem o Postgresa i ES; repliki i rozmiar
  paczki są ustawieniami.
- **Gorący wiersz przebiegu.** Aktualizacja per paczka jednego wiersza: pomiar w zadaniu 4; gdyby był wąskim gardłem, rozliczanie
  w grupach (np. wiersz paczki bez licznika, licznik z `count` co N paczek) to zmiana lokalna.
- **`BusNameStamp` na `indexing_finalize`.** Mechanizm finalizacji z szyną bez transakcji wymaga potwierdzenia testem (zadanie 3) i ma
  zapasowy wariant opisany wyżej.

## PERF-6: zdarzenia i operacje masowe (częściowo zrealizowane)

Epik PERF-6 programu wydajności (`docs/features/performance-program/plan.md`). Rozszerza mechanizm opisany wyżej
i ścieżkę zdarzeń. Nie dubluje tego, co już działa: paczek `IndexDocuments`, transportów `indexing` i `indexing_finalize`,
`worker-indexing` z replikami, rejestru przebiegów, finalizacji, abortu i wznowienia. Zakres zmian: `apps/api` (Catalog,
Pricing, Inventory, Ordering, Backoffice, Shared), `infra/docker-compose.yml`, `infra/k8s`, `load/`, dokumentacja
z „Dokumentacja PERF-6”. Zakres funkcjonalny sklepu i panelu się nie zmienia, z jednym wyjątkiem: tworzenie produktu
w trakcie przebudowy przestaje być odrzucane (D8, niezrealizowane: dziś `CreateProduct` odpowiada wtedy 409
`search-rebuild-running`).

Zrealizowane: wsadowe odświeżanie produktów po zmianie ceny i stanu („Wsadowe odświeżanie produktów”), partia reindeksu
kategorii jednym odczytem i jednym `_bulk` („Reindeks kategorii”) oraz kolejka `notifications` z osobnymi workerami
relaya, zdarzeń i e-maili („Kolejki i workery”). Niezrealizowane: D8, D9, D10, D13, D15, `--fetch-size` relaya, alert
zaległości RabbitMQ i pomiary PERF-6-1, PERF-6-5 i PERF-6-10.

### Kolejność pozostałych zadań (decyzja właściciela 2026-11-28)

- Pierwszy krok to pomiar istniejącej przebudowy asynchronicznej po PERF-1 (PERF-6-1): 1, 2 i 4 repliki
  `worker-indexing`, w istniejącym budżecie zasobów, na lokalnym pełnym profilu `server`. O optymalizacjach odczytu
  z Postgresa decyduje właściciel po tym pomiarze (D13). Dwóch wariantów produkcyjnych nie wdrażamy z góry.
- Termin Joba `reindex` (12 h, `reindex.activeDeadlineSeconds` chartu) to osobna poprawka operacyjna, która pozwala
  przebudowie 10 mln dojść do końca. Nie rozwiązuje problemu wydajności i nie zmienia W19.
- Usunięcie odmowy tworzenia produktu w trakcie przebudowy to wymaganie funkcjonalne (F1), niezależne od W19.
  Jego zadanie (PERF-6-2) nie czeka na pomiar wydajności. Rusza po PERF-6-1 tylko po to, żeby pomiar objął
  dzisiejszy kod.

### Cel i kryteria

Kryterium epiku (program, PERF-6): na profilu `server` spełnione W16–W19, po każdym scenariuszu z zapisami W13, W19a
także przy tworzeniu produktów w trakcie. Do tego F1. Kryterium 12 wyżej (T = 800 dok./s, C = 3 h 45 min przy 4
replikach) zostaje kryterium części zrealizowanej i raportuje je PERF-6-1. Nie zastępuje W19 ani go nie obniża.

| ID | Wymaganie (`server`) | Stan kodu i raporty |
|---|---|---|
| W13 | po każdym pomiarze z zapisami: stan magazynowy nieujemny i zgodny z ruchami, brak podwójnych zamówień i płatności, sumy zamówień zgodne z liniami, indeks zgodny z bazą dla próby produktów, 0 wiadomości w `failed` | bez pomiaru akceptacyjnego PERF-6-10 |
| W16 | zmiana ceny albo stanu widoczna w sklepie: p95 ≤ 10 s, p99 ≤ 60 s przy 50 zmianach/s | wsady do 100 zdarzeń w `worker`; bez pomiaru akceptacyjnego; pomiary porównawcze: `docs/reports/perf-6-verification-2026-12-04.md`, `docs/reports/perf-6-batching-2026-12-04.md` |
| W17 | 100 tys. zmian cen: sklep zgodny w 15 min; e-mail zamówienia złożonego w trakcie w 60 s | e-maile w osobnej kolejce `notifications` i `worker-notifications`; bez pomiaru akceptacyjnego |
| W18 | zmiana nazwy albo przeniesienie działu (20% katalogu): zakończone w 30 min, W1 spełnione w trakcie | łańcuch szeregowy na `jobs`, partia 500 produktów jednym `_bulk`; bez pomiaru akceptacyjnego |
| W19 | pełny reindeks 10 mln ≤ 60 min (ok. 2800 dok./s) | synchronicznie 7,27 h (2026-11-26); asynchronicznie na worf.pl: `docs/reports/async-indexing-server-2026-11-29.md` (4 repliki), przebudowa przed pomiarem w `docs/reports/perf-shop-worf-2026-12-05.md` (8 replik); bez pomiaru PERF-6-10 |
| W19a | zmiana zapisana w trakcie przebudowy jest w nowym indeksie po zamianie aliasu | dla zmian: alias przebudowy w każdym zapisie pojedynczym i wsadowym; tworzenie odrzucane 409 |
| F1 | utworzenie produktu w trakcie przebudowy (synchronicznej i asynchronicznej) się udaje, a przebudowa kończy się powodzeniem i zawiera produkt | niespełnione: 409 `search-rebuild-running` (D8 niezrealizowane) |

Specyfikacja nie twierdzi, że wymagania są spełnione. Rozstrzyga pomiar („Pomiar i akceptacja PERF-6”). Jeśli wymaganie
okaże się nieosiągalne na obecnym serwerze, epik kończy się raportem z wariantami i decyzją właściciela.

### Stan obecny PERF-6

- **Zmierzone:**
  - Przebudowa synchroniczna 10 mln na worf.pl: 7,27 h, 382–393 dok./s.
  - Postgres robi ok. 11,4 odczytu z dysku na dokument (4,4–5,9 tys. IOPS), a CPU jest prawie bezczynne. Wąskim gardłem
    jest losowy odczyt z Postgresa (H1, mocno poparte, `docs/reports/async-indexing-measurement-2026-11-26.md`, pkt 6).
  - Lokalnie przy 1 mln dwa procesy dają 1,8×, a cztery 2,3× tempa jednego.
  - Przebudowa asynchroniczna na worf.pl przy 4 replikach: `docs/reports/async-indexing-server-2026-11-29.md`
    (bez porównania 1 i 2 replik). Prod ma 2 repliki `worker-indexing`, a Job przebudowy podnosi je do
    `workers.indexing.rebuildReplicas` 9 (`infra/k8s/environments/prod/values.yaml`).
- **Z kodu:**
  - Zmianę ceny i poziomu stanu obsługują wsadowo `RefreshProductOnPriceChange` i `RefreshProductOnStockLevelChange`
    („Wsadowe odświeżanie produktów”). Promocję i produkt obsługuje się nadal po jednej wiadomości (para handlerów
    reindeks + unieważnienie): każda to osobny odczyt, osobny `_bulk` oraz osobne PURGE i `/api/revalidate`.
  - Unieważnienie idzie przed widocznością zmiany w ES, więc listing wyrenderowany w tym oknie zostaje w Varnishu ze
    starą ceną do 60 s. Dotyczy to także wsadu cen i stanów.
  - E-maile zamówień mają własną kolejkę `notifications` (audyt 2026-12-04, punkt 10; „Kolejki i workery”), a relay
    outboxa, zdarzenia i e-maile mają osobne workery (`worker-relay`, `worker`, `worker-notifications`).
  - Reindeks kategorii to łańcuch na `jobs`; partia 500 produktów to jeden odczyt produktów, jeden odczyt ofert i jeden
    `_bulk` (`ProductIndexing::reindexMany`, `ProductIndexer::indexMany`: para alias przebudowy, alias na dokument, jak
    zapis pojedynczy, więc W19a zostaje; `ProductBatchIndexer` pisze do jednego indeksu z pominięciem aliasu przebudowy,
    więc nie nadaje się do zmian w trakcie przebudowy).
  - Wersja dokumentu pochodzi z zegara procesu PHP sprzed odczytu (`ProductIndexing::version`).
  - Deploymenty workerów mają aktualizację stopniową (`maxUnavailable` 0), więc stary i nowy pod działają chwilę razem.
  - `queue-check` ocenia wiek tylko kolejek Postgresa.
- **Sprawdzone zachowanie zależności:**
  - **Symfony Messenger 8.1.12** (`Worker::run`, `BatchHandlerTrait`). `shouldFlush()` handlera wsadowego jest
    sprawdzane tylko przy jego nowej wiadomości oraz gdy worker nie dostał żadnej wiadomości (`flush(false)`;
    bezczynność 1 s od ostatniej wiadomości, liczona w pełnych sekundach). Dlatego handlery cen i stanów liczą czas od
    pierwszej wiadomości wsadu (`BoundedWaitBatch`). Poza tym worker wymusza opróżnienie wsadu
    dopiero po 30 s (`flush(30.0)`, stała). Przy ciągłym strumieniu innych wiadomości częściowy wsad czeka więc do 30 s.
    Wiadomość czeka niepotwierdzona do opróżnienia wsadu, a każdą wiadomość potwierdza się albo odrzuca osobno
    (`Acknowledger`).
  - **RabbitMQ 4.4.0** podaje `head_message_timestamp` (Symfony ustawia `timestamp`). Typu istniejącego exchange nie
    da się zmienić.
  - **ES 9.4:**
    - `refresh=wait_for` na indeksie z `refresh_interval: -1` czeka bez końca.
    - Agregacja `composite` po `id` na indeksie sortowanym po `sort_path` ocenia na każdej stronie wszystkie dokumenty.
    - Zapytanie zakresowe i `terms` po polu `keyword` korzystają ze słownika termów.

### Decyzje PERF-6

Zaakceptowane 2026-11-29: kierunek, D6, D7, D9, D11–D14. Bez ostatecznej akceptacji: D8, D10, D15 (z rekomendacją).
W kodzie: D7 (bez zmian w kodzie) i D14 bez kolejki kategorii z D15. D6, D11 i D12 dotyczą pomiarów. Niezrealizowane:
D8, D9, D10, D13 i D15.

- **D6. Scenariusz W17:** 100 promocji po 1000 wariantów startujących w tej samej minucie.
  - Wykorzystuje istniejący mechanizm (`Promotion::MAX_VARIANTS` = 1000), bez nowego API zbiorczego.
  - Czas e-maila liczymy od `occurredAt` zdarzenia zamówienia do udanego wysłania.
  - Alternatywa, 100 tys. zmian przez API panelu, przy 50 zapisach/s trwa 33 min, więc z definicji nie mieści się
    w 15 min.
  - **Rekomendacja: promocje.**
- **D7. Limit 1000 wariantów promocji zostaje.** Operacje zbiorcze cen to nowa funkcja, poza programem.
- **D8. Kompletność przebudowy bez odmowy tworzenia (F1): dziennik utworzeń i krótkie okno przełączenia.**
  - **Niezrealizowane.** `CreateProductHandler` odmawia (`SearchIndexRebuildRunning`, 409 `search-rebuild-running`), gdy
    `SearchIndexRebuildLock::tryShareInTransaction()` zwraca fałsz: blokada przebudowy zajęta albo aktywny przebieg.
  - Zastępuje odmowę tworzenia w trakcie przebudowy (#982). W trakcie `setup` i `reset` odmowa zostaje. Dzisiejsze sprawdzenie dokładnej liczby dokumentów zostaje i staje się
    poprawne przy dozwolonym tworzeniu.
  - Sprawdzone warianty:
    - (a) **Równość liczby bez zmian w tworzeniu.** Produkt, którego zdarzenie jeszcze nie dotarło do indeksu, daje
      fałszywe niepowodzenie zależne od zaległości kolejki. Odrzucone.
    - (b) **Pełne porównanie dwóch posortowanych strumieni (`composite` po `id`).** Przy 10 mln ES ocenia ok. 10¹⁰
      dokumentów. Odrzucone.
    - (c) **Uzgodnienie w zakresach identyfikatorów.** Ok. 2000 + 2000 zapytań przy
      10 mln. Do tego trzy luki:
      - produkt utworzony po sprawdzeniu własnego zakresu, ze zdarzeniem opóźnionym do końca finalizacji, nie trafia
        do indeksu przed przełączeniem aliasu;
      - dokumentów powyżej ostatniego identyfikatora Postgresa nikt nie sprawdza;
      - dokumenty dopisane w trakcie są niewidoczne dla wyszukiwania do odświeżenia.

      Odrzucone.
    - (d) **Rekomendowane: dziennik utworzeń i okno przełączenia.** Szczegóły i dowód w „Kompletność przy tworzeniu
      w trakcie przebudowy (D8)”.
      - `CreateProduct` w trakcie przebudowy dopisuje identyfikator produktu do tabeli
        `catalog_search_rebuild_created` w tej samej transakcji zamiast odmowy.
      - Przed przełączeniem aliasu finalizacja bierze na krótko blokadę wyłączną (szacunek: sekundy, do
        pomiaru). Tworzenie w tym czasie czeka,
        nie dostaje odmowy. W tym oknie finalizacja:
        - dopisuje do nowego indeksu produkty z dziennika, których w nim nie ma;
        - odświeża indeks;
        - porównuje liczbę dokumentów z liczbą produktów, jak dziś;
        - przełącza alias.
      - Koszt: jedna mała tabela i drugi klucz istniejącej blokady doradczej. Bez skanowania zakresów i bez
        nowego limitu czasu.
  - **Rekomendacja: (d).**
- **D9. Unieważnienie cache dopiero po widoczności zmiany.** Zapis wsadu idzie dwoma `_bulk` po kolei:
  - najpierw do aliasu przebudowy (bez odświeżania);
  - potem do aliasu z `refresh=wait_for`;
  - PURGE i rewalidacja dopiero po odpowiedzi drugiego.

  Kolejność zachowuje W19a (dowód w „Zapis wsadu”). Alternatywa: unieważnienie wiadomością opóźnioną o
  `refresh_interval`. **Rekomendacja: `wait_for`.**

  **Niezrealizowane.** Wsad pisze jednym `_bulk` bez `refresh` i unieważnia strony zaraz po jego odpowiedzi (stan
  w „Zapis wsadu”).
- **D10. Wersja dokumentu z sekwencji Postgresa** (kierunek zaakceptowany). Szczegóły i dowód w „Wersja dokumentu
  (D10)”.
  - **Niezrealizowane.** Wersja to mikrosekundy zegara procesu PHP sprzed odczytu (`ProductIndexing::version`).
  - Gwarancja: dokument o wersji v zawiera każdą zmianę zatwierdzoną przed wydaniem v. Każda zmiana ma własne
    odświeżenie z wersją wydaną po jej zatwierdzeniu, więc ostatni zapis każdego produktu zawiera wszystkie zmiany.
  - Zegar procesu PHP przy replikach na kilku węzłach tego nie gwarantuje. `clock_timestamp()` Postgresa też nie:
    zegar hosta może się cofnąć, a dwa połączenia mogą dostać tę samą mikrosekundę.
  - Sekwencja (`nextval`, `CACHE 1`) jest ściśle rosnąca w kolejności wywołań.
  - Restore, cofnięcie wersji i przejście korzystają z istniejących mechanizmów: przebudowy w Jobie `restore`,
    procedury „Cofnięcie wersji” z runbooka i jednorazowego zatrzymania zapisów do indeksu przy wdrożeniu migracji.
    Nowej infrastruktury nie ma.
  - **Rekomendacja: sekwencja.**
- **D11. `SEARCH_REFRESH_INTERVAL` w `prod`** (dziś 5 s, `elasticsearch.refreshInterval`; domyślnie w chartcie 1 s)
  wybiera właściciel po pomiarze W16 i W1 przy 1 s i 5 s. Budżet opóźnienia W16 („Budżet W16”) pokazuje, że przy 5 s
  p95 ≤ 10 s nie ma zapasu.
- **D12. Kryteria:** W19 (≤ 60 min) jest kryterium PERF-6. Kryterium 12 zostaje kryterium części zrealizowanej. Żadne
  nie zastępuje drugiego.
- **D13. Optymalizacja odczytu z Postgresa dopiero po PERF-6-1.**
  - Jeśli po PERF-1 przebudowa przy 4 replikach nie spełnia W19, a odczyt z dysku pozostaje wąskim gardłem,
    eksperyment pomiarowy porównuje kandydatów. Eksperyment to niecommitowany skrypt, jak zadanie 1, na lokalnym
    `server`.
  - Kandydaci: odczyt w kolejności fizycznej tabeli (zakresy `ctid`), większe paczki przy mniejszej liczbie zapytań
    ofert oraz zmiana pamięci Postgresa w budżecie PERF-1.
  - Właściciel wybiera jeden wariant i tylko on trafia do kodu (PERF-6-4). Bez wyniku spełniającego W19 jest raport
    i decyzja właściciela.
  - **Niezrealizowane** (czeka na PERF-6-1).
- **D14. Topologia workerów** („Kolejki i workery”):
  - osobny relay outboxa (`worker-relay`);
  - odświeżanie produktów po zmianie ceny i stanu to wsadowe handlery w istniejącym `worker` na `events`, bez
    osobnego transportu i procesu (`BoundedWaitBatch` ogranicza czekanie wsadu wobec W16);
  - osobny proces e-maili (`worker-notifications`);
  - `worker-indexing` z kolejką kategorii przed kolejką przebudowy (D15, niezrealizowane: `worker-indexing`
    konsumuje `indexing_finalize indexing`).

  Repliki to ustawienia chartu, a pamięć mieści się w budżecie węzła z PERF-1.
- **D15. Paczki reindeksu kategorii idą osobną kolejką `indexing_category`**, konsumowaną przez `worker-indexing` przed
  `indexing`. Zmiana działu w trakcie przebudowy nie czeka więc za 20 tys. paczek przebudowy. Alternatywa: wspólna
  kolejka i W18 mierzone tylko bez przebudowy. **Rekomendacja: osobna kolejka.**
  - **Niezrealizowane.** Transportu `indexing_category` ani wiadomości `ReindexCategoryProducts` nie ma; partie
    reindeksu kategorii zapisuje łańcuch `ReindexCategoryBatch` na `jobs` w `worker-jobs` („Reindeks kategorii”).
  - `indexing_category` jest transportem Doctrine (Postgres), jak `indexing_finalize`. Paczka, wiersz rejestru paczki
    i następny krok łańcucha powstają więc w jednej transakcji, bez granicy RabbitMQ/Postgres.
  - Rozliczenie paczek i warunek końca produkcji powtarzają reguły przebiegu przebudowy („Przebieg i rejestr”).
  - Szczegóły w „Reindeks kategorii (W18, D15)”.

### Kolejki i workery

| Worker (Deployment i usługa compose) | Transporty | Repliki (chart) |
|---|---|---|
| `worker-relay` | `outbox` (`--fetch-size` z PERF-6-7 niezrealizowane) | `workers.relay.replicas`, domyślnie 1 |
| `worker` | `events` | `workers.events.replicas`, domyślnie 1 |
| `worker-notifications` | `notifications` | `workers.notifications.replicas`, domyślnie 1 (`prod` i `load` 4; compose 4) |
| `worker-payments` | `payment_simulator` | `workers.payments.replicas`, domyślnie 1 |
| `worker-scheduled` | `scheduled promotions` | `workers.scheduled.replicas`, domyślnie 1 |
| `worker-jobs` | `jobs` | `workers.jobs.replicas`, domyślnie 1 (`prod` 2) |
| `worker-indexing` | `indexing_finalize indexing` (`indexing_category` z D15 niezrealizowane) | `workers.indexing.replicas` (prod 2; w trakcie `make reindex` `rebuildReplicas`, prod 12, `maxReplicas` 12) |

- **Kolejka `notifications` dostaje zdarzenia przez routing Messengera**, bez zmiany exchange'a `events`:
  - Pięć zdarzeń zamówienia z e-mailem (`OrderPlaced`, `OrderPaid`, `OrderShipped`, `OrderCancelled`,
    `OrderReturned`) ma w `messenger.yaml` drugi cel `notifications`. Transport ma własny exchange i kolejkę
    `notifications` oraz `outbox: outbox`, więc zdarzenie zapisuje w transakcji agregatu po jednym wierszu outboxa na
    cel.
  - Handlery katalogu, stanów i cen mają `fromTransport: 'events'`, więc kopia z `notifications` ich nie uruchamia.
    Handlery e-maili mają `fromTransport: 'notifications'`, więc kopii z `events` nie obsługuje żaden handler e-mail
    (`event.bus` ma `allow_no_handlers`, kopia jest potwierdzana). Powtórne doręczenie kopii z `notifications` zastaje
    e-mail wysłany (`NotificationSender::sendOnce`, zajęcie z lease i znacznik wysłania), więc e-mail wychodzi raz.
    `EventSubscriberTransportTest` pilnuje obu reguł i tego, że klasy kierowane na `notifications` to dokładnie
    zdarzenia handlerów e-mail.
  - Ponowienie wraca tylko do kolejki, z której wiadomość przyszła (domyślny exchange z nazwą kolejki jako kluczem).
  - Publikacja zostaje obowiązkowa (`RoutedAmqpTransport`), więc zdarzenie bez kolejki jest błędem relaya, nie ginie.
  - Exchange typu `topic` nie jest potrzebny. Filtrowanie przez routing nie wymaga nowego exchange'a ani przejścia
    z jego usunięciem. Kosztem jest drugi wiersz outboxa na zdarzenie zamówienia.
- Niezrealizowane (D15): `indexing_category` jako transport Doctrine (Postgres), jak `indexing_finalize`,
  z `redeliver_timeout` 300 s.
- Każdy transport poza `failed` ma konsumenta w compose i w chartcie (istniejący test chartu). Nowy transport i worker
  trafiają do compose i chartu w tym samym PR (`infra/k8s/CLAUDE.md`).

### Wsadowe odświeżanie produktów

- **Handlery.** `RefreshProductOnPriceChange` (Pricing, `VariantPriceChanged`) i `RefreshProductOnStockLevelChange`
  (Inventory, `StockLevelChanged`) to handlery wsadowe Messengera (`BatchHandlerInterface`, trait
  `BoundedWaitBatch`) na transporcie `events`, w `worker`. Nie ma nowej wiadomości, transportu ani workera, a outbox
  zostaje bez zmian. Granice modułów jak dziś: Pricing i Inventory wołają API Catalog.
- **Opróżnianie wsadu** następuje, gdy spełni się którykolwiek warunek:
  - wsad ma 100 zdarzeń;
  - przy nowej wiadomości najstarsza wiadomość wsadu czeka co najmniej 1 s (od pierwszej wiadomości wsadu);
  - worker nie ma wiadomości (bezczynność, `--sleep` workera, domyślnie 1 s).

  Najstarsze zdarzenie czeka więc najwyżej ok. 1 s od pierwszej wiadomości wsadu plus do ok. 1 s bezczynności workera
  przed opróżnieniem bezczynnym. Wymuszone opróżnienie po 30 s nie decyduje o opóźnieniu.
- **Kroki wsadu:**
  1. Zdarzenia `seed` (ceny i stany) oraz `tax_reconciliation` (ceny) są potwierdzane bez pracy.
  2. Jedno zapytanie `GetVariants` (`query.bus`, jeden SQL, najwyżej 1000 identyfikatorów) zastępuje `GetVariant` na
     zdarzenie. Wariant nieznany Catalog nie ma produktu do reindeksu ani stron do odświeżenia.
  3. Produkty bez powtórzeń zapisuje `ProductIndexing::reindexEach`: `reindexMany` (jedna wersja z zegara sprzed
     odczytu, jeden odczyt migawek i jedno wywołanie ofert, zapis `indexMany`, „Zapis wsadu”). Przy `SearchIndexError`
     całego wsadu `reindexEach` zapisuje produkty po jednym (`reindex`) i zwraca błędy trwałe produktów, które zawodzą
     same.
  4. Unieważnienie raz na wsad, po próbie zapisu i bez czekania na odświeżenie indeksu: tagi `product-<id>` bez
     powtórzeń, `StorefrontCache::invalidateTags` wysyła je częściami po 100 (limit `/api/revalidate`): dla części
     PURGE w Varnishu, potem rewalidacja w sklepie.
  - Stany: reindeksowane są tylko produkty, których wariant zmienił to, czy można go kupić; unieważniane są wszystkie
    dotknięte produkty.
- **Wynik zdarzeń:**
  - Produkt zapisany albo przestarzały (409): potwierdzenie.
  - Błąd trwały produktu (`SearchIndexError`): do `failed` trafiają tylko zdarzenia tego produktu, które go
    reindeksowały (`UnrecoverableMessageHandlingException`), pozostałe są potwierdzane (zdarzenie stanu bez zmiany
    możliwości zakupu potrzebowało tylko unieważnienia).
  - Błąd przejściowy (`SearchUnavailable`, `OfferFactsUnavailable`): strony i tak są unieważniane, potem odrzucany jest
    cały wsad i ponawia go strategia `events`.
  - Błąd unieważnienia (Varnish, sklep): odrzucenie całego wsadu i ponowienie razem z zapisem (wersja czyni je
    nieszkodliwym).
- Handlery promocji, produktu, drzewa kategorii, `SyncStockRecordsOnProductChange` i `RepriceOnTaxClassChange` zostają
  pojedyncze na `events`. Zmiany cen z tych handlerów wracają jako zdarzenia i przechodzą przez wsad.

### Budżet W16

| Etap | Górna granica (projekt, do pomiaru) |
|---|---|
| outbox → RabbitMQ (relay) | ok. 1 s |
| `events` (brak zaległości) | ms |
| czekanie we wsadzie | ok. 2 s (1 s od pierwszej wiadomości plus bezczynność workera) |
| odczyt, oferty, dwa `_bulk` z `wait_for` | do `refresh_interval` + czas zapisu |
| PURGE i rewalidacja | ok. 1 s |

Przy `refresh_interval` 5 s suma to ok. 9–10 s, czyli bez zapasu wobec p95 ≤ 10 s. Przy 1 s to ok. 5–6 s. Wybór należy
do D11. Przepustowość procesu przy `wait_for` wynosi wsad / (zapis + do `refresh_interval`), więc przy 50 zmianach/s
liczbę replik `worker` ustala pomiar.

Budżet zakłada zapis z D9 (niezrealizowane). Dziś zapis nie czeka na odświeżenie, a unieważnienie może wyprzedzić
widoczność zmiany w ES („Stan obecny PERF-6”).

### Zapis wsadu (D9)

- **Stan obecny.** `ElasticsearchProductIndexer::indexMany` wysyła jeden `_bulk` bez `refresh`: dla każdego dokumentu
  pozycję do `<alias>-rebuild`, a po niej pozycję do `<alias>`, obie z tą samą wersją (`require_alias`,
  `external_gte`). Pozycja aliasu przebudowy z 404 (brak przebudowy) albo 409 jest pomijana, a wynik dokumentu daje
  pozycja aliasu. Elasticsearch rozwiązuje aliasy wszystkich pozycji jednego `_bulk` w jednym stanie klastra, więc
  zapis w trakcie przepięcia aliasu nie trafia wyłącznie do poprzedniego indeksu (W19a). Wsad kończy się błędem dopiero
  po całym `_bulk`: pierwszym trwałym błędem dokumentu, a bez niego pierwszym przejściowym. Zapis pojedynczy to ten sam
  `_bulk` z jednym dokumentem.
- **Niezrealizowane (D9):** `ProductIndexer::indexMany` wysyła dwa żądania po kolei:
  1. `_bulk` do `<alias>-rebuild` (`require_alias`, `external_gte`; 404 aliasu i 409 pomijane jak dziś);
  2. po odpowiedzi pierwszego `_bulk` do `<alias>` z `refresh=wait_for`.
- **W19a przy dwóch żądaniach.** Przepięcie aliasu jest atomowe, a (2) zaczyna się po (1). Możliwe przypadki:
  - (1) trafiło do nowego indeksu: dokument tam jest.
  - (1) dostało 404, bo aliasu przebudowy już nie ma: przepięcie było przed (1), więc i przed (2), a (2) pisze do
    nowego indeksu.
  - Przebudowa jeszcze nie ruszyła: jej odczyt zacznie się później i zobaczy zmianę.
  - Zgubienie wymagałoby (2) przed (1).
- `wait_for` dotyczy tylko indeksu aliasu, nigdy indeksu w budowie.

### Wersja dokumentu (D10)

**Niezrealizowane.** Dziś `ProductIndexing::version` to czas w mikrosekundach z zegara procesu PHP, brany przed
odczytem raz na zapis pojedynczy, wsad, paczkę i stronę przebudowy; sekwencji `catalog_search_document_version` nie ma.
Projekt:

- `ProductIndexing::version` bierze `nextval` sekwencji `catalog_search_document_version` (`CACHE 1`) na połączeniu
  Catalog. Robi to tuż przed odczytem, raz na wsad, paczkę, stronę przebudowy i zapis w oknie przełączenia (D8).
  Wszystkie zapytania odczytu (migawki, oferty) startują po `nextval`.
- **Gwarancja G.** Dokument o wersji v zawiera każdą zmianę zatwierdzoną przed wydaniem v.
  - Odczyty działają poza transakcją (szyny `event.bus`, `indexing.bus` i odczyt przebudowy są bez
    `doctrine_transaction`, test `isTransactionActive()`). Każde zapytanie w READ COMMITTED widzi transakcje
    zatwierdzone przed jego startem. Wszystkie startują po wydaniu v, więc widzą każdą zmianę zatwierdzoną przed v.
  - Odczyt w transakcji otwartej przed `nextval` albo w REPEATABLE READ złamałby G. Test pilnuje braku transakcji.
- **Każda zmiana dociera do indeksu.**
  - Zmiana Z zatwierdzona w chwili c ma własne odświeżenie. Relay widzi wiersz outboxa dopiero po zatwierdzeniu, więc
    wersja v_Z tego odświeżenia jest wydana po c i z G zawiera Z.
  - Dokument v_Z jest zapisany albo przegrywa z wersją v > v_Z (409, potwierdzenie jako przestarzały). Wersja v jest
    wydana po v_Z, czyli po c, więc z G też zawiera Z.
  - Ostatni dokument każdego produktu zawiera więc każdą zatwierdzoną zmianę. Utrata zmiany wymagałaby dokumentu
    o wersji wyższej niż v_Z bez Z, a tego G wyklucza.
- **Odczyty w innej kolejności niż pobranie wersji.** Proces A dostaje v1, proces B dostaje v2 > v1, a odczyt B
  wykonuje się przed odczytem A, bo A zwolnił między `nextval` a zapytaniem.
  - A może widzieć zmianę Z zatwierdzoną między odczytami. Dokument A (v1) przegrywa wtedy z dokumentem B (v2) bez Z.
  - Z jest zatwierdzona po starcie odczytu B, więc po wydaniu v2. Jej własne odświeżenie ma v_Z > v2 i zapisuje ją.
    Stan przejściowy trwa do tego odświeżenia i mieści się w opóźnieniu W16 tej zmiany.
  - G nie obiecuje, że wyższa wersja widzi wszystko, co widział odczyt niższej. Obiecuje, że nie gubi zmian
    zatwierdzonych przed własną wersją. To wystarcza, bo każda późniejsza zmiana ma własne odświeżenie.
  - Test: przeplot dwóch procesów z wstrzymaniem A między `nextval` a odczytem. Po odświeżeniu Z dokument zawiera Z.
- **Monotoniczność.** `nextval` z `CACHE 1` zwraca liczby rosnące w kolejności wywołań, także między połączeniami.
  Z `CACHE > 1` każde połączenie dostaje własną pulę i kolejność się psuje. Test schematu sprawdza `CACHE 1`.
  Wartości z wycofanych transakcji przepadają (`nextval` nie jest transakcyjne), więc luki są dozwolone. `bigint`
  wystarcza na tysiące lat przy obecnym tempie.
- **Restore.** Odtworzona baza ma sekwencję z chwili kopii, niższą niż wersje dokumentów zapisanych później.
  - Job `restore` przebudowuje indeks synchronicznie (`catalog:reindex` w kontenerze `api` trybu `reindex`), przy
    zatrzymanych workerach i wyczyszczonych kolejkach RabbitMQ. Nowy indeks ma wersje z odtworzonej sekwencji.
  - Alias przechodzi na nowy indeks, a stary jest usuwany, więc wyższe wersje sprzed odtworzenia znikają razem z nim.
  - Wiadomości odtworzone z bazą (transporty Doctrine) czytają aktualny stan i biorą wersje z tej samej sekwencji.
  - Test: odtworzenie kopii z niższą wartością sekwencji, potem zmiana produktu. Zmiana jest w indeksie.
- **Cofnięcie wersji przez tę zmianę** to zmiana niezgodna. Obowiązuje procedura „Cofnięcie wersji” z runbooka:
  starszy snapshot `deploy-images` i odtworzenie kopii z czasu tej wersji (`restore` z przebudową) albo `generate PROFILE=seed`.
  - Samo cofnięcie kodu jest niedozwolone. Stary kod pisze wersje z zegara PHP, niższe od wartości sekwencji przez
    około godzinę, więc jego zapisy przegrywają. Ponowne wdrożenie sekwencji (migracja już wykonana) dałoby wersje
    niższe od zapisanych zegarem i zgubiło zmiany.
  - Odtworzenie kopii sprzed zmiany usuwa sekwencję. Ponowne wdrożenie wykonuje migrację od nowa, ze startem powyżej
    zegara.
  - Runbook dostaje to zdanie przy „Cofnięcie wersji” (zadanie PERF-6-3).
- **Przejście ze starego wersjonowania** odbywa się bez przebudowy.
  - Migracja ustawia start sekwencji na bieżący czas bazy w mikrosekundach plus margines 1 h. Margines jest większy niż
    dopuszczalna różnica zegarów, a worf.pl ma jeden węzeł.
  - Wersje dzisiejszych dokumentów (mikrosekundy z zegara PHP) są więc niższe od każdej nowej. Pierwsza nowa zmiana
    zawsze wygrywa.
  - **Stary i nowy kod nie piszą naraz.** Stary proces przetwarzający zmianę po zapisie nowego kodu dałby wersję
    niższą i zgubiłby zmianę. Strategia `Recreate` tego nie zapewnia, bo działa w obrębie jednego Deploymentu.
  - Dlatego wdrożenie z migracją wersjonowania jest jednorazowo wdrożeniem z zatrzymaniem zapisów do indeksu (krok
    runbooka „zgoda użytkownika”, dodany w PERF-6-3):
    1. przed synchronizacją zatrzymane są wszystkie procesy, które piszą do indeksu: Deploymenty `worker`,
       `worker-payments`, `worker-scheduled`, `worker-jobs` i `worker-indexing`; nie trwa żaden Job `reindex`, `generate` ani `restore`;
    2. migracja tworzy sekwencję;
    3. procesy startują już w nowej wersji.
  - Mechanizm kroku ustala PERF-6-3 w istniejących celach `infra/k8s` i runbooku. Ten sam przestój obsługuje
    przejście kolejek z D14 („Przejście”).
  - Strategia wdrożeń zostaje bez zmian. Po przejściu stary i nowy kod używają tej samej sekwencji, więc kolejne
    wdrożenia zatrzymania nie potrzebują.
  - Lokalnie `make up` odtwarza kontenery, więc nakładania nie ma.
  - Test sprawdza, że start migracji jest wyższy niż wersja z zegara sprzed migracji.

### Kompletność przy tworzeniu w trakcie przebudowy (D8)

**Niezrealizowane.** Dziś tworzenie produktu w trakcie przebudowy dostaje 409 `search-rebuild-running` (D8), a etap
`finalizing` porównuje `documents` przebiegu z `count(*)` i woła `verify` z dokładną liczbą. Tabeli
`catalog_search_rebuild_created`, kluczy K2 i K3 ani okna przełączenia nie ma. Projekt:

- **Dziennik utworzeń.** Tabela `catalog_search_rebuild_created (product_id uuid PRIMARY KEY)`.
  - **`setup` i `reset` nadal odmawiają tworzenia.** Zniesienie odmowy dotyczy tylko przebudowy indeksu, a nie
    destrukcyjnych operacji na katalogu. `setup` i `reset` trzymają przez całą pracę, obok K, blokadę wyłączną
    trzeciego klucza tej samej blokady (K3). `CreateProductHandler` najpierw próbuje współdzielonej K3
    (`pg_try_advisory_xact_lock_shared`):
    - jej brak daje 409 jak dziś;
    - współdzielona K3 trwa do zatwierdzenia, więc `setup` i `reset` nie wystartują w trakcie tworzenia (próba K3
      odmawia, jak dziś próba K).

    Przebudowy K3 nie biorą.
  - `CreateProductHandler` sprawdza dziś `tryShareInTransaction()` blokady przebudowy (klucz K). Wynik fałszywy
    oznacza przebudowę synchroniczną albo aktywny przebieg asynchroniczny. Zamiast odmowy tworzenie:
    1. bierze współdzieloną blokadę transakcji drugiego klucza tej samej blokady (K2, `pg_advisory_xact_lock_shared`,
       czekającą);
    2. wstawia identyfikator do dziennika (`ON CONFLICT DO NOTHING`) w swojej transakcji.

    Wiersz dziennika istnieje więc dokładnie wtedy, gdy produkt jest zatwierdzony.
  - Wynik prawdziwy oznacza ścieżkę zwykłą: blokada współdzielona K trwa do zatwierdzenia, więc przebudowa nie może
    wtedy wystartować (start bierze K wyłącznie).
- **Okno przełączenia.** Finalizacja bierze blokadę wyłączną K2 (`pg_advisory_lock`, sesyjną, czekającą). Czeka na
  zatwierdzenie tworzeń w toku, a nowe tworzenia stoją za nią w kolejce blokady. Pod blokadą:
  1. czyta identyfikatory z dziennika;
  2. sprawdza je w nowym indeksie przez `_mget`. `_mget` działa w czasie rzeczywistym, więc widzi też dokumenty jeszcze
     nieodświeżone. Brakujące zapisuje z aktualnego stanu (`ProductBatchIndexer`, wersja D10). Identyfikator bez
     produktu pomija;
  3. odświeża nowy indeks (`_refresh`);
  4. porównuje `_count` nowego indeksu z `SELECT count(*) FROM catalog_product`, czyli dzisiejsze sprawdzenie liczby.
     Różnica oznacza niepowodzenie;
  5. przełącza alias i odczytuje go (istniejący etap `activating`);
  6. czyści dziennik (`DELETE`; w oknie nikt do niego nie pisze);
  7. zwalnia K2, także po błędzie.
- **Miejsce w przebiegu.**
  - Przebudowa asynchroniczna:
    - Etap `finalizing` robi `verify` bez sprawdzenia liczby (`refresh_interval`, `refresh`, zdrowie, skrót definicji).
      Porównanie `documents` z `count(*)` odpada.
    - Etap `activating` przy aliasie na `previous_index` wykonuje okno przełączenia.
    - Niepowodzenie w kroku 4 daje warunkowe przejście do `failed` i usunięcie nowego indeksu. Alias zostaje bez zmian.
    - Przy aliasie już na `target_index` etap pomija okno.
  - Przebudowa synchroniczna wykonuje okno przed `activate`, trzymając K przez całą pracę jak dziś.
  - Proces zabity w oknie traci K2 razem z sesją. Ponowienie etapu `activating` powtarza okno, a wszystkie kroki są
    idempotentne.
  - Dwa handlery finalizacji naraz: drugi czeka na K2, potem widzi alias na `target_index` i kończy etap.
- **Dowód kompletności.** Niech okno weźmie K2 w chwili t. Każdy produkt P zatwierdzony przed t jest w nowym indeksie
  przed przełączeniem.
  - **P ze ścieżki zwykłej.** P trzymał K współdzielone do zatwierdzenia, więc start przebudowy (K wyłączne) nastąpił
    po zatwierdzeniu P. Odczyt producenta (strony synchroniczne, kursor asynchroniczny) widzi P.
    - Asynchronicznie: komplet paczek jest rozliczony (`done_batches = total_batches`), a każda rozliczona paczka jest
      zapisana w całości, bo niezapisany dokument z `_bulk` to błąd trwały.
    - Synchronicznie: błąd `_bulk` strony przerywa przebudowę.
  - **P ze ścieżki dziennika.** Wiersz P jest zatwierdzony razem z P. P trzymał K2 współdzielone do zatwierdzenia,
    a okno dostało K2 dopiero po nim. Krok 1 widzi więc wiersz, a krok 2 zapewnia dokument.
  - Opóźnienie zdarzenia tworzenia nie ma znaczenia. Gdy zdarzenie dotrze po przełączeniu, pisze przez alias do nowego
    indeksu wersją wyższą (D10).
  - W oknie nie powstaje żaden produkt, a usuwania produktów w katalogu nie ma (`reset` i `setup` wykluczają się
    z przebudową przez K i aktywny przebieg). `count(*)` w kroku 4 jest więc dokładną liczbą produktów.
- **Nadmiarowe dokumenty.** Z dowodu indeks zawiera każdy produkt, więc `_count` nie jest mniejsze niż liczba
  produktów. Równość oznacza brak dokumentów bez produktu, a nadmiar daje `_count` większe. Wykrywa to każdy nadmiarowy
  dokument, także o identyfikatorze powyżej ostatniego identyfikatora Postgresa, bez skanowania zakresów.
- **Widoczność dokumentów dopisanych w trakcie.**
  - Krok 2 używa `_mget`, więc nie zależy od odświeżenia.
  - Krok 3 odświeża indeks przed `_count`, więc liczba obejmuje dokumenty paczek, zdarzeń i kroku 2.
  - Zapisy po kroku 3 (zdarzenia zmian w oknie) dotyczą produktów już obecnych i nie zmieniają zbioru identyfikatorów.
- **Tworzenie w oknie** czeka na K2, a nie dostaje odmowy. Zatwierdza się po przełączeniu, więc jego zdarzenie pisze
  przez alias do nowego indeksu. To zwykła ścieżka tworzenia po przebudowie. Jego wiersz dziennika zostaje do
  następnego okna i jest nieszkodliwy (krok 2 znajdzie dokument).
- **Koszt okna:** odczyt dziennika (produkty utworzone w trakcie jednej przebudowy), `_mget` i zapis braków, `_refresh`,
  `count(*)` po kluczu głównym (10 mln: indeks rzędu 0,3–0,4 GB) i przełączenie aliasu. Szacujemy sekundy. PERF-6-2
  mierzy okno na `medium`, a PERF-6-10 na `server`. Raport podaje czas oczekiwania tworzenia. Nowego parametru ani
  limitu czasu nie ma.
- **Usunięcie odmowy (#982).**
  - `CreateProductHandler` odmawia (`SearchIndexRebuildRunning`, 409 `search-rebuild-running`) tylko w trakcie
    `setup` i `reset`, nie w trakcie przebudowy.
  - Typ zostaje w kontrakcie panelu, a opis odpowiedzi 409 mówi o `setup` i `reset` (eksport OpenAPI i klient TS w tym
    samym zadaniu, wołający według `git grep`).
  - Blokada K zostaje dla wzajemnego wykluczania przebudów, `setup` i `reset`.

### Reindeks kategorii (W18, D15)

**Stan obecny.** Zmiana drzewa kategorii zakłada przebieg w `catalog_category_reindex`, a jego partie przetwarza
szeregowy łańcuch `ReindexCategoryBatch` na transporcie `jobs` w `worker-jobs` (`ReindexCategoryBatchHandler`).
Każda partia to jedna transakcja `command.bus`:

1. blokuje wiersz przebiegu; partia o numerze innym niż następny albo partia przebiegu zakończonego lub nieznanego
   kończy się bez skutku;
2. czyta do 500 identyfikatorów produktów poddrzewa po kursorze z indeksu wyszukiwania
   (`ElasticsearchSubtreeProductIds`: filtr `category_ancestor_ids`, sort po `id`, `search_after`);
3. zapisuje je `ProductIndexing::reindexMany`: jeden odczyt migawek, jeden odczyt ofert i jeden `_bulk` przez alias
   przebudowy i alias („Zapis wsadu”), więc zmiana w trakcie przebudowy trafia do nowego indeksu (W19a); produkt,
   którego baza już nie ma, jest pomijany;
4. zapisuje kursor i numer następnej partii i w tej samej transakcji wysyła następną partię na `jobs`;
5. pusta strona kończy przebieg i ponownie unieważnia katalog w sklepie (`invalidateCatalog()`); błąd unieważnienia
   wycofuje zakończenie, a ponowienie partii powtarza oba kroki.

Zapis do ES odbywa się w transakcji partii, więc partia zajmuje `worker-jobs` na czas odczytu i `_bulk`. Błąd
przejściowy ponawia transport `jobs` (1, 3, 9, 27, 81 s), potem `failed`; trwały błąd indeksu (`SearchIndexError`)
idzie od razu do `failed`. Przebieg zostaje wtedy niezakończony, a indeks naprawia `catalog:reindex`.

**Niezrealizowane (D15).** Projekt paczek na osobnej kolejce `indexing_category`:

- **Producent.** Istniejący łańcuch `ReindexCategoryBatch` na `jobs` i rejestr `catalog_category_reindex` zostają.
  Krok, jak dziś, w jednej transakcji `command.bus`:
  1. blokuje wiersz przebiegu (`FOR UPDATE`). Kopia kroku z numerem innym niż `next_batch` albo krok przebiegu
     zakończonego kończy się bez skutku;
  2. czyta kolejną stronę identyfikatorów poddrzewa po kursorze (istniejące zapytanie);
  3. przy niepustej stronie:
     - wstawia wiersz paczki `catalog_category_reindex_batch (run_id, batch, ids_hash, done_at)`;
     - wysyła `ReindexCategoryProducts { runId, batch, ids }` na `indexing_category`;
     - przesuwa kursor i `next_batch`;
     - wysyła następny krok na `jobs`;
  4. przy pustej stronie ustawia `total_batches = next_batch`. Gdy `done_batches = total_batches`, kończy przebieg
     (`finished_at`) i woła `invalidateCatalog()` jak dziś.

  Krok nie pisze do ES i trwa milisekundy, więc nie wstrzymuje `worker-jobs`.
- **Granica RabbitMQ/Postgres nie istnieje.** `indexing_category` jest transportem Doctrine w tej samej bazie, jak
  `indexing_finalize`. Wiadomość paczki zapisuje się na połączeniu transakcji kroku, więc paczka, wiersz rejestru,
  kursor i następny krok powstają razem albo wcale. Mechanizm jest ten sam co przy wysyłce `FinalizeSearchRebuild`
  w transakcji przejścia.
  - Wycofany krok nie zostawia paczki.
  - Zatwierdzony krok nie gubi paczki.
  - Paczka nie wyprzedza wiersza rejestru.
- **Konsument.** Handler paczki na `indexing.bus` (bez transakcji wokół ES), w `worker-indexing`. Ma tę samą kolejność
  co handler paczki przebudowy:
  1. czyta przebieg bez blokady. Przebieg nieznany albo zakończony kończy się bez zapisu;
  2. `reindexMany(ids)`: oba aliasy (D9), wersja D10, potem unieważnienie produktów paczki;
  3. rozlicza paczkę w jednej krótkiej transakcji:
     - blokuje wiersz przebiegu;
     - wykonuje `UPDATE … SET done_at WHERE run_id, batch, ids_hash = :odcisk AND done_at IS NULL`;
     - 0 wierszy przy paczce już rozliczonej o tym odcisku: bez skutku. 0 wierszy przy paczce, której producent nie
       zarejestrował: `failed`;
     - 1 wiersz: `done_batches + 1`. Gdy `total_batches IS NOT NULL AND done_batches = total_batches`, kończy przebieg
       i woła `invalidateCatalog()`. Błąd unieważnienia wycofuje rozliczenie, a transport ponawia paczkę;
       powtórny zapis jest nieszkodliwy.
- **Idempotencja.**
  - Kopia kroku producenta: warunek `next_batch` pod blokadą wiersza, jak dziś.
  - Kopia paczki (ponowienie, `redeliver_timeout`, `failed-retry`): zapis z aktualnego stanu z nowszą wersją,
    a rozliczenie raz dzięki `done_at IS NULL`.
- **Koniec produkcji przed końcem przebiegu.** `total_batches` jest puste do pustej strony producenta, więc żadna
  paczka nie zakończy przebiegu wcześniej. Producent i ostatnia paczka sprawdzają komplet pod blokadą wiersza
  przebiegu, więc dokładnie jedno z nich go zauważa w każdej kolejności, jak w „Przebieg i rejestr”. Poddrzewo bez
  produktów kończy się na pierwszym kroku (`total_batches = 0`).
- **Ponowienia i błędy.**
  - Błąd przejściowy ponawia transport (1, 3, 9, 27, 81 s, jak `indexing`), potem `failed`.
  - Przebieg zostaje wtedy niezakończony. Wznawia go `failed-retry`, a w ostateczności naprawia go `catalog:reindex`,
    jak dziś.
  - `redeliver_timeout` wynosi 300 s i trafia do `app.messaging.redeliver_timeouts`.
- **Restore.** Paczki są w bazie, więc odtworzenie daje spójny stan przebiegu, paczek i kroku z chwili kopii. Czyszczenie
  kolejek RabbitMQ ich nie gubi. Po przebudowie z Joba `restore` przebieg kończy się normalnie.
- **Dwie zmiany drzewa naraz** to dwa przebiegi z osobnymi wierszami paczek (klucz `(run_id, batch)`), a oba się kończą.
- **Kolejność obsługi.** `worker-indexing` konsumuje `indexing_finalize indexing_category indexing`, więc paczka
  kategorii nie czeka za paczkami przebudowy.

### Alert zaległości

**Niezrealizowane.** Dziś `app:messaging:check` (`queue-check`) czyta tylko bazę: zgłasza niepuste `failed` i kolejkę
Postgresa, której najstarsza gotowa wiadomość czeka dłużej niż `app.messaging.stalled_after_seconds` (600 s). Kolejek
RabbitMQ nie ocenia. Projekt:

- `app:messaging:check` (`queue-check`) czyta z API zarządzania RabbitMQ kolejki `events` i `notifications`. Najstarsza gotowa wiadomość (`head_message_timestamp`) starsza niż 10 min daje stan niezdrowy
  i alert jak dziś.
- Kolejka `indexing` jest oceniana tylko pod kątem braku konsumenta przy niepustej kolejce. Przebudowa legalnie trzyma
  w niej tysiące paczek i ma własny sygnał (heartbeat, `--wait`).
- `indexing_category` jest kolejką Postgresa, więc ocenia ją istniejące sprawdzenie wieku kolejek bazy. Własny próg
  to 3600 s, czyli dwukrotność W18, bo przeniesienie działu legalnie trzyma paczki do 30 min. Pozostałe kolejki bazy
  zostają przy 600 s.
- Lista kolejek jest zamknięta:
  - kolejka spoza listy daje ostrzeżenie;
  - kolejka z listy nieobecna w brokerze to błąd;
  - niedostępne API zarządzania to błąd sprawdzenia, nigdy stan zdrowy.

### Pomiar i akceptacja PERF-6

- Wszystkie pomiary biegną na istniejącym lokalnym pełnym profilu `server`, bez ponownego generowania danych, w oknach
  uzgodnionych z sesjami PERF. Jeden pomiar akceptacyjny na worf.pl wykonuje PERF-9. Pełny reindeks na worf.pl
  odbywa się tylko przy zmianie definicji indeksu.
- **PERF-6-1:** przebudowa `--async --wait` po PERF-1 przy 1, 2 i 4 replikach `worker-indexing`, B = 500, w istniejącym
  budżecie zasobów. Raport podaje:
  - tempo (mediana ze środkowych 80% przebiegu) i czas;
  - odczyty z dysku Postgresa na dokument;
  - skalowanie z liczbą replik;
  - spełnienie kryterium 12 i lukę do W19.

  Pomiar przebudowy synchronicznej po PERF-1 jest punktem odniesienia.
- **Przed falą zdarzeń (PERF-6-5):** W16 przy 50 zmianach/s, W17 (D6), W18 (przeniesienie działu z 20% katalogu, W1
  próbkowane w trakcie) i W13 po każdym, na rewizji sprzed zmian.
- **Po zmianie (PERF-6-10):** W13, W16–W19, W19a i F1 (tworzenie produktów i zmiany w trakcie przebudowy przy 4
  replikach), W16 przy `refresh_interval` 1 s i 5 s (D11) oraz czas okna przełączenia (D8). Raport podaje dla każdego
  wymagania wartość zmierzoną, rozrzut trzech przebiegów, komendę i spełnienie wprost. Do raportu nie twierdzimy, że
  wymagania są spełnione. Wynik lokalny nie jest wynikiem worf.pl.
- Bez nowego narzędzia pomiarowego: k6 i `load/`, logi `search_rebuild`, Grafana (tylko odczyt), API zarządzania
  RabbitMQ.
- Raportów PERF-6-1, PERF-6-5 i PERF-6-10 nie ma w `docs/reports/`. Część zrealizowaną mierzą porównawczo
  `perf-6-verification-2026-12-04.md`, `perf-6-batching-2026-12-04.md` i `perf-6-stability-2026-12-05.md`, a sklep
  na worf.pl po wdrożeniu `perf-shop-worf-2026-12-05.md` (pojedynczy przebieg).

### Scenariusze błędów PERF-6

Wiersze oznaczone D8, D10, D15 albo „alert” opisują projekt niezrealizowanych części.

| Zdarzenie | Skutek |
|---|---|
| Błąd przejściowy ES, ofert, Varnisha albo sklepu we wsadzie | Odrzucenie całego wsadu (strony unieważnione przed odrzuceniem, gdy zawiódł zapis), ponowienia strategii `events`, potem `failed`, które zgłasza `queue-check` |
| Worker `worker` zabity z niepełnym wsadem | Niepotwierdzone wiadomości wracają; powtórka nieszkodliwa |
| Dwie repliki odświeżają ten sam produkt | Wygrywa wyższa wersja, czyli czas sprzed późniejszego odczytu (zegar procesu; D10 zastąpiłby go sekwencją) |
| Błąd trwały jednego produktu we wsadzie | Do `failed` trafiają tylko zdarzenia, które reindeksowały ten produkt; reszta wsadu potwierdzona |
| Zdarzenie bez trasy w exchange | Błąd relaya, ponowienie, potem `failed`; nie ginie |
| Seria 100 tys. zdarzeń produktu | E-maile w `notifications` bez czekania; zaległość `events` w alercie po progu (alert) |
| Produkt utworzony w trakcie przebudowy (przed kursorem producenta i za nim, ze zdarzeniem opóźnionym do po przełączeniu) (D8) | W nowym indeksie przed przełączeniem (paczka, alias przebudowy albo okno z dziennika); przebudowa kończy się powodzeniem |
| Tworzenie w oknie przełączenia (D8) | Czeka na koniec okna i się udaje; zdarzenie pisze przez alias do nowego indeksu |
| Dokument bez produktu w nowym indeksie (także powyżej ostatniego identyfikatora) (D8) | `_count` większe od liczby produktów: `failed`, nowy indeks usunięty, alias bez zmian |
| Proces finalizacji zabity w oknie (D8) | K2 znika z sesją; ponowienie `activating` powtarza okno |
| Odczyt wykonany później niż pobranie wyższej wersji innego procesu (D10) | Stan przejściowy do własnego odświeżenia zmiany (D10, G) |
| Restore kopii z niższą sekwencją (D10) | Przebudowa z Joba `restore` daje indeks z wersjami odtworzonej sekwencji |
| Paczka kategorii ponowiona albo powtórzona (D15) | Zapis nieszkodliwy, rozliczenie raz |
| Krok producenta kategorii wycofany (D15) | Paczka, wiersz rejestru i następny krok wycofane razem (transport Doctrine) |
| API zarządzania RabbitMQ niedostępne (alert) | `queue-check` kończy się błędem, nie stanem „zdrowe” |
| Dwie zmiany drzewa naraz | Dwa przebiegi kategorii (osobne wiersze `catalog_category_reindex`), oba się kończą |

### Model zagrożeń PERF-6

Bez zmian wobec części zrealizowanej (klucz typu, walidacja UUID, wiadomość bez indeksu, logi bez danych produktów). Klucz
trasy zdarzenia pochodzi z klasy po stronie relaya, a wsad cen i stanów nie dodaje wiadomości: zdarzenia niosą identyfikatory wariantów walidowane jako UUID,
a `GetVariants` przyjmuje ich najwyżej 1000.

### Przejście (etap demo)

- Wdrożenie odbywa się z przestojem zdarzeń. E-mail wychodzi tylko z kopii w `notifications`, więc przed wdrożeniem
  kolejki `events` i `failed` nie mogą trzymać zdarzeń zamówienia zapisanych przed podziałem kolejek (tylko cel
  `events`): ich e-mail by nie wyszedł.
- W czasie rolloutu stary pod `worker` (`outbox events`) nie zna transportu `notifications`: wiersz outboxa z tym celem
  zawodzi i czeka na ponowienie strategią `outbox`, aż weźmie go nowy `worker-relay`, więc e-mail nie ginie.
- Licznik outboxa (pulpit, `app:messaging:check`) liczy wiersze, więc zdarzenie zamówienia z e-mailem liczy się dwa razy.
- Niezrealizowane (D10): sekwencja wersji startuje powyżej dzisiejszych wersji, więc pełny reindeks nie jest
  potrzebny. W czasie tego wdrożenia wszystkie procesy piszące do indeksu są jednorazowo zatrzymane, więc stary i nowy
  kod nie piszą naraz. Cofnięcie wersji przez D10 to zmiana niezgodna: procedura „Cofnięcie wersji” z odtworzeniem
  kopii albo `generate PROFILE=seed`.
- Nie zapewniamy zgodności ze starą wersją wiadomości.

### Poza zakresem PERF-6

- treść dokumentu i zapytania wyszukiwarki;
- zasoby Postgresa i ES (PERF-1, z wyjątkiem wariantu wybranego w D13);
- purge celowany przy zmianie drzewa (PERF-3);
- operacje zbiorcze cen (D7);
- wiele replik sklepu (PERF-5);
- nowy eksporter metryk.

### Kryteria akceptacji PERF-6

Kryteria 1, 2, 3, 8 i 9 dotyczą niezrealizowanych D8, D10, D15 i alertu zaległości.

1. **F1.** Produkt utworzony w trakcie przebudowy synchronicznej i asynchronicznej, z identyfikatorem przed i za
   kursorem producenta, ze zdarzeniem tworzenia wstrzymanym do po przełączeniu, jest w nowym indeksie w chwili
   przełączenia, a przebudowa kończy się powodzeniem. Tworzenie w oknie przełączenia czeka i się udaje (test wstrzymuje
   okno). `CreateProduct` nie odpowiada 409 z powodu przebudowy, a w trakcie `setup` i `reset` nadal
   odpowiada 409.
2. Okno przełączenia wykrywa brakujący dokument (`_count` mniejsze) i dokument bez produktu, także o identyfikatorze
   powyżej ostatniego identyfikatora Postgresa (`_count` większe): `failed`, alias bez zmian. Wynik nie zależy od
   zaległości zdarzeń ani od odświeżenia indeksu. Proces zabity w oknie: ponowienie kończy się poprawnie.
3. Wersja pochodzi z sekwencji z `CACHE 1`, pobranej przed odczytem we wsadzie, paczce, stronie przebudowy
   i oknie przełączenia, poza transakcją. Testy:
   - przeplot dwóch procesów z odczytem później niż wyższa wersja: zmiana jest w indeksie po własnym odświeżeniu;
   - spóźniony odczyt z niższą wersją nie nadpisuje dokumentu;
   - odtworzenie kopii z niższą sekwencją i przebudowa: zmiana po odtworzeniu jest w indeksie;
   - migracja startuje powyżej wersji z zegara;
   - runbook ma krok jednorazowego zatrzymania procesów piszących do indeksu przy wdrożeniu migracji.
4. Wsad cen i stanów daje:
   - jedno zapytanie `GetVariants` i jeden odczyt migawek oraz jedno wywołanie ofert;
   - jeden `_bulk` (`reindexMany`: dla każdego dokumentu pozycja aliasu przebudowy, potem aliasu);
   - jedno unieważnienie na wsad: tagi bez powtórzeń, w częściach po najwyżej 100.

   Powtórzone produkty zapisuje raz. Błąd trwały jednego produktu odrzuca tylko jego zdarzenia (`reindexEach`),
   a błąd przejściowy po unieważnieniu stron odrzuca cały wsad. Dwa żądania z `wait_for` i testy W19a dla nich
   dotyczą D9 (niezrealizowane).
5. Opóźnienie wsadu: wsad ma najwyżej 100 zdarzeń, a najstarsze czeka najwyżej 1 s od pierwszej wiadomości wsadu
   plus bezczynność workera (test `BoundedWaitBatch` z zegarem; wymuszone 30 s nigdy nie decyduje).
6. E-maile obsługuje `notifications` także przy zaległości `events`. Klasy kierowane na
   `notifications` równają się klasom zdarzeń handlerów e-mail.
7. Każdy transport poza `failed` ma konsumenta w compose i w chartcie. Workery komend konsumują tylko swoje
   transporty.
8. Reindeks kategorii idzie paczkami na transport Doctrine `indexing_category`, wysyłanymi w transakcji kroku
   producenta, z rozliczeniem raz i jednym `invalidateCatalog()` po końcu produkcji i ostatniej paczce w każdej
   kolejności. W trakcie przebudowy nie czeka za paczkami `indexing` (test kolejności obsługi). Testy: wycofany krok
   nie zostawia paczki, kopia paczki liczy się raz, obca paczka trafia do `failed`.
9. `queue-check` zgłasza:
   - wiek `events` i `notifications` ponad próg;
   - brak konsumenta niepustej `indexing`;
   - wiek `indexing_category` ponad 3600 s (próg tej kolejki bazy);
   - niedostępne API zarządzania;
   - kolejkę z listy nieobecną w brokerze (z ostrzeżeniem dla kolejek spoza listy).
10. `make check` i testy wszystkich dotkniętych aplikacji przechodzą.
11. **Wydajność:** raporty PERF-6-1 i PERF-6-10 na lokalnym `server` podają W13, W16–W19, W19a i F1 z wartościami
    i spełnieniem wprost. Akceptację na worf.pl daje PERF-9.

### Dokumentacja PERF-6 (zadania razem z kodem)

- `docs/features/search/spec.md`: wersja z sekwencji, dwa żądania z `wait_for`, dziennik utworzeń i okno przełączenia,
  wyzwalacze przez wsad, tworzenie produktu w trakcie przebudowy.
- `docs/features/catalog-admin/spec.md`: usunięcie odmowy 409.
- `docs/features/async-reliability/spec.md`: workery, kolejki, alert RabbitMQ.
- Ta specyfikacja: przeniesienie części PERF-6 do stanu obecnego po implementacji.
- `apps/api/CLAUDE.md`, `infra/k8s/CLAUDE.md` i runbook: workery, repliki, jednorazowe zatrzymanie zapisów do
  indeksu przy przejściu, cofnięcie wersji przez D10.

### Ryzyka PERF-6

- **Odczyt z dysku Postgresa nie skaluje się z liczbą replik.** Wtedy decyduje D13, a gdy żaden wariant nie wystarcza,
  powstaje raport z wariantami.
- **Czas okna przełączenia przy 10 mln** (D8) jest niezmierzony (głównie `count(*)` i `_refresh`). Tworzenie
  produktu czeka tyle, ile trwa okno. Gdy pomiar pokaże czas bliski limitu żądania panelu, decyzję podejmuje właściciel.
- **`wait_for` (D9) ogranicza przepustowość procesu.** Kompensują to rozmiar wsadu i repliki `worker`.
- **Relay jako wąskie gardło W17.** E-mail czeka w outboxie za wcześniejszymi zdarzeniami. Gdy pomiar pokaże zaległość
  outboxa ponad 60 s, wariant zapasowy to osobna kolejka outboxa dla zdarzeń z handlerami `notifications` (decyzja
  właściciela).
- **Pamięć węzła.** Nowe Deploymenty (`worker-relay`, `worker-notifications`) muszą zmieścić się w budżecie PERF-1.
- **Kolejność e-maili jednego zamówienia przy kilku replikach relaya albo `worker-notifications`** może się zmienić.
  To ryzyko przyjęte, bo zdarzenia jednego zamówienia dzielą sekundy.
