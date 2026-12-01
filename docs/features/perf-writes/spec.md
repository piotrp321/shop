# Zapisy równoległe na serwerze demo (Z1, Z2)

Narzędzie do pomiarów z zapisami na worf.pl przy zamkniętym sklepie: zmiany cen i stanów przez API panelu (Z2: W13, W16,
częściowo W11 i W17) oraz koszyk i zamówienia gości (Z1: W5, W6, W13, część W10). Wymagania W: `docs/features/performance-program/plan.md`;
propozycja zakresu i ryzyka: `docs/reports/perf-2b-worf-2026-11-30.md`, sekcja 12. Narzędzie składa się z istniejących
skryptów `load/` (k6), szablonów istniejących CronJobów (`load`, `demo-data`, `queue-check`), wzorca Joba
z `infra/k8s/scripts/measure.sh` i istniejących kontroli (`demo-data:verify`, `app:messaging:check`). Nie dodaje usługi,
frameworka, zależności ani obiektu chartu. Cele: `make -C infra/k8s writes-token`, `writes` i `writes-restore` (opis przy
celach i w nagłówkach `infra/k8s/scripts/writes.sh` i `writes-token.sh`).

Każde uruchomienie na serwerze wymaga zgody właściciela w rozmowie, która nazywa operację (`writes` z częścią Z1 albo Z2,
`writes-restore`), host i zakres (tempo, czas, liczba wariantów). Zgoda na Z2 nie obejmuje Z1 i odwrotnie.

## Wymagania

