# REVIEWS: opinie i oceny produktów z moderacją

Epik #1358. Zakres: `apps/api` (nowy moduł `Review`, Catalog: indeks), `apps/admin` (ekran „Opinie”), `apps/store`
(zakładka opinii na karcie produktu, gwiazdki na kafelku), generator danych demo. Decyzje właściciela z 2026-12-11.

## Cel

Kupujący oceniają produkty, a ocena pomaga w wyborze na listingu i karcie produktu. Opinię wystawia tylko
zweryfikowany nabywca, a przed publikacją zatwierdza ją pracownik.

## Poza zakresem

Zdjęcia w opiniach, odpowiedzi sklepu, głosy „pomocna”, sortowanie i filtrowanie po ocenie, tytuł opinii, opinie
w koncie klienta, usunięcie opinii przez klienta, edycja treści przez moderatora.

## Decyzje właściciela (2026-12-11)

| # | Decyzja |
|---|---|
| D1 | Nowy moduł `Review` (`apps/api/src/Review`), z Ordering i Catalog rozmawia przez porty. Opinia to agregat w tabeli `review_product_review`, jedna na parę (produkt, klient). |
| D2 | Ocena 1–5 i opcjonalny tekst do 2000 znaków (`App\Shared\Domain\Text`, wieloliniowy). Podpis autora to imię i inicjał nazwiska z tokena klienta, zapisany przy wystawieniu i edycji. |
| D3 | Opinię wystawia zalogowany klient, który ma zamówienie z dostarczonym produktem (dowolny wariant), czyli z `delivered_at`. Zwrot produktu nie odbiera prawa do opinii. |
| D4 | Klient edytuje swoją opinię; każda edycja wraca do moderacji (`pending`), a opublikowana opinia znika ze strony i agregatu do ponownej akceptacji. Klient widzi status swojej opinii. |
| D5 | Moderacja przed publikacją: pracownik z `catalog.reviews.moderate` akceptuje i odrzuca (bez powodu) bezpośrednio na liście w panelu, bez ekranu szczegółów. Moderator nie zmienia treści ani oceny. |
| D6 | Agregat ocen produktu w tabeli `review_product_rating`: liczba ocen każdej wartości 1–5, zmieniany w transakcji publikacji i zdjęcia opinii. Liczbę i średnią (jedno miejsce po przecinku) liczy API. |
| D7 | Średnia i liczba ocen trafiają do dokumentu produktu w Elasticsearchu (kafelek listingu bez dodatkowych żądań); zmiana agregatu reindeksuje produkt i unieważnia jego strony istniejącą ścieżką. |
| D8 | Limit zapisów opinii: 10 na godzinę na klienta, istniejący mechanizm limitów. |
| D9 | Każda opublikowana opinia ma oznaczenie „Potwierdzony zakup”. |
| D10 | Generator danych demo: opinie dla 20% unikalnych par klient–produkt z dostarczonych zamówień (liczba opinii produktu rośnie z jego popularnością), 60% z komentarzem; oceny 5★ 55%, 4★ 25%, 3★ 10%, 2★ 6%, 1★ 4%; statusy 95% `approved`, 4% `pending`, 1% `rejected`; polskie komentarze zgodne z oceną; agregaty tylko z opublikowanych opinii; bez backfillu. |
| D11 | Wygląd: sklep według Framo Megastore 1 (zakładka „Opinie” karty produktu, gwiazdki z liczbą przy tytule i na kafelku), panel według Paces Minimal, na istniejących komponentach; 375 px. |

## Model (Review Domain)

`ProductReview`: `id` (UUID v7), `productId`, `customerId` (`sub`), `authorName`, `rating` (1–5), `body` (`?string`),
`status` (`pending`, `approved`, `rejected`), `submittedAt` (ostatni zapis klienta), `moderatedAt`, `moderatedBy`
(`sub` pracownika), `version`.

- `submit(...)` i `edit(...)`: ustawiają treść, podpis i `pending`; `edit` opublikowanej zwraca odjęcie jej oceny.
- `approve(staff, now)`: z `pending` albo `rejected`; `reject(staff, now)`: z `pending` albo `approved`. Inne przejście
  (np. akceptacja opublikowanej) to 409 `review-transition-not-allowed`.
- Publikacja dodaje ocenę do agregatu, zdjęcie (odrzucenie opublikowanej, edycja opublikowanej) ją odejmuje.

Podpis: pierwszy wyraz `name` z tokena i pierwsza litera ostatniego wyrazu z kropką („Jan K.”); jeden wyraz to sam
wyraz; pusta nazwa to „Klient”.

