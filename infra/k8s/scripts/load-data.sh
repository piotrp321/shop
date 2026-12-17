#!/bin/sh
# Sourced by load.sh after its settings: the data of the measurement (LOAD_DATA, docs/features/demo-data/spec.md, "k3d"): the Job of
# the generator and its wait, the chunks of the sitemap that k6 reads and the SQL that raises the stocks. It uses the variables and
# the functions of load.sh (kc, nap, fail, dump_state, $out, $namespace, $data_job, $photos_secret, $node, $traefik_port, ...).
# shellcheck disable=SC2154 # the variables are set by load.sh
# ---------------------------------------------------------------------------------------------------------------
# One Job of the CronJob demo-data (its profile is passed to it here, its anchor is a value of the chart), waited for: Complete goes on, Failed or
# no end in LOAD_DATA_TIMEOUT ends with 2, with the end of its log. Its whole log is in LOAD_OUT either way.
run_generator() {
  create_photo_secret "$photos_secret" || fail "$demo_data_error"
  cronjob_job demo-data "$data_job" "DEMO_DATA_CONFIRM=generate" "DEMO_DATA_PROFILE=$LOAD_DATA" \
    || fail "the Job $data_job of the generator could not be created from the CronJob demo-data"
  data_started="$(date +%s)"
  data_limit="${LOAD_DATA_TIMEOUT:-}"
  if [ -z "$data_limit" ]; then
    data_deadline="$(kc get job "$data_job" -o jsonpath='{.spec.activeDeadlineSeconds}' 2>/dev/null || true)"
    case "$data_deadline" in
      "" | *[!0-9]*) data_deadline=72000 ;;
    esac
    data_limit=$(( data_deadline + 600 ))
  fi
  echo "load: the Job $data_job generates the profile $LOAD_DATA; waiting at most $data_limit s"
  data_state=""
  data_reported="$data_started"
  while :; do
    data_now="$(date +%s)"
    data_conditions="$(kc get job "$data_job" -o jsonpath='{.status.conditions[?(@.status=="True")].type}' 2>/dev/null || true)"
    case " $data_conditions " in
      *" Failed "*) data_state=failed; break ;;
      *" Complete "*) data_state=complete; break ;;
    esac
    if [ $(( data_now - data_started )) -ge "$data_limit" ]; then data_state=timeout; break; fi
    # A pod that the scheduler cannot place (no room in the node) never starts: that is the end now, not at the deadline.
    data_unschedulable="$(kc get pods -l "job-name=$data_job" -o jsonpath='{range .items[*].status.conditions[?(@.type=="PodScheduled")]}{.status}{" "}{.reason}{"\n"}{end}' 2>/dev/null | grep -m 1 '^False Unschedulable' || true)"
    if [ -n "$data_unschedulable" ]; then data_state=unschedulable; break; fi
    if [ $(( data_now - data_reported )) -ge 600 ]; then
      echo "load: the generator has run $(( data_now - data_started )) s"
      data_reported="$data_now"
    fi
    nap "$LOAD_DATA_POLL"
  done
  data_seconds=$(( $(date +%s) - data_started ))
  save_generator_log "$data_job" "$out/demo-data.log"
  case "$data_state" in
    complete)
      generator_steps "$out/demo-data.log" > "$out/demo-data-steps.txt"
      echo "load: the generator finished in $data_seconds s; its steps:"
      cat "$out/demo-data-steps.txt" ;;
    *)
      echo "---- the end of the log of the Job $data_job (all of it in $out/demo-data.log)" >&2
      tail -n 40 "$out/demo-data.log" >&2
      dump_state
      if [ "$data_state" = failed ]; then
        fail "the generator failed (the Job $data_job, after $data_seconds s; its log above)"
      fi
      if [ "$data_state" = unschedulable ]; then
        fail "the pod of the generator cannot be scheduled (the Job $data_job, after $data_seconds s; the pods and the events above: the node has no room for its requests)"
      fi
      fail "the generator did not finish in $data_limit s (the Job $data_job; its log above; LOAD_DATA_TIMEOUT sets the limit)"
      ;;
  esac
}

