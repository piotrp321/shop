-- The most expensive statements since the last reset of pg_stat_statements (docs/features/performance-program/plan.md,
-- "Proces"): one table per order (the whole time, the number of calls, the mean time, the blocks read from outside
-- shared_buffers), :top rows each. The text is normalized by Postgres ($1 in place of every value), cut to 160 characters.
-- Run in the database postgres, where the extension is (infra/postgres/init/20-monitoring.sh); psql -v top=<n>.
\pset footer off
SELECT now() - stats_reset AS since_reset FROM pg_stat_statements_info;
\set cols 'd.datname AS db, s.calls, round(s.total_exec_time) AS total_ms, round(s.mean_exec_time::numeric, 2) AS mean_ms, round(s.max_exec_time) AS max_ms, s.rows, s.shared_blks_read AS read_blks, s.shared_blks_hit AS hit_blks, s.temp_blks_written AS temp_blks, left(regexp_replace(s.query, ''\\s+'', '' '', ''g''), 160) AS query FROM pg_stat_statements s JOIN pg_database d ON d.oid = s.dbid WHERE d.datname <> ''postgres'''
\echo 'by the whole time'
SELECT :cols ORDER BY s.total_exec_time DESC LIMIT :top;
\echo 'by the calls'
SELECT :cols ORDER BY s.calls DESC LIMIT :top;
\echo 'by the mean time (at least 10 calls)'
SELECT :cols AND s.calls >= 10 ORDER BY s.mean_exec_time DESC LIMIT :top;
\echo 'by the blocks read from outside shared_buffers'
SELECT :cols ORDER BY s.shared_blks_read DESC LIMIT :top;
