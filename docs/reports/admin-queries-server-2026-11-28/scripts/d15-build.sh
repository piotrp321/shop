#!/bin/sh
# D15: two temporary indexes from the public alias (read only), one after the other, with the time and the ES load sampled.
set -u
# Run from the worktree of the stack: d15-build.sh OUT_DIR. The temporary indexes d15-wc and d15-ng are dropped by hand afterwards.
out="$1"
es() { docker compose exec -T elasticsearch curl -s -m 0 -H 'Content-Type: application/json' -X "$1" "localhost:9200$2" ${3:+-d "$3"}; echo; }
es DELETE /d15-micro > /dev/null
settings='"number_of_shards":1,"number_of_replicas":0,"refresh_interval":"5s","analysis":{"tokenizer":{"ng23":{"type":"ngram","min_gram":2,"max_gram":3,"token_chars":[]}},"analyzer":{"ng":{"type":"custom","tokenizer":"ng23","filter":["lowercase"]}},"normalizer":{"lc":{"type":"custom","filter":["lowercase"]},"sort_normalizer":{"type":"custom","filter":["lowercase","asciifolding"]}}}'
base='"id":{"type":"keyword"},"status":{"type":"keyword"},"category_ancestor_ids":{"type":"keyword"},"version":{"type":"long"}'
es PUT /d15-wc "{\"settings\":{$settings},\"mappings\":{\"dynamic\":\"strict\",\"properties\":{$base,\"name\":{\"type\":\"keyword\",\"index\":false,\"doc_values\":false,\"fields\":{\"sort\":{\"type\":\"keyword\",\"normalizer\":\"sort_normalizer\"},\"lc\":{\"type\":\"keyword\",\"normalizer\":\"lc\"}}},\"name_lower\":{\"type\":\"wildcard\"}}}}"
es PUT /d15-ng "{\"settings\":{$settings},\"mappings\":{\"dynamic\":\"strict\",\"properties\":{$base,\"name\":{\"type\":\"keyword\",\"index\":false,\"doc_values\":false,\"fields\":{\"sort\":{\"type\":\"keyword\",\"normalizer\":\"sort_normalizer\"},\"ng\":{\"type\":\"text\",\"analyzer\":\"ng\",\"norms\":false}}}}}}"
for index in d15-wc d15-ng; do
  rm -f "$out/$index.stop"
  ( while [ ! -e "$out/$index.stop" ]; do date +%s; docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' perf-server-elasticsearch-1; sleep 5; done ) > "$out/$index-samples.txt" 2>&1 &
  script='"script":{"source":"ctx._source.name_lower = ctx._source.name.toLowerCase()"},'
  [ "$index" = d15-ng ] && script=''
  start=$(date +%s)
  es POST "/_reindex?wait_for_completion=true&refresh=true" "{\"source\":{\"index\":\"products\",\"size\":2000,\"_source\":[\"id\",\"name\",\"status\",\"category_ancestor_ids\",\"version\"]},$script\"dest\":{\"index\":\"$index\"}}" > "$out/$index-reindex.json"
  end=$(date +%s)
  touch "$out/$index.stop"; sleep 6
  echo "$index seconds $((end - start))" >> "$out/build.txt"
  es GET "/_cat/indices/$index?h=index,docs.count,store.size,pri.store.size&bytes=mb" >> "$out/build.txt"
done
for index in d15-wc d15-ng; do
  es POST "/$index/_disk_usage?run_expensive_tasks=true" > "$out/$index-disk-usage.json"
  es GET "/_cat/indices/$index?h=index,docs.count,store.size,pri.store.size&bytes=mb" >> "$out/build.txt"
done
echo built >> "$out/build.txt"
