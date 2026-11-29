# Stara cena na listingu po zmianie w panelu: diagnoza krok po kroku

Niczego nie uruchamiałem i nie zmieniałem żadnych plików. Poniżej jest ścieżka diagnozy zbudowana z kodu i konfiguracji.
Zasada: najpierw ustalasz, na którym etapie łańcucha cena utknęła, a dopiero potem stawiasz hipotezę. Hipotezę
potwierdzasz zmianą jednego czynnika.

## Jak cena trafia na listing

1. Panel wysyła `PUT /api/v1/admin/variants/{variantId}/price` (`ChangePriceController`).
2. `DoctrineVariantPriceRepository::save` zapisuje cenę i w tej samej transakcji wkłada `VariantPriceChanged` do
   `outbox` (Doctrine, tabela `messenger_messages`).
3. Kontener `worker` (`messenger:consume outbox events`) przekazuje zdarzenie do RabbitMQ (`RelayDomainEventToBroker`)
   i konsumuje je z `events`. Robią to dwa niezależne handlery:
   - `InvalidateStorefrontOnPriceChange` robi `PURGE` tagu `product-<uuid>` w Varnishu, a potem woła
     `POST /api/revalidate` sklepu;
   - `ReindexProductOnPriceChange` przepisuje produkt w Elasticsearchu.
4. Listing (`/`, `/c/...`, `/szukaj`) to SSR bez ISR, a jego odczyty mają `cache: "no-store"`. Jedyny cache listy to
   Varnish (`API_CATALOG_URL=http://varnish`). Cenę na kafelku bierze z `GET /api/v1/product-offers`, który czyta ceny
   z bazy, a nie z indeksu. Odpowiedź ma `s-maxage=3600` i tagi `catalog` oraz `product-<id>`. Varnish trzyma ją więc
   do godziny, chyba że wcześniej przyjdzie purge. Indeks ES wpływa na filtry ceny i sortowanie (`/api/v1/products`,
   TTL 60 s), ale liczby na kafelku nie zmienia.

Skoro po kilku minutach widać starą cenę, to albo purge nie doszedł do Varnisha, albo nowa cena wcale nie jest tą,
którą pokazuje kafelek. Sprawdzaj w tej kolejności.

## Krok 0: czy ta cena w ogóle powinna być widoczna (najczęstszy fałszywy alarm)

- Kafelek pokazuje `fromGross`, czyli najniższą cenę spośród wariantów, które **można teraz kupić**, z „od”, gdy
  `hasPriceRange`. Jeśli zmieniony wariant nie jest najtańszy albo nie ma go na stanie, kafelek się nie zmieni,
  i to jest poprawne zachowanie. Porównaj z kartą produktu albo z odpowiedzią `product-offers` dla tego produktu
  (pole `variants[]`).
- Aktywna promocja na wariancie: kafelek pokazuje cenę promocyjną. Zmiana ceny bazowej może więc nie zmienić liczby
  na kafelku.
- Czy zapis w panelu się udał (2xx, a nie 409 `PriceModifiedConcurrently` ani 4xx walidacji) i czy dotyczył
  wariantu, który oglądasz? Jeśli w panelu (zakładka sieci) widzisz identyfikator `X-Correlation-ID` odpowiedzi PUT,
  zapisz go, bo przyda się w kroku 3.
- Tryb sklepu nie ma tu znaczenia: listing nie ma ISR także w `STORE_MODE=production`. Restart `store` tego nie
  naprawi.

## Krok 1: czy działa właściwy worker

```
make ps
```

Kontener `worker` musi być `running`/`healthy`, bo to on obsługuje i `outbox`, i `events`. Gdy go nie ma, zdarzenie
leży w `outbox` i nic się nie dzieje, choć w `failed` jest pusto (patrz „Objawy, które mylą”). Panel, ekran
„Stan systemu” (`/system`), pokazuje liczbę zdarzeń czekających w outboksie i stojące kolejki. Ten sam stan opisuje
`docker compose exec api bin/console app:messaging:check`.

Pułapka: jeśli przed chwilą zmieniałeś kod handlera albo cen, a worker nie był odtworzony, działa stary kod (proces
długotrwały). Wtedy uruchom ponownie `make up` z tym samym `STORE_MODE`.

## Krok 2: czy zdarzenie utknęło, ponawia się albo jest w `failed`

```
docker compose exec api bin/console messenger:failed:show --stats
docker compose exec api bin/console messenger:failed:show            # lista
docker compose exec api bin/console messenger:failed:show <id> -vv   # jedna wiadomość z wyjątkiem
```

- Puste `failed` nie wyklucza błędu. `events` ponawia przez około 26 minut (1, 3, 9, 27, 81, 243 s, potem
  4 × 300 s), więc „kilka minut” mieści się w oknie ponowień. Typowe przyczyny: Varnish albo sklep nie odpowiada
  na purge lub rewalidację (`StorefrontCacheFailure`), a dla indeksu ES jest niedostępny.
