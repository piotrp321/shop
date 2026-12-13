{{/*
Helpers of the chart. Arguments are passed as a dict with `root` (the top-level context, `$`) and the parameters named
in the comment of each helper.
*/}}

{{/* Host of a service: <sub>.<domain>, or the domain itself when sub is empty. Parameters: root, sub. */}}
{{- define "shop.host" -}}
{{- if .sub }}{{ .sub }}.{{ .root.Values.global.domain }}{{ else }}{{ .root.Values.global.domain }}{{ end -}}
{{- end }}

{{/* Public (browser-facing) URL of a host. Parameters: root, sub. */}}
{{- define "shop.url" -}}
{{ .root.Values.global.scheme }}://{{ include "shop.host" . }}
{{- end }}

{{/*
Image built by us: <registry>/<app>:<tag>, and @<digest> when image.digests has one (the image is then pulled by the
digest). Parameters: root, app (api, store, admin, elasticsearch).
*/}}
{{- define "shop.appImage" -}}
{{- $digest := index .root.Values.image.digests .app -}}
{{ .root.Values.image.registry }}/{{ .app }}:{{ required "image.tag (the revision) is required" .root.Values.image.tag }}{{ if $digest }}@{{ $digest }}{{ end }}
{{- end }}

{{/* Labels of a resource. Parameters: root, name (the logical name of the service or job). */}}
{{- define "shop.labels" -}}
app.kubernetes.io/name: {{ .name }}
app.kubernetes.io/instance: {{ .root.Release.Name }}
app.kubernetes.io/part-of: shop
{{- end }}

{{/* Labels that select the pods of a service. Parameters: root, name. */}}
{{- define "shop.selector" -}}
app.kubernetes.io/name: {{ .name }}
app.kubernetes.io/instance: {{ .root.Release.Name }}
{{- end }}

{{/* Argo CD sync wave. The argument is the wave as a string. */}}
{{- define "shop.wave" -}}
argocd.argoproj.io/sync-wave: {{ . | quote }}
{{- end }}

{{/* The resources of a service. Parameters: root, resources (the key of .Values.resources). */}}
{{- define "shop.resources" -}}
{{ toYaml (index .root.Values.resources .resources) }}
{{- end }}

{{/*
The securityContext of a pod (security audit SA-33). Parameters: root, user (a key of securityContext.users of values.yaml).
Postgres, Redis and RabbitMQ start as that user at once: their entrypoints run as root only to chown the data and drop to
999, and the volumes already belong to 999. Garage (user 0) keeps root, which its volumes need: only the seccomp profile.
Port 80 (Varnish, FrankenPHP) is bound without a capability: it relies on net.ipv4.ip_unprivileged_port_start=0, the default of
containerd 2 (k3s).
*/}}
{{- define "shop.podSecurity" -}}
{{- $uid := int (required (printf "securityContext.users.%s is required" .user) (get .root.Values.securityContext.users .user)) -}}
securityContext:
  {{- if gt $uid 0 }}
  runAsNonRoot: true
  runAsUser: {{ $uid }}
  runAsGroup: {{ $uid }}
  {{- end }}
  seccompProfile:
    type: RuntimeDefault
{{- end }}

{{/* The securityContext of every container and initContainer: no privilege escalation, no capability. */}}
{{- define "shop.containerSecurity" -}}
securityContext:
  allowPrivilegeEscalation: false
  capabilities:
    drop: ["ALL"]
{{- end }}

