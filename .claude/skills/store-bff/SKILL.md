---
name: store-bff
description: "BFF sklepu (route handlery Next.js): koszyk, kasa, rozpoczęcie płatności, logowanie OIDC i sesja, historia zamówień konta. Wzorce `withCartDeps`/`withAuthDeps`, dublery testowe i fałszywe zegary, kolejka zapisów koszyka z Web Locks, `placeOrder`, znacznik kupującego. Użyj przy zmianie `app/api/*`, `app/auth/*`, `src/cart`, `src/checkout`, `src/auth`, `src/account` i ich testów."
---

# BFF sklepu: koszyk, kasa, logowanie, konto

Zasady bezpieczeństwa i kontrakt odpowiedzi: `apps/store/CLAUDE.md` („Koszyk”, „Kasa”, „Logowanie”, „Konto”).
Przypadki i komunikaty: `docs/features/{cart,checkout,payment,hardening,order-management}/spec.md`.

## Szkielet route handlera

- Trasy koszyka i kasy owija `withCartDeps` (`src/cart/responses.ts`, zależności `getCartDeps()`), trasy `/auth/*`
  i `/api/account/*` `withAuthDeps` (`src/auth/responses.ts`, `getAuthDeps()`). Brak zależności to 503 z `no-store`.
- Handler jest cienki, logika w funkcji obszaru (`runCartCommand`, `runCheckout`, `runPaymentStart`,
  `src/account/orders-bff.ts`), żeby testy wołały ją z dublerami. Nową trasę pisz tak samo.
- `forwardingClientIp` (zasada: „Kasa”) owija klienta API w każdym z tych BFF; nowy BFF bez owinięcia sprawi,
  że API będzie liczyć limity po adresie serwera sklepu.

## Dublery w testach

- Dubler API: `src/cart/test-support.ts`, logowanie: `src/auth/test-support.ts`; domyślny klient odrzuca każde
  wywołanie, więc nieustawiona odpowiedź od razu pokazuje nieoczekiwane wywołanie. Licznik logowania w testach:
  `memoryLoginRateLimiter`.
- Czas na stronie potwierdzenia: `vi.useFakeTimers`; przejście do bramki płatności jest za `navigateTo`,
  które testy podmieniają. Kolejka zapisów koszyka: `navigator` przez `vi.stubGlobal` (Node ma własne `navigator.locks`).

## Zapisy koszyka z przeglądarki

- Zapisy (`src/api/client.ts`) idą przez kolejkę `queueWrite` (następny startuje po poprzednim, także po błędzie)
  i trzymają blokadę Web Locks `store-cart-write`, żeby równoczesne pierwsze dodania gościa z kilku kart nie
  zakładały kilku koszyków.

## Kasa

- `placeOrder(input, idempotencyKey)` zwraca `ok`, `invalid`, `conflict`, `not_found`, `unauthorized`,
  `rate_limited` albo `failed`; nowy typ problemu API dopisz do mapy w `src/checkout/problems.ts`.
- Płatność po złożeniu idzie tym samym `Idempotency-Key`. 409 `PaymentIdempotencyKeyReused` (zmiana dostawcy
  przy ponowieniu z tym samym kluczem) to też błąd rozpoczęcia płatności: `redirectUrl: null`.

## Logowanie i konto

- `buyer` z `GET /auth/session` liczy `buyerTag` (`src/auth/buyer.ts`): HMAC `sub` kluczem z `STORE_SESSION_SECRET`
  (HKDF, info `checkout-buyer`), z `sub` tej samej sesji, z której pochodzą `name` i `email`.
- Faktury: PDF pobiera `runInvoicePdf` (`parseAs: "arrayBuffer"`, nazwa pliku tylko z liter, cyfr i myślników),
  a `OrderInvoices` przez `fetch`, żeby błąd (limit, 404, koniec sesji) pokazać przy dokumencie.
- Zamówienie gościa: `runGuestOrderRead` przekazuje `Order-Access-Token` z fragmentu adresu (czyta go
  `GuestOrderPage`), bez sesji.
