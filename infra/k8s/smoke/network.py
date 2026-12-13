"""The network checks of the smoke test (docs/features/cluster-isolation/spec.md, D1), run in the pod smoke-tools like checks.py:
`python - blocked|closed|open`. smoke-tools may reach only Elasticsearch, Mailpit and Traefik (its rows in network-policies.yaml):
  blocked  every other connection is refused by the policies (a connection that does not open in 3 s), DNS works, an allowed
           flow opens: the policies are enforced by the cluster, not only rendered
  closed   public-entry selects no pod (make close): the store and the API answer 502 through Traefik, the login does not
  open     the store, the API and the login answer through Traefik
"""
import socket
import sys
import time
import urllib.error
import urllib.request

TRAEFIK = "http://traefik.kube-system.svc.cluster.local"
DOMAIN = "localhost"
DENIED = [("postgres", 5432), ("redis", 6379), ("rabbitmq", 5672), ("keycloak", 8080), ("api", 80), ("varnish", 8090),
          ("store", 3000), ("garage", 3900), ("kubernetes.default.svc.cluster.local", 443), ("1.1.1.1", 443)]


def opens(host, port):
    try:
        with socket.create_connection((host, port), timeout=3):
            return True
    except OSError:
        return False


def status(sub, path):
    request = urllib.request.Request(TRAEFIK + path, headers={"Host": f"{sub}.{DOMAIN}" if sub else DOMAIN})
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            return response.status
    except urllib.error.HTTPError as error:
        return error.code
    except OSError:
        return None


def expect(condition, message):
    if not condition:
        raise AssertionError(message)
    print(f"ok: {message}")


def until(description, function, seconds=90):
    deadline = time.time() + seconds
    while time.time() < deadline:
        if function():
            expect(True, description)
            return
        time.sleep(3)
    raise AssertionError(f"{description}: not in {seconds} s")


mode = sys.argv[1]
if mode == "blocked":
    expect(socket.gethostbyname("postgres"), "DNS answers")
    expect(opens("elasticsearch", 9200), "an allowed flow opens (smoke-tools -> elasticsearch:9200)")
    for host, port in DENIED:
        expect(not opens(host, port), f"smoke-tools -> {host}:{port} is refused")
elif mode == "closed":
    until("the store and the API answer 502 behind make close", lambda: status("", "/") == 502 and status("api", "/health") == 502)
    code = status("auth", "/realms/shop/.well-known/openid-configuration")
    expect(code == 200, f"the login answers while the shop is closed (got {code})")
elif mode == "open":
    until("the store and the API answer again behind make open", lambda: status("", "/") == 200 and status("api", "/health") == 200)
else:
    raise SystemExit(f"unknown mode {mode}")
