"""Structure tests of the repository rulesets in this directory (offline, standard library only).

The files are request bodies of `POST /repos/{owner}/{repo}/rulesets`. GitHub applies the bypass list of a ruleset to
all of its rules, so the deploy branches (`deploy` and `deploy-images`, the snapshots Argo CD tracks) are protected by
two rulesets, both covering exactly these two refs: `deploy` (deletion and non-fast-forward, no bypass
actor at all) and `deploy-push` (the rules `creation` and `update`, whose only bypass actor is the deploy key, so
nobody else can create the branch on any commit). The tests also try the
ways of weakening them: a bypass actor in the ruleset with the unconditional rules, another actor type, a mode other
than `always`, another rule next to `creation` and `update`, either of them missing, a wider ref pattern.

`main` and `epic/*` follow the same split into two rulesets: `main` and `epic` (deletion and non-fast-forward) and
`main-merge` (pull request and the required checks `checks` and `e2e`) and `epic-merge` (pull request only: epic branches
have no automatic CI, so a required check would block every merge into them; the tests refuse one). `main`, `epic` and
`epic-merge` have no bypass actor, so nobody, the repository owner included, pushes directly, deletes the branch or
force-pushes. `main-merge` (and `develop-merge`, below) has exactly two bypass actors, both in the mode `pull_request`
(they can bypass when they merge a pull request, never with a direct push): the GitHub App of the workflow merge-override
(.github/workflows/merge-override.yml; its key is a secret of the environment `merge-override`, so using it takes the
approval of the user) and the role Repository admin (the owner merges from the page of the pull request; agents share
that role through the owner's token and are forbidden by the rule in CLAUDE.md, not by GitHub;
docs/features/agent-security/spec.md, R8). The tests try the ways of adding another bypass actor (any actor type and
mode, another role, another app, a third actor, an actor on `epic-merge` or on a ruleset with the unconditional rules)
and of weakening the rules.

`develop` (the branch that pull requests of work branches go into; the promotion candidate `promote/<date>` is cut from it
and goes into main) has the same split: `develop` (deletion and non-fast-forward) and `develop-merge` (pull request and the
one required check `quick`, without the strict policy: a branch need not be up to date with develop). `develop` has no bypass actor;
`develop-merge` has the same two actors as `main-merge`. The merge methods of `main-merge` and `develop-merge` are exactly `merge` and `squash` (no `rebase`). The tests try
an extra bypass actor, a missing or extra required check, a wider ref pattern, `rebase` allowed and the strict policy off
on main.
The required checks of `main-merge` and `develop-merge` are bound to the GitHub Actions app (`integration_id` 15368), so a commit status
posted by another token with the same name does not satisfy them; the tests try a missing and a wrong id.
The files are only request bodies: the owner applies them on GitHub.
"""
import copy
import json
import os
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
UNCONDITIONAL = {"deletion", "non_fast_forward"}
DEPLOY_REFS = ["refs/heads/deploy", "refs/heads/deploy-images"]
MERGE_RULES = ["pull_request", "required_status_checks"]
# The rules of the merge ruleset of each branch ruleset: epic branches have no automatic CI, so no required check there.
MERGE_RULES_BY_BASE = {"main": MERGE_RULES, "develop": MERGE_RULES, "epic": ["pull_request"]}
REQUIRED_CHECKS = {"checks", "e2e"}
# The required checks of the merge ruleset of each branch ruleset: main at least these (the run of the CI reports them
# for every change into main), develop exactly `quick` (the fast level; `checks` and `e2e` are not reported there), epic
# none (no automatic CI on epic branches).
REQUIRED_BY_BASE = {"main": REQUIRED_CHECKS, "epic": set(), "develop": {"quick"}}
# The ref pattern of each branch ruleset, exactly, and the merge methods its merge ruleset allows (no `rebase` anywhere).
REFS_BY_BASE = {"main": ["~DEFAULT_BRANCH"], "epic": ["refs/heads/epic/*"], "develop": ["refs/heads/develop"]}
MERGE_METHODS = {"merge", "squash"}
# The app a required check must come from: GitHub Actions (`gh api apps/github-actions --jq .id`). Without it any token with write
# access can post a commit status named like the check and satisfy the rule.
GITHUB_ACTIONS_APP = 15368
PINNED_BASES = ("main", "develop")
BASES = ("main", "epic", "develop")
# The GitHub App of the workflow merge-override (its App ID; infra/k8s/README.md, "Merge override"). Installed on this
# repository only; it merges a pull request into main or develop past the required checks after the user's approval.
MERGE_APP_ID = 5890224
MERGE_APP_ACTOR = {"actor_id": MERGE_APP_ID, "actor_type": "Integration", "bypass_mode": "pull_request"}
# The role Repository admin (actor_id 5), the owner's role: the owner merges a pull request past the required checks from
# its page. Agents act with the owner's token, so GitHub gives them the same bypass; CLAUDE.md forbids them to use it.
OWNER_ROLE_ACTOR = {"actor_id": 5, "actor_type": "RepositoryRole", "bypass_mode": "pull_request"}
# The bypass actors of the merge ruleset of each branch ruleset, exactly and in this order (the order GitHub returns):
# the app and the admin role on main-merge and develop-merge, nobody on epic-merge.
MERGE_BYPASS = {"main": [MERGE_APP_ACTOR, OWNER_ROLE_ACTOR], "epic": [], "develop": [MERGE_APP_ACTOR, OWNER_ROLE_ACTOR]}


