# DEPLOY: środowisko wdrożeniowe na k3s

Pierwsze wdrożenie sklepu i panelu poza komputerem dewelopera: jeden serwer, jeden klaster k3s, jeden pipeline,
GitOps przez Argo CD. Na start działa jako demonstracja (sklep publiczny z informacją o symulowanych płatnościach,
`noindex`, panel z logowaniem Keycloaka (Cloudflare Access opcjonalny, domyślnie wyłączony), rejestracja wyłączona, potwierdzenia zamówień nie wychodzą na zewnątrz). Te
ograniczenia są wartościami konfiguracji, więc przejście na publiczny sklep nie wymaga przebudowy obrazów ani
architektury. Klaster nie robi kopii zapasowych: dane demo odtwarza generator (sekcja „Dane i ich utrata”); logi i metryki
klastra trafiają do Grafana Cloud przez Grafana Alloy (aplikacja Argo CD `monitoring`, `docs/features/deploy-ops/spec.md`,
O5 i O7); alerty (zajęty dysk węzła, brak sygnału z klastra, niegotowy workload, nieudane CronJoby) to
`PrometheusRule` w chartcie, synchronizowany do Grafana Cloud (`docs/features/deploy-ops/spec.md`, O6).

Issues: #175
Zakres: `infra/k8s`, `infra/elasticsearch`, `.github/workflows/deploy.yml`, `.github/workflows/ci.yml`, `.github/scripts`, `.gitignore`, `apps/api/Dockerfile`, `apps/api/docker`, `apps/api/.dockerignore`, `apps/api/bin`, `apps/store/Dockerfile`, `apps/store/.dockerignore`, `apps/store/next.config.ts`, `apps/store/app/layout.tsx`, `apps/store/app/api/site`, `apps/store/src/api/client.ts`, `apps/store/src/components`, `apps/store/src/account`, `apps/admin/Dockerfile`, `apps/admin/.dockerignore`, `apps/admin/docker`, `apps/admin/index.html`, `apps/admin/public`, `apps/admin/src/auth`, `apps/admin/src/api/client.ts`, `apps/admin/src/config`, `Makefile`, `CLAUDE.md`, `apps/api/CLAUDE.md`, `apps/store/CLAUDE.md`, `apps/admin/CLAUDE.md`, `docs/vision.md`, `docs/adr`, `tools/rulesets`

## Cel i zakres

- Produkcyjne obrazy `api` (także dla workera, Jobów i CronJobów), `store`, `admin` i `elasticsearch`, budowane
  w GitHub Actions z commita `main` przy każdym wdrożeniu i wypychane do GHCR.
- Helm chart całego stosu w `infra/k8s/`, wdrażany przez Argo CD z gałęzi `deploy-images` (snapshoty z plikiem
  digestów obrazów).
- Sekrety w repo tylko zaszyfrowane (Sealed Secrets).
- Migracje i przygotowanie indeksu jako Job przed startem nowej wersji, nigdy przy starcie kontenera aplikacji.
- Jednorazowa, idempotentna inicjalizacja katalogu demo; kolejne wdrożenia nie nadpisują danych.
- Keycloak bez kont demo, z realmami aktualizowanymi addytywnie; pierwszy administrator zakładany po zgodzie
  użytkownika.
- Poczta przez Brevo SMTP dla Symfony Mailera i Keycloaka (SPF, DKIM, DMARC w Cloudflare); wysyłka potwierdzeń
  zamówień przez Brevo za przełącznikiem, na start wyłączonym.
- Ograniczenia startowe sterowane konfiguracją: pasek demonstracji, `X-Robots-Tag: noindex`, rejestracja
  i logowanie klientów, poczta zamówień; opcjonalny Cloudflare Access przed panelem (domyślnie wyłączony).
- Brzeg sieci: Cloudflare; origin przyjmuje HTTP(S) tylko od Cloudflare.
- Weryfikacja bez serwera: statyczny check chartu i smoke test na k3d (instalacja, aktualizacja i podstawowe sprawdzenia
  HTTP) w pełnym CI, na standardowym runnerze.
- Bootstrap czystego VPS-a i wdrożenie wykonywalne przez Claude Code po SSH, z jawnymi punktami zgody i krokami
  użytkownika.

## Poza zakresem

- Alerty z treści logów i automatyczne wyciszanie alertów. Tu logi, metryki i alerty w Grafana Cloud (Alloy,
  `PrometheusRule`) i włączenie backupu VPS-a od dostawcy (runbook).
