# ORDER-EDIT: poprawa danych zamówienia przed wysyłką

Issue #1436. Decyzja właściciela z 2026-12-13 (audyt modułu zamówień, Z8/D4): pracownik poprawia adres dostawy, punkt
odbioru, dane do faktury i dane kontaktowe zamówienia, dopóki nie jest wysłane. Reszta obsługi zamówień:
`docs/features/order-management/spec.md`.

Zakres: `apps/api/src/Ordering`, `apps/api/src/Delivery/UI`, `apps/api/src/Backoffice/Application`
(katalog uprawnień i role), `apps/admin/src/orders`, `apps/admin/src/views`, `apps/admin/src/router`.

Poza zakresem: zmiana pozycji, ilości i metody dostawy; zmiana właściciela zamówienia (gość i konto); edycja
zamówienia wysłanego i późniejszych; korekta faktury (faktura powstaje przy wysyłce, a korektę danych nabywcy
wystawionej faktury robi `docs/features/invoicing/spec.md`, D7).

## Decyzje

| # | Decyzja |
|---|---|
| E1 | Zmieniane pola: e-mail, imię i nazwisko, telefon; adres dostawy zamówienia kurierskiego (i zamówienia bez metody dostawy); punkt odbioru zamówienia z punktem; dane do faktury (dodanie, zmiana, usunięcie). Reguły i komunikaty pól są te same co przy złożeniu zamówienia (`Contact`, `EmailAddress`, `ShippingAddress`, `BillingDetails`, `#[BillingDetailsFormat]`). |
| E2 | Zmiana jest możliwa w statusie `new` i `paid` (`OrderStatus::allowsDetailsChange()`). W innym statusie: 409 `order-details-not-changeable` „Dane można zmienić tylko w zamówieniu nowym albo opłaconym, przed wysyłką.” (także po anulowaniu). Zamówienie po retencji danych osobowych (`docs/features/privacy/spec.md`, P1): 409 tego samego typu „Dane osobowe tego zamówienia zostały usunięte.”; retencja usunęłaby wpisane dane przy najbliższym przebiegu. |
| E3 | Uprawnienie `orders.edit` („Edycja danych zamówienia”, wymaga `orders.view`) w `PermissionCatalog`. Mają je rola Administrator (wszystkie uprawnienia) i Obsługa klienta; Magazyn nie (wysyła, a nie poprawia danych klienta). Trasa ma `#[IsGranted(PermissionCatalog::ORDERS_EDIT)]`: bez uprawnienia 403 przed odczytem treści. `OrderVoter` ma atrybut `EDIT_ORDER_DETAILS` z podmiotem `BackofficeOrderView` (uprawnienie i `detailsChangeable`: status pozwala na zmianę, a dane osobowe nie zostały usunięte); odpowiedź panelu ma z niego `canEditDetails`, a panel tylko ukrywa akcję. |
| E4 | Punkt odbioru zgodny z metodą dostawy: metoda się nie zmienia, więc zamówienie z punktem zmienia tylko punkt (adres dostawy to 422), a zamówienie kurierskie tylko adres (punkt to 422). Nowy punkt to kopia bieżącego punktu z `delivery_pickup_point` (jak przy złożeniu, `docs/features/checkout-delivery/spec.md`, D9); nieznany punkt to 422. Punkt porównuje się po nazwie, kodzie i adresie (tak go pokazuje historia): ponowny wybór tego samego punktu nie jest zmianą i nie odświeża skopiowanych godzin otwarcia. Dane do faktury przy punkcie odbioru zostają obowiązkowe (D12). |
| E5 | Wzajemne wykluczenie z „Oznacz jako wysłane” i każdą inną zmianą pracownika: komenda zaczyna od blokady wiersza (`StaffOrderLock`, `SELECT … FOR UPDATE`) i porównuje wersję z widoku z wersją pod blokadą; zapis podnosi wersję. Wysyłka po zmianie danych z wersją sprzed zmiany i zmiana po wysyłce z wersją sprzed wysyłki dają 409 konfliktu wersji; zmiana zamówienia, które pracownik widzi jako wysłane, daje 409 z E2. Webhook płatności nie bierze blokady: przy zmianie trzymającej blokadę jego zapis z wersją przegrywa (503, dostawca ponawia), jak przy anulowaniu (`order-management`, „Wersja i blokady”). |
| E6 | Historia: zmiana dopisuje do agregatu wpis `OrderDetailsChange` (chwila, pracownik: `sub` i nazwa, lista zmienionych pól z wartością przed i po), widoczny na osi czasu zamówienia w panelu jako „Zmiana danych”. Żądanie bez żadnej zmiany (wartości po normalizacji równe zapisanym) nie zapisuje nic i nie podnosi wersji (200). |
| E7 | Dane osobowe wpisu (wartości przed i po) są tylko w bazie i w odpowiedzi panelu dla `orders.view` (ci sami pracownicy widzą bieżące dane zamówienia). Nie trafiają do zdarzeń, wiadomości, komunikatów wyjątków ani logów. Retencja (`DbalOrderPersonalData`, ta sama partia co zamówienie) zostawia we wpisach zamówień rzeczywistych tylko nazwy pól, czas i pracownika (privacy P1). |
| E8 | Faktura: powstaje przy wysyłce z bieżących danych zamówienia (`QueryBusInvoicedOrders`), więc zmiana przed wysyłką nie wymaga korekty. Model klientów panelu: gdy zmieniane zamówienie jest najnowszym zamówieniem klienta (`ordering_customer.last_order_id`), kopia kontaktu klienta zmienia się w tej samej transakcji. Wyszukiwanie listy zamówień czyta kolumny zamówienia, więc znajduje nowe dane od razu. Odcisk żądania złożenia (`request_fingerprint`) się nie zmienia: powtórzenie złożenia z tym samym kluczem i treścią daje dalej 200. |
| E9 | Powiadomienie klienta o zmianie danych: decyzja właściciela (sekcja „Otwarte”). Nowy link zamówienia gościa po poprawie adresu e-mail to osobna decyzja (E10). |
| E10 | E-mail zamówienia gościa (decyzja właściciela z 2026-12-16, wariant A). Stary adres mógł dostać link statusu zamówienia (`checkout`, P11), więc poprawa adresu w zamówieniu `paid` w tej samej transakcji i pod tą samą blokadą zastępuje token dostępu nowym (`AccessToken::generate()`): stary link i stary token przestają działać (404). Zdarzenie `GuestOrderEmailCorrected` (id zamówienia, pozycja wpisu historii, chwila; bez tokenu i adresu) idzie przez outbox do `notifications`, a `SendAccessLink` wysyła na bieżący adres zamówienia e-mail „Link do zamówienia <numer>” z bieżącym linkiem. Dedup po poprawce (`ordering_order_access_link_notification`, klucz `<id zamówienia>/<pozycja>`): każda kolejna poprawa adresu wysyła link ponownie, ponowione zdarzenie nie. W zamówieniu `new` gość płaci tokenem ze złożenia (ciasteczko potwierdzenia w sklepie), więc rzeczywista zmiana e-maila to 422 przy `email` „E-mail zamówienia gościa można poprawić dopiero po jego opłaceniu.”, a pozostałe pola zapisują się normalnie; panel blokuje pole z wyjaśnieniem (`emailChangeable`), a opis sekcji „Kontakt” zamówienia gościa mówi o nowym linku. Nowy adres to inna skrzynka (RFC 5321, `EmailAddress::sameMailboxAs`): część przed ostatnim `@` porównuje się dokładnie, domenę bez wielkości liter, więc `Jan@example.com` wobec `jan@example.com` to zmiana adresu, a `jan@EXAMPLE.com` nie; sama zmiana wielkości liter domeny zapisuje się (także w `new`) bez rotacji i e-maila. Zapisanych adresów się nie normalizuje. Bez rotacji i e-maila także: zmiana innych pól, zamówienie klienta (dostęp przez konto), żądanie bez zmiany po normalizacji. Powtórzenie złożenia z kluczem i treścią pierwotnego żądania (`checkout`, „Powtórzenie”) zwraca bieżący token: klucz i id koszyka zna tylko przeglądarka, która złożyła zamówienie, nie skrzynka spod starego adresu. Token nie trafia do historii, zdarzeń ani logów. Checkout i płatność się nie zmieniają. |