{{/*
The keys of the secret a container reads, as env entries (never envFrom): each container gets only the keys it uses
(security audit 2026-12-02, SA-05). Parameters: root, set (a key of the table below).
*/}}
{{- define "shop.secretEnv" -}}
{{- $api := list "SHOP_DB_PASSWORD" "RABBITMQ_DEFAULT_PASS" "GARAGE_ACCESS_KEY_ID" "GARAGE_SECRET_ACCESS_KEY" "IMGPROXY_KEY" "IMGPROXY_SALT" "VARNISH_PURGE_SECRET" "PAYMENT_DEMO_TRANSFER_WEBHOOK_SECRET" "PAYMENT_DEMO_CARD_WEBHOOK_SECRET" "REDIS_PASSWORD" "ELASTICSEARCH_PASSWORD" -}}
{{- $sets := dict
  "api" $api
  "api-server" (append $api "BACKOFFICE_API_CLIENT_SECRET")
  "demo-data" (append $api "KC_BOOTSTRAP_ADMIN_PASSWORD")
  "order-expiry" (append $api "KEYCLOAK_ACCOUNTS_CLIENT_SECRET")
  "store" (list "STORE_CLIENT_SECRET" "STORE_SESSION_SECRET" "REDIS_PASSWORD")
  "keycloak" (list "KEYCLOAK_DB_PASSWORD" "KC_BOOTSTRAP_ADMIN_PASSWORD")
  "keycloak-config" (list "KC_BOOTSTRAP_ADMIN_PASSWORD" "STORE_CLIENT_SECRET" "BACKOFFICE_API_CLIENT_SECRET" "PANEL_TEST_PASSWORD" "KEYCLOAK_ACCOUNTS_CLIENT_SECRET")
  "wait-elasticsearch" (list "ELASTICSEARCH_PASSWORD")
  "elasticsearch" (list "ELASTIC_PASSWORD" "ELASTICSEARCH_PASSWORD" "ELASTICSEARCH_EXPORTER_PASSWORD")
  "postgres" (list "POSTGRES_PASSWORD" "SHOP_DB_PASSWORD" "KEYCLOAK_DB_PASSWORD" "EXPORTER_DB_PASSWORD")
  "postgres-setup" (list "EXPORTER_DB_PASSWORD")
  "rabbitmq" (list "RABBITMQ_DEFAULT_PASS")
  "garage" (list "GARAGE_RPC_SECRET" "GARAGE_ADMIN_TOKEN")
  "garage-init" (list "GARAGE_RPC_SECRET" "GARAGE_ADMIN_TOKEN" "GARAGE_ACCESS_KEY_ID" "GARAGE_SECRET_ACCESS_KEY")
  "garage-buckets" (list "GARAGE_ADMIN_TOKEN" "GARAGE_ACCESS_KEY_ID")
  "imgproxy" (list "IMGPROXY_KEY" "IMGPROXY_SALT" "GARAGE_ACCESS_KEY_ID" "GARAGE_SECRET_ACCESS_KEY")
  "varnish" (list "VARNISH_PURGE_SECRET")
-}}
{{- range $key := required (printf "unknown secret set %q" .set) (index $sets .set) }}
- name: {{ $key }}
  valueFrom:
    secretKeyRef:
      name: {{ $.root.Values.secrets.name }}
      key: {{ $key }}
{{- end }}
{{- end }}

{{/* MAILER_FROM. */}}
{{- define "shop.mailerFrom" -}}
{{- if .Values.mailer.from }}{{ .Values.mailer.from }}{{ else }}Worf <zamowienia@{{ .Values.global.domain }}>{{ end -}}
{{- end }}

{{/*
An initContainer that waits until a shell condition holds. It is named wait-for-<name>, where <name> is the logical
name of what it waits for: `make check` reads these names to verify that every dependency is in an earlier wave.
Parameters: root, name, and check (a shell condition) or script (a shell function body that returns non-zero until
ready); optional: secret (the set of keys of the secret it reads, shop.secretEnv). Every connection in a check has a timeout
(nc -w, wget -T): without one, the first attempt at a service whose pod is not there yet hangs for minutes.
*/}}
{{- define "shop.wait" -}}
- name: wait-for-{{ .name }}
  image: {{ .root.Values.images.alpine }}
  command: ["sh", "-c"]
  args:
    - |
      {{- if .script }}
      check() {
        {{- .script | nindent 8 }}
      }
      until check; do
      {{- else }}
      until {{ .check }}; do
      {{- end }}
        echo "waiting for {{ .name }}"
        sleep 2
      done
  {{- if .secret }}
  env:
    {{- include "shop.secretEnv" (dict "root" .root "set" .secret) | nindent 4 }}
  {{- end }}
  resources:
    {{- include "shop.resources" (dict "root" .root "resources" "init") | nindent 4 }}
    {{- include "shop.containerSecurity" . | nindent 2 }}
{{- end }}

