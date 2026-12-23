# PROMOTIONS: promocje i cena Omnibus

Punkt 10 „Zakresu MVP” z `docs/vision.md`, część 1: promocje z ceną Omnibus (najniższa cena z 30 dni przed obniżką)
w sklepie. Kody rabatowe to część 2 (`docs/features/discount-codes/spec.md`). Reguły cen i rabatów liczy wyłącznie API
(Pricing), fronty tylko wyświetlają.

Issues: #96 (PROMOTIONS), #1363 (PROMOTIONS-2)
Zakres: `apps/api/src/Pricing`, `apps/api/src/Cart`, `apps/api/src/Ordering`, `apps/api/src/Catalog`, `apps/api/src/Shared`, `apps/api/tests`, `apps/api/config`, `apps/api/migrations`, `apps/api/openapi.json`, `apps/api/openapi-admin.json`, `apps/store/src/catalog`, `apps/store/app/[...path]`, `apps/admin/src/promotions`, `apps/admin/src/prices`

**Zależności.** Pricing z historią cen (`docs/features/pricing/spec.md`), oferta produktów listy w Cart
(`docs/features/cart/spec.md`), unieważnianie cache sklepu (`docs/features/product-page/spec.md`), zamówienie z kopią cen
(`docs/features/checkout/spec.md`), dostawa (`docs/features/delivery/spec.md`), kody rabatowe
(`docs/features/discount-codes/spec.md`), przebudowa indeksu (`docs/features/async-indexing/spec.md`).

## Cel i zakres

- **Promocja katalogowa**: pracownik planuje na okres `[startsAt, endsAt)` obniżkę procentową (1–90%) albo kwotową
  (1 gr – 10 000 zł) wybranych wariantów (1–1000) albo wszystkich produktów kategorii i jej podkategorii. W tym okresie
  cena skuteczna wariantu (oferta, kafelek, strona produktu, indeks wyszukiwania, koszyk, zamówienie) to cena
  katalogowa po najkorzystniejszej promocji.
- **Promocja koszykowa**: automatyczny rabat procentowy albo kwotowy albo darmowa dostawa od minimalnej wartości
  produktów w koszyku.
- **Kombinacje**: promocja i kod mówią, z jakimi rodzajami rabatu się łączą; z dozwolonych kombinacji wygrywa najniższa
  kwota do zapłaty razem z dostawą.
- **Cena Omnibus**: przy produkcie przecenionym sklep pokazuje najniższą cenę skuteczną wariantu z 30 dni przed chwilą,
  od której obowiązuje bieżąca obniżona cena. Liczy ją Pricing z historii cen, historii promocji i historii
  przynależności produktów do kategorii.
- Panel: zarządzanie promocjami; blokada zmiany ceny wariantu w aktywnej promocji katalogowej. Sklep: cena skuteczna
  i Omnibus na kafelku i stronie produktu (z JSON-LD).

Poza zakresem:
- programy lojalnościowe (issue);
- promocje na marki albo „cały sklep”;
- cena promocyjna wpisywana per wariant;
- filtr „tylko promocje” i sortowanie po wysokości obniżki w wyszukiwarce;
- pokazywanie procentu albo kwoty obniżki od ceny katalogowej (R8).

## Decyzje

Decyzje użytkownika:

| # | Decyzja |
|---|---|
| Q1 | Promocje widzi i zmienia tylko pracownik z uprawnieniem `marketing.promotions.manage`. |
| Q5 | Promocja ma obowiązkowy koniec, najwyżej 90 dni po początku. Po rozpoczęciu można zmienić tylko nazwę i koniec (wcześniej albo później, nie przed „teraz”); zaplanowaną można zmieniać całą (poza rodzajem) i usunąć; zakończonej nie można zmienić ani usunąć. |
| Q13 | Ceny katalogowej wariantu w aktywnej promocji katalogowej nie można zmienić (409 `price-locked-by-promotion`); zmiana wymaga zakończenia promocji. Przeliczenie po zmianie klasy działa bez zmian (brutto zostaje). Przy zaplanowanej promocji cena się zmienia. Wariant bez ceny nie może trafić do promocji wariantów (422). |

Decyzje architektoniczne:

| # | Decyzja |
|---|---|
| A1 | Promocje należą do Pricing (`docs/vision.md`, tabela contextów). Agregat `Promotion`, zapis przez rekordy Doctrine według ogólnej zasady. Pricing jest jedynym miejscem obliczeń ceny skutecznej, Omnibusa i wyceny koszyka. |
| A2 | Cena skuteczna jest liczona przy odczycie z ceny katalogowej i promocji aktywnych w chwili odczytu (`GetCurrentPrices`), bez zapisywania jej w tabeli. Granice okresów promocji (opóźnione wiadomości na transporcie `promotions`) publikują zdarzenia, które reindeksują produkty i unieważniają ich cache sklepu (promocja wariantów: `PromotionPricesChanged` na produkt; promocja kategorii: jedno `CategoryPromotionPricesChanged`, niżej). |

### Decyzje PROMOTIONS-2 (#1363)

Decyzje właściciela z 2026-12-13.

