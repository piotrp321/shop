# ADMIN-SCREENS: stany, okna cen, promocje, kody rabatowe i zamówienia w standardach panelu, bez PrimeVue

Część 2 przebudowy panelu `apps/admin` (część 1: ADMIN-DESIGN, `docs/features/admin-design/spec.md`). Ekrany stanów magazynowych,
okna ceny, promocji, kodów rabatowych i zamówień są na tokenach, komponentach shadcn-vue i standardach
listy, formularza i okien z ADMIN-DESIGN, a PrimeVue nie ma w panelu. API i wygenerowany klient się nie zmieniły: panel
pokazuje wyłącznie dane, które API już zwraca, a wszystkie liczby (ceny, sumy, stany, poziomy, statusy) liczy API.

Issues: #462, #135, #260, #261, #272, #273, #304, #336, #337, #343, #393, #446, #507, #508
Zakres: `apps/admin`, `e2e/support/price-change.ts`, `e2e/support/panel-orders.ts`, `e2e/support/promotions.ts`, `e2e/support/catalog-admin.ts`, `e2e/tests/admin-design.spec.ts`, `e2e/tests/catalog-admin.spec.ts`, `e2e/tests/price-change.spec.ts`, `e2e/tests/stock-receipt.spec.ts`, `e2e/tests/promotions.spec.ts`, `e2e/tests/order-management.spec.ts`, `e2e/tests/staff-dashboard.spec.ts`, `CLAUDE.md`, `README.md`, `docs/vision.md`, `docs/adr/admin-ui-library.md`, `docs/features/admin-design/spec.md`, `docs/features/walking-skeleton/spec.md`, `docs/features/catalog-admin/spec.md`, `docs/features/order-management/spec.md`, `docs/features/promotions/spec.md`, `docs/features/discount-codes/spec.md`, `docs/features/inventory/spec.md`, `docs/features/pricing/spec.md`

## Cel i zakres

Cel: każdy ekran panelu ma wygląd i zachowanie według standardów ADMIN-DESIGN, spełnia reguły WCAG 2.2 AA poza kontrastem kolorów (panel go nie musi spełniać,
`docs/adr/ui-reference-templates.md`), a panel nie ma PrimeVue. Kryterium: axe (reguły WCAG 2.0–2.2 A i AA bez `color-contrast`) nie zgłasza naruszeń na ekranach i oknach tej funkcji przy
1280 i 768 px, reflow przy 320 px przechodzi, okna mieszczą się przy 375 px, każda funkcja ze spisu „Zachowane
funkcje” działa, a `primevue`, `@primeuix/themes` i `primeicons` nie ma w `package.json` ani w kodzie.

W zakresie:

- Stany magazynowe (`/inventory`) z oknami przyjęcia, korekty i historii oraz okna zmiany ceny i historii ceny w karcie
  „Ceny i stany” formularza produktu (wspólne `PriceDialogs.vue`). Osobnego ekranu cen (`/prices`) nie ma.
- Promocje (`/promotions`, `/promotions/new`, `/promotions/:id`) z wyborem wariantów, i kody rabatowe
  (`/discount-codes`, `/discount-codes/new`, `/discount-codes/:id`).
- Metody dostawy: lista i formularz (`/delivery`, `/delivery/new`, `/delivery/:id`; sekcja „Metody dostawy”).
- Treści: banery, sekcje strony głównej z wyróżnionymi kategoriami i strony informacyjne (`/content/…`; sekcja „Treści”).
- Zamówienia: lista (`/orders`, także „Zwroty pieniędzy” `?refund=pending`) i szczegóły (`/orders/:id`) z osią czasu.
- Panel bez PrimeVue, bez listy `LEGACY_FILES` w konfiguracji ESLint i bez mostu „starych list” w menu (sekcja
  „Usunięcie PrimeVue”).
- Toasty w całym panelu: położenie względem paska zapisu i nazwa regionu (#507, #508, sekcja „Toasty”).
- Wspólne wyszukiwanie po nazwie (`useNameSearch`) dla listy produktów, Stanów i wyboru wariantów promocji.
- Zgłoszenia #135, #260, #261, #272, #273, #304, #336, #337, #343, #393, #446, #507, #508 (sekcja „Zgłoszenia
  zamykane przez epik”).

Standardy, tokeny, powłoka i decyzje D1–D14 ADMIN-DESIGN obowiązują na tych ekranach; ta specyfikacja opisuje tylko
ekrany i dopowiedzenia standardów potrzebne tym ekranom. Użytkownicy i uprawnienia: klucze uprawnień
z `GET /api/v1/admin/me` (`docs/features/staff-rbac/spec.md`); panel tylko ukrywa elementy, uprawnienia egzekwuje API (403 widoku
jest zabezpieczeniem).

## Dopowiedzenia standardów

- **Lista pogrupowana po produkcie** (Stany): API stronicuje produkty (`perPage` liczy produkty, każdy ze
  wszystkimi wariantami). `useCursorPager` stronicuje produkty (jego `Row` to produkt z API), a composable listy
  rozbija je na wiersze w `computed`, więc „Pokazano produkty X–Y” liczy produkty. `DataTable` dostaje wiersz grupy
  produktu (`product-row`: komórka `<th scope="rowgroup">` na całą szerokość z nazwą `name` pogrubioną)
  i pod nim wiersze wariantów (`stock-row`, każdy z `variant-label`); wiersz grupy nie ma akcji i nie ma `stock-row`. Helpery E2E (`e2e/support/price-change.ts`,
  `e2e/support/catalog-admin.ts`) znajdują `name` w wierszu grupy, a wiersz wariantu bezpośrednio pod nim.
- **Nadpisanie po zapisie**: wynik zapisu stanu (`savedStocks` w `useStockList`) jest nakładką w `computed` nad `items` pagera; composable nie zapisuje do `items`. Nakładka
  obowiązuje, dopóki wersja z listy nie jest nowsza od zapisanej (`saved.version > listed.version` albo wartość z listy
  jest `null`), i nie jest czyszczona na starcie żądania, więc w trakcie odświeżenia wiersz nie wraca do starego stanu.
- **Wybór wariantów promocji** (`PromotionVariantPicker`) składa własną listę z czystych funkcji `src/prices/pricePage.ts`,
  `fetchPricePage({ query, after })` i `priceRows(items)`: woła `useCursorPager(fetchPricePage, …)` z zapytaniem w pamięci: własne pole wyszukiwania, 25 produktów na stronę, bez
  wyboru rozmiaru i bez stanu w adresie (ADMIN-DESIGN, „Standard listy”). Klasy podatkowe czyta formularz produktu
  (`fetchTaxClasses` z `GET /api/v1/admin/tax-classes` i `taxClassName`, wspólny moduł
  `src/products/taxClasses.ts`).
- **Dwie kolumny i kolejność fokusu**: formularze promocji i kodu oraz szczegóły zamówienia mają układ standardu
  formularza: kolumna boczna stoi w DOM przed główną, poniżej 1280 px jest nad nią, a od 1280 px po prawej i Tab zaczyna
  od niej. To ten sam wyjątek od „kolejności zgodnej z układem”, który ADMIN-DESIGN („Dostępność”) ma dla formularza
  produktu; obejmuje te trzy ekrany (A4).
- **Okna z polami** stoją na `Dialog` shadcn-vue według „Standardu formularza i okien” ADMIN-DESIGN (fokus w pierwszym
  polu, „Zamknij”, szerokość `min(28rem, 100vw - 2rem)`, po błędzie fokus na komunikacie). Przycisk zapisu okna ma
  wariant `interface` z etykietą skutku („Zapisz cenę”, „Przyjmij”, „Zapisz korektę”), a przy anulowaniu i zwrocie
  zamówienia wariant `destructive`. Okna historii: szerokość `min(56rem, 100vw - 2rem)`, tabela w przewijanym regionie
  z priorytetami kolumn, „Pokaż więcej” i „Spróbuj ponownie”.
- **Kontrolki**: filtr kategorii to `CategoryCombobox`, filtr statusu `Select`, przełączniki `Switch` z etykietą, pola
  liczbowe `Input` (`inputmode="numeric"` albo `"decimal"`, parsowanie w `parseGross` i `parseCount` z komunikatami
  walidacji), rodzaj rabatu kodu grupa opcji `RadioGroup` (komponent shadcn-vue skopiowany do `src/components/ui/`,
  prymityw Reka UI), komunikaty `Alert` (błędy na stronach formularzy promocji i kodu, szczegółów zamówienia i w wyborze
  wariantów: tokeny `status-danger`, #446; alerty błędów w oknach ceny, Stanów i zmiany statusu
  zamówienia: wariant `destructive`), statusy `Badge` z tokenami `status-*`.
