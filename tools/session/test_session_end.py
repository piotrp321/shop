"""Tests of session_end.py with a fake command runner: no git, gh or Docker is called."""
import io
import json
import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import session_end  # noqa: E402

CWD = os.path.realpath(os.path.dirname(os.path.abspath(__file__)))
HEAD = 'a' * 40
SESSION = '01234567-89ab-cdef-0123-456789abcdef'


MAIN = '/main/checkout'
UNKNOWN = 'niczego nie zatrzymano ani nie zapisano (nie ustalono stanu gałęzi albo PR)'
GREEN = (('quick', 'SUCCESS', '2026-12-17T10:00:00Z'),)


def pull_request(state='MERGED', head=HEAD, issues=(), base='develop', draft=False, checks=GREEN):
    return json.dumps([{'number': 7, 'state': state, 'headRefOid': head, 'baseRefName': base, 'isDraft': draft,
                        'statusCheckRollup': [{'name': n, 'conclusion': c, 'startedAt': t} for n, c, t in checks],
                        'closingIssuesReferences': [{'number': n, 'state': s} for n, s in issues]}])


class Runner:
    """Answers a command by the first rule whose words all occur in it; logs every command."""

    def __init__(self, **changed):
        self.calls = []
        self.containers = changed.pop('containers', [])   # project names, one per container of this worktree
        self.elsewhere = changed.pop('elsewhere', [])      # project names, one per container of another directory
        self.cwd = changed.pop('cwd', CWD)
        self.state = changed.pop('state', 'running')       # of every container
        self.docker = None                                 # the answer of `docker ps` when Docker does not work
        defaults = {
            'status --porcelain': (0, '', ''),
            'rev-parse --show-toplevel': (0, CWD, ''),
            '--git-common-dir': (0, MAIN + '/.git', ''),
            '-C %s rev-parse --abbrev-ref' % MAIN: (0, 'develop', ''),   # the branch of the main checkout
            'pull --ff-only': (0, '', ''),
            'rev-parse --abbrev-ref': (0, 'epic/wishlist', ''),
            'rev-parse HEAD': (0, HEAD, ''),
            '--not --remotes': (0, '0', ''),
            'rev-list --count': (0, '0', ''),
            'pr list': (0, pull_request(), ''),
            'pr merge': (0, '', ''),
            'pr view': (0, 'MERGED', ''),
            'compose': (0, '', ''),
            'telemetry.py': (0, 'telemetry: sesja 01234567, epik wishlist; uzupełniono pliki 0 sesji', ''),
        }
        self.rules = dict(changed)   # a rule of the test is tried before the defaults
        self.rules.update((words, answer) for words, answer in defaults.items() if words not in changed)

    def __call__(self, args, cwd, timeout=60):
        line = ' '.join(args)
        self.calls.append(line)
        if line.startswith('docker ps'):
            rows = ['%s\t%s\t%s' % (name, self.cwd, self.state) for name in self.containers]
            rows += ['%s\t/another/worktree\trunning' % name for name in self.elsewhere]
            return self.docker or (0, '\n'.join(rows), '')
        for words, answer in self.rules.items():
            if all(word in line for word in words.split()):
                if 'compose' in words and answer[0] == 0:
                    self.containers = [c for c in self.containers if c != args[3]]
                return answer
        raise AssertionError('unexpected command: %s' % line)

    def ran(self, text):
        return [call for call in self.calls if text in call]


