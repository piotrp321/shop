# SALES-REPORTS: raport sprzedaży w panelu

Issue: #1360. Zakres: `apps/api` (Ordering, Backoffice: eksport), `apps/admin`. Decyzje właściciela z 2026-12-11 (D1–D7).

## Cel

Administrator widzi wyniki sprzedaży w wybranym okresie, porównuje je z poprzednim okresem tej samej długości
i eksportuje dzienne metryki do CSV.

## Decyzje właściciela (2026-12-11)

| # | Decyzja |
|---|---|
| D1 | Daty w Europe/Warsaw. Domyślnie ostatnie 30 dni. Gotowe zakresy: dzisiaj, wczoraj, ostatnie 7 i 30 dni, bieżący miesiąc, poprzedni miesiąc, bieżący rok, własny zakres. Bez sztywnego limitu 12 miesięcy, o ile pozwala wydajność. Porównanie z poprzednim okresem tej samej długości (dni bezpośrednio przed zakresem). |
| D2 | Metryki: sprzedaż netto i brutto, liczba opłaconych zamówień, liczba sprzedanych sztuk, średnia wartość zamówienia brutto, zwroty netto i brutto, sprzedaż po odjęciu zwrotów netto i brutto. Sprzedaż według chwili opłacenia, zwroty według chwili wykonania zwrotu pieniędzy. |
| D3 | Rozszerzenie `ordering_sales_hour` i nowa tabela `ordering_sales_product_day`, zasilane w istniejących transakcjach płatności i zwrotu. Bez nowych workerów, usług, backfilli i dodatkowych poziomów agregacji. Dane demo odtwarza przebudowa modeli odczytu, którą woła generator. |
| D4 | TOP 10 produktów i TOP 10 kategorii, przełączane wartością brutto (domyślnie) albo liczbą sztuk. Produkt linkuje do edycji. Kategoria według bieżącej kategorii głównej produktu. |
| D5 | Jeden wykres liniowy obu okresów, przełączany: brutto, netto, liczba zamówień, liczba sztuk. Granulacja automatyczna (godzina, dzień, tydzień, miesiąc) zależnie od długości zakresu. Tooltip. Własne SVG na istniejących komponentach, bez nowej zależności. |
| D6 | Asynchroniczny eksport CSV dziennych metryk wybranego okresu przez CSV-TRANSFER. |
| D7 | Jedna strona „Raporty → Sprzedaż”: wybór dat, eksport, karty metryk ze zmianą procentową, wykres, dwie tabele rankingów; 375 px; wygląd Paces Minimal. |

## Definicje (liczy wyłącznie API)

- **Sprzedaż** to towary po rabatach bez dostawy, jak na pulpicie (`docs/features/delivery/spec.md`, P14): brutto
  `total_gross - delivery_gross`, netto `total_net - delivery_net`, sztuki to suma ilości pozycji. Zamówienie liczy się
  w godzinie `paid_at`, raz, także gdy zostało później anulowane albo zwrócone (to pokazują zwroty).
- **Zwrot** to wykonana płatność zwrotu (`refund_completed_at`): zwrotu towarów (`ordering_order_return`) i zwrotu po
  anulowaniu opłaconego zamówienia (`ordering_order`). Liczy się część za towary: kwota zwrotu minus dostawa, gdy zwrot
  ją obejmuje (anulowanie zawsze; zwrot towarów, gdy jest ostatnim zwrotem zamówienia w statusie `returned`). Netto
  zwrotu anulowania to netto towarów zamówienia; netto zwrotu towarów to suma po zwracanych pozycjach: netto pozycji
  razy sztuki zwrócone łącznie do tego zwrotu przez zamówione, minus to samo przed nim, zaokrąglone połówkami w górę
  (jak brutto w `Order::returnRefund`), więc każda pozycja zachowuje swoją stawkę VAT. Zwroty płatności
  modułu Payment (podwójne, po terminie) nie są sprzedażą i nie wchodzą do raportu.
- **Po zwrotach** = sprzedaż minus zwroty okresu. **Średnia** = brutto / liczba zamówień, zaokrąglona połówkami od
  zera, `null` bez zamówień. **Zmiana** każdej metryki w punktach bazowych wobec poprzedniego okresu (`null`, gdy
  poprzednia wartość to 0), jak `PeriodSales` pulpitu.
- Dane obejmują wszystko zapisane do chwili żądania (bez obcinania do pełnej godziny jak pulpit). Koniec zakresu
  w przyszłości jest dopuszczalny i daje zera.

## Model danych (Ordering, DBAL)

- `ordering_sales_hour` dostaje `net`, `quantity`, `refund_gross`, `refund_net` (`BIGINT NOT NULL DEFAULT 0`).
  Wiersz godziny i sharda istnieje, gdy któraś wartość jest różna od zera.
- `ordering_sales_product_day (day DATE, product_id UUID, quantity, net, gross)`, klucz `(day, product_id)`; dzień
  według Europe/Warsaw z `paid_at`. Wartości z pozycji zamówienia (`line_net`, `line_gross`, `quantity`).
- Płatność (`MarkOrderPaid`) dopisuje godzinę i dni produktów, zwrot (`CompleteRefund`) godzinę, w tej samej
  transakcji. Kwoty liczy SQL z wierszy zamówienia wyrażeniami `SalesSql`, tymi samymi, którymi liczy przebudowa.
  Dni produktów zapisywane rosnąco po `product_id` (bez zakleszczeń między zamówieniami z tymi samymi produktami).
