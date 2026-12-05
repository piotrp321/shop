---
name: search
description: "Elasticsearch w API: model indeksu produktów (tokeny faset, nested, jeden shard, mapping strict, analiza polska), zapytania i fasety w _msearch, zapis dokumentu z wersją external_gte i spójność z bazą, reindeksacja po zdarzeniach, przebudowa synchroniczna i asynchroniczna (alias, wachlarz paczek, finalizacja), request cache i testy na indeksie testowym. Użyj przed zmianą mappingu, zapytania, faset, indeksowania albo przebudowy indeksu."
---

# Wyszukiwanie: Elasticsearch

Zasady, które obowiązują zawsze, są w `apps/api/CLAUDE.md`: Elasticsearch to tylko model odczytu („Reguły modelu”),
indeks należy do Catalog, szkic jest dokumentem `draft`, zapis tylko przez `ProductIndexing::reindex` z wersją
`external_gte`, handlery czekające na indeks na `indexing.bus` bez transakcji („Infrastruktura”). Pełny opis
z decyzjami: `docs/features/search/spec.md` (model R, M1–M8) i `docs/features/async-indexing/spec.md` (przebudowa
asynchroniczna). Kod: `src/Catalog/Application/Search`, `src/Catalog/Infrastructure/Search`,
`src/Shared/Infrastructure/Indexing`. Pomiar na danych w skali: skill `perf`.

## Model indeksu

- Definicja to `ProductIndexDefinition` (`dynamic: strict`): pole spoza mappingu kończy zapis trwałym błędem, więc nowe
  pole dokumentu wymaga zmiany definicji i przebudowy.
- Zmiana treści dokumentu, której mapping nie pokazuje (pole, token, wartość pochodna z `ProductDocumentBuilder`
  i `ProductIndexDefinition::source()`), wymaga podniesienia `ProductIndexDefinition::DOCUMENT_VERSION` (to inna rzecz
  niż pole `version` dokumentu). Wymusza to test wzorcowy `ProductDocumentVersionTest`: nowy plik
  `golden/product-document-v<wersja>.json` i jego skrót w `RELEASED`; pliku wydanej wersji się nie edytuje.
- Warunki i fasety liczone są z tokenów produktu (`facets`, `buy_facets`, `pair_any`, `pair_buy`), a `nested`
  `variants` tylko tam, gdzie cena musi należeć do tego samego wariantu co opcja. Równoważność z warunkiem „ten sam
  wariant” stoi na regułach domeny: najwyżej 2 osie (`VariantAxes::MAX_AXES`) i unikalne krotki opcji
  (`ProductVariants`). Zmiana tych reguł (np. trzecia oś) wymaga zmiany modelu indeksu; budowa dokumentu odrzuca
  produkt, który ich nie spełnia (`SearchIndexError`), zamiast liczyć go błędnie.
- Tokeny i ich składnię buduje tylko `ProductFacetTokens`, wspólny dla zapisu i zapytań. Separatory U+001F (oś–wartość)
  i U+001E (para) są jednoznaczne, bo reguła `Text` odrzuca znaki sterujące; zapytania z prefiksem ucieczkują każdy
  znak poza literą i cyfrą, więc oś „Kolor” nie łapie „Kolor ramy”.
- Indeks ma zawsze jeden shard (`ProductIndexDefinition::SHARDS`); `SEARCH_SHARDS` różne od 1 jest odrzucane.
  Przy kilku shardach tracą dokładność ścieżka przepełnienia faset i ranking „Trafność”. Powrót do wielu shardów to
  decyzja właściciela z warunkami w specyfikacji („Ryzyka i ograniczenia”), nie zmiana wartości.
- Indeks jest posortowany po `sort_path`; `refresh_interval` z `SEARCH_REFRESH_INTERVAL` jest dynamiczny (nadaje go
  `catalog:search-index:setup`) i nie wchodzi do `definition_hash`. Skrót obejmuje mapping, analizę i sortowanie. Indeks niesie skrót i wersję
  formatu dokumentu w `_meta` (`definition_hash`, `document_version`) i jest bieżący, gdy oba są równe wartościom
  kodu (`isCurrent`).
- Analiza polska: `polish_text` z wtyczką `analysis-stempel` (własny obraz `infra/elasticsearch/Dockerfile`), podpola
  `folded` bez stemmera dla fraz bez polskich znaków.
