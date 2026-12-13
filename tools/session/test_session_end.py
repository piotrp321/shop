"""Tests of session_end.py with a fake command runner: no git, gh or Docker is called."""
import io
import json
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import session_end  # noqa: E402

CWD = os.path.realpath(os.path.dirname(os.path.abspath(__file__)))
HEAD = 'a' * 40
SESSION = '01234567-89ab-cdef-0123-456789abcdef'


def pull_request(state='MERGED', head=HEAD, issues=()):
    return json.dumps([{'number': 7, 'state': state, 'headRefOid': head,
                        'closingIssuesReferences': [{'number': n, 'state': s} for n, s in issues]}])


class Runner:
    """Answers a command by the first rule whose words all occur in it; logs every command."""

    def __init__(self, **changed):
        self.calls = []
        self.containers = changed.pop('containers', [])   # project names, one per container of this worktree
        defaults = {
            'status --porcelain': (0, '', ''),
            'rev-parse --show-toplevel': (0, CWD, ''),
            'rev-parse --abbrev-ref': (0, 'epic/wishlist', ''),
            'rev-parse HEAD': (0, HEAD, ''),
            '--not --remotes': (0, '0', ''),
            'rev-list --count': (0, '0', ''),
            'pr list': (0, pull_request(), ''),
            'compose': (0, '', ''),
            'telemetry.py': (0, 'telemetry: sesja 01234567, epik wishlist; uzupełniono pliki 0 sesji', ''),
        }
        self.rules = dict(changed)   # a rule of the test is tried before the defaults
        self.rules.update((words, answer) for words, answer in defaults.items() if words not in changed)

    def __call__(self, args, cwd, timeout=60):
        line = ' '.join(args)
        self.calls.append(line)
        if line.startswith('docker ps'):
            return 0, '\n'.join(self.containers), ''
        for words, answer in self.rules.items():
            if all(word in line for word in words.split()):
                if 'compose' in words and answer[0] == 0:
                    self.containers = [c for c in self.containers if c != args[3]]
                return answer
        raise AssertionError('unexpected command: %s' % line)

    def ran(self, text):
        return [call for call in self.calls if text in call]


class SessionEndTest(unittest.TestCase):
    def end(self, runner, session=SESSION):
        lines, gaps = session_end.session_end(CWD, session, runner)
        return session_end.report(lines, gaps), gaps

    def test_everything_done(self):
        runner = Runner()
        text, gaps = self.end(runner)
        self.assertEqual(gaps, [])
        self.assertTrue(text.endswith('session-end: OK'))
        self.assertIn('PR #7 MERGED', text)
        self.assertEqual(runner.ran('docker compose'), [])
        self.assertEqual(len(runner.ran('telemetry.py session --session ' + SESSION)), 1)

    def test_uncommitted_files_are_a_gap(self):
        text, gaps = self.end(Runner(**{'status --porcelain': (0, ' M a\n?? b', '')}))
        self.assertEqual(gaps, ['niezacommitowane pliki: 2'])
        self.assertTrue(text.splitlines()[-1].startswith('session-end: BRAKI (1): '))

    def test_open_pull_request_is_a_gap_and_names_its_issues(self):
        text, gaps = self.end(Runner(**{'pr list': (0, pull_request('OPEN', issues=[(775, 'OPEN')]), '')}))
        self.assertEqual(len(gaps), 1)
        self.assertIn('PR #7 jest otwarty', gaps[0])
        self.assertIn('zgłoszenia: #775 OPEN', text)

    def test_commits_missing_from_the_pull_request_are_a_gap(self):
        runner = Runner(**{'pr list': (0, pull_request(head='b' * 40), ''), 'rev-list --count b': (0, '2', '')})
        self.assertIn('commity, których nie ma w PR #7', self.end(runner)[1][0])

    def test_head_behind_the_merged_pull_request_is_no_gap(self):
        runner = Runner(**{'pr list': (0, pull_request(head='b' * 40), ''), 'rev-list --count b': (0, '0', '')})
        self.assertEqual(self.end(runner)[1], [])

    def test_local_commits_without_a_pull_request_are_a_gap(self):
        gaps = self.end(Runner(**{'pr list': (0, '[]', ''), '--not --remotes': (0, '3', '')}))[1]
        self.assertEqual(gaps, ['gałąź epic/wishlist: 3 commitów poza zdalnym repozytorium i bez PR'])

    def test_pushed_branch_without_a_pull_request_is_no_gap(self):
        self.assertEqual(self.end(Runner(**{'pr list': (0, '[]', '')}))[1], [])

    def test_failing_gh_is_a_gap_not_a_pass(self):
        gaps = self.end(Runner(**{'pr list': (1, '', 'HTTP 502')}))[1]
        self.assertEqual(gaps, ['nie sprawdzono PR gałęzi epic/wishlist (gh: HTTP 502)'])

    def test_trunk_branch_has_no_pull_request_check(self):
        runner = Runner(**{'rev-parse --abbrev-ref': (0, 'develop', '')})
        self.assertEqual(self.end(runner)[1], [])
        self.assertEqual(runner.ran('pr list'), [])

    def test_stacks_of_this_worktree_are_stopped_by_project_name(self):
        runner = Runner(containers=['wish1', 'wish1', 'wish2'])
        text, gaps = self.end(runner)
        self.assertEqual(gaps, [])
        self.assertEqual(runner.ran('docker compose'), ['docker compose -p wish1 down', 'docker compose -p wish2 down'])
        self.assertIn('label=com.docker.compose.project.working_dir=' + CWD, runner.ran('docker ps')[0])
        self.assertIn('stos wish1 zatrzymany', text)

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

    def test_archiving_another_session_is_not_checked(self):
        runner = Runner(**{'status --porcelain': (0, ' M a', '')})
        self.assertEqual(self.answer(runner, session_id='local_123'), '')
        self.assertEqual(runner.calls, [])

    def test_broken_input_asks_instead_of_passing(self):
        self.assertIn('"ask"', session_end.hook(io.StringIO('not json'), Runner()))
        self.assertIn('"ask"', self.answer(Runner(), cwd=None))


class MainTest(unittest.TestCase):
    def test_unknown_argument_is_a_usage_error(self):
        self.assertEqual(session_end.main(['--bogus']), 2)


if __name__ == '__main__':
    unittest.main()
