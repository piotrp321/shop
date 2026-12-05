# DEMO-SCALE etap 1: dane w skali na serwerze demo

Ręcznie uruchamiane generowanie danych demo (generator z `docs/features/demo-data/spec.md`) na serwerze worf.pl:
najpierw profil `medium`, po analizie wyników i zgodzie użytkownika profil `server`. Generowanie zastępuje dane i nie
zmienia stanu sklepu: sklep zamyka i otwiera się osobnymi poleceniami. Generowanie nie dotyka Keycloaka; konta generatora
uzgadnia osobne `make -C infra/k8s accounts`. Całość to cztery polecenia: `make -C infra/k8s generate`, `accounts`,
`close` i `open`.

Etap 1 (#786) jest wydzielony z #484, które obejmuje resztę (pomiar k6 na serwerze, kopie przy dużej bazie,
konfiguracja usług). Opiera się na PR #756 (CronJob `demo-data`, `LOAD_DATA`, kalibracja `medium`). Specyfikacja opisuje
stan po tym etapie.

Issues: #786
Zakres: `infra/k8s`, `load`, `docs/features/demo-scale`, `docs/features/demo-data/spec.md`, `docs/features/deploy/spec.md`, `docs/features/deploy-ops/spec.md`, `docs/adr/backups-observability.md`, `docs/vision.md`, `docs/reports`, `CLAUDE.md`

## Cel i zakres

- Generator danych demo działa na serwerze jako Job `demo-data-run` z zawieszonego CronJoba `demo-data`, uruchamiany
  wyłącznie celem `make -C infra/k8s generate` po zgodzie użytkownika w rozmowie, która nazywa operację, host i profil.
- Konta generatora w Keycloaku uzgadnia osobny cel `make -C infra/k8s accounts PROFILE=<profil CronJoba> KUBE_DIR=<katalog>`
  (po zgodzie użytkownika, która nazywa operację, host i profil; słowo `tak`). Ten sam Job `demo-data-run` z zawieszonego
  CronJoba, ze zmienną `DEMO_DATA_CONFIRM=accounts` (skrypt chartu uruchamia wtedy `bin/console demo-data:accounts
  --demo-profile=<profil>` z tym samym progiem wolnego miejsca co generator), więc nazwa Joba chroni też przed
  równoczesnym generatorem. Nie zmienia danych sklepu ani reguły `shop-closed` i nie sprawdza dysku ani puli zdjęć;
  odmawia, gdy CronJob nie jest zawieszony, profil nie jest profilem CronJoba albo działa jakiś Job. Uruchamia się go,
  gdy zmienia się zbiór kont (`docs/features/demo-data/spec.md`, W1); przebieg powtórzony po błędzie robi to samo.
- `generate` nie zamyka ani nie otwiera sklepu i nie rusza reguły `shop-closed`: sklep zostaje taki, jaki był. Zamyka go
  `close`, otwiera `open`; oba zmieniają tylko regułę i sprawdzają ją sondą, bez warunków wstępnych.
- Nieudane generowanie niczego nie zamyka: komunikat mówi, który krok się nie udał i czy dane są nietknięte.
- Generator sam przerywa pracę, zanim skończy się miejsce na dysku serwera, a `generate` odmawia przed startem, gdy
  miejsce nie wystarcza na szczyt dysku profilu.
- Weryfikacja danych (`demo-data:verify`) jest osobnym krokiem, a jej wynik jest raportem: nic nie blokuje i niczego
  nie cofa. Sprawdza kompletność danych i spójność między tabelami, nie konta w Keycloaku. Na klastrze to `make -C infra/k8s measure MEASURE_STAGES=w13`.
- Generator działa także na otwartym sklepie: zamówienie złożone w trakcie go nie przerywa. Dane są w trakcie
  generowania niepełne, co jest przyjęte.
- Logi generatora, czasy kroków, rozmiary i odczyty zasobów zostają poza kontenerem (Grafana Cloud), niezależnie od
  rotacji jego logów.
- Odzyskiwanie po awarii jest ręczne.
- Kolejne zwykłe wdrożenia zachowują wygenerowane dane; czas Joba `initialize` i zachowanie danych są sprawdzane po
  pierwszym wdrożeniu na danych `medium` i na danych `server`.
- Wynik przebiegu na serwerze (czasy, rozmiary, zasoby) trafia do raportu w `docs/reports/` jako pomiar tego serwera.

## Decyzje użytkownika

Z 2026-11-19:

- **U1. Kolejność.** Zamiast obowiązkowego pomiaru `full` na k3d przed wdrożeniem: najpierw dane w skali na worf.pl.
  Pomiar `full` na k3d jest odłożony. Zmienia to P2 i W3 w `docs/features/demo-data/spec.md`; zostaje zasada, że
  żaden dokument, PR ani raport nie przedstawia pełnej skali (10 mln produktów, 50 mln zamówień) jako zweryfikowanej.
- **U2. Dwa kroki.** Najpierw `medium` na worf.pl, potem `server` po analizie wyników `medium` i osobnej zgodzie.
- **U3. Kopie.** Kopie restic w klastrze zostają wyłączone (`backup.enabled: false`). Nie zakładamy, że automatyczna
  kopia OVH jest aktywna, dopóki użytkownik tego nie potwierdzi; żadne zabezpieczenie z tej specyfikacji się na niej
  nie opiera.
- **U4. Niedostępność.** Sklep może być w całości niedostępny na czas generowania, o dowolnej porze; zamyka go wtedy
  użytkownik poleceniem `close`.
- **U5. Sekret puli zdjęć** jest tymczasowy: tworzony na czas przebiegu z pliku użytkownika i usuwany po nim.
- **U6. Limit czasu** pierwszego przebiegu `server`: 24 h.
- **U7. Priorytet.** Etap 1 idzie przed pozostałymi epikami z tablicy.
- **U8. Wariant minimalny.** Trzy polecenia, `generate`, `close` i `open`, w zupełności wystarczą. Użytkownik akceptuje
  ręczne odzyskiwanie po awarii, ponowne generowanie od początku i dłuższą niedostępność sklepu. Wymaganie: tymczasowy
  sekret jest usuwany. Rozwiązanie nie jest rozbudowywane ponad to.

## Stan serwera (odczyt 2026-11-19)

Z Grafana Cloud (node-exporter, kubelet) i `make -C infra/k8s status`:

| | |
|---|---|
| Dysk (`/`, ext4, jedyny system plików z danymi) | 192,9 GiB, wolne 175,8 GiB |
| Pamięć | 22,9 GiB, dostępne 15,6 GiB, bez swapu |
| CPU | 8 vCPU, średnie zajęcie z doby 9% |
| Baza `shop` | seed: 191 produktów, 0 zamówień (log Joba `initialize` z 2026-11-18) |
| Wolumeny | `local-path` na tym samym dysku; rozmiary z `storage.*` nie są egzekwowane |

Szacunek szczytu dysku dla `server` (131 GB, `profiles.yaml`; rachunek w `docs/features/demo-data/spec.md`) jest ekstrapolacją z `medium` na innym sprzęcie. Miejsce
wystarcza z zapasem, ale bezpieczeństwo przebiegu zapewnia strażnik miejsca (niżej), nie ten szacunek.

## Założenia techniczne i eksperymenty

Przyjęte przez sesję; każde sprawdzone w kodzie albo eksperymentem na jednorazowym klastrze k3d
(`rancher/k3s:v1.36.6-k3s1`, 2026-11-19):

