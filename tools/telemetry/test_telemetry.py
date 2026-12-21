"""Tests of telemetry.py: python3 -m unittest discover -s tools/telemetry -p 'test_*.py'

No model, no telemetry stack and no network beyond 127.0.0.1: the OTLP endpoint and Grafana are test doubles (local
HTTP servers). The CLI runs as a subprocess with HOME in a temporary directory.
"""
import http.server
import importlib.util
import json
import os
import socket
import subprocess
import shutil
import sys
import tempfile
import threading
import time
import unittest
import urllib.parse

HERE = os.path.dirname(os.path.abspath(__file__))
TELEMETRY = os.path.join(HERE, 'telemetry.py')


def _load(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


telemetry = _load('telemetry', TELEMETRY)

INVALID_ENDPOINTS = ('http://localhost.evil:4318', 'http://127.0.0.1.nip.io:4318', 'http://127.0.0.1@host:4318',
                     'https://127.0.0.1:4318', 'http://[::1]:4318', 'http://127.0.0.1:0', 'http://127.0.0.1:65536',
                     'http://127.0.0.1:4318/v1', 'http://127.0.0.1', '')


def cli(*args, cwd=None, home=None, env=None):
    """(exit code, stdout, stderr) of telemetry.py with HOME in `home` (a temporary directory by default) and the
    extra environment variables `env`."""
    with tempfile.TemporaryDirectory() as fallback:
        run_env = {'PATH': os.environ.get('PATH', ''), 'HOME': home or fallback, 'TMPDIR': tempfile.gettempdir()}
        run_env.update(env or {})
        result = subprocess.run([sys.executable, TELEMETRY] + list(args), capture_output=True, text=True,
                                env=run_env, cwd=cwd, timeout=120)
    return result.returncode, result.stdout, result.stderr


class FakeServer:
    """A local HTTP server on 127.0.0.1 that answers with handler(method, path, body) -> (status, bytes) and records
    every request as (method, path, headers, body)."""

    def __init__(self, handler):
        self.requests = []
        outer = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def _handle(self):
                body = self.rfile.read(int(self.headers.get('Content-Length') or 0))
                outer.requests.append((self.command, self.path, dict(self.headers), body))
                status, payload = handler(self.command, self.path, body)
                self.send_response(status)
                self.send_header('Content-Length', str(len(payload)))
                self.end_headers()
                self.wfile.write(payload)

            do_GET = do_POST = _handle

            def log_message(self, *args):
                pass

        self.server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Handler)
        self.server.daemon_threads = True
        self.server.handle_error = lambda request, client_address: None   # a client that timed out and left
        self.url = 'http://127.0.0.1:%d' % self.server.server_address[1]
        threading.Thread(target=self.server.serve_forever, kwargs={'poll_interval': 0.01}, daemon=True).start()

    def close(self):
        self.server.shutdown()
        self.server.server_close()


def closed_port_url():
    """An address nobody listens on."""
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return 'http://127.0.0.1:%d' % s.getsockname()[1]


def sent_value(otlp):
    """The value of the gauge in the last OTLP request the double got."""
    body = json.loads(otlp.requests[-1][3])
    metric = body['resourceMetrics'][0]['scopeMetrics'][0]['metrics'][0]
    return metric['gauge']['dataPoints'][0]['asDouble']


def prometheus(value):
    """The answer of the Prometheus instant query with one series of the value (a string, like Prometheus)."""
    result = [] if value is None else [{'metric': {'__name__': 'shop_telemetry_check'}, 'value': [1.7e9, str(value)]}]
    return 200, json.dumps({'status': 'success', 'data': {'resultType': 'vector', 'result': result}}).encode()


