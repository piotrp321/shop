# ADMIN-SHELL: powłoka panelu według Paces (plan)

Plan prac z przeglądu wyglądu panelu przez właściciela (2026-12-13). Obejmuje to, co nie należy do sesji ekranów
(lista produktów, drzewo kategorii, magazyn, opinie): logowanie Keycloaka, favicon, topbar, sidebar i menu, okruszki,
pola formularzy, tryb ciemny, profil z awatarem, powiadomienia i ekran „Ceny”. Wzorzec: Paces, skórka Minimal
(`docs/adr/ui-reference-templates.md`). Wartości z computed styles wzorca przy tej samej szerokości, nie ze zrzutu.

## Decyzja właściciela (przyjęta)

- **Panel nie musi spełniać WCAG; wymóg zostaje tylko w sklepie.** Skutek: tokeny panelu wracają do wartości wzorca
  tam, gdzie były poprawione pod kontrast (obramowanie pól `#878e9f`, szarości tekstu drugorzędnego, pozycje sidebaru,
  pierścień fokusu, którego wzorzec nie ma), a `tests/tokens.test.ts` przestaje wymagać progów kontrastu dla panelu.
  Zmieniają się ADR `ui-reference-templates.md` (odstępstwo z powodu WCAG tylko w sklepie), główny `CLAUDE.md` (lista
  jakości: WCAG dotyczy sklepu), `apps/admin/CLAUDE.md` i `docs/features/admin-design/spec.md`.

## Uwagi właściciela i stan obecny

| # | Obszar | Uwaga | Stan obecny |
|---|---|---|---|
| 1–7 | logowanie, reset hasła | układ `auth-card-sign-in` / `auth-card-reset-pass`: karta z formularzem i zdjęciem e-commerce obok, tło z ozdobnikami, nasz znak Worf, pola z ikonami jak we wzorcu, font przycisków, hover i focus | motyw `worf-panel` dziedziczy `keycloak.v2` i zmienia tylko CSS (karta 630 px, „◆ PANEL SKLEPU”, pola bez ikon) |
| 4 | favicon | nasz znak | panel ma `favicon.svg` ze znakiem; strony Keycloaka mają favicon Keycloaka |
| 8–13 | topbar | ikony i odstępy Paces; przełącznik motywu; pełny ekran; obowiązkowy awatar; menu konta jak we wzorcu; profil i ustawienia profilu | topbar ma tylko wyszukiwarkę, link „Sklep” i konto z inicjałami; spec świadomie wyklucza motyw, powiadomienia i pełny ekran |
| 14–15 | topbar | wyszukiwarka jak „Quick Search…” (rozmiar, tło, stany); cień przyklejonego topbaru po przewinięciu | pole 37 px z ciemną ramką WCAG; topbar płaski zawsze |
| 17–20 | sidebar | czcionki, odstępy, stany jak we wzorcu | wartości z pomiaru 2026-12-10 z poprawkami kontrastu |
| 21 | menu | „Produkty” bez podmenu, dodawanie przyciskiem na liście | Katalog › Produkty › Lista produktów / Dodaj produkt |
| 22 | okruszki | identyczne jak we wzorcu | pasek tytułu z okruszkami, wartości z poprawkami kontrastu |
| 23 | powiadomienia | prosty moduł i dzwonek w topbarze | brak |
| 24 | Ceny `/prices` | czy ekran jest potrzebny | działa: lista cen wariantów, zmiana ceny (admin), historia; to samo jest w karcie „Ceny i stany” formularza produktu |
| 26 | formularze | pola, listy wyboru, pola zaznaczenia jak w Paces, ze stanami | wspólne `Input`, `SelectTrigger`, `Checkbox`, `Textarea` z ramką WCAG i pierścieniem fokusu |

## Decyzje (zatwierdzone 2026-12-13 z korektami właściciela)