- `outbox` ponawia do około 3 godzin, ale zawodzi tylko wtedy, gdy RabbitMQ nie działa (sprawdź `rabbitmq` w `make ps`
  i konsolę zarządzania na `RABBITMQ_MANAGEMENT_PORT`, kolejka `events`).

## Krok 3: log workera dla tego jednego zapisu

Zdarzenie niesie `CorrelationIdStamp` z identyfikatorem żądania PUT, więc jeden `grep` pokaże zapis, relay, handlery
i ponowienia:

```
docker compose logs --no-log-prefix api worker | grep <correlation-id>
```

Bez identyfikatora przejrzyj `docker compose logs --tail=200 worker` pod kątem `VariantPriceChanged`,
`StorefrontCacheFailure`, „Varnish purge” lub „revalidate” i ponowień. Szukasz odpowiedzi na trzy pytania:
- czy jest wpis obsługi `InvalidateStorefrontOnPriceChange` bez błędu;
- czy purge Varnisha dostał 200 (VCL odpowiada „Purged N”). 401 lub 403 to brak `X-Purge-Token` albo nadawca spoza
  ACL `purgers` (`infra/varnish/default.vcl`), a 400 to pusty `xkey-purge`;
- czy `POST /api/revalidate` sklepu przeszedł. Listingu to nie dotyczy, ale błąd na tym kroku też ponawia całą
  wiadomość.

Uwaga na źródło zmiany. Handler celowo pomija zdarzenia ze źródłem `Seed` i `TaxReconciliation`, bo po nich
`make seed` i tak czyści cache. Jeśli cenę zmieniłeś inną drogą niż panel lub API (np. SQL-em, seedem, skryptem),
zdarzenia nie ma albo jest pomijane, więc cache trzyma starą odpowiedź do godziny (`s-maxage`).

## Krok 4: czy stara odpowiedź siedzi w Varnishu

Varnish nie ma portu na hoście, dostęp jest tylko przez sieć compose. Odpowiedź ma nagłówek `X-Cache: HIT/MISS`
i `Age` (nagłówek `xkey` jest usuwany z odpowiedzi). Zapytaj Varnish z wnętrza sieci o oferty tego produktu, np.
z kontenera `store` (o ile ma `curl`/`wget`; inaczej użyj kontenera, który je ma):

```
docker compose exec store wget -S -O- 'http://varnish/api/v1/product-offers?productId=<uuid>'
```

- `X-Cache: HIT` z dużym `Age` i starą ceną: purge nie doszedł, wróć do kroków 1–3.
- `MISS` lub świeża odpowiedź z nową ceną, a strona dalej pokazuje starą: to krok 0 (wariant nie jest „od”,
  promocja) albo cache przeglądarki lub stara karta. Zrób twarde odświeżenie strony.
- Stara cena także w odpowiedzi prosto z API (`/api/v1/product-offers` na `API_PORT`, z pominięciem Varnisha): zapis
  ceny nie przeszedł albo dotyczy innego wariantu. Sprawdź historię ceny w panelu
  (`GET /api/v1/admin/variants/{id}/price-history`).

## Krok 5: filtry i sortowanie po cenie (gdy problem dotyczy tylko ich)

Jeśli kafelek ma nową cenę, a filtr `priceMin`/`priceMax` albo sortowanie działają po staremu, problem jest
w indeksie: sprawdź `ReindexProductOnPriceChange` w logu workera i `failed`. Trwały błąd indeksu (`SearchIndexError`)
idzie do `failed` od razu. Rozjazd indeksu z bazą naprawia `catalog:reindex`. Sama lista `/api/v1/products` ma TTL
60 s, więc opóźnienie do minuty jest oczekiwane.

## Obejście i czego nie robić

- Odblokowanie (to nie diagnoza):
  `docker compose exec api bin/console storefront:cache:purge-all` czyści Varnish i sklep. Zrób to dopiero po
  ustaleniu przyczyny, bo inaczej zatrzesz dowód (HIT w Varnishu).
- Wiadomość z `failed` ponawiaj pojedynczo (`messenger:failed:retry <id>`) albo przez `app:messaging:failed-retry`.
  Masowe `messenger:failed:retry` bez id jest wyłączone.
- Nie czyść cudzych zasobów Dockera, nie osłabiaj testów i nie wypisuj wartości z `.env.local`
  (np. `VARNISH_PURGE_SECRET`) do notatek.

## Otwarte rzeczy

- Nie wiem, czy zmieniony wariant jest najtańszy lub dostępny ani czy ma promocję. Krok 0 rozstrzyga to w minutę,
  zacznij od niego.
- Jeśli okaże się, że purge wraca z błędem (np. 403 przez ACL `purgers` na tym stosie), to jest błąd do zgłoszenia
  z dowodem z kroku 3, a nie powód do zmiany VCL na ślepo. Poprawkę błędu zaczyna test, który go odtwarza (skill
  `testing`).