class CheckTest(unittest.TestCase):
    def setUp(self):
        self.servers = []
        self.otlp = self.serve(lambda method, path, body: (200, b'{}'))

    def tearDown(self):
        for server in self.servers:
            server.close()

    def serve(self, handler):
        server = FakeServer(handler)
        self.servers.append(server)
        return server

    def grafana(self, empty_polls=0, status=None):
        """A Grafana that shows the value the OTLP double got after `empty_polls` queries (status: its error)."""
        count = []

        def handler(method, path, body):
            count.append(path)
            if status is not None:
                return status, b'{"message": "Data source not found"}'
            return prometheus(None if len(count) <= empty_polls else sent_value(self.otlp))

        return self.serve(handler)

    def run_check(self, grafana_url, endpoint=None, timeout=5, **kwargs):
        kwargs.setdefault('interval', 0.01)
        return telemetry.check_stack(endpoint or self.otlp.url, grafana_url, timeout, **kwargs)

    def assert_failure(self, result, *fragments):
        ok, message = result
        self.assertFalse(ok, message)
        self.assertEqual(len(message.strip().splitlines()), 1, message)
        for fragment in fragments:
            self.assertIn(fragment, message)

    def test_visible_value_is_a_success_after_empty_polls(self):
        grafana = self.grafana(empty_polls=2)
        ok, message = self.run_check(grafana.url)
        self.assertTrue(ok, message)
        self.assertEqual(len(self.otlp.requests), 1)
        self.assertEqual(len(grafana.requests), 3)

    def test_gauge_is_sent_as_otlp_json_with_a_random_value(self):
        grafana = self.grafana()
        self.run_check(grafana.url)
        method, path, headers, body = self.otlp.requests[0]
        self.assertEqual((method, path), ('POST', '/v1/metrics'))
        self.assertEqual(headers['Content-Type'], 'application/json')
        metric = json.loads(body)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'][0]
        self.assertEqual(metric['name'], 'shop_telemetry_check')
        first = metric['gauge']['dataPoints'][0]['asDouble']
        self.assertGreaterEqual(first, 1)
        self.run_check(grafana.url)
        self.assertNotEqual(sent_value(self.otlp), first)

    def test_prometheus_is_queried_through_the_grafana_proxy_of_the_prometheus_source(self):
        grafana = self.grafana()
        self.run_check(grafana.url)
        method, path, headers, _ = grafana.requests[0]
        parsed = urllib.parse.urlparse(path)
        self.assertEqual(method, 'GET')
        self.assertEqual(parsed.path, '/api/datasources/proxy/uid/prometheus/api/v1/query')
        self.assertEqual(urllib.parse.parse_qs(parsed.query), {'query': ['shop_telemetry_check']})
        self.assertNotIn('Authorization', headers)   # the anonymous Viewer

    def test_a_value_of_an_earlier_run_is_not_a_success(self):
        grafana = self.serve(lambda method, path, body: prometheus(12345))
        self.assert_failure(self.run_check(grafana.url, timeout=0.3), grafana.url, 'shop_telemetry_check')

    def test_no_point_before_the_timeout_names_grafana_and_the_time(self):
        grafana = self.serve(lambda method, path, body: prometheus(None))
        started = time.monotonic()
        self.assert_failure(self.run_check(grafana.url, timeout=0.3), grafana.url, 'shop_telemetry_check', '0.3')
        self.assertLess(time.monotonic() - started, 5)
        self.assertGreater(len(grafana.requests), 2)

    def test_closed_otlp_port_names_the_endpoint_and_does_not_ask_grafana(self):
        grafana = self.grafana()
        endpoint = closed_port_url()
        self.assert_failure(self.run_check(grafana.url, endpoint=endpoint), endpoint, 'OTLP')
        self.assertEqual(grafana.requests, [])

    def test_otlp_error_status_names_the_endpoint_and_the_status(self):
        otlp = self.serve(lambda method, path, body: (503, b''))
        grafana = self.grafana()
        self.assert_failure(self.run_check(grafana.url, endpoint=otlp.url), otlp.url, '503')

    def test_otlp_that_does_not_answer_is_a_failure_after_the_request_timeout(self):
        def slow(method, path, body):
            time.sleep(1)
            return 200, b'{}'

        otlp = self.serve(slow)
        self.assert_failure(self.run_check(self.grafana().url, endpoint=otlp.url, request_timeout=0.2), otlp.url)

    def test_unavailable_grafana_names_its_address(self):
        url = closed_port_url()
        self.assert_failure(self.run_check(url), url, 'Grafana')
        self.assertEqual(len(self.otlp.requests), 1)   # the point was sent; nothing could read it

    def test_grafana_without_the_prometheus_source_says_so(self):
        grafana = self.grafana(status=404)
        self.assert_failure(self.run_check(grafana.url), grafana.url, 'prometheus', 'uid')

    def test_grafana_error_status_names_the_status(self):
        for status in (401, 500, 502):
            with self.subTest(status=status):
                grafana = self.grafana(status=status)
                self.assert_failure(self.run_check(grafana.url), grafana.url, str(status))

    def test_grafana_answer_that_is_not_a_prometheus_result_is_a_failure(self):
        for payload in (b'not json', b'[]', b'{"status": "error", "error": "boom"}', b'{"status": "success"}'):
            with self.subTest(payload=payload):
                grafana = self.serve(lambda method, path, body, payload=payload: (200, payload))
                self.assert_failure(self.run_check(grafana.url, timeout=0.3), grafana.url)

    def test_grafana_that_does_not_answer_is_a_failure(self):
        def slow(method, path, body):
            time.sleep(1)
            return 200, b'{}'

        grafana = self.serve(slow)
        self.assert_failure(self.run_check(grafana.url, request_timeout=0.2), grafana.url, 'Grafana')


