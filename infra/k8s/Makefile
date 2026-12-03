.PHONY: access closed-rule pg-top profiler profiler-forward search-slowlog node-inspect check selftest smoke monitoring-smoke load rerun create-admin otp-remove restore generate open reindex measure backups seal-secrets bootstrap kubeconfig status failed failed-retry failed-remove search-cache-clear indexing-scale reinitialize cloudflare-ips

# Static checks of the chart (lint, render, schema, kubeconform, shellcheck, actionlint of the workflows, tests of the
# render; git does not ignore the certificate of Sealed Secrets). The render also covers the application monitoring: the chart
# k8s-monitoring of the pinned version (downloaded once, its sha256 checked) with the values of argocd/apps/monitoring.yaml
# (kubeconform with the schema of Alloy, the access to Secrets, the metrics of the alerts, the budget of the node) and the log
# masking in a real Alloy (the stages of the manifest on tests/log-corpus) and the exporters of the databases in a real Alloy against
# databases that are not there (scripts/exporters.sh: it must run on, send the other metrics and say pg_up 0). The alert rules of the prod render go through promtool
# (check rules and the scenarios of tests/alerts). Needs Docker and the network once for the charts,
# and git for the last step.
check:
	sh scripts/check.sh

# The checks fail on injected errors (a broken template, a secret key missing from the chart, an invalid manifest, an
# auth ingress exposing the master realm, a job in a wave before its dependency, a CronJob or a Job of make measure without network-ready, an image without a digest, a chart
# allowed on Kubernetes older than 1.36, Brevo allowed without its secret, keycloak-config printing a secret,
# create-admin going on without tak, deploy.yml needing a job that does not exist, an unquoted variable in its scripts, no
# smoke test before deploy, images pushed for every event, a deployment for a dispatch on any
# branch, runs for main cancelled, steps of deploy.yml without pipefail,
# the two deploy branches pushed without --atomic, no check of the render before the push, a short digest accepted by
# the images values generator, a workflow that deletes package versions, the certificate of Sealed Secrets ignored by git,
# deploy.yml missing, a backup repository without its password, the backup CronJob without concurrencyPolicy Forbid, the
# backup script that takes any access error for a missing repository, the verification of the
# backups that takes a snapshot of any age, runs a temporary Postgres that is not a sidecar or
# reaches the production Postgres, seal-secrets that asks for the backup password again, restore
# going on without tak, the monitoring (Alloy) with no masking of e-mail addresses in the logs, with a ClusterRole of Alloy or a Role that read all
# Secrets, with the RBAC of the chart of the operator, a Role of the operator that changes RBAC objects, the operator watching the whole
# cluster, the Alloy resource making its own RBAC, with the cluster events not masked like the logs of the pods, collecting the logs of Mailpit, a chart of the monitoring
# without a digest in monitoring-render.sh or with another one, stages that Alloy rejects, without the admission policy on the access to the
# host or the binding of the policy on the tokens, a policy that only warns or fails open, the policies in the wave of the workloads,
# node-exporter known by its labels, the operator with DaemonSets or changing the Deployment of kube-state-metrics, Alloy with the proxy
# of the nodes, the token of Alloy given to a group of service accounts, BackupMissing and RateLimitsOff without the absent for a metric that is gone, NodeDiskFull
# firing at exactly 85 percent, an alert rule that PromQL cannot parse, a demo-data CronJob that is not suspended (also only in prod),
# its script without the check of DEMO_DATA_CONFIRM, without the space guard or stopping only the generator and not its process group,
# a load CronJob that is not suspended, a reindex CronJob that is not suspended, make reindex going on without tak, a transport of
# messenger.yaml that no worker consumes, worker-indexing without its queue, a k6 image of the chart with another digest than
# load/k6.sh, the link of infra/postgres/postgresql.conf missing from the chart, a command of Postgres that reads another file
# than the mounted one, a request in prod that takes the node over its memory).
# Cases run in parallel (SELFTEST_JOBS=<n>, default the CPUs of the Docker daemon; SELFTEST_ONLY='<regex>' picks cases). On demand
# only: CI does not run it (workflow k8s-selftest.yml, started by hand).
selftest:
	sh scripts/selftest.sh

