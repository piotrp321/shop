vcl 4.1;

# The only cache of the store pages (docs/adr/storefront-framework.md, docs/features/frontend-cache/spec.md), of the public
# catalog reads of the API (docs/features/product-page/spec.md, "Varnish") and of the sitemap files in the Garage bucket
# `sitemaps` (docs/features/seo/spec.md).
# Only additions to the built-in VCL. Tests: infra/varnish/tests/*.vtc (make varnish-test).

import std;
import xkey;

backend api {
    .host = "api";
    .port = "80";
    .first_byte_timeout = 10s;
    .between_bytes_timeout = 5s;
}

# The web endpoint of Garage: it serves the bucket named by the Host header, only a bucket with the website access.
backend garage {
    .host = "garage";
    .port = "3902";
}

# The Next.js server of the store. A page that has not started in 15 s is a failed render (the old copy or 503, F6).
backend store {
    .host = "store";
    .port = "3000";
    .first_byte_timeout = 15s;
    .between_bytes_timeout = 5s;
}

# Senders allowed to PURGE: the private ranges (the subnet of the compose network differs between projects) and
# localhost. The PURGE listener is reachable only inside the cluster (NetworkPolicy); the token is the real check.
acl purgers {
    "127.0.0.0"/8;
    "::1";
    "10.0.0.0"/8;
    "172.16.0.0"/12;
    "192.168.0.0"/16;
}

# The second server of the store, the one of the cart, the checkout and the login (docs/features/overload-protection/spec.md,
# R6): it answers /api/site, so a dead `store` does not leave the checkout without the switches of the deployment. In compose
# without the profile `checkout` the name is an alias of `store`.
backend store_checkout {
    .host = "store-checkout";
    .port = "3000";
    .first_byte_timeout = 15s;
    .between_bytes_timeout = 5s;
}

sub vcl_init {
    # The PURGE token. Without it the VCL does not load, so Varnish does not start.
    if (!std.getenv("VARNISH_PURGE_SECRET") || std.getenv("VARNISH_PURGE_SECRET") == "") {
        return (fail("VARNISH_PURGE_SECRET is not set"));
    }
}