class SessionTest(unittest.TestCase):
    ID = '0123abcd-0123-4abc-8def-0123456789ab'

    def setUp(self):
        self.home = tempfile.TemporaryDirectory()
        self.addCleanup(self.home.cleanup)
        os.environ['SHOP_METRICS_STATE'] = os.path.join(self.home.name, 'state')
        self.addCleanup(os.environ.pop, 'SHOP_METRICS_STATE')
        original = telemetry.projects_dir
        telemetry.projects_dir = lambda: os.path.join(self.home.name, 'projects')
        self.addCleanup(setattr, telemetry, 'projects_dir', original)

    def transcript(self, project, lines, session=None, sub=None):
        directory = os.path.join(self.home.name, 'projects', project)
        os.makedirs(directory, exist_ok=True)
        path = os.path.join(directory, (session or self.ID) + '.jsonl')
        with open(path, 'w') as handle:
            handle.write('\n'.join(json.dumps(line) for line in lines) + '\n')
        if sub:
            os.makedirs(path[:-6] + '/subagents')
            with open(path[:-6] + '/subagents/agent-1.jsonl', 'w') as handle:
                handle.write('\n'.join(json.dumps(line) for line in sub) + '\n')
        return path

    @staticmethod
    def message(mid, model, output, stamp='2026-12-09T10:00:00.000Z', branch=None, cwd=None):
        usage = {'input_tokens': 1, 'output_tokens': output, 'cache_read_input_tokens': 10, 'cache_creation_input_tokens': 2}
        entry = {'type': 'assistant', 'timestamp': stamp, 'message': {'id': mid, 'model': model, 'usage': usage}}
        entry.update({key: value for key, value in (('gitBranch', branch), ('cwd', cwd)) if value})
        return entry

    def test_the_epic_of_a_branch_is_the_epic_name_or_the_name_of_another_work_branch(self):
        cases = (('epic/wishlist', 'wishlist'), ('epic/csv-transfer.2', 'csv-transfer.2'),
                 ('claude/wishlist-a1b2c3', 'claude/wishlist-a1b2c3'), ('fix/x', 'fix/x'), ('docs/x', 'docs/x'),
                 ('dependabot/npm/x', 'dependabot/npm/x'), ('sync/2026-12-10', None), ('main', None), ('develop', None),
                 ('promote/2026-12-10', None), ('HEAD', None), ('epic/bad name', None), ('epic/x\n', None),
                 ('fix/"quoted"', None), ('x' * 101, None), ('', None), (None, None), (5, None))
        for branch, epic in cases:
            with self.subTest(branch=branch):
                self.assertEqual(telemetry.branch_epic(branch), epic)

    def test_summary_has_the_branch_that_names_the_work_best_and_the_time_without_long_gaps(self):
        path = self.transcript('p', [self.message('a', 'm', 1, '2026-12-09T10:00:00.000Z', 'claude/first-aaaaaa'),
                                     self.message('b', 'm', 1, '2026-12-09T10:10:00.000Z', 'epic/second'),
                                     self.message('e', 'm', 1, '2026-12-09T10:10:00.000Z', 'fix/after-the-epic'),
                                     self.message('c', 'm', 1, '2026-12-09T12:00:00.000Z', 'develop')],
                               sub=[self.message('d', 'n', 1, '2026-12-09T12:04:00.000Z', 'epic/of-the-subagent')])
        summary = telemetry.summarize(path)
        self.assertEqual(summary['branch'], 'epic/second')   # an epic branch wins, also over a later work branch
        self.assertEqual(summary['active_seconds'], 600 + 240)   # the gap of 110 minutes is a wait

        def branch_of(*branches):
            lines = [self.message(str(n), 'm', 1, branch=branch) for n, branch in enumerate(branches)]
            return telemetry.summarize(self.transcript('q', lines, session='2123abcd-0123-4abc-8def-0123456789ab'))['branch']

        self.assertEqual(branch_of('claude/x-aaaaaa', 'fix/one', 'fix/two', 'sync/2026-12-10', 'HEAD'), 'fix/two')
        self.assertEqual(branch_of('fix/one', 'claude/x-aaaaaa'), 'fix/one')   # the session branch only without another
        self.assertEqual(branch_of('develop', 'claude/x-aaaaaa', 'main'), 'claude/x-aaaaaa')
        self.assertIsNone(branch_of('main', 'develop', 'HEAD'))

    def test_summary_has_the_project_of_the_first_directory_and_the_compactions_of_the_main_transcript(self):
        boundary = {'type': 'system', 'subtype': 'compact_boundary', 'timestamp': '2026-12-09T10:05:00.000Z'}
        path = self.transcript('p', [self.message('a', 'm', 1, cwd='/x/shop/.claude/worktrees/task-aaaaaa'), boundary,
                                     self.message('b', 'm', 1, cwd='/x/other'), boundary,
                                     {'type': 'system', 'subtype': 'informational', 'timestamp': '2026-12-09T10:06:00.000Z'}],
                               sub=[self.message('c', 'n', 1, cwd='/x/sub'), boundary])
        summary = telemetry.summarize(path)
        self.assertEqual((summary['project'], summary['compactions']), ('shop', 2))
        other = self.transcript('q', [self.message('a', 'm', 1, cwd='/x/harmony/App/')], session='2123abcd-0123-4abc-8def-0123456789ab')
        self.assertEqual(telemetry.summarize(other)['project'], 'App')
        none = self.transcript('r', [self.message('a', 'm', 1)], session='3123abcd-0123-4abc-8def-0123456789ab')
        self.assertEqual((telemetry.summarize(none)['project'], telemetry.summarize(none)['compactions']), (None, 0))

    def test_summary_counts_a_streamed_message_once_and_separates_subagents(self):
        path = self.transcript('p', [self.message('a', 'm', 5), self.message('a', 'm', 5, '2026-12-09T10:00:05.000Z'),
                                     self.message('b', 'm', 7, '2026-12-09T11:00:00.000Z')],
                               sub=[self.message('c', 'n', 3)])
        summary = telemetry.summarize(path)
        self.assertEqual(summary['tokens']['m']['main'], {'input': 2, 'output': 12, 'cache_read': 20, 'cache_write': 4})
        self.assertEqual(summary['tokens']['n']['subagent']['output'], 3)
        self.assertEqual((summary['first'], summary['last']), ('2026-12-09T10:00:00.000Z', '2026-12-09T11:00:00.000Z'))

    def state_file(self, session=None):
        with open(os.path.join(self.home.name, 'state', 'sessions', (session or self.ID) + '.json')) as handle:
            return json.load(handle)

    def test_backfill_takes_the_epic_from_the_branch_and_skips_old_transcripts(self):
        path = self.transcript('-x-shop--claude-worktrees-csv-transfer-aaaaaa',
                               [self.message('a', 'm', 1, branch='epic/csv-transfer')])
        self.assertEqual(telemetry.backfill(), 1)
        self.assertEqual(self.state_file()['epic'], 'csv-transfer')
        target = os.path.join(self.home.name, 'state', 'sessions', self.ID + '.json')
        os.utime(target, (time.time() + 10, time.time() + 10))
        self.assertEqual(telemetry.backfill(), 0)   # the file is newer than its transcript
        old = self.transcript('-x-shop', [self.message('a', 'm', 1)], session='1123abcd-0123-4abc-8def-0123456789ab')
        os.utime(old, (1, 1))
        self.assertEqual(telemetry.backfill(), 0)
        with open(target, 'w') as handle:   # a file of an earlier version of the summary, newer than its transcript
            json.dump({'session_id': self.ID, 'epic': 'csv-transfer',
                       'transcript': {'first': None, 'last': None, 'active_seconds': 0}}, handle)
        os.utime(target, (time.time() + 10, time.time() + 10))
        self.assertEqual(telemetry.backfill(), 1)
        self.assertEqual(self.state_file()['transcript']['compactions'], 0)
        self.assertIsNone(self.state_file()['transcript']['parent'])

    PARENT = '9123abcd-0123-4abc-8def-0123456789ab'

    def launched(self, branch, parent_branch, origin=None):
        """The epic and the parent written for a session with `branch` that a session with `parent_branch` launched."""
        origin = origin or {'type': 'claude_code_session', 'id': self.PARENT, 'via': 'launch', 'started': self.ID}
        if parent_branch:
            self.transcript('-x-shop', [self.message('p', 'm', 1, branch=parent_branch)], session=self.PARENT)
        self.transcript('-x-shop--claude-worktrees-side-aaaaaa',
                        [{'type': 'derived-from', 'v': 1, 'sessionId': self.ID, 'sessions': [origin]},
                         self.message('a', 'm', 1, branch=branch)])
        telemetry.backfill()
        return self.state_file()['epic'], self.state_file()['transcript']['parent']

    def test_a_session_without_a_work_branch_is_counted_under_the_epic_of_the_session_that_launched_it(self):
        self.assertEqual(self.launched('claude/side-aaaaaa', 'epic/staff-rbac'), ('staff-rbac', self.PARENT))

    def test_a_launched_session_stands_on_its_own_when_the_link_to_an_epic_is_not_there(self):
        cases = (('fix/own-change', 'epic/staff-rbac', None, 'fix/own-change'),          # its own work branch
                 ('epic/own', 'epic/staff-rbac', None, 'own'),                             # its own epic
                 ('claude/side-aaaaaa', 'fix/no-epic', None, 'claude/side-aaaaaa'),      # the launcher has no epic
                 ('claude/side-aaaaaa', 'claude/planning-bbbbbb', None, 'claude/side-aaaaaa'),
                 ('claude/side-aaaaaa', None, None, 'claude/side-aaaaaa'),               # no transcript of the launcher
                 ('claude/side-aaaaaa', 'epic/staff-rbac', {'id': self.PARENT, 'via': 'compact'}, 'claude/side-aaaaaa'),
                 ('claude/side-aaaaaa', 'epic/staff-rbac', {'id': self.ID, 'via': 'launch', 'started': self.ID},
                  'claude/side-aaaaaa'),
                 ('claude/side-aaaaaa', 'epic/staff-rbac', {'id': None, 'via': 'launch', 'started': self.ID},
                  'claude/side-aaaaaa'),
                 ('claude/side-aaaaaa', 'epic/staff-rbac', {'id': '../x', 'via': 'launch'}, 'claude/side-aaaaaa'),
                 ('claude/side-aaaaaa', 'epic/staff-rbac', 'launch', 'claude/side-aaaaaa'))
        for branch, parent_branch, origin, epic in cases:
            with self.subTest(branch=branch, parent=parent_branch, origin=origin):
                self.assertEqual(self.launched(branch, parent_branch, origin)[0], epic)
                for name in ('projects', 'state'):
                    shutil.rmtree(os.path.join(self.home.name, name))
                telemetry._branch.cache_clear()   # the next case writes the same path, maybe within one clock tick

    def test_backfill_follows_the_epic_of_the_launcher_when_only_the_transcript_of_the_launcher_changed(self):
        self.assertEqual(self.launched('claude/side-aaaaaa', 'claude/planning-bbbbbb')[0], 'claude/side-aaaaaa')
        own = self.transcript('-x-shop', [{'type': 'derived-from', 'sessions': [{'id': self.PARENT, 'via': 'launch'}]},
                                          self.message('o', 'm', 1, branch='fix/own-change')],
                              session='8123abcd-0123-4abc-8def-0123456789ab')
        self.assertEqual(telemetry.backfill(), 1)
        now = time.time()
        for name in os.listdir(os.path.join(self.home.name, 'state', 'sessions')):   # every file is up to date
            os.utime(os.path.join(self.home.name, 'state', 'sessions', name), (now + 10, now + 10))
        self.assertEqual(telemetry.backfill(), 0)
        parent = self.transcript('-x-shop', [self.message('p', 'm', 1, branch='epic/staff-rbac')], session=self.PARENT)
        os.utime(parent, (now + 20, now + 20))   # the launcher moved to an epic branch, no side transcript changed
        self.assertEqual(telemetry.backfill(), 2)   # the launcher and the session without a work branch of its own
        self.assertEqual(self.state_file()['epic'], 'staff-rbac')
        with open(os.path.join(self.home.name, 'state', 'sessions', os.path.basename(own)[:-1])) as handle:
            self.assertEqual(json.load(handle)['epic'], 'fix/own-change')   # a session with its own work branch stays

    def test_backfill_gives_no_epic_to_a_session_without_a_work_branch(self):
        self.transcript('-x-shop', [self.message('a', 'm', 1, branch='develop')])
        self.assertEqual(telemetry.backfill(), 1)
        self.assertIsNone(self.state_file()['epic'])

    def test_backfill_replaces_a_stored_epic_that_the_rule_no_longer_gives(self):
        path = self.transcript('-x-shop', [self.message('a', 'm', 1, branch='fix/task')])
        telemetry.write_session(self.ID, 'manual', telemetry.summarize(path))
        os.utime(path, (time.time() + 5, time.time() + 5))   # the transcript changed: the file is refreshed
        self.assertEqual(telemetry.backfill(), 1)
        self.assertEqual(self.state_file()['epic'], 'fix/task')

    def test_backfill_writes_the_sessions_of_every_project_with_their_project(self):
        self.transcript('-x-other', [self.message('a', 'm', 1, branch='epic/theirs', cwd='/x/other')])
        self.assertEqual(telemetry.backfill(), 1)
        self.assertEqual((self.state_file()['epic'], self.state_file()['transcript']['project']), ('theirs', 'other'))

    def ash_repo(self, tags=()):
        """A main checkout of this repository in the temporary directory, with ASH tags [(creation time, tag)]."""
        root = os.path.realpath(os.path.join(self.home.name, 'shop'))
        os.makedirs(os.path.join(root, '.claude', 'worktrees', 'task-aaaaaa'))
        for name, original in (('repo_root', telemetry.repo_root), ('ash_tags', telemetry.ash_tags)):
            self.addCleanup(setattr, telemetry, name, original)
        telemetry.repo_root = lambda: root
        telemetry.ash_tags = lambda _root: sorted((int(telemetry._parse_time(when)), tag) for when, tag in tags)
        return root

    def test_a_session_of_this_repository_has_the_ash_project_and_the_version_of_its_first_message(self):
        root = self.ash_repo([('2026-12-18T12:00:00', 'ash-v2.5'), ('2026-12-13T12:00:00', 'ash-v2.4')])
        cases = (('2026-12-13T11:00:00.000Z', root, None),
                 ('2026-12-13T12:00:00.000Z', root, 'ash-v2.4'),
                 ('2026-12-18T13:00:00.000Z', root + '/.claude/worktrees/task-aaaaaa', 'ash-v2.5'),
                 ('2026-12-17T00:00:00.000Z', root + '/.claude/worktrees/task-aaaaaa', 'ash-v2.4'),
                 ('2026-12-20T00:00:00.000Z', root + '/apps/api', 'ash-v2.5'))
        for first, cwd, version in cases:
            with self.subTest(cwd=cwd, first=first):
                path = self.transcript('p', [self.message('a', 'm', 1, first, cwd=cwd)])
                document = telemetry.write_session(self.ID, None, telemetry.summarize(path))
                self.assertEqual(document['ash'], {'project': 'shop', 'version': version})
                self.assertEqual(self.state_file()['ash'], document['ash'])
                self.assertEqual(self.state_file()['transcript']['project'], 'api' if cwd.endswith('/api') else 'shop')
                self.assertNotIn('start_dir', self.state_file()['transcript'])   # no directory path in the file

    @staticmethod
    def git(directory, *args):
        subprocess.run(['git', '-C', directory, '-c', 'user.name=t', '-c', 'user.email=t@t.test'] + list(args),
                       check=True, capture_output=True, timeout=30)

    def test_a_worktree_outside_the_main_checkout_is_this_repository(self):
        root = self.ash_repo([('2026-12-18T12:00:00', 'ash-v2.5')])
        self.git(root, 'init', '-q')
        self.git(root, 'commit', '-q', '--allow-empty', '-m', 'init')
        outside = os.path.join(self.home.name, 'shop-feature')   # `git worktree add ../shop-feature`
        self.git(root, 'worktree', 'add', '-q', outside)
        os.makedirs(os.path.join(outside, 'apps', 'api'))
        for cwd in (outside, os.path.join(outside, 'apps', 'api')):
            with self.subTest(cwd=cwd):
                path = self.transcript('p', [self.message('a', 'm', 1, '2026-12-19T10:00:00.000Z', cwd=cwd)])
                document = telemetry.write_session(self.ID, None, telemetry.summarize(path))
                self.assertEqual(document['ash'], {'project': 'shop', 'version': 'ash-v2.5'})
        other = os.path.join(self.home.name, 'other')   # another repository next to it
        os.makedirs(other)
        self.git(other, 'init', '-q')
        path = self.transcript('p', [self.message('a', 'm', 1, '2026-12-19T10:00:00.000Z', cwd=other)])
        self.assertIsNone(telemetry.write_session(self.ID, None, telemetry.summarize(path))['ash'])

    def test_a_session_outside_this_repository_has_no_ash_block(self):
        root = self.ash_repo([('2026-12-18T12:00:00', 'ash-v2.5')])
        elsewhere = os.path.join(self.home.name, 'poc')
        os.makedirs(os.path.join(elsewhere, '.claude', 'worktrees', 'x'))
        os.makedirs(root + '-other')
        link = os.path.join(root, 'link')
        os.symlink(elsewhere, link)   # a link inside the checkout that leads out of it
        for cwd in (root + '-other', link, os.path.join(link, '.claude', 'worktrees', 'x'), None):
            with self.subTest(cwd=cwd):
                path = self.transcript('p', [self.message('a', 'm', 1, '2026-12-19T10:00:00.000Z', cwd=cwd)])
                self.assertIsNone(telemetry.write_session(self.ID, None, telemetry.summarize(path))['ash'])
                self.assertIsNone(self.state_file()['ash'])

    def test_when_git_cannot_tell_the_file_has_no_ash_key_until_backfill_can_tell(self):
        root = self.ash_repo([('2026-12-18T12:00:00', 'ash-v2.5')])
        tags, gone = telemetry.ash_tags, os.path.join(self.home.name, 'gone')
        block = {'project': 'shop', 'version': 'ash-v2.5'}
        cases = (('no git', root, lambda: setattr(telemetry, 'repo_root', lambda: None), block),
                 ('tags do not answer', root, lambda: setattr(telemetry, 'ash_tags', lambda _root: None), block),
                 ('removed directory outside the checkout', gone, lambda: None, None))
        for name, cwd, break_git, after in cases:
            with self.subTest(name):
                path = self.transcript('-x-shop', [self.message('a', 'm', 1, '2026-12-19T10:00:00.000Z', cwd=cwd)])
                break_git()
                self.assertNotIn('ash', telemetry.write_session(self.ID, None, telemetry.summarize(path)))
                self.assertNotIn('ash', self.state_file())
                os.utime(path, (time.time() - 60, time.time() - 60))   # the file is newer than the transcript
                self.assertEqual(telemetry.backfill(), 0)   # git still cannot tell: no write on every run
                telemetry.repo_root, telemetry.ash_tags = (lambda: root), tags
                if cwd == gone:
                    os.makedirs(gone)   # the directory is back, and it is no repository
                self.assertEqual(telemetry.backfill(), 1)
                self.assertEqual(self.state_file()['ash'], after)
                self.assertEqual(telemetry.backfill(), 0)

    def test_ash_tags_are_only_version_tags_ordered_by_creation_time(self):
        original = telemetry._git
        self.addCleanup(setattr, telemetry, '_git', original)
        telemetry._git = lambda _directory, *args: ('1797550237 ash-v2.5\n1795973498 ash-v1-final\n'
                                                    '1795104406 ash-v1.0\nnot-a-time ash-v9.9\n1795104407 ash-v1.0x\n'
                                                    '1797550238 ash-v10.0.1\n')
        self.assertEqual(telemetry.ash_tags.__wrapped__('/r'),
                         [(1795104406, 'ash-v1.0'), (1797550237, 'ash-v2.5'), (1797550238, 'ash-v10.0.1')])
        telemetry._git = lambda _directory, *args: ''   # a repository without ASH tags
        self.assertEqual(telemetry.ash_tags.__wrapped__('/r'), [])
        telemetry._git = lambda _directory, *args: None   # git did not answer
        self.assertIsNone(telemetry.ash_tags.__wrapped__('/r'))

    def test_backfill_refreshes_a_file_written_before_the_ash_block_once(self):
        root = self.ash_repo([('2026-12-18T12:00:00', 'ash-v2.5')])
        path = self.transcript('-x-shop', [self.message('a', 'm', 1, '2026-12-19T10:00:00.000Z', cwd=root)])
        os.makedirs(os.path.join(self.home.name, 'state', 'sessions'))
        summary = telemetry.summarize(path)
        summary.pop('start_dir')
        with open(os.path.join(self.home.name, 'state', 'sessions', self.ID + '.json'), 'w') as handle:
            json.dump({'session_id': self.ID, 'epic': None, 'transcript': summary}, handle)
        os.utime(path, (time.time() - 60, time.time() - 60))   # the file is newer than the transcript
        self.assertEqual(telemetry.backfill(), 1)
        self.assertEqual(self.state_file()['ash'], {'project': 'shop', 'version': 'ash-v2.5'})
        self.assertEqual(telemetry.backfill(), 0)

    def test_the_repository_root_and_its_ash_tags_come_from_git(self):
        root = telemetry.repo_root()
        self.assertTrue(root and os.path.isfile(os.path.join(root, 'tools', 'telemetry', 'telemetry.py')), root)
        for _, tag in telemetry.ash_tags(root):
            self.assertRegex(tag, r'^ash-v[0-9]+(\.[0-9]+)*$')

    def test_writes_leave_no_temporary_files(self):
        path = self.transcript('p', [self.message('a', 'm', 1)])
        telemetry.write_session(self.ID, 'e', telemetry.summarize(path))
        self.assertEqual(os.listdir(os.path.join(self.home.name, 'state', 'sessions')), [self.ID + '.json'])