- **Z1. Zamknięcie regułą sieciową.** NetworkPolicy w przestrzeni `shop`, która dopuszcza ruch przychodzący tylko
  z podów tej przestrzeni, odcina Traefika (odpowiedź 502), a sondy kubeleta i ruch między podami działają dalej (pody
  zostały `Ready`, 0 restartów). Usunięcie reguły przywraca ruch w kilkanaście sekund. Nowy pod przez ok. 0,1 s po
- **Z2. Otwarte połączenia przeżywają regułę.** Przy backendzie z keep-alive żądania przez Traefika dostawały 200 jeszcze
  40 s po założeniu reguły (do końca próby). Dlatego `close` po założeniu reguły usuwa pody Traefika (połączenia
  otwarte przed regułą kończą się razem z nimi) i czeka, aż sonda poda „zamknięty” od każdego adresu.
- **Z3. `df -Pk /` w kontenerze** podaje wolne miejsce systemu plików węzła (ten sam, na którym leżą wolumeny
  `local-path`). Na serwerze wolumeny i warstwy kontenerów są na jednym systemie plików `/`.
- **Z4. Generator potrzebuje działającego stosu.** `bin/seed-demo` czeka na indeksowanie przez `worker`, a `storefront:cache:purge-all` kończy się błędem, gdy Varnish albo sklep nie odpowiada
  (`PurgeAllStorefrontCacheCommand`). Krok indeksowania generatora (`catalog:reindex --async --wait`,
  `docs/features/async-indexing/spec.md`) zapisuje paczki przez `worker-indexing`: bez jego gotowej repliki `--wait` kończy się
  błędem po braku postępu, a krok i Job razem z nim. Dlatego wzorzec `restore` (skalowanie `api`, `worker`,
  `worker-indexing`, `store`, `keycloak` do zera) tu nie pasuje.
- **Z5. Przebudowa indeksu sprząta po przerwanej.** `catalog:reindex` usuwa indeksy bez aliasu przed budową nowego
  (`ElasticsearchSearchIndexMaintenance`), więc przerwany przebieg nie zostawia trwale zajętego miejsca.
- **Z6. `initialize` nie rusza wygenerowanych danych.** Przy niepustych produktach, cenach i stanach kończy się bez
  zmian; liczy jednak `count(*)` czterech tabel przy każdym wdrożeniu (`initialize.sh`).
- **Z7. Aplikacja `shop` Argo CD ma `selfHeal` i `prune`.** Zasób spoza chartu (reguła zamknięcia, Job z `create job
  --from`, sekret puli zdjęć) nie jest przez nią śledzony (bez etykiet i adnotacji śledzenia), więc synchronizacja go
  nie usuwa ani nie przywraca.
- **Z8. Jedyne publiczne wejście to Traefik.** Chart ma Ingressy tylko dla hostów sklepu, `admin.`, `api.`, `auth.` i `img.`,
  wszystkie usługi są typu ClusterIP, żaden pod nie używa sieci ani portu hosta, a firewall serwera przepuszcza
  z zewnątrz tylko SSH i API k3s (`server-bootstrap.sh`).
- **Z9. Usunięty pod Joba nie wraca.** Po usunięciu działającego poda Joba z `backoffLimit: 0` Job dostał warunek
  `Failed` i nie powstał nowy pod.
- **Z10. Restart węzła.** Przy zamkniętym sklepie i ciągłych żądaniach przez Traefika restart węzła nie dał ani jednej
  odpowiedzi 200 (502, brak odpowiedzi w czasie startu, znowu 502; jedna próba). Reguła przetrwała, działający Job
  dostał warunek `Failed` bez nowego poda, a **jego pod zniknął razem z logiem kontenera**. Log kontenera nie jest
  więc trwałym miejscem zapisu.
- **Z11. Sesje bazy po śmierci klienta.** Na Postgresie 18.6 zapytanie klienta zabitego sygnałem KILL działało
  dalej, a przy `PGOPTIONS=-c client_connection_check_interval=5s` serwer zakończył sesję w kilkanaście sekund
  („connection to client lost”); parametr może ustawić zwykły użytkownik. Sprawdzone z `psql`; PHP łączy się przez
  tę samą bibliotekę libpq, co zadanie potwierdza na działającym stosie.

## Rozwiązanie

### Stan sklepu

Stan nie jest zapisywany w osobnym obiekcie; wynika z obiektów klastra:

- **Zamknięty** znaczy: w przestrzeni `shop` istnieje NetworkPolicy `shop-closed` (jeden wariant): ruch przychodzący do
  każdego poda tylko z podów tej przestrzeni, z Alloy z przestrzeni `monitoring` wyłącznie na TCP portów jego celów (5432
  i 9200 eksporterów baz, 6379 eksportera Redisa, 15692 metryk RabbitMQ, 9180 metryk FrankenPHP API i 9464 metryk procesu sklepu i Varnisha, bo pomiar programu
  PERF działa przy zamkniętym sklepie) i z Traefika (`kube-system`) wyłącznie na TCP 8080. Sklep (`worf.pl`) i API
  (`api.`) odpowiadają wtedy 502, a `admin.`, `auth.` i `img.` działają (logowanie do panelu, token zapisów pomiaru,
  obrazy). Pody działają, więc alert `WorkloadNotReady` się nie odzywa. Regułę zakłada albo zastępuje `close`, usuwa
  wyłącznie `open`; `generate` jej nie rusza. Reguła nie jest częścią chartu i nie ma etykiet ani adnotacji śledzenia
  Argo CD, więc wdrożenie ani synchronizacja jej nie usuną (Z7). Cel `status` pokazuje, czy reguła istnieje.
- **Śladem przebiegu generatora jest Job `demo-data-run`** (stała nazwa, tworzony z CronJoba `demo-data` przez
  `kubectl create job --from`, poza chartem, bez śledzenia Argo CD). Stała nazwa to jedyna ochrona przed dwoma
  generatorami naraz: `generate` odmawia, gdy Job jest aktywny, a Job zakończony (`Complete` albo `Failed`) usuwa razem
  z podem tuż przed utworzeniem nowego. Nic innego nie blokuje `generate`: ani inne Joby przestrzeni, ani gotowość
  workloadów, ani stan sklepu.
- **Cloudflare i cache.** Cloudflare ma jedną regułę cache: cały host `img.` (runbook, sekcja 4); stron HTML ani
  odpowiedzi API domyślnie nie przechowuje. W trakcie zamknięcia brzeg może dalej podawać obrazy `img.` i pliki
  statyczne buildów sklepu i panelu: to treść niezależna od danych (adres obrazu wynika z sumy pliku, pliki builda są
  z obrazu aplikacji). Ustawień Cloudflare nie widać z repo, więc zamknięcie potwierdza sonda dwóch adresów przez
  Cloudflare: API i strony głównej sklepu. Cache Varnisha i sklepu czyści generator (`storefront:cache:purge-all`).
  Mapę strony generator zapisuje na końcu od nowa (`catalog:sitemap:generate`, po reindeksie, z unieważnieniem jej
  w Varnishu), więc `load/smoke.js` czyta produkty nowego katalogu bez czyszczenia czegokolwiek.
- `make -C infra/k8s status` pokazuje, czy sklep jest zamknięty, Job `demo-data-run` i jego stan, aktywne Joby i to, czy
  sekret puli zdjęć został.

