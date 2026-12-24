"""Read-only metrics of ASH epics from the telemetry session files (docs/features/ash-mcp/spec.md).

Source: the files `sessions/<id>.json` that `tools/telemetry/telemetry.py` writes (docs/features/telemetry/spec.md,
"Sesje i epiki"). Only sessions of one ASH project count (`"ash": {"project": ...}`, default `shop`); a session of
another project, one without the `ash` block and a file that cannot be read are skipped and counted. A session with no
epic counts in no epic. The optional valuation in USD comes from the Prometheus of the local telemetry stack (the same
expression as the dashboard "ASH: sesje"); without it the amount is None with the reason. Nothing here writes.

Standard library only (the module runs on the host in the script tests and in the container of the MCP server).
"""
from __future__ import annotations

import datetime
import glob
import json
import math
import os
import re
import statistics
import urllib.parse
import urllib.request

PROJECT = 'shop'
TOKEN_KINDS = ('input', 'output', 'cache_read', 'cache_write')
EPIC_NAME = re.compile(r'^[A-Za-z0-9][A-Za-z0-9._/-]{0,99}$')   # as the exporter of the stack: safe inside a PromQL string
COST_METRIC = 'claude_code_cost_usage_USD_total'
COST_NOTE = ('Wycena zużycia według cennika API, którą liczy klient Claude Code; przy abonamencie nie jest rachunkiem. '
             'Sesje sprzed telemetrii albo spoza retencji Prometheusa nie mają kwoty.')


class EpicNotFound(LookupError):
    pass


def sessions_dir():
    """SHOP_METRICS_SESSIONS, else sessions/ in the state directory of the telemetry (SHOP_METRICS_STATE, like
    telemetry.py)."""
    explicit = os.environ.get('SHOP_METRICS_SESSIONS')
    if explicit:
        return explicit
    state = os.environ.get('SHOP_METRICS_STATE') or os.path.expanduser('~/.local/state/shop-metrics')
    return os.path.join(state, 'sessions')


def _time(text):
    """An ISO 8601 time of the transcript (with Z) as an aware datetime; None when missing or malformed."""
    if not isinstance(text, str):
        return None
    try:
        value = datetime.datetime.fromisoformat(text.replace('Z', '+00:00'))
    except ValueError:
        return None
    return value if value.tzinfo else None


def _count(value):
    return value if isinstance(value, int) and not isinstance(value, bool) and value >= 0 else 0


def load_sessions(directory=None, project=PROJECT):
    """(sessions, stats). A session: id, epic (None without one), ash_version, branch, first, last (datetime),
    active_seconds, compactions, parent and tokens {model: {source: {kind: n}}}. stats: files, other_project,
    no_ash_block, unreadable."""
    directory = directory or sessions_dir()
    stats = {'files': 0, 'other_project': 0, 'no_ash_block': 0, 'unreadable': 0}
    sessions = []
    for path in sorted(glob.glob(os.path.join(directory, '*.json'))):
        stats['files'] += 1
        try:
            with open(path, encoding='utf-8') as stream:
                data = json.load(stream)
        except (OSError, ValueError):
            stats['unreadable'] += 1
            continue
        if not isinstance(data, dict) or not isinstance(data.get('transcript'), dict):
            stats['unreadable'] += 1
            continue
        if 'ash' not in data:
            stats['no_ash_block'] += 1
            continue
        ash = data['ash']
        if not isinstance(ash, dict) or ash.get('project') != project:
            stats['other_project'] += 1
            continue
        transcript = data['transcript']
        first, last = _time(transcript.get('first')), _time(transcript.get('last'))
        if first is None or last is None:
            stats['unreadable'] += 1
            continue
        epic = data.get('epic')
        sessions.append({
            'session_id': str(data.get('session_id') or os.path.basename(path)[:-5]),
            'epic': epic if isinstance(epic, str) and epic else None,
            'ash_version': ash.get('version') if isinstance(ash.get('version'), str) else None,
            'branch': transcript.get('branch') if isinstance(transcript.get('branch'), str) else None,
            'first': first,
            'last': last,
            'active_seconds': _count(transcript.get('active_seconds')),
            'compactions': _count(transcript.get('compactions')),
            'parent': transcript.get('parent') if isinstance(transcript.get('parent'), str) else None,
            'tokens': _tokens(transcript.get('tokens')),
        })
    return sessions, stats


