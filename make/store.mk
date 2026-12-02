.PHONY: store-dynamic-routes store-isr-memory-cache store-checks

CI_AFTER_E2E += store-dynamic-routes

# The production build must not prerender /robots.txt, /sitemap.xml and the /sitemaps/ routes. Needs the running stack
# with STORE_MODE=production; CI passes RUN="docker compose exec -T".
store-dynamic-routes:
	$(MAKE) -C apps/store check-dynamic-routes RUN="$(RUN)"

# The ISR cache of the production build stays in the memory of the cache Redis within its maxmemory: no cache file on disk,
# an old entry is evicted after the overflow. Needs the seeded stack with STORE_MODE=production; CI passes RUN="docker compose exec -T".
store-isr-memory-cache:
	$(MAKE) -C apps/store check-isr-memory-cache RUN="$(RUN)"

# The checks of the store that the standard CI does not run (.github/workflows/store-checks.yml: before a deployment and on
# demand): the Lighthouse measurement (e2e.mk) and the ISR cache in the cache Redis. Both run, also after one failed. Needs the seeded
# stack with STORE_MODE=production; CI passes RUN="docker compose exec -T".
store-checks:
	+@failed=""; for t in lighthouse store-isr-memory-cache; do $(MAKE) $$t || failed="$$failed $$t"; done; \
	if [ -n "$$failed" ]; then echo "store-checks: failed:$$failed" >&2; exit 1; fi
