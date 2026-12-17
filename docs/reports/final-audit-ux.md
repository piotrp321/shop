# Audyt UX/UI sklepu i panelu (2026-12-17)

Niezależny audyt doświadczenia użytkownika na działającej aplikacji. Raport nie zmienia kodu, nie zakłada zgłoszeń
i nie obejmuje serwera worf.pl.

- **Badany commit:** `0e000c9c495cf2fc16cc2076024439c144909606` (`origin/develop`, 2026-12-17 10:19).
- **Środowisko:** odizolowany lokalny stos (`STORE_MODE=production make up`), dane `make seed-scale PROFILE=small`
  (2191 produktów, 180 kategorii, ok. 5 tys. zamówień). Host współdzielony z innymi stosami, więc czasów nie mierzono.
- **Zrzuty-dowody:** katalog [`final-audit-ux/`](final-audit-ux/) (45 plików; `s*` sklep, `a*` panel, `*-ok-*` to
  przykłady dobrych rozwiązań).

## 1. Najważniejsze wnioski

Nie znalazłem problemu P0 ani P1: żaden proces (zakup gościa, zakup klienta, obsługa zamówienia, zwrot, promocja)
nie jest zablokowany ani nie wprowadza w błąd co do pieniędzy. Oba fronty są spójne ze swoimi wzorcami i gotowe do
pokazania; lista poniżej to wygładzenie, nie naprawa.

Siedem pozycji P2, które warto poprawić przed prezentacją:

| Nr | Gdzie | Problem |
| --- | --- | --- |
| S-01 | Sklep, strona produktu | „Do koszyka” i rozmiary są wyłączone bez słowa wyjaśnienia, a klawiatura je pomija |
| S-02 | Sklep, powiększenie zdjęcia | Przycisk „Zamknij” to pusty biały prostokąt (biały tekst na białym tle) |
| S-03 | Sklep, „Zwroty i reklamacje” | Strona mówi, że zwrotów nie ma, a zamówienie ma działający formularz zwrotu i reklamacji |
| A-01 | Panel, lista produktów | Przy 1280–1600 px status jest ucięty, a akcje wiersza są poza ekranem |
| A-02 | Panel, szczegóły zamówienia i edycja produktu | Krok główny jest szary, a akcja niszcząca czerwona |
| A-03 | Panel, rola „Administrator” | Licznik „Członkowie (5)” nad listą „Ta rola nie ma jeszcze członków” |
| A-04 | Panel, wyszukiwarki | Pole w nagłówku wygląda na globalne, a szuka tylko produktów; lista zamówień szuka dopiero po Enterze, bez widocznej wskazówki |

## 2. Metoda i zakres

**Jak sprawdzano.** Skrypty Playwrighta (tryb agenta z `e2e/`, projekty `desktop` i `mobile`) przechodziły ekrany
i procesy, robiły zrzuty i pomiary (poziome przewijanie, axe WCAG 2.2 AA, pola bez etykiet, małe cele dotyku,
wielkość tekstu, element z fokusem). Zrzuty oglądałem; część ścieżek przeszedłem ręcznie w przeglądarce (wyszukiwarka,
koszyk, poczta w Mailpit, treść stron informacyjnych). Stany błędów wymuszałem podmianą odpowiedzi (`page.route`).
Problem jest w raporcie „potwierdzony”, gdy odtworzył się co najmniej dwa razy; pozostałe mają dopisek „do
potwierdzenia”.

**Sklep.** 40 ekranów publicznych przy 1440 i 375 px; wybrane (strona główna, kategoria, produkt, koszyk, kasa,
wyszukiwanie, strona informacyjna) także przy 768 i 320 px. Procesy: zakup gościa (wariant, koszyk, kasa z kurierem
i punktem odbioru, kod rabatowy, dane do faktury, płatność odrzucona i ponowiona, potwierdzenie, status z linku,
zły token), zakup klienta (rejestracja, adresy, dane do faktury, ulubione, opinie, zamówienia), zamówienie
dostarczone i formularz zwrotu, klawiatura (6 scenariuszy), sześć stanów błędów BFF, e-maile.

**Panel.** 57 ekranów przy 1280 i 375 px; wybrane przy 768 i 320 px oraz w motywie ciemnym. Interakcje: listy
(filtry, sortowanie, wyszukiwanie, paginacja, pusty wynik, błąd 500, ładowanie), dziewięć formularzy „nowy” (pusty
zapis, błędne wartości, opuszczenie z niezapisanymi zmianami), operacje na zamówieniu (wysyłka, dostarczenie, okno
anulowania), decyzja o zgłoszeniu, przyjęcie na stan, usunięcie banera, eksport, okno importu, powłoka (menu,
powiadomienia, profil, motyw, zwinięte menu), rola z ograniczonymi uprawnieniami (`test-support`), klawiatura.

**Punkty odniesienia.** Wzorce Framo Megastore 1 (sklep) i Paces Minimal (panel) oraz tabele zaakceptowanych
odstępstw w `docs/features/store-design/spec.md` i `docs/features/admin-design/spec.md`. Rozwiązań zapisanych tam
jako świadome (m.in. brak kwoty przy koszyku w nagłówku, kod rabatowy tylko w kasie, potwierdzenie bez listy
pozycji, brak akcji masowych i numerów stron w panelu, pozycja paginacji poza adresem) nie zgłaszam. Porównania
z dojrzałymi sklepami służą tylko do oceny ergonomii, nie do zmiany kierunku wizualnego.

