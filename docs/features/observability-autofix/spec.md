# OBSERVABILITY-AUTOFIX: błędy z Sentry i alerty Grafany jako zgłoszenia i poprawki agenta

**Cel:** błąd aplikacji zgłoszony w Sentry albo alert Grafany staje się zgłoszeniem w GitHubie bez udziału właściciela,
a błąd API potwierdzony w logach dostaje sesję Claude Code w chmurze, która go odtwarza, naprawia i otwiera PR do
`develop`. Merge zostaje u właściciela. Po wydaniu poprawki błąd jest zamykany w Sentry, a jego powrót otwiera
zgłoszenie ponownie.

**Stan:** zaimplementowane i wydane na `main`, w demo wyłączone: zmienna `AUTOFIX_MODE` nie jest ustawiona, więc job
kolektora jest pomijany, a środowiska `autofix` z tokenami i etykiety `autofix` nie założono
(`infra/k8s/README.md`, sekcja 10, krok 8). Logikę kolektora sprawdzają testy z atrapami
(`tools/autofix/test_collector.py`); kryterium 12 i pierwszy przebieg z prawdziwymi źródłami nie były wykonane.
Włączenie: sekcja „Wdrażanie” od kroku 2.

## Decyzje właściciela (2026-12-19)

- W1. Zbieranie robi skrypt bez modelu w GitHub Actions co 30 minut, naprawę sesja Claude Code w chmurze; kolejką jest
  GitHub Issue.
- W2. Uruchomienia są idempotentne: wyścig sesji rozstrzyga atomowa rezerwacja gałęzi na początku pracy, wywołanie
  o nieznanym wyniku nie jest ponawiane na ślepo, a wyzwalacz niesie numer issue i próby, więc sesja nieaktualnej
  próby kończy bez zmian; limity obejmują każde wywołanie i każdą aktywną sesję (sekcja „Idempotencja”).
- W3. Nieudaną naprawę właściciel może ponowić ręcznie mimo gałęzi z poprzedniej próby; rozróżniane są sesja aktywna,
  nieudana próba i istniejący PR.
- W4. Błąd w Sentry jest zamykany dopiero po wdrożeniu wydania z poprawką i nigdy wtedy, gdy wystąpił już na takim
  wydaniu, także jeśli później przyszło zdarzenie ze starszego wydania; powiązanie issue z PR jest zapisane (sekcja
  „Zamykanie i weryfikacja”).
- W5. Alert Grafany rozpoznaje się po jego fingerprincie; alert krótszy niż odstęp przebiegów kolektora może zostać
  pominięty i jest to przyjęte.
- W6. Dane przekazywane agentowi rozszerza się tylko wtedy, gdy rzeczywiste próby pokażą, że obecne nie wystarczają
  do odtworzenia błędu.
- W7. Tylko istniejące mechanizmy: bez nowych usług, przekaźników, baz stanu i płatnych planów; bez rozbudowy
  uprawnień agenta.
- W8. Implementację poprzedza PoC potwierdzający wykonalność.
- W9. Sesja naprawcza działa w osobnym środowisku chmurowym `autofix` z pełnym dostępem do sieci, bez sekretów
  i konektorów konta: ograniczona lista hostów nie pozwala zbudować stosu API (sekcja „PoC”, P5).

## Przepływ

1. **Kolektor** (`.github/workflows/autofix.yml`: `schedule` co 30 minut i `workflow_dispatch`; jeden job w środowisku
   `autofix`) uruchamia `tools/autofix/collector.py` (Python, biblioteka standardowa, `gh api`). Czyta nierozwiązane
   błędy Sentry środowiska `demo` z projektów `api`, `store`, `admin` oraz aktywne alerty Grafany z reguł repozytorium
   (grupy `shop-cluster` i `shop-orders`; alerty automatyczne Grafany pomija).
