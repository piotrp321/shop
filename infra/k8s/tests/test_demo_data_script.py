"""The script of the Job of the CronJob demo-data (files/scripts/demo-data.sh; docs/features/demo-scale/spec.md, "Job generatora na
serwerze (chart)") against stubs of bin/generate-demo, bin/seed-demo, bin/console and psql: it refuses without DEMO_DATA_CONFIRM
or a profile (64), runs the generator of the profile (DEMO_DATA_PROFILE) or the seed in a process group of its own, stops that
whole group (with the command it runs in the foreground, which may ignore TERM) on TERM (75), and touches nothing else (it reads no
free space). Every path writes one line of the
reason to the termination log and to the end of the log.

The stubs log one line per call ("<tool> <arguments>") in $STUB_DIR/calls. The generator stub behaves like bin/generate-demo: its
trap of TERM waits for the command in the foreground (bin/console), and the console stub ignores TERM with STUB_CONSOLE_IGNORES_TERM.
The tests run the script with the sh of the image that runs them (busybox in python:3.13-alpine, make -C infra/k8s check); the image
of the api runs it with dash and mawk, which CI does not test. The same tests with the shell and the tools of the image of the api
(Debian trixie: dash, util-linux setsid, mawk), from the root of the repository:

  docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD:/repo:ro" -w /repo/infra/k8s python:3.13-slim-trixie \\
    python -I -m unittest discover -s tests -p 'test_demo_data_script.py'
"""

import os
import pathlib
import re
import signal
import subprocess
import tempfile
import time
import unittest

from support import REPO

SCRIPT = REPO / "infra/k8s/charts/shop/files/scripts/demo-data.sh"
ANCHOR = "2026-11-19T00:00:00Z"
PROFILE_ARGS = (f"--anchor={ANCHOR}",)
# The generator and the seed: STUB_STEPS is a list of <label>:<seconds> (an underscore is a space in the label): each step sleeps, then
# prints its [OK] line as SymfonyStyle does. Then, with STUB_CONSOLE_SECONDS, bin/console runs in the foreground (that long); the exit code is STUB_EXIT. The trap of TERM is that of bin/generate-demo: it runs only when the command in the foreground has ended.
GENERATOR = r"""#!/bin/sh
echo "${0##*/} $*" >> "$STUB_DIR/calls"
echo $$ > "$STUB_DIR/generator.pid"
trap 'echo "${0##*/} TERM" >> "$STUB_DIR/calls"; exit 130' INT TERM
echo "${0##*/}: starting"
for step in ${STUB_STEPS:-}; do
  label="$(printf '%s' "${step%:*}" | tr _ ' ')"
  sleep "${step##*:}"
  printf ' [OK] %s: done (stub)\n' "$label"
done
if [ -n "${STUB_CONSOLE_SECONDS:-}" ]; then
  # Not on the output and the errors of the script: a console that outlived a stop would hold them open, and the test would wait
  # for its end instead of seeing that it still runs.
  bin/console demo-data:stub --from-generator > /dev/null 2>&1
fi
echo "${0##*/}: done"
exit "${STUB_EXIT:-0}"
"""

CONSOLE = r"""#!/bin/sh
echo "console $*" >> "$STUB_DIR/calls"
echo $$ > "$STUB_DIR/console.pid"
[ -z "${STUB_CONSOLE_IGNORES_TERM:-}" ] || trap '' TERM
sleep "${STUB_CONSOLE_SECONDS:-1}"
"""

PSQL = r"""#!/bin/sh
echo "psql $*" >> "$STUB_DIR/calls"
"""


def live_members(group):
    """The processes of the process group <group> that are not zombies (a zombie runs nothing and holds no session of the database)."""
    found = []
    for stat in pathlib.Path("/proc").glob("[0-9]*/stat"):
        try:
            line = stat.read_text()
        except OSError:
            continue
        fields = line[line.rindex(")") + 2 :].split()
        if int(fields[2]) == group and fields[0] != "Z":
            found.append(int(stat.parent.name))
    return found


def alive(pid):
    try:
        line = pathlib.Path(f"/proc/{pid}/stat").read_text()
    except OSError:
        return False
    return line[line.rindex(")") + 2 :].split()[0] != "Z"


def process_group(pid):
    line = pathlib.Path(f"/proc/{pid}/stat").read_text()
    return int(line[line.rindex(")") + 2 :].split()[2])