**Priorytety.** P0: blokuje proces albo grozi błędem pieniędzy lub danych. P1: poważnie utrudnia główny proces.
P2: wyraźnie obniża ergonomię albo profesjonalizm w często używanym miejscu. P3: drobna niespójność albo usterka.

## 3. Inwentarz ekranów

**Sklep:** strona główna; kategoria i podkategoria (strony `/<n>`, parametry `sort`, `cena-od`, `cena-do`, `marka`,
`parametr`); wyszukiwanie (`/szukaj`, `/szukaj/<fraza>`, podpowiedzi); produkt (galeria, powiększenie, warianty,
zakładki Opis, Parametry, Opinie); koszyk; kasa; potwierdzenie; status zamówienia gościa (`/zamowienie/<id>`); konto:
zamówienia i szczegóły, adresy, dane do faktury; ulubione; strony informacyjne (Kontakt, Dostawa i płatności, Zwroty
i reklamacje, Regulamin, O demo, Polityka prywatności); 404 i błąd; logowanie, rejestracja i przypomnienie hasła
(Keycloak); symulator płatności; menu mobilne, szuflada filtrów, stopka.

**Panel:** Pulpit; Profil; Powiadomienia; Produkty (lista, siatka, nowy, szczegóły, edycja); Kategorie; Parametry
filtrowalne; Opinie; Magazyny; Stany magazynowe; Przesunięcia (lista, nowe, szczegóły); Zamówienia (lista, szczegóły,
edycja, wpłaty do zwrotu); Zgłoszenia (lista, szczegóły); Zwroty pieniędzy; Faktury (lista, szczegóły); Klienci
(lista, karta); Raport sprzedaży; Promocje i Kody rabatowe (lista, nowy, szczegóły); Banery, Sekcje strony głównej,
Strony informacyjne; Stan systemu; Ustawienia sklepu; Metody dostawy; Eksporty; Importy; Pracownicy; Role
i uprawnienia; Ustawienia logowania; Dziennik zmian.

## 4. Sklep: rzeczywiste problemy

### S-01 (P2) Wyłączone „Do koszyka” bez wyjaśnienia

- **Ekran, viewport:** strona produktu z wariantami; 1440, 375, 320 px.
- **Dowód:** [s01](final-audit-ux/s01-produkt-przycisk-wylaczony.png). Przycisk i przyciski drugiej osi (rozmiar) mają
  `disabled` do czasu wyboru koloru; brak tekstu pomocniczego i `aria-describedby`. Klawiatura: Tab z listy kolorów
  przechodzi od razu do zakładki „Opis” (test `product page by keyboard`, dwa przebiegi).
- **Wpływ:** kupujący widzi szary przycisk zakupu i nie wie dlaczego; użytkownik klawiatury i czytnika ekranu przed
  wyborem koloru w ogóle nie trafia na przycisk zakupu ani na rozmiary. To najczęściej używany ekran sklepu.
- **Poprawka:** stały podpis pod przyciskiem „Wybierz kolor i rozmiar” (powiązany `aria-describedby`), a wyłączone
  kontrolki z `aria-disabled` zamiast `disabled`, żeby zostały w kolejności fokusu.

### S-02 (P2) Niewidoczny napis przycisku „Zamknij” w powiększeniu zdjęcia

- **Ekran, viewport:** powiększenie zdjęcia produktu; 1440 i 375 px.
- **Dowód:** [s02](final-audit-ux/s02-powiekszenie-zamknij.png). Po otwarciu fokus trafia na „Zamknij”, a w stanie
  fokusu tło i tekst przycisku mają ten sam biały kolor (odczyt computed styles); widać pusty biały prostokąt.
- **Wpływ:** jedyna widoczna kontrolka wyjścia wygląda jak błąd renderowania; Escape działa, ale na telefonie go nie ma.
- **Poprawka:** kolor tekstu stanu fokusu przycisku na ciemnym tle (jeden token), ewentualnie ikona „×” obok napisu.

### S-03 (P2) Strona „Zwroty i reklamacje” przeczy funkcji sklepu

- **Ekran, viewport:** `/zwroty-i-reklamacje` oraz status zamówienia; wszystkie.
- **Dowód:** treść strony mówi, że w demo „nie ma towaru do zwrotu ani reklamacji”, a dostarczone zamówienie ma
  sekcję „Zwroty i reklamacje” z terminami („Zwrot do 31 grudnia 2026 · Reklamacja do 17 grudnia 2028”) i działającym
  formularzem [s03](final-audit-ux/s03-formularz-zwrotu.png); panel ma kolejkę „Zgłoszenia”.
- **Wpływ:** widz demo, który przeczyta stronę informacyjną, nie będzie szukał jednej z najlepiej dopracowanych
  funkcji posprzedażowych; sprzeczność treści z działaniem obniża wiarygodność.
- **Poprawka:** przeredagować stronę (edytowalna w panelu, Treści › Strony informacyjne): zwroty i reklamacje zgłasza
  się na stronie zamówienia, pieniądze i przesyłki są symulowane.

### S-04 (P3) Koszyk: ilość ponad limit wraca po cichu

- **Ekran, viewport:** `/cart`; 1440 i 375 px.
- **Dowód:** [9999](final-audit-ux/s04-koszyk-9999.jpg) (wartość ponad `max` 99 wraca do poprzedniej bez komunikatu),
  [ponad stan](final-audit-ux/s04-koszyk-ponad-stan.jpg) („Nie mamy tylu sztuk tego produktu.” bez liczby dostępnych
  sztuk; ilość wraca do 1). Odtworzone trzy razy.
