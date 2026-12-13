# CLUSTER-ISOLATION: izolacja sekretów i sieci w klastrze

Cel: przejęcie jednego komponentu nie daje dostępu do całej platformy (#773; #409, #410, #485, SA-05, SA-06, SA-33).
Część hosta (#412, rotacja sekretów, potwierdzenie po wdrożeniu przez Argo CD) zostaje w #773.

## Decyzje

- **D1 (właściciel, 2026-12-13): domyślna odmowa ingress i egress w przestrzeni `shop`.** Natywne NetworkPolicy
  i kontroler k3s, bez dodatkowych komponentów. Jedna tabela dozwolonych przepływów w chartcie generuje polityki
  ingress usług i egress klientów. Wyjście do internetu tylko dla podów, które go potrzebują, i tylko poza sieciami
  prywatnymi (nie otwiera innych przestrzeni nazw ani API Kubernetesa); bez filtrowania domen. Token ServiceAccount
  tylko w podach, które wołają API Kubernetesa. `make close/open` przełącza politykę wejścia publicznego; Argo CD
  ignoruje przełączane pole. Blokowanie niedozwolonych połączeń potwierdzone na k3d. Zabezpieczenia techniczne, bez
  nowych zgód i procedur; ręczne zarządzanie klastrem, diagnostyka, wdrożenia, pomiary i regeneracja danych bez zmian.
- **D2 (właściciel, 2026-12-13): Elasticsearch z wbudowanymi zabezpieczeniami (licencja basic), file realm
  i statyczne role, trzy konta.** `shop` (API i workery: operacje na indeksach sklepu po rzeczywistych prefiksach nazw
  i monitorowanie klastra), `exporter` (Alloy: tylko to, czego wymagają obecne metryki), `elastic` (wyłącznie
  operacje wymagające superużytkownika; sondy i rutyna na kontach o mniejszych uprawnieniach). Bez TLS: świadome
  uproszczenie jednowęzłowego demo, nie standard produkcyjny. Konta powstają automatycznie i idempotentnie przy
  starcie kontenera, także na istniejących wolumenach; dane uwierzytelniające nie trafiają do logów ani Sentry.
- **D3 (właściciel, 2026-12-13): odstępstwo w lokalnym compose.** Usługi compose czytają wspólny `.env.local`
  (`env_file`): lokalny stos to jeden programista na jednym hoście, a plik i tak leży na jego dysku, więc podział między
  kontenerami niczego nie chroni. Izolacja sekretów na usługę obowiązuje w klastrze; compose ma te same klucze,
  uwierzytelnianie i konfigurację aplikacji. Nowe sekrety dopisuje automatycznie `infra/scripts/init-env.sh`.
- **D4 (właściciel, 2026-12-13): konto serwisowe Keycloaka do odczytu kont.** CronJob `order-expiry` sprawdza istnienie
  konta klientem `shop-accounts` realmu `shop` (client credentials, jedyna rola `realm-management/view-users`), nie
  administratorem realmu `master`. Klienta zakłada istniejący mechanizm konfiguracji realmów, także w istniejącym realmie,
  bez resetu i utraty danych. `demo-data` zachowuje hasło administratora (zakłada konta w obu realmach).

## Sieć klastra

- `templates/network-policies.yaml`: polityka `default-deny` (każdy pod przestrzeni `shop`, ingress i egress, wyjątek:
  DNS do `kube-dns`) i tabela `$flows`. Wiersz to serwer, porty kontenera i klienci; z tabeli powstaje jedna polityka
  `<serwer>-ingress` na serwer i jedna `<klient>-egress` na klienta. Nowy workload albo połączenie to wiersz albo nazwa
  w wierszu; `tests/test_network_policies.py` wyłapuje usługę i port z env, argumentów i initContainerów poda, których
  jego wiersz nie ma.
- Strony spoza przestrzeni: Traefik (`kube-system`, ingress), Alloy (`monitoring`, metryki i remote write k6),
  `internet` (`0.0.0.0/0` bez zakresów prywatnych, łącza lokalnego i CGNAT: Sentry, pula zdjęć demo, Brevo SMTP; tylko
  porty 443 i 587 i tylko pody, które ich używają), `kube-api` (Kubernetes API, tylko pody z `kubectl`: `initialize`,
  `purge-caches`, `reindex`; tylko one montują token). Standardowa NetworkPolicy nie filtruje domen: egress do internetu
  ogranicza się do portów i zakresów adresów.
- Wejście publiczne (API, Varnish, sklep i kasa za Traefikiem) jest w polityce `public-entry`. `make close` ustawia jej
  `podSelector` na selektor, który nie wybiera żadnego poda (Traefik odpowiada 502), `make open` przywraca selektor
  z adnotacji `shop/open-selector`. Logowanie, panel, imgproxy i pliki Garage działają przy zamkniętym sklepie. Argo CD
  ignoruje `podSelector` tej polityki (`ignoreDifferences` z `RespectIgnoreDifferences`), więc synchronizacja go nie
  zmienia; polityka odtworzona od zera (usunięta ręcznie, nowy klaster) wraca otwarta.
- Pody skryptów (`smoke-tools`, `perf-measure`, `perf-measure-w13`) mają swoje wiersze. Węzeł (kubelet: sondy,
  `kubectl exec`, `port-forward`) nie podlega politykom, więc diagnostyka i obsługa klastra działają bez zmian.

## Elasticsearch

- Obraz `infra/elasticsearch` zawiera role `roles.yml`: `shop_app` (monitorowanie klastra i `all` na indeksach
  `products*` i `test_*`) oraz `shop_exporter` (tylko `monitor` klastra, bo metryki Alloy to zdrowie klastra i statystyki
  węzłów). `entrypoint.sh` przy każdym starcie odtwarza użytkowników file realmu `shop` i `exporter` z haseł w env
  (`ELASTICSEARCH_PASSWORD`, `ELASTICSEARCH_EXPORTER_PASSWORD`) i uruchamia oryginalny entrypoint; `elastic` ma hasło
  `ELASTIC_PASSWORD` i nie używa go nic rutynowego. Pliki użytkowników są w kontenerze, nie na wolumenie, więc istniejące
  dane nie wymagają niczego. Compose buduje obraz przy każdym `make up` (`pull_policy: build`), więc istniejący stos
  dostaje nowy obraz sam.
- API i workery łączą się jako `shop` (`ELASTICSEARCH_USERNAME`, `ELASTICSEARCH_PASSWORD`, poza adresem URL, bo URL
  trafia do komunikatów błędów); sonda gotowości i Alloy jako `exporter`; skrypty operacyjne (`reindex`, `search-slowlog`,
  dane demo) przez `kubectl exec` jako `shop`, z hasłem z env kontenera.
- Bez TLS: świadome uproszczenie jednowęzłowego demo (ruch w klastrze chronią polityki sieciowe), nie standard
  produkcyjny.

## Konto serwisowe Keycloaka

- Klient `shop-accounts` realmu `shop` (`infra/keycloak/realms/shop.json`): poufny, tylko konto serwisowe, rola
  `realm-management/view-users` i zakres `kc-admin-api`. `KeycloakShopAccounts` pobiera token client credentials
  (`KEYCLOAK_ACCOUNTS_CLIENT_SECRET`); CronJob `order-expiry` nie dostaje hasła administratora. Hasło administratora
  czytają tylko Keycloak, Job `keycloak-config` i `demo-data` (test renderu).
- Istniejący realm dostaje klienta bez resetu: w klastrze krok `shop_accounts` Joba `keycloak-config` (partialImport
  zakłada klienta; brakującego użytkownika konta serwisowego tworzy przełączenie `serviceAccountsEnabled`; potem
  `add-roles`), w compose `make keycloak-accounts-client` wołany przez `make up` (`infra/keycloak/accounts-client.sh`).

## Pody bez uprawnień (SA-33)

- Każdy pod chartu ma `seccompProfile: RuntimeDefault`, `runAsNonRoot` i `runAsUser` z mapy `securityContext.users`
  (`values.yaml`, uid według obrazu), każdy kontener `allowPrivilegeEscalation: false` i `capabilities.drop: [ALL]`
  (`shop.podSecurity`, `shop.containerSecurity`, test w `tests/test_hardening.py`). Postgres, Redis i RabbitMQ startują
  od razu jako 999 (oficjalne entrypointy pomijają wtedy `chown` i zmianę użytkownika; wolumeny należą do 999).
- Obraz `prod` i `profiler` API działa jako `www-data`; `frankenphp` nie ma capability w pliku (przy `drop: [ALL]` exec by
  się nie udał). Port 80 API i Varnisha bez uprawnień zapewnia `net.ipv4.ip_unprivileged_port_start=0`, ustawiane domyślnie
  przez containerd 2 (k3s) i Dockera.
- Wyjątek: Garage (obraz `scratch` bez użytkownika, wolumeny na serwerze należą do roota) działa jako root bez żadnych
  capabilities.

## Ryzyka resztkowe

- Egress do internetu ogranicza port i zakres adresów, nie domenę: przejęty pod z tym wierszem może wysłać dane na dowolny
  adres publiczny na porcie 443 albo 587.
- Pody jednego obrazu API dzielą sekrety API (wspólny zestaw `shop.secretEnv`).
- Compose: wspólny `.env.local` (D3).
- `public-entry` ma jeden selektor dla czterech serwerów, więc wpuszcza Traefika na porty 80 i 3000 każdego z nich (na
  porcie spoza tabeli nic dziś nie słucha).
- Profiler: PVC `api-profiler-profiles`, który przetrwał od wdrożenia z profilerem sprzed zmiany, ma katalogi roota;
  profiler działa jako `www-data` i nie zapisze w nich profili. Wdrożenie bez profilera usuwa PVC.
