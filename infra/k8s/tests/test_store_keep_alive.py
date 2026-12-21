"""PERF: the Node.js servers of the store (`store`, `store-checkout`) keep an idle connection longer than their clients do.

The default of Node (5 s) made a client that reuses a connection after a pause send a request, a POST of the cart too,
on a connection that the server closed at that moment (`EOF`, `connection reset by peer`).
"""

import re
import unittest

from support import REPO, containers, env_of, logical, of_kind

# The idle time of the clients: Traefik toward its backends and Go clients (k6) 90 s (`idleConnTimeout` of the default
# transport), Varnish `backend_idle_timeout` 60 s (no `-p` in templates/varnish.yaml changes the default).
CLIENT_IDLE_MS = {"Traefik and k6": 90_000, "Varnish": 60_000}


def chart_value(case, workload):
    deployment = next(d for d in of_kind(case, "Deployment") if logical(d) == workload)
    return int(env_of(containers(deployment)[0])["KEEP_ALIVE_TIMEOUT"])


def compose_value():
    text = (REPO / "infra/docker-compose.yml").read_text()
    return int(re.search(r'^      KEEP_ALIVE_TIMEOUT: "(\d+)"$', text, re.M).group(1))


class StoreKeepAliveTest(unittest.TestCase):
    def test_both_servers_keep_an_idle_connection_longer_than_every_client(self):
        for case in ("prod", "ci"):
            for workload in ("store", "store-checkout"):
                value = chart_value(case, workload)
                for client, idle in CLIENT_IDLE_MS.items():
                    self.assertGreater(value, idle, f"{case}/{workload} vs {client}")

    def test_compose_has_the_value_of_the_chart(self):
        self.assertEqual(chart_value("prod", "store"), compose_value())

    def test_compose_passes_it_to_next_start(self):
        """`next start` takes no variable, only --keepAliveTimeout; the standalone `server.js` of the image reads the variable."""
        text = (REPO / "infra/docker-compose.yml").read_text()
        self.assertEqual(2, text.count('npm run start -- -H 0.0.0.0 --keepAliveTimeout "$$KEEP_ALIVE_TIMEOUT"'))


if __name__ == "__main__":
    unittest.main()
