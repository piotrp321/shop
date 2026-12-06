# Audyt kompletności funkcjonalnej (2026-12-05)

| | |
|---|---|
| Rewizja | `41d77436` (`origin/develop` z 2026-12-05) |
| Punkt odniesienia | `docs/reports/ecommerce-functional-audit-2026-11-18.md` (rewizja `1aeb5076`) |
| Cel, według którego oceniano | decyzja właściciela z 2026-12-05: Shop jest demonstracyjną platformą e-commerce i projektem pokazowym ASH 2.0, bez prawdziwej sprzedaży. Symulatory płatności, poczta w klastrze i brak pełnej zgodności prawnej działającego przedsiębiorstwa wystarczają. Właściciel przyjął kierunek audytu 2026-12-06 z uwagami (rozdział 10); `docs/vision.md` zaktualizowano w tym samym PR |
| Zakres | sklep (`apps/store` z BFF), API (`openapi.json`, `openapi-admin.json`), panel (`apps/admin`), konfiguracja `prod`; otwarte zgłoszenia (205, odczyt przez `tools/agent-security/github_trust.py`); porównanie z Shopify Basic, Shopware 6 CE, Sylius 2.x i PrestaShop 9 |
| Metoda | odczyt specyfikacji i kodu (dwóch audytorów kodu w świeżym kontekście, kluczowe twierdzenia sprawdzone ponownie w kodzie przez sesję prowadzącą), research konkurencji z oficjalnych stron (komórki bez potwierdzenia oznaczone `*`), synteza według kryterium z rozdziału 2 |
| Poza zakresem | bezpieczeństwo, wydajność, infrastruktura, redesign panelu, proces agentów (osobne audyty, sesje i program PERF); przy zgłoszeniach z tych obszarów raport wskazuje tylko zależności od celu |
| Status | kierunek przyjęty 2026-12-06, decyzje uzupełniające z tego samego dnia w rozdziale 10; zgłoszenia i tablica uporządkowane według rozdziału 8; audyt zakończony, bez specyfikacji i zmian w kodzie |

## 1. Wniosek

**Zbudowane procesy są prawie kompletne, ale w trzech miejscach urywają się na ekranie, a odwiedzający worf.pl widzi
tylko część z nich.** Brakuje:

- anulowania nieopłaconego zamówienia przez pracownika;
- przyjęcia zwracanego towaru na stan;
- płatności do zwrotu, które dziś widać tylko w bazie.

Wyszukiwarka, najmocniejszy element demo, nie ma faset marki i parametrów, choć dane już są. Nie znajduje też fraz ze
słowem „do”. Konta klientów są w `prod` wyłączone, więc po zakupie gość widzi zamówienie tylko przez godzinę.