class SessionEndTest(unittest.TestCase):
    def end(self, runner, session=SESSION, merging=False):
        lines, gaps = session_end.session_end(CWD, session, runner, merging)
        return session_end.report(lines, gaps), gaps

    def test_everything_done(self):
        runner = Runner()
        text, gaps = self.end(runner)
        self.assertEqual(gaps, [])
        self.assertTrue(text.endswith('session-end: OK'))
        self.assertIn('PR #7 MERGED', text)
        self.assertEqual(runner.ran('docker compose'), [])
        self.assertEqual(len(runner.ran('telemetry.py session --session ' + SESSION)), 1)
        self.assertEqual(runner.ran('pull'), ['git -C %s pull --ff-only --quiet' % MAIN])
        self.assertEqual(runner.ran('pr merge'), [])

    def test_uncommitted_files_are_a_gap(self):
        text, gaps = self.end(Runner(**{'status --porcelain': (0, ' M a\n?? b', '')}))
        self.assertEqual(gaps, ['niezacommitowane pliki: 2'])
        self.assertTrue(text.splitlines()[-1].startswith('session-end: BRAKI (1): '))

    def assert_nothing_done(self, runner):
        for command in ('docker compose', 'telemetry.py', 'pull'):
            self.assertEqual(runner.ran(command), [], command)

    def test_open_pull_request_ends_it_with_nothing_stopped_or_written(self):
        runner = Runner(containers=['wish1'], **{'pr list': (0, pull_request('OPEN', issues=[(775, 'OPEN')]), '')})
        text, gaps = self.end(runner)
        self.assertEqual(len(gaps), 2)
        self.assertIn('PR #7 jest otwarty', gaps[0])
        self.assertIn('niczego nie zatrzymano ani nie zapisano (sesja czeka na review i merge', gaps[1])
        self.assertIn('zgłoszenia: #775 OPEN', text)
        self.assert_nothing_done(runner)
        self.assertEqual(runner.ran('pr merge'), [])

    def test_the_owner_command_merges_the_ready_pull_request_and_then_ends(self):
        runner = Runner(containers=['wish1'], **{'pr list': (0, pull_request('OPEN'), '')})
        text, gaps = self.end(runner, merging=True)
        self.assertEqual(gaps, [])
        self.assertIn('PR #7 zmergowany do develop', text)
        self.assertEqual(runner.ran('pr merge'), ['gh pr merge 7 --squash --delete-branch --match-head-commit ' + HEAD])
        order = [runner.calls.index(runner.ran(command)[0]) for command in ('pr merge', 'docker compose', 'telemetry.py', 'pull')]
        self.assertEqual(order, sorted(order))

    def test_a_sync_branch_is_merged_with_a_merge_commit(self):
        runner = Runner(**{'pr list': (0, pull_request('OPEN'), ''), 'rev-parse --abbrev-ref': (0, 'sync/2026-12-18', '')})
        self.assertEqual(self.end(runner, merging=True)[1], [])
        self.assertEqual(runner.ran('pr merge'), ['gh pr merge 7 --merge --delete-branch --match-head-commit ' + HEAD])

    def test_a_pull_request_that_is_not_ready_is_not_merged_and_nothing_is_done(self):
        late_red = GREEN + (('quick', 'FAILURE', '2026-12-17T11:00:00Z'),)
        cases = (
            ('develop', dict(base='main')),
            ('szkicem', dict(draft=True)),
            ('głową nie jest commit', dict(head='b' * 40)),
            ('`quick` nie jest zielone', dict(checks=())),
            ('`quick` nie jest zielone', dict(checks=(('quick', None, '2026-12-17T10:00:00Z'),))),
            ('`quick` nie jest zielone', dict(checks=late_red)),
            ('`quick` nie jest zielone', dict(checks=(('draft (no CI)', 'SUCCESS', '2026-12-17T10:00:00Z'),))),
        )
        for reason, fields in cases:
            runner = Runner(containers=['wish1'], **{'pr list': (0, pull_request('OPEN', **fields), '')})
            gaps = self.end(runner, merging=True)[1]
            self.assertIn('PR #7 nie jest zmergowany', gaps[-1], fields)
            self.assertIn(reason, gaps[-1], fields)
            self.assertEqual(runner.ran('pr merge'), [], fields)
            self.assert_nothing_done(runner)

    def test_a_rerun_green_quick_after_a_red_one_is_ready(self):
        checks = (('quick', 'FAILURE', '2026-12-17T09:00:00Z'),) + GREEN
        runner = Runner(**{'pr list': (0, pull_request('OPEN', checks=checks), '')})
        self.assertEqual(self.end(runner, merging=True)[1], [])

    def test_another_gap_keeps_the_pull_request_unmerged(self):
        runner = Runner(**{'pr list': (0, pull_request('OPEN'), ''), 'status --porcelain': (0, ' M a', '')})
        gaps = self.end(runner, merging=True)[1]
        self.assertIn('PR nie jest zmergowany, bo są inne braki', gaps[-1])
        self.assertEqual(runner.ran('pr merge'), [])
        self.assert_nothing_done(runner)

    def test_a_merge_github_refuses_is_a_gap_and_nothing_is_done(self):
        runner = Runner(containers=['wish1'], **{'pr list': (0, pull_request('OPEN'), ''), 'pr view': (0, 'OPEN', ''),
                                                 'pr merge': (1, '', 'the base branch policy prohibits the merge')})
        gaps = self.end(runner, merging=True)[1]
        self.assertIn('PR #7 nie jest zmergowany: gh pr merge: the base branch policy prohibits the merge', gaps[-1])
        self.assert_nothing_done(runner)

    def test_without_an_open_pull_request_the_owner_command_merges_nothing(self):
        runner = Runner()
        self.assertEqual(self.end(runner, merging=True)[1], [])
        self.assertEqual(runner.ran('pr merge'), [])

    def test_main_checkout_on_another_branch_is_not_pulled_and_the_line_says_so(self):
        runner = Runner(**{'-C %s rev-parse --abbrev-ref' % MAIN: (0, 'main', '')})
        text, gaps = self.end(runner)
        self.assertEqual(gaps, [])
        self.assertEqual(runner.ran('pull'), [])
        self.assertIn('główny checkout nie został zaktualizowany (stoi na main, nie na develop)', text)

    def test_a_pull_that_would_overwrite_local_changes_fails_and_the_line_says_so(self):
        runner = Runner(**{'pull --ff-only': (1, '', 'error: Your local changes would be overwritten by merge\n'
                                                     'Please commit your changes or stash them.\nAborting')})
        text, gaps = self.end(runner)
        self.assertEqual(gaps, [])
        self.assertIn('git pull --ff-only: error: Your local changes would be overwritten', text)

    def test_commits_missing_from_the_pull_request_are_a_gap(self):
        runner = Runner(**{'pr list': (0, pull_request(head='b' * 40), ''), 'rev-list --count b': (0, '2', '')})
        self.assertIn('commity, których nie ma w PR #7', self.end(runner)[1][0])

    def test_head_behind_the_merged_pull_request_is_no_gap(self):
        runner = Runner(**{'pr list': (0, pull_request(head='b' * 40), ''), 'rev-list --count b': (0, '0', '')})
        self.assertEqual(self.end(runner)[1], [])

    def test_commits_after_a_pull_request_closed_without_a_merge_are_a_gap(self):
        runner = Runner(**{'pr list': (0, pull_request('CLOSED', head='b' * 40), ''), 'rev-list --count b': (0, '3', '')})
        self.assertIn('commity, których nie ma w PR #7', self.end(runner)[1][0])
        self.assertEqual(self.end(Runner(**{'pr list': (0, pull_request('CLOSED'), '')}))[1], [])

    def test_pull_request_head_unknown_locally_is_a_gap_that_says_so(self):
        runner = Runner(**{'pr list': (0, pull_request(head='b' * 40), ''), 'rev-list --count b': (128, '', 'bad revision')})
        self.assertEqual(self.end(runner)[1], [
            'nie porównano gałęzi epic/wishlist z PR #7: brak jego commita lokalnie (git fetch)', UNKNOWN])

    def test_local_commits_without_a_pull_request_are_a_gap(self):
        gaps = self.end(Runner(**{'pr list': (0, '[]', ''), '--not --remotes': (0, '3', '')}))[1]
        self.assertEqual(gaps, ['gałąź epic/wishlist: 3 commitów poza zdalnym repozytorium i bez PR'])

    def test_pushed_branch_without_a_pull_request_is_no_gap(self):
        self.assertEqual(self.end(Runner(**{'pr list': (0, '[]', '')}))[1], [])

    def test_failing_gh_is_a_gap_not_a_pass(self):
        gaps = self.end(Runner(**{'pr list': (1, '', 'HTTP 502')}))[1]
        self.assertEqual(gaps, ['nie sprawdzono PR gałęzi epic/wishlist (gh: HTTP 502)', UNKNOWN])

    def test_a_state_that_could_not_be_read_ends_it_with_nothing_stopped_or_written(self):
        # the pull request behind a failed command may be open: the stack and the telemetry wait, as for an open one
        failures = {
            'status --porcelain': (128, '', 'fatal: index file corrupt'),
            'rev-parse --abbrev-ref': (127, '', 'git: TimeoutExpired'),
            '--not --remotes': (128, '', 'fatal: bad object'),
            'pr list': (127, '', 'gh: TimeoutExpired'),
            'rev-list --count b': (127, '', 'git: TimeoutExpired'),
        }
        for words, answer in failures.items():
            for merging in (False, True):
                rules = {'pr list': (0, pull_request(head='b' * 40), '')}
                rules[words] = answer
                runner = Runner(containers=['wish1'], **rules)
                with self.subTest(words, merging=merging):
                    text, gaps = self.end(runner, merging=merging)
                    self.assertEqual(gaps[-1], UNKNOWN)
                    self.assertEqual(len(gaps), 2)
                    self.assert_nothing_done(runner)
                    self.assertEqual(runner.ran('pr merge'), [])
                    self.assertEqual(runner.containers, ['wish1'])
                    self.assertTrue(text.splitlines()[-1].startswith('session-end: BRAKI (2): '))

    def test_trunk_branch_has_no_pull_request_check(self):
        runner = Runner(**{'rev-parse --abbrev-ref': (0, 'develop', '')})
        self.assertEqual(self.end(runner)[1], [])
        self.assertEqual(runner.ran('pr list'), [])

    def test_stacks_of_this_worktree_are_stopped_by_project_name(self):
        runner = Runner(containers=['wish1', 'wish1', 'wish2'])
        text, gaps = self.end(runner)
        self.assertEqual(gaps, [])
        self.assertEqual(runner.ran('docker compose'), ['docker compose -p wish1 down', 'docker compose -p wish2 down'])
        self.assertIn('stos wish1 zatrzymany', text)

    def test_stack_of_another_worktree_is_never_stopped(self):
        runner = Runner(containers=['wish1'], elsewhere=['other', 'other'])
        self.assertEqual(self.end(runner)[1], [])
        self.assertEqual(runner.ran('docker compose'), ['docker compose -p wish1 down'])

    def test_project_shared_with_another_directory_is_a_gap_and_is_not_stopped(self):
        runner = Runner(containers=['wish1', 'shop'], elsewhere=['shop'])
        gaps = self.end(runner)[1]
        self.assertEqual(gaps, ['stos shop ma też kontenery z /another/worktree: nie zatrzymuję, zatrzymaj go ręcznie'])
        self.assertEqual(runner.ran('docker compose'), ['docker compose -p wish1 down'])

    def test_stack_of_the_main_checkout_is_not_stopped(self):
        with tempfile.TemporaryDirectory() as main:
            main = os.path.realpath(main)
            os.mkdir(os.path.join(main, '.git'))
            runner = Runner(containers=['shop'], cwd=main, **{'rev-parse --show-toplevel': (0, main, '')})
            lines, gaps = session_end.session_end(main, SESSION, runner)
            self.assertEqual(gaps, [])
            self.assertEqual(runner.ran('docker'), [])
            self.assertEqual([call for call in runner.calls if ' -C ' in call and 'rev-parse' not in call],
                             ['git -C %s pull --ff-only --quiet' % MAIN])   # the only command that changes it
            self.assertEqual(session_end.look(main, runner)[2], [])

    def test_stack_that_does_not_stop_is_a_gap_and_the_rest_still_runs(self):
        runner = Runner(containers=['wish1'], compose=(1, '', 'cannot stop'))
        gaps = self.end(runner)[1]
        self.assertEqual(gaps, ['stos wish1 nie został zatrzymany (cannot stop)'])
        self.assertEqual(len(runner.ran('telemetry.py')), 1)

    def test_failing_telemetry_and_missing_session_are_gaps(self):
        gaps = self.end(Runner(**{'telemetry.py': (1, '', 'telemetry: brak transkryptu sesji')}))[1]
        self.assertEqual(gaps, ['telemetria: telemetry: brak transkryptu sesji'])
        runner = Runner()
        self.assertEqual(self.end(runner, session=None)[1], ['telemetria: nie ustalono sesji (brak CLAUDE_CODE_SESSION_ID)'])
        self.assertEqual(runner.ran('telemetry.py'), [])

    def test_directory_outside_a_repository_is_a_gap(self):
        gaps = self.end(Runner(**{'rev-parse --show-toplevel': (128, '', 'not a git repository')}))[1]
        self.assertEqual(len(gaps), 1)


