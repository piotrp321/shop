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
  zwrotu to brutto zwrotu razy netto/brutto towarów zamówienia, zaokrąglone połówkami w górę. Zwroty płatności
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

`GET /api/v1/admin/reports/sales?from=YYYY-MM-DD&to=YYYY-MM-DD` (tylko `admin`, atrybut `VIEW_SALES`):

- Walidacja: obie daty wymagane, `from <= to`, zakres najwyżej 3660 dni (ok. 10 lat, ochrona przed żądaniem bez
  końca; 400 z polskim komunikatem). Poprzedni okres: tyle samo dni bezpośrednio przed `from`.
- Odpowiedź: zakresy obu okresów, granulacja, sumy obu okresów ze zmianą, seria wykresu, rankingi (produkty i kategorie,
  po brutto i po sztukach, po 10).
- Granulacja: do 2 dni godzina, do 92 dni dzień, do 731 dni tydzień (7 dni od początku zakresu), dalej miesiąc
  kalendarzowy. Punkt `i` serii zestawia `i`-ty przedział obu okresów.
- Ranking produktów z `ordering_sales_product_day`, nazwa bieżąca z katalogu; kategorii przez bieżącą kategorię
  główną produktu (odczyt `catalog_product` i `catalog_category` w zapytaniu raportu: jawny wyjątek od granic modułów
  w `apps/api/CLAUDE.md`, bo kategoria ma być bieżąca, a ranking obejmuje wszystkie sprzedane produkty okresu).
- Trasa w `app.database_timeouts.long_routes` (koszt rośnie z długością zakresu).

## Eksport CSV

Typ `sales_report`, uprawnienie `VIEW_SALES`, plik `raport-sprzedazy`, filtry `from`, `to` (reguły endpointu). Wiersz
na dzień zakresu (także bez sprzedaży), kolumny:
`dzien;zamowienia;sztuki;sprzedaz_netto;sprzedaz_brutto;zwroty_netto;zwroty_brutto;po_zwrotach_netto;po_zwrotach_brutto`.
Kursor to ostatni dzień; bez granicy czasu E4 (agregaty nie mają chwili utworzenia; dzień czytany później może
zawierać nowsze płatności).

## Panel

Menu „Raporty → Sprzedaż” (`/reports/sales`, tylko `admin`). Zakres w adresie (`?range=<preset>` albo
`?from=&to=` dla własnego zakresu; bez parametrów ostatnie 30 dni). Dni liczy kalendarz Europe/Warsaw; zakresy
kończące się dziś obejmują dzisiejszy, niepełny dzień (7 dni = dziś i 6 poprzednich).
Karty metryk ze zmianą, wykres liniowy SVG (okres bieżący linią ciągłą, poprzedni przerywaną, przełącznik metryki,
tooltip z wartościami obu okresów, dostępna tabela danych dla czytników ekranu), dwie tabele TOP 10 z przełącznikiem
brutto/sztuki. Stany loading, empty i error.

## Pomiar

Plan zapytania raportu na danych w skali: wynik i warunki w opisie PR (skill `perf`, szczebel 2).