def _tokens(raw):
    """{model: {source: {kind: n}}} with only well-formed counts."""
    result = {}
    if not isinstance(raw, dict):
        return result
    for model, sources in raw.items():
        if not isinstance(sources, dict):
            continue
        for source, kinds in sources.items():
            if isinstance(kinds, dict):
                result.setdefault(str(model), {})[str(source)] = {kind: _count(kinds.get(kind)) for kind in TOKEN_KINDS}
    return result


def _empty_tokens():
    return {kind: 0 for kind in TOKEN_KINDS}


def _add(target, kinds):
    for kind in TOKEN_KINDS:
        target[kind] += kinds.get(kind, 0)


def _iso(value):
    return value.astimezone(datetime.timezone.utc).isoformat().replace('+00:00', 'Z')


def _hours(seconds):
    return round(seconds / 3600, 2)


def summarize(sessions):
    """Totals of a group of sessions: count, first, last, lead time, active time, compactions, tokens per kind and the
    share of output tokens that subagents produced."""
    tokens, subagent_output = _empty_tokens(), 0
    for session in sessions:
        for sources in session['tokens'].values():
            for source, kinds in sources.items():
                _add(tokens, kinds)
                if source == 'subagent':
                    subagent_output += kinds['output']
    first = min(session['first'] for session in sessions)
    last = max(session['last'] for session in sessions)
    return {
        'sessions': len(sessions),
        'first': _iso(first),
        'last': _iso(last),
        'lead_time_hours': _hours((last - first).total_seconds()),
        'active_hours': _hours(sum(session['active_seconds'] for session in sessions)),
        'compactions': sum(session['compactions'] for session in sessions),
        'tokens': tokens,
        'subagent_output_share': round(subagent_output / tokens['output'], 3) if tokens['output'] else None,
        'ash_versions': sorted({session['ash_version'] for session in sessions if session['ash_version']}),
    }


def _by_epic(sessions):
    groups = {}
    for session in sessions:
        if session['epic'] is not None:
            groups.setdefault(session['epic'], []).append(session)
    return groups


def _since(text):
    """A date or time from the caller (YYYY-MM-DD or ISO 8601); a date means its midnight in UTC."""
    value = _time(text if 'T' in text else text + 'T00:00:00Z')
    if value is None:
        raise ValueError('since: oczekiwano daty YYYY-MM-DD albo czasu ISO 8601, a nie %r' % text)
    return value


def list_epics(sessions, ash_version=None, since=None, limit=30):
    """Epics newest first (by their last session), at most `limit` (1..200). ash_version: only epics with a session of
    that version; since: only epics with a session that ended at or after it."""
    if not 1 <= limit <= 200:
        raise ValueError('limit: od 1 do 200')
    threshold = _since(since) if since else None
    rows = []
    for epic, group in _by_epic(sessions).items():
        if ash_version and not any(session['ash_version'] == ash_version for session in group):
            continue
        if threshold and max(session['last'] for session in group) < threshold:
            continue
        row = summarize(group)
        row['epic'] = epic
        rows.append(row)
    rows.sort(key=lambda row: row['last'], reverse=True)
    return {'epics': rows[:limit], 'matching': len(rows),
            'sessions_without_epic': sum(1 for session in sessions if session['epic'] is None)}


def epic_metrics(sessions, epic, cost=None):
    """One epic: totals, tokens per model and source, and its sessions oldest first. cost: a callable (epic, first,
    last) -> (usd or None, note), e.g. prometheus_cost; None leaves the valuation out."""
    group = _by_epic(sessions).get(epic)
    if not group:
        raise EpicNotFound('Nie ma epiku %r w plikach sesji projektu %s' % (epic, PROJECT))
    by_model = {}
    for session in group:
        for model, sources in session['tokens'].items():
            for source, kinds in sources.items():
                _add(by_model.setdefault(model, {}).setdefault(source, _empty_tokens()), kinds)
    result = summarize(group)
    result['epic'] = epic
    result['tokens_by_model'] = by_model
    result['sessions_detail'] = [{
        'session_id': session['session_id'],
        'branch': session['branch'],
        'parent': session['parent'],
        'ash_version': session['ash_version'],
        'first': _iso(session['first']),
        'last': _iso(session['last']),
        'active_hours': _hours(session['active_seconds']),
        'compactions': session['compactions'],
        'output_tokens': sum(kinds['output'] for sources in session['tokens'].values() for kinds in sources.values()),
    } for session in sorted(group, key=lambda session: session['first'])]
    if cost is not None:
        first = min(session['first'] for session in group)
        last = max(session['last'] for session in group)
        result['cost_usd'], result['cost_note'] = cost(epic, first, last)
    return result


