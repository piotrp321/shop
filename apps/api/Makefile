.PHONY: shell check audit phpstan deptrac cs-fix cs-check test test-unit init init-test warm-test-cache migrate migration openapi

# Override RUN to run outside Docker Compose, e.g. inside CI.
RUN ?= docker compose exec

shell:
	$(RUN) api sh

check: phpstan deptrac cs-check audit

# Known vulnerabilities of the production dependencies in composer.lock (`composer audit --locked --no-dev` asks
# Packagist for security advisories, so it needs the network): any advisory fails the target, abandoned packages are only
# listed. A failing tool or no network is a failure too, never a clean result. The way out is to update the package; the
# only exception is a `config.audit.ignore` entry in composer.json with the advisory id and the reason.
audit:
	$(RUN) api composer audit --locked --no-dev --abandoned=report
	$(RUN) api vendor/bin/phpunit --testsuite unit --filter ComposerAuditConfigTest

phpstan:
	$(RUN) api vendor/bin/phpstan analyse --memory-limit=1G --no-progress

deptrac:
	$(RUN) api vendor/bin/deptrac analyse --no-progress

cs-check:
	$(RUN) api vendor/bin/php-cs-fixer fix --dry-run --diff --show-progress=none

cs-fix:
	$(RUN) api vendor/bin/php-cs-fixer fix

# Extra PHPUnit arguments for `test` and `test-unit`, e.g. PHPUNIT_ARGS='--filter CartTest' for a focused run.
PHPUNIT_ARGS ?=

# Without `--testsuite` in PHPUNIT_ARGS the suites run one after another, each in its own PHPUnit process: PHPUnit
# keeps every test object (and the data of its data providers) until the run ends, so one process over all ~8000
# tests peaks at about 250 MB, near the memory_limit of the test run (512 MB, phpunit.dist.xml). With `--testsuite` (CI runs one suite per part) the
# arguments go to a single run.
PHPUNIT_SUITES = $(if $(findstring --testsuite,$(PHPUNIT_ARGS)),all,unit integration demo-data demo-data-orders functional)

# The tables the tests of the generator of the demo data (and the tests of the plans of the queries) fill. A test
# rolls its rows back, but the heap keeps the pages they took: after the suites of the generator catalog_product in
# shop_test has tens of thousands of pages with a few live rows, and ANALYZE, which samples at most 30000 pages, then
# estimates the number of rows (the dashboard tests count three products and read four). TRUNCATE gives a table a new,
# empty file, so every suite starts from tables of their real size, on a used database too.
TEST_TABLES = catalog_filterable_parameter, catalog_product_category, catalog_product_variant, catalog_product, catalog_category_redirect, catalog_category, \
	pricing_variant_price, pricing_price_history, pricing_promotion_variant, pricing_promotion, pricing_discount_code_usage, pricing_discount_code, \
	ordering_unpaid_order_claim, ordering_order_notification, ordering_order_note, ordering_return_request_notification, ordering_order_return_notification, ordering_order_access_link_notification, ordering_return_request, ordering_order_return, ordering_order_status_change, ordering_order_details_change, ordering_order_line, ordering_order_delivery_vat, ordering_order, payment_payment, \
	inventory_stock_transfer_line, inventory_stock_transfer, inventory_reservation_line, inventory_reservation, inventory_stock_movement, inventory_warehouse_stock, inventory_stock_item, invoicing_invoice_notification, invoicing_invoice, invoicing_billing_profile, demo_data_verification, \
	backoffice_transfer_audit, backoffice_export, backoffice_import_error, backoffice_import_key, backoffice_import, \
	review_product_review, review_product_rating, customer_address, customer_wishlist_item, backoffice_staff_role, backoffice_staff_access, backoffice_audit_entry

test: init-test warm-test-cache
	$(foreach suite,$(PHPUNIT_SUITES),$(RUN) api bin/console dbal:run-sql --env=test 'TRUNCATE $(TEST_TABLES)' && $(RUN) api vendor/bin/phpunit $(if $(filter all,$(suite)),,--testsuite $(suite)) $(PHPUNIT_ARGS) &&) true

