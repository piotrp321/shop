## Krótko: ten 409 sklep już obsługuje

Problem „wybrany sposób dostawy przestał być dostępny” nie jest nowy. API zwraca go od epiku DELIVERY (#819, 5a540e2d) jako
409 `tag:piotrp321.github.io,2026:shop/problems/delivery-method-unavailable` (`apps/api/src/Ordering/Domain/DeliveryMethodUnavailable.php`,
rzucany w `PlaceOrderHandler`). Sklep obsługuje go na każdej warstwie:

- **Kontrakt:** typ jest w `enum` schematu `OrderConflictProblem` w `apps/api/openapi.json` i w wygenerowanym
  `apps/store/src/api/schema.d.ts`.
- **Mapa typów:** `apps/store/src/checkout/problems.ts` mapuje go na powód `delivery_method_unavailable`.
- **BFF:** `POST /api/checkout` przekazuje 409 z `type` i `detail` API. Pokrywa to test
  `app/api/checkout/route.test.ts` („passes the 409 delivery-method-unavailable…”).
- **Klient:** `placeOrder` w `src/api/client.ts` zwraca `{ status: "conflict", reason: "delivery_method_unavailable", detail }`
  (`client.test.ts`).
- **Strona kasy:** `CheckoutPage.tsx` dla tego powodu tworzy nowy `Idempotency-Key`. Pokazuje `detail` API nad
  formularzem z fokusem (`role="alert"`), bez linku do koszyka (`offersCart: false`). Potem ponownie wczytuje
  podsumowanie z zastosowanym kodem, więc metoda, której już nie ma, przestaje być wybrana. Tak to opisują
  `docs/features/checkout/spec.md` i `docs/features/delivery/spec.md`.

Komunikat to `detail` z API, czyli „Wybrany sposób dostawy jest niedostępny. Wybierz inny.”. Treść zmieniasz więc
w API, nie w sklepie. Sklep nie rozpoznaje przyczyny po tekście, tylko po `type` (`apps/store/CLAUDE.md`, „Kasa”).

Wniosek: przy tym `type` w sklepie nie trzeba nic zmieniać. Jeśli kasa pokazuje zły komunikat, najpierw porównaj
`type` z odpowiedzi API z wartością powyżej, co do znaku. Każdy inny `type`, także z literówką albo innym prefiksem,
`conflictReason` zamienia na `unknown`. Wtedy kasa pokazuje ogólny błąd z linkiem do koszyka i nie odświeża
listy dostaw.

## Gdyby API dodawało naprawdę nowy `type` 409 (inny slug)

Kolejność zmian w jednym PR, razem ze zmianą w API (zasada kontraktu z głównego `CLAUDE.md`):

1. **API:** wyjątek domenowy z `TYPE` i 409, wpisany do `enum` `OrderConflictProblem` (opis schematu też).
   Potem `make -C apps/api openapi` i `make api-client`, a `openapi.json` i `schema.d.ts` idą w tym samym commicie.
2. **`src/checkout/problems.ts`:** nowy wpis w `REASONS` i, jeśli kasa ma reagować inaczej niż dotąd, nowy powód
   w `OrderConflictReason`. Nie da się o tym zapomnieć: `satisfies Record<OrderConflictType, …>` wymusza na
   kompilatorze (`tsc` w `make -C apps/store check`) wpis dla każdego typu ze schematu. Bez kroku 1 nowego typu nie ma
   w unii, a kasa traktuje go jako `unknown`.
3. **`CheckoutPage.tsx` (gałąź `conflict` w obsłudze wyniku `placeOrder`):** zdecyduj o trzech rzeczach:
   - czy powstaje nowy `Idempotency-Key`: tak, gdy następne żądanie będzie miało inną treść albo nic nie zostało złożone;
   - czy komunikat proponuje powrót do koszyka (`offersCart`);
   - co wczytać od nowa (`reloadPreview`, `readChanges`).

   Komunikat zawsze bierz z `detail` API, nie z tekstu ustalonego w sklepie. Zasady klucza są w
   `docs/features/checkout/spec.md`, akapit `Idempotency-Key`.
4. **Testy (TDD, najpierw RED):**
   - `src/checkout/problems.test.ts`: nowy typ daje nowy powód;
   - `src/api/client.test.ts`: tabela 409 → `reason`;
   - `app/api/checkout/route.test.ts`: BFF przekazuje `type` i `detail`, z dublerem API z `src/cart/test-support.ts`;
   - `CheckoutPage.test.tsx`: komunikat, fokus, klucz i odświeżenie. Mapa `DETAILS` w bloku „after an attempt whose
     result was uncertain” ma `satisfies Record<OrderConflictReason, string>`, więc nowy powód wymaga też wpisu tam.
5. **Wołający spoza wygenerowanego klienta:** `git grep` slugu i ścieżki `/api/v1/orders` w `e2e/`, `load/`
   i `infra/k8s/smoke/`, jeśli zmienia się zachowanie, na którym polegają.
6. **Dokumentacja w tym samym commicie:** lista 409 w `docs/features/checkout/spec.md` (tabela endpointów i opis
   kasy) oraz w specyfikacji funkcji, której dotyczy typ.
7. **Na koniec:** `make -C apps/store check` i testy sklepu, a przy zmianie API także `make -C apps/api check` i jego testy.

Do rozstrzygnięcia: jeśli chodzi Ci o inny przypadek niż metoda nieznana albo nieaktywna w chwili złożenia (na
przykład metoda niedostępna dla danego adresu albo dla gabarytu koszyka), trzeba wybrać. Pierwsza możliwość to
nowy `type`: kasa reaguje wtedy inaczej, ścieżka jak wyżej. Druga to ten sam `delivery-method-unavailable` z innym
`detail`: wtedy w sklepie nic się nie zmienia. To decyzja o kontrakcie API, więc zapisz ją w specyfikacji dostawy.

Niczego nie uruchamiałem ani nie zmieniałem. Powyższe ustaliłem na podstawie kodu i specyfikacji w tym worktree.
