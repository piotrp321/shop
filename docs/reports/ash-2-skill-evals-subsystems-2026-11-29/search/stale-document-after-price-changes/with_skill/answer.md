# Stara cena „od” na listingu po zmianie ceny wariantu

Nic nie uruchamiałem i nie zmieniałem plików. Poniżej jest to, co wynika z kodu i specyfikacji (`docs/features/search/spec.md`, S11 i „Weryfikacja wydajności”).

## Jak to ma działać

Na listingu cenę biorą dwie różne warstwy. Najpierw trzeba ustalić, którą z nich widzisz.

**1. Cena „od” na kafelku** pochodzi z `GET /api/v1/product-offers`. Liczy ją Cart (`GetProductOffersHandler` → Pricing `GetCurrentPrices`, prosty DBAL `findMany`, bez cache w procesie).
- Odpowiedź leży w Varnishu: `s-maxage=3600`, tagi `catalog` i `product-<id>` (`ProductOffersController`).
- Po zapisie ceny `DoctrineVariantPriceRepository::save` wkłada `VariantPriceChanged` do outboxa w tej samej transakcji. Zdarzenie idzie na transport `events`, a tam `InvalidateStorefrontOnPriceChange` robi twardy purge `product-<id>` (`xkey.purge` w `infra/varnish/default.vcl`).
- Dopóki zdarzenie nie przejdzie przez outbox i kolejkę, kafelek pokazuje starą cenę. To działanie zgodne z projektem.

**2. Indeks ES** (filtr ceny, sortowanie po cenie, faseta `price`, `available`). Na to samo zdarzenie reaguje osobny handler, `ReindexProductOnPriceChange`, który woła `ProductIndexing::reindex`:
- wersja dokumentu to czas w mikrosekundach, pobrany **przed** odczytem stanu;
- potem następuje odczyt bazy i ofert z Cart (`QueryBusProductOfferFacts`), czyli „od” liczone tak samo jak na kafelku;
- zapis idzie z `version_type: external_gte` (`ElasticsearchProductIndexer`). 409 oznacza `Stale`, czyli „jest już nowszy odczyt”, i wiadomość zostaje potwierdzona.

Dalej obowiązują `refresh_interval` (1 s, w `prod` 5 s) i TTL odpowiedzi `/api/v1/products` w Varnishu (60 s). Purge `product-<id>` czyści listy, na których produkt już jest, ale może przyjść **przed** reindeksacją. Wtedy lista zostaje od razu zbuforowana ze starego indeksu i trzyma się do końca TTL. Specyfikacja (S11) przyjmuje to wprost: przynależność do filtrów i kolejność są ewentualnie spójne, najpóźniej po 60 s plus czas reindeksacji.

**Wniosek:**
- „Po jednej zmianie przez chwilę poprzednia cena” jest zgodne z projektem, o ile trwa krócej niż zaległość kolejki plus ~60 s.
- „Po dwóch szybkich zmianach zostaje starsza” to **błąd**. Model zakłada zbieżność do ostatniej zatwierdzonej ceny. Każda reindeksacja czyta bazę w chwili obsługi, a nowszy odczyt wygrywa niezależnie od kolejności wiadomości. Pusta kolejka nie jest do tego potrzebna.

## Gdzie szukać błędu: najpierw warstwa, potem przyczyna

Najpierw porównaj dla tego wariantu cztery miejsca, tylko odczytem:
1. cenę w bazie (`pricing_variant_price`);
2. dokument w ES (`_source` z `fromGross`/`variants` i `_version`; zapytanie o konkretny wariant z oczekiwaną ceną, a nie sprawdzanie pustej kolejki);
3. `/api/v1/product-offers` z API z pominięciem Varnisha;
4. to samo przez Varnish (nagłówki `X-Cache`, `Age`).

Na worf.pl rób to tylko celami `infra/k8s/Makefile`.

### a) Stara cena w bazie
To nie jest błąd wyszukiwania. Druga szybka zmiana z panelu niesie `expectedVersion`. Jeśli formularz wysłał nieaktualną wersję, `save` kończy się `PriceModifiedConcurrently`, w bazie zostaje pierwsza cena, a listing pokazuje ją poprawnie. Sprawdź w panelu, czy druga zmiana nie dostała 409.