| # | Decyzja |
|---|---|
| R1 | Promocja katalogowa: rabat procentowy albo kwotowy; zasięg to wybrane warianty albo kategoria ze wszystkimi podkategoriami. Zasięg kategorii jest dynamiczny (produkt dodany do kategorii dostaje promocję, przeniesiony poza zasięg ją traci) i nie jest materializowany jako powiązania promocji z wariantami. |
| R2 | Promocje katalogowe mogą się nakładać; dla wariantu obowiązuje najniższa cena, bez sumowania. Rabat kwotowy pomija warianty z ceną katalogową równą albo niższą od kwoty rabatu (panel wyjaśnia tę zasadę). |
| R3 | Blokada Q13 zostaje dla wariantów objętych aktywną promocją, także przez kategorię; nadanie pierwszej ceny nowemu wariantowi jest dozwolone. |
| R4 | Promocja koszykowa: automatyczny rabat procentowy, kwotowy albo darmowa dostawa od minimalnej wartości zamówienia. Progi liczone od wartości produktów brutto po promocjach katalogowych, przed rabatami koszykowymi i kodami, bez dostawy. Najwyżej jeden automatyczny rabat koszykowy i najwyżej jeden kod. |
| R5 | Łączenie konfigurowane w promocji i kodzie (rodzaje: katalogowa, koszykowa, kod, darmowa dostawa), zgoda obustronna. Domyślnie: katalogowa+koszykowa tak, katalogowa+kod tak, koszykowa+kod nie, darmowa dostawa z każdym rodzajem tak. Z dozwolonych kombinacji wygrywa najniższa kwota do zapłaty, remisy deterministycznie. Koszykowa+kod: najpierw rabat koszykowy, potem kod od pozostałej wartości. |
| R6 | Cena katalogowa w sklepie i indeksie nie zależy od kodu; niezgodność z promocją katalogową ogranicza dodatkowy rabat, nie cofa obniżki. Niewykorzystany kod nie zużywa limitu. |
| R7 | Omnibus (wariant A): cena odniesienia odtwarzana przy odczycie z historii cen, historii promocji i minimalnej historii przynależności (zmiany kategorii produktu i zmiany rodzica kategorii, wiersz append-only w transakcji zmiany, ze stanem początkowym). Bez materializacji historii cen skutecznych wariantów i bez generycznej historii katalogu. Cena odniesienia to najniższa cena skuteczna z 30 dni przed chwilą, od której obowiązuje bieżąca obniżona cena; czasy z zatwierdzenia w bazie, więc opóźnienie indeksowania nie zniekształca historii. Wydajność odczytu potwierdza pomiar. |
| R8 | Zmiana Q11: gdy cena skuteczna nie jest niższa od ceny Omnibus (albo ceny Omnibus nie ma), sklep nie prezentuje produktu jako przecenionego w żadnym miejscu (kafelek, strona produktu, JSON-LD, koszyk, kasa): bez oznaczenia „Promocja” i bez linii Omnibus. Procentu ani kwoty obniżki od ceny katalogowej sklep nie pokazuje (UOKiK, komunikat z 12.01.2026; TSUE C-330/23). |
| R10 | Koszyk mieszany: linie wycenione promocją katalogową niezgodną z rabatem koszykowym albo kodem wypadają z jego podstawy; procent liczony od pozostałych linii, kwota = min(kwota rabatu, podstawa), rozkład tylko na zgodne pozycje istniejącą metodą największych reszt (zaokrąglenia, VAT i zwroty z kwot pozycji). Podstawa 0: rabat nie działa, kasa podaje powód, kod nie zużywa limitu. Próg zawsze od pełnej wartości produktów. |
| R11 | Promocja darmowej dostawy obejmuje metody z progiem darmowej dostawy (`FreeDeliveryThreshold`), metody bez progu zostają płatne. Darmowa dostawa niezgodna z promocją katalogową nie przysługuje, gdy choć jedna linia koszyka jest wyceniona tą promocją. |
| R12 | Zmiana P6 (`docs/features/delivery/spec.md`): próg metody dostawy porównywany z wartością produktów po promocjach katalogowych, przed rabatem koszykowym i kodem. Kod nie odbiera już darmowej dostawy. |
| R13 | Wybór kombinacji z najniższą kwotą do zapłaty uwzględnia rzeczywisty koszt dostawy, także przy promocji darmowej dostawy niezgodnej z innym rabatem. Pricing nie pyta Delivery: Cart i Ordering przekazują do wyceny koszyka koszt metody i to, czy kwalifikuje się do darmowej dostawy; przed wyborem metody najtańsza metoda dostępna dla koszyka, po wyborze koszt wybranej. Remis: kombinacja bez kodu, potem kolejność identyfikatorów. |
| R14 | Zamówienie: pozycja ma sumę rabatów jak dziś; obok kopii kodu zamówienie zapisuje kopię promocji koszykowej (nazwa, rodzaj, wartość, kwota) i promocji darmowej dostawy. Faktury, zwroty, VAT dostawy (P4) i statystyki liczą z kwot pozycji; e-mail i szczegóły zamówienia pokazują rabaty osobno; historyczne zamówienia bez zmian. |
| R9 | Start i koniec promocji kategorii przepisują dokumenty indeksu asynchronicznie, partiami i równolegle istniejącym torem przebudowy (`indexing`), potem `invalidateProducts()`; bez zmiany mappingu v6. Koszyk i zamówienie zawsze z cen źródłowych. |

## Bounded contexty i zależności

| Context | Odpowiada za |
|---|---|
| Pricing | promocje, kombinacje, cena skuteczna, cena Omnibus, wycena koszyka (`QuoteBasket`), blokada ceny w aktywnej promocji |
| Catalog | `GetVariantSummaries`, `GetVariantCategories`, `GetProductCategories`, `GetCategoryNames`, `GetCategoryMembershipHistory`; dziennik przynależności do kategorii; przebudowa cen poddrzewa kategorii |
| Cart | oferta produktów listy z ceną skuteczną i Omnibusem; koszyk z wyceną Pricing (rabat koszykowy, darmowa dostawa, koszt metod dostawy) |
| Ordering | kopiuje wycenę: ceny skuteczne, kopię promocji w pozycji, kopię promocji koszykowej i darmowej dostawy |
| Sklep, panel | wyświetlanie wartości z API; żadnych obliczeń cen ani Omnibusa |

- Pricing nie zależy od Cart, Ordering ani Delivery: koszt metod dostawy i to, czy metoda ma próg darmowej dostawy,
  przekazują Cart i Ordering w żądaniu wyceny (R13). Pricing czyta Catalog przez porty (`CatalogCategories`,
  `VariantSummaries`), Catalog nie zależy od Pricing.
- Uprawnienia: klucz `marketing.promotions.manage` z `PermissionCatalog` w `#[IsGranted]` kontrolerów Pricing (`PermissionVoter`).

## Model domenowy (Pricing)

### Promocja

- `PromotionType`: `catalog` (obniża ceny wariantów) albo `cart` (automatyczny rabat albo darmowa dostawa
  w koszyku). Rodzaj ustawia się przy tworzeniu i nie zmienia.
- `PromotionBenefit {kind, value}`: `percent` (1–90), `amount` (1–1 000 000 gr) albo `free_delivery` (bez wartości,
  tylko promocja koszykowa).
- Zasięg promocji katalogowej: `variantIds` (1–1000, bez powtórzeń) albo `categoryId` (kategoria ze wszystkimi
  podkategoriami); dokładnie jedno z nich. Zasięg kategorii jest dynamiczny: nie jest zapisany jako powiązania
  z wariantami, sprawdza się go przy odczycie ceny (produkt w kategorii lub jej potomku w chwili odczytu).
- Promocja koszykowa ma `minimumOrderGross` (1 gr – 999 999 999,99 zł) i nie ma zasięgu.
- Łączenie (`Combinations`, rodzaje `DiscountType`: `catalog`, `cart`, `code`, `free_delivery`): flagi
  `combinesWithCatalog`, `combinesWithCart`, `combinesWithCode`, `combinesWithFreeDelivery`; flaga własnego rodzaju jest
  zawsze fałszywa (dwie promocje katalogowe, dwa rabaty koszykowe ani dwa kody nigdy się nie sumują). Dwa rabaty
  łączą się tylko wtedy, gdy każdy dopuszcza rodzaj drugiego. Domyślnie (R5): katalogowa+koszykowa tak,
  katalogowa+kod tak, koszykowa+kod nie, darmowa dostawa z każdym rodzajem tak.
- `PromotionPeriod {startsAt, endsAt}`: `startsAt < endsAt`, `endsAt − startsAt ≤ 90 dni`, czasy z dokładnością do
  sekundy (UTC). `isActiveAt(t)` = `startsAt ≤ t < endsAt`.
- `startOfNow` = `now` ucięte do sekundy + 1 s. Historia cen ma `changed_at` z dokładnością do sekundy (ucięte), więc
  cena zapisana przed startem „od teraz” jest zawsze przed `startsAt`.
- Agregat `Promotion` (identyfikator UUID v7): `name` (tekst według reguły tekstu, `App\Shared\Domain\Text`,
  `docs/features/api-input-contract/spec.md`, „Etap 2: reguła tekstu”: bez znaków sterujących i separatorów linii; brzegi
  przycięte z białych znaków Unicode i znaków niewidocznych; 1–100 znaków po przycięciu; nazwa bez znaku widocznego jest
  pusta; znaki formatujące obok znaku widocznego zostają, także znaki tagów flagi na końcu), rodzaj, korzyść, zasięg,
  minimum, flagi łączenia, `period`, `createdBy` i `updatedBy` (aktor z tokena: `sub` i nazwa; seed: `null`),
  `updatedAt`, `version`. Status wyliczany z czasu: `planned` (`now < startsAt`), `active`, `ended` (`now ≥ endsAt`).

