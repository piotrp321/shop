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
| D2 | Zmierzony wzrost kosztu zimnych faset (sekcja „Ryzyka”) jest przyjęty bez samplera, bez usuwania faset z całego katalogu i bez zmian mappingu, architektury cache i reindeksacji. TTL faset zostaje 60 s; docelowy TTL, brakujące pomiary wydajności i końcowe strojenie należą do #781. | „Akceptuję zmierzony wzrost kosztu zimnych faset. Nie wdrażaj samplera, nie usuwaj faset z całego katalogu, nie zmieniaj mappingu, architektury cache ani mechanizmu reindeksacji. Na razie pozostaw TTL faset 60 s. Dobór docelowego TTL, brakujące pomiary wydajności i końcowe strojenie przenieś do #781.” |
| D3 | Awaria podobnych produktów nie blokuje strony produktu ani zakupu: strona wychodzi bez półki, awaria trafia do monitoringu, a Varnish trzyma stronę bez półki do końca jej TTL. | „Awaria produktów podobnych nie może blokować karty produktu ani możliwości zakupu. Ukryj sekcję przy awarii, zachowaj monitoring i istniejący mechanizm cache. Akceptuję brak rekomendacji do wygaśnięcia cache strony.” |

Decyzje D2–D6 kontraktu indeksu (`docs/features/es-index/spec.md`) obowiązują bez zmian.

Każde wyszukiwanie API (strona, fasety, podpowiedzi, podobne, panel, reindeks poddrzewa) prosi Elasticsearcha
o odpowiedź bez częściowych wyników (`allow_partial_search_results: false`), a odpowiedź z nieudanym shardem albo
`timed_out` to przejściowa niedostępność wyszukiwarki (`SearchUnavailable`, 503), nigdy wynik z brakującymi
produktami albo fasetami.

## API

### `GET /api/v1/products` (strona)

Parametry jak dotąd (`docs/features/search/spec.md`) oraz filtry marki i parametrów (niżej). Odpowiedź: `items`,
`page`, `perPage`, `total`, `pageCount`; bez faset. Elasticsearch dostaje jedno `_msearch` z dwoma wyszukiwaniami:
strona (Z1, `track_total_hits: false`, `request_cache: false`, grupa `store-page`) i liczba wyników (`size: 0`,
`track_total_hits: true`, te same warunki, request cache, grupa `store-count`). Przy frazie zero dokładnych trafień
uruchamia drugie `_msearch` z zapytaniem literówek (Z5).

Parametr `count=false` (jedyna dozwolona wartość) pomija liczbę wyników: `total` i `pageCount` są wtedy `null`,
a `_msearch` ma tylko stronę. Liczbę tego samego zbioru niesie odpowiedź faset (`total`, `reachable`), więc sklep czyta
ją raz. Przy frazie pusta strona nie rozstrzyga, czy fraza pasuje dokładnie (strona za końcem, warunki bez wyników),
więc wtedy (bez literówek) idzie jeszcze wyszukiwanie liczące (`store-count`): zero dokładnych trafień przechodzi na
literówki, jak z liczbą. Strona z trafieniami dowodzi dopasowania i niczego nie dolicza. Cache Varnisha i tagi bez zmian (`public, max-age=60`, `catalog`, kategoria, `product-<id>`).

### `GET /api/v1/product-facets` (fasety)

Parametry: te same filtry co strona (`category`, `q`, `option`, `brand`, `parameter`, `priceMin`, `priceMax`,
`available`), bez `page`, `perPage` i `sort`; nieznany klucz zapytania jest pomijany jak w liście. Odpowiedź: `categories`,
`options`, `brands`, `parameters`, `price`, `availableCount` o znaczeniu z `docs/features/search/spec.md`, „Fasety”,
oraz `total` (łączna liczba wyników tych samych warunków co lista, przy frazie po tej samej regule literówek) i `reachable`
(ile z nich można przejrzeć: `min(total, okno wyników)`).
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
- Błędy (forma z nawiasami, za dużo wpisów, brak dwukropka, długość, niepoprawne UTF-8, znak sterujący, U+2028,
  U+2029, sam biały znak, także w `option`) to 400 z polem naruszenia i polskim komunikatem bez przesłanej wartości; nieznana marka albo parametr to pusty wynik, nie błąd.

### Fasety marki i parametrów (Z7)