## API

`PUT /api/v1/admin/orders/{orderId}/details` (`orders.edit`), treść z wszystkimi kluczami wymaganymi
(`#[RequiredKeysBody]`):

```json
{"version": 4, "email": "jan@example.com", "fullName": "Jan Kowalski", "phone": "600 100 200",
 "street": "ul. Długa 5", "postalCode": "00-950", "city": "Warszawa", "pickupPointId": null,
 "billingDetails": {"type": "company", "name": "Firma", "nip": "5260250274", "street": "…", "postalCode": "…", "city": "…"}}
```

- Zamówienie kurierskie: `street`, `postalCode`, `city` wymagane (komunikaty złożenia), `pickupPointId` `null`
  (inaczej 422 przy `pickupPointId` „To zamówienie nie ma odbioru w punkcie.”).
- Zamówienie z punktem: `street`, `postalCode`, `city` `null` (inaczej 422 „Przy odbiorze w punkcie nie podawaj
  adresu dostawy.”), `pickupPointId` `null` zostawia punkt, UUID wybiera inny (nieznany: 422 „Wybierz dostępny punkt
  odbioru.”), `billingDetails` wymagane (422 „Przy odbiorze w punkcie podaj dane do faktury.”).
- Kolejność: token (401), uprawnienie (403), treść (400, 415, 422 pól), zamówienie (404), wersja (409), status
  i retencja (409, E2), zgodność z metodą i punkt (422). Odpowiedź 200: `BackofficeOrder`. Wszystkie odpowiedzi
  `private, no-store`.