2. **Oczyszczenie.** Z każdego źródła kolektor buduje rekord wyłącznie z pól strukturalnych (sekcja „Rekord”); tekst
   zdarzenia do niego nie trafia.
3. **Zgłoszenie.** Jedno źródło to jedno issue na zawsze (etykiety `bug`, `agent`, `autofix`), zakładane tokenem
   `GITHUB_TOKEN`, z rekordem w treści i linkiem do źródła. Kluczem źródła jest identyfikator błędu Sentry albo
   fingerprint alertu Grafany.
4. **Kwalifikacja do naprawy automatycznej:** projekt `api`, poziom `error` albo `fatal`, co najmniej 3 zdarzenia
   w 7 dni, ostatnie zdarzenie na wdrożonym wydaniu i potwierdzenie w Loki: linia JSON przestrzeni `shop` z polem
   `"correlation_id"` równym tagowi zdarzenia i, gdy zdarzenie ma wyjątek, z klasą wyjątku (`"class"`) równą jego
   typowi. Sam identyfikator niczego nie dowodzi: klient dostaje go w `X-Correlation-ID`, a linie żądań zapisują URI
   i nagłówki wybrane przez klienta. Pozostałe zgłoszenia (przeglądarka sklepu i panelu, serwer sklepu, alerty Grafany, błąd niepotwierdzony)
   czekają na właściciela: uruchamia je `workflow_dispatch` z numerem issue.
5. **Uruchomienie.** Kolektor zapisuje w issue numer próby i czas wywołania, potem woła wyzwalacz API jednej routine
   Claude Code („autofix”) z dwiema liczbami: numerem issue i numerem próby.
6. **Sesja naprawcza** (skill `autofix`) pobiera rekord przez bramkę (`github_trust.py autofix <nr>`), sprawdza, że
   przekazany numer próby jest bieżącą próbą zapisaną w issue (inaczej kończy bez zmian), i zaczyna od rezerwacji
   gałęzi `claude/autofix-<nr>-<próba>` (sekcja „Idempotencja”). Dalej: test odtwarzający błąd na
   najniższym poziomie, poprawka, celowane testy i `check` zmienianej aplikacji, jeden niezależny przegląd, PR
   `--base develop` (gotowy, więc biegnie `quick`) z `Closes #<nr>` w komunikacie commita, potem czeka na zielony
   `quick`. Bez odtworzenia nie otwiera PR: zostawia diagnozę w komentarzu i etykietę `needs-info`. Nie merguje, nie
   promuje i nie dotyka serwera, także w oknie nocnym.
7. **Właściciel** przegląda i merguje PR jak każdy inny.

## Rekord

Rekord to jedyna postać, w jakiej dane ze źródeł docierają do issue i do agenta. Pola: źródło, identyfikator i krótki
identyfikator, projekt, poziom, liczba zdarzeń, pierwsze i ostatnie wystąpienie, wydanie, typ wyjątku, do 20 ramek
stosu z kodu aplikacji (ścieżka, funkcja, linia), `correlation_id`, wynik potwierdzenia w Loki; dla alertu Grafany
fingerprint, nazwa reguły, etykiety z listy dozwolonych, czas odpalenia i ustąpienia oraz liczba odpaleń. Każde pole
ma wzorzec (liczba, data, UUID, SHA, zbiór dozwolonych znaków i długość); pole niezgodne jest pomijane. Wzorzec nie
wystarcza dla nazw, bo przepuszcza zdanie zapisane identyfikatorami, więc nazwy muszą mieć oparcie w repozytorium:
ścieżka ramki jest istniejącym plikiem kodu w katalogach kodu projektu (`apps/api/src`, `apps/store/src`,
`apps/store/app`, `apps/admin/src`; `.php`, `.ts`, `.tsx`, `.js`, `.jsx`, `.mjs`, `.cjs`, `.vue`), który nie jest
testem; funkcja ramki składa się wyłącznie z nazw zadeklarowanych w tym pliku (przestrzeń nazw, klasa, funkcja,
metoda, stała, zmienna; poza `closure` i `anonymous`, które dodaje środowisko uruchomieniowe), a typ wyjątku zostaje
tylko z potwierdzeniem w Loki, jako typ wbudowany PHP albo JavaScriptu albo gdy każdy jego identyfikator jest
zadeklarowany w pliku którejś ramki. Reszta słów pliku (komentarze, napisy, teksty interfejsu, wywołania) może być
prozą, więc nie daje oparcia. Komunikat wyjątku, breadcrumbs, tagi, dane żądania i użytkownika nie
przechodzą nigdy.

