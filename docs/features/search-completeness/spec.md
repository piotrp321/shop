# SEARCH-COMPLETENESS i SEARCH-FACETS: marka, parametry, podpowiedzi, produkty podobne

Epik #1213 (z zakresem SEARCH-FACETS przeniesionym z #781) na indeksie produktów w wersji 6
(`docs/features/es-index/spec.md`, zapytania Z5–Z9, decyzje D2–D6). Działanie wyszukiwania, filtrów opcji, ceny
i dostępności oraz dokument indeksu opisuje `docs/features/search/spec.md`; ten dokument opisuje to, co epik dodaje
i zmienia. Mapping indeksu się nie zmienia.

## Zakres

- filtr i fasety marki oraz parametrów filtrowalnych w API i na listingu sklepu (Z6, Z7);
- fasety w osobnym żądaniu API i osobnym zapytaniu Elasticsearcha, pobierane przez sklep równolegle ze stroną
  produktów (D1);
- dopasowanie frazy także po marce (`brand.folded`) i zapas literówek na polu łączonym `typo` (Z5, D4);
- podpowiedzi przy wpisywaniu: produkty z indeksu, kategorie z drzewa (Z8, D5);
- produkty podobne na stronie produktu (Z9, D6);
- zarządzanie globalną listą parametrów filtrowalnych w panelu z reindeksem produktów, których zmiana dotyczy (D3).