Korekty właściciela: D2 zostaje obsługa klawiatury, etykiety i widoczny fokus, wizualnie zgodny z Paces; D3 zmienia
wyłącznie warstwę prezentacji Keycloaka, wszystkie mechanizmy bezpieczeństwa i uwierzytelniania zostają; D8 usuwa ekran,
ale zostają wszystkie funkcje i endpointy używane przez inne ekrany; D12 bez powiadomień o niskich stanach, polling co
60 s tylko przy aktywnym panelu, kontrola uprawnień odbiorców, bez duplikatów, bez WebSocketów; D13 reprezentatywna
weryfikacja wizualna zamiast pełnej macierzy rozdzielczości i stanów. ADMIN-SHELL i STAFF-PROFILE to osobne epiki i PR-y.

| # | Decyzja | Rekomendacja | Alternatywa |
|---|---|---|---|
| D1 | Podział na epiki | Dwa epiki po kolei w tej sesji. **ADMIN-SHELL** (sam wygląd, bez zmian API): tokeny bez WCAG, pola formularzy, sidebar i menu, topbar, okruszki, motyw jasny/ciemny/systemowy, pełny ekran, logowanie Keycloaka, favicon, usunięcie „Cen”. **STAFF-PROFILE** (nowe funkcje z API): profil z awatarem i powiadomienia. | Jeden epik ze wszystkim: jeden PR, ale z migracjami, API i wyglądem naraz, trudniejszy do sprawdzenia |
| D2 | Klawiatura i etykiety w panelu po zniesieniu WCAG | Zostają (działanie z klawiatury, etykiety pól, `aria-live`, focus po akcji), bo testy i E2E na nich stoją, a koszt jest zerowy; zmienia się tylko wygląd (kolory, ramki, fokus jak we wzorcu) | Usunąć też te wymagania z panelu |
| D3 | Strony Keycloaka | Własne szablony FTL w `worf-panel` (`template.ftl`, `login.ftl`, `login-reset-password.ftl`, a w tym samym wyglądzie także kod jednorazowy, konfiguracja TOTP i nowe hasło), z tymi samymi `id` i `name` pól, na których stoją E2E, `kc_login.py` i k6 | Zostać przy samym CSS: układu dwukolumnowego, ikon w polach ani zdjęcia nie da się wtedy wiernie zrobić |
| D4 | Elementy wzorca bez funkcji na logowaniu | Bez „Sign in with Google/Github”, „Create an account” (konta zakłada administrator) i „Keep me signed in” (wylogowanie po 15 min bezczynności zostaje). Pole „Nazwa użytkownika” z ikoną osoby zamiast e-maila | Włączyć „Zapamiętaj mnie” w realmie |
| D5 | Zdjęcie i tło logowania | Zdjęcie e-commerce (magazyn, paczki) z Wikimedia Commons na wolnej licencji, w repo z wpisem w `THIRD_PARTY_NOTICES.md`, jak zdjęcia danych demo. Ozdobniki tła jako własny SVG w stylu wzorca (grafik szablonu nie wolno skopiować) | Zdjęcie z puli danych demo w Garage: wymaga podpisanego adresu imgproxy na stronie Keycloaka |
| D6 | Zawartość topbaru | Od lewej: wyszukiwarka „Szukaj produktu…” jak „Quick Search…”; po prawej motyw, powiadomienia (w STAFF-PROFILE), pełny ekran, „Sklep” (zamiast ikony aplikacji wzorca), separator, awatar z imieniem i rolą, menu konta. Bez Mega Menu, Apps, języka i konfiguratora wyglądu (brak funkcji) | Dodać też elementy bez funkcji jako atrapy |
| D7 | Tryb ciemny | Pełny: drugi zestaw tokenów z ciemnej skórki Paces, wybór Jasny/Ciemny/Systemowy w `localStorage`, każdy ekran sprawdzony w obu trybach. Strony Keycloaka tylko jasne | Tylko jasny (bez przełącznika) |
| D8 | Ekran „Ceny” | Usunąć z menu i routera. Zmiana ceny i historia zostają w karcie „Ceny i stany” produktu (ten sam kod okien), wybór wariantów promocji dalej korzysta z `fetchPricePage`. E2E zmiany ceny przechodzi na formularz produktu. Duże platformy (Shopify, Magento) nie mają osobnej listy cen poza cennikami B2B | Zostawić i przerobić według listy Paces |
| D9 | Menu | „Produkty” jako jedna pozycja (D21), nowa ikona dla „Ustawień logowania” (dziś ta sama zębatka co „Ustawienia sklepu”), grupa „Magazyn” według decyzji z planu magazynu (#1405, D-menu), jeśli ją zatwierdzisz | Bez zmian poza „Produktami” |
| D10 | Awatar (STAFF-PROFILE) | Domyślny awatar dla każdego: graficzny awatar panelu (sylwetka, bez pliku), nie kółko z inicjałami. Własne zdjęcie: upload w profilu do Garage (prywatny bucket), serwowane przez imgproxy z podpisanym adresem od API, przycinane do kwadratu; usunięcie przywraca domyślny | Zestaw gotowych ilustracji do wyboru jako domyślne |
| D11 | Profil (STAFF-PROFILE) | Strona `/profile` z menu konta: awatar, imię i nazwisko, e-mail (z Keycloaka), role (tylko odczyt), zmiana hasła i ponowna konfiguracja TOTP przez akcje Keycloaka (`kc_action`), wybór motywu. Topbar pokazuje imię i nazwisko zamiast loginu | Profil tylko z awatarem |
| D12 | Powiadomienia (STAFF-PROFILE) | Tabela w API: powiadomienie grupowe (odbiorców wyznacza uprawnienie właściciela) albo pracownika (typ, obiekt, czas; tekst i link buduje panel), znacznik przeczytania per pracownik, 30 dni retencji (`docs/features/staff-profile/spec.md`). Panel odpytuje licznik co 60 s (bez WebSocketów), dzwonek z liczbą, lista ostatnich 10, „Oznacz wszystkie jako przeczytane”, strona „Wszystkie”. Zdarzenia na start: opinia do moderacji, nowe zgłoszenie zwrotu lub reklamacji, zwrot płatności do wykonania, zakończony eksport albo import (własny), bez niskich stanów | Inny zestaw zdarzeń: wybierasz |
| D13 | Zrzuty porównawcze | Poza repo (licencja szablonu): `~/Development/claude/admin-shell-ui/shots/`, Paces po lewej, nasz ekran po prawej, przy 1440, 1280, 1024, 768 i 375 px, stan domyślny, po najechaniu, kliknięciu, z fokusem, po przewinięciu i w trybie ciemnym. Logowanie i reset hasła porównane z `bootstrap/auth-card-sign-in.html` i `auth-card-reset-pass.html`, które wskazałeś | — |

## Kolejność i styk z innymi sesjami

1. ADMIN-SHELL najpierw tokeny i wspólne pola, bo sesje ekranów (produkty, kategorie, magazyn, opinie) budują na
   nich. Po wejściu do `develop` one robią rebase. Zmiany ich plików (listy, tabele, karty KPI) zostają u nich.
2. Sidebar, menu, topbar, okruszki, tryb ciemny, pełny ekran.
3. Logowanie Keycloaka i favicon (osobny obszar `infra/keycloak`, motywy w obrazie z `infra/keycloak/Dockerfile`).
4. Usunięcie „Cen” i dokumentacja (spec ADMIN-DESIGN: powłoka, tokeny, odstępstwa; ADR; `CLAUDE.md`).
5. STAFF-PROFILE po zatwierdzeniu D10–D12: projekt API (skill `design`, `security` dla uploadu), migracje,
   endpointy, klient, profil, awatar, powiadomienia.

## Ryzyka

- Zmiana tokenów i pól dotyka każdego ekranu: przegląd wizualny całego panelu w obu trybach.
- Szablony FTL Keycloaka trzeba utrzymać przy aktualizacji Keycloaka (szablony `keycloak.v2` się zmieniają).
- Tryb ciemny ujawni kolory „na sztywno” w ekranach innych sesji: lint tokenów już ich zabrania.
- Powiadomienia per rola przy dużej liczbie zdarzeń: limit i retencja w D12, licznik z indeksu po (odbiorca, czas).