| Nr | Wymaganie | Czym sprawdzone |
|---|---|---|
| R1 | Sklep zostaje zamknięty: Joby działają w przestrzeni `shop` i używają wyłącznie adresów wewnętrznych (`http://api`, `http://store:3000`, `http://keycloak:8080`); żaden cel nie otwiera sklepu ani nie zmienia NetworkPolicy | `infra/k8s/tests/test_writes.py` (atrapa `kubectl`: brak NetworkPolicy, Ingressu i adresów publicznych w manifestach i skryptach podów) |
| R2 | Bez zmian zasobów, timeoutów i limitów infrastruktury: cele tworzą tylko własne Joby (zasoby i obraz z szablonu CronJoba), ConfigMapy, pod logowania i jeden tymczasowy Secret; nie skalują, nie łatają i nie edytują istniejących obiektów | `test_writes.py` (lista wywołań `kubectl`: tylko `get`, `create` i `apply` własnych obiektów, `exec` w własnych Jobach, `logs`, `delete` własnych obiektów; zasoby Joba k6 równe szablonowi) |
| R3 | Hasło i kod TOTP wpisuje właściciel w swoim terminalu bez echa; trafiają wyłącznie na standardowe wejście poda (`kubectl exec -i`), nigdy do argumentów, zmiennych, plików, ConfigMap ani logów. Logowanie wysyła żądania tylko na adres wewnętrzny: adres spoza publicznego adresu Keycloaka (np. akcja formularza innego hosta) kończy je przed wysłaniem. Token odświeżania przechodzi potokiem prosto do Secretu `perf-writes-token`, bez wypisania. Job bierze go przez `secretKeyRef`. Secret istnieje najkrócej, jak się da: `writes-token` usuwa poprzedni, każda odmowa `writes` go usuwa, a `writes` usuwa go, gdy pod już działa (zmienna jest wstrzyknięta przy starcie), w każdym razie przy wyjściu. Przebieg, który dochodzi do końca (także z błędem zapisów), wylogowuje sesję najnowszym tokenem. Po przerwaniu ważny token jest tylko w pamięci zabitego procesu, a sesja wygasa 15 min po ostatnim użyciu | `test_writes.py`: atrapa `kubectl` i atrapa logowania z charakterystycznymi wartościami; żadna nie występuje w wyjściu, w katalogu wyników, w manifestach ani w argumentach wywołań; Secret usunięty po starcie poda, na końcu, przy każdej odmowie, błędnych argumentach, nieudanym logowaniu i przerwaniu; `load/test/panel.sh`: akcja formularza obcego hosta (nic nie wysłane, kod 2) |
| R4 | Z2: próba nie obejmuje wariantów z rezerwacją (`reserved` > 0) ani z ceną równą najwyższej dopuszczalnej. Przed pierwszym zapisem Job zapisuje wartości początkowe próby: wariant, produkt, cenę brutto i jej wersję, stan fizyczny i jego wersję, stan zarezerwowany i dostępność. Cel kopiuje je do katalogu wyników i sprawdza (poprawny JSON, liczba wariantów, skrót). Dopiero potem pod dostaje pozwolenie na zapisy; bez kopii żaden zapis nie startuje | `test_writes.py` (skrót pliku poda różny od kopii, wartości bez wariantu, pod bez wartości: brak pozwolenia, plik `refused`, Job usunięty, kod 1; skrypt poda zapisuje dopiero po pozwoleniu); test k6 na stosie lokalnym |
| R5 | Z2: przebieg zapisów sprawdza na starcie, że stan każdego wariantu jest równy zapisanym wartościom początkowym, i bez tej zgodności nie zapisuje niczego | test lokalny (zmiana ceny między snapshotem a startem: kod 107, 0 zapisów) |
| R6 | Z2: po kontroli zgodności ten sam proces przywraca cenę i stan fizyczny każdego wariantu do wartości początkowych: porównanie, potem zapis z bieżącą wersją, a przy 409 konfliktu wersji, braku odpowiedzi albo 5xx ponowny odczyt i ponowienie (najwyżej 5 prób). 409 `price-locked-by-promotion` (promocja, która zaczęła się w trakcie) i zmieniona rezerwacja to wariant „nie do przywrócenia przez scenariusz” z powodem, inne 4xx to wariant nieprzywrócony; oba kończą przebieg kodem błędu. Wariant równy wartościom początkowym nie dostaje zapisu, więc przywracanie można powtarzać | testy jednostkowe logiki przywracania; test lokalny: dwa kolejne przywrócenia, drugie bez zapisu |
| R6a | Z2 zmienia cenę wyłącznie między ceną początkową a o 1 gr wyższą, nigdy poniżej początkowej, więc najniższa cena z 30 dni (Omnibus), którą sklep pokazuje przy późniejszej promocji wariantu, się nie zmienia. Kontrole indeksu sprawdzają nadal ceny ±1 gr | test jednostkowy (`nextPrice`) |
| R7 | Z2: przywracanie da się wznowić po awarii w dowolnym miejscu (`writes-restore` z kopią wartości początkowych z R4 i nowym tokenem) | test lokalny: przebieg przerwany w trakcie zapisów, potem `writes-restore` przywraca wszystkie warianty; `test_writes.py` (limit czasu Joba pokrywa etapy poda, przerwanie po zezwoleniu zostawia Job zapisów i podaje polecenie wznowienia, przerwanie przed nim usuwa wszystko bez polecenia) |
| R8 | Z2: weryfikacja końcowa każdego wariantu próby, z ponawianiem do `CHECK_TIMEOUT_SECONDS`. PostgreSQL przez API panelu: cena i stan fizyczny równe początkowym, dostępność równa początkowej. Elasticsearch przez zapytanie wariantu: produkt znaleziony przy cenie początkowej wtedy i tylko wtedy, gdy wariant jest dostępny, i nieznaleziony przy cenach ±1 gr. Wynik w `restore.json`. Potem `app:messaging:check` (Job z szablonu CronJoba `queue-check`): kolejki zdrowe i `failed` pusta, jak przed przebiegiem | testy jednostkowe porównań; test lokalny z celowo niezgodnym wariantem (niezgodność wykryta, kod błędu) |
| R9 | Z1 używa wyłącznie tożsamości testowych: zamówienia gości z adresem `load-…@example.com` (domena zastrzeżona, RFC 2606), dostawa demo, płatność tylko rozpoczęta w symulatorze w API, e-mail do Mailpit w klastrze. Cel odmawia bez zmian, gdy w którymkolwiek kontenerze (także init) Deploymentu albo CronJoba z obrazem kontenera `api` Deploymentu `api` `MAILER_DSN` nie jest dokładnie Mailpitem klastra albo `PAYMENT_PROVIDER_BASE_URL` lub `PAYMENT_WEBHOOK_BASE_URL` nie jest `http://api`, każda jako zwykła wartość `env`. Wartość z sekretu i zmienna, którą ustawiłby tylko `envFrom`, to odmowa; `envFrom` obok zwykłej wartości (sekret chartu) nie, bo Kubernetes daje pierwszeństwo `env`. Wartości czyta ze specyfikacji, nigdy ze środowiska poda, i nie wypisuje ich | `test_writes.py` (Deployment workera i CronJob `order-expiry` z `MAILER_DSN` Brevo, inny adres płatności, brak adresu webhooka, wartość z sekretu, zmienna tylko z `envFrom`, kontener init: odmowa przed jakimkolwiek innym wywołaniem, wartość nie w wyjściu; wyrenderowany chart `prod` przechodzi, `prod-order-brevo` jest odrzucony) |
| R10 | Z1, W13: kontrola po fazie wygaśnięcia. Zamówienia scenariusza zostają nieopłacone i są anulowane po terminie płatności (30 min plus 5 min na powiadomienia), co zwalnia rezerwacje i zmienia dostępność. `demo-data:verify --no-accounts --only-orders --load-orders --wait-load-orders=<s>` w Jobie z obrazem API czeka, aż żadne zamówienie scenariusza nie ma statusu `new` (inaczej naruszenie), i sprawdza kontrole zamówień i stanów: liczba zamówień spoza scenariusza równa profilowi, stan zgodny z ruchami i z aktywnymi rezerwacjami, sumy zgodne z liniami, historia kończy się statusem, ceny linii wszystkich zamówień scenariusza (nie próbka). Kontrole katalogu i cen pomija (`--only-orders`), bo porównują dane z planem profilu, od którego żywe dane mogą się różnić z innych powodów. To samo polecenie bez czekania biegnie przed Z1, a wynikiem są naruszenia nowe względem tego punktu odniesienia. Wiersz naruszenia pokazuje pierwsze 10 pozycji i liczbę wszystkich („; N in all.”), więc nowe naruszenie tego samego rodzaju poza pokazanymi pozycjami zmienia wiersz. Kontrole płatności nie dotyczą Z1 (żadne zamówienie nie jest opłacone), a podwójne zamówienie wyklucza unikalny `idempotency_key` w bazie; raport podaje je jako „nie dotyczy” | testy PHP (`--load-orders`: zamówienie scenariusza poza liczbą profilu, zła cena linii zamówienia scenariusza spoza próbki, zamówienie scenariusza `new` po czasie oczekiwania; wiersz z ponad 10 naruszeniami zmienia się z każdym kolejnym; `--only-orders` bez kontroli katalogu); `test_writes.py` (różnica przed i po, kontrola bez wyniku przed przebiegiem: odmowa bez zamówień) |
| R11 | Z1, W13: po fazie wygaśnięcia indeks zgodny z bazą dla wszystkich wariantów produktów zamówionych w przebiegu: oferta z bazy (`/api/v1/product-offers`) wobec zapytania wariantu w indeksie, z ponawianiem do limitu. Kolejki: `app:messaging:check` przed i po; nowa wiadomość w `failed` albo stojąca kolejka to niezgodność. Sama pusta `failed` zaraz po przebiegu nic nie dowodzi, bo `events` ponawia do ok. 26 min | test jednostkowy porównania; test lokalny |
| R12 | Okno pomiaru: cel odmawia bez zmian (poza usunięciem Secretu), gdy w przestrzeni działa inny Job niż CronJoby kontrolne (jak `measure`), pyta o `tak` po wypisaniu zakresu i odmawia, gdy `app:messaging:check` przed przebiegiem nie daje zdrowych kolejek. Z1 kończy się dopiero po fazie wygaśnięcia, więc fala anulowań nie trafia w następny pomiar | `test_writes.py` |
| R13 | Wyniki odtwarzalne: `run-parameters.txt` (rewizja, liczba zmienionych plików narzędzi, skróty skryptów, wszystkie ustawienia, bez tokenu), manifest każdego Joba (`*-job.json`, z tokenem tylko jako odwołaniem), skrypt poda, pełny log Joba k6 skopiowany z poda, logi kontroli kolejek i `demo-data:verify`, `initial.json`, `writes.json`, `restore.json`; Z1: `ordered.txt`, `violations-new.txt`, `index-check.json` | `test_writes.py` (pliki istnieją, brak tokenu) |
| R14 | Z2 z `READS_RATE`: odczyty sklepu (`steady.js`, tylko rodzaje odczytu z `READS_MIX`, bez koszyka i kasy, `CHECKOUT_VUS=0`) biegną w tym samym podzie od `READS_BEFORE` s (najwyżej 300 s, bo odnowiony token migawki czeka przez zezwolenie i ten czas, a realm `backoffice` wygasza sesję po 900 s bezczynności) przed pierwszym zapisem do `READS_AFTER` s po zakończeniu `writes.js` (zapisy, kontrola i przywrócenie) i kończą się sygnałem TERM; mają najwyżej 150 VU (`STEADY_MAX_VUS`), bo pod ma limit pamięci wspólny z `writes.js`, a iteracja bez wolnego VU to porzucona iteracja w swoim oknie. `reads-windows.json` dzieli je na okna przed zapisami, w trakcie zapisów, w trakcie kontroli i przywracania (`check_restore`) i po przywróceniu (`after`, okno spoczynku; bez końca przywracania nie ma go, a wszystko po zapisach jest w `check_restore`), z granicami z `writes.json`. Własne podsumowanie `steady.js` (dzieli przez `STEADY_SECONDS`, czyli limit Joba) nie jest wynikiem i zostaje w podzie. W każdym oknie: liczba i tempo żądań, błędy (`http_req_failed`), 5xx, brak odpowiedzi, porzucone iteracje generatora, p50, p95, p99 i maksimum czasu, p95 każdego przepływu. Brak tego wyniku oznacza przebieg niezaliczony, ale przywrócenie nie jest kwestionowane. W trakcie przebiegu cel próbkuje `kubectl top` podów i węzłów (`top.log`, co 15 s) i `messenger:stats` w `worker-commands` (`queues.log`, co 30 s; `exec` tylko do odczytu, z `timeout 20` w kontenerze, żeby zawieszony broker nie zatrzymał pętli celu) | `test_writes.py` (skrypt poda: odczyty dopiero po zezwoleniu, przed i po zapisach, TERM; podział na okna z pliku CSV atrapy; odmowa rodzaju zapisującego i błędnych ustawień przed utworzeniem czegokolwiek; próbki zasobów i kolejek; limit czasu Joba z odczytami) |

