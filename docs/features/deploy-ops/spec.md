# DEPLOY-OPS: monitoring środowiska

Druga część środowiska wdrożeniowego (DEPLOY, `docs/features/deploy/spec.md`): logi, metryki i alerty w Grafana Cloud.
Klaster nie robi kopii zapasowych: dane demo nie mają wartości biznesowej, a po utracie serwera albo dysku odtwarza je
generator (`docs/vision.md`, „Wymagania niefunkcjonalne”).

Issues: #178
Zakres: `infra/k8s`, `docs/adr`, `CLAUDE.md`, `docs/vision.md`, `docs/features/deploy/spec.md`, `docs/features/hardening/spec.md`

## Cel i zakres

- Grafana Alloy (chart `k8s-monitoring`) w klastrze: logi podów, zdarzenia i metryki klastra do Grafana Cloud.
- Alerty w Grafana Cloud: nieudane wygaszanie zamówień, zajęty dysk węzła, brak sygnału z klastra, niegotowy albo
  brakujący workload sklepu.
- Logi w Grafana Cloud bez haseł, tokenów, nagłówków `Authorization`, ciasteczek sesyjnych i danych klientów
  (maskowanie w Alloy; źródło, którego nie da się zamaskować, jest wyłączone).

## Decyzje użytkownika

- Alerty: `OrderExpiryFailed`, `CronJobFailed` (pozostałe CronJoby uruchamiane harmonogramem), zajęty dysk węzła powyżej 85%, brak sygnału z klastra przez 15 minut i `WorkloadNotReady`
  (Deploymenty i StatefulSety w `shop`, w tym Redis, niedostępne repliki albo brak workloadu przez 10 minut); nieudana
  migracja, odsetek 5xx API i pamięć Redisa: `docs/features/ops-guards/spec.md`; długa transakcja Postgresa i brak połączenia
  eksportera z gotowym Postgresem (`PostgresExporterDown`) oraz nieudany Job wersji poza `migrate` (`ReleaseJobFailed`) niżej. Alerty
  z treści logów są poza zakresem. Planowane prace: ręczne wyciszenie w Grafana Cloud według runbooka, bez automatycznego
  mechanizmu.
- Logi wszystkich podów trafiają do Grafana Cloud (stos w regionie UE, 14 dni retencji), ale bez haseł, tokenów,
  nagłówków `Authorization`, ciasteczek sesyjnych i danych klientów: maskowanie albo wyłączenie źródła (O7).
- Brak kopii zapasowych danych sklepu: Shop jest projektem demonstracyjnym, dane nie mają wartości biznesowej i mogą
  zostać odtworzone generatorem (`make -C infra/k8s generate`, za zgodą użytkownika).

## Poza zakresem

- Sentry, trace'y i Sentry Performance (#180); własny Prometheus i Loki; dashboardy poza tymi, które daje
  Grafana Cloud dla Kubernetes.
