# CHECKOUT-DELIVERY: zapisane adresy klienta i punkty odbioru

Epik #117. Zakres: `apps/api` (Customer: adresy; Delivery: rodzaj metody i punkty odbioru; Ordering: punkt w
zamówieniu), `apps/store` (konto „Adresy”, kasa, szczegół zamówienia i strona statusu), `apps/admin` (rodzaj metody,
punkt w zamówieniu), generator danych demo. Decyzje właściciela z 2026-12-11.

## Cel

Klient nie wpisuje adresu przy każdym zamówieniu i może odebrać przesyłkę w punkcie odbioru.

## Poza zakresem

Mapa punktów, integracja z przewoźnikiem albo brokerem, edycja punktów w panelu, adresy gościa, adresy poza Polską,
etykiety adresów („Dom”, „Praca”), adres w zamówieniu jako referencja.

## Decyzje właściciela (2026-12-11)

| # | Decyzja |
|---|---|
| D1 | Zapisane adresy należą do modułu `Customer`: tabela `customer_address`, właściciel to `sub` klienta z Keycloaka. Adres: imię i nazwisko, telefon, ulica, kod pocztowy, miejscowość; reguły walidacji te same co kontakt i adres zamówienia. |
| D2 | Klient dodaje, zmienia i usuwa adresy oraz ustawia jeden adres domyślny (`/api/v1/me/addresses`). Pierwszy adres zostaje domyślny; usunięcie domyślnego zostawia klienta bez domyślnego. Limit 20 adresów na klienta (409). Cudzy albo nieistniejący adres to 404. |
| D3 | Kasa klienta: lista zapisanych adresów wypełnia formularz, domyślny jest wybrany od razu. Do odczytu zapisanych adresów i danych do faktury (także nieudanego) pola formularza są zablokowane, żeby wpisane wartości nie mieszały się z wypełnianymi. Pole „Zapisz adres na koncie” jest **domyślnie odznaczone**; zaznaczone zapisuje adres (klucz `saveAddress`) w transakcji złożenia zamówienia. Adres już zapisany (te same wartości po normalizacji) nie jest dublowany; przy pełnym limicie zamówienie powstaje bez zapisu adresu. |
| D4 | Zamówienie dalej przechowuje kopię adresu, nigdy referencję do adresu klienta. |
| D5 | Metoda dostawy ma rodzaj: `courier` (kurier na adres) albo `pickup_point` (punkt odbioru), ustawiany w panelu „Metody dostawy”. Wycena dostawy bez zmian. |
| D6 | Punkty odbioru to demonstracyjna baza w module `Delivery` (tabela `delivery_pickup_point`: kod, nazwa, ulica, kod pocztowy, miejscowość, godziny otwarcia), tworzona wyłącznie przez generator danych demo i seed. Bez edycji w panelu, mapy i przewoźnika. |
| D7 | Wyszukiwanie punktów: publiczne `GET /api/v1/pickup-points?query=`: początek kodu pocztowego albo nazwy miejscowości (bez wielkości liter), od 2 znaków, najwyżej 20 wyników, sortowanie po miejscowości i kodzie punktu. |
| D8 | Metoda `pickup_point` wymaga w kasie wyboru punktu (`pickupPointId`) i nie przyjmuje adresu dostawy; metoda `courier` wymaga adresu i nie przyjmuje punktu (422). Kontakt (imię i nazwisko, telefon) jest wymagany zawsze. |
| D9 | Zamówienie z punktem trzyma kopię punktu (kod, nazwa, adres, godziny) zamiast adresu dostawy; w bazie dokładnie jedno z dwóch (CHECK). Kopia jest widoczna w panelu, w e-mailach, na stronie statusu zamówienia i w szczegółach zamówienia na koncie klienta. |
| D10 | Generator danych demo: około 2000 punktów w polskich miastach; zapisane adresy dla klientów z historią zamówień (każdy adres ich zamówień, adres ostatniego jako domyślny). Metody demo: kurierskie i jedna `pickup_point`. Historia zamówień demo bez punktów odbioru. |
| D11 | Wygląd: sklep według Framo Megastore 1 (konto i kasa) na komponentach STORE-DESIGN, panel według Paces Minimal; 375 px. |
| D12 | Przy metodzie `pickup_point` dane do faktury (`billingDetails`, osoba albo firma, z adresem) są obowiązkowe (422 przy ich braku); faktura bierze z nich adres nabywcy. Kasa używa istniejącego formularza `BillingFields`, wypełnionego zapamiętanymi danymi do faktury klienta. Przy metodzie `courier` bez zmian (dane do faktury opcjonalne). |

## Działanie

- API: `GET|POST /api/v1/me/addresses`, `PUT|DELETE /api/v1/me/addresses/{addressId}`,
  `PUT /api/v1/me/addresses/{addressId}/default` (odpowiedź: cała lista adresów); `GET /api/v1/pickup-points?query=`
  (400 z polskim naruszeniem pola `query`); `POST /api/v1/orders` i `/api/v1/me/orders` przyjmują `pickupPointId`
  zamiast pól adresu, a zamówienie klienta także `saveAddress`. Zamówienie odpowiada `pickupPoint` (kopia) albo
  `null`; `shippingAddress` jest wtedy `null`.
- Adresy usuniętego konta usuwa `customer:forget-deleted-accounts` (CronJob `order-expiry`), tak jak dane do faktury.
- Sklep: strona konta `/konto/adresy` (lista, dodanie, zmiana, usunięcie, domyślny); kasa zaczyna od wyboru metody
  dostawy, ma wybór „Zapisany adres” (ulica i miejscowość) i pole „Zapisz adres na koncie” (ukryte, gdy formularz
  zawiera zapisany adres bez zmian), a przy metodzie `pickup_point` wyszukiwanie punktu (Enter albo „Szukaj”) zamiast
  pól adresu; wybrany punkt zwija wyniki do podsumowania z „Zmień punkt”. „Dane do faktury” są wtedy obowiązkowe:
  osoba z imieniem, nazwiskiem i adresem z formularza, które śledzą późniejsze zmiany formularza, dopóki klient ich nie
  zmieni; zapamiętane dane klienta je zastępują, także gdy przyjdą po wyborze punktu. Szczegół zamówienia na koncie i strona statusu pokazują „Punkt odbioru” albo „Adres
  dostawy”.
- Panel: rodzaj metody w formularzu i na liście „Metody dostawy” (`docs/features/delivery/spec.md`, W9); szczegół
  zamówienia pokazuje punkt odbioru zamiast adresu.
