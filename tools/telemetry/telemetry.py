#!/usr/bin/env python3
"""Telemetry of Claude Code in the local stack (spec docs/features/telemetry/spec.md). Python 3.9+, standard
library only.

  telemetry.py snippet [--endpoint URL]
  telemetry.py check [--endpoint URL] [--grafana URL] [--timeout S]
  telemetry.py session [--session ID]

snippet: prints the JSON block with the key `env` for ~/.claude/settings.json of interactive sessions (the export
variables and OTEL_LOG_*=0, ash.source=interactive, no export intervals); writes nothing.
The endpoint is only http://127.0.0.1:<port> (default: DEFAULT_TELEMETRY_ENDPOINT).

check: sends the gauge shop_telemetry_check with a random value to the OTLP endpoint (OTLP/HTTP, JSON) and asks
Prometheus every 2 s through the Grafana proxy of the data source with the uid `prometheus` (the anonymous Viewer,
GET <grafana>/api/datasources/proxy/uid/prometheus/api/v1/query) until the value shows up or --timeout (default 60 s)
passes. Both addresses are only http://127.0.0.1:<port> (defaults: the endpoint 4318 and Grafana 3030 of the stack
agent-observability). Exit 0 when the value is visible; exit 1 with one line on stderr when the OTLP endpoint is
closed or answers with an error, Grafana is down or answers with an error, there is no data source `prometheus`, or
the point is not there in time (the line says which address and what does not answer).

session: the command that runs when a session ends (the target `make session-end` of the repository); it needs no
stack. The session is CLAUDE_CODE_SESSION_ID (or --session), its transcript is ~/.claude/projects/*/<id>.jsonl. The
epic is the work the session is counted under, from the branches of the transcript (gitBranch): <name> of the last
branch `epic/<name>`; without one the name of the last other work branch (fix/*, chore/*, docs/*); without one the
branch of the session itself (claude/*). main, develop, promote/*, sync/* and a detached HEAD name no work. A session
without a work branch of its own that another session launched (the entry `derived-from` of its transcript) is counted
under the epic of that session, when that one has a branch `epic/<name>`; nothing else links sessions. Writes
sessions/<id>.json in the shop-metrics state directory (epic, and from the transcript and its subagent transcripts:
the project, the name of the directory the session started in without the worktree part; the tokens by model and
source; the first and last message time; the active time, the sum of the gaps between consecutive entries not longer
than 10 minutes; the number of compactions; and for a session that started in this repository the block ash: the ASH
project `shop` and version, the last ash-v<x.y> tag of the repository created before the first message, or null; the
exporter of the stack shows them as ash_session_epic and ash_session_transcript_*, so the dashboard "ASH: sesje" has the
session under its ASH project, version and epic even when the telemetry lacks it), writes the same file for the sessions
of the last 45 days that have none, whose file is older than the transcript or lacks a value written now, and prints one
line. It does not read Grafana: the dashboard shows the consistency of the tokens with the transcript itself. The
active-time counter of the client is not read: it adds the time the computer slept.

Exit codes: 0 success, 1 the check failed or, for `session`, the session or its transcript is unknown (the reason is
one line on stderr), 2 a usage error.
"""
import argparse
import http.client
import json
import math
import os
import random
import re
import sys
import tempfile
import time
import datetime
import functools
import glob
import subprocess