### Sonda

`close` i `open` pytają z komputera operatora o publiczne adresy przez ingress (`GENERATE_PROBE_URL`, na serwerze
`https://api.worf.pl/` i `https://worf.pl/`): 502, 503 i 504 znaczą „zamknięty”, kod poniżej 500 „otwarty”, każdy inny
kod i brak odpowiedzi to odczyt nieudany (ponawiany do limitu czasu, nigdy nie liczony jako „zamknięty” ani „otwarty”).
Sklep jest zamknięty albo otwarty dopiero wtedy, gdy mówi to każdy adres z listy. `GENERATE_PROBE_HOST` ustawia
nagłówki `Host` (klaster testowy, gdzie adresem jest węzeł); na serwerze nie pomaga, bo `ipAllowList` Traefika odpowiada
403 każdemu adresowi spoza Cloudflare, więc sonda zawsze przechodzi przez Cloudflare.

**Wyzwanie Cloudflare.** Sonda liczy każdy kod poniżej 500 jako „otwarty”, a nie odróżnia odpowiedzi sklepu od wyzwania
Cloudflare (Bot Fight Mode, reguła WAF). Gdy Cloudflare odpowiada curlowi operatora 403 z wyzwaniem, zamknięcia `close`
nie potwierdzi nigdy: kończy się kodem 1, ale reguła jest już założona, a sklep zamknięty. Adresy sondy muszą więc
dostawać z Cloudflare odpowiedź sklepu (bez nagłówka `cf-mitigated`); jeśli ją dostają, to ustawienie Cloudflare
(wyjątek od wyzwania dla adresu operatora albo dla tych dwóch adresów) i należy do użytkownika. Runbook ma sprawdzenie
przed uruchomieniem.

### Cel `make -C infra/k8s generate`

`make -C infra/k8s generate PROFILE=<seed|medium|server> KUBE_DIR=<katalog>`. Łączy się z klastrem przez kubeconfig
z `KUBE_DIR` jak `restore` (`scripts/kube-jobs.sh`). Zastępuje dane sklepu, więc agent uruchamia go tylko po zgodzie
użytkownika w rozmowie, która nazywa operację, host i profil; skrypt pyta o słowo `tak`. Nie zamyka ani nie otwiera
sklepu, nie rusza reguły `shop-closed` i nie potrzebuje adresów sondy.

Przebieg:

1. **Sprawdzenia bez zmian** (odmowa kodem 1 albo 2, nic nie jest zmienione):
   - `PROFILE` to `seed` albo profil wpisany w CronJobie `demo-data` wdrożonej rewizji (`demoData.profile`); inny
     profil wymaga zmiany wartości i wdrożenia;
   - CronJob `demo-data` istnieje i jest zawieszony; Job `demo-data-run` nie jest aktywny ani nie działa żaden inny Job
     (`active_jobs` z `scripts/shop-closed.sh`: przebudowa indeksu, odtworzenie, migracja albo Job ręczny nie może biec
     pod generatorem; Joby krótkich kontroli się nie liczą);
   - gdy profil nie jest `seed`, a CronJob ma sekret puli zdjęć (`photosSecretName`): plik puli zdjęć
     (`DEMO_PHOTOS_ENV_FILE`, domyślnie `~/.config/shop/demo-photos.env`) ma cztery zmienne odczytu (brak: kod 2);
   - **dysk.** Wolne miejsce każdego węzła (kubelet, `/api/v1/nodes/<węzeł>/proxy/stats/summary`) da się odczytać jako
     liczbę (odczyt nieudany albo nieliczbowy to odmowa), a razem z miejscem, które zwalnia reset, jest co najmniej
     1,1 × `diskPeakGb` profilu (GB to 10^9 bajtów, jak w `load`). Reset zwalnia tabele Postgresa, które obcina
     (z indeksami i TOAST), i indeks (indeksy) wskazywany przez alias `products` wyszukiwarki, bo tylko ten reset usuwa
     (`ProductSearchIndexRebuilder::reset`); indeks osierocony albo poprzedni, którego usunięcie się nie udało, zostaje
     i się nie liczy, a bez aliasu wyszukiwarka zwalnia 0; nic innego się nie liczy. `seed` nie ma wymogu miejsca.
     Poza tym profil jest odrzucany, gdy samo wolne miejsce węzła (bez tego, co zwalnia reset) jest poniżej
     `--min-free-gb` (`demoData.minFreeGb`) z poleceniem CronJoba: Job odmówiłby startu (kod 74), a odmowa tutaj
     następuje przed usunięciem poprzedniego Joba. Dolny próg miejsca w czasie przebiegu ma sam Job (niżej).
2. **Pytanie.** Skrypt wypisuje host klastra, liczby produktów i zamówień w bazie teraz, profil docelowy, miejsce, które
   zwalnia reset, wolne miejsce węzłów (z progiem `minFreeGb` Joba), że sklep zostaje taki, jaki jest, i czeka na `tak` (bez `tak` odmowa, nic bez
   zmian).
3. **Generowanie.** Czyta aktywne Joby jeszcze raz (`active_jobs`; Job uruchomiony od sprawdzeń, także `demo-data-run`:
   odmowa, nic nie zmienione), potem dla profilu z sekretem puli zdjęć tworzy sekret `demo-photos` z czterech zmiennych
   odczytu (przez stdin, bez wartości w linii poleceń i wyjściu), usuwa Job poprzedniego przebiegu razem z podem (`--cascade=foreground --wait`) i tworzy nowy Job
   `demo-data-run` z CronJoba ze zmienną `DEMO_DATA_CONFIRM=<PROFILE>` (także dla `seed`: ten sam Job uruchamia wtedy
   `bin/seed-demo`) i czeka na jego koniec (`GENERATE_POLL` sekund, 30; do `activeDeadlineSeconds` Joba). Skrypt tylko
   czeka: niczego, co ma zostać po przebiegu, nie zbiera (zapis logów i metryk nie zależy od komputera operatora,
   „Logi i metryki”).
4. **Wynik.** Job `Complete`: kod 0. Job nieudany albo po czasie: kod 1 i komunikat z powodem z logu zakończenia poda
   (`/dev/termination-log`; bez poda: log w Grafana Cloud), z informacją, że reguła `shop-closed` nie została ruszona
   i czy dane są nietknięte (błąd przed utworzeniem Joba albo Job, który odmówił przed startem: kod 64 lub 74 w logu
   zakończenia, „nothing was started”) czy mogą być zastąpione w części. Krok, który ma własny cel
   (np. `reindex`), uruchamia się osobno.

Sekret `demo-photos` jest usuwany przy każdym wyjściu celu (także po błędzie, HUP, INT i TERM). Po zabiciu skryptu
sygnałem KILL zostaje; następny `generate` go zastępuje, a `status` go pokazuje.

Kody wyjścia: 0 Job zakończony; 1 odmowa, brak `tak` albo błąd; 2 złe argumenty albo środowisko.

Przerwany skrypt (sygnał, utrata połączenia, uśpiony komputer) niczego nie sprząta poza sekretem: Job działa dalej,
a `make status` pokazuje go jako aktywny; do jego końca kolejny `generate` odmawia.

