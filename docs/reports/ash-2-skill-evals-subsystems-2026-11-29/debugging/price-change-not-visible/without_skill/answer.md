# Stara cena na listingu po zmianie w panelu: diagnoza krok po kroku

Niczego nie uruchamiałem. Poniższe opiera się na kodzie i konfiguracji z tego worktree.

## Jak cena trafia na listing

1. Panel wysyła `PUT` `changePrice`. Wywołuje on `SetVariantPriceHandler` (Pricing), który w jednej transakcji zapisuje `pricing_variant_price` i `pricing_price_history`. Zdarzenie `VariantPriceChanged` trafia w tej samej transakcji do outboxa, czyli do tabeli `messenger_messages` z `queue_name='outbox'`.
2. Kontener `worker` (`messenger:consume outbox events`) przekazuje zdarzenie z outboxa do RabbitMQ (transport `events`). Ten sam worker konsumuje je dwoma handlerami:
   - `InvalidateStorefrontOnPriceChange` robi PURGE w Varnishu z `xkey-purge: product-<productId>` i nagłówkiem `X-Purge-Token`, a potem `POST /api/revalidate` w sklepie;
   - `ReindexProductOnPriceChange` zapisuje produkt na nowo w Elasticsearchu. Wpływa to tylko na sortowanie i filtr ceny, a nie na cenę na kafelku.
3. Listing (`/`, `/c/...`, `/szukaj`) jest renderowany przy każdym żądaniu i nie korzysta z ISR. `loadCatalog` czyta `GET /api/v1/products` i `GET /api/v1/product-offers` przez Varnish (`API_CATALOG_URL=http://varnish`) z `cache: "no-store"`, więc cache danych Next.js w ogóle tu nie występuje.
4. Kafelek (`ProductTile`) pokazuje `offer.fromGross` z `product-offers`. To najniższa cena spośród wariantów, które da się teraz kupić. Przy różnych cenach wariantów pokazuje „od X”. W przypadku aktywnej promocji pokazuje cenę promocyjną.
5. Varnish trzyma `product-offers` według `s-maxage=3600` (`ProductOffersController`, komentarz: „safety net for changes without an event”). Odświeżenie zależy więc wyłącznie od purge'a ze zdarzenia. Bez purge'a stara cena może się trzymać do godziny, co pasuje do „kilka minut i nadal stara”. `/api/v1/products` ma tylko `max-age=60`.

Najbardziej prawdopodobne miejsca awarii, od najczęstszego: zdarzenie nie przeszło przez worker albo purge został odrzucony, cena wcale się nie zmieniła (promocja, 409), kafelek pokazuje cenę innego wariantu.

## Krok 0. Czy kafelek w ogóle powinien pokazać nową cenę

- Kafelek pokazuje minimum z kupowalnych wariantów. Jeśli zmieniony wariant nie jest najtańszy albo nie ma go na stanie, „od X” się nie zmieni i nie jest to błąd. Porównaj ze stroną produktu, gdzie widać ceny wariantów.
- Wariant w aktywnej promocji ma zablokowaną cenę (`PriceLockedByPromotion` w `SetVariantPriceHandler`), a kafelek i tak pokazuje cenę promocyjną.
- Sprawdź w DevTools panelu, czy `PUT` zwrócił 200. 409 oznacza, że `version` się zmieniła i nic nie zapisano. Błąd promocji też oznacza brak zapisu. Ta sama kwota brutto przy tej samej stawce nie zmienia nic, więc nie powstaje wpis historii ani zdarzenie.

## Krok 1. Czy cena jest w bazie

W psql w kontenerze Postgresa:

```sql
SELECT gross_amount, version, updated_at FROM pricing_variant_price WHERE variant_id = '<variantId>';
SELECT gross_amount, source, changed_at FROM pricing_price_history WHERE variant_id = '<variantId>' ORDER BY changed_at DESC LIMIT 3;
```

Nazwę kolumny `variant_id` przyjąłem z indeksu `pricing_price_history_variant_changed_at_idx`. Ostatni wpis powinien mieć `source = 'staff'`. Zmiany ze źródłem `seed` i `tax_reconciliation` handlery celowo pomijają, bez purge'a i bez reindeksu. Jeśli w bazie jest stara cena, problem leży w zapisie (krok 0), a nie w cache.

## Krok 2. API bezpośrednio a Varnish