- Przebudowa (`ordering:read-models:rebuild`, woła ją `bin/generate-demo`): godziny jak dotąd (blokada 16 wierszy
  godziny, potem liczenie), uwzględnia godziny zwrotów; dni produktów dzień po dniu pod `pg_advisory_xact_lock`
  dnia, który płatność bierze współdzielony (`pg_advisory_xact_lock_shared`), więc płatność w toku jest albo
  policzona, albo dopisuje się po przebudowie dnia.
- Indeksy częściowe `refund_completed_at` w `ordering_order` (`CONCURRENTLY`) i `ordering_order_return` dla
  przebudowy.

## API

`GET /api/v1/admin/reports/sales?from=YYYY-MM-DD&to=YYYY-MM-DD` (uprawnienie `reports.sales.view`):

- Walidacja: obie daty wymagane, `from <= to`, zakres najwyżej 3660 dni (ok. 10 lat, ochrona przed żądaniem bez
  końca; 400 z polskim komunikatem). Poprzedni okres: tyle samo dni bezpośrednio przed `from`.
- Odpowiedź: zakresy obu okresów, granulacja, sumy obu okresów ze zmianą, seria wykresu, rankingi (produkty i kategorie,
  po brutto i po sztukach, po 10).
- Granulacja: do 2 dni godzina, do 92 dni dzień, do 731 dni tydzień (7 dni od początku zakresu), dalej miesiąc
  kalendarzowy. Punkt `i` serii zestawia `i`-ty przedział obu okresów;
  seria ma tyle punktów, ile dłuższy okres (doba zmiany czasu, miesiące, tygodnie), a początek i wartości okresu bez
  takiego przedziału to `null`.
- Ranking produktów z `ordering_sales_product_day`, nazwa bieżąca z katalogu; kategorii przez bieżącą kategorię
  główną produktu (odczyt `catalog_product` i `catalog_category` w zapytaniu raportu: jawny wyjątek od granic modułów
  w `apps/api/CLAUDE.md`, bo kategoria ma być bieżąca, a ranking obejmuje wszystkie sprzedane produkty okresu).
- Trasa w `app.database_timeouts.long_routes` (koszt rośnie z długością zakresu).

## Eksport CSV

Typ `sales_report`, uprawnienie `reports.sales.view`, plik `raport-sprzedazy`, filtry `from`, `to` (reguły endpointu). Wiersz
na dzień zakresu (także bez sprzedaży), kolumny:
`dzien;zamowienia;sztuki;sprzedaz_netto;sprzedaz_brutto;srednia_wartosc_zamowienia_brutto;zwroty_netto;zwroty_brutto;po_zwrotach_netto;po_zwrotach_brutto`.
Średnia jest pusta w dniu bez zamówień. Kursor to ostatni dzień; bez granicy czasu E4 (agregaty nie mają chwili utworzenia; dzień czytany później może
zawierać nowsze płatności).

## Panel

Menu „Raporty → Sprzedaż” (`/reports/sales`, tylko z `reports.sales.view`). Zakres w adresie (`?range=<preset>` albo
`?from=&to=` dla własnego zakresu; bez parametrów ostatnie 30 dni). Dni liczy kalendarz Europe/Warsaw; zakresy
kończące się dziś obejmują dzisiejszy, niepełny dzień (7 dni = dziś i 6 poprzednich).
Karty metryk ze zmianą, wykres liniowy SVG (okres bieżący linią ciągłą, poprzedni przerywaną, przełącznik metryki,
tooltip z wartościami obu okresów, dostępna tabela danych dla czytników ekranu), dwie tabele TOP 10 z przełącznikiem
brutto/sztuki. Stany loading, empty i error.

## Pomiar

Szczebel 2 (skill `perf`), 2026-12-11: syntetyczny PostgreSQL 18 z ustawieniami compose (`work_mem` 4 MB) obok
stosu dev na hoście z ponad 100 kontenerami, więc czasy są porównawcze. Dane: 10 mln produktów, 2000 kategorii,
`ordering_sales_hour` za 3 lata (16 shardów) i `ordering_sales_product_day` za rok: ok. 50 tys. różnych produktów
dziennie, 18,1 mln wierszy (2,2 GB). Trzy przebiegi, czas wykonania:

| Zapytanie | Czas | Plan |
|---|---|---|
| Sumy, 30 dni, dni | 4–5 ms | indeks PK `ordering_sales_hour` |
| Sumy, 10 lat, miesiące | ok. 90 ms | indeks PK, 420 tys. wierszy |
| Ranking, 30 dni | 3,5–3,9 s | skan 1,5 mln wierszy dni, 1,2 mln produktów, złączenie z 10 mln produktów (kategorie) |
| Ranking, 365 dni | 15,4–16,4 s | 18,1 mln wierszy, 6,8 mln produktów, złączenie jak wyżej |

Sumy i wykres nie zależą od liczby produktów. Koszt rankingu rośnie z liczbą różnych produktów sprzedanych w zakresie:
zliczenie ich wszystkich jest konieczne dla dokładnego TOP 10, a ranking kategorii według bieżącego przypisania (D4)
łączy każdy z nich z katalogiem (ok. połowy czasu). Większy `work_mem` (64 i 256 MB) nie skrócił zapytania. Trasa ma
profil `http_long` (90 s), więc zakres roczny się mieści; zakres kilkuletni przy tej sprzedaży dziennej przekroczy limit.
