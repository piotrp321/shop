# ASYNC-INDEXING i PERF-6: plan zadań

Specyfikacja: `docs/features/async-indexing/spec.md` (część zrealizowana i sekcja „PERF-6”). Zadania 1–6 ASYNC-INDEXING
są zrobione (PR #988). Ich treść jest w historii gita, a plan zawiera tylko zadania PERF-6. Dawne zadanie 7 (pomiar)
to PERF-6-1. Epik prowadzi główna sesja Claude Code z natywnymi subagentami. Epik ma jedną gałąź (poza `epic/*`) z PR-em
do `main` otwartym od początku jako szkic. Każde zadanie realizuje subagent we własnym worktree na gałęzi zadania, a sesja
orkiestrująca merguje gotowe gałęzie zadań do gałęzi epiku i wypycha ją. Zadania nie mają własnych PR. Zadania jednej
fali z listą `parallel_with` mogą iść naraz. Plan jest dokumentem roboczym: po ukończeniu epiku usuń go.

## Status

| Fala | Zadania | Status |
|---|---|---|
| — | ASYNC-INDEXING 1–6 (pomiar przyczyny, kryterium 12, przebudowa asynchroniczna) | zrobione: raport 2026-11-26, PR #988 (`b02aa187`), wdrożone 2026-11-29 (`f632d312`) |
| — | ASYNC-INDEXING 7 (pomiar na serwerze) | R = 4 zrobione 2026-11-29: 1 h 56 min, 1450 dok./s, kryterium 12 spełnione (`docs/reports/async-indexing-server-2026-11-29.md`); 1 i 2 repliki nie mierzone, 8 replik czeka na #997 |
| — | Audyt 2026-12-04, punkty 8 i 9 (część PERF-6-6 i PERF-6-8 bez wsadu zdarzeń i bez `indexing_category`) | jeden handler ceny i stanu (jeden `GetVariant`, reindeks, potem unieważnienie); partia reindeksu kategorii jednym `_bulk` przez `reindexMany`/`indexMany` |
| — | Audyt 2026-12-04, punkt 10 (część PERF-6-7 bez `--fetch-size` relaya) | kolejka `notifications` przez routing zdarzeń zamówienia (bez exchange'a `topic`), `fromTransport` każdego handlera `event.bus`, workery `worker-relay`, `worker`, `worker-notifications` z replikami w chartcie |
| 1 | PERF-6-1 + **brama A**: właściciel decyduje o optymalizacji odczytu (D13) i o kolejności fal | |
| 2 | PERF-6-2, PERF-6-5 | |
| 3 | PERF-6-3 | |
| 4 | PERF-6-4 (tylko po decyzji w bramie A; bez niej oznaczone jako pominięte) | |
| 5 | PERF-6-6 | |
| 6 | PERF-6-7 | |
| 7 | PERF-6-8 | |
| 8 | PERF-6-9 | |
| 9 | PERF-6-10 | |

Kolumnę „Status” (zmergowane do gałęzi epiku, commit) uzupełnia sesja orkiestrująca po merge'u gałęzi zadania.

Start: wyłącznie po decyzji właściciela, podjętej po wynikach bieżących epików (PERF-6 nie jest przyspieszany).
Pierwszy jest pomiar PERF-6-1. Pomiary (PERF-6-1, PERF-6-5, PERF-6-10) biegną na istniejącym lokalnym pełnym profilu
`server`, bez generowania danych, w oknach uzgodnionych z sesjami PERF. Akceptacja na worf.pl odbywa się w PERF-9.
Fala zdarzeń (PERF-6-5 … PERF-6-9) może ruszyć później niż przebudowa (PERF-6-2 … PERF-6-4), jeśli tak zdecyduje
właściciel w bramie A.

## Praca szeregowa

- PERF-6-2, PERF-6-3, PERF-6-4: `apps/api/src/Catalog/Application/Search/` (przebudowa, `ProductIndexing`, wersja,
  finalizacja) i `docs/features/search/spec.md`.
- PERF-6-6, PERF-6-7, PERF-6-8: `apps/api/config/packages/messenger.yaml`, `infra/docker-compose.yml`, chart
  (`values.yaml`, workery) oraz `apps/api/CLAUDE.md`.
- PERF-6-8 przed PERF-6-9: oba zmieniają konfigurację kolejek bazy w `apps/api/config/services.yaml` (`redeliver_timeouts`
  i próg wieku `indexing_category`).
- PERF-6-3 i PERF-6-4 przed PERF-6-6: wsad zdarzeń używa wersji z sekwencji i tych samych plików Catalog
  (`ProductIndexing`, źródło migawek).

## Część zrealizowana: stan kodu wobec specyfikacji

Zadania 2–6 (#988) wdrożyły część zrealizowaną z poniższymi ustaleniami. Są one stanem kodu, a PERF-6-2 przenosi je do
specyfikacji:

- **Alias przebudowy (W19a, M5).** `createIndex` tworzy indeks z aliasem `<alias>-rebuild` (zapisy pojedyncze trafiają do
  budowanego indeksu), `activate` zdejmuje go w żądaniu przepięcia, usunięcie indeksu usuwa go z indeksem. Przebieg
  asynchroniczny trzyma alias przebudowy na `target_index` od startu do `activate`, więc zapisy pojedyncze w trakcie paczek
  i finalizacji trafiają do nowego indeksu bez nowego kodu. Nieudany i przerwany przebieg usuwa `target_index` (z aliasem).
- **Tworzenie produktu w trakcie przebudowy (#982).** Dziś `CreateProduct` bierze współdzieloną blokadę transakcji na
  kluczu `SearchIndexRebuildLock`, a przebudowa trzyma ją na wyłączność przez całą pracę. Przebieg asynchroniczny zwalnia
  blokadę po starcie, więc reguła „trwa przebudowa” to: blokada zajęta **albo** istnieje aktywny przebieg. Sprawdza to
  `PostgresSearchIndexRebuildLock` w obu metodach (`tryAcquire`: blokada, potem brak aktywnego przebiegu, inaczej zwolnienie
  i odmowa; `tryShareInTransaction`: blokada współdzielona, potem osobnym zapytaniem brak aktywnego przebiegu, więc odczyt
  widzi wiersz zatwierdzony przed zwolnieniem blokady startu). Dzięki temu `setup`, `reset`, przebudowa synchroniczna
  i `CreateProduct` odmawiają w trakcie przebiegu bez zmian u wołających (kryterium 9 i dokładna weryfikacja liczby).
- **Pozycje przestarzałe.** `write` nie traktuje 409 (zapis pojedynczy przez alias przebudowy był nowszy) jako błędu, więc
  `ProductBatchIndexer` liczy paczkę jako zapisaną w całości; licznik `documents` przebiegu = suma migawek paczek.
- **Weryfikacja.** `verify` (interwał odświeżania, `refresh`, zdrowie, dokładna liczba, skrót definicji) zostaje bez zmian
  i jest etapem `finalizing`; katalog nie usuwa produktów, a tworzenie jest wstrzymane, więc dokładna równość obowiązuje
  także w trybie asynchronicznym.
- **Termin Joba `reindex` (#981, 12 h)** zostaje; `make -C infra/k8s reindex` woła `catalog:reindex --async --wait`
  i skaluje `worker-indexing`.
- **Uproszczenia wobec specyfikacji (bez zmiany zachowania):** rejestr typów jest częścią `IndexDocumentsHandler`
  (bez osobnej klasy `DocumentIndexers`); warstwa ogólna leży w `Shared\Infrastructure\Indexing` (Shared nie ma warstwy
  Application dostępnej z Catalog, Deptrac bez zmian); przebieg nie ma agregatu ORM: stan i przejścia to warunkowe
  `UPDATE` DBAL w `DbalSearchRebuildRuns` (rekordy tylko definiują schemat, wzorzec `DbalCategoryReindexRuns`, wpis na liście
  wyjątków w `apps/api/CLAUDE.md`), a dozwolone statusy są w enumie `SearchRebuildStatus`; finalizacja idzie wprost
  `indexing.bus` w jawnej transakcji DBAL (wiersz transportu Doctrine na tym samym połączeniu dołącza do transakcji bez
  `BusNameStamp`); jeden parametr rozmiaru paczki (`app.search.indexing_batch_size` z `SEARCH_INDEX_BATCH_SIZE`) zastępuje
  `app.search.batch_size` dla obu trybów; `activating` z nieczytelnym aliasem ponawia wiadomość (status zostaje etapem),
  zamiast kończyć `failed`.

## Zadania

```json
{
  "schema_version": 1,
  "epic": "PERF-6",
  "spec": "docs/features/async-indexing/spec.md",
  "tasks": [
    {
      "id": "PERF-6-1",
      "title": "Pomiar przebudowy asynchronicznej po PERF-1 przy 1, 2 i 4 replikach",
      "scope": "Spec: „Pomiar i akceptacja PERF-6” (PERF-6-1), kryterium 12, D13. Warunek: PERF-1 na main i lokalny pełny profil server (dane z PERF-7), bez generowania. Przebudowa catalog:reindex --async --wait przy 1, 2 i 4 replikach worker-indexing, B = 500, w istniejącym budżecie zasobów (limity z PERF-1 bez zmian), oraz jeden przebieg synchroniczny jako punkt odniesienia. Odczyt: logi search_rebuild (documents_per_second), Grafana (Postgres: odczyty z dysku na dokument, IOPS; ES; węzeł), czas finalizacji. Raport w docs/reports/. Nie zmienia kodu aplikacji.",
      "acceptance_criteria": [
        "Raport podaje dla każdego wariantu tempo (mediana ze środkowych 80% przebiegu), czas przebiegu, odczyty z dysku Postgresa na dokument i skalowanie wobec 1 repliki, z komendą każdego pomiaru",
        "Raport podaje wprost spełnienie kryterium 12 (T = 800 dok./s, C = 3 h 45 min przy 4 replikach) i lukę do W19 (60 min)",
        "Raport rozdziela zmierzone od hipotez, nie twierdzi niczego o worf.pl i kończy się pytaniami do bramy A (czy i który kandydat D13 do eksperymentu)"
      ],
      "risk": "FAST",
      "depends_on": [],
      "paths": [
        "docs/reports/"
      ],
      "parallel_with": []
    },
    {
      "id": "PERF-6-2",
      "title": "Tworzenie produktu w trakcie przebudowy: dziennik utworzeń i okno przełączenia zamiast odmowy (F1, D8)",
      "scope": "Spec: „Kompletność przy tworzeniu w trakcie przebudowy (D8)”, F1, kryteria 1 i 2. apps/api Catalog: tabela catalog_search_rebuild_created (migracja); CreateProductHandler przy fałszywym tryShareInTransaction() bierze współdzieloną blokadę transakcji drugiego klucza (K2) i dopisuje identyfikator do dziennika zamiast SearchIndexRebuildRunning; okno przełączenia pod wyłączną K2 (dziennik, _mget i zapis braków przez ProductBatchIndexer, _refresh, _count wobec count(*), activate, czyszczenie dziennika) w etapie activating przebudowy asynchronicznej i przed activate synchronicznej; verify w etapie finalizing bez sprawdzenia liczby, bez porównania documents z count(*). setup i reset biorą wyłączną blokadę trzeciego klucza (K3), a CreateProduct przy braku współdzielonej K3 nadal odpowiada 409 search-rebuild-running; opis tej odpowiedzi w kontrakcie panelu zmieniony na setup i reset (make -C apps/api openapi, make api-client), wołający (git grep: e2e/, load/, infra/k8s/smoke/, komunikat celu reindex). Przeniesienie do specyfikacji ustaleń z „Część zrealizowana: stan kodu wobec specyfikacji”. Pomiar czasu okna i oczekiwania tworzenia na lokalnym medium.",
      "acceptance_criteria": [
        "TDD: testy okna i dziennika przed implementacją nie przechodzą, po niej przechodzą (komendy i wyniki obu uruchomień w raporcie)",
        "Produkt utworzony w trakcie przebudowy synchronicznej i asynchronicznej (identyfikator przed i za kursorem producenta, zdarzenie tworzenia wstrzymane do po przełączeniu) jest w nowym indeksie w chwili przełączenia i przebudowa kończy się succeeded (prawdziwy ES)",
        "Tworzenie w trakcie okna (test wstrzymuje okno) czeka i się udaje; po przełączeniu jego zdarzenie pisze do nowego indeksu",
        "Brakujący dokument (_count mniejsze) i dokument bez produktu, także o identyfikatorze powyżej ostatniego identyfikatora Postgresa (_count większe), kończą przebieg failed, nowy indeks usunięty, alias bez zmian; dokument zapisany bez odświeżenia jest widziany przez _mget i liczony po _refresh",
        "Proces zabity w oknie: blokada K2 zwolniona, ponowienie etapu activating kończy się poprawnie; dwa handlery finalizacji naraz przełączają alias raz",
        "CreateProduct nie odpowiada 409 w trakcie przebudowy, a w trakcie setup i reset nadal odpowiada 409 (testy endpointu i obu kolejności z tworzeniem w toku); setup, reset i przebudowy nadal wykluczają się w obu kolejnościach",
        "Raport podaje zmierzony czas okna i oczekiwania tworzenia na medium oraz ekstrapolację do 10 mln oznaczoną jako hipoteza",
        "make check, testy API i admin przechodzą; OpenAPI panelu i klient TS wygenerowane w tym samym zadaniu"
      ],
      "risk": "CRITICAL",
      "depends_on": [
        "PERF-6-1"
      ],
      "paths": [
        "apps/api/src/Catalog/",
        "apps/api/tests/",
        "apps/api/openapi-admin.json",
        "apps/admin/src/api/",
        "apps/admin/src/",
        "e2e/",
        "infra/k8s/",
        "docs/features/search/spec.md",
        "docs/features/catalog-admin/spec.md",
        "docs/features/async-indexing/spec.md",
        "docs/reports/"
      ],
      "parallel_with": [
        "PERF-6-5"
      ]
    },
    {
      "id": "PERF-6-3",
      "title": "Wersja dokumentu z sekwencji Postgresa (D10)",
      "scope": "Spec: „Wersja dokumentu (D10)”, kryterium 3. Migracja: sekwencja catalog_search_document_version z CACHE 1 i startem = czas bazy w µs + 1 h. ProductIndexing::version przez port z adapterem DBAL (nextval na połączeniu Catalog) przed odczytem w reindex, stronie przebudowy synchronicznej, paczce i oknie przełączenia; usunięcie wersji z zegara procesu. Runbook: krok „zgoda użytkownika” jednorazowego zatrzymania wszystkich procesów piszących do indeksu (worker, worker-commands, worker-indexing, bez Jobów reindex, generate, open i restore) na czas wdrożenia z migracją, w istniejących celach infra/k8s; strategia wdrożeń bez zmian. Runbook infra/k8s/README.md, „Cofnięcie wersji”: cofnięcie przez tę zmianę tylko z odtworzeniem kopii albo reinitialize.",
      "acceptance_criteria": [
        "TDD: testy przed implementacją nie przechodzą, po niej przechodzą (komendy i wyniki obu uruchomień)",
        "Przeplot dwóch procesów (wstrzymany odczyt starszej wersji, zatwierdzona zmiana, nowszy odczyt): w indeksie zostaje dokument z nowszego odczytu, starszy dostaje 409 (prawdziwy ES i Postgres)",
        "Odczyt wykonany później niż pobranie wyższej wersji przez inny proces: po własnym odświeżeniu zmiany dokument ją zawiera (prawdziwy ES i Postgres)",
        "Wersja jest pobierana przed odczytem we wszystkich czterech ścieżkach (test kolejności wywołań) i poza transakcją bazy (isTransactionActive fałsz)",
        "Odtworzenie kopii z niższą wartością sekwencji i przebudowa: zmiana po odtworzeniu trafia do indeksu",
        "Test schematu: sekwencja ma CACHE 1; start migracji jest większy niż wersja z zegara sprzed migracji; runbook ma krok jednorazowego zatrzymania zapisów do indeksu, a chart nie zmienia strategii wdrożeń",
        "make check, testy API i make -C infra/k8s check przechodzą"
      ],
      "risk": "CRITICAL",
      "depends_on": [
        "PERF-6-2"
      ],
      "paths": [
        "apps/api/src/Catalog/",
        "apps/api/migrations/",
        "apps/api/tests/",
        "infra/k8s/",
        "docs/features/search/spec.md"
      ],
      "parallel_with": [
        "PERF-6-5"
      ]
    },
    {
      "id": "PERF-6-4",
      "title": "Optymalizacja odczytu przebudowy wybrana w bramie A (D13)",
      "scope": "Spec: D13. Tylko gdy właściciel w bramie A wybrał wariant na podstawie PERF-6-1 i eksperymentu pomiarowego (niecommitowany skrypt na lokalnym server, wynik w raporcie). Implementuje wyłącznie wybrany wariant; bez drugiej ścieżki produkcyjnej. Zakres i kryteria doprecyzowuje sesja orkiestrująca w planie przed startem zadania, po decyzji właściciela. Bez decyzji zadanie jest pomijane i wpisywane w Status.",
      "acceptance_criteria": [
        "Eksperyment ma raport w docs/reports/ z metodą, komendą i wynikiem każdego kandydata; decyzja właściciela jest wpisana w Status planu przed implementacją",
        "W kodzie jest jeden wariant odczytu; zbiór dokumentów po przebudowie jest taki sam jak przed zmianą (okno przełączenia zgodne, test na prawdziwym ES)",
        "TDD dla logiki odczytu (wyniki obu uruchomień); make check i testy API przechodzą"
      ],
      "risk": "CRITICAL",
      "depends_on": [
        "PERF-6-1",
        "PERF-6-3"
      ],
      "paths": [
        "apps/api/src/Catalog/",
        "apps/api/tests/",
        "docs/features/search/spec.md",
        "docs/reports/"
      ],
      "parallel_with": [
        "PERF-6-5"
      ]
    },
    {
      "id": "PERF-6-5",
      "title": "Scenariusze W16–W18 i pomiar przed falą zdarzeń",
      "scope": "Spec: „Pomiar i akceptacja PERF-6” (przed falą zdarzeń), D6. load/: scenariusz W17 (100 promocji po 1000 wariantów w tej samej minucie, zamówienie w trakcie, czas e-maila od occurredAt do wysłania, czas do zgodności sklepu), W18 (przeniesienie działu z ok. 20% katalogu i powrót, W1 próbkowane w trakcie), rozszerzenie istniejącego scenariusza zapisów do W16 przy 50 zmianach/s z opóźnieniem do widoczności; każdy kończy się kontrolą W13. Pomiar na lokalnym server na rewizji sprzed zmian zdarzeń. Raport w docs/reports/. Nie zmienia kodu aplikacji.",
      "acceptance_criteria": [
        "Scenariusze uruchamia się poleceniem opisanym w load/README.md; każdy kończy się kontrolą W13 i kodem niezerowym przy niezgodności, błędnej odpowiedzi albo przekroczeniu limitu czasu",
        "Skrypty mają testy logiki na ścieżce błędu (stos niedostępny, brak danych, niezgodny indeks), wynik obu ścieżek w raporcie zadania",
        "Raport podaje W16, W17, W18 i W13 z wartością, komendą i rozrzutem trzech przebiegów; niezmierzone oznaczone z powodem"
      ],
      "risk": "STANDARD",
      "depends_on": [
        "PERF-6-1"
      ],
      "paths": [
        "load/",
        "docs/reports/"
      ],
      "parallel_with": [
        "PERF-6-2",
        "PERF-6-3",
        "PERF-6-4"
      ]
    },
    {
      "id": "PERF-6-6",
      "title": "Wsadowe odświeżanie produktów, worker-refresh i unieważnienie po widoczności (D9, D14)",
      "scope": "Spec: „Wsadowe odświeżanie produktów”, „Budżet W16”, „Zapis wsadu (D9)”, kryteria 4, 5 i 7. Wiadomość RefreshProducts i transport AMQP product_refresh; tłumacze zdarzeń w Pricing, Inventory i Catalog zamiast par reindeks + unieważnienie; RefreshProductsHandler (BatchHandlerInterface, rozmiar i batch_max_wait z parametrów); ProductIndexing::reindexMany, ProductIndexer::indexMany (dwa _bulk, wait_for), StorefrontCache::invalidateProducts (po 100 tagów), ścieżka ofert bez limitu 48; usługa worker-refresh w compose i Deployment w chartcie (repliki, zasoby, --sleep), test konsumentów transportów.",
      "acceptance_criteria": [
        "TDD dla handlera, reindexMany, indexMany i invalidateProducts (wyniki obu uruchomień)",
        "Wsad: jeden odczyt migawek, jedno wywołanie ofert, dwa _bulk w kolejności alias przebudowy, potem alias z wait_for; unieważnienie po odpowiedzi drugiego; duplikaty raz; wynik każdej wiadomości osobno (zapisany, przestarzały, przejściowy, trwały, brak produktu)",
        "Testy W19a z PERF-2B przechodzą dla dwóch żądań, także z przepięciem aliasu między nimi",
        "Opóźnienie wsadu: pojedyncza wiadomość opróżniona najpóźniej po ok. 2 s, w strumieniu po batch_max_wait plus odstęp (test z workerem na stosie test_messaging)",
        "Każdy transport poza failed ma konsumenta w compose i w chartcie; make check, testy API i make -C infra/k8s check przechodzą"
      ],
      "risk": "CRITICAL",
      "depends_on": [
        "PERF-6-3",
        "PERF-6-4",
        "PERF-6-5"
      ],
      "paths": [
        "apps/api/src/Catalog/",
        "apps/api/src/Pricing/",
        "apps/api/src/Inventory/",
        "apps/api/src/Shared/",
        "apps/api/config/",
        "apps/api/tests/",
        "infra/docker-compose.yml",
        "infra/k8s/",
        "apps/api/CLAUDE.md",
        "docs/features/search/spec.md"
      ],
      "parallel_with": []
    },
    {
      "id": "PERF-6-7",
      "title": "Exchange topic, kolejka notifications i worker-relay (D14)",
      "scope": "Spec: „Kolejki i workery”, „Przejście”, kryteria 6 i 7. Nowy exchange typu topic z kluczem trasy z klasy, kolejka events wiąże #, transport notifications z powiązaniami klas handlerów Send* (fromTransport notifications), --fetch-size relaya; usługi worker-relay i worker-notifications w compose i chartcie; krok runbooka usuwający stary exchange i kolejkę.",
      "acceptance_criteria": [
        "E-mail zamówienia obsłużony przy zaległości events i product_refresh (test na stosie test_messaging)",
        "Zbiór powiązań kolejki notifications równa się zbiorowi klas handlerów z fromTransport notifications (test z kontenera, także przypadek handlera bez powiązania)",
        "Zdarzenie bez trasy kończy relay błędem z ponowieniem, nie znika",
        "worker-commands konsumuje tylko swoje cztery transporty; make check, testy API i make -C infra/k8s check przechodzą; runbook i infra/k8s/CLAUDE.md opisują przejście"
      ],
      "risk": "STANDARD",
      "depends_on": [
        "PERF-6-6"
      ],
      "paths": [
        "apps/api/config/",
        "apps/api/src/Shared/Infrastructure/Messaging/",
        "apps/api/src/Ordering/",
        "apps/api/tests/",
        "infra/docker-compose.yml",
        "infra/k8s/",
        "apps/api/CLAUDE.md"
      ],
      "parallel_with": []
    },
    {
      "id": "PERF-6-8",
      "title": "Reindeks kategorii paczkami na transporcie Doctrine indexing_category (W18, D15)",
      "scope": "Spec: „Reindeks kategorii (W18, D15)”, kryterium 8. Krok łańcucha na jobs w swojej transakcji wstawia wiersz catalog_category_reindex_batch, wysyła paczkę na transport Doctrine indexing_category (redeliver_timeout 300 s, wpis w app.messaging.redeliver_timeouts), przesuwa kursor i wysyła następny krok; pusta strona ustawia total_batches. Handler paczki na indexing.bus (reindexMany, unieważnienie produktów paczki, rozliczenie done_at IS NULL z odciskiem pod blokadą wiersza przebiegu, komplet: koniec przebiegu i jedno invalidateCatalog()). Migracja: total_batches i done_batches przebiegu kategorii, tabela paczek. worker-indexing konsumuje indexing_finalize indexing_category indexing (compose i chart).",
      "acceptance_criteria": [
        "TDD (wyniki obu uruchomień): wycofany krok producenta nie zostawia paczki ani wiersza; kopia kroku i kopia paczki liczą się raz; obca paczka trafia do failed; komplet wywołuje invalidateCatalog() raz w obu kolejnościach (ostatnia paczka przed i po końcu produkcji); poddrzewo bez produktów kończy się od razu; dwie zmiany drzewa naraz kończą się obie",
        "Paczka kategorii jest obsługiwana przed oczekującymi paczkami indexing (test kolejności obsługi na stosie test_messaging); krok łańcucha nie wykonuje zapisu do ES",
        "make check, testy API i make -C infra/k8s check przechodzą"
      ],
      "risk": "STANDARD",
      "depends_on": [
        "PERF-6-7"
      ],
      "paths": [
        "apps/api/src/Catalog/",
        "apps/api/config/",
        "apps/api/tests/",
        "infra/docker-compose.yml",
        "infra/k8s/",
        "apps/api/CLAUDE.md"
      ],
      "parallel_with": []
    },
    {
      "id": "PERF-6-9",
      "title": "Alert zaległości kolejek RabbitMQ",
      "scope": "Spec: „Alert zaległości”, kryterium 9. app:messaging:check czyta API zarządzania RabbitMQ: wiek (head_message_timestamp) events, product_refresh i notifications ponad 10 min, brak konsumenta niepustej indexing, zamknięta lista kolejek; własny próg wieku 3600 s kolejki bazy indexing_category (pozostałe kolejki bazy 600 s); dokumentacja async-reliability.",
      "acceptance_criteria": [
        "TDD (wyniki obu uruchomień): wiek ponad próg, brak konsumenta, niedostępne API zarządzania (błąd, nie zdrowe), kolejka z listy nieobecna (błąd), kolejka spoza listy (ostrzeżenie), indexing_category starsza niż 600 s, a młodsza niż 3600 s zdrowa, starsza niezdrowa",
        "Test na prawdziwym RabbitMQ: wiadomość z timestamp starszym niż próg daje stan niezdrowy",
        "make check i testy API przechodzą; docs/features/async-reliability/spec.md opisuje kolejki RabbitMQ w alercie"
      ],
      "risk": "STANDARD",
      "depends_on": [
        "PERF-6-8"
      ],
      "paths": [
        "apps/api/src/Backoffice/",
        "apps/api/src/Shared/Infrastructure/Messaging/Check/",
        "apps/api/config/services.yaml",
        "apps/api/tests/Integration/Backoffice/",
        "docs/features/async-reliability/spec.md"
      ],
      "parallel_with": []
    },
    {
      "id": "PERF-6-10",
      "title": "Pomiar po zmianie i akceptacja lokalna (W13, W16–W19, W19a, F1)",
      "scope": "Spec: „Pomiar i akceptacja PERF-6” (po zmianie), D11, kryterium 11. Na lokalnym server: przebudowa --async przy 4 replikach z tworzeniem i zmianą produktów w trakcie (W19, W19a, F1, czas okna przełączenia i oczekiwania tworzenia), W16 przy refresh_interval 1 s i 5 s, W17, W18 (także w trakcie przebudowy), W13 po każdym; trzy przebiegi. Raport w docs/reports/ z rekomendacją wartości domyślnych (repliki, rozmiary wsadów, --fetch-size, refresh_interval) do decyzji właściciela; ustawienie wartości to osobny PR po decyzji. Przeniesienie części PERF-6 specyfikacji do stanu obecnego.",
      "acceptance_criteria": [
        "Raport podaje dla W13, W16–W19, W19a i F1 wartość zmierzoną, rozrzut trzech przebiegów, komendę i spełnienie wprost; niespełnione wymaganie ma warianty do decyzji właściciela",
        "Raport porównuje z PERF-6-1 i PERF-6-5 na tej samej rewizji danych i nie twierdzi niczego o worf.pl",
        "Specyfikacja opisuje stan obecny (bez sekcji projektu), plan ma uzupełniony Status"
      ],
      "risk": "FAST",
      "depends_on": [
        "PERF-6-2",
        "PERF-6-3",
        "PERF-6-4",
        "PERF-6-6",
        "PERF-6-7",
        "PERF-6-8",
        "PERF-6-9"
      ],
      "paths": [
        "docs/reports/",
        "docs/features/async-indexing/spec.md",
        "docs/features/async-indexing/plan.md"
      ],
      "parallel_with": []
    }
  ]
}
```

## Weryfikacja (wspólna)

Każde zadanie z kodem: TDD (RED przed implementacją, komendy i wyniki obu uruchomień w raporcie), `make check` i testy
dotkniętych aplikacji, przy zmianie `infra/k8s` także `make -C infra/k8s check`. Skrypty i cele Makefile testujemy na
ścieżce błędu. Przegląd całej zmiany: `/code-review`, a QA współbieżności, przełączenia aliasu i wersji
agent `verifier`. Serwera nie dotykamy;
wdrożenie i pomiar na worf.pl wykonuje PERF-9 za zgodą właściciela.
