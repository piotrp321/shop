# Obserwowalność (Grafana Cloud, Sentry)

## Kontekst

Sklep działa na jednym serwerze (`docs/adr/k3s-argo-cd.md`). Logi i metryki klastra muszą być poza nim: serwer, który padł,
nie opowie o sobie. Własny Prometheus i Loki to usługi do utrzymania na tym samym serwerze, więc nie pomagają przy jego awarii.
Specyfikacja: `docs/features/deploy-ops/spec.md` (O5, O6, O7), Sentry: `docs/features/sentry/spec.md`.

## Decyzja

- **Obserwowalność: Grafana Cloud (darmowy plan, stos w UE, logi 14 dni) z Grafana Alloy zamiast własnego Prometheusa i
  Lokiego.** Alloy (chart `k8s-monitoring` 4.x przypięty wersją, aplikacja Argo CD `monitoring` w ostatniej fali, po `shop`)
  wysyła logi podów wszystkich przestrzeni (przez API Kubernetesa), zdarzenia klastra i metryki z listy dozwolonych (lista
  domyślna chartu dla pulpitów Kubernetes plus metryki alertów, pamięć nieodzyskiwalna i cache kontenerów
  `container_memory_rss` i `container_memory_cache` oraz `node_pressure_*` węzła), żeby zmieścić się w 10 tys. serii planu. CRD Prometheusa
  (`prometheus-operator-crds`) to osobna aplikacja w pierwszej fali, tylko CRD bez operatora, `ServerSideApply`. Chart
  instaluje Alloy Operator, a kolektor jest zasobem `Alloy` (jeden pod na DaemonSecie: klaster ma jeden węzeł). Obraz Alloy jest
  przypięty tagiem, który wskazuje chart, więc działa ten, na którym biegnie test maskowania. Brak konta albo zły token
  zostawia `Degraded` tylko `monitoring`; sklep się wdraża.
- **Metryki baz: dwa eksportery Alloy, każdy z listą dozwolonych metryk i nazw etykiet** (`collectors.alloy.extraConfig` manifestu
  `monitoring`; `docs/features/runtime-config/spec.md`, D7). `prometheus.exporter.postgres` łączy się rolą `exporter` z `pg_monitor`
  (bez odczytu tabel sklepu), z jawną listą kolektorów bez `stat_statements`, więc tekst zapytań nie wychodzi z klastra;
  `prometheus.exporter.elasticsearch` zbiera tylko zdrowie klastra i statystyki węzłów (bez indeksów, shardów, migawek i ustawień).
  Z kilkudziesięciu rodzin metryk każdego eksportera przechodzi ok. trzydzieści (odsetek trafień bufora, checkpointy, WAL, sesje,
  pamięć JVM, cache, pule wątków), a etykiety tylko z listy (`labelkeep`: nazwy baz, nazwa węzła, a dla liczby sesji
  `pg_stat_activity_count` pięć etykiet jej grup: rola, aplikacja, rodzaj backendu, stan i oczekiwanie; z mniejszej liczby
  etykiet wiersze różnych grup się zlewają i sesje giną), bez adresów podów i tekstu zapytań. Razem ok. 140 aktywnych serii
  z 10 tys. planu (zmierzone na prawdziwym Postgresie i szacunek 40 grup sesji); test liczy je z list. Niedostępna baza daje `pg_up` i
  `elasticsearch_node_stats_up` równe 0, a Alloy i pozostałe metryki działają dalej (test uruchamia prawdziwy Alloy bez baz).
- **Alloy czyta z klastra dwa sekrety w przestrzeni `shop`: `grafana-cloud` i `shop-exporter`** (SealedSecrety; `grafana-cloud`
  z `seal-secrets WHAT=grafana`: klucze `GRAFANA_CLOUD_TOKEN` dla metryk i logów oraz `GRAFANA_ALERTING_TOKEN` dla reguł alertów,
  `secret.create: false`; `shop-exporter`: klucze `POSTGRES_EXPORTER_DSN`, adres roli `exporter`, i `REDIS_PASSWORD`, hasło Redisa, jako wartości
  typu `secret`, nigdy w ConfigMapie). Role nie dają dostępu do jednego klucza, a `shop-secrets` ma hasła baz, więc to osobny
  sekret, pieczętowany razem z `EXPORTER_DB_PASSWORD` i `REDIS_PASSWORD` z tych samych losowych wartości (`seal-secrets WHAT=shop`). Brak któregokolwiek z nich zatrzymuje Alloy
  przy starcie (jak brak `grafana-cloud`): `Degraded` tylko `monitoring`. Domyślne reguły Alloy (`get/list/watch` na wszystkie sekrety i
  ConfigMapy klastra) zastępuje ClusterRole kolektora tylko do odczytu, bez sekretów i ConfigMap (węzły i metryki kubeleta
  i cAdvisora, usługi, endpointy, pody i ich logi, przestrzenie, zdarzenia, `PrometheusRule`), a osobna Role w `shop` daje
  dostęp tylko do tych dwóch sekretów (`resourceNames`); kube-state-metrics nie zbiera metryk sekretów.
