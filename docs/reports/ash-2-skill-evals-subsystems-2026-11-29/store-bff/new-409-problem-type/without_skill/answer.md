## Najpierw: ten typ już jest obsłużony

„Wybrany sposób dostawy przestał być dostępny” to w obecnym kodzie typ
`tag:piotrp321.github.io,2026:shop/problems/delivery-method-unavailable`. API już go wysyła, a sklep już go obsługuje:

- API: klasa `DeliveryMethodUnavailable` (`apps/api/src/Ordering/Domain/DeliveryMethodUnavailable.php`), wyjątek rzuca `PlaceOrderHandler`. Typ jest w `enum` schematu `OrderConflictProblem` w `apps/api/openapi.json`.
- Wygenerowany klient: `apps/store/src/api/schema.d.ts`, unia `OrderConflictProblem["type"]`.
- Mapa typów: `apps/store/src/checkout/problems.ts`, `REASONS`, wpis `delivery-method-unavailable` → `delivery_method_unavailable`.
- Kasa: `apps/store/src/checkout/CheckoutPage.tsx`, gałąź `conflict`. Po tym błędzie kasa daje nowy `Idempotency-Key` (`renewKey()`), pokazuje `detail` z API nad formularzem bez linku do koszyka (`offersCart: false`), wczytuje podsumowanie z aktualnymi metodami dostawy (`reloadPreview`) i ustawia fokus na komunikacie.
- Testy już są: `app/api/checkout/route.test.ts` (BFF przekazuje 409 z `type` i `detail`), `src/api/client.test.ts` (typ daje `reason`) i `src/checkout/CheckoutPage.test.tsx`.

Jeśli chodzi o ten przypadek, w sklepie nie trzeba nic zmieniać. Komunikat pochodzi z `detail` API: „Wybrany sposób dostawy jest niedostępny. Wybierz inny.”. Zmieniasz go w API, nie we froncie.

Do rozstrzygnięcia: jeśli API ma wysyłać **inny, nowy** `type`, choćby dla innej odmiany tego samego problemu, potrzebne są zmiany opisane niżej. Jeśli chodzi wyłącznie o inną treść komunikatu, wystarczy zmienić `detail` w API.

## Co zmienić, gdy dochodzi naprawdę nowy typ 409 zamówienia

1. **API i kontrakt (ten sam PR):** dopisz typ do `enum` `OrderConflictProblem`, czyli do atrybutów OpenAPI i opisu w `apps/api/config/packages/nelmio_api_doc.yaml`. Potem wyeksportuj specyfikację (`make -C apps/api openapi`) i wygeneruj klientów (`make api-client`). `schema.d.ts` jest generowany, nie edytuj go ręcznie. Zmiany w `openapi.json` i `schema.d.ts` commitujesz razem ze zmianą w API.
2. **`apps/store/src/checkout/problems.ts`:**
   - dopisz nową wartość do `OrderConflictReason`, chyba że wystarczy istniejąca, np. `delivery_method_unavailable`;
   - dopisz wpis w `REASONS`. Po regeneracji schematu kompilator sam go wymusi: dzięki `satisfies Record<OrderConflictType, …>` `make -C apps/store check` (tsc) nie przejdzie, dopóki nowego typu nie ma w mapie.

   Nowego typu nie wykrywaj po tekście `detail`. Przyczynę wyznacza wyłącznie `type`.
3. **BFF (`src/checkout/bff.ts`, `app/api/checkout/route.ts`):** zwykle bez zmian, bo każdy 409 z API idzie do przeglądarki z `type`, `detail` i `violations`. `placeOrder` w `src/api/client.ts` też bez zmian: zwraca `reason` z `conflictReason(body?.type)`.
4. **`CheckoutPage.tsx`, gałąź `case "conflict"`:** zdecyduj, co kasa robi dla tego powodu. Bez nowej gałęzi typ trafi do ścieżki domyślnej: komunikat nad formularzem, link do koszyka (`offersCart: true`), ponowny odczyt podsumowania i **ten sam** klucz idempotencji. Jeśli klient naprawia problem w kasie, jak przy wyborze innej dostawy, dopisz powód do warunku `fixedInTheCheckout` albo dodaj własną gałąź z `renewKey()`. Inaczej następne kliknięcie poleci z tym samym kluczem i inną treścią, a API odpowie `idempotency-key-reused`. Fokus zostaw na komunikacie (`FAILURE_ID`, `role="alert"`).
5. **Testy (TDD: najpierw RED):**
   - `app/api/checkout/route.test.ts`: wiersz w `it.each` „passes the 409 %s with its type and detail”;
   - `src/api/client.test.ts`: wiersz w tabeli 409 → `reason`;
   - `src/checkout/problems.test.ts`: nowy typ daje nowy powód;
   - `src/checkout/CheckoutPage.test.tsx`: komunikat, fokus, nowy klucz przy kolejnym wysłaniu, odświeżone metody dostawy. Dodaj też przypadek z wstrzymaną odpowiedzią odczytu podsumowania i zmianą pola w trakcie.
6. **Wołający spoza wygenerowanych klientów:** `git grep` nazwy typu i `/api/v1/orders` w `e2e/`, `load/`, `infra/k8s/smoke/`, a w razie potrzeby dopisz obsługę albo scenariusz E2E.
7. **Dokumentacja (ten sam commit):** `docs/features/checkout/spec.md` (tabela odpowiedzi i zachowanie kasy po 409) i `docs/features/delivery/spec.md`, jeśli typ dotyczy dostawy.
8. **Weryfikacja:** `make -C apps/store check` i `make -C apps/store test`, przy zmianie API także `make -C apps/api check` i jego testy. Nie uruchamiałem ich, bo to sesja tylko do odczytu.
