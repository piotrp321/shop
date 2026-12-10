# STORE-DESIGN: wygląd sklepu (wzorzec Framo, Megastore 1)

Sklep (`apps/store`) odtwarza wygląd szablonu **Framo, wariant Megastore 1** (`docs/adr/ui-reference-templates.md`):
typografię, kolory, odstępy, proporcje, karty produktów, nawigację i wersję mobilną. Wygląd jest zbudowany na naszych
tokenach (`apps/store/src/styles/tokens.css`) i komponentach (Tailwind CSS 4, shadcn/ui, lucide-react), bez plików,
kodu i zależności szablonu. Adresy, odczyty danych, API i logika sklepu się nie zmieniają; wyjątkiem są nowe strony
informacyjne (statyczna treść w repozytorium).

Issues: #777 (część 1: powłoka i katalog). Część 2 (koszyk, kasa, potwierdzenie, konto, status zamówienia gościa,
ekrany logowania realmu `shop`) jest osobną gałęzią epiku; do tego czasu te ekrany używają nowych tokenów i wspólnych
komponentów bez zmiany układu.

## Zasady

- Miarą jest zgodność z ekranem wzorca na zrzutach (1440, 768 i 375 px): układ, rozmiary, kolory, promienie, cienie
  i odstępy. Ekran sklepu, którego wzorzec nie ma, odtwarza najbliższy ekran wzorca (tabela „Ekrany”).
- Odstępstwo tylko z powodu WCAG 2.2 AA albo funkcji, zapisane w tabeli „Odstępstwa”.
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

## Tokeny i typografia

