# Plan: drzewo kategorii w panelu według Paces

Plan zatwierdzony przez właściciela 2026-12-13 (D1–D6 z korektami w §6), w implementacji. Polecenie: lista kategorii, edycja, dodawanie, zmiana
kolejności i rodzica oraz usuwanie w wyglądzie Paces (skórka Minimal), funkcjonalnie jako drzewo, „jak najbardziej
profesjonalnie”. Po ukończeniu działanie trafia do `docs/features/admin-features/spec.md` („Ekran „Kategorie””),
a ten plan się usuwa.

Poza zakresem (osobna sesja przeglądu całego panelu): logowanie, topbar, sidenav, `PageHeader` i okruszki.
Wspólne komponenty list (`RowActions`, przyciski akcji 30 px, nagłówki tabeli) projektuje też sesja listy produktów
(`docs/features/admin-products/plan.md` na jej gałęzi): bierzemy z niej to, co już będzie, i nie dublujemy klocków.
Admin nie musi spełniać WCAG (decyzja właściciela); klawiatura, etykiety i fokus zostają, bo są w liście jakości.

Zrzuty „przed” (wzorzec i nasz ekran, 1280/768/375, najechanie, menu kontekstowe, przeciąganie, okna; obok siebie
w plikach `*-sbs.png`): `~/Development/claude/categories-ui-agent/shots/`, skrypty w
`~/Development/claude/categories-ui-agent/tests/` (poza repo: licencja szablonu).

## 1. Stan obecny

### Panel

`/categories` (`CategoriesView`, `src/categories/`) jest już drzewem, ale wygląda jak własna lista, nie jak Paces:

- Reka UI `Tree` (`role="tree"`, strzałki, rozwijanie), wszystkie węzły rozwinięte na starcie; wiersz: chevron,
  pogrubiona nazwa, slug, „Produkty: N”, sześć kwadratowych przycisków 34 px (dodaj podkategorię, edytuj, przenieś
  do…, w górę, w dół, usuń) w każdym wierszu.
- Przeciąganie natywnym HTML5 DnD na cały wiersz: strefy przed / do środka / za (ćwiartki wysokości), znacznik to
  cień 2 px albo tło. Brak uchwytu, własnego podglądu, auto-rozwijania zwiniętego węzła, auto-przewijania, zmiany
  poziomu przesunięciem w poziomie i informacji „tu nie wolno”. W Playwrighcie znacznik się nie pojawił
  (`ours-drag-*.png`), więc przeciąganie nie ma dziś testu przeglądarkowego.
- Okna: dodanie i edycja (nazwa, slug), „Przenieś do…” (`CategoryCombobox` z „Poziom główny”, poddrzewo wyłączone),
  usunięcie (`ConfirmDialog`). Po każdej zmianie drzewo przeładowuje się z API; jedna zmiana naraz.
- Brak wyszukiwania w drzewie, „rozwiń/zwiń wszystko”, nagłówków kolumn, stopki i menu kontekstowego.
- Na 375 px każdy wiersz łamie się na dwie linie z rzędem sześciu przycisków (`plugins-sortable-vs-ours-375-sbs.png`).

### API (`openapi-admin.json`, Catalog)

Kontrakt pokrywa wszystkie operacje drzewa; zmiany API nie są potrzebne (D6):

| Operacja | Endpoint | Gwarancje |
|----------|----------|-----------|
| Odczyt | `GET /admin/categories?withCounts=true` | całe drzewo w kolejności sklepu; `productCount` bezpośrednich produktów (`BoundedCount` do 1000), `version`, `path` |
| Dodanie | `POST /admin/categories` (`name`, `slug`, `parentId`) | na końcu rodzeństwa; slug unikalny wśród rodzeństwa, zarezerwowane slugi w korzeniu |
| Edycja | `PUT /admin/categories/{id}` (`name`, `slug`, `version`) | 409 wersji; zmiana sluga zapisuje przekierowania 308 |
| Przeniesienie i kolejność | `POST /admin/categories/{id}/move` (`parentId`, `position`, `version`) | jedna komenda na zmianę rodzica i kolejności; blokada całego drzewa (`CategoryTreeLock`), więc równoległe przeniesienia nie tworzą cyklu; 409 cyklu, głębokości (`MAX_DEPTH = 4`), sluga i wersji; przekierowania starych ścieżek |
| Usunięcie | `DELETE /admin/categories/{id}?version=` | tylko pusta kategoria (bez podkategorii i produktów) |