def compare_ash_versions(sessions):
    """Per ASH version: the epics that started under it (version of the epic's first session) and the medians per
    epic of active time, lead time, output tokens and compactions, plus the subagent share of all their output
    tokens. Epics whose first session has no version are left out and counted."""
    versions, unversioned = {}, 0
    for epic, group in _by_epic(sessions).items():
        version = min(group, key=lambda session: session['first'])['ash_version']
        if version is None:
            unversioned += 1
            continue
        versions.setdefault(version, []).append(summarize(group))
    rows = []
    for version, epics in versions.items():
        output = sum(epic['tokens']['output'] for epic in epics)
        subagent = sum(epic['tokens']['output'] * (epic['subagent_output_share'] or 0) for epic in epics)
        rows.append({
            'ash_version': version,
            'epics': len(epics),
            'median_active_hours': round(statistics.median(epic['active_hours'] for epic in epics), 2),
            'median_lead_time_hours': round(statistics.median(epic['lead_time_hours'] for epic in epics), 2),
            'median_output_tokens': int(statistics.median(epic['tokens']['output'] for epic in epics)),
            'median_compactions': statistics.median(epic['compactions'] for epic in epics),
            'subagent_output_share': round(subagent / output, 3) if output else None,
        })
    rows.sort(key=lambda row: _version_key(row['ash_version']))
    return {'versions': rows, 'epics_without_version': unversioned,
            'note': 'Mediana na epik; epik należy do wersji ASH swojej pierwszej sesji. Epiki różnią się zakresem, '
                    'więc to obserwacja trendu, nie pomiar przyczyny.'}


def _version_key(version):
    """ash-v2.10 after ash-v2.9."""
    return [int(part) if part.isdigit() else part for part in re.split(r'[.\-v]+', version) if part]


def prometheus_cost(url, project=PROJECT, timeout=5, now=None):
    """A cost callable for epic_metrics: the increase of the cost counter from 10 minutes before the epic's first
    session until now, summed over its sessions (the join with ash_session_epic, as in the dashboard). Evaluated now,
    because the exporter shows ash_session_epic from the current session files: at an earlier time the series may not
    exist yet. The counters of a session grow only while it runs, so the open end adds nothing of other work.
    (usd, note); usd None with the reason when the epic name is unsafe for PromQL, Prometheus does not answer or has no
    samples. now: a callable giving the current aware datetime (tests)."""
    clock = now or (lambda: datetime.datetime.now(datetime.timezone.utc))

    def cost(epic, first, last):
        if not EPIC_NAME.match(epic):
            return None, 'Nazwa epiku spoza wzorca eksportera; bez wyceny.'
        at = clock()
        span = int(math.ceil((at - first).total_seconds())) + 600
        query = ('sum(increase(%s[%ds] anchored) * on(session_id) group_left() max by (session_id)'
                 '(ash_session_epic{ash_project="%s",epic="%s"}))') % (COST_METRIC, span, project, epic)
        address = url.rstrip('/') + '/api/v1/query?' + urllib.parse.urlencode(
            {'query': query, 'time': '%.3f' % at.timestamp()})
        try:
            with urllib.request.urlopen(address, timeout=timeout) as response:
                body = json.load(response)
        except (OSError, ValueError) as error:
            return None, 'Prometheus nie odpowiada (%s); bez wyceny.' % error
        result = body.get('data', {}).get('result') if isinstance(body, dict) else None
        if body.get('status') != 'success' or not isinstance(result, list):
            return None, 'Prometheus zwrócił błąd: %s; bez wyceny.' % body.get('error', 'nieznany')
        if not result:
            return None, 'Brak próbek w Prometheusie dla sesji epiku. ' + COST_NOTE
        try:
            value = float(result[0]['value'][1])
        except (KeyError, IndexError, TypeError, ValueError):
            return None, 'Nieczytelna odpowiedź Prometheusa; bez wyceny.'
        return (round(value, 2) if math.isfinite(value) else None), COST_NOTE
    return cost
