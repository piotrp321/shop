# INVOICING: plan implementacji

Dokument roboczy; usuwa go ostatni PR epiku. Specyfikacja: `spec.md` (decyzje D0–D14 przyjęte 2026-12-07).

Gałąź epiku `epic/invoicing` odchodzi od `develop`. PR-y idą do epiku, bez wymaganych checków. Epik wchodzi do
`develop` squashem po lokalnej weryfikacji całości.

Każdy PR ma:
- testy przed kodem domeny i aplikacji;
- `make check` i testy zmienianych aplikacji;
- eksport OpenAPI i `make api-client`, jeśli zmienia API;
- QA na stosie proporcjonalne do ryzyka.

Praca równoległa w repo:
- #684 magazyny: `epic/warehouses`, Inventory, generator;
- #772 import CSV: workery, `CsvDownload`, generator.

Punkty styku to `messenger.yaml` i workery oraz generator danych demo. Przed PR 3 i PR 7 sesja rebase'uje epik na
`develop` i sprawdza te pliki.

| PR | Zakres | Wymagania | Zależy od |
|---|---|---|---|
| 1 | **Configuration i „Ustawienia sklepu”.** Moduł `Configuration`, Deptrac, tabela i migracja z fikcyjnym sprzedawcą, kontrola sumy NIP jako klocek techniczny w Shared (value objecty NIP zostają własne dla contextu, `apps/api/CLAUDE.md`), agregat `ShopSettings`, `GET`/`PUT /api/v1/admin/shop-settings`, voter (`admin`), `openapi-admin.json` i klient panelu, ekran „Ustawienia sklepu” (menu, formularz, sekcje, skill `admin-patterns`). Zmiana `docs/vision.md` (D0). | C1 | — |
| 2 | **Dane do faktury w zamówieniu.** `BillingDetails` w Ordering Domain, pole `billingDetails` w obu endpointach złożenia, odcisk żądania, migracja, anonimizacja (P1 prywatności), karta zamówienia w panelu. Kasa sklepu (bez zapamiętywania), BFF. Wołający spoza klientów: `load/`, `e2e/`, `infra/k8s/smoke/`. | F1–F3 (bez wypełniania z konta), część F19 | PR 1 (kontrola sumy NIP) |
| 3 | **Zwrot częściowy.** `Order::returnOrder` z ilościami, kwota zwrotu, ograniczenie przyjęcia na stan, endpoint zwrotu, okno zwrotu w panelu, szczegóły zamówienia (panel i konto) ze zwróconymi ilościami. Sprawdzenie statystyk sprzedaży (`VIEW_SALES`) wobec zwrotu częściowego. Zmiana P1, P3, P4 w `order-management/spec.md`. | F8 | — |
| 4 | **Rdzeń Invoicing.** Moduł, Deptrac, zdarzenia integracyjne Ordering (`OrderPlaced`, `OrderShipped`, `OrderReturned`) i przejście e-maili na nie, `GetOrderForInvoice`, agregat `Invoice` (faktura, korekty, kwoty), numeracja z blokadami, automat wysyłki i zwrotu, korekta danych nabywcy (polecenie), `InvoiceIssued` w outboxie, zapamiętane dane do faktury (handler i `/api/v1/me/billing-details`), retencja w `order-expiry` (chart), `DbalInvoicingReset` i lista tabel resetu, klucze blokad w `apps/api/CLAUDE.md`. Konto w sklepie: formularz danych do faktury, wypełnianie kasy. Test współbieżności i pomiar W1. | F4–F7, F9, F10 (API), F19, F21, W1 | PR 1–3 |
| 5 | **PDF, e-mail, konto klienta.** Zależności `dompdf/dompdf` i `symfony/twig-bundle`, jeden szablon Twig, `InvoicePdf`, e-mail z załącznikiem (znacznik jednorazowej wysyłki wydzielony z Ordering do Shared, bez kopii), endpointy klienta z limitem, lista dokumentów w szczegółach zamówienia w sklepie. Pomiar W2 i rozmiaru obrazu API. | F11–F13, W2 | PR 4 |
| 6 | **KSeF.** XSD FA(3) i schematy MF w repo z lokalnymi importami, generator XML (`XMLWriter`), walidacja przed wysyłką, port `KsefGateway` i atrapa (numer z CRC-8, statusy, odrzucenia z ustawień), wiadomości `SubmitToKsef` i `CheckKsefStatus` na `scheduled`, stan KSeF w dokumencie, UPO na żądanie. | F17, F18 | PR 4 |
| 7 | **Panel.** `/api/v1/admin/invoices`: lista z kursorami, karta, PDF, XML, UPO, ponowna wysyłka, ponowienie KSeF, korekta danych nabywcy. Voter, `openapi-admin.json` i klient. Ekrany listy i karty, sekcja w karcie zamówienia, okna akcji. | F10 (panel), F14–F16 | PR 5, PR 6 |
| 8 | **Generator i seed.** Dokumenty dla wysłanych zamówień i korekty zwrotów: osobny krok SQL numeracji (`row_number()` pod blokadami serii), KSeF `off`, bez e-maili. Seed lokalny z każdym rodzajem korekty. Pomiar W4 (czas i dysk `medium`), `diskPeakGb` profili, test planów listy na danych w skali (W3). | F20, W3, W4 | PR 4 (PR 7 dla testu planów) |
| 9 | **Weryfikacja epiku.** E2E: kasa z innymi danymi do faktury → płatność → wysyłka w panelu → e-mail w Mailpit z PDF → pobranie w koncie → zwrot częściowy → korekta → status KSeF. QA na stosie (skill `qa`: równoległe wysyłki, zwroty i korekty, ponowienia z `failed`, retencja, uprawnienia). `verifier` (opus: pieniądze, współbieżność, dane osobowe). `/code-review` `high` na `develop...epic/invoicing`. Usunięcie `plan.md`. | wszystkie | PR 1–8 |

PR 1 i PR 3 są niezależne. PR 5 i PR 6 są niezależne (PDF i e-mail kontra XML i atrapa) i mogą iść równolegle
w osobnych worktree.

## Ryzyka do sprawdzenia w trakcie

- **Kolejność zdarzeń:** `OrderReturned` może być obsłużone przed `OrderShipped`. Test F9 obejmuje obie kolejności.
- **Zdarzenia integracyjne Ordering** dotykają routingu `notifications`. F21 i istniejące testy e-maili muszą
  przejść bez zmian treści.
- **Zwrot częściowy a Payment i statystyki:** kwota zwrotu przestaje być równa brutto zamówienia. PR 3 sprawdza przez
  `git grep` wszystkich czytelników kwoty zwrotu i statusu `returned`.
- **Dompdf i polskie znaki:** czcionka DejaVu z pakietu. Obraz API rośnie; PR 5 mierzy, o ile.
- **XSD FA(3)** importuje schematy MF z adresów `crd.gov.pl`. PR 6 zapisuje lokalne kopie i mapuje importy, a test
  sprawdza, że walidacja nie korzysta z sieci.
- **Dysk generatora:** szacunek około 11 GB przy `server` (spec, „Dane”). PR 8 mierzy go przed jakimkolwiek
  `generate` na serwerze.
