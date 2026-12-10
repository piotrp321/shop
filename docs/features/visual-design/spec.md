# VISUAL-DESIGN: projekt wizualny sklepu

Punkt 3 „Zakresu MVP” z `docs/vision.md`: makiety strony głównej, listingu i karty produktu ze zdjęciami, potem
docelowe tokeny i komponenty sklepu według sekcji „Wygląd sklepu” w `docs/vision.md`. Epik zmienia wygląd
`apps/store`, dodaje treść strony głównej, stopkę, galerię zdjęć z powiększeniem (nowy rozmiar zdjęć `zoom` w API)
i polską stronę 404, zmienia nazwę sklepu na „Worf” (domena worf.pl) i dodaje do danych demo własne zdjęcia
kajaków z kategorii „Kajaki” i nart Stavro Grań 95. Adresy, odczyty danych i logika sklepu (koszyk, kasa, filtry,
wybór wariantu) zostają bez zmian; zmienia się tylko sposób wyboru wariantu na kafelku (jedna akcja „Wybierz wariant”,
bez zmiany API), a metadane zmieniają tylko nazwę sklepu.

Issues: #97
Zakres: `apps/store/src/styles`, `apps/store/src/components`, `apps/store/src/catalog`, `apps/store/src/cart`, `apps/store/src/checkout`, `apps/store/src/account`, `apps/store/src/home`, `apps/store/src/api/schema.d.ts`, `apps/store/app`, `apps/store/scripts`, `apps/store/tests`, `apps/store/CLAUDE.md`, `apps/api/src/Catalog`, `apps/api/config/packages/nelmio_api_doc.yaml`, `apps/api/tests/Unit/Catalog`, `apps/api/tests/Functional/Catalog`, `apps/api/tests/Integration/Catalog`, `apps/api/tests/Integration/Ordering`, `apps/api/openapi.json`, `apps/api/fixtures`, `apps/api/phpunit.dist.xml`, `apps/api/CLAUDE.md`, `infra/docker-compose.yml`, `CLAUDE.md`, `README.md`, `docs/vision.md`, `.claude/skills/ui/SKILL.md`, `docs/features/product-page/spec.md`, `docs/features/search/spec.md`, `docs/features/walking-skeleton/spec.md`, `docs/features/catalog-page-metadata/spec.md`, `docs/features/checkout/spec.md`, `e2e/tests`, `e2e/support`