- **Alloy Operator działa tylko w przestrzeni `monitoring`** (`ownNamespaceOnly`, `WATCH_NAMESPACE`), bez ClusterRoli: jego
  uprawnienia to jedna Role w `monitoring` (zasób `Alloy` bez tworzenia i usuwania, bo zakłada go Argo CD; DaemonSet, konto
  usługi i Service, które robi z niego chart Alloy, przy czym zmienia i usuwa tylko obiekty `monitoring-alloy`; sekrety
  z wydaniami Helm kolektora, dzierżawa lidera, zdarzenia; Deployment tylko odczytywany i zmieniany albo usuwany o nazwie `monitoring-alloy` (stary Deployment przy przejściu na DaemonSet); DaemonSet tylko o nazwie `monitoring-alloy`, bez tworzenia Deploymentów, StatefulSetów, ConfigMap i podów), bez żadnych
  uprawnień do obiektów RBAC.
  Dlatego zasób `Alloy` nie tworzy RBAC (`rbac.create: false`), a ClusterRole kolektora i jej powiązanie są w `extraObjects`
  manifestu. Domyślny RBAC chartu operatora (ClusterRole z pełnym dostępem do sekretów klastra oraz `bind` i `escalate`, żeby
  tworzyć role kolektorów) jest wyłączony. Żadna rola renderu nie ma `bind`, `escalate`, `impersonate` ani zmian obiektów
  RBAC, a sekrety w `monitoring` ma tylko operator: sprawdza to `check` na renderze, a `make -C infra/k8s monitoring-smoke`
  uruchamia monitoring z tym RBAC w k3d i pyta klaster (`kubectl auth can-i`), co mogą konta usług operatora, Alloy,
  kube-state-metrics i node-exportera.
- **Przestrzeń `monitoring` ma trzy polityki dopuszczania** (`ValidatingAdmissionPolicy` w `extraObjects`, powiązane
  z przestrzenią przez `kubernetes.io/metadata.name`, `Deny`, `failurePolicy: Fail`, fala −1 przed resztą aplikacji). Operator
  (obcy obraz) tworzy tam Deploymenty, Service i sekrety, a sam RBAC nie zabrania podowi dostępu do hosta (plik kubeconfig k3s na
  węźle to administrator klastra) ani klasy priorytetu systemu (`system-cluster-critical` i `system-node-critical` są dozwolone
  w każdej przestrzeni, a pod z nią wywłaszcza pody sklepu), Service otwierającego port węzła (`NodePort`, `LoadBalancer` przez
  ServiceLB k3s, z pominięciem ufw) albo przejmującego ruch podów klastra do obcych adresów (`externalIPs`, CVE-2020-8554) ani
  sekretu typu `kubernetes.io/service-account-token` (token dowolnego konta przestrzeni). Polityki odrzucają, komukolwiek:
  `monitoring-no-host-access` pod i szablon poda (Deployment, ReplicaSet, StatefulSet, DaemonSet, Job, CronJob) z dostępem do
  hosta (`hostNetwork`, `hostPID`, `hostIPC`, `hostPath`, `hostPort`, `privileged`, capability spoza profilu baseline) albo
  z `priorityClassName` zaczynającym się od `system-`, `monitoring-cluster-ip-services` Service innego typu niż `ClusterIP`
  (także `ExternalName`) albo z `externalIPs`, a `monitoring-no-service-account-tokens` sekret z tokenem konta. Wszystkie
  Service chartów są `ClusterIP`. Node-exporter i kolektor logów węzła potrzebują hosta, więc mają wyjątek, rozpoznawany po tym, kto tworzy pody: kontroler
  DaemonSetów (w k3s ma własne konto w `kube-system`) dla DaemonSetu `monitoring-node-exporter`, którego żadne konto
  `monitoring` nie może zmienić, albo dla DaemonSetu `monitoring-alloy` z jednym `hostPath` `/var/log` tylko do odczytu, który tworzy operator (`alloyLogs`); etykiet ani `ownerReference` ustawionych przez kogoś innego polityka nie uznaje. Wbudowany
  Pod Security Admission nie wystarcza: poziom przestrzeni nie ma wyjątku dla jednego DaemonSetu, a wyjątki po użytkowniku są
  w konfiguracji serwera API, poza Helm i Argo CD. `check` pilnuje polityk w renderze, `monitoring-smoke` wysyła w k3d żądania,
  które muszą odrzucić, i odtwarza pody `monitoring` pod nimi.
