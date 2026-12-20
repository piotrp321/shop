-- The sessions of Postgres at this moment and who waits for whom (docs/stack.md, "PostgreSQL"): the sessions that are not
-- idle, the longest transaction first, and the sessions that wait for a lock with the sessions that hold it (pg_blocking_pids).
-- The text of a query is cut to 160 characters; a statement of the API has its values as $1, but one typed by hand (psql) can
-- hold any value, so the output is read in the terminal and not copied into a report as it is. Run as postgres (the queries of
-- every role); psql -v ON_ERROR_STOP=1.
\pset footer off
\echo 'the sessions that are not idle (the longest transaction first)'
SELECT a.pid, a.datname AS db, a.usename AS role, a.application_name AS app, a.backend_type, a.state,
       a.wait_event_type AS wait_type, a.wait_event AS wait,
       date_trunc('second', now() - a.xact_start) AS xact_age, date_trunc('second', now() - a.query_start) AS query_age,
       pg_blocking_pids(a.pid) AS blocked_by,
       left(regexp_replace(a.query, '\s+', ' ', 'g'), 160) AS query
FROM pg_stat_activity a
WHERE a.pid <> pg_backend_pid() AND (a.state IS DISTINCT FROM 'idle' OR a.backend_type <> 'client backend')
  AND a.backend_type NOT IN ('checkpointer', 'background writer', 'walwriter', 'logical replication launcher', 'io worker', 'autovacuum launcher')
ORDER BY a.xact_start NULLS LAST, a.pid;
\echo 'the sessions by role and state'
SELECT a.usename AS role, coalesce(a.state, '-') AS state, count(*) AS sessions,
       date_trunc('second', max(now() - a.state_change)) AS longest_in_state
FROM pg_stat_activity a WHERE a.backend_type = 'client backend' GROUP BY 1, 2 ORDER BY 1, 2;
\echo 'the locks that are waited for, with the session that holds them'
-- relation is an oid: the name resolves only in its own database (SELECT <oid>::regclass there).
SELECT w.pid AS waiting_pid, wa.datname AS db, w.locktype, w.mode AS wants, w.relation AS relation_oid,
       h.pid AS holding_pid, h.mode AS holds, date_trunc('second', now() - wa.query_start) AS waits_for,
       left(regexp_replace(ha.query, '\s+', ' ', 'g'), 160) AS holder_query
FROM pg_locks w
JOIN pg_stat_activity wa ON wa.pid = w.pid
JOIN LATERAL unnest(pg_blocking_pids(w.pid)) AS b(pid) ON true
JOIN pg_stat_activity ha ON ha.pid = b.pid
LEFT JOIN pg_locks h ON h.pid = b.pid AND h.granted AND h.locktype = w.locktype
  AND h.database IS NOT DISTINCT FROM w.database AND h.relation IS NOT DISTINCT FROM w.relation
  AND h.transactionid IS NOT DISTINCT FROM w.transactionid AND h.objid IS NOT DISTINCT FROM w.objid
WHERE NOT w.granted
ORDER BY waits_for DESC NULLS LAST, w.pid;