- Szkic ma dokument `draft` (trwały tombstone, dokumentów się nie usuwa). Filtr `status: published` (zasada:
  `apps/api/CLAUDE.md`, „Infrastruktura”) stoi w `query`, żeby widziały go wyniki, `total` i agregacje.

## Aliasy `products` i `products-published`

- Ten sam indeks ma dwa aliasy: `<alias>` i `<alias>-published` z filtrem `term` `status: published`
  (`ElasticsearchSearchIndexMaintenance::publishedAliasOf()`; spec wyszukiwania, M9). Zasada, kto czyta przez który,
  jest w `apps/api/CLAUDE.md`, „Infrastruktura”.
- Filtr aliasu działa tylko przy wyszukiwaniu (`_msearch`, `_search`, `_count`); GET i `mget` po identyfikatorze go
  omijają, więc czytelnik sklepu nie używa odczytu po id. Warunek `status: published` w zapytaniu zostaje mimo filtra.
- Nowy indeks aliasu dostaje oba aliasy od początku, `setup` dodaje brakujący alias opublikowany, a przebudowa
  (synchroniczna i `--async`) przepina oba w jednym żądaniu `_aliases`, żeby sklep nigdy nie czytał dwóch indeksów.
- Nowa klasa z klientem Elasticsearcha dopisuje się z uzasadnieniem do
  `tests/Unit/Catalog/Search/ElasticsearchClientUsersTest.php`; test pada przy klasie spoza listy.

## Zapytania i fasety

- Listing to jedno `_msearch`: wyniki strony i grupy faset, każda grupa `size: 0` z własnym zestawem warunków
  w `query`; listing z frazą ma zamiast grup jedno wyszukiwanie faset `size: 0` z samą frazą w `query` i grupami jako
  agregacjami `filter`, bo strona z agregacjami ocenia każde trafienie frazy. Fraza pasuje najpierw dokładnie;
  drugie `_msearch` z literówkami idzie tylko, gdy fraza nie pasuje dokładnie do żadnego produktu w kategorii (bez
  warunków wariantu, żeby liczby faset zgadzały się z `total` po wyborze; spec, „Zapytanie”). Błąd którejkolwiek części to błąd całej odpowiedzi (503 albo 500), nigdy
  częściowe fasety.
- `terms` po tokenach ma `size` 10 000, więc przy jednym shardzie liczby są dokładne. Grupa z przepełnieniem
  (`sum_other_doc_count` > 0) jest liczona dokładnie dalszymi `_msearch` (osie, potem wartości), nigdy ucięta.
  Rozmiar 10 000 jest parametrem budowy zapytania (`ProductSearchQuery`), który testy zmniejszają, żeby przejść tę
  ścieżkę.
- Liczba przy wartości to liczba produktów (`reverse_nested` w agregacjach `nested`), nigdy wariantów. Limity
  10 osi i 30 wartości stosuje API przy budowie odpowiedzi.
- Okno wyników to 10 000 (`index.max_result_window`): strona za oknem jest pusta z prawdziwym `total`.
- Każde wyszukiwanie listingu poza stroną (fasety, zakres cen: `request_cache: true` w nagłówku `_msearch`,
  `ElasticsearchProductSearch::multiSearch()`; strona ma `false`, spec M6) korzysta z natywnego request cache Elasticsearcha, ważnego do odświeżenia indeksu;
  aplikacyjnego cache wyników ani materializowanych liczników nie ma. Odpowiedź listy trzyma Varnish najwyżej 60 s,
  więc przynależność do filtrów ceny i dostępności jest ewentualnie spójna (reindeksacja + TTL).

## Zapis dokumentu i spójność z bazą

- `ProductIndexing::reindex` czyta aktualny stan (DBAL Catalog i port `ProductOfferFacts`, którego adapter woła Cart
  `GetProductOffers`) poza `command.bus`, bez transakcji. Cena „od” i „możliwy do kupienia” są liczone tylko w Cart,
  więc indeks liczy je tak samo jak kafelek.
- Wersja dokumentu to znacznik czasu w mikrosekundach pobrany przed odczytem stanu: odczyt rozpoczęty później widzi
  co najmniej te same dane, więc wygrywa nowszy odczyt, a starszy zapis jest „przestarzały”. Kto wydziela zapis
  z odczytu, przekazuje wersję od wołającego (`ProductBatchIndexer::write(..., $version)`), nigdy nie bierze czasu po
  odczycie. Przesunięcie zegarów workerów na różnych hostach może przepuścić starszy odczyt; naprawia to następna
  zmiana albo przebudowa.