Z kontenera w sieci compose (np. `store`) wyślij to samo żądanie dwa razy. Sklep woła je z kompletem `productId` ze strony, ale do diagnozy wystarczy jeden:

- `http://api/api/v1/product-offers?productId=<productId>` (z pominięciem Varnisha),
- `http://varnish/api/v1/product-offers?productId=<productId>`, sprawdzając nagłówki `X-Cache` (HIT/MISS) i `Age`.

Jak to czytać:
- **API pokazuje starą cenę:** problem jest po stronie odczytu (Pricing, promocja, wariant), wracasz do kroków 0 i 1.
- **API pokazuje nową, a Varnish starą z `X-Cache: HIT` i dużym `Age`:** purge nie doszedł do skutku, przejdź do kroku 3.
- **Oba pokazują nową, a strona starą:** przeładuj stronę bez cache przeglądarki. Listing jest SSR i nie ma innej warstwy cache. Upewnij się też, że patrzysz na stos z właściwego worktree (port z jego `.env`).

## Krok 3. Ścieżka zdarzenia

1. Czy worker działa: `make ps` (usługa `worker` ma być `healthy`). Usługa `worker-commands` nie konsumuje `outbox` ani `events`, więc tu się nie liczy.
2. Logi: `docker compose logs worker --tail=200`, szukaj `StorefrontCacheFailure`:
   - `The Varnish purge failed: HTTP 403`: `X-Purge-Token` różni się od `VARNISH_PURGE_SECRET` Varnisha. Typowa przyczyna to zmieniony `.env.local` bez odtworzenia kontenerów. Rzadziej adres spoza ACL `purgers`.
   - `HTTP 400 Missing xkey-purge` albo błąd połączenia z `varnish`.
   - `The store revalidation failed`: sklep nie działa, ma zły `STORE_REVALIDATE_SECRET` albo `next dev` za długo kompiluje trasę (limit 30 s). Purge Varnisha poszedł jednak wcześniej, więc sam ten błąd nie tłumaczy starej ceny na listingu.
3. Kolejki w bazie:
   ```sql
   SELECT queue_name, count(*), min(created_at), min(available_at) FROM messenger_messages GROUP BY queue_name;
   ```
   - Wiersze w `outbox`, które nie znikają, oznaczają, że relay nie działa: worker stoi albo RabbitMQ jest niedostępny. Relay ponawia próby przez około 3 godziny.
   - Wiersze w `failed` oznaczają wyczerpane próby. Dla `events` to około 26 minut ponowień: po 1, 3, 9, 27, 81 i 243 s, potem co 300 s.
   - Skrót: `bin/console app:messaging:check` w `make -C apps/api shell` zwraca kod 1, gdy coś jest w `failed` albo kolejka bazy stoi. Szczegóły daje `bin/console messenger:failed:show`.
4. RabbitMQ: w panelu zarządzania sprawdź kolejkę `events`. Rosnąca liczba wiadomości bez konsumenta to znowu problem workera.
5. Nieaktualny kod workera: worker ma własny skompilowany kontener (`APP_CACHE_DIR`) i jest odtwarzany tylko przy `make up`. Jeśli zmieniałeś wiring handlerów albo kod Pricing bez `make up`, może działać na starej wersji.

## Krok 4. Gdy kafelek jest dobry, a sortowanie lub filtr ceny nie

Za to odpowiada indeks ES (`ReindexProductOnPriceChange`). `SearchIndexError` wysyła wiadomość od razu do `failed`, a niedostępność ES ponawia próby jak wyżej. Te same logi workera i to samo `failed`.

## Naprawa po znalezieniu przyczyny

To zmienia stan usług, więc dopiero po diagnozie:
- usuń przyczynę (sekret, worker, broker), potem `bin/console app:messaging:failed-retry` dla wiadomości z `failed`;
- awaryjnie `bin/console storefront:cache:purge-all` czyści cały katalog w Varnishu i rewaliduje sklep. Ukrywa objaw, ale nie naprawia ścieżki zdarzeń.

## Otwarte kwestie

- Nie sprawdziłem, czy kontener `store` ma `curl` albo `wget`. W razie braku zapytanie z kroku 2 wykonaj z kontenera `api` albo przez `node -e "fetch(...)"`.
- Kolumnę `variant_id` w `pricing_variant_price` przyjąłem z indeksu tabeli historii, bez sprawdzenia ostatniej migracji.
- Port Varnisha na hoście i sposób wejścia do psql zależą od lokalnego `.env` worktree.