DEFAULT_TELEMETRY_ENDPOINT = 'http://127.0.0.1:4318'   # OTLP/HTTP collector of the stack
DEFAULT_GRAFANA = 'http://127.0.0.1:3030'
DEFAULT_TIMEOUT = 60.0         # seconds `check` waits for the point
POLL_INTERVAL = 2.0            # seconds between the queries of `check`
REQUEST_TIMEOUT = 5.0          # seconds of one HTTP request
PROMETHEUS_UID = 'prometheus'  # uid of the Prometheus data source in the Grafana of the stack
CHECK_METRIC = 'shop_telemetry_check'
ASH_PROJECT = 'shop'           # the ASH project of this repository in the stack (the `ash` block of a session file)
ASH_TAG = re.compile(r'ash-v[0-9]+(\.[0-9]+)*')   # an ASH version tag, matched whole (not ash-v1-final)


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
    env['OTEL_RESOURCE_ATTRIBUTES'] = 'ash.source=interactive'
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
EPIC_NAME = r'[A-Za-z0-9][A-Za-z0-9._-]{0,63}'
EPIC_BRANCH = re.compile('epic/(' + EPIC_NAME + ')')   # matched whole (fullmatch: `$` also matches before a newline)
WORK_BRANCH = re.compile(r'[A-Za-z0-9][A-Za-z0-9._/-]{0,99}')
TRUNK = re.compile(r'main|develop|HEAD|(promote|sync)/.*')   # a branch that names no work of a session
BACKFILL_DAYS = 45
IDLE_GAP = 600          # a longer gap between transcript entries is a wait, not work (a foreground command ends by then)
TOKEN_TYPES = (('input', 'input_tokens'), ('output', 'output_tokens'), ('cache_read', 'cache_read_input_tokens'),
               ('cache_write', 'cache_creation_input_tokens'))


def state_dir():
    return os.environ.get('SHOP_METRICS_STATE') or os.path.expanduser('~/.local/state/shop-metrics')


def projects_dir():
    return os.path.expanduser('~/.claude/projects')


def _git(directory, *args):
    try:
        done = subprocess.run(['git', '-C', directory] + list(args), capture_output=True, text=True, timeout=10)
    except (OSError, subprocess.SubprocessError):
        return None
    return done.stdout if done.returncode == 0 else None


ASH_UNKNOWN = object()   # ash_block: git cannot tell now; the file gets no `ash` key, so backfill writes it again


@functools.lru_cache(maxsize=None)
def checkout_of(directory):
    """The main checkout of the repository that holds `directory` (its main checkout, a worktree anywhere on the disk
    or a subdirectory of one), or None when git does not know it as a repository."""
    common = _git(directory, 'rev-parse', '--path-format=absolute', '--git-common-dir')
    return os.path.realpath(os.path.dirname(common.strip().rstrip('/'))) if common and common.strip() else None


def repo_root():
    """The main checkout of this repository (also when the script runs in a worktree), or None without git."""
    return checkout_of(os.path.dirname(os.path.abspath(__file__)))


@functools.lru_cache(maxsize=None)
def ash_tags(root):
    """[(creation time, tag)] of the ASH version tags of the repository, oldest first; None when git does not answer."""
    out = _git(root, 'for-each-ref', '--format=%(creatordate:unix) %(refname:short)', 'refs/tags/ash-v*')
    if out is None:
        return None
    tags = []
    for line in out.splitlines():
        when, _, tag = line.partition(' ')
        if when.isdigit() and ASH_TAG.fullmatch(tag):
            tags.append((int(when), tag))
    return sorted(tags)


def ash_block(start_dir, first):
    """The `ash` block of a session file: {project, version} for a session that started in this repository (its main
    checkout or a worktree, also one outside the main checkout; a symlink that leads out of the repository does not
    count), the version being the last ASH tag created before the first message (None before the first tag); None for
    a session of another project. ASH_UNKNOWN when git cannot tell now: git or the tags do not answer, or the start
    directory outside the main checkout no longer exists (a removed worktree may have been one of this repository)."""
    root = repo_root()
    if not root:
        return ASH_UNKNOWN
    if not isinstance(start_dir, str):
        return None
    here = os.path.realpath(start_dir)
    if here != root and not here.startswith(root + os.sep):
        if not os.path.isdir(here):
            return ASH_UNKNOWN
        if checkout_of(here) != root:
            return None
    tags = ash_tags(root)
    if tags is None:
        return ASH_UNKNOWN
    try:
        started = _parse_time(first)
    except (TypeError, ValueError):
        started = None
    version = None
    for when, tag in tags:
        if started is not None and when <= started:
            version = tag
    return {'project': ASH_PROJECT, 'version': version}