- Wyzwalacze: `ProductCreated` i `ProductChanged` (`IndexProduct`), `VariantPriceChanged` i `PromotionPricesChanged`
  (Pricing_Infrastructure), `StockLevelChanged` (Inventory_Infrastructure), wszystkie z `events`. Źródło `seed`
  potwierdzają bez pracy, bo `make seed` kończy się `catalog:reindex`. Błąd przejściowy (`SearchUnavailable`,
  `OfferFactsUnavailable`) ponawia wiadomość, `SearchIndexError` idzie od razu do `failed` (skill `messaging`).
- Błędy Elasticsearcha klasyfikuje `ElasticsearchErrorClassifier` (429, `es_rejected_execution_exception`, 502–504
  to `SearchUnavailable`).
- Zgodność indeksu z bazą po serii zapisów sprawdza się zapytaniem o konkretny wariant, nie pustą kolejką: wiadomości
  jeszcze w kolejce zapiszą ten sam albo nowszy stan (spec, „Weryfikacja wydajności”).

## Przebudowa

- Synchroniczna (`catalog:reindex`, też koniec `make seed`) i asynchroniczna (`--async [--wait]`) używają tego samego
  zapisu (`ProductBatchIndexer`) i przełączenia (`SearchIndexSwitch`: `activate`, `discard`, `deletePrevious`; weryfikacja: `SearchIndexMaintenance::verify`).
- Nowy indeks powstaje z `refresh_interval` `-1` razem z aliasem `<alias>-rebuild`; zapis pojedynczy (`ProductIndexer`)
  idzie jednym `_bulk` do obu aliasów z tą samą wersją (`require_alias`), więc zmiana w trakcie przebudowy nie ginie.
  404 i 409 pozycji aliasu przebudowy są pomijane. Paczki przebudowy piszą do indeksu po nazwie fizycznej.
- Przebudowa i reset katalogu biorą blokadę `SearchIndexRebuildLock` i odmawiają przy aktywnym przebiegu, także
  w finalizacji. `setup` (Job `migrate` każdego wdrożenia) przy zajętej blokadzie rozstrzyga po aktywnym przebiegu:
  indeks docelowy bieżący (`isCurrent`) i alias na dokładnie jednym indeksie to sukces bez zmian, więc wdrożenie
  zgodne przechodzi, a przebieg trwa; indeks innej wersji, blokada bez aktywnego przebiegu, alias na innej liczbie
  indeksów niż jeden i `--recreate` to odmowa. Reguły wdrożenia w trakcie przebudowy (migracja tylko dodająca, zakaz
  startu nowej przebudowy w trakcie wdrożenia, osierocony alias przebudowy): `docs/features/async-indexing/spec.md`
  i `infra/k8s/CLAUDE.md`. `CreateProduct` bierze współdzieloną blokadę tego klucza, więc tworzenie produktu
  w trakcie przebudowy to 409 `search-rebuild-running` (weryfikacja wymaga dokładnej liczby dokumentów).
- Zapis paczki próbuje zapisać pozycje przejściowe najwyżej 5 razy (odstępy 1, 2, 4, 8 s, w testach podmieniany `sleeper`); pozycja
  trwale odrzucona albo wyczerpane próby kończą przebudowę: nowy indeks usunięty, alias bez zmian. Postęp i ponowienia
  loguje kanał `search_rebuild`.
- Zmiana definicji: `setup` przy innym `definition_hash`, innej wersji formatu dokumentu (`_meta.document_version`)
  albo indeksie z więcej niż jednym shardem ostrzega i kończy się powodzeniem; do przebudowy listing jest niepoprawny, a zapisy do starego indeksu (`dynamic: strict`) trafiają do
  `failed`. Lokalnie po zmianie definicji jednorazowo `catalog:reindex`. Na serwerze to okno serwisowe za zgodą
  właściciela (`make -C infra/k8s reindex`, potem `failed-retry`; spec, „Infrastruktura”).

### Przebudowa asynchroniczna: wachlarz paczek

