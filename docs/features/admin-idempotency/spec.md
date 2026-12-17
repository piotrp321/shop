# Klucz idempotencji tworzenia w panelu

Utworzenie kodu rabatowego, promocji, produktu i metody dostawy w panelu (`/api/v1/admin`) wymaga nagłówka
`Idempotency-Key`. Zapis ponowiony po nieznanym wyniku (`docs/features/admin-design/spec.md`, „Nieznany wynik
zapisu”) tworzy obiekt najwyżej raz, także gdy pracownik zmienił pola formularza. Issue #907.

## Wymagania

1. `POST /api/v1/admin/discount-codes`, `/promotions`, `/products` i `/delivery-methods` wymagają `Idempotency-Key`
   (1–100 znaków `A-Z a-z 0-9 . _ : -`). Brak nagłówka albo zły format daje 400 z naruszeniem `Idempotency-Key`
   („Nagłówek Idempotency-Key jest wymagany.”, „Nieprawidłowy klucz żądania.”) i niczego nie tworzy. Błędy treści
   (422) są zgłaszane przed błędem nagłówka.
2. Pierwsze żądanie z kluczem tworzy obiekt (201). Powtórzenie z tym samym kluczem i tą samą treścią zwraca pierwszy
   obiekt w obecnym stanie (200), bez nowego obiektu, zdarzenia i wpisu dziennika zmian. Gdy pierwszy obiekt usunięto
   (promocja), powtórzenie daje 404 i niczego nie tworzy.
3. Ten sam klucz z inną treścią albo dla innej operacji to 409 `creation-key-reused` („Ten formularz został już
   zapisany z inną treścią. Nowy obiekt utwórz w nowym formularzu.”), bez danych ani identyfikatora pierwszego
   obiektu (zasada `apps/api/CLAUDE.md`, „API”) i bez nowego obiektu.
4. Klucz należy do pracownika (`sub`): ten sam klucz innego pracownika tworzy osobny obiekt.
5. Uprawnienie trasy jest sprawdzane przy każdym żądaniu, także przy powtórzeniu: pracownik, który je stracił,
   dostaje 403.
6. Zajęcie klucza, obiekt, wpis dziennika zmian i outbox zapisują się w jednej transakcji. Odmowa (422, 409, 503)
   wycofuje też klucz, więc poprawione żądanie z tym samym kluczem tworzy obiekt.
7. Równoległe żądania z jednym kluczem tworzą jeden obiekt: pozostałe czekają na wynik pierwszego i dostają 200 albo
   409 (inna treść); po jego odmowie jedno z nich tworzy obiekt.
8. Panel losuje klucz (`crypto.randomUUID()`) raz na otwarty formularz nowego obiektu i wysyła go z każdym zapisem
   tego formularza; nowy formularz to nowy klucz.

## Decyzje

- **Wariant A, jeden wspólny mechanizm** (akceptacja właściciela 2026-12-16): tabela `admin_creation_key`
  (`actor_id`, `idempotency_key`, odcisk treści, `resource_id`) i usługa `Shared\Infrastructure\Http\Idempotency\
  AdminCreations`, wołana przez cztery kontrolery. Istniejące mechanizmy (konta pracowników, zamówienia, płatności,
  przyjęcia i przesunięcia magazynowe) zostają bez zmian.
- **Zajęcie klucza `INSERT … ON CONFLICT DO NOTHING` przez DBAL** w transakcji, w której komenda `command.bus` działa
  na savepoincie: drugi `INSERT` czeka na zatwierdzenie albo wycofanie pierwszego, więc nie potrzeba blokady ani
  ponowień. Jawny wyjątek od persystencji przez rekordy (`apps/api/CLAUDE.md`); rekord
  `AdminCreationKeyRecord` tylko definiuje schemat.
- **Odcisk** to SHA-256 nazwy operacji i treści żądania po odczycie (klasa żądania jako JSON): spacje i kolejność pól
  najwyższego poziomu nie mają znaczenia, a każda inna różnica (kolejność kluczy w obiektach zagnieżdżonych, wielkość
  liter kodu, inna strefa tej samej chwili) jest inną treścią. Panel ponawia zapis z treścią zbudowaną tą samą funkcją,
  więc to wystarcza.
- **409 bez identyfikatora obiektu**: zasada API dla wszystkich kluczy idempotencji; panel pokazuje `detail`.
- **Powtórzenie wywołuje `AuditTrail::noChange()`**: zapis panelu obsłużony celowo bez wpisu dziennika.
- **Retencja**: wiersze kluczy nie są usuwane (jeden wiersz na utworzony obiekt, skala liczby obiektów panelu).

## Testy

- `tests/Functional/Shared/AdminCreationIdempotencyTest.php` (przez metody dostawy): wymagania 1–6.
- `tests/Integration/Shared/Concurrency/AdminCreationsConcurrencyTest.php`: wymaganie 7 (procesy równoległe).
- Testy endpointów kodów rabatowych, promocji i produktów: powtórzenie daje 200 z tym samym obiektem.
- Kontrakt wejścia: wiersze `IdempotencyKeyRows` czterech tras.
- Panel: zapisy jednego formularza nowego obiektu wysyłają ten sam klucz.