Skutki zmiany (`CategoryTreeChanged`): purge tagu `catalog` w Varnishu raz na zdarzenie
(`InvalidateStorefrontOnCategoryTreeChange`), a dla `Revised` (nazwa, slug) i `Moved` (zmiana rodzica) przebudowa
indeksu produktów poddrzewa (`ReindexSubtreeOnCategoryTreeChange`). Zmiana kolejności (`Reordered`) nie reindeksuje.

### Skala

- Model: lista sąsiedztwa ze zmaterializowaną ścieżką (`docs/vision.md`), najwyżej 4 poziomy. `docs/vision.md` nie
  podaje docelowej liczby kategorii; dane demo: około 100 kategorii końcowych, lokalny zbiór 10 mln produktów
  (stos `esidx`) ma 180 kategorii (7 głównych, 133 końcowe).
- Pomiar (lokalnie, stos `esidx`, 10 001 282 produktów, 180 kategorii): zapytanie liczników `countAll` 38 ms.
  Koszt rośnie liniowo z liczbą kategorii (najwyżej 1001 wierszy indeksu na kategorię), więc przy 2000 kategorii
  szacunkowo poniżej 0,5 s. Całe drzewo w jednym odczycie zostaje; leniwe ładowanie gałęzi nie jest potrzebne.
- Bez leniwego ładowania, wirtualizacji i paginacji (decyzja właściciela): całe drzewo renderuje się od razu.
- Przeniesienie albo zmiana nazwy kategorii głównej reindeksuje wszystkie produkty poddrzewa (przy 10 mln i 7
  działach średnio około 1,4 mln dokumentów). Przeciąganie upraszcza takie zmiany, dlatego zmiana rodzica
  przeciągnięciem wymaga potwierdzenia (D5).

## 2. Wzorzec

Paces ma drzewo, wbrew założeniu z polecenia: strona `plugins-tree-view` (jsTree, jQuery) ze skórką Paces
(`assets/css/plugins/_treeview.css`), w tym przykłady „Context Menu” i „Drag & Drop”. Do tego `apps-ecommerce-categories`
(lista kategorii jako tabela z oknem „Add New Category”) i `plugins-sortable` (zagnieżdżone listy z uchwytem,
SortableJS). Kodu ani jQuery nie bierzemy (ADR `ui-reference-templates`): odtwarzamy wygląd i zachowanie na naszych
komponentach. Projekt łączy trzy ekrany (D1):

| Element | Ekran wzorca | Wartości (computed styles przy 1280 px, Minimal) |
|---------|--------------|----------------------------------------------------|
| Rama: karta, nagłówek karty | `apps-ecommerce-categories` | nagłówek 68 px, padding 15 px 20 px; wyszukiwarka 227 × 37 px, r 10, ikona, pl 40 px, obramowanie `#e7e9eb`; „Add Category” 37 px, r 10, padding 7 px 16 px, 14 px/500, primary `rgb(69 87 163)` |
| Nagłówki kolumn | `apps-ecommerce-categories` | wiersz tła light/25; 11 px/700 uppercase, padding 8 px 8 px 8 px 18 px; strzałki sortowania pomijamy (kolejność drzewa ustawia pracownik) |
| Wiersz | `apps-ecommerce-categories` | komórka 14 px, padding 12 px 10 px 12 px 18 px, najechanie tło light/45; nazwa 14 px/500, najechanie primary |
| Akcje w wierszu | `apps-ecommerce-categories` | 30 × 30 px, r 10, obramowanie 1 px `#e7e9eb` (najechanie default-400), odstęp 5 px, ikony 16 px |
| Drzewo w kolumnie nazwy | `plugins-tree-view` | przełącznik 24 × 22 px, linie kropkowane łączące poziomy, ikona folderu 16 px (zamknięty: wypełniony, otwarty: kontur; kolor warning `rgb(255 170 64)`), liść: ikona dokumentu; zaznaczony węzeł primary/15 i tekst primary, r 4; nieaktywny default-400 |
| Menu kontekstowe | `plugins-tree-view`, „Context Menu” | prawy klik na węźle: karta z obramowaniem default-300, r, cień, pozycje default-600, najechanie default-100 (Create, Rename, Delete, Edit ›) |
| Przeciąganie | `plugins-tree-view` „Drag & Drop” i `plugins-sortable` | uchwyt `grip-horizontal` 16 px, margines 10 px, kursor `move`, najechanie primary; duch na miejscu źródła default-100, r 4; animacja przestawienia 150 ms; pomocnik przy kursorze z nazwą i znakiem ✓ (zielony) / ✗ (czerwony) |
| Okno dodania i edycji | `apps-ecommerce-categories`, „Add New Category” | `lg:max-w-3xl`, nagłówek p-5 14 px/500 z ×, pola w dwóch kolumnach, stopka z linią: „Cancel” (light) i akcja primary; wejście skala 95 → 100 %, 200 ms |
| Stopka karty | `apps-ecommerce-categories` | „Showing 1 to 8 of 10 categories” (tekst default-400); paginacji drzewo nie ma |