class HookTest(unittest.TestCase):
    def answer(self, runner, session_id='self', **extra):
        data = {'hook_event_name': 'PreToolUse', 'cwd': CWD, 'session_id': SESSION,
                'tool_input': {'session_id': session_id}}
        data.update(extra)
        return session_end.hook(io.StringIO(json.dumps(data)), runner)

    def test_nothing_left_gives_no_opinion(self):
        self.assertEqual(self.answer(Runner()), '')

    def test_gaps_ask_the_owner_with_the_list(self):
        answer = json.loads(self.answer(Runner(**{'pr list': (0, pull_request('OPEN'), '')})))['hookSpecificOutput']
        self.assertEqual(answer['permissionDecision'], 'ask')
        self.assertEqual(answer['hookEventName'], 'PreToolUse')
        self.assertIn('session-end: BRAKI (1): PR #7 jest otwarty', answer['permissionDecisionReason'])

    def test_running_stack_denies_and_nothing_is_stopped_or_written(self):
        runner = Runner(containers=['wish1'], **{'pr list': (0, pull_request('OPEN'), '')})
        answer = json.loads(self.answer(runner))['hookSpecificOutput']
        self.assertEqual(answer['permissionDecision'], 'deny')
        self.assertIn('wish1', answer['permissionDecisionReason'])
        self.assertIn('/session-end', answer['permissionDecisionReason'])
        self.assertEqual(runner.ran('docker compose') + runner.ran('telemetry.py') + runner.ran('pull'), [])

    def test_stopped_containers_ask_instead_of_denying(self):
        answer = json.loads(self.answer(Runner(containers=['wish1'], state='exited')))['hookSpecificOutput']
        self.assertEqual(answer['permissionDecision'], 'ask')
        self.assertIn('zostały kontenery stosu wish1', answer['permissionDecisionReason'])

    def test_running_project_shared_with_another_directory_asks_instead_of_denying(self):
        answer = json.loads(self.answer(Runner(containers=['shop'], elsewhere=['shop'])))['hookSpecificOutput']
        self.assertEqual(answer['permissionDecision'], 'ask')
        self.assertIn('zostały kontenery stosu shop', answer['permissionDecisionReason'])

    def test_the_time_budget_of_the_look_is_below_the_time_limit_of_the_hook(self):
        with open(os.path.join(CWD, '..', '..', '.claude', 'settings.json'), encoding='utf-8') as file:
            limit = json.load(file)['hooks']['PreToolUse'][0]['hooks'][0]['timeout']
        self.assertLess(session_end.HOOK_BUDGET, limit)

    def test_commands_share_the_time_budget_and_one_without_time_is_a_gap(self):
        now = [0.0]
        timeouts = []
        runner = Runner()

        def slow(args, cwd, timeout=session_end.TIMEOUT):
            timeouts.append(timeout)
            now[0] += 100     # every command takes 100 s of the 240
            return runner(args, cwd, timeout)

        data = {'cwd': CWD, 'session_id': SESSION, 'tool_input': {'session_id': 'self'}}
        answer = json.loads(session_end.hook(io.StringIO(json.dumps(data)), slow, lambda: now[0]))['hookSpecificOutput']
        self.assertEqual(timeouts, [60, 60, 40])      # the third gets what is left, the rest does not run
        self.assertEqual(runner.ran('pull'), [])
        self.assertEqual(answer['permissionDecision'], 'ask')
        self.assertIn('limit czasu hooka', answer['permissionDecisionReason'])

    def test_docker_that_does_not_answer_asks(self):
        runner = Runner()
        runner.docker = (1, '', 'Cannot connect to the Docker daemon')
        answer = json.loads(self.answer(runner))['hookSpecificOutput']
        self.assertEqual(answer['permissionDecision'], 'ask')
        self.assertIn('nie sprawdzono stosu Dockera', answer['permissionDecisionReason'])

    def test_archiving_another_session_is_not_checked(self):
        runner = Runner(**{'status --porcelain': (0, ' M a', '')})
        self.assertEqual(self.answer(runner, session_id='local_123'), '')
        self.assertEqual(runner.calls, [])

    def test_broken_input_asks_instead_of_passing(self):
        self.assertIn('"ask"', session_end.hook(io.StringIO('not json'), Runner()))
        self.assertIn('"ask"', self.answer(Runner(), cwd=None))


