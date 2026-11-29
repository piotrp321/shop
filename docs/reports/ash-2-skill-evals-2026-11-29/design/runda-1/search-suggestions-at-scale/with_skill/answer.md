# Projekt: podpowiedzi w wyszukiwarce nagłówka

Przeczytałem: `docs/vision.md` (wymagania niefunkcjonalne), `docs/features/search/spec.md`, `docs/features/performance-program/plan.md` (W1–W20, Status), `docs/features/overload-protection/spec.md` (PERF-3), `apps/store/CLAUDE.md`, `SearchBox.tsx`, `ProductSearchQuery.php`, `infra/varnish/default.vcl`, ingress chartu i `nelmio_cors.yaml`. Niczego nie zapisałem w repo ani nie uruchamiałem.

## 1. Co już jest w kodzie i z czego wynika projekt

- **Podpowiedzi są dziś wprost poza zakresem.** `search/spec.md`, „Poza zakresem”: „podpowiedzi przy wpisywaniu (autocomplete)”. Nagłówek ma zwykły formularz `GET /szukaj` (`SearchBox.tsx`, Client Component z panelem w zakresie 1024–1279 px).
- **Nowe epiki funkcjonalne są wstrzymane** do końca programu wydajności (`performance-program/plan.md`, Status). Ta funkcja dokłada ruch do wyszukiwarki, czyli do ścieżki, której PERF-2B jeszcze nie zmierzył na worf.pl.
- **Przeglądarka nie woła API.** Sklep rozmawia z API tylko z serwera (`apps/store/CLAUDE.md`, „Dane i API”). CORS API jest otwarty tylko dla panelu (`nelmio_cors.yaml`), a host `api.` w ingressie idzie prosto do API, z pominięciem Varnisha. Zostaje więc droga: przeglądarka → BFF sklepu → Varnish → API → Elasticsearch.
- **`GET /api/v1/products?q=` się do tego nie nadaje.** Każde wywołanie liczy fasety w `_msearch` (M2). Według etapu A fasety na całym katalogu kosztują ok. 2 s CPU. Do tego fraza dopasowuje tylko całe słowa (`cross_fields`/`most_fields` z `fuzziness: AUTO`), więc „plec” nie znajdzie „plecak” (2 zmiany).
- **Indeks nie ma pól pod wpisywanie** (brak `index_prefixes` i `search_as_you_type`). Zmiana definicji wymaga pełnej przebudowy. Synchroniczna przebudowa 10 mln na worf.pl trwała 7,27 h przy limicie Joba 6 h (`async-indexing/spec.md`; asynchroniczna jest niezmierzona). Zmiana indeksu jest więc drogą ostateczną.
- **Kategorii jest mało.** Profil `server` ma ok. 180 kategorii (`search/spec.md`, „Ryzyka”). Drzewo i tak czyta się w całości dla mega menu (`GetCategoryTreeHandler` → `all()`).
- **Gotowe elementy:** rozmiar obrazu `Thumbnail` 96/192 (`ImageSize`), tagi `xkey` z `catalog` i `product-<id>`, reguła tekstów T1–T4 dla `q`, osobny klient ES na każdy limit czasu (`ElasticsearchClientFactory`).

## 2. Wymagania (sprawdzalne)

| # | Wymaganie | Czym sprawdzone |
|---|---|---|
| P1 | Od 2 znaków po przycięciu (najwyżej 100) pod polem pojawia się do 8 produktów i do 3 kategorii; krótsza fraza zamyka listę i nie wysyła żądania | Vitest, E2E |
| P2 | Kolejny znak odświeża listę. Odpowiedź na starszą frazę nigdy nie nadpisuje nowszej | Vitest: test wstrzymuje odpowiedź, dopisuje znak, potem ją zwalnia |
| P3 | Ostatnie słowo pasuje jako prefiks, wcześniejsze jako całe słowa; wielkość liter i polskie znaki bez znaczenia („spiw” → „Śpiwór…”) | integracyjny ES |
| P4 | Tylko produkty `published` (szkice są w indeksie jako tombstone) | integracyjny ES, funkcjonalny API |
| P5 | Produkt: nazwa, miniatura `thumbnail`, link `/p/<slug>`. Kategoria: nazwa ze ścieżką („Turystyka › Biwak › Namioty”), link `/c/<ścieżka>` | funkcjonalny API, E2E |
| P6 | Wzorzec combobox WAI-ARIA: strzałki, Enter (wybrana pozycja albo dotychczasowe wysłanie formularza), Escape (najpierw lista, potem panel 1024–1279), liczba wyników w `aria-live`; bez JavaScriptu formularz działa jak dziś; brak poziomego przewijania przy 375 px | Vitest, E2E (`site-header`, `visual-foundation`) |
| P7 | Błąd albo przekroczenie czasu: lista się nie pokazuje, formularz działa, żadnego 500 | Vitest, funkcjonalny API (ES niedostępny → 503) |
| P8 | Złe wejście (znak sterujący, NBSP jako cała fraza, >100 znaków, `q[]`) daje 400 z polem naruszenia po polsku | funkcjonalny API |
| P9 | Budżet: propozycja W21 w decyzji D5 | k6 + `load/baseline.py` na lokalnym `server` |