CronJob `cart-purge-expired` działa w trakcie bez zmian: usuwa tylko wygasłe koszyki, których generator nie pisze.
CronJoby `rate-limit-check`, `queue-check` i `order-expiry` też: pierwszy zapisuje tylko klucz kontrolny w Redisie,
drugi tylko czyta kolejki wiadomości, a trzeci zmienia tylko zamówienia `new` po terminie (`ordering:expire-overdue`)
i płatności `pending` (`payment:close-abandoned`), a generator nie zapisuje ani jednych, ani drugich (zamówienia
anulowane albo opłacone i dalej, płatności `succeeded`; `docs/features/demo-data/spec.md`, P8).

### Cele `make -C infra/k8s open` i `close`

`make -C infra/k8s open GENERATE_PROBE_URL=<adresy> KUBE_DIR=<katalog>` i `make -C infra/k8s close` z tymi samymi
zmiennymi (zmienne sondy jak wyżej; `GENERATE_OPEN_WAIT` sekund, 300, na „otwarty”, `GENERATE_CLOSE_WAIT`, 120, na
„zamknięty”). Zmieniają serwer, więc agent uruchamia je po zwykłym poleceniu użytkownika w rozmowie, które nazywa
operację i host (bez profilu danych). Żaden nie ma warunków wstępnych: nie czytają Jobów, indeksów ani danych i nie
zakładają zamówienia próbnego. Oba są idempotentne.

- **`open`** usuwa regułę `shop-closed` (jeśli jest) i czeka, aż sonda poda „otwarty” od każdego adresu. Kod 0 otwarty;
  1 reguły nie dało się usunąć albo sonda nie poda „otwarty” w limicie (reguły już nie ma, ponowne `open` kończy
  sprawdzenie); 2 złe argumenty.
- **`close`** zakłada regułę `shop-closed` (zastępuje istniejącą; jedyny wariant, „Stan sklepu”), usuwa pody Traefika
  w `kube-system` (reguła nie przerywa połączeń, które Traefik już trzyma do API i sklepu, Z2), nie rusząc danych ani
  Jobów, i czeka, aż sonda poda „zamknięty” od każdego adresu. Kod 0 zamknięty; 1 reguły nie dało się założyć, podów
  Traefika nie dało się usunąć albo sonda nie poda „zamknięty” w limicie (reguła zostaje, „Sonda”); 2 złe argumenty.

### Job generatora na serwerze (chart)

- Profil `prod` włącza zawieszony CronJob `demo-data`: `demoData.profile` (`server`, drugi krok po przebiegu
  `medium`), stała chwila odniesienia `demoData.anchor` (ta sama dla obu profili, żeby ponowne generowanie dawało te
  same dane), `demoData.photosSecretName: demo-photos` (odwołania do sekretu są opcjonalne, żeby Job `seed` ruszył
  bez niego; brak zmiennych przy profilu ze zdjęciami wykrywa `bin/generate-demo` przed kasowaniem),
  `demoData.minFreeGb: 32`, limity czasu `medium` 6 h i `server` 24 h (U6), `terminationGracePeriodSeconds: 120`,
  zasoby `resources.demoData` (żądanie 500 m CPU i 1 GiB, limit 4 GiB; poza budżetem stanu ustalonego, bo to Job).
  Profile `ci` i `load` mają `minFreeGb: 2`.
- Kontener ma `PGOPTIONS=-c client_connection_check_interval=10s`: sesje bazy generatora same się kończą kilka
  sekund po zniknięciu klienta (Z11), także gdy kontener zostanie zabity bez sygnału (brak pamięci, eksmisja).
  Zapytanie kroku stanów ani `ANALYZE` nie piszą więc dalej po śmierci generatora.
- Schemat wartości przestaje odrzucać `demoData.enabled` z `image.requireDigests`. W zamian przy `requireDigests`
  wymaga niepustych `anchor` i `photosSecretName`, profilu `medium` albo `server` i `minFreeGb` co najmniej 10.
- Kontener uruchamia skrypt chartu `files/scripts/demo-data.sh` (obraz api), który:
  1. odmawia bez zmian (kod 64), gdy `DEMO_DATA_CONFIRM` nie jest nazwą profilu CronJoba ani słowem `seed`. Zmienną
     ustawia tylko cel `generate` (oraz `load` i test dymny na k3d), więc Job utworzony ręcznie z CronJoba
     (`kubectl create job --from`) niczego nie kasuje;
  2. odmawia bez zmian (kod 74), gdy wolne miejsce (`df -Pk /`, Z3) jest poniżej `minFreeGb` albo odczyt się nie udał
     albo nie jest liczbą; dla `seed` nie ma progu, tylko wymóg liczbowego odczytu (nieczytelny odczyt to kod 74);
  3. uruchamia w osobnej grupie procesów `bin/generate-demo --profile=… --anchor=… --force-reset` (dla `seed`:
     `bin/seed-demo`) i co `DEMO_DATA_SPACE_POLL` sekund (30) czyta wolne miejsce; co dziesiąty odczyt wypisuje;
  4. przy wolnym miejscu poniżej `minFreeGb` (nie dla `seed`), trzech nieudanych odczytach z rzędu albo odczycie
     nieliczbowym zatrzymuje wyłącznie grupę procesów generatora (także polecenie działające właśnie na pierwszym planie)
     i kończy się kodem 75. Sesje bazy generatora kończą się same (`PGOPTIONS`); sesji `api` i `worker`, innych
     podów ani usług skrypt nie rusza;
  5. to samo zatrzymanie wykonuje po sygnale TERM (limit czasu Joba, usunięcie poda);
  6. na końcu każdej ścieżki zapisuje jedną linię powodu (`exit <kod>: <powód>`) do `/dev/termination-log`, którą
     `generate` pokazuje w komunikacie błędu.
- **Generator na otwartym sklepie.** Kolejność kroków opisuje nagłówek `apps/api/bin/generate-demo`. Zamówienie
  złożone w trakcie nie przerywa generatora: sekwencja numerów zamówień jest przesunięta za zakres generatora zaraz po
  resecie, więc numer klienta nie koliduje z numerem generatora. Dane są w trakcie niepełne (przyjęte); weryfikacja
  traktuje zamówienia spoza zakresu generatora jako cudze, ale sprawdza ich spójność (`docs/features/demo-data/spec.md`,
  W13).
- **Zapas po zatrzymaniu.** Strażnik zatrzymuje zapis przy 32 GB wolnego (29,8 GiB): tuż powyżej progu alertu
  `NodeDiskFull` (15% z 192,9 GiB, czyli 28,9 GiB) i powyżej progów, przy których Elasticsearch przestaje
  przydzielać shardy (10% wolnego, 19,3 GiB) i blokuje zapis (5%), oraz progu eksmisji kubeleta. Między dwoma
  odczytami (30 s) generator dopisuje co najwyżej kilka GB (tempo `medium`: około 10 GB danych w pół godziny), a WAL
  Postgresa do 1 GB, więc zostaje ponad 20 GiB. Działania naprawcze potrzebują mniej niż 2 GiB i same zwalniają
  miejsce: seed zaczyna od `TRUNCATE` (pliki tabel znikają od razu), a przebudowa indeksu najpierw usuwa indeksy bez
  aliasu (Z5). `generate` liczy wolne miejsce razem z tym, co zwalnia reset, więc ponowny przebieg tego samego
  profilu rusza tylko wtedy, gdy się zmieści; decyzję (inny profil, zwolnienie miejsca) podejmuje użytkownik.
