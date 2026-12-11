# Audyt funkcjonalny pod projekt pokazowy (2026-12-10)

| | |
|---|---|
| Rewizja | `main` = `83f84451`; `origin/develop` = `41ba7925` (różnica: cache HTML w Varnishu, adresy sklepu, bez nowych funkcji biznesowych) |
| Punkt odniesienia | `docs/reports/functional-completeness-audit-2026-12-05.md` i decyzje właściciela z 2026-12-06 |
| Nowy cel oceny | Shop jako pełnoprawny projekt pokazowy e-commerce na rekrutację Senior Developer / Tech Lead |
| Metoda | odczyt kodu (`apps/store`, `apps/admin`, `apps/api`, `openapi*.json`), dwóch audytorów w świeżym kontekście, kluczowe twierdzenia sprawdzone ponownie w kodzie; otwarte i zamknięte zgłoszenia przez `github_trust.py`; bez uruchamiania aplikacji i testów |
| Status | rozdziały 1–6: stan wyjściowy; rozdziały 7–13: decyzje właściciela z 2026-12-10 i finalna roadmapa, zaakceptowana 2026-12-10 |

## 1. Wniosek

**Rdzeń e-commerce jest kompletny i dojrzalszy niż w większości projektów pokazowych.** Cała roadmapa z audytu 5.12
została zrealizowana w 5 dni: anulowanie nieopłaconych zamówień, zwroty z przyjęciem na stan, płatności do zwrotu
(#1226), strony demo i retencja (#1232, #1230), link statusu gościa i konta klientów w `prod` (#1235, #1237), notatki
i eksport zamówień (#1241), wiele magazynów (#1270), import i eksport CSV (CSV-TRANSFER), faktury, korekty i atrapa KSeF
z NIP w kasie (#1306). Z tamtej listy otwarte są tylko fasety marki i parametrów (#1227, wstrzymane).

Ścieżki „kup” i „obsłuż zamówienie” są domknięte od katalogu po fakturę korygującą. Wrażenie niedokończonego sklepu
dają dziś trzy rzeczy, które rekruter zobaczy w pierwszych minutach:

1. **Proces posprzedażowy po stronie klienta nie istnieje.** Zwrot i korektę obsługuje tylko pracownik, a reklamacji
   nie ma wcale. To jedyny kompletny proces biznesowy, który urywa się na ekranie klienta, choć cały backend zwrotu
   (pozycje, przyjęcie na stan, zwrot płatności, korekta faktury) już jest.
2. **Sklep nie ma elementów „żywego” katalogu:** opinii, podpowiedzi w wyszukiwarce, produktów podobnych. Każda
   z porównywanych platform ma je w rdzeniu albo w darmowym module.
3. **Stopka i treści są szczątkowe** (tylko „O demo” i polityka prywatności, strona główna w kodzie), a panel nie ma
   raportu sprzedaży z zakresem dat ani zarządzania treścią.

**Kompletność** (metoda w rozdziale 5): **Sklep ok. 75%** (procesy rdzenia 94%), **Panel ok. 69%** (procesy rdzenia
100%). Właściciel przyjął 13 pozycji zakresu i docelowy wygląd sklepu i panelu (rozdział 7). Finalna roadmapa
z kolejnością, kosztami i kryteriami ukończenia jest w rozdziałach 8–11.

## 2. Co zmienia nowy cel względem decyzji z 6.12

Audyt z 5.12 oceniał funkcje kryterium „domyka proces, widać ją na demo albo pokazuje skalę”. Cel rekrutacyjny
dokłada jedno kryterium: **funkcja, której brak rekruter odczyta jako niedokończenie**, bo jest standardem każdego
współczesnego sklepu. Decyzje z 6.12 zostają (prawdziwe płatności, przewoźnicy, KSeF, publiczny panel, akcje masowe,
RODO w panelu, konta pracowników w panelu poza zakresem). Jedna rekomendacja ich dotyka i wymaga decyzji
właściciela: **zgłoszenie zwrotu przez klienta**. Właściciel przyjął je 2026-12-10 (rozdział 7, POST-SALE). W 7.4 audytu z 5.12 „odstąpienie online” było poza
celem jako zgodność prawna. Tu proponuję je jako proces biznesowy, bez pouczeń i formularzy prawnych.

## 3. Sklep: stan funkcji

Legenda: ✔ działa, ◐ częściowo, ✖ brak. Dowody: ścieżki w `apps/store`, chyba że podano inaczej.

| Obszar | Funkcja | Stan | Czego brakuje | Dowód |
|---|---|---|---|---|
| Nawigacja | strona główna, mega menu z drzewa kategorii, strony kategorii, breadcrumbs | ✔ | treść hero w kodzie (`src/home/home-content.ts`, „There is no CMS”) | `src/catalog/MegaMenu.tsx`, `app/c/[...path]` |
| | stopka i strony informacyjne | ◐ | są tylko `/o-demo` i `/polityka-prywatnosci`; brak „Kontakt”, „Dostawa i płatności”, „Zwroty i reklamacje” | `src/catalog/SiteFooter.tsx:7` |
| Wyszukiwanie | pełny tekst z polską odmianą | ✔ | — | `app/szukaj/page.tsx` |
| | fasety: kategoria, osie wariantów, cena, dostępność | ◐ | marka i parametry (#1227, wstrzymane przez regresję ES); fraza „buty do biegania” (#1213) | `ListingFilters.tsx` |
| | sortowanie (trafność, nazwa, cena, najnowsze), paginacja, stany puste | ✔ | — | `SortSelect.tsx:10-14` |
| | podpowiedzi w polu wyszukiwania | ✖ | autocomplete fraz i produktów; spec wyszukiwarki ma je poza zakresem | `SearchBox.tsx`, `docs/features/search/spec.md:28` |
| Karta produktu | galeria z zoomem, warianty, dostępność, Omnibus, parametry, JSON-LD | ✔ | — | `ProductDetailsView.tsx`, `PromotionNotice.tsx` |
| | produkty podobne / polecane | ✖ | — | brak kodu |
| | opinie i oceny | ✖ | — | brak endpointu i UI |
| Koszyk | gość i konto, scalanie po logowaniu, ilości, koszt i próg darmowej dostawy | ✔ | — | `src/cart/merge.ts`, `CartPage.tsx:526-529` |
| | kod rabatowy | ✔ | wpisywany w kasie, nie w koszyku (świadomy wybór) | `CheckoutPage.tsx:120` |
| Kasa | gość i konto, adres, metoda dostawy, firma i NIP | ✔ | — | `CheckoutPage.tsx`, `BillingFields.tsx` |
| | zapisane adresy | ✖ | książka adresowa (#117) | — |
| | punkt odbioru / paczkomat | ✖ | tylko kurier na adres (decyzja DELIVERY) | `docs/features/delivery/spec.md:51` |
| Płatności | dwa symulatory, ponowienie, strona statusu | ✔ | — | `PaymentConfirmation.tsx`, `apps/api/src/PaymentSimulator` |
| Promocje | cena przekreślona, oznaczenie, najniższa cena 30 dni | ✔ | — | `TileOffer.tsx`, `ProductPrice.tsx` |
| Konto | rejestracja i logowanie (Keycloak), edycja i usunięcie (konsola Keycloaka) | ✔ | własny ekran profilu (natywna konsola wystarcza, decyzja #776) | `app/auth/*` |
| | dane do faktury, historia zamówień, szczegół z datami statusów i linkiem śledzenia, faktury PDF z korektami | ✔ | — | `app/konto/*`, `OrderDetailPage.tsx:195`, `OrderInvoices.tsx` |
| | trwały link statusu zamówienia gościa | ✔ | — | `app/zamowienie/[orderId]` |
| E-maile | potwierdzenie, płatność, wysyłka, anulowanie, zwrot, faktura | ✔ | czysty tekst; w `prod` trafiają do Mailpita, więc odwiedzający ich nie widzi | `apps/api/src/Ordering/Application/*Text.php` |
| Posprzedaż | zgłoszenie zwrotu (odstąpienia) przez klienta | ✖ | brak endpointu i UI; zwrot rejestruje tylko pracownik | brak kodu |
| | reklamacja | ✖ | brak w całym systemie | brak kodu |
| Pozostałe | lista życzeń, powiadomienie o dostępności, newsletter, ostatnio oglądane, porównywarka | ✖ | — | brak kodu |
| | 404/500, SEO, mapa strony, dostępność | ✔ | otwarte poprawki UX i a11y w #777 (czekają na redesign) | `app/not-found.tsx`, `app/error.tsx` |

## 4. Panel: stan funkcji

| Obszar | Funkcja | Stan | Czego brakuje | Dowód |
|---|---|---|---|---|
| Pulpit | KPI dziś, 7 i 30 dni (przychód, liczba, AOV, zmiana), kolejki „Do obsługi”, ostatnie zamówienia | ✔ | — | `views/DashboardView.vue`, `dashboard/todo.ts` |
| Raporty | raport sprzedaży | ✖ | zakres dat, wykres, netto i VAT, zwroty odjęte, top produkty i kategorie | brak |
| Katalog | produkty (CRUD, zdjęcia z alt, publikacja, status indeksu), kategorie (drzewo, przenoszenie, przekierowania) | ✔ | usuwanie produktu (świadomie brak) | `ProductFormView.vue`, `CategoriesView.vue` |
| | warianty (2 osie, do 100) | ◐ | generator kombinacji osi | `ProductFormView.vue` |
| | parametry i marka | ◐ | marka to tekst, nie słownik | `CreateProductRequest` |
| | pola SEO (meta title, description) | ✖ | metadane liczone automatycznie | `docs/features/catalog-page-metadata` |
| Ceny i promocje | ceny netto/VAT/brutto z historią i autorem, Omnibus | ✔ | — | `PricesView.vue` |
| | promocje | ◐ | tylko procent na wybrane warianty; brak kwotowej i na kategorię/markę | `PromotionFormView.vue` |
| | kody rabatowe (procent, kwota, minimum, limit łączny) | ✔ | limit na klienta, generator (#797) | `DiscountCodeFormView.vue` |
| Magazyn | magazyny, stany per magazyn, przyjęcia, korekty z powodem, historia ruchów, plan kompletacji | ✔ | — | `InventoryView.vue`, `WarehousesView.vue` |
| | przesunięcie między magazynami | ✖ | — | brak endpointu |
| | niski stan | ◐ | kolejka na pulpicie; próg stały w kodzie | `AvailabilityLevel.php` |
| Zamówienia | lista z filtrami, szczegół z osią czasu i autorem, notatki, przejścia (anuluj, wyślij, dostarcz, zwróć), numer przesyłki, eksport CSV | ✔ | — | `OrderDetailView.vue`, `OrderTimeline.vue` |
| | wysyłka częściowa, edycja zamówienia, zamówienie ręczne, akcje masowe | ✖ | decyzje DELIVERY i 6.12 | — |
| Płatności | płatności zamówienia, płatności do zwrotu (anulowane, po terminie, podwójne), oznaczenie wykonania | ✔ | zwrot przez bramkę (poza zakresem: symulator) | `PaymentRefundsView.vue` |
| Zwroty | zwrot wybranych pozycji i ilości, wycena zwrotu, osobne przyjęcie na stan, kolejka zwrotów | ✔ | zgłoszenie od klienta i kolejka zgłoszeń | `/return-quote`, `/return-restock` |
| | reklamacje | ✖ | — | brak |
| Klienci | lista i karta (kontakt, podsumowanie, adresy, zamówienia) | ◐ | edycja, grupy; RODO w panelu poza zakresem (6.12) | `CustomerDetailView.vue` |
| Dokumenty | faktury i korekty (zwrot, nabywca, zerowa), PDF, XML, UPO, ponowny e-mail, atrapa KSeF | ✔ | — | `InvoiceDetailView.vue`, `apps/api/src/Invoicing` |
| Import/eksport | import produktów, cen, stanów z zatwierdzeniem i plikiem błędów; eksport 10 list; zadania w tle | ✔ | — | `ImportsView.vue`, `ExportsView.vue` |
| Treści | strony, bloki strony głównej, banery | ✖ | — | brak |
| Konfiguracja | dane sprzedawcy i KSeF, metody dostawy | ✔ | metody płatności, próg niskiego stanu, szablony e-maili | `ShopSettingsView.vue`, `DeliveryMethodFormView.vue` |
| Pracownicy | lista, role (odczyt), TOTP: reset, wyjątki, ustawienia globalne | ◐ | zakładanie kont i przypisanie ról w Keycloaku (decyzja 6.12) | `StaffMemberView.vue`, `LoginSettingsView.vue` |
| Historia operacji | oś czasu zamówienia, historia cen i stanów z autorem, audyt importów i eksportów | ◐ | wspólny dziennik zmian (w #775) | `TransferAuditEntry` |
| Operacje | strona stanu systemu (usługi, outbox, kolejki, indeks, failed), wylogowanie po bezczynności | ✔ | — | `SystemView.vue` |

## 5. Ocena procentowa

**Metoda.** Lista funkcji, które klient albo operator spotyka w typowym sklepie średniej wielkości (rozdziały 3 i 4),
bez funkcji poza zakresem z decyzji 6.12. Każda funkcja ma wagę: **3** proces rdzenia (bez niej sklep nie sprzedaje
albo nie obsługuje zamówień), **2** standard rynkowy (wszystkie porównywane platformy mają ją w rdzeniu albo darmowym
module), **1** uzupełnienie. Stan: ✔ = 1, ◐ = 0,5, ✖ = 0. Wynik to suma ważona przez sumę wag. Liczba zależy od
listy i wag, więc służy do porównania „przed i po”, nie jako miara absolutna.

| | Funkcje | Suma wag | Wynik | Rdzeń (waga 3) |
|---|---|---|---|---|
| Sklep | 26 | 55 | 41 → **75%** | 25,5 / 27 → **94%** (brak faset marki i parametrów) |
| Panel | 27 | 55 | 38 → **69%** | 24 / 24 → **100%** |

Największe ubytki wag: sklep: posprzedaż klienta (2), opinie (2), podpowiedzi (2), książka adresowa (2); panel:
raport sprzedaży (2), reklamacje (2), treści (2), promocje (1), klienci i pracownicy (po 1).

Prognoza: po P0 sklep ok. 79%, panel ok. 73%; po P0 i P1 sklep ok. 93%, panel ok. 80%. Reszta różnicy to świadome
wyłączenia (P2 i poza zakresem).

## 6. Porównanie z rynkiem

Źródło: tabela z dodatku A audytu z 5.12 (Shopify Basic, Shopware 6, Sylius 2, PrestaShop 9, z oficjalnych stron)
uzupełniona o Magento Open Source / Adobe Commerce i Shoper z wiedzy modelu, **bez ponownego researchu w tej sesji**
(oszczędność tokenów). Komórki Magento i Shoper oznaczone `*` mają średnią pewność. Legenda: N rdzeń, P płatny plan,
F darmowy moduł, I aplikacja albo integracja, — brak.

| Funkcja (brak w Shop) | Shopify | Shopware 6 | Magento | PrestaShop | Sylius | Shoper |
|---|---|---|---|---|---|---|
| Opinie i oceny | I | N | N\* | F | N | N\* |
| Podpowiedzi w wyszukiwarce | N | N | N\* | N | — / I | N\* |
| Produkty powiązane | N | N | N\* | F | N (asocjacje) | N\* |
| Zwrot zgłaszany przez klienta | N | P | P (Adobe Commerce)\* | N (za flagą) | P | N\* |
| Reklamacje | I | I | I\* | I | I | N/I\* |
| Książka adresowa | N | N | N\* | N | N | N\* |
| Strony treści (CMS) | N | N | N\* | N | F | N\* |
| Raport sprzedaży z zakresem dat | N | N | N\* | N | ◐ | N\* |
| Promocje na kategorię / kwotowe | N | N | N\* | N | N | N\* |
| Lista życzeń | I | N | N\* | F | F | N\* |
| Konta pracowników z rolami w panelu | N | N | N\* | N | P | N\* |
| Paczkomaty | I | I | I\* | F | F | N\* |

Wnioski:

1. **Opinie, podpowiedzi, produkty powiązane, książka adresowa, strony CMS i raporty z zakresem dat** ma każda
   platforma. Ich brak rekruter rozpozna od razu.
2. **Zwrot zgłaszany przez klienta** ma Shopify w rdzeniu, a pozostali w płatnych planach albo za flagą. W polskim
   sklepie jest oczekiwany; tu backend jest już gotowy, więc koszt jest niski względem wartości.
3. **Reklamacje** wszędzie poza Shoperem są modułem albo integracją. W połączeniu ze zwrotem domykają jednak proces
   posprzedażowy, a to w demo pokazuje modelowanie domeny lepiej niż kolejny mechanizm katalogu.
4. Elementy, których Shop ma więcej niż rdzeń konkurencji: Omnibus z historii cen, faktury z korektami i atrapą KSeF,
   wiele magazynów z planem kompletacji, asynchroniczny import i eksport CSV, skala 10 mln produktów. Warto je
   eksponować w pokazie zamiast dobudowywać parytet.

## 7. Decyzje właściciela (2026-12-10)

Zakres funkcjonalny przyjęty po omówieniu audytu. Po jego realizacji zakres Shopa jest zamrożony.

**Docelowy wygląd:**

- Sklep: kupiony szablon sklepu, wariant Megastore 1.
- Panel: kupiony szablon panelu, skórka Minimal.

Zostaje obecny stack i architektura. Z szablonów bierzemy wyłącznie warstwę wizualną: odbudowujemy ją własnymi
komponentami (Tailwind 4, shadcn/ui, shadcn-vue), bez kodu i zależności szablonu. **Każda kolejna funkcja powstaje od razu
w docelowym wyglądzie.** Repozytorium jest publiczne, a licencja szablonów zabrania rozpowszechniania ich źródeł.
Dlatego w repo nie trafiają pliki, grafiki ani nazwy szablonów, a styl opisujemy ogólnie (jak w `admin-design`, D15).

**Przyjęte funkcje:**

| # | Funkcja | Zakres przyjęty przez właściciela |
|---|---|---|
| 1 | POST-SALE | zwroty i reklamacje zgłaszane przez klienta i gościa, statusy, obsługa w panelu, istniejące zwroty, płatności, stany i korekty |
| 2 | Strony informacyjne i stopka | kontakt, dostawa i płatności, zwroty i reklamacje, regulamin, polityka prywatności, o nas; przy zmianie wyglądu sklepu |
| 3 | Zapisane adresy (#117) | książka adresowa, CRUD, adres domyślny, wybór i zapis w kasie |
| 4 | Opinie | oceny 1–5, tekst, zweryfikowani nabywcy, jedna edytowalna opinia na produkt, moderacja przed publikacją, średnia na listingu i karcie |
| 5 | Raport sprzedaży | zakres dat, netto i brutto, liczba i średnia wartość zamówień, zwroty, wykresy, najlepsze produkty i kategorie, porównanie okresów, CSV |
| 6 | SEARCH | fasety marki i atrybutów, filtry zależne od kategorii, liczniki, podpowiedzi produktów i kategorii, literówki, trafność; razem z audytem ES |
| 7 | Treści sklepu | banery, sekcje produktowe, wyróżnione kategorie, strony informacyjne; bez CMS-a i page buildera |
| 8 | Produkty podobne | do 8 dostępnych, dobór po kategorii, marce, atrybutach i cenie, ES i cache; razem z SEARCH |
| 9 | Ulubione | gość w `localStorage`, zalogowany w bazie, scalenie po logowaniu, osobna strona, dodanie do koszyka |
| 10 | Promocje | kwotowe i procentowe na produkty i kategorie, minimum zamówienia, darmowa dostawa, automatyczne, zasady łączenia |
| 11 | Przesunięcia międzymagazynowe | źródło i cel, pozycje i ilości, walidacja dostępności, statusy, stany, historia ruchów |
| 12 | Punkty odbioru | demonstracyjna baza, wyszukiwanie po miejscowości i kodzie, wybór w kasie, zapis w zamówieniu; bez integracji i mapy |
| 13 | #779 i #1349 | dokończenie bez rozszerzania zakresu |

**Pomijamy:**

- newsletter;
- powiadomienia o dostępności;
- drobne usprawnienia panelu (na razie);
- funkcje wykluczone wcześniej (decyzje z 6.12).

Rozdziały 3–6 pozostają opisem stanu wyjściowego. Prognoza po całej roadmapie: sklep ok. 97%, panel ok. 88% według
metody z rozdziału 5. Do pełnej kompletności brakuje świadomie pominiętych pozycji.

## 8. Weryfikacja istniejących zgłoszeń (bez duplikatów)

Sprawdzone przez `github_trust.py`: 130 otwartych i 257 zamkniętych zgłoszeń. Dla żadnej z przyjętych funkcji nie ma
zamkniętego zgłoszenia, które by ją już dostarczyło. Pierwszeństwo ma istniejący epik, nowe powstają tylko tam, gdzie
nic nie istnieje.

| Pozycja roadmapy | Istniejące zgłoszenie | Rekomendacja |
|---|---|---|
| Wygląd panelu | PR #1354 (sesja „Audyt UX panelu i dopasowanie do wzorca Minimal”), PR #1351 (ekrany logowania panelu); epik #778 ADMIN-UX-FIXES | dokończyć oba PR-y; #778 bez zmian (drobne usprawnienia pominięte); pozycje #778, które #1354 rozwiązuje, zamknąć przy jego merge'u |
| Wygląd sklepu | epik #777 STORE-UX-FIXES i jego zgłoszenia (#201, #202, #368–#372, #422, #631, #630, #850, #851, #860, #861, #865, #879, #887, #901, #262, #345, #848, #849) | **#777 staje się epikiem STORE-DESIGN** (nowy tytuł i zakres); zgłoszenia nieaktualne w nowym układzie zamknąć z powodem, dostępność (#201, #202, #370, #371, #860, #861, #879, #262) sprawdzić i naprawić w nowych komponentach |
| SEARCH + produkty podobne | epik #1213 SEARCH-COMPLETENESS, zadanie #1227; błąd #979 | **#1213 rozszerzyć** o podpowiedzi, literówki, trafność, produkty podobne i audyt ES; #979 zostaje w #779 |
| Zapisane adresy + punkty odbioru | #117 | **#117 jako zadanie nowego epiku CHECKOUT-DELIVERY** (z punktami odbioru), bo oba zmieniają ten sam krok kasy |
| Promocje | zamknięte #96 PROMOTIONS, #225 DISCOUNT-CODES; otwarte #966, #897 (formularz promocji), #967, #662 (testy, w #1349), #797 (generator kodów) | nowy epik PROMOTIONS-2; #966 i #897 wchodzą do niego (te same formularze); #797 nie jest w przyjętym zakresie: zamknąć przy zamrożeniu |
| POST-SALE | zamknięty #1212 ORDER-PROCESS (dostarczył zwrot pozycji, przyjęcie na stan, zwrot płatności) | nowy epik |
| Opinie, raport, treści, ulubione, przesunięcia | brak | nowe epiki |
| Strony informacyjne | zamknięty #770 LEGAL-CONTENT (polityka prywatności, „O demo”) | w STORE-DESIGN, bez nowego zgłoszenia |
| #779, #1349 | otwarte, zakres z roadmapy 10.12 | bez zmian zakresu |

**Stan po akceptacji (2026-12-10).** Założonych jest 7 nowych epików:

- #1357 POST-SALE;
- #1358 REVIEWS;
- #1360 SALES-REPORTS;
- #1361 CONTENT;
- #1362 WISHLIST;
- #1363 PROMOTIONS-2;
- #1364 STOCK-TRANSFERS.

Właściciel wydzielił 2026-12-10 ekrany sklepu z #1357 do osobnego epiku #1371 POST-SALE-STORE (E1S).

Zmienione zgłoszenia:

- #117 jest epikiem CHECKOUT-DELIVERY (zapisane adresy i punkty odbioru);
- #777 jest epikiem STORE-DESIGN;
- #1213 ma rozszerzony zakres SEARCH.

Wszystkie są na tablicy „Backlog sklepu” z polem „Aplikacja”.

## 9. Sprawdzenie istniejących mechanizmów (wpływ na zakres)

- **Promocje** (`apps/api/src/Pricing/Domain`). Działają:
  - promocja katalogowa: procent (`PercentOff`) na wskazane warianty, bez nakładania się (`PromotionOverlap`), z ceną
    Omnibus;
  - kody rabatowe: procent albo kwota, z minimum zamówienia i limitem użyć;
  - próg darmowej dostawy dla metody dostawy (`FreeDeliveryThreshold`).

  Brakuje:
  - promocji kwotowej;
  - zasięgu na kategorię;
  - automatycznej promocji koszyka (minimum zamówienia, rabat albo darmowa dostawa);
  - jawnej zasady łączenia promocji z kodem.

  Promocja na kategorię przy 10 mln produktów nie może rozpisywać wariantów w jednym żądaniu. Musi albo wyliczać się
  przy odczycie ceny, albo rozpisywać w tle przez istniejące partie. To decyzja projektu (skille `design`, `perf`).
- **Przesunięcia**: `StockMovement`, typy ruchów, `WarehouseStock` i historia ruchów już są. Przesunięcie to para ruchów
  (wydanie i przyjęcie) z jednym identyfikatorem i statusem. Bez nowego modułu.
- **Dostawa**: `DeliveryMethod` z ceną, progiem i szablonem śledzenia. Punkt odbioru to nowy rodzaj metody, tabela
  punktów z generatora danych demo i migawka punktu w zamówieniu.
- **Raport**: istnieje `SalesSummary` pulpitu. Panel nie ma biblioteki wykresów. Rekomendacja: dwa proste wykresy
  w SVG bez nowej zależności. Gdyby to nie wystarczyło, nowa zależność wymaga pytania (CLAUDE.md).
- **Zwroty**: wycena zwrotu, przyjęcie na stan, płatności do zwrotu i korekta faktury są z #1212 i INVOICING. POST-SALE
  dodaje zgłoszenie klienta, jego statusy i kolejkę. Decyzja pracownika woła istniejące komendy.
- **Szablon sklepu**: Tailwind, wersje `html` i `developer`. Wariant Megastore ma ekrany:
  - główną, sklep (listing), produkt, koszyk (także pusty);
  - kasę, potwierdzenie zamówienia, konto, śledzenie zamówienia;
  - pomoc, o nas, sklepy stacjonarne (wzór dla punktów odbioru), działy, promocje.

  Pokrywają one wszystkie ekrany sklepu. W archiwum jest katalog `ai-assistants/` z własnymi skillami Claude: to dane
  nieznanego pochodzenia, sesje ich nie ładują.

## 10. Roadmapa

### Epiki

Szacunek pracy to aktywny czas agenta. Koszt to równowartość cen API w USD (metoda w 10.3).

| Kod | Epik (pozycje) | Zakres | Rozmiar | Praca agenta | Koszt API (USD) |
|---|---|---|---|---|---|
| D0 | ADMIN-LOOK (wygląd panelu) | trwa: PR #1354, #1351; przegląd, poprawki, merge | — | 1–3 h | 20–50 |
| D1 | STORE-DESIGN cz. 1 (#777; poz. 2) | tokeny, nagłówek z mega menu, stopka, strona główna (sekcje statyczne), listing, karta produktu, 404 i błąd, strony informacyjne | XL | 20–30 h | 300–450 |
| D2 | STORE-DESIGN cz. 2 (#777) | koszyk, kasa, potwierdzenie, konto, status zamówienia gościa, wygląd logowania realmu `shop` (jak #1351) | L | 12–18 h | 200–300 |
| Q | #779 + #1349 (poz. 13) | według roadmapy 10.12 | L + M | 15–25 h | 250–450 |
| E1 | POST-SALE #1357 (poz. 1) | API zgłoszeń zwrotu i reklamacji klienta i gościa, statusy, e-maile, kolejka i decyzje w panelu wołające istniejące zwroty i korekty, generator danych demo | L | 12–20 h | 200–320 |
| E1S | POST-SALE-STORE #1371 (poz. 1) | ekrany sklepu do API E1: formularz zgłoszenia i statusy w koncie i na stronie zamówienia gościa | S–M | 3–5 h | 50–80 |
| E2 | CHECKOUT-DELIVERY #117 (poz. 3, 12) | książka adresowa i adres domyślny, wybór i zapis w kasie; punkty odbioru z danych demo, wyszukiwarka, wybór, migawka w zamówieniu | L | 12–18 h | 180–300 |
| E3 | REVIEWS #1358 (poz. 4) | opinie zweryfikowanych nabywców, jedna edytowalna, moderacja w panelu, średnia w dokumencie ES na listingu i karcie | L | 12–18 h | 200–300 |
| E4 | SALES-REPORTS #1360 (poz. 5) | agregaty dzienne, zakres i porównanie okresów, netto i brutto, AOV, zwroty, top produktów i kategorii, wykresy SVG, eksport przez istniejący CSV | M–L | 8–14 h | 130–220 |
| E5 | SEARCH (#1213, #1227; poz. 6, 8) | audyt ES, fasety marki i atrybutów zależne od kategorii z licznikami, podpowiedzi, literówki, trafność, produkty podobne (do 8, dostępne, w cache strony) | XL | 25–35 h | 350–550 |
| E6 | CONTENT #1361 (poz. 7, 2) | banery, sekcje produktowe i wyróżnione kategorie strony głównej, treść stron informacyjnych w panelu, unieważnianie w Varnishu | M–L | 10–15 h | 150–250 |
| E7 | WISHLIST #1362 (poz. 9) | `localStorage` dla gościa, zapis w bazie dla konta, scalenie po logowaniu, strona ulubionych, dodanie do koszyka | M | 6–10 h | 100–160 |
| E8 | PROMOTIONS-2 #1363 (poz. 10; #966, #897) | promocja kwotowa, na kategorię, automatyczna promocja koszyka (minimum, rabat, darmowa dostawa), zasady łączenia z kodem | L | 15–22 h | 250–350 |
| E9 | STOCK-TRANSFERS #1364 (poz. 11) | przesunięcie z walidacją dostępności, statusy (utworzone, w drodze, przyjęte, anulowane), ruchy w historii | M | 8–12 h | 120–200 |
| | **Razem** | | | **ok. 160–245 h** | **ok. 2 500–4 000** |

Każdy epik ma w zakresie generator danych demo dla swoich danych: opinie, punkty odbioru, promocje, treści, przesunięcia.
Bez backfilli: dane demo odtwarza generator.

### 10.1 Kolejność, zależności i równoległość

Zależności twarde:

- **D1 przed każdą zmianą interfejsu sklepu** (tokeny, komponenty, układ).
- **D2 przed zmianami kasy i konta**: E2, E1S, strona ulubionych E7, podsumowanie promocji w kasie E8.
- **E2, E8 i E1S zmieniają te same pliki kasy i konta**, więc idą po kolei, nie równolegle. E1S idzie też po E1.
- **E5 przed E6** w części sekcji produktowych, jeśli sekcje mają korzystać z zapytań ES. W przeciwnym razie E6 jest
  niezależny.
- E3, E4, E9 i części API pozostałych epików nie zależą od wyglądu.

| Fala | Strumień A (sklep, UI) | Strumień B (API i panel) | Strumień C (jakość i API) |
|---|---|---|---|
| 0 (teraz) | **D1 STORE-DESIGN cz. 1** | D0 kończy sesja panelu; **E1 POST-SALE**: API, panel po merge'u #1354 | **Q: #779**, potem #1349 (testy panelu po merge'u #1354) |
| 1 | **D2 STORE-DESIGN cz. 2** | E1S POST-SALE-STORE po D2 | E4 SALES-REPORTS, E9 STOCK-TRANSFERS |
| 2 | E2 CHECKOUT-DELIVERY | E3 REVIEWS | E5 SEARCH |
| 3 | E8 PROMOTIONS-2 | E6 CONTENT, E7 WISHLIST | — |

Wygląd sklepu nie blokuje backendu. Części API epików E3, E5 i E8 mogą ruszyć wcześniej, gdy zwolni się strumień:
na gałęzi epiku najpierw API i panel, ekrany sklepu po merge'u właściwej części D.

Najwyżej 3 sesje implementujące naraz. Powody:

- każda ma własny stos Docker, a pula sieci Dockera kończy się przy kilku stosach (#863);
- równoległe pomiary ES na obciążonym hoście są tylko porównawcze;
- przepustowość przeglądu PR-ów przez właściciela.

Każdy epik to jedna gałąź `epic/*` i jeden PR do `develop` (ASH).

**Kalendarz:** ok. 2,5–3,5 tygodnia przy 2–3 strumieniach. O tempie decydują przeglądy i merge'e właściciela oraz
tygodniowe limity subskrypcji, a nie czas agentów. Dla porównania: roadmapa z 5.12 (ok. 10 epików) zeszła w 5 dni.

### 10.2 Model i effort sesji

| Rola | Model | Effort | Gdzie |
|---|---|---|---|
| Sesja implementująca | Opus 5.5 | medium | wszystkie epiki |
| Faza projektu (skill `design`) | Opus 5.5 | high, potem medium | E1, E3 (nowy moduł opinii), E5 (ES przy 10 mln), E8 (pieniądze, skala promocji na kategorię) |
| Sesja implementująca (praca rutynowa) | Sonnet 5.5 | high | E7 WISHLIST, E6 CONTENT, dokumentacja i zamknięcia zgłoszeń przy #777 |
| Porównanie ekranów z wzorcem (skill `qa`, zrzuty) | Sonnet 5.5 (subagent) | medium | D1, D2 i każdy epik z UI |
| `/code-review` w świeżym kontekście | Opus 5.5 | medium; **high** dla E1, E2, E8 (zamówienia, pieniądze) | koniec każdego epiku |
| `verifier` | Sonnet 5.5 | medium | E1, E2, E8, E9, #779 (pieniądze, zamówienia, stany) |
| Fable 5.2 | — | — | nie planuję: według telemetrii kosztuje ok. 2,5× więcej za token niż Opus (10.3), a żaden epik nie wymaga tego uzasadnienia |

### 10.3 Źródło szacunków (telemetria ASH)

- **Rekordy epików natywnych z listopada** (`~/.local/state/shop-metrics/epics/*.json`, 43 epiki; praca agenta i
  wartość API z cennika):
  - epiki funkcji średnie, 5–8 zadań: 4–13 h pracy, 50–150 USD (np. `delivery` 115 USD, `promotions` 98 USD,
    `inventory` 73 USD);
  - duże: `admin-features`, 15 zadań: 25 h, 253 USD; `visual-design`, 10 zadań: 12,7 h, 126 USD;
  - epiki z ciężkim przeglądem ASH 1.x: `api-input-2` 190 USD, `perf-2b` 185 USD.
- **Sesje z grudnia, ASH 2.x** (`sessions/*.json` z transkryptów, przeliczone cenami z Prometheusa): małe epiki to
  26–60 USD (konta klientów, retencja, ORDER-PROCESS), poprawki po QA dużego epiku 128–315 USD (magazyny, CSV-TRANSFER).
- **Ceny efektywne** (Prometheus, ostatnie 10 dni, z cache), za 1 mln tokenów odczytu cache razem z resztą ruchu:

  | Model | USD za 1 mln tokenów odczytu cache |
  |---|---|
  | Opus | ok. 0,42 |
  | Sonnet | ok. 0,25 |
  | Fable | ok. 1,06 |
  | Haiku | ok. 0,11 |

  Wszystkie sesje z ostatnich 10 dni to razem ok. 3 300 USD równowartości API (Opus 83%). Cała roadmapa odpowiada więc
  ok. 8–12 dniom obecnego zużycia.

Wartość USD to **równowartość cen API**, a nie rachunek. Właściciel płaci subskrypcję, więc realnym ograniczeniem są
tygodniowe limity. Liczniki USD Prometheusa nie mają niezależnego źródła (`telemetry.py`). Sesje grudniowe przypisałem
do epików po ostatniej gałęzi sesji, więc ich podział jest przybliżony.

## 11. Kryteria funkcjonalnego ukończenia (zamrożenie zakresu)

Projekt jest funkcjonalnie ukończony, gdy na `develop` i na `main` są spełnione wszystkie warunki:

1. **13 pozycji** z rozdziału 7 jest dostarczonych w przyjętym zakresie, bez pozycji spoza listy.
2. **Każdy ekran sklepu i panelu jest w docelowym wyglądzie**: nie ma ekranu w starym stylu. Odstępstwa od wzorca są
   tylko z powodu WCAG 2.2 AA albo funkcji i są zapisane w specyfikacji wyglądu.
3. **Pięć ścieżek przechodzi bez przerw na danych demo** i każda ma test E2E na najniższym wiarygodnym poziomie:
   1. zakup gościa i klienta (wyszukiwanie z fasetami, ulubione, promocja, punkt odbioru albo zapisany adres, płatność,
      faktura);
   2. obsługa po zakupie (zgłoszenie zwrotu albo reklamacji, decyzja, przyjęcie na stan, zwrot płatności, korekta, status
      u klienta);
   3. praca operatora (zamówienia, stany, przesunięcie, moderacja opinii);
   4. raport sprzedaży z eksportem;
   5. treści strony głównej i stron informacyjnych z panelu.
4. **Jakość:**
   - #779 i #1349 zamknięte;
   - brak otwartego potwierdzonego błędu gwarancji (pieniądze, zamówienia, stany, uprawnienia);
   - `quick` i pełne CI zielone bez ponowień przez kolejne przebiegi kandydata do `main`;
   - lista jakości z CLAUDE.md spełniona w nowych ekranach (klawiatura, focus, 375 px, polskie komunikaty, stany).
5. **Dane demo**: generator wypełnia dane każdej nowej funkcji.
6. **Dokumentacja**: każda funkcja ma `docs/features/<funkcja>/spec.md` zgodny z kodem, a plany są usunięte.
7. **Zamknięcie backlogu**:
   - zgłoszenia nieobjęte zakresem są zamknięte z powodem albo oznaczone jako poza zamrożonym zakresem;
   - po zamrożeniu dopuszczalne są tylko poprawki błędów, UX, wydajność i operacje.

Warunek pokazu spoza zakresu funkcji: demo działa publicznie na nowym serwerze, a wybór serwera należy do właściciela.

## 12. Zasada wyglądu dla przyszłych sesji

Utrwalona 2026-12-10, bez nowych procedur i skilli:

- ADR `docs/adr/ui-reference-templates.md`: wzorce, ścieżki lokalnych kopii, licencja.
- `CLAUDE.md`:
  - sekcja „Wygląd”;
  - punkt „Wygląd” na liście jakości, która obowiązuje autora i przegląd;
  - sekcje „Wygląd” w `apps/store/CLAUDE.md` i `apps/admin/CLAUDE.md`.
- Skill `qa`: porównanie zrzutu z ekranem wzorca.
- `docs/vision.md`: wygląd sklepu i zakres końcowy.
- Pamięć projektu Claude.
- Lokalne kopie:
  - sklep: `~/.local/state/store-design/framo-1.0.0/`, bez katalogu `ai-assistants/` z archiwum;
  - panel: `~/.local/state/admin-panel/paces/Paces_v1.5.0/`.

## 13. Ograniczenia

- Stan funkcji ustalono z kodu, bez przejścia ścieżek na działającym stosie i bez wizyty na worf.pl.
- Porównanie rynkowe dla Magento i Shopera bez źródeł w tej sesji (`*`).
- Szacunki kosztów są przybliżone (10.3). Pracochłonność E5 i E8 zależy od decyzji projektu o skali (ES, promocje na
  kategorię) i może przekroczyć górną granicę.
- Archiwum szablonu sklepu przejrzałem tylko z listy plików, bez rozpakowania.
