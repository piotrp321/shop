# DEPLOY-OPS: monitoring środowiska

Druga część środowiska wdrożeniowego (DEPLOY, `docs/features/deploy/spec.md`): logi, metryki i alerty w Grafana Cloud.
Klaster nie robi kopii zapasowych: dane demo nie mają wartości biznesowej, a po utracie serwera albo dysku odtwarza je
generator (`docs/vision.md`, „Wymagania niefunkcjonalne”).

Issues: #178
Zakres: `infra/k8s`, `docs/adr`, `CLAUDE.md`, `docs/vision.md`, `docs/features/deploy/spec.md`, `docs/features/hardening/spec.md`

## Cel i zakres

- Grafana Alloy (chart `k8s-monitoring`) w klastrze: logi podów, zdarzenia i metryki klastra do Grafana Cloud.
- Alerty w Grafana Cloud: wyłączone limitery tras, nieudane albo brakujące CronJoby sprawdzające kolejki i wygaszanie
  zamówień, zajęty dysk węzła, brak sygnału z klastra, niegotowy albo brakujący workload sklepu, za dużo replik
  indeksowania.
- Logi w Grafana Cloud bez haseł, tokenów, nagłówków `Authorization`, ciasteczek sesyjnych i danych klientów
  (maskowanie w Alloy; źródło, którego nie da się zamaskować, jest wyłączone).

## Decyzje użytkownika

