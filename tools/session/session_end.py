#!/usr/bin/env python3
"""The end of an agent session (`make session-end`). Python 3.9+, standard library only.

  session_end.py           from the worktree of the session; the session is CLAUDE_CODE_SESSION_ID
  session_end.py --hook    PreToolUse hook of the tool that archives a session: the hook input is read from stdin

Does what a session owes before it is archived and says what is left:

- stops the Docker Compose stacks of this worktree (`docker compose -p <project> down`): only a project whose every
  container was started from this worktree. A project that also has containers of another directory (two worktrees
  with the same project name) is left alone and reported, and so is the main checkout, which the owner and other
  sessions share. Sessions that share one worktree share its stack. The volumes stay, the line says how to remove them;
- writes the session file of the telemetry (`tools/telemetry/telemetry.py session`);
- reports what would be lost or is not finished: uncommitted files, commits that are on no remote or not in the pull
  request, a pull request of the branch that is still open.

Every finding is one line `session-end: ...`; the last line is `session-end: OK` (exit 0) or
`session-end: BRAKI (n): ...` (exit 1).

--hook: the gate of the archiving of the session itself (`session_id` "self", the only id a session has for itself).
It only looks, in the directory of the session: it stops no stack and writes no telemetry, so nothing happens before
the owner decides. A running container of the worktree is the session's own omission: the answer is `deny` with the
advice to run `make session-end` first. Anything else that is left (also containers that are stopped but still
there) is the owner's decision: the answer is `ask` with the list, and the archiving waits for the owner's answer
on the approval card, also in auto mode. It prints nothing when
all is done, and nothing for the archiving of another session (that session ran its own end). The hook is configured
in .claude/settings.json; a desktop session in a worktree runs the copy of the main checkout with the worktree as
`cwd` of the input. The whole look has a time budget below the time limit of the hook: a hook that is killed would
let the archiving pass unchecked, a command that got no time is a gap.
"""
import json
import os
import subprocess
import sys
import time

TRUNK = ('main', 'develop', 'HEAD')
TIMEOUT = 60
HOOK_BUDGET = 240    # seconds for all commands of the look of the hook; below its `timeout` in .claude/settings.json
DOWN_TIMEOUT = 300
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


def work(cwd, run):
    """(notes, gaps) of the branch: what is uncommitted, on no remote, or waits in an open pull request."""
    notes, gaps = [], []
    code, out, err = run(['git', 'status', '--porcelain'], cwd)
    if code != 0:
        return notes, ['git status nie działa (%s)' % _last_line(err)]
    if out:
        gaps.append('niezacommitowane pliki: %d' % len(out.splitlines()))
    code, branch, _ = run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], cwd)
    if code != 0 or branch in TRUNK:
        notes.append('gałąź %s: bez gałęzi roboczej, PR nie dotyczy' % (branch or '?'))
        return notes, gaps
    _, head, _ = run(['git', 'rev-parse', 'HEAD'], cwd)
    _, local, _ = run(['git', 'rev-list', '--count', 'HEAD', '--not', '--remotes'], cwd)
    code, out, err = run(['gh', 'pr', 'list', '--head', branch, '--state', 'all', '--limit', '1', '--json',
                          'number,state,headRefOid,closingIssuesReferences'], cwd)
    try:
        found = json.loads(out) if code == 0 else None
    except ValueError:
        found = None
    if found is None:
        gaps.append('nie sprawdzono PR gałęzi %s (gh: %s)' % (branch, _last_line(err) or 'zła odpowiedź'))
        return notes, gaps
    if not found:
        if local.isdigit() and int(local) > 0:
            gaps.append('gałąź %s: %s commitów poza zdalnym repozytorium i bez PR' % (branch, local))
        else:
            notes.append('gałąź %s: bez PR, bez niewypchniętych commitów' % branch)
        return notes, gaps
    pr = found[0]
    issues = ', '.join('#%s %s' % (i.get('number'), i.get('state')) for i in pr.get('closingIssuesReferences') or [])
    notes.append('PR #%s %s%s' % (pr['number'], pr['state'], '; zgłoszenia: ' + issues if issues else ''))
    if pr['state'] == 'OPEN':
        gaps.append('PR #%s jest otwarty: zadanie nie jest skończone, dopóki czeka na merge' % pr['number'])
    if pr.get('headRefOid') != head:   # also for a pull request closed without a merge: its commits are at least there
        code, ahead, _ = run(['git', 'rev-list', '--count', '%s..HEAD' % pr.get('headRefOid')], cwd)
        if code != 0:
            gaps.append('nie porównano gałęzi %s z PR #%s: brak jego commita lokalnie (git fetch)' % (branch, pr['number']))
        elif ahead != '0':
            gaps.append('gałąź %s ma commity, których nie ma w PR #%s' % (branch, pr['number']))
    return notes, gaps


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


def session_end(cwd, session_id, run=sh):
    """(lines, gaps): every step runs, also after a gap of an earlier one."""
    cwd = os.path.realpath(cwd)
    code, top, _ = run(['git', 'rev-parse', '--show-toplevel'], cwd)
    if code != 0:
        return [], ['%s nie jest repozytorium git' % cwd]
    lines, gaps = [], []
    for step in (work(top, run), stack(top, run), telemetry(top, session_id, run)):
        lines += step[0]
        gaps += step[1]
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
    lines, gaps = work(top, run)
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
        return _decision('deny', 'session-end: działają kontenery stosu tego worktree (%s). Najpierw uruchom `make session-end` '
                                 'w katalogu sesji, potem archiwizuj.' % ', '.join(running))
    if not gaps:
        return ''
    return _decision('ask', report(lines, gaps) + '\nArchiwizacja mimo braków to decyzja właściciela.')


def main(argv=None):
    argv = sys.argv[1:] if argv is None else argv
    if argv == ['--hook']:
        answer = hook(sys.stdin)
        if answer:
            print(answer)
        return 0
    if argv:
        print('usage: session_end.py [--hook]', file=sys.stderr)
        return 2
    lines, gaps = session_end(os.getcwd(), os.environ.get('CLAUDE_CODE_SESSION_ID'))
    print(report(lines, gaps))
    return 1 if gaps else 0


if __name__ == '__main__':
    sys.exit(main())