**Zależności.** PRODUCT-PAGE (#93), SEARCH (#94), ORDER-MANAGEMENT (#92: `/konto/zamowienia`), PROMOTIONS (#96:
oznaczenie „Promocja” i linia Omnibus) i CATALOG-ADMIN (#95, `apps/api/src/Catalog`) są na `main`; wygląd obejmuje
wszystkie ich ekrany sklepu (D9).

## Cel i zakres

- **Nazwa sklepu** „Worf” zamiast dotychczasowej w całym repo (VISUAL-DESIGN-2).
- **Rozmiar zdjęć `zoom`** w API: całe zdjęcie bez przycinania, do powiększenia na karcie produktu (VISUAL-DESIGN-3).
- **Makieta wybranego kierunku** (VISUAL-DESIGN-1 i VISUAL-DESIGN-4): właściciel wybrał kierunek A „Granit” z czterema
  poprawkami i potwierdził go. W repo jest `kierunek.html` ze sześcioma zrzutami (strona główna, listing i karta
  produktu na desktopie 1440 px i telefonie 375 px) i `README.md`; sekcje „Wybrany kierunek” i „Makieta” opisują
  wynik.
- **Tokeny i fundament** (VISUAL-DESIGN-5): paleta i warstwa semantyczna wybranego kierunku w `src/styles/tokens.css`,
  fonty, promienie, cienie, komponenty shadcn/ui, nagłówek z mega menu, stopka, polska strona 404.
- **Strona główna** (VISUAL-DESIGN-6): hero i kafelki działów nad listingiem wszystkich produktów, responsywne zdjęcia.
- **Listing** (VISUAL-DESIGN-7) i **karta produktu z galerią** (VISUAL-DESIGN-8) według makiety.
- **Zdjęcia produktów w danych demo** (VISUAL-DESIGN-11): własne zdjęcia czterech kajaków z kategorii „Kajaki”
  i trzy zdjęcia nart Stavro Grań 95 w `apps/api/fixtures`, razem z obsługą w ładowaniu danych demo.
- **Pozostałe ekrany** (VISUAL-DESIGN-9: koszyk, kasa, potwierdzenie, konto, błąd): tokeny i wspólne komponenty, bez
  nowych układów.
- **Agent UX** (VISUAL-DESIGN-10): ocenia też responsywność, spójność komponentów i jakość wizualną.

Poza zakresem:
- kopiowanie identyfikacji Arc'teryx i Decathlona (logotypy, nazwy, charakterystyczne elementy), szablony komercyjne;
- sprawdzenie nazwy „Worf” w bazach znaków towarowych (UPRP, EUIPO) przed publicznym demo, jak w `docs/vision.md`;
- adres worf.pl w środowisku demo (DEPLOY #175); lokalnie adresy zostają `*.localhost`;
- tryb ciemny; panel administracyjny (`apps/admin`; zmienia się tylko wygenerowany klient, jeśli zmieni się schemat);
- rozmiar miniatury (`thumbnail`) w API: miniatury galerii używają najmniejszej szerokości rozmiaru `product`;
- treści i strony, których nie ma (regulamin, kontakt, blog), CMS i edycja treści strony głównej w panelu;
- testy regresji wizualnej w CI i pomiar Lighthouse w CI;
- zdjęcia zależne od wybranego wariantu (kolor na kafelku i na karcie): wymagałyby zmiany modelu Catalog i API;
  zdjęcia kajaków i nart są zdjęciami produktu, a zdjęcia pozostałych produktów demo zostają bez zmian;
- lupa (powiększanie fragmentu pod kursorem) i gest szczypania w powiększeniu;
- biblioteka karuzeli (shadcn `carousel` dociąga `embla-carousel-react`, nową zależność).

## Nazwa sklepu (VISUAL-DESIGN-2)

- Wszystkie wystąpienia dotychczasowej nazwy sklepu stają się „Worf”: tytuły i metadane sklepu (`<nazwa> | Worf`,
  `title` i `description` layoutu, Open Graph), znak słowny w nagłówku, nadawca e-maili `MAILER_FROM`
  (`Worf <zamowienia@worf.localhost>` w `infra/docker-compose.yml` i `apps/api/phpunit.dist.xml`), testy, które je
  sprawdzają, `README.md`, `docs/vision.md` („Nazwa sklepu: „Worf” (domena worf.pl)”), `CLAUDE.md` aplikacji
  i specyfikacje funkcji.
- Sprawdzenie: `git grep -n -w -i rytm -- ':!docs/features/visual-design'` nie zwraca wyników (całe słowo, więc
  „algorytm” się nie liczy; ta specyfikacja wymienia starą nazwę tylko w tej komendzie).

## Rozmiar zdjęć `zoom` (VISUAL-DESIGN-3)

- `ImageSize` (Catalog, jedyne miejsce rozmiarów) dostaje `zoom`: `resize` `fit` (całe zdjęcie, bez przycinania),
  bez stałych proporcji (wysokość proporcjonalna, w adresie imgproxy wysokość 0), bez powiększania ponad oryginał
  (imgproxy nie powiększa: dla mniejszego oryginału wszystkie szerokości dają plik w rozmiarze oryginału), szerokości
  1280, 1920, 2560, format WebP. Adresy podpisuje istniejący serwis, jak dla pozostałych rozmiarów.
- Wspólny widok obrazu (`ImageView`, schemat `ProductImage` w `nelmio_api_doc.yaml`, używany przez listę, szczegóły
  i koszyk) zostaje bez zmian, z wymaganym `aspectRatio`. Zdjęcie `zoom` ma osobny widok w Catalog (`ZoomImageView`:
  `alt`, `size`, `variants`, bez `aspectRatio`) i osobny schemat OpenAPI `ZoomImage`; proporcje rozmiaru są potrzebne
  tylko generatorowi adresów (`rs:fit:<szerokość>:0`). Cart i jego port obrazów się nie zmieniają.
- `GET /api/v1/products/{publicId}` (`ProductDetails`) dostaje pole `zoomImages` (lista `ZoomImage`): te same zdjęcia co
  `images`, w tej samej kolejności i liczbie, w rozmiarze `zoom` (zbudowane z tych samych kluczy i opisów, bez dodatkowego odczytu bazy).
  Nagłówki odpowiedzi (`Cache-Control`, `xkey`) bez zmian.
- `openapi.json` i klient TS sklepu są wyeksportowane i wygenerowane z tego schematu (`make -C apps/api openapi`,
  `make api-client`); testy jednostkowe adresów `zoom` (ścieżka imgproxy `rs:fit:<szerokość>:0`) i testy funkcjonalne
  szczegółów produktu (`zoomImages` w kolejności `images`, produkt bez zdjęć: pusta lista). Powiększenie na karcie
  produktu używa `zoomImages` (patrz „Karta produktu”). Schemat panelu (`openapi-admin.json`) się nie zmienia.

## Kierunek

Z `docs/vision.md`: outdoor premium (zdjęcia w terenie na całą szerokość, stonowana paleta: czerń, grafit, złamana
biel i jeden akcent, prosta i pewna typografia, dużo przestrzeni), struktura dużego katalogu (mega menu, filtry,
breadcrumby), własna marka „Worf”, baza układów z github.com/vercel/shop (MIT) z zasadami przenoszenia
z `apps/store/CLAUDE.md`.

Wymagania wybranego kierunku:
- kontrast WCAG 2.2 AA: tekst 4,5:1, duży tekst i elementy interfejsu (obramowania pól, fokus) 3:1, także tekst na
  zdjęciu hero (nakładka pod tekstem);
- widoczny fokus na każdym elemencie interaktywnym; cele dotyku na telefonie co najmniej 24×24 px (WCAG 2.5.8),
  przyciski główne i elementy galerii 44 px;
- font na licencji SIL OFL (D4), jedna rodzina (Outfit), z polskimi znakami (zakres `latin-ext`);
- brak poziomego przewijania przy 375 px;
- zdjęcia produktów w kafelku i na karcie produktu mają proporcje 1:1 (rozmiary `listing` i `product` z API), bez
  przycinania w CSS.

## Wybrany kierunek

Właściciel wybrał kierunek A „Granit” z czterema poprawkami i potwierdził drugą iterację makiety
(`mockups/kierunek.html`): etap iteracji wizualnych jest zamknięty. Sklep wdraża ten wybór; makieta i teksty
`mockups/README.md` ilustrują go. Wartości (kolory, rozmiary, odstępy) są wyłącznie w `tokens.css`; ta sekcja opisuje
charakter i wymagania.

**Dlaczego ten kierunek.** Wybór właściciela, w jego słowach: „Chcemy, żeby Worf miał design na miarę 2026 roku.
Wybieramy kierunek A „Granit” za mocne zdjęcia, prostą typografię i czytelny układ. W kolejnej wersji nadaj mu więcej
własnego charakteru. Zależy nam na zdjęciach, które pokazują sprzęt i jego detale, na konsekwentnych odstępach oraz na
pomarańczowym akcencie, który od razu wskazuje najważniejszą akcję. Szczególnie dopracuj wersję mobilną. Klient
powinien móc szybko znaleźć swoją dyscyplinę, porównać dwa modele i wybrać wariant. Zadbaj też o zakończenie strony:
mniejsze logo, niższa stopka i starannie ułożone linki sprawią, że dół strony będzie równie lekki i dopracowany jak
jej początek."

**Charakter.**
- Paleta: złamana biel tła, grafit tekstu i stopki, jeden pomarańczowy akcent wyłącznie na najważniejszej akcji
  (przycisk główny „Do koszyka”, link hero, plakietka koszyka, podkreślenie aktywnego działu); ciemniejszy odcień
  akcentu dla linków i pierścienia fokusu. Etykiety dostępności z osobnych tokenów semantycznych.
- Typografia: Outfit jako jedyna rodzina OFL, w kilku wagach (pogrubione nagłówki i znak słowny, lżejszy tekst);
  wagi i skala rozmiarów w `tokens.css` i `mockups/README.md`.
- Kanciaste elementy: małe, ostre promienie (zdjęcia, pola, przyciski, chipsy), bez cieni; wartość w `tokens.css`.
- Strona główna: hero na całą szerokość z tekstem prosto na zdjęciu pod nakładką (wędrowcy, nagłówek „Sprzęt na
  każdy szlak”), pod nim równy rząd kafelków działów, potem listing wszystkich produktów.
- Kafelki produktów bez ramek i tła, zdjęcie 1:1, tekst do lewej, cena pod nazwą; siatka 4 kolumny na desktopie i
  2 na telefonie.
- Listing: filtry w lewej kolumnie na desktopie (bez ramki, grupy rozdzielone liniami), na telefonie przycisk
  „Filtry” rozwijający panel (`aria-expanded`, sekcja w treści strony, nie okno modalne, działa bez JavaScriptu).
- Nagłówek na desktopie: jeden wiersz (znak, działy, koszyk, konto, wyszukiwarka) i panel mega menu na całą szerokość
  w czterech kolumnach. Wyszukiwarka stoi za kontem (decyzja właściciela), bo kolejność w dokumencie ma być kolejnością
  wizualną bez żadnej właściwości CSS zmieniającej kolejność fokusu (kolejność fokusu nie może zależeć od przeglądarki);
  makieta ma ten sam układ w dokumencie i na ekranie.
- Karta produktu: miniatury w pionowym pasie po lewej od zdjęcia, galeria szersza od kolumny danych, licznik na
  zdjęciu, dane bez ramki.
- Gęstość: jedna siatka odstępów, jeden margines boczny dla telefonu i jeden dla desktopu, szerokość treści
  ograniczona; odstępy tych samych elementów są takie same na wszystkich ekranach (wartości w `tokens.css`).

**Poprawki właściciela.**
1. Różnice między produktami: każdy produkt ma własne zdjęcie, a karta produktu galerię „cały sprzęt, detal, w użyciu”.
   Sklep pokazuje takie zdjęcia dla kajaków i nart Stavro Grań 95 dzięki danym demo (VISUAL-DESIGN-11); galeria
   i kafelki wyświetlają zdjęcia w kolejności z API.
2. Nagłówek na telefonie (< 1024 px) ma dwa rzędy: znak „Worf”, przycisk „Menu”, koszyk i konto w pierwszym,
   wyszukiwarka na pełną szerokość pod nimi (szczegóły: „Tokeny i fundament”).
3. Kafelek produktu z wariantami ma jedną aktywną akcję „Wybierz wariant”; produkt bez wariantów ma od razu „Do
   koszyka” (szczegóły: „Listing”).
4. Stopka jest niska: małe logo, linki działów w dwóch kolumnach, jeden dyskretny wiersz pod cienką linią
   (szczegóły: „Tokeny i fundament”).

**Wymagania, których makieta nie pokazuje** (statyczna, bez klawiatury):
- Kolejność tabulatora w nagłówku (VISUAL-DESIGN-5, VISUAL-DESIGN-FIX-1): kolejność elementów w dokumencie jest
  kolejnością wizualną na każdej szerokości (WCAG 2.4.3), więc fokus idzie tak samo we wszystkich przeglądarkach, bez
  właściwości CSS zmieniających kolejność fokusu, bez `order` i bez obszarów siatki przestawiających elementy
  względem dokumentu. Na telefonie: znak, „Menu”, koszyk, konto, dopiero potem wyszukiwarka z przyciskiem; od 1024 px:
  znak, działy, koszyk, konto, wyszukiwarka (wyszukiwarka za kontem to decyzja właściciela; makieta ma ten sam układ w
  dokumencie i na ekranie; w zakresie 1024–1279 px wyszukiwarka jest przyciskiem otwierającym formularz, patrz
  „Tokeny i fundament”). Ten sam wymóg dotyczy galerii (miniatury: patrz „Karta produktu”).
- Fokus po „Wybierz wariant” (kafelek, także na stronie głównej): po rozwinięciu wyboru fokus przechodzi na pierwszy
  dostępny (możliwy do wybrania) wariant (przycisk „Wybierz wariant” znika, więc fokus nie może na nim zostać);
  rozwinięcie i zmiana etykiety dostępności po wyborze są ogłaszane w obszarze `aria-live`; wariant niedostępny ma
  tekst „niedostępny”.
- Zawartość wyboru wariantu na kafelku: po „Wybierz wariant” kafelek oferuje warianty oferty API w kolejności oferty
  (etykieta; niedostępny oznaczony „niedostępny” i niewybieralny). Dla produktu z jedną osią są to wartości osi jako
  przyciski, jak w makiecie (kajaki). Oferta nie ma wartości osi osobno, tylko złączoną etykietę, więc dla produktu
  z dwiema osiami lub więcej wybór ma postać listy pełnych etykiet jedna pod drugą (mieści się w 375 px bez
  poziomego przewijania, np. dla 14 wariantów, działa z klawiatury); bez zmiany API i bez rozbioru etykiety na osie
  (szczegóły: „Listing”).

Tekst i układ ekranów pochodzą z makiety. Szczegół, którego makieta nie pokazuje (np. stan ładowania kasy), wynika
z tokenów i wspólnych komponentów.

## Makieta

- Katalog `docs/features/visual-design/mockups/`: `kierunek.html` (samodzielny, statyczny dokument z CSS w pliku, bez
  JavaScriptu i bez zależności, D3), sześć zrzutów pełnej wysokości (`kierunek-glowna-1440.png`,
  `kierunek-glowna-375.png`, `kierunek-listing-1440.png`, `kierunek-listing-375.png`, `kierunek-produkt-1440.png`,
  `kierunek-produkt-375.png`), `README.md` (idea, poprawki właściciela, paleta OKLCH, tabela kontrastów, font i
  licencja, skala typografii, promienie, odstępy, treść ekranów i odstępstwa od danych demo, skrypt zrzutów), lokalne
  pliki WOFF2 Outfit (`latin` i `latin-ext`) z tekstem licencji OFL w `mockups/fonts/` (te same, które sklep dostanie
  w D4) i zdjęcia z `mockups/images/` z `CREDITS.md`.
- Trzy ekrany, każdy w 1440 i 375 px, z podpisami:
  - strona główna: nagłówek z mega menu, hero z tekstem, kafelki działów, początek listingu, stopka;
  - listing „Kajaki”: breadcrumby, `h1` z liczbą produktów, panel filtrów, aktywny filtr, sortowanie, siatka
    kafelków z ceną, etykietą dostępności i wyborem wariantu;
  - karta produktu (Narty skiturowe Stavro Grań 95): breadcrumby, galeria trzech zdjęć z miniaturami i licznikiem,
    nazwa, cena, dostępność, wybór wariantu z wartością niedostępną, przycisk „Do koszyka”.
- Pokazane stany: wartość wariantu niedostępna, produkt „Niedostępny” na kafelku, „Ostatnie sztuki”, aktywny filtr,
  fokus klawiatury, otwarte mega menu (desktop), menu działów i panel filtrów na telefonie, kafelek z „Wybierz
  wariant”, kafelek po rozwinięciu i wyborze wariantu, produkt bez wariantów, paginacja, otwarte powiększenie zdjęcia.
- Treści i teksty interfejsu są jak w sklepie (nazwy, ceny i warianty z `apps/api/fixtures`, nazwa „Worf”); zdjęcia
  to pliki z `apps/api/fixtures/images/` i `mockups/images/` przez ścieżki względne, a makieta niczego nie pobiera
  z sieci.
- Zrzuty robi Playwright przez `make e2e-agent` z katalogiem roboczym poza repo, do którego skrypt kopiuje
  `docs/features/visual-design/mockups/` i `apps/api/fixtures/images/` z zachowaniem struktury katalogów. Przed zrzutem
  skrypt czeka na `document.fonts.ready` i kończy się błędem, gdy `document.fonts.check` nie potwierdza fontu, a także
  przy błędzie konsoli, żądaniu poza `file://`, niezaładowanym zdjęciu, poziomym przewijaniu albo braku elementu stanu.
  Pełny skrypt i komendy są w `mockups/README.md`, więc zrzuty da się powtórzyć.
- Makieta to ilustracja z chwili wyboru (D11): zdjęcia z `mockups/images/` nie pasują dokładnie do danych (czarne
  narty zamiast niebieskich, dwa osobne kajaki zamiast jednego dwuosobowego, czerwone kajaki pod filtrem „zielony”),
  a późniejsze zmiany wyglądu jej nie aktualizują (kolejność elementów nagłówka w `kierunek.html` i na zrzutach
  1440 px jest jak w sklepie). Źródłem prawdy są ta specyfikacja i `tokens.css`; sklep pokazuje zdjęcia z danych
  demo (VISUAL-DESIGN-11).

## Tokeny i fundament (VISUAL-DESIGN-5)

- `src/styles/tokens.css` jest jedynym miejscem wyglądu: paleta `--palette-*` wybranego kierunku, warstwa semantyczna
  shadcn/ui, `--radius`, cienie (wyzerowane: kierunek ich nie ma) i skala typografii. Tokeny semantyczne makiety to
  m.in. `success` dla „Dostępny”, `warning` dla „Ostatnie sztuki” i nakładka hero. Paletę i istniejące tokeny zmienia
  tylko ten fundament; nowy token semantyczny może wskazywać istniejącą paletę. Domyślna paleta Tailwinda jest
  wyłączona, reguła ESLint przeciw kolorom „na sztywno” działa bez wyjątków.
- Fonty: pliki WOFF2 (`latin` i `latin-ext`) w `apps/store/src/styles/fonts/` ładowane przez `next/font/local`
  (`src/styles/fonts.ts`; bez żądań do zewnętrznych hostów w przeglądarce i w buildzie), zmienna CSS fontu w tokenach.
  Tekst licencji OFL i lista plików fontów są w `apps/store/THIRD_PARTY_NOTICES.md` (D4).
- Komponenty `src/components/ui/` (`alert`, `badge`, `button`, `card`, `checkbox`, `dialog`, `input`, `label`,
  `pagination`, `separator`; nowe tylko przez CLI shadcn, według `apps/store/CLAUDE.md`) dopasowane do kierunku.
  Stany: `hover`, `focus-visible`, `disabled`, błąd pola. Ekrany używają tych komponentów zamiast własnych
  odpowiedników (spójność komponentów).
- Nagłówek (`SiteHeader`, `MegaMenu`, `SearchBox`, `CartBadge`, `AccountMenu`) według makiety: logo „Worf”
  (link do `/`; znak `LogoMark`, trzy rosnące słupki ze skośnymi szczytami jak regały magazynu, i słowo z `STORE_NAME`), wyszukiwarka, koszyk, konto, mega menu działów. Zachowanie (otwieranie, zamykanie, klawiatura,
  `aria-expanded`, linki działów w HTML przy zamkniętym menu, poziomy 2 i 3 ładowane przy pierwszym otwarciu) jest opisane
  w `apps/store/CLAUDE.md`. Panel działu i lista „Menu” do czasu odpowiedzi pokazują „Wczytywanie kategorii…”, a po
  błędzie „Nie udało się wczytać kategorii.” z przyciskiem „Spróbuj ponownie” (oba w regionie `aria-live`; ponowienie
  przenosi fokus na pierwszy link panelu: „Wszystko z działu” albo pierwszy dział listy); link działu działa w każdym
  stanie. Układ:
  - od 1024 px jeden wiersz (znak, działy, koszyk, konto, wyszukiwarka) o wysokości makiety (nie więcej niż 100 px),
    także po zalogowaniu, na 1024, 1280, 1366, 1440 i 1920 px, i panel mega menu na całą szerokość pod nagłówkiem.
    Pasek działów w danych demo mieści się w jednym rzędzie (tekst działów zostaje 15 px, cele 44 px); przy większej liczbie
    działów zawija się zamiast nachodzić na koszyk i konto; koszyk i konto są ikonami z nazwą dla
    czytników (`sr-only`, a ikony konta zalogowanego także `title`), a słowa „Koszyk” i „Zaloguj się” pojawiają się od
    1440 px (tam się mieszczą); „Zalogowany jako …” jest tylko dla czytników. Kompaktowy wariant wyszukiwarki
    (1024–1279 px, gdzie pole się nie mieści): przycisk „Wyszukiwarka” (`aria-expanded`) otwiera ten sam formularz jako
    panel pod nagłówkiem, fokus trafia w pole, Escape, wysłanie, kliknięcie poza panelem, opuszczenie go fokusem i
    otwarcie panelu działu (także najechaniem myszą) zamykają go, a Escape i wysłanie oddają fokus przyciskowi (także gdy wysłanie z innej strony podmienia stronę slotu `@search`, więc
    pole jest montowane od nowa); bez JavaScriptu formularz jest osobnym rzędem pod pierwszym.
    Od 1280 px pole stoi w wierszu bez przycisku. Formularz jest w HTML raz;
  - poniżej 1024 px dwa rzędy: w pierwszym znak „Worf”, przycisk „Menu”, koszyk i konto, pod nim wyszukiwarka na
    pełną szerokość; lista działów otwiera się jako panel
    pod nagłówkiem (przycisk „Menu” z `aria-expanded`, linki działów w HTML także przy zamkniętym panelu, poziomy 2 i 3 po wczytaniu);
  - kolejność fokusu zgadza się z rzędami (znak, „Menu”, koszyk, konto, wyszukiwarka; wymaganie z „Wybranego
    kierunku”), bez zdublowanego formularza wyszukiwania; od 1024 px kolejność w dokumencie i na ekranie jest ta sama
    (znak, działy, koszyk, konto, wyszukiwarka).
- Stopka (`SiteFooter`, Server Component w layoucie), według makiety: grafitowe tło, mały znak słowny „Worf”,
  linki działów (kategorie główne z tego samego odczytu drzewa co nagłówek, bez dodatkowego żądania; błąd drzewa:
  stopka bez linków) w dwóch zwartych kolumnach; na desktopie znak po lewej, linki po prawej, na telefonie znak nad
  linkami, a linki mają cel dotyku wygodny dla palca (44 px). Pod cienką linią jeden dyskretny wiersz „© <rok>
  Worf · Zdjęcia: Unsplash” (rok bieżący, nazwa sklepu), a obok niego (na telefonie pod nim) nawigacja „Informacje”
  z linkami „O demo” i „Polityka prywatności” (`docs/features/legal-content/spec.md`). Bez linków do stron, których
  nie ma.
- Strona 404 (`app/not-found.tsx`; D10): „Nie znaleźliśmy tej strony.” i przycisk „Wróć do sklepu” (`/`), w layoucie
  sklepu, z `noindex` (dodaje Next.js).
- Pliki przeniesione z vercel/shop: komentarz nagłówkowy i wpis w `apps/store/THIRD_PARTY_NOTICES.md` (pełny tekst
  licencji MIT), jak w `apps/store/CLAUDE.md`.

## Strona główna `/` (VISUAL-DESIGN-6)

- `/` w stanie domyślnym listingu (bez filtrów, bez sortowania innego niż domyślne, bez numeru strony; parametry
  spoza listingu, np. `utm_*`, się nie liczą): nad listingiem hero (zdjęcie na całą szerokość, nagłówek, krótki
  tekst, link do działu) i kafelki działów (każda kategoria główna z drzewa: zdjęcie, nazwa, link `/<slug>`).
  W innym stanie `/` to sam listing.
- Treść hero (tekst z makiety, dział linku) i przypisanie zdjęcia do działu po slugu kategorii głównej są w kodzie
  sklepu (`src/home/`), bo nie ma CMS. Drzewo pochodzi z `loadMenuCategories` (to samo `React.cache` co nagłówek, bez
  dodatkowego żądania; `app/page.requests.test.tsx` to potwierdza). Kategoria główna bez przypisanego zdjęcia ma
  kafelek bez zdjęcia (tło z tokenu). Link hero do działu, którego nie ma w drzewie, i każdy link hero przy błędzie
  drzewa są pomijane (hero bez linku); błąd drzewa daje stronę bez kafelków, jak menu.
- Nagłówki na `/` w stanie domyślnym: `h1` to nagłówek hero, nazwy działów w kafelkach i „Wszystkie produkty” nad
  listingiem to `h2`, nazwy produktów w kafelkach `h3`. W innym stanie `h1` „Wszystkie produkty” i `h2` nazw produktów.
  Tytuł, opis, kanoniczny i `noindex` `/` nie zależą od hero (zawierają nazwę sklepu).
- Priorytet ładowania w stanie domyślnym ma tylko zdjęcie hero; kafelki produktów pod nim nie dostają `priority`
  (w innym stanie pierwsze kafelki listingu mają `fetchpriority="high"`).

### Zdjęcia strony głównej (D5)

- Lista zdjęć to czyste dane w `src/home/marketing-images.ts` (bez importów plików): plik źródłowy z
  `apps/api/fixtures/images/`, kadr, opis (`alt`) i szerokości każdego wariantu. To jedyne miejsce rozmiarów zdjęć
  marketingowych.
- Skrypt `apps/store/scripts/marketing-images.mjs` czyta tę listę i generuje pliki WebP w `src/home/images/` oraz moduł
  `src/home/images.generated.ts` ze statycznymi importami plików (bundler nadaje im niezmienne adresy z hashem,
  `/_next/static/media/...`). Wynik jest commitowany; test (Vitest, bez usług) sprawdza, że moduł wygenerowany
  odpowiada liście (nazwy plików i szerokości).
- Skrypt uruchamia się w kontenerze `store` (`make -C apps/store shell`, potem `node scripts/marketing-images.mjs`).
  Źródła są w kontenerze pod `/fixtures/images` z montowania tylko do odczytu
  `./apps/api/fixtures/images:/fixtures/images:ro` w usłudze `store` (`infra/docker-compose.yml`); ścieżki na liście
  są względne do tego katalogu. Skrypt używa `sharp`, które instaluje Next.js (w kontenerze `store`: `sharp` 0.35.5, libvips 8.18.7, zapis WebP
  działa), bez zmiany `package.json`. Najpierw sprawdza wszystko (jest `sharp`, są pliki źródłowe,
  kadr w źródle jest co najmniej tak szeroki jak każda szerokość: bez powiększania), dopiero potem zapisuje pliki.
  Brak `sharp`, brak pliku źródłowego, szerokość ponad kadr albo plik ponad budżet: komunikat na stderr i kod wyjścia
  różny od 0 (częściowy wynik cofa `git checkout`). Ścieżki błędu mają testy w `apps/store/tests` (kod wyjścia
  i komunikat). W Vitest import `.webp` daje napis zamiast `StaticImageData` Next.js: testy modułu i strony głównej
  używają wspólnego mocka plików obrazów.
- Kadry i szerokości (źródła mają 1600 px na dłuższym boku, więc kadr pionowy ze zdjęcia poziomego ma około 850 px
  szerokości):
  - hero przez `<picture>`: telefon (`media="(max-width: 767px)"`, kadr pionowy 4:5, szerokości 480, 640, 828)
    i szeroki ekran (kadr poziomy z makiety, szerokości 1280, 1600);
  - kafelki działów: szerokości 320, 480, 768 z `sizes` odpowiadającym kolumnom siatki z makiety.
- Każdy `<img>` ma `srcset`, `sizes`, `width` i `height` (bez przeskoku układu). Hero ma `fetchpriority="high"`,
  kafelki `loading="lazy"` i `decoding="async"`. Sklep renderuje zwykłe `<picture>`/`<img srcset>`, bez `next/image`
  (globalny loader rzuca błąd).
- Budżet rozmiaru: WebP o jakości około 75; hero 1600 ≤ 250 KB, hero 828 (telefon) ≤ 120 KB, kafelek 768 ≤ 80 KB.
- Na telefonie (375 px, DPR 2 i 3) strona pobiera kadr telefonu hero w szerokości najwyżej 828 px i żadnego pliku
  hero szerszego ekranu (test E2E: żądania obrazów strony głównej na 375 px). Przy DPR 3 obraz 828 px jest lekko
  mniej ostry niż ekran (potrzeba około 1125 px); większa szerokość wymagałaby powiększania źródeł.
- Teksty alternatywne: zdjęcie hero ma opis z listy; zdjęcie kafelka działu ma `alt=""`, bo nazwa działu jest tekstem
  linku.
- Źródło zdjęć w `THIRD_PARTY_NOTICES.md` z odesłaniem do `apps/api/fixtures/images/CREDITS.md`.

## Listing `/`, `/<ścieżka>`, `/szukaj/<fraza>` (VISUAL-DESIGN-7)

- `CatalogListing`, `Breadcrumbs`, `ListingFilters` (na telefonie panel rozwijany przyciskiem „Filtry”, od `lg` stale
  widoczna kolumna po lewej, bez wysuwania), `ActiveFilters`, `SortSelect`, `ProductGrid`, `ProductTile`, `TileOffer`,
  `Pagination`, `EmptyResults`, `InvalidFilter` według makiety. Etykiety dostępności z tokenów semantycznych.
  Zachowanie, teksty, adresy, formularz bez JavaScriptu i liczba żądań do API pochodzą z SEARCH
  (`docs/features/search/spec.md`); epik zmienia wygląd i wybór wariantu na kafelku (poprawka 3 właściciela, niżej).
- Wybór wariantu na kafelku (`TileOffer`), także na kafelkach strony głównej; bez zmiany API, wszystko z oferty
  (`ProductOfferResponse.variants`: etykieta i `purchasable` każdego wariantu):
  - produkt z kilkoma wariantami ma jedną aktywną akcję „Wybierz wariant”, bez `<select>` i bez nieaktywnego „Do
    koszyka”;
  - po jej użyciu kafelek pokazuje warianty z oferty (etykieta), w kolejności oferty, bez domyślnego wyboru; wariant,
    którego nie można kupić, ma tekst „niedostępny” i nie da się go wybrać; dla produktu z jedną osią etykiety to
    wartości osi jako przyciski, jak w makiecie (jeden pod drugim na telefonie, w rzędzie od `lg`); dla produktu
    z dwiema osiami lub więcej (np. Kolor × Rozmiar) to lista pełnych etykiet jedna pod drugą (mieści się w 375 px bez
    poziomego przewijania, np. dla 14 wariantów); oferta nie ma wartości osi osobno, więc bez zmiany API i bez rozbioru
    etykiety na osie. Warianty są grupą pól `radio` (jeden przystanek Tab, strzałki zmieniają wybór, wybór można
    zmienić);
  - po wyborze kafelek pokazuje cenę i dostępność wybranego wariantu oraz aktywny „Do koszyka”;
  - fokus po rozwinięciu przechodzi na pierwszy dostępny (możliwy do wybrania) wariant, a rozwinięcie i zmiana dostępności są ogłaszane
    w obszarze `aria-live` (wymaganie z „Wybranego kierunku”);
  - produkt z jednym wariantem ma od razu aktywny „Do koszyka”.
- Oznaczenie „Promocja” i linia Omnibus (PROMOTIONS, `PromotionNotice`): styl z tokenów, bez zmiany treści (D9).

## Karta produktu `/p<publicId>-<slug>` (VISUAL-DESIGN-8)

- `ProductDetailsView`, `VariantChoice`, `AddToCartButton` według makiety (na desktopie galeria obok danych, na
  telefonie galeria nad danymi).
- Galeria pokazuje zdjęcia w kolejności z API; kolejność „cały sprzęt, detal, w użyciu” z makiety pochodzi z danych
  demo (VISUAL-DESIGN-11), nie z kodu sklepu. Produkt demo z kilkoma zdjęciami do testów E2E i do makiety to Narty
  skiturowe Stavro Grań 95.
- Galeria (D6), zdjęcia `images` (rozmiar `product`) i `zoomImages` (rozmiar `zoom`) z API:
  - HTML z serwera zawiera całą galerię: pasek wszystkich zdjęć z przewijaniem poziomym i przyciąganiem (CSS
    `scroll-snap`, każde zdjęcie z `id`, np. `zdjecie-2`), miniatury jako linki `#zdjecie-n` („Pokaż zdjęcie n z m”,
    obraz miniatury z `alt=""`, najmniejsza szerokość rozmiaru `product`, `loading="lazy"`) i licznik „1 / m”.
    Pierwsze zdjęcie paska ma `priority`. Bez JavaScriptu zdjęcia przewija się palcem i miniaturami. Układ ma te same
    wymiary przed hydratacją i po niej (bez przesunięcia nazwy, ceny i przycisku); HTML w cache Varnisha nie zależy od sesji ani
    stanu galerii, a pierwszy render w przeglądarce jest taki sam jak na serwerze;
  - JavaScript dodaje: `aria-current` przy miniaturze widocznego zdjęcia, licznik „n / m” (`aria-live="polite"`)
    podążający za przewijaniem (także palcem), przyciski „Poprzednie zdjęcie” i „Następne zdjęcie”, płynne
    przewijanie po kliknięciu miniatury (bez zmiany adresu i bez wpisu w historii: domyślna akcja linku jest
    blokowana) i ← → w pasku z fokusem; bez JavaScriptu link kotwicy przewija pasek, a przeglądarka może dopisać
    `#zdjecie-n` do adresu;
  - dotyk: przesunięcie palcem w pasku i w powiększeniu zmienia zdjęcie (natywne przewijanie z `scroll-snap`, bez
    własnej obsługi gestów); cele dotyku miniatur i przycisków co najmniej 44×44 px na telefonie;
  - klawiatura: Tab przechodzi przez miniatury, przyciski i zdjęcia, Enter i Spacja je uruchamiają. Kolejność
    w dokumencie jest kolejnością wizualną na każdej szerokości, bez właściwości CSS zmieniających kolejność fokusu
    i bez `order`: miniatury są w HTML dwa razy, kolumna po lewej od zdjęcia (widoczna od `lg`) przed paskiem i rząd pod
    paskiem (widoczny poniżej `lg`) po nim; ukryta lista ma `display: none` (poza Tab i drzewem dostępności), jej obrazy mają `loading="lazy"`
    i te same adresy co obrazy widocznej listy, obie są w HTML z serwera i mają ten sam stan `aria-current`;
  - powiększenie: zdjęcie paska jest w przycisku z nazwą „Powiększ zdjęcie n z m: <alt>” (opis zdjęcia jest częścią
    nazwy, bo nazwa przycisku zastępuje `alt` zawartości); kliknięcie, dotknięcie albo Enter otwiera
    shadcn `dialog` (radix-ui, już w zależnościach) z nazwą produktu jako tytułem; w środku pasek zdjęć `zoomImages`
    z `scroll-snap`, całe zdjęcie mieszczące się w oknie (`object-fit: contain`), `srcset` z `sizes="100vw"` (telefon
    nie pobiera 2560 px), obrazy poza widocznym `loading="lazy"`; przyciski i klawisze ← → zmieniają zdjęcie,
    licznik „n / m”, Escape i „Zamknij” zamykają, fokus wraca na przycisk, który otworzył okno; okno otwiera się na
    zdjęciu, które było widoczne;
  - teksty alternatywne: każde zdjęcie w pasku i w powiększeniu ma `alt` z API (`image.alt`); miniatury są
    dekoracyjne (`alt=""`), bo nazwę ma link;
  - jedno zdjęcie: bez miniatur, licznika i strzałek, z powiększeniem; bez zdjęć: `PhotoPlaceholder` bez powiększenia.
- Promocja i Omnibus (PROMOTIONS, `PromotionNotice`): styl z tokenów, bez zmiany treści (D9).

## Zdjęcia produktów w danych demo (VISUAL-DESIGN-11)

Dane demo dają własne zdjęcia czterem kajakom z kategorii „Kajaki” i trzy zdjęcia Nartom skiturowym Stavro Grań 95:
produkt z listą zdjęć własnych (`productImages` w definicji) ma je w kolejności pliku, a każdy inny produkt demo ma
jedno zdjęcie z puli swojego szablonu (`pool[index % count(pool)]`) albo nie ma zdjęcia (reguła produktów bez zdjęć).
Makieta pokazuje kategorię „Kajaki” z osobnym zdjęciem każdego modelu i kartę nart Stavro Grań 95 z galerią trzech
zdjęć. Zakres: kategoria `sporty-wodne/kajaki` i Narty skiturowe Stavro Grań 95.

- **Produkty ze zdjęciami własnymi:** cztery produkty szablonu `sporty-wodne/kajaki` (Kajak turystyczny Vilmar Rzeka 1,
  Vilmar Rzeka 2, Dravik Rzeka 1, Dravik Rzeka 2) i Narty skiturowe Stavro Grań 95. Zdjęcia są przypisane do produktu
  (marka + model), nie do całego szablonu ani modelu, bo Narty skiturowe Vilmar Grań 95 mają zachować dotychczasowe
  zdjęcia.
- **Kajaki:** każdy ma własne zdjęcie główne, które pokazuje zielony kajak (każdy kajak ma wariant zielony). Vilmar
  Rzeka 2 i Dravik Rzeka 2 używają dwóch różnych kadrów tego samego zdjęcia, bo Unsplash ma tylko jedno licencjonowane
  zdjęcie jednego zielonego kajaka z dwoma miejscami; pozostałe dwa kajaki mają osobne zdjęcia. Zdjęcia są zdjęciami produktu, nie wariantu, więc
  kafelek pokazuje zielony kajak z filtrem „Kolor: zielony” i bez niego, także gdy wybrano wariant pomarańczowy. Rzeka 2 (dwuosobowy) pokazuje jeden kajak z dwoma miejscami,
  Rzeka 1 (jednoosobowy) jeden kajak z jednym miejscem.
- **Stavro Grań 95:** trzy zdjęcia w kolejności, każde z niebieskimi nartami skiturowymi, ale nie z tą samą parą:
  cała para (wariant niebieski jest tym z makiety), detal końcówek niebieskich nart, narciarz niosący niebieskie narty
  na podejściu. Galeria karty produktu i `zoomImages` mają je w tej kolejności.
- **Pliki:** nowe JPEG-i z Unsplash (Unsplash License), około 1600 px na dłuższym boku jak pozostałe, w
  `apps/api/fixtures/images/`; wiersze w `apps/api/fixtures/images/CREDITS.md` (plik, strona zdjęcia, autor,
  licencja); teksty alternatywne w `catalog.yaml` opisują, co zdjęcie pokazuje (np. „Zielony dwuosobowy kajak
  pompowany na jeziorze”). Zdjęcia z `mockups/images/` wolno wykorzystać tylko tam, gdzie spełniają powyższe
  wymagania; makieta ich nie przesądza.
- **Ładowanie (`apps/api/src/Catalog/Infrastructure/Demo`: definicja, źródło YAML, `DemoCatalogExpander`):**
  definicja pozwala przypisać produktowi (marka + model szablonu) własną listę zdjęć. Produkt z listą bierze
  zdjęcia w kolejności pliku; każdy inny produkt zachowuje `pool[index % count(pool)]` i regułę produktów bez
  zdjęć bez zmian (pula zdjęć i zbiór produktów bez zdjęć nie zależą od zdjęć własnych). Odwołanie do nieznanego produktu
  (marki albo modelu spoza szablonu) i pusta lista zdjęć własnych to błąd z komunikatem. Testy jednostkowe w
  `apps/api/tests/Unit/Catalog/Demo`: reguła na przykładzie, błędy oraz test na prawdziwym `catalog.yaml` (zdjęcia
  i zbiór produktów bez zdjęć poza pięcioma produktami niezmienione).
- **Dokumentacja:** `docs/features/walking-skeleton/spec.md` („Dane demo”) opisuje zdjęcia własne produktu i liczbę
  plików w `apps/api/fixtures/images/`.
- **Poza zakresem:** zdjęcia zależne od wariantu (zmiana modelu Catalog i API), zdjęcia innych kategorii i produktów,
  każda zmiana w `apps/store`, w modelu Catalog, schemacie bazy i API.

## Pozostałe ekrany (VISUAL-DESIGN-9) i agent UX (VISUAL-DESIGN-10)

- `/cart` (`CartPage`), `/checkout` (`CheckoutPage`), `/checkout/confirmation` (`PaymentConfirmation`), konto
  (`/konto/zamowienia` i szczegóły, ORDER-MANAGEMENT), `app/error.tsx`: tokeny, typografia i wspólne komponenty
  (przyciski, pola, karty, komunikaty `role="alert"`), bez zmiany treści i zachowania.
- Rama ekranów koszyka, kasy, potwierdzenia i konta: `ScreenMain` i `ScreenTitle` (`src/components/ScreenLayout.tsx`),
  czyli ten sam margines `px-gutter` i szerokość `max-w-content` co pozostałe ekrany, a robocza kolumna (`max-w-3xl`)
  przy lewej krawędzi tytułu. Wspólne komponenty: `Alert` (komunikaty `role="alert"` i `role="status"`), `Card`
  (podsumowania, pozycje zamówień), `Badge` (status zamówienia), `Label`, `Separator`, `Button` (także jako link
  `variant="link"`). Wybór płatności zostaje natywnym polem `radio` (stylowanym tokenami), bo zachowanie i testy
  opierają się na jego `checked` i `labels`. `app/error.tsx` ma ramę strony 404.
- Weryfikacja interfejsu (D8; skill `qa`, agent `verifier`) przy zmianie frontu sklepu ocenia, oprócz użyteczności i dostępności także:
  responsywność (375, 768 i 1440 px: układ, brak poziomego przewijania, cele dotyku, obrazy w rozmiarze ekranu),
  dostępność (klawiatura, fokus, nazwy, `alt`, kontrast, axe), spójność komponentów (te same przyciski, pola, karty
  i komunikaty na wszystkich ekranach, tylko tokeny) i jakość wizualną (zgodność z „Wybranym kierunkiem” i tokenami,
  hierarchia, odstępy, wyrównanie, kadrowanie zdjęć). Makieta `kierunek.html` jest dla niego ilustracją, nie wzorcem
  pikselowym. Przy zmianie frontu porównuje ekrany sklepu ze zrzutami makiety.

## Kryteria akceptacji

1. Makieta: w repo są `kierunek.html`, jego sześć zrzutów i `README.md` wybranego kierunku. Skrypt z `README.md`
   (`make e2e-agent`) przechodzi swoje sprawdzenia (otwiera makietę z `file://` bez błędów konsoli i brakujących
   zasobów, także fontów: `document.fonts.check` potwierdza font), zapisuje sześć zrzutów (bez wymogu identyczności bajtów: wersje Chromium
   i Playwrighta mogą się zmienić), a przy brakującym zdjęciu albo foncie kończy się błędem; tabela kontrastów: każda para tekst/tło spełnia AA.
2. Wybrany kierunek: wybór właściciela (kierunek A „Granit” z czterema poprawkami) jest zapisany w sekcji „Wybrany
   kierunek”, a sklep go wdraża.
3. Nazwa: `git grep -n -w -i rytm -- ':!docs/features/visual-design'` nie zwraca wyników; tytuły stron sklepu kończą
   się „| Worf”; e-mail potwierdzenia w Mailpit ma nadawcę „Worf <zamowienia@worf.localhost>”; testy API, sklepu
   i E2E przechodzą.
4. Rozmiar `zoom`: `GET /api/v1/products/{publicId}` zwraca `zoomImages` w kolejności i liczbie `images`, z adresami
   `rs:fit:<szerokość>:0` w szerokościach 1280, 1920, 2560 (schemat `ZoomImage`); schemat `ProductImage`, rozmiary
   `listing` i `product` oraz koszyk bez zmian; `openapi.json` i klient TS sklepu zaktualizowani; `make -C apps/api check` i testy API przechodzą.
5. Tokeny: `tokens.css` zawiera wyłącznie paletę wybranego kierunku; `make -C apps/store check` przechodzi bez
   wyłączania reguł; `bg-[#000]`, `text-red-500` i kolor w `style` nadal kończą się błędem ESLint.
6. Fonty: test E2E zbiera żądania przeglądarki na stronie głównej, listingu i karcie produktu, a każde idzie do hosta
   stosu; build sklepu w CI (`STORE_MODE=production`) przechodzi z fontami z plików w repo; polskie znaki („ąćęłńóśźż”)
   w nagłówku i tekście są w foncie kierunku (pliki `latin-ext`); licencja OFL w `THIRD_PARTY_NOTICES.md`.
7. Strona główna: `/` w stanie domyślnym (także z `?utm_source=x`) ma hero i kafelki wszystkich kategorii
   głównych; `/2`, `/` z filtrem albo sortowaniem nie mają ich; jeden `h1` i hierarchia nagłówków z sekcji
   „Strona główna”; priorytet ładowania ma tylko hero; tytuł, kanoniczny i `noindex` jak przed zmianą (poza nazwą
   sklepu); błąd drzewa: hero bez linku, bez kafelków.
8. Zdjęcia strony głównej: na 375 px (DPR 2 i 3) strona pobiera kadr telefonu hero w szerokości ≤ 828 px i żadnego
   pliku hero szerszego ekranu; każdy obraz ma `srcset`, `sizes`, `width`, `height`; pliki mieszczą się w budżecie;
   ponowne uruchomienie skryptu daje ten sam zestaw nazw plików i wymiarów w budżecie (nie identyczne bajty); bez
   `sharp`, bez pliku źródłowego (także bez montowania `/fixtures/images`), przy szerokości ponad kadr i ponad budżet
   skrypt kończy się kodem różnym od 0 z komunikatem (testy).
9. Wygląd: ekrany sklepu odpowiadają makiecie `kierunek.html` na 1440 i 375 px; zrzuty ekranu sklepu robione
   `make e2e-agent` zostają w katalogu wyników poza repo; zgodność ocenia weryfikacja interfejsu (D8). Pomocnik
   siatki produktów w E2E (`e2e/support/listing.ts`) znajduje kafelki po `data-testid="product-grid"`, nie po poziomie
   nagłówka (na `/` w stanie domyślnym nazwy produktów to `h3`); testy wyboru wariantu na kafelku
   (`e2e/tests/cart-variants.spec.ts`, `e2e/support/variants.ts`, testy
   Vitest `VariantChoice`, `TileOffer` i `ProductTile`) opisują jedną akcję „Wybierz wariant” i przyciski wariantów zamiast `<select>`.
10. Galeria: miniatury, przyciski i powiększenie działają myszą, klawiaturą (Tab, Enter, Spacja, ← →, Escape, powrót
    fokusu) i dotykiem (przesunięcie w pasku i w powiększeniu zmienia zdjęcie; E2E z emulacją urządzenia dotykowego
    375 px, gest przez CDP `Input.dispatchTouchEvent`); kliknięcie miniatury z JavaScriptem nie zmienia adresu; każde zdjęcie ma `alt` z API, a przycisk powiększenia ma go w nazwie; miniatury `alt=""` w linku z nazwą; bez JavaScriptu wszystkie zdjęcia
    i miniatury są w HTML i działają; kolejność elementów galerii w dokumencie jest ich kolejnością na ekranie na 1440
    i 375 px (miniatury przed paskiem od `lg`, pasek przed miniaturami poniżej), a `aria-current` widocznej listy
    zmienia się ze strzałką i miniaturą; pozycja `h1` i przycisku „Do koszyka” jest taka sama przed hydratacją i po niej;
    powiększenie na 375 px nie pobiera pliku 2560 px; testy komponentu (Vitest) i E2E na produkcie demo z kilkoma
    zdjęciami.
11. Strona 404: nieznany adres i nieznany produkt pokazują „Nie znaleźliśmy tej strony.” z linkiem do `/`, nagłówkiem
    i stopką sklepu, z `noindex`.
12. Pozostałe ekrany: brak klas spoza tokenów, wspólne komponenty zamiast własnych odpowiedników; teksty i zachowanie
    bez zmian (istniejące testy przechodzą).
13. Dostępność: axe (`@axe-core/playwright`, już w `e2e`) bez naruszeń `serious` i `critical` na stronie głównej,
    listingu, karcie produktu (także z otwartym powiększeniem), koszyku, kasie i stronie 404, na 1440 i 375 px; brak
    poziomego przewijania przy 375 px na tych stronach (`site-header.spec.ts`, `home.spec.ts`, `listing-tile-variants.spec.ts`).
14. Skill `ui` opisuje ocenę responsywności,
    dostępności, spójności komponentów i jakości wizualnej z sekcji „Pozostałe ekrany (VISUAL-DESIGN-9) i agent UX (VISUAL-DESIGN-10)”.
15. Zdjęcia w danych demo (VISUAL-DESIGN-11): w kategorii Kajaki każdy z czterech modeli ma własne zdjęcie; przy
    filtrze „Kolor: zielony” zdjęcie na kafelku pokazuje zielony wariant, a zdjęcie kajaka dwuosobowego pokazuje jeden
    kajak z dwoma miejscami. Na karcie nart Stavro Grań 95 galeria pokazuje kolejno całą parę w wybranym niebieskim
    wariancie, detal końcówek niebieskich nart i narciarza niosącego niebieskie narty na podejściu. Pozostałe produkty mają te same zdjęcia i ten sam zbiór produktów
    bez zdjęć co przed zmianą (test jednostkowy na prawdziwym `catalog.yaml`); odwołanie do nieznanego produktu
    i pusta lista zdjęć kończą się błędem z komunikatem; nowe pliki mają wiersze w `CREDITS.md`, około 1600 px na
    dłuższym boku i opisowe teksty alternatywne; `make seed` na świeżym stosie daje Stavro Grań 95 trzy `images`
    i trzy `zoomImages` w tej kolejności; `docs/features/walking-skeleton/spec.md` jest zaktualizowany;
    `make -C apps/api check`, `make -C apps/api test` i `make e2e` przechodzą.
16. Wybór wariantu na kafelku (VISUAL-DESIGN-7): działa dla produktu z jedną osią i dla produktu z dwiema osiami
    (np. demo z Kolor × Rozmiar), na 375 px bez poziomego przewijania; po „Wybierz wariant” fokus trafia na pierwszy
    dostępny wariant, a rozwinięcie i zmiana dostępności są ogłaszane w `aria-live`.

## Dokumenty opisujące funkcję

- `docs/vision.md` („Wygląd sklepu”, „Zdjęcia produktów”): nazwa „Worf”, wybrany kierunek jednym zdaniem z odesłaniem
  do tej specyfikacji, strona główna z hero i kafelkami działów, zdjęcia marketingowe jako statyczne, responsywne pliki
  sklepu (wyjątek od imgproxy, D5), rozmiar `zoom` bez przycinania.
- `CLAUDE.md` („Obrazy”): wyjątek dla zdjęć marketingowych strony głównej i ich jedna lista rozmiarów w sklepie (D5).
- `apps/store/CLAUDE.md`: „Wygląd” (wybrany kierunek, fonty lokalne, paleta, stopka, 404), struktura (`SiteFooter`,
  `not-found.tsx`, `src/home/`, skrypt i lista zdjęć marketingowych, montowanie `/fixtures/images` w kontenerze
  `store`), nagłówek, galeria i powiększenie w „Strona produktu”.
- `docs/features/product-page/spec.md`: zdjęcia szczegółów w rozmiarach `product` i `zoom`;
  `docs/features/checkout/spec.md`: `MAILER_FROM`.
- `README.md` i specyfikacje funkcji (`catalog-page-metadata`, `search`, `product-page`, `checkout`, `walking-skeleton`,
  w tym „Dane demo”: zdjęcia własne produktu i liczba plików zdjęć): nazwa „Worf” i odesłania do tej specyfikacji.
- `docs/features/visual-design/mockups/README.md`: wskazówki makiety, odstępstwa od danych demo, skrypt zrzutów.
- `.claude/skills/ui/SKILL.md`: zakres oceny interfejsu z D8 (VISUAL-DESIGN-10).

## Decyzje

| # | Decyzja |
|---|---|
| D1 | Kierunek wizualny wybiera wyłącznie właściciel. Wybrany jest kierunek A „Granit” z jego poprawkami, zapisany w „Wybranym kierunku”; sklep go wdraża. |
| D2 | Makieta jest w repo w `docs/features/visual-design/mockups/`. |
| D3 | Makieta to statyczny HTML w `docs` ze zrzutami PNG wszystkich ekranów obu szerokości, nie strona w sklepie. |
| D4 | Fonty na licencji OFL z polskimi znakami, lokalnie przez `next/font/local`, pliki WOFF2 w repo. |
| D5 | Zdjęcia strony głównej to statyczne pliki WebP sklepu (wyjątek od imgproxy), zoptymalizowane i responsywne: osobny kadr i szerokości dla telefonu, budżet rozmiaru, telefon nie pobiera pliku szerokiego ekranu. Generuje je skrypt na `sharp` z Next.js (sprawdzone w kontenerze). |
| D6 | Galeria: pasek `scroll-snap`, miniatury i licznik w HTML z serwera, przyciski, powiększenie w shadcn `dialog` na nowym rozmiarze `zoom` z API (całe zdjęcie bez przycinania); dotyk, klawiatura, teksty alternatywne z API; bez lupy i biblioteki karuzeli. |
| D8 | Agent UX ocenia responsywność, dostępność, spójność komponentów i jakość wizualną względem „Wybranego kierunku” i tokenów; makieta jest ilustracją. |
| D9 | Ekrany ORDER-MANAGEMENT i PROMOTIONS są w zakresie wyglądu (konto, oznaczenie „Promocja”, linia Omnibus). |
| D10 | Własna polska strona 404 w layoucie sklepu. |
| D11 | Makieta wybranego kierunku i jej sześć zrzutów zostają w repo jako ilustracja z chwili wyboru; źródłem prawdy są ta specyfikacja i `tokens.css`. |
| D12 | Nazwa sklepu „Worf” (domena worf.pl) w całym repo. |
| D13 | Zdjęcia produktów w danych demo (VISUAL-DESIGN-11): jeden dopracowany przykład (kajaki i narty Stavro Grań 95), zdjęcia przypisane do produktu, nie wariantu (bez zmiany modelu Catalog i API), z istniejącą pulą zdjęć dla pozostałych produktów. |

## Ryzyka

- `sharp` jest zależnością Next.js, nie sklepu: aktualizacja Next.js może go zmienić albo usunąć. Skrypt kończy się
  wtedy jasnym błędem; commitowane pliki działają dalej.
- Miniatury galerii pobierają najmniejszą szerokość rozmiaru `product` (640 px) zamiast miniatury; osobny rozmiar
  `thumbnail` w API to późniejsze issue.
- Zdjęcie jest zdjęciem produktu, nie wariantu: kafelek i karta pokazują zielonego kajaka także po wyborze wariantu
  pomarańczowego, a na karcie nart zdjęcia pokazują wariant niebieski także po wyborze pomarańczowego. Zdjęcia zależne
  od wariantu wymagałyby zmiany modelu Catalog i API (poza zakresem).
- Wybór wariantu na kafelku (jedna akcja, przyciski zamiast `<select>`) wymaga zadbania o fokus i `aria-live`
  (wymagania z „Wybranego kierunku”); pilnują tego testy Vitest i E2E tego fragmentu (kryterium 9).
- Pomiar Lighthouse w CI z `docs/vision.md` („Wydajność”) zostaje poza epikiem; bez niego nie twierdzimy, że strony
  spełniają Core Web Vitals.
- Nazwa „Worf” to też imię postaci ze znanej franczyzy filmowej; przed publicznym demo trzeba ją sprawdzić w bazach
  znaków towarowych (UPRP, EUIPO), jak każdą nazwę sklepu.
- Makieta zostaje ilustracją z chwili wyboru: późniejsze zmiany wyglądu jej nie aktualizują (D11).