- **Wpływ:** kupujący większą ilość zgaduje metodą prób, ile może zamówić.
- **Poprawka:** komunikat z liczbą z odpowiedzi API („Dostępne: 12 szt.”) i ustawienie ilości na dostępne maksimum;
  przy przekroczeniu limitu pola ten sam komunikat z limitem.

### S-05 (P3) Brak linku „Przejdź do treści”

- **Ekran, viewport:** cały sklep; klawiatura.
- **Dowód:** pierwszy Tab na stronie głównej to „Kontakt”; do treści jest co najmniej 17 przystanków (test `home tab
  order`). Panel taki link ma.
- **Wpływ:** nawigacja klawiaturą po każdej stronie zaczyna się od przejścia całego nagłówka. Punkty orientacyjne
  i nagłówki formalnie spełniają kryterium 2.4.1, ale link jest standardem sklepów deklarujących WCAG AA.
- **Poprawka:** link widoczny przy fokusie, pierwszy w `<body>`, do `<main>` (wzór jest w panelu).

### S-06 (P3) Symulator płatności wygląda jak strona techniczna

- **Ekran, viewport:** symulator płatności po „Zamawiam z obowiązkiem zapłaty”; 1440 i 375 px.
- **Dowód:** [s05](final-audit-ux/s05-symulator-platnosci.png): systemowa czcionka, domyślny niebieski link, brak logo.
- **Wpływ:** w kulminacyjnym momencie zakupu widz demo opuszcza dopracowany sklep i trafia na nieostylowaną stronę;
  wygląda to na przerwę w produkcie, a nie na celową symulację operatora.
- **Poprawka:** czcionka i przyciski z tokenów sklepu oraz logo; układ może zostać.

### S-07 (P3) Logowanie i rejestracja: drobne niespójności

- **Ekran, viewport:** strony Keycloaka; 1440 i 375 px.
- **Dowód:** [s06](final-audit-ux/s06-rejestracja.png): adres polityki prywatności jako surowy tekst URL, nie link;
  przyciski „Rejestracja” i „Logowanie” przy „Zaloguj się” w sklepie; brak widocznego powrotu do sklepu. E-mail
  weryfikacyjny ma domyślny szablon („Zweryfikuj email”), innego nadawcę niż e-maile zamówień i link ważny 5 minut.
- **Wpływ:** rejestracja wygląda na inny produkt niż sklep; krótka ważność linku bywa przyczyną porzuconych kont.
- **Poprawka:** link zamiast adresu, „Wróć do sklepu” w stopce formularza, nadawca i tytuł e-maila jak
  w wiadomościach zamówień.

### S-08 (P3) E-maile zamówień wyłącznie tekstowe

- **Ekran:** „Potwierdzenie zamówienia R-…”, „Płatność przyjęta – zamówienie R-…” (Mailpit).
- **Dowód:** wiadomości mają tylko część tekstową, bez logo, stopki i przycisku; treść jest poprawna (pozycje, suma,
  adres, termin płatności, link do statusu).
- **Wpływ:** przy pokazie e-mail odstaje jakością od sklepu. Treści i terminy są kompletne.
- **Poprawka:** jeden prosty szablon HTML (logo, tabela pozycji, przycisk „Zobacz zamówienie”) z zachowaną częścią
  tekstową.

### S-09 (P3) Adres `/konto` daje 404

- **Dowód:** [s07](final-audit-ux/s07-konto-404.png); okruszek „Moje konto” w sekcjach konta nie ma swojej strony.
- **Wpływ:** wpisany albo skrócony adres konta kończy się błędem, choć użytkownik jest zalogowany.
- **Poprawka:** przekierowanie `/konto` na `/konto/zamowienia`.

### S-10 (P3) Potwierdzenie zamówienia klienta z tekstem dla gościa

- **Dowód:** [s09](final-audit-ux/s09-potwierdzenie-klient.png): zalogowany klient widzi „Zachowaj ten link…”.
- **Wpływ:** klient z kontem dostaje radę, która go nie dotyczy, zamiast odesłania do „Moich zamówień”.
- **Poprawka:** dla zalogowanego link „Zobacz zamówienie w koncie”.

### S-11 (P3) Okruszki mają dwa różne początki

- **Dowód:** kategoria, produkt i strony informacyjne zaczynają od „Wszystkie produkty”, koszyk, kasa i status od
  „Strona główna”; strona informacyjna wypada jako „Wszystkie produkty › Zwroty i reklamacje”.
- **Wpływ:** strona informacyjna udaje podstronę katalogu; użytkownik nie ma jednego „domu”.
- **Poprawka:** jeden korzeń („Strona główna”) dla stron spoza katalogu.

### S-12 (P3) Kasa przy pustym koszyku prowadzi do pustego koszyka

- **Dowód:** [s13](final-audit-ux/s13-kasa-pusty-koszyk.png): przycisk „Przejdź do koszyka”.
- **Wpływ:** dwa kroki donikąd zamiast powrotu do zakupów.
- **Poprawka:** przycisk „Wróć do sklepu” (jak w pustym koszyku).

### S-13 (P3) Usterki układu

- Strona główna 1440 px: w kaflu „Rower” obok banera trzeci wiersz opisu i strzałka są ucięte dolną krawędzią
  ([s11](final-audit-ux/s11-home.png)). Poprawka: ograniczyć opis do dwóch wierszy (`line-clamp`).
- Listing 375 px: karty w jednym wierszu mają różną wysokość, gdy nazwa zajmuje dwa albo trzy wiersze
  ([s12](final-audit-ux/s12-mobile-karty.png)). Poprawka: stała wysokość bloku nazwy (dwa wiersze).