## Decyzje

- **D1. Token przez logowanie w klastrze, uruchamiane przez właściciela.** Cel `writes-token` uruchamia właściciel w swoim
  terminalu. Cel pyta bez echa o login, hasło i aktualny kod TOTP i przekazuje je na standardowe wejście poda w klastrze.
  Pod loguje się do Keycloaka po adresie wewnętrznym tak jak panel (`load/panel_token.py`: kod z PKCE, klient `admin` realmu
  `backoffice`), a token odświeżania wraca potokiem do `kubectl create secret`. Panel i Keycloak są za zamkniętym sklepem, więc
  dotychczasowy sposób z README (skopiowanie tokenu z narzędzi deweloperskich przeglądarki) nie działa. Odrzucone:
  stały klient z kontem serwisowym w realmie (stałe uprawnienie administratora na serwerze i zmiana realmu); otwarcie sklepu
  na czas logowania (wymaganie: sklep zamknięty). Konto, którym loguje się właściciel, to jego decyzja: własne konto
  administratora albo konto testowe z `create-admin`. Zmiany zapisują się w historii pod tym kontem.
- **D1a. Tymczasowe konto serwisowe zamiast logowania (`WRITES_AUTH=account`, decyzja właściciela).** `writes`
  i `writes-restore` z `WRITES_AUTH=account` nie potrzebują `writes-token`: po `tak` i zdrowej kontroli kolejek cel zakłada
  w realmie `backoffice` poufnego klienta `perf-writes` z kontem serwisowym (rola realmu `admin`, mapper odbiorcy
  `backoffice-api`), a na końcu go usuwa (`infra/k8s/scripts/writes-account.sh`). Klienta zakłada `kcadm` w podzie z obrazem
  i sekretem Deploymentu `keycloak` (jak Job `keycloak-config`), bez tokenu Kubernetes; sekret klienta generuje Keycloak
  i idzie potokiem prosto do Secretu `perf-writes-token` (klucz `client-secret`), nigdy do argumentu, pliku, wyjścia ani logu.
  k6 bierze tokeny dostępu grantem `client_credentials` (`ADMIN_CLIENT_SECRET`), bez tokenu odświeżania i sesji do
  wylogowania, więc nie ma limitu wieku tokenu ani sesji. Klient poprzedniego przebiegu jest usuwany przed założeniem nowego.
  Gdy Job zostaje (przerwanie bez przywrócenia), zostaje też klient, a cel wskazuje `writes-restore WRITES_AUTH=account`
  i `writes-account-delete`; nieudane usunięcie to kod 1 z tym samym poleceniem. Realm w repo i chart się nie zmieniają,
  więc wdrożenie nie jest potrzebne. Zmiany zapisują się w historii pod kontem `service-account-perf-writes`.