- Alerty z treści logów (np. ostrzeżenia kanału `cache` przy awarii Redisa) i automatyczne wyciszanie alertów.
- Monitoring w lokalnym compose: to funkcja środowiska wdrożeniowego, compose się nie zmienia.
- Kopia klucza Sealed Secrets: zostaje u użytkownika (DEPLOY, D5).
- Zakup i konfiguracja konta Grafana Cloud, jego wartości sekretów i samo uruchomienie na serwerze: kroki runbooka
  „użytkownik” (serwer: #297).

## Decyzje

- **O5. Obserwowalność: chart `grafana/k8s-monitoring` 4.x jako aplikacja Argo CD.** Gotowe charty tylko dla platformy
  (DEPLOY, D2), jak Argo CD i Sealed Secrets: wersja chartu przypięta, obrazy z wartości domyślnych chartu (bez
  digestów, jak w aplikacji `sealed-secrets`; tag Alloy jest jawnie ten, którego oczekuje chart, żeby działał obraz
  sprawdzony testem maskowania). Aplikacje w `argocd/apps/`:
  - `prometheus-crds` (chart `prometheus-operator-crds`, tylko CRD, m.in. `PrometheusRule`; `ServerSideApply=true`, bo
    CRD przekraczają limit adnotacji zwykłego apply), fala −3;
  - `monitoring` (chart `k8s-monitoring` przypięty wersją 4.x, `valuesObject` w manifeście, przestrzeń `monitoring` z
    `CreateNamespace=true`, `SkipDryRunOnMissingResource=true`), fala 1, po `shop`: Alloy bez kont albo z błędnym
    tokenem nie blokuje wdrożenia sklepu.

  Fale: `prometheus-crds` −3, `sealed-secrets` −2, `secrets` −1, `shop` 0, `monitoring` 1. Chart 4.x instaluje Alloy
  Operator (Deployment i CRD `collectors.grafana.com`), a kolektor jest zasobem `kind: Alloy`; operator tworzy z niego
  DaemonSet Alloy `monitoring-alloy` (`presets: [daemonset, clustered]`, `alloy.mounts.varlog: true`, jeden pod na jedynym węźle; klastrowany, bo chart wymaga klastrowania dla DaemonSetu z `clusterMetrics`), więc nie ma go w renderze. Funkcje: `clusterMetrics` (kube-state-metrics,
  kubelet, cAdvisor), `hostMetrics` (node-exporter, `linuxHosts`), `clusterEvents`, logi podów wszystkich przestrzeni (`podLogsViaKubernetesApi`), logi systemowe węzła z journala (`nodeLogs`, O7). Cele
  `prometheus` (`grafana-metrics`) i `loki` (`grafana-logs`) w Grafana Cloud mają adresy i identyfikatory instancji
  w `valuesObject` manifestu `monitoring` (nie w wartościach `prod` chartu `shop`). Trzeci cel, `grafana-alerting`
  (typ `prometheus`), służy tylko regułom alertów (O6): `rules.enabled` z adresem API importu reguł Grafany stosu
  (`/api/convert`); żadna funkcja ani `selfReporting` nie wysyła do niego metryk. Tokeny są w sekrecie `grafana-cloud`
  (SealedSecret w przestrzeni `shop` w `environments/prod/secrets/`, `seal-secrets WHAT=grafana`): `GRAFANA_CLOUD_TOKEN`
  (token access policy `metrics:write` i `logs:write` dla metryk i logów) i `GRAFANA_ALERTING_TOKEN` (token konta
  serwisowego Grafany `shop-alloy-rules` dla reguł). Alloy czyta go z tej przestrzeni (`secret.create: false`,
  `secret.namespace: shop`, klucz wskazany w celu). RBAC kolektora i operatora jest w manifeście (`extraObjects`):
  - Alloy Operator działa tylko w przestrzeni `monitoring` (`ownNamespaceOnly: true`, `rbac.create: false`) z jedną Role
    w tej przestrzeni (`docs/adr/observability.md`); domyślny RBAC jego chartu to ClusterRole z zapisem sekretów klastra;
  - kolektor (zasób `Alloy` z `rbac.create: false`, konto usługi `monitoring-alloy`) ma własną ClusterRole tylko do odczytu
    (`get/list/watch`: węzły i `nodes/metrics`, usługi, endpointy, pody i `pods/log`, przestrzenie, zdarzenia,
    `PrometheusRule`), bez `secrets` i ConfigMap, oraz osobną Role w `shop` z `get/list/watch` tylko na
    `resourceNames: [grafana-cloud, shop-exporter]`; Alloy nie czyta `shop-secrets`.

  Metryki ograniczone listą dozwolonych, żeby zmieścić się w darmowym planie (10 tys. serii aktywnych). Do listy domyślnej chartu
  i metryk alertów dochodzą: `container_memory_rss` i `container_memory_cache` (nazwane w manifeście, żeby nowa wersja chartu nie
  zabrała ich z listy domyślnej), `node_pressure_*` węzła (PSI procesora, dysku i pamięci z node-exportera), `node_disk_*` węzła (8 metryk urządzenia blokowego: operacje, bajty, czasy, kolejka; domyślny filtr node-exportera pomija `loop`, `ram` i partycje) oraz metryki baz
  z dwóch eksporterów Alloy w `collectors.alloy.extraConfig` (`docs/features/runtime-config/spec.md`, D7):
  - `prometheus.exporter.postgres` łączy się rolą `exporter` (tylko `pg_monitor`, bez odczytu tabel sklepu) z `postgres.shop`
    i ma jawną listę kolektorów (`database`, `stat_bgwriter`, `stat_checkpointer`, `stat_database`, `wal`,
    `long_running_transactions`), nigdy `stat_statements`, więc tekst zapytań nie wychodzi z klastra. DSN to wartość typu `secret`
    z sekretu `shop-exporter` (klucz `POSTGRES_EXPORTER_DSN`; SealedSecret pieczętowany razem z `EXPORTER_DB_PASSWORD`, w profilu
    `ci` robi go chart), nigdy w ConfigMapie ani w tekście konfiguracji; z tego sekretu (klucz `REDIS_PASSWORD`, ta sama wartość co
    w `shop-secrets`) eksporter Redisa bierze hasło Redisa;
  - `prometheus.exporter.elasticsearch` (`elasticsearch.shop`, `all = true`) zbiera zdrowie klastra i statystyki węzłów, bez
    indeksów, shardów, migawek i ustawień;
  - każdy ma `prometheus.scrape` (60 s) i `prometheus.relabel`: lista rodzin metryk (27 Postgresa, 30 Elasticsearcha) i lista
    nazw etykiet (`labelkeep`; bez etykiet z tekstem zapytania ani adresu poda; bazy `template0` i `template1` odpadają).
    `pg_stat_activity_count` ma pięć etykiet grup sesji (rola, aplikacja, rodzaj backendu, stan, oczekiwanie), bo z mniejszej
    liczby wiersze różnych grup mają te same etykiety i sesje giną; wiersze zerowe bez sesji są odrzucane. Razem ok. 140 serii
    przy trzech bazach, jednym węźle i szacunku 40 grup sesji (test liczy je z list, a prawdziwy Postgres w `exporters.sh` sprawdza,
    że suma serii to liczba sesji);
  - niedostępna baza nie zatrzymuje Alloy: eksporter podaje `pg_up` albo `elasticsearch_node_stats_up` równe 0, a pozostałe
    metryki idą dalej. Brak sekretu `shop-exporter` albo klucza w nim zatrzymuje Alloy przy starcie, tak jak brak `grafana-cloud`.
  `check`: lista nie jest pusta i ma metryki alertów, pamięci i PSI; listy dozwolonych serii i etykiet eksporterów, lista
  kolektorów bez `stat_statements`, DSN spoza ConfigMapy i tekstu oraz przebieg prawdziwego Alloy bez baz (`scripts/exporters.sh`:
  Alloy działa, inne metryki i `pg_up` 0 docierają do odbiorcy, żadna etykieta spoza listy, hasło DSN nigdzie); RBAC renderu `monitoring` jak wyżej (dostęp do `secrets` daje tylko
  Role na `grafana-cloud` i `shop-exporter` w `shop`, związana tylko z kontem Alloy; podmiot powiązania to także grupa kont
  usług i nazwa użytkownika konta); budżet węzła liczy razem `shop` i `monitoring` (`spec.resources` zasobów `Alloy`,
  Deployment operatora, kube-state-metrics, DaemonSet node-exportera); `kubeconform` zna schemat `Alloy` (CRDs-catalog).
- **O6. Alerty jako kod.** Reguły to `PrometheusRule` w chartcie `shop` (`templates/00-alerts.yaml`), renderowane, gdy
  `alerts.enabled` (`prod: true`, `ci: false`, bo profil `ci` nie ma CRD); brak CRD w klastrze z `alerts.enabled` daje
  widoczny błąd synchronizacji, nie ciche zniknięcie reguł. Alloy (`mimir.rules.kubernetes` celu `grafana-alerting`)
  synchronizuje je przez API importu Grafany (`/api/convert/prometheus/config/v1/rules`, zgodne z API rulera; nagłówek
  `X-Grafana-Alerting-Datasource-UID: grafanacloud-prom`), więc w Grafanie są regułami zarządzanymi przez Grafanę
  w folderze `agent/shop/shop-alerts/…`, oznaczonymi jako provisioned (bez edycji w UI), a ich alerty idą przez
  Alertmanager Grafany. Ruler metryk stosu nie ma Alertmanagera (nowe stosy Grafana Cloud go nie dostają), więc jego alerty
  nie dochodziły do nikogo. Konto serwisowe `shop-alloy-rules` ma rolę podstawową `None` i role: odczyt i zapis reguł,
  ustawianie statusu provisioningu, odczyt źródeł danych, tworzenie, odczyt i zapis folderów. Metryki
  z kube-state-metrics: `kube_job_status_condition` (warunek `Failed`) i `kube_job_owner` (Job należy do CronJoba
  o dokładnej nazwie). Reguły:
  - `OrderExpiryFailed` (`critical`, grupa `shop-orders`; docs/features/async-reliability/spec.md, W9 i D4): Job CronJoba
    `order-expiry` (wygaszanie zamówień po terminie, zamykanie porzuconych płatności i retencja danych osobowych)
    z warunkiem `Failed`, nowszy niż ostatni sukces tego CronJoba; po nieudanym podzie, po którym ponowienie się udało,
    alert nie odpala; jedna instancja alertu bez względu na liczbę nieudanych Jobów (agregacja bez `job_name`); gaśnie po
    następnym udanym Jobie;
  - `CronJobFailed` (`warning`, grupa `shop-orders`): to samo dla pozostałych CronJobów uruchamianych harmonogramem
    (`sitemap-generate`, `cart-purge-expired`, `transfers-purge`), jedna instancja na CronJob (etykieta `cronjob`).
    Zdrowie tych CronJobów w Argo CD jest zawsze `Healthy` (nieudany przebieg nie blokuje wdrożenia,
    `docs/features/deploy/spec.md`), więc awarię widać tylko tu; to samo dotyczy `order-expiry` i `OrderExpiryFailed`. Zawieszone CronJoby (`demo-data`, `reindex`, `load`)
    uruchamia operator, a wynik podaje ich cel `make`;
  - `ReleaseJobFailed` (`warning`, grupa `shop-orders`): Job wersji `garage-init`, `keycloak-config`, `initialize` albo
    `purge-caches` (ta sama lista co Joby wersji w `jobs.yaml` poza `migrate`, który ma `MigrationJobFailed`) z warunkiem
    `Failed`: ponowienia wyczerpane albo przekroczony `activeDeadlineSeconds`, np. Job utknął na wywołaniu poza bazą, którego
    `PostgresTransactionTooLong` nie widzi. Wdrożenie czeka tylko na `/health` API (fala 1), a metryk Argo CD nie zbieramy,
    więc bez niego nieudany Job fal 2 i 3 zostawiał tylko stan `Degraded` aplikacji; jedna instancja na Job, trwa do
    usunięcia nieudanego Joba;
  - `NodeDiskFull`: system plików węzła (node-exporter, `node_filesystem_avail_bytes` i `node_filesystem_size_bytes`,
    bez systemów tymczasowych) zajęty w ponad 85% przez 10 min;
  - `ClusterSilent`: brak metryk z klastra przez 15 min (`absent` metryki, którą kube-state-metrics wysyła zawsze, np.
    `kube_node_info`);
  - `PostgresTransactionTooLong` (`warning`, grupa `shop-cluster`): najstarsza otwarta transakcja Postgresa
    (`pg_long_running_transactions_oldest_timestamp_seconds` z eksportera Alloy) trwa ponad 60 min przez 5 min: zapytanie,
    które utknęło na złym planie, albo sesja pozostawiona w transakcji; krok generatora danych dłuższy niż godzina też go
    odpala;
  - `PostgresExporterDown` (`warning`, grupa `shop-cluster`): przez 15 min eksporter Postgresa w Alloy nie ma połączenia
    z bazą (`pg_up` równe 0 albo brak serii `pg_up{job="integrations/postgres"}`), choć pod `postgres` jest gotowy i metryki
    klastra docierają. Bez niego `PostgresTransactionTooLong` milczałby po cichu, a baza, która odrzuca nowe połączenia
    (wszystkie zajęte, zła rola), nie wywoła `WorkloadNotReady` (próba gotowości `pg_isready` nie otwiera połączenia).
    Niegotowy Postgres zgłasza `WorkloadNotReady`, cichy klaster `ClusterSilent`;
  - `WorkloadNotReady`: przez 10 min Deployment w przestrzeni `shop` ma mniej dostępnych replik niż oczekiwanych
    (`kube_deployment_status_replicas_available` < `kube_deployment_spec_replicas`) albo StatefulSet mniej gotowych niż
    oczekiwanych (`kube_statefulset_status_replicas_ready` < `kube_statefulset_replicas`), w tym Redis; albo
    oczekiwanego workloadu nie ma: szablon reguły generuje `absent` metryki każdego Deploymentu i StatefulSetu, który
    renderuje chart (lista z tego samego renderu, więc nowy workload dostaje regułę sam), przy obecnych metrykach
    klastra (`kube_node_info`), żeby cisza całego klastra była tylko `ClusterSilent`. Workload świadomie zeskalowany do
    zera nie odpala części o replikach.

  Powiadomienia: punkt kontaktowy e-mail w Alertmanagerze Grafany, domyślny w drzewie powiadomień (krok runbooka
  „użytkownik”). Planowane prace wyciszamy ręcznie w Grafana Cloud (silence na czas prac, procedura w runbooku), bez automatycznego mechanizmu.
  Reguły mają testy `promtool test rules` (obraz `prom/prometheus` przypięty digestem) w `check`: każdy alert odpala
  w swoim scenariuszu i milczy, gdy wszystko jest zdrowe; `OrderExpiryFailed` milczy też, gdy ponowienie po nieudanym podzie się
  udało i gdy po wczorajszym błędzie dziś jest sukces; `NodeDiskFull` milczy przy 85% i krótkim skoku; `PostgresTransactionTooLong` milczy przy transakcji 50-minutowej;
  `PostgresExporterDown` odpala przy `pg_up` 0 i przy braku serii, milczy przed upływem 15 min, przy niegotowym Postgresie
  i przy ciszy klastra; `ReleaseJobFailed` milczy przy Jobie w toku i przy nieudanym `migrate`;
  `WorkloadNotReady` odpala przy niedostępnej replice i przy zniknięciu workloadu, milczy przy niedostępności krótszej niż
  10 min, przy workloadzie zeskalowanym do zera i przy ciszy całego klastra.
  Sklep zamknięty (`make -C infra/k8s close`, przełączenie polityki `public-entry`) nie odpala
  `WorkloadNotReady`: pody działają i są gotowe, a polityka odcina tylko ruch z Traefika do API, Varnisha i sklepu (hosty
  odpowiadają 502); Alloy z `monitoring` sięga do portów swoich celów (5432, 9200, 6379, 15692, 9180 i 9464) przez wiersze
  tabeli przepływów zawsze (metryki okna generatora, reindeksu i pomiaru programu PERF). Miejsce
  sprawdza tylko `generate` przed startem, więc pełny dysk w trakcie generowania może uruchomić `NodeDiskFull` (85% zajętego
  miejsca); ewentualne wyciszenie alertów na czas przebiegu robi ręcznie użytkownik.
- **O7. Logi bez sekretów i danych klientów.** Alloy przetwarza każdą linię przed wysłaniem: te same etapy
  (`destinations.grafana-logs.logProcessingStages`, jeden blok na destynacji, przez którą idą logi podów i zdarzeń
  klastra), reguły odkrywania
  (`extraDiscoveryRules`) w `valuesObject` aplikacji `monitoring`, jedno źródło reguł. Zasady:
  - maskowanie we wszystkich źródłach (zamiana na `[REDACTED]`): wartości nagłówków `Authorization`, `Cookie`,
    `Set-Cookie`; tokeny `Bearer` i JWT (`eyJ…`); wartości kluczy JSON, logfmt i parametrów zapytań, których nazwa
    zawiera `password`, `passwd`, `secret`, `token`, `session`, `api_key`, `authorization` albo `cookie` (m.in.
    `access_token`, `refresh_token`, `id_token`, `client_secret`), oraz kluczy `code`, `code_id`, `code_verifier`
    i `username`; hasła w adresach `schemat://użytkownik:hasło@host`; adresy e-mail; adresy IPv4 i IPv6 (adres klienta to dana
    osobowa; adresy podów też giną, to akceptowalny koszt); parametry zapytań SQL w komunikatach Doctrine (`with params
    […]`), bo zawierają dane zamówień i adresy;
  - linie Postgresa `DETAIL:` i `STATEMENT:` są odrzucane (wartości kluczy i treść zapytań z danymi klientów);
  - w głównym komunikacie błędu Postgresa (log Postgresa i komunikat Doctrine w logu API) każdy literał w cudzysłowie poza tym po
    nazwie obiektu (`constraint`, `column`, `relation`, `table`, `index`, `type`, ...) jest zastępowany do końca linii (napisu
    JSON), a linie kontynuacji wartości wielowierszowej w kontenerze `postgres` w całości; nazwy ograniczeń i kolumn zostają;
  - wyłączone źródła (nie da się zagwarantować maskowania): Mailpit (adresaci i tematy wiadomości); lista wyłączonych
    jest w regułach odkrywania i w teście;
  - nowe źródło bez osobnej reguły dostaje maskowanie ogólne; wyłączenie kolejnego źródła to dopisanie go do listy.

  Test w `check` uruchamia Alloy (obraz w wersji, którą instaluje przypięty chart, przypięty digestem) z etapami
  wyciągniętymi z manifestu `monitoring` na korpusie próbek logów każdego źródła w ich formacie (JSON Monologa `api`
  z wyjątkiem Doctrine, zdarzenie logowania Keycloaka, błąd Postgresa z `DETAIL`, log `store`, dostęp nginx panelu,
  imgproxy, zdarzenie klastra) z podłożonymi sekretami, e-mailami, adresami i IP, i sprawdza na wyjściu (`loki.echo`), że
  żadna podłożona wartość nie przeszła, a treść potrzebna do diagnozy (poziom, komunikat, kanał, kod odpowiedzi)
  została.

## Przepływ danych

```
Alloy (monitoring)   logi podów i zdarzenia (maskowane), metryki, PrometheusRule --> Grafana Cloud --> e-mail
```

## Konfiguracja

- `values.yaml` (domyślnie): `alerts.enabled: false`.
- `environments/prod/values.yaml`: `alerts.enabled: true`.
- `environments/ci/values.yaml`: `alerts.enabled: false`.

## Check

- `make -C infra/k8s check` dodatkowo: render `alerts` dla
  `prod`, `seal-secrets` dla `grafana` (ścieżka błędu bez zapisu, drugi przebieg niczego nie pyta), manifesty
  `prometheus-crds` i `monitoring` (`kubeconform`, fale jak w O5, `ServerSideApply` przy CRD,
  `SkipDryRunOnMissingResource` przy `monitoring`, ta sama rewizja), render chartu `k8s-monitoring` z wartościami
  z manifestu (`helm template` przypiętej wersji, `kubeconform` ze schematem `Alloy`, RBAC sekretów jak w O5),
  `promtool check rules` i `promtool test rules`, test maskowania logów (O7), budżet zasobów `shop` + `monitoring`
  (O5).
- Alloy i Grafana Cloud nie działają w smoke teście ani w CI (brak kont); sprawdza je `check` (render, maskowanie, reguły)
  i runbook (serwer).

## Retencja na serwerze

Serwer ma ograniczony dysk, więc sprzątanie jest natywne i wersjonowane w repo; `server-bootstrap.sh` zapisuje konfigurację
i restartuje usługę tylko wtedy, gdy plik się zmienił.

- **Obrazy kontenerów:** kubelet k3s czyta drop-in `/var/lib/rancher/k3s/agent/etc/kubelet.conf.d/90-shop.conf`
  (zalecane przez dokumentację k3s miejsce; k3s v1.32 i nowsze). Usuwa nieużywane obrazy po godzinie, a przy 75%
  zajętości dysku usuwa je do 65%.
- **Logi kontenerów:** ten sam drop-in: rotacja po 50 MiB, zostają 2 pliki (do 100 MiB na kontener).
- **Logi systemowe (journald):** `SystemMaxUse=200M`, `MaxRetentionSec=7day` (`/etc/systemd/journald.conf.d/shop.conf`).
- **Logi systemowe w Grafana Cloud:** journal węzła (`nodeLogs`, chart 4.6.0) idzie przez destynację `grafana-logs`, więc
  ma te same etapy maskowania co logi podów. Wysyłane są wpisy o priorytecie 0–5 (błąd i gorsze) wszystkich jednostek oraz
  priorytet 6 (info) z `k3s`, `ssh`, `sshd` i `sudo`; debug (7) zostaje w journalu. Wartość po `COMMAND=` w wpisach sudo (argumenty polecenia) jest zastępowana przez `[REDACTED]`. Kolektor jest DaemonSetem z `/var/log` (bez montażu `/var/lib/docker/containers`, który dokłada preset)
  montowanym tylko do odczytu (wymóg walidacji chartu: `alloy.mounts.varlog`); wyjątek w `monitoring-no-host-access` obejmuje
  ten jeden wolumen w DaemonSecie `monitoring-alloy` (O5). Retencja logów w Grafana Cloud to 14 dni (plan darmowy).
- **Joby CronJob** (`order-expiry`, `sitemap-generate`, `cart-purge-expired`,
  `transfers-purge`, `reindex`, `load`): TTL 24 h od zakończenia, `values.yaml` `jobs.cronJobTtlSecondsAfterFinished`.
  Natywny TTL nie rozróżnia udanych i nieudanych, więc obu jest 24 h (historia CronJoba: 1 udany, 3 nieudane). Joby tworzone
  przez `kubectl create job --from=cronjob/…` dziedziczą TTL z szablonu.
- **Job `demo-data-run`:** TTL 24 h jak pozostałe Joby operatora (`charts/shop/templates/demo-data.yaml`). `make generate`
  usuwa zakończony Job przed nowym przebiegiem. `make open` i `make close` nie zależą od żadnego Joba i nie wymagają,
  żeby sklep był zamknięty na czas generowania: generator działa na otwartym sklepie, a jego błędy są widoczne dla klientów.
- **Joby operatora spoza CronJoba:** Joby pomiarów (`scripts/measure.sh`, `ttlSecondsAfterFinished: 86400`).
- **Joby wersji** (`jobs.yaml`, `shop.job`: `garage-init`, `migrate`, `keycloak-config`, `initialize`, `purge-caches`) nie mają TTL (`test_jobs.py`): zarządza nimi Argo CD, a kolejna rewizja usuwa stare.
- **Aktywne Joby** nie są usuwane przez TTL; TTL liczy się od zakończenia.
- **Surowe wyniki i profile:** profile `api-profiler` (PVC `api-profiler-profiles`) są trzymane 24 h; `ON=1` i `ON=0`
  usuwają starsze (zatrzymany pod nic nie usuwa, więc starszy profil odchodzi przy następnym `ON`). Surowe wyniki pomiarów
  i `load` zapisuje operator na swoim komputerze, poza zakresem tej zmiany (sprzątanie dotyczy wyłącznie worf.pl);
  serwer ich nie przechowuje.
- **Pliki tymczasowe:** skrypty operatora (`mktemp`) usuwają katalog po zakończeniu. Pliki systemowe na serwerze sprząta
  `systemd-tmpfiles`, bez zmian.

## Runbook (`infra/k8s/README.md`)

Kroki w sekcjach 3, 7, 8 i 9, z oznaczeniami jak w DEPLOY:

- **użytkownik**: konto Grafana Cloud (stos w regionie UE, retencja logów 14 dni), token access policy
  (`metrics:write`, `logs:write`), token konta serwisowego `shop-alloy-rules`, punkt kontaktowy e-mail dla alertów.
- **agent**: adresy i identyfikatory instancji Grafana Cloud w `argocd/apps/monitoring.yaml` (PR);
  `seal-secrets WHAT=grafana` uruchamia **użytkownik** (wartości z terminala).
- **agent**: po wdrożeniu sprawdza w Grafana Cloud logi i metryki klastra oraz reguły alertów (Alerting → Alert rules,
  folder `agent/shop/…`).
- **agent**: po wdrożeniu przegląd próbki logów w Grafana Cloud pod kątem sekretów i danych klientów; znalezisko to
  nowa reguła maskowania albo wyłączenie źródła (O7).
- **użytkownik**: przed planowanymi pracami wycisza alerty w Grafana Cloud (silence z dopasowaniem do reguł
  `WorkloadNotReady`, na czas prac z zapasem); po pracach sprawdza, że wyciszenie wygasło albo je usuwa.
- **zgoda użytkownika**: scenariusz utraty serwera: nowy VPS, `bootstrap` z kopią klucza Sealed Secrets, wdrożenie
  i `generate` (dane demo odtwarza generator).
- Eksploatacja: reakcja na `OrderExpiryFailed` i `CronJobFailed` (log Joba przez `status`, ponowienie Jobem z CronJoba).

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| Serwer albo Alloy nie żyje | metryk brak, `ClusterSilent` po 15 min |
| Dysk węzła zajęty w ponad 85% przez 10 min | `NodeDiskFull` |
| Nieudany przebieg CronJoba `sitemap-generate`, `cart-purge-expired` albo `transfers-purge` bez późniejszego sukcesu | `CronJobFailed`; synchronizacja Argo CD trwa dalej |
| Transakcja Postgresa otwarta ponad 60 min (zapytanie utknęło) | `PostgresTransactionTooLong` |
| Redis, API albo inny workload `shop` niegotowy albo usunięty przez 10 min | `WorkloadNotReady` |
| Gotowy Postgres bez połączenia z eksporterem przez 15 min (wszystkie połączenia zajęte, sekret `shop-exporter`) | `PostgresExporterDown` |
| Job wersji inny niż `migrate` nieudany albo utknął poza bazą do `activeDeadlineSeconds` | `ReleaseJobFailed` |
| Planowane prace | alerty wyciszone ręcznie w Grafana Cloud (runbook) |
| Linia logu z hasłem, tokenem, e-mailem albo IP | wartość zamaskowana w Alloy przed wysłaniem; linie Mailpita i `DETAIL` Postgresa nie wychodzą |
| Brak kont albo błędny token Grafana Cloud | aplikacja `monitoring` `Degraded` (fala 1, po `shop`); sklep działa i się wdraża |
| Brak CRD `PrometheusRule` przy `alerts.enabled` | synchronizacja `shop` czerwona z błędem (nie ciche zniknięcie alertów) |
| Przekroczony limit darmowego planu Grafana Cloud | Grafana Cloud odrzuca nadmiar; lista dozwolonych metryk i pomiar po wdrożeniu (runbook) |

## Kryteria akceptacji

1. `make -C infra/k8s check` przechodzi z nowymi testami.
2. `promtool test rules`: każdy alert odpala w swoim scenariuszu i milczy, gdy wszystko jest zdrowe; alerty
   `OrderExpiryFailed` i `CronJobFailed` milczą przy udanym ponowieniu i po powrocie do zdrowia; `WorkloadNotReady` odpala przy niedostępnej replice
   i brakującym workloadzie, a milczy przy krótkiej niedostępności, zeskalowaniu do zera i ciszy klastra; reguła ma
   `absent` dla każdego Deploymentu i StatefulSetu z renderu `prod`.
3. Test filtrowania logów (O7): żadna podłożona wartość (hasło, token, JWT, nagłówek `Authorization`, ciasteczko,
   e-mail, IP, parametry Doctrine, `DETAIL` Postgresa) nie wychodzi z Alloy ani z logów podów, ani ze zdarzeń klastra,
   linie Mailpita nie wychodzą wcale, a poziom, komunikat i kod odpowiedzi zostają.
4. `seal-secrets` dla `grafana` nie zapisuje niczego po błędzie; Alloy ma dostęp tylko do sekretu `grafana-cloud`.
5. Lokalny `make up`, `make check`, `make test` i `make e2e` działają bez zmian (compose nie ma Alloy).

## Ryzyka

- **Maskowanie logów oparte na wzorcach.** Dane klienta w nieprzewidzianym formacie (np. imię i adres w treści
  wyjątku poza parametrami Doctrine) mogą przejść. Ograniczają to korpus testowy, przegląd próbki logów po wdrożeniu
  (runbook) i zasada wyłączania źródła do czasu poprawki.
- **Brak testu na klastrze.** Synchronizacji CRD, Alloy Operatora i `k8s-monitoring` przez Argo CD nie sprawdza nic przed
  serwerem.
- **Darmowy plan Grafana Cloud** (10 tys. serii, 50 GB logów, 14 dni retencji): domyślne metryki `k8s-monitoring` mogą
  go przekroczyć; lista dozwolonych i pomiar po wdrożeniu.
- **Budżet węzła.** Requesty `shop` w `prod` razem z Alloy, operatorem, kube-state-metrics i node-exporterem mieszczą się
  w węźle, a limity mogą go przekroczyć; `check` liczy budżet łącznie (`docs/adr/runtime-resources.md`).
- **Operator to obcy obraz z prawem tworzenia DaemonSetów, Service i sekretów w `monitoring`.** Jego RBAC ogranicza się do
  przestrzeni `monitoring` i nie sięga sekretów `shop-secrets`, ale przejęty operator może
  uruchomić w `monitoring` dowolny obraz z kontem usługi tej przestrzeni: z kontem Alloy czyta logi podów i zdarzenia całego
  klastra oraz token `grafana-cloud`, z kontem kube-state-metrics listę obiektów klastra (bez sekretów i ConfigMap); może też
  zatrzymać zbieranie (zmienić albo usunąć Alloy) i bez limitów przestrzeni zająć zasoby węzła. Istniejących Deploymentów
  kube-state-metrics ani DaemonSetu `monitoring-node-exporter` nie zmieni.
- **Sieć klastra.** Usługi danych przyjmują połączenia tylko od podów ze swojej listy w
  `charts/shop/templates/network-policies.yaml`, a z przestrzeni `monitoring` tylko od Alloy na porcie metryk. Redis ma
  trzech użytkowników (ACL, definiowanych argumentami serwera w compose i chartcie): `api` (hasło `REDIS_API_PASSWORD`,
  klucze `api:*`: limity i blokady API), `store` (`REDIS_STORE_PASSWORD`, klucze `session:*`, `login:*`,
  `lock:refresh:*`, `login-rate:*`: sesje i limit logowań sklepu) i `default` (`REDIS_PASSWORD`: sonda i eksporter
  metryk). `api` i `store` nie czytają ani nie zmieniają cudzych kluczy i nie mają komend administracyjnych ani
  niebezpiecznych (`-@admin -@dangerous`: `KEYS`, `FLUSHALL`, `CONFIG`, `ACL`); pod API nie ma hasła sklepu, a pod
  sklepu hasła API. Użytkownik aplikacji w RabbitMQ ma tag `management` zamiast `administrator` (hook `postStart`
  StatefulSetu po każdym starcie): czyta kolejki i sondy, nie zarządza użytkownikami, vhostami ani uprawnieniami.
  Garage ma dwa klucze: API (`GARAGE_ACCESS_KEY_ID`: odczyt i zapis wszystkich bucketów, właściciel tylko bucketów
  transferów CSV, którym ustawia CORS) i imgproxy
  (`IMGPROXY_GARAGE_ACCESS_KEY_ID`: tylko odczyt bucketu zdjęć produktów), więc przejęcie imgproxy nie daje zapisu
  zdjęć ani dostępu do plików CSV i faktur. Elasticsearch
  wymaga uwierzytelnienia (konta `shop`, `exporter`, `elastic`), a pod spoza jego wierszy tabeli nie sięga portu 9200.
  Przełączenie polityki `public-entry` zamyka sklep na czas generowania danych (`docs/features/demo-scale/spec.md`).
- **Zależności w ruchu.** Interfejs chartu `k8s-monitoring` zmienia się między głównymi wersjami (operator od 3.x,
  `destinations` w 4.x); wersja przypięta, aktualizacja to osobna zmiana.
