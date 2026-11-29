Niczego nie uruchamiałem. W tym worktree (gałąź `claude/ash-2-0-research-eeae48`, czysty stan) nie ma Twojej zmiany, więc lista opiera się na obecnym kodzie z `main`. Najważniejsze: ukrycie przycisków w panelu niczego nie zabezpiecza. Panel sam to zapisuje (`apps/admin/src/orders/permissions.ts`: „the API checks the permission on every request”). „Audytor niczego nie zmienia” musi więc wynikać z API. Na działającym stosie sprawdzasz to przede wszystkim żądaniami do API, a dopiero potem w panelu.

## 0. Zanim zaczniesz klikać

- **Rola musi istnieć w trzech miejscach naraz:**
  - realm `infra/keycloak/realms/backoffice.json` (`roles.realm`) i użytkownik demo z tą rolą;
  - `StaffUser::STAFF_ROLES`. `StaffUserProvider` odrzuca każdą rolę realmu spoza tej listy, a `getRoles()` daje `ROLE_STAFF` tylko dla ról z listy;
  - realm w chartcie (`infra/k8s/charts/shop`, `keycloak-config.sh`, `_keycloak.tpl`). Zmiana realmów wymaga tej samej zmiany w chartcie w tym samym PR, a CI tego nie wyłapie, jeśli nie dotkniesz `infra/k8s/**`. Wyłapie to lokalny `make check`.
- Realm wczytany do działającego Keycloaka: import zwykle nie nadpisuje istniejącego realmu. Upewnij się, że stos ma nową rolę i nowego użytkownika, a nie stan sprzed zmiany.
- `GET /api/v1/admin/me` jako audytor zwraca `roles: ["auditor"]`. Jeśli zwraca `[]`, rola nie trafiła do `STAFF_ROLES` i panel pokaże „brak roli”.
- OpenAPI: `roles` w `openapi-admin.json` to enum (`admin`, `support`, `warehouse`, `marketing`). Po zmianie: `make -C apps/api openapi` i `make api-client`. Sprawdź, czy wygenerowany `apps/admin/src/api/schema.d.ts` zawiera `auditor` i czy `tsc` w panelu przechodzi.

## 1. API: odczyt, który ma działać (token audytora)

Woltery dziś nie znają audytora. Sprawdź, czy go do nich dopisałeś. Jeśli nie, dostaniesz 403 tam, gdzie oczekujesz odczytu:

- **Zamówienia:** `GET /api/v1/admin/orders`, `GET /api/v1/admin/orders/{id}`. `OrderVoter::VIEW_ORDERS` (`VIEWERS = admin, support, warehouse`) wymaga dopisania audytora. W panelu analogicznie `canViewOrders()` w `apps/admin/src/orders/permissions.ts`, bo inaczej menu i trasa odeślą audytora.
- **Produkty:** `GET /api/v1/admin/products`, `GET /api/v1/admin/products/{id}`. `ProductVoter::VIEW_PRODUCTS` przepuszcza każdą rolę personelu, więc powinno działać bez zmian.
- **Stany:** `GET /api/v1/admin/stock`, `GET /api/v1/admin/variants/{id}/stock-history`. Te kontrolery nie mają `IsGranted`, wystarcza im `ROLE_STAFF`.
- **Pulpit:** `GET /api/v1/admin/dashboard` nie może zwracać 500. Sekcje zależą od `VIEW_ORDERS`, `VIEW_SALES` i `VIEW_SYSTEM_STATUS`, więc sprawdź, które audytor widzi.

## 2. API: każda zmiana ma dać 403 (to jest sedno PR)

Dla każdego endpointu zapisu z tokenem audytora: oczekiwany wynik to 403 w formacie problem+json z polskim komunikatem, nigdy 2xx ani 500. Po każdej próbie sprawdź też, że w bazie nic się nie zmieniło: odczyt zasobu przed i po, historia stanów i cen bez nowego wpisu. Pełna lista z `#[Route]` w `apps/api/src`:

- Produkty: `POST /admin/products`, `PUT /admin/products/{id}`, `POST .../publish`, `POST .../unpublish`, `POST /admin/product-images`.
- Kategorie: `POST /admin/categories`, `PUT /admin/categories/{id}`, `POST .../move`, `DELETE /admin/categories/{id}`.
- Stany: `POST /admin/variants/{id}/stock/receipts`, `POST /admin/variants/{id}/stock/corrections`.
- Ceny: `PUT /admin/variants/{id}/price`.
- Zamówienia:
  - `POST /admin/orders/{id}/status-changes` dla każdego przejścia: ship, deliver, cancel, return. `CHANGE_ORDER_STATUS` decyduje osobno dla każdego przejścia;
  - `PUT .../tracking-number`;
  - `POST .../refund-completion`.
- Promocje: `POST`, `PUT` i `DELETE /admin/promotions...`.
- Kody rabatowe: `POST` i `PUT /admin/discount-codes...`.
- Metody dostawy: `POST` i `PUT /admin/delivery-methods...`.

Próby obejścia, nie tylko przypadek podstawowy:

- Ciało żądania niepoprawne albo puste: wynik musi być 403, a nie 400 lub 422. Uprawnienie ma być sprawdzane przed walidacją ciała. Kod opiera się na kolejności listenerów (`IsGranted` z priorytetem −10000 przed `RequiredKeysBody`), więc to realne ryzyko.
- Nieistniejący identyfikator: sprawdź, czy wynik to 403, czy 404. To otwarta decyzja: czy audytor może się dowiedzieć, że zasób istnieje.
- Inna metoda HTTP lub `HEAD` na ścieżce zapisu.
- Token z rolami `auditor` i `admin` jednocześnie: suma uprawnień, czyli zapis przechodzi. Upewnij się, że tak ma być.
- Wielkość liter w nazwie roli w Keycloaku (`Auditor`): rola spoza listy jest odrzucana, czyli użytkownik zostaje bez roli.

## 3. Dane, które audytor widzi „przy okazji”

`access_control` daje dostęp każdemu `ROLE_STAFF`, a kilka kontrolerów odczytu nie ma własnego `IsGranted`. Audytor dostanie więc automatycznie:

- drzewo kategorii;
- ceny i historię cen;
- promocje;
- kody rabatowe (`ListDiscountCodesController`, `DiscountCodeController`), czyli działające kody, które można wykorzystać w sklepie;
- metody dostawy, jeśli ich woltery go przepuszczą.

Do tego dochodzą odczyty z wolterem, które rozstrzygasz Ty:

- `VIEW_CUSTOMERS`, czyli dane osobowe klientów (RODO);
- `VIEW_PENDING_PAYMENTS`;
- `VIEW_SALES`;
- `VIEW_SYSTEM_STATUS`.

Każdy z tych endpointów sprawdź tokenem audytora i porównaj wynik z decyzją zapisaną w specyfikacji.

## 4. Panel (zalogowany jako audytor)

- Menu i trasy: audytor widzi zamówienia, produkty i stany. Trasy tworzenia (`/products/new`, nowa promocja, nowy kod) odsyłają go także po wejściu z wpisanego adresu, nie tylko po kliknięciu w menu.
- Bez przycisków zapisu: formularz produktu, cena i stan w `ProductPriceStock.vue`, `InventoryView.vue` (przyjęcie i korekta), szczegóły zamówienia (zmiana statusu, numer przesyłki, zwrot), drzewo kategorii (przenoszenie, usuwanie, przeciąganie), promocje, kody, dostawy.
- Pola formularzy tylko do odczytu albo wyłączone: inaczej audytor wpisze zmianę, której nie da się zapisać.
- Ukryte są też skróty, które zapisują bez przycisku „Zapisz”: przeciąganie w drzewie, akcje w wierszu listy, zbiorcze akcje, skróty klawiaturowe, Enter w polu.
- Pulpit: lista „do zrobienia” (`apps/admin/src/dashboard/todo.ts`) nie podsuwa audytorowi akcji, których nie wykona.
- Gdy API odpowie 403, panel pokazuje polski komunikat w `aria-live` i nie zostawia stanu pozornie zapisanego.
- Ekran 375 px; stany loading, empty i error na widokach audytora; obsługa klawiaturą tam, gdzie zostały kontrolki (filtry, paginacja).
- Dla porównania zaloguj się jako admin, warehouse i marketing i sprawdź, że nadal widzą swoje przyciski (regresja).

## 5. Konto demo i testy

- Konto audytora w danych demo i w `e2e/support/accounts.ts` (inne konta personelu mają `totpSecret`, więc audytor też potrzebuje drugiego składnika, jeśli realm go wymaga).
- Testy API, po jednym na każdy endpoint zapisu (403 i brak zmiany), plus testy wolterów dla `auditor`. To logika aplikacji, więc obowiązuje TDD: faza RED przed implementacją i obie komendy z wynikami w raporcie.
- E2E: audytor widzi zamówienie, produkt i stan, nie widzi przycisków zapisu, a bezpośredni zapis (np. `page.request`) dostaje 403.
- Przed PR: `make check` (obejmuje `make -C infra/k8s check` dla realmu w chartcie) oraz testy api i admin.

## Otwarte decyzje (do zapisania w specyfikacji przed PR)

Nowa rola to zmiana zasad dostępu, więc według `CLAUDE.md` potrzebuje specyfikacji (`docs/features/admin-features/spec.md`, sekcja o rolach) i Twojej akceptacji.

1. Czy audytor widzi dane osobowe klientów (`VIEW_CUSTOMERS`) i dane klienta w szczegółach zamówienia?
2. Czy widzi zamówienia oczekujące na płatność (`VIEW_PENDING_PAYMENTS`), sprzedaż (`VIEW_SALES`) i stan systemu?
3. Czy widzi kody rabatowe, promocje, ceny i dostawy? Dziś dostaje je automatycznie przez samo `ROLE_STAFF`.
4. Czy 404 może zdradzać istnienie zasobu, czy zawsze 403?
5. Jak audytor ma się logować: TOTP jak reszta personelu?
