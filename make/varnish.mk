.PHONY: varnish-test

TEST_TARGETS += varnish-test

# VCL tests (infra/varnish/tests/*.vtc) with varnishtest from the image of the varnish service; no running stack and
# no network. The backends of default.vcl are api:80, garage:3902, store:3000 and store-checkout:3000: in the test container all are 127.0.0.1, where
# the .vtc servers listen.
varnish-test:
	image="$$(docker compose config --images varnish | grep -m1 '^varnish:')" && \
	docker run --rm --network none --add-host api:127.0.0.1 --add-host garage:127.0.0.1 --add-host store:127.0.0.1 --add-host store-checkout:127.0.0.1 -v "$(CURDIR)/infra/varnish:/etc/varnish:ro" \
		--entrypoint sh "$$image" -c 'varnishtest -j1 -k /etc/varnish/tests/*.vtc'