def load(name):
    with open(os.path.join(HERE, name), encoding="utf-8") as file:
        return json.load(file)


def problems(deploy, push):
    """What is wrong with the pair of rulesets that protect the deploy branches (empty list: nothing)."""
    found = []
    for ruleset in (deploy, push):
        name = ruleset.get("name")
        if ruleset.get("target") != "branch":
            found.append(f"{name}: target is not branch")
        if ruleset.get("enforcement") != "active":
            found.append(f"{name}: enforcement is not active")
        ref_name = ruleset.get("conditions", {}).get("ref_name", {})
        if ref_name.get("include") != DEPLOY_REFS or ref_name.get("exclude") != []:
            found.append(f"{name}: the ref pattern is not exactly {' and '.join(DEPLOY_REFS)} without exclusions")
    deploy_types = [rule.get("type") for rule in deploy.get("rules", [])]
    if sorted(deploy_types) != sorted(UNCONDITIONAL):
        found.append(f"deploy: the rules are {deploy_types}, not deletion and non_fast_forward")
    if any(rule.get("parameters") for rule in deploy.get("rules", [])):
        found.append("deploy: a rule has parameters (an exception)")
    if deploy.get("bypass_actors") != []:
        found.append("deploy: has a bypass actor (it would lift deletion and non_fast_forward for it)")
    if sorted(rule.get("type") for rule in push.get("rules", [])) != ["creation", "update"]:
        found.append("deploy-push: the rules must be exactly creation and update")
    if any(rule.get("parameters") for rule in push.get("rules", [])):
        found.append("deploy-push: a rule has parameters")
    actors = push.get("bypass_actors")
    if not (isinstance(actors, list) and len(actors) == 1):
        found.append("deploy-push: must have exactly one bypass actor")
    else:
        actor = actors[0]
        if actor.get("actor_type") != "DeployKey":
            found.append("deploy-push: the bypass actor is not a DeployKey")
        if actor.get("actor_id") is not None:
            found.append("deploy-push: a DeployKey bypass actor has no actor_id")
        if actor.get("bypass_mode") != "always":
            found.append("deploy-push: the bypass mode is not always")
    if UNCONDITIONAL & {rule.get("type") for rule in push.get("rules", [])}:
        found.append("deploy-push: has deletion or non_fast_forward next to a bypass actor")
    return found