- Alerty: `RateLimitsOff` (limitery tras wyłączone przy nieużywalnym Redisie), `MessagingUnhealthy`, `OrderExpiryFailed`
  i `OrderExpiryMissing`, zajęty dysk węzła powyżej 85%, brak sygnału z klastra przez 15 minut, `WorkloadNotReady`
  (Deploymenty i StatefulSety w `shop`, w tym Redis, niedostępne repliki albo brak workloadu przez 10 minut)
  i `IndexingReplicasAboveMaximum`. Alerty z treści logów są poza zakresem. Planowane prace: ręczne wyciszenie w Grafana
  Cloud według runbooka, bez automatycznego mechanizmu.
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
  `secret.namespace: shop`, klucz wskazany w celu). RBAC
  i polityki dopuszczania monitoringu są w manifeście (`extraObjects`), nie w chartach:
  - Alloy Operator działa tylko w przestrzeni `monitoring` (`ownNamespaceOnly: true`, `rbac.create: false`): bez ClusterRoli,
    z jedną Role w `monitoring` i bez uprawnień do obiektów RBAC; nie czyta ani nie zmienia sekretów żadnej innej przestrzeni.
    Role: zasób `Alloy` bez tworzenia i usuwania (zakłada go Argo CD; operator czyta go, zmienia, ustawia finalizer i status),
    DaemonSet, konto usługi i Service, które robi z niego chart Alloy (tworzenie dowolnych, zmiana i usuwanie tylko obiektów
    `monitoring-alloy` przez `resourceNames`, więc nie podmieni obrazu kube-state-metrics, node-exportera ani swojego), sekrety
    z wydaniami Helm, dzierżawa lidera i zdarzenia; Deployment tylko odczytywany i zmieniany albo usuwany o nazwie
    `monitoring-alloy`: przejście Alloy z Deploymentu na DaemonSet (upgrade Helm) usuwa stary Deployment; operator nie tworzy
    Deploymentu; DaemonSet tylko o nazwie `monitoring-alloy`, bez StatefulSetów, ConfigMap i podów;
  - polityki dopuszczania (`ValidatingAdmissionPolicy` z powiązaniem na przestrzeń `monitoring` przez etykietę
    `kubernetes.io/metadata.name`, którą nadaje serwer API; `validationActions: [Deny]`, `failurePolicy: Fail`; fala −1
    w aplikacji, więc powstają przed operatorem i podami) obowiązują każdego, także Argo CD i administratora:
    `monitoring-no-host-access` odrzuca przy tworzeniu i zmianie pod (z kontenerami init i efemerycznymi) oraz szablon
    poda w Deployment, ReplicaSet, StatefulSet, DaemonSet, Job i CronJob z `hostNetwork`, `hostPID`, `hostIPC`,
    wolumenem `hostPath`, `hostPort`, kontenerem `privileged` albo dodaną capability spoza listy profilu baseline Pod
    Security Standards, a także z `priorityClassName` zaczynającym się od `system-` (`system-cluster-critical`
    i `system-node-critical` są dozwolone w każdej przestrzeni i wywłaszczałyby pody sklepu; bez wyjątku, node-exporter
    ich nie używa). Wyjątki od dostępu do hosta mają dwa DaemonSety: `monitoring-node-exporter`, jeśli nie zmienia go konto
    usługi z `monitoring`, i kolektor `monitoring-alloy` (DaemonSet tworzony przez operator, z jednym wolumenem `hostPath` `/var/log` tylko do odczytu, `logsOnly`), a pody obu, jeśli tworzy je kontroler DaemonSetów (w k3s własne konto
    `system:serviceaccount:kube-system:daemon-set-controller`, którym nikt w `monitoring` nie działa) z `ownerReference`
    na ten DaemonSet (kolektora: na `monitoring-alloy`); etykiety nie są wyróżnikiem. Zmiana poda bez zmiany `spec` (metadane) przechodzi.
    `monitoring-cluster-ip-services` odrzuca przy tworzeniu i zmianie Service typu innego niż `ClusterIP` (`NodePort`,
    `LoadBalancer` przez ServiceLB k3s otwierają port węzła z pominięciem ufw i zakazu `hostPort`; `ExternalName`) oraz
    Service z `externalIPs` (przejęcie ruchu podów klastra do tych adresów, CVE-2020-8554); wszystkie Service chartów
    (operator, kube-state-metrics, node-exporter, `monitoring-alloy`) są `ClusterIP`.
    `monitoring-no-service-account-tokens` odrzuca sekret typu `kubernetes.io/service-account-token` (operator zapisuje
    sekrety w `monitoring` i tak dostałby token dowolnego konta tej przestrzeni);
  - kolektor (zasób `Alloy` z `rbac.create: false`, konto usługi `monitoring-alloy`) ma własną ClusterRole tylko do odczytu
    (`get/list/watch`: węzły i `nodes/metrics`, usługi, endpointy, pody i `pods/log`, przestrzenie, zdarzenia,
    `PrometheusRule`), bez `secrets` i ConfigMap, oraz osobną Role w `shop` z `get/list/watch` tylko na
    `resourceNames: [grafana-cloud, shop-exporter]`; Alloy nie czyta `shop-secrets`;
  - żadna rola monitoringu nie ma `bind`, `escalate`, `impersonate`, zmian obiektów RBAC ani podzasobów `pods/exec`,
    `pods/attach`, `pods/portforward`, `pods/ephemeralcontainers`, `serviceaccounts/token` i `nodes/proxy`.

  Metryki ograniczone listą dozwolonych, żeby zmieścić się w darmowym planie (10 tys. serii aktywnych). Do listy domyślnej chartu
  i metryk alertów dochodzą: `container_memory_rss` i `container_memory_cache` (nazwane w manifeście, żeby nowa wersja chartu nie
  zabrała ich z listy domyślnej), `node_pressure_*` węzła (PSI procesora, dysku i pamięci z node-exportera) oraz metryki baz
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
  Role na `grafana-cloud` i `shop-exporter` w `shop`, związana tylko z kontem Alloy, i Role operatora w `monitoring`, związana tylko z jego
  kontem; podmiot powiązania to także grupa kont usług i nazwa użytkownika konta; dokładny kształt Role operatora);
  polityki dopuszczania jak wyżej (trzy, przestrzeń, `Deny`, `Fail`, zasoby i operacje, fala przed resztą aplikacji, wyjątek
  tylko dla node-exportera, w renderze dostęp do hosta ma tylko jego DaemonSet, żaden workload nie ma klasy priorytetu
  systemu, a każdy Service jest `ClusterIP` bez `externalIPs`; polityka Service dopuszcza tylko typ `ClusterIP`); budżet węzła liczy razem `shop` i `monitoring` (`spec.resources` zasobów `Alloy`,
  Deployment operatora, kube-state-metrics, DaemonSet node-exportera); `kubeconform` zna schemat `Alloy` (CRDs-catalog).
