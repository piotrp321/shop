# WISHLIST: ulubione produkty

Epik #1362. Zakres: `apps/api` (moduł `Customer`: lista ulubionych klienta; `Catalog`: dane kafelków po id),
`apps/store` (serce na kafelku i karcie produktu, strona „Ulubione”, scalenie po zalogowaniu), generator danych demo.
Zakres z issue jest zamknięty. Decyzje właściciela z 2026-12-12.

## Cel

Klient odkłada produkty na później i wraca do nich z osobnej strony.

## Poza zakresem

Elasticsearch (indeks zamrożony do testów wydajności), powiadomienia o cenie, współdzielenie listy, wiele list,
ulubione w panelu.

## Decyzje właściciela (2026-12-12)

| # | Decyzja |
|---|---|
| D1 | Tabela `customer_wishlist_item` (`customer_id`, `product_id`, `created_at`), unikalna para klient–produkt; bez osobnej tabeli listy. Moduł `Customer`. |
| D2 | Limit 500 produktów dla gościa i klienta, jedna stała w kodzie API (`Wishlist::LIMIT`) i jedna w sklepie. |
| D3 | API: pobranie listy, dodanie, usunięcie i scalenie. Ceny, promocje i dostępność liczy API. |
| D4 | Gość trzyma w `localStorage` wyłącznie id produktów. |
| D5 | Scalenie po zalogowaniu jednym żądaniem, bez duplikatów, z pierwszeństwem produktów zapisanych na koncie (po przekroczeniu limitu odpadają produkty gościa). `localStorage` czyszczony dopiero po sukcesie. |
| D6 | Stan „ulubione” wyłącznie po stronie klienta; lista id pobierana raz zbiorczo (`GET /api/v1/me/wishlist`), nie per kafelek. HTML katalogu i Varnish bez zmian. |
| D7 | Strona „Ulubione” dla gościa i klienta, z dodaniem do koszyka i usunięciem; dodanie do koszyka nie usuwa z ulubionych. |
| D8 | Wygląd: wzorzec Framo Megastore 1 (widoki wishlist, jeśli istnieją), także na 375 px; bez własnej stylistyki. |
| D9 | Generator demo: część klientów dostaje losowo 1–20 ulubionych z puli produktów, w istniejącym kroku `demo-data:addresses`; bez backfillu i osobnych komend. Krok najpierw usuwa ulubione produktów, których już nie ma (po regeneracji katalogu moduł Customer nie ma własnego resetu), więc klient bez ważnych ulubionych dostaje nową listę. |

## API

- `GET /api/v1/me/wishlist` → `{ productIds: [...] }` (najnowsze pierwsze). `PUT /api/v1/me/wishlist/{productId}`
  dodaje (idempotentnie, 409 `wishlist-limit-reached` po przekroczeniu 500), `DELETE` usuwa (idempotentnie),
  `POST /api/v1/me/wishlist/merge` z `{ productIds }` (do 500, UUID) scala. Każda odpowiedź to cała lista;
  `private, no-store`. Właścicielem jest `sub` tokenu, nigdy parametr.
- `GET /api/v1/product-tiles?productId=…` (publiczny, 1–48 id): dane kafelków (`ProductListItem`) z bazy, bez
  Elasticsearcha; produkt nieistniejący albo szkic jest pomijany. Cenę, dostępność i warianty daje istniejący
  `GET /api/v1/product-offers`.
- Scalenie pomija produkty nieistniejące i nieopublikowane (port `PublishedProducts`); `PUT` nie sprawdza produktu, bo
  strona `/ulubione` usuwa z listy to, czego nie znalazła (produkt usunięty po dodaniu), żeby pozycja nie zajmowała
  limitu ani licznika jako niewidoczna. Elementy puste, nie-UUID i obiekt zamiast listy w `merge` to 422.
- Dane osobowe: `customer:forget-deleted-accounts` usuwa też ulubione klientów z usuniętym kontem.

## Sklep

- Stan ulubionych trzyma jeden dostawca w przeglądarce: gość czyta `localStorage`, zalogowany klient pobiera listę
  z BFF; po zalogowaniu następuje scalenie. HTML stron katalogu nie zależy od sesji, serce hydratuje się po stronie klienta.
- Odmowa (limit, błąd zapisu) jest widoczna dla każdego przez kilka sekund (`Alert`) i czytana przez czytnik ekranu.
  Po błędzie zapisu sklep pokazuje listę z API, nie własne przywrócenie stanu sprzed kliknięcia; gdy API nie
  odpowiada, serca zostają, a ekran ma komunikat z przyciskiem „Spróbuj ponownie” (jedna próba na kliknięcie, bez
  pętli); strona `/ulubione` nie pokazuje wtedy pustej listy.
- Strona `/ulubione` jest dynamiczna i bez wpływu na cache katalogu; ładuje kafelki i oferty paczkami po 48 id.