- Zasada wachlarza (każda paczka liczona raz, komplet przełącza przebieg do finalizacji w transakcji z jej
  wiadomością): `apps/api/CLAUDE.md`, „Infrastruktura”. Wykonanie (`DbalSearchRebuildRuns`): producent rejestruje
  wiersz każdej paczki zwykłym `INSERT`, a handler rozlicza ją w jednej transakcji warunkowym `UPDATE` przebiegu
  i warunkowym `UPDATE` tego wiersza.
- `IndexDocuments` (`documentType`, `ids`, `runId`, `batch`) idzie wprost na AMQP `indexing`, bez outboxa: zgubiona
  paczka zostawia przebieg niedokończony, a przebudowę się powtarza. Wiadomość nie niesie nazwy indeksu ani danych:
  handler czyta indeks docelowy z wiersza przebiegu, a dokumenty z bazy w chwili obsługi.
- `IndexDocumentsHandler` (Shared) wybiera `DocumentIndexer` po kluczu; nieznany klucz to `UnknownDocumentType`
  (błąd trwały). Shared nie zna Elasticsearcha ani przebiegu; wszystko o indeksie produktów jest w Catalog.
- Handler paczki: czyta przebieg bez blokady i kończy bez zapisu, gdy nie jest `producing`/`running`; zapisuje do
  `target_index` bez transakcji; rozlicza krótką transakcją. Paczka, której producent nie wysłał, to
  `ForeignRebuildBatch` (od razu `failed`).
- Paczka przed zapisem i finalizacja (także wznowiona w `verified` albo `activating`) sprawdzają wersję indeksu
  docelowego; inna wersja kończy przebieg `failed`. Zapis pojedynczy wersji nie sprawdza. Przypadki i wyjątki:
  `docs/features/async-indexing/spec.md`, „Wersja formatu dokumentu”.
- Finalizacja (`FinalizeSearchRebuild`, transport Doctrine `indexing_finalize`, `redeliver_timeout` 3600 s) przechodzi
  przez etapy `finalizing` → `verified` → `activating` → `activated` → `succeeded`; każdy etap jest idempotentny, a każde
  przejście to warunkowy `UPDATE … WHERE status = :widziany`, więc dwie kopie wiadomości (zwykłe po
  `redeliver_timeout`) nie przełączą aliasu dwa razy. `activate` oczekuje poprzedniego indeksu i po nim zawsze czyta
  alias.
- Narzędzia: `catalog:reindex:abort [--force]` (tylko `producing`/`running`), `catalog:reindex:resume` (zgubiona
  wiadomość finalizacji), `catalog:reindex:abort --restored` (po odtworzeniu bazy). Martwy przebieg to brak
  `heartbeat_at` dłużej niż `app.search.rebuild_stall_seconds`.
- Rozmiar paczki `SEARCH_INDEX_BATCH_SIZE` (domyślnie 500, `1..5000`) obowiązuje oba tryby; jedna wiadomość to jeden
  bulk.

## Testy

- Testy używają aliasu `test_products` (`config/services.yaml`, `when@test`), który `make -C apps/api init-test` tworzy
  od nowa przed testami.
- `SwitchableProductSearch` (`tests/Support`) pozwala testowi funkcjonalnemu wskazać indeks tymczasowy albo atrapę
  z błędem (klient z `disableReboot()`); `ResponseDroppingHttpClient` (`tests/Support/Search`) wysyła żądanie, a zwraca
  błąd sieci: niejednoznaczny wynik przekroczenia czasu.
- Poprawność faset sprawdza wyrocznia w PHP liczona wprost z definicji S2 na ręcznie zbudowanym katalogu przypadków
  brzegowych, drugi raz ze zmniejszonym rozmiarem `terms` (ścieżka przepełnienia); lista przypadków w specyfikacji,
  „Testy”. Nowy przypadek modelu dopisuje się do tego katalogu, nie do generatora danych demo.
- Pomiar `took` agregacji jest poza zwykłym `make test`: `SearchFacetsPerformanceTest` tylko z `SEARCH_PERF=1`
  (sposób uruchomienia w komentarzu testu).
- Wyścig zapisu z przepięciem aliasu testuje się na prawdziwym Elasticsearchu, ze wstrzyknięciem przepięcia między
  odczyt bazy a `_bulk`; wyścigi rozliczenia paczek na procesach (`SearchRebuildCountConcurrencyTest`).