## Persystencja

- `review_product_review`: unikalny `(product_id, customer_id)`; indeks `(product_id, moderated_at DESC, id DESC)
  WHERE status = 'approved'` (lista na karcie produktu); indeks `(status, submitted_at DESC, id DESC)` (lista panelu).
- `review_product_rating (product_id PK, stars_1 … stars_5 INT NOT NULL)`; wiersz istnieje, gdy produkt miał
  opublikowaną opinię.
- Jawny wyjątek od persystencji przez rekordy: agregat ocen zmienia się przez DBAL w transakcji komendy, dodanie
  oceny atomowym `INSERT … VALUES (…, 1) ON CONFLICT DO UPDATE SET stars_n = stars_n + 1`, odjęcie `UPDATE … SET
  stars_n = stars_n - 1` (wiersz już istnieje; brak wiersza to błąd programu), żeby równoległe moderacje opinii
  jednego produktu nie gubiły zmian bez blokady wiersza. CHECK `stars_n >= 0` pilnuje, że licznik nie spadnie poniżej
  zera.
- Komenda klienta i moderatora blokuje wiersz opinii (`PESSIMISTIC_WRITE`) i czyta stan pod blokadą; moderator
  przesyła `expectedVersion` z listy (inna wersja to 409 `review-modified-concurrently`). Pierwsza opinia wysłana
  równolegle dwa razy: naruszenie unikalności to 409 `review-modified-concurrently`.
- Zmiana agregatu publikuje zdarzenie integracyjne `ProductRatingChanged {productId}` przez outbox w tej samej
  transakcji. Catalog reindeksuje produkt (`ProductIndexing`), co po zapisie w indeksie unieważnia jego strony
  i odpowiedzi API (`StorefrontCatalogCache::invalidateProducts()`).

## Indeks

Dokument produktu (`DOCUMENT_VERSION` 5) ma `rating: {average_tenths, count}` (średnia w dziesiątych, 47 to 4,7,
`null` bez ocen); obiekt `enabled: false`, tylko w `_source`. `ProductDocumentBuilder` czyta agregaty portem
`ProductRatingSource` (Catalog Application, adapter w Review Infrastructure, jedno zapytanie po kluczu dla paczki
produktów); listing podaje `rating: {average, count}` albo `null`. Zmiana mappingu wymaga przebudowy indeksu
(`catalog:reindex`).

## API

Sklep (realm `shop`):

- `GET /api/v1/products/{productId}/reviews?page=` (publiczny, przez Varnish jak odczyty katalogu, `max-age=60`,
  `s-maxage=3600`, tagi katalogu i produktu): `summary {average, count, stars: [5×{rating, count, percent}]}` (od 5
  do 1) i strona 10 opublikowanych opinii od najnowszej publikacji (`id`, `authorName`, `rating`, `body`,
  `publishedAt`, `verifiedPurchase: true`) z `nextPage` (`null` na ostatniej). `page` od 1 do 100 (dalej 400): numer
  strony, bo adres jest kluczem Varnisha, a 1000 opinii jednego produktu wystarcza w demo. Nieznany produkt albo
  produkt bez opinii to puste podsumowanie; id, które nie jest UUID, to 404.
- `GET /api/v1/me/reviews/{productId}` (klient): `{eligible, review: ?{rating, body, status, submittedAt}}`.
- `PUT /api/v1/me/reviews/{productId}` (klient, limiter `review_write` na konto): `{rating, body}`; bez prawa (D3)
  409 `review-not-allowed`; 201 dla pierwszej opinii, 200 dla edycji. Tekst z samych białych znaków to opinia bez
  tekstu.
- Prawo do opinii sprawdza zapytanie Ordering `HasCustomerReceivedProduct` (`query.bus`), nazwę i miniaturę produktu
  dla panelu zapytanie Catalog `GetProductLabels` (jeden odczyt na stronę listy, `VariantSource::ofProducts`; miniatura
  to pierwsze zdjęcie produktu w rozmiarze `thumbnail`, adresy podpisuje Catalog).

Panel (realm `backoffice`, uprawnienie `catalog.reviews.moderate`):

- `GET /api/v1/admin/reviews?status=&productId=&after=&perPage=` (bez `status` wszystkie statusy; `productId` zawęża do
  opinii jednego produktu, indeks `(product_id, submitted_at, id)`), zawsze od najnowszego zapisu
  klienta, `perPage` 1–100 (domyślnie 25), kursor keyset, `total` z `BoundedCounter` na pierwszej stronie; pozycja: opinia, wersja, nazwa
  i miniatura produktu (`productImage`, null bez zdjęć).
