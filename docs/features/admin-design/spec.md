# ADMIN-DESIGN: profesjonalny wygląd panelu, powłoka i standardy list i formularzy

Panel `apps/admin` ma wygląd narzędzia marki Worf według wzorca wyglądu wybranego przez właściciela, zbudowany na Tailwind CSS 4
i shadcn-vue (ten sam rodzaj komponentów co sklep) i ma jeden standard powłoki, listy, formularza
i okna potwierdzenia. Opisuje fundament, powłokę, standardy oraz pulpit, „Stan systemu” i produkty na nich; ceny, stany, promocje, kody
rabatowe i zamówienia na tych standardach opisuje `docs/features/admin-screens/spec.md`. Standardy z tej specyfikacji
obowiązują w całym panelu. Panel pokazuje
wyłącznie dane, które API już zwraca (API i wygenerowany klient się nie zmieniły). Funkcje wymagające API
(KPI sprzedaży, liczniki, kategorie, klienci, akcje masowe, wyszukiwarka globalna) są w ADMIN-FEATURES (#461).

Issues: #460, #250, #251
Zakres: `apps/admin`, `infra/docker-compose.yml`, `infra/k8s/charts/shop/templates/admin.yaml`, `infra/k8s/smoke/checks.py`, `infra/k8s/tests/test_workloads.py`, `e2e/support/catalog-admin.ts`, `e2e/support/panel-orders.ts`, `e2e/support/staff-login.ts`, `e2e/support/price-change.ts`, `e2e/support/promotions.ts`, `e2e/support/discount-codes.ts`, `e2e/tests/staff-dashboard.spec.ts`, `e2e/tests/stock-receipt.spec.ts`, `e2e/tests/catalog-admin.spec.ts`, `e2e/tests/order-management.spec.ts`, `e2e/tests/price-change.spec.ts`, `e2e/tests/promotions.spec.ts`, `e2e/tests/discount-codes.spec.ts`, `CLAUDE.md`, `README.md`, `docs/vision.md`, `docs/features/walking-skeleton/spec.md`, `docs/features/dashboard-data-freshness/spec.md`, `docs/features/catalog-admin/spec.md`, `docs/features/order-management/spec.md`, `.claude/skills/ui/SKILL.md`

## Cel i zakres

Cel: pracownik sklepu ma panel, który wygląda jak szablon Paces (skórka Minimal) i jest spójnym narzędziem Worf,
a standardy listy, formularza i okien są gotowe dla wszystkich ekranów. Panel nie musi spełniać WCAG
(`docs/adr/ui-reference-templates.md`): zachowuje obsługę klawiatury, etykiety kontrolek i widoczny fokus, a kolory
i kontrast bierze z wzorca. Kryterium: axe (reguły WCAG 2.0–2.2 A i AA bez `color-contrast`) nie zgłasza naruszeń na
ekranach panelu przy 1280 i 768 px.

W zakresie: fundament (pakiety, tokeny, krój, reguły ESLint, komponenty bazowe), powłoka panelu (wspólna dla
wszystkich ekranów), pulpit, nowy ekran „Stan systemu”, produkty (lista, nowy produkt, edycja ze zdjęciami
i wariantami), ekran problemu z logowaniem (`App.vue`) i powrotu z logowania (`AuthCallbackView`), standardy listy,
formularza i okien. Ekrany cen, stanów, promocji, kodów rabatowych i zamówień stoją na tych standardach
(`docs/features/admin-screens/spec.md`).

Użytkownicy i uprawnienia: klucze uprawnień z `GET /api/v1/admin/me` (`docs/features/staff-rbac/spec.md`); panel
tylko ukrywa elementy, uprawnienia egzekwuje API. Wszystkie liczby (ceny, sumy, liczniki, statusy, poziomy) liczy API.

## Wzorzec wyglądu

Wzorcem jest szablon Paces, skórka Minimal, w wariancie jasnym z ciemnym sidebarem i w wariancie ciemnym
(`docs/adr/ui-reference-templates.md`). Wartości pochodzą z CSS i computed styles wzorca przy 1440 px. Nie kopiujemy
kodu, stylów, ikon ani grafik szablonu: komponenty są nasze (shadcn-vue), z wartości z tabeli tokenów.

Układ ekranu przy szerokości od 1024 px:

- **Sidebar** po lewej, 244 px, ciemny granat, na całą wysokość. U góry (pas 64 px, odstęp 24 px od lewej) znak
  Worf: słowo „Worf” (jasne, 700, 26 px, ciasne odstępy liter) poprzedzone znakiem logo (trzy rosnące słupki ze
  skośnymi szczytami, 22 px wysokości; na sidebarze biało-błękitny, na jasnym tle niebiesko-granatowy, jak favicon `public/favicon.svg`), a po
  prawej okrągły przycisk zwijania (kółko z obwódką, z kropką w środku, gdy sidebar jest rozwinięty na stałe). Pod znakiem
  menu z wcięciem 10 px, w grupach z nagłówkami sekcji (wielkie litery, 9,8 px, 700, rozstrzelenie 0,1 em, odstęp
  8/14 px, kolor pozycji). Pozycje co 5 px; pozycja: ikona Lucide 18 px, odstęp 10 px, etykieta 14 px 500 o wysokości
  linii 1,25, odstęp 8/12 px, promień 5 px (wysokość 34 px); bieżąca pozycja najwyższego poziomu i rozwinięta grupa mają
  jaśniejsze granatowe tło i jasny tekst, pod kursorem tekst jaśnieje (`sidebar-hover`). Strzałka grupy 14 px.
  Podpozycje 14 px 400 z odstępem 7/10 px, wcięte o 30 px, bez tła; bieżąca ma jaśniejszy tekst 500 (`sidebar-hover`).
  Katalog nie ma trzeciego poziomu: „Produkty” to jedna pozycja, a dodanie produktu jest przyciskiem listy.
- **Sidebar zwinięty** (przycisk zwijania; wybór zapamiętany w przeglądarce, `localStorage`): pas 75 px z samymi
  ikonami (o 15% większymi), bez nagłówków sekcji, etykiet, strzałek i podpozycji; zamiast znaku sam znak logo (słupki). Kursor
  albo fokus klawiatury w sidebarze rozwija go na pełną szerokość nad treścią (treść się nie przesuwa), więc każda
  pozycja i przycisk zwijania są dostępne myszą i klawiaturą. Ponowne kliknięcie przycisku przypina sidebar
  rozwinięty.
- **Topbar** (`topbar`: w jasnym motywie kolor tła aplikacji, w ciemnym `#252630`), 65 px, przyklejony; na górze
  strony płaski, po przewinięciu z cienkim cieniem `shadow-topbar` (0 1px 2px). Od lewej: okrągły granatowy przycisk
  „Menu” z ikoną (tylko poniżej 1024 px), wyszukiwarka (zaokrąglone pole 37 px, 230 px szerokości, ikona lupy 18 px
  w kolorze `topbar-item` z przezroczystością 50%, tło `search`, ramka `search-border` bez zmiany pod kursorem,
  placeholder w kolorze `topbar-item` 50%, fokus klawiatury przyciemnia ramkę jak w polach formularza). Po prawej, co
  10 px, okrągłe przyciski 32 px z ikoną 22 px w kolorze `topbar-item` (granat `interface` pod kursorem): powiadomienia
  (dzwonek z czerwonym licznikiem, menu według `docs/features/staff-profile/spec.md`), motyw (ikona
  bieżącego wyboru: słońce, księżyc albo słońce z księżycem; menu „Jasny”, „Ciemny”, „Systemowy” z ikonami, wybrana
  pozycja na tle `accent`), pełny ekran (od 768 px, tylko gdy przeglądarka go obsługuje; ikona zmienia się na
  „zmniejsz”, `aria-pressed`) i „Sklep” (otwiera sklep w nowej karcie). Dalej pionowa linia 18 px i konto pracownika
  (odstęp 12 px): awatar 32 px (własne zdjęcie albo domyślna sylwetka), imię i nazwisko (bez niego login) 13 px 500
  i polska rola 13 px pod spodem, strzałka 14 px, wszystko w kolorze `topbar-item`. Menu konta: nagłówek „Witaj
  ponownie!” (13 px 500), „Profil” (500) z ikoną, linia, „Wyloguj” (500) z ikoną. Menu wyskakujące mają promień 10 px, ramkę `input-border`, cień `shadow-md` (0 1px 4px), odstęp 4 px;
  pozycje 14 px z odstępem 6/15 px, promień 5 px, ikona 16 px, tło `accent` pod kursorem i przy fokusie. Bez
  elementów demonstracyjnych wzorca (mega menu, aplikacje, wiadomości, język, ustawienia wyglądu).
- **Nagłówek strony** w treści: szary pasek (w ciemnym motywie bez tła, jak we wzorcu) z promieniem 10 px i odstępem 8/12 px, w nim tytuł H1 (16 px, 700,
  kolor tekstu `foreground`) po lewej i okruszki po prawej (`Pulpit › Katalog › Produkty`): 14 px 400 w kolorze
  `foreground`, linki granatowe pod kursorem, separator: strzałka w prawo 14 px, odstęp 5 px, bieżąca pozycja bez
  linku w kolorze `muted-foreground`.
- **Treść** na jasnoszarym tle, marginesy 16 px, odstęp 12 px między kartami i kolumnami (jedna wartość na całym
  panelu); elementy w białych kartach z promieniem 10 px, bez cienia i bez obramowania. Nagłówek karty: tytuł 16 px
  600, opcjonalny opis 13 px wyciszony pod nim i akcje karty po prawej, odstęp 20 px w poziomie i 15 px w pionie,
  przerywana jasna linia pod nagłówkiem; treść karty z odstępem 20 px. Karta listy: pasek narzędzi u góry (oddzielony
  przerywaną linią), tabela, stopka z zakresem i pagerem.
- **Pasek narzędzi listy** w jednym rzędzie od 1024 px; na węższym ekranie zawija się, a poniżej 768 px każda
  kontrolka zajmuje własny wiersz na całą szerokość (przycisk główny na górze albo na dole paska, jak we wzorcu); lista produktów (wariant `paces`): w pierwszym rzędzie wyszukiwarka i akcje, pod nimi na całą szerokość „Filtruj:” z filtrami, „Sortuj” i rozmiarem strony, a poniżej 768 px filtry w dwóch kolumnach: wyszukiwarka z ikoną lupy, filtry jako
  listy wyboru z nazwą filtra w środku („Status: Wszystkie”, nazwa jest widoczną etykietą kontrolki), rozmiar strony,
  „Sortuj” i eksport, przycisk główny listy po prawej. Bez etykiet nad polami i bez stałych podpowiedzi pod
  wyszukiwarką (reguła wyszukiwania jest w opisie dostępnym pola i pojawia się, gdy fraza jej nie spełnia). Wyjątek
  (odstępstwo zaakceptowane przez właściciela): lista, która szuka dopiero po Enterze (zamówienia, klienci, faktury,
  zgłoszenia, pracownicy, członkowie roli; `ListToolbar` `searchOnEnter`), pokazuje pod polem „Enter wyszukuje.”, bo
  bez tego wpisana fraza wygląda na zignorowaną; placeholder zamówień „Nr, e-mail lub nazwisko” mieści się w polu.
- **Pager**: kwadratowe przyciski 30 px z promieniem 10 px i ramką `input-border` (poprzednia, następna) i bieżący
  numer strony (14 px, 400) w kwadracie wypełnionym granatem.
- **Kafel KPI**: tytuł (16 px, 600) z ikoną linku w prawym górnym rogu (gdy kafel jest linkiem), ikona w pastelowym
  kółku 46 px, liczba (26 px, 700, cyfry tabelaryczne), opcjonalna etykieta zmiany (pastelowa: zielona wzrost,
  czerwona spadek) i stopka: kolorowa kropka 10 px, etykieta i wartość.
- **Tabela** (`DataTable`, jak tabela zamówień wzorca z `thead-sm`): nagłówki wielkimi literami (11 px, 700, bez
  rozstrzelenia, odstęp 8 px, 18 px przy krawędziach karty) na tle `table-head`, wiersze 14 px z poziomymi liniami
  (komórki 12 px w pionie, 10 px w poziomie, 18 px przy krawędziach karty), wiersz pod kursorem na tle
  `table-row-hover`, miniatura 42 px z promieniem 8 px, nazwa 14 px 500 (kolor `heading`) z drugą linią 13 px pod
  spodem, data w dwóch wierszach (`DateTimeCell`: dzień, pod nim godzina w `small` 0,85 em, 11,9 px, kolor
  `muted-foreground`), status jako pastelowa etykieta, akcje jako kwadratowe przyciski 30 px z ikoną i ramką
  `input-border` co 5 px; pusta wartość komórki to „—”.
- **Etykieta statusu** (`Badge`, `.badge` wzorca): 0,75 em otaczającego tekstu (10,5 px w komórce 14 px), 500,
  odstęp 0,15/0,5 em, promień 10 px, bez ramki (ramkę ma tylko wariant `outline`).
- **Stopka strony**: „© 2026 Worf · Panel administracyjny” (bieżący rok) i link „Sklep”, bez linii nad nią.
- **Przycisk główny**: granatowy z białym tekstem (ciemniejszy granat pod kursorem), 37 px, promień 10 px, etykieta
  500, ikona i etykieta. Pozostałe przyciski: ten sam granat dla akcji interfejsu (np. „Zapisz” w oknie), obrysowany
  ramką pól (drugorzędny; ramka ciemnieje pod kursorem), czerwony (niszczący, ciemniejszy pod kursorem) i czerwony
  obrys (`destructive-outline`: akcja cofająca obok głównej, pod kursorem wypełniony). Odstępstwo od wzorca (akcje
  szczegółów zamówienia i pasek formularza produktu: we wzorcu „Modify” jasny i „Delete” czerwony), zaakceptowane przez
  właściciela, bo codzienny krok procesu nie może być słabszy od anulowania: w szczegółach zamówienia następny krok
  („Oznacz jako wysłane”, „Oznacz jako dostarczone”) jest granatowy, „Anuluj zamówienie” czerwonym obrysem, pozostałe
  akcje szare; w formularzu produktu „Zapisz zmiany” albo „Zapisz szkic” jest przyciskiem głównym, a „Odrzuć zmiany”
  czerwonym obrysem.
  Tak samo przyciski „Dodaj …” list (we wzorcu czerwony „Add Product” i zielony „Add New Role”) są zawsze przyciskiem
  głównym, w pasku narzędzi po eksportach.
- **Pola formularza** (pole tekstowe, lista wyboru, pole wielowierszowe) jak `form-input` wzorca: 37 px (pole
  wielowierszowe od 64 px), promień 10 px, białe tło (`card`), ramka 1 px `input-border`, tekst 14 px, odstęp 12 px
  w poziomie, placeholder `muted-foreground`; pod kursorem i przy fokusie ramka ciemnieje (`input-border-hover`), bez
  pierścienia. Pole tylko do odczytu ma tło `muted`.
- **Formularz**: krótkie pola (np. kod, ilość, daty, e-mail i telefon) po dwa w rzędzie od 768 px, długie (nazwa,
  opis) na całą szerokość; etykieta 14 px 500 z odstępem 8 px nad polem.
- **Motyw ciemny** (wybór w topbarze, zapamiętany w przeglądarce, `localStorage` `worf-admin-theme`; „Systemowy” idzie
  za ustawieniem systemu): klasa `dark` na `<html>` podmienia tokeny na wartości Paces Dark (tabela niżej); układ
  i komponenty są te same. Strony logowania Keycloaka są zawsze jasne.
- **Pusty stan**: wyśrodkowany w karcie, ikona w pastelowym kółku, tekst i przycisk główny listy, gdy rola może
  tworzyć.

## Biblioteka komponentów i zależności

Decyzja właściciela (2026-11-12): panel używa Tailwind CSS 4 i komponentów shadcn-vue
(kod komponentów w repo, na prymitywach Reka UI) i ikon Lucide. TanStack Table (`@tanstack/vue-table`) nie ma
w panelu (D13): listy są stronicowane i sortowane w API (kolejność wybiera `Select` „Sortuj”), a ukrywanie kolumn
według priorytetu to klasy CSS, więc model tabeli nic nie daje. Uzasadnienie: ten sam
rodzaj komponentów i tokenów co sklep (`apps/store`: Tailwind 4 i shadcn/ui), pełna kontrola nad wyglądem
i dostępnością oraz brak ryzyka licencyjnego pakietów dawnej biblioteki (opis i powody: ADR
`docs/adr/admin-ui-library.md`).

Zależności interfejsu panelu (rozwiązane wersje i licencje: `docs/adr/admin-ui-library.md`):

| Pakiet | Rodzaj | Po co |
|---|---|---|
| `tailwindcss`, `@tailwindcss/vite` | dev | style i tokeny (Tailwind 4, wtyczka Vite) |
| `tw-animate-css` | dev | animacje okien i rozwijanych elementów komponentów shadcn-vue |
| `eslint-plugin-better-tailwindcss` | dev | reguła nieznanych klas jak w sklepie |
| `reka-ui` | runtime | prymitywy dostępnych komponentów (okna, menu, combobox, select, tooltip, szuflada) |
| `class-variance-authority`, `clsx`, `tailwind-merge` | runtime | warianty i łączenie klas komponentów shadcn-vue |
| `@vueuse/core` | runtime | pomocnicze funkcje, których używają komponenty shadcn-vue |
| `lucide-vue-next` | runtime | ikony |
| `vue-sonner` | runtime | komunikaty sukcesu (toast), komponent „Sonner” shadcn-vue |

Krój Hanken Grotesk jest w repo jako pliki WOFF2 (licencja SIL OFL 1.1, wpis w
`apps/admin/THIRD_PARTY_NOTICES.md`), nie jako pakiet npm. Każdy pakiet z tabeli w rozwiązanej wersji ma
licencję MIT, ISC albo Apache-2.0 (wersje i licencje w ADR). Komponenty shadcn-vue są skopiowane do
`apps/admin/src/components/ui/` (Button, Input, Label, Textarea, Select, Combobox, Switch, Checkbox, Dialog,
AlertDialog, Sheet, DropdownMenu, Tooltip, Badge, Card, Table, Skeleton, Alert, Sonner, Breadcrumb; CLI `shadcn-vue`
uruchamiane w kontenerze, `components.json` w `apps/admin`), więc są naszym kodem, który zmieniamy jak każdy inny.

Zasada panelu „własny komponent tylko, gdy biblioteka nie ma odpowiednika”: najpierw komponent shadcn-vue
z `src/components/ui/`, potem własny w `src/components/`.

Wybór biblioteki opisuje ADR `docs/adr/admin-ui-library.md` (kontekst, decyzja, uzasadnienie, konsekwencje, lista
pakietów i licencji). Style inline ustawiają komponenty Reka UI przy pozycjonowaniu okien i list, więc
`style-src` w `apps/admin/docker/security-headers.conf` dalej nie jest ograniczony (komentarz w tym pliku).

## Tokeny i typografia

Tokeny są w jednym pliku `apps/admin/src/styles/tokens.css`: surowa paleta w `@theme` pod `--palette-*` (przestrzeń,
której Tailwind nie zamienia na klasy), warstwa semantyczna w `:root` (tokeny z tabeli niżej i nazwy zmiennych
shadcn-vue, wszystkie wskazują paletę) i `@theme inline`, który zamienia ją na klasy (`bg-card`,
`text-muted-foreground`). Jak w sklepie, `@theme` zaczyna się od `--color-*: initial`, więc klasy domyślnej palety
Tailwinda (`bg-red-500`) nie istnieją, a `better-tailwindcss/no-unknown-classes` (punkt wejścia `tokens.css`) je zgłasza.
Kolor „na sztywno” poza `tokens.css` blokuje ESLint regułami, które widzą pliki `.vue`:

- `<script>` i pliki `.ts` (np. warianty `cva` komponentów): `no-restricted-syntax` sklepu na `Literal`
  i `TemplateElement` (wartości arbitralne `bg-[#…]`, `text-[rgb(…)]`, `bg-[oklch(…)]`, `color-mix`, nazwane kolory
  w nawiasach);
- klasy w `<template>`: `vue/no-restricted-class` z tymi samymi wzorcami;
- atrybut `style` w szablonie: `vue/no-restricted-static-attribute` (statyczny `style` zakazany; dynamiczny `:style`
  tylko z tokenami przez `var(--…)`, sprawdzane `vue/no-restricted-syntax`);
- bloki `<style>` w plikach `.vue` są zakazane (`vue/no-restricted-block`): style idą przez klasy Tailwinda
  i `tokens.css`.

Import pakietów dawnej biblioteki komponentów panelu (lista w ADR) blokuje `no-restricted-imports` w każdym pliku `src/`.

Test reguł (`tests/lint/color-rules.test.ts`) sprawdza identyfikator reguły i liczbę błędów dla każdej ścieżki i prób
obejścia (wielkie litery, `rgba`, `oklch`, `color-mix`, kolor nazwany, `style` statyczny), importów dawnej biblioteki
i tego, że reguły obejmują dowolny plik `src/` (także `src/main.ts`).

Reguły działają na każdym pliku `src/`: nie ma listy plików wyłączonych z nich. Wartości pochodzą z Paces Minimal
(jasny) i Paces Dark (ciemny, `.dark`), bez poprawek kontrastu. Token bez wartości ciemnej ma w obu motywach tę samą.

| Token semantyczny | Jasny | Ciemny | Użycie |
|---|---|---|---|
| `background` | `#f1f1f5` | `#17181e` | tło aplikacji i stopki |
| `card`, `popover` | `#ffffff` | `#1b1c22` | karty, okna, menu wyskakujące, tło pól |
| `topbar` | = `background` | `#252630` | tło topbaru |
| `topbar-item` | `#6c757d` | `#adb5bf` | ikony, wyszukiwarka i konto w topbarze |
| `search`, `search-border` | `#f7f8fd`, `#e8e9ef` | `#2d2e3c`, `#2d2e3c` | pole wyszukiwania w topbarze |
| `page-title` | `#e9e9ef` | przezroczysty | pasek tytułu strony (H1 i okruszki); w ciemnym motywie Paces nie ma tła paska |
| `table-head` | `#eef2f7` 25% | `#252630` 25% | tło nagłówka tabeli listy (`bg-light/25` wzorca) |
| `table-row-hover` | `#eef2f7` 45% | `#252630` 45% | wiersz tabeli listy pod kursorem (`table-hover` wzorca) |
| `muted` | `#f9fafc` | `#272832` | nagłówki pozostałych tabel, pole tylko do odczytu, tło miniatury |
| `accent` | `#f6f7fb` | `#272832` | pozycja menu wyskakującego pod kursorem i wybrana, podświetlenie kafla |
| `separator` | `#eceef2` | `#293036` | linie wierszy i kart |
| `foreground` | `#4c4c5c` | `#aab8c5` | tekst, H1, okruszki |
| `heading` | `#313a46` | `#dce0fb` | tytuły kart, nazwy w wierszach, liczby KPI |
| `muted-foreground` | `#9ba6b7` | `#8391a2` | tekst drugorzędny, podpowiedzi, placeholder, bieżąca pozycja okruszków |
| `input-border`, `input-border-hover` | `#e7e9eb`, `#a1a9b1` | `#293036`, `#a1a9b1` | ramka pól, przycisków obrysowanych i menu; ramka pod kursorem i przy fokusie |
| `interface` (`primary`) | `#4557a3` | — | linki, przyciski główne i akcji interfejsu, aktywna strona pagera |
| `interface-hover` | `#34417a` | — | stan najechania |
| `interface-soft` | `#e8eaf5` | granat 20% | tła pastelowe granatowe, domyślny awatar |
| `interface-foreground` | `#ffffff` | — | tekst przycisków głównych |
| `brand` | `#f68c36` | — | pomarańcz znaku Worf |
| `logo`, `logo-shade` | `#2453c4`, `#142038` | `#ffffff`, `#9db4f0` | znak logo na tle aplikacji |
| `logo-inverse`, `logo-inverse-shade` | `#ffffff`, `#9db4f0` | — | znak logo w sidebarze |
| `destructive`, `destructive-hover` | `#e5513e`, `#ac3d2f` | — | przycisk niszczący |
| `sidebar`, `sidebar-accent` | `#1b2e4a`, `#243754` | `#1e1f27`, `#22232c` | tło sidebaru; bieżąca pozycja i rozwinięta grupa |
| `sidebar-foreground`, `sidebar-section` | `#8495ab` | — | pozycje i nagłówki sekcji menu |
| `sidebar-hover` | `#bccee4` | — | pozycja pod kursorem, bieżąca podpozycja |
| `sidebar-active` | `#ced6df` | — | bieżąca pozycja najwyższego poziomu, słowo znaku |
| `status-success` | `#8abe9f` na 15% | — | „Opublikowany”, „Dostępny”, „Wysłane”, „Aktywna” |
| `status-warning` | `#ffaa40` na 15% | — | „Szkic”, „Ostatnie sztuki”, „Czeka na płatność”, „Zaplanowana” |
| `status-danger` | `#e5513e` na 15% | — | „Niedostępny”, „Anulowane”, „Po terminie”, błędy |
| `status-info` | `#4557a3` na 15% | — | „Do wysłania” (status zamówienia), „Dostarczone” |
| `status-neutral` | `#6c757d` na `#eef2f7` | `#adb5bf` na `#272832` | „Zakończona”, „Wyłączony”, „Zwrócone” |
| `rating`, `rating-muted` | `#ffaa40`, `#cfd8eb` | — | gwiazdki ocen i ilustracja podsumowania ocen |
| `tree-folder`, `tree-leaf`, `tree-guide` | `#f8ac59`, `#587581`, `#9ba6b7` | — | drzewo kategorii: folder, liść, kropkowane linie poziomów (skórka jsTree wzorca) |
| `focus-ring` | 2 px granat 40%, odsunięcie 1 px | — | fokus klawiatury elementów bez własnego stanu fokusu |
| `kpi-*` | pary pastelowe: granatowa, fioletowa, zielona, turkusowa, bursztynowa | tło 15% koloru ikony | ikony kafli KPI i kropki stopki |
| `shadow-md`, `shadow-topbar` | `0 1px 4px` szarość 15%, `0 1px 2px` szarość 15% | — | menu i listy wyskakujące; topbar po przewinięciu |

Komponenty shadcn-vue używają własnych nazw zmiennych; `tokens.css` mapuje je na tokeny semantyczne z tabeli:
`--background`, `--foreground`, `--card`, `--card-foreground` i `--popover`, `--popover-foreground` (= `card`,
`foreground`), `--primary`, `--primary-foreground`, `--secondary` (= `background`) i `--secondary-foreground`
(= `foreground`), `--muted` (= `table-head`), `--muted-foreground`, `--accent`,
`--accent-foreground` (= `foreground`), `--sidebar-primary` (= `brand`), `--destructive`, `--destructive-foreground`, `--border` (= `separator`),
`--input` (= `input-border`), `--ring` (= `interface`), `--sidebar-*` (= tokeny sidebaru) oraz `--overlay` (czerń
o przezroczystości 50% dla tła okien, zamiast `bg-black/50`, którego po `--color-*: initial` nie ma). Kopiowane
komponenty używają wyłącznie tych nazw; klasy palety Tailwinda w ich kodzie są zastąpione tokenami.

Kształt i odstępy: promień 10 px kontrolek, kart, okien, menu, paska tytułu i etykiet statusu, 5 px pozycji menu, 4 px
pól zaznaczenia; karty bez cienia (cień mają elementy wyskakujące i topbar po przewinięciu); siatka 4 px; odstęp
między kartami 12 px; kontrolki 37 px (małe 30 px). Fokus klawiatury jest widoczny na każdym elemencie interaktywnym:
pola ciemniejszą ramką jak we wzorcu, pozycje menu wyskakujących tłem `accent`, pozycje sidebaru tłem i jasnym tekstem
jak rozwinięta grupa, pozostałe elementy pierścieniem `focus-ring` (`:focus-visible`). Wyjątek: H1 z `tabindex="-1"`
w `<main>`, na który powłoka i formularze przenoszą fokus programowo, nie pokazuje pierścienia (to cel skryptu, nie
element kolejności Tab).

Typografia: Hanken Grotesk z plików WOFF2 w `apps/admin/src/assets/fonts/` (podzbiory `latin` i `latin-ext`, wagi
400–700, `font-display: swap`), stos zapasowy `system-ui, sans-serif`; krój i kolor tekstu `foreground` `body` ustawia
warstwa `base` w `tokens.css` (reguła poza warstwami wygrywałaby z Tailwindem). Źródło plików: Google Fonts CSS API
(`https://fonts.googleapis.com/css2?family=Hanken+Grotesk:wght@400..700`, pliki `fonts.gstatic.com` dla podzbiorów
`latin` i `latin-ext`); `THIRD_PARTY_NOTICES.md` zapisuje adres, wersję kroju z adresu pliku (`v12`), licencję i sumy
SHA-256 plików (sprawdza je `tests/fonts.test.ts`). Korzeń 16 px; tekst interfejsu 14 px, drugie linie i podpowiedzi
13 px, nagłówki tabel 11 px, etykiety statusu 0,75 em i `small` 0,85 em otaczającego tekstu, nagłówki sekcji menu 9,8 px, H1 16 px 700, tytuł karty 16 px 600. Wagi: 400 tekst, 500 etykiety pól,
nazwy w wierszach, przyciski, pozycje menu i etykiety statusu, 600 tytuły kart, 700 H1, liczby KPI i nagłówki tabel.
Liczby w tabelach i kaflach mają
`tabular-nums`, a w kolumnach tabel są wyrównane do prawej. Hanken Grotesk z Google Fonts nie ma cechy `tnum`, ale
każda cyfra 0–9 ma tę samą szerokość (560 jednostek, więc „111” i „888” są równej szerokości), dlatego kolumny
liczbowe używają tego kroju z `tabular-nums`, bez stosu systemowego. Polskie znaki (ą, ę, ł, ś, ź, ż, ć, ń) są
w podzbiorze `latin-ext`, „ó” w `latin`.

## Powłoka

- **Menu** (`<nav aria-label="Menu główne">`), grupy i pozycje według ról (widoczność bez zmian względem dzisiejszej:
  ukrywa tylko link):

  | Sekcja | Pozycja | Podpozycje | Role |
  |---|---|---|---|
  | Główne | Pulpit (`/`) | — | wszyscy |
  | Sklep | Katalog | Produkty `/products`, Kategorie `/categories`, Opinie `/reviews` | wszyscy (Produkty i Kategorie: `catalog.products.view`, Opinie: `catalog.reviews.moderate`) |
  | Sklep | Magazyn | Magazyny `/warehouses`, Stany magazynowe `/inventory`, Przesunięcia `/stock-transfers` | `inventory.stock.view` |
  | Sklep | Zamówienia | Lista zamówień `/orders` (`orders.view`), Zwroty pieniędzy `/orders?refund=pending` i Wpłaty do zwrotu `/payment-refunds` (`finance.refunds.manage`), Faktury `/invoices` (`finance.invoices.view`) | każda z tych pozycji ma własne uprawnienie, grupa jest widoczna, gdy widać którąś z nich |
  | Sklep | Klienci `/customers` | — | `customers.view` |
  | Marketing | Promocje `/promotions`, Kody rabatowe `/discount-codes` | — | `marketing.promotions.manage`, `marketing.discount_codes.manage` |
  | System | Stan systemu `/system` | — | `system.status.view` |
  | System | Metody dostawy `/delivery` (po „Ustawieniach sklepu”) | — | `system.delivery_methods.view` |

  Grupa (Katalog, Magazyn, Zamówienia, Raporty, Treści) to przycisk z `aria-expanded` i strzałką; grupa z bieżącą trasą jest rozwinięta
  przy wejściu i przy każdej zmianie trasy (zamyka ją tylko jej przycisk). Bieżąca pozycja ma `aria-current="page"` i tylko ona jest wyróżniona: „Pulpit” jest aktywny wyłącznie
  na `/` (#251 F15). Formularze i szczegóły podświetlają pozycję listy (`/products/:id` i `/products/new` → „Produkty”,
  `/orders/:id` → „Lista zamówień”, `/promotions/:id` → „Promocje”, `/customers/:id` → „Klienci”, `/invoices/:id` → „Faktury”, `/delivery/new` i `/delivery/:id` → „Metody dostawy”); `/orders?refund=pending` podświetla „Zwroty do
  wykonania”, a nie „Lista zamówień” (rola bez tej pozycji ma podświetloną „Listę zamówień”). Pozycje do czasu wczytania `/me` wymagające roli są ukryte.
- **Sidebar zwijany** (od 1024 px): przycisk zwijania (`aria-pressed`, nazwa „Zwiń menu”) przełącza między
  sidebarem rozwiniętym na stałe a zwiniętym do ikon; stan w `localStorage` (`admin.sidebar`), domyślnie rozwinięty.
  W zwiniętym ikona pozycji ma nazwę dostępną z etykiety (etykieta jest ukryta tylko wizualnie), a kursor albo fokus
  w sidebarze rozwija go nad treścią. Bez automatycznego zwijania przy szerokości okna: wybór należy do pracownika.
- **Topbar** (wygląd: „Wzorzec wyglądu”): na początku przycisk „Menu” (tylko poniżej 1024 px, otwiera szufladę); pole „Szukaj produktu…” (nazwa dostępna „Szukaj produktu”; prowadzi zawsze do listy produktów, wyszukiwarki globalnej panel nie ma; poniżej 640 px bez ikony „Sklep”, który jest też w stopce)
  (`role="search"`, `searchbox` z etykietą). Enter z frazą, która po przycięciu ma 2–100 znaków (punkty kodowe, jak
  liczy API i lista produktów), przechodzi do `/products?q=` z tą frazą. Fraza pusta nic nie robi. Fraza krótsza niż
  2 znaki albo dłuższa niż 100 nie nawiguje: pod polem pojawia się „Wpisz od 2 do 100 znaków.” (połączona z polem
  przez `aria-describedby`, ogłaszana `role="status"`), a fokus zostaje w polu, więc nie ma pozornego wyszukiwania (znaki sterujące i separatory wierszy w frazie liczą się jak
  spacje); link „Sklep” do adresu sklepu w nowej karcie (`rel="noopener"`, nazwa dostępna „Sklep (otwiera
  się w nowej karcie)”); konto: awatar, imię i nazwisko (bez niego `username`), pierwsza rola Shop pracownika i „+N” (superadministrator: „Superadministrator”; `docs/features/staff-rbac/spec.md`, D11) i menu konta (Reka
  `DropdownMenu`) z „Profil” i „Wyloguj”; przycisk „Motyw” (menu z wyborem jednej z trzech pozycji, `menuitemradio`) i „Pełny
  ekran” (Fullscreen API przez `useFullscreen`). Przycisk konta ma nazwę dostępną z własnej treści („Konto: login
  role”), a poniżej 1024 px login i role są tylko wizualnie ukryte. Menu konta jest niemodalne (modalne ukrywa resztę strony
  przez `aria-hidden` mimo fokusowalnych elementów: axe `aria-hidden-focus`). Bez wczytanego pracownika „Konto”
  i „Wyloguj” też są.
- **Adres sklepu**: czwarty klucz konfiguracji `VITE_STORE_URL`, czytany przez `readUrl` jak trzy pozostałe: `env.d.ts`,
  `ConfigKey`, `__ADMIN_CONFIG__`, `docker/40-admin-config.sh` (wymagany, błąd z nazwą przy braku, pustej wartości,
  białym znaku albo znaku sterującym), compose (`VITE_STORE_URL: http://localhost:${STORE_PORT:-3000}` w usłudze
  `admin`), chart (`templates/admin.yaml`, ten sam adres co `STORE_URL` sklepu: `shop.url` z hostem sklepu), test dymny
  (`checks.py`: `/config.js` ma `VITE_STORE_URL` środowiska) i `test_workloads.py`. Compose i chart mają zmienną razem
  (zasada głównego `CLAUDE.md`).
- **Tytuł karty przeglądarki**: `PageHeader` ustawia `document.title` na „<H1 ekranu> – Panel” i śledzi zmianę tytułu; bez H1 (pusty
  tytuł) i po wyjściu z ekranu jest „Panel administracyjny”; pulpit (bez `PageHeader`) ma „Pulpit – Panel”.
- **Okruszki** (`PageHeader`, `<nav aria-label="Okruszki">`, ostatnia pozycja `aria-current="page"` bez linku) na
  każdym ekranie poza pulpitem, zaczynają się od „Pulpit”. Formularze i szczegóły kończą się nazwą obiektu (np.
  „Pulpit › Katalog › Produkty › Buty trailowe Norvane Grań 300”, „Pulpit › Zamówienia › R-100002”); nie ma „Wróć do
  listy”, bo jego rolę przejmują okruszki.
- **Link „Przejdź do treści”**: pierwszy element w kolejności Tab, widoczny po fokusie, przenosi fokus na `<main>`
  (`tabindex="-1"`).
- **Fokus po zmianie strony** (`usePageFocus`, w `AppLayout`): po zmianie `path` trasy (inny ekran albo rekord) powłoka
  przenosi wolny fokus (na `body`, np. po zniknięciu klikniętego linku, albo na `<main>`) na H1 nowej strony; do
  pojawienia się H1 (widok najpierw ładuje dane, czekanie do 10 s) fokus jest na `<main>`. Sama zmiana `query` lub
  `hash` (filtry, pager i wyszukiwanie listy), anulowana nawigacja i pierwsze wczytanie panelu niczego nie ruszają.
  Fokus, który ma istniejący element (przeniesiony przez widok, np. formularz po zapisie, pole, w którym jest
  pracownik, topbar, menu), zostaje. H1 bez własnego `tabindex` (pulpit) dostaje od powłoki `tabindex="-1"`.
- **Szuflada poniżej 1024 px**: sidebar znika z układu, a przycisk „Menu” w topbarze otwiera go jako szufladę z lewej
  (Reka `Dialog`/shadcn-vue `Sheet`: pułapka fokusu, `Escape` i kliknięcie obok zamykają, fokus wraca na „Menu”);
  wybór pozycji zamyka szufladę, a powiększenie okna do 1024 px albo więcej też. Wyjątek: pozycja, która zmieniła
  stronę, daje fokus na H1 nowej strony zamiast powrotu na „Menu” (pozycja, która zostaje na tej samej ścieżce, np.
  z innym filtrem listy, oddaje fokus „Menu”).
- **Strażniki tras**: `/orders` i `/orders/:id` tylko z `orders.view`; `/system` tylko z `system.status.view`. Bez uprawnienia (po wczytaniu `/me`, jak `beforeEnter` dla `/products/new`) router przekierowuje na pulpit
  z `history.state.denied = true`, a pulpit pokazuje komunikat „Nie masz dostępu do tej strony.” (`role="alert"`);
  przeładowanie pulpitu go nie powtarza. Adres, który nie pasuje do żadnej trasy, też przekierowuje na pulpit, z `history.state.notFound = true`
  i tym samym komunikatem (`role="alert"`) o treści „Nie ma takiej strony.” (też raz). Nieznany adres sprawdza strażnik
  po logowaniu, więc po przeładowaniu logowanie wraca na ten adres i komunikat też się pokazuje. Z samego pulpitu router
  odrzuciłby to samo przekierowanie jako duplikat: strażnik oznacza bieżący wpis historii i zatrzymuje nawigację, a pulpit
  czyta znacznik po każdej nawigacji. Gdy `/me` się nie wczyta, strażnik przepuszcza trasę, a layout pokazuje
  dzisiejszy błąd wczytania pracownika (`staff-error`); dostęp i tak sprawdza API (403 widoku).
- **Konto bez roli personelu** (`/me` z pustą listą ról; API odpowiada mu tylko na `/me`): na każdej trasie, także po
  wejściu z linku, `<main>` zamiast widoku pokazuje H1 „Brak dostępu do panelu” i komunikat „Twoje konto nie ma roli
  w panelu. Skontaktuj się z administratorem.” (`role="alert"`). Menu w sidebarze, szuflada i przycisk „Menu” znikają;
  topbar z kontem i „Wyloguj” oraz stopka zostają. Wolny fokus (na `body` albo `<main>`) trafia na ten H1, fokus
  w topbarze zostaje. Do wczytania `/me` i przy jego błędzie panel wygląda jak dla pracownika z rolą.
- **Toast**: jeden kontener `vue-sonner` (`Toaster`) w layoucie, komunikaty sukcesu po polsku, region
  `aria-live="polite"` o nazwie dokładnie „Powiadomienia” (bez skrótu klawiszowego w nazwie), znikają po 5 s i zostają,
  dopóki kursor jest nad nimi. Toasty są w prawym górnym rogu, pod topbarem (poniżej 640 px na szerokość ekranu
  z marginesem 16 px), więc nie zasłaniają przyklejonego do dołu paska zapisu ani topbaru. Błędy nie idą
  do toastu: zostają przy miejscu, którego dotyczą (`role="alert"`).
- **Ekrany poza layoutem**: problem z logowaniem (`App.vue`) i powrót z logowania (`AuthCallbackView`) odtwarzają
  `error-408` Paces (`AuthStatusPage`): cały ekran w tle aplikacji z dekoracją w dwóch rogach (ta sama co w motywie
  Keycloaka), karta wyśrodkowana w pionie i poziomie, znak Worf, tytuł wielkimi literami, komunikat i przycisk
  „Zaloguj ponownie”. Ekran przykrywa aplikację, więc jej stan zostaje.
- **Strony logowania Keycloaka** (motyw `worf-panel`, `docs/features/admin-totp/spec.md`, T16) odtwarzają
  `auth-card-sign-in` i `auth-card-reset-pass` Paces: karta z formularzem po lewej (znak Worf, nagłówek z podtytułem,
  pola z ikoną przed polem, przycisk 43 px) i zdjęciem z gradientem po prawej, na jasnym tle z dekoracją, stopka
  „© rok Worf”, favicon panelu. Motyw zmienia tylko warstwę prezentacji: `template.ftl` i `field.ftl` są kopiami
  oryginałów `keycloak.v2` ze zmienionym znacznikiem, a formularze, pola ukryte, skrypty, identyfikatory i nazwy pól
  zostają; pozostałe strony (kod jednorazowy, konfiguracja TOTP, komunikaty) używają oryginalnych szablonów z CSS
  motywu. Zdjęcie i ikony z licencją w `apps/admin/THIRD_PARTY_NOTICES.md`. Odstępstwa: poniżej 576 px odstęp strony
  16 px i karty 24 px (wzorzec ma 50 px i zostawia za mało miejsca na formularz); widoczny fokus klawiatury przycisku
  i linków (wzorzec go nie ma); przycisk pokazywania hasła zostaje; dekoracja tła jest własnym rysunkiem w kolorach
  Worf.
- Bezczynność i wylogowanie (`useIdleLogout`, 15 min) bez zmian.

## Standard listy

Jeden zestaw komponentów w `src/components/list/` dla wszystkich sześciu list (produkty, ceny, stany, promocje, kody,
zamówienia): `DataTable` (na komponencie
`Table` shadcn-vue), `ListToolbar`, `ListPager`, `ListEmpty`, `RowActions` oraz trzy composables w `src/composables/`:

- `useListUrlState(schema)`: jedyne źródło wyszukiwania, filtrów i rozmiaru strony. Czyta je z query stringu przy
  wejściu, zapisuje zmiany (`router.replace`) i zwraca reaktywne zapytanie. Listy nie trzymają już własnych kopii
  filtrów (`selectCategory`, `selectStatus` i podobne zapisują do adresu), więc wejście z adresu wysyła jedno żądanie.
- `useCursorPager(fetchPage, query)`: jedyna implementacja stronicowania po kursorach standardu (stos kursorów, `latest`
  dla spóźnionych odpowiedzi, `retry`, `goNext`, `goPrevious`, powrót na pierwszą stronę przy zmianie zapytania),
  z `perPage`, czyszczeniem wierszy po błędzie, zakresem „Pokazano X–Y” i licznikiem `total` pierwszej strony (do zmiany zapytania). Używają jej composables wszystkich sześciu list
  (oraz klientów, zamówień klienta i wyboru wariantów promocji). Każde zachowanie standardu jest testowane raz.
  Każde żądanie ma własny `AbortController`: nowe zapytanie, zmiana strony, ponowienie, odświeżenie i odmontowanie widoku
  przerywają żądanie w toku (`PageRequest.signal`, który każde `fetchPage` przekazuje klientowi `openapi-fetch`), więc
  przeglądarka porzuca nieaktualne żądania. Przerwane żądanie nie zmienia stanu (wiersze, kursory, `total`, `loading`)
  i nie pokazuje błędu, także w regionie `aria-live`; odpowiedź żądania już zakończonego nie jest przerywana.
  Opóźnienie wyszukiwania (300 ms) zostaje.
- `useNameSearch({ initial, apply })`: jedno miejsce reguł wyszukiwania po nazwie: fraza po przycięciu ma od 2 do 100
  znaków (punkty kodowe), po 300 ms przerwy w pisaniu trafia do `apply` (pusta, także same spacje, to `null`: brak filtra),
  a za krótka albo za długa nie jest stosowana i dostaje podpowiedź (`hint`). Zwraca pole (`search`), `tooShort`, `hint`,
  `reset` (czyści pole i anuluje oczekujące opóźnienie) i `setFromAddress` (wartość z adresu, np. Wstecz, ustawia pole bez
  `apply`); opóźnienie jest anulowane też przy odmontowaniu. Używają go listy produktów, cen i stanów oraz wybór wariantów promocji (w listach `apply` zapisuje `q` do adresu, w wyborze wariantów do zapytania w pamięci);
  reguły wyszukiwania kodów (od 1 znaku) i zamówień (po Enterze) zostają w ich composables. Reguły są testowane raz,
  w `tests/useNameSearch.test.ts`.

Composables list (`useProductList` i pozostałe) zostają przy tym, co jest ich własne: budowie zapytania API,
komunikatach błędów, rozbiciu na wiersze wariantów i logice zapisu (wersje cen i stanów, idempotencja, `ignored`).
Wyszukiwanie po nazwie ma `useNameSearch`, a reguły kodów (od 1 znaku) i zamówień (po Enterze) zostają w composable listy;
do adresu trafia dopiero zastosowana fraza.

- **Pasek narzędzi**: wyszukiwarka (gdzie API ją ma, z dzisiejszymi regułami długości i opóźnienia), filtry listy
  (Select albo Combobox z etykietą widoczną albo dostępną), przycisk „Wyczyść filtry” widoczny, gdy jakikolwiek filtr
  albo wyszukiwanie jest ustawione (kolejność nie jest filtrem), `Select` „Sortuj” (listy produktów, cen, stanów
  i zamówień), wybór liczby wierszy i przycisk główny listy (np. „Dodaj produkt”) po prawej. Opcja kolejności
  niedozwolona przy bieżących filtrach jest wyłączona z opisem powodu przy opcji i w tekście statusu pod polem.
  Lista, której ekran wzorca ma w pasku menu rozwijane (opinie: „Eksportuj ▾”, menu statusu), używa `ListMenuButton`
  (przycisk drugorzędny z ikoną, tekstem i strzałką, menu pod nim); `CsvExportButton` z `menu` jest takim menu.
  Poniżej 640 px `ListToolbar` pokazuje wyszukiwarkę, przycisk główny i przycisk „Filtry” (liczba ustawionych
  filtrów, `aria-expanded`), który rozwija pod paskiem filtry, sort i liczbę wierszy; ustawiony filtr nie zwija ich
  sam. Od 640 px pasek jest jak wyżej. Zwijanie ma wyłącznie `ListToolbar`, więc działa na każdej liście.
- **Stan w adresie URL**: wyszukiwanie (`q`), filtry (np. `category`, `status`, `refund`), kolejność (`sort`, klucz
  API) i rozmiar strony (`perPage`) są w query stringu (`router.replace`, bez nowego wpisu historii przy każdym znaku); wartość domyślna (`perPage` 25) nie
  trafia do adresu, a do żądania API tylko wtedy, gdy to nie 25 (domyślne API). Pozycja w stronicowaniu (kursor)
  nie trafia do adresu: trzyma ją pamięć list w karcie przeglądarki („Powrót do listy”), więc przeładowanie wraca na
  pierwszą stronę.
  - `useListUrlState` obserwuje `route.query`: zmiana z zewnątrz przy zamontowanym widoku (pozycja menu
    „Zwroty pieniędzy” na `/orders`, wyszukiwarka topbaru na `/products`, link „Do obsługi”, Wstecz i Dalej
    przeglądarki) ustawia filtry, porzuca kursory i zaczyna od pierwszej strony; własny zapis listy przez
    `router.replace` nie wysyła drugiego żądania.
  - Walidacja parametrów przed pierwszym żądaniem: nieznana wartość `status`, `refund`, `sort` albo `perPage` jest pomijana
    (lista jak bez niej, adres poprawiony); `category` jest sprawdzana w drzewie `useCategoryTree` (nieistniejąca
    pominięta, bo API dałoby 404; przy błędzie drzewa parametr też jest pominięty); `q` przechodzi reguły listy (np.
    produkty 2–100 znaków): tekst za krótki albo za długi jest pokazany w polu z dzisiejszą podpowiedzią, ale nie
    filtruje.
  - E-mail w `q` listy zamówień trafia do adresu, historii przeglądarki i logów dostępu nginx panelu (API i tak dostaje
    `q` w query). Świadomie przyjęte, do uwzględnienia przy RODO (#119).
- **Powrót do listy** (`src/composables/listMemory.ts`, jedno miejsce dla wszystkich list): powrót do listy pokazuje
  ją taką, jaką pracownik zostawił: tę samą stronę, wyszukiwanie i filtry, kolejność, rozmiar strony i przewinięcie
  okna. Pamięć list jest w pamięci karty przeglądarki (bez `localStorage` i `sessionStorage`), po jednym wpisie na
  listę (nazwa trasy); przeładowanie i nowa karta zaczynają od adresu i pierwszej strony.
  - Trasa listy ma `meta.list` (wszystkie listy panelu, także bez stronicowania: drzewo kategorii, treści, metody
    dostawy, magazyny, parametry filtrowalne, oraz karta klienta z listą jego zamówień).
  - Wstecz i Dalej przeglądarki: adres wpisu historii niesie parametry listy (`useListUrlState`), a strona i
    przewinięcie wracają z pamięci, gdy zapytanie jest to samo co przy wyjściu. Wpis historii z innymi parametrami
    otwiera się na pierwszej stronie i bez przewijania.
  - Nawigacja panelu do listy z innego ekranu (okruszki, linki, pozycja menu) bez żadnego parametru listy jest
    powrotem: dostaje zapamiętane parametry przekierowaniem strażnika routera (adres je pokazuje, jak po Wstecz; tylko
    pod tą samą ścieżką, więc karta innego klienta zaczyna od nowa), a potem stronę i przewinięcie. Link z własnymi
    parametrami listy (zadanie pulpitu, „Zwroty pieniędzy”, wyszukiwarka topbaru) nie jest powrotem: otwiera
    dokładnie je, od pierwszej strony i bez przewijania, także gdy są takie same jak przy wyjściu. Pozycja menu
    wskazująca otwartą listę dalej zdejmuje jej filtry.
  - `useCursorPager` z opcją `memory` (dają ją `useListUrlState().pager` i karta klienta) zapisuje każdą pokazaną
    stronę: stos kursorów z zapytaniem i licznik `total` pierwszej strony. Lista otwarta powrotem z tym samym
    zapytaniem prosi od razu o tę stronę kursorem API (jedno żądanie, bez przechodzenia przez wcześniejsze strony)
    i pokazuje zapamiętany licznik. Odrzucony kursor (400 API) daje pierwszą stronę i usuwa wpis, więc pracownik nie
    utyka na nieważnym kursorze. Każdy inny błąd tej strony (sieć, brak odpowiedzi, 5xx, 403) lista pokazuje jak błąd
    zwykłej strony, a wpis zostaje: „Spróbuj ponownie” i następny powrót proszą o tę samą stronę z jej licznikiem. Status
    HTTP odmowy podaje pagerowi wynik `fetchPage` (`status`). Zapytanie wybrane na ekranie, także po nieudanym, zaczyna od
    pierwszej strony. Wybór wariantów w formularzach (`PromotionVariantPicker`, `StockTransferVariantPicker`) nie ma
    `memory`.
  - Przewinięcie okna jest zapisywane dla listy na ekranie, gdy żadna nawigacja nie trwa (przeglądarka przesuwa okno na
    starcie Wstecz, a następny ekran przy fokusie nagłówka). Lista wraca do niego po pokazaniu wierszy (`DataTable`,
    drzewo kategorii), raz na powrót, tylko pod tym samym adresem; zmiana adresu przez listę przed pokazaniem wierszy
    (filtr po nieudanym żądaniu) je anuluje. Fokus po zmianie strony zostaje według
    „Dostępność” (H1).
  - Testy: `tests/listMemory.test.ts` (mechanizm raz: Wstecz, okruszki i menu, link z parametrami, także takimi
    samymi, starszy wpis historii, filtr po powrocie, odrzucony kursor, chwilowa awaria i brak odpowiedzi, filtr po
    nieudanym powrocie, inna ścieżka, przeładowanie); pager bez `memory` w `tests/useCursorPager.test.ts`; przekazanie
    statusu przez listę raz, w `tests/useOrderList.test.ts`.
- **Pozycje menu a stan listy**: wybór pozycji menu to zwykła nawigacja routera. Listy zapisują filtry do adresu, więc
  adres zawsze je odzwierciedla, a pozycja, której cel jest równy bieżącej lokalizacji, nie zmienia adresu (router
  odrzuca duplikat), zamyka szufladę, a otwartą listę (`meta.list`) wraca na pierwszą stronę tego samego zapytania i na
  górę okna (`reopenList` w `listMemory`; kursory nie są w adresie). Pozycja „Zwroty pieniędzy” na otwartej liście zamówień zmienia adres,
  więc lista przełącza się bez przeładowania. Klik z Ctrl, Cmd, Shift, Alt albo środkowym przyciskiem zostaje
  przeglądarce (nowa karta) i nie zamyka szuflady. Lista rozpoznaje „swój” widok po nazwie trasy, nie po ścieżce.
- **Rozmiar strony** (każda z sześciu list): 10, 25 albo 50 (`perPage`
  istniejące w API, maksimum 100). Domyślnie 25; na Stanach domyślnie 10, bo tam strona liczy produkty,
  a każdy ma wiersz na wariant. Zmiana rozmiaru wraca na pierwszą stronę. Wybór wariantów w formularzu promocji (`PromotionVariantPicker`) składa listę z `fetchPricePage` i `priceRows` przez
  `useCursorPager`: 25 produktów na stronę, bez wyboru rozmiaru i bez stanu w adresie.
- **Stopka**: „Pokazano X–Y” (`role="status"`, numer pierwszego i ostatniego wiersza strony liczony z numeru strony,
  rozmiaru i liczby elementów odpowiedzi; na Cenach i Stanach liczy produkty: „Pokazano produkty X–Y z N”) i pager
  z przyciskami „Poprzednia strona” / „Następna strona” (ikony ze strzałkami, nazwy dostępne) oraz numerem bieżącej
  strony. Pierwsza strona listy niesie `total` z API (liczony do 10 000, spec ADMIN-FEATURES: „Liczniki wyników”),
  więc stopka mówi „Pokazano 1–25 z 1 234” (tysiące oddzielone twardą spacją, także w zakresie: „10 001–10 025”) albo „z ponad 10 000”, gdy liczenie
  doszło do limitu; kolejne strony pokazują licznik pierwszej do zmiany zapytania, a bez licznika (brak w odpowiedzi,
  nieudane zapytanie) stopka jest bez „z N”. Nie ma numerów dalszych stron. Fokus po zmianie strony zostaje na
  naciśniętym przycisku, a gdy ten zostaje wyłączony, przechodzi na drugi przycisk pagera (standard obejmuje wszystkie
  listy, #260 F7), chyba że pracownik sam przeniósł fokus poza pager. Gdy po naciśnięciu przyjdzie nowa strona, a górna
  krawędź karty listy jest nad oknem, okno przewija się do niej (pod przyklejonym topbarem), żeby nową stronę czytać od
  początku.
- **Puste stany** rozdzielone: bez danych w ogóle (tekst listy, z przyciskiem głównym listy, gdy rola może tworzyć)
  i bez wyników dla filtrów („Brak wyników dla wybranych filtrów.” z „Wyczyść filtry”, wspólny dla wszystkich list).
  Pager jest wtedy ukryty. Teksty „brak danych” standardu: produkty „Nie ma jeszcze produktów.”, ceny i stany
  „Nie ma jeszcze produktów z wariantami.”, promocje „Nie ma jeszcze promocji.”, kody „Nie ma jeszcze kodów
  rabatowych.”, zamówienia „Nie ma jeszcze zamówień.”. Strona po pierwszej,
  na którą API odpowie bez wierszy (lista zmieniła się od poprzedniej strony), zostawia pager z „Poprzednia strona”, a pusty
  stan mówi „Na tej stronie nie ma już wyników.”.
- **Błąd**: komunikat `role="alert"` z „Spróbuj ponownie” (403 bez ponowienia). Zależnie od żądania:
  - zmiana wyszukiwania, filtra albo rozmiaru strony (także pierwsze wczytanie): tabela i pager są ukryte do
    udanego ponowienia, bo wiersze należą do poprzedniego zapytania (#251 F10, #272);
  - przejście na sąsiednią stronę: wyświetlona strona zostaje, komunikat jest nad nią;
  - odświeżenie bieżącej strony po zapisie (409 ceny, przyjęcia, korekty): strona zostaje.
  Fokus po nieudanym ponowieniu zostaje na „Spróbuj ponownie”; gdy ten znika (403), przechodzi na komunikat błędu
  (`tabindex="-1"`), tabelę albo pusty stan, nigdy na `body` (#337). Lista produktów w razie 403 mówi „Nie masz dostępu
  do produktów.” i nie ma ponowienia.
- **Lista czytana z bazy** (Produkty, Stany, wybór wariantów promocji): gdy API odpowiada `degraded: true`
  (indeks wyszukiwania nie mógł odpowiedzieć, lista idzie z bazy), nad tabelą jest komunikat „Wyszukiwarka jest chwilowo
  niedostępna…” w regionie `role="status"` `aria-live="polite"`, który jest w stronie zawsze, a zmienia się tylko jego
  tekst (`DegradedNotice`). Lista działa, więc to nie błąd.
- **Własne zapisy produktu na liście Produkty**: lista czyta indeks, który ma zapis chwilę po bazie, więc po zapisie
  produktu widok listy pokazuje w `aria-live` „Lista odświeży się po zaindeksowaniu zmiany.”, sprawdza co 1 s
  (`search-status`) i raz odświeża listę po potwierdzeniu; po 30 s albo przy błędzie pokazuje „Zmiana pojawi się na
  liście za chwilę.” z przyciskiem „Odśwież listę” (po jego użyciu fokus trafia w pole wyszukiwania). Szczegóły:
  `docs/features/admin-queries/spec.md`, D12.
- **Ładowanie**: szkielet wierszy przy pierwszym wczytaniu; przy kolejnych żądaniach tabela zostaje z `aria-busy`.
- **Akcje wiersza**: kwadratowe przyciski z ikoną, nazwą dostępną zawierającą nazwę obiektu („Edytuj: Buty trailowe
  Norvane Grań 300”; zewnętrzny adres dopisuje „ (otwiera się w nowej karcie)”) i podpowiedzią (tooltip) z tą samą
  nazwą po najechaniu i fokusie. Akcja, której rola nigdy nie wykona, jest ukryta (widok jej nie podaje).
- **Sortowanie bez przycisków w nagłówkach, bez zaznaczania**: kolejność wybiera `Select` „Sortuj” w pasku listy
  (sortuje API), a nagłówki są zwykłym tekstem bez ikon sortowania; kolumna, po której lista jest posortowana, ma
  `aria-sort` na `<th>` (`ListColumn.sort`). Zaznaczania nie ma: API nie ma akcji masowych.
- **Szerokość**: tabela mieści się w karcie; kolumny mają priorytety, a kolumny niższego priorytetu są ukryte jako
  kolumny poniżej ustalonej szerokości (opis per ekran niżej). Ukrycie kolumny nie ukrywa informacji: jej wartość
  pojawia się wtedy z etykietą jako dodatkowa linia w komórce głównej wiersza (np. „Kategoria: Namioty” i „Ostatnia
  zmiana: 12.11.2026, 10:34:05” pod nazwą produktu), więc każda informacja i każda akcja listy jest dostępna przy każdej
  szerokości od 320 px. Gdy tabela mimo to jest szersza od karty, przewija się w swoim pojemniku (`role="region"`,
  nazwa listy, `tabindex="0"`, dostępny z klawiatury) z widocznym cieniem przy krawędzi, za którą jest dalsza treść
  (wyjątek tabel danych z WCAG 1.4.10). Strona nigdy nie przewija się w poziomie.

## Standard formularza i okien

- **Układ**: od 1280 px dwie kolumny: główna (dane) i boczna 320 px (status, publikacja, organizacja); poniżej jedna
  kolumna z boczną nad główną. W źródle (DOM) kolumna boczna stoi przed główną, więc poniżej 1280 px jest nad nią, a Tab
  zaczyna od niej także przy dwóch kolumnach. Sekcje to białe karty z tytułem (`FormSection`). Pola: etykieta nad polem (`<label for>` albo
  `aria-labelledby` dla złożonych kontrolek), podpowiedź i błąd pod polem połączone przez `aria-describedby`, pole
  z błędem ma `aria-invalid`.
- **Pasek zapisu**: przyklejony do dołu obszaru treści, biały z cieniem, z tekstem „Niezapisane zmiany” i przyciskami
  „Odrzuć” (obrysowany; przywraca stan z API bez żądania) i „Zapisz” (przycisk główny). Pojawia się, gdy formularz ma
  niezapisane zmiany; w nowym obiekcie jest widoczny od początku („Nowy produkt” zamiast „Niezapisane zmiany”,
  „Anuluj” wraca do listy). „Odrzuć” i „Zapisz” są wyłączone w trakcie żądania i wysyłania zdjęcia; po „Odrzuć” fokus
  trafia na H1, bo pasek znika. Pasek (`SaveBar`) ustawia `scroll-padding-bottom` na `<html>` równe swojej
  wysokości, dopóki jest widoczny, więc pole z fokusem nigdy nie jest pod paskiem (WCAG 2.4.11). Akcje stanu obiektu
  (publikacja, wycofanie, zakończenie, usunięcie) są w karcie bocznej „Status”, nie w pasku.
- **Po zapisie**: toast („Produkt zapisany.”, „Promocja zapisana.”, „Kod rabatowy zapisany.”), pasek znika, a fokus
  przechodzi na H1 formularza (`tabindex="-1"`), bo przycisk „Zapisz” zniknął razem z paskiem. Wyjątek (#250 F16):
  gdy w trakcie żądania pracownik przeniósł fokus do pola, fokus zostaje w tym polu. Wyjątek nie dotyczy zapisu żadnego
  z formularzy (produkt, promocja, kod rabatowy, metoda dostawy) ani publikacji i wycofania produktu: w ich trakcie pola
  są wyłączone, więc fokus nie jest w polu (wyjątek zostaje dla akcji, które pól nie wyłączają: „Zakończ teraz” i „Usuń”
  promocji w karcie „Status”). Po nieudanym zapisie fokus trafia
  na pierwsze pole z błędem albo komunikat formularza, a komunikat jest przewinięty do widoku (#304 F3).
- **Strażnik niezapisanych zmian** we wszystkich trzech formularzach (produkt, promocja, kod rabatowy), jeden composable `useUnsavedChangesGuard` (globalny `router.beforeEach`) z oknem
  `UnsavedChangesDialog`: przejście na inną trasę panelu z niezapisanymi zmianami otwiera okno „Masz niezapisane
  zmiany” z „Zostań” (domyślny fokus) i „Opuść bez zapisu” (niszczący); gdy nawigację wywołało coś bez elementu (Wstecz
  przeglądarki), fokus po zamknięciu trafia na H1 formularza. Zamknięcie karty ostrzega przeglądarka
  (`beforeunload`), poza wylogowaniem (`signingOut`). Formularz produktu nie używa `window.confirm`.
- **Okno potwierdzenia** (`ConfirmDialog` na shadcn-vue `AlertDialog`) dla każdej akcji nieodwracalnej albo
  zmieniającej stan: tytuł z nazwą obiektu („Zakończyć promocję Lato teraz?”), opis skutku jednym zdaniem, przycisk
  akcji z etykietą opisującą skutek („Usuń promocję”, „Zakończ promocję teraz”, „Usuń wariant czarny / 42”),
  czerwony przy akcjach niszczących (usunięcie, zakończenie promocji, usunięcie wariantu), oraz „Wróć” z domyślnym
  fokusem. `Escape` i „Wróć” zamykają i oddają fokus na wyzwalacz.
  Pytają nim usunięcie wariantu i ostatniej osi produktu (#251 F12) oraz zakończenie i usunięcie promocji (#304 F6).
  Zmiana statusu zamówienia i wykonanie zwrotu to okna z polami (niżej).
- **Fokus, gdy wyzwalacz zniknął**: po akcji, która zmienia zestaw przycisków (publikacja i wycofanie produktu,
  usunięcie wariantu i osi, zakończenie i usunięcie promocji, zmiana statusu zamówienia, wykonanie zwrotu), fokus trafia na nagłówek karty, w której była akcja („Status”, „Akcje”, „Warianty”; nagłówek
  z `tabindex="-1"`; `focusAfterAction` z `src/lib/focus.ts`), a gdy akcja przeniosła na inną trasę (usunięcie
  promocji), na H1 nowej strony. Gdy wyzwalacz nadal istnieje, fokus wraca na niego.
- **Okna z polami** (zmiana ceny, przyjęcie, korekta, zmiana statusu zamówienia, wykonanie zwrotu): fokus po otwarciu
  w pierwszym polu (#273), przycisk zamykania „Zamknij”, szerokość `min(28rem, 100vw - 2rem)`, więc okno mieści się
  na ekranie 375 px (#393); po błędzie 403 albo innym komunikacie fokus trafia na komunikat, nie na `body` (#260 F8).
  Przycisk skutku okna zmiany statusu zamówienia jest czerwony przy anulowaniu i zwrocie (przyjęciu zwrotu), a przy
  pozostałych przejściach i wykonaniu zwrotu pieniędzy niebieski (`interface`).
  Okna historii (ceny, stanu) mają szerokość do `min(56rem, 100vw - 2rem)` i tabelę z priorytetami kolumn.
- Daty i godziny w polach zostają natywnymi `datetime-local` w `Europe/Warsaw` (`src/promotions/time.ts`), bez
  zmian zachowania.

### Bezpieczeństwo formularza

Dotyczy formularzy produktu, kodu rabatowego, promocji i metody dostawy (w produkcie także publikacji i wycofania).
Limit, klasyfikacja wyniku i spóźniona informacja to jeden kod w `apps/admin/src/composables` (`formRequests.ts`),
komunikaty pokazuje `FormSafetyNotices`; formularze nie mają kopii.

- **Szkic zmienia tylko pracownik.** Szkic to wartości pól, stan bazowy to wersja i wartości, z którymi formularz
  porównuje `dirty`. Żaden odczyt, 409 ani spóźniona odpowiedź nie zastępuje szkicu, stanu bazowego ani wersji poza
  potwierdzonym sukcesem zapisu, zgodnością przy „Sprawdź stan” i udanym odczytem po „Odrzuć moje zmiany i pokaż stan
  z serwera”. Zapis wysyła wyłącznie akcja pracownika („Zapisz” albo akcja statusu).
- **Blokada.** W trakcie żądania, którego odpowiedź może zastąpić formularz, pola i kontrolki są wyłączone
  (`disabled`, `fieldset`; w promocji kontrolki karty „Warianty” po jednej, bo regiony przewijania tabel zostają
  fokusowalne), a akcje zapisu i statusu nieaktywne. „Zapisz” paska zapisu jest wtedy nieaktywny przez `aria-disabled`:
  zachowuje fokus, a kolejne naciśnięcie niczego nie wysyła. W produkcie wysyłka zdjęcia jest własnym żądaniem
  formularza (`hasOwnRequest`): w jej trakcie odczyty, które mogą zastąpić szkic, i „Odrzuć” nie startują, a sama
  wysyłka nie startuje w trakcie blokady (pliki wybrane wtedy są pomijane). Karta „Ceny i stany” produktu nie jest
  blokowana.
- **Limit 10 s** (jedna stała) ma każdy odczyt, który blokuje formularz, i komunikat o zapisie w toku. Klient API panelu
  nie ma limitu czasu ani przerywania żądań; limit liczą formularze.
- **Nieaktualne odpowiedzi.** Odpowiedź żądania wysłanego dla innego obiektu albo przed opuszczeniem formularza jest
  pomijana: nie zmienia formularza, nie daje toastu ani komunikatu, nie nawiguje i nie zdejmuje blokady nowszego
  żądania.
- **Opuszczenie w trakcie zapisu** (także Wstecz przeglądarki) pyta o niezapisane zmiany: „Zostań” zostawia blokadę
  i zwykły wynik zapisu, „Opuść bez zapisu” pomija odpowiedź (bez toastu i nawigacji).
- **Odczyt zastępujący formularz** („Odśwież” promocji, „Sprawdź stan”, „Odrzuć moje zmiany i pokaż stan z serwera”):
  w trakcie region `role="status"` mówi „Odświeżamy…”. Po 10 s bez odpowiedzi, błędzie sieci albo odpowiedzi innej niż
  200 blokada znika, formularz zostaje jak przed odczytem, a `role="alert"` „Nie udało się odczytać stanu. Spróbuj
  ponownie.” ma przycisk ponowienia; spóźniona odpowiedź jest pomijana. Szkic zastępuje dopiero odpowiedź 200.
- **Wynik zapisu.** 2xx z danymi: formularz pokazuje obiekt z odpowiedzi. 4xx to odmowa: 422 przy polach, 403 i 404
  komunikat, 409 bez automatycznego odczytu (komunikat z `detail`, dla wersji „Twoje zmiany zostają w formularzu.”;
  szkic, stan bazowy i wersja zostają), a 409, który mówi, że obiekt na serwerze jest inny (wersja,
  `promotion-not-editable`), ma przycisk „Odrzuć moje zmiany i pokaż stan z serwera”. Brak odpowiedzi przez 10 s, błąd
  sieci i każda odpowiedź 5xx to nieznany wynik.
- **Nieznany wynik zapisu.** `role="alert"` z fokusem: „Nie wiemy, czy zapis się powiódł. Twoje zmiany zostają
  w formularzu.”. Gdy żądanie trwa (minął limit), pola zostają zablokowane, żądanie nie jest przerywane, a jego
  odpowiedź działa jak zwykły wynik; komunikat ma „Sprawdź stan” (edycja) albo „Odblokuj formularz” (nowy obiekt). Gdy
  skończyło się błędem sieci albo 5xx, pola są odblokowane ze szkicem.
- **„Sprawdź stan”** czyta obiekt (odczyt jak wyżej) i porównuje żądanie zapisu zbudowane ze szkicu z chwili odpowiedzi
  odczytu z żądaniem zbudowanym tą samą funkcją z odpowiedzi, bez `version`: ściśle, pole po polu, daty jako momenty,
  listy w kolejności szkicu, wiersz wariantu bez identyfikatora po wartościach i tylko z wierszem utworzonym na
  serwerze. Zgodności nie ma, gdy ze szkicu nie da się zbudować żądania, gdy szkic zawiera wartość nadawaną przez serwer
  (początek „Od teraz”) albo gdy publikacja lub wycofanie nie ma w odpowiedzi statusu docelowego; przycięte
  spacje to brak zgodności (wyjątek: nowe teksty produktu, `docs/features/catalog-admin/spec.md`, „Panel
  (`apps/admin`)”). Zgodne: formularz przyjmuje obiekt z odpowiedzi, a region statusu mówi „Stan na serwerze odpowiada
  formularzowi.” do pierwszej zmiany szkicu. Niezgodne przy wersji stanu bazowego: „Zapisu nie widać na serwerze. Może
  jeszcze dotrzeć.”; przy innej wersji: „Na serwerze jest inna wersja niż ta, którą edytujesz.” z przyciskiem „Odrzuć
  moje zmiany i pokaż stan z serwera”. W obu szkic i wersja zostają, a pola są odblokowane; nieudany odczyt zostawia
  nieznany wynik.
- **Nowy obiekt.** „Odblokuj formularz” (albo koniec żądania błędem sieci lub 5xx) zostawia szkic z komunikatem „Nie
  wiemy, czy <obiekt> został utworzony. Wcześniejszy zapis może się jeszcze wykonać. Sprawdź listę przed ponownym
  zapisem.” i linkiem do listy (nowa karta). Kolejny zapis z 409 pola unikalnego, `sku-taken` albo
  422 zajętego SKU dostaje dopisek „Możliwe, że utworzył go Twój wcześniejszy zapis.”.
  Każdy zapis jednego formularza nowego obiektu wysyła ten sam `Idempotency-Key`
  (`docs/features/admin-idempotency/spec.md`): ponowienie z tą samą treścią zwraca obiekt utworzony wcześniej, a ze
  zmienioną treścią daje 409 z komunikatem z `detail`.
- **„Odrzuć” paska zapisu** przywraca stan bazowy, a wiedza o serwerze zostaje: nieznany wynik bez zdania o zmianach
  („Nie wiemy, czy zapis się powiódł.”), wynik „Sprawdź stan”, a po 409 jego kontekst (dla wersji „Na serwerze jest inna
  wersja niż ta, którą edytujesz.”, inaczej `detail`) z przyciskiem „Odrzuć moje zmiany i pokaż stan z serwera”
  o stałej etykiecie i z fokusem na komunikacie.
- **Nowszy zapis** nie kasuje nieznanego wyniku ani kontekstu 409, bo jego odmowa 4xx nic nie mówi o serwerze: w jego
  trakcie ich przyciski są nieaktywne, a po odmowie są widoczne obok jego błędów w słowach o wcześniejszym zapisie („Nie
  wiemy, czy wcześniejszy zapis się powiódł.”, „Wcześniejszego zapisu nie widać na serwerze. Może jeszcze dotrzeć.”);
  fokus stawia formularz (pierwszy błąd albo komunikat formularza). Kończą je potwierdzony sukces, zgodność, udane
  „Odrzuć moje zmiany i pokaż stan z serwera” i zmiana obiektu; nieznany wynik nowszego zapisu zastępuje poprzedni.
- **Spóźniona odpowiedź wcześniejszego zapisu** nie zmienia pól, wersji, stanu bazowego ani `dirty`, nie czyści
  komunikatów i blokady nowszego żądania i nie nawiguje. Sukces daje toast „Wcześniejszy zapis został wykonany.”, gdy
  formularz pokazuje ten sam obiekt; odmowa i błąd są pomijane.
- Panel nie rozstrzyga losu żądania bez odpowiedzi i nie ponawia go sam. Utworzenie nie ma klucza idempotencji, więc po
  nieznanym wyniku zapis ze zmienionym polem unikalnym może dać dwa obiekty (ostrzega o tym komunikat).

## Pulpit i Stan systemu

Pulpit (`/`, H1 „Pulpit”) korzysta z `GET /api/v1/admin/dashboard` (sekcje `catalog`, `queues` i `sales`; bez stanu systemu) i, dla pracowników z `orders.view`,
z `GET /api/v1/admin/orders?perPage=5`. Świeżość danych opisuje
`docs/features/dashboard-data-freshness/spec.md`: „Odśwież”, odświeżanie co 30 s wstrzymane w ukrytej karcie,
„Dane z 01.11.2026, 14:03:12” (pełna data i godzina w czasie polskim przez `formatDateTime`, `FreshnessBar`) i komunikat
błędu z czasem pokazanych danych; dotyczy kafli katalogu i „Ostatnich zamówień”.

- **Kafle KPI** (komponent `KpiTile`: `title`, `icon`, `tone` z par `kpi-*`, `value` sformatowane z liczby z API,
  opcjonalnie `footer` z etykietą i wartością oraz `to` dla kafla-linku, `estimated` (oznaczenie „ok.” przed wartością
  szacunkową), `description` (wyjaśnienie wartości, połączone z wartością przez `aria-describedby`) i `trend` (linia
  zmiany pod wartością w tonie `success`, `danger` albo wyciszonym); `CatalogTiles` składa kafle katalogu, `SalesTiles`
  kafle sprzedaży):
  - „Produkty”: `catalog.productCount` to szacunek bazy (`{value, estimated: true}`), pokazany jak na liście produktów, z „≈” przed liczbą i „szacunek” po niej (od miliona
    „≈ 10 mln szacunek”), link do `/products`; bez szacunku (`null`, baza jeszcze nie ma statystyk) kafel pokazuje „—”
    i opis „Liczba produktów będzie dostępna po aktualizacji statystyk bazy.”; bez stopki o zdjęciach (osobny kafel „Bez zdjęć”);
  - „Kategorie”: `categoryCount`, link do `/categories` (ekran kategorii dodaje ADMIN-FEATURES);
  - „Bez zdjęć”: kolejka `queues.productsWithoutImages` (`catalog.products.manage`; bez uprawnienia kafla nie ma), link do
    `/products?images=none`; stopka „Uzupełnij zdjęcia w formularzu produktu” tylko przy liczbie większej od zera.
  Liczba kolejki to `BoundedCount` (do 1000): „1000+” przy `capped`.
  Kafle sprzedaży (tylko z `reports.sales.view`, przy `sales` różnym od `null`): „Sprzedaż dziś”, „Sprzedaż 7 dni”, „Sprzedaż 30 dni”
  z przychodem, stopką „Zamówienia: N” i „śr. <kwota>” oraz trendem „+12,5% vs wczoraj” / „vs poprzednie 7 dni” /
  „vs poprzednie 30 dni” (zielony przy wzroście, czerwony przy spadku, „brak danych do porównania” bez okresu
  porównawczego); „Dziś” z opisem „Od północy do pełnej godziny, wg godzin zegara.”, a między 0:00 a 1:00 „—” z opisem
  „Pierwsze dane po 1:00”; pod kaflami „Dane do <godzina>”.
- **„Do obsługi”** (karta z listą linków z liczbami kolejek): każdy wiersz to ikona w pastelowym kółku, etykieta, opis,
  liczba kolejki (`todo-count`, „1000+” przy `capped`, „0” zostaje) i strzałka; wiersz bez kolejki (promocje, kody) nie ma
  liczby; widoczny według ról, a po wczytaniu pulpitu tylko gdy API dało jego kolejkę (nie `null`):
  - „Opłacone do wysłania” → `/orders?status=paid` (`orders.view`);
  - „Czekają na płatność” → `/orders?status=new` (`orders.pending_payments.view`);
  - „Zwroty pieniędzy” → `/orders?refund=pending` (`finance.refunds.manage`);
  - „Zwroty po terminie” → `/orders?refund=overdue` (`finance.refunds.manage`);
  - „Odrzucone w KSeF” → `/invoices?ksefStatus=rejected` (`finance.invoices.manage`);
  - „Stany magazynowe” (warianty bez stanu) → `/inventory?level=out_of_stock` (`inventory.stock.change`);
  - „Niski stan” → `/inventory?level=low_stock` (`inventory.stock.change`);
  - „Produkty bez zdjęć” → `/products?images=none` (`catalog.products.manage`);
  - „Aktywne promocje” → `/promotions?status=active` (`marketing.promotions.manage`);
  - „Kody rabatowe” → `/discount-codes?status=active` (`marketing.discount_codes.manage`).
  Pracownik widzi wiersz każdego swojego uprawnienia, każdy raz. Do czasu wczytania `/me` karty nie ma;
  do czasu wczytania pulpitu (i po błędzie jego pobrania) wiersze ról pokazują się bez liczb.
- **„Ostatnie zamówienia”** (z `orders.view`): tabela pięciu najnowszych i link „Wszystkie zamówienia →”.
  Kolumny: numer (link), klient, pozycje (`itemCount`), kwota, status. Data zamówienia jest drugą linią komórki
  „Klient”. „Pozycje” są kolumną tylko w karcie szerokiej na co najmniej 40 rem (container query na szerokości karty,
  nie okna: karta ma 2/3 albo całą szerokość pulpitu), węższa pokazuje liczbę pozycji jako trzecią linię komórki
  „Klient”. Tabela mieści się w karcie przy 1280 i 1440 px; gdy region mimo to się przewija (telefon), ma cień przy
  krawędzi, za którą jest dalszy ciąg, jak `DataTable` (wspólny kod `useScrollEdges` i `ScrollEdgeShadows`).
  Błąd tej karty nie psuje reszty pulpitu (komunikat w karcie z „Spróbuj ponownie”, a 403 bez ponowienia;
  nieudane odświeżenie zostawia pokazane zamówienia i podaje czas ich pobrania).
- Komunikat „Nie masz dostępu do tej strony.” po przekierowaniu ze strażnika (sekcja „Powłoka”).

**Stan systemu** (`/system`, H1 „Stan systemu”, uprawnienie `system.status.view`, pozycja menu w sekcji System, tylko do odczytu): dane
z własnego `GET /api/v1/admin/system` (bez danych sprzedażowych; pulpit nie uruchamia sond). Okruszki „Pulpit › Stan
systemu”: wersja aplikacji (7 znaków rewizji z `release`, tylko gdy build ją ustawił), usługi z polską nazwą (np. „Baza
danych (PostgreSQL)”, `labels.ts`; nieznana nazwa zostaje jak z API), etykietą „Działa” / „Nie działa” (status-success /
status-danger) i opóźnieniem, sekcja „Wiadomości” (kolejki w bazie, w tym „Zdarzenia do wysłania”; jedyne miejsce, które
pokazuje outbox) i tabela kolejek brokera (nazwa techniczna jak z API i liczba wiadomości, bez kolumny konsumentów:
worker odbiera przez `basic.get`, więc RabbitMQ zawsze podaje 0) w przewijanym regionie `role="region"`. Brak
odpowiedzi API zarządzania brokera to „Brak danych o kolejkach”, nie stan prawidłowy. Dane są pobierane przy wejściu
i po „Odśwież”, bez odpytywania co 30 s i bez nakładających się żądań; `FreshnessBar` pokazuje „Dane z 01.11.2026,
14:03:12” (czas polski przez `formatDateTime`), a nieudane odświeżenie zostawia dane i podaje ich czas. Pracownik bez
`system.status.view` dostaje z API 403, a ekran jest dla niego zablokowany strażnikiem. Ekran niczego nie zmienia: bez ponawiania
wiadomości, restartów, czyszczenia cache i przebudowy indeksu (diagnostyka techniczna: Grafana, Prometheus, Loki).

## Produkty

- **Lista** (`/products`, H1 „Produkty”): wyszukiwanie, filtr kategorii (Combobox z drzewa, niżej), filtr statusu
  (Select „Status”: Wszystkie, Szkice, Opublikowane), przycisk główny „Dodaj produkt” (`catalog.products.manage`). Kolumny:
  Produkt (miniatura 42 px albo szary placeholder tej samej wielkości z ikoną zdjęcia, nazwa jako link do formularza dla
  każdego pracownika, pod nią slug adresu wyliczony z nazwy), Kategoria (nazwa głównej), Warianty (`variantCount`), Status (etykieta), Ostatnia zmiana
  (data, pod nią godzina z sekundami), Akcje („Edytuj” tylko z `catalog.products.manage`, bo pozostali mają formularz
  tylko do odczytu, i „Podgląd w sklepie” dla opublikowanego, dla każdego pracownika: `<VITE_STORE_URL>/p<publicId>-<slug>` w nowej
  karcie). Poniżej 1024 px ukryta Kategoria, poniżej 900 px także Ostatnia zmiana. Po „Wyczyść filtry” fokus trafia
  na pole wyszukiwania.
- **Combobox kategorii** (`CategoryCombobox`: lista i formularz produktu, ceny i stany): pole z listą wyboru (Reka `Combobox`, rola `combobox` z nazwą z etykiety), opcje to kategorie z drzewa
  `useCategoryTree` w kolejności drzewa, każda z wcięciem według poziomu i pełną ścieżką w nazwie dostępnej
  („Turystyka › Biwak › Namioty”); wpisywanie filtruje po nazwie i ścieżce. Tryb wielokrotny (kategorie dodatkowe
  w formularzu) pokazuje wybrane jako etykiety z przyciskiem „Usuń: Namioty”. Brak nienazwanych przycisków (#250 F13).
  Po wyborze opcji myszą fokus jest w polu comboboxu (w oknie „Przenieś…” zostaje w oknie). Pole ma
  `aria-activedescendant` tylko przy otwartej liście z podświetloną opcją, nigdy z identyfikatorem elementu spoza DOM.
  Filtr listy (`deselectable`, tryb pojedynczy) nie ma przycisku czyszczenia: wybraną kategorię zdejmuje ponowny wybór
  tej samej albo „Wyczyść filtry”.
- **Formularz** (`/products/new`, `/products/:id`): H1 „Nowy produkt” albo nazwa produktu (także na ekranie błędu
  wczytania istniejącego produktu: „Nie udało się wczytać produktu”, nie „Nowy produkt”, #251 F9). Kolumna główna:
  „Dane produktu” (nazwa, krótki opis, klasa podatkowa jako Select z nazwą z etykiety, #250 F13 i P2 przeglądu),
  „Zdjęcia”, „Warianty”. Kolumna boczna: „Status” (etykieta, „Opublikuj” albo „Wycofaj z publikacji”, wyłączone przy
  niezapisanych zmianach z widocznym powodem „Najpierw zapisz zmiany.”; karta tylko dla zapisanego produktu),
  „Organizacja” (kategoria główna i dodatkowe).
  Na czas zapisu, publikacji, wycofania i odczytu stanu z serwera („Sprawdź stan”, „Odrzuć moje zmiany i pokaż stan z serwera”, „Spróbuj ponownie”) pola,
  wybór kategorii, edytor wariantów i zdjęcia (opis, kolejność, usuwanie, dodawanie plików) są wyłączone; karta „Ceny
  i stany” nie, bo ma własne żądania i nie należy do szkicu. Szkic zmienia tylko pracownik: 409 wersji zostawia go
  i nie czyta produktu sam, brak odpowiedzi przez 10 s, błąd sieci i 5xx to nieznany wynik zapisu (`FormSafetyNotices`).
  Zachowanie zapisu, błędów 409/422 i ról opisuje kod: `apps/admin/src/products/useProductForm.ts` i `apps/admin/src/auth/permissions.ts`.
- **Zdjęcia**: po usunięciu zdjęcia fokus przechodzi na przycisk usuwania zdjęcia, które zajęło jego miejsce, a bez
  następnego na „Dodaj zdjęcia”; po ukryciu wyniku wysyłania („Ukryj: <plik>”) na następny wynik albo „Dodaj zdjęcia”,
  nigdy na `body` (#250 F8); błąd wysyłania jest ogłaszany (`role="alert"` w wierszu pliku, #250 F14).
- **Warianty**: tabela wariantów jest przewijanym regionem (`role="region"` „Warianty produktu”, `tabindex="0"`).
  Usunięcie istniejącego wariantu i ostatniej osi („Usunąć oś Kolor?”) pyta przez `ConfirmDialog` z nazwą wariantu
  („Usunąć wariant czarny / 42?”) i polskim „Zamknij” (#251 F12); nowy, niezapisany wiersz znika bez pytania. Po
  usunięciu wiersza albo osi fokus trafia na nagłówek „Warianty”.

## Kategorie

Ekran `/categories` (działanie: `docs/features/admin-features/spec.md`, „Ekran „Kategorie””) łączy trzy ekrany wzorca:
ramę, pasek narzędzi, kolumny i przyciski akcji listy kategorii (`apps-ecommerce-categories`), węzeł drzewa ze skórki
jsTree (`plugins-tree-view`: kropkowane linie poziomów, trójkąt rozwijania, folder wypełniony i otwarty, dokument dla
liścia, zaznaczenie i cel „do środka” na tle `interface`/15 z promieniem 4 px, menu kontekstowe) i uchwyt przeciągania
(`plugins-sortable`, 16 px, kursor przesuwania, najechanie w kolorze `interface`). Okna dodania, edycji i przeniesienia
mają układ „Add New Category” (48 rem, nagłówek nad przerywaną linią, pola po dwa w rzędzie, stopka nad linią).

Odstępstwo (funkcja, zaakceptowane przez właściciela 2026-12-13, D3 planu drzewa): zamiast trójkątnego znacznika jsTree
linia 2 px w kolorze `interface` z kółkiem na początku, zaczynająca się na wcięciu poziomu docelowego, bo przy
przenoszeniu na wyższy poziom trójkąt nie pokazuje, na którym poziomie kategoria wyląduje.

## Ekrany cen, stanów, promocji, kodów i zamówień

Stany magazynowe, promocje i kody rabatowe oraz zamówienia (lista i szczegóły z osią czasu) stoją na standardach
z tego dokumentu; ich wygląd i zachowanie opisuje `docs/features/admin-screens/spec.md`.

Zamówienia odtwarzają ekrany Paces `apps-ecommerce-orders` i `apps-ecommerce-order-details` (działanie:
`docs/features/order-management/spec.md`, „Panel”): kafle kolejek jak `OrderStatisticWidget` (siatka do pięciu
kolumn), lista ze zwartymi filtrami z ikoną, szczegóły w siatce 3 + 1 z kartą podsumowania (nagłówek z datą, stanami
i przyciskami, tabela z obramowaniem i wierszami sum jak w „Order Summary”) i historią jak „Shipping Activity”.
Odstępstwa (funkcja):

- H1 zostaje „Zamówienie numer” jak na pozostałych ekranach szczegółów, więc nagłówek karty nie powtarza numeru;
  fokus po operacji wraca na H1, bo przyciski stoją w nagłówku karty i znikają z przejściem.
- Brak kolumny zaznaczania, akcji edycji i usuwania oraz awatara klienta (panel nie ma zaznaczania, zamówienia się nie
  edytuje ani nie usuwa); zamiast metody płatności kolumna i filtr „Dostawa” (wartość operacyjna dla magazynu).
- Wiersze sum pokazują tylko to, co liczy API (netto, VAT, brutto, rabaty, dostawa), bez „Sub Total” i podatku
  w procentach; ostatni wiersz to „Razem brutto”.
- „Faktury” są w kolumnie bocznej, a „Płatności” i „Kompletacja” w głównej, bo Paces ich nie ma.
- „Płatność” na liście zawiera też „Zwroty pieniędzy” i „Zwroty po terminie” (zamiast przełączników), a filtr
  „Data” ma okresy i „Własny zakres” z polami „Od” i „Do”.

Klienci odtwarzają tabelę klientów Paces (`apps-ecommerce-customers`: awatar z inicjałami w kolorze, e-mail, telefon,
daty, liczby, akcja „Zobacz”) i karty szczegółów zamówienia: „Klient” jak „Customer Details” (awatar 44 px, data
pierwszego zamówienia w miejscu „Since”, lista kontaktu z ikonami w okręgach), „Zapisane adresy” jak „Shipping Address” (znaczek „Domyślny” jak „Primary
Address”), „Dane do faktury” jak „Billing Details”, „Podsumowanie” jak siatka „Basic Information” profilu pracownika.
Odstępstwa (funkcja): bez kafli KPI, zaznaczania, edycji i usuwania (panel klientów tylko czyta); filtr listy
faktur i zgłoszeń po kliencie pokazuje znacznik z linkiem do karty i przyciskiem zdjęcia filtru (`CustomerFilterMarker`).

## Responsywność

- ≥ 1280 px: pełny układ; formularze w dwóch kolumnach.
- 1024–1279 px: sidebar stały, formularze w jednej kolumnie.
- < 1024 px: sidebar jako szuflada wysuwana z lewej (z tłem przyciemniającym), przycisk „Menu” w topbarze.
- 768 px: lista pokazuje nazwę, status i akcje bez przewijania w poziomie (kolumny niższego priorytetu ukryte według
  sekcji ekranów); pulpit i formularze w jednej kolumnie.
- 375 px: każde okno mieści się w ekranie; lista i szczegóły zamówienia są zaprojektowane pod telefon;
  pozostałe ekrany nie są projektowane pod telefon, ale spełniają regułę 320 px.
- 320 px (WCAG 1.4.10, reflow): na każdym ekranie panelu i w każdym jego oknie przy szerokości 320 px CSS
  (wysokość 640 px) strona nie przewija się w poziomie, a każda informacja i każda funkcja ekranu jest dostępna: menu przez szufladę,
  pola i przyciski formularzy w jednej kolumnie, pasek zapisu z przyciskami w całości widoczny, ukryte kolumny jako
  linie komórki głównej, tabele szersze od ekranu przewijane w swoim regionie dostępnym z klawiatury (wyjątek tabel
  danych). Tekst nie jest obcinany bez dostępu do pełnej wartości (podpowiedź albo zawijanie).

## Dostępność

Panel nie musi spełniać WCAG; zachowuje: widoczny fokus, link „Przejdź do treści”, nazwy
dostępne każdej kontrolki (także ikon, comboboxów i przycisków rozwijania), kolejność fokusu zgodna z układem (wyjątek: w formularzach produktu, promocji i kodu rabatowego oraz na szczegółach
zamówienia i karcie klienta kolumna boczna stoi w DOM przed główną, więc Tab zaczyna od niej), fokus nigdy nie spada na `body` po akcji (zmiana strony: powłoka przenosi go na H1 nowej strony,
sekcja „Powłoka”; zamknięcie okna, błąd, usunięcie elementu), cele kliknięcia co
najmniej 24 × 24 px, komunikaty statusu przez `role="status"`/`aria-live`, błędy przez `role="alert"`, język `pl`
(`<html lang="pl">`), polskie nazwy wszystkich elementów komponentów (żadnego „Close”).

## Zachowane funkcje

Migracja nie usunęła żadnej funkcji ani informacji panelu. Funkcje, które mają teraz inny sposób wykonania:

| Funkcja | Sposób wykonania |
|---|---|
| nazwa pulpitu, „Stan systemu” | „Pulpit” w menu i H1; „Stan systemu” na `/system` z treścią, odświeżaniem i świeżością danych |
| powrót do listy | okruszki z linkiem do listy |
| filtry statusu (produkty, promocje, kody) | Select z wartościami: Wszystkie i statusy |
| opuszczenie formularza z niezapisanymi zmianami, usunięcie wariantu | okna strażnika zmian i `ConfirmDialog` (produkt, promocje, kody) |
| wynik zapisu, publikacji i wycofania | toast i fokus według „Standardu formularza” (produkt, promocje, kody, ceny, stany, zamówienia) |
| wejście pracownika bez `orders.view` na `/orders` | strażnik trasy i komunikat na pulpicie (403 widoku zostaje jako zabezpieczenie) |
| role i wylogowanie w topbarze | nazwy ról Shop i „Wyloguj” w menu konta |
| teksty pustych list | teksty ze „Standardu listy” (wszystkie listy) |
| kolumny tabel przy każdej szerokości | kolumny niższego priorytetu jako linie komórki głównej na wąskim ekranie (wszystkie listy) |

Spis funkcji panelu (sprawdza go weryfikacja całej zmiany; każda pozycja ma test, który ją wykonuje):

- **Powłoka**: menu według uprawnień (ukrywanie do wczytania `/me`), nazwa i role pracownika, wylogowanie, wylogowanie po
  15 min bezczynności, błąd wczytania pracownika, problem z logowaniem z „Zaloguj ponownie”.
- **Pulpit i Stan systemu**: liczniki katalogu (szacunkowa liczba produktów, kategorie, bez zdjęć z ostrzeżeniem), kafle sprzedaży z porównaniem (tylko z `reports.sales.view`), kolejki „Do obsługi” z liczbami, usługi ze stanem
  i opóźnieniem, zdarzenia outboxu, kolejki (nazwa, wiadomości, konsumenci), porównanie indeksu, „Odśwież”,
  odświeżanie co 30 s z pauzą w ukrytej karcie, „Dane z …”, błąd z czasem danych.
- **Produkty**: wyszukiwanie od 2 znaków, filtr kategorii (z podkategoriami) i statusu, stronicowanie, miniatury, link
  do edycji, „Dodaj produkt” według uprawnienia `catalog.products.manage`; formularz: nazwa, krótki opis, kategoria główna i dodatkowe, klasa podatkowa, zdjęcia (wysyłanie wielu po kolei
  ze statusem i ponowieniem, limit 10, alt, usunięcie, błędy 422 zdjęć), warianty (osie 0–2, zmiana nazwy,
  przestawianie, usuwanie, wiersze 1–100, blokada osi po publikacji z wyjaśnieniem, błędy sekcji), zapis, publikacja,
  wycofanie, obsługa 409 i 422, tryb tylko do odczytu, ignorowanie odpowiedzi po opuszczeniu.
- **Ceny**: zmiana ceny (`pricing.prices.change`) z obsługą wersji, 409 i blokady promocją oraz historia ceny z „Pokaż więcej”
  i źródłem zmiany w karcie „Ceny i stany” formularza produktu; eksport cen „Eksportuj ceny” na liście produktów.
- **Stany**: wyszukiwanie, filtr kategorii, stronicowanie, fizyczny, zarezerwowany i dostępny stan, poziom, wariant bez
  rekordu („—”), przyjęcie z kluczem idempotencji, korekta z powodem i notatką, obsługa 409 i 422, historia z „Pokaż
  więcej” i ponowieniem kolejnej strony.
- **Promocje**: lista z filtrem statusu, formularz (nazwa, procent, początek „od teraz”, koniec, warianty: „Dodaj
  wariant”, „Dodaj cały produkt”, usuwanie, „Wariant usunięty”, kolizje z inną promocją), reguły edycji według
  statusu, „Zakończ teraz”, „Usuń”, tylko odczyt, czas `Europe/Warsaw`.
- **Kody rabatowe**: lista z filtrem statusu i wyszukiwaniem po początku kodu (limit 32 znaków z komunikatem),
  kolumny kodu, rabatu, minimum, okresu, użyć i statusu, formularz z regułami pól (`termsLocked`, `limitLocked`),
  kwoty w złotych, obsługa 409 i 422.
- **Zamówienia**: lista z filtrami statusu, płatności (z wyborem zwrotów: kwota, termin, „Po terminie”), dostawy i daty, wyszukiwaniem po
  Enterze i stronicowaniem; szczegóły: kontakt, adres, pozycje z promocją i rabatem z kodu, sumy, daty statusów,
  termin płatności dla `new`, powód anulowania, historia z aktorem i notatką, zwrot (kwota, termin, wykonanie,
  płatność do zwrotu), przejścia z `allowedTransitions` z notatką (wymaganą przy anulowaniu i zwrocie), wykonanie
  zwrotu, obsługa 409, 422 i 403, 404 z linkiem do listy.

Testy composables sprawdzają te funkcje; stronicowanie listy produktów sprawdzają testy `useCursorPager`.

## Dopasowanie wyglądu do wzorca

Audyt 2026-12-10 (każdy ekran przy 1440 i 375 px obok wzorca) pokazał różnice, które usuwa się we wspólnych
elementach, więc jedna zmiana poprawia wszystkie widoki:

| Priorytet | Element | Zmiana |
|---|---|---|
| 1 | odstępy (`AppLayout`, siatki widoków) | 12 px między kartami i kolumnami |
| 1 | `Card`, `FormSection` | nagłówek z przerywaną linią, opis i akcje karty, treść 20 px |
| 1 | wagi kroju (`tokens.css`) | według „Tokeny i typografia”: nazwy, etykiety i przyciski 500 |
| 1 | `Button`, `Input`, `SelectTrigger` | 37 px; przyciski obrysowane z ramką pól |
| 1 | `RowActions` | 30 px, jasna ramka |
| 1 | `ListToolbar` i paski list | jeden rząd, nazwa filtra w liście wyboru |
| 2 | `ListPager` | kwadraty 30 px, bieżąca strona wypełniona |
| 2 | `Badge` | 12 px 500, mniejszy odstęp |
| 2 | pulpit | gęstsza siatka, „Odśwież” i świeżość danych w nagłówku karty, wyrównane wysokości |
| 2 | formularze | krótkie pola po dwa w rzędzie |
| 2 | szczegóły zamówienia, faktury, klienta, pracownika | akcje w nagłówku karty |
| 3 | `ListEmpty`, komórki tabel | pusty stan z ikoną; „—” zamiast pustej komórki |

W tym samym epiku: zawijanie długich nazw i tytułów okien (#573, #574, #628, `DialogTitle` bez `leading-none`,
#581 F8), szerokość podpowiedzi (#576), tabela cen i stanów w formularzu produktu (#629), tabela „Stanu systemu”
(#827), układ kwot zamówienia (#581 F3), jeden wygląd komunikatu błędu (#581 F11) i punkty #867 o długim tekście
i pagerze w niskich oknach. Ekrany logowania i odzyskiwania hasła są poza tym dopasowaniem.

## Zgłoszenia zamykane przez epik

Zgłoszenie trafia do `Closes` końcowego PR tylko wtedy, gdy jego weryfikacja (kolumna „Weryfikacja”: kryterium
akceptacji z treści zgłoszenia przeniesione do testu) przechodzi na HEAD gałęzi epiku. Raport weryfikacji ma
tabelę: zgłoszenie, test, wynik. Zgłoszenie bez pozytywnego wyniku jest usuwane z `Closes` końcowego PR i zostaje
otwarte z komentarzem, czego brakuje; właściciel sprawdza tę tabelę przed merge'em.

| Issue | Co zamyka | Gdzie | Weryfikacja |
|---|---|---|---|
| #250 | F8 fokus po zdjęciach, F11 kontrast przycisków, F13 nazwy rozwijania kategorii, F14 ogłaszanie błędu uploadu, F16 fokus po wyniku akcji | Produkty, Standard formularza | testy komponentów F8, F14, F16; E2E: axe na `/products` i formularzu bez `color-contrast` i bez nienazwanych przycisków |
| #251 | F9 nagłówek błędu produktu, F10 stare wiersze po błędzie, F12 okno usunięcia wariantu, F15 aktywny „Dashboard” | Produkty, Standard listy, Powłoka | testy komponentów F9, F10, F12; F15 `AppMenu.test.ts` |

Zgłoszenia #135, #260, #261, #272, #273, #304, #336, #337, #343, #393, #446, #507 i #508 zamyka ADMIN-SCREENS (#462),
których specyfikacja (`docs/features/admin-screens/spec.md`) ma ich tabelę weryfikacji.

## Weryfikacja UX i odbiór

- **Testy automatyczne** (CI): kryteria akceptacji niżej, w tym axe przy 1280 i 768 px, reflow przy 320 px i okna
  przy 375 px.
- **Weryfikacja interfejsu** (skill `qa`, agent `verifier`) ocenia każdy ekran panelu przy 1280, 768 i 375 px:
  - użyteczność i dostępność;
  - wygląd według tej specyfikacji (tokeny, układ powłoki, karty, kafle, tabela, pasek zapisu, okna) na zrzutach
    ekranu każdego ekranu i otwartego okna;
  - przejście samą klawiaturą każdego ekranu (Tab i Shift+Tab przez wszystkie elementy, Enter i spacja na
    przyciskach, Escape w oknach i szufladzie, strzałki w menu i listach wyboru): kolejność zgodna z układem, fokus
    zawsze widoczny i nigdy na `body`, brak pułapek fokusu poza oknami;
  - reflow przy 320 px.
  Zrzuty (każdy ekran przy 1280, 768 i 375 px) trafiają do katalogu wyników weryfikacji poza repo, a raport
  wskazuje ich ścieżkę.
- **Odbiór przez właściciela** przed merge'em końcowego PR epiku, na stosie z gałęzi epiku:
  - przegląd zrzutów z weryfikacji (wygląd po migracji względem wzorca);
  - ręczne przejście klawiaturą: logowanie, menu i szuflada, pulpit i „Stan systemu”, lista produktów z filtrem
    i paginacją, edycja produktu z zapisem, publikacją, usunięciem wariantu i opuszczeniem bez zapisu, przejście
    z menu na każdy ekran panelu;
  - tabela weryfikacji zgłoszeń z raportu weryfikacji.

## Kryteria akceptacji

1. Pakiety interfejsu w `apps/admin/package.json` to dokładnie te z tabeli „Biblioteka komponentów”, a ich licencje
   (MIT, ISC albo Apache-2.0) i wersje są w ADR `docs/adr/admin-ui-library.md`; pakietów dawnej biblioteki nie ma
   w `package.json` i żaden plik `src/` ich nie importuje (blokuje to `no-restricted-imports`).
2. Tokeny mają wartości z tabeli „Tokeny i typografia”; klasa `dark` na `<html>` (wybór „Ciemny” w topbarze,
   zapamiętany po przeładowaniu) daje wartości z kolumny „Ciemny”.
3. ESLint zgłasza błąd dla `bg-[#fff]`, `text-[rgb(0,0,0)]`, `border-[color:red]` i `bg-[oklch(0.5_0.1_50)]`
   w klasie szablonu `.vue` i w łańcuchu w `<script>`/`.ts`, dla `bg-red-500` (nieznana klasa), dla statycznego
   `style="color: red"` i dla bloku `<style>` w dowolnym pliku `.vue` i dla koloru w dowolnym pliku `src/` (także `src/main.ts`); nie zgłasza go
   dla klas z tokenów (`bg-card`, `text-muted-foreground`). Test reguł sprawdza identyfikator reguły i liczbę błędów
   w każdym przypadku oraz to, że `eslint.config.js` nie ma listy plików wyłączonych z reguł.
4. Hanken Grotesk ładuje się z plików panelu (`tests/fonts.test.ts`: `@font-face` bez adresów zewnętrznych i z deklaracją
   `font-display: swap`),
   a `apps/admin/THIRD_PARTY_NOTICES.md` ma wpis licencji OFL z adresem źródła, wersją i SHA-256 plików.
5. Test E2E `e2e/tests/admin-design.spec.ts` uruchamia axe z regułami `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`,
   `wcag22aa` bez `color-contrast` przy 1280 i 768 px na ekranach: Pulpit, lista produktów, formularz produktu (także z oknem niezapisanych
   zmian), otwarta szuflada menu i menu konta, i nie dostaje żadnego naruszenia.
6. Pierwszy Tab na każdej stronie panelu trafia na „Przejdź do treści”, a Enter
   przenosi fokus do `<main>`; na `/orders/<id>` tylko „Lista zamówień” ma `aria-current="page"`, a „Pulpit” nie jest
   wyróżniony na żadnej trasie poza `/`; przy 768 px sidebaru nie ma, „Menu” otwiera szufladę, `Escape` ją zamyka
   i fokus wraca na „Menu” (testy komponentów: `AppLayoutFocus.test.ts`, `AppMenu.test.ts`).
7. Przy 768 px na liście produktów przyciski akcji pierwszego wiersza i jego status są w całości widoczne w oknie bez
   przewijania czegokolwiek w poziomie, a `scrollWidth` dokumentu równa się `clientWidth`.
8. Przy 375 px każde okno tego epiku (usunięcie wariantu, niezapisane zmiany, szuflada, menu konta) mieści się
   w szerokości ekranu (`x ≥ 0`, `x + width ≤ 375`).
9. Lista z adresu: `/products?q=buty&status=published&perPage=10` pokazuje wypełnione wyszukiwanie, filtr statusu
   i 10 wierszy; zmiana filtra zmienia adres bez nowego wpisu historii; „Wyczyść filtry” wraca do `/products`.
   Test Vitest `useListUrlState` sprawdza odczyt, zapis, nieznaną wartość, nieistniejącą kategorię, za krótkie `q`,
   zmianę rozmiaru strony i zmianę `route.query` z zewnątrz przy zamontowanym widoku (jedno żądanie, pierwsza
   strona).
10. Po błędzie 500 listy produktów przy zmianie zapytania nie ma wierszy ani pagera, jest komunikat z „Spróbuj
    ponownie”; po błędzie sąsiedniej strony wyświetlona strona zostaje; po ponowieniu z 403 fokus jest na komunikacie,
    nie na `body` (testy `useCursorPager`, `ListPager` i listy produktów). `useProductList` nie ma już własnego stosu
    kursorów.
11. „Pokazano 26–50” na drugiej stronie listy produktów przy 25 na stronę; „Następna strona” zostaje z fokusem
    po przejściu, a na ostatniej stronie fokus przechodzi na „Poprzednia strona” (test komponentu).
12. Pusta lista produktów bez filtrów pokazuje „Nie ma jeszcze produktów.”, a z filtrami „Brak wyników dla wybranych
    filtrów.” z „Wyczyść filtry” (test komponentu).
13. Formularz produktu: pasek zapisu pojawia się po pierwszej zmianie (dla nowego od początku) i znika po zapisie;
    pole z fokusem przewinięte do dołu obszaru nie jest zasłonięte paskiem; przejście na inną trasę z niezapisanymi zmianami pyta oknem i „Zostań” zostawia formularz; zamknięcie
    karty ostrzega poza wylogowaniem (testy komponentu).
14. Okna potwierdzenia: usunięcie wariantu ma okno z nazwą wariantu i czerwonym przyciskiem skutku; `Escape` zamyka
    i fokus wraca na wyzwalacz; po publikacji, wycofaniu i usunięciu wariantu fokus jest na nagłówku karty („Status”,
    „Warianty”), nie na `body` (testy komponentów).
15. Toast pojawia się po zapisie, publikacji i wycofaniu produktu (testy komponentu); E2E `catalog-admin` sprawdza,
    że zapis jest ogłoszony w regionie `aria-live`.
16. Pulpit: „Odśwież”, „Dane z …” i odświeżanie co 30 s wstrzymane w ukrytej karcie działają (testy
    `dashboard-data-freshness` przechodzą dla pulpitu i dla `/system`); kafel „Produkty” jest linkiem do `/products`;
    „Do obsługi” pokazuje wiersze według uprawnień z sekcji pulpitu (test komponentu dla każdego uprawnienia); „Ostatnie zamówienia”
    pokazuje do 5 zamówień z `itemCount` pracownikom z `orders.view` i nie wysyła `GET /orders` pracownikowi bez niego.
17. `/system` dla pracownika z `system.status.view` pokazuje usługi z „Działa”/„Nie działa” i „Zdarzenia czekające na wysłanie”; kryteria
    świeżości z `dashboard-data-freshness` przechodzą na tym ekranie; pracownik bez `system.status.view` albo `orders.view` wchodzący na `/system` albo
    `/orders` ląduje na pulpicie z komunikatem „Nie masz dostępu do tej strony.”, który nie wraca po przeładowaniu.
18. Topbar: Enter w polu „Szukaj produktu” z „buty” przechodzi do `/products?q=buty` (także gdy lista produktów jest
    już otwarta: lista pokazuje wyniki dla „buty” od pierwszej strony); Enter z „b”, z samymi spacjami albo ze 101
    znakami nie zmienia trasy, a fraza „b” i 101 znaków pokazują „Wpisz od 2 do 100 znaków.”; link „Sklep” ma adres
    z `VITE_STORE_URL` i otwiera nową kartę; topbar pokazuje nazwy ról Shop. `docker/40-admin-config.sh` bez `VITE_STORE_URL`
    kończy start błędem z nazwą zmiennej, także dla pustej wartości i białego znaku, a z czterema zmiennymi zapisuje
    `config.js` z czterema kluczami (test `infra/k8s/tests/test_admin_config.py` uruchamia skrypt w `sh`
    z katalogiem wyjścia w katalogu tymczasowym; biegnie w `make -C infra/k8s check`); `test_workloads.py` i test
    dymny sprawdzają `VITE_STORE_URL` w środowisku kontenera i w `/config.js`.
19. Listy z adresu: `/orders?status=paid` i `/orders?refund=pending` pokazują przefiltrowaną listę zamówień,
    `/promotions?status=active` i `/discount-codes?status=active` przefiltrowane listy; wybór w menu „Zwroty do
    wykonania” na otwartej liście zamówień przełącza ją bez przeładowania; nieznana wartość jest pomijana (testy
    komponentów i E2E dla zamówień).
20. Istniejące testy E2E panelu (`catalog-admin`, `price-change`, `stock-receipt`, `promotions`, `discount-codes`,
    `order-management`, `staff-dashboard`) przechodzą z nawigacją przez menu.
21. Reflow (WCAG 1.4.10): test E2E przy 320 × 640 px na każdym ekranie i oknie z kryterium 5 sprawdza, że
    `scrollWidth` dokumentu równa się `clientWidth`, że każdy przycisk, link i pole ekranu (także pasek zapisu
    i akcje wierszy) da się osiągnąć Tabem i jest w całości widoczny po przewinięciu do niego (`scrollIntoView`),
    a menu otwiera się z szuflady.
22. Zachowane informacje: przy 768 i 320 px kategoria i ostatnia zmiana pierwszego wiersza listy produktów są widoczne
    w komórce głównej (E2E).
23. Zachowane funkcje: każda pozycja spisu z sekcji „Zachowane funkcje” (Powłoka, Pulpit i Stan systemu, Produkty, Ceny,
    Stany, Promocje, Kody rabatowe, Zamówienia) ma test (jednostkowy albo E2E), który ją wykonuje.
24. Każde zgłoszenie z linii `Issues` (poza #460) ma test z kolumny „Weryfikacja” w sekcji „Zgłoszenia zamykane przez
    epik”, nazwany numerem zgłoszenia (np. `#251` w nazwie testu), więc raport weryfikacji może wypisać wynik
    każdego.
25. Skill `ui` opisuje ocenę panelu przy 1280, 768
    i 375 px, ocenę wyglądu na zrzutach każdego ekranu, przejście samą klawiaturą, reflow przy 320 px i tabelę
    weryfikacji zgłoszeń epiku w raporcie; testy skryptów (`.github/scripts/script-tests.sh`) przechodzą.
26. Przechodzą `make check`, `make -C apps/admin test`, `make e2e` i `make -C infra/k8s check`.

## Dokumenty opisujące funkcję

- `docs/adr/admin-ui-library.md`, `docs/vision.md` (tabela „Aplikacje”), `README.md` (tabela stosu), `CLAUDE.md`
  (linia `apps/admin` w „Struktura”).
- `apps/admin/CLAUDE.md`: nagłówek ze stosem, „Struktura” (`src/components/ui`, `src/components/list`, `src/styles`,
  `src/layout`, ekran „Stan systemu”, `VITE_STORE_URL`), „Wygląd” (tokeny, reguła koloru, komponenty shadcn-vue,
  ikony Lucide, standard listy, formularza i okien), „Konfiguracja” (cztery adresy).
- `docs/features/walking-skeleton/spec.md`: „Layout i dashboard” (pulpit i osobny ekran „Stan systemu”) i tabela
  zależności panelu.
- `docs/features/catalog-admin/spec.md` (wynik akcji: toast i fokus według tej specyfikacji; okno potwierdzenia
  wariantu; strażnik niezapisanych zmian), `docs/features/order-management/spec.md` (strażnik trasy przed 403 przy
  bezpośrednim adresie, filtry listy z adresu).
- `docs/features/dashboard-data-freshness/spec.md`: zachowanie dotyczy pulpitu i ekranu „Stan systemu”.
- `.claude/skills/ui/SKILL.md`: panel oceniany przy 1280, 768 i 375 px,
  także wizualnie według tej specyfikacji (tokeny, układ, standard listy i formularza) na zrzutach każdego ekranu,
  z przejściem samą klawiaturą i sprawdzeniem reflow przy 320 px, nie tylko pod kątem użyteczności i dostępności
  (sekcja „Weryfikacja UX i odbiór”).
- `apps/admin/docker/security-headers.conf` (komentarz o `style-src`), `apps/admin/THIRD_PARTY_NOTICES.md` (licencja
  kroju).
- Testy E2E panelu: `e2e/support/staff-login.ts` czeka na nagłówek „Pulpit”; pomocnicze i testy nawigujące przez menu
  (`catalog-admin.ts`, `panel-orders.ts`, `price-change.ts`, `promotions.ts`, `discount-codes.ts`,
  `stock-receipt.spec.ts`) używają pozycji nowego menu (m.in. przez `e2e/support/panel-menu.ts`).

## Decyzje

Podjęte przez właściciela 2026-11-12: dwa epiki (ten bez API, potem ADMIN-FEATURES); panel używa Tailwind
CSS 4 i shadcn-vue (Reka UI, Lucide); ciemny sidebar z grupami i zagnieżdżonym menu, okruszki,
pastelowe kafle KPI z kropką w stopce. Wzorzec wyglądu wybrany 2026-12-06 (sekcja „Wzorzec wyglądu”):
płaskie białe karty bez cienia, granatowy sidebar, szary pasek tytułu strony, granatowe linki i przyciski główne
z białym tekstem, pomarańcz tylko w znaku Worf. Szczegółowe decyzje:

- D1. Lista zależności z sekcji „Biblioteka komponentów” oraz ADR.
- D2. Krój Hanken Grotesk (ze wzorca wyglądu, decyzja 2026-12-06) z plików w repo zamiast Outfit sklepu albo kroju
  systemowego.
- D3. Migracja nie usuwa żadnej istniejącej funkcji (sekcja „Zachowane funkcje”). Elementy wzorca bez danych albo
  funkcji w API nie są pokazywane w tym epiku: powiadomienia, liczniki w menu,
  KPI i wykres sprzedaży, „Najczęściej kupowane”, kolumny SKU, Stan, Cena i Zamówienia na liście produktów,
  przełącznik siatka/lista, filtr zakresu cen, menu „Nowy”, ustawienia, szybkie akcje, pozycje Klienci,
  Kategorie, Raporty i Dziennik zmian; zaznaczanie list.
- D4. Lista produktów nie ma rzędu kafli KPI; kafle są tylko na pulpicie.
- D5. Pole wyszukiwania w topbarze szuka produktów (przejście do listy z frazą 2–100 znaków; krótsza nie nawiguje
  i pokazuje podpowiedź).
- D6. Nowa zmienna `VITE_STORE_URL` (compose i chart) dla linku „Sklep” i akcji „Podgląd w sklepie”.
- D7. Telefon: lista i szczegóły zamówienia zaprojektowane pod telefon, okna mieszczą się na ekranie,
  a każdy ekran spełnia reflow przy 320 px (WCAG 1.4.10) z dostępem do wszystkich informacji i funkcji.
- D8. Zawartość pulpitu: kafle katalogu, kafle sprzedaży (tylko z `reports.sales.view`), „Do obsługi” jako linki według uprawnień, „Ostatnie zamówienia”; „Stan systemu” na
  `/system` tylko z `system.status.view`.
- D9. Rozmiary strony 10/25/50, domyślnie 25 (Stany: 10 produktów); filtry w adresie, pozycja stronicowania nie.
- D10. Strażniki tras `/orders` i `/system`.
- D11. Zgłoszenia z opisu epiku są zamykane w całości (także #250, #260, #304, #337 i #393, w opisie „częściowo”);
  każde zamyka dopiero pozytywny wynik jego weryfikacji (sekcja „Zgłoszenia zamykane przez epik”). Ten epik zamyka
  #250 i #251, pozostałe zamyka ADMIN-SCREENS.
- D12. Weryfikacja UX według sekcji „Weryfikacja UX i odbiór”: skill `qa` i agent `verifier` przy 1280, 768 i 375 px (także
  wizualnie i przejściem klawiaturą), zrzuty ekranu każdego ekranu do przeglądu, ręczne sprawdzenie klawiaturą przez
  właściciela przy odbiorze.
- D13. TanStack Table nie jest w panelu: `DataTable` stoi na komponencie `Table` shadcn-vue, a sortowanie to `Select`
  „Sortuj” z kluczami API, bez modelu tabeli.
- D14. Podział na dwie części (2026-11-12): ten dokument (fundament, powłoka, pulpit, „Stan systemu”, produkty,
  standardy) i ekrany cen, stanów, promocji, kodów i zamówień (`docs/features/admin-screens/spec.md`).
- D15. Wzorzec wyglądu jest nadrzędny (2026-12-10): panel odtwarza jego wygląd; odstępstwo tylko wtedy, gdy wymaga go
  rzeczywista potrzeba funkcjonalna panelu albo obsługa klawiatury, etykiety i widoczny fokus, i każde jest opisane
  w tej specyfikacji z powodem. Bez własnych wariantów stylistycznych. Filtr listy pokazuje swoją nazwę w polu wyboru
  („Status: Wszystkie”), bo pole bez widocznej etykiety po wyborze wartości nie mówi, co filtruje. Szary topbar i jednorzędowy pasek filtrów zaakceptowane; na telefonie pasek zostaje
  responsywny (sekcja „Wzorzec wyglądu”). Sidebar zwijany do ikon i topbar przeprojektowany jak we wzorcu, bez jego
  funkcji demonstracyjnych; na telefonie sidebar jest wysuwaną szufladą.

## Poza zakresem

Każda zmiana API i klienta TS (liczniki wyników, kolejki z liczbami, filtr „bez zdjęć”,
filtr poziomu stanu, klienci, kategorie, akcje masowe, eksport, wyszukiwarka globalna Ctrl+K, dziennik zmian,
wyszukiwanie częściowe zamówień): ADMIN-FEATURES (#461). Wygląd
strony logowania Keycloaka. Ostrzeżenie przed wylogowaniem po bezczynności. Cena i stan w formularzu produktu
(ADMIN-FEATURES). Pełna wersja na telefon poza listą i szczegółami zamówienia.

## Ryzyka

- **Regresje zachowania.** Widoki mają dużo dopracowanego zachowania (fokus, wersje, 409, idempotencja). Logika zostaje
  w composables z testami; widoki zmieniają szablon, a ich testy używają ról, etykiet i `data-testid`.
- **Reka UI w jsdom.** Okna i listy wyboru Reka UI używają pozycjonowania i zdarzeń wskaźnika, których jsdom nie ma
  w pełni; testy komponentów używają atrap (`ResizeObserver`, `scrollIntoView`, przechwytywanie wskaźnika)
  w `tests/setup/jsdom-mocks.ts`.
- **Agent UX** przegląda panel przy 1280, 768 i 375 px; nie zastąpi oceny wyglądu i ręcznego przejścia klawiaturą
  przez właściciela na żywym stosie, dlatego odbiór ma oba kroki.
- D16. Przegląd wyglądu 2026-12-13 (epik ADMIN-SHELL): panel nie musi spełniać WCAG, więc kolory, ramki i kontrast
  są z Paces bez poprawek; zostają klawiatura, etykiety i widoczny fokus wyglądem zgodny z Paces. Topbar dostaje
  wybór motywu (Jasny, Ciemny, Systemowy), pełny ekran i cień po przewinięciu; motyw ciemny to Paces Dark. Ekran Cen
  (`/prices`) jest usunięty: zmiana ceny jest w formularzu produktu, eksport cen to „Eksportuj ceny” na liście
  produktów (wszystkie filtry listy), import cen w „Importach”; endpointy cen zostają. Katalog ma jedną pozycję
  „Produkty”, a dodanie produktu jest przyciskiem listy. Strony logowania Keycloaka zmieniają tylko warstwę
  prezentacji.