# The smoke test on an empty k3d cluster with the production images built here (a few minutes; the first run pulls
# the images of the services). The images of each revision are checked in the node after the import and imported again
# when missing (scripts/import-images.sh). After create-admin it makes a backup: a Garage of its own in the namespace smoke-backup holds the
# restic repository, a Job from the CronJob backup runs, and the snapshot nightly (both dumps, the objects, the manifest) is
# checked; the time of that phase is printed. Then the restore on an empty cluster: the namespace shop is deleted with its volumes,
# the chart installed again and make restore brings the snapshot back (checked: the administrator, the customer, the numbers of
# products and orders, an image, the search, the snapshot pre-restore), and refuses a snapshot newer than the code; the later
# phases run on the restored cluster. The last phase runs scripts/generate.sh PROFILE=small (make generate with tak, then make open; no
# photo pool, no Argo CD) under traffic through the ingress (200 before, none while closed, 200 after) and checks the Jobs demo-data-run
# and load, the numbers and that the rule shop-closed is gone. Between the upgrades it runs make reindex (without tak no Job; with it the
# Job of the CronJob reindex rebuilds the search index), then a rebuild started with worker-indexing at zero replicas that waits in the
# queue while the chart is upgraded to a new revision (its Job migrate must complete, the run goes on with two replicas and succeeds) and
# a rebuild into an index of another document version (_meta.document_version 99) that must fail and leave the alias where it was.
# SMOKE_BREAK=migration|image|demo-data makes it fail on purpose. Needs only Docker.
smoke:
	sh scripts/smoke.sh

# The monitoring (argocd/apps/monitoring.yaml) running on a throwaway k3d cluster, with its RBAC and admission policies as the
# manifest gives them: the operator and its Alloy ready; requests with --dry-run=server, as the operator and as the administrator,
# that the admission policies must refuse (pods and workloads with access to the host, also with the labels or a forged owner of
# node-exporter, or with a priority class of the system; Services of the types NodePort, LoadBalancer and ExternalName or with
# external IPs; a Secret with a token of a service account) and plain ones they must let through; every pod of monitoring made again
# under the policies; a masked log line of a pod in shop, a cluster event and the metrics of kube-state-metrics, node-exporter, the
# kubelet, cAdvisor and the exporters of the databases (which are not there: pg_up 0) at a receiver on the Docker network of the cluster (the addresses of the destinations are the one overlay), no
# forbidden in the logs, and kubectl auth can-i for the service accounts of the operator, Alloy, kube-state-metrics and node-exporter
# (no Secret of shop or kube-system, no bind, escalate, impersonate or change of RBAC objects, no exec, attach, port-forward,
# ephemeral container or token in shop and kube-system, no proxy of a node; the operator without DaemonSets, StatefulSets, pods and
# new Alloy resources, changing only the objects of its Alloy). A few minutes; not in check or CI.
# MONITORING_SMOKE_BREAK=operator-cluster-role installs the RBAC of the chart of the operator, MONITORING_SMOKE_BREAK=no-admission-policy
# the extraObjects without the admission policies: the test must fail. MONITORING_SMOKE_KEEP=1 keeps a failed cluster. Needs only Docker.
monitoring-smoke:
	sh scripts/monitoring-smoke.sh

