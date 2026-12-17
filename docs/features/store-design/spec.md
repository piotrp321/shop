# STORE-DESIGN: wygląd sklepu (wzorzec Framo, Megastore 1)

Sklep (`apps/store`) odtwarza wygląd szablonu **Framo, wariant Megastore 1** (`docs/adr/ui-reference-templates.md`):
typografię, kolory, odstępy, proporcje, karty produktów, nawigację i wersję mobilną. Wygląd jest zbudowany na naszych
tokenach (`apps/store/src/styles/tokens.css`) i komponentach (Tailwind CSS 4, shadcn/ui, lucide-react), bez plików,
kodu i zależności szablonu. Adresy, odczyty danych, API i logika sklepu się nie zmieniają; wyjątkiem są nowe strony
informacyjne (statyczna treść w repozytorium).

Issues: #777 (część 1: powłoka i katalog; część 2: koszyk, kasa, potwierdzenie, konto, status zamówienia gościa,
strony logowania realmu `shop`).

## Zasady

- Miarą jest zgodność z ekranem wzorca na zrzutach (1440, 768 i 375 px): układ, rozmiary, kolory, promienie, cienie
  i odstępy, odczytane z CSS wzorca i z computed styles w przeglądarce przy tej samej szerokości (bez wartości „na
  oko”). Gdzie ten dokument rozmija się z wzorcem, rozstrzyga wzorzec. Ekran sklepu, którego wzorzec nie ma, odtwarza najbliższy ekran wzorca (tabela „Ekrany”).
- Wzorzec wyznacza też zachowanie: przyklejanie przy przewijaniu, menu, wyszukiwarkę, filtry, galerię, zakładki,
  rozwijanie, stany po najechaniu i kliknięciu oraz animacje (czas i krzywa z CSS wzorca: kolory linków i pól 250 ms,
  przyciski i panele 500 ms, `cubic-bezier(0.16, 1, 0.3, 1)`). Zachowanie mierzy się na wzorcu w pełni wyrenderowanym,
  także po przewinięciu, przed i po najechaniu albo kliknięciu.
- Odstępstwo tylko z powodu WCAG 2.2 AA albo funkcji, zaakceptowane przez właściciela i zapisane w tabeli
  „Odstępstwa”. `prefers-reduced-motion` wyłącza animacje i przejścia.
- Wartości wzorca żyją wyłącznie w `tokens.css` (paleta `--palette-*`, warstwa semantyczna, `@theme`); komponenty
  używają klas semantycznych. Wspólny element (karta, nagłówek sekcji, kontener, przycisk) istnieje raz.
- Ikony: lucide-react (bez nowej zależności), dobrane do kształtu ikon wzorca (Phosphor), grubość 1,75.

## Ekrany

| Ekran sklepu | Ekran wzorca |
|---|---|
| nagłówek, stopka, strona główna `/` (stan domyślny) | `demo-megastore-1.html` |
| listing (`/`, `/<ścieżka>`, `/szukaj/<fraza>`), karta produktu na liście | `demo-megastore-1-shop.html` |
| strona produktu `/p<publicId>-<slug>` | `demo-megastore-1-product.html` |
| strony informacyjne, 404, błąd | `demo-megastore-1-help.html`, `demo-megastore-1-about.html` (karta nagłówka strony i karty linków) |
| koszyk `/cart` (także pusty) | `demo-megastore-1-cart.html`, `demo-megastore-1-cart-empty.html` |
| kasa `/checkout` | `demo-megastore-1-checkout.html` |
| potwierdzenie i płatność `/checkout/confirmation` | `demo-megastore-1-order-complete.html` |
| konto `/konto/*` (zamówienia, szczegóły zamówienia, dane do faktury) | `demo-megastore-1-account.html` (widoki `#orders`) |
| status zamówienia gościa `/zamowienie/<id>` | `demo-megastore-1-track-order.html` |
| strony logowania realmu `shop` (Keycloak) | panel formularza `demo-megastore-1-track-order.html` („Find your order”) |

## Tokeny i typografia