## 3. Rozwiązanie

**API (Catalog):** nowy endpoint `GET /api/v1/search/suggestions?q=` (w `openapi.json`), zapytanie `GetSearchSuggestions` na `query.bus`, port w `Catalog_Application` i adapter ES w `Catalog_Infrastructure`.
- Produkty: jedno zapytanie ES, bez agregacji. `multi_match` typu `bool_prefix` na `name.folded^3` i `category_names.folded^2`, `operator: and`, filtr `status: published`, `size: 8`, `track_total_hits: false`, `_source` tylko `slug`, `name`, `main_image`. Sortowanie `_score`, potem `name.sort` i `id`, żeby kolejność była deterministyczna. Osobny klient ES z krótkim limitem czasu (propozycja: 500 ms), bo spóźniona podpowiedź jest bezużyteczna; błąd daje 503.
- Kategorie: dopasowanie w PHP na drzewie z puli cache API (TTL 60 s). Nazwa i fraza są normalizowane tak samo: NFC, małe litery, usunięte znaki diakrytyczne. Każde słowo frazy musi być prefiksem słowa nazwy. Kolejność: równa nazwa, potem nazwa zaczynająca się frazą, potem reszta; dalej płytszy poziom, nazwa `pl_PL`, id. Wynik to 3 kategorie ze ścieżką, bo nazwy powtarzają się w różnych gałęziach (slug jest unikalny tylko wśród rodzeństwa).
- Nagłówki: `Cache-Control: public, max-age=60` i `xkey` z `catalog` oraz `product-<id>` zwróconych produktów. Dzięki temu wycofanie produktu usuwa go z podpowiedzi przez istniejący purge, a nowy produkt pojawia się najpóźniej po TTL (jak S11).

**Varnish:** ścieżka trafia do wyrażenia odczytów katalogu w `default.vcl`, w compose i w chartcie z tego samego pliku, plus test `.vtc`. Krótkie prefiksy są najdroższe w ES, ale jest ich niewiele (dwuznakowych ok. tysiąca), więc to one mają najwyższy odsetek trafień w cache. Po PERF-3 endpoint dostaje osobny backend z własnym, małym `max_connections`, wliczony do niezmiennika `V×(S+C)+…`. Bez tego seria naciśnięć klawiszy zabierałaby miejsca listingowi (`api_search`).

**Sklep:**
- BFF `GET /api/search/suggestions` (route handler) normalizuje frazę: przycina, zwija białe znaki, zamienia na małe litery i NFC. To daje więcej trafień w Varnishu. Odczyt idzie przez `API_CATALOG_URL`.
- W `client.ts` dochodzi funkcja wywołania, bo ESLint blokuje `fetch` poza tym plikiem.
- `SearchBox` dostaje combobox: opóźnienie 200 ms, `AbortController` dla poprzedniego żądania i numer sekwencji odpowiedzi.
- Front niczego nie liczy, tylko wyświetla.

**Odrzucone alternatywy:**
- Wołanie `/products?q=&perPage=8`: koszt faset, brak dopasowania prefiksu.
- Przeglądarka → `api.` przez CORS: łamie zasadę sklepu i omija Varnisha.
- Completion suggester albo osobny indeks: nowa ścieżka synchronizacji i przebudowa.
- `index_prefixes` od razu: przebudowa 10 mln. Zostaje jako wariant zapasowy (D6).
- Kategorie z agregacji po produktach: przy szerokim prefiksie to agregacja po milionach trafień, czyli koszt faset.

## 4. Założenia

Zweryfikowane w repo: punkty z sekcji 1, ze ścieżkami plików.