Poza zakresem: zakresy liczbowe parametrów, typy produktów, przypisywanie parametrów do kategorii (D2, D3),
podpowiedzi popularnych fraz (D5), nowe mechanizmy cache i unieważniania (D2, D5, D6), ustawienia indeksu i ES (#781).

## Decyzje właściciela

| Nr | Decyzja | Brzmienie |
|---|---|---|
| D1 | Wariant A: strona produktów i fasety to dwa żądania API, pobierane równolegle (także podczas SSR). Fasety to osobne zapytanie Elasticsearcha (`size: 0`) z niezależnym cache w Varnishu, bez numeru strony i sortowania w kluczu; unieważnia je istniejący mechanizm. Uzasadniony wzrost kosztu zimnych faset z nowej funkcji jest akceptowany, a raport podaje pełny czas listingu na zimno i ciepło, skuteczność cache i wpływ na przepustowość pod obciążeniem, bez ukrywania regresji całkowitego czasu odpowiedzi. | „Akceptuję wariant A. Produkty i fasety pobieraj równolegle, również podczas SSR. Fasety w osobnym zapytaniu Elasticsearch (size: 0), z niezależnym cache w Varnishu, bez numeru strony i sortowania w kluczu. Wykorzystaj istniejące mechanizmy invalidacji. Bez zmian mappingu i architektury cache. Akceptuję uzasadniony wzrost kosztu zimnych faset wynikający z nowej funkcjonalności, ale zmierz również pełny czas listingu przy zimnym i ciepłym cache, skuteczność cache oraz wpływ na przepustowość pod obciążeniem. Nie ukrywaj regresji całkowitego czasu odpowiedzi. Rozwiązanie ma być proste, zgodne ze standardowymi praktykami e-commerce, bez dodatkowej infrastruktury i overengineeringu.” |

Decyzje D2–D6 kontraktu indeksu (`docs/features/es-index/spec.md`) obowiązują bez zmian.

## API

### `GET /api/v1/products` (strona)

Parametry jak dotąd (`docs/features/search/spec.md`) oraz filtry marki i parametrów (niżej). Odpowiedź: `items`,
`page`, `perPage`, `total`, `pageCount`; bez faset. Elasticsearch dostaje jedno `_msearch` z dwoma wyszukiwaniami:
strona (Z1, `track_total_hits: false`, `request_cache: false`) i liczba wyników (`size: 0`, `track_total_hits: true`,
te same warunki, request cache). Przy frazie zero dokładnych trafień uruchamia drugie `_msearch` z zapytaniem
literówek (Z5). Cache Varnisha i tagi bez zmian (`public, max-age=60`, `catalog`, kategoria, `product-<id>`).

### `GET /api/v1/product-facets` (fasety)

Parametry: te same filtry co strona (`category`, `q`, `option`, `brand`, `parameter`, `priceMin`, `priceMax`,
`available`), bez `page`, `perPage` i `sort`; nieznany parametr to 400 jak w liście. Odpowiedź: `categories`,
`options`, `brands`, `parameters`, `price`, `availableCount` o znaczeniu z `docs/features/search/spec.md`, „Fasety”.
Zapytanie to grupy faset Z2/Z7 w jednym `_msearch`, wszystkie `size: 0` i w request cache; przy frazie najpierw
dokładnie, a przy zerze trafień literówki, tą samą regułą co strona, więc obie odpowiedzi opisują ten sam zbiór.
Cache: `public, max-age=60`, tagi `catalog` i kategorii filtra; ścieżka w VCL API obok listy, unieważnia ją istniejące
czyszczenie katalogu (`StorefrontCatalogCache`). Klucz Varnisha to adres żądania, więc nie zawiera strony ani sortu.

### Filtry marki i parametrów (Z6)

- `brand`: powtarzany klucz (bez `brand[]`), najwyżej 20 marek po 1–60 znaków; kilka marek to „lub”. Marka porównuje
  się dokładnie z polem `brand` (forma zapisana w produkcie).
- `parameter`: powtarzany klucz `<nazwa>:<wartość>` dzielony na pierwszym dwukropku, najwyżej 50 wpisów
  i 5 różnych nazw; nazwa 1–60, wartość 1–200 znaków (limity parametru produktu). Wartości jednej nazwy to „lub”,
  różne nazwy to „i”. Nazwa porównuje się z nazwą z listy filtrowalnych w tokenie `attrs`, wartość dokładnie.
- Błędy (forma z nawiasami, za dużo wpisów, brak dwukropka, długość, niepoprawne UTF-8) to 400 z polem naruszenia
  i polskim komunikatem bez przesłanej wartości; nieznana marka albo parametr to pusty wynik, nie błąd.

### Fasety marki i parametrów (Z7)

- Marki: liczba produktów na markę po wszystkich warunkach poza marką (grupa bez warunku marki, gdy marka jest
  wybrana); 20 marek o największej liczbie, malejąco, remis po nazwie; wybrane marki zawsze są na liście.
- Parametry: liczba produktów na wartość, dla parametru bez jego własnego warunku (jedna grupa na wybrany parametr);
  10 parametrów o największej liczbie produktów, w każdym 30 wartości malejąco, remis po wartości; wybrane parametry
  i wartości zawsze są na liście. Kolejność parametrów to liczba produktów z parametrem (suma wartości: produkt ma
  jedną wartość parametru danej nazwy).
- Grupy faset dochodzą do istniejącego planu grup (`FacetGroup`): grupa jest wyznaczona zbiorem warunków, więc
  marka i parametry bez wyborów liczą się w grupie pełnych warunków razem z kategoriami i dostępnością, bez
  dodatkowego wyszukiwania.
- Przepełnienie (więcej niż 10 000 tokenów `attrs` w grupie): drugie wyszukiwanie liczy wartości wybranych
  parametrów; ranking parametrów jest wtedy przybliżony do 10 000 najczęstszych tokenów (ograniczenie zapisane
  w „Ryzykach”).

### Fraza (Z5)

Dokładne dopasowanie dostaje `brand.folded^3`. Zapas literówek (tylko przy zerze dokładnych trafień) to jedno
`match` na `typo` (`operator: and`, `fuzziness: AUTO`, `prefix_length: 1`, `max_expansions: 20`) jako warunek,
a ranking wyznacza `should` z tym samym dopasowaniem na `name.folded^3` i `category_names.folded^2`, więc trafienie
w nazwie wyprzedza trafienie w opisie.

### `GET /api/v1/search-suggestions?q=` (Z8, D5)

`q` 2–100 znaków po normalizacji (reguły frazy listy). Odpowiedź: `products` (najwyżej 8: `id`, `publicId`, `name`,
`slug`, `brand`, `image`) i `categories` (najwyżej 5: `id`, `name`, `slug`, `path`). Produkty: jedno `_search` na
aliasie opublikowanych, `match_bool_prefix` na `suggest` z `operator: and` (wszystkie słowa, ostatnie jako
przedrostek), bez `fuzziness`, sort `_score`, remis `id_hi`, `id_lo`. Kategorie: drzewo kategorii z bazy; kategoria
pasuje, gdy każde słowo frazy jest przedrostkiem słowa jej nazwy po złożeniu polskich znaków i małych liter; kolejność
drzewa. Niedostępny indeks to 503 (kategorie nie maskują awarii). Cache `public, max-age=60`, tag `catalog`.

### `GET /api/v1/products/{publicId}/similar` (Z9, D6)

Najwyżej 8 pozycji listy (`items` jak w `GET /api/v1/products`). Zapytanie Z9 na aliasie opublikowanych; produkt
spoza indeksu, bez ceny „od” albo bez kategorii głównej daje pustą listę (nie błąd); nieznany `publicId` to 404.
Cache jak strony produktu: `public, max-age=60`, tagi `catalog` i produktów z listy; HTML strony produktu żyje
w Varnishu jak dotąd (D6: do 24 h, bez własnego unieważniania).

### Lista parametrów filtrowalnych w panelu

`GET /api/v1/admin/filterable-parameters` (lista nazw alfabetycznie), `POST` (`{"name"}`: 1–60 znaków po
normalizacji, reguły tekstu, duplikat bez względu na wielkość liter to 422 na polu `name`) i
`DELETE /api/v1/admin/filterable-parameters/{name}` (nazwa porównywana kluczem `ProductParameter::keyOfName`;
nieznana to 404). Uprawnienia jak zarządzanie katalogiem w panelu. Zmiana listy zapisuje się razem z pierwszą
wiadomością reindeksu (transport `jobs` w tej samej transakcji): łańcuch paczek przechodzi produkty w kolejności id
(paczka 2 000 wierszy z bazy), przepisuje dokumenty produktów z parametrem o tym kluczu (`ProductIndexing::reindexMany`)
i wysyła następną paczkę; pusta paczka kończy łańcuch i czyści katalog w Varnishu. Dokument czyta listę przy zapisie,
więc łańcuch po dodaniu i po usunięciu jest ten sam, a nakładające się zmiany kończą się stanem bieżącej listy.
Powtórzona wiadomość powtarza tylko pracę (wersje zewnętrzne dokumentów), więc łańcuch nie ma tabeli przebiegów.

## Sklep

- Listing (`/`, kategoria, `/szukaj/<fraza>`) pobiera stronę i fasety równolegle (`Promise.all` dwóch loaderów
  w `React.cache`), jedno żądanie na endpoint na wejście; oba odczyty są ścisłe (błąd to wyjątek, Varnish podaje starą
  kopię albo 503).
- Parametry adresu: `marka=<marka>` i `parametr=<nazwa>:<wartość>` (powtarzane), na liście parametrów VCL i w teście
  VTC; adresy składa `catalog-href.ts`.
- Filtry: grupa „Marka” i grupa na każdy parametr w kolumnie filtrów, z liczbami, w aktywnych filtrach (chipy)
  i w szufladzie poniżej `lg`. Długie listy przewija `.filter-scroll` wzorca.
- Wyszukiwarka: lista podpowiedzi pod polem po 250–300 ms bez wpisywania, od 2 znaków, przez trasę BFF sklepu
  do API przez Varnish; combobox z klawiaturą (strzałki, Enter, Escape).
- Strona produktu: półka „Podobne produkty” (Z9) z kafelkami listingu; odczyt ścisły jak inne odczyty katalogu.
- Wygląd i odstępstwa: `docs/features/store-design/spec.md`.

## Ryzyka

- Fasety marki i parametrów zwiększają koszt zimnego żądania faset o ok. 70–80% (ES-INDEX, wariant F); żądanie
  faset nie blokuje już strony produktów w API, ale sklep czeka na oba, więc pełny czas listingu na zimno wyznacza
  dłuższe z nich. Pomiar: `docs/reports/`.
- Przy przepełnieniu tokenów `attrs` ranking parametrów jest przybliżony.
- Reindeks po zmianie listy przechodzi cały katalog w jednym łańcuchu (10 mln wierszy w paczkach po 2 000); do jego
  końca część dokumentów ma tokeny starej listy.
