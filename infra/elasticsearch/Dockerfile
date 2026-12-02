# Elasticsearch with the Polish analysis plugin (stemmer `polish_stem`) used by the product search index. Compose
# builds this image and so does the deployment (ghcr.io/piotrp321/shop/elasticsearch): the plugin is installed here,
# at build time, never when a container starts. The base is pinned by the digest of its multi-arch index; the plugin
# installed by elasticsearch-plugin always has the version of this Elasticsearch.
FROM docker.elastic.co/elasticsearch/elasticsearch:9.4.10@sha256:401a04e427e2e12465fd2f2ef9cd0f75f42418a9455ad5214602d7b66f187a0c
RUN elasticsearch-plugin install --batch analysis-stempel