Rekord leży w treści issue jako tabela i jako blok maszynowy razem ze stanem kolektora: bieżący numer próby, czasy
wszystkich wywołań wyzwalacza z numerem próby, adres sesji, numer PR, wydanie zamknięcia w Sentry. Treść issue należy do kolektora, a jej autorem jest
`github-actions[bot]`.

Nowe pole dochodzi do rekordu tylko decyzją właściciela, na podstawie zgłoszeń z `needs-info`, w których sesja
nazwała brakującą informację (W6); każde ma własny wzorzec.

## Idempotencja

Wyzwalacz API nie ma klucza idempotencji (każde wywołanie zaczyna nową sesję) i nie daje odczytu stanu sesji, więc
o tym, co się zdarzyło, świadczy wyłącznie GitHub: issue, gałąź i PR.

- **Jeden przebieg kolektora naraz:** `concurrency` workflowu bez anulowania; ręczne uruchomienie jest w tej samej
  grupie.
- **Bez okna czasowego i bez własnego stanu:** przebieg czyta wszystkie nierozwiązane błędy i aktywne alerty, a jedynym
  stanem są issues z etykietą `autofix` (lista REST ze stanem `all`, nie wyszukiwarka, bo ta bywa opóźniona).
  Powtórzony, spóźniony albo pominięty przebieg daje ten sam wynik.
- **Rezerwacja gałęzi.** Pierwszą czynnością sesji jest pusty commit na czubku `develop` z identyfikatorem sesji
  w komunikacie, wypchnięty jako `claude/autofix-<nr>-<próba>` z warunkiem, że gałąź nie istnieje (`git push
  --force-with-lease=<ref>: origin <sha>:<ref>`). Commit musi być własny dla sesji: wypchnięcie commita, który gałąź już
  wskazuje, kończy się „Everything up-to-date” bez sprawdzenia warunku; tworzenia refa przez API proxy sesji w chmurze
  nie przepuszcza. GitHub aktualizuje ref atomowo: druga sesja tej samej próby dostaje odmowę i kończy bez zmian.
- **Gałąź jest potwierdzeniem uruchomienia.** Kolektor zapisuje próbę i czas przed wywołaniem wyzwalacza, a odpowiedzi
  nie traktuje jako dowodu. W następnych przebiegach patrzy na gałąź próby: jest, więc sesja wystartowała; nie ma jej
  30 minut po wywołaniu, więc wywołuje wyzwalacz jeszcze raz dla tej samej próby. Po drugim braku gałęzi zgłoszenie
  dostaje `needs-info` i czeka na właściciela.
- **Stany próby** wynikają z GitHuba przy każdym przebiegu:

  | Stan | Rozpoznanie | Co robi kolektor |
  |---|---|---|
  | ma PR | PR z gałęzi bieżącej próby: otwarty albo zmergowany bez zapisanego powrotu błędu | zapisuje numer PR; nic nie uruchamia |
  | sesja aktywna | gałąź bieżącej próby bez PR, młodsza niż 6 godzin, bez `needs-info` | nic |
  | nieudana próba | każdy inny stan po wywołaniu: gałąź bez PR z `needs-info` od sesji albo starsza niż 6 godzin; brak gałęzi po dwóch wywołaniach; PR zamknięty bez merge'a; PR zmergowany, po którym błąd wrócił („Zamykanie i weryfikacja”, kroki 3 i 5) | ustawia `needs-info`; czeka na właściciela |