Drugi wniosek: **roadmapa po MVP była zbudowana pod prawdziwą sprzedaż**. Trzy epiki w całości wykraczały poza cel
demonstracyjny (prawdziwy operator płatności #769, faktury #771, publiczny panel #179), a cztery miały w zakresie
głównie zgodność prawną albo integracje. Rozdział 8 opisuje, jak je uporządkowano 2026-12-06.

Kolejność dalszej pracy (rozdział 9) domyka to, co istnieje, bez nowych integracji i mechanizmów:

1. ORDER-PROCESS (#1212): procesy zamówienia.
2. SEARCH-COMPLETENESS (#1213): wyszukiwarka i katalog.
3. Minimum prawne i prywatności publicznego demo (#770, #119).
4. Status zamówienia gościa i włączenie istniejących kont klientów (#776).

## 2. Cel i kryterium oceny

Funkcja ma wartość demonstracyjną, gdy spełnia co najmniej jedno z poniższych:

1. **Domyka proces**, który odwiedzający przechodzi w sklepie albo w panelu. Bez niej proces urywa się albo zostawia
   niespójny stan, który widać na ekranie: zwrot bez przyjęcia towaru, zamówienie, którego nie da się anulować,
   płatność, której nikt nie widzi.
2. **Jest widoczna** dla odwiedzającego worf.pl w jego zwykłej wizycie albo dla osoby, której właściciel pokazuje
   panel.
3. **Pokazuje skalę albo jakość wykonania**, którą demo ma udowodnić: wyszukiwanie i fasety na 10 mln produktów,
   spójność zamówień i stanów, Omnibus.

Nie ma wartości demonstracyjnej funkcja, której jedynym uzasadnieniem jest przepis, prawdziwe pieniądze, prawdziwa
przesyłka, księgowość albo praca prawdziwego zespołu obsługi. Nie ma jej też parytet z konkurencją. Porównanie
z platformami (rozdział 6) służy tylko do ustalenia, jak wygląda kompletny proces.

Wyjątek stanowią obowiązki każdego publicznego serwisu, niezależne od sprzedaży. Kasa demo i rejestracja zbierają dane
osobowe wpisywane przez odwiedzających. Ten wyjątek obejmuje tylko minimum: informację, kto prowadzi serwis i co
dzieje się z danymi, oraz okres przechowywania danych.

## 3. Co się zmieniło od 18.11

| Obszar | 18.11 | Teraz | Dowód |
|---|---|---|---|
| Dostawa | brak pojęcia dostawy | metody kurierskie z ceną brutto, progiem darmowej dostawy, kolejnością i szablonem linku; koszt w koszyku („Dostawa od…”, „Do darmowej dostawy brakuje…”), w kasie i w sumie zamówienia; VAT od dostawy proporcjonalnie do stawek towarów; numer przesyłki przy „Wyślij” i po wysyłce, link w e-mailu i na koncie | `docs/features/delivery/spec.md`, `OrderTotals.php`, `CartPage.tsx:508-529`, `PUT /admin/orders/{id}/tracking-number` |
| Dane produktu | krótki opis | marka, opis długi (zwykły tekst do 5000 znaków), do 30 parametrów, SKU (unikalny) i EAN (cyfra kontrolna) na wariancie, JSON-LD z `brand`, `sku`, `gtin` | `docs/features/product-data/spec.md`, `ProductTexts.tsx`, `VariantCodes.tsx`, `product-json-ld.ts` |
| Nadużycia | podgląd kodu bez limitu, blokowanie stanu przez gości | limity prób kodu, logowania i składania zamówień | `docs/features/abuse-limits/spec.md` |
| Domykanie zamówień | jedna wiadomość decydowała o wygaśnięciu | siatka wygaszania i zamykania porzuconych płatności (CronJob `order-expiry`) | `docs/features/async-reliability/spec.md` |
| Spójność kasy | — | zamówienie powstaje dokładnie z koszyka i danych pokazanych w kasie | `docs/features/cart-order-consistency/spec.md` |
| Cena i stan w formularzu produktu | dwa osobne ekrany | także karta „Ceny i stany” w formularzu istniejącego produktu | `ProductFormView.vue:556` |

Bez zmian: płatności (dwa symulatory; port `PaymentProvider` ma tylko `createSession`, `cancelSession`
i odczyt webhooka, bez zwrotu i odczytu stanu: `apps/api/src/Payment/Application/Port/PaymentProvider.php`), strony
prawne i zgody, NIP, konto klienta poza historią zamówień, ustawienia sklepu, pracownicy, eksport, CMS, e-maile
czystym tekstem bez danych sprzedawcy.

## 4. Stan funkcji

Stan faktyczny, niezależny od celu; ocenę według celu demonstracyjnego zawiera rozdział 7. Legenda: **✔** działa, **◐** częściowo, **✖** brak. Kolumna „Zgłoszenie” wskazuje otwarte zgłoszenie po porządku z rozdziału 8, „poza celem” albo „brak”.

### 4.1. Sklep (klient)

| Funkcja | Stan | Co brakuje | Zgłoszenie |
|---|---|---|---|
| Karta produktu: opis, parametry, marka, kody, dostępność, warianty, zoom | ✔ | — | — |
| Dane producenta i bezpieczeństwa (GPSR) | ✖ | pola producenta, osoby odpowiedzialnej w UE, ostrzeżeń | poza celem (7.4) |
| Omnibus przy promocji | ✔ | informacja przy kodzie rabatowym (wykładnia UOKiK, do potwierdzenia prawnego) | brak |
| Wyszukiwarka: polska odmiana, literówki, fasety osi wariantów i ceny | ✔ | — | — |
| Fraza wielowyrazowa | ◐ | `multi_match` z `operator: and` i bez listy słów pomijanych (`ProductSearchQuery.php:606,617`, `ProductIndexDefinition.php:293`): „buty do biegania” wymaga słowa „do” w nazwie, kategorii albo krótkim opisie; 18.11 dawała 0 wyników, mechanizm się nie zmienił (wynik na dzisiejszych danych niesprawdzony) | brak |
| Fasety marki i parametrów | ✖ | marka i parametry nie są w indeksie (PRODUCT-DATA D10) | #1213 |
| Normalizacja wartości kolorów w fasetach | ✖ | „czarny/czarne/czarna” to trzy filtry | brak |
| Sortowanie | ◐ | trafność, nazwa, cena; brak „najnowsze” i domyślnego innego niż A–Z | brak |
| Podpowiedzi, synonimy | ✖ | — | brak |
| Koszyk z kosztem dostawy, trwały koszyk gościa i klienta | ✔ | — | — |
| Kasa gościa i klienta, wybór metody dostawy, kod rabatowy | ✔ | — | — |
| Paczkomat / punkt odbioru z mapą | ✖ | DELIVERY etap 2; decyzja właściciela P3: „brak Paczkomatów nie blokuje startu sprzedaży” | brak (etap 2 bez zgłoszenia) |
| Akceptacja regulaminu, linki do dokumentów w kasie | ✖ | — | #770 |
| Firma i NIP w kasie | ✖ | — | #1214 |
| Zapisane adresy | ✖ | — | #117, #776 |
| Prawdziwe metody płatności (BLIK, szybki przelew, karta) | ✖ | symulatory `DemoCardProvider`, `DemoTransferProvider` | poza celem (7.4) |
| Status zamówienia gościa | ◐ | strona potwierdzenia przez ciasteczko ważne 1 h (`checkout/cookies.ts:9`), brak linku do statusu w e-mailu | #776 |
| Historia zamówień z numerem przesyłki | ◐ | działa dla konta, ale konta są wyłączone w `prod` | #776 |
| Odstąpienie / zwrot zgłaszany przez klienta, reklamacja | ✖ | status `returned` ustawia tylko personel | #770 (odstąpienie); reklamacje: brak |
| Profil, usunięcie konta, zgody | ✖ | — | #776, #119 |
| Strony: regulamin, prywatność, dostawa i płatności, zwroty i reklamacje, kontakt; dane sprzedawcy w stopce | ✖ | stopka ma tylko logo, kategorie i prawa autorskie | #770 |
| Baner zgód cookies | nie dotyczy dziś | sklep używa tylko ciasteczek niezbędnych; potrzebny dopiero z analityką | — |
| E-maile: potwierdzenie, płatność, wysłane z linkiem, anulowanie, zwrot paczki | ◐ | czysty tekst, bez danych sprzedawcy, pouczenia i wzoru formularza odstąpienia; brak e-maila „zwrot pieniędzy wykonany”; w `prod` nie wychodzą | #770; e-mail zwrotu: brak |
| Strona główna | ◐ | treść w kodzie (`src/home/home-content.ts`) | brak |
| Opinie, lista życzeń, polecane, porzucone koszyki, newsletter, analityka, feedy | ✖ | — | brak |

### 4.2. Zaplecze (panel i API)

| Funkcja | Stan | Co brakuje | Zgłoszenie |
|---|---|---|---|
| Produkty: CRUD, zdjęcia, warianty (2 osie), publikacja, kategorie z przekierowaniami | ✔ | generator kombinacji wariantów | brak |
| Ceny z historią i Omnibus, stany z przyjęciem, korektą i historią ruchów | ✔ | przyjęcie wielu wariantów naraz, dostawca, dokument, cena zakupu | brak |
| Stawki VAT | ◐ | stałe w `PolishVatRates.php:17-25`, opisane w kodzie jako przykładowe; klasy nazwane po asortymencie demo; brak weryfikacji przez księgowego | poza celem (7.4) |
| Import i eksport CSV produktów, cen, stanów | ✖ | jedyną drogą masową jest seed z CLI | #772 |
| Promocje | ◐ | tylko procent na wybrane warianty; brak kwotowej, na kategorię, koszykowej | brak |
| Kody rabatowe | ◐ | procent albo kwota, minimum, limit łączny; brak limitu na klienta i generatora | #797 (generator) |
| Dostawa: metody, ceny, próg, numer przesyłki | ✔ | etykiety, integracja z przewoźnikiem, cena od wagi | brak (etap 2) |
| Zamówienia: lista z filtrami, szczegół z historią, wysyłka, dostarczenie, anulowanie `paid`, zwrot całości | ✔ | — | — |
| Anulowanie zamówienia `new` przez pracownika | ✖ | `OrderStatus::allowedStaffTransitions()` nie ma przejść dla `new`; zamówienie wygasa samo po 30 min (`Order::PAYMENT_TIME`) | brak |
| Zwrot przywracający stan magazynowy | ✖ | `Order.php:322`: „The goods do not go back on the stock by themselves” | brak |
| Zwroty częściowe, wysyłki częściowe, edycja zamówienia i adresu, zamówienie ręczne | ✖ | decyzje DELIVERY P10, P13 | #586 (częściowo) |
| Notatki wewnętrzne | ◐ | tylko notatka przy zmianie statusu | #586 |
| Zwroty do wykonania z Ordering (anulowanie, zwrot) | ✔ | filtr `refund` na liście, kolejki na pulpicie, oznaczenie wykonania | — |
| Płatności do zwrotu z Payment (`refund_required_reason`) | ✖ | widoczne tylko w bazie | #221 w #1212 |
| Zwrot pieniędzy przez operatora | ✖ | port nie ma zwrotu | poza celem (7.4) |
| Akcje masowe, eksport zamówień | ✖ | — | #586 (eksport; akcje masowe poza celem) |
| Klienci: lista i karta (odczyt) | ✔ | edycja, reset hasła, anonimizacja i eksport RODO | #119 |
| Pracownicy i role w panelu | ✖ | konsola Keycloaka | brak |
| Dziennik zmian | ◐ | historie cen, stanów i zamówień z autorem; brak wspólnego dziennika | ślad audytowy w #775 |
| Ustawienia sklepu (dane sprzedawcy, termin płatności, próg niskiego stanu = 5 w `AvailabilityLevel.php:13`, treści e-maili) | ✖ | — | brak |
| Raporty | ◐ | pulpit: dziś, 7 i 30 dni brutto towarów; brak zakresu dat, netto i VAT, raportu produktów, odjęcia zwrotów | brak |
| E-mail do sklepu o nowym zamówieniu, powiadomienie o niskim stanie | ✖ | tylko kafel na pulpicie | brak |
| CMS, strony treści, pola SEO | ✖ | — | #770 (strony prawne) |
| Klucze API, webhooki wychodzące, feedy | ✖ | — | brak |
| Wiele magazynów | ✖ | — | #684 |

## 5. Co dziś widzi odwiedzający worf.pl

Konfiguracja `prod` (`infra/k8s/environments/prod/values.yaml`) ma `demoNotice: true`, `customerAccounts: false`,
`orderMail: mailpit`, `keycloak.mail: brevo` i `noindex: true`. W dniu audytu panel `admin.worf.pl` był za Cloudflare
Access z listą uprawnionych e-maili; po decyzji z 2026-12-06 Access jest opcjonalny i domyślnie wyłączony (5.1).

| Krok procesu | Zbudowany | Widoczny dla odwiedzającego | Przyczyna |
|---|---|---|---|
| Katalog, listing, fasety, wyszukiwarka na 10 mln produktów | ✔ | ✔ | — |
| Karta produktu z Omnibusem, wariantami, parametrami | ✔ | ✔ | — |
| Koszyk z kosztem dostawy, kod rabatowy, kasa gościa | ✔ | ✔ | — |
| Płatność symulatorem, potwierdzenie | ✔ | ✔ | — |
| Status zamówienia po zakupie | ◐ | ◐ | strona potwierdzenia przez ciasteczko ważne 1 h; poza tym tylko konto (wyłączone) |
| E-maile zamówienia (potwierdzenie, płatność, wysyłka z linkiem, anulowanie) | ✔ | ✖ | Mailpit w klastrze |
| Rejestracja, logowanie, historia zamówień | ✔ | ✖ | `customerAccounts: false` (5.2) |
| Panel: zamówienia, katalog, ceny, stany, promocje, kody, dostawa, klienci, pulpit, role | ✔ | ✖ | konto realmu `backoffice` tylko dla zaproszonych (5.1) |

### 5.1. Czy panel można bezpiecznie udostępnić istniejącymi rolami

Właściciel zastrzegł, że publiczny panel nie jest priorytetem i nie wolno dla niego budować osobnych środowisk,
resetu ani izolacji danych. Przy tych ograniczeniach **żadnej istniejącej roli nie da się bezpiecznie udostępnić
publicznie**:

| Rola | Uprawnienia (voter) | Dlaczego nie publicznie |
|---|---|---|
| `admin` | wszystko, ze stanem systemu | pełna kontrola nad danymi i sklepem |
| `support` | podgląd zamówień i klientów, anulowanie, zwrot, wykonanie zwrotu pieniędzy (`OrderVoter`: `VIEWERS`, `CUSTOMER_SERVICE`) | widzi wszystkie zamówienia z danymi osobowymi odwiedzających (e-mail, telefon, adres) |
| `warehouse` | podgląd zamówień, wysyłka, dostarczenie, numer przesyłki, stany (`OrderVoter`: `SHIPPERS`, `StockVoter`) | widzi dane osobowe w zamówieniach; zmienia stany widoczne w publicznym sklepie |
| `marketing` | produkty, kategorie, promocje, kody (`ProductVoter`, `CategoryVoter`, `PromotionVoter`, `DiscountCodeVoter`) | bez danych osobowych, ale zmienia nazwy, opisy, ceny promocyjne i drzewo kategorii publicznego sklepu, a bez resetu nie ma jak tego cofnąć |

Rola tylko do odczytu nie istnieje, a i tak widziałaby dane osobowe w zamówieniach. **Rekomendacja: panel pokazuje
się na zaproszenie istniejącymi mechanizmami**, bez zmian w kodzie. Właściciel zakłada osobie konto w realmie
`backoffice` z rolą dobraną do pokazu (`make -C infra/k8s create-admin`, runbook `infra/k8s/README.md`). #179
zamknięto z tym uzasadnieniem.

**Cloudflare Access jest opcjonalny i domyślnie wyłączony** (decyzja właściciela z 2026-12-06). W repozytorium nie ma
integracji z Access: to aplikacja w Cloudflare Zero Trust, a panel, API i Keycloak od niej nie zależą. Standardowe
uwierzytelnianie i autoryzacja panelu zostają bez zmian: konto realmu `backoffice` z hasłem, obowiązkowym TOTP
i blokadą brute force, firewall `/api/v1/admin` i votery. Wyłączenie Access odsłania tylko statyczne pliki panelu:
API panelu (`api.<domena>/api/v1/admin`) i logowanie `auth.<domena>` nigdy nie były za Access. Prostą flagą
w istniejącej konfiguracji jest polityka aplikacji Access z akcją Bypass dla wszystkich (Everyone):
- polityka jest: Access wyłączony (domyślnie);
- polityki nie ma: Access działa według zachowanej polityki z listą e-maili.

Aplikacja, domena i lista adresów zostają, więc włączenie nie wymaga odtwarzania integracji (runbook
`infra/k8s/README.md`, krok 2 sekcji Cloudflare). Flaga w `values.yaml` wymagałaby tokenu API Cloudflare i joba, który
zmienia konfigurację Zero Trust, czyli nowego mechanizmu bez potrzeby.

### 5.2. Dlaczego konta klientów są wyłączone i czy można je włączyć

Konta wyłączono przy pierwszym wdrożeniu (`docs/features/deploy/spec.md`, D10 i „Poza zakresem”). Włączenie
publicznej rejestracji miało czekać na politykę prywatności i zabezpieczenia przed nadużyciami (#181), a #774 dopisał
utwardzenie Keycloaka „przed włączeniem kont klientów w `prod`”. Od tego czasu:

- Zrobione:
  - polityka haseł obu realmów (ABUSE-LIMITS, L11);
  - limit rozpoczęć logowania w BFF;
  - limity zamówień konta (L6);
  - `bruteForceProtected` w realmie `shop`;
  - weryfikacja e-maila i E2E rejestracji (`e2e/tests/registration.spec.ts`).
- Otwarte i istotne dla publicznej rejestracji:
  - Formularz rejestracji i resetu hasła Keycloaka nie ma limitu żądań na adres (SA-09). Każda rejestracja wysyła
    e-mail przez Brevo na dowolny adres. Skutek: zalew obcych skrzynek z naszej domeny i wyczerpanie dziennego limitu
    Brevo, który dzieli się z e-mailami panelu.
  - Kasa i rejestracja nie mają polityki prywatności ani okresu przechowywania danych (#770, #119). To samo minimum
    jest potrzebne dla kasy gościa niezależnie od kont.
- Otwarte, ale bez znaczenia dla włączenia w demo: SA-24 do SA-28, SA-10 i SA-11 (Low albo dotyczą kont
  pracowników). Zostają w #774.

**Weryfikacja e-maila przy obecnym użyciu Mailpita.** Prod ma dwie osobne drogi poczty:
- Mailpit w klastrze (`orderMail: mailpit`) przyjmuje tylko e-maile zamówień z API. Nie ma publicznego adresu i nic
  z niego nie wychodzi na zewnątrz.
- Keycloak wysyła przez Brevo (`keycloak.mail: brevo`): weryfikację adresu przy rejestracji, reset hasła realmu `shop`
  i e-maile `create-admin` realmu `backoffice`.

Weryfikacja działa więc jak w prawdziwym sklepie:
1. Klient zakłada konto na formularzu Keycloaka.
2. Dostaje na swoją skrzynkę e-mail z linkiem przez Brevo.
3. Bez kliknięcia linku nie zaloguje się (`verifyEmail: true`).
4. Potwierdzeń zamówień nie dostanie, bo zostają w Mailpicie. Status zamówienia widzi w historii konta, a gość pod
   linkiem z #776.

Przełączenie Keycloaka na Mailpit (`keycloak.mail: mailpit`) nie jest dobrą drogą. Odwiedzający nie przeczyta linku,
więc trzeba by wyłączyć weryfikację, reset hasła przestałby działać, a e-maile `create-admin` nie dotarłyby do
pracowników. Ceną Brevo jest ryzyko z SA-09, które zamyka reguła Cloudflare z wniosku niżej.

**Wniosek: konta można włączyć bez rozbudowy aplikacji.** Wystarczą przełącznik `customerAccounts: true` i jedna
reguła rate limiting Cloudflare na rejestrację, reset hasła i logowanie realmu `shop` (krok konfiguracji, nie kod).
Muszą je poprzedzić strony z #770 i okres przechowywania z #119. Edycję danych i usunięcie konta daje natywna konsola
konta Keycloaka. Zakres opisuje #776, a #774 ma zaktualizowaną zależność.

## 6. Porównanie z dojrzałymi platformami

Pełna tabela z legendą i źródłami jest w dodatku A. Na potrzeby celu demonstracyjnego wynikają z niej trzy rzeczy:

1. **Kompletny proces posprzedażowy wygląda u wszystkich czterech platform podobnie.** Pracownik może anulować
   zamówienie przed płatnością. Zwrot pieniędzy i przyjęcie towaru na stan to osobne kroki: towar wraca na stan tylko
   wtedy, gdy pracownik to zaznaczy (Shopify „restock”, PrestaShop „re-stock products”, Sylius RefundPlugin bez
   zmiany stanu\*). Płatności wymagające zwrotu są widoczne przy zamówieniu, a klient sprawdza status zamówienia bez
   konta. U nas brakuje każdego z tych elementów, choć reszta procesu jest zbudowana.
2. **Fasety marki i parametrów są w rdzeniu każdej platformy.** U nas marka i parametry są już w danych produktu, ale
   nie trafiają do indeksu.
3. **Polskie płatności, InPost, faktury i KSeF to u wszystkich czterech integracje albo moduły, nie rdzeń.** W demo,
   które nie sprzedaje, nie budujemy ich wcale, bo symulator pokazuje ten sam proces. Nie decyduje o tym to, czy
   konkurencja je ma.

Omnibus liczony z historii cen to funkcja, której żadna z czterech platform nie ma w rdzeniu. Warto go eksponować
w demo, ale nie trzeba budować wokół niego niczego nowego.

## 7. Klasyfikacja braków według celu demonstracyjnego

Kategorie:

- **Krytyczne:** proces, który istnieje, urywa się albo zostawia niespójny stan; albo publiczne demo nie spełnia
  minimum wobec danych odwiedzających.
- **Istotne:** pokazują jakość, którą demo ma udowodnić, albo odsłaniają istniejące funkcje.
- **Opcjonalne:** podnoszą wiarygodność, ale proces jest kompletny bez nich.
- **Poza celem:** potrzebne tylko przy prawdziwej sprzedaży.

### 7.1. Krytyczne

| # | Brak | Dlaczego | Zgłoszenie |
|---|---|---|---|
| D1 | Anulowanie zamówienia `new` przez pracownika | pracownik nie może nic zrobić z nieopłaconym zamówieniem (`OrderStatus::allowedStaffTransitions()` zwraca `[]` dla `new`). Powód z ORDER-MANAGEMENT P2, otwarta sesja płatności, ma już rozwiązanie: CronJob `order-expiry` zamyka płatności zamówień, których nie da się opłacić (`payment:close-abandoned`, ASYNC-RELIABILITY W6) | #1212 |
| D2 | Przyjęcie zwracanego towaru na stan, osobno od zwrotu pieniędzy | rejestracja zwrotu nie zmienia stanu (`Order.php:322`) i tak ma zostać, bo ani zwrot pieniędzy, ani sama rejestracja zwrotu nie oznaczają, że towar wrócił. Brakuje kroku, w którym magazyn zapisuje, które pozycje i ile sztuk faktycznie wróciło w stanie do sprzedaży. Tylko te sztuki trafiają na stan, istniejącym przyjęciem Inventory (`ReceiveStock` z kluczem z zamówienia i linii) | #1212 |
| D3 | Płatności do zwrotu z Payment w panelu (po terminie, podwójne, po anulowaniu) | proces kończy się w bazie (SA-22); symulator pozwala odwiedzającemu zapłacić po terminie | #221 w #1212 |
| D4 | Minimum wobec danych odwiedzających: strony „O demo” i polityka prywatności w stopce, informacja „nie podawaj prawdziwych danych” w kasie i przy rejestracji, anonimizacja danych osobowych zamówień rzeczywistych odwiedzających po 30 dniach, z wyłączeniem wygenerowanych danych demo | publiczna kasa zbiera dane osobowe niezależnie od sprzedaży; to też warunek włączenia kont (5.2) | #770, #119 |

### 7.2. Istotne

| # | Brak | Dlaczego | Zgłoszenie |
|---|---|---|---|
| I1 | Fasety marki i parametrów | dane są od PRODUCT-DATA etap 1 (D10 odłożyło fasety); najbardziej widoczna część demo ich nie pokazuje | #1213 |
| I2 | Fraza wielowyrazowa z „do”, „na”, „dla” | `operator: and` bez słów pomijanych (`ProductSearchQuery.php:606,617`); klient nie znajduje produktów z katalogu | #1213 |
| I3 | Sortowanie „najnowsze”, jedna wartość koloru w fasecie | „czarny/czarne/czarna” to trzy filtry; może wystarczyć poprawka słowników generatora | #1213 |
| I4 | Status zamówienia gościa pod trwałym linkiem | po godzinie gość traci wgląd w zamówienie i nie zobaczy wysyłki ani numeru przesyłki | #776 |
| I5 | Włączenie istniejących kont klientów | rejestracja, logowanie i historia zamówień są zbudowane, a w `prod` niewidoczne; włączenie bez rozbudowy (5.2) | #776 |
| I6 | Import i eksport CSV produktów, cen i stanów | jedyną drogą masową jest dziś seed z CLI; standardowy proces katalogu w panelu | #772 |
| I7 | Notatki wewnętrzne zamówienia i eksport listy zamówień do CSV | dwa najczęstsze narzędzia obsługi zamówień | #586 |

### 7.3. Opcjonalne

Kolejność według stosunku wartości do kosztu:

- zakup na firmę, czyli nazwa firmy i NIP w kasie, bez faktur (#1214);
- książka adresowa (#117), po włączeniu kont;
- promocje kwotowe i na kategorię, generator kodów (#797);
- zwrot częściowy z kwotą;
- raport sprzedaży z zakresem dat;
- punkt odbioru jako metoda dostawy z listą punktów z danych demo, bez integracji i mapy;
- generator kombinacji wariantów;
- edycja zamówienia i zamówienie ręczne;
- opinie i lista życzeń.

Żadnej z nich nie zaczyna się bez decyzji właściciela.

### 7.4. Poza celem: nie budować

| Brak | Dlaczego poza celem | Zgłoszenie |
|---|---|---|
| Prawdziwy operator płatności, zwrot i uzgadnianie stanu przez API, wyłącznik symulatora | symulator pokazuje ten sam proces | #769 (zamknięty) |
| Prawdziwa poczta zamówień (Brevo zamiast Mailpit) | Mailpit wystarcza; wysyłka na adresy wpisane przez odwiedzających to ryzyko nadużyć | poza #770 |
| Regulamin sprzedaży i zgoda w kasie, pouczenie i formularz odstąpienia, odstąpienie online, treści od prawnika, dane sprzedawcy w e-mailach | zgodność prawna sprzedawcy | poza #770 |
| Dane GPSR, waga produktu | zgodność prawna i integracja z przewoźnikiem | poza #772 |
| Faktury, KSeF, korekty, weryfikacja stawek VAT przez księgowego | księgowość prawdziwej firmy | #771 (zamknięty) |
| Paczkomat z mapą InPost, etykiety, broker kurierski | integracje przewoźnika | DELIVERY etap 2 (bez zgłoszenia) |
| Eksport i usunięcie danych na żądanie jako funkcje aplikacji | w demo pojedyncze żądania obsługuje właściciel ręcznie | poza #119 |
| Publiczne konta demo w panelu | wymagają resetu albo izolacji danych (5.1); panel pokazujemy zaproszonym przez konto `backoffice` | #179 (zamknięty) |
| E-mail do sklepu o nowym zamówieniu, ustawienia sklepu i konta pracowników w panelu | potrzebne prawdziwemu zespołowi; konta pracowników są w realmie | brak |
| Akcje masowe, Ctrl+K, dziennik zmian w panelu | rozwiązania na zapas przy demo; ślad audytowy (SA-20) został w #775 | poza #586 |
| Łączenie zamówień gościa z kontem o tym samym e-mailu | dotyczy klientów kupujących wielokrotnie | #118 (zamknięty) |
| Wiele walut, języków, B2B, marketplace, karty podarunkowe, lojalność, blog, page builder, newsletter, GA4, feedy, porzucone koszyki | budowanie na zapas | brak |

## 8. Porządek zgłoszeń i roadmapy (wykonany 2026-12-06)

Przed każdym zamknięciem sprawdzono zależności, a zasadne funkcje przeniesiono do zgłoszeń, które zostają.
Odwołania w specyfikacjach i wizji poprawiono w tym samym PR co raport.

### 8.1. Nowe zgłoszenia

| Zgłoszenie | Zakres |
|---|---|
| #1212 ORDER-PROCESS | D1, D2, D3 (z #221) |
| #1213 SEARCH-COMPLETENESS | I1–I3 (fasety marki i parametrów przeniesione z #772) |
| #1214 Zakup na firmę bez faktur | jedyna część #771 zostawiona po zamknięciu, opcjonalna |

Nowe zgłoszenia mają etykietę `agent` i czekają na triage właściciela (ASH 2.0).

### 8.2. Zamknięte (powód „not planned”)

| Zgłoszenie | Co zachowano |
|---|---|
| #769 PAYMENT-OPERATOR | #221 → #1212; #444 (token CSRF symulatora) zostaje osobnym błędem; SA-03 należy do przeglądu bezpieczeństwa (szybka poprawka z ABUSE-LIMITS L7) |
| #771 INVOICING | zakup na firmę → #1214 |
| #179 Publiczne demo | dostęp do panelu na zaproszenie (5.1); RODO dla gości → #119 i #770 |
| #118 Zamówienia gościa przy koncie | — |

### 8.3. Zawężone

| Zgłoszenie | Nowy zakres | Przeniesione albo poza zakresem |
|---|---|---|
| #770 LEGAL-CONTENT | „O demo”, polityka prywatności, informacja w kasie i przy rejestracji | regulamin sprzedaży, pouczenia, Brevo dla zamówień, SA-36 (w demo zamierzone) |
| #119 PRIVACY | anonimizacja danych osobowych zamówień rzeczywistych odwiedzających po 30 dniach; wygenerowane dane demo (adresy w domenach `example.com`, `example.net`, `example.org`, RFC 2606) wyłączone | SA-20, SA-39 i #558 → #775; eksport i usunięcie na żądanie poza zakresem |
| #776 CUSTOMER-ACCOUNT | link statusu gościa, włączenie kont, edycja i usunięcie natywną konsolą Keycloaka | #117 opcjonalne; #118 zamknięte |
| #772 PRODUCT-DATA | import i eksport CSV | fasety → #1213; GPSR i waga poza celem |
| #586 ADMIN-TOOLS | notatki, eksport CSV | akcje masowe, Ctrl+K i dziennik zmian poza zakresem; #221 → #1212 |
| #774 IDENTITY-HARDENING | bez zmian zakresu | zależność: włączenie kont blokuje tylko SA-09, które #776 zakłada regułą Cloudflare |
| #775 OPS-GUARDS | dopisane SA-20, SA-39 i #558 z #119 | — |

### 8.4. Bez zmian

- **#684 (wiele magazynów):** zostaje w zakresie projektu (decyzja właściciela z 2026-12-06) i trafia na tablicę po
  domknięciu istniejących procesów (8.5).

- **Zgłoszenia operacyjne i bezpieczeństwa** (#766, #690, #773, #296) nie są przedmiotem tego audytu. Ich część
  uzasadniona „prawdziwymi klientami” traci to uzasadnienie, ale publiczny serwer dalej ich potrzebuje.
- **Wydajność** (#781, #484) i **redesign panelu** należą do innych sesji i nie zostały zmienione. #1213 ma
  zależność od #781 (SEARCH-FACETS) do uzgodnienia.
- **Pozostałe:** #797, #777, #778 i zgłoszenia `ash`.

### 8.5. Kolejność na tablicy „Backlog sklepu”

Po bieżących pozycjach (#779 i #781 w toku, #980, #829):

1. #1212 ORDER-PROCESS
2. #1213 SEARCH-COMPLETENESS
3. #770 LEGAL-CONTENT
4. #119 PRIVACY
5. #776 CUSTOMER-ACCOUNT
6. #772 PRODUCT-DATA (CSV)
7. #766 PROD-GUARDS
8. #690 kopie
9. #586 ADMIN-TOOLS
10. #684 wiele magazynów
11. #1214 zakup na firmę
12. #777 i #778
13. #775, #774, #773, #780, #484 bez zmiany kolejności między sobą

## 9. Rekomendowana kolejność

Zasady:

- Najpierw domykamy istniejące procesy, potem jakość wyszukiwarki i katalogu, potem odsłaniamy to, co jest
  zbudowane.
- Każdy krok to mały epik bez nowych usług i integracji.
- Epiki bez wspólnego kodu idą równolegle.

1. **#1212 ORDER-PROCESS**: anulowanie `new`, przyjęcie zwrotu na stan osobno od zwrotu pieniędzy, płatności do
   zwrotu w panelu. Zmiana zamówień, stanów i pieniędzy, więc wymaga skilla `design` i przeglądu przez `verifier`.
2. **#1213 SEARCH-COMPLETENESS**, równolegle z 1 (moduł search, bez wspólnego kodu). Przebudowa indeksu na worf.pl za
   zgodą.
3. **#770 i #119**: strony demo i okres przechowywania; małe i niezależne od 1 i 2.
4. **#776**: link statusu gościa (bez zależności, może iść wcześniej), potem włączenie kont po 3 i po regule
   Cloudflare.
5. **#772 (CSV)** i **#586 (notatki, eksport)**.
6. **#684 wiele magazynów**: nowa funkcja w zakresie projektu, po domknięciu istniejących procesów. Zmienia model
   stanów i rezerwacji, więc zaczyna się od skilla `design` i decyzji właściciela o agregatach.
7. Opcje z 7.3, każda osobno na decyzję właściciela.

## 10. Decyzje właściciela

Przyjęte 2026-12-06, z uwagami, które zmieniły raport:

- Kierunek audytu przyjęty. `docs/vision.md` opisuje Shop jako demonstracyjną platformę e-commerce i projekt pokazowy
  ASH 2.0, nie sklep do rzeczywistej sprzedaży.
- Priorytet: kompletność istniejących procesów biznesowych, wyszukiwarki i katalogu.
- Zwrot środków nie oznacza przywrócenia towaru na stan; liczy się faktyczne przyjęcie zwracanego towaru (D2).
- Publiczny panel nie jest priorytetem; bez osobnych środowisk, resetu i izolacji danych (5.1).
- Treści prawne tylko w zakresie rzeczywistych potrzeb publicznego demo (D4, #770).
- Najpierw wykorzystywać i domykać to, co istnieje.
- #684 (wiele magazynów) zostaje w zakresie projektu jako dalszy rozwój.
- Cloudflare Access przed panelem jest opcjonalny, domyślnie wyłączony, przełączany polityką Bypass bez usuwania
  integracji. Standardowe uwierzytelnianie i autoryzacja panelu zostają (5.1).
- Retencja danych osobowych rzeczywistych odwiedzających: 30 dni, z wyłączeniem wygenerowanych danych demo (#119).
- Weryfikacja e-maila klientów zostaje przez Brevo, poczta zamówień w Mailpicie (5.2).

Otwarte: triage nowych zgłoszeń #1212, #1213 i #1214 (etykieta `agent`).

## 11. Ograniczenia

- Stan funkcji ustalono z kodu i specyfikacji, bez przejścia ścieżek na działającym stosie (na hoście pracowały stosy
  innych sesji). Widoczność na worf.pl wynika z konfiguracji `prod` i specyfikacji wdrożenia, nie z wizyty na
  serwerze.
- Uprawnienia ról (5.1) odczytano z voterów API; panel może ukrywać część ekranów, ale granicę wyznacza API.
- Dostępność reguły rate limiting w planie Cloudflare dla worf.pl (5.2) trzeba potwierdzić przy wdrożeniu #776.
- Wynik frazy „buty do biegania” na dzisiejszych danych nie był sprawdzany; ustalony jest mechanizm zapytania.
  Nie sprawdzono też, czy różne formy kolorów pochodzą tylko ze słowników generatora.
- Porównanie z konkurencją: dokumentacja Syliusa wymagała logowania, opis rdzenia PrestaShop 9 był niepełny; komórki
  z `*` mają średnią pewność. Wnioski z rozdziału 6 opierają się na funkcjach, które wszystkie cztery platformy mają
  zgodnie.

## Dodatek A. Porównanie z platformami (research 2026-12-05)

Legenda: N natywnie w planie bazowym lub rdzeniu, P płatny plan albo dodatek, F darmowy moduł poza rdzeniem
(oficjalny lub społeczności), I integracja zewnętrzna, — brak, `*` bez potwierdzenia w oficjalnym źródle.

| Funkcja | Shopify Basic | Shopware 6 | Sylius 2.x | PrestaShop 9 |
|---|---|---|---|---|
| Atrybuty i fasety | N\* | N\* | atrybuty N\*, fasety F/I\* | N\* |
| Marka, producent | N\* | N\* | —\* | N\* |
| SKU / EAN | N\* | N\* | SKU N\*, EAN —\* | N\* |
| Pola GPSR | I\* | ?\* | —\* | —\* |
| Import/eksport CSV, edycja zbiorcza | N\* | N | —\* | N\* |
| Zestawy | I\* | I\* | —\* | N\* |
| Generator wariantów | N\* | N\* | N\* | N\* |
| Reguły koszyka, kwotowe, kategoria, limit na klienta | N\* | N | N\* | N\* |
| Karty podarunkowe | N\* | I/P\* | —\*/I | F/I\* |
| Metody, stawki, próg, waga | N\* | N | N\* | N\* |
| Paczkomaty InPost | I | I\* | F | F |
| Numer śledzenia i e-mail | N\* | N\* | N\* | N\* |
| Wysyłka częściowa | N\* | —\* | P | N\* |
| Zwroty online (RMA) | N\* | P (Rise) | P (Plus) | częściowo (za flagą) |
| Zwrot częściowy ze stanem | N\* | N\* | F (RefundPlugin) | N\* |
| Zwrot przez bramkę z panelu | N\* (Shopify Payments) | I\* | F\*/I\* | I\* |
| Edycja zamówienia | N\* | N\* | —\* | N\* |
| Zamówienia ręczne | N\* | N\* | —\*/P\* | N |
| Notatki wewnętrzne | N\* | N\* | N\* | N\* |
| Faktury PDF i korekty | I\* | N\* | F (InvoicingPlugin, RefundPlugin) | N\* |
| Firma i NIP w kasie | I\*/N\* | N\* | I\* | N\* |
| KSeF | I | I\* | I\* | I |
| Książka adresowa | N\* | N\* | N\* | N\* |
| Narzędzia RODO | N\* | N\* | —\* | F\* |
| Konta personelu, role | — | N | P (Plus) | N\* |
| Dziennik zmian | — | I | —\* | N\*/I\* |
| Edytowalne e-maile | N\* | N | —\* | N\* |
| Strony CMS | N | N | F\* | N\* |
| Blog | N | —\* | F\*/I\* | F\* |
| SEO meta i przekierowania | N\* | N | N\*/F\* | N\* |
| Opinie | I\* | N | N\* | F\* |
| Lista życzeń | I\* | N\* | F\* | F\* |
| Porzucone koszyki | N\* | —\*/I\* | I\* | F\*/P\* |
| Zgoda na newsletter | N\* | N\* | N\* | F\* |
| Feed Google Merchant | N\* | N\* | F\*/I\* | F\*/P\* |
| Omnibus | I | F; rdzeń od 6.7.16: cena referencyjna | F (PriceHistoryPlugin) | —\* |
| Raporty okresowe | N | N\* | N\* | N\* |
| Eksport zamówień CSV | N\* | N\* | —\* | N\* |
| Publiczne API | N\* | N\* | N\* | N (Admin API, nowe) |
| Webhooki wychodzące | N\* | N (aplikacje) | —\* | — |
| BLIK, P24, PayU, Tpay | BLIK N (Shopify Payments), reszta I | I | F (Tpay, PayU dla 2.x) | F/I (zgodność z 9 niepotwierdzona) |

Źródła:

- Shopify: [plan Basic](https://help.shopify.com/en/manual/intro-to-shopify/pricing-plans/plans-features/basic-shopify-plan),
  [metody płatności w Polsce](https://help.shopify.com/en/manual/payments/shopify-payments/supported-countries/poland/payment-methods),
  [KSeF przez aplikację](https://sufio.com/articles/shopify/e-invoicing/poland-ksef-einvoices/),
  [przykładowa aplikacja Omnibus](https://apps.shopify.com/omnibus-1)
- Shopware: [rdzeń](https://docs.shopware.com/en/shopware-6-en/features/shopware-core),
  [porównanie planów](https://docs.shopware.com/en/shopware-6-en/features/commercial/feature-comparison),
  [webhooki](https://developer.shopware.com/docs/guides/plugins/apps/webhook.html),
  [nota 6.7.16](https://developer.shopware.com/release-notes/6.7/6.7.16.0.html),
  [wtyczka Omnibus](https://store.shopware.com/en/makol73529386666m/omnibus-lowest-price.html)
- Sylius: [Plus](https://sylius.com/plus/), [InvoicingPlugin](https://docs.sylius.com/invoicing-plugin),
  [RefundPlugin](https://docs.sylius.com/refund-plugin),
  [PriceHistoryPlugin](https://packagist.org/packages/sylius/price-history-plugin),
  [Tpay](https://docs-api.tpay.com/sylius/), [InPost](https://packagist.org/packages/calmfox/inpost-sylius),
  [PayU](https://packagist.org/packages/refberg/sylius-payu-plugin)
- PrestaShop: [wydanie 9.0](https://www.prestashop-project.org/releases/prestashop90),
  [zmiany rdzenia 9.0](https://devdocs.prestashop-project.org/9/modules/core-updates/9.0),
  [Admin API](https://help-center.prestashop.com/hc/en-us/articles/27300087998098--Discover-the-new-Admin-API-of-PrestaShop-9),
  [moduł InPost](https://dokumentacja-inpost.atlassian.net/wiki/spaces/PL/pages/89587713),
  [iFirma](https://www.ifirma.pl/integracje/prestashop/),
  [Tpay](https://support.tpay.com/en/developer/addons/prestashop/prestashop)
