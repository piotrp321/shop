# ADMIN-TOOLS: notatki wewnętrzne zamówień

Issue: #586 (zawężenie 2026-12-06: punkty 1 i 4). Eksport CSV zamówień (punkt 4) i pozostałych list panelu:
`docs/features/csv-transfer/spec.md`. Zakres: `apps/api` (Ordering), `apps/admin`, `e2e`, ta specyfikacja.

## Notatki wewnętrzne zamówienia

Pracownik, który widzi zamówienia, dopisuje do zamówienia notatkę dla innych pracowników (np. „klient dzwonił,
prosi o dostawę po 16”). Notatki widać tylko w panelu, na osi czasu zamówienia razem ze zmianami statusu.

| # | Wymaganie | Sprawdza |
|---|---|---|
| N1 | `POST /api/v1/admin/orders/{orderId}/notes` z treścią `{"text": …}` dopisuje notatkę i odpowiada 201 zamówieniem (jak `GET /api/v1/admin/orders/{orderId}`). Dodaje każdy z `VIEW_ORDERS` (administrator, obsługa, magazyn); notatka zapisuje identyfikator i nazwę pracownika z tokena oraz chwilę dodania. | `AddOrderNoteEndpointTest`, `AdminRouteAccessTest` |
| N2 | Tekst: reguła tekstów (`Text`) z dozwolonymi znakami tabulatora i końca wiersza (`\t`, `\n`, `\r`; inne znaki sterujące i separatory U+2028/U+2029 dają 422 „Notatka zawiera niedozwolone znaki.”), brzegi przycięte, 1–2000 znaków po przycięciu; pusty albo bez widocznego znaku to 422 „Notatka jest wymagana.”. Brak klucza, zły typ: 422 z polskim naruszeniem przy `text`. | `OrderNoteTest`, `AddOrderNoteEndpointTest`, `OrderingTextRows` |
| N3 | Notatki tylko się dopisuje: nie ma edycji ani usuwania. Notatka jest poza agregatem `Order` (tabela `ordering_order_note`): jej dodanie nie zmienia wersji zamówienia, więc nie unieważnia widoku innego pracownika, który zmienia status. | `AddOrderNoteEndpointTest` |
| N4 | Najwyżej 500 notatek na zamówienie. Kolejna to 409 z typem `…/order-note-limit` i polskim `detail`, nic się nie zapisuje. Dwa równoczesne dopisania przy 499 dają jedną notatkę i jedno 409 (liczenie i zapis pod blokadą doradczą transakcji zamówienia). Nieznane zamówienie albo id spoza UUID: 404. | `AddOrderNoteEndpointTest`, `OrderNoteLimitConcurrencyTest` |
| N5 | Szczegóły zamówienia w panelu (`GET /api/v1/admin/orders/{orderId}` i odpowiedzi komend pracownika) mają `timeline`: zmiany statusu (`type: status`), przyjęcie zwrotu na stan (`type: restock`, pola `restock`, po zmianach statusu) i notatki (`type: note`) od najstarszych według jednej chwili wpisu, przy równej chwili zmiana albo przyjęcie przed notatką, a notatki w kolejności dodania. `history` i `restock` zostają bez zmian. | `GetBackofficeOrderEndpointTest`, `RestockReturnEndpointTest`, `BackofficeOrderTimelineTest` |
| N6 | Notatek nie ma w sklepie (zamówienie klienta i gościa), w e-mailach ani w eksporcie CSV. | `CustomerOrderEndpointTest` (kształt odpowiedzi), przegląd szablonów |
| N7 | Panel: oś czasu szczegółów zamówienia pokazuje `timeline` (notatka: kto, kiedy, tekst z zachowanymi końcami wierszy), pod nią formularz „Dodaj notatkę” (`textarea` z etykietą, licznik znaków, przycisk blokowany na czas żądania wspólnym mechanizmem formularzy). Notatka i zmiany zamówienia w szczegółach mają jedną blokadę zapisu widoku: w trakcie jednego żądania drugie nie wychodzi, więc starsza odpowiedź nie zastąpi nowszej osi czasu. Po zapisie pole jest puste, oś czasu z odpowiedzi, status „Notatka dodana.” w `aria-live`; błąd (422 przy polu, 409 i inne w regionie błędu) dostaje fokus. Szkic notatki jest chroniony przed opuszczeniem strony jak inne formularze. | `OrderNoteForm.test.ts`, `OrderTimeline.test.ts`, `useOrderDetail.test.ts`, `e2e/tests/order-notes.spec.ts` |

Notatka może zawierać dane osobowe wpisane przez pracownika. Retencja danych osobowych zamówień
(`docs/features/privacy/spec.md`, P1) zostawia historię zamówienia, także notatki zmian statusu; notatki wewnętrzne
traktuje tak samo (zostają).

### Zapis

`AddOrderNote` (command.bus) w jednej transakcji: port `OrderNotes` (`DoctrineOrderNotes`) bierze blokadę doradczą
notatek zamówienia (`pg_advisory_xact_lock(0x4F4E, crc32(id))`, jawny wyjątek z listy `apps/api/CLAUDE.md`), handler
sprawdza istnienie zamówienia (odczyt bez blokady wiersza), port liczy notatki zapytaniem przez ORM, `OrderNote::write`
(Domain) sprawdza tekst i limit, a port zapisuje rekord `OrderNoteRecord`. Blokada doradcza nie dotyka wiersza
zamówienia; czeka na siebie tylko sprawdzenie klucza obcego przy zapisie notatki (`FOR KEY SHARE`) i blokada wiersza
komendy pracownika (`FOR UPDATE`), na czas krótszej z transakcji, bez zakleszczenia (zmiana statusu nie bierze blokady
notatek). Klucz obcy do `ordering_order` bez `ON DELETE CASCADE`
(zamówień się nie usuwa), indeks `(order_id, created_at, id)` obsługuje odczyt osi czasu i liczenie.

Odczyt: szczegóły zamówienia (`BackofficeOrderResponder`, zapytanie `ListOrderNotes`) czytają notatki zamówienia jednym
zapytaniem po indeksie: najwyżej 500 wierszy po najwyżej 2000 znaków, czyli do 1 mln znaków (ok. 1 MB polskiego tekstu,
do 4 MB w najgorszym przypadku) w odpowiedzi.
