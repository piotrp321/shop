.PHONY: ash-mcp-test

TEST_TARGETS += ash-mcp-test

# The MCP layer of the server ash-metrics (tools/ash-mcp, docs/features/ash-mcp/spec.md) with the official SDK in its
# image: tools, read-only annotations, calls in memory and one session over stdio. The metrics themselves are tested on
# the host by .github/scripts/script-tests.sh (tools/ash-mcp/test_metrics.py). No network in the test container.
ash-mcp-test:
	docker build -q -t shop-ash-mcp:test tools/ash-mcp >/dev/null
	docker run --rm --network none --read-only --cap-drop ALL --security-opt no-new-privileges --tmpfs /tmp \
		--entrypoint python shop-ash-mcp:test -E -s -m unittest -v check_server
