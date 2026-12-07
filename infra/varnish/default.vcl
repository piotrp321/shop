vcl 4.1;

# Cache in front of the public catalog reads of the API (docs/features/product-page/spec.md, "Varnish"), of the
# sitemap files in the Garage bucket `sitemaps` (docs/features/seo/spec.md) and of the HTML of the catalog pages of the
# store (docs/features/frontend-cache/spec.md): every other path goes to the store without the cache.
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

# The store: one backend per replica and `sub store_backend` that picks one (store-backends.vcl: one replica; store-2.vcl, store-4.vcl
# mounted as store-backends.vcl by VARNISH_STORE_BACKENDS in compose; benchmark of docs/features/frontend-cache/spec.md).
# A fetch never takes longer than the second purge of an invalidation waits (STOREFRONT_SECOND_PURGE_DELAY_MS of the
# API, 30 s) minus the age of a listing ISR entry (6 s): "Świeżość" of the spec.
include "./store-backends.vcl";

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
    call store_init;
    # The PURGE token. Without it the VCL does not load, so Varnish does not start.
    if (!std.getenv("VARNISH_PURGE_SECRET") || std.getenv("VARNISH_PURGE_SECRET") == "") {
        return (fail("VARNISH_PURGE_SECRET is not set"));
    }
}

sub vcl_recv {
    # Set only for the store below, so a client cannot send a response of the API through the rules of the store.
    unset req.http.X-Store;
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

    if (req.url !~ "^/api/v1/") {
        call store_recv;
    }

    # Only the public catalog reads are cached; anything else goes to the API as it is. The redirect of an old category
    # address (/api/v1/categories/redirect?path=...) is cached by its full URL, 200 and 404 alike.
    if (req.url !~ "^/api/v1/(products(/[^/?]+)?|categories(/redirect)?|product-offers)(\?|$)") {
        return (pass);
    }

    # No return here: the built-in VCL still passes Authorization, Cookie and methods other than GET and HEAD.
}

# The catalog pages of the store (F1–F3 of docs/features/frontend-cache/spec.md). X-Page is the kind of the page, set
# here only; anything else and every RSC request of the client router goes to the store as it is.
sub store_recv {
    unset req.http.X-Page;
    set req.http.X-Store = "1";
    call store_backend;
    if (req.method != "GET" && req.method != "HEAD") {
        return (pass);
    }
    # Variant E: Varnish only balances the replicas, no HTML of the store is kept.
    if (std.getenv("VARNISH_STORE_HTML_CACHE") == "off") {
        return (pass);
    }
    if (req.http.RSC || req.http.Next-Router-Prefetch || req.http.Next-Router-State-Tree || req.http.Next-Router-Segment-Prefetch || req.url ~ "[?&]_rsc=") {
        return (pass);
    }
    if (req.url ~ "^/p/[a-z0-9]+(-[a-z0-9]+)*(\?|$)") {
        # The product page reads no parameter.
        set req.http.X-Page = "product";
        set req.url = regsub(req.url, "\?.*$", "");
    } else if (req.url ~ "^/c/[^?]+") {
        set req.http.X-Page = "category";
    } else if (req.url ~ "^/szukaj(\?|$)") {
        set req.http.X-Page = "search";
    } else if (req.url ~ "^/(\?|$)") {
        set req.http.X-Page = "home";
    } else {
        return (pass);
    }
    if (req.url ~ "\?") {
        # Marketing parameters and the first page are dropped, the rest sorted by name.
        set req.url = regsuball(req.url, "([?&])(utm_[a-z_]+|gclid|fbclid|msclkid|_ga)=[^&]*", "\1");
        set req.url = regsuball(req.url, "([?&])page=1(&|$)", "\1");
        set req.url = regsuball(req.url, "&+", "&");
        set req.url = regsub(req.url, "\?&", "?");
        set req.url = regsub(req.url, "[?&]$", "");
        set req.url = std.querysort(req.url);
    }
    # A parameter the page does not read: rendered on the request as before (LIST_PARAMS and SEARCH_PARAMS of
    # apps/store/src/catalog/listing-cache.ts).
    if (req.url ~ "\?") {
        if (req.http.X-Page == "search") {
            if (regsuball(regsub(req.url, "^[^?]*\?", "&"), "&(o|sort|cena-od|cena-do|dostepne|page|q|kategoria)=[^&]*", "") != "") {
                return (pass);
            }
        } else if (regsuball(regsub(req.url, "^[^?]*\?", "&"), "&(o|sort|cena-od|cena-do|dostepne|page)=[^&]*", "") != "") {
            return (pass);
        }
    }
    # The pages read neither (the listings are force-static), so they never split or poison an object.
    unset req.http.Cookie;
    unset req.http.Authorization;
    return (hash);
}

# A catalog page does not depend on the host (its addresses come from STORE_URL), so the host the client sends is not
# in the key: an arbitrary Host header cannot multiply the objects.
sub vcl_hash {
    if (req.http.X-Page) {
        hash_data(req.url);
        return (lookup);
    }
}

sub vcl_backend_response {
    # The HTML of a catalog page is kept only when it is a whole page of the ISR cache: 200, text/html, no cookie, and
    # x-nextjs-cache HIT or MISS (an entry or a render that the ISR cache stored); STALE, a dynamic render (no header:
    # an error page, or a render whose error is in the body) and anything else go through once (F1, F12).
    if (bereq.http.X-Store) {
        if (bereq.uncacheable) {
            return (deliver);
        }
        if (beresp.status != 200 || beresp.http.Set-Cookie || beresp.http.x-nextjs-cache !~ "^(HIT|MISS)$" || beresp.http.Content-Type !~ "^text/html") {
            set beresp.uncacheable = true;
            set beresp.ttl = 1s;
            return (deliver);
        }
        set beresp.http.xkey = "catalog";
        if (bereq.http.X-Page == "product") {
            set beresp.http.xkey = beresp.http.xkey + " product-slug-" + regsub(bereq.url, "^/p/([^/?]+).*$", "\1");
            set beresp.ttl = 24h;
            set beresp.grace = 10s;
        } else if (bereq.http.X-Page == "category") {
            # Without the tag of its category nothing but `catalog` would drop it: not kept.
            if (beresp.http.x-store-xkey !~ "^category-[0-9a-f-]{36}$") {
                set beresp.uncacheable = true;
                set beresp.ttl = 1s;
                return (deliver);
            }
            set beresp.http.xkey = beresp.http.xkey + " " + beresp.http.x-store-xkey;
            set beresp.ttl = 24h;
            set beresp.grace = 10s;
        } else {
            set beresp.http.xkey = beresp.http.xkey + " " + bereq.http.X-Page;
            set beresp.ttl = 30s;
            set beresp.grace = 2s;
        }
        # Only a non-RSC request gets here, so the object has one variant.
        unset beresp.http.Vary;
        unset beresp.http.x-store-xkey;
        return (deliver);
    }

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
    unset resp.http.x-store-xkey;
    # A catalog page is fresh only until its next purge: the browser and a CDN ask again.
    if (req.http.X-Page) {
        set resp.http.Cache-Control = "no-cache";
    }
    if (obj.hits > 0) {
        set resp.http.X-Cache = "HIT";
    } else {
        set resp.http.X-Cache = "MISS";
    }
}
