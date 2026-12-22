# MCP server ash-metrics (docs/features/ash-mcp/spec.md). Dependencies from requirements.txt, every one pinned with
# its hashes (pip-compile --generate-hashes from requirements.in), installed without resolving anything else.
# Pinned: Python 3.13.18 slim, by the digest of the multi-arch index of the tag
#   (docker buildx imagetools inspect python:3.13.18-slim --format '{{.Manifest.Digest}}')
FROM python:3.13.18-slim@sha256:608ead88b4be5e5f73e861b3fc7cc07076c9565a907051140a252e4d7be36534

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 PIP_DISABLE_PIP_VERSION_CHECK=1 PIP_NO_CACHE_DIR=1
WORKDIR /app
COPY requirements.txt .
RUN pip install --require-hashes --no-deps -r requirements.txt
COPY metrics.py server.py check_server.py test_metrics.py ./
USER nobody
ENTRYPOINT ["python", "-E", "-s", "server.py"]