- **Alerty to `PrometheusRule` w chartcie `shop`** (`templates/00-alerts.yaml`, tylko przy `alerts.enabled`: `prod`), które Alloy
  synchronizuje przez API importu Grafany (`/api/convert`) jako reguły zarządzane przez Grafanę, więc alert przychodzi także
  wtedy, gdy serwer albo Alloy nie żyje (reguły z `absent`), i idzie przez Alertmanager Grafany do punktu kontaktowego e-mail.
  Ruler metryk stosu odpada: nowe stosy Grafana Cloud nie mają Alertmanagera dla reguł źródła danych, więc jego alerty nie
  trafiały do nikogo. Import wymaga osobnego tokenu konta serwisowego Grafany (`shop-alloy-rules`, tylko reguły, foldery
  i odczyt źródeł danych), bo token access policy Grafana Cloud nie działa w API Grafany.
  Osiem reguł: `RateLimitsOff`, `MessagingUnhealthy`, `OrderExpiryFailed`, `OrderExpiryMissing`, `NodeDiskFull`,
  `ClusterSilent`, `WorkloadNotReady`, `IndexingReplicasAboveMaximum`. `RateLimitsOff` liczy udane przebiegi CronJoba `rate-limit-check` (co 5 minut: komenda API
  zapisuje, odczytuje i usuwa klucz kontrolny w Redisie limiterów; próg 17 minut, brak metryki przez 30 minut), bo limitery tras
  przepuszczają ruch przy nieużywalnym Redisie, którego ani sonda `ping`, ani `/health` nie widzą.
  Grupa `shop-messaging` (docs/features/async-reliability/spec.md, W9, D4) widzi to, czego nie widzą metryki klastra: CronJob
  `queue-check` (co 5 minut, `app:messaging:check`: wiadomość w `failed` albo kolejka stojąca ponad 10 minut kończy Job błędem)
  daje `MessagingUnhealthy`, a CronJob `order-expiry` (`ordering:expire-overdue`, `payment:close-abandoned`, potem
  `ordering:anonymize-expired` i `invoicing:anonymize-expired`, wszystkie zawsze)
  daje `OrderExpiryFailed` i `OrderExpiryMissing` (30 minut bez udanego przebiegu). Alerty o nieudanym Jobie mają jedną instancję
  na CronJob bez względu na liczbę nieudanych Jobów (Job z `kube_job_owner` o dokładnej nazwie CronJoba, `Failed` i nowszy niż
  ostatni udany przebieg, więc nieudany pod z udanym ponowieniem go nie wywołuje), a gasną po następnym udanym. `WorkloadNotReady` ma `absent`
  dla każdego Deploymentu i StatefulSetu renderu (lista z tego samego renderu, więc nowy workload dostaje regułę sam), tylko gdy
  klaster raportuje, żeby cisza całego klastra była wyłącznie `ClusterSilent`; workload świadomie zeskalowany do zera nie odpala.
  Reguły są testowane `promtool test rules` w `check` na regułach wyciągniętych z renderu, nie z ich kopii. Alternatywą były
  reguły napisane w Grafana Cloud ręcznie: poza repo, bez testów i bez przeglądu. Brak CRD przy `alerts.enabled` daje błąd
  synchronizacji, a nie ciche zniknięcie reguł. Powiadomienia to punkt kontaktowy e-mail w Grafana Cloud, a świadome
  prace wyciszane są ręcznie (runbook); alerty z treści logów są poza zakresem.