- **Kolory** (motyw „Mart” wzorca):
  - `primary` #2453c4 (przycisk główny, linki akcentu, aktywny dział), `primary-hover` jaśniejszy o 0,06 L, biały tekst;
  - tekst `foreground` #142038, `text-soft` oklch(0.48 0.0188 262.76) i `muted-foreground` oklch(0.5 0.0188 262.76);
  - tła: strona `background` oklch(0.975 0.0041 258.6), `soft` oklch(0.952 0.0064 258.6) (pasek górny, pola),
    `muted` oklch(0.928 0.0073 258.6), `card` biały, tło zdjęcia produktu `product` (mieszanka #e9edf3 45% z białym);
  - linie: `border` oklch(0.885 0.0073 258.6), `border-soft` oklch(0.925 0.0064 258.6), obrys kart `line` (granat 8%);
  - `badge-sale` oklch(0.767 0.138 80.9) z tekstem oklch(0.256 0 0), `accent` bursztyn #e0a93b;
  - `destructive` #c81e1e (czerwień szablonu #dc2626 przyciemniona: na tle strony miała kontrast poniżej 4,5:1), `success` #16a34a (tekst dostępności w ciemniejszych odcieniach o kontraście 4,5:1).
- **Cienie:** karta `0 0 0 1px line, 0 12px 32px -22px` granat 16%; warstwa (panel menu, szuflada)
  `0 0 0 1px line, 0 28px 56px -28px` granat 26%.
- **Promienie:** 3, 6, 10, 16, 24, 32 px (`xs`–`2xl`); przyciski 8 px, pola i przyciski nagłówka 10 px, karty 24 px,
  zdjęcie w karcie 16 px, pigułki pełne.
- **Krój:** Inter (SIL OFL) z osiami `wght` i `opsz` (optyczny rozmiar dobiera przeglądarka, jak we wzorcu), pliki
  `latin` i `latin-ext` Fontsource `@fontsource-variable/inter` 5.3.1 w `src/styles/fonts/`, `next/font/local`,
  wpis w `THIRD_PARTY_NOTICES.md`. Treść 16 px, interlinia 1,6, tracking −0,01em; nagłówki 600, tracking −0,03em.
- **Skala:** 11 (etykiety wielkimi literami, 0,1em), 13 (pasek górny), 14 (okruszki, opcje filtrów), 15 (linki
  nawigacji, przyciski, nazwy produktów), 16, 17 (lead), 20, 24, 28, 36 (h2 sekcji) px; h1 listingu
  `clamp(2rem, 1.3rem + 1.6vw, 3rem)`, h1 strony produktu i hero ok. 34–37 px.
- **Kontener:** `container-page`: marginesy 20 px, od `md` 2,4rem, od `lg` 40 px; maksymalna szerokość 768 px od `md`,
  1024 px od `lg` i 1600 px od 1280 px (`clamp(1600px, 91.7vw, 1760px)` jak wzorzec).
- **Fokus:** globalna reguła `:focus-visible` (2 px `primary` z odstępem 2 px, kontrast ≥ 3:1 na każdym tle). Kontrolka
  nieaktywna (`disabled`, `aria-disabled`) jest wyszarzona kolorami tła i tekstu, nigdy `opacity` na całym elemencie,
  więc jej pierścień fokusu ma pełny kontrast (#860).

## Wspólne komponenty

- `Button` (shadcn): `default` (primary, 44 px, promień 8 px), `outline`, `outline-primary`, `secondary` (tło `soft`), `ghost`, `destructive`, `link`;
  `lg` 56 px z odstępem 14×32 px; `icon` okrągły 44 px.
- `Surface` (`src/components/Surface.tsx`): biała karta, promień 24 px, cień karty; warianty odstępu.
- `SectionHead`: etykieta z ikoną (15/500, `text-soft`), h2 36 px i link „… →” po prawej.
- `PageHero`: karta nagłówka strony informacyjnej, 404 i błędu: okruszki, etykieta, h1, lead, akcje.
- `Badge` `sale`: pigułka bursztynowa („Promocja”).

## Nagłówek

Od 1024 px (`lg`) trzy rzędy jak wzorzec; poniżej jeden rząd z ikonami.

- **Pasek górny** (34 px, tło `soft`, 13 px, od `lg`): po lewej informacja demo („Sklep demonstracyjny: płatności są
  symulowane”), po prawej linki „Dostawa i płatności”, „Zwroty i reklamacje”, „Kontakt”.
- **Rząd główny** (84 px): znak „Worf” (`LogoMark` 40 px i słowo 24/700), pole wyszukiwania na środku (białe, promień
  10, przycisk 52×40 primary z lupą), konto (48 px: „Zaloguj się” albo „Moje zamówienia” i „Wyloguj”), koszyk jako
  przycisk primary 48 px z ikoną, licznikiem i słowem „Koszyk”.
- **Rząd nawigacji** (56 px): przycisk „Wszystkie działy” (primary 280×44, promień 10, ikona listy) otwiera panel
  działów: lista działów po lewej (wiersze 42 px), po prawej kategorie 2. i 3. poziomu działu wskazanego najechaniem
  albo fokusem, link „Wszystko z działu”. Obok, od `xl`, linki działów (15/500, `text-soft`; dział bieżącej strony 600 z kreską
  primary; przy 1024 px zawijały się w drugi rząd), po prawej link „O demo”. Długie nazwy zawijają się w swoim miejscu i nie nachodzą na sąsiadów (#851).
- **Telefon i tablet** (< 1024 px, 68 px): znak, przycisk wyszukiwarki (otwiera formularz w panelu pod nagłówkiem,
  fokus w polu), koszyk (primary 50×44 z licznikiem), przycisk menu (44 px, okrągły). Menu to szuflada z lewej:
  działy z rozwijanymi kategoriami 2. i 3. poziomu, linki konta, linki informacyjne. Nic nie nachodzi na siebie od
  320 px, także po zalogowaniu (#369).
- **Zachowanie:** HTML nie zależy od sesji (licznik i konto ładuje przeglądarka, jak dotąd). Linki działów są w HTML
  także przy zamkniętych panelach; poziomy 2 i 3 ładuje pierwsze otwarcie (`GET /api/menu`) ze stanem
  „Wczytywanie kategorii…”, błędem „Nie udało się wczytać kategorii.” i „Spróbuj ponownie” w `aria-live`. Panele są
  wzajemnie wyłączne (otwarcie jednego zamyka drugi w obu kierunkach, #370); Escape, kliknięcie poza panelem
  i wyjście fokusem zamykają panel, Escape oddaje fokus wyzwalaczowi. Formularz wyszukiwania jest w HTML raz;
  znacznik wysłania kasuje nawigacja pod inny adres (#371). Kolejność w dokumencie jest kolejnością wizualną.

## Stopka

Biała (tło `card`, linia u góry), jak wzorzec:

- blok „Wszystkie działy”: działy z nagłówkiem i do pięciu podkategorii, sześć kolumn od `lg` (dane z drzewa layoutu,
  bez dodatkowego żądania);
- rząd: znak i opis sklepu demo; kolumny „Obsługa klienta” (Kontakt, Dostawa i płatności, Zwroty i reklamacje, Moje
  zamówienia) i „Informacje” (O demo, Regulamin, Polityka prywatności);
- pasek dolny: „© <rok> Worf · Zdjęcia: Unsplash”.
- Na telefonie działy są w dwóch kolumnach bez podkategorii (dział prowadzi do swojej strony), kolumny obsługi
  i informacji pod znakiem; długie nazwy zawijają się bez poziomego przewijania (#631).
  Nawigacja „Informacje” jest także przy błędzie drzewa (legal-content L4).

## Strona główna `/` (stan domyślny)

- **Tablica** (od `xl` siatka 280 | 1fr | 304, od `lg` bez listy działów 1fr | 304, bo przy 1024 px trzy kolumny
  ucinały slajd; odstęp 20, wysokość 520): lista działów (karta `Surface`, wiersze
  42 px z ikoną strzałki), slajd hero (karta 24 px, chłodne szare tło `hero` ze światłem radialnym, zdjęcie hero
  w pionowej ramce; etykieta, h1 37 px, tekst 17 px, przycisk `lg` do działu i link „Wszystkie produkty →”), dwa
  kafle boczne (linki do działów ze zdjęciem). Na telefonie slajd, potem kafle; lista działów jest w menu.
- **Działy w kółkach:** rząd okrągłych zdjęć działów z nazwami (przewijany poziomo na telefonie).
- **Karty działów:** `SectionHead` „Działy”, karty (3 kolumny) z nazwą, zdjęciem i trzema podkategoriami.
- **Wszystkie produkty:** listing (jak niżej) z `SectionHead` zamiast h1.
- Treść jest statyczna w `src/home/home-content.ts`; teksty i dział hero bez CMS. Nagłówki: h1 slajdu, h2 sekcji, h3
  produktów; priorytet ładowania ma tylko zdjęcie hero. W innym stanie `/` to sam listing z h1 „Wszystkie produkty”.

### Zdjęcia strony głównej

- Lista `src/home/marketing-images.ts` (źródło z `apps/api/fixtures/images/`, kadr, `alt`, szerokości, budżet) jest
  jedynym miejscem rozmiarów; skrypt `scripts/marketing-images.mjs` (kontener `store`, `sharp` z Next.js) generuje
  WebP w `src/home/images/` i `images.generated.ts` (commitowane, test zgodności z listą). Skrypt sprawdza wszystko
  przed zapisem; błąd to komunikat na stderr i kod różny od 0.
- Hero: jeden kadr pionowy 4:5 w trzech szerokościach (`srcset`, `sizes`), `fetchpriority="high"`. Zdjęcia działów:
  `loading="lazy"`, `alt=""` (nazwa jest tekstem linku).

## Listing

- Okruszki (14 px, `text-soft`, separator `›`), nagłówek: h1 po lewej, liczba produktów jako lead po prawej.
- Od `lg` kolumna filtrów 264 px i siatka, odstęp 56 px. Filtry w karcie `Surface` (24 px wewnątrz): grupy
  `<details open>` z nagłówkiem 11 px wielkimi literami i ikoną minus/plus, opcje 14 px z licznikami w pigułkach,
  cena w dwóch polach. Na telefonie przycisk „Filtry” (outline primary) rozwija ten sam formularz nad
  wynikami. Bez JavaScriptu formularz jest widoczny i ma przycisk wysłania.
- Pasek narzędzi: karta 16 px (odstęp 12/12/12/20): „Wyniki 1–24 z N” w stałym `role="status"` (ogłaszany po zmianie
  filtra, #201), aktywne filtry jako pigułki i sortowanie (pole `soft`, 44 px).
- Siatka: 4 kolumny od `lg`, 3 od `sm`, 2 na telefonie; odstęp 48×24 px (telefon 16×16).
- Pusty wynik: karta z komunikatem, „Wyczyść filtry” i link „Zobacz wszystkie produkty” w stylu linku akcentu (#422).
- Paginacja: przyciski poprzednia/następna i „Strona X z Y” w stylu wzorca.

## Karta produktu na liście

- Biała karta, promień 24, odstęp 8/8/20, cień karty; zdjęcie 1:1 w ramce 16 px na tle `product`, pigułka
  „Promocja” w lewym górnym rogu (dotyczy ceny „od”; po wyborze wariantu znika, a wariant w promocji ma pigułkę przy
  swojej cenie), zdjęcie niedostępnego produktu wyblakłe.
- Treść (16 12 0, odstęp 6): nazwa 15/500 (link na całą kartę), cena 15/600
  („od X zł” przy różnych cenach), linia Omnibus, dostępność.
- Akcja: „Do koszyka” (jeden wariant) albo „Wybierz wariant” na dole karty, 44 px (#368). Wybór wariantu otwiera się
  w karcie jako zwarta lista pigułek z przewijaniem do 4 rzędów, bez rozciągania sąsiednich kart (#850).

## Strona produktu

- Okruszki; od `lg` dwie kolumny: galeria (miniatury pionowo po lewej, zdjęcie główne 1:1 w karcie 24 px na tle
  `product`, przyciski poprzednie/następne i „Powiększ”), dane (etykieta marki w primary, h1 ok. 34 px, krótki opis,
  cena 28/700, „Promocja” i Omnibus, dostępność, warianty jako pigułki (wybrana wypełniona kolorem tekstu), przycisk
  „Do koszyka” 52 px, kod i EAN). Pod spodem karty „Opis” i „Parametry”.
- Na telefonie galeria z miniaturami pod zdjęciem; strzałki nie przechwytują gestu na ekranie dotykowym, a zmiana
  szerokości okna zostawia bieżące zdjęcie (#372).
- Powiększenie zdjęcia (`zoomImages` z API, rozmiar `zoom`: `fit`, szerokości 1280, 1920, 2560) w oknie na cały ekran.

## Strony informacyjne, 404 i błąd

- Wszystkie w layoucie sklepu, z `PageHero` (karta 24 px: okruszki, etykieta, h1, lead) i treścią w kartach `Surface`
  (`LegalPage`), z jednym h1, treścią w `src/legal/`, bez odczytu API.
- Trasy: `/kontakt`, `/dostawa-i-platnosci`, `/zwroty-i-reklamacje`, `/regulamin` (regulamin demo), `/o-demo`
  („O demo”, strona „o nas”), `/polityka-prywatnosci`. Treść jest zgodna z demo: zamówienia nie są realizowane,
  płatności symulowane, koszty i sposoby dostawy pokazuje kasa (bez wymyślonych cen i progów), kontakt z
  `src/legal/operator.ts`. Strona kontaktu ma karty linków (ikona w kółku, tytuł, opis, strzałka) do pozostałych stron.
- Nowe trasy w korzeniu są slugami zarezerwowanymi (`CategorySlug::RESERVED_AT_ROOT` w API) i wyjątkami listingu
  w VCL (`infra/varnish/default.vcl`, test VTC).
- 404 („Nie znaleźliśmy tej strony.”, „Wróć do sklepu” i „Wszystkie produkty”) i błąd katalogu („Nie udało się wczytać
  katalogu”, „Spróbuj ponownie”) w `PageHero`; 404 ma `noindex` (Next.js).

## Odstępstwa

| Element | Wzorzec | Sklep | Powód |
|---|---|---|---|
| obramowania pól i pól wyboru | linia `border` (ok. 1,3:1) | linia `input` ≥ 3:1 | WCAG 1.4.11 |
| tekst `muted` na tle `product` i `soft` | jak na białym | ciemniejszy wariant, gdy kontrast < 4,5:1 | WCAG 1.4.3 |
| fokus | pierścień szablonu | globalny pierścień 2 px primary, także na nieaktywnych | WCAG 2.4.7, 2.4.11 |
| ikony | Phosphor | lucide-react o podobnym kształcie | bez nowej zależności |
| koszyk w nagłówku | kwota koszyka | sam licznik | `/api/cart/summary` nie ma sumy; bez zmian API |
| oceny, opinie, ulubione, porównanie, raty | są | brak | funkcji nie ma w sklepie |
| newsletter, aplikacje, ikony płatności i społecznościowe w stopce | są | brak | funkcji nie ma; demo bez płatności |
| przełącznik widoku listingu (siatka/lista) | jest | sama siatka | funkcja poza zakresem |
| pasek górny | adres i godziny placówki | informacja o demo | sklep demo bez placówek |
| wybór wariantu na karcie | brak (przycisk koszyka) | „Wybierz wariant” rozwijane w karcie | produkty wielowariantowe |
| ostatnio oglądane, blog, opinie na stronie głównej | są | brak | brak danych i funkcji |
| kategoria nad nazwą na karcie produktu | jest | brak | lista produktów API nie ma kategorii; bez zmian API |
| wybór kategorii w polu wyszukiwania | jest | brak | wyszukiwarka nie filtruje po kategorii |
| filtry na telefonie | szuflada z lewej | formularz rozwijany nad wynikami | ten sam formularz bez JavaScriptu; bez drugiego mechanizmu |
| zdjęcie w karcie nagłówka stron informacyjnych | jest | brak | sklep nie ma zdjęć obsługi klienta |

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

Zgłoszenia koszyka, kasy i konta (#262, #345, #848, #861, #865, #879, #887, #901, #902) należą do części 2.

## Weryfikacja

- Zrzuty każdego ekranu z tabeli „Ekrany” na 1440, 768 i 375 px obok zrzutu wzorca; reflow 320 px.
- Brak poziomego przewijania; cele dotyku ≥ 24 px (kontrolki główne 44 px); axe bez naruszeń (`checkA11y` w E2E);
  klawiatura w nagłówku, menu, filtrach, galerii; kolejność fokusu (`e2e/support/focus-order.ts`).
- `make -C apps/store check test`, E2E zmienionych ekranów, `make varnish-test`, test slugów zarezerwowanych w API.