# The load measurement on a throwaway k3d cluster with the production images built here and the profile `load`: the demo
# data, the stocks raised, a warm-up, the ramp to saturation and the steady run with a checkout (the k6 scripts of
# ../../load; tens of minutes). make -C infra/k8s load LOAD_OUT=<an existing directory outside the repository> (required; Docker
# must be able to mount it for writing, on Docker Desktop it must be shared in Settings > Resources > File Sharing, which is
# tried before any image is built: exit 2)
# [LOAD_DATA=seed|medium|server|full]. LOAD_DATA=seed (the default) measures on the demo data of the Job initialize and raises
# the stock of every variant. medium, server and full first run one Job of the suspended CronJob demo-data with DEMO_DATA_CONFIRM of
# that profile (its script runs bin/generate-demo with it; it deletes the seed; hours for server and full, LOAD_DATA_TIMEOUT), then
# raise the stock of the variants of a few random chunks of the sitemap only and give their keys to k6 (DISCOVER_CHUNKS); they read
# the four read variables of the private bucket of the photo pool from DEMO_PHOTOS_ENV_FILE (default ~/.config/shop/demo-photos.env; the token that writes
# never goes to the cluster) into the Secret demo-photos, without a value in a command line, the output or LOAD_OUT.
# Exit code 0: measured; 1: anything else that went wrong, also a run done while the host slept (below); 2: the environment is not fit (no LOAD_OUT, an unknown LOAD_DATA, the photo file missing or without
# a read variable: before any cluster is made; too few CPUs or too little memory in the Docker VM, images missing in the node
# after three imports, pods not ready, the generator failed or did not finish in time, with its log; no chunks or no stock
# raised), with a message. The cluster is deleted on every exit. Needs only Docker; see scripts/load.sh for the settings and
# the files of LOAD_OUT (the sizes of the tables and indexes, sizes.txt, with every LOAD_DATA; the times of the steps of the
# generator only with a generator) (a short run: RAMP_STEPS=2 RAMP_STEP_SECONDS=10 STEADY_SECONDS=20 WARMUP_SECONDS=10 LOAD_COOLDOWN=5).
# The room on the disks (medium, server and full; docs/features/demo-data/spec.md, W2): before any image is built or cluster made,
# both the Docker VM and the disk of the host (LOAD_DISK_PATH, a directory on the disk that holds the image of the VM; default
# the home directory) must have at least 1.25 x diskPeakGb of the profile (apps/api/fixtures/demo-data/profiles.yaml) free, else
# exit 2 with the needed and the free space. From the start on, every LOAD_SPACE_POLL seconds (30) both are read again; a fall
# of either below 10% of diskPeakGb stops the Job of the generator and k6, deletes the cluster and ends with 2. A free space or
# diskPeakGb that cannot be read is exit 2 as well. seed checks nothing. Every reading goes to LOAD_OUT/space.log with the least
# free space and the use against the first reading at the end (the measure of diskPeakGb); top.log and node-stats.log are taken from
# the moment the cluster is ready, so they cover the generator.
# A host that sleeps stops the Docker VM and makes the times worthless: on macOS the target holds off the idle sleep and, on the mains
# only, the system sleep for the whole run (caffeinate -ims -w <pid of the script>; not a closed lid or a sleep by hand: keep the lid
# open and the mains plugged in; elsewhere it does nothing and says so in environment.txt, line `sleep lock:`). At the end
# it looks for a gap between two readings (space.log, node-stats.log, the end of the run) of more than 3 x LOAD_SPACE_POLL and at
# least 120 s; any such pause goes to space.log (a `#` line), to environment.txt (`host sleep:`) and to the standard error as a
# warning, and a run that was otherwise done ends with exit 1, not 0 (its results are in LOAD_OUT, its times are not reliable). A
# run that failed with 2 keeps 2. INT ends the run with 130 and TERM with 143, the cluster deleted on both.
load:
	sh scripts/load.sh

# Runs a job of a version again under its name (a finished or failed one): make -C infra/k8s rerun JOB=<name>. A Job of the
# generator of the demo data (label app.kubernetes.io/name: demo-data) is refused (exit 3): the data are replaced by make generate.
# KUBE_DIR is the directory with the kubeconfig of the cluster (required), KUBE_NETWORK the Docker network of kubectl.
rerun:
	@test -n "$(JOB)" || { echo "rerun: set JOB=<job name>, e.g. make -C infra/k8s rerun JOB=initialize-3fa9c1d2e4" >&2; exit 2; }
	sh scripts/rerun.sh "$(JOB)"