- **Seed bez progu miejsca.** Seed zaczyna od `TRUNCATE` i potrzebuje mniej niż 2 GiB, więc ani `generate`, ani Job nie
  stosują do `PROFILE=seed` progu miejsca (`minFreeGb`, `diskPeakGb`; wymagany jest tylko liczbowy odczyt miejsca),
  a strażnik w Jobie seeda nie zatrzymuje go z powodu progu (zatrzymują go nieudane i nieliczbowe odczyty oraz TERM).
  Ryzyko: poniżej górnej granicy (high watermark) Elasticsearcha (zajęte 90%, na serwerze około 20,7 GB wolnego) nowy
  indeks seeda może nie dostać shardu, dopóki Elasticsearch nie odświeży informacji o dysku
  (`cluster.info.update.interval`, 30 s): taka próba kończy się błędem, a ponowienie przechodzi.
- Wdrożony profil to deklaracja w repo: zmiana profilu to PR z wartościami i zwykłe wdrożenie. Sama zmiana nie rusza
  danych: zastępuje je dopiero `generate` po zgodzie.

CronJob `load` (chart, wszystkie profile: `prod`, `ci` i `load`): zawieszony, obraz k6 przypięty digestem w `images.k6`
(ten sam co w `load/k6.sh`; pilnuje tego `check`), skrypty z ConfigMapy renderowanej z `load/` (dowiązanie w `files/`,
jak `default.vcl`), adresy usług klastra (`http://store:3000`, `http://api`), `STORE_ORIGIN` z domeny, bez sekretów
i bez tokenu konta usługi, `backoffLimit: 0`, init container `api-reachable` (Z1). Ten sam CronJob posłuży pomiarowi
obciążenia na serwerze w etapie 2. `load/smoke.js` obejmuje stronę główną, listing kategorii, stronę produktu,
wyszukiwarkę z filtrem i bez, koszyk i checkout gościa jednej sztuki z rozpoczętą płatnością; każda odpowiedź inna niż
oczekiwana kończy Job błędem. Checkout zostawia w danych jedno zamówienie `load-<n>@example.com`, które wygasa jak
każde nieopłacone.

### Seed i zmiana profilu

- **Do seeda:** `generate PROFILE=seed`: ten sam przebieg i ten sam Job (`bin/seed-demo`), minuty, bez pliku puli
  zdjęć i bez wymogu miejsca. `TRUNCATE` seedów zwalnia miejsce tabel od razu, przebudowa indeksu usuwa stary indeks.
  Konta generatora w Keycloaku zostają (wyłączone, bez poświadczeń; reset seedów ich nie rusza) do następnego
  `accounts`, które je uzgadnia.
- **Do `medium` z `server`:** PR z `demoData.profile: medium`, wdrożenie, potem `generate PROFILE=medium`. `make -C
  infra/k8s accounts PROFILE=medium` usuwa wtedy do 900 tys. kont pojedynczymi wywołaniami; czas jest niezmierzony.

### Logi i metryki

Zapis powstaje w klastrze i poza serwerem, bez udziału komputera operatora i bez sesji SSH:

- **Pełny log Joba i metryki** zbiera na bieżąco Alloy i wysyła do Grafana Cloud (logi podów; metryki węzła
  z node-exportera, pamięć i CPU kontenerów, restarty). Ta kopia nie zależy od rotacji logu kontenera (10 MiB na
  plik; przebudowa indeksu przy 10 mln produktów loguje postęp co partię i przekracza ją wielokrotnie), od istnienia
  poda ani od restartu serwera (Z10). Retencja planu to 14 dni.
- **Linia powodu** w stanie poda (`/dev/termination-log`) i odczyty strażnika (wolne miejsce co 5 minut) w logu Joba:
  czytelne z klastra, dopóki istnieje pod Joba; `generate` niczego z Jobów poza poprzednim `demo-data-run` nie usuwa.

Raport z przebiegu powstaje z Grafana Cloud po przebiegu, w dowolnej chwili w czasie retencji: sesja prowadząca
eksportuje pełny log i szczyty metryk i zapisuje raport w `docs/reports/` (czasy kroków z linii `[OK]` generatora,
rozmiary tabel, indeksów i Elasticsearcha odczytane po przebiegu, szczyt dysku, szczyty pamięci i CPU, restarty kontenerów, wynik weryfikacji; liczby
opisują ten serwer i ten profil). Przebieg `medium` na serwerze sprawdza przed przebiegiem `server`, że log Joba
w Grafana Cloud jest kompletny (od pierwszej linii do końcowej linii `exit <kod>: <powód>`, z liniami `[OK]` wszystkich
kroków; Alloy pomija linie `DETAIL:` i `STATEMENT:`). To nie dowodzi kompletności przy wielkości logu `server`.

Funkcje odczytu pliku puli zdjęć, tworzenia sekretu, rozmiarów i miejsca, które zwalnia reset, są we wspólnym pliku
`scripts/demo-data-lib.sh`, używanym przez `load.sh` i `generate.sh`.

### Ochrona przed przypadkowym uruchomieniem

- CronJob `demo-data` jest zawieszony, a Argo CD przywraca zawieszenie (`selfHeal`).
- Job bez `DEMO_DATA_CONFIRM` kończy się kodem 64 bez zmian (także utworzony ręcznie albo z interfejsu Argo CD).
- Cel `generate` wymaga zgody użytkownika w rozmowie i słowa `tak`; profil musi być tym z wdrożonych wartości.
- `make -C infra/k8s rerun` odmawia Joba z etykietą generatora `app.kubernetes.io/name: demo-data` kodem 3 i wskazuje
  `make generate` (`rerun` odtworzyłby Job razem z `DEMO_DATA_CONFIRM`).
- Jedyną ochroną przed dwoma generatorami naraz jest stała nazwa Joba `demo-data-run` („Stan sklepu”).

### Kolejne wdrożenia

- Dane zostają w wolumenach `local-path`; `initialize` ich nie rusza (Z6), `migrate`, `purge-caches` i `backfill`
  działają jak dziś.
- Wdrożenie nie powinno zaczynać się w trakcie generowania: restartuje pody, których generator potrzebuje (Z4).
  Wdrożenie przy zamkniętym sklepie jest możliwe (reguła zostaje), ale po nieudanym przebiegu dane są niepełne
  i Job `initialize` może skończyć się błędem stanu mieszanego bez zmian (Z6) i zatrzymać synchronizację przed
  `purge-caches` i `backfill`; po udanym generowaniu albo seedzie domyka ją kolejne wdrożenie albo ręczna
  synchronizacja aplikacji `shop` w Argo CD (krok użytkownika). Po błędzie wymagającym poprawki kodu kolejność to:
  seed, wdrożenie poprawki, ponowne generowanie.
- `make -C infra/k8s status` pokazuje dodatkowo ostatnią linię logu najnowszego Joba `initialize` (liczby wierszy).
- Sprawdzenie pierwszego wdrożenia po generowaniu (po `medium` i po `server`): aplikacje `Synced` i `Healthy`,
  Joby wersji `Complete`, czas `initialize` z kolumny `DURATION`, liczby z jego logu zgodne z danymi profilu (plus
  zamówienia złożone od tamtej pory). Wynik trafia do raportu. `initialize` dłuższe niż
  5 minut na danych `server` to zgłoszenie do backlogu (limit Joba to 30 minut).
