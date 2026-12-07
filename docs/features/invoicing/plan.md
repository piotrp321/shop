# INVOICING: plan implementacji

Dokument roboczy; usuwa go ostatni PR epiku. Specyfikacja: `spec.md`. Plan zakłada rekomendacje D0–D14; inna decyzja
zmienia wskazane kroki.

Epik `epic/invoicing` od `develop`; PR-y do epiku (bez wymaganych checków), epik wchodzi do `develop` squashem po
lokalnej weryfikacji całości. Kolejność jest zależnością: każdy PR korzysta z poprzedniego.

Praca równoległa w repo: #684 magazyny (`epic/warehouses`, Inventory i generator), #772 import CSV (porządkuje
workery i `CsvDownload`), #766 PROD-GUARDS. Punkty styku: `messenger.yaml` i workery (#772), generator danych demo
(#684, #772), `CsvDownload` (#772). Przed PR 2 i PR 4 sesja rebase'uje epik na `develop` i sprawdza te pliki.

| PR | Zakres | Wymagania | Zależy od |
|---|---|---|---|
| 1 | **Dane do faktury w zamówieniu (#1214 rozszerzone).** `InvoiceRequest` i `Nip` w Ordering Domain, pole `invoice` w obu endpointach złożenia, odcisk żądania, migracja (kolumny nullable na `ordering_order`), anonimizacja P1 obejmuje nowe pola, `GetOrderForInvoice` jeszcze nie. OpenAPI i klienci TS; kasa sklepu (F4), BFF, podsumowanie w koncie i u gościa, karta zamówienia w panelu. Wołający spoza klientów (`git grep` ścieżek złożenia: `load/`, `e2e/`, `infra/k8s/smoke/`). Zmiana `docs/vision.md` (D0) i `privacy/spec.md`. | F1–F4, część F20 | decyzje D0, D2, D12 |
| 2 | **Rdzeń Invoicing.** Moduł, Deptrac, zdarzenia integracyjne Ordering (`OrderShipped`, `OrderReturned`) i przejście e-maili na nie, `GetOrderForInvoice`, agregat `Invoice`, kwoty (D6), numeracja z blokadami (D4), automat wysyłki i zwrotu, `InvoiceIssued` w outboxie, handlery na kopii w `notifications` (`EventSubscriberTransportTest`), migracje i indeksy, `DbalInvoicingReset` i tabele w liście resetu `demo-data-lib.sh`, retencja dokumentów w `order-expiry` (chart: polecenie w Jobie), wpisy kluczy blokad i wyjątku retencji w `apps/api/CLAUDE.md`. Test współbieżności numeracji i pomiar W1. | F5–F9, F20, F22, W1 | PR 1 |
| 3 | **Generator i seed (D14).** Prośby o fakturę w zamówieniach (`CopyWriter`), osobny krok SQL numeracji faktur i korekt w jednym procesie (`row_number()` pod blokadami serii, przesunięcie o istniejące `max`), seed lokalny, `diskPeakGb` profili; pomiar W4 na `medium`. | F21, W3 (dane do testów planu), W4 | PR 2 |
| 4 | **PDF, e-mail, dostęp klienta.** Zależność `dompdf/dompdf` (D8, po zgodzie), szablon, `InvoicePdf`, e-mail z załącznikiem (wspólny mechanizm jednorazowej wysyłki: wydzielenie znacznika z dzierżawą z Ordering do Shared zamiast kopii), endpointy klienta i gościa z limitem, BFF i strony sklepu. Pomiar W2. | F10–F12, W2 | PR 2 |
| 5 | **Panel.** Endpointy `/api/v1/admin/invoices` (lista keyset, karta, PDF, ponowna wysyłka, wystawienie na żądanie, zmiana nabywcy, eksport CSV), voter, `openapi-admin.json` i klient; ekrany listy i karty, sekcja w karcie zamówienia, okna akcji (skill `admin-patterns`). Testy planu listy na danych z PR 3. | F13–F18, W3 | PR 3, PR 4 |
| 6 | **XML FA(3) (D9).** Generator XML (`XMLWriter`), schemat XSD FA(3) i importowane schematy w `apps/api/tests/Resources`, test walidacji, pobranie XML w panelu. | F19 | PR 5 |
| 7 | **Weryfikacja epiku.** E2E: kasa z fakturą firmową → płatność → wysyłka w panelu → e-mail w Mailpit z PDF → pobranie w koncie i u gościa → zwrot → korekta. QA na stosie (skill `qa`: równoległe wysyłki i zwroty, ponowienia z `failed`, retencja, uprawnienia), `verifier` (opus: pieniądze, współbieżność, dane osobowe), `/code-review` `high` na `develop...epic/invoicing`. Usunięcie `plan.md`. | wszystkie | PR 1–6 |

PR 3 i PR 4 są niezależne (różne pliki: `DemoData` kontra Invoicing UI i sklep) i mogą iść równolegle w osobnych
worktree.

## Ryzyka do sprawdzenia w trakcie

- **Kolejność zdarzeń i akcje panelu:** `OrderReturned` może być obsłużone przed `OrderShipped`, a F14 i F15
  mogą czytać status sprzed zwrotu; test F8 obejmuje te kolejności.
- **Zmiana zdarzeń Ordering na integracyjne** dotyka routingu `notifications`; F22 i istniejące testy e-maili muszą
  przejść bez zmian treści.
- **dompdf i polskie znaki:** czcionka DejaVu z pakietu; rozmiar obrazu API rośnie o pakiet i czcionki (sprawdzić
  w PR 4).
- **XSD FA(3)** importuje schematy dziedzinowe MF przez adresy `crd.gov.pl`; testy nie mogą pobierać ich z sieci,
  więc PR 6 zapisuje lokalne kopie i mapuje importy.