{{/*
The initContainer network-ready of a Job or CronJob pod whose containers connect to services of this namespace as soon as they start
(issue #1081). The NetworkPolicy controller of k3s (kube-router) admits a new pod into each policy that selects a server only ~200 ms
after its first container starts; until then it rejects the pod's connections, which a client sees as "Connection refused" (every
<server>-ingress and <client>-egress policy of network-policies.yaml, and default-deny, which selects every pod). The
containers of a pod share
its address: once a TCP connection from this container to each service succeeds, the pod is admitted and the next containers'
connections pass. Each service is tried every 0.2 s up to 60 s after the start; then the container, and so the pod, fails with
the service it could not reach. The script is files/scripts/network-ready.sh (the Jobs of scripts/measure.sh run the same file),
its arguments the host:port targets. The image is the alpine of the chart (busybox nc), the one of shop.wait, whatever the image of
the Job. Parameters: root, services (logical names of the table below; the port is one that the Service of that name exposes,
tests/test_network_ready.py).
*/}}
{{- define "shop.networkReady" -}}
{{- $ports := dict "postgres" 5432 "redis" 6379 "elasticsearch" 9200 "rabbitmq" 5672 "garage" 3900 "keycloak" 8080 "varnish" 8090 "store" 3000 -}}
{{- $targets := list -}}
{{- range $service := required "shop.networkReady: services is required" .services -}}
{{- $port := required (printf "shop.networkReady: no port for the service %q" $service) (get $ports $service) -}}
{{- $targets = append $targets (printf "%s:%v" $service $port) -}}
{{- end }}
- name: network-ready
  image: {{ .root.Values.images.alpine }}
  command: ["sh", "-c"]
  args:
    - |
      {{- .root.Files.Get "files/scripts/network-ready.sh" | trimSuffix "\n" | nindent 6 }}
    - network-ready
    {{- range $targets }}
    - {{ . }}
    {{- end }}
  resources:
    {{- include "shop.resources" (dict "root" .root "resources" "init") | nindent 4 }}
    {{- include "shop.containerSecurity" . | nindent 2 }}
{{- end }}

{{/*
An initContainer that waits for the rollout of a Deployment of this release (kubectl rollout status), so that the
order also holds when the chart is installed without sync waves (D8) and when a Service is still answered by an old pod.
It and the two containers of the Job reindex that scale worker-indexing are the only ones with a Kubernetes API token (see
shop.kubeApiAccessVolume).
Parameters: root, name (the Deployment).
*/}}
{{- define "shop.waitRollout" -}}
- name: wait-for-{{ .name }}
  image: {{ .root.Values.images.kubectl }}
  args: ["rollout", "status", "deployment/{{ .name }}", "--timeout=1500s"]
  volumeMounts:
    - name: kube-api-access
      mountPath: /var/run/secrets/kubernetes.io/serviceaccount
      readOnly: true
  resources:
    {{- include "shop.resources" (dict "root" .root "resources" "init") | nindent 4 }}
    {{- include "shop.containerSecurity" . | nindent 2 }}
{{- end }}

{{/* The volume of the token for the containers of shop.waitRollout: the pods do not get a token automatically. */}}
{{- define "shop.kubeApiAccessVolume" -}}
- name: kube-api-access
  projected:
    defaultMode: 0444
    sources:
      - serviceAccountToken:
          expirationSeconds: 3607
          path: token
      - configMap:
          name: kube-root-ca.crt
          items:
            - key: ca.crt
              path: ca.crt
      - downwardAPI:
          items:
            - path: namespace
              fieldRef:
                fieldPath: metadata.namespace
{{- end }}