- Rozmiarów `storage.*` w `prod` nie zmieniamy: `volumeClaimTemplates` StatefulSetu są niezmienne, a `local-path`
  i tak ich nie egzekwuje.
- Migracja na tabeli z milionami wierszy musi zmieścić się w limicie Joba `migrate` (30 minut); ocena należy do
  przeglądu każdej przyszłej migracji.

## Scenariusze awarii

Odzyskiwanie jest ręczne (U8): `make status`, potem decyzja użytkownika. `generate` nie zmienia stanu sklepu, więc
żaden wiersz poniżej nie zostawia sklepu zamkniętego ani otwartego z powodu generowania.

| Zdarzenie | Co się dzieje | Dalsze kroki |
|---|---|---|
| Przerwany skrypt, utrata połączenia albo uśpienie komputera operatora | Job działa dalej, strażnik i zbieranie logów działają w klastrze | `make status`; do końca Joba kolejny `generate` odmawia |
| Drugi `generate` w trakcie przebiegu | Odmowa bez zmian (Job `demo-data-run` aktywny) | Poczekać na koniec przebiegu (`make status`) |
| `generate` przerwany po `tak`, przed usunięciem Joba poprzedniego przebiegu | Dane nietknięte, Job poprzedniego przebiegu zostaje | Decyzja użytkownika |
| `generate` przerwany po usunięciu Joba poprzedniego przebiegu | Dane mogą być zastąpione w części | `make status`, log z Grafana Cloud, decyzja użytkownika |
| Usunięty albo zabity pod Joba (brak pamięci, eksmisja, limit czasu) | Job kończy się błędem i nie startuje ponownie (Z9); przy TERM skrypt zatrzymuje generator; sesje bazy generatora kończą się same także po zabiciu bez sygnału (Z11) | Dane niepełne; log z Grafana Cloud; decyzja użytkownika |
| Restart Postgresa, Elasticsearcha albo Keycloaka w trakcie | Krok generatora kończy się błędem (przebudowa indeksu ponawia tylko błędy przejściowe), Job kończy się błędem | Jak wyżej |
| `worker-indexing` stoi albo nie ma gotowej repliki w kroku indeksowania | `catalog:reindex --async --wait` kończy się po braku postępu kodem 1, alias zostaje na starym indeksie, krok i Job kończą się błędem | Przywrócić `worker-indexing` (`make status`); przebudowę indeksu można wykonać osobno (`make reindex`) |
| Restart serwera w trakcie Joba | Job kończy się błędem, jego pod i log kontenera znikają (Z10); sekret puli zdjęć zostaje | Log z Grafana Cloud; sekret zastępuje następny `generate`; decyzja użytkownika |
| Awaria Cloudflare albo sieci operatora w trakcie sondy `close` albo `open` | Odczyt nieudany, ponawiany do limitu, potem kod 1 | `close`: reguła jest założona, ponowne `close` kończy sprawdzenie; `open`: reguła jest usunięta, ponowne `open` kończy sprawdzenie |

Automatyczne aktualizacje serwera nie restartują go same (`unattended-upgrades` bez automatycznego restartu).

## Przebieg na serwerze

Kroki sesji prowadzącej po zmergowaniu epiku; każdy krok ze zgodą jest osobną zgodą użytkownika w rozmowie.

1. Wdrożenie `main` (polecenie i zatwierdzenie użytkownika); `status`.
2. Użytkownik podaje stan automatycznej kopii OVH; trafia do raportu jako fakt (U3).
3. `generate PROFILE=medium` (zgoda), po wdrożeniu i weryfikacji L9 z „Wymagane przed startem”. Weryfikacja danych
   osobnym krokiem (`make measure MEASURE_STAGES=w13`, zgoda na okno pomiarowe). Eksport logu
   i metryk z Grafana Cloud, sprawdzenie kompletności logu, raport `medium` na serwerze. Przegląd sklepu i panelu.
4. Analiza przed `server`: czas `medium` na serwerze × 10 wobec limitu 24 h, rozmiary `medium` × 10 (produkty)
   i × 5 (zamówienia) wobec wolnego miejsca, szczyty pamięci Postgresa i Elasticsearcha wobec limitów, restarty
   kontenerów. To projekcja do decyzji użytkownika, nie weryfikacja.
5. PR z `demoData.profile: server`; jego wdrożenie jest pierwszym wdrożeniem po generowaniu `medium` (sprawdzenie
   z „Kolejne wdrożenia”).
6. `generate PROFILE=server` (zgoda). Eksport logu i metryk z Grafana Cloud, raport `server` na serwerze.
7. Następne zwykłe wdrożenie (np. PR raportu): sprawdzenie na danych `server`.

## Model zagrożeń

- **Aktywa.** Dane sklepu na serwerze przed przypadkowym zastąpieniem; dostępność i spójność publicznego demo; dane
  dostępu do puli zdjęć; dysk serwera.
- **Drogi w zakresie i sprawdzenia:**
  - przypadkowe albo powtórne generowanie: „Ochrona przed przypadkowym uruchomieniem”; testy: render (`suspend`),
    Job bez `DEMO_DATA_CONFIRM` (kod 64, dane bez zmian), `generate` bez `tak`, `rerun` Joba generatora;
  - sklep zamknięty albo otwarty wbrew woli użytkownika: `generate` nie rusza reguły; zamyka i otwiera wyłącznie
    użytkownik poleceniami `close` i `open` (zwykłe polecenie, bez warunków wstępnych), a reguła jest poza chartem i bez
    śledzenia Argo CD; testy: `generate` nie tworzy ani nie usuwa reguły (także po błędzie Joba), `open` i `close` bez
    warunków wstępnych, test dymny z ciągłym ruchem przez ingress w trakcie generowania;
  - zapełnienie dysku: strażnik w podzie niezależny od komputera operatora, zatrzymanie całej grupy procesów,
    sesje bazy kończone przez serwer po zniknięciu klienta; testy skryptu z podstawionym `df` (próg, odczyt nieudany,
    odczyt nieliczbowy), z poleceniem generatora na pierwszym planie i z sygnałem TERM;
  - wyciek danych dostępu do puli zdjęć: tylko cztery zmienne odczytu, sekret na czas przebiegu, usuwany przy każdym
    wyjściu `generate` (także INT i TERM); testy jak w `load` (brak wartości w wyjściu i linii poleceń);
  - Job k6 bez sekretów i tokenu; ruch tylko do usług przestrzeni.
