#!/usr/bin/env python3
"""Telemetry of Claude Code in the local stack (spec docs/features/telemetry/spec.md). Python 3.9+, standard
library only.

  telemetry.py snippet [--endpoint URL]
  telemetry.py check [--endpoint URL] [--grafana URL] [--timeout S]
  telemetry.py session [--epic NAME] [--session ID] [--grafana URL] [--timeout S]

snippet: prints the JSON block with the key `env` for ~/.claude/settings.json of interactive sessions (the export
variables and OTEL_LOG_*=0, shop.source=interactive, no export intervals); writes nothing.
The endpoint is only http://127.0.0.1:<port> (default: DEFAULT_TELEMETRY_ENDPOINT).

check: sends the gauge shop_telemetry_check with a random value to the OTLP endpoint (OTLP/HTTP, JSON) and asks
Prometheus every 2 s through the Grafana proxy of the data source with the uid `prometheus` (the anonymous Viewer,
GET <grafana>/api/datasources/proxy/uid/prometheus/api/v1/query) until the value shows up or --timeout (default 60 s)
passes. Both addresses are only http://127.0.0.1:<port> (defaults: the endpoint 4318 and Grafana 3030 of the stack
agent-observability). Exit 0 when the value is visible; exit 1 with one line on stderr when the OTLP endpoint is
closed or answers with an error, Grafana is down or answers with an error, there is no data source `prometheus`, or
the point is not there in time (the line says which address and what does not answer).

session: the command a session runs before it is archived. The session is CLAUDE_CODE_SESSION_ID (or --session), its
transcript is ~/.claude/projects/*/<id>.jsonl. The epic is --epic, else the last working branch of the transcript
(gitBranch: `claude/<name>-<hash>` and `epic/<name>` give <name>; main, develop, promote/* and a detached HEAD are not
working branches), else the worktree name without its hash: the app may start a session in the worktree of another
task, so the directory name comes last. Writes sessions/<id>.json in the shop-metrics state directory (epic, and counted
from the transcript and its subagent transcripts: the tokens by model and source, the first and last message time and
the active time, the sum of the gaps between consecutive entries not longer than 10 minutes; the exporter of the stack
shows them as ash_session_epic and ash_session_transcript_*, so the dashboard "ASH: sesje" has the session under its
epic even when the telemetry lacks it), writes the same file for the sessions of the last 45 days that have none, and
checks the session in Grafana until --timeout: the epic is there; tokens of the main session and of the subagents agree
with the transcript (+-10%); the last telemetry sample is not older than 10 minutes before the last message; a model, a
cost and an effort are present. Prometheus data cannot be filled in afterwards, so a gap is reported (exit 1) and the
dashboard shows the transcript tokens of that session. The cost in USD comes from the counters of Prometheus (the only
complete source: events in Loki sent while the computer sleeps are lost) and has no independent source, so it is
reported as present or absent and the closing line says it is not verified. The active-time counter of the client is
not read: it adds the time the computer slept.

Exit codes: 0 success, 1 the check failed (the reason is one line on stderr), 2 a usage error.
"""
import argparse
import http.client
import json
import math
import os
import random
import re
import subprocess
import sys
import tempfile
import time
import urllib.parse
import datetime
import glob

DEFAULT_TELEMETRY_ENDPOINT = 'http://127.0.0.1:4318'   # OTLP/HTTP collector of the stack
DEFAULT_GRAFANA = 'http://127.0.0.1:3030'
DEFAULT_TIMEOUT = 60.0         # seconds `check` waits for the point
POLL_INTERVAL = 2.0            # seconds between the queries of `check`
REQUEST_TIMEOUT = 5.0          # seconds of one HTTP request
PROMETHEUS_UID = 'prometheus'  # uid of the Prometheus data source in the Grafana of the stack
CHECK_METRIC = 'shop_telemetry_check'


class SettingsError(Exception):
    pass