{{/*
A ClusterIP service. Parameters: root, name, ports (a list of dicts with name, port and optional targetPort); optional:
publishNotReady (true: the service routes to the pod before it is ready, for a service whose own probe connects to it).
*/}}
{{- define "shop.service" -}}
apiVersion: v1
kind: Service
metadata:
  name: {{ .name }}
  labels:
    {{- include "shop.labels" . | nindent 4 }}
  annotations:
    {{- include "shop.wave" "-2" | nindent 4 }}
spec:
  {{- if .publishNotReady }}
  publishNotReadyAddresses: true
  {{- end }}
  selector:
    {{- include "shop.selector" . | nindent 4 }}
  ports:
    {{- range .ports }}
    - name: {{ .name }}
      port: {{ .port }}
      targetPort: {{ .targetPort | default .port }}
    {{- end }}
{{- end }}

{{/*
Records a workload of this render for the alert WorkloadNotReady (00-alerts.yaml), which looks for each of them: every Deployment and
StatefulSet is made by shop.deployment or shop.statefulset, so a new workload gets its rule without anyone listing it. Helm renders the
templates in the reverse order of their names, so the file with the rule is named to be rendered after all the others
(tests/test_alerts.py fails when a workload of the render is missing from the rule). Parameters: root, name, kind.
*/}}
{{- define "shop.recordWorkload" -}}
{{- $alerts := .root.Values.alerts -}}
{{- if not (hasKey $alerts "workloads") }}{{- $_ := set $alerts "workloads" (dict) -}}{{- end -}}
{{- $_ := set (index $alerts "workloads") .name .kind -}}
{{- end }}

{{/*
A Deployment with one replica (unless replicas says otherwise) that, unless recreate is set, never loses capacity during an update (maxUnavailable 0):
a new pod that does not become ready leaves the old one serving.
Parameters: root, name, user (shop.podSecurity), wave, resources, container (YAML of the container without name, image and resources),
image; optional: initContainers, volumes (YAML lists), podAnnotations (YAML map), recreate (true: the strategy Recreate,
the old pod stops before the new one starts, for a service that must never run in two versions at once), replicas
(default 1; only a worker whose work several processes share).
*/}}
{{- define "shop.deployment" -}}
{{- $_ := include "shop.recordWorkload" (dict "root" .root "name" .name "kind" "Deployment") -}}
apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ .name }}
  labels:
    {{- include "shop.labels" . | nindent 4 }}
  annotations:
    {{- include "shop.wave" .wave | nindent 4 }}
    {{- with .annotations }}
    {{- toYaml . | nindent 4 }}
    {{- end }}
spec:
  replicas: {{ default 1 .replicas }}
  revisionHistoryLimit: 2
  # At least as long as the jobs wait for the rollout (kubectl rollout status in shop.waitRollout stops at the deadline).
  progressDeadlineSeconds: 1500
  strategy:
    {{- if .recreate }}
    type: Recreate
    {{- else }}
    type: RollingUpdate
    rollingUpdate:
      maxUnavailable: 0
      maxSurge: 1
    {{- end }}
  selector:
    matchLabels:
      {{- include "shop.selector" . | nindent 6 }}
  template:
    metadata:
      labels:
        {{- include "shop.labels" . | nindent 8 }}
      {{- with .podAnnotations }}
      annotations:
        {{- toYaml . | nindent 8 }}
      {{- end }}
    spec:
      # The variables of the services (API_PORT, STORE_PORT, ...) would collide with the settings of the applications.
      enableServiceLinks: false
      automountServiceAccountToken: false
      {{- include "shop.podSecurity" (dict "root" .root "user" .user) | nindent 6 }}
      {{- if .initContainers }}
      initContainers:
        {{- .initContainers | nindent 8 }}
      {{- end }}
      containers:
        - name: {{ .name }}
          image: {{ .image }}
          {{- .container | nindent 10 }}
          resources:
            {{- include "shop.resources" (dict "root" .root "resources" (default .name .resources)) | nindent 12 }}
            {{- include "shop.containerSecurity" . | nindent 10 }}
      {{- if .volumes }}
      volumes:
        {{- .volumes | nindent 8 }}
      {{- end }}
{{- end }}