# The quick check of the demo data generator that the standard CI runs (the group demo-data-smoke: one test of each family of
# steps, run after `test` of the same part on the same shop_test, so without init-test). The full suites demo-data and
# demo-data-orders run before a deployment and on demand (.github/workflows/demo-data.yml).
test-demo-smoke:
	$(RUN) api bin/console dbal:run-sql --env=test 'TRUNCATE $(TEST_TABLES)'
	$(RUN) api vendor/bin/phpunit --testsuite demo-data,demo-data-orders --group demo-data-smoke $(PHPUNIT_ARGS)

# Brings the dev database schema up to date and creates the search alias and index if missing (idempotent); `make up` runs
# it once the services are healthy.
init:
	$(RUN) api bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
	$(RUN) api bin/console catalog:search-index:setup
	$(RUN) api bin/console backoffice:transfers:setup

# The same for the tests: shop_test schema, and the disposable test_products index created anew; `test` runs it first.
init-test:
	$(RUN) api bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test
	$(RUN) api bin/console catalog:search-index:setup --recreate --env=test
	$(RUN) api bin/console backoffice:transfers:setup --env=test

# Compiles the containers of the kernels that the tests boot, so that PHPUnit only loads them. A container compiled
# inside the test process stays in its memory (about 50 MB of loaded classes and definitions each) and, late in a long
# run that already holds the memory of thousands of tests, exceeds memory_limit: `make test` then failed after
# `var/cache/test*` was removed. PHPUnit runs with APP_DEBUG=0 (phpunit.dist.xml), so `test` and `test_messaging` are
# warmed without debug; `test_oidc` is booted with debug by the tests (`'debug' => true`), which is the console default.
# `test_redis_pool` is built by a test kernel class and is compiled by its own (early) tests; it is removed here. Without
# debug a compiled container is never checked against config/ (cache:warmup keeps it as it is), so `test` and
# `test_messaging` are compiled anew: after a change of branch or a rebase the tests would otherwise run the handlers
# and routing of the old code.
warm-test-cache:
	$(RUN) api rm -rf var/cache/test_redis_pool
	$(RUN) api env APP_DEBUG=0 bin/console cache:clear --env=test
	$(RUN) api env APP_DEBUG=0 bin/console cache:clear --env=test_messaging
	$(RUN) api env APP_DEBUG=1 bin/console cache:warmup --env=test_oidc

test-unit:
	$(RUN) api vendor/bin/phpunit --testsuite unit $(PHPUNIT_ARGS)

migrate:
	$(RUN) api bin/console doctrine:migrations:migrate --no-interaction

migration:
	$(RUN) api bin/console doctrine:migrations:diff

# Exports the OpenAPI documents: `default` (store) to openapi.json, `admin` (panel) to openapi-admin.json.
# Both are dumped to temporary files and validated first; only when both are good are the targets written, so a
# failing dump never leaves a truncated or empty target, and never changes one while the other fails. The target
# fails if either dump fails or is not valid JSON.
# The targets are overwritten in place (cat, not mv): their inode stays, so a file bind-mounted into a container
# (the store reads openapi.json that way) keeps seeing the current content.
openapi:
	$(RUN) api sh -c ' \
		trap "rm -f openapi.json.tmp openapi-admin.json.tmp" EXIT; \
		dump() { \
			bin/console nelmio:apidoc:dump --area="$$1" --no-interaction > "$$2.tmp" \
				&& php -r "json_decode(file_get_contents(\$$argv[1]), false, 512, JSON_THROW_ON_ERROR);" "$$2.tmp"; \
		}; \
		dump default openapi.json && dump admin openapi-admin.json \
			&& cat openapi.json.tmp > openapi.json && cat openapi-admin.json.tmp > openapi-admin.json'