| Metoda | Działanie | Błędy |
|---|---|---|
| `plan(id, name, rodzaj, korzyść, zasięg, minimum, flagi, startsAt \| null, endsAt, actor, now)` | nowa promocja; brak `startsAt` albo `startsAt ≤ now` daje `startOfNow` (start „od teraz”) | `endsAt ≤ now`, okres, korzyść, zasięg niezgodny z rodzajem, minimum, nazwa, liczba wariantów: `InvalidPromotion` (`InvalidInput`, 422) |
| `revise(...)` | jedyna metoda zmiany (Q5). `planned`: zmienia wszystko poza rodzajem. `active`: tylko nazwa i koniec; `endsAt ≤ now` jest przesuwane na `startOfNow` (zakończenie od razu, „Zakończ teraz”), okres ≤ 90 dni. Zapisuje aktora i `updatedAt`; zwraca, czy zmienił się okres | `active` ze zmianą innych pól oraz każda zmiana `ended`: `PromotionNotEditable` (409, `…/promotion-not-editable`); `InvalidPromotion` |
| `assertDeletable(now)` | tylko `planned` | `PromotionNotEditable` |

- Nowo dodany wariant promocji wariantów (przy `plan` i `revise`) musi być znany Catalogowi i mieć aktualną cenę
  katalogową; nieznany: 422 z naruszeniem `variantIds`, bez ceny: 422 „Wariant bez ceny nie może być w promocji.”.
  Kategoria musi istnieć w Catalogu. Promocja kategorii nie sprawdza cen wariantów (zasięg dynamiczny).
- Wariant usunięty z Catalog po dodaniu do promocji nie blokuje zmiany nazwy ani końca; `GetPromotion` pokazuje go jako
  usunięty (`productName` i `label` `null`).
- Promocje katalogowe mogą się nakładać (R2); nie ma niezmiennika rozłączności okresów ani błędu nakładania. Zapisy
  promocji (`plan`, `revise`, usunięcie) i zapisy cen wariantów biorą globalną blokadę doradczą (`pg_advisory_xact_lock`
  dla Pricing, DBAL, jawny wyjątek od zapisu przez ORM: tylko blokada, dane idą przez rekordy; zapis ceny w trybie
  współdzielonym), więc zapis ceny i równoległy zapis promocji „od teraz” idą po kolei. Zapisy promocji to rzadkie
  operacje panelu.
- Promocja po rozpoczęciu nie zmienia przeszłości: `revise` nigdy nie ustawia końca przed `now` ani nie zmienia
  korzyści, startu i zasięgu aktywnej, a usunąć można tylko zaplanowaną. Dlatego historia promocji jest wiarygodna
  podstawą Omnibusa. Promocje i ich warianty są przechowywane na zawsze.
- `PromotionalPrice::of(GrossPrice catalog, PromotionBenefit)`: procent `catalog − floor(catalog × p / 100)` (≥ 1 gr);
  kwota `catalog − kwota`, tylko gdy `catalog` jest większa od kwoty, inaczej `null` (wariant pominięty, R2). Netto i VAT
  ceny promocyjnej liczy `PriceBreakdown::fromGross` ze stawką ceny katalogowej (jedyne miejsce obliczeń VAT).

### Blokada ceny (Q13, R3)

- `SetVariantPrice` dla wariantu objętego promocją katalogową aktywną w chwili zapisu (wymieniającą wariant albo
  promocją kategorii, w której jest produkt wariantu, także gdy rabat kwotowy pomija ten wariant) kończy się
  `PriceLockedByPromotion` (`Conflict`, 409, `type` `…/price-locked-by-promotion`, „Cena wariantu w aktywnej promocji
  nie może się zmienić. Zakończ promocję, żeby zmienić cenę.”), przed sprawdzeniem wersji. Nadanie pierwszej ceny
  wariantowi, który jej nie ma, jest dozwolone.
- Handlery zapisu promocji i `SetVariantPrice` pobierają `now` dopiero po uzyskaniu blokady, więc `changed_at` ceny
  < `startsAt` promocji zapisanej po niej.
- Przeliczenie po zmianie klasy (`reprice`, brutto bez zmian) i seed cen (przed seedem promocji) nie są blokowane.

### Cena skuteczna

`EffectivePrice` wariantu w chwili `t`: cena katalogowa aktualna (`isCurrent`), a gdy wariant jest objęty promocjami
katalogowymi aktywnymi w `t`: najniższa z ich cen promocyjnych, bez sumowania (R2). Przy równej cenie wygrywa promocja
łącząca się z większą liczbą rodzajów, potem niższy identyfikator. Wariant bez aktualnej ceny katalogowej nie ma ceny
skutecznej (promocja tego nie zmienia).

### Cena Omnibus (R7)

`LowestPriorPrice::of(now, current, history, promotions, membership, productId, horizon)` (domena, czysta funkcja, dla jednego
wariantu):
- chwila `T0` to początek ostatniego nieprzerwanego odcinka, w którym obowiązuje bieżąca cena skuteczna, bez limitu
  długości: nakładające się promocje mogą trzymać tę samą cenę dłużej niż 90 dni i wtedy to jedna obniżka (przedłużenie
  kampanii), a przerwa, choćby sekundowa, albo zmiana ceny skutecznej zaczyna nowy odcinek; okno to `[T0 − 30 dni, T0)`;
- cena skuteczna w chwili `t` okna = brutto wpisu historii cen obowiązującego w `t` (ostatni wpis z `changed_at ≤ t`),
  obniżone najlepszą z promocji katalogowych, które wtedy obejmowały wariant (`EffectivePrice::best`): wymieniające go
  i promocje kategorii, w której produkt wariantu był wtedy (`CategoryMembership`);
- wynik: minimum ceny skutecznej po wszystkich odcinkach okna wyznaczonych przez wpisy historii, granice promocji
  i zmiany przynależności; odcinki sprzed pierwszej ceny wariantu się nie liczą;
- wariant bez żadnej ceny w oknie: wynik `null` (nie było ceny, od której jest obniżka);
- wpisy historii z nieaktualną stawką też się liczą (to cena, którą sklep pokazywał);
- czasy pochodzą z zatwierdzenia w bazie, więc opóźnienie indeksowania nie zniekształca historii.

**Historia przynależności.** Catalog zapisuje w transakcji zmiany wiersz append-only z wartością sprzed zmiany:
`catalog_product_category_change {product_id, categories_before, changed_at}` (zmiana kategorii produktu, główna
i dodatkowe) i `catalog_category_parent_change {category_id, parent_before, changed_at}` (zmiana rodzica kategorii).
Brak wiersza po chwili `t` oznacza, że przynależność w `t` jest bieżąca: to stan początkowy każdego produktu
i kategorii, bez backfillu. `CategoryMembership` odtwarza kategorie produktu i rodziców w `t` z bieżącego stanu
i wierszy późniejszych niż `t` (pierwsza zmiana po `t` niesie stan sprzed niej).