- `GET /api/v1/admin/reviews/summary`: opublikowane oceny całego sklepu w kształcie podsumowania produktu w sklepie
  (`RatingSummary`: średnia z jedną cyfrą po przecinku, liczba, liczba i udział każdej oceny 5→1). Jedna suma po
  `review_product_rating` (jeden wiersz na produkt z opublikowanymi ocenami), bez cache i bez osobnej tabeli. Ograniczenie
  skali: około 0,1 s na 2 mln produktów z ocenami, około 0,5 s, gdyby oceny miało wszystkie 10 mln produktów (pomiar
  porównawczy na obciążonym hoście); panel pyta o podsumowanie osobnym żądaniem, które nie blokuje listy.
- `POST /api/v1/admin/reviews/{id}/approval` i `/rejection` z `{expectedVersion}` (204); zapisują `sub` pracownika.
- Pulpit: `queues.pendingReviews`, liczba opinii `pending` do 1000 w kolejkach „Do obsługi” (tylko z uprawnieniem
  `catalog.reviews.moderate`).

## Sklep

- Karta produktu: pod nazwą gwiazdki ze średnią i liczbą ocen (tylko z opublikowanymi ocenami), link `#opinie`, który
  otwiera zakładkę „Opinie (n)” w `ProductTabs` i przewija do niej (jak `open-reviews` wzorca; bez JavaScriptu adres
  prowadzi do panelu, a strona otwarta z `#opinie`, np. po powrocie z logowania, otwiera tę zakładkę). Zakładka jest
  zawsze, także z „(0)”. Układ panelu Framo: po lewej (4 z 12 kolumn) karta podsumowania (średnia, „na 5”, gwiazdki,
  „Na podstawie n opinii”, rozkład 5–1 z paskami i procentem podanym przez API; bez ocen „Ten produkt nie ma jeszcze
  opinii.”) i pod nią „Twoja opinia”; po prawej lista opinii (podpis, „Potwierdzony zakup”, dzień w Europe/Warsaw,
  gwiazdki, tekst z zachowaniem linii). „Pokaż więcej opinii” dociąga kolejną stronę przez BFF
  (`GET /api/products/{productId}/reviews?page=`, odczyt przez Varnish), pomija opinie już widoczne (przesunięcie
  stron po nowej publikacji) i przenosi fokus na pierwszą dodaną; błąd to komunikat w `aria-live`.
- Podsumowanie i pierwsza strona są w HTML strony: `loadProduct` czyta je razem z ofertą (jedno żądanie przez Varnish na
  wejście), a nieudany odczyt rzuca wyjątek jak pozostałe odczyty katalogu.
- „Twoja opinia” ładuje Client Component przez BFF `GET`/`PUT /api/reviews/{productId}` (sesja klienta, `pickFields`
  `rating`, `body`, adres klienta dla limitera, `Origin` jak inne zapisy BFF; `GET` bez ciasteczka sesji to 204 bez
  wywołania API, nie błąd w konsoli gościa): gość widzi zaproszenie do logowania
  z powrotem do `#opinie`, klient bez prawa informację, kto wystawia opinię, uprawniony formularz (grupa radio pięciu
  gwiazdek, pole „Treść (opcjonalnie)” z licznikiem znaków do 2000, „Wystaw opinię” albo „Zapisz zmiany”), z opinią
  także jej status. Pola są zablokowane na czas zapisu; po zapisie fokus na podziękowaniu, po 422 na pierwszym błędnym
  polu, 409 i 429 to komunikat z API z fokusem. Bez kont klientów (przełącznik wdrożenia) sekcji nie ma.
- Kafelek listingu: gwiazdki i „(n)” z dokumentu wyszukiwarki między nazwą a ceną (dla czytników „Ocena x na 5.
  Opinie: n”); wiersz ma stałą wysokość także bez oceny, żeby ceny w rzędzie były na jednej linii.
- Pominięte elementy wzorca bez danych w API: awatar, tytuł opinii, lokalizacja autora i „Pomocna”
  (`docs/features/store-design/spec.md`, odstępstwa).

## Panel

Ekran „Opinie” (menu „Katalog”, trasa `/reviews`, uprawnienie `catalog.reviews.moderate`) odtwarza ekran opinii Paces w jednej
karcie:

- **Podsumowanie ocen** nad listą (`GET /admin/reviews/summary`): ilustracja, średnia z gwiazdką, „Na podstawie N
  opublikowanych opinii”, opis i rozkład ocen 5→1 (paski z liczbami); od 1024 px dwie kolumny rozdzielone przerywaną
  linią. Ma własne ładowanie i błąd z „Spróbuj ponownie”, które nie blokują moderacji; po każdej decyzji ładuje się
  ponownie.
- **Pasek listy**: rozmiar strony 10/25/50, menu „Eksportuj ▾” z „Eksportuj jako CSV” (eksport `reviews`,
  `docs/features/csv-transfer/spec.md`) i menu statusu po prawej (przycisk z nazwą bieżącego statusu: „Do moderacji”
  domyślnie, „Opublikowane”, „Odrzucone”, „Wszystkie”); status i rozmiar strony są w adresie. Parametr adresu
  `product` (z podglądu produktu, `docs/features/admin-products/spec.md`) zawęża listę do opinii produktu, pokazuje czip
  z jego nazwą, „Wyczyść filtry” go usuwa, a eksport bierze go razem ze statusem.
- **Kolumny**: produkt (miniatura 44 px albo szary placeholder i nazwa jako link do produktu, „Produkt usunięty” bez
  nazwy), autor (awatar z inicjałów podpisu), opinia (gwiazdki z tekstem dla czytników i treść kursywą
  w cudzysłowie), data i godzina w czasie polskim, status (do moderacji, opublikowana, odrzucona), akcje „Opublikuj”
  i „Odrzuć” w wierszu (tylko decyzja zmieniająca opinię), bez okna potwierdzenia, bo decyzję można odwrócić. Na
  wąskim ekranie tabela zachowuje wszystkie kolumny i przewija się w swoim regionie.
- Po decyzji lista ładuje się ponownie (wiersz znika z filtra), toast i `aria-live` mówią o wyniku, fokus wraca na
  przycisk albo na H1; 409 i 404 pokazują komunikat nad listą z fokusem.

Odstępstwa od wzorca zaakceptowane przez właściciela: bez wykresu 30 dni i liczby nowych opinii w tygodniu, bez
wyszukiwarki, e-maila autora, tytułu opinii, zaznaczania wierszy, sortowania w nagłówkach, podglądu i usuwania;
paginacja kursorowa zamiast numerowanych stron, rozmiary strony 10/25/50, eksport tylko CSV, ilustracja podsumowania
z ikon zamiast grafiki szablonu. Pulpit: wiersz „Opinie do moderacji” w „Do obsługi”.

## Dane demo

- Krok 10 generatora (`demo-data:reviews`, po dokumentach, przed `ANALYZE` i indeksem; `docs/features/demo-data/spec.md`)
  to jedno przejście SQL po zamówieniach generatora. Para klient–produkt z zamówienia klienta (nie gościa) dostarczonego
  co najmniej godzinę przed kotwicą (także zwróconego) dostaje opinię z udziałem 20% (D10), więc produkt kupowany często
  ma ich więcej. Ocena, tekst (60%), status i czasy to wycinki `md5` z ziarna, klienta i produktu: wynik nie zależy od
  procesów ani kolejności wierszy, a powtórne uruchomienie nic nie dodaje (`ON CONFLICT DO NOTHING`).
- Tekst to otwarcie z listy oceny i, dla połowy, zdanie szczegółu tej samej oceny (`fixtures/demo-data/reviews.yaml`),
  bez form zależnych od płci autora. Podpis według reguły `ProductReview::authorNameOf` z imienia i nazwiska kupującego
  z zamówienia. Opinia powstaje od 1 godziny do 21 dni po pierwszym dostarczeniu produktu klientowi, decyzja 10 minut do
  2 dni po niej, nigdy po kotwicy; moderuje administrator z kont generatora, opinia oczekująca nie ma decyzji.
- Oceny produktów są potem przeliczane z opublikowanych opinii (tylko one wchodzą do agregatu). Krok nie publikuje
  zdarzeń: indeks przebudowuje koniec generatora. Rozkład i spójność sprawdza `ReviewStepTest`.
- `review:seed-demo` w `bin/seed-demo` usuwa wszystkie opinie i oceny (jak seed zamówień i faktur; w `prod` tylko
  z `--force-reset`).

## Dane osobowe

Opinia przechowuje `sub` klienta i podpis „Imię I.”; podpis jest publiczny z definicji funkcji. Opinie nie wchodzą
do retencji zamówień (`docs/features/privacy/spec.md`), bo nie są kopią danych zamówienia.