{{/*
A StatefulSet with one replica and volumes on the local-path storage class.
Parameters: root, name, user (shop.podSecurity), wave, image, container, claims (a list of dicts with name and size); optional: initContainers,
volumes, podAnnotations, serviceName.
*/}}
{{- define "shop.statefulset" -}}
{{- $_ := include "shop.recordWorkload" (dict "root" .root "name" .name "kind" "StatefulSet") -}}
apiVersion: apps/v1
kind: StatefulSet
metadata:
  name: {{ .name }}
  labels:
    {{- include "shop.labels" . | nindent 4 }}
  annotations:
    {{- include "shop.wave" .wave | nindent 4 }}
spec:
  replicas: 1
  serviceName: {{ .name }}
  selector:
    matchLabels:
      {{- include "shop.selector" . | nindent 6 }}
  template:
    metadata:
      labels:
        {{- include "shop.labels" . | nindent 8 }}
      {{- with .podAnnotations }}
      annotations:
        {{- toYaml . | nindent 8 }}
      {{- end }}
    spec:
      enableServiceLinks: false
      automountServiceAccountToken: false
      {{- include "shop.podSecurity" (dict "root" .root "user" .user) | nindent 6 }}
      {{- if .initContainers }}
      initContainers:
        {{- .initContainers | nindent 8 }}
      {{- end }}
      containers:
        - name: {{ .name }}
          image: {{ .image }}
          {{- .container | nindent 10 }}
          resources:
            {{- include "shop.resources" (dict "root" .root "resources" (default .name .resources)) | nindent 12 }}
            {{- include "shop.containerSecurity" . | nindent 10 }}
      {{- if .volumes }}
      volumes:
        {{- .volumes | nindent 8 }}
      {{- end }}
  volumeClaimTemplates:
    {{- range .claims }}
    - metadata:
        name: {{ .name }}
      spec:
        accessModes: ["ReadWriteOnce"]
        storageClassName: {{ $.root.Values.storage.className }}
        resources:
          requests:
            storage: {{ .size }}
    {{- end }}
{{- end }}

{{/*
A Job of a version (D11): the name is <job>-<checksum of the pod template and of the settings of the Job>, so a new
revision or a changed configuration of the Job gives a new Job and the same state does not run it again. No
ttlSecondsAfterFinished: the finished Job stays; a failed one runs again after `kubectl -n shop delete job <name>` and a
sync of the application shop in Argo CD.
Parameters: root, name, wave, template (YAML of the pod template: metadata and spec).
*/}}
{{- define "shop.job" -}}
{{- $settings := dict "backoffLimit" .root.Values.jobs.backoffLimit "activeDeadlineSeconds" .root.Values.jobs.activeDeadlineSeconds -}}
apiVersion: batch/v1
kind: Job
metadata:
  name: {{ .name }}-{{ printf "%s%s" .template (toJson $settings) | sha256sum | trunc 10 }}
  labels:
    {{- include "shop.labels" . | nindent 4 }}
    # Tells the jobs of a version from the runs of the cron job.
    shop/job-kind: version
  annotations:
    {{- include "shop.wave" .wave | nindent 4 }}
spec:
  backoffLimit: {{ $settings.backoffLimit }}
  activeDeadlineSeconds: {{ $settings.activeDeadlineSeconds }}
  template:
    {{- .template | nindent 4 }}
{{- end }}

{{- /*
CLIENT_IP_HEADER of the api and the store: the header with the address of the client (values clientIpHeader), nothing
when it is empty.
*/ -}}
{{- define "shop.clientIpHeaderEnv" -}}
{{- if .Values.clientIpHeader }}
- name: CLIENT_IP_HEADER
  value: {{ .Values.clientIpHeader | quote }}
{{- end }}
{{- end }}