- **O6. Alerty jako kod.** Reguły to `PrometheusRule` w chartcie `shop` (`templates/00-alerts.yaml`), renderowane, gdy
  `alerts.enabled` (`prod: true`, `ci: false`, bo smoke test nie ma CRD); brak CRD w klastrze z `alerts.enabled` daje
  widoczny błąd synchronizacji, nie ciche zniknięcie reguł. Alloy (`mimir.rules.kubernetes` celu `grafana-alerting`)
  synchronizuje je przez API importu Grafany (`/api/convert/prometheus/config/v1/rules`, zgodne z API rulera; nagłówek
  `X-Grafana-Alerting-Datasource-UID: grafanacloud-prom`), więc w Grafanie są regułami zarządzanymi przez Grafanę
  w folderze `agent/shop/shop-alerts/…`, oznaczonymi jako provisioned (bez edycji w UI), a ich alerty idą przez
  Alertmanager Grafany. Ruler metryk stosu nie ma Alertmanagera (nowe stosy Grafana Cloud go nie dostają), więc jego alerty
  nie dochodziły do nikogo. Konto serwisowe `shop-alloy-rules` ma rolę podstawową `None` i role: odczyt i zapis reguł,
  ustawianie statusu provisioningu, odczyt źródeł danych, tworzenie, odczyt i zapis folderów. Metryki
  z kube-state-metrics: `kube_cronjob_status_last_successful_time`, `kube_job_status_condition` (warunek `Failed`)
  i `kube_job_owner` (Job należy do CronJoba o dokładnej nazwie). Reguły:
  - `RateLimitsOff` (`warning`, grupa `shop-rate-limits`; docs/features/abuse-limits/spec.md, L12 i D16): brak udanego
    przebiegu CronJoba `rate-limit-check` (co 5 minut: komenda API zapisuje, odczytuje i usuwa klucz kontrolny
    połączeniem limiterów) od 17 minut, czyli trzech okresów i 2 minut na start poda, albo brak jego metryki przez 30 min
    (`cronjobMissing` z progiem jako parametrem). Jedna instancja alertu bez względu na
    liczbę nieudanych Jobów; gaśnie po następnym udanym przebiegu;
  - `MessagingUnhealthy` (`warning`), `OrderExpiryFailed` (`critical`) i `OrderExpiryMissing` (`critical`), grupa
    `shop-messaging` (docs/features/async-reliability/spec.md, W9 i D4): pierwsze dwa to Job CronJoba `queue-check`
    (`app:messaging:check`: wiadomość w `failed` albo kolejka stojąca ponad 10 minut) albo `order-expiry` (wygaszanie zamówień
    po terminie i zamykanie porzuconych płatności) z warunkiem `Failed`, nowszy niż ostatni sukces tego CronJoba;
    po nieudanym podzie, po którym ponowienie się udało, alert nie odpala; jedna instancja alertu na CronJob bez względu na liczbę nieudanych Jobów (agregacja bez `job_name`,
    CronJob jako etykieta); gasną po następnym udanym Jobie. `OrderExpiryMissing`: brak udanego przebiegu `order-expiry` od
    30 minut albo brak jego metryki przez 30 min (`cronjobMissing` z progiem jako parametrem);
  - `NodeDiskFull`: system plików węzła (node-exporter, `node_filesystem_avail_bytes` i `node_filesystem_size_bytes`,
    bez systemów tymczasowych) zajęty w ponad 85% przez 10 min;
  - `ClusterSilent`: brak metryk z klastra przez 15 min (`absent` metryki, którą kube-state-metrics wysyła zawsze, np.
    `kube_node_info`);
  - `WorkloadNotReady`: przez 10 min Deployment w przestrzeni `shop` ma mniej dostępnych replik niż oczekiwanych
    (`kube_deployment_status_replicas_available` < `kube_deployment_spec_replicas`) albo StatefulSet mniej gotowych niż
    oczekiwanych (`kube_statefulset_status_replicas_ready` < `kube_statefulset_replicas`), w tym Redis; albo
    oczekiwanego workloadu nie ma: szablon reguły generuje `absent` metryki każdego Deploymentu i StatefulSetu, który
    renderuje chart (lista z tego samego renderu, więc nowy workload dostaje regułę sam), przy obecnych metrykach
    klastra (`kube_node_info`), żeby cisza całego klastra była tylko `ClusterSilent`. Workload świadomie zeskalowany do
    zera nie odpala części o replikach.
  - `IndexingReplicasAboveMaximum` (`warning`): przez 10 min `worker-indexing` ma więcej replik (`kube_deployment_spec_replicas`)
    niż `workers.indexing.maxReplicas` tego samego renderu chartu (repliki zmienione w locie przez `indexing-scale`, a potem
    wdrożenie obniżyło maksimum; Argo CD tych replik nie przywraca).

  Powiadomienia: punkt kontaktowy e-mail w Alertmanagerze Grafany, domyślny w drzewie powiadomień (krok runbooka
  „użytkownik”). Planowane prace wyciszamy ręcznie w Grafana Cloud (silence na czas prac, procedura w runbooku), bez automatycznego mechanizmu.
  Reguły mają testy `promtool test rules` (obraz `prom/prometheus` przypięty digestem) w `check`: każdy alert odpala
  w swoim scenariuszu i milczy, gdy wszystko jest zdrowe; alerty CronJobów milczą też, gdy ponowienie po nieudanym podzie się
  udało i gdy po wczorajszym błędzie dziś jest sukces; `RateLimitsOff` milczy przy sukcesach co 5 minut, po jednym
  nieudanym przebiegu i po dwóch, gdy trzeci kończy się sukcesem z opóźnieniem do 2 minut, a odpala jedną instancją po
  17 minutach bez sukcesu i przy braku metryki przez 30 minut; `NodeDiskFull` milczy przy 85% i krótkim skoku;
  `WorkloadNotReady` odpala przy niedostępnej replice i przy zniknięciu workloadu, milczy przy niedostępności krótszej niż
  10 min, przy workloadzie zeskalowanym do zera i przy ciszy całego klastra.
  Sklep zamknięty (`make -C infra/k8s close`, NetworkPolicy `shop-closed`) nie odpala
  `WorkloadNotReady`: pody działają i są gotowe, a reguła odcina tylko ruch z Traefika (hosty odpowiadają 502); przepuszcza też Alloy z `monitoring` na TCP portów jego celów
  (5432, 9200, 6379, 15692, 9180 i 9464: metryki okna generatora, reindeksu i pomiaru programu PERF). Strażnik
  Joba generatora zatrzymuje generator przy 32 GB wolnego, tuż przed progiem `NodeDiskFull` (85% zajętego miejsca), więc
  generowanie normalnie go nie wywołuje; ewentualne wyciszenie alertów na czas przebiegu robi ręcznie użytkownik.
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