Ta sama sekunda: chwile historii cen, przynależności i promocji to pełne sekundy (`timestamp(0)`, ORM zapisuje bez
ułamka, więc obcina, nigdy nie zaokrągla w górę). Zmiana ceny bierze zegar po blokadzie współdzielonej, a założenie
promocji po wyłącznej, więc jedno widzi zatwierdzony skutek drugiego. Promocja „od teraz” zaczyna się w następnej pełnej
sekundzie, więc cena zapisana w sekundzie jej założenia jest ceną sprzed startu i trafia do okna; zmiana od startu jest
zablokowana (R3). Podniesienie ceny w ostatniej sekundzie przed promocją nie daje więc fałszywej obniżki: okno zawiera
też niższą cenę wcześniejszą (`ChangePriceEndpointTest`, przypadek tej samej sekundy).

Wejście: wpisy historii od horyzontu (`now − 120 dni`) i ostatni wpis sprzed niego (jedno zapytanie dla wariantów,
`(variant_id, changed_at)` ma indeks), promocje wariantów i kategorii przecinające horyzont oraz historia przynależności
produktów (jedno zapytanie Catalog). Gdy odcinek albo jego okno sięga przed horyzont, a wariant miał wtedy cenę,
`LowestPriorPrice::of` zwraca `false` i `GetCurrentPrices` czyta te warianty jeszcze raz od horyzontu dwa razy
dalszego od teraz (`LowestPriorPrice::earlier`: 240, 480 dni…), aż odcinek i okno zmieszczą się w wejściu; zwykły odczyt
to jedna runda, obniżka trzymana latami kilka, a cała historia nie jest czytana.

### Wycena koszyka (`QuoteBasket`, R4, R5, R10–R13)

`BasketQuote` to jedyna wycena koszyka dla Cart i Ordering (opis rozkładu rabatu i kodu:
`docs/features/discount-codes/spec.md`, „Wycena koszyka i rozkład rabatu”).

- Wartość produktów `S` to suma brutto cen skutecznych × ilość (po promocjach katalogowych); `S` rozstrzyga progi:
  minimum promocji koszykowej, minimum kodu i próg darmowej dostawy metody.
- Kandydaci: aktywne promocje koszykowe (rabat i darmowa dostawa), których minimum `S` osiąga, i ważny kod. Rozważana
  jest każda kombinacja najwyżej jednego rabatu koszykowego, jednej darmowej dostawy i kodu, której członkowie łączą się
  wzajemnie (`Combinations::combinesWith`); wygrywa kombinacja z najniższą kwotą do zapłaty (towary plus dostawa).
  Remis: kombinacja bez kodu, potem kolejność identyfikatorów.
- Rabat koszykowy liczony jest pierwszy, kod potem od pozostałej wartości. Linie wycenione promocją katalogową
  niełączącą się z rabatem koszykowym (albo z kodem) wypadają z jego podstawy; procent liczony od pozostałych linii,
  kwota = min(kwota rabatu, podstawa), rozkład na linie podstawy metodą największych reszt (R10). Podstawa 0: rabat nie
  działa, a kod nie zużywa limitu i kasa podaje powód.
- Darmowa dostawa obejmuje metody z progiem darmowej dostawy (R11); niełącząca się z promocją katalogową nie
  przysługuje, gdy choć jedna linia jest wyceniona tą promocją.
- Koszt dostawy: Cart i Ordering przekazują `QuoteDeliveryOption {methodId, priceGross, freeFromGross}` dla metod
  dostępnych koszykowi. Wycena zwraca dla każdej metody koszt (0 od progu liczonego od `S` albo z darmową dostawą
  promocji) i brakującą kwotę do progu. Przed wyborem metody wybór kombinacji używa najtańszej metody, po wyborze jej
  kosztu (R13): wycena koszyka (sumy, linie, rabaty) to kombinacja z najtańszą metodą, a każda metoda dostaje kwotę do
  zapłaty, rabat koszykowy, kwotę kodu i darmową dostawę kombinacji wygrywającej z samą tą metodą. Złożenie zamówienia
  wycenia tylko wybraną metodę, więc liczy to samo co jej opcja w kasie.
- Wynik: linie, rabat koszykowy (`QuotedCartPromotion {name, kind, value, amountGross}`), rabat kodu, darmowa dostawa
  (nazwa promocji), powód odrzucenia kodu, sumy i koszty metod.

## Warstwa aplikacji (Pricing)

### Odczyty

- `GetCurrentPrices(variantIds)` (bez zmiany limitów i kolejności): `PriceSnapshot` niesie cenę skuteczną (`net`,
  `vat`, `gross`, więc koszyk i zamówienie płacą cenę promocyjną) oraz `regularGross` (cena katalogowa brutto)
  i `promotion: {promotionId, name, benefitKind, benefitValue, endsAt, lowestPriorGross | null, discountShown} | null`
  (promocja, która wyznaczyła cenę; `discountShown` jest prawdą tylko po odczycie Omnibusa, gdy ten istnieje i cena
  skuteczna jest niższa; Cart przekazuje dalej `promotion` tylko wtedy, inaczej cena jest prezentowana jak katalogowa, R8). Ceny, promocje wariantów i promocje kategorii produktów wariantów (przez
  `GetVariantCategories`, a przez `GetProductCategories`, gdy wołający poda produkt każdego wariantu w `productIds`, jak
  oferta listy) to osobne zapytania. `lowestPriorGross` jest liczone tylko z flagą `withLowestPriorPrice`
  (endpoint ofert listy) dla wariantów w promocji i nigdy gdy cena skuteczna nie jest niższa od Omnibusa (R8). Koszyk,
  zamówienie i indeks go nie potrzebują. `version` to wersja ceny katalogowej.
- Panel: `ListPromotions(status?, after, perPage)` (keyset po `(starts_at DESC, id)`; `perPage` 1–100, domyślnie 25;
  nieprzezroczysty kursor `after`; zły parametr albo kursor: 400) i `GetPromotion(id)` (rodzaj, korzyść, zasięg z nazwą
  kategorii z Catalog, minimum, flagi łączenia, warianty z etykietami i nazwami produktów, ceny katalogowe i promocyjne;
  zakończona promocja ma `promotionalGross = null`, bo cena katalogowa mogła się zmienić, a cena płacona jest
  w zamówieniach).

### Komendy

- `PlanPromotion`, `RevisePromotion(id, expectedVersion, …)` (jedna komenda dla `PUT`; co wolno zmienić, rozstrzyga
  `Promotion::revise`) i `DeletePromotion(id, expectedVersion)`: wersja z widoku (409 `PromotionModifiedConcurrently`);
  nowo dodane warianty sprawdzane w Catalog (`GetVariantSummaries`; adapter Pricing dzieli id na paczki po
  `GetVariantSummaries::MAX_VARIANTS` = 100) i w cenach Pricing; po zapisie planowanie granic przez port
  `PromotionBoundaries` (niżej).
- Seed zapisuje promocje tą samą komendą `PlanPromotion` z aktorem `null` i źródłem `seed`, więc komenda jest jedyną
  ścieżką zapisu.

### Granice promocji i unieważnianie (A2, R9)

- Transport Messengera `promotions` (Doctrine, `queue_name=promotions`, te same opcje co `scheduled`; w `test`
  w pamięci, w `test_messaging` prawdziwy), konsumuje go worker `worker-scheduled` (`scheduled promotions`).
