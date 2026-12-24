#!/usr/bin/env python3
"""The autofix collector (docs/features/observability-autofix/spec.md). Python 3.9+, standard library and `gh`.

  collector.py [--issue N] [--root DIR]

One run: reads the unresolved errors of Sentry (environment demo, projects api, store, admin) and the active alerts
of the Grafana rules of the repository, keeps one issue per source (label `autofix`), launches the fix routine for a
qualified API error (AUTOFIX_MODE=fix), watches the attempts through their branches and pull requests, and resolves
the error in Sentry once the deployed release contains the fix. --issue N: a retry by hand of issue N (workflow_dispatch).

The only state is in the issues (lib record.py); a repeated, late or skipped run gives the same result. Every write
is a state that a repeated write keeps, in an order that a run interrupted after any write finishes on the next run.

Environment: GH_TOKEN (gh), GITHUB_REPOSITORY, AUTOFIX_MODE (off|issues|fix), SENTRY_AUTOFIX_TOKEN,
GRAFANA_AUTOFIX_TOKEN, AUTOFIX_ROUTINE_TOKEN (fix only), AUTOFIX_ROUTINE_URL, GITHUB_STEP_SUMMARY (optional).
Exit status: 0 done (refusals are in the summary), 1 a source or GitHub failed, 2 usage.
"""
import argparse
import datetime
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import record as rec  # noqa: E402

SENTRY_API = 'https://de.sentry.io/api/0'
SENTRY_ORG = 'worf'
SENTRY_ENVIRONMENT = 'demo'
GRAFANA_URL = 'https://cosmiccinnamon1835.grafana.net'
LOKI_DATASOURCE = 'grafanacloud-logs'
RULE_GROUPS = ('shop-cluster', 'shop-orders')
BOT = 'github-actions[bot]'
LABELS = ('bug', 'agent', 'autofix')
NEEDS_INFO = 'needs-info'
BRANCH = 'claude/autofix-%d-%d'

MIN_EVENTS = 3
QUALIFYING_LEVELS = ('error', 'fatal')
START_GRACE = datetime.timedelta(minutes=30)
SESSION_LIFETIME = datetime.timedelta(hours=6)
DAILY_FIRES = 3
PARALLEL_FIXES = 3
LOKI_WINDOW = datetime.timedelta(minutes=15)
TIMEOUT = 60


class CollectorError(Exception):
    """A source, GitHub or the trigger failed: the run stops; what it wrote is a state the next run continues."""


def now_utc():
    return datetime.datetime.now(datetime.timezone.utc).replace(microsecond=0)


def iso(moment):
    return moment.strftime('%Y-%m-%dT%H:%M:%SZ')