def merge_problems(plain, merge):
    """What is wrong with a branch's pair of rulesets: `plain` (deletion, non-fast-forward; no bypass actor) and `merge`
    (pull request, required checks; the bypass actors of MERGE_BYPASS and no other)."""
    found = []
    base = plain.get("name")
    if merge.get("name") != f"{base}-merge":
        found.append(f"{base}: the merge ruleset is not named {base}-merge")
    for ruleset in (plain, merge):
        name = ruleset.get("name")
        if ruleset.get("target") != "branch":
            found.append(f"{name}: target is not branch")
        if ruleset.get("enforcement") != "active":
            found.append(f"{name}: enforcement is not active")
    if plain.get("conditions") != merge.get("conditions"):
        found.append(f"{base}: the ref pattern of the merge ruleset differs from its pair")
    ref_name = plain.get("conditions", {}).get("ref_name", {})
    if base in REFS_BY_BASE and (ref_name.get("include") != REFS_BY_BASE[base] or ref_name.get("exclude") != []):
        found.append(f"{base}: the ref pattern is not exactly {REFS_BY_BASE[base]} without exclusions")
    plain_types = [rule.get("type") for rule in plain.get("rules", [])]
    if sorted(plain_types) != sorted(UNCONDITIONAL):
        found.append(f"{base}: the rules are {plain_types}, not deletion and non_fast_forward")
    if plain.get("bypass_actors") != []:
        found.append(f"{base}: has a bypass actor (it would lift deletion and non_fast_forward for it)")
    merge_types = sorted(rule.get("type") for rule in merge.get("rules", []))
    expected_rules = MERGE_RULES_BY_BASE.get(base, MERGE_RULES)
    if merge_types != expected_rules:
        found.append(f"{base}-merge: the rules are {merge_types}, not {' and '.join(expected_rules)}")
    checks = set()
    check_list = []
    strict = None
    methods = None
    for rule in merge.get("rules", []):
        if rule.get("type") == "required_status_checks":
            parameters = rule.get("parameters", {})
            check_list = [check.get("context") for check in parameters.get("required_status_checks", [])]
            checks = set(check_list)
            strict = parameters.get("strict_required_status_checks_policy")
        if rule.get("type") == "pull_request":
            methods = rule.get("parameters", {}).get("allowed_merge_methods")
    if base in PINNED_BASES:
        for rule in merge.get("rules", []):
            if rule.get("type") == "required_status_checks":
                for check in rule.get("parameters", {}).get("required_status_checks", []):
                    if check.get("integration_id") != GITHUB_ACTIONS_APP or isinstance(check.get("integration_id"), bool):
                        found.append(f"{base}-merge: the required check {check.get('context')} is not bound to GitHub Actions (integration_id {GITHUB_ACTIONS_APP})")
    required = REQUIRED_BY_BASE.get(base, REQUIRED_CHECKS)
    if base == "develop":
        if check_list != ["quick"]:
            found.append(f"{base}-merge: the required checks {sorted(checks)} are not exactly quick")
    elif base == "epic":
        if check_list:
            found.append(f"{base}-merge: has required checks {check_list} (epic branches have no automatic CI, so nothing could ever report them)")
    elif not required <= checks:
        found.append(f"{base}-merge: the required checks {sorted(checks)} lack checks or e2e")
    if base == "main" and strict is not True:
        found.append(f"{base}-merge: the strict policy of the required checks is off (a branch must be up to date with {base})")
    if not isinstance(methods, list) or set(methods) != MERGE_METHODS or len(methods) != len(MERGE_METHODS):
        found.append(f"{base}-merge: the merge methods are {methods}, not exactly merge and squash")
    allowed = MERGE_BYPASS.get(base, [])
    if merge.get("bypass_actors") != allowed:
        who = "only the app of the workflow merge-override and the role Repository admin, in the mode pull_request" if allowed else "nobody"
        found.append(f"{base}-merge: wrong bypass actors ({who} may merge without green checks and e2e)")
    return found


class DeployRulesets(unittest.TestCase):
    def setUp(self):
        self.deploy = load("deploy.json")
        self.push = load("deploy-push.json")

    def test_the_files_as_committed_have_no_problems(self):
        self.assertEqual([], problems(self.deploy, self.push))

    def test_both_rulesets_cover_deploy_and_deploy_images(self):
        for ruleset in (self.deploy, self.push):
            self.assertEqual(DEPLOY_REFS, ruleset["conditions"]["ref_name"]["include"])
            self.assertEqual([], ruleset["conditions"]["ref_name"]["exclude"])

    def test_names(self):
        self.assertEqual("deploy", self.deploy["name"])
        self.assertEqual("deploy-push", self.push["name"])

    def test_deploy_forbids_deletion_and_force_push_for_everyone(self):
        self.assertEqual([], self.deploy["bypass_actors"])
        self.assertEqual({"deletion", "non_fast_forward"}, {rule["type"] for rule in self.deploy["rules"]})

    def test_only_the_deploy_key_may_create_and_update(self):
        self.assertEqual(
            [{"actor_type": "DeployKey", "actor_id": None, "bypass_mode": "always"}], self.push["bypass_actors"]
        )
        self.assertEqual(["creation", "update"], sorted(rule["type"] for rule in self.push["rules"]))

    def test_every_ruleset_with_a_bypass_actor_lacks_the_unconditional_rules(self):
        for name in sorted(os.listdir(HERE)):
            if not name.endswith(".json"):
                continue
            ruleset = load(name)
            if ruleset.get("bypass_actors"):
                self.assertFalse(UNCONDITIONAL & {rule["type"] for rule in ruleset["rules"]}, name)