- Zapis promocji katalogowej wysyła w swojej transakcji (port `PromotionBoundaries`, adapter z `DelayStamp`)
  `PromotionBoundaryReached(promotionId, at)` na każdą granicę `≥ now` (start „od teraz” i „Zakończ teraz” to
  `startOfNow`, więc też wiadomość), a `revise` aktywnej promocji, który przesuwa `endsAt` na inną przyszłą chwilę,
  wysyła dodatkowo `RefreshPromotionProducts(promotionId)` bez opóźnienia (zmienia się `endsAt` w ofercie
  i `priceValidUntil`). Promocje koszykowe nie mają granic: nie zmieniają cen w indeksie ani w cache. Handler komendy nie
  czyta Catalog ani nie publikuje zdarzeń; robi to handler wiadomości, poza transakcją panelu.
- Handler `PromotionBoundaryReached`: promocja nieznana albo jej bieżące `startsAt`/`endsAt` różne od `at`: wiadomość
  obsłużona bez skutku. Wiadomość za wczesna wraca na `at` + 1 s. Inaczej:
  - promocja wariantów: wyznacza produkty wariantów (port `VariantSummaries`, paczkami po 100) i publikuje jedno
    `PromotionPricesChanged {productId, source: promotion, occurredAt}` na produkt (outbox, jedna transakcja);
  - promocja kategorii: publikuje jedno `CategoryPromotionPricesChanged {categoryId, occurredAt}`, bez wyliczania
    produktów (poddrzewo może mieć miliony produktów).
- `RefreshPromotionProducts`: promocja nieznana albo `ended`: bez skutku; inaczej jak granica. Usunięcie zaplanowanej
  promocji nic nie publikuje.
- Konsumenci (transport `events`): `ReindexProductOnPromotionChange` dla `PromotionPricesChanged` (wsadowo: reindeks
  i unieważnienie cache sklepu produktów wsadu; źródło `seed`: potwierdzenie bez skutku) oraz `RefreshCategoryOnPromotionChange` dla
  `CategoryPromotionPricesChanged`: wysyła komendę `RefreshCategoryPrices(categoryId)`.
- **Przebudowa cen poddrzewa kategorii (R9).** `RefreshCategoryPrices` (Catalog) w jednej transakcji zakłada przebieg
  `catalog_category_reindex` z `price_refresh = true` i wysyła jego pierwszy krok na transport `jobs`. Krok czyta z indeksu
  kolejne 5000 id produktów poddrzewa (`category_ancestor_ids`, `search_after`) i wysyła je jako wiadomości
  `IndexDocuments` typu `product-refresh` po 500 id na transport `indexing` (zapisują je równolegle repliki
  `worker-indexing`), a następny krok przebiegu (kursor i numer) w tej samej transakcji; krok z mniej niż 5000
  produktami jest ostatni i ustawia liczbę paczek. Przebieg kończy się, gdy wszystkie paczki są rozliczone
  (`docs/features/async-indexing/spec.md`, „Reindeks kategorii”). Konsument `ProductRefreshIndexer` wywołuje
  `ProductIndexing::reindexMany(ids)` (dokumenty z cenami źródłowymi, wersja zewnętrzna `external_gte`) i
  `invalidateProducts(ids)`, więc strony odświeżają się dopiero, gdy indeks ma nowe ceny. Nie zmienia mappingu; nie
  unieważnia całego katalogu. Błąd przejściowy jest ponawiany, trwały błąd indeksu kończy się w `failed`;
  `catalog:reindex` naprawia indeks. Każde zdarzenie zaczyna własny przebieg, więc ponowna dostawa jest nieszkodliwa.
- Przestój workera opóźnia tylko zmianę ceny w indeksie i cache sklepu. Koszyk i zamówienie zawsze liczą cenę
  w chwili odczytu; różnica z widokiem klienta kończy się 409 `OrderTotalChanged` (decyzja P2 CHECKOUT).

## Cart

- `CartPrices` niesie `regularGross` i `promotion` z `PriceSnapshot`. `ProductOffer` i `VariantOffer` mają cenę
  skuteczną.
- Oferta produktów listy (`GetProductOffers`, z flagą `withLowestPriorPrice`: `true` dla endpointu ofert, `false`
  w `QueryBusProductOfferFacts` dla indeksu): wariant ma też `regularGross` i `promotion: {endsAt, lowestPriorGross:
  int} | null`; `ProductOfferSummary` dostaje `fromPromotion: {lowestPriorGross: int} | null` = promocja wariantu, który
  daje `fromGross` (remis cen: pierwszy w kolejności pozycji). Gdy cena skuteczna nie jest niższa od Omnibusa albo
  Omnibusa nie ma, `promotion` i `fromPromotion` są `null` (R8). Indeks wyszukiwania dostaje cenę skuteczną
  automatycznie (`ProductOfferFacts`), bez zmiany mapowania.
- Widok koszyka: `unitPrice` to cena skuteczna, bez oznaczenia promocji (R8); `cartPromotion {name, kind, value,
  amountGross} | null` (rabat koszykowy), `freeDelivery` (to samo kształtem, `kind` `free_delivery`) i opcje dostawy z kosztem i brakującą kwotą
  z wyceny Pricing (`docs/features/cart/spec.md`).

## Persystencja

- `pricing_promotion`: `id uuid` (PK), `name`, `type` (`catalog`|`cart`), `benefit_kind`, `benefit_value int` (null dla
  darmowej dostawy), `category_id uuid` (bez FK do Catalog), `minimum_order_gross bigint`, `combines_with_catalog`,
  `combines_with_cart`, `combines_with_code`, `combines_with_free_delivery`, `starts_at`, `ends_at` (`timestamptz`),
  `created_at`, `created_by_id`, `created_by_name`, `updated_at`, `updated_by_id`, `updated_by_name` (aktor `null`
  dla seeda), `version`; CHECK `starts_at < ends_at`, korzyść (`percent` 1–90, `amount` 1–1 000 000, `free_delivery`
  bez wartości i tylko dla `cart`), zasięg (`cart`: minimum 1–99 999 999 999 i bez kategorii; `catalog`: bez minimum);
  indeksy `(starts_at DESC, id)` oraz częściowe `(ends_at)` dla promocji kategorii i dla koszykowych.
- `pricing_promotion_variant`: `promotion_id` (FK, `ON DELETE CASCADE`), `variant_id`; PK `(promotion_id, variant_id)`,
  indeks `(variant_id)`. Bez FK do Catalog.
- `pricing_discount_code`: `combines_with_catalog`, `combines_with_cart`, `combines_with_free_delivery`.
- `catalog_product_category_change`, `catalog_category_parent_change`: dziennik przynależności (R7); indeksy
  `(product_id, changed_at)` i `(changed_at)`.
- `catalog_category_reindex.price_refresh boolean` (przebieg przebudowy cen poddrzewa; wymaga `category_id`).
- `ordering_order`: kopia promocji koszykowej (`cart_promotion_id`, `_name`, `_kind`, `_value`, `_gross`) i darmowej
  dostawy (`free_delivery_promotion_id`, `_name`); `ordering_order_line.promotion_amount_off` obok
  `promotion_percent_off` (dokładnie jedno z dwóch przy kopii promocji pozycji).
- Tabele promocji czyści `pricing:seed-demo` (`DbalPricingReset` rozszerzony o promocje i kolejkę `promotions`).

## API

