# STAFF-PROFILE: profil pracownika, awatar i powiadomienia panelu

Decyzje właściciela D10–D12 (`docs/features/admin-shell/plan.md`) z doprecyzowaniami z 2026-12-13. Wygląd według Paces
Minimal (`docs/adr/ui-reference-templates.md`).

## Profil `/profile`

- Wejście z menu konta w topbarze („Profil”). Strona pokazuje awatar, imię i nazwisko, login, e-mail i role (tylko
  odczyt), zmianę hasła i ponowną konfigurację TOTP przez akcje Keycloaka (`kc_action=UPDATE_PASSWORD`,
  `kc_action=CONFIGURE_TOTP`) oraz wybór motywu (Jasny, Ciemny, Systemowy).
- Imię i nazwisko (`name`) i e-mail (`email`) pochodzą z claimów tokena `backoffice`, role Shop z `/me`. Topbar pokazuje
  imię i nazwisko, a bez niego login.

## Awatar

- Obowiązkowy: pracownik bez własnego zdjęcia ma awatar domyślny, graficzny (sylwetka w kółku, SVG panelu, bez pliku
  w Garage).
- Własne zdjęcie: `POST /api/v1/admin/profile/avatar` (multipart, każdy pracownik, także bez uprawnień, JPEG, PNG, WebP, AVIF, HEIC,
  do 10 MB i 50 MP). Klucz oryginału wynika z treści i trafia wprost do profilu właściciela tokena: żądanie nie niesie
  ani klucza, ani identyfikatora pracownika, więc nie da się ustawić cudzego awatara. `DELETE` przywraca domyślny.
- Przechowywanie: mechanizm zdjęć Catalog (te same kontrole i podpisane adresy imgproxy), ale osobna instancja
  magazynu z katalogiem `avatars/` w prywatnym buckecie. Rozmiar imgproxy `avatar` (kwadrat 96 i 192 px) przyjmuje
  tylko klucze `avatars/`, a zapis produktu tylko `originals/`, więc awatar nie trafi do produktu, a czyszczenie
  oryginałów produktów (reset katalogu) nie usuwa awatarów. Oryginałów awatarów nic nie usuwa.
- Tabela `backoffice_staff_profile` (`staff_id` = `sub`, `avatar_key`); wiersz powstaje przy pierwszej zmianie.

## Powiadomienia

- Zdarzenia: opinia trafia do moderacji (nowa albo zmieniona po moderacji; zmiana opinii wciąż czekającej nie jest
  nowym zdarzeniem), zgłoszenie zwrotu lub reklamacji, zwrot płatności do wykonania, koniec własnego eksportu,
  własny import czeka na zatwierdzenie, koniec własnego importu. Koniec to też porażka, odrzucenie pliku i anulowanie,
  niezależnie od tego, kto anulował (właściciel, administrator, porzucenie przez `transfers-purge`); typ mówi o wyniku
  (`export_finished`, `export_failed`, `export_cancelled`, `import_finished`, `import_finished_with_errors`,
  `import_failed`, `import_cancelled`), etykieta to nazwa pliku, moment `finished_at`. Klik prowadzi do listy zadań
  z filtrem statusu wyniku. Bez niskich stanów magazynowych.
- Zapis synchroniczny w transakcji zmiany: port `StaffAlerts` modułu (Review, Ordering, Payment) z adapterem
  wołającym port `StaffNotifications` Backoffice; eksport i import zapisują w transakcji zmiany statusu. Bez zdarzeń,
  konsumentów i transportów.
- Brak duplikatów: jeden wiersz na wystąpienie, unikalne `(type, subject_id, occurred_at)` z `ON CONFLICT DO
  NOTHING`; moment z dokładnością do mikrosekundy. Kolejne prawidłowe wystąpienie tego samego obiektu (opinia wraca
  do moderacji) ma inny moment, więc jest nowym powiadomieniem; dla opinii moment nadaje adapter zegarem z
  mikrosekundami, bo zegar Review ma pełne sekundy, a wysłanie, moderacja i zmiana mogą zmieścić się w jednej.