class Script(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.base = pathlib.Path(self.tmp.name)
        self.stubs = self.base / "stubs"
        self.app = self.base / "app"
        (self.app / "bin").mkdir(parents=True)
        self.stubs.mkdir()
        for path, text in ((self.stubs / "psql", PSQL), (self.app / "bin/generate-demo", GENERATOR),
                           (self.app / "bin/seed-demo", GENERATOR), (self.app / "bin/console", CONSOLE)):
            path.write_text(text)
            path.chmod(0o755)
        self.calls_file = self.base / "calls"
        self.calls_file.write_text("")
        self.termination_log = self.base / "termination-log"
        self.bystanders = []

    def tearDown(self):
        for bystander in self.bystanders:
            if bystander.poll() is None:
                bystander.kill()
            bystander.wait()
        self.tmp.cleanup()

    def environment(self, env):
        variables = {
            "PATH": f"{self.stubs}:{os.environ['PATH']}",
            "HOME": str(self.base),
            "TMPDIR": str(self.base),
            "STUB_DIR": str(self.base),
            "DEMO_DATA_CONFIRM": "generate",
            "DEMO_DATA_PROFILE": "medium",
            "DEMO_DATA_STOP_GRACE": "1",
            "DEMO_DATA_TERMINATION_LOG": str(self.termination_log),
        }
        variables.update(env)
        return {key: value for key, value in variables.items() if value is not None}

    def start(self, args=PROFILE_ARGS, **env):
        """The script in a process group of its own, which it shares with a process that is not the generator's (PID 1 of a container
        is in the group of the container), and one more process in the group of the test."""
        mate = subprocess.Popen(["sleep", "120"], process_group=0)
        self.bystanders.append(mate)
        self.bystanders.append(subprocess.Popen(["sleep", "120"]))
        return subprocess.Popen(["sh", str(SCRIPT), *args], cwd=self.app, env=self.environment(env), stdout=subprocess.PIPE,
                                stderr=subprocess.PIPE, text=True, process_group=mate.pid)

    def finish(self, process, timeout=60):
        out, err = process.communicate(timeout=timeout)
        return process.returncode, out, err

    def run_script(self, args=PROFILE_ARGS, **env):
        return self.finish(self.start(args, **env))

    def calls(self):
        return self.calls_file.read_text().splitlines()

    def started(self):
        return [call for call in self.calls() if call.startswith(("generate-demo", "seed-demo"))]

    def wait_for(self, path, seconds=20):
        deadline = time.time() + seconds
        while time.time() < deadline:
            if path.exists() and path.read_text().strip():
                return int(path.read_text().strip())
            time.sleep(0.1)
        self.fail(f"{path.name} did not appear in {seconds} s")

    def reason(self, code, out=None):
        """The one line of the termination log; with <out>, also the last line of the log."""
        lines = self.termination_log.read_text().splitlines()
        self.assertEqual(1, len(lines), lines)
        self.assertTrue(lines[0].startswith(f"exit {code}: "), lines[0])
        if out is not None:
            self.assertEqual(f"demo-data: {lines[0]}", out.splitlines()[-1], "the reason is the end of the log")
        return lines[0]

    def assert_the_rest_is_untouched(self):
        """Nothing but the group of the generator: the processes of the script's group and of the test's group live on, the script ran
        no psql (it never ends a session of the database) and bin/console ran only inside the generator."""
        for bystander in self.bystanders:
            self.assertIsNone(bystander.poll(), "a process outside the group of the generator was stopped")
        self.assertEqual([], [call for call in self.calls() if call.startswith("psql")])
        for call in self.calls():
            if call.startswith("console"):
                self.assertIn("--from-generator", call)

    def assert_the_group_is_gone(self):
        group = int((self.base / "generator.pid").read_text())
        self.assertEqual([], live_members(group), "processes of the group of the generator still run")
        if (self.base / "console.pid").exists():
            self.assertFalse(alive(int((self.base / "console.pid").read_text())), "the command in the foreground still runs")


class RefusalTest(Script):
    def test_without_the_confirmation_nothing_starts_and_the_code_is_64(self):
        for confirm in (None, "", "server", "medium", "GENERATE", " generate", "generate "):
            with self.subTest(confirm=confirm):
                self.calls_file.write_text("")
                code, out, _ = self.run_script(DEMO_DATA_CONFIRM=confirm)
                self.assertEqual(64, code, out)
                self.assertEqual([], self.started())
                self.assertEqual([], [call for call in self.calls() if call.startswith("df")], "nothing at all runs before the confirmation")
                self.assertIn("DEMO_DATA_CONFIRM", self.reason(64, out))

    def test_without_a_profile_or_with_a_bad_one_nothing_starts_and_the_code_is_64(self):
        for confirm in ("generate", "accounts"):
            for profile in (None, "", "Medium", "me dium", "medium;x", "../x"):
                with self.subTest(confirm=confirm, profile=profile):
                    self.calls_file.write_text("")
                    code, out, _ = self.run_script(DEMO_DATA_CONFIRM=confirm, DEMO_DATA_PROFILE=profile)
                    self.assertEqual(64, code, out)
                    self.assertEqual([], self.started())
                    self.assertIn("DEMO_DATA_PROFILE", self.reason(64, out))

    def test_arguments_of_the_old_command_are_refused(self):
        for argument in ("--profile=medium", "--min-free-gb=32"):
            with self.subTest(argument=argument):
                code, out, _ = self.run_script((argument,))
                self.assertEqual(64, code, out)
                self.assertEqual([], self.started())


class RunTest(Script):
    def test_the_profile_runs_the_generator_with_the_anchor_and_force_reset(self):
        code, out, _ = self.run_script(STUB_STEPS="Seeded:0")
        self.assertEqual(0, code, out)
        self.assertEqual([f"generate-demo --profile=medium --anchor={ANCHOR} --force-reset"], self.started())
        self.assertIn("generate-demo: done", out, "the output of the generator is in the log")
        self.assertIn(" [OK] Seeded: done (stub)", out)
        self.reason(0, out)
        self.assert_the_rest_is_untouched()

    def test_seed_runs_the_seed_and_not_the_generator(self):
        code, out, _ = self.run_script(DEMO_DATA_CONFIRM="seed", STUB_STEPS="Seeded:0")
        self.assertEqual(0, code, out)
        self.assertEqual(["seed-demo --force-reset"], self.started())
        self.assertIn("bin/seed-demo --force-reset ended with 0", self.reason(0, out))

    def test_any_profile_runs_whatever_the_chart_says(self):
        for profile in ("small", "server", "full"):
            with self.subTest(profile=profile):
                self.calls_file.write_text("")
                code, out, _ = self.run_script(DEMO_DATA_PROFILE=profile, STUB_STEPS="Seeded:0")
                self.assertEqual(0, code, out)
                self.assertEqual([f"generate-demo --profile={profile} --anchor={ANCHOR} --force-reset"], self.started())

    def test_without_an_anchor_the_generator_gets_none(self):
        code, out, _ = self.run_script(())
        self.assertEqual(0, code, out)
        self.assertEqual(["generate-demo --profile=medium --force-reset"], self.started())

    def test_accounts_runs_the_command_of_the_accounts_only(self):
        code, out, _ = self.run_script(DEMO_DATA_CONFIRM="accounts")
        self.assertEqual(0, code, out)
        self.assertEqual([], self.started())
        self.assertEqual(["console demo-data:accounts --demo-profile=medium"], [call for call in self.calls() if call.startswith("console")])
        self.assertIn("bin/console demo-data:accounts --demo-profile=medium ended with 0", self.reason(0, out))

    def test_the_code_of_the_generator_is_the_code_of_the_script(self):
        for exit_code in ("1", "2", "3"):
            with self.subTest(exit_code=exit_code):
                code, out, _ = self.run_script(STUB_EXIT=exit_code, STUB_STEPS="Seed:0 Products:0")
                self.assertEqual(int(exit_code), code, out)
                self.assertIn(" [OK] Products: done (stub)", out)
                self.assertIn(f"ended with {exit_code}", self.reason(exit_code, out))

    def test_the_generator_runs_in_a_process_group_of_its_own(self):
        process = self.start(STUB_CONSOLE_SECONDS="3")
        generator = self.wait_for(self.base / "generator.pid")
        self.wait_for(self.base / "console.pid")
        self.assertEqual(generator, process_group(generator))
        self.assertNotEqual(process.pid, process_group(generator))
        code, out, _ = self.finish(process)
        self.assertEqual(0, code, out)


class TermTest(Script):
    def test_term_stops_the_group_with_the_command_in_the_foreground(self):
        process = self.start(STUB_STEPS="Seed:0", STUB_CONSOLE_SECONDS="60", STUB_CONSOLE_IGNORES_TERM="1")
        self.wait_for(self.base / "console.pid")
        process.send_signal(signal.SIGTERM)
        code, out, _ = self.finish(process)
        self.assertEqual(75, code, out)
        self.assert_the_group_is_gone()
        self.assert_the_rest_is_untouched()
        self.assertIn("TERM", self.reason(75, out))


if __name__ == "__main__":
    unittest.main()