## Smoke test i check

- `make -C infra/k8s check` dodatkowo: render `alerts` dla
  `prod`, `seal-secrets` dla `grafana` (ścieżka błędu bez zapisu, drugi przebieg niczego nie pyta), manifesty
  `prometheus-crds` i `monitoring` (`kubeconform`, fale jak w O5, `ServerSideApply` przy CRD,
  `SkipDryRunOnMissingResource` przy `monitoring`, ta sama rewizja), render chartu `k8s-monitoring` z wartościami
  z manifestu (`helm template` przypiętej wersji, `kubeconform` ze schematem `Alloy`, RBAC sekretów jak w O5),
  `promtool check rules` i `promtool test rules`, test maskowania logów (O7), budżet zasobów `shop` + `monitoring`
  (O5). `selftest` wstrzykuje: `RateLimitsOff` bez `absent`, `NodeDiskFull` odpalający przy dokładnie 85% i regułę ze składnią, której PromQL nie przyjmuje, usunięcie reguły maskowania e-maili, Role Alloy na wszystkie
  sekrety, przywrócony RBAC chartu operatora (ClusterRole), Role operatora ze zmianą obiektów RBAC, operator obserwujący cały
  klaster, zasób `Alloy` z własnym RBAC, usunięcie polityki dostępu do hosta albo powiązania polityki tokenów, polityka tylko
  ostrzegająca (`Warn`) albo przepuszczająca przy błędzie (`Ignore`), polityki w fali workloadów, wyjątek node-exportera po
  etykietach, Role operatora z tworzeniem Deploymentów albo ze zmianą DaemonSetu node-exportera, ClusterRole Alloy z `nodes/proxy`,
  sekret `grafana-cloud` dla grupy kont usług, usunięcie polityki Service, polityka Service dopuszczająca `NodePort`
  albo bez sprawdzenia `externalIPs`, polityka podów bez sprawdzenia klasy priorytetu, zdarzenia klastra bez etapów maskowania, zbierany Mailpit, wersja chartu
  `k8s-monitoring` bez przypiętego sha256 albo z innym, etapy, które Alloy odrzuca.
