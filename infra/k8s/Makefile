.PHONY: check smoke load create-admin otp-reset test-accounts demo-traffic staff-token generate generate-progress accounts open close measure profiler profiler-forward pg-top reindex seal-secrets scan-images bootstrap status node-inspect search-slowlog cloudflare-ips traces hot-threads pg-activity

# Every target runs its tools in containers (only Docker is needed). The targets that talk to the cluster use the standard
# kubeconfig: KUBECONFIG (one file, default ~/.kube/config), KUBE_NETWORK (the Docker network of kubectl, default host) and
# KUBE_NAMESPACE (default shop). The variables, the steps and the exit codes of each target: the header of its script.
# Plain kubectl, helm and ssh are fine for anything else.

# Static checks: lint, render and schema of the chart, kubeconform, shellcheck, actionlint, the tests of the render (tests/),
# the alert rules through promtool and the log masking in a real Alloy. Needs Docker, git and the network once for the charts (kubeconform needs none: its schemas are in schemas/).
check:
	sh scripts/check.sh

# The smoke test on an empty k3d cluster with the production images built here: install, readiness of every workload, basic
# HTTP checks through the ingress, then an upgrade to a new revision and the same checks. SMOKE_BUILD=0 uses images already
# tagged in SMOKE_REGISTRY (CI). A few minutes; needs only Docker.
smoke:
	sh scripts/smoke.sh

# The load measurement on a throwaway k3d cluster with the profile `load`: make -C infra/k8s load LOAD_OUT=<directory outside the
# repository> [LOAD_DATA=seed|medium|server|full]. LOAD_DATA other than seed runs the generator for hours and needs tens to
# hundreds of GB: only after the consent of the user. The settings and the files of LOAD_OUT: the header of scripts/load.sh.
load:
	sh scripts/load.sh

# The first administrator of the panel (no password; the e-mail sets the password and TOTP): make create-admin LOGIN=<login> EMAIL=<email>.
create-admin:
	sh scripts/create-admin.sh "$(LOGIN)" "$(EMAIL)"

# Removes the TOTP credentials of one account of the panel and ends its sessions: make otp-reset LOGIN=<login>.
otp-reset:
	sh scripts/otp-reset.sh "$(LOGIN)"

# The test accounts of the panel on (ON=1) or off (ON=0, ends their sessions); ROTATE=1 first sets PANEL_TEST_PASSWORD of the
# Secret shop-secrets. In prod they are on only during a window of measurement.
test-accounts:
	sh scripts/test-accounts.sh "$(ON)" "$(ROTATE)"

# The demo traffic simulator off (ON=0: suspends the CronJob demo-traffic and waits for its running Job) or on again (ON=1). Off
# during every window of measurement; make measure refuses while it runs.
demo-traffic:
	sh scripts/demo-traffic.sh "$(ON)"

# A panel session of test-admin for tools run from the host: make staff-token TOKEN_FILE=<file outside the repository> (mode 0600).
staff-token:
	TOKEN_FILE="$(TOKEN_FILE)" sh scripts/staff-token.sh

# REPLACES the data of the shop with the demo data of a profile, or with the seed: make generate PROFILE=<seed|profile>.
# Checks the CronJob demo-data, the Jobs and the disk first; does not close or open the shop.
generate:
	PROFILE="$(PROFILE)" sh scripts/generate.sh

# The progress of the generator (the Job, its steps, the rebuild of the index, worker-indexing, the node), every 30 s until Ctrl-C:
# make generate-progress [GENERATE_PROGRESS_ONCE=1].
generate-progress:
	sh scripts/generate-progress.sh

# Reconciles the generated accounts in Keycloak with the profile: make accounts PROFILE=<profile>.
accounts:
	PROFILE="$(PROFILE)" sh scripts/accounts.sh

# Opens the shop (restores the podSelector of the NetworkPolicy public-entry) and probes the public addresses: make
# open GENERATE_PROBE_URL='<url> ...'.
open:
	sh scripts/open.sh