class SessionCliTest(unittest.TestCase):
    """`session` as a subprocess: HOME and the state directory in a temporary directory, no stack."""
    ID = SessionTest.ID

    def setUp(self):
        self.home = tempfile.TemporaryDirectory()
        self.addCleanup(self.home.cleanup)
        self.state = os.path.join(self.home.name, 'state')

    def transcript(self, project, branch, session=None):
        directory = os.path.join(self.home.name, '.claude', 'projects', project)
        os.makedirs(directory, exist_ok=True)
        entry = SessionTest.message('a', 'm', 3, branch=branch)
        with open(os.path.join(directory, (session or self.ID) + '.jsonl'), 'w') as handle:
            handle.write(json.dumps(entry) + '\n')

    def run_session(self, *args, session=True):
        env = {'SHOP_METRICS_STATE': self.state}
        if session:
            env['CLAUDE_CODE_SESSION_ID'] = self.ID
        return cli('session', *args, home=self.home.name, env=env)

    def written(self):
        with open(os.path.join(self.state, 'sessions', self.ID + '.json')) as handle:
            return json.load(handle)

    def test_a_session_on_an_epic_branch_has_the_epic_and_one_line_on_stdout(self):
        self.transcript('-x-shop', 'epic/wishlist')
        code, out, err = self.run_session()
        self.assertEqual((code, err), (0, ''))
        self.assertEqual(out, 'telemetry: sesja 0123abcd, epik wishlist; uzupełniono pliki 0 sesji\n')
        self.assertEqual(self.written()['epic'], 'wishlist')
        self.assertEqual(self.written()['transcript']['tokens']['m']['main']['output'], 3)

    def test_a_session_without_a_work_branch_has_a_null_epic_and_exit_0(self):
        self.transcript('-x-shop', 'develop')
        code, out, err = self.run_session()
        self.assertEqual((code, err), (0, ''))
        self.assertEqual(len(out.strip().splitlines()), 1, out)
        self.assertIn('bez epiku', out)
        self.assertIsNone(self.written()['epic'])

    def test_the_backfill_count_is_in_the_line(self):
        self.transcript('-x-shop', 'epic/wishlist')
        self.transcript('-x-shop', 'epic/other', session='1123abcd-0123-4abc-8def-0123456789ab')
        code, out, err = self.run_session()
        self.assertEqual(code, 0, err)
        self.assertIn('uzupełniono pliki 1 sesji', out)

    def test_no_session_id_is_exit_1_with_one_line_on_stderr_and_no_file(self):
        self.transcript('-x-shop', 'epic/wishlist')
        code, out, err = self.run_session(session=False)
        self.assertEqual((code, out), (1, ''))
        self.assertEqual(len(err.strip().splitlines()), 1, err)
        self.assertIn('CLAUDE_CODE_SESSION_ID', err)
        self.assertFalse(os.path.exists(os.path.join(self.state, 'sessions')))

    def test_no_transcript_is_exit_1_with_one_line_on_stderr_and_no_file(self):
        code, out, err = self.run_session()
        self.assertEqual((code, out), (1, ''))
        self.assertEqual(len(err.strip().splitlines()), 1, err)
        self.assertIn(self.ID, err)
        self.assertFalse(os.path.exists(os.path.join(self.state, 'sessions')))

    def test_session_option_replaces_the_environment(self):
        self.transcript('-x-shop', 'epic/wishlist')
        code, out, err = self.run_session('--session', self.ID, session=False)
        self.assertEqual((code, err), (0, ''))
        self.assertEqual(self.written()['epic'], 'wishlist')

    def test_removed_options_are_usage_errors(self):
        for args in (('--epic', 'x'), ('--grafana', 'http://127.0.0.1:3030'), ('--timeout', '5')):
            with self.subTest(args=args):
                code, out, err = self.run_session(*args)
                self.assertEqual((code, out), (2, ''))
                self.assertIn('unrecognized arguments', err)