- `make -C infra/k8s monitoring-smoke` (poza `check` i CI): chart `k8s-monitoring` z wartościami manifestu na pustym klastrze
  k3d, z jedyną nakładką na adresy celów (odbiornik Alloy poza klastrem); operator i Alloy gotowe, odbiornik dostaje
  zamaskowaną linię poda w `shop`, zdarzenie klastra i metryki kube-state-metrics, node-exportera, kubeleta i cAdvisora, logi
  bez `forbidden`; `kubectl auth can-i` dla kont usług operatora, Alloy, kube-state-metrics i node-exportera potwierdza RBAC
  z O5 (brak sekretów `shop` i `kube-system`, `bind`, `escalate`, `impersonate`, `exec`, `attach`, `portforward`, kontenerów
  efemerycznych i tokenów kont w `shop` i `kube-system`, `nodes/proxy`; Alloy czyta `grafana-cloud`; operator bez
  StatefulSetów, podów i tworzenia zasobów `Alloy`, zmienia tylko obiekty `monitoring-alloy`). Polityki dopuszczania:
  żądania `--dry-run=server` jako konto operatora (DaemonSet z `hostPath` `/`, `hostNetwork`, `hostPID`, `hostIPC`,
  `hostPort`, `privileged`, dodaną capability, uprzywilejowanym kontenerem init, klasą priorytetu `system-cluster-critical`
  albo `system-node-critical`, etykietami node-exportera, szablonem z `ownerReference` na jego DaemonSet; Service `NodePort`,
  `LoadBalancer`, `ExternalName` i `ClusterIP` z `externalIPs`, zmiana Service `monitoring-alloy` na `NodePort` albo
  z `externalIPs`; sekret z tokenem konta) i jako administrator (pod z etykietami albo podrobionym `ownerReference`
  node-exportera, inne rodzaje workloadów, kontener efemeryczny i inny obraz w podzie node-exportera, pod i CronJob z klasą
  priorytetu systemu, Service `NodePort`, `LoadBalancer` i z `externalIPs`, zmiana Service kube-state-metrics na
  `LoadBalancer`, sekret z tokenem) odrzuca polityka (jej nazwa w błędzie, nie RBAC), a zwykły Deployment, Service `ClusterIP`
  i headless operatora, zwykły kontener efemeryczny, sekret `Opaque` oraz w `shop` pod z `hostPath`, pod z klasą
  `system-cluster-critical` i Service `NodePort` przechodzą; potem wszystkie pody `monitoring` powstają od nowa pod politykami
  i są gotowe (w tym node-exporter), a metryki przychodzą po tym. `MONITORING_SMOKE_BREAK=operator-cluster-role` (RBAC chartu
  operatora) i `MONITORING_SMOKE_BREAK=no-admission-policy` (bez polityk) muszą się nie udać.