# The first administrator of the panel: make -C infra/k8s create-admin LOGIN=<login> EMAIL=<email>. Says what it will do
# and asks for the word tak; then creates the user in the realm backoffice with the role admin and no password and
# sends the e-mail to set the password and TOTP (valid 12 h). An existing login or e-mail fails without changes.
# KUBE_DIR (required), KUBE_NETWORK and KUBE_NAMESPACE as for rerun.
create-admin:
	sh scripts/create-admin.sh "$(LOGIN)" "$(EMAIL)"

# TOTP off for one account of the panel, for tests and measurements: make -C infra/k8s otp-remove LOGIN=<login>. Says what it
# will do and asks for the word tak; then removes the OTP credentials of the user in the realm backoffice. Refuses without
# changes unless the chart has keycloak.backofficeOtp: conditional (exit 4) or when there is no such user (exit 3).
# TOTP comes back with keycloak.backofficeOtp: required. KUBE_DIR (required), KUBE_NETWORK and KUBE_NAMESPACE as for rerun.
otp-remove:
	sh scripts/otp-remove.sh "$(LOGIN)"

# Cloudflare Access in front of the panel off and on, the Access application of admin.<domain> kept: make -C infra/k8s access ON=0|1
# [DOMAIN=<domain>]. ON=0 says what it will do, asks for the word tak and adds the policy shop-access-bypass (Bypass, Everyone);
# ON=1 removes it. An existing (ON=0) or missing (ON=1) policy is no change; prints access: off or access: on. The API token
# and the account id come from CLOUDFLARE_ENV_FILE (default ~/.config/shop/cloudflare.env: CLOUDFLARE_API_TOKEN,
# CLOUDFLARE_ACCOUNT_ID), never in a command line or the output. DOMAIN: default global.domain of environments/prod/values.yaml.
# Exit codes: 0 done; 1 not confirmed or a failure; 2 bad arguments or a missing file or variable.
access:
	sh scripts/access.sh "$(ON)" "$(DOMAIN)"

# Restores a snapshot of the backups (docs/features/deploy-ops/spec.md, O4): make -C infra/k8s restore SNAPSHOT=<id> [PRE_RESTORE=skip].
# SNAPSHOT is an identifier from make backups (never latest). Refuses without changes when a Job of the namespace is active, Argo CD
# is synchronizing shop, or the snapshot has a migration that the deployed code does not know; says what it will do and asks for
# the word tak; makes a backup pre-restore first (its failure stops it without changes; PRE_RESTORE=skip makes none), stops
# Argo CD (root, then shop), the CronJobs and api, worker, worker-commands, store and keycloak, restores the data, runs migrate, keycloak-config,
# the reindex and purge-caches again and brings everything back. A failure leaves the applications off and says at which step
# and which pre-restore snapshot (infra/k8s/README.md). KUBE_DIR (required), KUBE_NETWORK and KUBE_NAMESPACE as for rerun.
restore:
	SNAPSHOT="$(SNAPSHOT)" PRE_RESTORE="$(PRE_RESTORE)" sh scripts/restore.sh

# Replaces the data of the shop with the demo data of a profile, or with the seed again (docs/features/demo-scale/spec.md):
# make -C infra/k8s generate PROFILE=<seed|profile of the CronJob demo-data> GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...']
# KUBE_DIR=<directory>. Only after the consent of the user in the conversation that names the operation, the host and the profile. Checks
# without changes (no active Job, except one of the CronJobs rate-limit-check, queue-check, order-expiry and sitemap-cut), says what it will do
# and asks for the word tak; then takes the lock demo-data-lock (make generate and make open run one at a time), closes the shop, runs
# the Job demo-data-run and, after it completed, make open under its lock. A failure leaves the shop closed (exit 1; 2 for wrong
# arguments). The variables: the header of scripts/generate.sh.
generate:
	PROFILE="$(PROFILE)" sh scripts/generate.sh