def branch_rank(branch):
    """How well a branch names the work of a session: 3 `epic/<name>`, 2 another work branch, 1 the branch of the
    session itself (`claude/*`), 0 a trunk, a promotion candidate, a detached HEAD and anything that is no branch name."""
    if not isinstance(branch, str) or not WORK_BRANCH.fullmatch(branch) or TRUNK.fullmatch(branch):
        return 0
    return 3 if EPIC_BRANCH.fullmatch(branch) else 1 if branch.startswith('claude/') else 2


def branch_epic(branch):
    """The epic of a session by its branch: <name> of `epic/<name>`, the whole name of another branch that names work,
    None for a branch that names none."""
    match = EPIC_BRANCH.fullmatch(branch) if isinstance(branch, str) else None
    return match.group(1) if match else branch if branch_rank(branch) else None


def launched_by(entry):
    """The id of the session that launched this one, from a `derived-from` entry of its transcript, or None."""
    origins = entry.get('sessions')
    for origin in origins if isinstance(origins, list) else []:
        if isinstance(origin, dict) and origin.get('via') == 'launch' and isinstance(origin.get('id'), str) \
                and SESSION_ID.match(origin['id']) and origin['id'] != origin.get('started'):
            return origin['id']
    return None


def session_epic(summary):
    """The epic a session is counted under: the one of its own branch (branch_epic), and for a session without a work
    branch of its own that another session launched, the epic of the `epic/<name>` branch of that session. A session
    with its own work branch, or launched by one without an epic branch, stands on its own: nothing is guessed."""
    if branch_rank(summary['branch']) < 2 and summary.get('parent'):
        path = transcript_path(summary['parent'])
        launcher = _branch(path, os.path.getmtime(path)) if path else None
        if branch_rank(launcher) == 3:
            return branch_epic(launcher)
    return branch_epic(summary['branch'])


@functools.lru_cache(maxsize=None)
def _branch(path, _modified):
    return summarize(path)['branch']


def transcript_path(session_id):
    """The transcript file of a session id (ids are unique, so the project directory is not needed), or None."""
    found = glob.glob(os.path.join(projects_dir(), '*', session_id + '.jsonl'))
    return found[0] if found else None


def _parse_time(text):
    return datetime.datetime.strptime(text[:19], '%Y-%m-%dT%H:%M:%S').replace(tzinfo=datetime.timezone.utc).timestamp()


def _start_dir(cwd):
    """The directory a session started in without the worktree part (`<checkout>/.claude/worktrees/<name>`)."""
    return cwd.split('/.claude/worktrees/', 1)[0].rstrip('/') or None


def transcript_start_dir(path):
    """_start_dir of the first entry of the main transcript with a directory, or None; reads only up to that entry."""
    with open(path, encoding='utf-8', errors='replace') as handle:
        for line in handle:
            if '"cwd"' not in line:
                continue
            try:
                entry = json.loads(line)
            except ValueError:
                continue
            if isinstance(entry, dict) and isinstance(entry.get('cwd'), str):
                return _start_dir(entry['cwd'])
    return None


def summarize(path):
    """What the transcript (and its subagent transcripts) say about the session: first and last message time, the active
    time (the sum of the gaps between consecutive entries of all these files not longer than IDLE_GAP), the tokens by
    model and source (main, subagent) and, from the main transcript, the branch that names the work best (branch_rank;
    the last one of the best rank), the start directory (start_dir: the directory of the first entry without the
    worktree part, for ash_block only) and the project (its name), the number of compactions and the session that
    launched this one (launched_by). A message is counted once (a streamed message is written several times with the
    same id)."""
    seen, first, last, times, branch, start, compactions, parent = {}, None, None, [], None, None, 0, None
    files = [(path, 'main')] + [(f, 'subagent') for f in sorted(glob.glob(path[:-len('.jsonl')] + '/subagents/*.jsonl'))]
    for file, source in files:
        with open(file, encoding='utf-8', errors='replace') as handle:
            for line in handle:
                if '"usage"' not in line and '"timestamp"' not in line and '"derived-from"' not in line:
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
                if source == 'main':
                    if 0 < branch_rank(entry.get('gitBranch')) >= branch_rank(branch):
                        branch = entry['gitBranch']
                    if start is None and isinstance(entry.get('cwd'), str):
                        start = _start_dir(entry['cwd'])
                    compactions += entry.get('type') == 'system' and entry.get('subtype') == 'compact_boundary'
                    if entry.get('type') == 'derived-from':
                        parent = launched_by(entry) or parent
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
    return {'first': first, 'last': last, 'active_seconds': int(active), 'branch': branch,
            'project': (os.path.basename(start) or None) if start else None, 'compactions': compactions,
            'parent': parent, 'messages': len(seen), 'tokens': tokens, 'start_dir': start}