- **Logi są maskowane w Alloy przed wysłaniem, jedną listą etapów** (`destinations.grafana-logs.logProcessingStages`, blok w manifeście
  `monitoring` na destynacji, przez którą idą logi podów i zdarzeń klastra): hasła, tokeny, JWT, `Bearer`, nagłówki `Authorization` i ciasteczka,
  klucze z listy (JSON, logfmt, zapytania URL), adresy e-mail i IP, parametry zapytań Doctrine; linie `DETAIL` i
  `STATEMENT` Postgresa są odrzucane, a w głównym komunikacie błędu Postgresa (np. `invalid input syntax for type uuid: "…"`,
  `"…" is out of range for type real`, `time zone "…" not recognized`; także w komunikacie Doctrine w logu API, gdzie cudzysłowy są
  escapowane) każdy literał w cudzysłowie poza tym, który stoi po nazwie obiektu (`constraint`, `column`, `relation`, `table`,
  `index`, `type`, `function`, `schema`, `database`, `role`, `user` i podobne), jest zastępowany do końca linii (w logu API do końca
  napisu JSON). Reguła jest odwrócona, bo formatów z wartością w cudzysłowie jest w serwerze ponad dwa tysiące, a nazw obiektów
  garstka: nieznany format maskuje się, nie przepuszcza. Wartość nie jest escapowana w komunikacie, więc cudzysłów, ukośnik
  wsteczny albo tekst innego komunikatu w niej nie kończą dopasowania. Linie kontynuacji wartości wielowierszowej w kontenerze
  `postgres` są zastępowane w całości; nazwy ograniczeń, kolumn, relacji i tabel zostają. Źródła, których nie da się zagwarantować zamaskować, nie są zbierane (Mailpit:
  `extraDiscoveryRules`). Wzorce nie znają każdego formatu, więc po wdrożeniu przegląd próbki logów (runbook) jest częścią
  decyzji: znalezisko to nowa reguła albo wyłączenie źródła. Test w `check` uruchamia prawdziwy Alloy (przypięty tagiem i
  digestem) na korpusie próbek logów każdego źródła z podłożonymi sekretami i danymi klientów.
- **Błędy i trace'y aplikacji: Sentry SaaS (darmowy plan), organizacja w regionie UE (`*.ingest.de.sentry.io`), trzy projekty:
  `api` (api, workery i Joby), `store` i `admin`.** Uzupełnia logi i metryki z Grafana Cloud: tamte mówią, co robi klaster,
  Sentry, który kod się wywrócił i gdzie żądanie spędziło czas. Hostowanie własnego Sentry odpada z tych samych powodów co
  własny Prometheus. SDK (`sentry-symfony`, `@sentry/nextjs`, `@sentry/vue`) włączają się tylko przy niepustym DSN, a ten
  podaje chart jako zmienną środowiska kontenera (`sentry.dsn.<aplikacja>`), więc jeden obraz działa z Sentry i bez niego,
  a środowisko bez DSN (profil `ci`, compose) nie wysyła niczego. Wersja zdarzeń to rewizja obrazu (`image.tag`), środowisko
  to `sentry.environment` (`demo`), próbkowanie trace'ów `sentry.tracesSampleRate` (0 w `prod`: trace'y wyłączone, włączane na czas diagnozy).
- **DSN jest wartością jawną** (trafia do przeglądarki), więc leży w `environments/prod/values.yaml` jako zwykła wartość, nie
  w Sealed Secrets, a schemat chartu sprawdza jego format. Sekretem jest tylko token wysyłki map źródeł (`SENTRY_AUTH_TOKEN`,
  sekret środowiska GitHub `sentry`: tylko `main`, bez zatwierdzenia; budowanie obrazów).
- **Filtrowanie po stronie SDK, zanim zdarzenie wyjdzie z procesu.** Sentry jest zewnętrznym procesorem danych, więc
  nagłówki poza krótką listą, ciasteczka, treść żądań, adres IP, query stringi (w adresach, nazwach transakcji, spanach i
  breadcrumbs), wartości parametrów SQL, argumenty ramek stosu i konsola nie opuszczają aplikacji, a komunikaty maskują te
  same formaty co Alloy (e-mail, JWT, `Bearer`, pary klucz=wartość z sekretami, wiersze i klucze PostgreSQL, parametry DBAL).
  Filtr oparty na wzorcach nie zna każdego formatu, więc po wdrożeniu przegląda się próbkę zdarzeń (runbook), a „Data
  Scrubber” Sentry po stronie serwera zostaje włączony.