- **Ponowienie ręczne** (`workflow_dispatch` z numerem issue) działa tylko dla nieudanej próby albo zgłoszenia nigdy
  nieuruchomionego: zwiększa numer próby, więc nowa sesja rezerwuje nową gałąź, a stara nie przeszkadza. Przy aktywnej
  sesji albo stanie „ma PR” kolektor odmawia z komunikatem w podsumowaniu przebiegu. Gałęzie nieudanych prób usuwa
  właściciel (proxy sesji odrzuca usunięcie gałęzi).
- **Sesja pracuje tylko na bieżącej próbie:** numer próby z wyzwalacza musi być równy bieżącej próbie zapisanej
  w issue. Sesja próby nieaktualnej (spóźnione wywołanie po ręcznym ponowieniu) albo zgłoszenia bez zapisanej próby
  (czekającego na właściciela) kończy bez zmian, więc samo wywołanie wyzwalacza nie zastępuje kwalifikacji ani decyzji
  właściciela.
- **Limity liczone ze stanu, nie z liczników,** dla każdego wywołania wyzwalacza, także ponownego i ręcznego; odmowa
  trafia do podsumowania przebiegu:
  - najwyżej 3 wywołania w ostatnich 24 godzinach, liczone z czasów wywołań zapisanych w issues;
  - najwyżej 3 naprawy naraz: otwarte PR-y autofix plus sesje aktywne, czyli próby wywołane bez PR, których gałąź
    jest w stanie „sesja aktywna” albo której jeszcze nie ma i nie minęło 30 minut od wywołania;
  - jedna automatyczna próba na błąd; kolejne tylko z `workflow_dispatch`.
- **Zamknięcie w Sentry** jest ustawieniem stanu (ponowne daje ten sam stan), a treść issue jest wyliczana ze stanu.
  Komentarz o regresji poprzedza zapis w issue, więc po przerwaniu może się powtórzyć; to jedyny dopuszczony duplikat.
- **Wyłącznik:** zmienna repozytorium `AUTOFIX_MODE`: `off` (job pominięty), `issues` (zgłoszenia bez uruchamiania
  sesji), `fix`.

## Zamykanie i weryfikacja

Wydanie w Sentry to SHA commita `main` (`SENTRY_RELEASE`, tag obrazów), a zmiana trafia na `main` jako commit merge'a
PR do `develop` (squash albo merge commit) wewnątrz merge commita promocji.

1. **GitHub:** `Closes #<nr>` z komunikatu commita zamyka issue przy promocji do `main`, czyli przy wdrożeniu
   (`docs/features/ci/spec.md`, D7).
2. **Czy poprawka jest wdrożona:** dla issue ze zmergowanym PR (numer zapisany w issue) kolektor bierze commit merge'a
   tego PR i wdrożone wydanie (ostatnie wdrożenie środowiska `production` ze statusem `success` w API wdrożeń
   GitHuba) i porównuje je (`compare/<commit>...<wydanie>`: `ahead` albo `identical` oznacza, że wydanie zawiera
   poprawkę). Dopóki nie zawiera, kolektor nic nie robi.
3. **Czy błąd nie wrócił:** przed zamknięciem kolektor pobiera wydania zdarzeń błędu (wartości tagu `release`
   z liczbą zdarzeń, jedno żądanie niezależnie od liczby zdarzeń) i każde porównuje jak w kroku 2. Wydanie z poprawką
   powstało po merge'u PR, więc każde zdarzenie na nim jest późniejsze i okno czasowe nie jest potrzebne. Rozstrzyga obecność zdarzenia na wydaniu z poprawką, nie
   ostatnie zdarzenie ani kolejność: późniejsze zdarzenie ze starszego wydania (pod sprzed wdrożenia, karta przeglądarki
   ze starym kodem) nie przesłania regresji. Takie zdarzenie oznacza, że poprawka nie zadziałała: błąd zostaje otwarty
   w Sentry, issue jest otwierane ponownie z komentarzem (wydanie, liczba zdarzeń) i etykietą `needs-info`.