- Serce „Ulubione” na zdjęciu produktu: cień rysuje się jak drugie białe koło przesunięte w bok
  ([s17](final-audit-ux/s17-serce-cien-320.png), też 1440 px). Poprawka: cień bez przesunięcia albo mniejszy.
- Stopka 1440 px: siódmy dział („Turystyka”) zostaje sam w drugim wierszu ([s10](final-audit-ux/s10-stopka.png)).
- Kolejność działów w liście obok banera jest inna niż w pasku i menu.

### S-14 (P3) Tytuły kart bez nazwy sklepu

- **Dowód:** „Koszyk”, „Zwroty i reklamacje”, „Dostawa i płatności” bez sufiksu „| Worf”, który mają pozostałe strony.
- **Poprawka:** wspólny szablon tytułu.

### S-15 (P3) Małe cele dotyku w kilku miejscach

- **Dowód:** pomiar przy 768 i 320 px: okruszki mają 20 px wysokości, pole liczby w koszyku 32 × 21 px; axe zgłasza
  `target-size` tylko na stronie produktu przy 375 px.
- **Wpływ:** niewielki (przyciski „−” i „+” są duże, a wyjątek odstępu z kryterium 2.5.8 może obejmować okruszki);
  zgłaszam, bo sklep deklaruje WCAG 2.2 AA.
- **Poprawka:** wysokość linii okruszków i pola ilości do 24 px.

### Do potwierdzenia

- **Dane do faktury w koncie:** przy pustej nazwie i NIP „1234567890” błąd pokazał się tylko przy „Nazwa firmy”
  ([s08](final-audit-ux/s08-dane-do-faktury-nip.png)). Nie sprawdziłem, czy błędny NIP jest oznaczany po uzupełnieniu
  nazwy; jeśli walidacja idzie polami po kolei, formularz powinien pokazać wszystkie błędy naraz, jak kasa.

## 5. Sklep: opcjonalne ulepszenia

Nie są usterkami; każde podnosi wygodę bez zmiany wyglądu.

1. **Komunikat po dodaniu do koszyka.** Dziś mały tekst „Dodano do koszyka” pod przyciskiem. Dojrzałe sklepy dają
   obok link „Przejdź do koszyka”.
2. **„Darmowa dostawa” bez progu.** Koszyk i kasa pokazują „Darmowa dostawa”, ale nie mówią, od jakiej kwoty
   (pasek postępu jest zapisanym odstępstwem; wystarczy jedno zdanie z progiem).
3. **Domyślna kolejność kategorii „Nazwa A–Z”.** Sklepy zaczynają zwykle od popularności albo polecanych; przy A–Z
   pierwsza strona kategorii to przypadkowy wycinek alfabetu.
4. **Podpowiedzi wyszukiwarki bez ceny** i bez miniatury wariantu; cena skraca drogę do produktu.
5. **Pusty wynik wyszukiwania** zostawia panel filtrów („Tylko dostępne 0”) i nie proponuje działów ani popularnych
   fraz.
6. **Przyklejony nagłówek nie ma wyszukiwarki** (zgodnie ze wzorcem zostaje tylko rząd nawigacji). Ikona lupy
   w przyklejonym rzędzie oszczędziłaby powrót na górę długiego listingu.
7. **Brak „Cofnij” po usunięciu pozycji z koszyka.** Fokus poprawnie trafia na nagłówek pustego koszyka.
8. **Nagłówek „Dziękujemy za zamówienie” przy odrzuconej płatności.** Komunikat, termin i ponowienie są bardzo
   dobre; sam nagłówek mógłby brzmieć „Zamówienie czeka na płatność”.
9. **Potwierdzenie zapisu adresu** („Dodaliśmy adres.”) to neutralna ramka; kolor sukcesu ułatwiłby odróżnienie od pól.
10. **Menu mobilne zalogowanego** ma tylko „Moje zamówienia” i „Wyloguj się”; adresy i dane do faktury są dopiero
    w zakładkach konta, które przy 375 px przewijają się w poziomie.
11. **Dane demo.** Zdjęcia powtarzają się (kilka identycznych w rzędzie) i bywają niezwiązane z produktem (hasło
    „buty” pokazuje cztery razy to samo zdjęcie piłki). To nie interfejs, ale przy prezentacji rzuca się w oczy
    bardziej niż wszystkie pozycje P3.

## 6. Sklep: co działa dobrze

- Wyszukiwarka toleruje literówki („buyt trialowe”, „rowre”) i odmianę („plecak”, „plecaki”); lista podpowiedzi ma
  pełną obsługę klawiatury.
- Kasa: błędy przy polach i fokus na pierwszym błędnym polu ([s22](final-audit-ux/s22-ok-kasa-walidacja.png)),
  wyszukiwanie punktów odbioru, czytelna odmowa kodu rabatowego, przyklejone podsumowanie.
- Stany awarii są napisane wyjątkowo dojrzale: przy nieznanym wyniku złożenia zamówienia sklep wyjaśnia różnicę
  między „Spróbuj ponownie” a „Zacznij od nowa” ([s20](final-audit-ux/s20-ok-kasa-nieznany-wynik.png)); osobne
  komunikaty mają koszyk, podpowiedzi i dodanie do koszyka.
- Odrzucona płatność: termin zapłaty i ponowienie; status zamówienia gościa z osią czasu
  ([s23](final-audit-ux/s23-ok-status-zamowienia.png)); zły token ma zrozumiały komunikat.
- Formularz zwrotu i reklamacji: terminy przy obu rodzajach, wybór sztuk, opcjonalny powód.
- Responsywność: brak poziomego przewijania przy 1440, 768, 375 i 320 px
  ([s21](final-audit-ux/s21-ok-tablet-listing.png)); szuflada filtrów z licznikiem wyników.
