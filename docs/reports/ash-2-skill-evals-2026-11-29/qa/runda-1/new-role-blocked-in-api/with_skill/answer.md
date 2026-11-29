Zmiana dotyczy uprawnień, więc to najwyższy poziom weryfikacji: każde wymaganie sprawdzasz na stosie, przechodzisz pasujące ścieżki błędu, a na końcu zlecasz niezależną weryfikację agentowi `verifier`. Najważniejsze: ukryty przycisk niczego nie chroni. Dowodem jest status odpowiedzi `/api/v1/admin/...` dla tokena audytora, a nie wygląd panelu.

Co wynika z kodu (`apps/api/CLAUDE.md`, „Autoryzacja”, i votery):
- `ROLE_STAFF` dostaje tylko konto z rolą z `StaffUser::STAFF_ROLES` (dziś `admin`, `support`, `warehouse`, `marketing`). Jeśli nie dopisałeś tam `auditor`, `StaffUserProvider` tę rolę odrzuci i audytor dostanie 403 wszędzie poza `/api/v1/admin/me`.
- Jeśli ją dopisałeś, audytor od razu przechodzi każdą kontrolę typu „dowolny pracownik”, np. `VIEW_PRODUCTS` w `ProductVoter` (`[] !== staffRoles()`) i odczyt stanów (komentarz w `StockVoter`). Zapis zależy od list ról w voterach modułów (`MANAGING_ROLES`, `StockVoter::ROLES`, `OrderVoter::SHIPPERS`/`CUSTOMER_SERVICE` itd.). Odczyt zamówień też ma własną listę: `OrderVoter::VIEWERS = ['admin', 'support', 'warehouse']`, więc bez zmiany w nim audytor nie zobaczy zamówień.

## Przygotowanie stosu
1. `make up` i `make seed` w tym worktree (porty i nazwa projektu z lokalnego `.env`). Przed `make up` sprawdź `docker ps` i ustal z innymi sesjami, kiedy możesz zająć host.
2. Konto audytora musi być w `infra/keycloak/realms/backoffice.json` (rola realmu i użytkownik demo z TOTP) oraz w `e2e/support/accounts.ts`. Sprawdzaj wyłącznie kontami z tego pliku i bez celowo błędnych logowań, bo realm ma ochronę przed brute force, a `make seed` nie resetuje Keycloaka.
3. Token do ręcznych żądań: pomocnik wskazany w `apps/api/CLAUDE.md` („Autoryzacja”). W skryptach Playwrighta: `waitForBearerToken` z `e2e/support/staff-login.ts`, wołany przed `loginStaff`. Tokenów nie wpisuj do raportu ani do opisu PR.

## Wymagania na stosie (API, `curl` z tokenem audytora)
4. `GET /api/v1/admin/me` zwraca 200 z rolą `auditor`.
5. Odczyt działa (200, poprawne dane): lista i szczegóły zamówień, lista i szczegóły produktów, stany magazynowe. Sprawdź też filtry, paginację i szczegóły nieistniejącego zasobu (404, nie 500).
6. Zapis jest zablokowany: każda trasa `POST`/`PUT`/`PATCH`/`DELETE` pod `/api/v1/admin` zwraca 403, a stan w bazie po żądaniu się nie zmienia. Listę tras weź z routera albo z `apps/api/openapi-admin.json`, nie z pamięci. Dziś to m.in.: tworzenie, edycja, publikacja i wycofanie produktu, upload zdjęcia, przyjęcie i korekta stanu, zmiana statusu zamówienia, numer przesyłki, zakończenie zwrotu, zmiana ceny, promocje, kody rabatowe, metody dostawy, kategorie.
7. 403 ma pierwszeństwo przed walidacją: zapis z pustą treścią, złym `Content-Type` albo z brakiem klucza zwraca 403, nie 400/415/422. Inaczej audytor dostaje informację o kształcie żądania. Wyjątki z `apps/api/CLAUDE.md`: kody rabatowe i metody dostawy, gdzie 404 dla nieistniejącego zasobu może poprzedzać 403. Sprawdź, że dla istniejącego zasobu wynikiem jest 403.
8. Zasada przekrojowa: „audytor niczego nie zmienia” dotyczy każdej trasy zapisu, także tych spoza Twojego diffu. Wypisz wszystkie naruszenia naraz. Szukaj też efektów ubocznych przy `GET`: eksport, generowanie podpisanych adresów, oznaczanie jako przeczytane.
9. Kombinacje ról: konto `auditor` + `warehouse` zapisuje stany (role się sumują). Dodanie `auditor` nie zabiera uprawnień żadnej istniejącej roli: powtórz kluczowe żądania tokenami `admin`, `support`, `warehouse` i `marketing`.
10. Konto bez roli nadal dostaje 403 wszędzie poza `/me`. `AdminRouteAccessTest` musi przechodzić bez zmian w samym teście.