- **Jeden kanał na źródło, jedno zdarzenie na błąd.** W api zdarzenie zgłasza własny listener po zmapowaniu wyjątku na
  odpowiedź (tylko status 5xx), konsola i Messenger (tylko ostatnia próba) przez listenery bundla, a jawne logi od `error` przez
  handler Monologa z wykluczonymi kanałami, które powielają wyjątki. Błędy 4xx nie są zdarzeniami. Błąd przeglądarki sklepu
  i panelu zgłasza SDK przeglądarki, błąd serwera sklepu `onRequestError`. Ograniczone limity darmowego planu chronią: próbkowanie 0,1,
  brak zdarzeń z 4xx, ochrona przed skokami i limity zdarzeń w ustawieniach projektów (runbook).
- **Mapy źródeł sklepu i panelu** idą do Sentry z budowania obrazów produkcyjnych na `main` (job `images` workflowu `deploy.yml`,
  token jako sekret budowania, flaga wysyłki jako argument budowania, więc część klucza cache), dopasowane przez debug ID
  i usuwane z obrazu: etapy `prod` nie zawierają żadnego pliku `.map`, więc mapy nie są publiczne. Bez sekretu wysyłka jest
  pomijana (wpis w podsumowaniu runu), a wysyłka, która się nie uda, kończy budowanie obrazu błędem. Telemetria wtyczek budowania
  jest wyłączona.
- **Bez ciągłego profilowania eBPF (Pyroscope przez Alloy `pyroscope.ebpf`).** Eksperyment na lokalnym stosie
  (`docs/reports/pyroscope-ebpf-experiment-2026-12-05.md`) pokazał, że nie daje nazw funkcji tam, gdzie leży koszt:
  PHP w FrankenPHP to build ZTS, którego profiler nie obsługuje (`executor_globals not found`), Go jest nowsze niż
  obsługiwane, a Node daje tylko część nazw ze zminifikowanego bundla. Wymaga też `hostPID`, montowania `hostPath`
  i capabilities spoza profilu baseline, czyli wyjątku od `monitoring-no-host-access` dla obcego obrazu z dostępem do
  pamięci każdego procesu węzła. Wolumen zmieściłby się w darmowym planie, więc koszt nie jest powodem. Profiluje się
  na żądanie w oknie pomiarowym (SPX i Symfony Profiler w `api-profiler`, inspektor Node, lokalnie SPX w CLI), a na
  serwerze patrzy się na metryki (p95/p99 API z kubełków Caddy, pętla zdarzeń i GC Node, Varnish) i trace'y Sentry
  włączane na czas diagnozy.

## Konsekwencje

- Alerty zależą od działania Alloy i kube-state-metrics: bez nich nie ma metryk, a `absent` zamienia ciszę w alert (`OrderExpiryMissing`
  i `RateLimitsOff` po 30 minutach, `ClusterSilent` po 15). `NodeDiskFull`
  patrzy na jeden węzeł; wyciszenie na czas prac jest ręczne i może zostać zapomniane.
- Grafana Cloud dostaje logi i metryki klastra: dane klientów w nieprzewidzianym formacie (np. imię i adres w treści wyjątku
  poza parametrami Doctrine) mogą przejść maskowanie; ograniczają to korpus testowy, przegląd próbki po wdrożeniu i zasada
  wyłączania źródła do czasu poprawki. Przekroczenie darmowego planu Grafana Cloud odrzuca nadmiar; lista dozwolonych metryk
  i pomiar po wdrożeniu. Metryki baz nie niosą wartości z tabel ani tekstu zapytań (lista kolektorów i etykiet).
- Bez ciągłego profilowania problem, który pojawia się na serwerze tylko czasem, widać w metrykach i logach, ale nie
  w funkcjach: trzeba go odtworzyć w oknie pomiarowym albo lokalnie pod profilerem. Powrót do profilowania eBPF to nowa
  decyzja, gdy profiler obsłuży PHP ZTS i bieżące Go, a wymaganie dostępu do hosta zostanie ocenione od nowa.
- Interfejs chartu `k8s-monitoring` zmienia się między głównymi wersjami (operator od 3.x, `destinations` w 4.x), a obraz
  Alloy zależy od wersji chartu: aktualizacja to osobna zmiana (wersje i digesty archiwów chartów są w
  `infra/k8s/scripts/monitoring-render.sh`, obraz Alloy w `infra/k8s/scripts/tools.sh`).
