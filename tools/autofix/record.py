"""The record of an autofix issue: the only form in which data of Sentry and Grafana reach GitHub and the agent
(docs/features/observability-autofix/spec.md, "Rekord"). Python 3.9+, standard library only.

Every field has a pattern; a field that does not match is dropped, never cut or escaped. Exception messages,
breadcrumbs, tags other than correlation_id, request and user data are never read. A frame survives only with a path
that is a source file of the repository, and its function name only when every identifier of it is a name that file
declares. The exception type survives only when the API logged that class in the request of the event (Loki), when it is a
built-in error type or when every identifier of it is declared in a file of the frames. The collector builds records
with sentry_record() and grafana_record(); the gate
(tools/agent-security/github_trust.py autofix) reads them back with parse_body() and validates them again.

The issue body is render_body(record, state): a machine line `<!-- autofix {...} -->` (record and the collector's
state as JSON) followed by a table for people. The body is a pure function of record and state, so a run that changes
nothing writes nothing.
"""
import functools
import json
import os
import re

SENTRY_PROJECTS = ('api', 'store', 'admin')
LEVELS = ('fatal', 'error', 'warning', 'info', 'debug')
GRAFANA_LABELS = ('alertname', 'severity', 'namespace', 'container', 'deployment', 'job', 'pod', 'queue')
MAX_FRAMES = 20
SENTRY_ISSUE_URL = 'https://worf.sentry.io/issues/%s/'
GRAFANA_ALERTS_URL = 'https://cosmiccinnamon1835.grafana.net/alerting/list?search=%s'

TIME = re.compile(r'^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$')
SHA = re.compile(r'^[0-9a-f]{40}$')
UUID = re.compile(r'^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$')
SENTRY_ID = re.compile(r'^[0-9]{1,20}$')
SHORT_ID = re.compile(r'^[A-Z][A-Z0-9]{0,19}-[A-Z0-9]{1,10}$')
EXCEPTION_TYPE = re.compile(r'^[A-Za-z_][A-Za-z0-9_\\.]{0,199}$')
FUNCTION = re.compile(r'^[A-Za-z_${][A-Za-z0-9_$\\:.<>{}-]{0,199}$')
PATH = re.compile(r'^apps/(api|store|admin)/[A-Za-z0-9_.@()\[\]/-]{1,300}$')
FINGERPRINT = re.compile(r'^[0-9a-f]{16}$')
NAME = re.compile(r'^[A-Za-z0-9_.:-]{1,100}$')
LABEL_VALUE = re.compile(r'^[A-Za-z0-9_.:/-]{1,100}$')
SESSION_URL = re.compile(r'^https://claude\.ai/code/(cse|session)_[A-Za-z0-9]{1,64}$')
MACHINE_LINE = re.compile(r'^<!-- autofix (\{.*\}) -->$', re.M)
IDENTIFIER = re.compile(r'[A-Za-z_$][A-Za-z0-9_$]*')
# Words that the runtimes add to the name of a frame and the source does not spell: a PHP closure
# (App\\Foo::{closure}, {closure:App\\Foo::bar():12}) and an anonymous JavaScript function (<anonymous>).
GENERATED_NAMES = frozenset(('closure', 'anonymous'))
# Error types of the runtimes (PHP, JavaScript and the browser), which no file of the repository declares.
BUILTIN_TYPES = frozenset((
    'Error', 'TypeError', 'RangeError', 'ReferenceError', 'SyntaxError', 'EvalError', 'URIError', 'AggregateError',
    'DOMException', 'AbortError', 'ErrorException', 'Exception', 'RuntimeException', 'LogicException',
    'InvalidArgumentException', 'DomainException', 'UnexpectedValueException', 'OutOfRangeException',
    'OutOfBoundsException', 'LengthException', 'OverflowException', 'UnderflowException', 'BadFunctionCallException',
    'BadMethodCallException', 'ValueError', 'ArithmeticError', 'DivisionByZeroError', 'ArgumentCountError',
    'JsonException'))