# Checks the data of the Job demo-data-run of make generate (that completed) and opens the shop; make generate runs it, by hand after a
# run that stopped: make -C infra/k8s open GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...'] KUBE_DIR=<directory>.
# Idempotent; holds the lock demo-data-lock to its end and refuses while another make generate or make open holds it, or a Job runs
# (not one of the CronJobs rate-limit-check, queue-check, order-expiry and sitemap-cut, as for make generate: active_jobs of scripts/shop-closed.sh).
# Exit 1 when a check fails (the shop stays closed). The variables: the header of scripts/open.sh.
open:
	sh scripts/open.sh

# For a measurement window: replaces the rule shop-closed of a closed shop with the same rule and Traefik on 8080 only (scripts/shop-closed.sh:
# the login of the panel works while the API and the store stay shut; make generate makes its rule without Traefik), without touching the data:
# make -C infra/k8s closed-rule GENERATE_PROBE_URL='<url> ...' [GENERATE_PROBE_HOST='<host> ...'] KUBE_DIR=<directory>. Only after the
# consent of the user in the conversation that names the operation and the host. Refuses without changes when the shop is open (no rule)
# or the lock demo-data-lock is held; checks with the probe that the shop is still closed. The variables: the header of scripts/closed-rule.sh.
closed-rule:
	sh scripts/closed-rule.sh

# Measures the catalog path of the deployed shop from a Job inside the cluster, GET only (load/baseline.py, PERF-0), so the shop can
# stay closed: make -C infra/k8s measure KUBE_DIR=<directory> MEASURE_OUT=<directory outside the repository>. Only after the consent of
# the user in the conversation that names the operation and the host. Changes no data, configuration or limit, except the writes of the
# stage shop (not in the default, needs MEASURE_DEMO_PROFILE), after which a Job of the image of the API checks W13 (it writes only the record of the verification)
# (demo-data:verify --scoped, what the run changed, relying on the record of a full verification, and app:messaging:check; a violation or a check
# that could not run is exit 1; MEASURE_STAGES=w13 is the full check alone); asks for the word tak; refuses while
# a Job (not a check CronJob) is active.
# The stages and variables: the header of scripts/measure.sh.
measure:
	sh scripts/measure.sh

# Starts (ON=1) or stops (ON=0) the diagnostic API api-profiler of the cluster: the code of the deployed revision with the Symfony
# Profiler and SPX, no traffic of the shop, reached only through profiler-forward. make -C infra/k8s profiler ON=1 KUBE_DIR=<directory>.
# The profiles stay 48 h on its volume; CLEAN=1 (with ON=1 or ON=0) deletes them all.
# Only after the consent of the user in the conversation that names the operation and the host. The header of scripts/profiler.sh.
profiler:
	PROFILER_CLEAN="$(CLEAN)" sh scripts/profiler.sh "$(ON)"

# The most expensive statements of Postgres of the cluster (pg_stat_statements; reads only): make -C infra/k8s pg-top KUBE_DIR=<directory>
# [PG_TOP=20]; RESET=1 sets the statistics to zero at the start of a measured run (only within a measurement the user consented to).
pg-top:
	sh scripts/pg-top.sh

# Forwards 127.0.0.1:PROFILER_PORT (8098) of this computer to api-profiler until Ctrl-C (/_profiler/, SPX); reads nothing else:
# make -C infra/k8s profiler-forward KUBE_DIR=<directory>.
profiler-forward:
	sh scripts/profiler.sh forward