- Marki: liczba produktów na markę po wszystkich warunkach poza marką (grupa bez warunku marki, gdy marka jest
  wybrana); 20 marek o największej liczbie, malejąco, remis po nazwie; wybrane marki zawsze są na liście.
- Parametry: liczba produktów na wartość, dla parametru bez jego własnego warunku (jedna grupa na wybrany parametr);
  10 parametrów o największej liczbie produktów, w każdym 30 wartości malejąco, remis po wartości; wybrane parametry
  i wartości zawsze są na liście. Kolejność niewybranych parametrów to liczba produktów z parametrem (suma wartości:
  produkt ma jedną wartość parametru danej nazwy), wybrane idą przed nimi. Nazwa z dwukropkiem nie trafia do faset
  (nie dałoby się jej odesłać w filtrze); panel takiej nie przyjmuje.
- Grupy faset dochodzą do istniejącego planu grup (`FacetGroup`): grupa jest wyznaczona zbiorem warunków, a tokeny
  wariantów (kategorie, osie, wartości, dostępność), marki i parametry tych samych warunków to jedno wyszukiwanie
  `size: 0`, żeby dopasowane dokumenty były przeglądane raz, nie raz na wyszukiwanie. Marki listingu z warunkiem marki
  i wartości wybranego parametru liczą bez własnego warunku, więc są osobnymi grupami (osobnymi wyszukiwaniami w tym
  samym `_msearch`). Grupa, która liczy tylko produkty, marki albo wartości jednego parametru, nie agreguje tokenów.
- Przepełnienie (więcej niż 10 000 tokenów `attrs` w grupie): drugie wyszukiwanie liczy na nowo wartości
  10 pierwszych parametrów (wyrażenie `include` po nazwie) i tylko te trafiają do odpowiedzi; wybór i kolejność
  parametrów są wtedy przybliżone do 10 000 najczęstszych tokenów (ograniczenie zapisane w „Ryzykach”).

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

`publicId` to publiczny numer produktu, jak w `GET /api/v1/products/{publicId}`, więc strona produktu pyta o podobne
równolegle z odczytem produktu. UUID daje jedno zapytanie PostgreSQL po unikalnym indeksie `public_id`, tylko dla
produktu opublikowanego (`public_id` nie jest wyszukiwalny w indeksie). Najwyżej 8 pozycji
listy (`items` jak w `GET /api/v1/products`). Dwa wyszukiwania na aliasie opublikowanych: dokument produktu po `ids`
(marka, kategoria główna, cena „od”, tokeny `attrs` z doc values), potem Z9: opublikowane, możliwe do kupienia, ta
sama kategoria główna, cena „od” 50–200% ceny produktu, bez niego samego; ranking `constant_score` (ta sama marka
100, każdy wspólny token `attrs` 1), remis po id. Produkt nieopublikowany, nieznany albo bez ceny „od” daje pustą
listę (nie 404; numer nieznany albo szkicu bez wyszukiwania w indeksie); adres inny niż numer to 404 trasy. Cache `public, max-age=60`, tagi `catalog`
i produktów z listy; HTML strony produktu żyje w Varnishu jak dotąd (D6: do 24 h, bez własnego unieważniania).

### Lista parametrów filtrowalnych w panelu

- `GET /api/v1/admin/filterable-parameters`: `{"items": [{"name"}]}` w kolejności kluczy nazw (podgląd produktów).
- `POST` (`{"name"}`, zarządzanie produktami): nazwa według reguły nazwy parametru produktu (1–60 znaków po
  normalizacji, bez znaków sterujących) i bez dwukropka, inaczej 422 na polu `name`; nazwa już na liście bez względu
  na wielkość liter to 409 `filterable-parameter-exists`, lista z 500 nazwami to 409 `filterable-parameters-full` (limit
  ponad słownik danych demo, 343 nazwy, na którym mierzono koszt faset).
  Odpowiedź 201 z listą po zmianie.
- `DELETE /api/v1/admin/filterable-parameters/{name}` (zarządzanie produktami): nazwa porównywana kluczem
  `ProductParameter::keyOfName`; nieznana to 404; odpowiedź 200 z listą po zmianie.

