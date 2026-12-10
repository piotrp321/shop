.PHONY: store-dynamic-routes store-checks

CI_AFTER_E2E += store-dynamic-routes

# The production build must not prerender /robots.txt, /sitemap.xml and the /sitemaps/ routes. Needs the running stack
# with STORE_MODE=production; CI passes RUN="docker compose exec -T".
store-dynamic-routes:
	$(MAKE) -C apps/store check-dynamic-routes RUN="$(RUN)"

# The checks of the store that the standard CI does not run (.github/workflows/store-checks.yml: in the full CI and on
# demand): the Lighthouse measurement (e2e.mk). Needs the seeded stack with STORE_MODE=production; CI passes
# RUN="docker compose exec -T".
store-checks: lighthouse
