"""Tests of metrics.py on session files written to a temporary directory; the valuation against a local HTTP stub of
the Prometheus API. Standard library only (run by .github/scripts/script-tests.sh)."""
import datetime
import http.server
import json
import os
import tempfile
import threading
import unittest
import urllib.parse

import metrics


def write_session(directory, session_id, epic='staff-rbac', version='ash-v2.5', project='shop',
                  first='2026-12-15T08:00:00Z', last='2026-12-15T10:00:00Z', active=3600, compactions=0,
                  tokens=None, ash=True):
    document = {'session_id': session_id, 'epic': epic, 'transcript': {
        'first': first, 'last': last, 'active_seconds': active, 'branch': 'epic/' + epic if epic else None,
        'compactions': compactions, 'parent': None, 'messages': 10,
        'tokens': tokens if tokens is not None else {
            'claude-opus-5-5': {'main': {'input': 1, 'output': 300, 'cache_read': 1000, 'cache_write': 100}},
            'claude-sonnet-5-5': {'subagent': {'input': 1, 'output': 100, 'cache_read': 500, 'cache_write': 50}}}}}
    if ash:
        document['ash'] = {'project': project, 'version': version} if project else None
    with open(os.path.join(directory, session_id + '.json'), 'w', encoding='utf-8') as stream:
        json.dump(document, stream)


class LoadTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()

    def test_only_sessions_of_the_project_count_and_the_rest_is_counted(self):
        write_session(self.dir, 's1')
        write_session(self.dir, 's2', project='other')
        write_session(self.dir, 's3', project=None)          # "ash": null: a session of another project
        write_session(self.dir, 's4', ash=False)             # no ash block: git could not tell
        with open(os.path.join(self.dir, 'broken.json'), 'w') as stream:
            stream.write('{not json')
        write_session(self.dir, 's5', first='yesterday')     # malformed time
        with open(os.path.join(self.dir, '.s6.tmp'), 'w') as stream:   # a file being written by telemetry.py
            stream.write('{}')

        sessions, stats = metrics.load_sessions(self.dir)

        self.assertEqual([session['session_id'] for session in sessions], ['s1'])
        self.assertEqual(stats, {'files': 6, 'other_project': 2, 'no_ash_block': 1, 'unreadable': 2})

    def test_malformed_token_counts_become_zero(self):
        write_session(self.dir, 's1', tokens={'m': {'main': {'input': -5, 'output': 'x', 'cache_read': True}},
                                              'n': 'garbage'})
        sessions, _ = metrics.load_sessions(self.dir)
        self.assertEqual(sessions[0]['tokens'], {'m': {'main': {'input': 0, 'output': 0, 'cache_read': 0,
                                                                'cache_write': 0}}})


class EpicsTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        write_session(self.dir, 'a1', epic='alpha', version='ash-v2.4', first='2026-12-10T08:00:00Z',
                      last='2026-12-10T09:00:00Z', active=1800, compactions=1)
        write_session(self.dir, 'a2', epic='alpha', version='ash-v2.5', first='2026-12-11T08:00:00Z',
                      last='2026-12-11T12:00:00Z', active=7200)
        write_session(self.dir, 'b1', epic='beta', version='ash-v2.5', first='2026-12-20T08:00:00Z',
                      last='2026-12-20T09:00:00Z', active=3600)
        write_session(self.dir, 'n1', epic=None)
        self.sessions, _ = metrics.load_sessions(self.dir)

    def test_list_sums_an_epic_over_its_sessions_newest_epic_first(self):
        result = metrics.list_epics(self.sessions)

        self.assertEqual([row['epic'] for row in result['epics']], ['beta', 'alpha'])
        alpha = result['epics'][1]
        self.assertEqual((alpha['sessions'], alpha['first'], alpha['last']),
                         (2, '2026-12-10T08:00:00Z', '2026-12-11T12:00:00Z'))
        self.assertEqual(alpha['lead_time_hours'], 28.0)
        self.assertEqual(alpha['active_hours'], 2.5)
        self.assertEqual(alpha['compactions'], 1)
        self.assertEqual(alpha['tokens'], {'input': 4, 'output': 800, 'cache_read': 3000, 'cache_write': 300})
        self.assertEqual(alpha['subagent_output_share'], 0.25)
        self.assertEqual(alpha['ash_versions'], ['ash-v2.4', 'ash-v2.5'])
        self.assertEqual(result['sessions_without_epic'], 1)

    def test_filters_and_limit(self):
        self.assertEqual([row['epic'] for row in metrics.list_epics(self.sessions, ash_version='ash-v2.4')['epics']],
                         ['alpha'])
        self.assertEqual([row['epic'] for row in metrics.list_epics(self.sessions, since='2026-12-12')['epics']],
                         ['beta'])
        limited = metrics.list_epics(self.sessions, limit=1)
        self.assertEqual((len(limited['epics']), limited['matching']), (1, 2))
        for bad in (0, 201):
            with self.assertRaises(ValueError):
                metrics.list_epics(self.sessions, limit=bad)
        with self.assertRaises(ValueError):
            metrics.list_epics(self.sessions, since='last week')

    def test_epic_metrics_splits_tokens_by_model_and_source_and_lists_sessions(self):
        result = metrics.epic_metrics(self.sessions, 'alpha')

        self.assertEqual(result['tokens_by_model']['claude-sonnet-5-5'],
                         {'subagent': {'input': 2, 'output': 200, 'cache_read': 1000, 'cache_write': 100}})
        self.assertEqual([row['session_id'] for row in result['sessions_detail']], ['a1', 'a2'])
        self.assertEqual(result['sessions_detail'][0]['output_tokens'], 400)
        self.assertNotIn('cost_usd', result)

    def test_unknown_epic_is_an_error(self):
        with self.assertRaises(metrics.EpicNotFound):
            metrics.epic_metrics(self.sessions, 'gamma')

    def test_versions_take_an_epic_by_its_first_session(self):
        result = metrics.compare_ash_versions(self.sessions)

        self.assertEqual([(row['ash_version'], row['epics']) for row in result['versions']],
                         [('ash-v2.4', 1), ('ash-v2.5', 1)])
        self.assertEqual(result['versions'][0]['median_active_hours'], 2.5)
        self.assertEqual(result['versions'][1]['median_output_tokens'], 400)
        self.assertEqual(result['versions'][1]['subagent_output_share'], 0.25)

    def test_versions_sort_numerically(self):
        self.assertEqual(sorted(['ash-v2.10', 'ash-v2.9', 'ash-v1.2'], key=metrics._version_key),
                         ['ash-v1.2', 'ash-v2.9', 'ash-v2.10'])