{{- /*
SENTRY_* of one application (dict "root" "app": api, store or admin): the DSN of the application (values sentry.dsn.<app>), the
environment (sentry.environment, when set), the release (image.tag, the revision of the images) and the sample rate of the traces
(sentry.tracesSampleRate, only above 0: the SDK of the store reads the variable itself and with any number, 0 too, sets
up the tracing of every request), nothing when the DSN is empty: without a DSN the SDK of the application stays off.
*/ -}}
{{- define "shop.sentryEnv" -}}
{{- $dsn := get .root.Values.sentry.dsn .app }}
{{- if $dsn }}
- name: SENTRY_DSN
  value: {{ $dsn | quote }}
{{- with .root.Values.sentry.environment }}
- name: SENTRY_ENVIRONMENT
  value: {{ . | quote }}
{{- end }}
- name: SENTRY_RELEASE
  value: {{ required "image.tag (the revision) is required" .root.Values.image.tag | quote }}
{{- if gt (float64 .root.Values.sentry.tracesSampleRate) 0.0 }}
- name: SENTRY_TRACES_SAMPLE_RATE
  value: {{ .root.Values.sentry.tracesSampleRate | quote }}
{{- end }}
{{- end }}
{{- end }}

{{- /* The paths under load/ of the scripts of the ConfigMap load-scripts and the CronJob load (configmaps.yaml, load.yaml), as a JSON list: the files of load/ and of load/lib/. The argument is the root context. */ -}}
{{- define "shop.load.scripts" -}}
{{- $paths := list -}}
{{- range $path, $_ := .Files.Glob "files/load/*.js" }}{{ $paths = append $paths (trimPrefix "files/load/" $path) }}{{ end -}}
{{- range $path, $_ := .Files.Glob "files/load/lib/*.js" }}{{ $paths = append $paths (trimPrefix "files/load/" $path) }}{{ end -}}
{{- $paths | sortAlpha | toJson -}}
{{- end }}

{{- /* The paths under infra/keycloak/themes (<theme>/login/...) of the files of the ConfigMap keycloak-theme and of the volume of the Keycloak pod (configmaps.yaml, keycloak.yaml), as a JSON list. The argument is the root context. */ -}}
{{- define "shop.keycloak.themeFiles" -}}
{{- $paths := list -}}
{{- range $path, $_ := .Files.Glob "files/keycloak-themes/*/login/theme.properties" }}{{ $paths = append $paths (trimPrefix "files/keycloak-themes/" $path) }}{{ end -}}
{{- range $path, $_ := .Files.Glob "files/keycloak-themes/*/login/resources/*/*" }}{{ $paths = append $paths (trimPrefix "files/keycloak-themes/" $path) }}{{ end -}}
{{- range $path, $_ := .Files.Glob "files/keycloak-themes/*/login/*.ftl" }}{{ $paths = append $paths (trimPrefix "files/keycloak-themes/" $path) }}{{ end -}}
{{- range $path, $_ := .Files.Glob "files/keycloak-themes/*/login/messages/*" }}{{ $paths = append $paths (trimPrefix "files/keycloak-themes/" $path) }}{{ end -}}
{{- $paths | sortAlpha | toJson -}}
{{- end }}

{{/*
The names (app.kubernetes.io/name) of the pods of the image of the api, as a JSON list: the clients of the services of data
(network-policies.yaml) and of the PURGE listener of Varnish (varnish.yaml). perf-measure-w13 is the Job of W13 of scripts/measure.sh.
*/}}
{{- define "shop.apiPods" -}}
{{- $api := list "api" "worker-relay" "worker" "worker-notifications" "worker-payments" "worker-scheduled" "worker-jobs" "worker-indexing" "migrate" "initialize" "purge-caches" "cart-purge-expired" "transfers-purge" "order-expiry" "reindex" "sitemap-generate" "demo-data" "perf-measure-w13" -}}
{{- if .Values.image.digests.profiler }}{{- $api = append $api "api-profiler" }}{{- end }}
{{- toJson $api -}}
{{- end }}