- E-mail zamówienia gościa w statusie `new`: 422 przy `email` (E10), sprawdzane z regułami pól po zgodności z metodą.
- `BackofficeOrder` ma `canEditDetails` (E3), `emailChangeable` (E10) i na osi czasu wpis `{type: "details", occurredAt, staffId,
  staffUsername, changes: [{field, before, after}]}`; `field`: `email`, `fullName`, `phone`, `street`, `postalCode`,
  `city`, `pickupPoint` (wartość: „nazwa (kod), ulica, kod miejscowość”), `billingType`, `billingName`, `billingNip`,
  `billingStreet`, `billingPostalCode`, `billingCity`; wartość `null` to brak (np. usunięte dane do faktury), a po
  retencji obie wartości są `null`.
- `GET /api/v1/admin/pickup-points?query=` (`orders.edit`): wyszukiwanie punktów jak publiczne
  `GET /api/v1/pickup-points` (D7), dla formularza panelu, który używa tylko klienta `openapi-admin.json`.

## Persystencja

- Tabela `ordering_order_details_change (order_id, position, occurred_at, staff_id, staff_username, changes JSONB)`,
  PK `(order_id, position)`, klucz obcy do `ordering_order`; wiersze tylko dopisywane, jak historia statusów
  (dopisanie po zapisie wersjonowanym, `DoctrineOrderRepository::save`).
- Retencja: ta sama instrukcja partii zamienia `changes` wpisów zanonimizowanych zamówień na listę samych nazw pól.
- Token dostępu zapisuje się razem z danymi (`DoctrineOrderRepository::writeDetails`).
- Tabela `ordering_order_access_link_notification (correction, kind, claimed_until, sent_at)`, PK `(correction, kind)`,
  bez klucza obcego (klucz to tekst `<id zamówienia>/<pozycja>`): rejestr `DbalNotificationLedger`
  (`ordering.access_link_notification_ledger`), czyszczony z danymi demo.

