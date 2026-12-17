#!/usr/bin/env python3
"""The end and the start of an agent session. Python 3.9+, standard library only.

  session_end.py             `make session-end`, from the worktree of the session (CLAUDE_CODE_SESSION_ID)
  session_end.py --merge     `make session-end MERGE=1`: the owner's command `/session-end`
  session_end.py --hook      PreToolUse hook of the tool that archives a session: the hook input is read from stdin
  session_end.py --checkout  SessionStart hook: fast-forwards the main checkout

The end of a session, in this order:

- looks at the branch: uncommitted files, commits that are on no remote or not in the pull request, the pull request
  of the branch. A state that could not be read (a failed git or gh command, a timeout) ends it here, with nothing
  stopped and nothing written: an open pull request may be behind it. An open pull request ends it the same way: the
  session waits for the review and the merge. Only with --merge, which is the owner's consent to merge this pull
  request, it is merged first (squash; a merge commit for a branch `sync/*`), when its base is `develop`, it is not a
  draft, its head is the commit of the branch, the tree is clean and the last check `quick` of the head is green;
  otherwise the end is refused the same way;
- stops the Docker Compose stacks of this worktree (`docker compose -p <project> down`): only a project whose every
  container was started from this worktree. A project that also has containers of another directory (two worktrees
  with the same project name) is left alone and reported, and so is the main checkout, which the owner and other
  sessions share. Sessions that share one worktree share its stack. The volumes stay, the line says how to remove them;
- writes the session file of the telemetry (`tools/telemetry/telemetry.py session`);
- fast-forwards the main checkout (below).

Every finding is one line `session-end: ...`; the last line is `session-end: OK` (exit 0) or
`session-end: BRAKI (n): ...` (exit 1).

--hook: the gate of the archiving of the session itself (`session_id` "self", the only id a session has for itself).
It only looks, in the directory of the session: it stops no stack and writes no telemetry, so nothing happens before
the owner decides. A running container of the worktree is the session's own omission: the answer is `deny` with the
advice how to stop it. Anything else that is left (also containers that are stopped but still
there) is the owner's decision: the answer is `ask` with the list, and the archiving waits for the owner's answer
on the approval card, also in auto mode. It prints nothing when
all is done, and nothing for the archiving of another session (that session ran its own end). The hook is configured
in .claude/settings.json; a desktop session in a worktree runs the copy of the main checkout with the worktree as
`cwd` of the input. The whole look has a time budget below the time limit of the hook: a hook that is killed would
let the archiving pass unchecked, a command that got no time is a gap.

--checkout: sessions in worktrees read the skills, agents, hooks and settings from the main checkout, so it has to
follow `develop`. `git pull --ff-only` there, only when it stands on `develop`: git itself refuses a pull that would
overwrite a local change, and nothing else is ever run in that directory. It prints one line when the checkout was
not updated (another branch, a failed pull) and a session works in another directory than the checkout; nothing
otherwise. The line of a SessionStart hook is read by the session.
"""
import json
import os
import subprocess
import sys
import time

TRUNK = ('main', 'develop', 'HEAD')
TIMEOUT = 60
LOCAL_TIMEOUT = 10   # a git command that only reads the local repository
HOOK_BUDGET = 240    # seconds for all commands of the look of the hook; below its `timeout` in .claude/settings.json
DOWN_TIMEOUT = 300
MERGE_TIMEOUT = 120
PULL_TIMEOUT = 120
LABEL = 'com.docker.compose.project.working_dir'


def sh(args, cwd, timeout=TIMEOUT):
    """(exit code, stdout, stderr) of a command; a missing program or a timeout is exit code 127 with the reason."""
    try:
        done = subprocess.run(args, cwd=cwd, capture_output=True, text=True, timeout=timeout)
    except (OSError, subprocess.SubprocessError) as error:
        return 127, '', '%s: %s' % (args[0], type(error).__name__)
    return done.returncode, done.stdout.strip(), done.stderr.strip()


def _last_line(text):
    return (text.splitlines() or [''])[-1]


OPEN = 'PR #%s jest otwarty: zadanie nie jest skończone, dopóki czeka na merge'


