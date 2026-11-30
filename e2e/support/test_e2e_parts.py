"""The split of the E2E suite in the CI workflow is sound: one positive weight of E2E_SHARD_WEIGHTS for every part
of the `e2e-shard` matrix. The weights themselves are not checked: they change with the tests and every rebalance."""

import os
import re
import unittest

WORKFLOW = os.path.join(os.path.dirname(__file__), '..', '..', '.github', 'workflows', 'ci.yml')
WEIGHTS_LINE = re.compile(r'^[ \t]*E2E_SHARD_WEIGHTS:[ \t]*(.*?)[ \t]*$', re.MULTILINE)
WEIGHTS = re.compile(r'^[1-9][0-9]*(:[1-9][0-9]*)*$')
JOB = re.compile(r'^  e2e-shard:\n(.*?)(?=^  \S|\Z)', re.MULTILINE | re.DOTALL)


def split_problem(text):
    """None when the split is sound, otherwise what is wrong with it."""
    values = {m.group(1).strip().strip('\'"') for m in WEIGHTS_LINE.finditer(text)}
    if len(values) != 1:
        return 'expected one E2E_SHARD_WEIGHTS, found %s' % (sorted(values) or 'none')
    weights = values.pop()
    if not WEIGHTS.match(weights):
        return 'E2E_SHARD_WEIGHTS is %r, not positive whole numbers joined by ":"' % weights
    job = JOB.search(text)
    parts = len(re.findall(r'^\s*- index:', job.group(1), re.MULTILINE)) if job else 0
    if parts < 2:
        return 'no e2e-shard matrix with parts'
    if parts != len(weights.split(':')):
        return '%d parts of the e2e-shard matrix, %d weights' % (parts, len(weights.split(':')))
    return None


class E2ePartsTest(unittest.TestCase):
    def setUp(self):
        with open(WORKFLOW, encoding='utf-8') as f:
            self.text = f.read()

    def test_the_ci_workflow_has_one_weight_for_every_part(self):
        self.assertIsNone(split_problem(self.text))

    def changed(self, change):
        changed = change(self.text)
        self.assertNotEqual(self.text, changed)
        return changed

    def test_a_weight_more_or_less_than_the_parts_is_not_sound(self):
        for change in (lambda w: w.rsplit(':', 1)[0], lambda w: w + ':50'):
            with self.subTest(weights=change('1:2:3:4')):
                text = self.changed(lambda t: re.sub(
                    r"(E2E_SHARD_WEIGHTS: )'([^']*)'", lambda m: "%s'%s'" % (m.group(1), change(m.group(2))), t))
                self.assertIn('weights', split_problem(text))

    def test_a_part_added_to_the_matrix_without_a_weight_is_not_sound(self):
        text = self.changed(lambda t: t.replace(
            '          - index: 1\n', '          - index: 9\n            after_e2e: false\n          - index: 1\n', 1))
        self.assertIn('parts', split_problem(text))

    def test_malformed_missing_or_conflicting_weights_are_not_sound(self):
        for text in ("E2E_SHARD_WEIGHTS: '125:x:107'\n", "E2E_SHARD_WEIGHTS: '0:1'\n", "E2E_SHARD_WEIGHTS: ''\n",
                     'jobs: {}\n', "a:\n  E2E_SHARD_WEIGHTS: '1:2'\nb:\n  E2E_SHARD_WEIGHTS: '2:1'\n"):
            with self.subTest(text=text):
                self.assertIn('E2E_SHARD_WEIGHTS', split_problem(text))


if __name__ == '__main__':
    unittest.main()
