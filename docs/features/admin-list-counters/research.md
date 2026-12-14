# Liczniki list panelu: research (Z9)

Research przed decyzją, bez zmian kodu, bez pomiarów. Źródło: znalezisko Z9 z audytu modułu Zamówienia. Obserwacje
(kod, dokumentacja źródeł) są oddzielone od hipotez.

## 1. Obecny stan (obserwacje z kodu)

- **Kontrakt.** Lista panelu zwraca `{items, nextCursor, total}`; `total` to schemat `BoundedCountResponse`
  (`value`, `capped`): `capped = true` znaczy „więcej niż `value`” (`apps/api/openapi-admin.json`).
- **Następna strona** wykrywa się przez odczyt `perPage + 1` wierszy (np. `ListBackofficeOrdersHandler`): nadmiarowy
  wiersz tylko mówi, że następna strona istnieje; kursor to keyset, bez `OFFSET`.
- **PostgreSQL.** `BoundedCounter` (`Shared/Infrastructure/Persistence`) liczy
  `SELECT count(*) FROM (SELECT 1 FROM … WHERE … LIMIT 10001) t`, na tych samych warunkach i indeksie co strona
  (limit domyślny 10 000, `BoundedCount::ofRowsRead`). `LIMIT 10001` ogranicza liczbę **pasujących wyników**, nie
  liczbę odczytanych rekordów ani koszt zapytania: gdy trafienia są rzadkie w przechodzonym porządku, silnik czyta
  wiele rekordów, zanim zbierze 10 001 trafień. PostgreSQL nie gwarantuje też, że strona i licznik użyją tego samego
  indeksu (plan wybiera planer osobno dla każdego zapytania). Koszt jest więc ograniczony limitem tylko tam, gdzie
  trafienia są gęste (`docs/features/admin-queries/spec.md`, zasada 4: ograniczony tylko na drodze keyset z gęstymi trafieniami albo na
  częściowym indeksie; przez GIN albo rzadki filtr płaci pełny koszt takiej drogi). Wołany tylko na pierwszej
  stronie i tylko gdy jest następna; gdy następnej nie ma, `total` to liczba wierszy strony bez dodatkowego zapytania.
- **Elasticsearch** (lista produktów, `ElasticsearchBackofficeProductSource`): strona ma `track_total_hits: false`,
  osobne zapytanie licznika ma `size: 0`, `track_total_hits: 10001` (zatrzymuje liczenie na progu). Sklep (fasety)
  używa `track_total_hits: true` w `ProductSearchQuery`, ale to nie lista panelu. Liczba produktów w drzewie
  kategorii nigdy nie jest `count(*)` (szacunek `pg_class.reltuples`, `apps/api/CLAUDE.md`).