- Dostępność: zero naruszeń axe WCAG 2.2 AA na ekranach publicznych i w obu procesach zakupu; widoczny fokus,
  Escape zamyka menu i powiększenie i oddaje fokus wyzwalaczowi, zakładki obsługują strzałki.
- Konto: czytelne puste stany, zapisany adres podstawiany w kasie, karty zamówień na telefonie.

## 7. Panel: rzeczywiste problemy

### A-01 (P2) Lista produktów nie mieści się na typowym ekranie

- **Ekran, viewport:** `/products`; 1280, 1440 i 1600 px.
- **Dowód:** [lewa](final-audit-ux/a01-produkty-1280-lewa.png), [prawa](final-audit-ux/a01-produkty-1280-prawa.png).
  Pomiar regionu tabeli: 1370 px treści przy 1004 px (ekran 1280), 1164 (1440) i 1324 (1600); bez przewijania dopiero
  przy 1920 px. Jedenaście kolumn; „Status” jest ucięty, „Opublikowano”, „Ostatnia zmiana” i „Akcje” poza ekranem.
  Pozostałe listy mieszczą się w 1280 px.
- **Wpływ:** najczęściej otwierana lista panelu wymaga przewijania w bok, żeby zobaczyć status i edytować produkt;
  na laptopie to każdorazowa czynność. Przy prezentacji to pierwszy ekran katalogu.
- **Poprawka:** przykleić kolumnę „Akcje” do prawej krawędzi regionu i poniżej 1536 px schować „Ostatnią zmianę”
  (w danych demo równa „Opublikowano”) albo przenieść ją do podpisu pod nazwą, jak robi to już układ 768 px.

### A-02 (P2) Akcja główna słabsza wizualnie niż niszcząca

- **Ekran, viewport:** szczegóły zamówienia, edycja produktu; 1280 i 375 px, motyw jasny i ciemny.
- **Dowód:** [zamówienie](final-audit-ux/a03-zamowienie-akcje.png): „Oznacz jako wysłane” szare, „Anuluj zamówienie”
  pełne czerwone; [po wysyłce](final-audit-ux/a03-zamowienie-po-wysylce.png) wszystkie akcje są szare, bez
  wyróżnienia następnego kroku; [edycja produktu](final-audit-ux/a03-produkt-pasek-zapisu.png): „Odrzuć zmiany”
  czerwone, „Zapisz zmiany” szare. Układ pochodzi ze wzorca (tam „Modify” jasny, „Delete” czerwony), ale tu szary
  przycisk jest codziennym krokiem procesu.
- **Wpływ:** oko i kursor trafiają najpierw w anulowanie albo odrzucenie; okna potwierdzeń chronią przed skutkiem,
  ale każda pomyłka kosztuje dodatkowy krok. Inne ekrany robią to dobrze: w zgłoszeniu „Przyjmij” jest granatowe,
  a paski zapisu formularzy „nowy” mają granatowe „Zapisz” i obrysowane „Anuluj”.
- **Poprawka:** następny krok zamówienia i „Zapisz zmiany” jako przycisk główny (granatowy token już istnieje);
  „Anuluj zamówienie” i „Odrzuć zmiany” jako czerwony obrys.

### A-03 (P2) Rola „Administrator”: licznik członków przeczy liście

- **Ekran, viewport:** `/roles`, `/roles/<Administrator>`; 1280 i 375 px.
- **Dowód:** [a16](final-audit-ux/a16-rola-licznik-pusta-lista.png): karta roli i zakładka pokazują „Członkowie (5)”,
  a lista „Ta rola nie ma jeszcze członków.” Odtworzone trzy razy; dla roli „Obsługa klienta” licznik 5 i pięć
  wierszy się zgadzają.
- **Wpływ:** na ekranie uprawnień nie da się ustalić, kto ma najszerszą rolę; sprzeczne liczby na ekranie
  bezpieczeństwa podważają zaufanie do pozostałych.
- **Poprawka:** ustalić, które źródło jest prawdziwe (licznik albo lista), i pokazać to samo w obu miejscach; jeśli
  część kont jest celowo ukryta, napisać to pod listą.

### A-04 (P2) Dwie wyszukiwarki, które zachowują się inaczej, niż wyglądają

- **Ekran, viewport:** nagłówek panelu, `/orders`; wszystkie.
- **Dowód:** pole w nagłówku ma placeholder „Szukaj…” i wygląda na wyszukiwarkę globalną, a ma nazwę dostępną
  „Szukaj produktu” i zawsze prowadzi do listy produktów; wpisany numer zamówienia kończy się pustą listą produktów
  ([a07](final-audit-ux/a07-wyszukiwarka-topbar.png)). Wyszukiwarka listy zamówień filtruje dopiero po Enterze, a ta
  reguła jest tylko w opisie dla czytnika ekranu ([a05](final-audit-ux/a05-zamowienia-szukaj-bez-enter.png): fraza
  wpisana, lista bez zmian); lista produktów filtruje w trakcie pisania i pokazuje podpowiedź „Wpisz co najmniej
  2 znaki”. Placeholder zamówień jest ucięty („…e-mail lub naz”).
- **Wpływ:** obsługa szuka zamówienia po numerze kilkadziesiąt razy dziennie; pierwsze odruchowe miejsce (nagłówek)
  go nie znajdzie, a drugie wygląda na zepsute, dopóki nie naciśnie się Entera.