# Matched whole (fullmatch: `$` would also match before a final newline), explicit ASCII digits.
TELEMETRY_ENDPOINT_PATTERN = re.compile(r'http://127\.0\.0\.1:([1-9][0-9]{0,4})')
EXPORT_ENV = (('CLAUDE_CODE_ENABLE_TELEMETRY', '1'), ('OTEL_METRICS_EXPORTER', 'otlp'),
              ('OTEL_LOGS_EXPORTER', 'otlp'), ('OTEL_EXPORTER_OTLP_PROTOCOL', 'http/protobuf'))
# No content: prompts, responses, tool details and content, raw API bodies (explicit 0, whatever the defaults are).
NO_CONTENT_ENV = (('OTEL_LOG_USER_PROMPTS', '0'), ('OTEL_LOG_ASSISTANT_RESPONSES', '0'),
                  ('OTEL_LOG_TOOL_DETAILS', '0'), ('OTEL_LOG_TOOL_CONTENT', '0'),
                  ('OTEL_LOG_RAW_API_BODIES', '0'))


def telemetry_endpoint(endpoint, option='--telemetry-endpoint'):
    """The endpoint when it is exactly http://127.0.0.1:<port> with a port 1-65535; SettingsError otherwise."""
    match = TELEMETRY_ENDPOINT_PATTERN.fullmatch(endpoint) if isinstance(endpoint, str) else None
    if not match or int(match.group(1)) > 65535:
        raise SettingsError('%s %r: adres telemetrii musi mieć postać http://127.0.0.1:<port> (port 1-65535, bez '
                            'ścieżki, użytkownika, zapytania i fragmentu)' % (option, endpoint))
    return endpoint


def snippet(endpoint):
    """The block for ~/.claude/settings.json of an interactive session; SettingsError for a bad endpoint.
    No export intervals: they are for runs that may end at any moment."""
    telemetry_endpoint(endpoint, option='--endpoint')
    env = dict(EXPORT_ENV)
    env['OTEL_EXPORTER_OTLP_ENDPOINT'] = endpoint
    env.update(NO_CONTENT_ENV)
    env['OTEL_RESOURCE_ATTRIBUTES'] = 'shop.source=interactive'
    return {'env': env}


def _request(base, method, path, timeout, body=None, headers=None):
    """(status, body bytes) of one request to base (http://127.0.0.1:<port>); OSError or HTTPException when the
    address does not answer."""
    connection = http.client.HTTPConnection('127.0.0.1', int(base.rsplit(':', 1)[1]), timeout=timeout)
    try:
        connection.request(method, path, body=body, headers=headers or {})
        response = connection.getresponse()
        return response.status, response.read()
    finally:
        connection.close()


def _why(error):
    return ' '.join(str(error).split()) or type(error).__name__   # one line, whatever the error text holds


def _gauge(value):
    """The OTLP/HTTP JSON body of ExportMetricsServiceRequest with the gauge of the check."""
    point = {'asDouble': value, 'timeUnixNano': str(time.time_ns())}
    return json.dumps({'resourceMetrics': [{
        'resource': {'attributes': [{'key': 'service.name', 'value': {'stringValue': 'shop-telemetry-check'}}]},
        'scopeMetrics': [{'scope': {'name': 'shop.telemetry.check'},
                          'metrics': [{'name': CHECK_METRIC, 'gauge': {'dataPoints': [point]}}]}]}]})