4. **Zamknięcie:** bez takiego zdarzenia kolektor ustawia błąd w Sentry jako rozwiązany w wdrożonym wydaniu
   i zapisuje je w issue. Wydanie bez zdarzeń w projekcie jest Sentry nieznane (`release_not_found`): kolektor
   najpierw je zakłada w tym projekcie (wersja = SHA), co przy istniejącym wydaniu niczego nie zmienia.
5. **Po zamknięciu:** błąd znów nierozwiązany w Sentry kolektor sprawdza jak w kroku 3. Zdarzenie na wydaniu
   z poprawką to regresja (krok 3; drugiej sesji kolektor sam nie uruchamia). Bez takiego zdarzenia (Sentry otworzył
   błąd po zdarzeniu ze starszego wydania) kolektor ponownie ustawia go jako rozwiązany w tym samym wydaniu, bez
   komentarza.
6. **Zamknięcia ręczne:** issue zamknięte przez właściciela bez PR zostaje zamknięte (rekord istnieje, więc nie powstaje
   drugi raz); błąd rozwiązany w Sentry ręcznie zamyka otwarte issue bez uruchomionej sesji.

Odrzucone: zamykanie słowem `Fixes <ID>` przez integrację Sentry z GitHubem. Wymaga instalacji integracji i wiązania
commitów z wydaniami w `deploy.yml`, a przy squashu powiązanie bywa gubione; kolektor zna parę błąd–commit wprost.

## Alerty Grafany

- **Klucz:** fingerprint instancji alertu (skrót z jej etykiet). Zmiana etykiet reguły daje nowy fingerprint, więc
  jednorazowo nowe issue.
- **Odpalenie:** aktywny alert bez issue zakłada issue; sesji kolektor nie uruchamia (krok 4 przepływu).
- **Ustąpienie:** kolektor zapisuje czas ustąpienia w treści issue; issue zostaje otwarte do decyzji właściciela.
- **Ponowne odpalenie:** zwiększa liczbę odpaleń w treści; zamknięte issue jest otwierane ponownie. Zmiany stanu
  alertu nie dodają komentarzy, więc alert migający nie zaśmieca zgłoszenia.
- **Granica:** kolektor widzi tylko alerty aktywne w chwili przebiegu. Alert, który odpalił i ustąpił między
  przebiegami, nie dostaje issue (W5); powiadomienie e-mail z Grafany działa niezależnie i go nie pomija.

## Bezpieczeństwo