- **D2. Przywracanie i weryfikacja w tym samym procesie k6 co zapisy.** Token odświeżania wygasa 15 min po wydaniu.
  `revokeRefreshToken` realmu jest wyłączony, ale stary token traci ważność, choć sesja trwa. Ciągłość ma tylko proces, który
  odnawia tokeny. Dlatego `writes-snapshot.js` przekazuje `writes.js` w podzie swój najnowszy token odświeżania (`REFRESH_FILE`,
  plik `/w/refresh` w `emptyDir` poda, usuwany przed startem `writes.js`, nigdy nie kopiowany ani nie wypisywany). Bez niego pod
  kończy się przed zezwoleniem, bez zapisu. Długi snapshot dużej próby nie skraca więc życia sesji zapisów: obowiązuje dopiero
  maksimum sesji realmu (8 h). Osobny Job przywracania służy wyłącznie do wznowienia po awarii, z nowym tokenem (R7). Odrzucone: przywracanie
  w osobnym Jobie po każdym przebiegu (wymagałoby drugiego logowania właściciela przy każdym przebiegu dłuższym niż 15 min).
  Limit czasu Joba k6 (`activeDeadlineSeconds`) to suma górnych granic etapów poda z ustawień i wartości domyślnych skryptów
  k6 (start, `setup` i `maxDuration` każdego przebiegu, oczekiwanie na zezwolenie, `hold_results`), więc nie przerywa
  przywracania. Przerwanie celu (Ctrl-C) po zezwoleniu nie usuwa działającego Joba zapisów: jego pod sam przywraca próbkę,
  a cel podaje polecenie wznowienia (`writes-restore`), które sprawdza wynik albo dokańcza przywracanie po końcu Joba.
