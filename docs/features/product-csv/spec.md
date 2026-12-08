# PRODUCT-CSV: format plików CSV

Wspólny format plików CSV panelu. Eksport list i import opisuje `docs/features/csv-transfer/spec.md`.

Issue: #772 (PRODUCT-DATA, etap 2; etap 1: `docs/features/product-data/spec.md`).

## Format pliku (jeden mechanizm)

Jeden mechanizm zapisu i odczytu, wspólny dla eksportów list panelu i odczytu plików CSV:
`App\Shared\Infrastructure\Csv\CsvFormat` (zapis wiersza) i `CsvFile` (odczyt pliku). Natywne `fputcsv`/`fgetcsv` PHP, bez biblioteki.

| # | Reguła | Sprawdza |
|---|---|---|
| F1 | UTF-8 z BOM (Excel rozpoznaje kodowanie), separator `;` (polski Excel), cudzysłów `"` podwajany wewnątrz pola, bez znaku ucieczki, koniec wiersza CRLF. Pole z separatorem, cudzysłowem, spacją albo końcem wiersza jest w cudzysłowie, więc opis wielowierszowy zostaje jedną komórką. | `CsvFormatTest`, `ProductExportSourceTest` |
| F2 | Ochrona przed wstrzyknięciem formuły: tekst zaczynający się od `=`, `+`, `-`, `@`, tabulatora, CR albo ich odpowiedników pełnej szerokości dostaje na początku apostrof. Liczby (cena, stan) są zapisywane jako liczby, bez apostrofu. Odczyt (`CsvFile`) zdejmuje ten apostrof, więc plik z eksportu wraca bez zmian. | `CsvFormatTest`, `CsvFileTest` |
| F3 | Odczyt bierze kolumny po nazwie (bez względu na wielkość liter i spacje na brzegach, w dowolnej kolejności); inne kolumny pomija, więc plik eksportu z kolumnami opisowymi wczytuje się bez zmian. Brak wymaganej kolumny, kolumna dwa razy w nagłówku, wiersz o innej liczbie komórek niż nagłówek, tekst spoza UTF-8 i pusty plik odrzucają plik z polskim komunikatem; plik z przecinkami zamiast średników dostaje podpowiedź separatora. | `CsvFileTest` |
| F4 | Wiersz ma numer jak w arkuszu: nagłówek to wiersz 1, pusty wiersz też ma numer (i jest pomijany), komórka z końcem wiersza nie zmienia numeracji. Ten numer podają błędy odczytu. | `CsvFileTest` |