Pełne wartości: `shots/paces-categories-computed.json`, `shots/paces-tree-computed.json`.

## 3. Projekt ekranu

- **Karta „Kategorie”**: w nagłówku po lewej wyszukiwarka „Szukaj kategorii…”, po prawej „Rozwiń wszystko” /
  „Zwiń wszystko” i „Dodaj kategorię” (primary). Pod nim nagłówki kolumn: KATEGORIA, SLUG, PRODUKTY, AKCJE.
- **Wiersz węzła**: uchwyt (tylko z `MANAGE_CATEGORIES`), wcięcie poziomu z liniami kropkowanymi, przełącznik, ikona
  folderu albo dokumentu, nazwa; slug; liczba produktów („ponad 1000” przy limicie) jako link do listy produktów
  z filtrem tej kategorii; akcje: „Dodaj podkategorię”, „Edytuj”, „Usuń” (jak oko/edycja/kosz wzorca) i „Więcej”
  (menu: „Przenieś…”, „W górę”, „W dół”, „Zobacz w sklepie”). To samo menu otwiera prawy klik
  i klawisz menu kontekstowego na węźle (shadcn-vue `context-menu` na Reka UI, bez nowej zależności npm).
- **Wyszukiwanie**: filtr po nazwie i slugu na wczytanym drzewie (ta sama normalizacja co `CategoryCombobox`:
  NFC, `toLocaleLowerCase("pl")`), widoczne trafienia z przodkami, przodkowie rozwinięci, trafienie podświetlone;
  fraza w adresie (`useListUrlState`). W trakcie filtrowania przeciąganie jest wyłączone (ukryte rodzeństwo dałoby
  nieprzewidywalną pozycję); menu działa.
- **Rozwijanie**: na starcie rozwinięte kategorie główne (widać drugi poziom), stan rozwinięcia zostaje po
  przeładowaniu drzewa po zmianie i odsłania miejsce nowej albo przeniesionej kategorii.
- **Przeciąganie** (D2, D3): za uchwyt; cel: przed, za albo do środka węzła, a przy końcu poddrzewa przesunięcie
  w lewo wybiera wyższy poziom; zwinięty węzeł rozwija się po 500 ms nad nim; region przewija się przy krawędzi;
  niedozwolone miejsca (własne poddrzewo, głębokość ponad 4 poziomy liczona z drzewa API, bez zgadywania reguł
  slugów) pokazują ✗ i nie przyjmują upuszczenia. Escape anuluje. Zmiana kolejności zapisuje się od razu,
  zmiana rodzica po potwierdzeniu (D5). Na czas zapisu drzewo jest zablokowane (`aria-busy`), po odpowiedzi
  przeładowane z API, a fokus wraca na przeniesiony węzeł. Odmowa API (409 sluga, wersji, głębokości) w alercie nad
  drzewem jak dziś.
- **Klawiatura i dotyk**: strzałki, Enter, spacja, Home/End jak w Reka `Tree`; klawisz menu albo Shift+F10 menu
  węzła; przenoszenie bez myszy przez „W górę”, „W dół”, „Przenieś…”. Na ekranie dotykowym te
  same pozycje menu (natywne przeciąganie na dotyku zależy od przeglądarki: do sprawdzenia, nie obiecujemy).
- **Edycja** (D4): jedno okno dodania i edycji w układzie „Add New Category” (Nazwa | Slug w dwóch kolumnach,
  „Anuluj” i „Dodaj” / „Zapisz”), w dodaniu podkategorii informacja o rodzicu; pola zablokowane na czas żądania.
- **Przenieś…**: okno z wyborem rodzica (`CategoryCombobox`, „Poziom główny”, poddrzewo wyłączone) i pozycji wśród
  jego dzieci („Na początku”, „Za: <kategoria>”…, domyślnie na końcu); alternatywa dla przeciągania z klawiatury
  i dotyku. Wynik to ta sama komenda `move` co przy przeciąganiu.
- **Usuwanie**: `ConfirmDialog` jak dziś (tylko pusta kategoria, odmowa API w oknie). Dla kategorii z podkategoriami
  albo produktami akcja jest widoczna, a okno od razu mówi, dlaczego nie można (liczby z drzewa), zamiast 409 po
  kliknięciu.