class PrometheusStub(http.server.BaseHTTPRequestHandler):
    reply = None
    queries = []

    def do_GET(self):
        PrometheusStub.queries.append(urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query))
        body = json.dumps(PrometheusStub.reply).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


class CostTest(unittest.TestCase):
    first = datetime.datetime(2026, 12, 10, 8, tzinfo=datetime.timezone.utc)
    last = datetime.datetime(2026, 12, 10, 9, tzinfo=datetime.timezone.utc)

    def setUp(self):
        self.httpd = http.server.HTTPServer(('127.0.0.1', 0), PrometheusStub)
        threading.Thread(target=self.httpd.serve_forever, daemon=True).start()
        self.url = 'http://127.0.0.1:%d' % self.httpd.server_port
        PrometheusStub.queries = []

    def tearDown(self):
        self.stop()

    def stop(self):
        if self.httpd is not None:
            self.httpd.shutdown()
            self.httpd.server_close()
            self.httpd = None

    def test_the_epic_cost_is_the_increase_over_its_span_joined_by_session(self):
        PrometheusStub.reply = {'status': 'success', 'data': {'result': [{'value': [0, '12.3456']}]}}

        now = self.last + datetime.timedelta(days=2)
        usd, note = metrics.prometheus_cost(self.url, now=lambda: now)('alpha', self.first, self.last)

        self.assertEqual(usd, 12.35)
        self.assertIn('nie jest rachunkiem', note)
        query = PrometheusStub.queries[0]
        self.assertIn('increase(claude_code_cost_usage_USD_total[%ds] anchored)' % (2 * 86400 + 3600 + 600),
                      query['query'][0])
        self.assertIn('ash_session_epic{ash_project="shop",epic="alpha"}', query['query'][0])
        self.assertEqual(float(query['time'][0]), now.timestamp())

    def test_no_samples_and_errors_give_no_amount_with_the_reason(self):
        PrometheusStub.reply = {'status': 'success', 'data': {'result': []}}
        self.assertIsNone(metrics.prometheus_cost(self.url)('alpha', self.first, self.last)[0])
        PrometheusStub.reply = {'status': 'error', 'error': 'bad query'}
        usd, note = metrics.prometheus_cost(self.url)('alpha', self.first, self.last)
        self.assertEqual((usd, 'bad query' in note), (None, True))

    def test_unreachable_prometheus_and_unsafe_epic_name(self):
        usd, _ = metrics.prometheus_cost(self.url)('a"}) or vector(1', self.first, self.last)
        self.assertEqual((usd, PrometheusStub.queries), (None, []))   # an unsafe name never reaches Prometheus
        self.stop()
        usd, note = metrics.prometheus_cost(self.url, timeout=1)('alpha', self.first, self.last)
        self.assertEqual((usd, note.startswith('Prometheus nie odpowiada')), (None, True))


if __name__ == '__main__':
    unittest.main()