- Osobne środowiska demo i produkcji, wiele węzłów, autoskalowanie, Rancher, własny Prometheus i Loki.
- Publiczny panel z kontami demo i nocny reset danych: poza celem (`docs/vision.md`, „Poza zakresem”).
- Sentry (SDK w api, store i admin) oraz trace'y i Sentry Performance – #180.
- Włączenie publicznej rejestracji: CUSTOMER-ACCOUNT (#776), po polityce prywatności (#770) i limicie żądań do
  Keycloaka; środowisko ma przełącznik i działającą weryfikację e-mail. Wysyłka zamówień przez Brevo jest poza celem
  demo (Mailpit).
- Testy obciążeniowe.
- Zakup serwera, domeny, założenie kont zewnętrznych (Cloudflare, Brevo), ruleset,
  środowiska `production` i `sentry` oraz deploy key na GitHubie oraz samo uruchomienie na serwerze – według runbooka (agent prowadzi kroki oznaczone
  „agent”). Repo, jego testy i CI nie wymagają serwera ani zmian w ustawieniach repo.
- Sprawdzenie nazwy sklepu w bazach znaków towarowych (UPRP, EUIPO).
- Zmiany środowiska lokalnego poza wspólnym skryptem seedów i przełącznikami sklepu (ich wartości domyślne dają zachowanie lokalne).

## Decyzje

- **D1. k3s na jednym węźle, Traefik z k3s jako ingress, `local-path` jako storage.**
- **D2. Własny chart zamiast gotowych chartów usług.** Jeden chart `infra/k8s/charts/shop` z szablonami dla każdej
  usługi compose, na tych samych obrazach i wersjach co `infra/docker-compose.yml`. Elasticsearch i Keycloak działają na
  obrazach budowanych z tych samych Dockerfile co w compose (`infra/elasticsearch/Dockerfile`, `infra/keycloak/Dockerfile`). Gotowe charty tylko dla
  platformy: Argo CD, Sealed Secrets, `k8s-monitoring` (Grafana Alloy) i `prometheus-operator-crds` (CRD, m.in.
  `PrometheusRule`), każdy przypięty wersją jako osobna aplikacja Argo CD.
- **D3. Nazwy usług w klastrze takie jak w compose**; wewnętrzne adresy i VCL (`api:80`) bez zmian.
- **D4. Gałąź `deploy-images`, wdrożenie przy każdym pushu do `main`.** Każdy push do `main` uruchamia
  `.github/workflows/deploy.yml` (ręcznie: `gh workflow run deploy.yml --ref main`); `main` przyjmuje tylko PR z zielonym
  pełnym CI (`checks`, `e2e`). `deploy-images` to kolejne snapshoty: każdy commit ma drzewo commita z `main` plus
  wygenerowany plik `infra/k8s/environments/prod/values-images.yaml` (`image.tag: <sha>` i
  `image.digests.{api,store,admin,elasticsearch,keycloak}`) i dwóch rodziców: poprzedni `deploy-images` (gdy istnieje) i commit
  z `main`. Commit tworzy workflow przez `git commit-tree` (tymczasowy indeks, working tree nietknięty); bez merge'a
  i bez force-pusha, a komunikat ma SHA źródłowego commita i pięć digestów (ślad od wdrożenia do commita). Ponowny run
  tego samego commitu z identycznym drzewem nie tworzy nowego snapshotu. Argo CD śledzi tylko `deploy-images`: aplikacja
  `shop` ma jedno źródło (repo, `targetRevision: deploy-images`, ścieżka `infra/k8s/charts/shop`, `helm.valueFiles`
  `../../environments/prod/values.yaml` i `../../environments/prod/values-images.yaml`, bez `ignoreMissingValueFiles`).
  Pozostałe aplikacje (`root`, sekrety) też czytają `deploy-images`, więc całe wdrożenie ma jedną rewizję. Obrazy są
  wdrażane po digeście (`image.digests`, `image.requireDigests: true`), bez `latest`, bez fallbacku do tagów, bez Image
  Updatera. `root` i `shop` mają automatyczną synchronizację z `prune`, bez `selfHeal`: ręczna zmiana na klastrze zostaje
  do następnej synchronizacji z gita. Workflow po zbudowaniu obrazów z tagiem SHA raz generuje plik
  (`infra/k8s/scripts/images-values.sh`), sprawdza render `prod` z tym plikiem (`infra/k8s/scripts/verify-images.sh`)
  i pushuje snapshot (`.github/scripts/deploy-ref.sh`, deploy key z sekretu `DEPLOY_KEY` środowiska `production`, bez
  `--force`): błąd walidacji albo pusha nie publikuje niczego. Gałąź chronią dwa rulesety na `refs/heads/deploy-images`:
  `deploy` (`tools/rulesets/deploy.json`: `deletion` i `non_fast_forward`, bez żadnego aktora bypass) i `deploy-push`
  (`tools/rulesets/deploy-push.json`: reguły `creation` i `update`, jedyny aktor bypass to deploy key, typ `DeployKey`,
  tryb `always`); bez wymogu PR. Aktor `DeployKey` obejmuje każdy deploy key repo z prawem zapisu, więc repo ma mieć tylko
  jeden taki klucz. Założenie rulesetów i deploy keya oraz próby (push innym poświadczeniem i usunięcie odrzucone, push
  deploy keyem przyjęty) to krok runbooka. Obrazy z digestami, do których odwołuje się `deploy-images`, nie mogą być
  usuwane z GHCR (cofnięcie wersji to powrót do starszego snapshotu): żadna retencja pakietów ani workflow nie usuwa ich
  wersji (test w `check`).
- **D5. Sealed Secrets.** Publiczny certyfikat kontrolera trafia do repo przy bootstrapie, więc kolejne sekrety
  zaszyfruje każdy (także agent) bez dostępu do klastra. Kopia klucza prywatnego kontrolera jest u użytkownika.
- **D6. TLS i dostęp do originu.** Cloudflare w trybie proxy, „Full (strict)”, certyfikat Cloudflare Origin CA jako
  zaszyfrowany sekret TLS Traefika. Ruch HTTP(S) spoza Cloudflare odrzuca middleware Traefika `ipAllowList` z zakresami
  Cloudflare (lista w wartościach chartu, aktualizowana skryptem), na wszystkich ingressach; serwis Traefika ma
  `externalTrafficPolicy: Local`, więc Traefik widzi prawdziwy adres źródłowy. Firewall hosta (ufw) chroni tylko
  porty hosta (SSH i API k3s), bo ruch do Traefika k3s kieruje DNAT-em z pominięciem łańcucha INPUT.
- **D7. Konfiguracja frontów w czasie uruchomienia.** Obrazy są budowane raz. Panel czyta adresy z `/config.js`
  generowanego przy starcie kontenera nginx; sklep podaje przełączniki przeglądarce z dynamicznego endpointu
  `/api/site` (przeglądarka trzyma odpowiedź 5 minut, Varnish też: tag `pages`, więc zmianę zmiennych wdraża `purge-caches`), więc HTML stron w Varnishu jest niezależny od przełączników.
- **D8. Kolejność startu wymuszają initContainery, fale Argo ją porządkują.** Każdy pod i Job czeka w initContainerze
  na to, czego potrzebuje; fale ustawiają zależności wcześniej niż zależnych. Ta sama kolejność działa przy
  pierwszej synchronizacji pustego klastra, przy aktualizacji i w smoke teście instalowanym Helmem bez fal.
- **D9. Keycloak: realmy z chartu, aktualizowane addytywnie.** Chart renderuje pliki realmów z repo bez sekcji
  `users` i z podstawionymi adresami (Helm `fromJson`). Job `keycloak-config` (obraz Keycloaka, `kcadm`) zakłada realm,
  gdy go nie ma, a gdy jest, robi `partialImport` z `ifResourceExists=SKIP` (dodaje brakujące klienty, role i grupy,
  niczego nie nadpisuje). Potem zawsze ustawia wartości sterowane konfiguracją: sekret klienta `store`, `redirectUris`
  i `webOrigins` z domeny, flagi przepływów i PKCE klientów (także `admin-cli` bez ROPC), rejestrację, `verifyEmail`
  z ważnością linku weryfikacyjnego (atrybut realmu `actionTokenGeneratedByUserLifespan.verify-email`), politykę haseł, brute force, rotację refresh tokenów i zdarzenia z pliku realmu
  (`docs/features/identity-hardening/spec.md`, D7), SMTP, sekret klienta
  `backoffice-api` i role jego konta usługi oraz teksty realmu z `localizationTexts` pliku realmu (dodane albo
  zastąpione, inne zostają; `docs/features/legal-content/spec.md`, L7). W realmie `backoffice` buduje brakujący
  przepływ logowania `browser-totp`, sprawdza niezmienniki wyjątku od TOTP i przypina przepływ; wymagania TOTP, które
  zmienia panel, nie rusza (`docs/features/admin-totp/spec.md`, „Job”), i zakłada brakujące konta testowe panelu
  z grupy-znacznika `panel-test-accounts`; innych kont nie zakłada ani nie zmienia. Nie usuwa użytkowników, haseł ani zasobów poza
  starszymi przepływami logowania realmu `backoffice`. Pliki
  realmów w repo (publicznym) mają konta demo z hasłami i sekretami TOTP, więc w klastrze nie trafiają do realmów.
  Lokalny `--import-realm` z kontami demo działa jak w compose.
- **D10. Ograniczenia startowe są wartościami chartu** (`environments/prod/values.yaml`): `demoNotice`, `noindex`,
  `customerAccounts` (rejestracja w realmie `shop` i link logowania w sklepie), `orderMail` (`brevo` albo `mailpit`).
  Zmiana to commit z wartością, który przechodzi zwykły pipeline (PR, pełne CI, wdrożenie po merge'u); kod i obrazy się
  nie zmieniają. Cloudflare Access jest konfiguracją Cloudflare (runbook): aplikacja z polityką listy e-maili zostaje,
  a polityka Bypass dla wszystkich wyłącza ją bez usuwania (domyślnie jest). Panel, API i Keycloak od Access nie zależą.
- **D11. Joby wersji nazwane sumą kontrolną** rewizji i konfiguracji Joba (`<job>-<hash>`): nowa rewizja albo zmiana
  wartości dotyczących Joba daje nowy Job, a ten sam stan nie uruchamia go ponownie. Bez `ttlSecondsAfterFinished`.
  Ponowienie nieudanego Joba bez nowej rewizji: `kubectl -n shop delete job <nazwa>` i synchronizacja `shop` w Argo CD (runbook).

## Adresy

Domena bazowa jest parametrem wartości chartu (`global.domain`); użytkownik poda ją przed uruchomieniem. Sklep stoi
pod `<sklep>.<domena>` (`global.storeSubdomain`; pusta wartość: sama domena). W `prod` to `store.worf.pl`, a samej
domeny `worf.pl` klaster nie obsługuje (decyzja właściciela).

| Host | Usługa | Dostęp |
|---|---|---|
| `<sklep>.<domena>` | store | publiczny; `X-Robots-Tag: noindex`, gdy `noindex` |
| `admin.<domena>` | admin | logowanie realmu `backoffice` (hasło, TOTP); opcjonalnie Cloudflare Access z listą e-maili, domyślnie wyłączony polityką Bypass |
| `api.<domena>` | api | publiczny; API panelu (token realmu `backoffice` i role) i strona płatności symulatora; sklep i webhooki symulatora wołają API wewnątrz klastra |
| `auth.<domena>` | keycloak | tylko `/realms/shop/`, `/realms/backoffice/` i `/resources/`; realm `master` i konsola administracyjna niedostępne z zewnątrz; bez Access (panel wymienia kod na token zapytaniem z innego originu), realm `backoffice` chronią hasło, TOTP (wymagane, wyjątek konta i globalne wyłączenie tylko z panelu: `docs/features/admin-totp/spec.md`) i limit żądań na adres IP |
| `img.<domena>` | imgproxy | publiczny; reguła cache Cloudflare dla całego hosta |

Argo CD, RabbitMQ, Mailpit, Garage, Elasticsearch i Postgres nie mają publicznego adresu; dostęp przez
`kubectl port-forward` po SSH.

## Obrazy produkcyjne

Cztery obrazy `ghcr.io/piotrp321/shop/<app>:<sha commita>` (`api`, `store`, `admin`, `elasticsearch`), publiczne
(runbook ustawia widoczność pakietów; k3s pobiera je bez `imagePullSecret`).

- **api:** etapy: `runtime` (FrankenPHP, rozszerzenia, konfiguracja PHP i Caddy), `base` z niego (Composer, git,
  unzip, entrypoint z `composer install`, jak w compose), `build` z `base` (`composer install --no-dev
  --classmap-authoritative`, rozgrzany cache `prod`), `prod` z `runtime` (kod i `vendor` z `build`, produkcyjne opcache,
  bez entrypointu instalującego zależności, bez Composera, git i SPX), `dev` z `base` jako ostatni (używa go compose).
  Dane demo (`apps/api/fixtures`) są w obrazie. Ten sam obraz uruchamia workery (`worker`, `worker-payments`, `worker-scheduled`, `worker-jobs` i `worker-indexing`, te same transporty i limity co compose), Joby
  i CronJoby.
- **store:** etap `prod`: `next build` z `output: "standalone"` włączanym zmienną tylko w buildzie obrazu (lokalny
  `STORE_MODE=production` bez zmian), komenda `node server.js`. Build nie woła API.
- **admin:** etap `prod`: `vite build` i `nginx` (obraz unprivileged) z generowaniem `/config.js` przy starcie
  (`window.__ADMIN_CONFIG__`), fallbackiem SPA na `index.html` i `Cache-Control: no-cache` dla `index.html`
  i `/config.js`. Panel czyta najpierw `window.__ADMIN_CONFIG__`, a bez niego `import.meta.env`; lokalnie
  `public/config.js` jest pusty (bez 404 w `vite dev`). Brak wymaganego klucza w obu źródłach: błąd z nazwą klucza.
- **elasticsearch:** `infra/elasticsearch/Dockerfile`, ten sam, który buduje compose: oficjalny obraz Elasticsearch
  przypięty digestem i wtyczka `analysis-stempel` instalowana w czasie buildu (jej wersja jest wersją Elasticsearch).
  Wersje w compose i w klastrze są zgodne z definicji. W `prod` Elasticsearch jest wskazany wyłącznie digestem
  (`<rejestr>/elasticsearch@<digest>`, bez tagu rewizji): to jeden pod StatefulSetu, więc jego restart wyłącza
  wyszukiwanie. Build z cache warstw daje ten sam digest, gdy `infra/elasticsearch` się nie zmienił, więc takie
  wdrożenie go nie restartuje; nowy digest (zmiana katalogu albo build bez cache, który pobiera nowsze pakiety
  `microdnf upgrade`) restartuje.
- **keycloak:** `infra/keycloak/Dockerfile`, ten sam, który buduje compose: oficjalny obraz Keycloaka przypięty digestem
  i motywy logowania realmów (`infra/keycloak/themes`) skopiowane do `/opt/keycloak/themes`. Realmów w obrazie nie ma
  (compose je montuje, chart ma je w ConfigMapie `keycloak-realms`). Motywy nie są ConfigMapą, bo sekret wydania Helm
  przekroczyłby 1 MiB; w `prod` Keycloak jest wskazany wyłącznie digestem (`<rejestr>/keycloak@<digest>`, bez tagu rewizji), a build ma stały
  czas utworzenia i czasy plików warstw (`SOURCE_DATE_EPOCH=0`, `rewrite-timestamp=true`): digest zależy tylko od zawartości `infra/keycloak`, więc wdrożenie, które jej nie
  zmieniło, nie restartuje Keycloaka (strategia Recreate: logowanie nie działa w czasie restartu), a zmiana motywu
  restartuje. Lokalnie po zmianie motywu: `docker compose up -d --build keycloak`. Obraz używa też Job `keycloak-config`.
- Wdrożenie po digeście, nigdy `latest`: obraz własny to `<rejestr>/<app>:<sha>@<digest>` (Keycloak i Elasticsearch:
  `<rejestr>/<app>@<digest>`), gdy wartość `image.digests.<app>` jest podana, inaczej `<rejestr>/<app>:<sha>`; w `prod` tag i digesty daje wyłącznie plik
  `values-images.yaml` snapshotu (D4). `image.requireDigests: true` (profil `prod`)
  wymaga wszystkich pięciu digestów (`sha256:` i 64 znaki hex); podany digest zawsze musi mieć ten format,
  a `image.tag` nie może być `latest` (schemat wartości, błąd renderu z nazwą wartości). Profil `ci` digestów nie
  wymaga (smoke test importuje obrazy lokalne po tagu).
- Obrazy usług bez własnego kodu (`images.*` w wartościach chartu) mają postać `nazwa:tag@sha256:<digest indeksu
  wieloarchitekturowego>`, z tagiem takim jak w `infra/docker-compose.yml`; compose zostaje przy samych tagach.
- Kontenery przy starcie niczego nie pobierają (wtyczek ani innych artefaktów); klaster pobiera tylko obrazy
  o przypiętych digestach.
- Compose buduje `api` i workery (jeden obraz) z `target: dev`, a `store` i `admin` bez `target` (ostatni etap, `dev`), więc
  lokalny `make up` nie zależy od etapów `prod`.
- Usługi bez własnego kodu używają obrazów i wersji z `infra/docker-compose.yml`. `garage-init` w klastrze: kontener
  Alpine uruchamia `infra/garage/init.sh` z binarką Garage zamontowaną z jej obrazu wolumenem typu `image` (bez kopii
  w `emptyDir`). Wolumen `image` (ImageVolume) jest alfa w Kubernetes 1.31–1.32, betą domyślnie wyłączoną w 1.33–1.34,
  betą domyślnie włączoną w 1.35 i stabilny od 1.36; wymaga też runtime'u z obsługą wolumenów obrazów (containerd 2.1
  lub nowszy). Wymaganie: k3s/Kubernetes ≥ 1.36. Pilnuje go `kubeVersion: ">=1.36.0-0"` w `Chart.yaml` (Helm, a przez
  niego Argo CD, odmawia renderu dla starszego klastra). Smoke test i bootstrap serwera używają tego samego k3s
  `v1.36.6-k3s1` (`infra/k8s/scripts/tools.sh`); bootstrap odmawia wersji starszej niż v1.36. Konfiguracja z repo
  (VCL, `garage.toml`, init Postgresa, `init.sh`, realmy) trafia do ConfigMap przez symlinki w
  `infra/k8s/charts/shop/files/`, które Helm i Argo CD czytają wewnątrz repo; test w `check` pilnuje, że symlinki
  nie wychodzą poza repo, a ConfigMap mają treść oryginałów. Skrypty Jobów (`initialize.sh`, `keycloak-config.sh`) są
  zwykłymi plikami w `files/scripts/`.

## Chart `shop`

- Usługi stanowe (Postgres, Elasticsearch, RabbitMQ, Redis, Garage) jako StatefulSety z PVC `local-path`.
  Elasticsearch `single-node`, bez security (bez publicznego adresu).
- Bezstanowe (api, worker, worker-payments, worker-scheduled, worker-jobs, worker-indexing, store, admin, imgproxy, varnish, keycloak, mailpit) jako Deploymenty z jedną repliką
  (wyjątek: `worker-indexing`, którego liczbę replik ustawia `workers.indexing.replicas`) i sondami jak health checki compose. Wszystkie poza Keycloakiem mają `RollingUpdate` z `maxUnavailable: 0`
  i `maxSurge: 1`: nowy pod, który nie staje się gotowy, zostawia działający stary.
- Keycloak ma strategię `Recreate`: przy starcie migruje schemat swojej bazy i nie wspiera dwóch wersji na jednej bazie,
  więc stary pod kończy działanie, zanim wystartuje nowy. Przy zmianie szablonu poda Keycloaka (obraz, zmienne, zasoby)
  logowanie i odświeżanie tokenów nie działają od zatrzymania starego poda do gotowości nowego (pobranie obrazu, start,
  migracja); sesje są w bazie i przetrwają restart. Wdrożenie, które Keycloaka nie zmienia, go nie restartuje (etykiety
  poda nie zawierają rewizji). Nowy pod, który nie staje się gotowy, nie zostawia starego: logowanie nie działa do
  naprawy, a wdrożenie zatrzymuje się na Jobie `keycloak-config`, który czeka na gotowego Keycloaka. Powrotu do starszej
  wersji na zmigrowanej bazie nie ma: baza `keycloak` powstaje od nowa (`keycloak-config`
  zakłada realmy, `create-admin` konta personelu).
- Keycloak w trybie `start`, za proxy (`KC_PROXY_HEADERS=xforwarded`, `KC_HTTP_ENABLED=true`),
  `KC_HOSTNAME=https://auth.<domena>`, `KC_HOSTNAME_BACKCHANNEL_DYNAMIC=true`, bez `--import-realm` (D9).
- Fale i Joby (D8, D11):

  | Fala | Zasoby | Czeka w initContainerze na |
  |---|---|---|
  | −2 | Secret, ConfigMap, middleware Traefika, ServiceAccount `shop-wait` z Role i RoleBinding | – |
  | −1 | StatefulSety, Keycloak, Mailpit | Keycloak: Postgres |
  | 0 | Joby `garage-init`, `migrate` (`doctrine:migrations:migrate --no-interaction`, `catalog:search-index:setup`), `keycloak-config` | Garage; Postgres i Elasticsearch; gotowy Keycloak |
  | 1 | Deploymenty api, worker, worker-payments, worker-scheduled, worker-jobs, worker-indexing, store, admin, imgproxy, varnish; Ingress; CronJob | api, workery i worker-indexing: `doctrine:migrations:up-to-date` (api, worker i worker-indexing także RabbitMQ, workery komend na RabbitMQ nie czekają); store: Redis; imgproxy: Garage z bucketami |
  | 2 | Job `initialize` (dane startowe) | zakończony rollout Deploymentów api, varnish, store, worker, worker-payments, worker-scheduled, worker-jobs, worker-indexing |
  | 3 | Job `purge-caches` (`storefront:cache:purge-all`) | zakończony rollout Deploymentów api, varnish, store |

  Nieudana migracja: nowe `api`, `worker`, `worker-payments`, `worker-scheduled`, `worker-jobs` i `worker-indexing` nigdy nie są gotowe, stare działają (`maxUnavailable: 0`).
- `initialize` i `purge-caches` czekają na rollout (`kubectl rollout status`) w initContainerach z obrazem `kubectl`,
  a nie na odpowiedź Service, którą mógłby jeszcze dać stary pod. Te Joby działają na ServiceAccount `shop-wait`
  (Role: tylko `get`, `list`, `watch` na `deployments`), a token API Kubernetes (wolumen `projected`) montują tylko te
  initContainery. Pozostałe pody i kontenery nie montują tokenu (`automountServiceAccountToken: false`). Deploymenty
  mają `progressDeadlineSeconds` nie krótszy niż czas oczekiwania Jobów (1500 s).
- Kontroler NetworkPolicy k3s (kube-router) dopuszcza nowy pod do polityk usług ok. 200 ms po starcie jego pierwszego
  kontenera, a wcześniejsze połączenia odrzuca („Connection refused”). Joby i CronJoby, które łączą się z usługami
  zaraz po starcie (`initialize`, `purge-caches` po oczekiwaniu na rollout, CronJoby i Joby z nich), mają więc
  initContainer `network-ready`: co 0,2 s próbuje połączenia TCP z każdą usługą joba i przepuszcza dalej, gdy wszystkie
  je przyjmą; po 180 s od startu kończy pod błędem z nazwą usługi (180 s obejmuje restart usługi: Elasticsearch i Keycloak
  startują ok. 30 s, Postgres ma 30 s na zatrzymanie). Pod ma jeden adres, więc dopuszczenie initContainera
  dotyczy też kontenera głównego. Joby fali 0 i CronJob `load` mają zamiast tego oczekiwanie bez limitu na swoją usługę
  (przy instalacji usługa może jeszcze startować). Joby pomiaru
  (`make measure`), które działają przy zamkniętym sklepie (domyślna odmowa chartu obejmuje wszystkie pody), mają ten sam
  initContainer z tego samego pliku `files/scripts/network-ready.sh`; Job W13 ma ten sam initContainer.
- Middleware Traefika: `ipAllowList` (D6) na wszystkich ingressach; `X-Robots-Tag: noindex` na wszystkich hostach,
  gdy `noindex: true`; `hsts` (`Strict-Transport-Security: max-age=31536000`, bez `includeSubDomains` i `preload`)
  na wszystkich hostach, tylko gdy `ingress.tls` (`prod`; profil `ci` jest bez TLS i bez HSTS). Pozostałe nagłówki
  bezpieczeństwa wysyłają aplikacje (`docs/features/hardening/spec.md`, D10).
- `clientIpHeader` (domyślnie puste) trafia jako `CLIENT_IP_HEADER` do `api` i `store`: nagłówek z adresem klienta,
  po którym liczą się limity API (`docs/features/hardening/spec.md`, D2 i D3). `prod` ma `CF-Connecting-IP`, który
  ustawia Cloudflare (żądanie z nagłówkiem podanym przez klienta Cloudflare odrzuca, błąd 1000), a `ipAllowList` nie wpuszcza nikogo poza Cloudflare na żaden host (także `api.`
  i `auth.`). `clientIpHeader` przy `ipAllowList.enabled: false` kończy render błędem, chyba że profil potwierdza to
  wartością `clientIpHeaderWithoutAllowList: true` (tylko pomiar na lokalnym klastrze); to potwierdzenie razem
  z `image.requireDigests: true` (obrazy wydania) też kończy render błędem.
- CronJob `cart:purge-expired` (co godzinę, `concurrencyPolicy: Forbid`, strefa `Europe/Warsaw`).
- Limity CronJobów uruchamianych harmonogramem (`order-expiry`, `sitemap-generate`, `cart-purge-expired`,
  `transfers-purge`): `Forbid`, `startingDeadlineSeconds` (przebieg spóźniony ponad limit czeka na następny termin),
  `backoffLimit: 1` (jedno ponowienie; każdy przebieg jest bezpieczny do powtórzenia) i `activeDeadlineSeconds`
  kończący zawieszony przebieg. Wartości i ich test: `tests/test_jobs.py` (`ScheduledCronJobLimitsTest`).
- CronJob `demo-data` (profile `prod`, `ci` i `load`; `demoData.enabled`): zawieszony (`suspend: true`), jego Job zastępuje
  dane sklepu danymi profilu generatora albo seedem, więc sam się nie uruchamia, a skrypt `files/scripts/demo-data.sh`
  odmawia bez `DEMO_DATA_CONFIRM` (kod 64). Chart nie zna profilu: w `prod` Job powstaje wyłącznie z celu
  `make -C infra/k8s generate PROFILE=<profil>` po zgodzie użytkownika (dowolny profil z `profiles.yaml`, bez wdrożenia);
  nie zmienia stanu sklepu. Sklep zamyka i otwiera osobno
  `make -C infra/k8s close` i `open` (przełączają selektor polityki `public-entry` chartu). Miejsce profilu
  sprawdza `generate` przed kasowaniem danych. Opis: `docs/features/demo-scale/spec.md`,
  `docs/features/demo-data/spec.md`.
- CronJob `load` (każdy profil): zawieszony, obraz k6 z digestem w `images.k6`, Job uruchamia `load/smoke.js` na usługach
  klastra bez sekretów (sprawdzenie ścieżek sklepu po generowaniu danych przez `generate`).
- CronJob `reindex` (każdy profil): zawieszony, obraz, środowisko i sekrety API, Job uruchamia `catalog:reindex` (limit
  czasu `reindex.activeDeadlineSeconds`). Jego Joby tworzy wyłącznie `make -C infra/k8s reindex` po zgodzie
  użytkownika. Indeks ma zawsze jeden shard (stała w kodzie API; chart nie ma wartości ani zmiennej na shardy, schemat
  odrzuca `elasticsearch.shards`), a interwał odświeżania indeksu `elasticsearch.refreshInterval`
  (`SEARCH_REFRESH_INTERVAL`; `prod` `5s`, pozostałe profile `1s`; zmianę stosuje `setup` w Jobie `migrate`, bez
  przebudowy). Opis: `docs/features/search/spec.md`, „Infrastruktura”.
- Vhost testów RabbitMQ (`test`) nie istnieje: zakłada go tylko compose.
- Profile wartości:
  - `values.yaml` – wspólne; wymagane wartości walidowane schematem (`values.schema.json`), więc brak np. sekretu SMTP
    przy `orderMail: brevo` kończy render (i synchronizację Argo) błędem z nazwą wartości;
  - `environments/prod/values.yaml` – domena, przełączniki D10, `clientIpHeader: CF-Connecting-IP`, zasoby na serwer
    docelowy (8 vCPU, 32 GiB RAM, budżet 30 GiB): requesty pamięci i CPU wszystkich podów, które mogą istnieć naraz, z systemem i rezerwą
    w zasobach węzła, limity z overcommitem (reguła i scenariusze: `docs/adr/runtime-resources.md`, test `infra/k8s/tests/budget.py`);
    `demoData` (chwila odniesienia, sekret puli zdjęć, limit czasu 24 h)
    z zasobami Joba liczonymi w scenariuszu generatora;
  - `environments/ci/values.yaml` – odchudzony profil smoke testu: hosty `*.localhost`, zwykłe sekrety, bez
    `ipAllowList` i bez `clientIpHeader`, minimalne requesty, sterta ES 512 MB, mniejsza sterta Keycloaka, poczta do Mailpita; mieści się na `ubuntu-latest` (16 GB RAM, 4 vCPU, 14 GB SSD).

## Wdrożenie nowej wersji

1. Każdy push do `main` uruchamia `.github/workflows/deploy.yml` (ręcznie: `gh workflow run deploy.yml --ref main
   [-f profiler=true]`). `main` przyjmuje tylko PR z zielonym pełnym CI (`checks`, `e2e`; `docs/features/ci/spec.md`).
   Grupa `concurrency: deploy` nie anuluje trwającego przebiegu: przebiegi idą po kolei.
2. Job `images` buduje i wypycha obrazy `api`, `store`, `admin`, `elasticsearch`, `keycloak` z tagiem SHA (obraz `profiler` tylko przy
   `profiler=true`); wdrażane są po digeście (D4). Digesty są w podsumowaniu runu i w outputach joba, który raz generuje
   z nich plik `values-images.yaml`. Job zawsze buduje obrazy (z cache GitHub Actions) i przekazuje dalej wyłącznie
   digesty własnych budowań: obrazu, który już ma ten tag w rejestrze, nie przejmuje, bo tag może wypchnąć każdy przebieg
   workflowu repozytorium z `packages: write`.
3. Job `deploy` (jedyny z sekretem `DEPLOY_KEY`) działa w środowisku GitHub `production`: bez wymaganego zatwierdzenia,
   przyjmuje tylko gałąź `main`, a `DEPLOY_KEY` jest sekretem tego środowiska (sekret repozytorium o tej nazwie nie
   istnieje). Sprawdza render `prod` z plikiem digestów (każdy obraz własny to dokładnie
   `ghcr.io/piotrp321/shop/<app>:<sha>@<digest>`), publikuje snapshot na `deploy-images` (D4), a potem czeka, aż
   `https://api.<domena>/health` poda w polu `release` SHA commita (`APP_RELEASE` to tag obrazu), a sklep odpowie 200.
   Zasada dla całego repozytorium: sekret Actions inny niż `GITHUB_TOKEN` jest tylko sekretem środowiska z polityką
   gałęzi „tylko `main`”; `infra/k8s/tests/test_deploy_workflow.py` czyta każdy plik `.github/workflows` i pilnuje tego
   (ustawień środowisk w GitHubie nie widzi: to krok runbooka). Bez sekretu z deploy keyem (przed krokiem runbooka) job
   kończy się z ostrzeżeniem, bez publikacji.
4. Argo CD synchronizuje `root`, a przez niego `prometheus-crds`, `sealed-secrets`, `secrets`, `shop` i `monitoring` (fale
   −3, −2, −1, 0 i 1) z `deploy-images` (charty `sealed-secrets`, `prometheus-crds` i `monitoring` z ich repozytoriów Helm, w
   przypiętych wersjach); chart `shop` rozkłada zasoby w falach. `monitoring` jest ostatni: brak konta Grafana Cloud albo
   zły token zostawia `Degraded` tylko tę aplikację, a sklep działa i się wdraża.
5. Wycofanie wersji: revert na `main` (wdraża się samo) albo ponowne uruchomienie starszego przebiegu wdrożenia.
   Awaryjnie można w UI Argo CD zsynchronizować `shop` z poprzednim snapshotem `deploy-images` (jego obrazy zostają
   w GHCR; bez `selfHeal` nie trzeba wyłączać `root`); zostaje do następnego wdrożenia. Schemat bazy nie musi być zgodny
   z poprzednią wersją kodu (etap demo, `docs/vision.md`); cofnięcie wersji po zmianie niezgodnej to starszy snapshot
   `deploy-images` i ponowne wczytanie danych (`make -C infra/k8s generate`, `PROFILE=seed` albo profil wdrożonych
   wartości, zgoda użytkownika).

Zasady dla zmian w repo (dokumentacja w `apps/api/CLAUDE.md` i `CLAUDE.md`): zmiana schematu albo wiadomości
Messengera niezgodna z poprzednią wersją jest dopuszczalna na etapie demo i ma opisany sposób przejścia przy
wdrożeniu; zmiana usług, zmiennych,
transportów workera albo sekretów w compose i zmiana realmów (nowy klient, rola, adres) wymagają tej samej zmiany
w chartcie w tym samym PR.

## Dane startowe

- Wspólny skrypt `apps/api/bin/seed-demo` uruchamia komendy `<moduł>:seed-demo` w kolejności z `make seed`
  (z modułami PAYMENT) i `storefront:cache:purge-all`; w `prod` przekazuje `--force-reset`. `make seed` woła ten sam
  skrypt.
- Job `initialize` (fala 2, skrypt `files/scripts/initialize.sh`) liczy produkty, ceny, stany i zamówienia w bazie
  `shop` (zapytania tylko do odczytu) i rozróżnia trzy stany:
  - wszystkie cztery liczby są zerowe – wczytuje dane demo (`bin/seed-demo`, w `prod` z `--force-reset`);
  - są produkty, ceny i stany – sukces bez zmian, niezależnie od zamówień;
  - każdy inny stan jest mieszany – błąd z liczbami i bez zmian, np. pusty katalog z zamówieniami albo cenami (reset
    seeda by je skasował) albo produkty bez cen lub stanów (przerwana inicjalizacja, wymaga decyzji człowieka).
- Wyłączany wartością `initialize.enabled: false`. Na nowym klastrze `initialize` wczytuje dane demo.
- Inicjalizacja przerwana w połowie: kolejne uruchomienie kończy się błędem stanu mieszanego; runbook opisuje ponowne
  wymuszone wczytanie (`make -C infra/k8s generate PROFILE=seed`), które kasuje dane i wymaga zgody użytkownika.

## Keycloak i konta

- Realmy bez użytkowników demo, aktualizowane addytywnie (D9).
- Pierwszy administrator: `make -C infra/k8s create-admin LOGIN=… EMAIL=…` (po zgodzie użytkownika; może go uruchomić
  agent). Zakłada użytkownika w realmie `backoffice` z rolą `admin` bez hasła i wysyła mu przez SMTP Brevo e-mail
  z akcją „ustaw hasło” (`execute-actions-email`, link ważny 12 h); TOTP konfiguruje przepływ logowania. Hasło ustawia
  administrator w przeglądarce, więc nie trafiają do repo, skryptów, logów ani kontekstu agenta. Istniejący login albo
  e-mail: błąd (kod 3) bez zmian; błąd po założeniu użytkownika usuwa go, więc polecenie można powtórzyć.
- Konta klientów: `customerAccounts: true` w `prod` włącza rejestrację w realmie `shop` i link „Zaloguj się” w sklepie
  (przełącznik z `/api/site`; `false` je wyłącza). `verifyEmail` włączone, link weryfikacyjny ważny 24 h; e-mail weryfikacyjny (nadawca
  „Worf”, temat „Potwierdzenie adresu e-mail” z tekstów realmu) i reset hasła idą przez Brevo. Próby logowania, rejestracji i resetu hasła ogranicza reguła rate limiting Cloudflare `keycloak-shop-auth`
  (runbook `infra/k8s/README.md`, sekcja 4, krok użytkownika).
- Ochrona przed zgadywaniem haseł: logowanie, rejestrację i reset hasła ogranicza middleware `auth-ratelimit`
  ingressu, 30 żądań na minutę na adres IP, a Keycloak w obu realmach blokuje konto czasowo po 10 błędnych hasłach
  (od minuty do 15 minut, nigdy na stałe; `docs/features/identity-hardening/spec.md`, D1 i D2).

## Poczta

- SMTP realmów `shop` i `backoffice` (Keycloak) zawsze przez Brevo; `MAILER_DSN` API przez Brevo, gdy
  `orderMail: brevo`, a do Mailpita w klastrze, gdy `orderMail: mailpit` (start). Jeden zaszyfrowany sekret z danymi
  Brevo SMTP; nadawca z wartości chartu (domena użytkownika). Bez nowych zależności (transport SMTP Symfony).
- Runbook: rekordy SPF, DKIM (z panelu Brevo) i DMARC (`p=quarantine`, raporty na adres użytkownika) w Cloudflare,
  weryfikacja domeny nadawcy w Brevo, test wysyłki (`create-admin` jest pierwszym prawdziwym e-mailem).

## Sklep: przełączniki

- Endpoint `/api/site` (route handler, dynamiczny, `Cache-Control: public, max-age=300`: zmiana
  przełącznika dociera do przeglądarki najpóźniej po 5 minutach od odświeżenia kopii w Varnishu, która żyje 5 minut i jest
  czyszczona purge'em `pages` po wdrożeniu; obsługuje go `store-checkout` za Varnishem) zwraca `{ demoNotice, customerAccounts }`
  ze zmiennych serwera `STORE_DEMO_NOTICE` i `STORE_CUSTOMER_ACCOUNTS`. Domyślnie (lokalnie, w testach):
  `demoNotice: false`, `customerAccounts: true`, czyli zachowanie lokalne.
- Komponent klienta w layoutcie pokazuje przy dole okna (przypięty, poza przepływem strony, pod oknami dialogowymi)
  pasek: „Sklep demonstracyjny: płatności i zamówienia są symulowane, nic nie zostanie wysłane ani pobrane.”, gdy
  `demoNotice`; jego pojawienie się nie przesuwa strony, a na końcu strony jest miejsce na jego wysokość
  (`scroll-padding-bottom` dokumentu chroni element z fokusem). `AccountMenu` nie pokazuje „Zaloguj się”, gdy
  `!customerAccounts`. Błąd odczytu `/api/site`: bez paska i z linkiem (stan domyślny).
- Testy komponentów (z flagą, bez niej, błąd odczytu).

## Dane i ich utrata

Specyfikacja: `docs/features/deploy-ops/spec.md`; decyzja: `docs/vision.md`, „Wymagania niefunkcjonalne”.

- Klaster nie robi kopii danych. Dane demo nie mają wartości biznesowej, a po utracie serwera albo dysku odtwarza je
  generator (`make -C infra/k8s generate`, zgoda użytkownika) po `bootstrap` i wdrożeniu. Zamówienia złożone po
  generowaniu i zmiany z panelu giną.
- Obraz `rclone/rclone` jest w `images.rclone` z tagiem i digestem; służy do wczytania puli zdjęć demo
  (`apps/api/bin/upload-demo-photos`).
- Automatyczny backup VPS-a od dostawcy (runbook: włączenie przez użytkownika) byłby dodatkową kopią całego serwera; repo nie zna
  jego stanu, więc nic w chartcie ani w zabezpieczeniach generowania danych na nim nie polega.

## Sekrety

- Klucze z `infra/scripts/init-env.sh` oraz zewnętrzne: Brevo SMTP, certyfikat i klucz Cloudflare Origin CA. Zaszyfrowane
  sekrety są w `infra/k8s/environments/prod/secrets/` (SealedSecrety dla przestrzeni `shop`): `shop-secrets.yaml` (klucze
  `init-env.sh`), `shop-brevo-smtp.yaml` (`BREVO_SMTP_LOGIN`, `BREVO_SMTP_PASSWORD`), `shop-origin-tls.yaml` (typ
  `kubernetes.io/tls`; `ingress.tlsSecretName` w wartościach `prod` wskazuje go na wszystkich ingressach). Kontroler i
  sekrety stawiają aplikacje Argo `sealed-secrets` i `secrets` w falach przed `shop`. Token Grafana Cloud to
  `grafana-cloud.yaml` (klucz `GRAFANA_CLOUD_TOKEN`), który czyta Alloy (aplikacja `monitoring`) z przestrzeni `shop` przez Role
  tylko na ten sekret.
- `infra/k8s/scripts/seal-secrets.sh` (`make -C infra/k8s seal-secrets`, w kontenerze z `kubeseal` przypiętym wersją i
  digestem) szyfruje certyfikatem z repo (`environments/prod/sealed-secrets.pem`). Klucze z listy `init-env.sh` (czytanej z
  pliku) dopisuje tylko brakujące, z losową wartością; istniejących nie zmienia. Wartości zewnętrzne (login i klucz Brevo,
  certyfikat i klucz Origin CA, token Grafana Cloud) czyta interaktywnie z terminala (bez echa), nie z argumentów ani zmiennych, i nie
  wypisuje ich; tworzy je raz (gdy plik istnieje, niczego nie pyta); krok runbooka „użytkownik”. Brak certyfikatu, pusta
  wartość, zły format albo nieudany `kubeseal` kończą skrypt błędem bez zapisu (pliki powstają dopiero, gdy wszystko się
  udało), a plik w innym formacie niż zapisuje skrypt nie jest ruszany.
- `check` chartu: każdy klucz z `init-env.sh` jest w szablonie sekretu chartu (zawsze); gdy w repo jest certyfikat,
  także ma zaszyfrowaną wartość w `environments/prod/secrets/`. Zawsze: w tym katalogu są tylko SealedSecrety (jawny
  Secret to błąd), w przestrzeni `shop`, bez jawnych danych.

## Serwer, bootstrap i wdrożenie przez Claude Code

- Cele `infra/k8s/Makefile` działają z komputera użytkownika (narzędzia w kontenerach); `bootstrap` i `status` łączą się
  z serwerem po SSH (`HOST=user@adres`), pozostałe z klastrem przez standardowy `KUBECONFIG`. Dozwolone są też
  bezpośrednie `kubectl`, `helm` i `ssh`:
  - `bootstrap` (`SEALED_KEY_FILE=<kopia klucza>` opcjonalnie): na czystym Ubuntu 26.04 LTS przypięta wersja k3s (≥ v1.36,
    wymaganie chartu; instalator z tagu wydania), `vm.max_map_count=262144`, ufw (SSH i API k3s oraz sieci podów i usług;
    D6), automatyczne poprawki bezpieczeństwa, Traefik z `externalTrafficPolicy: Local` (`HelmChartConfig`), Argo CD
    (przypięty chart instalowany przez kontroler Helma k3s), Sealed Secrets (z kluczem z kopii, jeśli jest, stosowanym
    przed kontrolerem; inaczej zapis certyfikatu do repo), aplikacja `root` (app-of-apps w `infra/k8s/argocd/`).
    Idempotentny; brak uprawnień root albo inny system kończą go błędem przed zmianami; zmiana konfiguracji k3s
    (`tls-san`) przy tej samej wersji restartuje k3s. Kopia klucza to Secret albo `List` Secretów (wynik polecenia
    z runbooka). Certyfikat kontrolera trafia do `environments/prod/sealed-secrets.pem`, gdy repo go nie ma; inny niż w repo
    to błąd zgłaszany przed zastosowaniem `root` (sekrety z repo nie dałyby się odszyfrować), nic nie jest nadpisywane.
    Kontroler nie rotuje klucza (`keyrenewperiod: "0"`), więc certyfikat w repo i kopia klucza zostają aktualne.
    `argocd-cm` ma standardową customizację zdrowia `Application`, więc `root` czeka na aplikacje-dzieci w falach, oraz
    customizację zdrowia PVC: `Bound` zdrowy, `Lost` zdegradowany, `Pending` zdrowy tylko z adnotacją
    `shop/bound-by-first-pod: "true"` (PVC wiązany przez pierwszy pod, np. wolumen profilera API), inny `Pending` w toku.
    CronJoby Shopa uruchamiane harmonogramem (`order-expiry`, `sitemap-generate`, `cart-purge-expired`, `transfers-purge`
    w przestrzeni `shop`) są zawsze zdrowe (customizacja `batch_CronJob`): wbudowane sprawdzenie Argo CD uznaje CronJob
    z nieudanym ostatnim Jobem za zdegradowany, co zatrzymywało synchronizację `shop` przed falami 2 i 3. Ich nieudany
    przebieg zgłaszają alerty `OrderExpiryFailed` (`critical`) i `CronJobFailed` (`docs/features/deploy-ops/spec.md`, ta
    sama lista). Każdy inny CronJob ma sprawdzenie wbudowane w Argo CD v3.6.1: nieudany ostatni przebieg bez trwającego Joba to `Degraded`; nieudany Job fali ma
    własne zdrowie. Zmiana `argocd-cm` działa po
    `kubectl apply -f argocd/install/argocd.yaml` (bootstrap).
  - `status`: stan aplikacji Argo, podów i Jobów (tylko odczyt).
  - `reindex`: przebudowa indeksu wyszukiwarki Jobem z CronJoba `reindex`, ; agent uruchamia
    go tylko po zgodzie użytkownika w rozmowie (`docs/features/search/spec.md`, „Infrastruktura”).
  - `create-admin`: agent uruchamia go tylko po zgodzie użytkownika w rozmowie.
  - `seal-secrets` (Sekrety) i `cloudflare-ips` (zakresy Cloudflare w `ipAllowList` z opublikowanych list; `CHECK=1`
    tylko raportuje).
- Runbook `infra/k8s/README.md` jest sekwencją tych celów i kroków w Cloudflare, Brevo i GitHubie, oznaczonych:
  „agent”, „zgoda użytkownika” (firewall, operacje kasujące dane, konta), „użytkownik” (zakupy, konta zewnętrzne,
  wartości sekretów, Cloudflare Access, ruleset, środowiska `production` i `sentry`, deploy key, backup VPS-a u dostawcy). Zawiera sprawdzenia po uruchomieniu: żądanie na IP
  serwera spoza Cloudflare odrzucone, logowanie do panelu (przez Access, gdy włączony), e-mail z `create-admin` dotarł, próby
  rulesetów `deploy` i `deploy-push` na gałęzi `deploy-images`.

## Weryfikacja bez serwera

- `make -C infra/k8s check`: `helm lint`, render dla `prod` i `ci` (`prod` z testowym SHA), `kubeconform`
  (bez sieci, ze schematami przypiętymi w `infra/k8s/schemas/`: rodzaj bez schematu jest błędem; schematy pobiera ręcznie
  `scripts/fetch-schemas.sh`), `shellcheck` (także `deploy-ref.sh`), `actionlint` workflowów, testy renderu i skryptów: zgodność ConfigMap
  z oryginałami przez symlinki, sekrety (każdy klucz `init-env.sh` w szablonie, SealedSecrety), przełączniki D10,
  utwardzenie (tokeny API tylko w initContainerach `kubectl`, `progressDeadlineSeconds`), zasoby `prod` na serwer,
  workflow `deploy.yml`, generator pliku digestów, skrypty `keycloak-config`, `initialize`, `create-admin`,
  `seal-secrets`, `cloudflare-ips` i skrypty serwera na atrapach, CronJoby, ścieżki ingressu `auth`, middleware (w tym HSTS tylko przy TLS), fale (każdy Job i Deployment ma zależności we
  wcześniejszych falach), nazwy Jobów D11, obrazy (własne z rejestru, z digestem w `prod`; pozostałe z tagiem jak
  w compose i digestem; Elasticsearch z `infra/elasticsearch/Dockerfile`, bez `elasticsearch-plugin` w kontenerach; Keycloak z `infra/keycloak/Dockerfile`).
  Render (z wersją Kubernetes klastra smoke testu, `--kube-version`), który musi się nie udać: `prod` bez digestów,
  `image.tag=latest`, digest w złym formacie, obraz usługi bez digestu, klaster Kubernetes 1.35 (`kubeVersion`), plik
  `values-images.yaml` bez digestu `elasticsearch`, z digestem będącym tagiem albo z `latest`. Render `prod` z samym
  wygenerowanym plikiem (bez `--set`) ma dokładnie obrazy z pliku. Manifesty Argo CD (`argocd/`) przechodzą
  `kubeconform` (schematy CRD z katalogu CRDs-catalog), a testy sprawdzają: `root` obejmuje `shop`, `secrets`,
  `sealed-secrets`, `prometheus-crds` i `monitoring`, `shop` ma jedno źródło na `deploy-images`, aplikacje z gita czytają tę
  samą gałąź, charty innych (`sealed-secrets`, `prometheus-crds`, `monitoring`) są przypięte wersją, fale (−3, −2, −1, 0, 1).
  Chart `k8s-monitoring` renderuje się z wartościami z manifestu `monitoring` (`kubeconform` ze schematem `Alloy`; dostęp do
  sekretów, lista metryk, budżet węzła z `shop`, maskowanie logów w prawdziwym Alloy: `docs/features/deploy-ops/spec.md`,
  „Smoke test i check”). `server-bootstrap.sh`
  przechodzi `shellcheck` i dwa przebiegi w kontenerze Ubuntu 26.04 bez k3s (atrapy `k3s`, `apt-get`, `ufw`, `sysctl` i
  instalatora; prawdziwe są sprawdzenia, zapisy plików i idempotencja), z odmową bez roota i na innym systemie przed
  zmianami. Ostatni krok sprawdza gitem na hoście, że `.gitignore` nie ignoruje certyfikatu
  `environments/prod/sealed-secrets.pem`. `check` chartu działa w części `checks part k8s` wymaganego
  checku `checks` pełnego CI, gdy zmiana dotyka `infra/k8s/**`, `.github/workflows/**`, `.github/actions/**` albo `infra/docker-compose.yml` (`.github/scripts/scope.sh --k8s`; błąd skryptu: zawsze), a lokalnie woła go główny
  `make check`; wdrożenie go nie uruchamia. Obraz zmieniony w compose bez tagu i digestu w chartcie nie przechodzi więc lokalnego `make check` ani `checks` kandydata `promote/*` (PR do `develop` ma tylko `quick`). Testy skryptu `.github/scripts/deploy-ref.sh` (lokalne repo bare, także odrzucony
  non-fast-forward) i struktury rulesetów (`tools/rulesets`) uruchamia job narzędzi repo w `ci.yml`.
- `make -C infra/k8s smoke`: buduje pięć obrazów produkcyjnych lokalnie i importuje je do k3d (bez wypychania; nazwa
  klastra i porty z `COMPOSE_PROJECT_NAME` i `.env` worktree), instaluje chart z profilem `ci` jako r1 na pustym klastrze,
  czeka na gotowość i sprawdza podstawowe żądania HTTP: API i sklep, `/config.js` panelu i nagłówki bezpieczeństwa, brak
  map źródeł, limity rozmiaru treści żądań, discovery realmów Keycloaka i próby obejścia dostępu do realmu `master`
  i konsoli przez `auth` (ścieżki z `..` i zakodowanymi znakami). Potem robi upgrade do r2 i powtarza sprawdzenia. Na
  koniec usuwa klaster (także po błędzie). Mechanizmy (fale, Joby, idempotencja `initialize` i `keycloak-config`,
  uprawnienia, niedziałający worker) pilnują testy renderu w `check`.
- CI: `smoke` biegnie w pełnym CI (`ci.yml`, job `smoke` na `ubuntu-latest` razem z `store-checks`; oba wymaga bramka
  `checks`). `deploy.yml` smoke testu nie uruchamia: wdrożenie sprawdza render `prod`, a po publikacji `release`
  z `/health` i odpowiedź sklepu.

## Scenariusze błędów

| Sytuacja | Zachowanie |
|---|---|
| Pierwsza synchronizacja na pustym klastrze | fale i initContainery; `initialize` wczytuje katalog; bez ręcznych kroków |
| Kolejne wdrożenie | `initialize` widzi dane i nic nie zmienia; `keycloak-config` dodaje tylko brakujące zasoby realmów |
| Pusty katalog, ale są zamówienia | `initialize` kończy się błędem stanu, dane nietknięte, synchronizacja czerwona |
| Nieudany build obrazów albo render `prod` | `deploy-images` bez zmian, działa poprzednia wersja, workflow czerwony |
| Render `prod` z plikiem digestów nie zgadza się z plikiem albo odrzucony push (non-fast-forward, ruleset) | nic nie jest opublikowane (atomowy push), workflow czerwony |
| Rewizja `deploy-images` bez pliku `values-images.yaml` albo z brakującym digestem | render chartu kończy się błędem z nazwą wartości, synchronizacja nie startuje, działa poprzednia wersja |
| Nieudana migracja | Job `migrate` pada, nowe `api`, `worker`, `worker-payments`, `worker-scheduled`, `worker-jobs` i `worker-indexing` nie są gotowe, stare działają, aplikacja w Argo `Degraded` |
| Nieudany `purge-caches` | nowa wersja działa, synchronizacja czerwona; usunięcie Joba i synchronizacja albo kolejna rewizja |
| Brak wymaganej wartości (np. sekret SMTP przy `orderMail: brevo`) | render chartu kończy się błędem z nazwą wartości; synchronizacja nie startuje, działa poprzednia wersja |
| Żądanie HTTP(S) na IP serwera spoza Cloudflare | 403 z `ipAllowList` |
| Push do `deploy-images` spoza workflowu, force push, usunięcie | odrzucone przez ruleset |
| Certyfikat kontrolera Sealed Secrets inny niż w repo (bootstrap bez kopii klucza) | `bootstrap` kończy się błędem, niczego nie nadpisuje; kopia klucza albo nowy certyfikat i ponowne zaszyfrowanie (runbook) |
| Restart serwera | k3s i usługi wstają same; dane na PVC zostają |
| Utrata klucza Sealed Secrets | nowy certyfikat w repo, nowe sekrety skryptem (runbook); wymaga ponownego wczytania danych (`generate`) |

## Kryteria akceptacji

1. `make -C infra/k8s check` przechodzi i jest częścią `make check`; wprowadzony błąd (zły szablon, klucz
   z `init-env.sh` poza szablonem sekretu, niepoprawny manifest, ingress `auth` z realmem `master`, Job w fali
   wcześniejszej niż jego zależność) kończy go błędem.
2. `make -C infra/k8s smoke` przechodzi lokalnie i na `ubuntu-latest`; zepsuty obraz kończy go błędem, a klaster zostaje usunięty.
3. Obrazy produkcyjne budują się bez działającego stosu; obraz `api` nie ma SPX, Composera, gita ani zależności `dev`.
4. Lokalny `make up`, `make seed`, `make check`, `make test` i `make e2e` (także `STORE_MODE=production`) działają
   niezależnie od środowiska wdrożeniowego (compose nie używa etapów `prod` obrazów).
5. Przełączniki sklepu: testy komponentów i `/api/site` (z flagami, bez nich, błąd odczytu).
6. `deploy.yml` przechodzi `actionlint`; push do `main` buduje obrazy i publikuje snapshot na `deploy-images`, a job `deploy`
   czeka na `release` z `/health` równe SHA commita. Bez sekretu deploy keya publikacja się nie odbywa. Job `deploy` ma
   `environment: production`, a żaden plik w `.github/workflows` nie używa sekretu innego niż `GITHUB_TOKEN` poza jobem
   ze środowiskiem „tylko `main`” (test w `make -C infra/k8s check` z atrapami obejść).
7. `initialize` i `keycloak-config` są idempotentne (realm bez użytkowników demo); `initialize` przy mieszanym stanie
   kończy się błędem bez zmian.
8. `seal-secrets.sh` na ścieżce błędu nie zapisuje plików, a ponowne uruchomienie nie zmienia istniejących sekretów;
   po dodaniu certyfikatu do repo `check` wymaga zaszyfrowanej wartości dla każdego klucza `init-env.sh`.
9. `bootstrap` przechodzi `shellcheck`, uruchomiony dwa razy w kontenerze z Ubuntu 26.04 (bez k3s) nie psuje
   konfiguracji; 
10. Runbook prowadzi od pustego serwera do działającego środowiska (z próbami rulesetów, Access, poczty
    i `ipAllowList`); wykonuje się go na serwerze, z dostępami od użytkownika.

## Ryzyka

- **Rozjazd compose, realmów i chartu.** Pilnują go zasady w `CLAUDE.md`, test sekretów w wymaganym `check` i smoke
  test; nie wyłapią nowej zmiennej z wartością domyślną ani zmiany realmu, którą `partialImport` pomija (zmiana
  istniejącego klienta – runbook: ręczna zmiana przez `kcadm` albo osobny krok w Jobie).
- **Argo bez Argo w smoke teście.** Fale sprawdza test renderu w `check`, a synchronizację Argo dopiero serwer; ryzyko
  ogranicza D8.
- **Zasoby runnera.** Cały stos w k3d na `ubuntu-latest` jest blisko limitów (16 GB, 14 GB dysku);
  profil `ci` i pomiar w kryterium 2 to sprawdzają.
- **Publiczne API panelu i checkout.** `api.<domena>/api/v1/admin` chroni token Keycloaka i role. Publiczny
  checkout gościa bez limitów pozwala blokować stany fikcyjnymi zamówieniami; rate limiting jest w osobnym
  zgłoszeniu.
- **Klucz Sealed Secrets** jest jedyną rzeczą, której nie da się odtworzyć z repo; trzyma go użytkownik.
- **Brak kopii zapasowych.** Utrata serwera albo dysku kasuje dane; odtwarza je generator (zgoda użytkownika). Backup
  VPS-a od dostawcy jest dodatkiem, którego stanu repo nie zna (włącza go użytkownik). Prawdziwe dane wymagałyby kopii
  zapasowych, których ta specyfikacja nie obejmuje.
- **AppArmor containerd na Ubuntu 26.04.** k3s v1.36 oficjalnie wspiera Ubuntu 26.04 (matryca SUSE), ale przy nakładaniu
  profili (profile stacking) profil `cri-containerd.apparmor.d` blokuje sygnały między
  procesami uruchomionymi przez exec (containerd/containerd#12886, otwarte). Dotyczy exec probe usług
  i `kubectl exec` w `create-admin`: oczekiwany jest szum `DENIED` w logach jądra, a zgłoszone awarie
  dotyczą procesu zabijającego własne dziecko w sesji exec. Runbook (sekcja 6) sprawdza to na serwerze. Gdyby coś
  przestało działać, obejściem jest `securityContext.appArmorProfile: Unconfined` dla dotkniętego podu.