def _visible(grafana, value, request_timeout):
    """(True, None) when Prometheus has the value, (False, None) when it has not yet, (False, reason) when the
    answer is an error (Grafana down, no data source, a bad answer)."""
    path = '/api/datasources/proxy/uid/%s/api/v1/query?query=%s' % (PROMETHEUS_UID, CHECK_METRIC)
    try:
        status, body = _request(grafana, 'GET', path, request_timeout)
    except (OSError, http.client.HTTPException) as e:
        return False, 'Grafana %s nie odpowiada: %s' % (grafana, _why(e))
    if status == 404:
        return False, 'Grafana %s nie ma źródła danych prometheus (uid %s): odpowiedź 404' % (grafana, PROMETHEUS_UID)
    if status != 200:
        return False, 'Grafana %s odpowiada kodem %d na zapytanie do źródła prometheus' % (grafana, status)
    try:
        answer = json.loads(body)
        if answer['status'] != 'success':
            raise ValueError(answer.get('error', answer['status']))
        series = answer['data']['result']
        return any(float(item['value'][1]) == value for item in series), None
    except (ValueError, KeyError, TypeError, IndexError, AttributeError) as e:
        return False, 'Grafana %s: odpowiedź źródła prometheus nie jest wynikiem zapytania (%s)' % (grafana, _why(e))


def check_stack(endpoint, grafana, timeout, interval=POLL_INTERVAL, request_timeout=REQUEST_TIMEOUT, value=None):
    """(True, a line of the result) when the value sent to the OTLP endpoint shows up in Prometheus within `timeout`
    seconds; (False, the one-line reason) otherwise. The value is random unless given (an integer, so that the text
    of Prometheus and the number compare exactly)."""
    value = random.randint(10 ** 6, 10 ** 9) if value is None else value
    started = time.monotonic()
    try:
        status, _ = _request(endpoint, 'POST', '/v1/metrics', request_timeout, body=_gauge(value),
                             headers={'Content-Type': 'application/json'})
    except (OSError, http.client.HTTPException) as e:
        return False, 'punkt OTLP %s nie odpowiada: %s' % (endpoint, _why(e))
    if not 200 <= status < 300:
        return False, 'punkt OTLP %s odrzucił punkt kodem %d' % (endpoint, status)
    deadline = started + timeout
    while True:
        seen, reason = _visible(grafana, value, request_timeout)
        if reason:
            return False, reason
        if seen:
            return True, 'wartość %d metryki %s jest w Prometheusie (%s) po %.1f s' \
                % (value, CHECK_METRIC, grafana, time.monotonic() - started)
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            return False, 'po %g s brak punktu %s z wartością %d w Prometheusie (Grafana %s, źródło %s); punkt wysłano ' \
                'do %s' % (timeout, CHECK_METRIC, value, grafana, PROMETHEUS_UID, endpoint)
        time.sleep(min(interval, remaining))


class _Parser(argparse.ArgumentParser):
    def error(self, message):
        self.exit(2, '%s: %s\n' % (self.prog, message))


SESSION_ID = re.compile(r'^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$')
EPIC_NAME = re.compile(r'^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$')
WORKTREE_DIR = '--claude-worktrees-'   # in the name of a transcript directory of ~/.claude/projects
BACKFILL_DAYS = 45
TOLERANCE = 0.10        # telemetry tokens may differ from the transcript by this share (rounding, auxiliary calls)
FRESH_SECONDS = 600     # telemetry may end this long before the last message of the transcript
IDLE_GAP = 600          # a longer gap between transcript entries is a wait, not work (a foreground command ends by then)
TRUNK_BRANCHES = ('main', 'develop', 'HEAD')   # with promote/*: not the working branch of an epic
TOKEN_TYPES = (('input', 'input_tokens'), ('output', 'output_tokens'), ('cache_read', 'cache_read_input_tokens'),
               ('cache_write', 'cache_creation_input_tokens'))


def state_dir():
    return os.environ.get('SHOP_METRICS_STATE') or os.path.expanduser('~/.local/state/shop-metrics')


def projects_dir():
    return os.path.expanduser('~/.claude/projects')