# The files a frame of application code can be in: a source file under the code directories of its project, not a test
# (any other file, such as a document, a lock file or a test, is no frame and grounds no name).
SOURCE_SUFFIXES = ('.php', '.ts', '.tsx', '.js', '.jsx', '.mjs', '.cjs', '.vue')
SOURCE_DIRS = {'api': ('apps/api/src/',), 'store': ('apps/store/src/', 'apps/store/app/'), 'admin': ('apps/admin/src/',)}
TEST_FILE = re.compile(r'(^|/)(tests?|__tests__)/|\.(test|spec)\.[a-z]+$')
# The names a source file declares: the only words that ground a name of a frame. Every other word of a file (a
# comment, a string, a UI text, a call) can be prose, and stripping comments and strings is no tokenizer (a regular
# expression literal or a multi-line string turns them inside out), so only declarations count: the namespace, a class,
# interface, trait, enum, type, function or variable after its keyword; a method or a function-valued field or property
# on a line of its own. A comment line (and in a Vue file everything outside its <script> blocks) declares nothing.
_KEYWORD_DECLARATION = r'\b(?:%s)[ \t]+([A-Za-z_$][\w$\\]*)'
DECLARED_PHP = re.compile(_KEYWORD_DECLARATION % 'namespace|class|interface|trait|enum|function|const')
DECLARED_JS = re.compile(_KEYWORD_DECLARATION % r'namespace|class|interface|enum|type|function\*?|const|let|var')
DECLARED = (
    re.compile(r'^[ \t]*(?:(?:public|private|protected|static|async|readonly|override|abstract|final|get|set)[ \t]+)*'
               r'(?!(?:if|elseif|else|for|foreach|while|do|switch|catch|with|return|function)\b)'
               r'([A-Za-z_$][\w$]*)[ \t]*(?:<[^>\n]*>)?\([^;\n]*\)[^;\n]*\{[ \t]*$', re.M),
    re.compile(r'^[ \t]*(?:(?:public|private|protected|static|readonly)[ \t]+)*([A-Za-z_$][\w$]*)[ \t]*[:=][ \t]*'
               r'(?:async[ \t]+)?(?:function\b|\([^)\n]*\)[ \t]*(?::[^=\n]+)?=>|[A-Za-z_$][\w$]*[ \t]*=>)', re.M),
)
COMMENT_LINE = re.compile(r'^[ \t]*(?://|/\*|\*).*$', re.M)
COMMENT_LINE_PHP = re.compile(r'^[ \t]*(?://|/\*|\*|#).*$', re.M)
VUE_SCRIPT = re.compile(r'<script\b[^>]*>(.*?)</script>', re.S)

# Where the frames of each project live in the repository: Sentry gives the path inside the image (api: /app/src/...,
# shown as /src/...) or a source-map URL (store, admin: app:///..., webpack://.../src/..., ./src/...).
SOURCE_ROOTS = {'api': 'apps/api', 'store': 'apps/store', 'admin': 'apps/admin'}
URL_PREFIX = re.compile(r'^(?:app://|webpack://[^/]*|file://)')


def _int(value, low=0, high=10 ** 12):
    return value if isinstance(value, int) and not isinstance(value, bool) and low <= value <= high else None


def _match(pattern, value):
    return value if isinstance(value, str) and pattern.match(value) else None


def time(value):
    """An ISO time of Sentry or Grafana as YYYY-MM-DDTHH:MM:SSZ, or None. Fractions and +00:00 are accepted."""
    if not isinstance(value, str):
        return None
    match = re.match(r'^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.\d{1,9})?(Z|\+00:00)$', value)
    return match.group(1) + 'Z' if match else None


def repo_path(project, filename, root):
    """The repository path of a frame file, or None when it is not a file of the project in the checkout at root."""
    if project not in SOURCE_ROOTS or not isinstance(filename, str) or len(filename) > 400:
        return None
    path = URL_PREFIX.sub('', filename)
    while path.startswith('./') or path.startswith('/'):
        path = path[2:] if path.startswith('./') else path[1:]
    if path.startswith('app/') and project == 'api':
        path = path[len('app/'):]
    path = '%s/%s' % (SOURCE_ROOTS[project], path)
    if not PATH.match(path) or not path.endswith(SOURCE_SUFFIXES) or not path.startswith(SOURCE_DIRS[project]) \
            or TEST_FILE.search(path) or any(part in ('', '.', '..') for part in path.split('/')):
        return None
    return path if os.path.isfile(os.path.join(root, path)) else None