def write_session(session_id, epic, summary):
    """sessions/<session_id>.json in the state directory: epic (may be None), the ASH project and version (ash_block;
    None for another project; no key for ASH_UNKNOWN) and the transcript summary. The starting
    directory itself is not written."""
    directory = os.path.join(state_dir(), 'sessions')
    os.makedirs(directory, exist_ok=True)
    summary = dict(summary)
    start_dir = summary.pop('start_dir', None)
    document = {'session_id': session_id, 'epic': epic, 'ash': ash_block(start_dir, summary.get('first')),
                'transcript': summary}
    if document['ash'] is ASH_UNKNOWN:
        del document['ash']   # no key, so that backfill writes the file again later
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
    file lacks the newest value of the summary, or lacks the ash block when ash_block can tell it now (ASH_UNKNOWN
    leaves the file as it is, so a removed start directory costs no write on every run); for a session without a work branch of its own also
    when the transcript of the session that launched it changed since (its epic may be the one of that session). The
    epic is always derived from the transcripts (session_epic); an epic written earlier is not kept. Number of files
    written. Time = last message, not the modification time of the file (an update of the app may touch old
    transcripts)."""
    count, since = 0, time.time() - days * 86400
    for path in glob.glob(os.path.join(projects_dir(), '*', '*.jsonl')):
        session_id = os.path.basename(path)[:-len('.jsonl')]
        if not SESSION_ID.match(session_id) or os.path.getmtime(path) < since:
            continue
        target = os.path.join(state_dir(), 'sessions', session_id + '.json')
        try:
            with open(target, encoding='utf-8') as handle:
                document = json.load(handle)
            written = document['transcript']
            follows = written['parent'] and branch_rank(written['branch']) < 2   # its epic may be the launcher's
            launcher = transcript_path(written['parent']) if follows else None
            if os.path.getmtime(target) >= max(os.path.getmtime(source) for source in (path, launcher) if source) \
                    and ('ash' in document or ash_block(transcript_start_dir(path), written['first']) is ASH_UNKNOWN):
                continue
        except (OSError, ValueError, AttributeError, KeyError, TypeError):
            pass
        summary = summarize(path)
        write_session(session_id, session_epic(summary), summary)
        count += 1
    return count


def session_command(args):
    """Exit code: 0 the file is written, 1 the session or its transcript could not be established."""
    session_id = args.session or os.environ.get('CLAUDE_CODE_SESSION_ID')
    if not session_id or not SESSION_ID.match(session_id):
        print('telemetry: nie ustalono sesji (brak CLAUDE_CODE_SESSION_ID, podaj --session)', file=sys.stderr)
        return 1
    path = transcript_path(session_id)
    if not path:
        print('telemetry: brak transkryptu sesji %s w %s' % (session_id, projects_dir()), file=sys.stderr)
        return 1
    summary = summarize(path)
    epic = session_epic(summary)
    write_session(session_id, epic, summary)
    filled = backfill()
    print('telemetry: sesja %s, %s; uzupełniono pliki %d sesji' % (
        session_id[:8], 'epik %s' % epic if epic else 'bez epiku (sesja bez gałęzi roboczej)', filled))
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
    session_parser = commands.add_parser('session', help='write the file of this session (epic from its branch)')
    session_parser.add_argument('--session', help='default: CLAUDE_CODE_SESSION_ID of the running session')
    return parser


def main(argv=None):
    args = build_parser().parse_args(argv)
    try:
        if args.command == 'snippet':
            print(json.dumps(snippet(args.endpoint), indent=2))
            return 0
        if args.command == 'session':
            return session_command(args)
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