def work(cwd, run):
    """(notes, gaps, open pull request, known) of the branch: what is uncommitted, on no remote, or waits in an open
    pull request (its fields with `branch` and `head` of the checkout, None when none is open). `known` is False when
    a command that reads this state failed: the gap says which, and what the state is stays unknown."""
    notes, gaps = [], []
    code, out, err = run(['git', 'status', '--porcelain'], cwd)
    if code != 0:
        return notes, ['git status nie działa (%s)' % _last_line(err)], None, False
    if out:
        gaps.append('niezacommitowane pliki: %d' % len(out.splitlines()))
    code, branch, err = run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], cwd)
    if code != 0:
        return notes, gaps + ['nie ustalono gałęzi (git: %s)' % _last_line(err)], None, False
    if branch in TRUNK:
        notes.append('gałąź %s: bez gałęzi roboczej, PR nie dotyczy' % branch)
        return notes, gaps, None, True
    code, head, err = run(['git', 'rev-parse', 'HEAD'], cwd)
    if code == 0:
        code, local, err = run(['git', 'rev-list', '--count', 'HEAD', '--not', '--remotes'], cwd)
    if code != 0:
        return notes, gaps + ['nie ustalono commitów gałęzi %s (git: %s)' % (branch, _last_line(err))], None, False
    code, out, err = run(['gh', 'pr', 'list', '--head', branch, '--state', 'all', '--limit', '1', '--json',
                          'number,state,headRefOid,closingIssuesReferences,baseRefName,isDraft,statusCheckRollup'], cwd)
    try:
        found = json.loads(out) if code == 0 else None
    except ValueError:
        found = None
    if found is None:
        gaps.append('nie sprawdzono PR gałęzi %s (gh: %s)' % (branch, _last_line(err) or 'zła odpowiedź'))
        return notes, gaps, None, False
    if not found:
        if local != '0':
            gaps.append('gałąź %s: %s commitów poza zdalnym repozytorium i bez PR' % (branch, local))
        else:
            notes.append('gałąź %s: bez PR, bez niewypchniętych commitów' % branch)
        return notes, gaps, None, True
    pr = found[0]
    issues = ', '.join('#%s %s' % (i.get('number'), i.get('state')) for i in pr.get('closingIssuesReferences') or [])
    notes.append('PR #%s %s%s' % (pr['number'], pr['state'], '; zgłoszenia: ' + issues if issues else ''))
    if pr['state'] == 'OPEN':
        gaps.append(OPEN % pr['number'])
    known = True
    if pr.get('headRefOid') != head:   # also for a pull request closed without a merge: its commits are at least there
        code, ahead, _ = run(['git', 'rev-list', '--count', '%s..HEAD' % pr.get('headRefOid')], cwd)
        if code != 0:
            gaps.append('nie porównano gałęzi %s z PR #%s: brak jego commita lokalnie (git fetch)' % (branch, pr['number']))
            known = False
        elif ahead != '0':
            gaps.append('gałąź %s ma commity, których nie ma w PR #%s' % (branch, pr['number']))
    return notes, gaps, dict(pr, branch=branch, head=head) if pr['state'] == 'OPEN' else None, known


def merge(pr, cwd, run):
    """Merges the open pull request of the branch on the owner's command. '' when it is merged, else the reason."""
    if pr.get('baseRefName') != 'develop':
        return 'jego bazą jest %s, a koniec sesji merguje tylko do develop' % pr.get('baseRefName')
    if pr.get('isDraft'):
        return 'jest szkicem'
    if pr.get('headRefOid') != pr['head']:
        return 'jego głową nie jest commit tej gałęzi'
    checks = [check for check in pr.get('statusCheckRollup') or [] if check.get('name') == 'quick']
    last = max(checks, key=lambda check: check.get('startedAt') or '', default={})
    if last.get('conclusion') != 'SUCCESS':
        return '`quick` nie jest zielone na commicie %s' % pr['head'][:9]
    method = '--merge' if pr['branch'].startswith('sync/') else '--squash'
    _, out, err = run(['gh', 'pr', 'merge', str(pr['number']), method, '--delete-branch', '--match-head-commit',
                       pr['head']], cwd, MERGE_TIMEOUT)
    _, state, _ = run(['gh', 'pr', 'view', str(pr['number']), '--json', 'state', '--jq', '.state'], cwd)
    return '' if state == 'MERGED' else 'gh pr merge: %s' % (_last_line(err) or _last_line(out) or 'stan %s' % (state or '?'))


def checkout(run):
    """Fast-forwards the main checkout. (its directory, the reason it was not updated: '' when it was)."""
    here = os.path.dirname(os.path.realpath(__file__))
    code, common, err = run(['git', '-C', here, 'rev-parse', '--path-format=absolute', '--git-common-dir'], here,
                            LOCAL_TIMEOUT)
    if code != 0:
        return '', 'nie ustalono głównego checkoutu (%s)' % _last_line(err)
    root = os.path.dirname(common)
    _, branch, _ = run(['git', '-C', root, 'rev-parse', '--abbrev-ref', 'HEAD'], root, LOCAL_TIMEOUT)
    if branch != 'develop':
        return root, 'stoi na %s, nie na develop' % (branch or '?')
    code, _, err = run(['git', '-C', root, 'pull', '--ff-only', '--quiet'], root, PULL_TIMEOUT)
    why = next((line for line in err.splitlines() if line.startswith(('error:', 'fatal:'))), _last_line(err))
    return root, '' if code == 0 else 'git pull --ff-only: %s' % why