- `make -C infra/k8s smoke`: po instalacji Job z CronJoba `rate-limit-check` kończy się sukcesem na Redisie klastra
  (fazy smoke testu: nagłówek `infra/k8s/scripts/smoke.sh`).
- Alloy i Grafana Cloud nie działają w smoke teście (brak kont w CI); sprawdza je `check` (render, maskowanie, reguły)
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
- **Joby CronJob** (`queue-check`, `order-expiry`, `rate-limit-check`, `sitemap-generate`, `cart-purge-expired`,
  `transfers-purge`, `reindex`, `load`): TTL 24 h od zakończenia, `values.yaml` `jobs.cronJobTtlSecondsAfterFinished`.
  Natywny TTL nie rozróżnia udanych i nieudanych, więc obu jest 24 h (historia CronJoba: 1 udany, 3 nieudane). Joby tworzone
  przez `kubectl create job --from=cronjob/…` dziedziczą TTL z szablonu.
- **Job `demo-data-run`:** TTL 24 h jak pozostałe Joby operatora (`charts/shop/templates/demo-data.yaml`). `make generate`
  usuwa zakończony Job przed nowym przebiegiem. `make open` i `make close` nie zależą od żadnego Joba i nie wymagają,
  żeby sklep był zamknięty na czas generowania: generator działa na otwartym sklepie, a jego błędy są widoczne dla klientów.
- **Joby operatora spoza CronJoba:** Joby pomiarów (`scripts/measure.sh`, `ttlSecondsAfterFinished: 86400`).
- **Joby wersji** (`jobs.yaml`, `shop.job`: `garage-init`, `migrate`, `keycloak-config`, `initialize`, `purge-caches`,
  `backfill`) nie mają TTL (`test_jobs.py`): zarządza nimi Argo CD, a kolejna rewizja usuwa stare.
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
  `WorkloadNotReady` i `RateLimitsOff`, na czas prac z zapasem); po pracach sprawdza, że wyciszenie wygasło albo je usuwa.
- **zgoda użytkownika**: scenariusz utraty serwera: nowy VPS, `bootstrap` z kopią klucza Sealed Secrets, wdrożenie
  i `generate` (dane demo odtwarza generator).
- Eksploatacja: reakcja na alerty CronJobów (log Joba przez `status`, ponowienie Jobem z CronJoba).

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| Serwer albo Alloy nie żyje | metryk brak, `ClusterSilent` po 15 min |
| Dysk węzła zajęty w ponad 85% przez 10 min | `NodeDiskFull` |
| Redis, API albo inny workload `shop` niegotowy albo usunięty przez 10 min | `WorkloadNotReady` |
| Redis gotowy, ale nieużywalny dla API (limitery tras przepuszczają ruch) albo CronJob `rate-limit-check` wstrzymany lub usunięty | `RateLimitsOff` po 12–17 min |
| Planowane prace | alerty wyciszone ręcznie w Grafana Cloud (runbook) |
| Linia logu z hasłem, tokenem, e-mailem albo IP | wartość zamaskowana w Alloy przed wysłaniem; linie Mailpita i `DETAIL` Postgresa nie wychodzą |
| Brak kont albo błędny token Grafana Cloud | aplikacja `monitoring` `Degraded` (fala 1, po `shop`); sklep działa i się wdraża |
| Brak CRD `PrometheusRule` przy `alerts.enabled` | synchronizacja `shop` czerwona z błędem (nie ciche zniknięcie alertów) |
| Przekroczony limit darmowego planu Grafana Cloud | Grafana Cloud odrzuca nadmiar; lista dozwolonych metryk i pomiar po wdrożeniu (runbook) |

## Kryteria akceptacji