- **Kolory** (motyw „Mart” wzorca):
  - `primary` #2453c4 (przycisk główny, linki akcentu, aktywny dział), `primary-hover` jaśniejszy o 0,06 L, biały tekst;
  - tekst `foreground` #142038, `text-soft` oklch(0.48 0.0188 262.76) i `muted-foreground` oklch(0.5 0.0188 262.76);
  - tła: strona `background` oklch(0.975 0.0041 258.6), `soft` oklch(0.952 0.0064 258.6) (pasek górny, pola),
    `muted` oklch(0.928 0.0073 258.6), `card` biały, tło zdjęcia produktu `product` (mieszanka #e9edf3 45% z białym);
  - linie: `border` oklch(0.885 0.0073 258.6), `border-soft` oklch(0.925 0.0064 258.6), obrys kart `line` (granat 8%);
  - `badge-sale` oklch(0.767 0.138 80.9) z tekstem oklch(0.256 0 0), `accent` bursztyn #e0a93b;
  - tła komunikatów `destructive-tint` #fef2f2 i `success-tint` #f0fdf4 (jak `alert` wzorca);
  - `star` #d97706: gwiazdki ocen (`rating-stars`, jak `.product-rating` wzorca; kontrast 3,2:1 wystarcza grafice);
  - `destructive` #c81e1e (czerwień szablonu #dc2626 przyciemniona: na tle strony miała kontrast poniżej 4,5:1), `success` #16a34a (tekst dostępności w ciemniejszych odcieniach o kontraście 4,5:1).
- **Cienie:** karta `0 0 0 1px line, 0 12px 32px -22px` granat 16%; warstwa (panel działów)
  `0 0 0 1px line, 0 28px 56px -28px` granat 26%.
- **Promienie:** 3, 6, 10, 16, 24, 32 px (`xs`–`2xl`); przyciski 8 px, pola i przyciski nagłówka 10 px, karty 24 px,
  zdjęcie w karcie 16 px, pigułki pełne.
- **Krój:** Inter (SIL OFL) z osiami `wght` i `opsz` (optyczny rozmiar dobiera przeglądarka, jak we wzorcu), pliki
  `latin` i `latin-ext` Fontsource `@fontsource-variable/inter` 5.3.1 w `src/styles/fonts/`, `next/font/local`,
  wpis w `THIRD_PARTY_NOTICES.md`. Treść 16 px, interlinia 1,6, tracking −0,01em; nagłówki 600, tracking −0,03em.
- **Skala:** 11 (liczniki opcji), 12 (`label`: nagłówki grup filtrów wielkimi literami, pigułka „Promocja”, liczniki
  kategorii), 13 (pasek górny), 14 (okruszki, kategorie filtrów, pigułki aktywnych filtrów), 15 (`ui`: linki
  nawigacji, opcje filtrów, nazwy i ceny produktów, warianty), 16, 17 (lead), 20, 24, 28 px; h2 sekcji
  `clamp(1.625rem, 1.15rem + 1vw, 2.125rem)`/1,1; h1 listingu i stron informacyjnych
  `clamp(2rem, 1.3rem + 1.6vw, 3rem)`/1,05; h1 strony produktu `clamp(1.625rem, 2.2vw, 2rem)`/1,1; tytuł
  wyszukiwarki telefonu `clamp(1.75rem, 1.1rem + 2.6vw, 3.25rem)`, pole wyszukiwarki telefonu
  `clamp(1rem, 0.9rem + 0.4vw, 1.25rem)`. Nagłówki stron i sekcji 600.
- **Odstęp kart treści** (`p-panel`): `clamp(1.25rem, 0.5rem + 2.4vw, 3rem)` (karty „Opis”, „Parametry”, treść stron
  informacyjnych).
- **Kontener:** `container-page`: marginesy 20 px, od `md` 2,4rem, od `lg` 40 px; maksymalna szerokość 768 px od `md`,
  1024 px od `lg` i 1600 px od 1280 px (`clamp(1600px, 91.7vw, 1760px)` jak wzorzec).
- **Fokus:** globalna reguła `:focus-visible` (2 px `primary` z odstępem 2 px, kontrast ≥ 3:1 na każdym tle). Kontrolka
  nieaktywna (`disabled`, `aria-disabled`) jest wyszarzona kolorami tła i tekstu, nigdy `opacity` na całym elemencie,
  więc jej pierścień fokusu ma pełny kontrast (#860).

## Wspólne komponenty

- `Button` (shadcn): `default` (primary, 44 px, promień 8 px), `outline`, `outline-primary` (przezroczysty, po
  najechaniu wypełniony primary), `dark` (granat, po najechaniu rozjaśniony o 16%), `secondary` (tło `soft`), `ghost`,
  `destructive`, `link`; `sm` 40 px (14 px), `lg` 56 px z odstępem 14×32 px; `icon` okrągły 44 px. Przyciski
  wypełnione dostają po najechaniu cień `button` (0 10 22 -10, primary 75%); kolory zmieniają się w 500 ms.
- Przycisk „Do góry” (`BackToTop`): okrągły primary 44 px w prawym dolnym rogu (32 px od krawędzi), pojawia się po
  500 px przewinięcia (500 ms), przewija na górę i oddaje fokus pierwszemu linkowi nagłówka.
- Wejście bloków (`anim-fade-up`, jak `data-anim="fade-up"` wzorca): kafelki listingu, sekcja działów strony głównej
  i panel tekstów produktu wjeżdżają 32 px, gdy wchodzą w widok (bez rozjaśnienia, tabela „Odstępstwa”).
- `Surface` (`src/components/Surface.tsx`): biała karta, promień 24 px, cień karty; warianty odstępu.
- `SectionHead`: etykieta z ikoną 20 px (15/500, `text-soft`), h2 sekcji i link „… →” (16/600) po prawej.
- `PageHero`: karta nagłówka strony informacyjnej, 404 i błędu: okruszki, etykieta, h1, lead, akcje.
- `Badge` `sale`: pigułka bursztynowa 23 px („Promocja”, 12/600, cień 0 1px 2px granat 8%); `fade-primary`,
  `fade-success`, `fade-dark`: pigułki statusu zamówienia (`.badge-fade-*` wzorca, tło rozjaśnione od lewej, 12 px).
- `ScreenLayout` (koszyk, kasa, potwierdzenie, konto, status gościa): `ScreenHead` jak nagłówek strony sklepu wzorca
  (`.custom-ph--shop`: okruszki, h1 `text-page` i lead po prawej od `lg`, pod nimi etapy zamówienia
  `CheckoutSteps` 1–3 z romboidalnym separatorem; etap miniony jest linkiem z ptaszkiem), `ScreenBody` (kontener
  z dolnym odstępem sekcji), `Panel` (biała karta `p-panel`, promień 24 px, cień karty) i `PanelTitle` (22/600).
- Pola i wybory formularzy (`LockableFields`): pole 44 px z promieniem 10 px; `RADIO_CARD` jak `form-radio-card`
  wzorca (karta z obrysem 1,5 px, zaznaczona: obrys primary, tło `chip` i pierścień primary 10%). Na czas własnego
  żądania formularz blokuje pola i wybory jednym mechanizmem (`aria-disabled`), więc fokus zostaje na kontrolce.

## Koszyk

- Siatka 12 kolumn od `lg`: pozycje w `Panel` (8 kolumn) i podsumowanie (4 kolumny, przyklejone pod nagłówkiem).
  Wiersz pozycji jak `cart-item` wzorca: zdjęcie 88 px z promieniem 10 px na tle `product`, nazwa 15/600 i wariant (zawijają się
  w dowolnym miejscu, `wrap-anywhere`, także przy 320 px), cena jednostkowa, licznik ilości (pigułka z − i +), suma
  pozycji, przycisk usuwania (ikona ×). Pod listą „Kontynuuj zakupy” ze strzałką.
- Podsumowanie: liczba sztuk, wartość, rabat, dostawa „od”, „Do zapłaty” 20/700 i przycisk główny `lg` do kasy.
- Pusty koszyk jak `.custom-empty` wzorca: biała karta, ikona koszyka w kółku, tytuł, opis i przycisk „Zobacz produkty”.

## Kasa

- Etap 2 w `ScreenHead`; siatka 12 kolumn od `lg`: formularz (7 kolumn) z sekcjami w `Panel` (dostawa jako
  `RADIO_CARD`, dane kontaktowe z adresem albo punktem odbioru, faktura, płatność jako `RADIO_CARD`), podsumowanie
  (5 kolumn) z pozycjami, kodem rabatowym i sumami (wartość netto, VAT, „Razem brutto”), przycisk zamówienia pod
  podsumowaniem.
- Komunikaty kasy (`role="alert"`) w ramce `destructive-tint`; lista zmian po 409 rozdziela przedmiot zmiany
  (pogrubiony) od samej zmiany i używa słów podsumowania („Darmowa”).

## Potwierdzenie i płatność

- Etap 3 w `ScreenHead`; siatka 12 kolumn od `lg`: stan płatności (7 kolumn: numer zamówienia, kwota, metoda,
  ponowienie płatności jako `RADIO_CARD`) i panel „Co dalej” (5 kolumn). „Zapłać” w trakcie żądania ma
  `aria-disabled` i zachowuje fokus (#861).

## Konto

- `app/konto/layout.tsx` (`AccountLayout`): `ScreenHead` „Moje konto” (h1), od `lg` nawigacja konta w `Panel`
  (3 kolumny, przyklejona) jak `.account-nav` wzorca (ikona, nazwa, bieżąca strona na tle `chip`), poniżej `lg` ten sam
  panel jako przewijany poziomo rząd; treść w 9 kolumnach. Nawigacja: Zamówienia, Dane do faktury, Dane konta
  i usunięcie konta (konsola Keycloaka), Wyloguj się. Bez kont klientów (`customerAccounts=false`) każda strona
  `/konto/*` pokazuje widok 404 (#848).
- Każda strona konta ma h2 (`AccountTitle`, `text-section`) z opcjonalnym dopiskiem po prawej.
- Lista zamówień: tabela jak `.shop-table` wzorca (numer, data, status jako pigułka `fade-*`, kwota z liczbą sztuk w osobnej, przygaszonej linii pod nią,
  przycisk „Szczegóły”); poniżej `md` każdy wiersz jest kartą z etykietami komórek. „Pokaż więcej” i „Spróbuj
  ponownie” przenoszą fokus na link pierwszego nowego zamówienia (#262).
- Szczegóły zamówienia i status gościa: `Panel` ze statusem, postępem zamówienia jak `.track-progress` wzorca (kroki
  złożone, opłacone, wysłane, dostarczone albo data anulowania i zwrotu; linia wypełnia się animacją
  `animate-track-fill` 1,4 s, kropka z ptaszkiem dla kroku osiągniętego, `aria-current="step"` na ostatnim), adres
  i przesyłka po lewej, pozycje i sumy w szarym polu po prawej (7 + 5 kolumn od `lg`). Faktury w osobnym `Panel`.
- „Zwroty i reklamacje” (POST-SALE, `docs/features/post-sale/spec.md`, „Sklep”) w osobnym `Panel` między zamówieniem
  a fakturami. Wzorzec nie ma ekranu zwrotów, więc sekcja składa się z jego komponentów: lista zgłoszeń jak
  `.shop-table` (poniżej `md` karty z etykietami komórek), status jako `badge-fade-*`, przycisk główny z ikoną.
  Formularz w oknie jak `.modal.modal--lg` wzorca (szerokość min(92vw, 48rem), promień 24 px, tło strony, cień
  `modal`, przyciemnienie `backdrop` granat 55% z rozmyciem 8 px, wejście 500 ms; nagłówek i stopka oddzielone linią
  `border-soft`, okrągły przycisk zamknięcia 40 px jak `.modal-close`, w stopce „Anuluj” i przycisk główny, poniżej
  `sm` jeden pod drugim na pełną szerokość). Pola: rodzaj jako `RADIO_CARD` (`form-radio-card`), powód jako
  `.form-select`, ilości licznikiem `.qty--sm` z koszyka (`QuantityBox`, wspólny z koszykiem), opis jako `.form-textarea`
  z `.form-hint`; tło pól jak we wzorcu (`background`, kolor tła strony).

## Strony logowania realmu `shop`

- Motyw Keycloaka `worf-store` (`infra/keycloak/themes/worf-store`): domyślny motyw `keycloak.v2` z własnym CSS na
  wartościach tokenów sklepu i czcionką Inter (kopie plików `src/styles/fonts/`), bez nadpisanych szablonów formularzy, więc
  identyfikatory i nazwy pól zostają tymi, od których zależą E2E i `kc_login.py`. Panel formularza jak wzorca (biała
  karta 24 px z cieniem karty na tle strony), pola 44 px z jednym obrysem fokusu (pierścień pola, bez obrysu
  samego `input`), przycisk główny 56 px. Nad panelem marka nagłówka sklepu: znak w niebieskim kafelku 40 px
  (`resources/img/logo.svg`, rysunek `LogoMark`) i nazwa realmu `Worf` jako słowo; `displayName` ustawia plik realmu
  i Job. Pod formularzem stopka `footer.ftl` (jedyny nadpisany szablon, pusty w motywie bazowym): linki „Wróć do
  sklepu” i „Polityka prywatności” (`docs/features/legal-content/spec.md`, L6). Teksty przycisków i nagłówków jak
  w sklepie („Zaloguj się”, „Załóż konto”) i e-mail weryfikacyjny („Potwierdzenie adresu e-mail”, nadawca „Worf” jak
  e-maile zamówień) są w `localizationTexts` pliku realmu. Motywy (wszystkie z katalogu) są
  w obrazie Keycloaka z `infra/keycloak/Dockerfile`, który buduje compose i wdrożenie; `loginTheme` ustawia plik realmu i Job.

## Nagłówek

Od 1024 px (`lg`) trzy rzędy jak wzorzec; poniżej jeden rząd z ikonami.

- **Przyklejanie** (jak `[data-header]` wzorca, `position: sticky`): od `lg` pasek górny i rząd główny (118 px)
  odjeżdżają, a rząd nawigacji zostaje u góry; poniżej `lg` zostaje cały nagłówek. Przyklejony nagłówek (`data-stuck`,
  `is-stuck` wzorca) ma cień 0 6 16 -12 i od `lg` przenosi konto (sama ikona 48 px) i koszyk (42 px) na koniec rzędu
  nawigacji z pojawieniem w 240 ms: dostają osobną kolumnę siatki nagłówka (rząd główny i rząd nawigacji to od `lg` jedna siatka `grid-page`), szeroką tyle, ile zajmują, a „O demo” znika, żeby zostawić miejsce linkom działów. Wysokość nagłówka się nie zmienia. `scroll-padding-top` (72 px od `lg`, 80 px
  niżej) nie pozwala, by nagłówek zasłonił cel linku albo fokus (WCAG 2.4.11). Na 1024–1439 px konto jest samą ikoną
  (etykieta dla czytników ekranu), jak we wzorcu.

- **Pasek górny** (34 px, tło `soft`, 13 px, od `lg`): po lewej informacja demo („Sklep demonstracyjny: płatności są
  symulowane”), po prawej linki „Dostawa i płatności”, „Zwroty i reklamacje”, „Kontakt”.
- **Rząd główny** (84 px): znak „Worf” (`LogoMark` 40 px i słowo 24/700), pole wyszukiwania na środku (białe, promień
  10, przycisk 52×40 primary z lupą), konto (48 px: „Zaloguj się” albo „Moje zamówienia” i „Wyloguj”), koszyk jako
  przycisk primary 48 px z ikoną, licznikiem i słowem „Koszyk”.
- **Rząd nawigacji** (56 px): przycisk „Wszystkie działy” (primary 280×44, promień 10, ikona listy) otwiera panel
  działów: lista działów po lewej (wiersze 42 px), po prawej kategorie 2. i 3. poziomu działu wskazanego najechaniem
  albo fokusem, link „Wszystko z działu”. Obok linki działów, gdy rząd ma na nie miejsce (container query na rzędzie: od 69 rem szerokości, a w przyklejonym nagłówku od 62 rem, bo konto i koszyk zabierają kolumnę; inaczej zostaje sam przycisk; 15/500, `text-soft`; dział bieżącej strony 600 z kreską
  primary; przy 1024 px zawijały się w drugi rząd), po prawej link „O demo”. Długie nazwy zawijają się w swoim miejscu i nie nachodzą na sąsiadów (#851).
- **Telefon i tablet** (< 1024 px, 68 px): znak (słowo 21 px), przycisk wyszukiwarki, koszyk (primary 50×44
  z licznikiem), przycisk menu (44 px, okrągły), odstęp 12 px, ikony 20 px. Wyszukiwarka otwiera się jak `.site-search`
  wzorca u góry ekranu nad przyciemnioną stroną: tytuł „Szukaj w sklepie”, pole jako linia (56 px) z samą lupą na końcu, krzyżyk w prawym
  górnym rogu; fokus w polu. Menu jak wzorzec: przycisk zmienia się w krzyżyk i rozwija panel pod rzędem nagłówka na
  całą szerokość (białe tło, linia u góry, odstęp 20 px, przewijany): działy w wierszach 17/600 (odstęp 14/4) z
  przyciskiem rozwijającym kategorie 2. i 3. poziomu, konto, a pod linią (24 px niżej) kolumna „Informacje” (tytuł
  14/600 `text-soft`, linki 14 px). Nic nie nachodzi na siebie od
  320 px, także po zalogowaniu (#369).
- **Zachowanie:** HTML nie zależy od sesji (licznik i konto ładuje przeglądarka, jak dotąd). Linki działów są w HTML
  także przy zamkniętych panelach; poziomy 2 i 3 ładuje pierwsze otwarcie (`GET /api/menu`) ze stanem
  „Wczytywanie kategorii…”, błędem „Nie udało się wczytać kategorii.” i „Spróbuj ponownie” w `aria-live`. Panele są
  wzajemnie wyłączne (otwarcie jednego zamyka drugi w obu kierunkach, #370); Escape, kliknięcie poza panelem
  i wyjście fokusem zamykają panel, Escape (i krzyżyk wyszukiwarki) oddaje fokus wyzwalaczowi. Panel menu telefonu
  to rozwijany region (`aria-expanded`, `aria-controls`), nie okno dialogowe. Formularz wyszukiwania jest w HTML raz;
  znacznik wysłania kasuje nawigacja pod inny adres (#371). Kolejność w dokumencie jest kolejnością wizualną.

## Stopka

Biała (tło `card`, linia `border-soft` u góry), jak wzorzec:

- blok „Wszystkie działy” (odstęp 56/48, tytuł 20/600): działy z nagłówkiem i do pięciu podkategorii (15/1,7),
  siedem kolumn od `xl`, cztery od `md` (dane z drzewa layoutu, bez dodatkowego żądania);
- rząd (odstęp 48/56, kolumny 32×40): znak i opis sklepu demo (16/1,7, 36 znaków); kolumny „Obsługa klienta” (Kontakt, Dostawa i płatności, Zwroty i reklamacje, Moje
  zamówienia) i „Informacje” (O demo, Regulamin, Polityka prywatności);
- pasek dolny (24 px, 16 px `muted`): „© <rok> Worf · Zdjęcia: Unsplash”.
- Na telefonie (< 768 px) każdy dział, „Obsługa klienta” i „Informacje” to rozwijana sekcja jak `.footer-acc`
  wzorca: jedna kolumna, linie między sekcjami, przycisk 16/700 (odstęp 17,6 px) z plusem, który obraca się w krzyżyk
  (500 ms), lista wysuwa się w 500 ms (`grid-template-rows` 0fr → 1fr). Sekcja działu zaczyna się od „Wszystko
  z działu” (nazwa działu jest tu przyciskiem), potem podkategorie. Bez JavaScriptu wszystkie sekcje są otwarte. Długie
  nazwy zawijają się bez poziomego przewijania (#631).
  Nawigacja „Informacje” jest także przy błędzie drzewa (legal-content L4).

## Strona główna `/` (stan domyślny)

- **Treść z API** (`GET /api/v1/content/home`, edytowana w panelu; `docs/features/content/spec.md`): banery to slajdy
  hero, wyróżnione kategorie (`featuredCategoryIds`, kolejność z treści, id spoza drzewa pomijane) to lista działów,
  kafle boczne (dwa pierwsze działy, tekst to ich pierwsze kategorie), kółka i karty działów, a sekcje to sekcje
  produktowe pod kółkami. Odczyt jest ścisły (błąd = błąd strony, Varnish trzyma starą kopię); `/` w stanie
  domyślnym czyta treść raz na żądanie, inne stany `/` jej nie czytają. Zdjęcia działów są statyczne w sklepie i
  wybierane po slugu kategorii (patrz „Zdjęcia strony głównej”); kategoria bez zdjęcia w mapie jest bez zdjęcia
  (pusty kadr w kolorze tła produktu).
- **Tablica** (`.custom-board` wzorca): od `xl` siatka 280 | 1fr | clamp(304, 21vw, 384) z odstępem 20; od `lg` lista
  działów (264) obok slajdu, a kafle boczne w drugim rzędzie (192 px) pod slajdem, odstęp 16; wysokość rzędu
  clamp(480, 100svh − 380, 608) px. Lista działów: karta `Surface`, wiersze 42 px z ikoną strzałki. Slajd hero
  (`.custom-slide`): karta 24 px, chłodne szare tło `hero` ze światłem radialnym, kolumny 1 : 1,08; tekst wyśrodkowany
  w pionie z odstępem clamp(28, 8 + 2,2cqw, 52) px z lewej i u góry i 84 px u dołu (etykieta, h1 clamp(32, 13,6 +
  1,75cqw, 48) px, tekst 17 px, przycisk `lg` do działu i link „Wszystkie produkty →”); zdjęcie hero w pionowej ramce
  76% wysokości kolumny, 12% od dołu i 9% od prawej, nad miękkim cieniem podłogi. Poniżej `lg` slajd na całą
  szerokość (od `md` 4:3) i dwa kafle (240 px) obok siebie pod nim; na telefonie zdjęcie (84% rzędu 240 px,
  wyśrodkowane) nad tekstem (odstęp 0 24 84). Lista działów jest wtedy w menu.
- **Karuzela hero** (`.custom-deals`, `HeroCarousel`): slajdy to banery w kolejności z API, przejście przez zanikanie
  700 ms, przyciski „Poprzednia oferta” i „Następna oferta” (40 px, kółko z obwódką, po najechaniu ciemne) oraz kreski
  slajdów (32 × 4 px, aktywna wypełnia się przez 6,5 s: ten czas jest zegarem autoodtwarzania) w lewym dolnym rogu
  slajdu (odstęp od dołu clamp(20, 8 + 1,6cqw, 32), od lewej clamp(32, 16 + 2,4cqw, 56); na telefonie 24). Region
  `aria-roledescription="carousel"`, slajdy `group` „n z m: tytuł”, nieaktywne `inert` i `aria-hidden`; `aria-live`
  „off” w trakcie autoodtwarzania, „polite” przy pauzie. Pauza przy najechaniu i fokusie wewnątrz; z
  `prefers-reduced-motion` karuzela sama się nie przewija (przyciski i kreski działają). Jeden baner to karta bez
  sterowania. Tytuły slajdów to h2; zdjęcie pierwszego slajdu ma `fetchpriority="high"` (pozostałe lazy); zdjęcia z `image.variants.webp`
  (rozmiar `banner`, 4:5, `width` i `height` z proporcji). Brak banerów to brak tablicy (bez pustej ramki): lista
  działów w kółkach i kartach. Jedyny h1 strony (nazwa sklepu) jest zawsze poza karuzelą i poza widokiem (`sr-only`); region
  hero nazywa się „Oferty sklepu” także przy jednym banerze.
- **Działy w kółkach:** rząd okrągłych zdjęć działów z nazwami (przewijany poziomo na telefonie).
- **Sekcje produktowe:** `SectionHead` z tytułem z treści i linkiem „Zobacz wszystkie” (`new`: `/?sort=najnowsze`,
  `category`: strona kategorii) nad siatką kart listingu (8 produktów, jedno żądanie listy i jedno ofert na sekcję,
  przez ten sam loader co listing); sekcja bez produktów albo z kategorią spoza drzewa nie jest renderowana.
  Sekcja `promotions` bierze produkty z pola `products` treści (do 8), a ich oferty z jednego żądania
  `product-offers`; nie ma listingu tych produktów, więc nagłówek jest bez linku „Zobacz wszystkie”.
- **Karty działów:** `SectionHead` „Działy”, karty (3 kolumny) z nazwą, zdjęciem i trzema podkategoriami.
- **Wszystkie produkty:** listing (jak niżej) z `SectionHead` zamiast h1.
- Nagłówki: h1 nazwa sklepu (poza widokiem), h2 tytuły slajdów i sekcji, h3 produktów; priorytet ładowania ma tylko zdjęcie pierwszego slajdu. W innym stanie `/` to sam listing z h1 „Wszystkie produkty”.

### Zdjęcia strony głównej

- Zdjęcia działów (kafle boczne, kółka, karty) to statyczne pliki sklepu, nie obrazy z API (kategorie nie mają zdjęć);
  wybiera je mapa slug kategorii → id zdjęcia (`DEPARTMENT_IMAGE_IDS` w `src/home/departments.ts`). Banery hero są
  zdjęciami z API (Garage, imgproxy).
- Lista `src/home/marketing-images.ts` (źródło z `apps/api/fixtures/images/`, kadr, `alt`, szerokości, budżet) jest
  jedynym miejscem rozmiarów; skrypt `scripts/marketing-images.mjs` (kontener `store`, `sharp` z Next.js) generuje
  WebP w `src/home/images/` i `images.generated.ts` (commitowane, test zgodności z listą). Skrypt sprawdza wszystko
  przed zapisem; błąd to komunikat na stderr i kod różny od 0.
- Zdjęcie działu: kadr 3:4 w trzech szerokościach (`srcset`, `sizes`), `loading="lazy"`, `alt=""` (nazwa jest
  tekstem linku).

## Listing

- Okruszki (14 px, `text-soft`, separator `›` w `muted`), nagłówek: h1 po lewej, liczba produktów jako lead (17 px)
  po prawej.
- Od `lg` kolumna filtrów 264 px i siatka, odstęp 56 px. Filtry w karcie `Surface` (24 px wewnątrz): grupy
  `<details open>` z nagłówkiem 12/600 wielkimi literami i ikoną minus/plus 12 px, kategorie 14 px z licznikiem na
  tle `soft`, opcje 15 px (wiersz 36 px) z polem wyboru 16 px (promień 6, zaznaczone primary z ptaszkiem) i licznikiem
  w obrysowanej pigułce (zaznaczona opcja: pigułka wypełniona kolorem tekstu), cena w dwóch polach. Karta filtrów zostaje w widoku podczas przewijania (76 px od góry). Poniżej `lg` filtry są
  szufladą z lewej jak `.shop-filters` wzorca (natywny `<dialog>`, 23rem albo 90% ekranu, tło strony, wysunięcie 450 ms
  nad przyciemnieniem 400 ms, strona pod spodem nie przewija się): nagłówek „Filtry” z okrągłym krzyżykiem (obraca się
  po najechaniu), przewijany formularz, stopka „Wyczyść” (dla czytników ekranu „Wyczyść wszystko”, polski napis jest dłuższy niż „Clear All”) i „Pokaż N produktów” (`dark`, zawija się przy długiej liczbie). Escape i kliknięcie
  obok zamykają szufladę, fokus zostaje w niej i wraca do „Filtry”. Bez JavaScriptu formularz jest widoczny w stronie
  i ma przycisk wysłania.
- Pasek narzędzi: karta 16 px (odstęp 12/12/12/20): poniżej `lg` przycisk „Filtry” (`outline-primary` `sm`, ikona
  suwaków, liczba aktywnych filtrów w kółku primary 20 px), „Wyniki **1–24** z N” (15 px, zakres pogrubiony, od `sm`;
  poniżej tylko dla czytników ekranu) w stałym `role="status"` (ogłaszany po zmianie filtra, #201) i sortowanie (pole
  44 px na tle strony, 14 px, strzałka 16 px, etykieta ukryta wizualnie poniżej `md`) — wszystko w jednym pasku. Pod paskiem aktywne filtry jako pigułki `chip` (jasnoniebieskie tło i obrys, tekst granatowy 14/500, krzyżyk
  w kółku) i link „Wyczyść wszystko” (16/600, podkreślony).
- Filtry marki i parametrów: grupa „Marka” (po kategoriach) i grupa na każdy parametr (po osiach wariantów) to te same
  `<details open>` z polami wyboru i licznikami co grupy opcji, także w szufladzie; chipy „Marka: X” i „Nazwa: wartość”.
  Listy od 6 wartości przewija `filter-scroll` (`.filter-scroll` wzorca: 12,25 rem, cienki pasek, wygaszenie
  krawędzi). Parametr, którego nazwa ma dwukropek, nie ma grupy (API dzieli token na pierwszym dwukropku).
- Siatka: 4 kolumny od `lg`, 2 poniżej; odstęp 48×24 px od `md`, 40×16 px poniżej.
- Pusty wynik: karta z komunikatem, „Wyczyść filtry” i link „Zobacz wszystkie produkty” w stylu linku akcentu (#422).
- Paginacja jak wzorzec: okrągłe przyciski 44 px z numerami (pierwsza, ostatnia, bieżąca ±1, wielokropek przy
  przerwie dłuższej niż jedna strona; bieżąca wypełniona kolorem tekstu), poprzednia/następna jako pigułki (na
  telefonie same strzałki, przyciski 40 px); „Strona X z Y” tylko dla czytników ekranu. Po najechaniu numer dostaje
  tło `muted`, a pigułka z obrysem wypełnia się kolorem tekstu (500 ms).

## Karta produktu na liście

- Biała karta, promień 24, odstęp 8/8/20, bez cienia (jak wzorzec); zdjęcie 1:1 w ramce 16 px na tle `product`,
  pigułka „Promocja” 14 px od lewego górnego rogu (dotyczy ceny „od”; po wyborze wariantu znika, a wariant w promocji ma pigułkę przy
  swojej cenie), zdjęcie niedostępnego produktu wyblakłe.
- Treść (16 12 0, odstęp 6): nazwa 15/500 w dwóch wierszach (link na całą kartę), cena 15/600
  („od X zł” przy różnych cenach), linia Omnibus, dostępność.
- Po najechaniu zdjęcie powiększa się o 4% (1,2 s), nazwa i przycisk zmieniają kolor jak we wzorcu.
- Akcja: „Do koszyka” (jeden wariant) albo „Wybierz wariant” na dole karty, 44 px (#368). Wybór wariantu otwiera się
  w karcie jako zwarta lista pigułek z przewijaniem do 4 rzędów, bez rozciągania sąsiednich kart (#850).

## Strona produktu

- Okruszki; od `lg` siatka 12 kolumn 7 | 5 z odstępem 48 px: galeria (miniatury pionowo po lewej, nieaktywne
  przygaszone, zdjęcie główne 1:1 w karcie 24 px na tle `product`, przyciski poprzednie/następne i okrągła lupa
  powiększenia 44 px), dane (marka 11/600 wielkimi literami w primary, h1 produktu 700, krótki opis, cena 24/700
  z linią pod spodem, „Promocja” i Omnibus, dostępność, warianty jako pigułki 44 px (wybrana wypełniona kolorem
  tekstu), przycisk „Do koszyka” 56 px z ikoną koszyka, pod nim kod i EAN jako lista „nazwa – wartość”). Galeria
  zostaje w widoku podczas przewijania danych (80 px od góry). Pod spodem jeden biały panel z zakładkami „Opis”,
  „Parametry” i „Opinie (n)” (`docs/features/reviews/spec.md`) jak `.tabs-underline.tabs-justified` wzorca: zakładki 16 px (wybrana 600 primary, pozostałe 500
  `text-soft`, po najechaniu kolor tekstu) na całą szerokość od `md`, kreska primary 2 px przesuwa się pod wybraną
  (480 ms), panel pojawia się w 300 ms, 40 px pod zakładkami. Zakładki WAI-ARIA (strzałki, Home, End); bez JavaScriptu
  panele jeden pod drugim. Parametry: wiersze 15 px z linią, wartość 600 do prawej; nazwa nie zwęża się poniżej
  najdłuższego słowa (najwyżej do połowy wiersza), zawija się wartość; słowo dłuższe niż wiersz łamie się na końcu.
- Na telefonie galeria z miniaturami pod zdjęciem; strzałki nie przechwytują gestu na ekranie dotykowym, a zmiana
  szerokości okna zostawia bieżące zdjęcie (#372).
- Powiększenie zdjęcia (`zoomImages` z API, rozmiar `zoom`: `fit`, szerokości 1280, 1920, 2560) w oknie na cały ekran.

- „Podobne produkty”: biała karta `p-shelf` (`--spacing-shelf`) pod zakładkami, nagłówek sekcji ze strzałkami i
  kafelki listingu w szynie przewijanej (`scroll-snap`): 1,6, 2,6, 4 i 5 kart w widoku (od 1440 px), odstęp 12, 16, 20
  i 24 px, jak szyna `.custom-rail` wzorca. Bez podobnych produktów nie ma sekcji. Strzałki od `md`; na końcu szyny są
  wyszarzone (`aria-disabled`), nie ukryte, żeby nie gubić fokusu.

## Podpowiedzi wyszukiwarki

- Pole wyszukiwania z `.custom-pop`: lista pod polem (od `lg` pływający panel `shadow-pop` pod polem, na telefonie
  w przepływie pod nim) z grupami „Kategorie” (wiersz `.custom-depts-row`, ikona folderu) i „Produkty” (wiersz
  `.custom-pick`: zdjęcie 1:1 na tle `product`, marka 11/600 wielkimi literami, nazwa 15/500 w dwóch wierszach).
  Podpowiedzi po 280 ms bez pisania, od 2 znaków; stany „Szukam…”, „Brak podpowiedzi dla „…”” i błąd z wierszem
  „Spróbuj ponownie”.
- Zachowanie: ARIA combobox (`role="combobox"`, `aria-activedescendant`, `listbox` z grupami), strzałki zmieniają
  wiersz cyklicznie, Enter otwiera wiersz (bez wiersza wysyła frazę), Escape zamyka samą listę, kliknięcie poza
  formularzem ją zamyka; liczba podpowiedzi i błąd w `role="status"` (`aria-live="polite"`). Fokus nie opuszcza pola.

## Strony informacyjne, 404 i błąd

- Wszystkie w layoucie sklepu, z `PageHero` (karta 24 px, odstęp `clamp(1.5rem, 0.75rem + 2.4vw, 3rem)`: okruszki,
  etykieta z ikoną 20 px 40 px niżej, h1 600 bez ograniczenia szerokości, lead do 40rem) i treścią w karcie `p-panel`
  (`LegalPage`, sekcje 20/600, tekst 16/1,7), z jednym h1. Treść (tytuł, lead, sekcje) czyta sklep z API przy każdym żądaniu (`GET /api/v1/content/pages/{slug}`;
  bez ISR i cache Next; 404 API to 404 strony, inny błąd to błąd strony); akapity oddziela pusta linia, adresy
  `http(s)://` i e-maile są linkami (`rel="noopener"`), reszta jest tekstem, bez HTML-a (`InfoPageView`,
  `FormattedText`). `title` i `description` metadanych pochodzą z treści (lead albo pierwszy akapit). Ikony, etykiety i
  karty linków zostają w kodzie. Karty linków:
  promień 16, ikona 22 px, opis 15 px `muted`, trzy kolumny od `xl`.
- Trasy: `/kontakt`, `/dostawa-i-platnosci`, `/zwroty-i-reklamacje`, `/regulamin` (regulamin demo), `/o-demo`
  („O demo”, strona „o nas”), `/polityka-prywatnosci`. Treść jest zgodna z demo: zamówienia nie są realizowane,
  płatności symulowane, koszty i sposoby dostawy pokazuje kasa (bez wymyślonych cen i progów). Strona kontaktu ma karty linków (ikona w kółku, tytuł, opis, strzałka) do pozostałych stron.
- Nowe trasy w korzeniu są slugami zarezerwowanymi (`CategorySlug::RESERVED_AT_ROOT` w API) i wyjątkami listingu
  w VCL (`infra/varnish/default.vcl`, test VTC).
- 404 („Nie znaleźliśmy tej strony.”, „Wróć do sklepu” i „Wszystkie produkty”) i błąd katalogu („Nie udało się wczytać
  katalogu”, „Spróbuj ponownie”) w `PageHero`; 404 ma `noindex` (Next.js).

## Odstępstwa

Wszystkie odstępstwa z tabeli zaakceptował właściciel.

| Element | Wzorzec | Sklep | Powód |
|---|---|---|---|
| obramowania pól i pól wyboru | linia `border` (ok. 1,3:1) | linia `input` ≥ 3:1 | WCAG 1.4.11 |
| tekst `muted` na tle `product` i `soft` | jak na białym | ciemniejszy wariant, gdy kontrast < 4,5:1 | WCAG 1.4.3 |
| fokus | pierścień szablonu | globalny pierścień 2 px primary, także na nieaktywnych | WCAG 2.4.7, 2.4.11 |
| wybór dostawy w kasie | w podsumowaniu zamówienia | pierwsza sekcja formularza | funkcja: od metody zależą pola adresu, punktu odbioru i faktury, więc stoi przed nimi także na telefonie (CHECKOUT-DELIVERY) |
| ikony | Phosphor | lucide-react o podobnym kształcie | bez nowej zależności |
| koszyk w nagłówku | kwota koszyka | sam licznik | `/api/cart/summary` nie ma sumy; bez zmian API |
| porównanie, raty | są | brak | funkcji nie ma w sklepie |
| ulubione: serce na karcie produktu | brak w szablonie (jest tylko na kafelku) | okrągły przycisk 44 px w prawym górnym rogu zdjęcia, obok lupy powiększenia wzorca (odstęp 8 px), jak przycisk akcji kafla | funkcja: ulubione na stronie produktu (`docs/features/wishlist/spec.md`) |
| serce w nagłówku | `shop-action--wishlist`: 48 px, ikona 26 px, licznik z pierścieniem 2 px | 44 px (48 px od `lg`), ikona 22 px (24 px od `lg`), licznik jak w szablonie; poniżej 23 rem serce 36 px i odstępy 4 px | ikony i rozmiary nagłówka sklepu jak przy koszyku; 320 px bez przewijania w poziomie |
| widok „Wishlist” | sekcja strony konta | osobna strona „Ulubione” z siatką kafelków jak listing | dostępna także dla gościa; szablon ma ją tylko w koncie |
| awatar, tytuł, lokalizacja autora i „Pomocna” w opiniach | są | brak | API opinii nie ma tych danych (`docs/features/reviews/spec.md`) |
| formularz opinii klienta w zakładce „Opinie” | brak | „Twoja opinia” pod podsumowaniem ocen | funkcja: opinie klientów |
| newsletter, aplikacje, ikony płatności i społecznościowe w stopce | są | brak | funkcji nie ma; demo bez płatności |
| podpowiedzi w wyszukiwarce | brak (pole bez autouzupełniania) | combobox z kategoriami i produktami w stylu `.custom-pop`, `.custom-depts-row`, `.custom-pick` | funkcja: podpowiedzi (#1213); klawiatura i ARIA wg WCAG 2.1.1, 4.1.2 |
| szyna „Podobne produkty” | Swiper z łagodnym przewijaniem | `scroll-snap` CSS, strzałki przewijają o 90% widoku (`behavior: smooth`, bez ruchu przy `prefers-reduced-motion`) | bez nowej zależności; przewijanie dotykiem, kółkiem i klawiaturą natywne |
| filtry marki i parametrów | grupa filtra z polem szukania i „Pokaż więcej” | grupa jak opcje, długa lista przewijana (`filter-scroll`) | API zwraca wartości z licznikami, nie ma wyszukiwania po wartościach |
| przełącznik widoku listingu (siatka/lista) | jest | sama siatka | funkcja poza zakresem |
| pasek górny | adres i godziny placówki | informacja o demo | sklep demo bez placówek |
| wybór wariantu na karcie | brak (przycisk koszyka) | „Wybierz wariant” rozwijane w karcie | produkty wielowariantowe |
| ostatnio oglądane, blog, opinie na stronie głównej | są | brak | brak danych i funkcji |
| kategoria nad nazwą na karcie produktu | jest | brak | lista produktów API nie ma kategorii; bez zmian API |
| wybór kategorii w polu wyszukiwania | jest | brak | wyszukiwarka nie filtruje po kategorii |
| zdjęcie w karcie nagłówka stron informacyjnych | jest | brak | sklep nie ma zdjęć obsługi klienta |
| szerokość tekstu regulaminu i polityki | pełna szerokość karty | do 48rem | czytelność długiego tekstu (wzorem WCAG 1.4.8, kryterium AAA) |
| wejście bloków (`data-anim="fade-up"`) | animacja 1,1 s po wejściu w widok (skrypt), z rozjaśnieniem | ruch o 32 px związany z przewijaniem (`animation-timeline: view()`), bez skryptu i bez rozjaśnienia | bez skryptu i bez ukrywania treści przed jego uruchomieniem (LCP); przewijanie zatrzymane w trakcie wejścia nie zostawia półprzezroczystego tekstu (WCAG 1.4.3) |
| slajd hero | karuzela promocji z kropkami | jeden slajd (odstęp 84 px u dołu jak wzorzec) | sklep ma jedną treść hero; bez nowej funkcji |
| linki działów w rzędzie nawigacji | od 1024 px | tylko gdy rząd ma na nie miejsce (od 69 rem, przyklejony od 62 rem) | przyklejony klaster konta i koszyka zasłaniał linki (we wzorcu też); progi dla obecnej liczby działów (7), więcej działów zawija się w swoim miejscu |
| „O demo” w przyklejonym nagłówku | wzorzec nie ma linku w tym miejscu | ukryte (`hidden`), gdy konto i koszyk zajmują koniec rzędu | funkcja: link „O demo” |
| sekcja działu w stopce telefonu | nazwa działu jest przyciskiem | przycisk i link „Wszystko z działu” na początku listy | funkcja: strona działu dostępna z telefonu |
| szuflada filtrów od `lg` | `aside` | ten sam `<dialog>` pokazany w stronie | jeden formularz filtrów na każdej szerokości |
| napis „Clear All” w stopce szuflady filtrów | „Clear All” | „Wyczyść” (czytnik ekranu: „Wyczyść wszystko”) | „Wyczyść wszystko” nie mieści się obok „Pokaż N produktów” na 375 px |
| kafel produktu po najechaniu | szybkie akcje i podmiana zdjęcia na drugie | samo powiększenie zdjęcia | funkcji nie ma w sklepie; lista nie ma drugiego zdjęcia |
| podkreślone linki w treści | bez podkreślenia | podkreślone | WCAG 1.4.1 (link odróżniony nie tylko kolorem) |
| szybki podgląd, ilość przy koszyku, zakładka „Dostawa” produktu, suwak ceny, ikony działów, strzałki karuzel | są | brak | funkcji nie ma w sklepie |
| usuwanie pozycji koszyka na telefonie | przycisk w rogu wiersza | w rzędzie ilości | cel dotyku 44 px bez nakładania na nazwę |
| pasek do darmowej dostawy, link do produktu, kupon i „Update cart” w koszyku | są | brak | koszyk nie zna progu przed wyborem dostawy; kod rabatowy jest w kasie |
| osobna sekcja adresu dostawy i wiersz „Subtotal” w kasie | są | adres jeden, dostawa w podsumowaniu, sumy netto/VAT/brutto z API | bez nowej funkcji; sumy liczy API |
| pozycje, data i oś czasu na potwierdzeniu | są | stan płatności i panel „Co dalej” | potwierdzenie nie czyta pozycji; płatność jest na tej stronie |
| awatar, imię, pulpit i inne sekcje konta | są | nawigacja: zamówienia, faktura, dane konta | funkcji nie ma; imię wymagałoby nowego żądania |
| kolumny działów w stopce | sześć od `lg`, trzy od `md` | siedem od `xl`, cztery od `md` | siedem działów w jednym rzędzie, bez samotnej kolumny w drugim |
| link „Przejdź do treści” | brak | pierwszy element strony, widoczny przy fokusie, prowadzi do treści (`#tresc`) | WCAG 2.4.1 |
| przycisk „Do koszyka” przed wyborem wariantu | nieaktywny bez opisu | `aria-disabled` z podpowiedzią „Wybierz kolor i rozmiar.” (osie z API) pod nim, opisującą przycisk | WCAG 3.3.2: kupujący wie, czemu przycisk nie działa |
| nazwa na kafelku produktu | jedna linia | najwyżej dwie linie, wysokość dwóch linii na każdym kafelku | długie nazwy produktów; ceny kafli w jednym rzędzie |
| strona symulatora płatności (API) | brak w szablonie | znak, kolory i krój sklepu na tokenach palety | demo bez prawdziwego operatora; strona nie wygląda na obcą |
| miniatury pozycji w zamówieniach i szczegółach | są | brak | API zamówień nie zwraca zdjęć |
| „Track” w wierszu zamówienia | jest | „Szczegóły” | status i przesyłka są na stronie szczegółów |
| formularz wyszukiwania zamówienia i opisy osi czasu na stronie statusu | są | brak; daty w postępie zamówienia | gość wchodzi linkiem z tokenem; API nie ma opisów zdarzeń |
| strona logowania | brak we wzorcu | panel formularza „Find your order” na tle strony | najbliższy ekran wzorca |
| pigułka „Promocja” na zdjęciu strony produktu | jest | przy cenie | galeria nie zna oferty; promocja dotyczy wariantu |
| podpowiedzi „Popularne” w wyszukiwarce telefonu, kafel „plus” strony głównej, naklejki i liczniki działów | są | brak | brak danych i funkcji |

## Zgłoszenia #777 w części 1

| Zgłoszenie | Rozstrzygnięcie |
|---|---|
| #201 | naprawione: stały `role="status"` z liczbą wyników |
| #202 | naprawione: panel działów zamyka wyjście fokusem i wybór innego działu |
| #368 | naprawione: przyciski karty 44 px |
| #369 | naprawione: nagłówek telefonu z ikonami, konto w menu |
| #370 | naprawione: panele menu i wyszukiwarki wzajemnie wyłączne |
| #371 | naprawione: znacznik wysłania kasowany przy nawigacji pod inny adres |
| #372 | naprawione: strzałki bez przechwytywania gestu, zdjęcie po zmianie szerokości |
| #422 | naprawione: link pustego wyniku w stylu linku akcentu |
| #631 | naprawione: stopka z zawijaniem nazw |
| #849 | sprawdzone w nowej wyszukiwarce (opis w PR) |
| #850 | naprawione: zwarty wybór wariantu |
| #851 | naprawione: nazwy działów zawijają się w rzędzie nawigacji |
| #860 | naprawione: wygląd nieaktywny bez `opacity` |
| #630 | poza sklepem (panel), zostaje otwarte |

## Zgłoszenia #777 w części 2

| Zgłoszenie | Rozstrzygnięcie |
|---|---|
| #262 | naprawione: fokus na pierwszym nowym zamówieniu po „Pokaż więcej” i „Spróbuj ponownie” |
| #345 | naprawione: puste pola kasy z komunikatami brakującego wyboru |
| #848 | naprawione: `/konto/*` bez kont klientów to 404 |
| #861 | naprawione: „Zapłać” z `aria-disabled`, fokus zostaje |
| #879 | naprawione: fokus przenoszony w `useLayoutEffect` (ten sam wzorzec w koszyku, kasie, potwierdzeniu, danych do faktury i kafelku) |
| #901 | naprawione: długie nazwy i warianty zawijają się przy 320 px |
| #902 | punkty 1–4 (wygląd i komunikaty) naprawione; punkty 3, 5–7 dalej w `docs/features/kasa-fixes/spec.md` |
| #1368 | naprawione w części 1 (#1367): `visual-foundation.spec.ts` zgodny z nowym nagłówkiem |
| #865, #887 | `docs/features/kasa-fixes/spec.md` |

## Weryfikacja

- Zrzuty każdego ekranu z tabeli „Ekrany” na 1440, 768 i 375 px obok zrzutu wzorca przy tej samej szerokości,
  z otwartym panelem działów, menu i wyszukiwarką telefonu; reflow 320 px.
- Brak poziomego przewijania; cele dotyku ≥ 24 px (kontrolki główne 44 px); axe bez naruszeń (`checkA11y` w E2E; strony konta i status zamówienia: `e2e/tests/account-a11y.spec.ts`);
  klawiatura w nagłówku, menu, filtrach, galerii; kolejność fokusu (`e2e/support/focus-order.ts`).
- `make -C apps/store check test`, E2E zmienionych ekranów, `make varnish-test`, test slugów zarezerwowanych w API.