def parse_time(text):
    return datetime.datetime.strptime(text, '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=datetime.timezone.utc)


# ---------------------------------------------------------------- transports

def gh_runner(args, stdin=None):
    """stdout of `gh <args>`; a non-zero exit raises CollectorError."""
    try:
        result = subprocess.run(['gh'] + args, input=stdin, capture_output=True, text=True, timeout=TIMEOUT)
    except (OSError, subprocess.TimeoutExpired) as e:
        raise CollectorError('gh %s: %s' % (' '.join(args), e))
    if result.returncode != 0:
        raise CollectorError('gh %s: %s' % (' '.join(args), result.stderr.strip() or result.returncode))
    return result.stdout


def http_request(method, url, headers, body=None):
    """(status, headers, parsed JSON or None) of an HTTPS request; a network failure raises CollectorError."""
    data = json.dumps(body).encode() if body is not None else None
    request = urllib.request.Request(url, data=data, method=method, headers=dict(headers))
    if data is not None:
        request.add_header('Content-Type', 'application/json')
    try:
        with urllib.request.urlopen(request, timeout=TIMEOUT) as response:
            status, response_headers, raw = response.status, dict(response.headers), response.read()
    except urllib.error.HTTPError as e:
        status, response_headers, raw = e.code, dict(e.headers or {}), e.read()
    except (urllib.error.URLError, OSError) as e:
        raise CollectorError('%s %s: %s' % (method, url.split('?')[0], e))
    try:
        parsed = json.loads(raw) if raw else None
    except ValueError:
        parsed = None
    return status, response_headers, parsed


class GitHub:
    def __init__(self, repo, run=gh_runner):
        self.repo, self.run = repo, run
        self._compare = {}

    def _json(self, args, stdin=None):
        out = self.run(args, stdin)
        try:
            return json.loads(out) if out.strip() else None
        except ValueError:
            raise CollectorError('gh %s: output is not JSON' % ' '.join(args))

    def _lines(self, args):
        try:
            return [json.loads(line) for line in self.run(args).splitlines() if line.strip()]
        except ValueError:
            raise CollectorError('gh %s: output is not JSON lines' % ' '.join(args))

    def autofix_issues(self):
        """Every issue (open and closed) with the label autofix, through REST, not the search index."""
        return self._lines(['api', '--paginate', 'repos/%s/issues?labels=autofix&state=all&per_page=100' % self.repo,
                            '--jq', '.[] | select(.pull_request == null) | tojson'])

    def issue(self, number):
        return self._json(['api', 'repos/%s/issues/%d' % (self.repo, number)])

    def create_issue(self, title, body):
        payload = json.dumps({'title': title, 'body': body, 'labels': list(LABELS)})
        return self._json(['api', '-X', 'POST', 'repos/%s/issues' % self.repo, '--input', '-'], payload)

    def update_issue(self, number, **fields):
        self._json(['api', '-X', 'PATCH', 'repos/%s/issues/%d' % (self.repo, number), '--input', '-'],
                   json.dumps(fields))

    def add_label(self, number, label):
        self._json(['api', '-X', 'POST', 'repos/%s/issues/%d/labels' % (self.repo, number), '--input', '-'],
                   json.dumps({'labels': [label]}))

    def remove_label(self, number, label):
        try:
            self.run(['api', '-X', 'DELETE', 'repos/%s/issues/%d/labels/%s' % (self.repo, number, label)])
        except CollectorError as e:
            if '404' not in str(e) and 'Not Found' not in str(e):
                raise

    def comment(self, number, body):
        self._json(['api', '-X', 'POST', 'repos/%s/issues/%d/comments' % (self.repo, number), '--input', '-'],
                   json.dumps({'body': body}))

    def branch_exists(self, name):
        refs = self._json(['api', 'repos/%s/git/matching-refs/heads/%s' % (self.repo, name)]) or []
        return any(r.get('ref') == 'refs/heads/' + name for r in refs if isinstance(r, dict))

    def pull_of_branch(self, name):
        """The newest pull request from the branch (any state), or None."""
        owner = self.repo.split('/')[0]
        pulls = self._json(['api', 'repos/%s/pulls?state=all&head=%s:%s' % (self.repo, owner, name)]) or []
        pulls = [p for p in pulls if isinstance(p, dict) and (p.get('head') or {}).get('ref') == name]
        return max(pulls, key=lambda p: p['number']) if pulls else None

    def pull(self, number):
        return self._json(['api', 'repos/%s/pulls/%d' % (self.repo, number)])

    def open_autofix_pulls(self):
        pulls = self._lines(['api', '--paginate', 'repos/%s/pulls?state=open&per_page=100' % self.repo,
                             '--jq', '.[] | {number, head: .head.ref} | tojson'])
        return [p for p in pulls if str(p.get('head', '')).startswith('claude/autofix-')]

    def deployed_release(self):
        """The commit of the newest deployment of production whose latest status is success, or None."""
        deployments = self._json(['api', 'repos/%s/deployments?environment=production&per_page=20' % self.repo]) or []
        for deployment in deployments:
            statuses = self._json(['api', 'repos/%s/deployments/%d/statuses?per_page=1' % (self.repo, deployment['id'])])
            if statuses and statuses[0].get('state') == 'success':
                return deployment.get('sha')
        return None

    def contains(self, commit, release):
        """Whether release (a commit of main) contains commit: compare commit...release is ahead or identical."""
        if not rec.SHA.match(commit or '') or not rec.SHA.match(release or ''):
            return False
        pair = (commit, release)
        if pair not in self._compare:
            try:
                status = self.run(['api', 'repos/%s/compare/%s...%s' % (self.repo, commit, release), '--jq', '.status'])
            except CollectorError as e:
                if '404' in str(e) or 'Not Found' in str(e):    # a release that is no commit of the repository
                    self._compare[pair] = False
                    return False
                raise
            self._compare[pair] = status.strip() in ('ahead', 'identical')
        return self._compare[pair]


class Sentry:
    def __init__(self, token, request=http_request):
        self.headers = {'Authorization': 'Bearer %s' % token}
        self.request = request

    def _get(self, path, query=None):
        """The answer (all pages of a list), or None for 404: an issue deleted in Sentry is gone, not a failure."""
        url = '%s%s' % (SENTRY_API, path) + ('?' + urllib.parse.urlencode(query, doseq=True) if query else '')
        items = []
        while url:
            status, headers, data = self.request('GET', url, self.headers)
            if status == 404 and not items:
                return None
            if status != 200:
                raise CollectorError('Sentry GET %s: HTTP %s' % (path, status))
            if not isinstance(data, list):
                return data
            items += data
            url = _next_link(headers)
        return items

    def unresolved(self):
        """Unresolved issues of the demo environment seen in the last 7 days; `count` is the count of 7 days."""
        issues = self._get('/organizations/%s/issues/' % SENTRY_ORG,
                           {'project': '-1', 'environment': SENTRY_ENVIRONMENT, 'query': 'is:unresolved',
                            'statsPeriod': '7d', 'limit': '100'})
        return [i for i in issues or [] if (i.get('project') or {}).get('slug') in rec.SENTRY_PROJECTS]

    def issue(self, issue_id):
        return self._get('/organizations/%s/issues/%s/' % (SENTRY_ORG, issue_id))

    def latest_event(self, issue_id):
        return self._get('/organizations/%s/issues/%s/events/latest/' % (SENTRY_ORG, issue_id),
                         {'environment': SENTRY_ENVIRONMENT})

    def releases(self, issue_id):
        """{release: number of events} of the issue (the values of its tag release, one per distinct release, so a
        storm of events costs no more requests). A release that contains a fix was built after its merge, so every
        event on it came after the merge: no time window is needed."""
        values = self._get('/organizations/%s/issues/%s/tags/release/values/' % (SENTRY_ORG, issue_id),
                           {'environment': SENTRY_ENVIRONMENT}) or []
        return {v['value']: v.get('count') if isinstance(v.get('count'), int) else 0
                for v in values if isinstance(v, dict) and isinstance(v.get('value'), str)}

    def resolve(self, issue_id, project, release):
        """Resolved in release; the release is created first (Sentry refuses a release it does not know)."""
        status, _, _ = self.request('POST', '%s/organizations/%s/releases/' % (SENTRY_API, SENTRY_ORG), self.headers,
                                    {'version': release, 'projects': [project]})
        if status not in (200, 201, 208):
            raise CollectorError('Sentry release %s: HTTP %s' % (release, status))
        status, _, _ = self.request('PUT', '%s/organizations/%s/issues/%s/' % (SENTRY_API, SENTRY_ORG, issue_id),
                                    self.headers, {'status': 'resolved', 'statusDetails': {'inRelease': release}})
        if status != 200:
            raise CollectorError('Sentry resolve %s: HTTP %s' % (issue_id, status))


def _next_link(headers):
    link = next((v for k, v in headers.items() if k.lower() == 'link'), '') or ''
    for part in link.split(','):
        if 'rel="next"' in part and 'results="true"' in part:
            match = re.search(r'<([^>]+)>', part)
            if match:
                return match.group(1)
    return None


class Grafana:
    def __init__(self, token, request=http_request):
        self.headers = {'Authorization': 'Bearer %s' % token}
        self.request = request

    def _get(self, path):
        status, _, data = self.request('GET', GRAFANA_URL + path, self.headers)
        if status != 200:
            raise CollectorError('Grafana GET %s: HTTP %s' % (path.split('?')[0], status))
        return data

    def rule_names(self):
        """The alert names of the rule groups of the repository (infra/k8s alert rules)."""
        data = self._get('/api/prometheus/grafana/api/v1/rules') or {}
        groups = [g for g in (data.get('data') or {}).get('groups') or [] if g.get('name') in RULE_GROUPS]
        missing = set(RULE_GROUPS) - {g.get('name') for g in groups}
        if missing:    # lost access or a renamed group: every alert would look resolved
            raise CollectorError('Grafana: no rule group %s' % ', '.join(sorted(missing)))
        return {r.get('name') for g in groups for r in g.get('rules') or []}

    def active_alerts(self, rule_names):
        alerts = self._get('/api/alertmanager/grafana/api/v2/alerts?active=true&silenced=false&inhibited=false') or []
        return [a for a in alerts if isinstance(a, dict) and (a.get('labels') or {}).get('alertname') in rule_names]

    def in_loki(self, correlation_id, moment, exception_type=None):
        """Whether the logs of the namespace shop have, around the moment, a JSON line of the API whose correlation_id
        field is the id and, for an event with an exception, whose logged exception class is its type. The id alone
        proves nothing: a client reads it in X-Correlation-ID of its own request and a forged event of the public DSN
        can carry it. The class binds the type of the record to an exception the API threw in that request, and
        `"key":"` occurs in a JSON line only as its structure (a quote inside a value is escaped)."""
        query = '{namespace="shop"} |= `"correlation_id":"%s"`' % correlation_id
        if exception_type:    # the pattern of the type has no backtick; in the JSON line a backslash is doubled
            query += ' |= `"class":"%s"`' % exception_type.replace('\\', '\\\\')
        params = urllib.parse.urlencode({'query': query, 'limit': '1',
                                         'start': str(int((moment - LOKI_WINDOW).timestamp())) + '000000000',
                                         'end': str(int((moment + LOKI_WINDOW).timestamp())) + '000000000'})
        data = self._get('/api/datasources/proxy/uid/%s/loki/api/v1/query_range?%s' % (LOKI_DATASOURCE, params)) or {}
        return bool(((data.get('data') or {}).get('result')))


class Trigger:
    def __init__(self, url, token, request=http_request):
        self.url, self.request = url, request
        self.headers = {'Authorization': 'Bearer %s' % token, 'anthropic-version': '2023-06-01',
                        'anthropic-beta': 'experimental-cc-routine-2026-04-01'}

    def fire(self, issue, attempt):
        """The session URL, or None when the call failed: the branch, not the answer, shows that a session started."""
        try:
            status, _, data = self.request('POST', self.url, self.headers, {'text': '%d %d' % (issue, attempt)})
        except CollectorError:
            return None
        if status != 200 or not isinstance(data, dict):
            return None
        return rec._match(rec.SESSION_URL, data.get('claude_code_session_url'))


# ---------------------------------------------------------------- the run

class Issue:
    """An autofix issue of the collector: the GitHub item, its record and state."""

    def __init__(self, item, record, state):
        self.number, self.item, self.record, self.state = item['number'], item, record, state
        self.labels = {l.get('name') for l in item.get('labels') or [] if isinstance(l, dict)}
        self.open = item.get('state') == 'open'

    @property
    def body(self):
        return rec.render_body(self.record, self.state)

    def fires_of(self, attempt):
        return [parse_time(f['at']) for f in self.state['fires'] if f['attempt'] == attempt]


class Collector:
    def __init__(self, github, sentry, grafana, trigger, mode, root, clock=now_utc):
        self.github, self.sentry, self.grafana, self.trigger = github, sentry, grafana, trigger
        self.mode, self.root, self.clock = mode, root, clock
        self.summary = []
        self.issues = {}
        self._deployed = Ellipsis
        self._attempt_state = {}
        self.unresolved = set()

    def say(self, text):
        self.summary.append(text)

    # ------------------------------------------------------------ issues

    def load(self):
        for item in self.github.autofix_issues():
            if (item.get('user') or {}).get('login') != BOT:
                continue
            record, state = rec.parse_body(item.get('body'), self.root)
            if record:
                self.issues.setdefault(rec.key(record), Issue(item, record, state))

    def save(self, issue, **fields):
        """Writes the body (when it changed) and the other fields of the issue."""
        body = issue.body
        if body != issue.item.get('body'):
            fields['body'] = body
        if 'labels' in fields and set(fields['labels']) == issue.labels:
            del fields['labels']
        if 'state' in fields and (fields['state'] == 'open') == issue.open:
            del fields['state']
        if fields:
            self.github.update_issue(issue.number, **fields)
            issue.item['body'] = body
            if 'labels' in fields:
                issue.labels = set(fields['labels'])
            if 'state' in fields:
                issue.open = fields['state'] == 'open'
                issue.item['state'] = fields['state']

    def ensure_label(self, issue, label, present=True):
        if present and label not in issue.labels:
            self.github.add_label(issue.number, label)
            issue.labels.add(label)
        elif not present and label in issue.labels:
            self.github.remove_label(issue.number, label)
            issue.labels.discard(label)

    def open_issue(self, record):
        item = self.github.create_issue(rec.title(record), rec.render_body(record, rec.empty_state()))
        issue = Issue(item, record, rec.empty_state())
        self.issues[rec.key(record)] = issue
        self.say('Nowe zgłoszenie #%d: %s' % (issue.number, rec.title(record)))
        return issue

    # ------------------------------------------------------------ sources

    def deployed(self):
        if self._deployed is Ellipsis:
            self._deployed = self.github.deployed_release()
        return self._deployed

    def sync_sentry(self):
        seen = self.unresolved
        for item in self.sentry.unresolved():
            issue_id = str(item.get('id'))
            if not rec.SENTRY_ID.match(issue_id):
                continue
            seen.add('sentry:' + issue_id)
            issue = self.issues.get('sentry:' + issue_id)
            if issue and issue.record.get('last_seen') == rec.time(item.get('lastSeen')) \
                    and issue.record.get('count') == _count(item):
                continue    # nothing new since the last run: the latest event is not read again
            event = self.sentry.latest_event(issue_id)
            if event is None:
                continue
            record = rec.sentry_record(item, event, self.root)
            if record is None:
                continue
            record = self.confirm(record, issue, event)
            if issue is None:
                self.open_issue(record)
            else:
                issue.record = record
                self.save(issue)
        for key, issue in self.issues.items():
            if issue.record['source'] == 'sentry' and key not in seen:
                self.source_gone(issue)

    def confirm(self, record, issue, event):
        """The Loki confirmation, asked once per correlation id and exception type and only for an error that
        qualifies otherwise. It asks with the type of the event as it came: a confirmed type enters the record even
        when nothing else grounds it (record.validate)."""
        previous = issue.record if issue else {}
        if 'correlation_id' not in record:
            return record
        raw_type = rec.exception_type(event)
        if previous.get('correlation_id') == record['correlation_id'] and 'loki' in previous \
                and previous.get('exception_type') == raw_type:
            loki = previous['loki']
        elif not self.qualifies(record, check_loki=False):
            return record
        else:
            moment = rec.time((event or {}).get('dateCreated')) or record.get('last_seen')
            if not moment:
                return record
            loki = self.grafana.in_loki(record['correlation_id'], parse_time(moment), raw_type)
        record['loki'] = loki
        if loki is True and raw_type:
            record['exception_type'] = raw_type
        return record

    def qualifies(self, record, check_loki=True):
        return (record['source'] == 'sentry' and record['project'] == 'api'
                and record.get('level') in QUALIFYING_LEVELS and (record.get('count') or 0) >= MIN_EVENTS
                and record.get('release') is not None and record.get('release') == self.deployed()
                and (not check_loki or record.get('loki') is True))

    def source_gone(self, issue):
        """An error that left the unresolved list: resolved by hand closes an issue without a session."""
        if not issue.open or issue.state['attempt']:
            return
        data = self.sentry.issue(issue.record['id'])
        if data is None or data.get('status') in ('resolved', 'ignored'):
            self.save(issue, state='closed', state_reason='completed')
            self.say('#%d zamknięte: błąd rozwiązany w Sentry ręcznie' % issue.number)

    def sync_grafana(self):
        names = self.grafana.rule_names()
        active = {}
        for alert in self.grafana.active_alerts(names):
            record = rec.grafana_record(alert, names)
            if record:
                active[rec.key(record)] = record
        for key, record in active.items():
            issue = self.issues.get(key)
            if issue is None:
                self.open_issue(record)
                continue
            new_firing = issue.record.get('resolved_at') is not None \
                or issue.record.get('fired_at') != record.get('fired_at')
            record['fire_count'] = (issue.record.get('fire_count') or 1) + (1 if new_firing else 0)
            issue.record = record
            if new_firing and not issue.open:
                self.save(issue, state='open')
                self.say('#%d otwarte ponownie: alert %s odpalił znowu' % (issue.number, record.get('rule')))
            else:
                self.save(issue)
        for key, issue in self.issues.items():
            if issue.record['source'] == 'grafana' and key not in active and 'resolved_at' not in issue.record:
                issue.record = dict(issue.record, resolved_at=iso(self.clock()))
                self.save(issue)

    # ------------------------------------------------------------ attempts

    def attempt_state(self, issue):
        """'none', 'pr', 'active', 'unstarted' or 'failed' of the current attempt, from GitHub (spec: "Stany próby");
        records the number of the pull request of the attempt."""
        if issue.number in self._attempt_state:
            return self._attempt_state[issue.number]
        attempt = issue.state['attempt']
        result = 'none'
        if attempt:
            branch = BRANCH % (issue.number, attempt)
            pull = self.github.pull_of_branch(branch)
            if pull and issue.state['pr'] != pull['number']:
                issue.state['pr'] = pull['number']
                self.save(issue)
            regressed = self.regressed(issue)
            fires = issue.fires_of(attempt)
            age = self.clock() - max(fires) if fires else None
            if pull and not regressed and (pull.get('merged_at') or pull.get('state') == 'open'):
                result = 'pr'
            elif pull or regressed:
                result = 'failed'
            elif self.github.branch_exists(branch):
                young = age is not None and age < SESSION_LIFETIME
                result = 'active' if young and NEEDS_INFO not in issue.labels else 'failed'
            elif age is not None and age < START_GRACE:
                result = 'active'    # called, the session may not have reserved its branch yet
            elif len(fires) < 2:
                result = 'unstarted'    # no branch 30 minutes after the call: the same attempt is called once more
            else:
                result = 'failed'
        self._attempt_state[issue.number] = result
        return result

    @staticmethod
    def regressed(issue):
        return issue.state['attempt'] > 0 and (issue.state['regression'] or {}).get('attempt') == issue.state['attempt']

    def fires_in_last_day(self):
        since = self.clock() - datetime.timedelta(hours=24)
        return sum(1 for i in self.issues.values() for f in i.state['fires'] if parse_time(f['at']) > since)

    def running_fixes(self):
        """Open autofix pull requests plus active sessions (attempts called without a pull request)."""
        pulls = len(self.github.open_autofix_pulls())
        since = self.clock() - SESSION_LIFETIME
        recent = [i for i in self.issues.values() if any(t > since for t in i.fires_of(i.state['attempt']))]
        return pulls + sum(1 for i in recent if self.attempt_state(i) == 'active')

    def refusal(self):
        """Why a call of the trigger is refused now, or None."""
        if self.mode != 'fix':
            return 'AUTOFIX_MODE=%s' % self.mode
        if self.fires_in_last_day() >= DAILY_FIRES:
            return 'limit %d wywołań w 24 godzinach' % DAILY_FIRES
        if self.running_fixes() >= PARALLEL_FIXES:
            return 'limit %d napraw naraz' % PARALLEL_FIXES
        return None

    def start(self, issue, attempt, why, **fields):
        """Records the attempt and its call (with fields, in one write), then calls the trigger."""
        issue.state['attempt'] = attempt
        issue.state['fires'].append({'attempt': attempt, 'at': iso(self.clock())})
        self.save(issue, **fields)
        self._attempt_state[issue.number] = 'active'
        session = self.trigger.fire(issue.number, attempt)
        if session:
            issue.state['session'] = session
            self.save(issue)
        self.say('#%d: %s, próba %d%s' % (issue.number, why, attempt, '' if session else ' (wyzwalacz bez odpowiedzi)'))

    def run_attempts(self):
        for issue in sorted(self.issues.values(), key=lambda i: i.number):
            if not issue.open:
                continue
            if issue.state['attempt'] == 0:
                why = 'naprawa automatyczna'
                if self.qualifies(issue.record):
                    reason = self.refusal()
                    if reason:
                        self.say('#%d: %s odrzucona: %s' % (issue.number, why, reason))
                    else:
                        self.start(issue, 1, why)
                continue
            state = self.attempt_state(issue)
            if state == 'unstarted':
                why = 'ponowne wywołanie (brak gałęzi 30 minut po wywołaniu)'
                reason = self.refusal()
                if reason:
                    self.say('#%d: %s odrzucone: %s' % (issue.number, why, reason))
                else:
                    self.start(issue, issue.state['attempt'], why)
            elif state == 'failed':
                self.ensure_label(issue, NEEDS_INFO)

    def retry(self, number):
        """workflow_dispatch with an issue number: the next attempt of a failed or never started one."""
        issue = next((i for i in self.issues.values() if i.number == number), None)
        if issue is None:
            self.say('Ponowienie #%d odrzucone: to nie jest zgłoszenie kolektora autofix' % number)
            return
        state = self.attempt_state(issue)
        if state in ('pr', 'active', 'unstarted'):
            self.say('Ponowienie #%d odrzucone: %s' % (number, 'próba ma PR' if state == 'pr' else 'sesja jest aktywna'))
            return
        reason = self.refusal()
        if reason:
            self.say('Ponowienie #%d odrzucone: %s' % (number, reason))
            return
        issue.state.update(pr=None, session=None, resolved_release=None)
        labels = sorted(issue.labels - {NEEDS_INFO})
        self.start(issue, issue.state['attempt'] + 1, 'ponowienie ręczne', labels=labels, state='open')

    # ------------------------------------------------------------ closing

    def merged_pull(self, issue):
        if not issue.state['pr']:
            return None
        pull = self.github.pull(issue.state['pr'])
        return pull if pull and pull.get('merged_at') and rec.SHA.match(pull.get('merge_commit_sha') or '') else None

    def run_closing(self):
        """A merged fix: resolved in Sentry once deployed, unless the error occurred on a release with the fix."""
        for issue in sorted(self.issues.values(), key=lambda i: i.number):
            if issue.record['source'] != 'sentry' or not issue.state['pr'] or self.regressed(issue):
                continue
            if issue.state['resolved_release'] and rec.key(issue.record) not in self.unresolved:
                continue    # resolved and still resolved
            pull = self.merged_pull(issue)
            deployed = self.deployed()
            if not pull or not deployed or not self.github.contains(pull['merge_commit_sha'], deployed):
                continue
            releases = self.sentry.releases(issue.record['id'])
            fixed = sorted(r for r in releases if self.github.contains(pull['merge_commit_sha'], r))
            if fixed:
                self.regression(issue, fixed, sum(releases[r] for r in fixed))
                continue
            release = issue.state['resolved_release'] or deployed
            self.sentry.resolve(issue.record['id'], issue.record['project'], release)
            if not issue.state['resolved_release']:
                issue.state['resolved_release'] = release
                self.save(issue)
                self.say('#%d: błąd rozwiązany w Sentry w wydaniu %s' % (issue.number, release[:12]))
            else:
                self.say('#%d: błąd ponownie rozwiązany w Sentry (zdarzenie ze starszego wydania)' % issue.number)

    def regression(self, issue, releases, count):
        """The comment first, then the state, labels and reopening in one write (spec: the only allowed duplicate)."""
        self.github.comment(issue.number, 'Błąd wystąpił w wydaniu z poprawką z PR #%d: %s (zdarzeń: %d). Błąd '
                                          'zostaje otwarty w Sentry; ponowienie przez `workflow_dispatch` workflowu '
                                          'autofix z numerem tego zgłoszenia.'
                            % (issue.state['pr'], ', '.join('`%s`' % r for r in releases), count))
        issue.state['regression'] = {'attempt': issue.state['attempt'], 'release': releases[-1]}
        self.save(issue, labels=sorted(issue.labels | {NEEDS_INFO}), state='open')
        self._attempt_state[issue.number] = 'failed'
        self.say('#%d: powrót błędu w wydaniu z poprawką' % issue.number)

    def run(self, retry=None):
        self.load()
        self.sync_sentry()
        self.sync_grafana()
        self.run_attempts()
        self.run_closing()
        if retry is not None:
            self.retry(retry)
        return self.summary


def _count(item):
    return int(item['count']) if str(item.get('count', '')).isdigit() else None


ROUTINE_URL = re.compile(r'^https://api\.anthropic\.com/v1/claude_code/routines/trig_[A-Za-z0-9]{1,64}/fire$')


def build(environ, mode, root):
    required = ('GITHUB_REPOSITORY', 'SENTRY_AUTOFIX_TOKEN', 'GRAFANA_AUTOFIX_TOKEN')
    if mode == 'fix':
        required += ('AUTOFIX_ROUTINE_TOKEN', 'AUTOFIX_ROUTINE_URL')
    missing = [name for name in required if not environ.get(name)]
    if missing:
        raise CollectorError('not set: %s' % ', '.join(missing))
    url = environ.get('AUTOFIX_ROUTINE_URL', '')
    if mode == 'fix' and not ROUTINE_URL.match(url):
        raise CollectorError('AUTOFIX_ROUTINE_URL is not the fire URL of a routine')
    return Collector(GitHub(environ['GITHUB_REPOSITORY']), Sentry(environ['SENTRY_AUTOFIX_TOKEN']),
                     Grafana(environ['GRAFANA_AUTOFIX_TOKEN']), Trigger(url, environ.get('AUTOFIX_ROUTINE_TOKEN', '')),
                     mode, root)


def main(argv=None, environ=None, make=build):
    environ = os.environ if environ is None else environ
    parser = argparse.ArgumentParser(description='The autofix collector')
    parser.add_argument('--issue', type=int)
    parser.add_argument('--root', default='.')
    try:
        args = parser.parse_args(argv)
    except SystemExit as e:
        return 2 if e.code else 0
    mode = environ.get('AUTOFIX_MODE', 'off')
    if mode not in ('issues', 'fix'):
        print('collector: AUTOFIX_MODE=%s, nothing to do' % mode)
        return 0
    collector, status = None, 0
    try:
        collector = make(environ, mode, os.path.abspath(args.root))
        collector.run(args.issue)
    except CollectorError as e:
        status = 1
        error = str(e)
    summary = (collector.summary if collector else []) + (['Przebieg przerwany: %s' % error] if status else [])
    text = '## Kolektor autofix (%s)\n\n%s\n' % (mode, '\n'.join('- ' + s for s in summary) or 'Bez zmian.')
    print(text)
    if environ.get('GITHUB_STEP_SUMMARY'):
        with open(environ['GITHUB_STEP_SUMMARY'], 'a', encoding='utf-8') as f:
            f.write(text)
    return status


if __name__ == '__main__':
    sys.exit(main())