def repo_project():
    """The transcript directory of this repository in ~/.claude/projects: the path of its main checkout with every
    character but letters and digits as `-`. The directories of its worktrees and of the checkouts beside it
    (`<repository>-<name>`) start with it. Git names the main checkout (the parent of the common directory), so the
    script gives the same name from every worktree; without git it is the checkout of the script."""
    here = os.path.dirname(os.path.realpath(__file__))
    try:
        root = os.path.dirname(subprocess.run(
            ['git', '-C', here, 'rev-parse', '--path-format=absolute', '--git-common-dir'],
            capture_output=True, text=True, check=True, timeout=10).stdout.strip())
    except (OSError, subprocess.SubprocessError):
        root = ''
    root = root or os.path.dirname(os.path.dirname(here)).split('/.claude/worktrees/', 1)[0]
    return re.sub(r'[^A-Za-z0-9]', '-', root)


def worktree_epic(name):
    """The epic of a worktree: its name without the trailing hash (`invoicing-admin-panel-b8c8a1` -> `invoicing-admin-panel`)."""
    return re.sub(r'-[0-9a-f]{6}$', '', name)


def branch_epic(branch):
    """The epic of a working branch: its last segment without the hash of a session branch
    (`claude/storefront-cache-a1b2c3` and `epic/storefront-cache` -> `storefront-cache`); None for main, develop,
    promote/*, a detached HEAD and a name that is not an epic name."""
    if not isinstance(branch, str) or branch in TRUNK_BRANCHES or branch.startswith('promote/'):
        return None
    epic = worktree_epic(branch.rsplit('/', 1)[-1])
    return epic if EPIC_NAME.match(epic) else None


def cwd_epic(cwd):
    match = re.search(r'/\.claude/worktrees/([^/]+)', os.path.realpath(cwd))
    return worktree_epic(match.group(1)) if match else None


def transcript_path(session_id):
    """The transcript file of a session id (ids are unique, so the project directory is not needed), or None."""
    found = glob.glob(os.path.join(projects_dir(), '*', session_id + '.jsonl'))
    return found[0] if found else None


def _parse_time(text):
    return datetime.datetime.strptime(text[:19], '%Y-%m-%dT%H:%M:%S').replace(tzinfo=datetime.timezone.utc).timestamp()


def summarize(path):
    """What the transcript (and its subagent transcripts) say about the session: first and last message time, the
    active time (the sum of the gaps between consecutive entries of all these files not longer than IDLE_GAP), the last
    working branch of the main transcript and the tokens by model and source (main, subagent). A message is counted
    once (a streamed message is written several times with the same id)."""
    seen, first, last, times, branch = {}, None, None, [], None
    files = [(path, 'main')] + [(f, 'subagent') for f in sorted(glob.glob(path[:-len('.jsonl')] + '/subagents/*.jsonl'))]
    for file, source in files:
        with open(file, encoding='utf-8', errors='replace') as handle:
            for line in handle:
                if '"usage"' not in line and '"timestamp"' not in line:
                    continue
                try:
                    entry = json.loads(line)
                except ValueError:
                    continue
                if not isinstance(entry, dict):
                    continue
                stamp = entry.get('timestamp')
                if isinstance(stamp, str) and len(stamp) >= 19:
                    first, last = min(first or stamp, stamp), max(last or stamp, stamp)
                    try:
                        times.append(_parse_time(stamp))
                    except ValueError:
                        pass
                if source == 'main' and branch_epic(entry.get('gitBranch')):
                    branch = entry['gitBranch']
                message = entry.get('message')
                if entry.get('type') == 'assistant' and isinstance(message, dict) and isinstance(message.get('usage'), dict):
                    seen[(source, message.get('id') or entry.get('uuid'))] = (message.get('model') or 'unknown', message['usage'])
    tokens = {}
    for (source, _), (model, usage) in seen.items():
        cell = tokens.setdefault(model, {}).setdefault(source, dict.fromkeys((k for k, _ in TOKEN_TYPES), 0))
        for key, field in TOKEN_TYPES:
            value = usage.get(field)
            cell[key] += value if isinstance(value, int) and value > 0 else 0
    times.sort()
    active = sum(later - earlier for earlier, later in zip(times, times[1:]) if later - earlier <= IDLE_GAP)
    return {'first': first, 'last': last, 'active_seconds': int(active), 'branch': branch, 'messages': len(seen),
            'tokens': tokens}