1. `make -C infra/k8s check` przechodzi z nowymi testami; każdy błąd z `selftest` kończy go błędem.
2. `make -C infra/k8s smoke` przechodzi lokalnie i na `ubuntu-latest`, z zapisanym czasem i zużyciem dysku.
3. `promtool test rules`: każdy z ośmiu alertów odpala w swoim scenariuszu i milczy, gdy wszystko jest zdrowe; alerty
   CronJobów milczą przy udanym ponowieniu i po powrocie do zdrowia; `WorkloadNotReady` odpala przy niedostępnej replice
   i brakującym workloadzie, a milczy przy krótkiej niedostępności, zeskalowaniu do zera i ciszy klastra; reguła ma
   `absent` dla każdego Deploymentu i StatefulSetu z renderu `prod`.
4. Test filtrowania logów (O7): żadna podłożona wartość (hasło, token, JWT, nagłówek `Authorization`, ciasteczko,
   e-mail, IP, parametry Doctrine, `DETAIL` Postgresa) nie wychodzi z Alloy ani z logów podów, ani ze zdarzeń klastra,
   linie Mailpita nie wychodzą wcale, a poziom, komunikat i kod odpowiedzi zostają.
5. `seal-secrets` dla `grafana` nie zapisuje niczego po błędzie; Alloy ma dostęp tylko do sekretu `grafana-cloud`.
6. Lokalny `make up`, `make check`, `make test` i `make e2e` działają bez zmian (compose nie ma Alloy).

## Ryzyka

- **Maskowanie logów oparte na wzorcach.** Dane klienta w nieprzewidzianym formacie (np. imię i adres w treści
  wyjątku poza parametrami Doctrine) mogą przejść. Ograniczają to korpus testowy, przegląd próbki logów po wdrożeniu
  (runbook) i zasada wyłączania źródła do czasu poprawki.
- **Zakres smoke testu.** Synchronizacji CRD, Alloy Operatora i `k8s-monitoring` przez Argo CD nie sprawdza nic przed
  serwerem.
- **Darmowy plan Grafana Cloud** (10 tys. serii, 50 GB logów, 14 dni retencji): domyślne metryki `k8s-monitoring` mogą
  go przekroczyć; lista dozwolonych i pomiar po wdrożeniu.
- **Budżet węzła.** Requesty `shop` w `prod` razem z Alloy, operatorem, kube-state-metrics i node-exporterem mieszczą się
  w węźle, a limity mogą go przekroczyć; `check` liczy budżet łącznie (`docs/adr/runtime-resources.md`).
- **Operator to obcy obraz z prawem tworzenia DaemonSetów, Service i sekretów w `monitoring`.** Polityki dopuszczania odcinają go od
  hosta, portów węzła, `externalIPs`, klas priorytetu systemu i tokenów kont w sekretach, a RBAC od sekretów `shop-secrets`,
  ale przejęty operator nadal może
  uruchomić w `monitoring` dowolny obraz z kontem usługi tej przestrzeni: z kontem Alloy czyta logi podów i zdarzenia całego
  klastra oraz token `grafana-cloud`, z kontem kube-state-metrics listę obiektów klastra (bez sekretów i ConfigMap); może też
  zatrzymać zbieranie (zmienić albo usunąć Alloy) i bez limitów przestrzeni zająć zasoby węzła. Istniejących Deploymentów
  kube-state-metrics ani DaemonSetu `monitoring-node-exporter` nie zmieni.
- **Sieć klastra.** Usługi danych przyjmują połączenia tylko od podów ze swojej listy w
  `charts/shop/templates/network-policies.yaml`, a z przestrzeni `monitoring` tylko od Alloy na porcie metryk. Redis sesji
  (`REDIS_PASSWORD`) i Redis cache sklepu (`REDIS_CACHE_PASSWORD`) wymagają w klastrze każdy własnego hasła. Elasticsearch
  działa bez security: każdy pod z listy jego klientów i Alloy (port 9200) czyta i zmienia indeks. Tymczasowa reguła
  `shop-closed` zamyka sklep na czas generowania danych (`docs/features/demo-scale/spec.md`).
- **Zależności w ruchu.** Interfejs chartu `k8s-monitoring` zmienia się między głównymi wersjami (operator od 3.x,
  `destinations` w 4.x); wersja przypięta, aktualizacja to osobna zmiana.