- **Poprawka:** placeholder nagłówka „Szukaj produktu…”, widoczna podpowiedź „Enter wyszukuje” pod polem zamówień
  (albo wyszukiwanie po krótkiej pauzie, jak w produktach), krótszy placeholder. Wyszukiwarka globalna jest
  w specyfikacji osobnym zakresem i nie jest tu wymagana.

### A-05 (P3) Lista zamówień: łamanie tekstu i zdublowane słowo

- **Dowód:** [a04](final-audit-ux/a04-zamowienia-lamanie-dostawy.png): kolumna „Dostawa” przy 1280 px łamie wyrazy
  w środku („standar/dowy”, „ekspres/owy”); adresy e-mail ucięte wielokropkiem; kolumny „Płatność: Opłacone”
  i „Status: Opłacone” powtarzają to samo słowo dla dwóch różnych pojęć. W karcie klienta zamówienia e-mail łamie się
  w połowie domeny.
- **Wpływ:** tabela wygląda niestarannie w najczęściej używanym widoku obsługi; dwa „Opłacone” wymagają wyjaśnienia
  nowej osobie.
- **Poprawka:** łamanie tylko na spacjach (kolumna „Dostawa” o stałej minimalnej szerokości), `title` z pełnym
  e-mailem, status realizacji „Do wysłania” zamiast drugiego „Opłacone”.

### A-06 (P3) Powiadomienia: angielskie nazwy i błędny dzień

- **Dowód:** [a06](final-audit-ux/a06-powiadomienia.png): „Eksport gotowy do pobrania: products”, „…orders”; przy
  dacie 15.12.2026 podpis „wczoraj”, gdy bieżąca data to 17.12.2026 (to samo na `/notifications`).
- **Poprawka:** polskie nazwy rodzajów eksportu (albo nazwa pliku, jak w nowszych powiadomieniach) i poprawne
  liczenie dni kalendarzowych w czasie polskim.

### A-07 (P3) Tytuł karty przeglądarki zawsze „Panel administracyjny”

- **Dowód:** `document.title` identyczny na 17 sprawdzonych listach.
- **Wpływ:** przy kilku otwartych kartach (zamówienie, klient, produkt) nie da się ich rozróżnić; historia
  przeglądarki jest bezużyteczna.
- **Poprawka:** tytuł z H1 ekranu, np. „Zamówienie R-105005 – Panel”.

### A-08 (P3) Walidacja promocji w dwóch krokach i techniczny komunikat

- **Dowód:** pusty zapis oznacza „Obniżkę”, „Początek” i „Koniec”, ale nie pustą „Nazwę”
  ([krok 1](final-audit-ux/a11-promocja-walidacja-1.png)); po ich uzupełnieniu dopiero drugi zapis pokazuje „Nazwa
  promocji musi mieć od 1 do 100 znaków, bez znaków sterujących.” ([krok 2](final-audit-ux/a11-promocja-walidacja-2.png)).
  Pozostałe osiem formularzy „nowy” pokazuje wszystkie błędy naraz.
- **Poprawka:** sprawdzać nazwę razem z resztą pól; dla pustego pola komunikat „Podaj nazwę promocji.”

### A-09 (P3) Nieznany adres panelu po cichu otwiera Pulpit

- **Dowód:** [a12](final-audit-ux/a12-nieznany-adres.png). Dla porównania brak uprawnień ma komunikat „Nie masz
  dostępu do tej strony.” ([a24](final-audit-ux/a24-ok-brak-dostepu.png)), a nieistniejące zamówienie „Nie
  znaleźliśmy zamówienia”.
- **Wpływ:** błędny albo stary link wygląda, jakby panel zgubił kontekst.
- **Poprawka:** ten sam pasek komunikatu co przy braku dostępu: „Nie ma takiej strony.”

### A-10 (P3) Język i etykiety

- Okno „Przyjęcie” na stanach: „Stan fizyczny: 31. Nowy stan wyliczy API.”
  ([a10](final-audit-ux/a10-przyjecie-dialog.png)). Lepiej: „Nowy stan zobaczysz po zapisaniu.”
- Błąd pulpitu: „Nie udało się pobrać danych dashboardu (HTTP 500).” ([a08](final-audit-ux/a08-pulpit-blad.png)),
  a ekran nazywa się „Pulpit”; komunikat nie ma własnego „Spróbuj ponownie” jak listy (jest „Odśwież” wyżej).
- Adres dostawy w zamówieniu kończy się surowym kodem „PL”.
- Pulpit pisze „ok. 2191”, lista produktów „≈ 2191 szacunek”; „Bez zdjęć 43” jest na pulpicie dwa razy.
- Filtry eksportów pokazują daty w zapisie ISO („Od: 2026-12-11”) obok dat „17.12.2026”
  ([a14](final-audit-ux/a14-eksporty-daty.png)).
- Okna operacji mają „Wróć”, okna formularzy („Przyjęcie”, „Nowy import”) „Anuluj”; menu konta wita „Witaj
  ponownie!” (pozostałość wzorca).

### A-11 (P3) Usterki układu i nawigacji

- Role: karty w czterech kolumnach przy 1280 px łamią opis co jedno, dwa słowa, także w połowie wyrazu
  ([a09](final-audit-ux/a09-role.png)). Poprawka: trzy kolumny do 1536 px.
- Szczegóły przesunięcia: tytuł „Przesunięcie MM-…” dwa razy, w pasku nagłówka i w karcie
  ([a13](final-audit-ux/a13-przesuniecie-tytul.png)).
- Okruszki: „Pulpit › Sklep › Katalog › Kategorie” obok „Pulpit › Katalog › Produkty” (różna głębokość dla
  sąsiednich pozycji menu).