# Rebuilds the search index of the cluster (docs/features/search/spec.md, "Infrastruktura"): make -C infra/k8s reindex KUBE_DIR=<directory>.
# Only after the consent of the user in the conversation that names the operation and the host. Refuses without changes when a Job of
# the namespace is active (not one of the CronJobs rate-limit-check, queue-check, order-expiry and sitemap-cut), make generate or make open holds
# the lock demo-data-lock, or the index of the alias products cannot be read;
# says which index the alias is on (and its shards) and that the new one gets one shard (ProductIndexDefinition::SHARDS)
# and asks for the word tak; then takes the lock (make generate and make open refuse meanwhile), reads the Jobs again, runs a Job of the
# suspended CronJob reindex (catalog:reindex) and checks the index the alias is on after it. The shop stays open; a change written
# during the build reaches the new index too (alias products-rebuild), the admin panel cannot create products until it ends (409
# search-rebuild-running); a deployment may run meanwhile (the setup of its Job migrate changes nothing while the index is rebuilt). Exit 1 when it refused (nothing changed) or failed (the message says where the alias is), 2
# without KUBE_DIR. KUBE_DIR (required), KUBE_NETWORK and KUBE_NAMESPACE as for rerun.
reindex:
	sh scripts/reindex.sh

# The snapshots of the repository of the backups (identifier, time, host, tags, revision), the oldest first; only reads:
# make -C infra/k8s backups. KUBE_DIR (required), KUBE_NETWORK and KUBE_NAMESPACE as for rerun.
backups:
	sh scripts/backups.sh

# Encrypts the secrets of the environment with the certificate of the controller (environments/prod/sealed-secrets.pem) into
# environments/prod/secrets: make -C infra/k8s seal-secrets [WHAT="shop brevo tls backup grafana"]. shop: the missing keys
# of infra/scripts/init-env.sh with random values, existing ones are never changed. brevo, tls, backup (the password of the
# restic repository and the S3 key of its bucket: RESTIC_PASSWORD, BACKUP_S3_ACCESS_KEY_ID, BACKUP_S3_SECRET_ACCESS_KEY) and
# grafana (the access policy token of Grafana Cloud for Alloy: GRAFANA_CLOUD_TOKEN, the Secret grafana-cloud): asked for in the
# terminal without echo, once (the restic password twice: different values are an error). An error writes nothing. Needs
# only Docker.
seal-secrets:
	sh scripts/seal-secrets.sh $(WHAT)

# Prepares a clean Ubuntu 26.04 server over SSH (k3s, firewall, security updates, Argo CD, Sealed Secrets):
# make -C infra/k8s bootstrap HOST=<user>@<address> [SEALED_KEY_FILE=<backup of the key of the controller>].
# Idempotent; refuses without root and on another system before any change. Writes the certificate of the controller to
# environments/prod/sealed-secrets.pem when the repository has none. SSH_OPTS adds options for ssh.
bootstrap:
	sh scripts/bootstrap.sh "$(HOST)"

# Copies the kubeconfig of the cluster from the server into KUBE_DIR (outside the repository) for rerun and create-admin:
# make -C infra/k8s kubeconfig HOST=<user>@<address> KUBE_DIR=<directory>.
kubeconfig:
	sh scripts/kubeconfig.sh "$(HOST)"

# The applications of Argo CD, the pods and the jobs of the shop, the replicas of worker-indexing against their maximum (a WARNING above it), the logs of the failed jobs and the state of the demo data (whether
# the shop is closed, the lock demo-data-lock and its holder, the Job demo-data-run and its state, the active Jobs, whether the Secret
# of the photo pool is left, the last log line of the newest job initialize), read over SSH:
# make -C infra/k8s status HOST=<user>@<address>.
status:
	sh scripts/status.sh "$(HOST)"

# The messages of the transport failed (the statistics and the first 200: id, class, error, date), read in the pod of worker-commands
# over SSH; only reads: make -C infra/k8s failed HOST=<user>@<address>.
failed:
	@sh scripts/failed.sh "$$HOST"

# Retries the messages of the transport failed in the pod of worker-commands (php -d memory_limit=128M): with ID one message, without it
# app:messaging:failed-retry (the oldest MAX, 1 to 1000, 200 by default; prints its report): make -C infra/k8s failed-retry
# HOST=<user>@<address> [ID=<id> | MAX=<n>]. A message kept after a failed attempt has a new id. Needs the consent of the user.
failed-retry:
	@sh scripts/failed-retry.sh "$$HOST" "$$ID" "$$MAX"

