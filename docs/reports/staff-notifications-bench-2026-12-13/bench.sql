\set ON_ERROR_STOP on
DROP TABLE IF EXISTS backoffice_notification_read, backoffice_notification;
CREATE TABLE backoffice_notification (id UUID NOT NULL, type VARCHAR(40) NOT NULL, subject_id UUID NOT NULL, occurred_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, recipient_staff_id VARCHAR(255) DEFAULT NULL, label VARCHAR(100) DEFAULT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX backoffice_notification_occurrence_uniq ON backoffice_notification (type, subject_id, occurred_at);
CREATE INDEX backoffice_notification_occurred_idx ON backoffice_notification (occurred_at, id);
CREATE INDEX backoffice_notification_recipient_idx ON backoffice_notification (recipient_staff_id, occurred_at) WHERE (recipient_staff_id IS NOT NULL);
CREATE INDEX backoffice_notification_group_idx ON backoffice_notification (type, occurred_at) WHERE (recipient_staff_id IS NULL);
CREATE TABLE backoffice_notification_read (notification_id UUID NOT NULL, staff_id VARCHAR(255) NOT NULL, PRIMARY KEY (notification_id, staff_id));
ALTER TABLE backoffice_notification_read ADD CONSTRAINT backoffice_notification_read_notification_fk FOREIGN KEY (notification_id) REFERENCES backoffice_notification (id) ON DELETE CASCADE;

-- N notifications over the last 30 days: 50% review, 15% return, 15% refund (group), 20% own of a random staff member.
INSERT INTO backoffice_notification (id, type, subject_id, occurred_at, recipient_staff_id)
SELECT gen_random_uuid(),
       CASE WHEN r < 0.5 THEN 'review_pending' WHEN r < 0.65 THEN 'return_request_submitted' WHEN r < 0.8 THEN 'refund_required' WHEN r < 0.9 THEN 'export_finished' ELSE 'import_finished' END,
       gen_random_uuid(), now() - random() * interval '30 days',
       CASE WHEN r >= 0.8 THEN 'kc-staff-' || lpad((1 + floor(random() * 500))::int::text, 3, '0') END
FROM (SELECT random() AS r FROM generate_series(1, :n)) g;

-- Everything read: each of the 500 members (all with the types of an administrator) read all they see.
INSERT INTO backoffice_notification_read (notification_id, staff_id)
SELECT n.id, s.staff FROM backoffice_notification n
CROSS JOIN (SELECT 'kc-staff-' || lpad(i::text, 3, '0') AS staff FROM generate_series(1, 500) i) s
WHERE n.recipient_staff_id IS NULL OR n.recipient_staff_id = s.staff;
VACUUM ANALYZE backoffice_notification;
VACUUM ANALYZE backoffice_notification_read;

CREATE OR REPLACE FUNCTION pg_temp.bench(q text, runs int, rollback_each bool) RETURNS text LANGUAGE plpgsql AS $$
DECLARE j json; times float8[] := '{}'; last json;
BEGIN
  FOR i IN 1..runs LOOP
    IF rollback_each THEN
      BEGIN
        EXECUTE 'EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) ' || q INTO j;
        RAISE EXCEPTION 'rollback';
      EXCEPTION WHEN raise_exception THEN NULL;
      END;
    ELSE
      EXECUTE 'EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) ' || q INTO j;
    END IF;
    times := times || (j->0->>'Execution Time')::float8;
    last := j;
  END LOOP;
  RETURN format('median %s ms, min %s, max %s; rows %s; shared hit %s read %s',
    round((SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY t) FROM unnest(times) t)::numeric, 2),
    round((SELECT min(t) FROM unnest(times) t)::numeric, 2), round((SELECT max(t) FROM unnest(times) t)::numeric, 2),
    last->0->'Plan'->>'Actual Rows', last->0->'Plan'->>'Shared Hit Blocks', last->0->'Plan'->>'Shared Read Blocks');
END $$;

\set admin '(''review_pending'',''return_request_submitted'',''refund_required'')'
\set support '(''return_request_submitted'',''refund_required'')'
\set visible 'n.occurred_at > now() - interval ''30 days'' AND (n.recipient_staff_id = $S$ OR (n.recipient_staff_id IS NULL AND n.type IN $T$))'
SELECT :'n' AS notifications,
  (SELECT count(*) FROM backoffice_notification_read) AS read_rows,
  pg_size_pretty(pg_relation_size('backoffice_notification')) AS notif_heap,
  pg_size_pretty(pg_indexes_size('backoffice_notification')) AS notif_indexes,
  pg_size_pretty(pg_relation_size('backoffice_notification_read')) AS read_heap,
  pg_size_pretty(pg_indexes_size('backoffice_notification_read')) AS read_indexes;
SELECT indexrelid::regclass AS index, pg_size_pretty(pg_relation_size(indexrelid)) FROM pg_index WHERE indrelid IN ('backoffice_notification'::regclass, 'backoffice_notification_read'::regclass);

SELECT 'count, admin, all read' AS case, pg_temp.bench(replace(replace('SELECT count(*) FROM (SELECT 1 FROM backoffice_notification n WHERE ' || :'visible' || ' AND NOT EXISTS (SELECT 1 FROM backoffice_notification_read r WHERE r.notification_id = n.id AND r.staff_id = $S$) LIMIT 100) u', '$S$', '''kc-staff-001'''), '$T$', :'admin'), 7, false)
UNION ALL SELECT 'count, support, all read', pg_temp.bench(replace(replace('SELECT count(*) FROM (SELECT 1 FROM backoffice_notification n WHERE ' || :'visible' || ' AND NOT EXISTS (SELECT 1 FROM backoffice_notification_read r WHERE r.notification_id = n.id AND r.staff_id = $S$) LIMIT 100) u', '$S$', '''kc-staff-002'''), '$T$', :'support'), 7, false)
UNION ALL SELECT 'count, admin, nothing read', pg_temp.bench(replace(replace('SELECT count(*) FROM (SELECT 1 FROM backoffice_notification n WHERE ' || :'visible' || ' AND NOT EXISTS (SELECT 1 FROM backoffice_notification_read r WHERE r.notification_id = n.id AND r.staff_id = $S$) LIMIT 100) u', '$S$', '''kc-staff-new'''), '$T$', :'admin'), 7, false)
UNION ALL SELECT 'recent 10, admin, all read', pg_temp.bench(replace(replace('SELECT n.id, r.staff_id IS NOT NULL FROM backoffice_notification n LEFT JOIN backoffice_notification_read r ON r.notification_id = n.id AND r.staff_id = $S$ WHERE ' || :'visible' || ' ORDER BY n.occurred_at DESC, n.id DESC LIMIT 11', '$S$', '''kc-staff-001'''), '$T$', :'admin'), 7, false)
UNION ALL SELECT 'mark all, admin, all read (no-op)', pg_temp.bench(replace(replace('INSERT INTO backoffice_notification_read (notification_id, staff_id) SELECT n.id, $S$ FROM backoffice_notification n WHERE ' || :'visible' || ' ON CONFLICT DO NOTHING', '$S$', '''kc-staff-001'''), '$T$', :'admin'), 5, true)
UNION ALL SELECT 'mark all, admin, nothing read', pg_temp.bench(replace(replace('INSERT INTO backoffice_notification_read (notification_id, staff_id) SELECT n.id, $S$ FROM backoffice_notification n WHERE ' || :'visible' || ' ON CONFLICT DO NOTHING', '$S$', '''kc-staff-new'''), '$T$', :'admin'), 5, true);