Błędy w RFC 9457. Schemat `PricingConflictProblem` w panelu (`price-locked-by-promotion`, `promotion-not-editable`),
który okna ceny (karta „Ceny i stany” formularza produktu) i widok promocji rozróżniają po `type` (`apps/api/CLAUDE.md`, „API”).

Sklep (`apps/api/openapi.json`):
- `GET /api/v1/product-offers`: wariant `regularGross`, `promotion {endsAt, lowestPriorGross: int} | null`; oferta
  `fromPromotion {lowestPriorGross: int} | null`. Nagłówki cache bez zmian.

Panel (`apps/api/openapi-admin.json`, firewall `backoffice`, `private, no-store`; odczyt i zmiany: `marketing.promotions.manage`,
bez niego 403). Ciało `POST`/`PUT` ma wszystkie klucze: `name`, `type`, `benefitKind`, `benefitValue`
(`null` dla darmowej dostawy), `startsAt | null`, `endsAt`, `variantIds` (pusta dla kategorii i koszykowej),
`categoryId | null`, `minimumOrderGross | null`, `combinesWithCatalog`, `combinesWithCart`, `combinesWithCode`,
`combinesWithFreeDelivery`.

| Endpoint | Odpowiedzi |
|---|---|
| `GET /api/v1/admin/promotions?status&after&perPage` | 200 `{items: [{id, name, type, benefitKind, benefitValue, categoryId, categoryName, minimumOrderGross, combinesWith…, startsAt, endsAt, status, variantCount, version}], next}`; 400 |
| `POST /api/v1/admin/promotions` | 201 promocja; 400 (treść nie jest JSON-em); 403; 422 |
| `GET /api/v1/admin/promotions/{id}` | 200 `{…, updatedAt, updatedByName, variants: [{variantId, productId, productName, label, regularGross \| null, promotionalGross \| null}]}`; 404 |
| `PUT /api/v1/admin/promotions/{id}` (z `version`) | 200; 400; 403; 404; 409 (wersja, `promotion-not-editable`); 422. Dla `active` dozwolona zmiana wyłącznie `name` i `endsAt` (inne pola różne od zapisanych: 409 `promotion-not-editable`); `endsAt ≤` czas serwera kończy promocję od razu („Zakończ teraz” wysyła czas przeglądarki) |
| `DELETE /api/v1/admin/promotions/{id}?version=` | 204; 400 (brak albo zła `version`); 403; 404; 409 (wersja, `promotion-not-editable`) |
| `PUT /api/v1/admin/variants/{variantId}/price` (istniejący) | 409 `price-locked-by-promotion` |
| kody rabatowe (istniejące) | `combinesWithCatalog`, `combinesWithCart`, `combinesWithFreeDelivery` w ciele i odpowiedzi |

- Czasy w RFC 3339 ze strefą (zapis w UTC, odpowiedź w UTC). Kwoty w groszach, procenty jako liczby całkowite.
- Aktor z tokena. Typy ścisłe jak `PUT` ceny (`docs/features/pricing/spec.md`).

## Zamówienie (R14)

- Pozycja zamówienia ma sumę rabatów (`discountGross`) i kopię promocji katalogowej `promotion {promotionId, name,
  percentOff | amountOff, regularUnitGross}`.
- Zamówienie zapisuje obok kopii kodu kopię promocji koszykowej `cartPromotion {name, kind: percent|amount, value,
  amountGross}` i kopię promocji darmowej dostawy (`freeDelivery`, nazwa); koszt dostawy zapisany jak dotąd (0 przy darmowej).
- Faktury, zwroty, VAT dostawy (P4) i statystyki liczą z kwot pozycji; e-mail i szczegóły zamówienia (konto klienta
  i panel) pokazują rabat koszykowy, rabat kodu i darmową dostawę osobno; zamówienia sprzed zmiany nie mają kopii.

## Sklep (`apps/store`)

- Oznaczenie „Promocja” pojawia się zawsze razem z linią „Najniższa cena z 30 dni przed obniżką: X zł” i tylko gdy
  cena skuteczna jest niższa od ceny Omnibus (R8); `lowestPriorGross = null` w odpowiedzi znaczy brak oznaczenia
  i linii. Sklep nigdzie nie pokazuje przekreślonej ceny katalogowej, procentu ani kwoty obniżki.
- Kafelek (`ProductTile`/`TileOffer`): cena „od” skuteczna; przy `fromPromotion` oznaczenie i linia Omnibus; po
  wyborze wariantu w kafelku jego cena, a przy `promotion` oznaczenie i jego linia Omnibus.
- Strona produktu: przed wyborem jak kafelek; po wyborze wariantu jego cena, a przy `promotion` oznaczenie i linia
  Omnibus z jego `lowestPriorGross`. JSON-LD `Offer`: `price` skuteczna, przy promocji `priceValidUntil` = data chwili
  `endsAt − 1 s` w `Europe/Warsaw` (`YYYY-MM-DD`; okres jest prawostronnie otwarty, więc promocja do 00:00 obowiązuje
  do poprzedniego dnia). Strona jest odświeżana przez istniejącą rewalidację po zdarzeniu.
- Koszyk i kasa: cena skuteczna bez oznaczenia promocji; rabat koszykowy, kod i darmowa dostawa jako osobne wiersze
  podsumowania (`docs/features/cart/spec.md`, `docs/features/checkout/spec.md`).

## Panel (`apps/admin`)

- Menu „Promocje” (`/promotions`). Menu i przyciski zmian widzą tylko pracownicy z `marketing.promotions.manage` (uprawnienia z `/me`; API sprawdza
  niezależnie).
- Lista w standardzie listy (okruszki „Pulpit › Marketing › Promocje”): filtr statusu jako `Select` „Status”, filtr rodzaju „Rodzaj” (katalogowe, koszykowe; `type`), wyszukiwanie po fragmencie
  nazwy (`q`, `ILIKE` bez nowego indeksu, 1–100 znaków, reguła tekstu), rozmiar strony 10/25/50 (domyślnie 25)
  i stronicowanie kursorami; stan (`status`, `type`, `q`, `perPage`) jest w adresie, a filtry trafiają też do eksportu CSV.
  Kolumny: nazwa, rodzaj (Katalogowa, Koszykowa), obniżka (`format.ts`:
  procent, kwota albo „Darmowa dostawa”), zasięg (warianty: liczba; kategoria: jej nazwa albo „Kategoria (usunięta)”;
  koszykowa: „od <minimum>”), początek i koniec (data i godzina w dwóch wierszach), status jako `Badge`; rodzaj i zasięg znikają poniżej `lg`. Akcja
  wiersza „Edytuj: <nazwa>” i „Dodaj promocję” tylko z `marketing.promotions.manage`.