- Paginacja: po „Następna strona” widok zostaje na dole listy (przewinięcie o ok. 1500 px), więc nową stronę czyta
  się od końca. Poprawka: przewinąć do początku tabeli.
- Pasek narzędzi produktów: czerwony „Dodaj produkt” stoi między „Eksportuj ceny” a „Eksportuj CSV”; przyciski
  „Dodaj” mają trzy kolory zależnie od ekranu (czerwony produkt, zielona rola, granatowe pozostałe).

### A-12 (P3) Telefon: listy bez układu kart i długi wstęp

- **Dowód:** przy 375 px tabele produktów, opinii, stanów, kategorii i kodów rabatowych przewijają się w bok (treść
  769, 945, 544, 544 i 458 px przy 343 px regionu), a akcje są za krawędzią
  ([lewa](final-audit-ux/a02-produkty-375-lewa.png), [prawa](final-audit-ux/a02-produkty-375-prawa.png)); zamówienia,
  klienci i faktury mają układ kart. Na liście zamówień pięć kafli liczników zajmuje cały pierwszy ekran
  ([a15](final-audit-ux/a15-mobile-kafle.png)); okruszki głębokich ekranów zajmują dwa, trzy wiersze.
- **Wpływ:** panel na telefonie działa (brak poziomego przewijania strony przy 375 i 320 px), ale praca na pięciu
  listach wymaga przesuwania tabeli przy każdym wierszu. Dla panelu to scenariusz drugorzędny.
- **Poprawka:** przenieść układ kart z zamówień na listę produktów i stanów; kafle liczników w dwóch kolumnach albo
  zwinięte.

## 8. Panel: opcjonalne ulepszenia

1. **Akcje wierszy samymi ikonami.** Stany i eksporty mają po cztery ikony w wierszu; znaczenie daje dopiero
   podpowiedź. Przy czterech i więcej akcjach czytelniejsze jest menu „⋯” z nazwami albo etykieta przy akcji głównej.
2. **Formularz edycji bez widocznego wyjścia.** Pasek zapisu pojawia się dopiero po zmianie, więc czysty formularz
   edycji nie ma „Wróć do listy” (zostają okruszki i menu).
3. **Bardzo mały tekst** z wzorca: nagłówki grup menu i licznik powiadomień 9,8 px, etykiety statusów 10,5 px na
   jasnym tle. Zgodne z Paces; panel nie podlega WCAG, ale przy rzutniku etykiety statusów są ledwo czytelne.
4. **Baner informacyjny kodu rabatowego** („Kod już obowiązuje…”) to szary tekst bez ikony; łatwo go przeoczyć.
5. **Raport sprzedaży:** „vs poprzedni okres” bez podania zakresu dat porównania.
6. **Dwa wzorce paska narzędzi** (produkty i pracownicy z „Filtruj:”, pozostałe z „Sortuj: …”, „Na stronie: 25”) są
   zapisane w specyfikacji; warto kiedyś ujednolicić etykiety liczby wierszy („25” bez podpisu na produktach).
7. **Szybkie akcje na liście zamówień.** Dojrzałe panele pozwalają oznaczyć wysyłkę z poziomu wiersza; tu każda
   operacja wymaga wejścia w szczegóły (akcje masowe są świadomie poza zakresem).

## 9. Panel: co działa dobrze

- Okna operacji mają sekcję „Skutki”: wysyłka (e-mail i faktura), anulowanie (kwota i termin zwrotu, e-mail, powrót
  rezerwacji; wymagana notatka z błędem przy polu) ([a20](final-audit-ux/a20-ok-dialog-anulowania.png)); Escape
  oddaje fokus wyzwalaczowi, po akcji fokus trafia na nagłówek.
- Decyzje o zgłoszeniach (sztuki, kwota zwrotu, wymagany powód odmowy), przyjęcia na stan i usunięcie banera
  („Tego nie da się cofnąć”) są jednoznaczne.
- Formularze: błędy przy polach i fokus na pierwszym błędnym, pomocnicze opisy pól (kod rabatowy, łączenie
  z promocjami, próg darmowej dostawy, login pracownika), ochrona niezapisanych zmian na wszystkich dziewięciu
  sprawdzonych formularzach, NIP z sumą kontrolną.
- Listy: stan ładowania ze szkieletem ([a22](final-audit-ux/a22-ok-ladowanie.png)), pusty wynik z „Wyczyść filtry”,
  błąd z ponowieniem ([a23](final-audit-ux/a23-ok-blad-listy.png)), filtr dat z gotowymi zakresami, „Pokazano 1–25
  z 5 004”, powrót ze szczegółów zachowuje wyszukiwanie i filtry.
- Uprawnienia: rola obsługi widzi okrojone menu i okrojone akcje zamówienia, a wejście na cudzy ekran kończy się
  jasnym komunikatem.
- Powłoka: link „Przejdź do treści”, szuflada menu z pułapką fokusu, zwinięte menu rozwijane po najechaniu, motyw ciemny
  bez usterek na obejrzanych ekranach (zamówienie, lista produktów; [a21](final-audit-ux/a21-ok-motyw-ciemny.png)), brak poziomego
  przewijania strony przy 768, 375 i 320 px, zero naruszeń axe (bez kontrastu) i zero pól bez etykiet na 57 ekranach.
- Stan systemu i pulpit „Do obsługi” prowadzą wprost do kolejek pracy.

## 10. Ocena

Skala 1–5; ocena dotyczy publicznego demo.

