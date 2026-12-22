---
name: search
description: "Elasticsearch w API: model indeksu produktów (tokeny faset, nested, 4 shardy, mapping strict), zapytania i fasety w _msearch, zapis dokumentu z wersją external_gte, przebudowa indeksu synchroniczna i asynchroniczna (alias, wachlarz paczek, finalizacja) i testy na indeksie testowym. Użyj przed zmianą mappingu, zapytania, faset, indeksowania albo przebudowy indeksu."
---

# Wyszukiwanie: Elasticsearch

Zasady stałe: `apps/api/CLAUDE.md` („Reguły modelu”, „Infrastruktura”). Decyzje: `docs/features/search/spec.md`
(model R, M1–M9) i `docs/features/async-indexing/spec.md`. Kod: `src/Catalog/{Application,Infrastructure}/Search`,
`src/Shared/Infrastructure/Indexing`. Pomiar w skali: skill `perf`.

## Model indeksu

- `dynamic: strict`: pole spoza mappingu to trwały błąd zapisu, więc nowe pole dokumentu = zmiana definicji
  i przebudowa. Zmiana treści dokumentu niewidoczna w mappingu (pole, token, wartość pochodna) podnosi
  `ProductIndexDefinition::DOCUMENT_VERSION` (to nie pole `version` dokumentu); pilnuje tego `ProductDocumentVersionTest`
  (nowy `golden/product-document-v<wersja>.json` i skrót w `RELEASED`; pliku wydanej wersji się nie edytuje).
- Warunki i fasety liczą się z tokenów produktu, `nested` `variants` tylko tam, gdzie cena musi należeć do tego
  samego wariantu co opcja. Równoważność stoi na regułach domeny (najwyżej 2 osie, unikalne krotki opcji): zmiana
  (np. trzecia oś) wymaga zmiany modelu indeksu. Tokeny buduje wyłącznie `ProductFacetTokens`; prefiksy ucieczkują
  każdy znak poza literą i cyfrą, żeby oś „Kolor” nie łapała „Kolor ramy”.
- 4 shardy (`ProductIndexDefinition::SHARDS`, decyzja właściciela, nie konfiguracja). Zapytania zachowują wynik
  jednego indeksu: każdy `terms` o `size` mniejszym niż 10 000 ma `shard_size` 10 000 (marki, przepełnienie faset),
  a „Trafność” frazy i podpowiedzi idą z `search_type: dfs_query_then_fetch` (statystyki słów całego indeksu).
  Nowy `terms` albo nowe zapytanie punktowane `_score` dostaje to samo; testy porównują z modelem jednego indeksu.
- `refresh_interval` jest dynamiczny i nie wchodzi do `definition_hash`; indeks niesie `definition_hash`
  i `document_version` w `_meta` (`isCurrent`).
- Szkic ma dokument `draft` (trwały tombstone, nie usuwa się dokumentów); filtr `status: published` stoi
  w `query`, żeby widziały go wyniki, `total` i agregacje.

## Aliasy

- Indeks ma aliasy `<alias>` i `<alias>-published` (filtr `status: published`). Filtr działa tylko przy
  wyszukiwaniu: GET i `mget` po id go omijają, więc sklep nie czyta po id. Warunek w zapytaniu zostaje mimo filtra.
- Przebudowa przepina oba aliasy jednym `_aliases`.
- Nowa klasa z klientem Elasticsearcha trafia z uzasadnieniem do `ElasticsearchClientUsersTest`.

## Zapytania i fasety

- Listing to jedno `_msearch` (strona plus grupy faset `size: 0`); z frazą jedno wyszukiwanie faset z agregacjami
  `filter`. Drugie `_msearch` z literówkami idzie tylko, gdy fraza nie pasuje dokładnie do żadnego produktu.
  Błąd części to błąd całej odpowiedzi, nigdy częściowe fasety.
- `terms` ma `size` 10 000 (każdy shard oddaje wszystkie kubełki), więc liczby są dokładne; przepełnienie liczą dalsze
  `_msearch`. Request cache jest per shard: trafienie liczy się raz na shard.
  Rozmiar jest parametrem `ProductSearchQuery`, żeby testy zmniejszały go do tej ścieżki.
- Liczba przy wartości to liczba produktów (`reverse_nested`), nie wariantów.
- Okno wyników to 10 000: strona za oknem jest pusta z prawdziwym `total`.
- Poza stroną wyszukiwania listingu używają natywnego `request_cache` Elasticsearcha; aplikacyjnego cache wyników
  nie ma. Z Varnishem (do 60 s) filtry ceny i dostępności są ewentualnie spójne.