## Panel

- Szczegóły zamówienia: przycisk „Edytuj dane” w nagłówku, gdy `canEditDetails`. Trasa `/orders/:orderId/edit`
  (ścieżka menu `orders`, okruszki Pulpit › Zamówienia › numer › Edycja danych) z formularzem według standardu
  panelu (`FormSection`, `SaveBar`, `useFormSafety`, blokada pól na czas zapisu): sekcje „Kontakt”, „Adres dostawy”
  albo „Punkt odbioru” (bieżący punkt i wyszukiwarka punktów, wybór zastępuje punkt), „Dane do faktury” (brak, osoba
  prywatna, firma; „brak” tylko bez punktu odbioru). Wyszukiwarka punktów działa na żądanie (przycisk albo Enter),
  ze stanami ładowania, braku wyników i błędu w `aria-live`. Błędy pól z `violations` przy polach; 409 wersji zostawia
  szkic i daje standardowe „Odrzuć moje zmiany i pokaż stan z serwera” (`useFormSafety`), 409 `order-details-not-changeable`
  pokazuje komunikat API z „Wróć do zamówienia”.
- Pole „E-mail” zamówienia gościa przed opłaceniem jest zablokowane z podpowiedzią „E-mail zamówienia gościa możesz
  poprawić po jego opłaceniu.” (`emailChangeable` z API, E10).
- Po zapisie powrót do szczegółów z komunikatem „Zapisano dane zamówienia.”; bez zmian SaveBar jest nieaktywny.
- Oś czasu: wpis „Zmiana danych” z pracownikiem i listą „pole: przed → po” (etykiety pól po polsku, brak wartości
  jako „—”).

## Kryteria akceptacji

| Wymaganie | Test |
|---|---|
| Zmiana kontaktu, adresu, punktu i danych do faktury w `new` i `paid`; wpis historii z wartościami; brak zmiany bez wpisu i bez wersji | `OrderDetailsChangeTest` (jednostkowy), `ChangeOrderDetailsEndpointTest`, `BackofficeOrderTimelineTest`, `OrderVoterTest` |
| 409 po wysyłce i po retencji; 409 wersji; 422 pól i zgodności z metodą; 403 bez `orders.edit`; 404 | `ChangeOrderDetailsEndpointTest`, `AdminRouteAccessTest` |
| Wysyłka i zmiana danych równolegle: jedna wygrywa, druga 409 | `ChangeOrderStatusConcurrencyTest` (forkowani uczestnicy) |
| Retencja czyści wartości wpisów | `DbalOrderPersonalDataTest` |
| Kopia kontaktu klienta | `ChangeOrderDetailsEndpointTest` |
| E10: rotacja tokenu (stary 404, nowy 200), zdarzenie bez tokenu i adresu, brak tokenu w historii; 422 e-maila w `new`, zapis pozostałych pól i płatność starym tokenem; brak rotacji i zdarzeń dla innych pól, zamówienia klienta i żądania bez zmiany | `ChangeOrderDetailsEndpointTest` |
| E10: link na poprawiony adres z bieżącym tokenem, nic na stary adres, ponowne wysłanie po kolejnej poprawie, bez duplikatu po ponowionym zdarzeniu | `SendOrderStatusEmailsFlowTest` (Mailpit), `SendOrderEmailsTest` |
| Formularz, ukrycie akcji, oś czasu, blokada e-maila | testy Vitest `OrderDetailsFormView`, `OrderDetailView` i `OrderTimeline` |

## Otwarte

- E9: czy zmiana danych wysyła e-mail do klienta. Rekomendacja: bez e-maila (pracownik poprawia dane na prośbę
  klienta; e-mail o wysyłce i tak podaje adres, na który poszła paczka). Dziś wychodzi tylko link z E10.