- **D3. Wartości początkowe zapisywane osobnym krótkim przebiegiem k6 przed zapisami** (`writes-snapshot.js`). Pod czeka,
  aż cel skopiuje plik (wzorzec `hold_results` z `measure-lib.sh`). Sam wiersz logu nie przetrwałby awarii serwera
  i jednoczesnej utraty połączenia z hostem. Zapis tylko w `writes.json` na końcu przebiegu nie wystarcza, bo przerwany
  przebieg go nie zostawia.
- **D4. W13 dla Z1 przez istniejące `demo-data:verify`** z opcjami `--only-orders`, `--load-orders` i `--wait-load-orders`
  zamiast nowego skryptu kontroli. Kontrole stanów, rezerwacji i sum już tam są. Liczba zamówień bez opcji jest porównywana
  równością z profilem, więc zamówienia Z1 dałyby naruszenie. Ocena przez różnicę przed i po, bo profil i anchor z CronJoba
  to konfiguracja, nie zapis tego, co wygenerowano, i żywe dane mogą już mieć naruszenia niezwiązane z Z1.
- **D5. Z1 bez tokenu panelu.** Zamówienia składa gość przez BFF sklepu (`load/steady.js`, `checkout` w `load/lib/flows.js`),
  a kontrola indeksu (R11) czyta publiczne `/api/v1/product-offers` i zapytanie wariantu. Odrzucone: kontrola przez listę
  zamówień panelu (wymagałaby tokenu także dla Z1).