class CheckCliTest(unittest.TestCase):
    def test_defaults(self):
        args = telemetry.build_parser().parse_args(['check'])
        self.assertEqual((args.endpoint, args.grafana, args.timeout), ('http://127.0.0.1:4318',
                                                                      'http://127.0.0.1:3030', 60.0))

    def test_exit_0_with_one_line_when_the_value_is_visible(self):
        otlp = FakeServer(lambda method, path, body: (200, b'{}'))
        grafana = FakeServer(lambda method, path, body: prometheus(sent_value(otlp)))
        try:
            code, out, err = cli('check', '--endpoint', otlp.url, '--grafana', grafana.url, '--timeout', '10')
        finally:
            otlp.close()
            grafana.close()
        self.assertEqual((code, err), (0, ''))
        self.assertEqual(len(out.strip().splitlines()), 1, out)

    def test_exit_1_with_one_line_on_stderr_when_the_endpoint_is_down(self):
        endpoint = closed_port_url()
        code, out, err = cli('check', '--endpoint', endpoint, '--grafana', closed_port_url())
        self.assertEqual((code, out), (1, ''))
        self.assertEqual(len(err.strip().splitlines()), 1, err)
        self.assertIn(endpoint, err)

    def test_exit_1_when_no_point_shows_before_the_timeout(self):
        otlp = FakeServer(lambda method, path, body: (200, b'{}'))
        grafana = FakeServer(lambda method, path, body: prometheus(None))
        try:
            code, out, err = cli('check', '--endpoint', otlp.url, '--grafana', grafana.url, '--timeout', '1')
        finally:
            otlp.close()
            grafana.close()
        self.assertEqual((code, out), (1, ''))
        self.assertIn(grafana.url, err)

    def test_exit_2_for_an_endpoint_or_grafana_outside_the_loopback_and_for_a_bad_timeout(self):
        for option, values in (('--endpoint', INVALID_ENDPOINTS), ('--grafana', INVALID_ENDPOINTS),
                               ('--timeout', ('0', '-1', 'abc', 'nan', 'inf', ''))):
            for value in values:
                with self.subTest(option=option, value=value):
                    code, out, err = cli('check', option, value)
                    self.assertEqual((code, out), (2, ''))
                    self.assertEqual(len(err.strip().splitlines()), 1, err)