- **Stan obecny bez zmian.** Hasło administratora Keycloaka we wspólnym sekrecie stosu (#485).
- **Poza zakresem.** Utrata serwera albo dysku: kopie restic są wyłączone (U3), a dane generatora odtwarza ponowne
  generowanie z tym samym profilem i chwilą odniesienia; zamówienia złożone po generowaniu i zmiany z panelu nie
  mają kopii w klastrze.

## Poza zakresem

- Pomiar obciążenia k6 na serwerze (cel `measure`, zamówienia z pomiaru, wyniki): etap 2, na CronJobie `load`.
- Kopie restic przy dużej bazie (weryfikacja bez drugiej kopii bazy, limity, R2 ponad 10 GB): #484.
- Zmiana zasobów i ustawień Postgresa i Elasticsearcha w `prod`: po raportach z serwera.
- Poprawki wydajności listingu, wyszukiwarki i panelu przy dużym katalogu: epiki z tablicy (#781).
- Pomiar `full` na k3d: odłożony (U1).
- Stały SealedSecret puli zdjęć (U5).

## Kryteria akceptacji

1. Render `prod` zawiera zawieszony CronJob `demo-data` (`backoffLimit: 0`, limity czasu `medium` 6 h i `server`
   24 h, `terminationGracePeriodSeconds: 120`, zasoby `resources.demoData`, sekret puli tylko w jego kontenerze
   i opcjonalny) i zawieszony CronJob `load` (obraz z digestem, bez sekretów, `automountServiceAccountToken: false`);
   CronJob `load` renderuje się we wszystkich profilach (`prod`, `ci`, `load`). Schemat odrzuca `prod` bez `anchor`,
   bez `photosSecretName`, z profilem innym niż `medium` i `server` albo z `minFreeGb` poniżej 10. Selftest łapie
   CronJob `demo-data` i `load` bez `suspend` oraz skrypt Joba bez sprawdzenia `DEMO_DATA_CONFIRM` i bez strażnika
   miejsca.
2. Skrypt `demo-data.sh` (testy z podstawionymi poleceniami): `DEMO_DATA_CONFIRM` puste albo inne niż profil i `seed`
   daje kod 64 i nic się nie uruchamia; `seed` uruchamia `bin/seed-demo`, profil `bin/generate-demo`; za mało miejsca
   (profil; `seed` nie ma progu) albo nieudany albo nieliczbowy odczyt przed startem (także `seed`) kod 74; spadek
   poniżej progu w trakcie (profil, nie `seed`), trzy nieudane odczyty z rzędu i odczyt nieliczbowy zatrzymują grupę
   procesów generatora razem z poleceniem działającym na pierwszym planie i niczego poza nią, kod 75; sygnał TERM robi
   to samo; kod generatora przechodzi na wyjście; linia powodu trafia do `/dev/termination-log` na każdej z tych
   ścieżek. Kontener CronJoba ma `PGOPTIONS` z `client_connection_check_interval`; na działającym stosie sesja procesu
   PHP z tą zmienną kończy się po zabiciu klienta sygnałem KILL w trakcie długiego zapytania (Z11).
3. `generate` odmawia bez zmian (testy skryptu na atrapach `kubectl`): brak albo zły `PROFILE`, profil inny niż
   w CronJobie, brak `tak`, aktywny Job `demo-data-run` (Job zakończony jest zastępowany; aktywny tuż przed nowym Jobem
   nie jest usuwany), brak pliku puli zdjęć albo zmiennej odczytu (tylko gdy CronJob ma sekret puli i profil nie jest
   `seed`), za mało miejsca (wolne miejsce węzła plus to, co zwalnia reset, poniżej 1,1 × `diskPeakGb`, albo samo wolne
   miejsce poniżej `minFreeGb` CronJoba; `seed` bez wymogu; nieczytelny `--min-free-gb`), nieczytelny odczyt miejsca węzła, nieczytelny odczyt tego, co zwalnia reset (profil inny niż `seed`), brak
   `KUBE_DIR`. Inne Joby przestrzeni, niegotowy workload i istnienie reguły `shop-closed` nie są powodem odmowy.
4. `generate` na ścieżce poprawnej (profil i `seed`): po `tak` tworzy sekret (gdy wymagany), usuwa zakończony Job
   `demo-data-run` i tworzy nowy z `DEMO_DATA_CONFIRM`, czeka na niego i usuwa sekret przy wyjściu; kod 0. Nie tworzy,
   nie zastępuje ani nie usuwa reguły `shop-closed`, nie restartuje Traefika i nie woła `open` ani `close`. Job
   nieudany (także bez poda) albo po czasie, kod 75 Joba: kod 1, sekret usunięty, komunikat z powodem, że reguła nie
   została ruszona, i czy dane są nietknięte. Sekret jest usunięty także po HUP, INT i TERM.
5. `open` usuwa regułę `shop-closed`, gdy jest, bez czytania Jobów, indeksów ani danych, i kończy kodem 0 po „otwarty”
   od każdego adresu sondy; bez reguły też kończy kodem 0; sonda bez „otwarty” albo reguła, której nie da się usunąć,
   to kod 1. `close` zakłada regułę (zastępuje istniejącą; jeden wariant), usuwa pody Traefika (testy: kolejność i błąd
   kroku) i kończy kodem 0 po „zamknięty” od każdego adresu sondy; sonda bez „zamknięty” to kod 1 z regułą na miejscu. Brak adresów sondy albo `KUBE_DIR`: kod 2.
6. Wartości `DEMO_PHOTOS_*` nie pojawiają się w wyjściu (także z `sh -x`) ani linii poleceń; token zapisu nie trafia
   do klastra (testy jak dla `load`). Reguła `shop-closed`, Job `demo-data-run` i sekret nie mają etykiet ani adnotacji
   śledzenia Argo CD.
7. Test dymny k3d (`make -C infra/k8s smoke`, także w `deploy.yml`, bez pliku puli zdjęć) w ostatniej fazie uruchamia
   `generate PROFILE=small` z ruchem przez ingress bez przerwy: wszystkie żądania dostają 200 (`generate` nie zamyka
   sklepu), Job `demo-data-run` jest `Complete`, liczby to liczby seeda i profilu, a reguły `shop-closed` nie ma; potem
   `close` i `open` zamykają i otwierają sklep. `SMOKE_BREAK=demo-data` (nieudany generator): `generate` kończy się
   kodem 1 i zostawia sklep otwarty, `close` go zamyka, `generate PROFILE=seed` kończy się kodem 0 i zostawia go
   zamkniętym, a `open` otwiera sklep na seedzie. Raport zawiera wynik obu ścieżek.
8. `rerun` odmawia Joba generatora (kod 3, komunikat wskazuje `make generate`); `reinitialize` nie sprawdza stanu
   sklepu i nie odmawia przy regule `shop-closed`, ale przed pytaniem odmawia (kod 1, „nothing was changed”), gdy Job
   `demo-data-run` jest aktywny (generator i seed zapisywałyby te same dane) albo nie da się go odczytać (testy).
9. `status` pokazuje, czy sklep jest zamknięty, Job `demo-data-run` i jego stan, aktywne Joby, pozostawiony sekret puli
   zdjęć i linię `initialize`.
10. `load` z `LOAD_DATA` działa jak przed wydzieleniem wspólnego pliku (istniejące testy `test_load_script.py`
    przechodzą bez zmiany asercji poza utworzeniem Joba z `DEMO_DATA_CONFIRM`).
11. `make -C infra/k8s check` przechodzi; nowe przypadki selftestu kończą `check` błędem (wynik obu uruchomień
    w raporcie zadania).
12. Dokumentacja z sekcji „Dokumentacja” opisuje stan po epiku, bez historii zmian; obie wersje `CLAUDE.md` mówią, że
    `generate` (a także `reinitialize` i `restore`) wymaga zgody użytkownika w rozmowie, która nazywa operację, host
    i (dla `generate`) profil, `open` i `close` wymagają zwykłego polecenia, które nazywa operację i host, a `rerun` nie
    ponawia Joba generatora; runbook podaje pełne polecenia celów `generate`, `open` i `close` i sprawdzenie
    wdrożenia po generowaniu. Żaden tekst nie przedstawia pełnej skali (10 mln produktów, 50 mln zamówień) jako
    zweryfikowanej ani automatycznej kopii OVH jako aktywnej, a liczby `server` i `full` są opisane jako ekstrapolacja.
Kroki z „Przebieg na serwerze” nie są kryteriami epiku: wykonuje je sesja po merge'u, za zgodą.

## Dokumentacja

Utrzymywana razem z kodem. Dokumenty, które opisują tę funkcję albo jej zasady:

- `docs/features/demo-data/spec.md`: P2 i W3 według U1, „Po epiku”, „Poza zakresem”, „Model zagrożeń” (CronJob
  także w `prod`), opis CronJoba (skrypt, `DEMO_DATA_CONFIRM`, strażnik miejsca).
- `docs/vision.md`: „Skala docelowa” (dane w skali na serwerze demo, pomiar `full` odłożony, brak weryfikacji pełnej
  skali) i „Dane demo”.
- `infra/k8s/README.md`: sekcja 11 (CronJoby, `generate`, `open` i `close` na serwerze: przygotowanie, polecenia, błędy
  i kody wyjścia, seed i zmiana profilu, scenariusze awarii, wdrożenie po generowaniu, logi w Grafana Cloud, adresy
  sondy przez Cloudflare).
- `infra/k8s/CLAUDE.md` i główny `CLAUDE.md`: `generate` na liście celów wymagających zgody z nazwą operacji, hosta
  i profilu, `open` i `close` po zwykłym poleceniu z nazwą operacji i hosta; `rerun` nie ponawia Joba generatora.
- `docs/features/deploy/spec.md` i `docs/features/deploy-ops/spec.md`: CronJoby `demo-data` i `load` w chartcie,
  zamknięcie sklepu a alerty, test dymny.
- `docs/adr/backups-observability.md`: klaster ma jedną, tymczasową NetworkPolicy (zamknięcie sklepu).
- Komentarze celów w `infra/k8s/Makefile` i nagłówki skryptów (`generate.sh`, `open.sh`, `close.sh`, `demo-data.sh`, `rerun.sh`).

## Ryzyka

- Czas `server` na tym serwerze jest nieznany. Postgres ma limit 2 GiB i ustawienia domyślne, a indeksy na losowych
  UUID przy 10 mln produktów nie mieszczą się w pamięci, więc czas może rosnąć szybciej niż liniowo. Odpowiedź:
  przebieg `medium` na serwerze, projekcja przed `server`, limit 24 h.
- Zachowanie sklepu przy 10 mln produktów jest niezmierzone (H1–H4 w specyfikacji DEMO-DATA). Weryfikacja po
  generowaniu potwierdza poprawność odpowiedzi, nie ich szybkość; `smoke.js` ma limit czasu scenariusza 30 s. Decyzję
  (powrót do `medium`, poprawki) podejmuje użytkownik.
- Przerwany generator zostawia dane niepełne; nic ich nie przywraca samo, a sklep zostaje taki, jaki był (U8: dłuższa
  niedostępność, gdy użytkownik zamknął sklep na czas generowania, jest przyjęta).
- Zamknięcie niepotwierdzone przez sondę (np. wyzwanie Cloudflare) zostawia sklep zamknięty: `close` kończy się kodem 1,
  reguła zostaje, a `open` ją usuwa.
- Sonda z komputera operatora przechodzi przez Cloudflare; jej kody spoza 502–504 i poniżej 500 są odczytem
  nieudanym, więc awaria Cloudflare zatrzymuje cel, a nie otwiera ani nie zamyka sklepu. Wyzwanie Cloudflare (403)
  jest dla niej kodem poniżej 500, czyli „otwarte”: skutki w „Sonda”; ochroną jest sprawdzenie adresów przed
  uruchomieniem (runbook).
- Konta generatora zostają w Keycloaku po powrocie do seeda; przejście z `server` do `medium` i `accounts` usuwa je pojedynczo.
- Retencja Grafana Cloud (14 dni) ogranicza czas na eksport pełnego logu i odczyt szczytów do raportu; po restarcie
  serwera w trakcie przebiegu to jedyna kopia logu. Kompletność logu `medium` nie dowodzi kompletności przy wielkości
  logu `server`.
- Brak przecieku ruchu po restarcie węzła (Z10) potwierdziła jedna próba na k3d; na serwerze nie był sprawdzany.
- Mapa strony podaje adres każdego produktu, a `robots.txt` pozwala na strony produktów, więc dane w skali sprowadzają
  ruch robotów po unikalnych stronach. Cache ISR sklepu zapisywany na dysku poda (ok. 262 KB na stronę produktu, limit
  `ephemeral-storage` 2 GiB) eksmitowałby jedyny pod sklepu co ok. 8 tys. stron; cache ISR tylko w pamięci, z limitem
  (`docs/features/product-page/spec.md`, „Cache ISR”, poprawka L9 z PR #800), nie zapisuje na dysk, a pamięć sklepu pod takim
  ruchem stabilizuje się poniżej limitu kontenera. Dlatego dane w skali trafiają na serwer dopiero po wdrożeniu tej
  poprawki i jej weryfikacji (warunek w „Wymagane przed startem”). Poza limitem cache zostaje lista rewalidowanych
  tagów Next (ok. 180 B na tag, do restartu poda); sklep nie woła `revalidateTag` z `next/cache` (blokada ESLint),
  więc ta lista się nie zapełnia przy żadnej liczbie produktów (product-page spec, „Cache ISR”).
- `count(*)` w `initialize` przy 10 mln produktów: obserwowane w krokach na serwerze, poprawka poza tym etapem.

## Wymagane przed startem

- PR #756 zmergowany do `main`.
- Plik `~/.config/shop/demo-photos.env` z czterema zmiennymi odczytu na komputerze, z którego idzie `generate`
  (istnieje; wartości nie przechodzą przez rozmowę).
- Przed krokami na serwerze: wdrożenie `main` z tym epikiem i zgody użytkownika z „Przebieg na serwerze”.
- Przed `generate` z profilem `medium` albo `server` na serwerze: wdrożona rewizja zawiera poprawkę L9 (PR #800: cache
  ISR tylko w pamięci, `docs/features/product-page/spec.md`, „Cache ISR”) i jej weryfikacja na serwerze przeszła. Warunek
  nie wymaga zakończenia ASH-V1 ani ABUSE-LIMITS, a zgoda na `generate` go nie zastępuje. Weryfikacja po wdrożeniu,
  wynik w komentarzu w #181:
  - odczyt bez zgody: `make -C infra/k8s status` pokazuje wdrożoną rewizję z poprawką i pod sklepu bez restartów;
  - próba po zgodzie użytkownika, jak inne sprawdzenia po wdrożeniu: 3000 żądań przez `https://<domena>/p/<slug>`
    z unikalnymi, nieistniejącymi slugami w formacie sluga produktu, najwyżej 10 na sekundę (więcej wpisów 404, niż
    mieści limit cache);
  - odczyt w Grafana Cloud (tylko do odczytu) w czasie próby i godzinę po niej: brak plików cache na dysku poda, czyli
    wolne miejsce węzła (`node_filesystem_avail_bytes`) spada o mniej niż 200 MB (bez poprawki próba zapisałaby ok.
    400 MB wpisów 404); pamięć kontenera `store` (`container_memory_working_set_bytes`) przestaje rosnąć i zostaje
    poniżej 1 GiB przy limicie 1536 MiB; liczba restartów poda sklepu (`kube_pod_container_status_restarts_total`)
    się nie zmienia.