- **D6. Skrypty z repozytorium, nie z wdrożonego `load-scripts`.** Job dostaje skrypty z lokalnej rewizji w ConfigMapie
  (wzorzec etapu `k6` w `measure.sh`), a `run-parameters.txt` zapisuje rewizję i skróty. CronJob `load` zostaje bez zmian.
- **D7. Joby z szablonów istniejących CronJobów.** Job k6 powstaje z szablonu `load` (obraz, zasoby, kontener init czekający
  na API), kontrola zamówień z szablonu `demo-data` (obraz i zmienne API wdrożonej wersji, profil i anchor z jego polecenia;
  polecenie zastąpione `demo-data:verify`, bez `DEMO_DATA_CONFIRM`), kontrola kolejek z `queue-check` bez zmian. Joby k6
  i kontroli zamówień tracą właściciela i dostają etykietę `app.kubernetes.io/name: perf-writes`, więc `active_jobs` liczy je
  jak Joby ręczne, a alerty CronJobów ich nie widzą; kontrola zamówień kończy się zawsze powodzeniem, a jej kod wyjścia jest
  w logu (`##VERIFY exit=`), więc naruszenia są wynikiem, nie nieudanym Jobem. Odrzucone: nowe szablony w chartcie (zmiana
  wdrożenia dla narzędzia pomiaru) i własne zasoby Joba (wymaganie: bez zmian zasobów).
- **D8. Próba Z2 proporcjonalna do tempa: `WRITE_SAMPLE` ≈ `WRITE_RATE` × 20 s**, na różnych losowych produktach (jeden
  wariant na produkt). Każdy wariant dostaje wtedy średnio jedną zmianę na 20 s. To dłużej niż budżet świeżości W16 (p95 10 s)
  i dłużej niż zapis z reindeksacją, więc zmiany jednego wariantu nie nakładają się na siebie. Domyślne 40 wariantów przy
  50 zmianach/s dałoby ponad jedną zmianę na wariant na sekundę: sztuczną konkurencję o te same wiersze (konflikty wersji,
  zapisy pomijane dla zajętych wariantów, scalanie reindeksacji). Takiego rozkładu nie ma przy 10 mln produktów. Większa
  próba wydłuża snapshot, kontrolę R5 i przywracanie (około liniowo). Odczyty wyboru próby i stanów idą w `setup` po kilka
  naraz (`http.batch`, najwyżej 12 żądań, `SETUP_PARALLEL` w `load/lib/admin.js`), więc próba 1000 wariantów mieści się
  w `setupTimeout` skryptów bez jego podnoszenia. Zapytanie o wariant przy cenie innej niż początkowa sprawdza tylko okno
  wyników, więc czyta jedną stronę, a lista wariantów bez stanu z panelu jest czytana tylko wtedy, gdy mapa strony dała ich
  za mało. Postęp wyboru próby jest w logu co minutę. Przywracanie jest sekwencyjne i ma własny budżet w limicie czasu Joba.
  Etap A: 5/s, 100 wariantów; etap B: 50/s przez 300 s, 1000 wariantów.

## Przebieg celów

- `writes-token` (właściciel): `KUBE_DIR` (z `make kubeconfig`), `WRITES_TTY` (domyślnie `/dev/tty`). Usuwa poprzedni Secret. Tworzy pod logowania (obraz `python` z `tools.sh`, skrypt
  w ConfigMapie, bez tokenu Kubernetes) i czeka na jego gotowość. Pyta o login, hasło i kod. `kubectl exec -i` uruchamia
  `panel_token.py --credentials-stdin --refresh-only` z adresem wewnętrznym i nagłówkiem hosta publicznego. Wyjście trafia do
  `kubectl create secret generic perf-writes-token --from-file=refresh=/dev/stdin`. Pod i ConfigMap są usuwane zawsze,
  Secret przy nieudanym logowaniu. Wiek Secretu `writes` liczy z jego `creationTimestamp`.