sub vcl_recv {
    # Purges come only on their own listener (`-a purge=:8090`), which takes nothing else: the store traffic of the
    # ingress arrives from private addresses too, so the ACL alone would not keep it out (F12).
    if (local.socket == "purge") {
        if (req.method != "PURGE") {
            return (synth(405, "Method Not Allowed"));
        }
        call purge_recv;
    }
    if (req.method == "PURGE") {
        return (synth(405, "Method Not Allowed"));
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

    # The API, for the server of the store (API_CATALOG_URL); the ingress never sends /api/ here. Only the public
    # catalog reads are cached; anything else goes to the API as it is. The redirect of an old category address
    # (/api/v1/categories/redirect?path=...) is cached by its full URL, 200 and 404 alike. The built-in rules still
    # pass Authorization, Cookie and methods other than GET and HEAD.
    if (req.url ~ "^/api/v1/") {
        set req.backend_hint = api;
        if (req.url !~ "^/api/v1/(products(/[^/?]+(/reviews|/similar)?)?|product-facets|search-suggestions|categories(/redirect)?|product-offers|product-views/[^/?]+)(\?|$)") {
            return (pass);
        }
        call vcl_builtin_recv;
        return (hash);
    }

    # The switches of the deployment for the browser (apps/store/app/api/site/route.ts): the same for every client and
    # constant for a deployment, so one copy serves everyone. Only this exact URL; with a query string, or a method other
    # than GET and HEAD, it goes to the store as it is (the ingress sends only the exact path here). The tag `pages` makes the purge of a deployment remove it.
    if (req.url == "/api/site") {
        set req.backend_hint = store_checkout;
        unset req.http.X-Shop-Page;
        if (req.method != "GET" && req.method != "HEAD") {
            return (pass);
        }
        unset req.http.Cookie;
        unset req.http.Authorization;
        return (hash);
    }

    set req.backend_hint = store;
    call page_recv;
    if (!req.http.X-Shop-Page) {
        return (pass);
    }
    # A stored page is the same for everyone: nothing of the client reaches its render (F3).
    unset req.http.Cookie;
    unset req.http.Authorization;
    unset req.http.X-Forwarded-Host;
    # How stale a page may be: a moment while the store renders the new one in the background (F5), an hour once its
    # render has failed (the restart in vcl_synth, F6).
    if (req.restarts > 0) {
        set req.grace = 1h;
    } elsif (req.http.X-Shop-Page ~ "^(home|search)$") {
        set req.grace = 2s;
    } else {
        set req.grace = 10s;
    }
    return (hash);
}

sub purge_recv {
    # client.ip is the address from the PROXY protocol on the image's PROXY listener, remote.ip the peer of the
    # connection: both must be allowed.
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
    # Everything else is a hard purge (not a soft one): a response fetched right after must not be the old one, and a
    # purged page is never served stale. The number is summed over the tags, so an object with two of them counts twice.
    return (synth(200, "Purged " + xkey.purge(req.http.xkey-purge)));
}

# The kind of a cached store page (F1, F2). X-Shop-Page is set only for a GET or HEAD of a catalog page in its canonical
# spelling, without the navigation of the client (RSC) and with only the parameters of that kind of page; anything else
# goes to the store without the cache. The URL is normalized in place, so the store renders the address that is the key.
sub page_recv {
    unset req.http.X-Shop-Page;
    if (req.method != "GET" && req.method != "HEAD") {
        return;
    }
    # The navigation of the client (RSC payloads, prefetches, server actions) is rendered on every request.
    if (req.http.RSC || req.http.Next-Router-State-Tree || req.http.Next-Router-Prefetch ||
            req.http.Next-Router-Segment-Prefetch || req.http.Next-Action || req.url ~ "[?&]_rsc=") {
        return;
    }
    # The paths of the store (docs/features/storefront-urls/spec.md): a product `/p<public id>-<slug>`, the list of all
    # products `/` and its pages `/<n>`, a category `/<slug>/…` (at most 4 slugs) and its pages, a search
    # `/szukaj/<phrase>` and its pages. A category path never starts with a route of the store (`CategorySlug::RESERVED_AT_ROOT`
    # in the API, the same list here): those pages depend on the session and must keep the cookies. A phrase is cached
    # only in the spelling of encodeURIComponent with upper-case escapes, the one the store links to: any other spelling
    # of the same phrase (lower-case escapes, an escape of a letter, a digit or `-_.!~*'()`) is passed, so it cannot make a
    # second object.
    if (req.url ~ "^/p[1-9][0-9]{0,15}(-[a-z0-9]+)*(\?|$)") {
        set req.http.X-Shop-Page = "product";
    } elsif (req.url ~ "^/([1-9][0-9]{0,8})?(\?|$)") {
        set req.http.X-Shop-Page = "home";
    } elsif (req.url ~ "^/szukaj/([A-Za-z0-9_.!~*'()-]|%[0-9A-F]{2})+(/[1-9][0-9]{0,8})?(\?|$)" &&
            req.url !~ "^/szukaj/[^/?]*%(2[17-9ADE]|3[0-9]|4[1-9A-F]|5[0-9AF]|6[1-9A-F]|7[0-9AE])") {
        # An escape of a character encodeURIComponent leaves as it is (`%62` for `b`) is another spelling: passed.
        set req.http.X-Shop-Page = "search";
    } elsif (req.url ~ "^(/[a-z0-9]+(-[a-z0-9]+)*){1,4}(/[1-9][0-9]{0,8})?(\?|$)" &&
            req.url !~ "^/(api|auth|cart|checkout|dostawa-i-platnosci|konto|kontakt|o-demo|polityka-prywatnosci|regulamin|sitemaps|szukaj|ulubione|zamowienie|zwroty-i-reklamacje)(/|\?|$)") {
        set req.http.X-Shop-Page = "listing";
    } else {
        return;
    }
    if (req.url !~ "\?") {
        return;
    }

    # Parameters the page does not read: the marketing ones, the empty ones (also a name without `=`), and the sort the
    # store takes as the default (listing-query.ts: by name, by relevance on a search).
    set req.url = regsuball(req.url, "(?<=[?&])(utm_[^=&]*|gclid|fbclid|msclkid|gbraid|wbraid|_ga)(=[^&]*)?(&|$)", "");
    set req.url = regsuball(req.url, "(?<=[?&])[^=&]*=?(&|$)", "");
    if (req.http.X-Shop-Page == "search") {
        set req.url = regsuball(req.url, "(?<=[?&])sort=trafnosc(&|$)", "");
    } else {
        set req.url = regsuball(req.url, "(?<=[?&])sort=nazwa(&|$)", "");
    }
    set req.url = regsub(req.url, "[?&]+$", "");
    set req.url = std.querysort(req.url);
    if (req.url !~ "\?") {
        return;
    }

    # The whitelist per kind of page: an unknown parameter, or a repeated one other than `o`, `marka` and `parametr`
    # (the options, the brands and the parameters of the facets), is not cached, so a client cannot make objects with
    # parameters the page ignores (F2, F14). The page and
    # the phrase are in the path, never in the query.
    set req.http.X-Shop-Query = regsub(req.url, "^[^?]*\?", "&");
    if (req.http.X-Shop-Page == "product") {
        unset req.http.X-Shop-Page;
    } elsif (req.http.X-Shop-Query ~ "&(sort|cena-od|cena-do|dostepne|kategoria)=[^&]*&\1=") {
        unset req.http.X-Shop-Page;
    } elsif (req.http.X-Shop-Page == "search") {
        if (regsuball(req.http.X-Shop-Query, "&(o|marka|parametr|sort|cena-od|cena-do|dostepne|kategoria)=[^&]*", "") != "") {
            unset req.http.X-Shop-Page;
        }
    } elsif (regsuball(req.http.X-Shop-Query, "&(o|marka|parametr|sort|cena-od|cena-do|dostepne)=[^&]*", "") != "") {
        unset req.http.X-Shop-Page;
    }
    unset req.http.X-Shop-Query;
}

# The key is the URL alone: the Host of the request is not part of it (Traefik routes only the store host here), so a
# made-up Host cannot multiply the objects (F3).
sub vcl_hash {
    hash_data(req.url);
    return (lookup);
}

# After a failed render (the restart in vcl_synth) a page that is not in the cache is not rendered a second time.
sub vcl_miss {
    if (req.restarts > 0 && req.http.X-Shop-Page) {
        return (synth(503, "Service Unavailable"));
    }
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

    if (bereq.http.X-Shop-Page) {
        call page_backend_response;
    }
    if (bereq.url == "/api/site") {
        call site_backend_response;
    }

    # The identifier belongs to the request that filled the cache (docs/features/hardening/spec.md, D9); a hit must not
    # hand it to another client. The built-in rules run first: whatever they do not cache (a pass, hit-for-miss for
    # private, no-store, Set-Cookie, ttl <= 0, Vary: *) ends with their return (deliver), so that response keeps the
    # identifier of its own request, and only a response that is stored gets to the line below.
    call vcl_builtin_backend_response;
    unset beresp.http.X-Correlation-ID;
    return (deliver);
}

# A store page is stored only as a whole HTML page of an anonymous visitor (F4). The store answers 200 only when every
# read of the catalog succeeded (any degradation ends the render with an error); an empty list is a whole page.
sub page_backend_response {
    if (beresp.status != 200 || beresp.http.Content-Type !~ "^text/html" || beresp.http.Set-Cookie) {
        # A failed render, and any failed refresh of an old copy, is abandoned: the old copy stays in the cache (a
        # finished fetch would replace it), and the client gets the restart of vcl_synth (F6).
        if (bereq.is_bgfetch || beresp.status >= 500) {
            return (abandon);
        }
        # Any other answer (404, a redirect) goes to this client only and leaves nothing in the cache.
        set beresp.ttl = 0s;
        set beresp.grace = 0s;
        set beresp.uncacheable = true;
        return (deliver);
    }
    if (bereq.http.X-Shop-Page ~ "^(home|search)$") {
        set beresp.ttl = 30s;
    } else {
        set beresp.ttl = 24h;
    }
    # The longest a copy may be served after a failed render; while the store renders, req.grace limits it (F5, F6).
    set beresp.grace = 1h;
    # The tags of the purges (F7): every page has `pages` (the deployment) and `catalog` (the category tree of its menu).
    if (bereq.http.X-Shop-Page == "product") {
        set beresp.http.xkey = "pages catalog product-page-" + regsub(bereq.url, "^/p([0-9]+).*$", "\1");
    } elsif (bereq.http.X-Shop-Page == "listing") {
        # Every page of a category, with any filters, has the one tag of its path.
        set beresp.http.xkey = "pages catalog listing-" + regsub(bereq.url, "^/(.*?)(/[0-9]+)?(\?.*)?$", "\1");
    } else {
        set beresp.http.xkey = "pages catalog " + bereq.http.X-Shop-Page;
    }
    # Next.js renders the page for this request only (no-store) and varies it on the headers of the navigation of the
    # client, which never reach a stored page. Varnish keeps the copy gzipped and serves it gzipped or plain.
    unset beresp.http.Cache-Control;
    unset beresp.http.Vary;
    unset beresp.http.X-Correlation-ID;
    set beresp.do_gzip = true;
    return (deliver);
}

# The switches are kept for the 5 minutes the store lets the browser keep them (Cache-Control: public, max-age=300), and
# an hour longer when the store does not answer (the cart and the checkout, which read them in the browser, go on). Any
# answer but a plain 200 is passed to this client only (the answer of the store, also a 5xx); a failed refresh of an old
# copy, an answer or a connection error, keeps the old copy.
sub site_backend_response {
    if (beresp.status != 200 || beresp.http.Set-Cookie) {
        if (bereq.is_bgfetch) {
            return (abandon);
        }
        set beresp.ttl = 0s;
        set beresp.grace = 0s;
        set beresp.uncacheable = true;
        return (deliver);
    }
    set beresp.ttl = 5m;
    set beresp.grace = 1h;
    set beresp.http.xkey = "pages";
    unset beresp.http.Vary;
    set beresp.do_gzip = true;
}

sub vcl_backend_error {
    # Garage not answering during a background fetch keeps the stale copy instead of a synthetic 503; the store not
    # answering is a failed render (page_backend_response).
    if ((bereq.is_bgfetch && (bereq.backend == garage || bereq.url == "/api/site")) || bereq.http.X-Shop-Page) {
        return (abandon);
    }
}

sub vcl_deliver {
    # Tags are for Varnish only.
    unset resp.http.xkey;
    if (req.http.X-Shop-Page) {
        # The browser asks again every time, so a purge or a deployment reaches it at once.
        set resp.http.Cache-Control = "no-cache";
    }
    # STALE: the copy of a page past its TTL that the restart after a failed render served (F6).
    if (req.restarts > 0 && req.http.X-Shop-Page && obj.ttl <= 0s) {
        set resp.http.X-Cache = "STALE";
    } elsif (obj.hits > 0) {
        set resp.http.X-Cache = "HIT";
    } else {
        set resp.http.X-Cache = "MISS";
    }
}

sub vcl_synth {
    # A failed render of a page (an abandoned fetch): the restart takes a copy up to an hour old (vcl_recv); without
    # one vcl_miss answers 503 and the page below goes to the client (F6).
    if (resp.status == 503 && req.http.X-Shop-Page && req.restarts == 0) {
        return (restart);
    }
    if (resp.status == 503 && req.http.X-Shop-Page) {
        set resp.http.Content-Type = "text/html; charset=utf-8";
        set resp.http.Cache-Control = "no-store";
        set resp.http.Retry-After = "30";
        set resp.body = {"<!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex"><title>Sklep chwilowo niedostępny</title></head>
<body><main><h1>Sklep jest chwilowo niedostępny</h1><p>Spróbuj ponownie za chwilę.</p></main></body></html>
"};
        return (deliver);
    }
}