## Panel (skrypt Playwrighta, konto audytora)
11. Na listach i w szczegółach zamówień, produktów i stanów nie ma przycisków zapisu. Sprawdź też inne miejsca, z których można zapisać: akcje masowe, edycję w wierszu, przeciąganie, skróty klawiszowe, menu kontekstowe, kafelki „do zrobienia” w `apps/admin/src/dashboard/todo.ts`.
12. Wejście na adres formularza wprost z URL (np. edycja produktu, przyjęcie stanu) nie pokazuje działającego formularza. Jeśli formularz jednak się wyrenderuje, wysłanie go kończy się polskim komunikatem o braku uprawnień, nie białym ekranem ani surowym błędem.
13. Uprawnienia w panelu (`apps/admin/src/*/permissions.ts`) wynikają z ról zwróconych przez `/me`, a o wyniku i tak decyduje API. Typ ról w `apps/admin/src/api/schema.d.ts` pochodzi z wygenerowanego klienta: po zmianie enuma w API uruchom `make -C apps/api openapi` i `make api-client` i scommituj wynik razem ze zmianą.
14. Stany loading, empty i error ekranów audytora oraz szerokość 375 px. Nawigacja z klawiatury nie trafia w ukryte albo wyłączone kontrolki.

## Poza diffem panelu i API
15. Chart: zmiana realmu (nowa rola, użytkownik) wymaga tej samej zmiany w `infra/k8s/charts/shop/files/realms` w tym samym PR. Pamiętaj, że Job `keycloak-config` w istniejącym realmie tylko dokłada zasoby (`ifResourceExists=SKIP`, `infra/k8s/CLAUDE.md`), więc tej części nie sprawdzisz lokalnie. Zostaje niesprawdzona do wdrożenia, a w PR podaj powód.
16. Inni wołający spoza wygenerowanych klientów: przeszukaj `git grep` nazwy ról (`warehouse`, `STAFF_ROLES`) w `e2e/`, `load/`, `infra/k8s/smoke/` i w testach zgodności wejścia.
17. Na koniec `make check` oraz testy API i panelu, z wynikami w PR.

## Niezależna weryfikacja
18. Po zacommitowaniu zleć `verifier` (model `opus`) tylko wymagania roli, zakres `main...<gałąź>`, katalog worktree i adresy stosu, bez własnych oczekiwanych wyników. Przed jego pracą i po niej `git status --porcelain` ma być pusty.
19. Każde potwierdzone znalezisko obsługujesz w tej kolejności: najpierw test regresji na najniższym poziomie, który pada (np. funkcjonalny test trasy z tokenem `auditor`), potem poprawka, potem `git grep` tej samej wady w innych voterach.

## Otwarte decyzje (do rozstrzygnięcia z właścicielem przed PR, najlepiej w specyfikacji)
- Czy audytor widzi dane osobowe klientów w zamówieniach i na liście klientów (`VIEW_CUSTOMERS`, dziś `admin`/`support`)? Zamówienia zawierają adresy i e-maile.
- Czy widzi ceny, promocje, kody rabatowe, metody dostawy, sprzedaż (`VIEW_SALES`, dziś tylko `admin`), oczekujące płatności i stan systemu (`VIEW_SYSTEM_STATUS`)? Zadanie mówi tylko o zamówieniach, produktach i stanach, a „dowolny pracownik” w voterach otworzy mu więcej.
- Czy wolno mu pobierać pliki (zdjęcia oryginałów, eksporty)?
- Czy ta zmiana w ogóle ma specyfikację w `docs/features/`? Nowa rola to zmiana zasad uprawnień, więc według `CLAUDE.md` potrzebuje specyfikacji i akceptacji planu przed kodem.

W opisie PR napisz krótko, co sprawdziłeś na stosie i czym, a co zostało niesprawdzone i dlaczego (przynajmniej punkt 15).