Zmiana w jednej transakcji `command.bus`: blokada listy (`LOCK TABLE … IN EXCLUSIVE MODE`, zmiany idą po kolei, limit
trzyma się przy współbieżności), zapis listy, nowy przebieg reindeksu i jego pierwsza paczka na transporcie `jobs`.
Przebieg to wiersz tej samej tabeli co reindeks poddrzewa kategorii (`catalog_category_reindex` z kolumną `parameter_key`
zamiast `category_id`, `ReindexCategoryBatchHandler`), ale zostaje szeregowym łańcuchem (reindeks poddrzewa rozsyła
paczki na `indexing`, `docs/features/async-indexing/spec.md`, „Reindeks kategorii”): paczka przechodzi do 5 000 produktów z bazy w kolejności id,
porównuje nazwy parametrów kluczem w PHP, przepisuje dokumenty najwyżej 500 produktów z parametrem
(`ProductIndexing::reindexMany`, tyle co paczka poddrzewa; przegląd zatrzymuje się przed 501. trafieniem),
zapisuje kursor (ostatni przejrzany id) i wysyła następną paczkę; pusta paczka kończy przebieg i czyści katalog
w Varnishu, więc sklep pokazuje zmianę po jego końcu. Dokument czyta listę przy zapisie z wersją z zegara, więc
nakładające się zmiany kończą się stanem bieżącej listy. Lista jest w DBAL jak dotąd (nazwy bez reguł agregatu,
`apps/api/CLAUDE.md`).

## Sklep

- Listing (`/`, kategoria, `/szukaj/<fraza>`) pobiera stronę i fasety równolegle (`Promise.all` dwóch loaderów
  w `React.cache`), jedno żądanie na endpoint na wejście; oba odczyty są ścisłe (błąd to wyjątek, Varnish podaje starą
  kopię albo 503). Fasety żyją w Varnishu 60 s (D2).
- Parametry adresu: `marka=<marka>` i `parametr=<nazwa>:<wartość>` (powtarzane), na liście parametrów VCL i w teście
  VTC; adresy składa `catalog-href.ts`.
- Filtry: grupa „Marka” i grupa na każdy parametr w kolumnie filtrów, z liczbami, w aktywnych filtrach (chipy)
  i w szufladzie poniżej `lg`. Długie listy przewija `.filter-scroll` wzorca. Panel nie pozwala przekroczyć limitów
  API (20 marek; po 50 wartości z 5 różnych nazw dla parametrów i opcji): po dojściu do limitu niezaznaczone wartości,
  które by go przekroczyły, są wyłączone, a pod grupą stoi powód.
- Wyszukiwarka: lista podpowiedzi pod polem po 250–300 ms bez wpisywania, od 2 znaków, przez trasę BFF sklepu
  do API przez Varnish (`app/api/search-suggestions`); combobox z klawiaturą (strzałki, Enter, Escape),
  stanami ładowania, pustym i błędu (z ponowieniem). Zmiana frazy, Escape, kliknięcie poza polem i zamknięcie panelu
  wyszukiwarki odwołują odliczanie i trwające żądanie; odpowiedź nieaktualnej frazy nie otwiera listy. Wiersze poprzedniej
  frazy znikają od razu po jej zmianie (do odpowiedzi lista pokazuje „Szukam…”), więc nie da się ich wybrać. Parametr, którego nazwa ma dwukropek, nie ma grupy filtra.
- Strona produktu: półka „Podobne produkty” (Z9) z kafelkami listingu. Półka jest opcjonalna (D3): nieudany odczyt
  zapisuje `catalog_degraded` (alert `CatalogDegraded`) i daje stronę bez półki, którą Varnish trzyma do końca TTL.
- Wygląd i odstępstwa: `docs/features/store-design/spec.md`.

## Ryzyka

- Fasety marki i parametrów to najdroższa część zimnego listingu: sklep czeka na stronę i fasety, więc pełny czas
  zimnego listingu wyznaczają fasety. Na 10 mln produktów wzrósł o 18–102% wobec listingu bez nowych faset (cały
  katalog 245 → 466 ms, kategoria 2 mln 59 → 107 ms), a CPU Elasticsearcha na zimny listing 1,8–2,5 raza; czas ciepły
  się nie zmienił (`docs/reports/search-completeness-2026-12-13.md`). Koszt jest przyjęty (D2); TTL, pomiary
  i strojenie w #781.
- Przy przepełnieniu tokenów `attrs` ranking parametrów jest przybliżony.
- Reindeks po zmianie listy przechodzi cały katalog w jednym łańcuchu (10 mln wierszy, co najmniej 2 000 paczek
  po 5 000 przejrzanych, więcej przy parametrze na ponad 10% produktów); do jego końca część dokumentów ma tokeny starej listy.