class AttemptsToWeakenThem(unittest.TestCase):
    """The check itself must catch each weakening (a check that always passes proves nothing)."""

    def setUp(self):
        self.deploy = load("deploy.json")
        self.push = load("deploy-push.json")

    def assert_caught(self, deploy, push, expected):
        found = problems(deploy, push)
        self.assertTrue(any(expected in line for line in found), f"{expected!r} not in {found}")

    def test_bypass_actor_in_deploy(self):
        deploy = copy.deepcopy(self.deploy)
        deploy["bypass_actors"] = [{"actor_type": "DeployKey", "actor_id": None, "bypass_mode": "always"}]
        self.assert_caught(deploy, self.push, "deploy: has a bypass actor")

    def test_unconditional_rules_moved_next_to_the_bypass_actor(self):
        push = copy.deepcopy(self.push)
        push["rules"].append({"type": "non_fast_forward"})
        self.assert_caught(self.deploy, push, "deploy-push")

    def test_missing_rule_in_deploy(self):
        for dropped in ("deletion", "non_fast_forward"):
            deploy = copy.deepcopy(self.deploy)
            deploy["rules"] = [rule for rule in deploy["rules"] if rule["type"] != dropped]
            self.assert_caught(deploy, self.push, "deploy: the rules are")

    def test_another_actor(self):
        for actor in (
            {"actor_type": "RepositoryRole", "actor_id": 5, "bypass_mode": "always"},
            {"actor_type": "OrganizationAdmin", "actor_id": 1, "bypass_mode": "always"},
            {"actor_type": "User", "actor_id": 1, "bypass_mode": "always"},
        ):
            push = copy.deepcopy(self.push)
            push["bypass_actors"] = [actor]
            self.assert_caught(self.deploy, push, "not a DeployKey")

    def test_missing_creation_or_update_in_deploy_push(self):
        for dropped in ("creation", "update"):
            push = copy.deepcopy(self.push)
            push["rules"] = [rule for rule in push["rules"] if rule["type"] != dropped]
            self.assert_caught(self.deploy, push, "creation and update")

    def test_second_actor(self):
        push = copy.deepcopy(self.push)
        push["bypass_actors"].append({"actor_type": "RepositoryRole", "actor_id": 5, "bypass_mode": "always"})
        self.assert_caught(self.deploy, push, "exactly one bypass actor")

    def test_other_bypass_mode(self):
        for mode in ("exempt", "pull_request"):
            push = copy.deepcopy(self.push)
            push["bypass_actors"][0]["bypass_mode"] = mode
            self.assert_caught(self.deploy, push, "bypass mode")

    def test_no_bypass_actor_at_all(self):
        push = copy.deepcopy(self.push)
        push["bypass_actors"] = []
        self.assert_caught(self.deploy, push, "exactly one bypass actor")

    def test_wider_ref_pattern_and_exclusions(self):
        for pattern in (
            ["refs/heads/*"],
            ["refs/heads/deploy*"],
            ["~DEFAULT_BRANCH"],
            ["refs/heads/deploy"],
            ["refs/heads/deploy-images"],
            ["refs/heads/deploy-images", "refs/heads/deploy"],
            ["refs/heads/deploy", "refs/heads/deploy-images", "refs/heads/main"],
            ["refs/heads/deploy", "refs/heads/main"],
        ):
            deploy = copy.deepcopy(self.deploy)
            deploy["conditions"]["ref_name"]["include"] = pattern
            self.assert_caught(deploy, self.push, "ref pattern")
        push = copy.deepcopy(self.push)
        push["conditions"]["ref_name"]["exclude"] = ["refs/heads/deploy-images"]
        self.assert_caught(self.deploy, push, "ref pattern")
        push = copy.deepcopy(self.push)
        push["conditions"]["ref_name"]["include"] = ["refs/heads/deploy"]
        self.assert_caught(self.deploy, push, "ref pattern")

    def test_not_active_or_not_a_branch_ruleset(self):
        deploy = copy.deepcopy(self.deploy)
        deploy["enforcement"] = "evaluate"
        self.assert_caught(deploy, self.push, "enforcement")
        push = copy.deepcopy(self.push)
        push["target"] = "tag"
        self.assert_caught(self.deploy, push, "target")

    def test_parameters_on_a_rule(self):
        deploy = copy.deepcopy(self.deploy)
        deploy["rules"][0]["parameters"] = {"anything": True}
        self.assert_caught(deploy, self.push, "parameters")
        push = copy.deepcopy(self.push)
        push["rules"][0]["parameters"] = {"update_allows_fetch_and_merge": True}
        self.assert_caught(self.deploy, push, "parameters")