# The keys of the chunks of the sitemap whose stocks are raised and that k6 reads: those of DISCOVER_CHUNKS, or
# DISCOVER_CHUNK_COUNT (3) chosen at random (LOAD_SEED) from the index of the sitemap of the store (/sitemap.xml, which Varnish serves from Garage;
# curl --compressed unpacks the gzip). The files are those the generator writes at its end, so they name the chunks of the data it generated.
choose_chunks() {
  chunks="$(printf '%s' "${DISCOVER_CHUNKS:-}" | tr ',' '\n' | awk 'NF && !seen[$0]++ { printf "%s%s", (n++ ? "," : ""), $0 }')"
  [ -z "$chunks" ] || return 0
  chunks_answer="$(docker run --rm --network "$KUBE_NETWORK" "$CURL_IMAGE" -fsS --compressed --max-time 600 -H 'Host: localhost' \
    "http://$node:$traefik_port/sitemap.xml")" || fail "the chunks of the sitemap could not be read (GET /sitemap.xml failed; above)"
  chunk_keys="$(printf '%s' "$chunks_answer" | grep -o '/sitemaps/products/[A-Za-z0-9_-]*\.xml' | sed 's#^/sitemaps/products/\(.*\)\.xml$#\1#' || true)"
  [ -n "$chunk_keys" ] || fail "the index of the sitemap names no chunks of the products (GET /sitemap.xml answered '$(printf '%s' "$chunks_answer" | head -c 300)')"
  chunk_count="${DISCOVER_CHUNK_COUNT:-3}"
  [ "$chunk_count" -ge 1 ] || chunk_count=1
  # Seeded with LOAD_SEED, as the draws of k6: the same seed and the same data raise the same stocks.
  chunks="$(printf '%s\n' "$chunk_keys" | awk -v seed="${LOAD_SEED:-1}" 'BEGIN { srand(seed) } { print rand() "\t" $0 }' | sort -n | cut -f2- | head -n "$chunk_count" \
    | awk '{ printf "%s%s", (NR > 1 ? "," : ""), $0 }')"
}

# The UPDATE of the stocks of the variants of the products of the chunks $chunks only. A key is what SitemapChunkKey::encode()
# makes (apps/api/src/Catalog/Application/Sitemap): base64url without padding of {"f": <uuid>|null, "t": <uuid>|null}, the
# products from f inclusive to t exclusive by id, an open end when null (DbalSitemapProductSource::publishedInRange). A key of
# another shape stops the UPDATE with an error (the cast of 'not a chunk key ...' to uuid), so that it never raises everything.
chunk_stock_sql() {
  printf '%s' "WITH keys AS (
  SELECT k, convert_from(decode(rpad(translate(k, '-_', '+/'), (length(k) + 3) / 4 * 4, '='), 'base64'), 'UTF8')::jsonb AS j
  FROM unnest(ARRAY[$(printf '%s' "$chunks" | sed "s/[^,][^,]*/'&'/g")]::text[]) AS k
), checked AS (
  SELECT k, j, CASE WHEN jsonb_typeof(j) <> 'object' THEN false
    ELSE j ? 'f' AND j ? 't' AND j - 'f' - 't' = '{}'::jsonb AND jsonb_typeof(j -> 'f') IN ('null', 'string') AND jsonb_typeof(j -> 't') IN ('null', 'string') END AS valid
  FROM keys
), ranges AS (
  SELECT CASE WHEN valid THEN (j ->> 'f')::uuid ELSE ('not a chunk key ' || k)::uuid END AS f,
    CASE WHEN valid THEN (j ->> 't')::uuid ELSE ('not a chunk key ' || k)::uuid END AS t
  FROM checked
), $(raised_stock_sql 'UPDATE inventory_stock_item s SET physical = s.physical + 100000, version = s.version + 1, updated_at = now()
FROM catalog_product_variant v, ranges r
WHERE v.id = s.variant_id AND s.physical > 0 AND (r.f IS NULL OR v.product_id >= r.f) AND (r.t IS NULL OR v.product_id < r.t)')"
}

# The CTE raised of the variants that the UPDATE of inventory_stock_item in $1 raises by 100 000 (it ends without RETURNING),
# then the UPDATE that raises the first warehouse of each of them (by priority, then code) by as much, in one statement, so
# the warehouses of a variant still hold its physical stock (docs/features/warehouses/spec.md, S1, X4). Its answer is
# UPDATE <n> with n the raised variants: a variant with a physical stock above 0 has a row in a warehouse.
raised_stock_sql() {
  printf '%s' "raised AS ($1
RETURNING s.variant_id)
UPDATE inventory_warehouse_stock w SET physical = w.physical + 100000
FROM (SELECT DISTINCT ON (ws.variant_id) ws.variant_id, ws.warehouse_id FROM inventory_warehouse_stock ws
  JOIN raised r ON r.variant_id = ws.variant_id JOIN inventory_warehouse h ON h.id = ws.warehouse_id
  ORDER BY ws.variant_id, h.priority, h.code) f
WHERE w.variant_id = f.variant_id AND w.warehouse_id = f.warehouse_id"
}
