# Plan: cache HTML sklepu w Varnishu

Specyfikacja: `spec.md`. Dokument roboczy, usuwany po wyborze wariantu i jego wdrożeniu.

## Ocena: czy wariant C to niewielka zmiana

Tak. Varnish, xkey, PURGE z tokenem, zdarzenia, outbox, RabbitMQ i ponowienia już są. Nowe są:

- backend `store` i reguły stron katalogu w `infra/varnish/default.vcl` (oraz kopii w chartcie): normalizacja klucza,
  warunek zapisu z `x-nextjs-cache`, TTL i tagi;
- nagłówek `x-store-xkey` z `proxy.ts` (id kategorii listingu);
- w API: tag `category-<id>`, zbiór oczekujących tagów listingów z opróżnianiem co 30 s i drugi PURGE jako opóźniona
  wiadomość Messengera (`DelayStamp` na istniejącym transporcie);
- ruch stron: compose (k6) i ingress (chart) kierują strony katalogu do Varnisha.

Wariant B to ten sam commit co C z `STORE_ISR_CACHE=off` (`cache-handler.mjs` bez handlerów: nic nie czyta ani nie
zapisuje), zatrzymanym `redis-cache` i `VARNISH_SIZE=512M`. Wariant A to obecny `develop`.

## Etapy

1. **C do benchmarku** (gałąź `perf/frontend-cache-c`): VCL, `proxy.ts`, compose (Varnish przed sklepem dla k6),
   unieważnianie w API (F6, F7). Testy: VTC (normalizacja, warunek zapisu, RSC, tagi, zatrucie), testy jednostkowe
   i integracyjne API, `make check`. Weryfikacja na stosie `STORE_MODE=production`: unieważnienie wszystkich warstw,
   świeżość, awaria API, bezpieczeństwo cache (skill `qa`).
2. **B do benchmarku** (ten sam commit): przełącznik `STORE_ISR_CACHE` w `cache-handler.mjs`, `VARNISH_SIZE` w compose.
3. **Benchmark** w sesji pomiarowej (niżej), raport w `docs/reports/`.
4. **Wariant wybrany do `develop`**: ingress i NetworkPolicy (osobny port PURGE), chart zgodny z compose (także `VARNISH_SIZE`, `STORE_ISR_CACHE` albo ich usunięcie), `apps/store/CLAUDE.md` (listing, test `STORE_ISR_CACHE`), zmiana W16,
   S4, `apps/store/CLAUDE.md` (listing), `docs/features/product-page/spec.md`, ADR `storefront-framework.md`; usunięcie
   kodu niepotrzebnego w wybranym wariancie (przy B: `cache-handler.mjs`, `redis-cache`, trasy `listing-cache`).
5. Wdrożenie na worf.pl tylko na polecenie właściciela.

## Uproszczenia do akceptacji

- Zmiana drzewa kategorii unieważnia cały HTML (`catalog`), jak dziś cały ISR i Varnish. Tag `category-<id>` na stronie
  produktu (okruszki) wymagałby odczytu kategorii produktu w `proxy.ts`; zmiany drzewa są rzadkie (W18).
- Strona 404 produktu i przekierowania nie trafiają do Varnisha (tylko 200).
- Zmiana sluga albo przypisania do kategorii: poprzedni slug i poprzednie kategorie nie są znane w zdarzeniu
  `ProductChanged`, więc ich HTML schodzi dopiero z TTL albo `catalog`. Przed wyborem wariantu: pola poprzedniego sluga
  i kategorii w zdarzeniu (etap 4).
- Odczyt sluga i kategorii produktów (`GetProductPageKeys`) w każdej partii zdarzeń ceny i stanu: jedno zapytanie na
  partię do 100 produktów; koszt mierzy benchmark unieważniania.
- Strona R3 przy awarii API zastąpiona stroną błędu na adresach z cache (spec F12).
- Opóźnione PURGE idą transportem `scheduled`, który jeden proces workera obsługuje razem z wygasaniem zamówień
  i `jobs`: przed wdrożeniem wariantu osobny transport albo konsument, jeśli benchmark unieważniania pokaże opóźnienie
  kolejki (etap 4).
- Dowolne wartości parametrów z listy (`cena-od`, `sort`…) tworzą obiekty 24 h w Varnishu: przed wdrożeniem krótszy TTL
  listingu z parametrami albo walidacja wartości (etap 4).

## Benchmark

Sesja pomiarowa dostaje commity A, B i C. Przełączanie wariantu: checkout commitu, `STORE_MODE=production make up`
(build), ten sam `make seed`/profil danych, k6 z `STORE_URL=http://varnish` dla B i C (A: `http://store:3000`).
Szczegóły uruchomienia są w wiadomości do sesji i w opisie PR wariantu.

D i E (`perf/frontend-cache-d`): `STORE_MODE=production`, zatrzymany `redis-cache`, k6 zawsze z
`STORE_URL=http://varnish`; E dodatkowo `VARNISH_STORE_HTML_CACHE=off`. Repliki: `--profile replicas2` albo `replicas4`,
`VARNISH_STORE_BACKENDS=store-2` albo `store-4`, `STORE_INTERNAL_URLS` z adresami wszystkich replik (np.
`http://store:3000,http://store-2:3000`); Varnish uruchamia się dopiero po zdrowych replikach (rozwiązuje nazwy przy
ładowaniu VCL).