- Ryzyko rezydualne operatora: przejęty operator może uruchomić w `monitoring` dowolny obraz z kontem usługi tej przestrzeni
  (tworzenia nie da się ograniczyć do nazw), więc pośrednio ma prawa kolektora (odczyt podów, ich logów i zdarzeń całego
  klastra, token `grafana-cloud`, którym wyśle dane dokądkolwiek) i kube-state-metrics (lista obiektów klastra bez sekretów
  i ConfigMap). Może zatrzymać zbieranie (zmienić albo usunąć Alloy) i, bez limitów zasobów przestrzeni, zająć węzeł.
  Nie zmieni Deploymentu kube-state-metrics ani DaemonSetu `monitoring-node-exporter` (`resourceNames`).
  Zmieni tylko swoje obiekty `monitoring-alloy`; DaemonSet z `/var/log` może utworzyć tylko pod tą nazwą, więc jego odczyt logów węzła daje mu tylko to, co zmiana zasobu `Alloy`. Nie dostanie się do hosta poza `/var/log` ani do tokenów kont przez sekrety, nie otworzy portu węzła, nie
  przejmie ruchu przez `externalIPs` i nie wywłaszczy podów sklepu klasą priorytetu systemu (polityki dopuszczania) i nie
  czyta sekretu `shop-secrets` (RBAC); kolektor też nie.
- Klaster nie ma stałej NetworkPolicy, więc każdy pod sięga po sieci do każdej usługi każdej przestrzeni. Jedyna reguła to
  tymczasowa `shop-closed` w przestrzeni `shop`, którą zakłada `make -C infra/k8s close`, a usuwa `make -C infra/k8s open`, żeby
  zamknąć sklep (ruch przychodzący do podów tylko z podów przestrzeni i z Alloy z `monitoring` na
  portach jego celów: 5432, 9200, 6379, 15692, 9180 i 9464; poza chartem, bez
  śledzenia Argo CD; `docs/features/demo-scale/spec.md`); istnieje tylko przy zamkniętym sklepie i nie jest
  zabezpieczeniem sieci. Redis działa bez
  hasła i trzyma sesje sklepu z tokenami OIDC klientów, a Elasticsearch działa bez security (`xpack.security.enabled: false`).
  Każdy pod w `monitoring`, także przejęty operator bez tworzenia czegokolwiek, czyta i zmienia sesje klientów przez
  `redis.shop:6379` (podszycie się pod klienta) i indeks wyszukiwarki przez Elasticsearch, tak samo jak każdy pod w `shop` i każdy obcy obraz tam
  (Keycloak, Varnish, imgproxy, Elasticsearch). Polityki dopuszczania i RBAC tego nie ograniczają; zamknięcie wymaga
  NetworkPolicy z domyślną odmową, hasła Redisa i security Elasticsearcha.
- RBAC kolektora i operatora jest w manifeście, nie w chartcie: funkcja chartu, która potrzebuje innego zasobu (nowa wersja
  albo włączona opcja), kończy się błędem `forbidden` w logu Alloy albo operatora (wyłapuje go `monitoring-smoke`), a nie
  cichym poszerzeniem uprawnień; brakującą regułę dopisuje się w `extraObjects`.
- Sentry jest zewnętrznym procesorem danych poza naszą kontrolą; granicą jest filtr SDK, a nie zaufanie do dostawcy. Jawny DSN
  pozwala każdemu wysyłać zdarzenia do projektu, a api kontynuuje trace z nagłówków `sentry-trace` i `baggage` (tego wymaga panel),
  więc ruch z internetu może wymusić śledzenie swoich żądań: ogranicza to ochrona przed skokami i limity projektu, nie kod.
- Zdarzenie błędu w api wysyła się synchronicznie, więc przy niedostępnym Sentry odpowiedź 5xx, log `error` albo obsługa wiadomości
  w workerze opóźniają się najwyżej o limit transportu (2 s); transakcje wysyła się po odpowiedzi.
- Brak ruchu wychodzącego do Sentry nie psuje niczego: SDK gubi zdarzenia. Gdy klaster dostanie NetworkPolicy dla ruchu wychodzącego,
  ruch do `*.ingest.de.sentry.io` trzeba dopuścić.