# Removes one message of the transport failed after the word tak (shows it first; never a webhook of a payment):
# make -C infra/k8s failed-remove HOST=<user>@<address> ID=<id>. Needs the consent of the user.
failed-remove:
	@sh scripts/failed-remove.sh "$$HOST" "$$ID"

# The inspector of Node in a running pod of the shop, forwarded to 127.0.0.1 of this computer for CPU profiles and heap snapshots
# (scripts/node-inspect.sh): make -C infra/k8s node-inspect APP=store|store-checkout KUBE_DIR=<directory>. Changes the running pod:
# needs the consent of the user; never during an acceptance measurement.
node-inspect:
	sh scripts/node-inspect.sh "$(APP)"

# The search slowlog of the product index on or off (scripts/search-slowlog.sh: the threshold, where the lines go, what they hold):
# make -C infra/k8s search-slowlog ON=1|0 KUBE_DIR=<directory> [SLOWLOG_THRESHOLD=500ms]. Part of a measurement on the server: needs the
# consent of the user; switched off at the end of the window.
search-slowlog:
	sh scripts/search-slowlog.sh "$(ON)"

# Empties the request cache of the product index in Elasticsearch over SSH (docs/features/search/spec.md, "Weryfikacja wydajności
# (PERF-2 etap B)", "Zimny request cache"): make -C infra/k8s search-cache-clear HOST=<user>@<address>. Only POST /products/_cache/clear?request=true
# against the alias products, read from the pod elasticsearch: no data, no other cache, no other index; the next searches fill the cache
# again. It is part of a measurement on the server: needs the consent of the user (no tak: nothing is lost). Exit 0 emptied; 1 the server
# or Elasticsearch cannot be reached, the alias is missing or not on exactly one index, Elasticsearch answered with an error or a failed
# shard (the message says which; the one change is the clear call, so before it nothing was changed); 2 no HOST or a HOST that is not
# <user>@<address>.
search-cache-clear:
	@sh scripts/search-cache-clear.sh "$$HOST"

# Sets the replicas of worker-indexing on the cluster over SSH, also while a rebuild of the search index runs
# (docs/features/async-indexing/spec.md): make -C infra/k8s indexing-scale HOST=<user>@<address> REPLICAS=<n>. Argo CD leaves these
# replicas to the cluster (argocd/apps/shop.yaml) and sets workers.indexing.replicas only when it creates the Deployment. Refuses
# without changes above the annotation shop/max-replicas (workers.indexing.maxReplicas, what the budget of the node fits), then
# scales, waits until every replica is ready (INDEXING_SCALE_TIMEOUT seconds, 300) and reads the annotation again (an error when a deploy lowered it below the replicas; nothing is set back). Changes the server: only after the consent of
# the user (no tak: it is set back the same way). Exit 0 set and ready; 1 the Deployment cannot be read, no annotation, above it, the
# scale failed or a replica is not ready in time; 2 no HOST, a wrong HOST, no REPLICAS or REPLICAS that is not a positive integer.
indexing-scale:
	@sh scripts/indexing-scale.sh "$$HOST" "$$REPLICAS"

# Loads the demo data again and WIPES the current data: says what it will do and asks for the word tak. Refuses with exit 1 before the
# question while the shop is closed (the NetworkPolicy shop-closed of make generate; make generate PROFILE=seed goes back to the seed).
# make -C infra/k8s reinitialize HOST=<user>@<address>
reinitialize:
	sh scripts/reinitialize.sh "$(HOST)"

# Brings the Cloudflare ranges of ipAllowList in environments/prod/values.yaml up to date with the ones Cloudflare publishes
# (rewrites the file; commit the change): make -C infra/k8s cloudflare-ips. With CHECK=1 it only reports (exit 1 when the
# list is out of date).
cloudflare-ips:
	sh scripts/update-cloudflare-ips.sh $(if $(CHECK),--check,)