Do sprawdzenia, przed implementacją kodu produkcyjnego:
1. **Koszt `bool_prefix` przy 10 mln (krytyczne).** Eksperyment skillem `perf` na lokalnym profilu `server`, przy wolnym hoście (`docker ps`, okno uzgodnione z innymi sesjami). Próba: prefiksy 2, 3 i 4 znaków z nazw produktów oraz dwa słowa z prefiksem; zimny request cache; p50/p95/p99 `took` i CPU na żądanie wobec budżetu D5. Przy niespełnieniu: wariant `index_prefixes` na kopii indeksu i decyzja D6.
2. **Zachowanie `bool_prefix` w ES 9.4.0** (rozwinięcie ostatniego słowa, `max_expansions`, punktacja prefiksu): sprawdzić w dokumentacji tej wersji albo w kodzie z tagu `v9.4.0` i wpisać źródło do specyfikacji.
3. **Odsetek trafień w Varnishu i koszt BFF.** Sklep ma dziś jedną replikę (PERF-5 nie ruszył). Sprawdzić scenariuszem k6 `suggest` w `load/`, z sekwencjami naciśnięć klawiszy ułożonymi z nazw produktów.
4. **Liczba żądań na jedno wyszukiwanie przy opóźnieniu 200 ms** (podstawa D5): policzyć w E2E na typowych frazach.
5. **Kategorii jest najwyżej kilka tysięcy.** Przy większej liczbie dopasowanie w PHP przenosi się do ES. Dziś jest ok. 180.

## 5. Plan (PR-y)

1. **Specyfikacja i eksperyment.** Sekcja „Podpowiedzi” w `docs/features/search/spec.md` z usunięciem pozycji z „Poza zakresem”, raport eksperymentu (założenie 1) w `docs/reports/`, potem przegląd agentem `verifier` (opus) przed implementacją. Projekt zmienia skalę gorącej ścieżki, więc ten przegląd jest wymagany.
2. **API, OpenAPI i Varnish** (zależy od 1). TDD dla dopasowania kategorii i walidacji. Integracyjny ES: prefiks, polskie znaki, szkic, kolejność. Funkcjonalny: 400, 503, nagłówki, `xkey`. Klient TS przez `make api-client`.
3. **Sklep** (zależy od 2). BFF, combobox, Vitest (P2 z wstrzymaną odpowiedzią, klawiatura, `aria-live`, błąd), E2E: fraza → podpowiedź → `/p/<slug>`, ścieżka samą klawiaturą, 375 px.
4. **Scenariusz k6 i pomiar budżetu** na lokalnym `server`. Po PERF-3 backend Varnisha z limitem (może wejść do PERF-3, jeśli ruszy wcześniej).

## 6. Decyzje właściciela (jedna odpowiedź może przyjąć wszystkie rekomendacje)

- **D1. Termin.** Epiki funkcjonalne są wstrzymane. *Rekomendacja:* teraz tylko PR 1 (specyfikacja i eksperyment, bez kodu produkcyjnego). Implementacja po pomiarze PERF-2B na worf.pl i po PERF-3, bo bez limitu współbieżności podpowiedzi konkurują z listingiem o wątki API.
- **D2. Które kategorie.** *Rekomendacja:* kategorie, których nazwa pasuje do frazy („namio” → Namioty). Alternatywa „kategorie znalezionych produktów” wymaga agregacji przy każdym znaku, czyli kosztu faset.
- **D3. Cena w podpowiedzi.** *Rekomendacja:* w pierwszej wersji bez ceny: jedno żądanie i jedna odpowiedź w cache. Cena z indeksu łamałaby zasadę „cena na kafelku z oferty”. Poprawna cena to drugie żądanie `product-offers` przy każdym odświeżeniu listy.
- **D4. Niezgodność z `/szukaj`.** Podpowiedzi dopasowują prefiks, `/szukaj` całe słowa. „plec” pokaże plecaki, a Enter da „Nie znaleźliśmy produktów”. *Rekomendacja:* przyjąć to w pierwszej wersji i dodać pozycję „Pokaż wszystkie wyniki dla „…””. Prefiks w `/szukaj` zmienia zapytanie listingu i fasety zmierzone w PERF-2B, więc to osobna decyzja po pomiarze.
- **D5. Budżet (nowe W21).** *Propozycja:* API po stronie serwera, zimne: p50 50 ms, p95 100 ms, p99 250 ms; z Varnisha p95 20 ms; przepustowość co najmniej 5 × tempo wyszukiwań z W9. Liczba 5 to założenie 4 do potwierdzenia, nie pomiar. Wynik wpisuje się do W1–W20 w planie programu.
- **D6. Gdy `bool_prefix` nie zmieści się w budżecie.** *Rekomendacja:* `index_prefixes` na `name.folded`, czyli zmiana definicji indeksu i pełna przebudowa w oknie serwisowym (M7). Dziś przebudowa przekracza limit Joba (7,27 h przy 6 h), więc to decyzja dopiero po PERF-6 albo z jawnym oknem.
- **D7. Limit na adres klienta.** *Rekomendacja:* bez limitera; przed zalaniem chronią cache Varnisha i limit współbieżności z PERF-3. Publiczne odczyty katalogu też go nie mają.

Szczegóły rozstrzygam sam i zapiszę je w specyfikacji jako założenia: opóźnienie 200 ms, limit czasu ES 500 ms, TTL 60 s, normalizacja w BFF.