- **Wspólne wyszukiwanie po nazwie** (`src/composables/useNameSearch.ts`): jedno miejsce reguł wyszukiwania po nazwie
  dla listy produktów, Stanów i wyboru wariantów promocji: fraza po przycięciu ma od 2 do 100 znaków (punkty
  kodowe, jak liczy API), opóźnienie 300 ms, podpowiedź dla frazy za krótkiej („Wpisz co najmniej 2 znaki, aby
  wyszukać.”) i za długiej („Wpisz najwyżej 100 znaków, aby wyszukać.”), pusta fraza to brak filtra. Zwraca pole
  wyszukiwania, podpowiedź, `reset` (anuluje oczekujące opóźnienie, także przy odmontowaniu) i `setFromAddress`, a
  zastosowaną frazę (albo `null`) przekazuje funkcji `apply` podanej przez listę: na listach to zapis `q` do adresu
  (`useListUrlState`), w wyborze wariantów przypisanie do zapytania w pamięci. Wpisanie wartości z adresu (wejście,
  Wstecz: `setFromAddress`) ustawia pole bez ponownego `apply`. Testy reguł są raz, w `tests/useNameSearch.test.ts`;
  testy list sprawdzają tylko połączenie z adresem albo zapytaniem. Reguły kodów rabatowych (1–32 znaki, przycinanie
  `\p{Cf}`) i zamówień (po Enterze, 3–254 znaki) są w ich composables.
- **Fokus po zmianie strony listy, po błędzie i po 403** według standardu: widoki list stanów, promocji, kodów
  i zamówień nie mają własnej obsługi fokusu. Fokus pagera prowadzi `usePagerFocus` (`ListPager`, wybór wariantów
  promocji): zostaje na naciśniętym przycisku, a gdy kolejna strona go wyłącza (ostatnia albo pierwsza), przechodzi na
  drugi, ale tylko wtedy, gdy fokus jest wolny (`body`) albo wciąż w pagerze, i najwyżej raz na naciśnięcie, więc
  późniejsza odpowiedź (np. wyszukiwania) nie zabiera go z pola, w którym jest pracownik. Błąd, ponowienie i 403
  obsługuje `DataTable`. „Wyczyść filtry” zostawia fokus na polu wyszukiwania, a na liście promocji, która go nie ma,
  na filtrze „Status”.
- **Testowe identyfikatory**: elementy ekranów mają stabilne `data-testid`, których używają testy komponentów i E2E;
  nowe i zmienione opisuje sekcja „Testowe identyfikatory”.

## Stany magazynowe i okna cen