STALE = 'główny checkout nie został zaktualizowany (%s): skille, agenci i hooki sesji mogą być nieaktualne'


def stacks(cwd, run):
    """({project: states of its containers} of the Compose projects with a container started from this worktree,
    {project: another directory} for those of them that also have containers started elsewhere, error text: '' when
    Docker answered). Nothing in the main checkout: its stack is not of one session."""
    if os.path.isdir(os.path.join(cwd, '.git')):   # a linked worktree has a file there
        return {}, {}, ''
    code, out, err = run(['docker', 'ps', '-a', '--filter', 'label=com.docker.compose.project', '--format',
                          '{{.Label "com.docker.compose.project"}}\t{{.Label "%s"}}\t{{.State}}' % LABEL], cwd)
    if code != 0:
        return {}, {}, _last_line(err) or 'kod %d' % code
    mine, elsewhere = {}, {}
    for line in out.splitlines():
        project, directory, state = (line.split('\t') + ['', ''])[:3]
        if directory == cwd:
            mine.setdefault(project, []).append(state)
        else:
            elsewhere[project] = directory
    return mine, {project: elsewhere[project] for project in mine if project in elsewhere}, ''


def stack(cwd, run):
    """Stops the stacks of this worktree. (notes, gaps)."""
    mine, shared, error = stacks(cwd, run)
    if error:
        return [], ['nie sprawdzono stosu Dockera (%s)' % error]
    if not mine:
        return ['stos: brak kontenerów tego worktree do zatrzymania (stosu głównego checkoutu sesja nie rusza)'], []
    notes, gaps = [], []
    for project in sorted(mine):
        if project in shared:
            gaps.append('stos %s ma też kontenery z %s: nie zatrzymuję, zatrzymaj go ręcznie' % (project, shared[project]))
            continue
        code, _, err = run(['docker', 'compose', '-p', project, 'down'], cwd, DOWN_TIMEOUT)
        if code != 0:
            gaps.append('stos %s nie został zatrzymany (%s)' % (project, _last_line(err)))
        else:
            notes.append('stos %s zatrzymany; wolumeny zostają (dane niepotrzebne: docker compose -p %s down -v)'
                         % (project, project))
    left, _, error = stacks(cwd, run)
    if left and not error and not gaps:
        gaps.append('po zatrzymaniu zostały kontenery: %s' % ', '.join(sorted(left)))
    return notes, gaps


def telemetry(cwd, session_id, run):
    """Writes the session file of the telemetry. (notes, gaps)."""
    if not session_id:
        return [], ['telemetria: nie ustalono sesji (brak CLAUDE_CODE_SESSION_ID)']
    script = os.path.join(cwd, 'tools', 'telemetry', 'telemetry.py')
    if not os.path.isfile(script):
        script = os.path.join(os.path.dirname(os.path.dirname(os.path.realpath(__file__))), 'telemetry', 'telemetry.py')
    code, out, err = run([sys.executable, script, 'session', '--session', session_id], cwd, 120)
    if code != 0:
        return [], ['telemetria: %s' % (_last_line(err) or 'kod %d' % code)]
    return [_last_line(out)], []


def session_end(cwd, session_id, run=sh, merging=False):
    """(lines, gaps). A state of the branch that is unknown, or an open pull request that is not merged here, ends it
    with nothing stopped or written; after that every step runs, also after a gap of an earlier one."""
    cwd = os.path.realpath(cwd)
    code, top, _ = run(['git', 'rev-parse', '--show-toplevel'], cwd)
    if code != 0:
        return [], ['%s nie jest repozytorium git' % cwd]
    lines, gaps, pr, known = work(top, run)
    if not known:
        return lines, gaps + ['niczego nie zatrzymano ani nie zapisano (nie ustalono stanu gałęzi albo PR)']
    if pr:
        if not merging:
            why = 'sesja czeka na review i merge; kończy ją komenda właściciela /session-end'
        elif len(gaps) > 1:
            why = 'PR nie jest zmergowany, bo są inne braki'
        else:
            why = merge(pr, top, run)
            if not why:
                return _finish(top, session_id, run, lines + ['PR #%s zmergowany do develop' % pr['number']], [])
            why = 'PR #%s nie jest zmergowany: %s' % (pr['number'], why)
        return lines, gaps + ['niczego nie zatrzymano ani nie zapisano (%s)' % why]
    return _finish(top, session_id, run, lines, gaps)