@functools.lru_cache(maxsize=256)
def _words(file):
    """The identifiers of the names a source file of the checkout declares (DECLARED_PHP or DECLARED_JS, DECLARED)."""
    try:
        with open(file, encoding='utf-8', errors='replace') as stream:
            text = stream.read()
    except OSError:
        return frozenset()
    if file.endswith('.vue'):
        text = '\n'.join(VUE_SCRIPT.findall(text))
    text = (COMMENT_LINE_PHP if file.endswith('.php') else COMMENT_LINE).sub('', text)
    patterns = (DECLARED_PHP if file.endswith('.php') else DECLARED_JS,) + DECLARED
    return frozenset(word for pattern in patterns for name in pattern.findall(text)
                     for word in IDENTIFIER.findall(name))


def grounded_function(function, path, root):
    """Whether every identifier of a frame's function name is declared in the frame's file. The pattern alone lets
    through any text spelled as identifiers (an instruction with underscores for spaces, from a forged event of the
    public DSN); a name made only of names the file declares carries no prose."""
    if not _match(FUNCTION, function):
        return False
    words = _words(os.path.join(root, path))
    return all(token in words or token in GENERATED_NAMES for token in IDENTIFIER.findall(function))


def grounded_type(exception_type, frames, root):
    """Whether an exception type without a Loki confirmation is a built-in error type or every identifier of it is
    declared in one file of the frames. Without it the type is any text of the public DSN spelled as identifiers, which
    would reach the public issue title and the fix session."""
    if exception_type in BUILTIN_TYPES:
        return True
    tokens = IDENTIFIER.findall(exception_type)
    return any(all(token in _words(os.path.join(root, frame['path'])) for token in tokens) for frame in frames)


def _frame(frame, project, root):
    path = frame.get('path')
    if not (isinstance(path, str) and PATH.match(path) and path.startswith(SOURCE_ROOTS.get(project, '-') + '/')
            and repo_path(project, path[len(SOURCE_ROOTS[project]) + 1:], root) == path):
        return None
    result = {'path': path}
    if grounded_function(frame.get('function'), path, root):
        result['function'] = frame['function']
    if _int(frame.get('line'), 1, 10 ** 6):
        result['line'] = frame['line']
    return result


def validate(record, root):
    """A copy of record with only the fields that match their patterns (the frames checked against root)."""
    if not isinstance(record, dict):
        return None
    source = record.get('source')
    if source == 'sentry':
        project = record.get('project') if record.get('project') in SENTRY_PROJECTS else None
        if not _match(SENTRY_ID, record.get('id')) or project is None:
            return None
        out = {'source': 'sentry', 'id': record['id'], 'project': project}
        checks = {'short_id': lambda v: _match(SHORT_ID, v), 'level': lambda v: v if v in LEVELS else None,
                  'count': lambda v: _int(v), 'first_seen': lambda v: _match(TIME, v),
                  'last_seen': lambda v: _match(TIME, v), 'release': lambda v: _match(SHA, v),
                  'exception_type': lambda v: _match(EXCEPTION_TYPE, v),
                  'correlation_id': lambda v: _match(UUID, v), 'loki': lambda v: v if isinstance(v, bool) else None}
        for key, check in checks.items():
            if check(record.get(key)) is not None:
                out[key] = record[key]
        frames = record.get('frames')
        if isinstance(frames, list):
            kept = [f for f in (_frame(f, project, root) for f in frames[:MAX_FRAMES] if isinstance(f, dict)) if f]
            if kept:
                out['frames'] = kept
        if 'exception_type' in out and out.get('loki') is not True \
                and not grounded_type(out['exception_type'], out.get('frames', []), root):
            del out['exception_type']
        return out
    if source == 'grafana':
        if not _match(FINGERPRINT, record.get('fingerprint')):
            return None
        out = {'source': 'grafana', 'fingerprint': record['fingerprint']}
        if _match(NAME, record.get('rule')):
            out['rule'] = record['rule']
        labels = record.get('labels')
        if isinstance(labels, dict):
            kept = {k: v for k, v in labels.items() if k in GRAFANA_LABELS and _match(LABEL_VALUE, v)}
            if kept:
                out['labels'] = dict(sorted(kept.items()))
        for key in ('fired_at', 'resolved_at'):
            if _match(TIME, record.get(key)):
                out[key] = record[key]
        if _int(record.get('fire_count'), 1):
            out['fire_count'] = record['fire_count']
        return out
    return None