class MergeRulesets(unittest.TestCase):
    def test_the_files_as_committed_have_no_problems(self):
        for base in BASES:
            self.assertEqual([], merge_problems(load(f"{base}.json"), load(f"{base}-merge.json")), base)

    def test_only_the_merge_app_and_the_admin_role_can_bypass_and_only_on_main_merge_and_develop_merge(self):
        self.assertEqual([MERGE_APP_ACTOR, OWNER_ROLE_ACTOR], load("main-merge.json")["bypass_actors"])
        self.assertEqual([], load("epic-merge.json")["bypass_actors"])
        self.assertEqual([MERGE_APP_ACTOR, OWNER_ROLE_ACTOR], load("develop-merge.json")["bypass_actors"])
        for base in BASES:
            self.assertEqual([], load(f"{base}.json")["bypass_actors"], base)

    def test_the_merge_app_is_a_real_app_id(self):
        self.assertIs(int, type(MERGE_APP_ID))
        self.assertGreater(MERGE_APP_ID, 0)

    def test_names_and_ref_patterns(self):
        for base in BASES:
            self.assertEqual(base, load(f"{base}.json")["name"])
            self.assertEqual(f"{base}-merge", load(f"{base}-merge.json")["name"])
        self.assertEqual(["~DEFAULT_BRANCH"], load("main.json")["conditions"]["ref_name"]["include"])
        self.assertEqual(["refs/heads/epic/*"], load("epic.json")["conditions"]["ref_name"]["include"])
        self.assertEqual(["refs/heads/develop"], load("develop.json")["conditions"]["ref_name"]["include"])
        self.assertEqual(["refs/heads/develop"], load("develop-merge.json")["conditions"]["ref_name"]["include"])
        for base in BASES:
            self.assertEqual([], load(f"{base}.json")["conditions"]["ref_name"]["exclude"])

    def test_epic_merge_is_a_pull_request_rule_and_no_required_check(self):
        self.assertEqual(["pull_request"], [rule["type"] for rule in load("epic-merge.json")["rules"]])

    def test_the_merge_rulesets_allow_squash_and_merge_commit_and_never_rebase(self):
        for base in BASES:
            rule = next(r for r in load(f"{base}-merge.json")["rules"] if r["type"] == "pull_request")
            self.assertEqual({"squash", "merge"}, set(rule["parameters"]["allowed_merge_methods"]), base)
            self.assertEqual(2, len(rule["parameters"]["allowed_merge_methods"]), base)
            self.assertEqual(0, rule["parameters"]["required_approving_review_count"], base)

    def test_develop_requires_exactly_quick_and_no_up_to_date_branch(self):
        rule = next(r for r in load("develop-merge.json")["rules"] if r["type"] == "required_status_checks")
        self.assertEqual([{"context": "quick", "integration_id": GITHUB_ACTIONS_APP}], rule["parameters"]["required_status_checks"])
        self.assertIs(False, rule["parameters"]["strict_required_status_checks_policy"])

    def test_develop_forbids_deletion_and_force_push_for_everyone(self):
        develop = load("develop.json")
        self.assertEqual({"deletion", "non_fast_forward"}, {rule["type"] for rule in develop["rules"]})
        self.assertEqual([], develop["bypass_actors"])
        self.assertFalse(any(rule.get("parameters") for rule in develop["rules"]))