- Odbiorcy: powiadomienie grupowe nie przechowuje ról. Widzi je pracownik z uprawnieniem do działania na obiekcie
  (`review_pending` → `catalog.reviews.moderate`, `return_request_submitted` → `returns.decide`,
  `refund_required` → `finance.refunds.manage`); zmiana dostępu działa od razu. Powiadomienie własne
  (`recipient_staff_id`) widzi tylko odbiorca, także po zmianie swojego dostępu. Ten sam filtr obowiązuje listę i licznik.
- Przeczytanie: jeden znacznik na pracownika w `backoffice_notification_read_mark`, bez wiersza na powiadomienie.
  Znacznik to migawka (`pg_current_snapshot()`) instrukcji „Oznacz wszystkie”, a powiadomienie zapisuje identyfikator
  swojej transakcji. Przeczytane jest powiadomienie, którego transakcja była zatwierdzona przed migawką. Ani moment,
  ani UUIDv7, ani kolejność identyfikatorów transakcji nie są kolejnością zatwierdzeń: powiadomienie zatwierdzone po
  „Oznacz wszystkie” zostaje nieprzeczytane. Bez blokad zapisu powiadomień.
- Znacznik się nie cofa: „Oznacz wszystkie” jednego pracownika biorą kolejno blokadę doradczą transakcji
  (`pg_advisory_xact_lock` na skrócie identyfikatora pracownika), a migawkę pobiera następna instrukcja, już pod
  blokadą, przy READ COMMITTED. Drugie oznaczenie widzi więc pierwsze zatwierdzone i ma późniejszą migawkę.
  Porównanie samych migawek nie wystarcza: dwie z tym samym `xmax` mogą mieć różne listy trwających transakcji.
  Blokada dotyczy tylko oznaczeń tego pracownika; zapis powiadomień i oznaczenia innych na nią nie czekają.
- Znacznik obejmuje wszystko zatwierdzone przed nim, także typy zyskane później przez zmianę dostępu.
- Kliknięcie powiadomienia tylko prowadzi do jego ekranu; API nie ma oznaczania pojedynczego powiadomienia.
- Licznik czyta przedział indeksu od najstarszej transakcji, której znacznik może nie obejmować (`xmin` migawki),
  z limitem 100 („99+”). Długa transakcja trwająca w czasie „Oznacz wszystkie” wydłuża ten przedział, nie zmienia
  wyniku. Pomiar modelu z wierszem na powiadomienie, który ten zastąpił: `docs/reports/staff-notifications-bench-2026-12-13.md`.
- Wariant z outboxem odrzucony: kolejność wierszy outboxa też nie jest kolejnością zatwierdzeń, a numer nadany po
  zatwierdzeniu wymagałby konsumenta i zdarzeń, których model nie ma.
- Retencja 30 dni: odczyty pokazują ostatnie 30 dni, nocny CronJob `transfers-purge` (`backoffice:transfers:purge`)
  usuwa starsze niż 31 dni (dzień zapasu ponad to, co pokazują odczyty). Znacznik zostaje: to jeden wiersz na
  pracownika.
- Panel: dzwonek z licznikiem (powyżej 99 „99+”), lista 10 ostatnich, „Oznacz wszystkie jako przeczytane”, strona
  `/notifications` (20 na stronę, „Pokaż starsze” z kursorem). Licznik odpytywany co 60 s tylko przy widocznej karcie (`visibilitychange`), bez
  WebSocketów. Stan przeczytania podaje wyłącznie API (pole `read`), panel niczego nie oznacza
  lokalnie. Po udanym „Oznacz wszystkie” store Pinia pyta ponownie o licznik i listę dzwonka, a strona `/notifications`
  wczytuje się od pierwszej strony. Odpowiedź licznika albo listy, która wyszła przed nowszym zapytaniem albo
  oznaczeniem, jest pomijana.
  Lista bez filtrów, więc bez eksportu CSV (`ExportDefinitionsCompletenessTest`).

## API

`GET /api/v1/admin/me` (z `name`, `email`, `avatar`), `POST|DELETE /api/v1/admin/profile/avatar`,
`GET /api/v1/admin/notifications` (`limit`, `before`), `GET /api/v1/admin/notifications/unread`,
`POST /api/v1/admin/notifications/{id}/read`, `POST /api/v1/admin/notifications/read-all`.