- **Treść telemetrii jest niezaufana.** DSN-y są jawne, więc każdy może wysłać do Sentry zdarzenie o dowolnej treści,
  a prawdziwy komunikat wyjątku też niesie dane z żądania. Chroni rekord (skrypt, nie prompt): nazwy przechodzą
  tylko z oparciem w repozytorium albo w Loki, więc do issue i sesji trafiają wyłącznie nazwy zadeklarowane w kodzie
  aplikacji, bez prozy z komentarzy, napisów i testów.
  Potwierdzenie w Loki wiąże pole `correlation_id` i klasę wyjątku linii JSON API: w linii JSON `"klucz":"` występuje
  tylko jako jej struktura, bo cudzysłów w wartości jest poprzedzony `\`. Zdarzenie bez wyjątku z prawdziwym
  identyfikatorem żądania nadal się kwalifikuje, ale nie niesie tekstu napastnika, a koszt ograniczają limity.
- **Jedna bramka treści z GitHuba.** `github_trust.py` dostaje podkomendę `autofix <nr>`: przez REST (`gh api`, bo
  sesja w chmurze nie ma GraphQL) czyta issue z etykietą `autofix` autora `github-actions[bot]` i zwraca wyłącznie
  rekord po ponownej walidacji wzorców. Wyzwalacz niesie tylko dwie liczby (issue i próba), więc wyciek jego tokenu
  pozwala najwyżej wywołać sesję dla istniejącego zgłoszenia: ta kończy się na próbie innej niż bieżąca, na braku
  zapisanej próby albo na rezerwacji zajętej gałęzi.
- **Sekrety:** `SENTRY_AUTOFIX_TOKEN` (integracja wewnętrzna Sentry `shop-autofix`: Issue & Event zapis, Release zapis,
  Project odczyt), `GRAFANA_AUTOFIX_TOKEN` (konto serwisowe Viewer)
  i `AUTOFIX_ROUTINE_TOKEN` są sekretami środowiska `autofix` z polityką „tylko `main`” (R5; wpis
  w `MAIN_ONLY_ENVIRONMENTS` i w runbooku); adres wyzwalacza jest zmienną `AUTOFIX_ROUTINE_URL` tego środowiska
  (kolektor przyjmuje tylko adres wyzwalacza routine w `api.anthropic.com`). Sesja naprawcza nie ma dostępu do Sentry ani Grafany, a jej środowisko
  w chmurze nie ma żadnych własnych sekretów ani konektorów konta (routine domyślnie je dołącza).
  Kolektor nie wypisuje do logu treści ze źródeł.
- **Tożsamość sesji** w chmurze to konto właściciela (`piotrp321`), które może mergować PR z pominięciem rulesetów
  `develop-merge` i `main-merge` (P7): zakaz merge'a i obchodzenia checków jest zasadą (`CLAUDE.md`), jak dla każdej
  sesji, a nie blokadą techniczną (luka w `docs/adr/agent-security.md`).
- **Środowisko `autofix`** (W9): pełna sieć, bez skryptu startowego środowiska i bez zmiennych z sekretami; routine
  `autofix` ma tylko repozytorium `piotrp321/shop` i to środowisko. Stos stawia skrypt skilla
  (`.claude/skills/autofix/session-start.sh`): uruchamia `dockerd`, a ponieważ bramka sieciowa kontenerów podpisuje TLS
  własnym CA i odrzuca HTTP/1.0, buduje lokalne kopie przypiętych obrazów bazowych z CA sesji (także w magazynie Javy)
  i PEAR na HTTP/1.1 oraz podstawia je przez `additional_contexts` w pliku compose spoza repozytorium. Obrazów
  zbudowanych w sesji się nie publikuje.
- PR autofix nie zmienia `.github/`, `.claude/`, `tools/` ani `infra/k8s/`; taka potrzeba kończy się diagnozą w issue.
- Alert krytyczny dalej idzie e-mailem z Grafany; ten przepływ niczego w powiadomieniach nie zastępuje.

## Zakres zmian

`tools/autofix/` (kolektor i testy z atrapami `gh`, Sentry, Grafany i wyzwalacza), `.github/workflows/autofix.yml`,
`tools/agent-security/github_trust.py` (podkomenda `autofix`), `.claude/skills/autofix/`,
`infra/k8s/tests/test_deploy_workflow.py`, `infra/k8s/README.md` (tokeny, środowisko, routine, wyłącznik),
`docs/adr/agent-security.md`, `docs/adr/agentic-software-house.md`, `docs/adr/observability.md`,
`docs/features/sentry/spec.md`, `docs/features/agent-security/spec.md`, skill `debugging`, `CLAUDE.md`.

Poza zakresem: reakcja w czasie rzeczywistym (webhooki), Sentry Seer, diagnoza alertów z logów przez agenta, błędy
bez naszego kodu (Keycloak, Varnish), automatyczny merge.

## PoC

Potwierdzone 2026-12-19 (P1–P3 w sesji przeglądarki właściciela, bez nowych tokenów):

| Założenie | Wynik |
|---|---|
| Wydanie Sentry to SHA `main` | `deploy.yml` buduje obrazy z `github.sha` i podaje je jako `SENTRY_RELEASE` |
| Wdrożone wydanie da się ustalić bez serwera | API wdrożeń: `production`, `aea983881a`, `success` (job czeka na `/health` z tym SHA) |
| Merge do `develop`, promocja i wdrożenie dają rozstrzygalne „wydanie zawiera poprawkę” | sześć ostatnich wypromowanych PR-ów (cztery squashe, dwa merge commity) daje `ahead` wobec wdrożonego wydania; niewypromowany PR 1535 daje `diverged` |
| Issue zamyka się przy wydaniu | CI D7; komunikaty commitów trafiają do treści squasha (9 użyć `Closes`/`Fixes` w 200 commitach) |
| Testy narzędzi i zakres CI | `script-tests.sh` znajduje `tools/*/test_*.py`; zmiana workflowu uruchamia `make -C infra/k8s check` |
| Issue bota jest niezaufane dla obecnej bramki | `github_trust.py` odrzuca loginy `[bot]`; podkomendy `issue` używają GraphQL |
| Wyzwalacz nie ma klucza idempotencji ani odczytu stanu sesji | dokumentacja routines: każde wywołanie „starts a new session”, odpowiedź niesie tylko adres sesji |
| P1. API Sentry na planie Developer | plan Developer ma integracje wewnętrzne z wybranymi uprawnieniami (jest już `shop-oncall-read`); API daje listę błędów i ostatnie zdarzenie z wydaniem, tagiem `correlation_id` (UUID) i ramkami `inApp` ze ścieżkami `/src/...`; nie każdy błąd ma `correlation_id` (API-F nie ma) |
| P2. Wydania i regresja w Sentry | testowy błąd w środowisku `poc-autofix`: lista zdarzeń błędu podaje wydanie każdego, także w przedziale czasu; po rozwiązaniu w wydaniu B zdarzenie ze starszego A zostawia błąd rozwiązany, zdarzenie z B daje `unresolved`/`regressed`; rozwiązanie w wydaniu nieznanym Sentry kończy się 400 `release_not_found` |
| P3. Grafana | API alertmanagera Grafany zwraca aktywne alerty z fingerprintem, stałym między odczytami; aktywne są dziś tylko alerty automatyczne Grafany (folder `knowledge-graph`, np. `KubeCPUOvercommit`), reguły repo są w grupach `shop-cluster` i `shop-orders`; Loki znajduje linie po `correlation_id` w 0,7 s i nic dla zmyślonego; `correlation_id` błędu z polecenia konsoli uruchomionego przez `kubectl exec` nie ma w Loki |
| P4. Wyzwalacz API routine | testowa routine bez repozytorium: wywołanie z `{"text":"9001 1"}` odpowiada 200 w 0,8 s z identyfikatorem i adresem sesji, sesja odczytuje obie liczby; drugie wywołanie daje osobną sesję; zły token daje 401; sesja routine dostaje konektory konta (Gmail, Miro), więc routine `autofix` ma je wyłączone |
| P5. Sesja w chmurze | 4 vCPU, 15,7 GB RAM, 60 GB dysku, Docker i Compose; wczytane `CLAUDE.md`, skille projektu i agenci, hook `SessionStart` bez błędu. Na liście hostów obraz API się nie buduje, więc środowisko `autofix` ma pełną sieć (W9). Tam skrypt startowy stawia cały stos (19 usług `healthy`) na zimno w 336 s, na ciepło w 26 s, bez zmian w plikach repozytorium; `CartDiscountCodeEndpointTest` przechodzi (13 testów, 22 s). Przez REST: issue i komentarz (201), PR do `develop` (201; `gh pr create` i GraphQL zablokowane), `quick` startuje 2 s po otwarciu PR. Usunięcie gałęzi odrzuca proxy (403) |
| P6. Rezerwacja gałęzi | `POST /git/refs` z sesji odrzuca proxy; `git push --force-with-lease=<ref>:` z własnym commitem sesji: pierwszy zakłada gałąź, drugi (inny commit) dostaje `rejected (stale info)`; ten sam commit drugi raz daje „Everything up-to-date” bez sprawdzenia warunku |
| P7. Poświadczenie sesji | sesja działa jako `piotrp321`; `current_user_can_bypass` = `pull_requests_only` dla `develop-merge` i `main-merge`, `never` dla pozostałych |

Sekrety środowiska przy `schedule` i autor `github-actions[bot]` to udokumentowane zachowanie GitHuba; sprawdza je
pierwszy przebieg po promocji w trybie `issues`.

## Wdrażanie

1. PoC, potem implementacja jednym PR do `develop` i promocja (workflow z harmonogramem działa tylko z `main`).
2. `AUTOFIX_MODE=issues` przez tydzień: tylko zgłoszenia; ocena hałasu, progów z kroku 4 przepływu i kosztu.
3. `AUTOFIX_MODE=fix`.

## Kryteria akceptacji

1. Dwa kolejne przebiegi na tych samych danych źródeł nie tworzą drugiego issue, drugiej sesji ani drugiego komentarza.
2. Przebieg przerwany po każdym zapisie kończy się po ponowieniu tym samym stanem (testy z atrapami).
3. Dwie sesje tej samej próby: jedna rezerwuje gałąź, druga kończy bez zmian w repozytorium.
4. Brak gałęzi 30 minut po wywołaniu daje jedno ponowne wywołanie tej samej próby, a po drugim braku `needs-info`;
   istniejąca gałąź nie daje ponownego wywołania.
5. Ręczne ponowienie: po nieudanej próbie (także po zmergowanym PR, po którym błąd wrócił) uruchamia sesję
   z kolejnym numerem próby; przy aktywnej sesji i w stanie „ma PR” odmawia. Sesja wywołana z próbą inną niż bieżąca
   albo dla zgłoszenia bez zapisanej próby kończy bez zmian.
6. Rekord zdarzenia z instrukcją w komunikacie, tagu, nazwie funkcji, typie wyjątku i ścieżce nie zawiera tej treści,
   także zapisanej identyfikatorami; ścieżka spoza repozytorium albo do pliku, który nie jest kodem, jest pomijana.
   Identyfikator żądania obecny w logach tylko w URI albo w linii innego wyjątku nie potwierdza zdarzenia.
7. Błąd bez potwierdzenia w Loki, błąd przeglądarki i alert Grafany nie uruchamiają sesji bez `workflow_dispatch`.
8. Limity są liczone z issues i zatrzymują każde wywołanie, także ponowne i ręczne: czwarte wywołanie w 24 godzinach
   i czwarta naprawa naraz (otwarte PR-y plus sesje aktywne) są odrzucane.
9. Błąd jest zamykany w Sentry dopiero, gdy wdrożone wydanie zawiera commit poprawki; zdarzenie na wydaniu
   z poprawką, przed zamknięciem albo po nim, zostawia błąd otwarty i otwiera issue ponownie, także gdy po nim przyszło
   zdarzenie ze starszego wydania. Sam powrót błędu po zdarzeniu ze starszego wydania kończy się ponownym zamknięciem.
10. Alert Grafany: ten sam fingerprint nie tworzy drugiego issue; ustąpienie i ponowne odpalenie zmieniają tylko treść,
    a zamknięte issue jest otwierane ponownie.
11. Sekrety workflowu są tylko w jobie środowiska `autofix`; test workflowów przechodzi.
12. Na serwerze demo: jeden prawdziwy błąd API przechodzi całą drogę do PR i po promocji do zamknięcia w Sentry.