# Closes the shop (the podSelector of public-entry selects no pod; the panel login keeps working) and probes it: make
# close GENERATE_PROBE_URL='<url> ...'.
close:
	sh scripts/close.sh

# Measures the catalog path of the deployed shop from a Job in the cluster (GET only, load/baseline.py):
# make measure MEASURE_OUT=<directory outside the repository>. The stages and variables: the header of scripts/measure.sh.
measure:
	sh scripts/measure.sh

# The diagnostic API api-profiler (Symfony Profiler and SPX, no traffic of the shop). It exists only after a deployment with the
# input profiler (gh workflow run deploy.yml --ref main -f profiler=true); ON=1 starts its replica, ON=0 stops it, CLEAN=1 deletes
# the profiles. profiler-forward forwards 127.0.0.1:PROFILER_PORT (8098) to it until Ctrl-C.
profiler:
	PROFILER_CLEAN="$(CLEAN)" sh scripts/profiler.sh "$(ON)"
profiler-forward:
	sh scripts/profiler.sh forward

# The most expensive statements of Postgres (pg_stat_statements): make pg-top [PG_TOP=20]; RESET=1 sets them to zero.
pg-top:
	sh scripts/pg-top.sh

# The sessions of Postgres at this moment and who waits for whom (pg_stat_activity, pg_locks): make pg-activity.
pg-activity:
	sh scripts/pg-activity.sh

# The sample rate of the traces of Sentry until the next deployment: make traces RATE=0.05; RATE=0 is the chart again (off).
traces:
	sh scripts/traces.sh "$(RATE)"

# Rebuilds the search index with the shop open (a Job of the suspended CronJob reindex) and checks the alias after it.
reindex:
	sh scripts/reindex.sh

# Encrypts the secrets of the environment into environments/prod/secrets: make seal-secrets [WHAT="shop brevo tls grafana"].
seal-secrets:
	sh scripts/seal-secrets.sh $(WHAT)

# Scans the images of the chart for known vulnerabilities with Trivy (HIGH and CRITICAL with a fix), and with
# IMAGES_VALUES=<images values file> also the images built by us that the file names. The workflow image-scan.yml runs
# it weekly and on demand with the file of the branch deploy-images.
scan-images:
	sh scripts/scan-images.sh $(IMAGES_VALUES)

# Prepares a clean Ubuntu 26.04 server over SSH (k3s, firewall, sshd with keys only, updates, Argo CD, Sealed Secrets):
# make bootstrap HOST=<user>@<address> [API_ALLOW_FROM="<address or CIDR> ..."] [SEALED_KEY_FILE=<backup of the key of the
# controller>]. Idempotent. API_ALLOW_FROM: who reaches the API of k3s (6443) from outside; empty: nobody.
bootstrap:
	API_ALLOW_FROM="$(API_ALLOW_FROM)" sh scripts/bootstrap.sh "$(HOST)"

# The applications of Argo CD, the pods and jobs of the shop, the logs of the failed jobs, the state of the demo data and the test
# accounts, read over SSH: make status HOST=<user>@<address>.
status:
	sh scripts/status.sh "$(HOST)"

# The inspector of Node in a running pod of the shop, forwarded to 127.0.0.1: make node-inspect APP=store|store-checkout.
node-inspect:
	sh scripts/node-inspect.sh "$(APP)"

# The search slowlog of the product index on or off: make search-slowlog ON=1|0 [SLOWLOG_THRESHOLD=500ms].
search-slowlog:
	sh scripts/search-slowlog.sh "$(ON)"

# The busiest threads of Elasticsearch with their stacks: make hot-threads [HOT_THREADS=3] [HOT_THREADS_INTERVAL=500ms] [HOT_THREADS_TYPE=cpu|wait|block].
hot-threads:
	sh scripts/hot-threads.sh

# Brings the Cloudflare ranges of ipAllowList in environments/prod/values.yaml up to date; CHECK=1 only reports.
cloudflare-ips:
	sh scripts/update-cloudflare-ips.sh $(if $(CHECK),--check,)