- **Stopka**: „Kategorie: N, poziomy: najwyżej 4” (N z drzewa), przy filtrze „Pasuje: M z N”.
- **375 px**: jak wzorzec, tabela przewija się w swoim regionie karty (strona nie przewija się w poziomie); kolumna
  akcji przyklejona do prawej, w niej tylko „Więcej”.
- **Stany**: szkielet wierszy przy wczytywaniu, pusty stan z „Dodaj kategorię”, błąd z „Spróbuj ponownie” (jak dziś),
  pusty wynik wyszukiwania z „Wyczyść”.

## 4. Biblioteka drzewa (D2)

Wymagania: dostępne drzewo z klawiaturą, przeciąganie z instrukcją miejsca (przed / za / do środka / wyższy poziom),
auto-przewijanie, własny wygląd na tokenach panelu, opcjonalna wirtualizacja; bez drugiej biblioteki UI (ADR
`admin-ui-library`) i bez jQuery (ADR `ui-reference-templates`).

| Opcja | Co daje | Wady | Ocena |
|-------|---------|------|-------|
| **A. Reka UI `Tree` (jest) + `@atlaskit/pragmatic-drag-and-drop`** (core, `-hitbox`, `-auto-scroll`) | Reka: ARIA tree, klawiatura, `TreeVirtualizer`; Pragmatic: cienka warstwa nad natywnym DnD (Atlassian, Apache-2.0, używana w Jira, Trello, Confluence), hitbox drzewa z instrukcjami `reorder-above/below`, `make-child`, `reparent` i `blocked`, auto-przewijanie regionu, własny podgląd przeciągania. Dokumentacja Reka UI pokazuje drzewo z przeciąganiem właśnie na tym rdzeniu | nowa zależność (3 pakiety, bez Reacta) | **rekomendacja** |
| B. Reka UI `Tree` + własne rozszerzenie natywnego DnD | bez zależności; obecny kod jest punktem wyjścia | własny kod na znane pułapki przeglądarek (migotanie `dragleave`, przewijanie kontenera, podgląd w Safari i Firefoksie, wykrywanie poziomu z przesunięcia); szacunkowo 200–300 linii z testami | alternatywa |
| C. Gotowe drzewo Vue (`@he-tree/vue`, `vue-virtual-tree` i podobne) | przeciąganie i wirtualizacja w pakiecie | własny render i model, brak semantyki `role="tree"` i klawiatury Reka; utrzymanie zależne od jednej osoby; dublowanie klocka drzewa (już jest w `CategoryCombobox` i ekranie) | odrzucona |
| D. Drzewo z biblioteki UI (PrimeVue, Element Plus, Naive UI) | komplet funkcji | druga biblioteka UI z własną stylistyką, sprzeczna z ADR | odrzucona |
| E. jsTree (to, czego używa wzorzec) | wygląd 1:1 | jQuery, kod szablonu, wykluczone przez ADR | odrzucona |

## 5. API (D6)

Zmian kontraktu nie trzeba: przeniesienie z pozycją, wersja, blokada drzewa, przekierowania, purge Varnisha
i reindeks poddrzewa już działają.

Wersjonowanie (sprawdzone w `Category`, `CategoryTree::move`): `version` kategorii rośnie przy edycji i każdym
przeniesieniu, także w obrębie rodzica; edycja, przeniesienie i usunięcie wysyłają wersję z widoku, a inna daje 409
`category-modified`. Przy konflikcie (409 wersji albo 404) panel przeładowuje drzewo i mówi pracownikowi, że
kategoria zmieniła się w międzyczasie (decyzja właściciela). Wersja nie obejmuje kolejności rodzeństwa: gdy ktoś inny
przestawił rodzeństwo, przeniesienie się uda, a kategoria może stanąć o miejsce obok zamierzonego; drzewo zostaje
spójne i panel od razu pokazuje wynik po przeładowaniu. Bez rozbudowy API (decyzja właściciela).

Cache sklepu: każda zmiana drzewa czyści tag `catalog` (cały katalog w Varnishu). Seria przeciągnięć to seria
purge'ów; przy rzadkich zmianach drzewa i etapie demo zostaje bez zmian.

## 6. Decyzje do zatwierdzenia (rekomendacja pierwsza)

