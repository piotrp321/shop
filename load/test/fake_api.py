#!/usr/bin/env python3
"""An API and a token endpoint of Keycloak for the sample of the writes scenario in load/test/write-sample.sh: a catalog of
PRODUCTS published products of one variant each, served on 0.0.0.0:8080 with a delay of DELAY_MS per request.

  fake_api.py <products> <delay ms> [<path of a request answered 500>]

Product i (p0001 ...): purchasable unless i % 10 == 0; i % 7 == 3 has a reservation, i % 11 == 5 a price of the panel other than
its offer, i % 13 == 6 a variant query beyond the window at its price + 1 grosz. GET /stats answers the number of requests, the
most requests in flight at once and the pages after the first read by variant queries at another price than the offer; every other path is the API of load/lib (admin.js, write-sample.js, restore.js, variant-query.js).
"""
import json
import sys
import threading
import time
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

products = int(sys.argv[1])
delay = int(sys.argv[2]) / 1000
failing = sys.argv[3] if len(sys.argv) > 3 else ''
lock = threading.Lock()
stats = {'requests': 0, 'inFlight': 0, 'maxInFlight': 0, 'otherPricePages': 0}


def pid(i):
    return f'p{i:04d}'


def vid(i):
    return f'v{i:04d}'


def gross(i):
    return 1000 + i


def purchasable(i):
    return i % 10 != 0


def index_of(product_id):
    return int(product_id[1:])


def variant(i):
    return {'variantId': vid(i), 'values': [f'c{i}']}


def offer(i):
    return {'variantId': vid(i), 'gross': gross(i), 'regularGross': gross(i), 'promotion': None, 'purchasable': purchasable(i)}


class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, *args):
        pass

    def answer(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_POST(self):
        length = int(self.headers.get('Content-Length') or 0)
        self.rfile.read(length)
        self.answer(200, {'access_token': 'fake', 'expires_in': 300})

    def do_GET(self):
        url = urllib.parse.urlparse(self.path)
        if url.path == '/stats':
            with lock:
                return self.answer(200, dict(stats))
        with lock:
            stats['requests'] += 1
            stats['inFlight'] += 1
            stats['maxInFlight'] = max(stats['maxInFlight'], stats['inFlight'])
        try:
            time.sleep(delay)
            status, body = (500, {}) if failing and self.path == failing else self.route(url.path, urllib.parse.parse_qs(url.query))
            self.answer(status, body)
        finally:
            with lock:
                stats['inFlight'] -= 1

    def route(self, path, query):
        one = lambda name: query.get(name, [''])[0]
        if path == '/api/v1/admin/me':
            return 200, {'username': 'perf-writes', 'roles': ['admin']}
        if path == '/api/v1/sitemap/product-chunks':
            return 200, {'chunks': [{'key': 'c1'}]}
        if path == '/api/v1/sitemap/products':
            return 200, {'items': [{'slug': pid(i)} for i in range(1, products + 1)]}
        if path.startswith('/api/v1/products/'):
            i = index_of(path.rsplit('/', 1)[1])
            return 200, {'id': pid(i), 'breadcrumb': [{'id': 'cat'}], 'variantAxes': ['Kolor'], 'variants': [variant(i)]}
        if path == '/api/v1/product-offers':
            return 200, {'items': [{'productId': p, 'variants': [offer(index_of(p))]} for p in query.get('productId', [])]}
        if path == '/api/v1/admin/stock' and one('level') == 'out_of_stock':
            return 200, {'items': [{'productId': pid(i)} for i in range(1, products + 1) if not purchasable(i)], 'next': None}
        if path.startswith('/api/v1/admin/products/'):
            i = index_of(path.rsplit('/', 1)[1])
            return 200, {'id': pid(i), 'status': 'published', 'mainCategoryId': 'cat', 'variantAxes': ['Kolor'], 'variants': [variant(i)]}
        if path == '/api/v1/admin/prices':
            i = index_of(one('productId'))
            price = gross(i) + (1 if i % 11 == 5 else 0)
            return 200, {'items': [{'variants': [{'variantId': vid(i), 'price': {'gross': price, 'version': 7, 'vatRateOutdated': False}}]}]}
        if path == '/api/v1/admin/stock':
            i = index_of(one('productId'))
            stock = {'physical': 5 if purchasable(i) else 0, 'reserved': 1 if i % 7 == 3 else 0, 'version': 3}
            return 200, {'items': [{'variants': [{'variantId': vid(i), 'stock': stock}]}]}
        if path == '/api/v1/products':
            i = int(one('option').split(':c', 1)[1])
            price = int(one('priceMin'))
            if i % 13 == 6 and price == gross(i) + 1:
                return 200, {'total': 20000, 'pageCount': 209, 'items': []}
            if price != gross(i) and one('page') != '1':
                with lock:
                    stats['otherPricePages'] += 1
            found = purchasable(i) and price == gross(i)
            # The product is on the second page, so the query reads more than one page.
            if one('page') == '1':
                return 200, {'total': 60, 'pageCount': 2, 'items': [{'id': 'other'}]}
            return 200, {'total': 60, 'pageCount': 2, 'items': [{'id': pid(i)}] if found else []}
        return 404, {}


ThreadingHTTPServer(('0.0.0.0', 8080), Handler).serve_forever()