def write_session(session_id, epic, summary):
    """sessions/<session_id>.json in the state directory: epic (may be None) and the transcript summary."""
    directory = os.path.join(state_dir(), 'sessions')
    os.makedirs(directory, exist_ok=True)
    document = {'session_id': session_id, 'epic': epic, 'transcript': summary}
    target = os.path.join(directory, session_id + '.json')
    handle, temporary = tempfile.mkstemp(dir=directory, prefix='.' + session_id, suffix='.tmp')   # unique: parallel sessions
    with os.fdopen(handle, 'w', encoding='utf-8') as stream:
        json.dump(document, stream, ensure_ascii=False)
    os.replace(temporary, target)
    legacy = os.path.join(directory, session_id)
    if os.path.exists(legacy):
        os.remove(legacy)
    return document


def backfill(days=BACKFILL_DAYS):
    """Write the file of every session of the last `days` days that has none, whose transcript changed since or whose
    file has no active time yet. An epic already written is kept; a new one goes only to a session of this
    repository (from the working branch of the transcript, else from the worktree name, None when neither gives one):
    a branch or a worktree of another project is no epic of the shop. Number of files written. Time = last message, not the modification time of the file (an
    update of the app may touch old transcripts)."""
    count, since, repo = 0, time.time() - days * 86400, repo_project()
    for path in glob.glob(os.path.join(projects_dir(), '*', '*.jsonl')):
        session_id = os.path.basename(path)[:-len('.jsonl')]
        if not SESSION_ID.match(session_id) or os.path.getmtime(path) < since:
            continue
        target = os.path.join(state_dir(), 'sessions', session_id + '.json')
        project = os.path.basename(os.path.dirname(path))
        ours, previous = project.startswith(repo), None
        try:
            with open(target, encoding='utf-8') as handle:
                written = json.load(handle)
            previous = written.get('epic')
            if 'active_seconds' in written['transcript'] and os.path.getmtime(target) >= os.path.getmtime(path):
                continue
        except (OSError, ValueError, AttributeError, KeyError, TypeError):
            pass
        summary, epic = summarize(path), previous
        if ours and not epic:
            epic = branch_epic(summary['branch']) or (
                worktree_epic(project.split(WORKTREE_DIR, 1)[1]) if WORKTREE_DIR in project else None)
        write_session(session_id, epic if epic and EPIC_NAME.match(epic) else None, summary)
        count += 1
    return count


def _query(grafana, expr, request_timeout=REQUEST_TIMEOUT):
    """The result list of an instant query to Prometheus through Grafana; OSError or ValueError when it fails."""
    path = '/api/datasources/proxy/uid/%s/api/v1/query?query=%s' % (PROMETHEUS_UID, urllib.parse.quote(expr))
    status, body = _request(grafana, 'GET', path, request_timeout)
    if status != 200:
        raise ValueError('Grafana %s odpowiada kodem %d' % (grafana, status))
    return json.loads(body)['data']['result']