| Kryterium | Sklep | Panel |
| --- | --- | --- |
| Profesjonalizm | 4,5 | 4 |
| Ergonomia | 4 | 3,5 |
| Spójność | 4 | 3,5 |
| Gotowość do prezentacji | 4 (4,5 po S-01–S-03) | 4 przy 1920 px, 3,5 na laptopie (4,5 po A-01–A-04) |

**Sklep.** Wygląda i zachowuje się jak dojrzały sklep: spójny ze wzorcem, szybki w odbiorze, z procesem zakupu bez
ślepych zaułków i z wyjątkowo dobrze opisanymi awariami. Ergonomię obniża jedna rzecz na najważniejszym ekranie
(wyłączony przycisk zakupu bez wyjaśnienia), a profesjonalizm trzy miejsca „poza sklepem”: symulator płatności,
strony logowania i e-maile. Spójność psują drobiazgi (okruszki, tytuły kart, strona zwrotów sprzeczna z funkcją).
Najsłabszym elementem prezentacji są dane demo (powtarzalne zdjęcia), nie interfejs.

**Panel.** Mocne strony to operacje biznesowe: okna ze skutkami, wymagane uzasadnienia, ochrona szkiców, obsługa
błędów i klawiatury są na poziomie rzadko spotykanym w panelach. Wierność Paces jest wysoka i konsekwentna.
Ergonomię codziennej pracy obniżają cztery rzeczy z listy P2: lista produktów wymagająca przewijania w bok, szary
krok główny przy czerwonym anulowaniu, wyszukiwarki działające inaczej, niż sugerują, oraz sprzeczny licznik roli.
Spójność obniżają różnice między ekranami powstałymi w różnych epikach (kolory przycisków „Dodaj”, „Wróć” i „Anuluj”,
dwa wzorce paska narzędzi, okruszki, karty i tabele na telefonie) oraz kilka technicznych sformułowań.

## 11. Czego nie sprawdzono

- **Serwer worf.pl:** wszystko sprawdzono lokalnie; zachowanie za Varnishem i z danymi serwera może się różnić.
- **Stany ładowania i błędów stron renderowanych na serwerze sklepu** (kategoria, produkt, wyszukiwanie przy awarii
  API albo Elasticsearcha): podmiana odpowiedzi w przeglądarce ich nie obejmuje.
- **Czytnik ekranu:** sprawdzono strukturę (axe, role, nazwy dostępne, kolejność fokusu), nie odsłuch w VoiceOver
  ani NVDA.
- **Prawdziwe urządzenia i inne przeglądarki:** tylko Chromium z emulacją 375 × 812 i 320 × 640; bez Safari iOS,
  Firefoksa, gestów dotykowych, powiększenia tekstu 200%.
- **Panel:** import z plikiem (tylko okno), pobranie pliku eksportu i PDF faktury, zapis w większości formularzy
  (sprawdzano walidację i ochronę szkicu, nie tworzenie obiektów), anulowanie zamówienia i zwrot pieniędzy do końca,
  edycja zamówienia poza otwarciem formularza, konfiguracja TOTP, role magazynu i marketingu (sprawdzono
  administratora i obsługę), konflikt jednoczesnej edycji, drugi poziom walidacji danych do faktury (pozycja „Do
  potwierdzenia”).
- **Panel, zrzuty:** z 57 ekranów przy 375 px obejrzałem kilkanaście (listy, szczegóły zamówienia, formularz
  promocji, role, raport); pozostałe mają tylko pomiary automatyczne (przewijanie, etykiety, axe).
- **Sklep:** wysłanie zgłoszenia zwrotu do końca (formularz otwarty i oceniony), usunięcie konta, reset hasła po
  kliknięciu linku z e-maila, zamówienie z wieloma pozycjami i częściowym brakiem towaru, wygaśnięcie sesji w kasie.
- **Wydajność odczuwalna** (czas reakcji, przeskoki układu): host był obciążony innymi stosami.

## 12. Zmiany w danych lokalnego stosu

Testy założyły konta klientów testowych (`e2e-uxaudit…`, `e2e-ux-audit…` w domenie example.com) i zamówienia
R-105002–R-105005; R-105005 zostało oznaczone jako wysłane i dostarczone (wystawiona faktura), do kolejki dodano
jeden eksport klientów. Wszystko dotyczy wyłącznie lokalnego stosu tego worktree i znika po ponownym `make seed`.

## 13. Sprostowania po audycie

Dopisane 2026-12-17, przed zapisaniem raportu w repozytorium, po sprawdzeniu kodu rewizji `5d2c04fe1`:

- **A-06, angielskie nazwy eksportów w powiadomieniach:** to nie jest usterka kodu. Etykietą powiadomienia jest nazwa
  pliku eksportu (np. `produkty-….csv`), a powiadomienia ze zrzutu miały datę 15.12.2026, czyli najpewniej pochodziły
  ze starszych danych w wolumenach lokalnego stosu. Część o podpisie „wczoraj” pozostaje ustaleniem.
- **„Do potwierdzenia” (NIP w danych do faktury):** suma kontrolna NIP jest sprawdzana. Formularz w koncie zgłasza
  naraz tylko pierwsze błędne pole (tak działa `BillingDetailsBodyValidator`), a kasa wszystkie pola od razu, więc
  błąd NIP pojawia się dopiero po poprawieniu nazwy. To niespójność P3, ustalona czytaniem kodu, bez odtworzenia na
  działającej aplikacji.
- Punkty S-01–S-15 i A-01–A-12 obsłużył epik UX-FINAL (PR #1518); w S-04 właściciel wybrał komunikat z liczbą
  dostępnych sztuk.