Lista stanów: H1 i okruszki („Pulpit › Magazyn › Stany magazynowe”), karta listy ze
standardowym paskiem narzędzi: wyszukiwanie po nazwie produktu (`useNameSearch`: od 2 do 100 znaków, z opóźnieniem i
podpowiedzią; pole `searchbox` „Szukaj po nazwie produktu”), filtr kategorii `CategoryCombobox` (z podkategoriami, nazwa
dostępna „Kategoria”, #343), rozmiar strony 10/25/50 produktów (domyślnie 10; wartość 10 nie trafia do adresu, a do
żądania API trafia zawsze, bo domyślne API to 25), „Wyczyść filtry”. Stan w adresie: `q`, `category`, `perPage`
(`useListUrlState`). Pusta lista: „Nie ma jeszcze produktów z wariantami.” albo wspólne „Brak wyników dla wybranych
filtrów.”. Błąd przy zmianie zapytania ukrywa tabelę i pager do udanego ponowienia (#272); 403 bez ponowienia.

Wiersz produktu: nazwa pogrubiona. Pod nim wiersze
wariantów z etykietą wariantu („Wariant domyślny” dla pustej etykiety).

Zmiana ceny i historia ceny są w karcie „Ceny i stany” formularza produktu (`/products/:id`, wiersz `price-stock-row`,
przycisk `change-price`); okna są wspólnym `PriceDialogs.vue`.

- **Okno „Zmień cenę”** (`change-dialog`): tytuł „Zmień cenę”, nazwa produktu i wariantu, bieżąca cena brutto, podgląd
  stawki, pole „Nowa cena brutto (zł)” (`gross-input`) z fokusem po otwarciu także z klawiatury (#273), przycisk „Zapisz
  cenę” (wariant `interface`, #135) i „Anuluj”. Szerokość mieści się w 375 px (#393). Błędy: 422 i 409
  `price-locked-by-promotion` przy polu (z komunikatem z API), 403 i 404 w komunikacie okna (`change-error`); inny 409
  to komunikat `change-conflict` i odświeżenie bieżącej strony bez gubienia jej. Po zapisie okno się zamyka, fokus wraca
  na „Zmień cenę” wiersza, toast „Cena zapisana: Hantle regulowane Lumora Para 10 / 10 kg”, a wiersz ma cenę z
  odpowiedzi API.
- **Okno „Historia ceny”** (`history-dialog`): kolumny Data zmiany, Brutto, Netto, VAT, Stawka, Klasa, Źródło,
  Pracownik; poniżej 1024 px szerokości ekranu zostają Data zmiany, Brutto i Źródło, a pozostałe są liniami komórki
  daty. „Klasa” to polska nazwa ze słownika klas podatkowych, który widok już wczytał (w karcie „Ceny
  i stany” słownik przekazany przez formularz produktu); bez słownika albo klasy w nim widać kod.
- **Stany** (`/inventory`, H1 „Stany magazynowe”): kolumny Wariant, Fizycznie, Zarezerwowane, Dostępne, Poziom (etykieta
  `Badge`: „Dostępny”, „Ostatnie sztuki”, „Niedostępny”; wariant bez rekordu stanu: „—” w liczbach i bez etykiety),
  Akcje: „Przyjęcie” i „Korekta” (`inventory.stock.change`), „Historia” (wszyscy). Poniżej 1024 px Zarezerwowane jako linia
  komórki Wariant.
- **Okna przyjęcia i korekty** (`receive-dialog`, `correct-dialog`): klucz idempotencji tworzony przy otwarciu okna
  przyjęcia, wersja wiersza w korekcie, powód korekty jako `Select` (Inwentaryzacja, Uszkodzenie, Zaginięcie, Inne),
  notatka wymagana przy powodzie „Inne”, etykiety „Przyjęta ilość (szt.)” i „Stan policzony (szt.)”, fokus w pierwszym
  polu. 422 trafia do pól, które API wskaże (`quantity`, `physical`, `reason`, `note`); reszta 422 oraz 403, 404 i inne
  błędy do komunikatu okna. 409 przyjęcia (użyty klucz) odświeża bieżącą stronę. 409 korekty panel rozróżnia po `type`:
  `correction-below-reserved` (korekta poniżej zarezerwowanych sztuk) pokazuje `detail` z API bez odświeżania, każdy
  inny 409 (`stock-modified`) odświeża bieżącą stronę i pokazuje „Stan został w międzyczasie zmieniony – odśwież”
  (`correct-conflict`), także gdy odświeżenie się nie udało. Po
  zapisie toast „Przyjęto 10 szt.: Namiot turystyczny Hallen Biwak 2 / zielony” albo „Stan skorygowany: Namiot
  turystyczny Hallen Biwak 2 / zielony” i fokus na wyzwalaczu.
- **Okno „Historia stanu”**: 11 kolumn w przewijanym regionie tabeli (`role="region"`, `tabindex="0"`);
  poniżej 1024 px szerokości ekranu zostają Data, Rodzaj, Zmiana fizycznego i Stan fizyczny po zmianie, a pozostałe są
  liniami komórki daty.

## Promocje i kody rabatowe

- **Listy** (`/promotions` H1 „Promocje”, `/discount-codes` H1 „Kody rabatowe”; okruszki „Pulpit › Marketing › …”):
  filtr statusu jako `Select` „Status” (promocje: Wszystkie, Zaplanowane, Aktywne, Zakończone; kody: Wszystkie,
  Zaplanowane, Aktywne, Wygasłe, Wyłączone), na kodach wyszukiwanie po początku kodu (od 1 do 32 znaków, dłuższa fraza
  nie idzie do API, a podpowiedź mówi „Kod ma najwyżej 32 znaki.”), rozmiar strony 10/25/50 (domyślnie 25, nie trafia
  do adresu), stan w adresie (`status` i `perPage`, na kodach także `q`; API promocji nie ma wyszukiwania), przycisk
  główny „Dodaj promocję” / „Dodaj kod” tylko z uprawnieniem zmiany (`marketing.promotions.manage` albo `marketing.discount_codes.manage`), także w pustym stanie
  bez filtrów. Kolumny (promocje: Nazwa, Obniżka, Początek, Koniec, Status, Warianty; kody: Kod, Rabat, Minimum,
  Okres, Użycia, Status; obie z kolumną Akcje), status jako `Badge`, nazwa albo kod jako link, akcja wiersza „Edytuj:
  <nazwa albo kod>” z uprawnieniem zmiany (`marketing.promotions.manage` albo `marketing.discount_codes.manage`). Puste stany: „Nie ma jeszcze promocji.”, „Nie ma jeszcze kodów
  rabatowych.”. Priorytety kolumn: poniżej 1024 px Początek i Koniec promocji oraz Minimum i Okres kodu jako linie
  komórki nazwy albo kodu.
- **Wyszukiwanie kodów** przycina z brzegów białe znaki, znaki kategorii Z i wszystkie znaki formatujące
  (`/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/gu`), czyli szerszy zbiór niż API (reguła tekstu, T2:
  `docs/features/api-input-contract/spec.md`), więc sam U+200B, U+00AD albo U+2060 to puste wyszukiwanie: pełna lista,
  bez żądania z `q` (#336).
- **Formularz promocji** (standard formularza; H1 „Nowa promocja” albo nazwa promocji, okruszki kończą się nazwą;
  „Nowa promocja” tylko na trasie tworzenia, a na trasie z identyfikatorem przed wczytaniem i przy błędzie „Promocja”;
  tak samo „Kod rabatowy” w formularzu kodu i „Produkt” w formularzu produktu):
  - kolumna główna: karta „Dane promocji” (nazwa, procent obniżki, początek z przełącznikiem „Od teraz”, koniec;
    `datetime-local` w `Europe/Warsaw`, blokada procentu, początku i wariantów trwającej promocji z notatką „Promocja
    trwa. Możesz zmienić jej nazwę i koniec; procent, początek i warianty są zablokowane.”) i karta „Warianty”
    (liczba wybranych, tabela wybranych w przewijanym regionie: Produkt, Wariant, Cena katalogowa, Cena promocyjna,
    Akcje (bez Akcji przy zablokowanych wariantach); znaczniki „Wariant usunięty” i „Koliduje z inną promocją”;
    przycisk „Dodaj warianty” otwierający wybór wariantów);
  - wybór wariantów: przyciski z nazwami z nazwą wariantu („Dodaj: Hantle regulowane Lumora Para 10 / 10 kg”, „Dodaj
    cały produkt: Hantle regulowane Lumora Para 10”, „Usuń: …”, #304 F5); wariant bez ceny nie jest oferowany (wyłączony
    „Dodaj”), a dodany ma przycisk „Dodano: …”; po dodaniu fokus wraca na pole wyszukiwania wyboru; po usunięciu
    wybranego wariantu fokus trafia na przycisk usuwania następnego wiersza listy wybranych, a bez następnego na pole
    wyszukiwania wyboru, gdy wybór jest otwarty, albo na przycisk otwierający wybór (#304 F4); region „Warianty do
    wyboru” ma wysokość najwyżej 60% okna (nie mniej niż 12 rem) i przewija się w sobie w pionie (`tabindex="0"`),
    a pole wyszukiwania i pager leżą poza nim, więc przy oknie od 720 px są widoczne naraz między górnym paskiem
    a paskiem zapisu;
  - kolumna boczna: karta „Status” (dla zapisanej promocji, także w trybie tylko do odczytu: etykieta statusu; „Zakończ
    teraz” dla aktywnej i „Usuń” dla zaplanowanej, gdy rola może zmieniać promocje; obie przez `ConfirmDialog`:
    „Zakończyć promocję <nazwa> teraz?” z przyciskiem „Zakończ promocję teraz” i „Usunąć promocję <nazwa>?” z „Usuń
    promocję”, czerwone, „Wróć” z domyślnym fokusem, `Escape` zamyka, #304 F6). Przy niezapisanych zmianach obie akcje
    są wyłączone z opisem „Najpierw zapisz zmiany.”. Po usunięciu przejście na listę i fokus na jej H1, toast
    „Promocja usunięta.”;
  - pasek zapisu, strażnik niezapisanych zmian, toast „Promocja zapisana.” i fokus po zapisie według standardu; po
    nieudanym zapisie fokus na pierwszym polu z błędem albo komunikacie formularza przewiniętym do widoku (#304 F3).
    Po utworzeniu przejście na `/promotions/:id` (`replace`);
  - tryb tylko do odczytu (rola bez prawa zmiany albo promocja zakończona): pola wyłączone, bez paska zapisu, bez
    przycisków zmiany wariantów i bez akcji karty „Status”; notatka trybu tylko do odczytu („Nie masz uprawnień do
    zmiany promocji. Widok jest tylko do odczytu.” albo „Zakończonej promocji nie można zmienić. Widok jest tylko do
    odczytu.”) jest w karcie „Status” pod etykietą;
  - 404: H1 „Nie udało się wczytać promocji”, komunikat „Ta promocja nie istnieje.” (`Alert`, #446) i link do listy.
- **„Zakończ teraz” i ponowny odczyt** (#304 F7): po potwierdzeniu w `ConfirmDialog` fokus trafia na nagłówek karty
  „Status” (karta zostaje przez cały przebieg). Odpowiedź `PUT` ze `status: ended` kończy przebieg od razu. Zwykle API
  ustawia koniec chwilę w przyszłości, więc odpowiedź `PUT` ma `status: active`. Widok czeka
  `max(endsAt − teraz, 0) + 1 s` i odczytuje promocję z API ponownie; gdy dalej jest `active` (zegar przeglądarki
  różni się od serwera), ponawia odczyt co 1 s najwyżej 5 razy, a potem pokazuje stan
  z ostatniej odpowiedzi z komunikatem „Koniec promocji ustawiony na 12.11.2026, 14:03:12.” (data i godzina końca
  z API w czasie polskim, `formatDateTime`). Do pierwszego z tych zdarzeń „Zapisz” i „Zakończ teraz” są wyłączone
  z widocznym opisem „Promocja kończy się”. Odczyt ze `status: ended` (albo taka odpowiedź `PUT`) pokazuje toast
  „Promocja zakończona.” i formularz w trybie tylko do odczytu (karta „Status” z etykietą „Zakończona” i notatką; fokus
  zostaje na jej nagłówku). Błąd odczytu kończy oczekiwanie komunikatem „Nie udało się odczytać promocji po zakończeniu.
  Odśwież, żeby zobaczyć jej stan.” z przyciskiem „Odśwież” (po nieudanym odświeżeniu fokus na H1). Opuszczenie
  ekranu przerywa oczekiwanie (bez żądań po odmontowaniu).
- **Zapis z „Od teraz”**: początek to następna pełna sekunda po zapisie, więc odpowiedź ma `status: planned`. Gdy zapis
  był wysłany z „Od teraz”, a odpowiedź jest `planned`, blokada formularza trwa dalej, region `role="status"` karty
  „Status” mówi „Promocja rozpoczyna się.”, a panel czyta promocję sekundę po `startsAt` według zegara przeglądarki,
  najpóźniej 3 s po odpowiedzi zapisu (status zawsze pochodzi z API). Odpowiedź inna niż `planned` pokazuje promocję
  i zdejmuje blokadę (dla `active` „Promocja jest aktywna.”); `planned` daje kolejny odczyt po sekundzie, najwyżej
  5 razy, a potem status „Zaplanowana” i „Promocja jeszcze się nie rozpoczęła. Początek: <data i godzina>.”. Nieudany
  odczyt i całkowity limit 10 s od odpowiedzi zapisu kończą oczekiwanie odblokowaniem i komunikatem „Nie udało się
  odczytać statusu promocji. Odśwież, żeby zobaczyć jej stan.” z „Odśwież”; spóźniona odpowiedź odczytu jest pomijana.
  Opuszczenie widoku albo przejście do innej promocji zatrzymuje oczekiwanie (przejście z `/promotions/new` na
  `/promotions/:id` po utworzeniu nie). Zapis bez „Od teraz” niczego nie czyta ponownie.
- **Formularz kodu** (standard formularza; H1 „Nowy kod rabatowy” albo kod): kolumna główna: karta „Kod i rabat”
  (kod, rodzaj rabatu jako `RadioGroup` Procent/Kwota, wartość, minimum zamówienia) i „Okres i limit” (początek,
  koniec, limit użyć z notatką blokady); boczna: karta „Status” (etykieta, przełącznik „Aktywny”, „Aktywne użycia”).
  Przełącznik „Aktywny” jest polem formularza: jego zmiana pokazuje pasek zapisu i trafia do API dopiero z „Zapisz”.
  Kod, który już obowiązuje (`termsLocked`), ma zablokowane rodzaj, wartość, minimum i początek (notatka „Kod już
  obowiązuje: …”), a limit użyć nie da się dodać, gdy go nie miał (`limitLocked`); kwoty są w złotych (API dostaje
  grosze). 422 trafia do pól, 409 `discount-code-taken` do pola kodu, inne 409, 403 i 404 do komunikatu formularza.
  Pasek zapisu, strażnik zmian, toast „Kod rabatowy zapisany.”, fokus po zapisie i po błędzie według standardu
  (wynik zapisu to toast, nie komunikat w treści). 404: H1 „Nie udało się wczytać kodu
  rabatowego”, „Ten kod rabatowy nie istnieje.” (#446) i link do listy.

## Zamówienia

- **Lista** (`/orders`, H1 „Zamówienia”; na `?refund=pending` H1 „Zwroty pieniędzy”; okruszki „Pulpit › Zamówienia”
  albo „Pulpit › Zamówienia › Zwroty pieniędzy”): wyszukiwanie numeru, e-maila albo fragmentu numeru, e-maila lub nazwiska po Enterze (3–254 znaki
  po przycięciu, z podpowiedzią; ponowny Enter z tą samą frazą odświeża listę), nad listą kafle kolejek (`OrderQueues`),
  zwarte filtry `Select` z ikoną: „Status”, „Płatność” (stany płatności poza stanem zwrotu do wykonania, „Zwroty do
  wykonania”, „Zwroty po terminie”), „Dostawa” (wyłączona z opisem w czasie wczytywania metod i po błędzie) i „Data” (okresy i „Własny zakres” z polami „Od” i „Do”), rozmiar strony 10/25/50 (domyślnie 25), stan
  w adresie (`q`, `status`, `payment`, `deliveryMethodId`, `refund`, `placedFrom`, `placedTo`, `perPage`; e-mail w `q`
  trafia do adresu, przyjęte w ADMIN-DESIGN). Kolumny: Numer (link, bez łamania, #261), Data (data i godzina), Klient
  (imię i nazwisko, pod spodem e-mail obcięty (`truncate`) z pełną wartością w podpowiedzi `title`), Pozycje
  (`itemCount`), Kwota (do prawej), Płatność (stan płatności), Status (`Badge`), Dostawa (metoda), Akcje („Zobacz”
  w `RowActions`); przy zwrotach dodatkowo Kwota zwrotu i Termin zwrotu (z etykietą „Po terminie”). Poniżej 1024 px Pozycje i Data jako linie komórki Numer;
  poniżej 640 px tabela zamienia się w listę kart (numer jako link, status, klient z e-mailem, kwota, liczba pozycji,
  data; w widoku „Zwroty pieniędzy” także kwota i termin zwrotu, jak kolumny tabeli), bez przewijania w poziomie.
  Widok renderuje dokładnie jeden układ według `useMediaQuery("(min-width: 640px)")` (`@vueuse/core`, jak `AppLayout`),
  więc `order-row` i jego identyfikatory (`number`, `status`, `total`, …) są na wierszu tabeli albo na karcie, nigdy w
  obu; karty to lista `<ul>` z nazwą „Zamówienia”. Puste stany: „Nie ma jeszcze zamówień.” i wspólne „Brak wyników dla
  wybranych filtrów.”; 403 „Nie masz dostępu do zamówień.” bez ponowienia, 400 „Nieprawidłowe parametry wyszukiwania
  (HTTP 400).”.
- **Szczegóły** (`/orders/:id`, H1 „Zamówienie R-100002”; okruszki „Pulpit › Zamówienia › R-100002” zamiast „Wróć do
  listy”), od 1024 px siatka czterech kolumn (główna na trzy, boczna na jedną), poniżej jedna (główna nad boczną):
  - kolumna główna: karta podsumowania (`order-summary`): nagłówek z datą i godziną złożenia (`placed-at`), stanem
    płatności (`payment-state`), statusem (`status`) i grupą przycisków „Akcje” (`actions`: przyciski
    z `allowedTransitions`, „Oznacz zwrot jako wykonany” przy `canCompleteRefund` i „Zmień numer przesyłki” („Dodaj
    numer przesyłki”, gdy numeru nie ma) przy `canChangeTrackingNumber`, czyli z `orders.fulfil` w zamówieniu
    `shipped` albo `delivered`; grupy nie ma bez żadnej akcji), a pod nim „Pozycje” (tabela z obramowaniem `line-row` w przewijanym regionie z kolumnami: Produkt (`line-name` z
    wariantem i opisem promocji `line-promotion`), Ilość (`line-quantity`), Cena brutto (jednostkowa), a przy `discount`
    dodatkowo Wartość przed rabatem (`line-gross-before-discount`) i Rabat (`line-discount`); na końcu „Wartość brutto”,
    a przy `discount` „Wartość po rabacie” (`line-gross`); stopka tabeli `totals` z wierszami z API: promocja koszykowa
    `cart-promotion-line`, kod rabatowy `discount-line`, dostawa `delivery-line` „Dostawa (<nazwa metody>)” z kosztem
    (także „0,00 zł” przy darmowej dostawie), darmowa dostawa `free-delivery-line`, Netto, VAT i „Razem brutto” albo
    „Razem brutto po rabacie” (`total-gross`); poniżej 640 px widoczne Produkt, Ilość i ostatnia Wartość, a
    pozostałe kolumny są liniami komórki produktu), karta „Historia” z osią czasu i karta „Zwrot pieniędzy” (gdy
    `refund`: kwota, termin z „Po terminie”, stan „Do wykonania” albo „Wykonany”, wykonanie: data, pracownik, notatka,
    płatność do zwrotu); sumy z API obejmują dostawę;
  - kolumna boczna: „Klient” (imię i nazwisko, e-mail jako `mailto:` z
    zawijaniem w karcie, telefon, link „Inne zamówienia klienta” → `/orders?q=<e-mail>`), „Adres dostawy”, „Przesyłka”
    (tylko z `shipment`: „Numer przesyłki” krojem o stałej szerokości i link „Śledź przesyłkę (otwiera się w nowej
    karcie)” z `target="_blank"` i `rel="noopener noreferrer"`, tylko przy `trackingUrl`), „Płatność”
    (data złożenia, termin płatności dla `new`, data opłacenia, daty wysłania, dostarczenia, anulowania z powodem i
    zwrócenia, identyfikator płatności `paymentId` krojem o stałej szerokości z przyciskiem „Kopiuj identyfikator
    płatności”).
  - **Kopiowanie**: przycisk kopiuje `paymentId` do schowka (`navigator.clipboard.writeText`) i ogłasza „Skopiowano”
    (`role="status"`); gdy schowek jest niedostępny albo odmówiono zgody, ogłasza „Nie udało się skopiować – zaznacz
    identyfikator ręcznie” i zaznacza tekst identyfikatora.
  - **Okno zmiany statusu** (okno z polami): tytuł ze skutkiem i numerem („Anulować zamówienie R-100002?”, „Oznaczyć
    zamówienie R-100002 jako wysłane?”, „Oznaczyć zamówienie R-100002 jako dostarczone?”, „Przyjąć zwrot zamówienia
    R-100002?”, „Oznaczyć zwrot pieniędzy za R-100002 jako wykonany?”), pole „Notatka” z fokusem po otwarciu (wymagane
    przy anulowaniu i przyjęciu zwrotu, 500 znaków), przy wysyłce także opcjonalne pole „Numer przesyłki (opcjonalnie)”
    z podpowiedzią „Litery, cyfry i myślniki, do 40 znaków” (puste pole to brak numeru; żądanie niesie `trackingNumber`
    tylko przy wysyłce, przy innych zmianach `null`; wysyłka niesie też plan z sekcji „Kompletacja”, `docs/features/warehouses/spec.md`, P5), lista „Skutki” z `transitionEffects` (zwrot pieniędzy z kwotą i terminem, e-mail do klienta, zwolnienie rezerwacji, faktura, korekta faktury przy zwrocie), przy anulowaniu zamówienia `new` ostrzeżenie „Klient mógł już zapłacić. Po anulowaniu wpłatę trzeba będzie zwrócić.”, gdy płatność jest w toku, opłacona albo nieznana, przycisk skutku (czerwony przy anulowaniu i zwrocie) i „Wróć”. 422
    przy polu notatki albo numeru przesyłki (z fokusem w polu i `aria-describedby`), 403 i inne błędy w komunikacie okna z fokusem na nim (#260 F8), 409 zamyka okno, pokazuje
    komunikat `conflict` (`tabindex="-1"`) z fokusem na nim i wczytuje zamówienie ponownie. Po udanej akcji toast
    „Status zamówienia zmieniony: Wysłane.” (polska etykieta pola `status` z odpowiedzi API na zmianę statusu, ta sama
    co w etykiecie statusu, `statusLabel`; nigdy pusta: nieznany status pokazuje wartość z API) albo „Zwrot oznaczony
    jako wykonany.”, a fokus trafia na H1 (zestaw przycisków w nagłówku karty podsumowania się zmienił albo zniknął).
  - **Okno numeru przesyłki** (akcja „Zmień numer przesyłki” albo „Dodaj numer przesyłki”, osobne małe okno): tytuł
    „Zmienić numer przesyłki zamówienia R-100002?” („Dodać …”), pole „Numer przesyłki” z fokusem po otwarciu i z obecnym
    numerem, podpowiedź „Litery, cyfry i myślniki, do 40 znaków. Puste pole usuwa numer.”, „Zapisz numer” i „Wróć”;
    Enter w polu zapisuje. Wysyła `PUT /api/v1/admin/orders/{id}/tracking-number` z `version` widoku; pusty tekst to
    `null` (usunięcie). Po zapisie toast „Numer przesyłki zapisany.” albo „Numer przesyłki usunięty.”, okno się zamyka
    i fokus wraca na akcję (a gdy jej nie ma, na H1). Odmowy zostają w oknie:
    422 przy polu numeru (z fokusem w polu), 409 (wersja albo status: zamówienie jest wczytywane ponownie, komunikat jak
    w oknie zmiany statusu), 403 i inne błędy w komunikacie okna (`role="alert"`, fokus na nim).
  - **Okna zamówienia w trakcie zapisu** (zmiana statusu, numer przesyłki): okno, z którego wyszło żądanie, zostaje
    otwarte (`Escape`, kliknięcie obok, „Wróć” i „Zamknij” nic nie robią), pola są tylko do odczytu, a przycisk skutku
    ma `aria-disabled="true"` zamiast `disabled` (zachowuje fokus; kolejna aktywacja i Enter w polu numeru nie wysyłają
    drugiego żądania). Po odpowiedzi blokada znika: sukces, 422, 409 i inne błędy jak wyżej, a po 422 i błędzie pola
    zachowują wartości. Okna nie mają limitu czasu zapisu: przejście do innego zamówienia albo Wstecz przeglądarki
    zamyka okno, a odpowiedź dla poprzedniego zamówienia jest pomijana (zapis na serwerze nie jest anulowany). Okno
    otwarte potem dla innego zamówienia zamyka się normalnie, a jego przycisk skutku jest nieaktywny do końca tamtego
    żądania.
  - 404: H1 „Nie znaleziono zamówienia” z linkiem do listy; błąd wczytania z „Spróbuj ponownie” (403 bez ponowienia).
  - Szczegóły działają przy 375 px bez przewijania strony w poziomie.
- **Oś czasu** (`OrderTimeline`): wpisy `timeline` w kolejności z API, od najstarszego: zmiany statusu
  (`type: status`, pola `BackofficeOrderStatusChange`: `from`, `to`, `occurredAt`, `actorType`, `staffUsername`, `note`)
  notatki wewnętrzne (`type: note`, `timeline-note`: czas, „Kto:” i tekst z zachowanymi końcami wierszy;
  `docs/features/admin-tools/spec.md`, N7) i przyjęcie zwrotu na stan (`type: restock`, `history-restock`: „Przyjęto na
  stan”, czas, „Kto:”, sztuki każdej linii z `lines` i notatka); złożenie to wpis z `from: null`. Każda zmiana statusu
  (`history-row`, element `<li>`): czas w `<time datetime>` (`history-at`, data i godzina polska), zmiana
  (`history-change`: status wyjściowy, strzałka i status docelowy jako `Badge`, tekst „Opłacone → Wysłane”; przy `from:
  null` sam status docelowy), aktor (`history-actor`: `staff` to `staffUsername`, a bez loginu „Pracownik” w
  `actorLabel`; `customer` „Klient”; `system` „System”, z etykietą „Kto:”) i notatka (`history-note`). Lista `<ol>`, bez
  sortowania i bez dokładania zdarzeń z innych pól; zwrot nie jest wpisem osi (karta „Zwrot pieniędzy”).

## Metody dostawy

Ekran metod dostawy (`/delivery`, `/delivery/new`, `/delivery/:id`; jedna ścieżka `delivery`, więc pozycja menu zostaje
aktywna na formularzu), lista z `system.delivery_methods.view`, formularze z `system.delivery_methods.manage`; opis metod, API i reguł: `docs/features/delivery/spec.md` (W1, W9, P7, P16).
Panel tylko pokazuje i wysyła to, co API przyjmuje: długości, znaki, zakresy kwot, kolejności i formę linku sprawdza API
(422 trafia do pola).

- **Dostęp**: pozycja menu „Metody dostawy” (System, po „Ustawieniach sklepu”) jest tylko z `system.delivery_methods.view` (listę widzi też Obsługa klienta i Magazyn; formularze tylko z `system.delivery_methods.manage`), a trasy
  mają strażnika jak „Stan systemu” i „Klienci”: pracownik bez uprawnienia na każdym z trzech adresów trafia na pulpit z komunikatem „Nie
  masz dostępu do tej strony.”. Gdy nie da się odczytać `/me`, trasa jest przepuszczana, a widok pokazuje 403 z API
  („Nie masz dostępu do metod dostawy.”, bez „Spróbuj ponownie”).
- **Lista** (H1 „Metody dostawy”, okruszki „Pulpit › System › Metody dostawy”; bez stronicowania, wyszukiwania i filtrów): tabela
  w kolejności API (aktywne po kolejności, pod nimi nieaktywne) z kolumnami Nazwa (link do formularza), Cena, Darmowa od
  („—” bez progu), Kolejność, Status i Akcje („Edytuj: <nazwa>”); status jako `Badge` „Aktywna” albo „Nieaktywna”,
  a wiersz nieaktywnej metody w wyciszonym tonie. Poniżej 1024 px Darmowa od i Kolejność są liniami komórki nazwy. Nad
  tabelą „Dodaj metodę” (bez licznika aktywnych: limit 20 sprawdza API, P16). Stany:
  ładowanie (szkielet), błąd z „Spróbuj ponownie” (`role="alert"`), pusta lista „Brak metod dostawy. Dodaj pierwszą, żeby
  sklep przyjmował zamówienia.” z przyciskiem „Dodaj metodę”.
- **Formularz** (standard formularza, jedna kolumna; H1 „Nowa metoda dostawy” albo nazwa metody; karty „Metoda
  dostawy”, „Cena”, „Dostępność”, „Śledzenie przesyłki”): „Nazwa”, „Opis (czas dostawy)”, „Cena brutto (zł)”, „Darmowa
  od (zł, opcjonalnie)”, przełącznik „Aktywna”, „Kolejność” i „Link śledzenia (opcjonalnie)” z podpowiedzią „Adres
  https:// z {numer} w miejscu numeru przesyłki”. Kwoty są w złotych z przecinkiem (`parseGross`; API dostaje grosze);
  puste „Darmowa od”, opis i link idą jako `null`; tekst, którego nie da się odczytać jako kwoty albo liczby, jest błędem
  pola bez żądania. Zapis niesie `version` odczytanej metody. Na czas żądania zapisu wszystkie pola są zablokowane
  (`<fieldset disabled>`, także przełącznik „Aktywna”): odpowiedź buduje formularz od nowa z odpowiedzi API, więc
  zmiana wpisana w tym czasie zostałaby nadpisana, a powrót na listę nie ostrzegłby o niej. Po błędzie (422, 409, brak
  połączenia) pola wracają do edycji, zanim fokus trafi w pierwsze pole z błędem albo w komunikat.
- **Błędy zapisu**: 422 trafia do pól z komunikatami API (pierwsze pole z błędem w kolejności dokumentu dostaje fokus);
  409 `delivery-method-name-taken` jest błędem pola „Nazwa” (`aria-invalid`, fokus na polu, jak zajęty kod rabatowy);
  `delivery-method-limit-reached` i `about:blank` przy innej wersji są komunikatem nad formularzem (`role="alert"`)
  z fokusem. Komunikaty nad formularzem mają szerokość kolumny kart. Nazwa zajęta i limit zostawiają wpisane wartości; inna wersja
  odczytuje metodę ponownie (formularz pokazuje jej aktualny stan, komunikat zostaje). 403, 404, 503 i brak połączenia
  to komunikaty nad formularzem.
- **Po zapisie** toast „Metoda dostawy zapisana.” i powrót na listę (fokus na H1 listy daje powłoka). Metoda, której nie
  da się wczytać, ma H1 „Nie udało się wczytać metody dostawy”, komunikat („Ta metoda dostawy nie istnieje.” przy 404)
  i link „Wróć do listy metod dostawy”.
- Testy: Vitest (`DeliveryMethodsView`, `DeliveryMethodFormView`, `routerDelivery`, `AppMenu`, `noStaffRole`) i API (`DeliveryMethodsEndpointTest`).

## Treści

Model, API i działanie sklepu: `docs/features/content/spec.md`.

- **Dostęp**: grupa menu „Treści” (Marketing, po „Kodach rabatowych”) z pozycjami „Banery”, „Sekcje strony głównej”
  i „Strony informacyjne” jest z `marketing.content.manage`; trasy `/content/…` pracownikowi bez niego
  dają przekierowanie na pulpit z komunikatem, a 403 API komunikat „Nie masz dostępu do treści sklepu.”.
- **Trasy**: `/content/banners`, `/new`, `/:id`; `/content/home-sections`, `/new`, `/:id`; `/content/pages`, `/:slug`
  (nowej strony informacyjnej nie ma: zestaw jest stały). Pozycja menu zostaje aktywna na formularzu swojej listy.
- **Listy** (bez stronicowania, w kolejności API): „Banery” (miniatura, tytuł, kolejność, okno wyświetlania w czasie
  polskim, stan; „Banery: N z 10”, przy limicie zamiast „Dodaj baner” informacja o limicie), „Sekcje strony głównej”
  (tytuł, rodzaj z nazwą kategorii, kolejność, stan; „Sekcje: N z 8”) i „Strony informacyjne” (tytuł, adres, liczba
  sekcji, czas zmiany). Stany loading, empty i error jak w pozostałych listach.
- **Formularze** na `ContentFormFrame` (standard formularza: `PageHeader`, `FormSafetyNotices`, pola w `fieldset`
  zablokowanym na czas żądania, `SaveBar`, `UnsavedChangesDialog`, toast po zapisie i powrót na listę). Wersja idzie z
  odczytu; 422 trafia do pola (`imageKey`, `sections[i].heading`), 409 starej wersji zostawia szkic i oferuje „Odrzuć moje
  zmiany i pokaż stan z serwera”, 409 limitu przy tworzeniu to komunikat z API.
  - Baner: zdjęcie (upload `POST /product-images` jak w produkcie, podgląd, `role="status"` z wynikiem wysyłki; zdjęcie
    jest wysyłane od razu, baner zapisuje „Zapisz”), opis zdjęcia (alt), etykieta, tytuł, tekst, adres w sklepie z
    etykietą przycisku, kolejność, „Aktywny”, „Widoczny od” i „Widoczny do” (`datetime-local`, czas `Europe/Warsaw`,
    nieistniejąca godzina to błąd pola). Brak zdjęcia blokuje zapis komunikatem przy polu.
  - Sekcja: rodzaj (nowości, promocje, kategoria), wybór kategorii tylko dla rodzaju „kategoria”, tytuł, kolejność,
    „Aktywna”.
  - Wyróżnione kategorie na ekranie sekcji: wybór kategorii (`CategoryCombobox`), lista w kolejności ze strzałkami i
    usuwaniem, „Zapisz wyróżnione kategorie” (cała lista z `version`, 0 przed pierwszym zapisem) i „Odrzuć zmiany”.
  - Strona informacyjna: tytuł, wstęp i dynamiczna lista sekcji (nagłówek, treść; dodaj, usuń, przesuń w górę i w dół;
    najwyżej 20) z podpowiedzią o formacie (czysty tekst, pusta linia to nowy akapit, adresy zamieniane w linki). Fokus po
    dodaniu trafia w nagłówek nowej sekcji, po usunięciu i przesunięciu na ten sam przycisk albo „Dodaj sekcję”.
- Testy: Vitest (`ContentBannerFormView`, `ContentSectionFormView`, `ContentPageFormView`, `ContentLists`, `AppMenu`).

## Toasty

Powłoka, dla całego panelu (formularz produktu, formularze promocji i kodu, okna list, szczegóły zamówienia):

- **Nazwa regionu** (#508): region toastów ma nazwę dostępną dokładnie „Powiadomienia”: `Toaster` (`Sonner.vue`)
  ustawia skrót klawiszowy `["Key"]`: `vue-sonner` nie dokleja jego etykiety do nazwy, a żadne zdarzenie klawiatury go
  nie wywoła (kod klawisza to `KeyT`, nie `Key`), więc skrót fokusu na toastach nie działa (nie jest opisany w panelu
  ani wymagany).
- **Położenie względem paska zapisu** (#507): toast nigdy nie zasłania paska zapisu ani żadnego jego przycisku.
  Toasty są w prawym górnym rogu obszaru treści, pod topbarem (`position: top-right` z odsunięciem o wysokość
  topbaru i 12 px, `AppLayout.vue`), więc nie nachodzą na przyklejony do dołu `SaveBar` przy żadnej szerokości. Przy
  szerokości poniżej 640 px toast zajmuje szerokość ekranu z marginesem 16 px i też jest u góry, pod topbarem. Toast
  nie zasłania też przycisku „Menu” ani konta w topbarze. Czas to 5 s, a pod kursorem toast się zatrzymuje.

## Testowe identyfikatory

Identyfikatory, które mają szczególne znaczenie na tych ekranach (pozostałe `data-testid` stoją na elementach, które
nazywają):

| Identyfikator | Znaczenie |
|---|---|
| `product-row` (Stany) | wiersz grupy produktu z `name`; `name` nie jest w `stock-row` |
| `order-row` (lista zamówień) | na wierszu tabeli albo na karcie, zależnie od układu (jeden w DOM) |
| `history-row` (szczegóły zamówienia) | wpis osi czasu (`<li>`), a w nim `history-change`, `history-at`, `history-actor`, `history-note` |
| `copy-payment-id`, `copy-status` (szczegóły zamówienia) | przycisk kopiowania i komunikat jego wyniku |
| `refund-pending` (lista zamówień) | `id` i `data-testid` przełącznika `Switch`, etykieta `label for="refund-pending"` |

Powrót do listy w formularzach i szczegółach zamówienia to okruszki, wynik zapisu formularzy promocji i kodu to toast,
a potwierdzenia w formularzu promocji to `ConfirmDialog` (rola `alertdialog` z nazwą z tytułu), więc nie ma
identyfikatorów `back`, `success-message`, `confirm-box`, `confirm-action` ani `cancel-confirm`.

## Usunięcie PrimeVue

- `primevue`, `@primeuix/themes` i `primeicons` nie ma w `apps/admin/package.json` ani `package-lock.json`;
  `src/main.ts` nie rejestruje PrimeVue ani `primeicons.css`; nie ma `src/primevue.ts`; testy jednostkowe nie montują
  PrimeVue (`primevue/config`).
- `eslint.config.js` nie ma listy `LEGACY_FILES` ani wyjątków z nią związanych: reguły koloru, `<style>` i nieznanych
  klas obejmują cały `src/`, a `no-restricted-imports` blokuje import `primevue`, `@primeuix/*` i `primeicons`. Test
  reguł (`tests/lint/color-rules.test.ts`) sprawdza próbę importu i że reguły stoją na każdym pliku `.ts` i `.vue` w
  `src/`; `eslint.config.d.ts` nie deklaruje `LEGACY_FILES`.
- Menu nie ma mostu „starych list”: `src/layout/AppMenuItem.vue` nie ma gałęzi `force`. Lista na `useListUrlState` ma
  filtry i rozmiar strony w adresie (pozycji w stronicowaniu adres nie ma), a `useListUrlState` obserwuje
  `route.query`, więc wybór w menu „Zwroty pieniędzy” na otwartej liście zamówień przełącza ją; klik z Ctrl, Cmd,
  Shift, Alt albo środkowym przyciskiem zostaje przeglądarce, a klik w pozycję menu z adresem, na którym lista już
  jest, nie wraca na pierwszą stronę. Composables zamówień, promocji i kodów nie mają obserwatorów `route.query` ani
  `filtersOf` / `statusOf`.
- `useCategoryTree` zwraca drzewo w własnym typie `CategoryTreeNode` (`key`, `label`, `children`), który czytają
  `CategoryCombobox` i filtry list; nie ma typu w kształcie PrimeVue `TreeNode`.
- Komentarz `style-src` w `apps/admin/docker/security-headers.conf` wymienia tylko Reka UI (inline style przy
  pozycjonowaniu okien i list), więc `style-src` nie jest ograniczony.

## Responsywność i dostępność

Reguły ADMIN-DESIGN („Responsywność”, „Dostępność”) na tych ekranach: przy 768 px lista pokazuje nazwę, status
i akcje bez przewijania w poziomie; przy 375 px każde okno mieści się w ekranie, a lista i szczegóły zamówienia są
zaprojektowane pod telefon; przy 320 × 640 px (WCAG 1.4.10) strona nie przewija się w poziomie, a każda informacja
i funkcja ekranu i jego okien jest dostępna. Fokus nigdy nie spada na `body` po akcji, zmianie strony, błędzie ani
zamknięciu okna.

## Zachowane funkcje

Każda funkcja i informacja ze spisu „Ceny”, „Stany”, „Promocje”, „Kody rabatowe” i „Zamówienia” z sekcji „Zachowane
funkcje” `docs/features/admin-design/spec.md` jest w panelu. Funkcje, które mają w nim inny sposób wykonania:

| Funkcja | Sposób wykonania |
|---|---|
| powrót do listy (formularze, szczegóły zamówienia) | okruszki z linkiem do listy |
| filtry statusu promocji i kodów | `Select` „Status” |
| wynik zapisu promocji i kodu | toast i fokus według „Standardu formularza” |
| potwierdzenie „Zakończ teraz” i „Usuń” | `ConfirmDialog` (okno potwierdzenia) |
| e-mail na liście zamówień | druga linia kolumny Klient |
| klasa podatkowa przy cenie | polska nazwa w kolumnie „Klasa” okna historii ceny |
| lista cen (dawna `/prices`) | zmiana ceny i historia w karcie „Ceny i stany” formularza produktu; eksport CSV cen: przycisk „Eksportuj ceny” na liście produktów |
| opuszczenie formularza promocji i kodu z niezapisanymi zmianami | okno strażnika zmian |
| teksty pustych list | teksty ze „Standardu listy” |
| kolumny tabel przy każdej szerokości | kolumny niższego priorytetu jako linie komórki głównej, listy zamówień, produktów i stanów jako karty poniżej 640 px |

Logika ekranów jest w composables (`usePriceHistory`, `useStockList`, `useStockHistory`,
`usePromotionList`, `usePromotionForm`, `useDiscountCodeList`, `useDiscountCodeForm`, `useOrderList`,
`useOrderDetail`) z ich testami w `apps/admin/tests`: stronicowanie idzie przez `useCursorPager`, a stan listy
w adresie przez `useListUrlState`.

## Zgłoszenia zamykane przez epik

Zgłoszenie trafia do `Closes` końcowego PR tylko wtedy, gdy jego weryfikacja przechodzi na HEAD gałęzi epiku (raport
weryfikacji: tabela zgłoszenie, test, wynik). Zgłoszenie bez pozytywnego wyniku jest usuwane z `Closes` i zostaje
otwarte z komentarzem, czego brakuje. Test weryfikacji ma numer zgłoszenia w nazwie.

| Issue | Co zamyka | Gdzie | Weryfikacja |
|---|---|---|---|
| #135 | przycisk „Zapisz cenę” w oknie ceny i numer strony (kontrast poza kryteriami panelu) | Okno ceny, pager | E2E: axe w otwartym oknie „Zmień cenę” bez naruszeń |
| #260 | F7 fokus po zmianie strony listy zamówień, F8 fokus po 403 w oknie, F9 kontrasty (poza kryteriami panelu) | Zamówienia | test komponentu F7 i F8; E2E: axe na liście i szczegółach (z otwartym oknem) |
| #261 | numer zamówienia w jednej linii | Zamówienia | E2E: wysokość elementu `number` nie większa niż 1,5 × jego `line-height` przy 1280 px na `/orders` i `/orders?refund=pending` |
| #273 | fokus w polu ceny po otwarciu okna klawiaturą | Okno ceny | E2E z kryterium zgłoszenia |
| #304 | F3 komunikat zapisu w widoku z fokusem, F4 fokus w wyborze wariantów, F5 nazwy przycisków, F6 okno potwierdzenia, F7 ponowny odczyt po „Zakończ teraz” | Promocje | testy komponentu F3, F4, F6, F7 (z fałszywym zegarem); E2E: F4, F5 (nazwy z nazwą wariantu), F6 (`Escape` zamyka, fokus na „Wróć”) i F7 |
| #336 | wyszukiwanie samym znakiem niewidocznym | Kody | Vitest dla U+200B, U+00AD, U+2060 i „spacja U+200B spacja”: bez żądania z `q` |
| #337 | fokus po ponowieniu listy kodów zakończonym 403 | Kody | test `DiscountCodesView` (`attachTo: document.body`): 500, ponowienie z 403, fokus nie na `body` |
| #343 | nazwa przycisku rozwijania filtra kategorii | Produkty, Stany | E2E: axe na `/products` i `/inventory` bez `aria-command-name` i bez nienazwanych przycisków |
| #393 | okno „Zmień cenę” mieści się przy 375 px | Okno ceny | E2E z kryterium zgłoszenia (`x ≥ 0`, `x + width ≤ 375`) |
| #446 | komunikat 404 formularza (kontrast poza kryteriami panelu) | Kody, Promocje | E2E: axe na `/discount-codes/<nieistniejący>` i `/promotions/<nieistniejący>` bez naruszeń |
| #507 | toast nie zasłania paska zapisu | Powłoka, wszystkie formularze | E2E z kryterium zgłoszenia (pole przecięcia prostokątów toastu i każdego przycisku paska równe 0, potem klik „Zapisz” w 3 s) na formularzu produktu i kodu przy 1280 × 720, 375 × 812 i 320 × 640 px |
| #508 | nazwa regionu toastów | Powłoka | E2E: `getByRole("region", { name: "Powiadomienia", exact: true })` ma 1 element |

## Weryfikacja UX i odbiór

- **Testy automatyczne** (CI): kryteria akceptacji niżej.
- **Weryfikacja interfejsu** (skill `qa`, agent `verifier`) ocenia każdy ekran i okno tej funkcji przy 1280, 768 i 375 px według sekcji
  „Weryfikacja UX i odbiór” ADMIN-DESIGN (użyteczność, dostępność, wygląd na zrzutach, przejście samą klawiaturą,
  reflow przy 320 px), a ekrany ADMIN-DESIGN pod kątem regresji po usunięciu PrimeVue.
- **Odbiór przez właściciela** przed merge'em końcowego PR, na stosie z gałęzi epiku: przegląd zrzutów
  z weryfikacji; ręczne przejście klawiaturą: zmiana ceny, przyjęcie i korekta stanu z historią, utworzenie
  promocji z wyborem wariantów i „Zakończ teraz”, utworzenie kodu, lista zamówień z filtrami, szczegóły z akcją
  i kopiowaniem, lista zamówień i szczegóły przy 375 px; tabela weryfikacji zgłoszeń.

## Kryteria akceptacji

1. Test E2E przy 1280 i 768 px (axe z `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`, `wcag22aa` bez reguły `color-contrast`) nie dostaje żadnego
   naruszenia na: `/products/<id>` z otwartym oknem „Zmień cenę” i oknem historii ceny, `/inventory` z oknami przyjęcia, korekty
   i historii, `/promotions`, `/promotions/new` z otwartym wyborem wariantów, `/promotions/<aktywna>` z oknem „Zakończ
   teraz”, `/promotions/<nieistniejąca>`, `/discount-codes`, `/discount-codes/new`, `/discount-codes/<nieistniejący>`,
   `/orders`, `/orders?refund=pending`, `/orders/<id>` z otwartym oknem zmiany statusu, oraz na oknie niezapisanych
   zmian formularza promocji.
2. Reflow przy 320 × 640 px na każdym ekranie i oknie z kryterium 1: `scrollWidth` dokumentu równa się `clientWidth`,
   każdy przycisk, link i pole (także akcje wierszy, pasek zapisu, wybór wariantów) da się osiągnąć Tabem i jest
   w całości widoczny po przewinięciu do niego.
3. Przy 375 px każde okno z kryterium 1 mieści się w szerokości ekranu (`x ≥ 0`, `x + width ≤ 375`); lista zamówień
   ma karty z numerem, statusem i kwotą widocznymi bez przewijania w poziomie; szczegóły zamówienia nie przewijają
   strony w poziomie, a tabela pozycji pokazuje produkt, ilość i wartość.
4. Przy 768 px akcje pierwszego wiersza wariantu na Stanach (i poziom), akcja i status pierwszego
   wiersza na Promocjach i Kodach oraz numer, status i kwota pierwszego wiersza na Zamówieniach są w całości widoczne
   bez przewijania w poziomie; ukryte kolumny są liniami komórki głównej (E2E przy 768 i 320 px: Zarezerwowane
   stanu; data zamówienia przy 768 px jako linia komórki Numer, a przy 320 px jako data na karcie
   zamówienia).
5. Lista z adresu: `/products?q=hantle` i `/inventory?category=<id>` pokazują wypełnione filtry i wyniki;
   `/promotions?status=active`, `/discount-codes?status=active&q=LATO` (na danych `make seed` bez wyników: stan pusty z
   „Wyczyść filtry”), `/orders?status=paid&perPage=10` i `/orders?refund=pending` pokazują przefiltrowane listy; zmiana
   filtra zmienia adres bez nowego wpisu historii; „Wyczyść filtry” wraca do adresu bez parametrów; wybór „Zwroty do
   wykonania” w menu na otwartej liście zamówień przełącza ją bez przeładowania (`useListUrlState.test.ts`, `OrdersViewSearch.test.ts`).
6. Stany: druga strona przy 10 produktach na stronę mówi „Pokazano produkty 11–20” niezależnie od liczby
   wariantów; zmiana rozmiaru strony wraca na pierwszą stronę (test composable).
7. Zmiana ceny, przyjęcie i korekta: toast z nazwą produktu i wariantu, fokus po zapisie na wyzwalaczu, po błędzie
   na komunikacie albo polu z błędem; 409 korekty odświeża bieżącą stronę i pokazuje polski komunikat, także gdy
   odświeżenie się nie powiodło (`InventoryChange.test.ts` i `useStockList.test.ts`);
   istniejące `price-change.spec.ts` i `stock-receipt.spec.ts` przechodzą (przycisk „Zapisz cenę”).
8. Formularz promocji i kodu: pasek zapisu, strażnik niezapisanych zmian („Zostań” zostawia formularz), toast i fokus
   na H1 po zapisie, fokus na pierwszym polu z błędem po nieudanym zapisie, tryb tylko do odczytu bez paska (testy
   komponentów); `promotions.spec.ts` tworzy promocję przez formularz i widzi toast w regionie `aria-live`.
9. Promocja: „Zakończ teraz” i „Usuń” przez `ConfirmDialog` (`Escape` i „Wróć” zamykają, fokus wraca na wyzwalacz;
   po potwierdzeniu „Zakończ teraz” fokus na nagłówku „Status”, po usunięciu na H1 listy); ponowny odczyt po „Zakończ
   teraz” z wyłączonymi „Zapisz” i „Zakończ teraz” i opisem „Promocja kończy się”; `ended` w odpowiedzi `PUT` albo
   odczytu: toast „Promocja zakończona.” i tryb tylko do odczytu z kartą „Status”; ponowienia co 1 s najwyżej 5 razy,
   potem komunikat z godziną końca i stan z ostatniej odpowiedzi; błąd z „Odśwież”, a gdy
   odświeżenie też zawiedzie, fokus na H1; brak żądań po odmontowaniu (testy komponentu z fałszywym
   zegarem).
10. Szczegóły zamówienia: oś czasu pokazuje wpisy `history` w kolejności z API z czasem w `<time>`, zmianą („Opłacone →
    Wysłane”), aktorem („Klient”, „System”, login pracownika, „Pracownik” bez loginu) i notatką; „Inne zamówienia
    klienta” prowadzi do `/orders?q=<e-mail>`; „Kopiuj identyfikator płatności” ogłasza „Skopiowano”, a przy odmowie
    schowka komunikat i zaznaczenie tekstu; po akcji fokus na nagłówku „Akcje”, a gdy karta zniknęła, na nagłówku
    „Historia”; 409 zamyka okno, pokazuje `conflict` z fokusem na nim i wczytuje zamówienie (testy komponentów);
    tabela pozycji ma kolumny z sekcji „Szczegóły” z kodem i bez kodu; `order-management.spec.ts` przechodzi przez
    okruszki zamiast `back`.
11. `apps/admin/package.json` nie ma `primevue`, `@primeuix/themes` ani `primeicons`; żaden plik `apps/admin/src`
    i `apps/admin/tests` poza `tests/lint/` nie zawiera `primevue` ani `primeicons` (`grep`); `eslint.config.js`
    i `eslint.config.d.ts` nie mają `LEGACY_FILES`; ESLint zgłasza błąd dla importu `primevue/button`,
    `@primeuix/themes/aura` i `primeicons/primeicons.css` i dla `bg-[#fff]` w każdym pliku `src/` (test reguł
    w `tests/lint/`); `AppMenuItem` nie ma gałęzi `force`.
12. Każde zgłoszenie z linii `Issues` (poza #462) ma test z kolumny „Weryfikacja”, nazwany jego numerem.
13. Toasty: region ma nazwę dokładnie „Powiadomienia” (#508); przy 1280 × 720, 375 × 812 i 320 × 640 px toast po
    zapisie formularza produktu i kodu nie przecina prostokąta żadnego przycisku paska zapisu ani topbaru, a „Zapisz”
    da się kliknąć, gdy toast jest widoczny (#507, E2E).
14. Wspólne wyszukiwanie: `tests/useNameSearch.test.ts` sprawdza 1 znak, 2 znaki, 100 i 101 znaków (punkty kodowe),
    same spacje, opóźnienie 300 ms, `reset` i odmontowanie przed upływem opóźnienia; lista produktów, Stany
    i wybór wariantów używają `useNameSearch`, a testy wyszukiwania listy produktów (`useProductList`, `ProductsView`,
    `catalog-admin.spec.ts`) przechodzą.
15. Toast po zmianie statusu zamówienia zawiera polską etykietę statusu z odpowiedzi API („Status zamówienia
    zmieniony: Wysłane.”), nigdy pustą (test komponentu).
16. Zachowane funkcje: każda pozycja spisu „Ceny”, „Stany”, „Promocje”, „Kody rabatowe” i „Zamówienia” (ADMIN-DESIGN,
    „Zachowane funkcje”) ma test komponentu, composable albo E2E, który ją wykonuje.
17. Przechodzą `make check`, `make -C apps/admin test` i `make e2e`.

## Dokumenty opisujące funkcję

- `apps/admin/CLAUDE.md`: stos bez PrimeVue, komentarz `style-src`.
- `CLAUDE.md` (linia `apps/admin` w „Struktura”), `README.md` (tabela stosu), `docs/vision.md` (tabela „Aplikacje”),
  `docs/adr/admin-ui-library.md` (wybór biblioteki komponentów).
- `docs/features/admin-design/spec.md`: standardy, powłoka (położenie i nazwa regionu toastów, sekcja „Toasty”),
  wyjątek kolejności fokusu w „Dostępności” (A4), wyszukiwanie po nazwie w `useNameSearch` w „Standardzie listy” (D16);
  dla ekranów części 2 odsyła do tej specyfikacji.
- `docs/features/walking-skeleton/spec.md` (tabela zależności panelu), `docs/features/order-management/spec.md`,
  `docs/features/promotions/spec.md`, `docs/features/discount-codes/spec.md`, `docs/features/inventory/spec.md`,
  `docs/features/pricing/spec.md`, `docs/features/catalog-admin/spec.md`: zdania o wyglądzie i zachowaniu ekranów
  panelu (filtry jako `Select`, okna potwierdzenia, oś czasu, toasty), tylko tam, gdzie te dokumenty opisują panel.

## Decyzje

Obowiązują decyzje D1–D14 ADMIN-DESIGN (`docs/features/admin-design/spec.md`, „Decyzje”) i opis ekranów ze zgłoszenia
#462. Decyzje właściciela (2026-11-14):

- D15. #507 i #508 są w zakresie tej funkcji i działają w całym panelu; #509 (pulpit) jest poza zakresem.
- D16. Wspólne wyszukiwanie po nazwie (`useNameSearch`) dla listy produktów, Stanów i wyboru wariantów (2–100
  znaków, 300 ms).
- D17. Po usunięciu wybranego wariantu bez następnego wiersza fokus trafia na pole wyszukiwania otwartego wyboru, a przy
  zamkniętym na przycisk otwierający wybór.
- D18. Toast po zmianie statusu zamówienia podaje nazwę nowego statusu z odpowiedzi API.

Decyzje techniczne:

- A1. Stany stronicują produkty przez `useCursorPager` i rozbijają je na wiersze wariantów w composable; wybór
  wariantów promocji składa własną listę z czystych funkcji `fetchPricePage` i `priceRows`.
- A2. Rodzaj rabatu kodu jako `RadioGroup` shadcn-vue (kod w repo, prymityw Reka UI już w zależnościach).
- A3. Listy zamówień, produktów (nazwa, status, dostępność, cena, kod, akcje) i stanów (produkt, wariant, SKU, stany, poziom, akcje) poniżej 640 px jako karty z tych samych danych co tabela; widok renderuje jeden układ według
  `useMediaQuery`, nie oba ukrywane CSS-em.
- A4. Wyjątek kolejności fokusu (kolumna boczna przed główną) obejmuje formularze promocji i kodu oraz szczegóły
  zamówienia, jak formularz produktu.

## Poza zakresem

Każda zmiana API i klienta TS oraz funkcje ADMIN-FEATURES (#461): sortowanie, liczniki wyników, filtr poziomu stanu,
wyszukiwanie częściowe zamówień, notatki wewnętrzne, cena i stan w formularzu produktu, akcje masowe, eksport. Tryb
ciemny. Zmiany powłoki, pulpitu, „Stanu systemu”, listy i formularza produktu poza tymi, których wymaga panel bez
PrimeVue i bez mostu „starych list”, toasty (#507, #508) i wspólne wyszukiwanie po nazwie (D16). #509 (tabela „Ostatnie
zamówienia” na pulpicie). Pełna wersja na telefon ekranów innych niż lista i szczegóły zamówienia (spełniają reflow przy
320 px).

## Ryzyka

- **Regresje zachowania.** Ekrany mają dużo dopracowanej logiki (wersje, idempotencja, 409, blokada promocją, reguły
  edycji promocji i kodów, przejścia zamówień). Logika jest w composables z testami, a testy widoków używają ról,
  etykiet i `data-testid`.
- **Wspólne stronicowanie Stanów i wyboru wariantów.** `useCursorPager` i `perPage` w żądaniu stronicują Stany
  i (przez `fetchPricePage`) wybór wariantów promocji; testy ekranu i wyboru wariantów to sprawdzają.
- **Zegar przy „Zakończ teraz”.** Oczekiwanie zależy od różnicy zegarów przeglądarki i serwera; ponowienia mają górną
  granicę, a stan po niej jest jawnie opisany.
- **Reka UI w jsdom.** Okna, `Select`, `RadioGroup` i `Switch` wymagają atrap z `tests/setup/jsdom-mocks.ts`.