- Formularz w standardzie formularza: karta „Dane promocji” (nazwa, rodzaj: katalogowa albo koszykowa, rodzaj obniżki:
  procent, kwota, a dla koszykowej też darmowa dostawa, wartość obniżki, minimalna wartość produktów w zł tylko dla
  koszykowej, początek z opcją „od teraz”, koniec; czasy w `Europe/Warsaw`), karta „Zasięg” tylko dla katalogowej
  (wybór: warianty albo kategoria; kategoria przez `PromotionCategoryPicker` na drzewie kategorii panelu, obejmuje
  podkategorie i produkty dodane później), karta „Łączenie z innymi promocjami”, karta „Warianty” (dla zasięgu
  wariantów) i boczna „Status”. Łączenie to przełączniki `CombinationSwitches` (grupa z nazwą, każdy z etykietą):
  katalogowa, koszykowa, kod i darmowa dostawa; pomijany jest przełącznik własnego rodzaju promocji (API go ignoruje),
  a po starcie promocji przełączniki są zablokowane. Przy rabacie kwotowym panel wyjaśnia, że warianty z ceną równą albo niższą od
  kwoty są pominięte (R2). Wybór wariantów: wyszukiwanie produktów (`GET /api/v1/admin/prices`, `fetchPricePage`)
  i zaznaczanie wariantów albo całego produktu (przyciski mają nazwy z nazwą wariantu: „Dodaj: <produkt> <wariant>”), lista wybranych z możliwością usunięcia, widok z cenami katalogowymi
  i promocyjnymi z API (wariant usunięty z katalogu oznaczony „Wariant usunięty”). Zmiana pól pokazuje pasek zapisu,
  a opuszczenie formularza z niezapisanymi zmianami pyta w oknie; po zapisie toast „Promocja zapisana.” i fokus na
  nagłówku. „Zakończ teraz” (aktywna: `PUT` z `endsAt` = teraz) i „Usuń” (zaplanowana) są w karcie „Status” i pytają
  w oknie potwierdzenia. API ustawia koniec chwilę w przyszłości, więc po „Zakończ teraz” panel czeka do końca
  i jedną sekundę dłużej, czyta promocję ponownie (najwyżej 5 ponowień co sekundę); toast „Promocja zakończona.” i widok
  tylko do odczytu daje odczyt ze statusem `ended` albo odpowiedź `PUT` z `ended`. Po wyczerpaniu ponowień promocja
  zostaje aktywna z komunikatem „Koniec promocji ustawiony na <czas>.”; do tego czasu „Zapisz” i „Zakończ teraz” są
  wyłączone z opisem „Promocja kończy się.”. Pola niedostępne dla aktywnej promocji są zablokowane. 409: komunikat
  z `detail` (wersji: „Promocja została w międzyczasie zmieniona. Twoje zmiany zostają w formularzu.”), szkic, stan
  bazowy i wersja zostają, bez automatycznego odczytu, z przyciskiem „Odrzuć moje zmiany i pokaż stan z serwera”
  (stan z serwera zastępuje szkic dopiero po odpowiedzi 200); od wysłania „Zakończ teraz” albo „Usuń” do odpowiedzi
  (po 409 do końca odczytu) pola są zablokowane; po 409 „Zakończ teraz” i „Usuń” panel pokazuje promocję z API. Zapis
  bez odpowiedzi w 10 s, błąd sieci i odpowiedź 5xx to nieznany wynik: „Nie wiemy, czy zapis się powiódł. Twoje zmiany
  zostają w formularzu.” z przyciskiem „Sprawdź stan” (dla nowej promocji „Odblokuj formularz” i link do listy);
  szczegóły i reguły: `docs/features/admin-design/spec.md`, „Bezpieczeństwo formularza”. Promocja, która nie istnieje:
  komunikat „Ta promocja nie istnieje.” z linkiem do listy.
- Kod rabatowy (`DiscountCodeFormView`): karta „Łączenie z promocjami” (przełączniki „Z promocją katalogową”,
  „Z automatycznym rabatem koszykowym”, „Z darmową dostawą”) z wyjaśnieniem, że linie w promocji katalogowej, z którą
  kod się nie łączy, wypadają z podstawy rabatu; po starcie kodu przełączniki są zablokowane.
- Zamówienie (`OrderDetailView`): rabat linii z promocji katalogowej jako procent albo kwota od ceny katalogowej;
  wiersze „Promocja koszykowa „<nazwa>” (<obniżka>): −<kwota>” i „Darmowa dostawa: promocja „<nazwa>”” z kopii na
  zamówieniu; kolumny rabatu pokazuje też sam rabat koszykowy bez kodu.
- Okno „Zmień cenę” (`PriceDialogs.vue`, karta „Ceny i stany” formularza produktu): 409 `price-locked-by-promotion` pokazuje `detail` przy polu ceny bez komunikatu o zmianie
  w międzyczasie i bez odświeżania wiersza (pozostałe 409 jak dziś); rozróżnienie po `type`.

## Dane demo (`make seed` i generator)

- `fixtures/promotions.yaml`: kilka promocji demo różnych rodzajów (katalogowe procentowe i kwotowe na wzorcach
  kluczy wariantów albo na kategorii, koszykowe z minimum, darmowa dostawa), start w chwili seeda (opcjonalnie `startsInDays`: promocja zaplanowana), koniec za 90 dni; promocja kategorii
  ma `category` (ścieżka slugów) zamiast `variants`; progi koszykowe są osiągalne (5% od 1 500 zł, darmowa dostawa od 250 zł,
  poniżej progów darmowej dostawy metod dostawy). Promocji zakończonej seed nie tworzy (komenda planowania nie przyjmuje
  początku z przeszłości); zakończone daje generator.
  Ładuje `pricing:seed-demo` po cenach (źródło `seed`, więc zdarzenia nie unieważniają cache; robi to końcowe
  `storefront:cache:purge-all`), z wiadomościami końca promocji na kolejce `promotions`. Generator
  (`docs/features/demo-data/spec.md`) tworzy zakończone promocje w historii.
- Wzorzec bez wariantu kończy seed błędem bez zmian w danych: `promotions.yaml` jest sprawdzany przed resetem i seedem
  cen. Nazwę sprawdza ta sama reguła co zapis promocji (`Promotion::validName`, reguła tekstu): nazwa, którą domena
  odrzuca, kończy seed przed resetem, a nazwa z białymi znakami albo znakami niewidocznymi na brzegach trafia do planu
  przycięta.
- Promocje demo omijają produkty i kategorie używane przez E2E: produkty „Hantle regulowane Lumora Para 10”, „Buty
  szosowe Tarvik Asfalt 200”, produkt testu `promotions.spec.ts` i całą kategorię Bieganie > Buty biegowe
  (`listing-filters.spec.ts` filtruje ją po kolorze i rozmiarze); test kontraktu fixtures sprawdza tę listę.
- Omnibus po seedzie: historia ma tylko wpis seeda, więc cena Omnibus = cena katalogowa, a wariant nie jest
  prezentowany jako przeceniony (R8), dopóki cena skuteczna nie jest niższa od Omnibusa.

## Scenariusze błędów

