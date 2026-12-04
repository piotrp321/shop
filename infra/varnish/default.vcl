vcl 4.1;

# Cache in front of the public catalog reads of the API (docs/features/product-page/spec.md, "Varnish") and of the
# sitemap files in the Garage bucket `sitemaps` (docs/features/seo/spec.md).
# Only additions to the built-in VCL; every subroutine below falls through to it unless it returns.
# Tests: infra/varnish/tests/*.vtc (make varnish-test).

import std;
import xkey;

backend api {
    .host = "api";
    .port = "80";
}

# The web endpoint of Garage: it serves the bucket named by the Host header, only a bucket with the website access.
backend garage {
    .host = "garage";
    .port = "3902";
}

# Senders allowed to PURGE: the private ranges (the subnet of the compose network differs between projects) and
# localhost. Inside the compose network it admits every service; the token is the real check.
acl purgers {
    "127.0.0.0"/8;
    "::1";
    "10.0.0.0"/8;
    "172.16.0.0"/12;
    "192.168.0.0"/16;
}

sub vcl_init {
    # The PURGE token. Without it the VCL does not load, so Varnish does not start.
    if (!std.getenv("VARNISH_PURGE_SECRET") || std.getenv("VARNISH_PURGE_SECRET") == "") {
        return (fail("VARNISH_PURGE_SECRET is not set"));
    }
}

sub vcl_recv {
    if (req.method == "PURGE") {
        # Never reaches the API. client.ip is the address from the PROXY protocol on the image's PROXY listener,
        # remote.ip the peer of the connection: both must be allowed.
        if (client.ip !~ purgers || remote.ip !~ purgers) {
            return (synth(403, "Forbidden"));
        }
        if (!req.http.X-Purge-Token || req.http.X-Purge-Token != std.getenv("VARNISH_PURGE_SECRET")) {
            return (synth(403, "Forbidden"));
        }
        if (!req.http.xkey-purge || req.http.xkey-purge == "") {
            return (synth(400, "Missing xkey-purge"));
        }
        # The sitemap alone is purged softly: its files expire but stay in grace, so while Garage does not answer the
        # previous copy is served, and the first request after a run gets it once while the new file is fetched.
        if (req.http.xkey-purge == "sitemap") {
            return (synth(200, "Purged " + xkey.softpurge("sitemap")));
        }
        # Everything else is a hard purge (not a soft one): a page regenerated right after must not get the old
        # response. The number is summed over the tags, so an object with two of them counts twice.
        return (synth(200, "Purged " + xkey.purge(req.http.xkey-purge)));
    }

    # The sitemap: files of the bucket `sitemaps` under their own paths, one object per path whatever the store host,
    # query string, cookies or credentials of the request.
    if (req.url ~ "^/(sitemap\.xml|sitemaps/)") {
        if (req.method != "GET" && req.method != "HEAD") {
            return (synth(405, "Method Not Allowed"));
        }
        set req.url = regsub(req.url, "\?.*$", "");
        set req.http.Host = "sitemaps";
        unset req.http.Cookie;
        unset req.http.Authorization;
        set req.backend_hint = garage;
        return (hash);
    }

    # Only the public catalog reads are cached; anything else goes to the API as it is. The redirect of an old category
    # address (/api/v1/categories/redirect?path=...) is cached by its full URL, 200 and 404 alike.
    if (req.url !~ "^/api/v1/(products(/[^/?]+)?|categories(/redirect)?|product-offers)(\?|$)") {
        return (pass);
    }

    # No return here: the built-in VCL still passes Authorization, Cookie and methods other than GET and HEAD.
}

sub vcl_backend_response {
    # A sitemap file is kept for an hour under the tag the generator purges after every run; a stale copy is served
    # while Garage does not answer. A missing file is kept for a few seconds only and never by the client.
    if (bereq.backend == garage) {
        if (beresp.status >= 500 && bereq.is_bgfetch) {
            return (abandon);
        }
        unset beresp.http.Set-Cookie;
        if (beresp.status == 200) {
            set beresp.ttl = 1h;
            set beresp.grace = 24h;
            set beresp.http.xkey = "sitemap";
        } else {
            set beresp.ttl = 10s;
            set beresp.grace = 0s;
            set beresp.http.Cache-Control = "no-store";
        }
        return (deliver);
    }

    # The identifier belongs to the request that filled the cache (docs/features/hardening/spec.md, D9); a hit must not
    # hand it to another client. The built-in rules run first: whatever they do not cache (a pass, hit-for-miss for
    # private, no-store, Set-Cookie, ttl <= 0, Vary: *) ends with their return (deliver), so that response keeps the
    # identifier of its own request, and only a response that is stored gets to the line below.
    call vcl_builtin_backend_response;
    unset beresp.http.X-Correlation-ID;
    return (deliver);
}

# Garage not answering during a background fetch of a sitemap file keeps the stale copy instead of a synthetic 503.
sub vcl_backend_error {
    if (bereq.backend == garage && bereq.is_bgfetch) {
        return (abandon);
    }
}

sub vcl_deliver {
    # Tags are for Varnish only.
    unset resp.http.xkey;
    if (obj.hits > 0) {
        set resp.http.X-Cache = "HIT";
    } else {
        set resp.http.X-Cache = "MISS";
    }
}