def key(record):
    """The source key of a record: one source is one issue forever."""
    return 'sentry:%s' % record['id'] if record['source'] == 'sentry' else 'grafana:%s' % record['fingerprint']


def sentry_record(issue, event, root, loki=None):
    """The record of a Sentry issue (organization issues API) and its latest event (events/latest)."""
    project = (issue.get('project') or {}).get('slug')
    record = {'source': 'sentry', 'id': str(issue.get('id', '')), 'project': project,
              'short_id': issue.get('shortId'), 'level': issue.get('level'),
              'count': int(issue['count']) if str(issue.get('count', '')).isdigit() else None,
              'first_seen': time(issue.get('firstSeen')), 'last_seen': time(issue.get('lastSeen'))}
    event = event if isinstance(event, dict) else {}
    release = event.get('release')
    record['release'] = release.get('version') if isinstance(release, dict) else release
    tags = event.get('tags') if isinstance(event.get('tags'), list) else []
    record['correlation_id'] = next((t.get('value') for t in tags
                                     if isinstance(t, dict) and t.get('key') == 'correlation_id'), None)
    exception = _exception(event)
    if exception:
        record['exception_type'] = exception.get('type')
        stacktrace = exception.get('stacktrace') if isinstance(exception.get('stacktrace'), dict) else {}
        frames = [f for f in (stacktrace.get('frames') or []) if isinstance(f, dict) and f.get('inApp')]
        record['frames'] = []
        for frame in reversed(frames):    # Sentry lists the outermost frame first; the record starts at the throw
            path = repo_path(project, frame.get('filename') or frame.get('absPath'), root)
            if path:
                record['frames'].append({'path': path, 'function': frame.get('function'), 'line': frame.get('lineNo')})
            if len(record['frames']) == MAX_FRAMES:
                break
    if loki is not None:
        record['loki'] = loki
    return validate(record, root)


def exception_type(event):
    """The exception type of a Sentry event as it came, when it matches its pattern (before the record grounds it)."""
    exception = _exception(event if isinstance(event, dict) else {})
    return _match(EXCEPTION_TYPE, exception.get('type')) if exception else None


def _exception(event):
    for entry in event.get('entries') or []:
        if isinstance(entry, dict) and entry.get('type') == 'exception':
            values = (entry.get('data') or {}).get('values') or []
            values = [v for v in values if isinstance(v, dict)]
            if values:
                return values[-1]    # the last value is the exception that was thrown, the others its causes
    return None


def grafana_record(alert, rule_names):
    """The record of an active alert of the alertmanager API of Grafana (fire_count and resolved_at are the
    collector's)."""
    labels = alert.get('labels') if isinstance(alert.get('labels'), dict) else {}
    rule = labels.get('alertname')
    record = {'source': 'grafana', 'fingerprint': alert.get('fingerprint'),
              'rule': rule if rule in rule_names else None, 'labels': labels,
              'fired_at': time(alert.get('startsAt')), 'fire_count': 1}
    return validate(record, '.')


# ---------------------------------------------------------------- the issue body

def empty_state():
    return {'attempt': 0, 'fires': [], 'session': None, 'pr': None, 'resolved_release': None, 'regression': None}


def validate_state(state):
    """The collector's state with every field checked (a field that does not match takes its empty value)."""
    state = state if isinstance(state, dict) else {}
    out = empty_state()
    out['attempt'] = _int(state.get('attempt'), 0, 1000) or 0
    fires = state.get('fires') if isinstance(state.get('fires'), list) else []
    out['fires'] = [{'attempt': f['attempt'], 'at': f['at']} for f in fires
                    if isinstance(f, dict) and _int(f.get('attempt'), 1, 1000) and _match(TIME, f.get('at'))]
    out['session'] = _match(SESSION_URL, state.get('session'))
    out['pr'] = _int(state.get('pr'), 1)
    out['resolved_release'] = _match(SHA, state.get('resolved_release'))
    regression = state.get('regression')
    if isinstance(regression, dict) and _int(regression.get('attempt'), 1, 1000) \
            and _match(SHA, regression.get('release')):
        out['regression'] = {'attempt': regression['attempt'], 'release': regression['release']}
    return out