| Sytuacja | Wynik |
|---|---|
| Dwie promocje katalogowe na wariancie | dozwolone; obowiązuje najniższa cena, bez sumowania (R2) |
| Rabat kwotowy ≥ cena katalogowa wariantu | wariant pominięty, cena katalogowa |
| Zmiana korzyści, startu albo zasięgu aktywnej promocji | 409 `promotion-not-editable` |
| Przesunięcie końca aktywnej promocji | natychmiastowe odświeżenie ofert i stron produktów promocji (`endsAt`, `priceValidUntil`) |
| Dodanie do promocji wariantu bez ceny albo nieznanego, nieznana kategoria | 422 |
| Promocja z końcem w przeszłości, korzyść spoza zakresu, okres > 90 dni, 0 albo > 1000 wariantów, zasięg niezgodny z rodzajem, koszykowa bez minimum | 422 |
| Pracownik bez `marketing.promotions.manage` zmienia promocję | 403 |
| Zmiana ceny wariantu w aktywnej promocji (wariantów albo kategorii) | 409 `price-locked-by-promotion`; panel: komunikat z `detail` bez odświeżania wiersza |
| Worker stoi w chwili startu promocji | sklep i indeks pokazują starą cenę do obsłużenia wiadomości; koszyk i zamówienie liczą cenę promocyjną; kasa z nieaktualną sumą: 409 `OrderTotalChanged` |
| Wariant w promocji bez aktualnej ceny katalogowej (nieaktualna stawka VAT) | brak ceny („Cena niedostępna”), jak dziś |
| Cena skuteczna nie niższa od Omnibusa albo brak Omnibusa | bez oznaczenia „Promocja” i bez linii Omnibus (R8) |
| Rabat koszykowy albo kod z podstawą 0 po wyłączeniu linii niełączących się | rabat nie działa, kasa podaje powód, kod nie zużywa limitu (R10) |

## Kryteria akceptacji

1. Wariant objęty aktywną promocją katalogową (wariantów albo kategorii, procentową albo kwotową) ma cenę promocyjną
   w ofercie, na kafelku, stronie produktu (z JSON-LD), w indeksie (filtr i sortowanie po cenie), w koszyku i w
   zamówieniu; po końcu promocji wraca cena katalogowa. Przy nakładaniu obowiązuje najniższa cena.
2. Sklep oznacza produkt jako przeceniony tylko gdy cena skuteczna jest niższa od ceny Omnibus równej najniższej
   cenie skutecznej z 30 dni przed chwilą początku bieżącej obniżki, także gdy w oknie była inna promocja, zmiana ceny
   katalogowej albo zmiana kategorii produktu.
3. Start i koniec promocji wariantów są widoczne w sklepie bez ręcznego unieważniania (purge i rewalidacja po
   zdarzeniu); dla promocji na jeden produkt w ciągu 70 s od granicy przy działającym workerze. Start i koniec promocji
   kategorii przepisują dokumenty poddrzewa partiami po 500 na torze `indexing`.
4. Aktywnej promocji nie da się zmienić poza nazwą i końcem w przyszłości.
5. Cena katalogowa wariantu objętego aktywną promocją katalogową się nie zmienia (409); reconcile podatkowy działa.
6. Promocje widzą i zmieniają tylko pracownicy z `marketing.promotions.manage`; Deptrac odrzuca próby obejścia.
7. Koszyk i zamówienie stosują rabat koszykowy, kod i darmową dostawę według kombinacji z najniższą kwotą do zapłaty
   razem z dostawą; zamówienie ma kopie promocji koszykowej i darmowej dostawy.
8. Po `make seed` sklep ma aktywne promocje różnych rodzajów.
9. Przechodzą `make -C apps/api check`, `make -C apps/api test`, `check` i `test` sklepu i panelu oraz `make e2e`.

## Testy

- Jednostkowe (`apps/api/tests/Unit/Pricing`, `Unit/Cart`, `Unit/Ordering`): `PromotionalPrice` (procent, kwota
  równa i niższa od ceny, 1 grosz), `Promotion` (statusy, rodzaje i zasięg, `plan` od teraz, `revise` i usunięcie w każdym
  statusie, zakończenie z `endsAt ≤ now`, limit 90 dni), `Combinations`, `EffectivePrice` (najniższa z nakładających się,
  remis), `LowestPriorPrice` i `CategoryMembership` (brak zmian, podwyżka przed promocją, wcześniejsza promocja w oknie,
  promocja kategorii, produkt przeniesiony do kategorii i z niej, zmiana rodzica kategorii, brak wiersza dziennika,
  brak ceny (`null`), wpis na granicy okna), `BasketQuote` (progi, kombinacje i remisy, linie wyłączone z podstawy,
  podstawa 0, darmowa dostawa i koszt metod), `SetVariantPrice` w aktywnej, zaplanowanej i zakończonej promocji
  (także kategorii), `GetCurrentPrices`, oferta z `fromPromotion`, handler granicy, `RefreshPromotionProducts`,
  `RefreshCategoryPrices` i krok przebiegu `price_refresh`, `ProductRefreshIndexer`, kopie promocji w zamówieniu.
- Integracyjne (PostgreSQL): repozytorium promocji (zasięg kategorii), zapytania Omnibusa i dziennika przynależności,
  zapis dziennika w transakcji zmiany kategorii, opóźniona wiadomość na transporcie `promotions` (`test_messaging`),
  reset demo, seed z wzorcem bez wariantu.
- Współbieżność (5 rund): zmiana ceny i równoległe utworzenie promocji „od teraz” na ten wariant: cena zmieniona przed
  startem (`changed_at < startsAt`) albo 409, nigdy zmiana w aktywnej promocji.
- Funkcjonalne API: każdy endpoint promocji (200/201/204, 400, 401 bez tokena i z tokenem `shop`, 403 bez uprawnienia,
  404, 409, 422), oferta z promocją, `PUT` ceny wariantu w aktywnej promocji (409), kasa z rabatem
  koszykowym i darmową dostawą.
- Architektura: Deptrac; próby obejścia (pliki tymczasowe muszą dać błąd): `Pricing_* → Cart_*`,
  `Pricing_* → Ordering_*`, `Cart_Domain → Pricing_*`.
- Vitest: sklep – kafelek i strona produktu z promocją i bez, `lowestPriorGross = null`, wybór wariantu w promocji
  w kafelku, JSON-LD z `priceValidUntil`; panel – lista, formularz (rodzaje, blokada pól aktywnej promocji, czasy
  w `Europe/Warsaw`, „Zakończ teraz” z ponownym odczytem), wybór wariantów, widoczność przycisków według ról, 409
  (także `price-locked-by-promotion` w oknie „Zmień cenę”).
- E2E (Playwright): `promotions.spec.ts` na własnym produkcie demo, spoza innych testów i spoza promocji demo; da się
  go powtarzać na tym samym stosie: na początku kończy aktywną promocję tego produktu z poprzedniego uruchomienia
  (helper w `e2e/support` przez API panelu), a w `finally` kończy swoją. `marketing` tworzy w panelu promocję „od
  teraz” na ten produkt; strona produktu i lista pokazują cenę promocyjną i cenę Omnibus równą `lowestPriorGross` z `GET
  /api/v1/product-offers`, do 70 s.

## Ryzyka i ograniczenia

- Promocja wariantów na 1000 wariantów publikuje na każdej granicy zdarzenie na każdy produkt (do 1000). Promocja
  kategorii publikuje jedno zdarzenie, a przepisanie dokumentów poddrzewa trwa proporcjonalnie do liczby produktów
  (partie po 500 na torze `indexing`); w trakcie listing może być czasowo niespójny (`docs/features/es-index/spec.md`, D1).
- `GetCurrentPrices` robi dodatkowe zapytania o promocje wariantów i kategorii przy każdym odczycie, a z flagą Omnibusa
  dla wariantów w promocji także o historię; oferty są w Varnishu (`s-maxage` 1 h), koszyk i kasa nie liczą Omnibusa.
- Blokada doradcza szereguje wszystkie zapisy promocji i (współdzielona) zapisy cen z panelu; zapisy promocji są rzadkie.
  Wydajność odczytu Omnibusa i zasięgu kategorii nie jest potwierdzona testami obciążeniowymi (R7).