- `writes WRITES_PART=z2` (agent, po zgodzie): sprawdza, że Secret istnieje i ma najwyżej 5 min (token odświeżania
  traci ważność 15 min po wydaniu, a `writes-snapshot.js` loguje się nim na starcie; `writes.js` dostaje od niego token
  odnowiony, D2); inaczej
  odmawia, usuwa Secret i prosi o nowy token. Po `tak` uruchamia `app:messaging:check`, sprawdza wiek Secretu jeszcze raz,
  tworzy Job k6 z `writes-snapshot.js`, czeka na `initial.json`, kopiuje go, sprawdza (JSON, warianty, sha256 wobec pliku
  w podzie) i daje pozwolenie.
  Gdy pod działa, cel usuwa Secret. Ten sam pod uruchamia `writes.js` z `WRITE_SNAPSHOT=/w/initial.json` i `WRITE_RESTORE=1`: zapisy, kontrola zgodności,
  przywrócenie, weryfikacja końcowa, wylogowanie. Cel kopiuje log i wyniki, uruchamia `app:messaging:check`, usuwa Job,
  ConfigMap i Secret.
  Gdy przywrócenie nie jest potwierdzone (brak wyniku, także po odmowie R5 przed pierwszym zapisem, albo wynik niezgodny),
  kończy się kodem błędu i komunikatem: nowy `writes-token`, potem `writes-restore`. Ten sam komunikat, z liczbą, dostaje
  przebieg z zapisami bez odpowiedzi (`changes.unanswered` w `writes.json` większe od 0 albo nieznane) także po
  potwierdzonym przywróceniu, z prośbą o powtórzenie go później (`test_writes.py`).
- `writes-restore WRITES_INITIAL=<initial.json>` (agent, po zgodzie, z nowym `writes-token`): Job k6 z `writes-restore.js`
  (plik wartości początkowych w ConfigMapie), czyli przywrócenie, weryfikacja i wylogowanie, z kontrolą kolejek przed i po.
  Można go powtarzać.
- `writes-account-delete` (agent): usuwa Secret `perf-writes-token` i klienta `perf-writes` po przebiegu, którego klient
  został (D1a); bez klienta kończy się sukcesem, a dopóki działa Job `writes`, odmawia bez zmian. Sukces wymaga, by
  ponowne listowanie po usunięciu nie znalazło klienta.
- `writes WRITES_PART=z1` (agent, po zgodzie): sprawdza R9. Punkt odniesienia: Job z szablonu CronJoba `demo-data` (obraz
  i zmienne wdrożonej wersji, polecenie zastąpione) uruchamia `demo-data:verify` z profilem z polecenia CronJoba,
  `--no-accounts --only-orders --load-orders`, a Job z szablonu `queue-check` `app:messaging:check`. Job k6 uruchamia
  `steady.js` z `STEADY_RATE`, `CHECKOUT_VUS` i `STEADY_SECONDS` z linii poleceń, a każde złożone zamówienie wypisuje
  identyfikatory produktów do logu. Potem ta sama kontrola z `--wait-load-orders` (faza wygaśnięcia, limit 45 min),
  `app:messaging:check` i `index-check.js` dla zamówionych produktów (R11). Kontrole po przebiegu biegną bez względu na
  wynik k6, bo zamówienia już istnieją. Wynik: naruszenia nowe względem punktu odniesienia (`violations-new.txt`). Różnica
  porównuje całe wiersze, więc naruszenie sprzed przebiegu ze zmienioną liczbą jest nowe; raport mówi, które to są.
  Kontrola, której Joba nie da się utworzyć, i log `steady` skopiowany tylko z końca (`kubectl logs`) to wynik niezaliczony,
  a pozostałe kontrole po przebiegu biegną dalej.
  Przebieg `steady.js` z kodem 99 (tempo nieutrzymane) nie jest pomiarem W5/W6, choć kontrole zgodności po nim są ważne.

## Założenia

Zweryfikowane:

- Token odświeżania realmu `backoffice`: `ssoSessionIdleTimeout` 900 s, `ssoSessionMaxLifespan` 28 800 s, `revokeRefreshToken`
  niewłączony (`infra/keycloak/realms/backoffice.json`).
- Keycloak ma `KC_HOSTNAME` z adresem publicznym i `KC_HOSTNAME_BACKCHANNEL_DYNAMIC`
  (`infra/k8s/charts/shop/templates/keycloak.yaml`), więc formularz logowania wskazuje adres publiczny, a token wydaje się
  dla wystawcy publicznego. Logowanie z poda przepisuje adres formularza na wewnętrzny i wysyła nagłówek hosta publicznego.