## Zapis dokumentu i spójność

- `ProductIndexing::reindex` czyta stan poza `command.bus`, bez transakcji. Cenę „od” i „możliwy do kupienia” liczy
  tylko Cart (`ProductOfferFacts`), indeks liczy tak samo jak kafelek.
- Wersja dokumentu to znacznik czasu pobrany **przed** odczytem stanu; kto wydziela zapis z odczytu, przekazuje
  wersję od wołającego (`ProductBatchIndexer::write(..., $version)`), nigdy nie bierze czasu po odczycie. Przesunięcie
  zegarów workerów może przepuścić starszy odczyt; naprawia je następna zmiana albo przebudowa.
- Błąd przejściowy (`SearchUnavailable`, `OfferFactsUnavailable`) ponawia wiadomość, `SearchIndexError` idzie od
  razu do `failed` (skill `messaging`). Źródło `seed` potwierdzają bez pracy (`make seed` kończy `catalog:reindex`).
- Zgodność indeksu z bazą po serii zapisów sprawdzaj zapytaniem o konkretny wariant, nie pustą kolejką.

## Przebudowa

- Synchroniczna (`catalog:reindex`) i asynchroniczna (`--async [--wait]`) dzielą zapis (`ProductBatchIndexer`)
  i przełączenie (`SearchIndexSwitch`).
- Nowy indeks ma `refresh_interval` `-1` i alias `<alias>-rebuild`; zapis pojedynczy idzie jednym `_bulk` do obu
  aliasów z tą samą wersją, więc zmiana w trakcie przebudowy nie ginie. Paczki piszą po nazwie fizycznej.
- Przebudowa i reset katalogu biorą `SearchIndexRebuildLock`. `setup` (Job `migrate`) przy zajętej blokadze: indeks
  docelowy bieżący i alias na jednym indeksie to sukces bez zmian, reszta to odmowa. `CreateProduct` w trakcie
  przebudowy to 409 `search-rebuild-running` (weryfikacja wymaga dokładnej liczby dokumentów). Wdrożenie w trakcie
  przebudowy: `docs/features/async-indexing/spec.md`, `infra/k8s/CLAUDE.md`.
- Pozycja trwale odrzucona albo wyczerpane próby (5, odstępy 1–8 s) kończą przebudowę: nowy indeks usunięty, alias
  bez zmian.
- Zmiana definicji: `setup` ostrzega i kończy się powodzeniem, a do przebudowy listing jest niepoprawny, zapisy
  trafiają do `failed`. Lokalnie jednorazowo `catalog:reindex`; na serwerze okno serwisowe za zgodą właściciela
  (`make -C infra/k8s reindex`, potem `app:messaging:failed-retry`).

### Wachlarz paczek

- Zasada: `apps/api/CLAUDE.md`, „Infrastruktura”. Rozliczenie paczki to jedna transakcja z warunkowym `UPDATE`
  przebiegu i wiersza paczki (`DbalSearchRebuildRuns`).
- `IndexDocuments` idzie wprost na AMQP, bez outboxa: zgubiona paczka zostawia przebieg niedokończony, przebudowę się
  powtarza. Wiadomość nie niesie indeksu ani danych; Shared nie zna Elasticsearcha, wszystko o produktach jest
  w Catalog.
- Paczka i finalizacja (też wznowiona) sprawdzają wersję indeksu docelowego; inna kończy przebieg `failed`.
- Finalizacja (`indexing_finalize`) idzie etapami, każdy idempotentny, przejście to `UPDATE … WHERE status = :widziany`:
  dwie kopie wiadomości nie przełączą aliasu dwa razy.
- Narzędzia: `catalog:reindex:abort [--force]`, `catalog:reindex:resume`. Martwy przebieg to brak `heartbeat_at`
  dłużej niż `app.search.rebuild_stall_seconds`.

## Testy

- Alias `test_products` tworzy od nowa `make -C apps/api init-test`. `SwitchableProductSearch` i
  `ResponseDroppingHttpClient` (`tests/Support`) dają indeks tymczasowy, atrapę z błędem i niejednoznaczny timeout.
- Fasety sprawdza wyrocznia w PHP na ręcznie zbudowanym katalogu przypadków brzegowych (też ze zmniejszonym
  `terms`); nowy przypadek modelu dopisuje się tam, nie do generatora demo.
- Wyścig zapisu z przepięciem aliasu testuje się na prawdziwym Elasticsearchu (`SearchRebuildCountConcurrencyTest`
  dla paczek). `SearchFacetsPerformanceTest` biegnie tylko z `SEARCH_PERF=1`.