def check_session(grafana, session_id, summary, epic):
    """[(name, verdict, detail)] with verdict ok / fail / info. What is compared with the transcript (tokens by model
    and source, last message time) is checked; the cost in USD comes from the counters of Prometheus and has no
    independent source, so it is only present or absent and says so. The time is the transcript's."""
    selector = '{session_id="%s"}' % session_id
    # increase(... anchored), not last_over_time: a counter that restarts (the stack or the app restarted) is summed
    # over its parts, which matches the transcript, while the last value is only the last part.
    rows = lambda metric, by: _query(grafana, 'sum by (%s)(increase(%s%s[60d] anchored))' % (by, metric, selector))
    tokens = rows('claude_code_token_usage_tokens_total', 'model, query_source')
    cost = rows('claude_code_cost_usage_USD_total', 'model, query_source, effort')
    mapped = _query(grafana, 'max by (epic)(ash_session_epic%s)' % selector)
    number = lambda rs, **m: sum(float(r['value'][1]) for r in rs if all(r['metric'].get(k) == v for k, v in m.items()))
    checks = []
    checks.append(('epik', 'ok' if mapped and epic and mapped[0]['metric']['epic'] == epic else 'fail',
                   'w Grafanie: %s' % (mapped[0]['metric']['epic'] if mapped else 'brak')))
    expected = {(m, src): sum(c.values()) for m, by_source in summary['tokens'].items() for src, c in by_source.items()}
    for source in ('main', 'subagent'):
        want = sum(v for (m, src), v in expected.items() if src == source)
        have = number(tokens, query_source=source)
        if want == 0 and have == 0:
            checks.append(('tokeny: %s' % source, 'info', 'brak wywołań'))
        elif have == 0:
            checks.append(('tokeny: %s' % source, 'fail', 'brak w telemetrii, transkrypt: %d' % want))
        else:
            ratio = have / want if want else float('inf')
            ok = abs(ratio - 1) <= TOLERANCE
            checks.append(('tokeny: %s' % source, 'ok' if ok else 'fail',
                           'telemetria %d, transkrypt %d (%.0f%%)' % (have, want, 100 * ratio)))
    # A model without tokens (`<synthetic>`: messages the app writes itself, such as a usage limit) has no value.
    models = {m for (m, _), count in expected.items() if count > 0}
    missing = sorted(m for m in models if number(cost, model=m) <= 0)
    checks.append(('model i wartość', 'fail' if missing else 'info',
                   'brak wartości dla: %s' % ', '.join(missing) if missing else
                   'wartość USD jest, ale nie ma niezależnego źródła do porównania: %s' % ', '.join(sorted(models))))
    efforts = sorted({r['metric'].get('effort') or '' for r in cost} - {''})
    checks.append(('effort', 'ok' if efforts else 'fail', ', '.join(efforts) or 'brak'))
    if summary['last']:
        latest = _query(grafana, 'max(max_over_time(timestamp(claude_code_token_usage_tokens_total%s)[60d:1m]))' % selector)
        gap = _parse_time(summary['last']) - float(latest[0]['value'][1]) if latest else None
        checks.append(('aktualność', 'ok' if gap is not None and gap <= FRESH_SECONDS else 'fail',
                       'telemetria kończy się %d s przed ostatnią wiadomością' % gap if gap is not None else 'brak próbek'))
    seconds = _parse_time(summary['last']) - _parse_time(summary['first']) if summary['first'] else 0
    checks.append(('czas', 'info', 'transkrypt: %d min od pierwszej do ostatniej wiadomości, w tym %d min pracy (odstępy '
                   'między wpisami do %d min)' % (seconds / 60, summary['active_seconds'] / 60, IDLE_GAP / 60)))
    return checks