### b) Baza aktualna, ES stary
Tu łamana jest gwarancja indeksu. Kandydaci:
- **Wiadomość w `failed`** (lokalnie `messenger:failed:show`, na serwerze `make -C infra/k8s failed`). `SearchIndexError` idzie do `failed` od razu, np. przy polu spoza mappingu (`dynamic: strict`) po zmianie definicji bez przebudowy.
- **Zdarzenie nie powstało albo zostało pominięte.** Handler celowo pomija źródła `Seed` i `TaxReconciliation`. Każda ścieżka zmiany ceny musi przejść przez `VariantPriceRepository::save`. Ścieżka zapisu z pominięciem repozytorium nie wyśle zdarzenia.
- **Wersja pobrana po odczycie.** Sprawdź wszystkich, którzy liczą wersję: `ProductIndexing::reindex`, `ProductSearchIndexRebuilder::fill`, `ProductRebuildBatch`, `ReindexCategoryBatchHandler`, a także wołających `ProductBatchIndexer::write(..., $version)`. Dziś wszyscy biorą czas przed odczytem. Każda zmiana, która odwróci tę kolejność, przepuści starszy odczyt przy dwóch równoległych wiadomościach. To dokładnie objaw „dwie szybkie zmiany”.
- **Rozjazd zegarów workerów na różnych hostach.** To znana, udokumentowana luka: naprawia ją następna zmiana albo przebudowa. Ma znaczenie tylko przy workerach na kilku węzłach.
- **Przebudowa w trakcie.** Zapis pojedynczy trafia do obu aliasów z tą samą wersją, a 409 aliasu przebudowy jest pomijane. Jeśli objaw występuje tylko w trakcie albo po przebudowie, szukaj tam.

### c) ES aktualny, kafelek stary (`product-offers` z Varnisha)
To moja **hipoteza do sprawdzenia, niezweryfikowana**. Najlepiej pasuje do słowa „zostaje”, bo `s-maxage` wynosi godzinę.

Purge przez xkey usuwa tylko obiekty już zapisane w cache. Weźmy żądanie `product-offers`, które przeczytało bazę przed commitem drugiej zmiany, a skończyło się w Varnishu już po purge'u z jej zdarzenia. Zapisze ono w cache starą odpowiedź na godzinę i żaden kolejny purge jej nie usunie. Przy dwóch szybkich zmianach okno otwiera się dwa razy. Wąskie okno nie obniża wagi: równoległe odsłony listingu to zwykłe użycie.

Do sprawdzenia: test `varnishtest` (`infra/varnish/tests/`, obok `purge.vtc`) z opóźnionym backendem i purge'em w trakcie pobierania.

Mniej prawdopodobne: purge nie powiódł się trwale (`StorefrontCacheFailure` po wyczerpaniu ponowień trafia do `failed`, patrz wyżej).

## Test przed poprawką

Poprawka błędu idzie przez TDD: najpierw test, który na dzisiejszym kodzie nie przechodzi.
- **Dla ES:** wyścig dwóch reindeksacji na prawdziwym Elasticsearchu, ze wstrzyknięciem drugiej zmiany ceny między pobraniem wersji a odczytem albo `_bulk` (wzorzec jak w teście przepięcia aliasu). Oczekiwanie: w indeksie zostaje cena ostatnia.
- **Dla Varnisha:** test `vtc` opisany wyżej.

## Otwarte decyzje

- Jeśli potwierdzi się wyścig purge'a z pobieraniem w Varnishu, sposób naprawy jest decyzją architektoniczną dla właściciela. Kierunki: drugi, opóźniony purge, purge po reindeksacji, krótszy `s-maxage` dla `product-offers`. Każdy z nich zmienia koszt cache przy docelowej skali. Nie wybieram go tu.
- Jeśli „przez chwilę” trwa dłużej niż ~60 s plus zaległość kolejki, wymagane S11 jest przekroczone. Trzeba wtedy zmierzyć zaległość kolejki `events`, a nie zmieniać TTL na ślepo.