class UnknownOptionsTest(unittest.TestCase):
    """--project-override and --claude-bin are not options of telemetry.py (spec R4)."""

    def test_project_override_and_claude_bin_are_unknown_options_with_exit_2(self):
        for args in (('check', '--project-override'), ('check', '--claude-bin', '/bin/true'),
                     ('check', '--project-override', '--claude-bin', '/bin/true'), ('snippet', '--project-override'),
                     ('snippet', '--claude-bin', '/bin/true')):
            with self.subTest(args=args):
                code, out, err = cli(*args)
                self.assertEqual((code, out), (2, ''))
                self.assertIn('unrecognized arguments', err)


class SnippetTest(unittest.TestCase):
    def test_block_is_the_export_variables_without_intervals_and_without_content(self):
        block = telemetry.snippet(telemetry.DEFAULT_TELEMETRY_ENDPOINT)
        self.assertEqual(list(block), ['env'])
        env = block['env']
        self.assertEqual(env['OTEL_RESOURCE_ATTRIBUTES'], 'ash.source=interactive')
        self.assertEqual(env['OTEL_EXPORTER_OTLP_ENDPOINT'], 'http://127.0.0.1:4318')
        self.assertEqual(env['CLAUDE_CODE_ENABLE_TELEMETRY'], '1')
        for name in ('OTEL_LOG_USER_PROMPTS', 'OTEL_LOG_ASSISTANT_RESPONSES', 'OTEL_LOG_TOOL_DETAILS',
                     'OTEL_LOG_TOOL_CONTENT', 'OTEL_LOG_RAW_API_BODIES'):
            self.assertEqual(env[name], '0', name)
        self.assertEqual([k for k in env if 'INTERVAL' in k], [])
        self.assertNotIn('shop.task', env['OTEL_RESOURCE_ATTRIBUTES'])

    def test_endpoint_option_is_used(self):
        block = telemetry.snippet('http://127.0.0.1:14318')
        self.assertEqual(block['env']['OTEL_EXPORTER_OTLP_ENDPOINT'], 'http://127.0.0.1:14318')

    def test_cli_prints_the_json_block_and_writes_nothing(self):
        with tempfile.TemporaryDirectory() as home, tempfile.TemporaryDirectory() as cwd:
            code, out, err = cli('snippet', home=home, cwd=cwd)
            self.assertEqual((code, err), (0, ''))
            self.assertEqual(json.loads(out), telemetry.snippet(telemetry.DEFAULT_TELEMETRY_ENDPOINT))
            self.assertFalse(os.path.exists(os.path.join(home, '.claude')))   # nothing of ours (the OS may add its own)
            self.assertEqual(os.listdir(cwd), [])

    def test_cli_endpoint_option(self):
        code, out, err = cli('snippet', '--endpoint', 'http://127.0.0.1:4999')
        self.assertEqual((code, err), (0, ''))
        self.assertEqual(json.loads(out)['env']['OTEL_EXPORTER_OTLP_ENDPOINT'], 'http://127.0.0.1:4999')

    def test_cli_refuses_an_endpoint_outside_the_loopback_with_exit_2(self):
        for endpoint in INVALID_ENDPOINTS:
            with self.subTest(endpoint=endpoint):
                code, out, err = cli('snippet', '--endpoint', endpoint)
                self.assertEqual(code, 2)
                self.assertEqual(out, '')
                self.assertEqual(len(err.strip().splitlines()), 1, err)
                self.assertIn('127.0.0.1', err)

    def test_cli_error_for_a_bad_endpoint_names_the_option_that_was_given(self):
        code, _, err = cli('snippet', '--endpoint', 'http://localhost.evil:4318')
        self.assertEqual(code, 2)
        self.assertIn('--endpoint', err)
        self.assertNotIn('--telemetry-endpoint', err)

    def test_cli_usage_errors_exit_2(self):
        for args in ((), ('unknown',), ('snippet', '--bogus')):
            with self.subTest(args=args):
                code, out, _ = cli(*args)
                self.assertEqual((code, out), (2, ''))


if __name__ == '__main__':
    unittest.main()