- Płatność Z1: `PAYMENT_PROVIDER_BASE_URL` i `PAYMENT_WEBHOOK_BASE_URL` to `http://api` (`templates/api.yaml`); dostawcy to tylko
  `DemoCardProvider` i `DemoTransferProvider`; `steady.js` tylko rozpoczyna płatność (`redirectUrl`), więc zamówienia
  zostają nieopłacone i wygasają (`order-expiry`), a rezerwacje wracają.
- Poczta Z1: `orderMail: mailpit` w `environments/prod/values.yaml`.
- Korekta stanu (`POST …/stock/corrections`) ustawia stan fizyczny na liczbę policzonych sztuk z wersją stanu, a przy
  zmienionej wersji odpowiada 409 (`apps/api/openapi-admin.json`).

- Cena zmieniona i przywrócona zostaje w historii cen, z której Pricing liczy najniższą cenę z 30 dni przed obniżką
  (`OmnibusHistory`); stąd R6a.
- `PUT …/price` odpowiada 409 także dla wariantu w aktywnej promocji, niezależnie od wersji (`SetVariantPriceHandler`,
  `PriceLockedByPromotion::TYPE`); korekta poniżej rezerwacji to 422.
- Lista cen i stanów panelu z `productId` czyta wprost z bazy, nie przez indeks (`ListBackofficeStockHandler::ofProduct`,
  `ListBackofficePricesHandler::ofProduct`).
- `ordering_order.idempotency_key` ma indeks unikalny, a `steady.js` nie ponawia złożenia zamówienia.

Do sprawdzenia:

- Logowanie przez adres wewnętrzny z przepisaniem adresu formularza: compose (Keycloak `start-dev`, host http) nie
  odtwarza produkcji (tryb `start`, host https, ciasteczka `Secure`), więc test lokalny na compose sprawdza tylko przebieg,
  a warunki produkcji atrapa w `load-panel-check` (ciasteczko `Secure`, nagłówki hosta) i pierwszy `writes-token` na
  serwerze. Niepowodzenie kończy cel bez Secretu i bez zmian.
- Czas zapisu wartości początkowych (odkrywanie próby na 10 mln produktów) wobec progu 5 min wieku tokenu: mierzony
  lokalnie i podany w zakresie do akceptacji.
- Czas `demo-data:verify` na pełnych danych worf.pl: nieznany. Job ma limit czasu, a raport podaje zmierzony czas.

## Ograniczenia

- Historia cen, ruchy magazynowe, zdarzenia i wersje dokumentów indeksu po Z2 zostają; przywracane są wartości, nie historia.
- Zamówienia Z1 zostają w danych demo jako zamówienia gości `load-…@example.com` (decyzja właściciela 2026-11-30),
  e-maile zostają w Mailpit klastra.
- Promocja obejmująca warianty próby albo zamówienie klienta w trakcie Z2 blokują przywrócenie tych wariantów (R6)
  i kończą przebieg kodem błędu. Sklep jest zamknięty, a Z1 i Z2 nie biegną równocześnie.
- Utrata poda w trakcie (usunięcie, awaria, restart węzła): Job ma `backoffLimit` 0 i `restartPolicy: Never`, więc nie ma
  drugiego poda ani powtórzonych zapisów. `emptyDir` ginie razem z podem, ale `initial.json` jest w `WRITES_OUT` przed
  pierwszym zapisem (R4). Cel kończy się brakiem wyniku przywrócenia i poleceniem wznowienia (nowy `writes-token`, potem
  `writes-restore`, R7). Utrata połączenia z hostem celu nie przerywa poda: sam przywraca próbkę, a `writes-restore`
  potwierdza wynik albo dokańcza przywracanie.
- Zapis, którego odpowiedź nie dotarła w limicie klienta, może zostać zatwierdzony po przywróceniu, także po jego
  weryfikacji końcowej. Przywracanie tego nie zapobiega: cel podaje wtedy liczbę takich zapisów i polecenie
  `writes-restore` do powtórzenia później, które wykryje niezgodność i ją cofnie.
