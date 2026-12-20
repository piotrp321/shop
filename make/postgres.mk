.PHONY: postgres-config-test pg-top pg-activity

CI_AFTER_E2E += postgres-config-test

# Tests of the configuration of the compose service postgres on the running stack (infra/postgres/test-config.sh): SHOW of
# every setting of infra/postgres/postgresql.conf, pg_stat_statements and the metrics role, a parallel hash join of more than
# 64 MB (/dev/shm), the log of Postgres after a violation of a unique constraint, a deadlock, a wait for a lock, a cancelled
# query and errors of data (no DETAIL, CONTEXT, STATEMENT, value or text of a query), and the failed start on an unknown
# setting. It works in its own database and drops it. POSTGRES_LOG_CORPUS_OUT=<file> writes the lines of the errors of data
# (class 22) to a file, for the log corpus of the masking test (infra/k8s/tests/log-corpus/postgres.log).
postgres-config-test:
	sh infra/postgres/test-config.sh

# The most expensive statements of the local Postgres since the last reset of pg_stat_statements (infra/postgres/top-statements.sql):
# `make pg-top [PG_TOP=20]`; `make pg-top RESET=1` sets the statistics to zero. The cluster: make -C infra/k8s pg-top.
PG_TOP ?= 20
pg-top:
	@if [ "$(RESET)" = 1 ]; then \
	  docker compose exec -T postgres psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres -c 'SELECT pg_stat_statements_reset()' >/dev/null && echo "pg-top: reset"; \
	else \
	  docker compose exec -T postgres psql -X -q -v ON_ERROR_STOP=1 -v top=$(PG_TOP) -U postgres -d postgres < infra/postgres/top-statements.sql; \
	fi

# The sessions of the local Postgres at this moment and who waits for whom (infra/postgres/activity.sql): `make pg-activity`.
# The cluster: make -C infra/k8s pg-activity.
pg-activity:
	docker compose exec -T postgres psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres < infra/postgres/activity.sql