- **Panel.** `useCursorPager` bierze `total` tylko z pierwszej strony i trzyma go przy stronicowaniu oraz w pamięci
  list (#1437); nowe zapytanie go zeruje. `ListPager` pokazuje „Pokazano 1–25 z 1 234” albo „z ponad 10 000”
  (`capped`), a bez `total` samo „Pokazano 1–25”. Numerów dalszych stron nie ma.
- **Koszt przy skali** (`docs/vision.md`: 10 mln produktów, do 50 mln zamówień; tylko `medium` zmierzono, reszta to
  ekstrapolacja): licznik czyta najwyżej ~10 001 pozycji indeksu na zmianę zapytania (nie na stronę), więc
  **hipoteza**: jego koszt nie rośnie z tabelą dla przypadków z gęstymi trafieniami. Ryzyko dotyczy filtrów rzadkich
  w przechodzonym porządku (liniowy koszt przejścia) i GIN (budowa bitmapy). Tego nie mierzyliśmy tu i nie mierzymy.

## 2. Jak robią to inne platformy

Obserwacje z dokumentacji (stan na 2026-12-14); sposób działania ich UI zaplecza to hipotezy.

| Platforma | Mechanizm | Źródło |
|---|---|---|
| Shopware 6 | API ma `total-count-mode`: `0` (domyślnie) bez sumy, bo `SQL_CALC_FOUND_ROWS` jest kosztowny; `1` suma dokładna; w referencji API także `next-pages` („licz tylko dla następnych stron”, szybki), z dokumentacją, że to tryb do stronicowania bez pełnej sumy. | [Search Criteria](https://developer.shopware.com/docs/guides/integrations-api/general-concepts/search-criteria.html), [Admin API: wyszukiwanie](https://shopware.stoplight.io/docs/admin-api/512844ec93126-search-for-the-product-media-resources) |
| Shopify | Liczniki to osobne zapytania (`ordersCount`, `productsCount`) z domyślnym limitem 10 000 i `precision: AT_LEAST`, gdy limit osiągnięto; `limit: null` wyłącza limit. Listy stronicuje kursor (connections), bez sumy. | [ordersCount](https://shopify.dev/docs/api/admin-graphql/latest/queries/ordersCount), [Count](https://shopify.dev/docs/api/admin-graphql/latest/objects/Count), [CountPrecision](https://shopify.dev/docs/api/admin-graphql/latest/enums/countprecision) |
| commercetools | `total` w `PagedQueryResult` jest opcją: `withTotal=false` poprawia wydajność i dokumentacja zaleca wyłączać go, gdy suma niepotrzebna; `offset` ma maksimum 10 000 (General concepts). Według właściciela commercetools ogranicza też licznik do 10 000 dla zapytań z predykatami; tego zdania nie znalazłem w przeczytanych stronach dokumentacji, więc to informacja niezweryfikowana przeze mnie. | [Query Predicates](https://docs.commercetools.com/api/predicates/query), [General concepts](https://docs.commercetools.com/api/general-concepts) |

Wnioski (obserwacje): wszystkie trzy traktują dokładną sumę jako koszt do świadomego włączenia; Shopify robi dokładnie
to, co my (limit 10 000 + znacznik „co najmniej”). **Hipoteza** (nie sprawdzano ich UI): ich panele pokazują licznik
tylko tam, gdzie jest tani albo ograniczony; nie weryfikowaliśmy, jak dokładnie wygląda to w panelu Shopify/Shopware.

## 3. Warianty

**A. Zostawić jak jest** (ograniczony licznik na pierwszej stronie, „z ponad 10 000”). Zero pracy, zgodne z Shopify,
kontrakt `total` bez zmian. Wada: koszt licznika zostaje na zapytaniach z rzadkim filtrem/GIN.

**B. Usunąć licznik z list** (tylko `pageSize+1`, „Pokazano 1–25”), jak `withTotal=false`/Shopware domyślnie. Najtańsze
i najprostsze w skali; traci informację „ile jest” (przydatna operatorowi: np. „1 234 zamówień do obsługi”) oraz
zmienia kontrakt (`total` znika z OpenAPI, klienta, pamięci list, eksportu). Kolejki dashboardu mają własne liczniki
(kafelki ORDERS-ADMIN), więc nie ucierpią.

**C. Licznik na żądanie** (lista bez `total`; przycisk/odsłanianie „Policz” woła osobny endpoint z `BoundedCounter`),
na wzór osobnych zapytań `…Count` Shopify. Koszt płacony tylko, gdy ktoś go chce. Wada: nowy endpoint na listę,
dodatkowy stan w panelu i pamięci list, więcej kodu niż A i B razem.

## Decyzja właściciela (2026-12-14)

Wariant **A**: liczniki list zostają bez zmian. Bez zmian kodu, bez benchmarków i dodatkowych zgłoszeń. Ewentualny
wariant C wraca tylko, jeśli pomiar na `server` pokaże wolny licznik konkretnego filtra.

## Rekomendacja (przed decyzją)

**A, bez zmian.** Licznik jest już ograniczony konstrukcją, liczony tylko raz na zapytanie i pierwszej stronie, zgodny
z praktyką Shopify, a B i C to zmiana kontraktu i pracy bez udokumentowanego problemu (nie mamy pomiaru wskazującego
wolny licznik, a nowy pomiar to osobna decyzja). Jeśli kiedyś pomiar na `server` pokaże wolne liczniki dla konkretnych
filtrów (rzadki filtr, GIN), wtedy wariant C tylko dla nich albo ich zawężenie, nie zmiana całego kontraktu.
