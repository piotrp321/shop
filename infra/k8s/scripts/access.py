"""Cloudflare Access in front of the panel off and on through the API of Cloudflare (run by scripts/access.sh in the Python
image of tools.sh): python access.py <account id> <host> <0|1>, the API token on the first line of the standard input.

0: adds to the Access application of <host> the policy shop-access-bypass (action Bypass, include Everyone); an existing one
   stays as it is. 1: removes that policy; none is no change. No other policy and nothing else of the application is touched.
Then reads the policies again and prints `access: off` (the policy is there) or `access: on` (it is not).

The precedence of the new policy is one after the last policy of the application: the API wants it unique per application,
and Cloudflare evaluates the Bypass policies before the Allow and Block ones whatever their order.

The token goes only to the header Authorization; no message quotes it. CLOUDFLARE_API_BASE replaces the address of the API
(only the tests set it). Exit codes: 0 done; 1 a failure (no or more than one application of the host, an error of the API,
a policy of that name that is not a Bypass of Everyone), nothing changed unless it says so; 2 bad arguments or no token.
"""

import json
import os
import sys
import urllib.error
import urllib.request

POLICY = "shop-access-bypass"
API = os.environ.get("CLOUDFLARE_API_BASE", "https://api.cloudflare.com/client/v4")


class Failure(Exception):
    pass


def call(token, method, path, body=None):
    where = f"{method} {path.split('?')[0]}"
    data = None if body is None else json.dumps(body).encode()
    request = urllib.request.Request(API + path, data=data, method=method)
    request.add_header("Authorization", "Bearer " + token)
    if data is not None:
        request.add_header("Content-Type", "application/json")
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            answer = json.loads(response.read() or b"{}")
    except urllib.error.HTTPError as error:
        try:
            errors = json.loads(error.read()).get("errors") or []
        except ValueError:
            errors = []
        messages = "; ".join(f"{e.get('code')}: {e.get('message')}" for e in errors if isinstance(e, dict)) or error.reason
        raise Failure(f"{where}: HTTP {error.code} ({messages})") from None
    except (urllib.error.URLError, OSError, ValueError) as error:
        raise Failure(f"{where}: {type(error).__name__}: {getattr(error, 'reason', error)}") from None
    if not isinstance(answer, dict) or not answer.get("success", False):
        raise Failure(f"{where}: the API did not report success")
    return answer


def listing(token, path):
    found, page = [], 1
    while True:
        answer = call(token, "GET", f"{path}?page={page}&per_page=50")
        found += answer.get("result") or []
        if page >= ((answer.get("result_info") or {}).get("total_pages") or 1):
            return found
        page += 1


def hosts(app):
    names = {app.get("domain")} | set(app.get("self_hosted_domains") or [])
    names |= {d.get("uri") for d in app.get("destinations") or [] if isinstance(d, dict)}
    return {n.split("/")[0] for n in names if n}


def ours(policies):
    found = [p for p in policies if p.get("name") == POLICY]
    for policy in found:
        if policy.get("decision") != "bypass" or policy.get("include") != [{"everyone": {}}]:
            raise Failure(f"the policy {POLICY} is there but is not a Bypass of Everyone; nothing changed, check it in Cloudflare")
    return found


def main(argv):
    if len(argv) != 4 or argv[3] not in ("0", "1"):
        print("access: usage: access.py <account id> <host> <0|1>, the token on the standard input", file=sys.stderr)
        return 2
    account, host, on = argv[1], argv[2], argv[3] == "1"
    token = sys.stdin.readline().strip()
    if not token:
        print("access: no token on the standard input", file=sys.stderr)
        return 2
    try:
        apps = [a for a in listing(token, f"/accounts/{account}/access/apps") if host in hosts(a)]
        if len(apps) != 1:
            raise Failure(f"{len(apps)} Access applications of {host} in the account (expected one); nothing changed")
        path = f"/accounts/{account}/access/apps/{apps[0]['id']}/policies"
        policies = listing(token, path)
        present = ours(policies)
        if on and present:
            for policy in present:
                call(token, "DELETE", f"{path}/{policy['id']}")
            print(f"access: removed the policy {POLICY} from the application of {host}")
        elif on:
            print(f"access: no policy {POLICY} in the application of {host}, nothing changed")
        elif present:
            print(f"access: the policy {POLICY} is already in the application of {host}, nothing changed")
        else:
            precedence = max([p.get("precedence") or 0 for p in policies] + [0]) + 1
            call(token, "POST", path, {"name": POLICY, "decision": "bypass", "include": [{"everyone": {}}], "precedence": precedence})
            print(f"access: added the policy {POLICY} (Bypass, Everyone) to the application of {host}")
        print("access: off" if ours(listing(token, path)) else "access: on")
        return 0
    except Failure as failure:
        print(f"access: {failure}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
