# PRODUCT-CSV: eksport CSV produktów, cen i stanów

Eksport opisany tu zostanie zastąpiony asynchronicznym eksportem i importem z `docs/features/csv-transfer/spec.md` (w realizacji).

Issue: #772 (PRODUCT-DATA, etap 2; etap 1: `docs/features/product-data/spec.md`).
Zakres: `apps/api` (Shared, Catalog, Pricing, Inventory), `apps/admin`, `e2e`, ta specyfikacja. Import plików CSV
(ceny, stany, teksty produktów) jest drugim etapem #772 i nie jest jeszcze częścią panelu.

## Cel

Pracownik pobiera listę produktów, cen albo stanów panelu do pliku CSV z tymi samymi filtrami i sortem, które widzi
na liście. Skala katalogu demo to 10 mln produktów (`docs/vision.md`), więc eksport nie trzyma całego zbioru
w pamięci.

## Format pliku (jeden mechanizm)

Jeden mechanizm zapisu i odczytu, wspólny dla eksportów list panelu (także list zamówień, #586) i odczytu plików CSV
(dziś test kontraktu tekstów czyta nim pliki eksportu): `App\Shared\Infrastructure\Csv\CsvFormat` (zapis wiersza),
`CsvFile` (odczyt pliku),
`App\Shared\UI\Http\Csv\CsvDownload` (strumień eksportu). Natywne `fputcsv`/`fgetcsv` PHP, bez biblioteki.

| # | Reguła | Sprawdza |
|---|---|---|
| F1 | UTF-8 z BOM (Excel rozpoznaje kodowanie), separator `;` (polski Excel), cudzysłów `"` podwajany wewnątrz pola, bez znaku ucieczki, koniec wiersza CRLF. Pole z separatorem, cudzysłowem, spacją albo końcem wiersza jest w cudzysłowie, więc opis wielowierszowy zostaje jedną komórką. | `CsvFormatTest`, `ExportProductsEndpointTest` |
| F2 | Ochrona przed wstrzyknięciem formuły: tekst zaczynający się od `=`, `+`, `-`, `@`, tabulatora, CR albo ich odpowiedników pełnej szerokości dostaje na początku apostrof. Liczby (cena, stan) są zapisywane jako liczby, bez apostrofu. Odczyt (`CsvFile`) zdejmuje ten apostrof, więc plik z eksportu wraca bez zmian. | `CsvFormatTest`, `CsvFileTest` |
| F3 | Odczyt bierze kolumny po nazwie (bez względu na wielkość liter i spacje na brzegach, w dowolnej kolejności); inne kolumny pomija, więc plik eksportu z kolumnami opisowymi wczytuje się bez zmian. Brak wymaganej kolumny, kolumna dwa razy w nagłówku, wiersz o innej liczbie komórek niż nagłówek, tekst spoza UTF-8 i pusty plik odrzucają plik z polskim komunikatem; plik z przecinkami zamiast średników dostaje podpowiedź separatora. | `CsvFileTest` |
| F4 | Wiersz ma numer jak w arkuszu: nagłówek to wiersz 1, pusty wiersz też ma numer (i jest pomijany), komórka z końcem wiersza nie zmienia numeracji. Ten numer podają błędy odczytu. | `CsvFileTest` |

## Eksport

| # | Wymaganie | Sprawdza |
|---|---|---|
| E1 | `GET /api/v1/admin/products/export`, `/prices/export` i `/stock/export` przyjmują filtry i sort swojej listy (produkty: `q`, `category`, `status`, `sort`, `images`; ceny: `q`, `category`, `sort`; stany: `q`, `category`, `sort`, `level`) z tymi samymi regułami i komunikatami, bez stronicowania. Zły filtr to 400, nieznana kategoria 404, oba jako JSON przed początkiem pliku. | `Export*EndpointTest`, `InputContractTest`, `TextContractTest` |
| E2 | Plik czyta listę jej własnym zapytaniem strona po stronie (po 100 produktów, indeks wyszukiwania, a przy jego awarii baza, jak lista) i pisze każdą stronę od razu do pliku tymczasowego (`php://temp`: pierwsze 2 MB w pamięci, reszta na dysku kontenera), więc pamięć żądania trzyma jedną stronę. Odpowiedź (z `Content-Length`) zaczyna się dopiero po ostatniej stronie. | `CsvDownloadTest` |
| E3 | Plik ma najwyżej 10 000 produktów listy (`CsvDownload::LIMIT`), tyle, ile liczy licznik listy (`BoundedCount`). Ceny i stany mają wiersz na wariant, więc wszystkie warianty tych produktów. Panel ostrzega przed pobraniem, gdy licznik listy pokazuje „ponad 10 000”. | `CsvDownloadTest`, `CsvExportButton.test.ts` |
| E4 | Kolumny produktów: `id;nazwa;marka;krotki_opis;opis;status;kategoria_glowna;slug;warianty`. Cen: `sku;produkt;wariant;cena_brutto;id_wariantu`, cena w złotych z przecinkiem (`129,99`), pusta bez ceny. Stanów: `sku;produkt;wariant;stan_fizyczny;zarezerwowane;dostepne;id_wariantu`, puste bez rekordu stanu. Wiersze w kolejności listy, warianty w kolejności produktu. | `Export*EndpointTest` |
| E5 | Eksport produktów wymaga `VIEW_PRODUCTS` (każdy pracownik z rolą, jak lista), cen i stanów `ROLE_STAFF` (jak listy). | `ExportProductsEndpointTest`, `AdminRouteAccessTest` |
| E6 | Błąd dowolnej strony (przeciążona lista, limit czasu zapytania, utrata połączenia) jest błędem żądania w JSON (503 z `Retry-After` albo 500), w logu i w Sentry, a panel pokazuje go jak błąd listy; plik nigdy nie jest ucięty. Wiersze ponad limit nie są zgłaszane w pliku, tylko w panelu przed pobraniem (E3). | `CsvDownloadTest`, `CsvExportButton.test.ts` |
| E7 | Panel: „Eksportuj CSV” na listach Produkty, Ceny i Stany magazynowe (gdy lista nie odmówiła dostępu) pobiera plik wygenerowanym klientem z tokenem pracownika, z wyszukiwaniem, filtrami i sortem z adresu listy (bez stronicowania; przy filtrze poziomu stanów tylko poziom), i zapisuje go jako `produkty.csv`, `ceny.csv`, `stany.csv`. Postęp i błąd (po polsku, jak błędy listy) są w regionie `role="status"`, przycisk na czas pobierania ma `aria-disabled`. | `CsvExportButton.test.ts`, `ProductsView.test.ts`, `PricesView.test.ts`, `InventoryView.test.ts`, `e2e/tests/product-csv.spec.ts` |

Teksty, których lista nie niesie (marka, krótki opis, opis), czyta zapytanie `GetProductTexts` po kluczu głównym dla
strony listy (najwyżej 100 identyfikatorów). Produkt usunięty między listą a tym zapytaniem nie trafia do pliku.

SKU wariantu przechodzi z Catalog (`DbalVariantSource`) przez porty katalogu Pricing i Inventory do pozycji list cen
i stanów (`PriceListVariant::$sku`, `StockListVariant::$sku`) bez zmiany odpowiedzi JSON list.

Czas zapytań: strona eksportu to to samo zapytanie co strona listy (indeks albo ścieżka awaryjna z limitem miejsc
i `statement_timeout` 3 s na zapytanie), więc eksport nie trafia do `long_routes`. Pobranie 10 000 produktów to
100 stron, każda w jednym żądaniu HTTP (lokalnie 191 produktów w dwóch stronach to ok. 30 ms, więc 100 stron mieści się z zapasem w `max_execution_time` 30 s FrankenPHP). Traefik na serwerze buforuje odpowiedzi API (middleware `buffering` bez limitu odpowiedzi), co przy gotowym pliku tylko go kopiuje.