def _finish(top, session_id, run, lines, gaps):
    for step in (stack(top, run), telemetry(top, session_id, run)):
        lines += step[0]
        gaps += step[1]
    _, why = checkout(run)
    lines.append(STALE % why if why else 'główny checkout: zaktualizowany (git pull --ff-only)')
    return lines, gaps


def within(budget, run, clock=time.monotonic):
    """`run` whose calls together take at most `budget` seconds: a call with no time left fails without running."""
    end = clock() + budget

    def call(args, cwd, timeout=TIMEOUT):
        left = end - clock()
        if left <= 0:
            return 127, '', '%s: limit czasu hooka' % args[0]
        return run(args, cwd, min(timeout, left))
    return call


def look(cwd, run=sh):
    """(lines, gaps, running stacks) for the hook: the same findings as session_end, with nothing stopped or written."""
    cwd = os.path.realpath(cwd)
    code, top, _ = run(['git', 'rev-parse', '--show-toplevel'], cwd)
    if code != 0:
        return [], ['%s nie jest repozytorium git' % cwd], []
    lines, gaps, _, _ = work(top, run)
    mine, shared, error = stacks(top, run)
    if error:
        gaps.append('nie sprawdzono stosu Dockera (%s)' % error)
    running = sorted(project for project in mine if 'running' in mine[project] and project not in shared)
    rest = sorted(project for project in mine if project not in running)
    if rest:   # stopped containers, or a project shared with another directory: make session-end cannot be the advice
        gaps.append('zostały kontenery stosu %s (zatrzymane albo wspólne z innym katalogiem)' % ', '.join(rest))
    return lines, gaps, running


def report(lines, gaps):
    text = ['session-end: %s' % line for line in lines]
    text.append('session-end: BRAKI (%d): %s' % (len(gaps), '; '.join(gaps)) if gaps else 'session-end: OK')
    return '\n'.join(text)


def _decision(decision, reason):
    return json.dumps({'hookSpecificOutput': {'hookEventName': 'PreToolUse', 'permissionDecision': decision,
                                              'permissionDecisionReason': reason}}, ensure_ascii=False)


def hook(stream, run=sh, clock=time.monotonic):
    """The answer of the PreToolUse hook as text ('' = no opinion, the archiving goes on as usual)."""
    try:
        data = json.load(stream)
        if (data.get('tool_input') or {}).get('session_id') != 'self':
            return ''
        lines, gaps, running = look(data['cwd'], within(HOOK_BUDGET, run, clock))
    except Exception as error:   # a broken hook must not decide silently: the owner sees why and decides
        lines, gaps, running = [], ['hook session-end nie zadziałał (%s: %s)' % (type(error).__name__, error)], []
    if running:
        return _decision('deny', 'session-end: działają kontenery stosu tego worktree (%s). Sesję kończy komenda właściciela '
                                 '/session-end; bez niej zatrzymaj stos (`make down`), potem archiwizuj.' % ', '.join(running))
    if not gaps:
        return ''
    return _decision('ask', report(lines, gaps) + '\nArchiwizacja mimo braków to decyzja właściciela.')


def start(stream, run=sh):
    """The line of the SessionStart hook ('' = nothing to say): the main checkout was not updated and the session
    works in another directory, so it reads skills that may be old."""
    try:
        cwd = os.path.realpath(json.load(stream).get('cwd') or '')
    except (ValueError, AttributeError, TypeError):
        cwd = ''
    root, why = checkout(run)
    return 'session-start: ' + STALE % why if why and (not root or cwd != os.path.realpath(root)) else ''


def main(argv=None):
    argv = sys.argv[1:] if argv is None else argv
    if argv in (['--hook'], ['--checkout']):
        answer = hook(sys.stdin) if argv == ['--hook'] else start(sys.stdin)
        if answer:
            print(answer)
        return 0
    if argv not in ([], ['--merge']):
        print('usage: session_end.py [--merge | --hook | --checkout]', file=sys.stderr)
        return 2
    lines, gaps = session_end(os.getcwd(), os.environ.get('CLAUDE_CODE_SESSION_ID'), merging=bool(argv))
    print(report(lines, gaps))
    return 1 if gaps else 0


if __name__ == '__main__':
    sys.exit(main())