def title(record):
    if record['source'] == 'sentry':
        name = record.get('short_id') or record['id']
        return '[autofix] Sentry %s: %s' % (name, record.get('exception_type') or 'błąd %s' % record['project'])
    return '[autofix] Grafana: %s' % (record.get('rule') or record['fingerprint'])


def render_body(record, state):
    machine = json.dumps({'record': record, 'state': state}, ensure_ascii=True, sort_keys=True, separators=(',', ':'))
    machine = machine.replace('<', '\\u003c').replace('>', '\\u003e').replace('&', '\\u0026')    # never closes the comment
    lines = ['<!-- autofix %s -->' % machine, '',
             'Zgłoszenie założone przez kolektor autofix (`docs/features/observability-autofix/spec.md`). '
             'Treść należy do kolektora: zmiany ręczne nadpisze następny przebieg.', '',
             '| Pole | Wartość |', '|---|---|']
    if record['source'] == 'sentry':
        rows = [('Źródło', 'Sentry, projekt `%s`' % record['project']),
                ('Błąd', '[%s](%s)' % (record.get('short_id') or record['id'], SENTRY_ISSUE_URL % record['id']))]
        for label, field in (('Poziom', 'level'), ('Zdarzenia (7 dni)', 'count'), ('Pierwsze', 'first_seen'),
                             ('Ostatnie', 'last_seen'), ('Wydanie', 'release'), ('Wyjątek', 'exception_type'),
                             ('correlation_id', 'correlation_id')):
            if field in record:
                rows.append((label, '`%s`' % record[field]))
        if 'loki' in record:
            rows.append(('Potwierdzenie w Loki', 'tak' if record['loki'] else 'nie'))
    else:
        rows = [('Źródło', 'alert Grafany'),
                ('Reguła', '[%s](%s)' % (record.get('rule') or '?', GRAFANA_ALERTS_URL % (record.get('rule') or ''))),
                ('Fingerprint', '`%s`' % record['fingerprint'])]
        for name, value in (record.get('labels') or {}).items():
            rows.append(('Etykieta `%s`' % name, '`%s`' % value))
        for label, field in (('Odpalenie', 'fired_at'), ('Ustąpienie', 'resolved_at'), ('Liczba odpaleń', 'fire_count')):
            if field in record:
                rows.append((label, '`%s`' % record[field]))
    if state['attempt']:
        rows.append(('Próba', str(state['attempt'])))
        rows.append(('Wywołania', ', '.join('%d: %s' % (f['attempt'], f['at']) for f in state['fires']) or '-'))
    if state['session']:
        rows.append(('Sesja', state['session']))
    if state['pr']:
        rows.append(('PR', '#%d' % state['pr']))
    if state['resolved_release']:
        rows.append(('Rozwiązany w Sentry w wydaniu', '`%s`' % state['resolved_release']))
    if state['regression']:
        rows.append(('Powrót błędu', 'próba %d, wydanie `%s`' % (state['regression']['attempt'],
                                                                 state['regression']['release'])))
    lines += ['| %s | %s |' % row for row in rows]
    frames = record.get('frames') or []
    if frames:
        lines += ['', 'Stos (od miejsca rzucenia, tylko kod aplikacji):', '']
        lines += ['- `%s%s`%s' % (f['path'], ':%d' % f['line'] if 'line' in f else '',
                                   ' `%s`' % f['function'] if 'function' in f else '') for f in frames]
    return '\n'.join(lines) + '\n'


def parse_body(body, root):
    """(record, state) of an issue body, both validated again; (None, None) when the body has no valid machine line."""
    if not isinstance(body, str):
        return None, None
    match = MACHINE_LINE.search(body)
    if not match:
        return None, None
    try:
        data = json.loads(match.group(1))
    except ValueError:
        return None, None
    if not isinstance(data, dict):
        return None, None
    record = validate(data.get('record'), root)
    return (record, validate_state(data.get('state'))) if record else (None, None)