class StartTest(unittest.TestCase):
    def line(self, runner, cwd=CWD):
        return session_end.start(io.StringIO(json.dumps({'hook_event_name': 'SessionStart', 'cwd': cwd})), runner)

    def test_updated_checkout_says_nothing(self):
        runner = Runner()
        self.assertEqual(self.line(runner), '')
        self.assertEqual(runner.ran('pull'), ['git -C %s pull --ff-only --quiet' % MAIN])

    def test_checkout_that_was_not_updated_is_one_line_for_a_session_in_a_worktree(self):
        line = self.line(Runner(**{'pull --ff-only': (1, '', 'fatal: Not possible to fast-forward, aborting.')}))
        self.assertTrue(line.startswith('session-start: główny checkout nie został zaktualizowany'))
        self.assertIn('Not possible to fast-forward', line)
        runner = Runner(**{'-C %s rev-parse --abbrev-ref' % MAIN: (0, 'fix/x', '')})
        self.assertIn('stoi na fix/x, nie na develop', self.line(runner))
        self.assertEqual(runner.ran('pull'), [])

    def test_session_in_the_checkout_itself_gets_no_line(self):
        runner = Runner(**{'-C %s rev-parse --abbrev-ref' % MAIN: (0, 'fix/x', '')})
        self.assertEqual(self.line(runner, cwd=MAIN), '')

    def test_broken_input_still_updates(self):
        runner = Runner()
        self.assertEqual(session_end.start(io.StringIO('not json'), runner), '')
        self.assertEqual(len(runner.ran('pull')), 1)

    def test_the_hook_is_configured_for_new_sessions_only(self):
        with open(os.path.join(CWD, '..', '..', '.claude', 'settings.json'), encoding='utf-8') as file:
            entry = json.load(file)['hooks']['SessionStart'][0]
        self.assertEqual(entry['matcher'], 'startup')
        self.assertIn('session_end.py --checkout', entry['hooks'][0]['command'])
        # A hook that is killed says nothing: all its commands fit in its time limit.
        self.assertLess(2 * session_end.LOCAL_TIMEOUT + session_end.PULL_TIMEOUT, entry['hooks'][0]['timeout'])

    def test_unknown_checkout_is_one_line(self):
        runner = Runner(**{'--git-common-dir': (128, '', 'fatal: not a git repository')})
        self.assertIn('nie ustalono głównego checkoutu (fatal: not a git repository)', self.line(runner, cwd=os.getcwd()))


class MainTest(unittest.TestCase):
    def test_unknown_argument_is_a_usage_error(self):
        self.assertEqual(session_end.main(['--bogus']), 2)
        self.assertEqual(session_end.main(['--merge', '--hook']), 2)


if __name__ == '__main__':
    unittest.main()