| # | Decyzja | Rekomendacja | Alternatywa |
|---|---------|--------------|-------------|
| D1 | Wzorzec ekranu | rama i kolumny z `apps-ecommerce-categories`, drzewo w kolumnie nazwy w skórce jsTree Paces z `plugins-tree-view` (linie, foldery, zaznaczenie, menu kontekstowe), uchwyt i duch z `plugins-sortable` | samo drzewo jsTree w karcie (bez kolumn i akcji w wierszu, wszystko z menu kontekstowego) albo zagnieżdżone ramki `plugins-sortable` |
| D2 | Silnik przeciągania | A: Reka `Tree` + `@atlaskit/pragmatic-drag-and-drop`, `-hitbox`, `-auto-scroll` (nowa zależność) | B: własne rozszerzenie natywnego DnD bez zależności |
| D3 | Znacznik upuszczenia | linia 2 px w kolorze primary od wcięcia poziomu docelowego (przed / za, także wyższy poziom), cel „do środka” podświetlony jak zaznaczony węzeł jsTree (primary/15, r 4), pomocnik ✓/✗ jak jsTree; odstępstwo od trójkątnego markera jsTree z powodu funkcji (widać docelowy poziom), zapisane w specyfikacji | marker jsTree 1:1 (trójkąt przy pozycji, bez linii) |
| D4 | Edycja | **zatwierdzone z korektą:** jedno dopracowane okno dodania i edycji, bez zmiany nazwy w miejscu; „Przenieś…” w menu z wyborem rodzica i pozycji | — |
| D5 | Zmiana rodzica przeciągnięciem | potwierdzenie w małym oknie („Przenieść Namioty do Turystyka › Biwak? Zmienią się adresy kategorii i podkategorii, stare przekierują; produkty poddrzewa zostaną przeindeksowane.”); zmiana kolejności w obrębie rodzica bez potwierdzenia | bez potwierdzenia (cofnięcie przeciągnięciem z powrotem) |
| D6 | API | **zatwierdzone z korektą:** bez zmian; przy konflikcie odświeżenie drzewa i komunikat (§5) | — |

D1, D2 (A), D3 i D5 zatwierdzone bez zmian. Wszystko poza tabelą rozstrzygam sam (szczegóły wyglądu według wartości wzorca, zachowanie klawiatury, testy).

## 7. Organizacja pracy

- Gałąź `epic/admin-categories-paces` od `develop`, jeden finalny PR do `develop` (squash).
- Kolejność: zależności → przeciąganie i drzewo (`CategoryTree` w nowym układzie, hitbox, znacznik, pomocnik,
  auto-przewijanie) → menu kontekstowe i „Więcej” → wyszukiwanie, rozwijanie, stopka → okno w układzie wzorca
  i „Przenieś…” z pozycją → potwierdzenie zmiany rodzica → 375 px → testy → `make check` → zrzuty →
  `/code-review medium` przez niezależnego subagenta → poprawki → PR.
- Wspólne klocki: przyciski akcji 30 px i nagłówki kolumn bierzemy z gałęzi produktów, jeśli wejdą wcześniej do
  `develop`; inaczej powstają raz w `src/components/list/` i sesja produktów je przejmuje (notatka w folderze
  wspólnym). Nowe kolory (folder warning, linie drzewa) jako tokeny w `tokens.css`.
- `verifier` nie jest potrzebny: API się nie zmienia, a reguły drzewa egzekwuje API (ryzyko po stronie widoku).

## 8. Testy i weryfikacja

- Vitest (jeden poziom na przypadek): instrukcja hitboxa → `MoveCommand` (przed, za, do środka, wyższy poziom,
  zablokowane: własne poddrzewo, głębokość), filtr drzewa (polskie znaki, przodkowie, pusty wynik), „Przenieś…”
  z pozycją, konflikt wersji (przeładowanie i komunikat), potwierdzenie zmiany rodzica, menu kontekstowe
  (prawy klik, Shift+F10, fokus po zamknięciu), stan rozwinięcia po przeładowaniu. Istniejące testy
  `categoryTree`, `CategoryTreeInteraction`, `CategoriesView` dostosowane, nie osłabione.
- E2E: jeden scenariusz przeciągnięcia (zmiana kolejności i zmiana rodzica z potwierdzeniem) na danych z
  `make seed`; dziś przeciągnięcia nie testuje nic poza jsdom.
- `make check`, `make -C apps/admin test`, `quick` na PR.
- Zrzuty porównawcze (wzorzec po lewej, nasz ekran po prawej) w 1280/768/375 i reflow 320: ekran, najechanie wiersza
  i akcji, zaznaczony węzeł, menu kontekstowe i „Więcej”, przeciąganie (przed, do środka, wyższy poziom,
  zablokowane), okno dodania i edycji, „Przenieś…”, potwierdzenie przeniesienia, wyszukiwanie, stany
  pusty i błąd. Katalog: `~/Development/claude/categories-ui-agent/shots/after/`.
