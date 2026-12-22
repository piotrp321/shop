.PHONY: load-smoke load-cookies load-logic load-panel load-panel-check load-unit-cost load-unit-check

CI_AFTER_E2E += load-smoke
CI_AFTER_E2E += load-cookies
CI_AFTER_E2E += load-logic
CI_AFTER_E2E += load-panel-check
CI_AFTER_E2E += load-unit-check
TEST_TARGETS += load-cookies
TEST_TARGETS += load-logic
TEST_TARGETS += load-panel-check
TEST_TARGETS += load-unit-check

# The k6 scripts of load/ against the running stack (`make up` and `make seed` first): one user, one iteration of every
# scenario, a guest checkout of one unit included, in a container on the network of the stack. Keeps the scripts working;
# measures nothing and has no limits of speed, but any scenario that fails is a non-zero exit code. The measurement is
# `make -C infra/k8s load`.
load-smoke:
	sh load/smoke.sh

# The cookies of the k6 client (load/lib/http.js) against a server that sets a Secure cookie and is called over plain HTTP, as the
# cluster calls the store behind TLS: in Docker on a network of its own, no stack needed (load/test/cookies.sh).
load-cookies:
	sh load/test/cookies.sh

# W7 (the lists, searches and filters of the panel at the rate of its users) and P4 (what the panel costs the shop) of the
# performance program, against the running stack with the data of a profile (`make seed-scale`): `make load-panel` is W7 (the
# mix at PANEL_RATE/s, 3 runs, the median and the spread), `make load-panel PANEL_MODE=p4 SHOP_URLS_FILE=<baseline.py urls file>`
# is P4. The settings and the results: load/README.md, "Panel (W7 i P4)"; the options are environment variables of load/panel.sh.
PANEL_MODE ?= w7
load-panel:
	sh load/panel.sh $(PANEL_MODE)

# The tools of load-panel on the paths of failure (a wrong mode, no stack, no Keycloak, no token, an API that does not answer, a missing
# or broken mix, in k6 too) and on what needs no stack (the one-time code against RFC 6238, the report on hand-written results).
load-panel-check:
	sh load/test/panel.sh

# The state of the writes scenario (load/lib/write-state.js: the prices of a change, the expected states after confirmed, refused
# and unanswered writes, the comparison with the index, the choice of the sample) and the models of the traffic (load/lib/random.js,
# load/lib/mix.js, the pool of load/lib/data.js: seeded draws, Zipf, the same pool for the same seed, realistic and uniform) in the k6
# container, without a network and without the stack (load/test/write-state.sh, load/test/traffic.sh).
load-logic:
	sh load/test/write-state.sh
	sh load/test/traffic.sh

# The unit cost of every path of the shop (docs/features/performance-program/plan.md, "Koszt jednostkowy") on the running stack
# (`make up`, the data loaded): each path alone at UNIT_RATE views per second, the counters of PostgreSQL, Elasticsearch, Redis,
# Caddy, Varnish and the CPU of the containers before and after it, the table in UNIT_OUT/unit.md. It writes guest carts and orders
# (the rows cart and checkout). The settings: load/README.md, "Koszt jednostkowy"; the cluster: make -C infra/k8s measure MEASURE_STAGES=unit.
load-unit-cost:
	UNIT_OUT="$(UNIT_OUT)" sh load/unit-cost.sh

# The table of the unit cost (load/baseline.py unit) on counters written by hand, the settings refused by load/unit-cost.sh
# and the backend cluster on a stub of docker: python3 and the shell, no stack (load/test/test_unit_cost.py); the list of addresses
# and the report of baseline.py on a stub of the API (load/test/test_baseline.py).
load-unit-check:
	python3 -I load/test/test_unit_cost.py
	python3 -I load/test/test_baseline.py