class AttemptsToWeakenTheMergeRulesets(unittest.TestCase):
    """Each way of adding another bypass actor or weakening the merge rules must be caught."""

    BYPASS_ACTORS = (
        {"actor_type": "Integration", "actor_id": MERGE_APP_ID + 1, "bypass_mode": "pull_request"},
        {"actor_type": "Integration", "actor_id": 15368, "bypass_mode": "pull_request"},
        {"actor_type": "Integration", "actor_id": MERGE_APP_ID, "bypass_mode": "always"},
        {"actor_type": "Integration", "actor_id": MERGE_APP_ID, "bypass_mode": "exempt"},
        {"actor_type": "Integration", "actor_id": str(MERGE_APP_ID), "bypass_mode": "pull_request"},
        {"actor_type": "Integration", "actor_id": MERGE_APP_ID, "bypass_mode": "pull_request", "extra": True},
        {"actor_type": "User", "actor_id": MERGE_APP_ID, "bypass_mode": "pull_request"},
        {"actor_type": "RepositoryRole", "actor_id": 5, "bypass_mode": "pull_request"},
        {"actor_type": "RepositoryRole", "actor_id": 5, "bypass_mode": "always"},
        {"actor_type": "RepositoryRole", "actor_id": 5, "bypass_mode": "exempt"},
        {"actor_type": "RepositoryRole", "actor_id": 4, "bypass_mode": "pull_request"},
        {"actor_type": "RepositoryRole", "actor_id": 2, "bypass_mode": "always"},
        {"actor_type": "Integration", "actor_id": 1, "bypass_mode": "always"},
        {"actor_type": "DeployKey", "actor_id": None, "bypass_mode": "always"},
        {"actor_type": "OrganizationAdmin", "actor_id": 1, "bypass_mode": "pull_request"},
        {"actor_type": "Team", "actor_id": 1, "bypass_mode": "pull_request"},
        {"actor_type": "User", "actor_id": 1, "bypass_mode": "pull_request"},
    )

    def setUp(self):
        self.pairs = [(load(f"{base}.json"), load(f"{base}-merge.json")) for base in BASES]

    def assert_caught(self, change_plain, change_merge, expected):
        for plain, merge in self.pairs:
            plain, merge = copy.deepcopy(plain), copy.deepcopy(merge)
            change_plain(plain)
            change_merge(merge)
            found = merge_problems(plain, merge)
            self.assertTrue(any(expected in line for line in found), f"{expected!r} not in {found}")

    @staticmethod
    def keep(_):
        pass

    def test_any_other_bypass_actor_on_the_merge_ruleset(self):
        for actor in self.BYPASS_ACTORS:
            def replace(merge, actor=actor):
                merge["bypass_actors"] = [dict(actor)]
            self.assert_caught(self.keep, replace, "-merge: wrong bypass actors")

            def add(merge, actor=actor):
                merge["bypass_actors"] = list(merge["bypass_actors"]) + [dict(actor)]
            self.assert_caught(self.keep, add, "-merge: wrong bypass actors")

    def test_a_bypass_list_of_another_shape(self):
        for value in (None, {}, [{}], dict(MERGE_APP_ACTOR), [[dict(MERGE_APP_ACTOR)]]):
            def change(merge, value=value):
                merge["bypass_actors"] = value
            self.assert_caught(self.keep, change, "-merge: wrong bypass actors")

        def drop(merge):
            del merge["bypass_actors"]
        self.assert_caught(self.keep, drop, "-merge: wrong bypass actors")

    def test_the_merge_app_on_epic_merge_or_twice(self):
        epic = load("epic-merge.json")
        epic["bypass_actors"] = [dict(MERGE_APP_ACTOR)]
        self.assertIn("epic-merge: wrong bypass actors (nobody may", " ".join(merge_problems(load("epic.json"), epic)))
        for actors in ([MERGE_APP_ACTOR, MERGE_APP_ACTOR], [MERGE_APP_ACTOR, OWNER_ROLE_ACTOR, MERGE_APP_ACTOR],
                       [MERGE_APP_ACTOR, OWNER_ROLE_ACTOR, OWNER_ROLE_ACTOR], [OWNER_ROLE_ACTOR, OWNER_ROLE_ACTOR]):
            main = load("main-merge.json")
            main["bypass_actors"] = [dict(actor) for actor in actors]
            self.assertIn("main-merge: wrong bypass actors (only the app", " ".join(merge_problems(load("main.json"), main)))
        epic = load("epic-merge.json")
        epic["bypass_actors"] = [dict(OWNER_ROLE_ACTOR)]
        self.assertIn("epic-merge: wrong bypass actors (nobody may", " ".join(merge_problems(load("epic.json"), epic)))

    def test_a_merge_ruleset_without_the_app_or_the_admin_role_differs_from_the_ruleset_on_github(self):
        for base in PINNED_BASES:
            for actors in ([], [MERGE_APP_ACTOR], [OWNER_ROLE_ACTOR]):
                merge = load(f"{base}-merge.json")
                merge["bypass_actors"] = [dict(actor) for actor in actors]
                self.assertIn(f"{base}-merge: wrong bypass actors", " ".join(merge_problems(load(f"{base}.json"), merge)), actors)

    def test_bypass_actor_on_the_plain_ruleset(self):
        for actor in ({"actor_type": "RepositoryRole", "actor_id": 5, "bypass_mode": "pull_request"}, MERGE_APP_ACTOR):
            def change(plain, actor=actor):
                plain["bypass_actors"] = [dict(actor)]
            self.assert_caught(change, self.keep, "has a bypass actor")

    def test_unconditional_rule_moved_to_the_merge_ruleset(self):
        for moved in ("deletion", "non_fast_forward"):
            def change_plain(plain, moved=moved):
                plain["rules"] = [rule for rule in plain["rules"] if rule["type"] != moved]

            def change_merge(merge, moved=moved):
                merge["rules"].append({"type": moved})
            self.assert_caught(change_plain, change_merge, "the rules are")

    def test_missing_required_check(self):
        for dropped in ("checks", "e2e"):
            def change(merge, dropped=dropped):
                for rule in merge["rules"]:
                    if rule["type"] == "required_status_checks":
                        checks = rule["parameters"]["required_status_checks"]
                        rule["parameters"]["required_status_checks"] = [c for c in checks if c["context"] != dropped]
            plain, merge = (load("main.json"), load("main-merge.json"))
            change(merge)
            self.assertIn("lack checks or e2e", " ".join(merge_problems(plain, merge)), dropped)

    def test_a_required_check_on_epic_merge(self):
        # Re-adding any required check (any name, with or without the app id) would block every merge into an epic branch.
        plain = load("epic.json")
        for contexts in (["checks"], ["e2e"], ["checks", "e2e"], ["quick"], ["anything"]):
            merge = load("epic-merge.json")
            merge["rules"].append({"type": "required_status_checks", "parameters": {
                "strict_required_status_checks_policy": False, "do_not_enforce_on_create": True,
                "required_status_checks": [{"context": c, "integration_id": GITHUB_ACTIONS_APP} for c in contexts]}})
            found = " ".join(merge_problems(plain, merge))
            self.assertIn("epic-merge: the rules are", found, contexts)
            self.assertIn("epic-merge: has required checks", found, contexts)
        merge = load("epic-merge.json")
        merge["rules"][0] = {"type": "required_status_checks", "parameters": {"required_status_checks": [{"context": "checks"}]}}
        self.assertIn("epic-merge: the rules are", " ".join(merge_problems(plain, merge)))

    def test_develop_without_quick_or_with_other_checks(self):
        plain = load("develop.json")
        for contexts in ([], ["checks"], ["checks", "e2e"], ["quick", "checks"], ["quick", "e2e"], ["Quick"], ["quick "], ["quick", "quick"]):
            merge = load("develop-merge.json")
            for rule in merge["rules"]:
                if rule["type"] == "required_status_checks":
                    rule["parameters"]["required_status_checks"] = [{"context": c} for c in contexts]
            self.assertIn("not exactly quick", " ".join(merge_problems(plain, merge)), contexts)
        merge = load("develop-merge.json")
        merge["rules"] = [rule for rule in merge["rules"] if rule["type"] != "required_status_checks"]
        self.assertTrue(merge_problems(plain, merge))

    def test_a_required_check_must_come_from_github_actions(self):
        for base in PINNED_BASES:
            self.assertEqual([], merge_problems(load(f"{base}.json"), load(f"{base}-merge.json")), base)
            for value in ("missing", None, 0, 1, 15367, "15368", True, 15368.5):
                plain, merge = load(f"{base}.json"), load(f"{base}-merge.json")
                for rule in merge["rules"]:
                    if rule["type"] == "required_status_checks":
                        for check in rule["parameters"]["required_status_checks"][:1]:
                            if value == "missing":
                                del check["integration_id"]
                            else:
                                check["integration_id"] = value
                self.assertIn("not bound to GitHub Actions", " ".join(merge_problems(plain, merge)), (base, value))
            # Every required check, not only the first.
            plain, merge = load(f"{base}.json"), load(f"{base}-merge.json")
            for rule in merge["rules"]:
                if rule["type"] == "required_status_checks":
                    del rule["parameters"]["required_status_checks"][-1]["integration_id"]
            self.assertIn("not bound to GitHub Actions", " ".join(merge_problems(plain, merge)), base)

    def test_strict_policy_off_on_main(self):
        # A branch into main must be up to date with it: a change of main during the verification of a candidate (a hotfix)
        # must void the verification and ask for a new full CI.
        for base in ("main",):
            plain = load(f"{base}.json")
            for value in (False, None, "true", 1):
                merge = load(f"{base}-merge.json")
                for rule in merge["rules"]:
                    if rule["type"] == "required_status_checks":
                        rule["parameters"]["strict_required_status_checks_policy"] = value
                self.assertIn("strict policy", " ".join(merge_problems(plain, merge)), (base, value))
            merge = load(f"{base}-merge.json")
            for rule in merge["rules"]:
                if rule["type"] == "required_status_checks":
                    del rule["parameters"]["strict_required_status_checks_policy"]
            self.assertIn("strict policy", " ".join(merge_problems(plain, merge)), base)

    def test_main_requires_an_up_to_date_branch(self):
        rule = next(r for r in load("main-merge.json")["rules"] if r["type"] == "required_status_checks")
        self.assertIs(True, rule["parameters"]["strict_required_status_checks_policy"])

    def test_rebase_or_a_missing_method_on_any_merge_ruleset(self):
        for methods in (["merge", "squash", "rebase"], ["squash", "rebase"], ["rebase"], ["merge"], ["squash"], [], None, ["merge", "squash", "squash"], "merge"):
            def change(merge, methods=methods):
                for rule in merge["rules"]:
                    if rule["type"] == "pull_request":
                        rule["parameters"]["allowed_merge_methods"] = methods
            self.assert_caught(self.keep, change, "the merge methods are")

    def test_a_wider_or_other_ref_pattern(self):
        for base, patterns in (
            ("develop", (["refs/heads/*"], ["refs/heads/develop*"], ["~DEFAULT_BRANCH"], ["refs/heads/develop", "refs/heads/main"], ["refs/heads/dev"], [])),
            ("main", (["refs/heads/*"], ["~DEFAULT_BRANCH", "refs/heads/develop"])),
            ("epic", (["refs/heads/*"], ["refs/heads/epic/*", "refs/heads/develop"])),
        ):
            for pattern in patterns:
                plain, merge = load(f"{base}.json"), load(f"{base}-merge.json")
                plain["conditions"]["ref_name"]["include"] = list(pattern)
                merge["conditions"]["ref_name"]["include"] = list(pattern)
                self.assertIn("the ref pattern is not exactly", " ".join(merge_problems(plain, merge)), (base, pattern))
        plain, merge = load("develop.json"), load("develop-merge.json")
        plain["conditions"]["ref_name"]["exclude"] = merge["conditions"]["ref_name"]["exclude"] = ["refs/heads/develop"]
        self.assertIn("the ref pattern is not exactly", " ".join(merge_problems(plain, merge)))

    def test_an_extra_bypass_actor_on_the_develop_rulesets(self):
        # develop.json: no actor at all, the merge app included (it would lift deletion and non-fast-forward for it).
        for actor in self.BYPASS_ACTORS + (dict(MERGE_APP_ACTOR),):
            plain = load("develop.json")
            plain["bypass_actors"] = [dict(actor)]
            self.assertTrue(merge_problems(plain, load("develop-merge.json")), actor)
        # develop-merge.json: the merge app and the admin role; any other actor in place of either or next to them.
        both = [dict(MERGE_APP_ACTOR), dict(OWNER_ROLE_ACTOR)]
        for actors in [[dict(actor)] for actor in self.BYPASS_ACTORS] + [
            [dict(MERGE_APP_ACTOR), dict(actor)] for actor in self.BYPASS_ACTORS if actor != OWNER_ROLE_ACTOR
        ] + [[dict(actor), dict(OWNER_ROLE_ACTOR)] for actor in self.BYPASS_ACTORS] + [
            both + [dict(actor)] for actor in self.BYPASS_ACTORS
        ] + [[dict(MERGE_APP_ACTOR), dict(MERGE_APP_ACTOR)], []]:
            merge = load("develop-merge.json")
            merge["bypass_actors"] = actors
            self.assertIn("develop-merge: wrong bypass actors", " ".join(merge_problems(load("develop.json"), merge)), actors)

    def test_missing_pull_request_rule(self):
        def change(merge):
            merge["rules"] = [rule for rule in merge["rules"] if rule["type"] != "pull_request"]
        self.assert_caught(self.keep, change, "-merge: the rules are")

    def test_ref_pattern_differs_from_its_pair(self):
        def change(merge):
            merge["conditions"]["ref_name"]["exclude"] = ["refs/heads/epic/x"]
        self.assert_caught(self.keep, change, "ref pattern")

    def test_not_active(self):
        def change(merge):
            merge["enforcement"] = "evaluate"
        self.assert_caught(self.keep, change, "enforcement")


class MissingFile(unittest.TestCase):
    def test_a_missing_file_is_an_error(self):
        with self.assertRaises(FileNotFoundError):
            load("does-not-exist.json")


if __name__ == "__main__":
    unittest.main()