def session_command(args, cwd):
    """Exit code: 0 no check failed, 1 a check failed or something could not be established."""
    grafana = telemetry_endpoint(args.grafana, option='--grafana')
    session_id = args.session or os.environ.get('CLAUDE_CODE_SESSION_ID')
    if not session_id or not SESSION_ID.match(session_id):
        print('telemetry: nie ustalono sesji (brak CLAUDE_CODE_SESSION_ID, podaj --session)', file=sys.stderr)
        return 1
    path = transcript_path(session_id)
    if not path:
        print('telemetry: brak transkryptu sesji %s w %s' % (session_id, projects_dir()), file=sys.stderr)
        return 1
    summary = summarize(path)
    epic = args.epic or branch_epic(summary['branch']) or cwd_epic(cwd)
    if not epic or not EPIC_NAME.match(epic):
        print('telemetry: nie ustalono epiku (brak gałęzi roboczej w transkrypcie i worktree; podaj --epic NAZWA)',
              file=sys.stderr)
        return 1
    document = write_session(session_id, epic, summary)
    filled = backfill()
    deadline, checks = time.time() + args.timeout, []
    while time.time() < deadline:
        try:
            checks = check_session(grafana, session_id, document['transcript'], epic)
        except (OSError, http.client.HTTPException, ValueError, KeyError, TypeError, IndexError) as e:
            checks = [('Grafana', 'fail', '%s: %s' % (grafana, _why(e)))]
        if all(verdict != 'fail' for _, verdict, _ in checks):
            break
        time.sleep(POLL_INTERVAL)
    for name, verdict, detail in checks:
        print('%-4s %s: %s' % (verdict.upper(), name, detail))
    failed = [name for name, verdict, _ in checks if verdict == 'fail']
    print('telemetry: sesja %s, epik %s; uzupełniono pliki %d sesji (epik z gałęzi transkryptu, tokeny i czas z '
          'transkryptu)' % (session_id[:8], epic, filled))
    if failed:
        print('telemetry: BRAKI lub rozbieżności: %s. Telemetrii Prometheusa nie da się uzupełnić wstecz; tokeny sesji są na '
              'dashboardzie z transkryptu, wartości USD brak.' % ', '.join(failed), file=sys.stderr)
        return 1
    print('telemetry: sprawdzono zgodność tokenów z transkryptem (±%d%%), aktualność, epik i obecność modelu, wartości i '
          'effortu; wartość USD pochodzi z liczników Prometheusa i nie ma niezależnego źródła, więc nie jest '
          'zweryfikowana; czas pracy jest liczony z transkryptu.' % (100 * TOLERANCE))
    return 0


def _seconds(text):
    try:
        value = float(text)
    except ValueError:
        raise argparse.ArgumentTypeError('%r nie jest liczbą sekund' % text)
    if not math.isfinite(value) or value <= 0:
        raise argparse.ArgumentTypeError('%r: limit czasu musi być dodatni i skończony' % text)
    return value


def build_parser():
    parser = _Parser(prog='telemetry.py', description='Telemetry of Claude Code in the local stack')
    commands = parser.add_subparsers(dest='command', required=True, parser_class=_Parser)
    snippet_parser = commands.add_parser('snippet', help='JSON block for ~/.claude/settings.json')
    snippet_parser.add_argument('--endpoint', default=DEFAULT_TELEMETRY_ENDPOINT)
    check_parser = commands.add_parser('check', help='a point through the stack')
    check_parser.add_argument('--endpoint', default=DEFAULT_TELEMETRY_ENDPOINT)
    check_parser.add_argument('--grafana', default=DEFAULT_GRAFANA)
    check_parser.add_argument('--timeout', type=_seconds, default=DEFAULT_TIMEOUT)
    session_parser = commands.add_parser('session', help='assign this session to its epic and check its metrics in Grafana')
    session_parser.add_argument('--grafana', default=DEFAULT_GRAFANA)
    session_parser.add_argument('--epic', help='default: the last working branch of the transcript, else the worktree name')
    session_parser.add_argument('--session', help='default: CLAUDE_CODE_SESSION_ID of the running session')
    session_parser.add_argument('--timeout', type=_seconds, default=DEFAULT_TIMEOUT)
    return parser


def main(argv=None):
    args = build_parser().parse_args(argv)
    try:
        if args.command == 'snippet':
            print(json.dumps(snippet(args.endpoint), indent=2))
            return 0
        if args.command == 'session':
            return session_command(args, os.getcwd())
        endpoint = telemetry_endpoint(args.endpoint, option='--endpoint')
        grafana = telemetry_endpoint(args.grafana, option='--grafana')
        ok, message = check_stack(endpoint, grafana, args.timeout)
    except SettingsError as e:
        print('telemetry: %s' % _why(e), file=sys.stderr)
        return 2
    print('telemetry: %s' % message, file=sys.stdout if ok else sys.stderr)
    return 0 if ok else 1


if __name__ == '__main__':
    sys.exit(main())
