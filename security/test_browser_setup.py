"""Hosted browser setup must retain package trust and propagate installation failures."""
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
INSTALLER = ROOT / '.github/scripts/install-playwright-browser.sh'


class BrowserSetupTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.path = Path(self.directory.name)
        self.bin = self.path / 'bin'
        self.bin.mkdir()
        state = tempfile.TemporaryDirectory()
        self.addCleanup(state.cleanup)
        self.state = Path(state.name)
        self.env = os.environ | {
            'PATH': str(self.bin) + os.pathsep + os.environ['PATH'],
            'GITHUB_ACTIONS': 'true', 'RUNNER_OS': 'Linux', 'BROWSER_SETUP_RECORD': str(self.path),
            'BROWSER_SETUP_STATE': str(self.state), 'KMP_BROWSER_KILL_GRACE': '0',
        }
        self.command('sudo', '''
import json, os, pathlib, sys
p = pathlib.Path(os.environ['BROWSER_SETUP_RECORD'])
command = sys.argv[1:]
if command[0] in ['test', 'grep']:
    sys.exit(1 if os.environ.get('MISSING_MIRROR') else 0)
if command[0] == 'tee':
    if os.environ.get('CONFIG_WRITE_FAILURE'):
        sys.exit(17)
    body = sys.stdin.read()
    (p / pathlib.Path(command[1]).name).write_text(body)
    if command[1].endswith('apt-mirrors.txt'):
        with (pathlib.Path(os.environ['BROWSER_SETUP_STATE']) / 'mirror-lists.jsonl').open('a') as record:
            record.write(json.dumps(body.splitlines()) + '\\n')
    sys.exit(0)
if command[0] in ['pkill', 'timeout']:
    with (pathlib.Path(os.environ['BROWSER_SETUP_STATE']) / 'recovery.jsonl').open('a') as record:
        record.write(json.dumps(command[1:]) + '\\n')
    sys.exit(124 if command[0] == 'timeout' else 1)
raise SystemExit('Unexpected privileged command: ' + repr(command))
''')
        self.command('curl', '''
import os, pathlib, sys
p = pathlib.Path(os.environ['BROWSER_SETUP_RECORD'])
url = sys.argv[-1]
with (p / 'probes.txt').open('a') as record:
    record.write(url + '\\n')
down = [host for host in os.environ.get('UNRESPONSIVE_MIRRORS', '').split(',') if host]
sys.exit(28 if any(host in url for host in down) else 0)
''')
        self.command('npx', '''
import json, os, pathlib, sys
state = pathlib.Path(os.environ['BROWSER_SETUP_STATE'])
with (state / 'cli.jsonl').open('a') as record:
    record.write(json.dumps({'cwd': os.getcwd(), 'args': sys.argv[1:]}) + '\\n')
step = 'DEPS_EXIT' if 'install-deps' in sys.argv else 'DOWNLOAD_EXIT'
sys.exit(int(os.environ.get(step, os.environ.get('INSTALL_EXIT', '0'))))
''')
        # Simulates a stalled attempt (exit 124) for the first TIMEOUT_FAILS calls, then runs the command.
        self.command('timeout', '''
import json, os, pathlib, subprocess, sys
state = pathlib.Path(os.environ['BROWSER_SETUP_STATE'])
args = sys.argv[1:]
with (state / 'timeout.jsonl').open('a') as record:
    record.write(json.dumps(args[:2]) + '\\n')
calls = len((state / 'timeout.jsonl').read_text().splitlines())
if calls <= int(os.environ.get('TIMEOUT_FAILS', '0')):
    sys.exit(124)
sys.exit(subprocess.run(args[2:]).returncode)
''')

    def records(self, name):
        path = self.state / name
        return [json.loads(line) for line in path.read_text().splitlines()] if path.exists() else []

    def command(self, name, script):
        path = self.bin / name
        path.write_text('#!/usr/bin/env python3\n' + script)
        path.chmod(0o755)

    def run_installer(self, *browsers, **environment):
        return subprocess.run(['bash', str(INSTALLER), *browsers], cwd=self.path,
                              env=self.env | environment, capture_output=True, text=True, timeout=10)

    def test_browser_arguments_and_locked_cli_are_preserved(self):
        result = self.run_installer('chromium', 'firefox', 'webkit')
        self.assertEqual(0, result.returncode, result.stderr)
        calls = self.records('cli.jsonl')
        self.assertEqual([str(ROOT / 'app')] * 2, [call['cwd'] for call in calls])
        self.assertEqual([
            ['--no-install', 'playwright', 'install-deps', 'chromium', 'firefox', 'webkit'],
            ['--no-install', 'playwright', 'install', 'chromium', 'firefox', 'webkit'],
        ], [call['args'] for call in calls])
        self.assertEqual([['--kill-after=10', '150']] * 2, self.records('timeout.jsonl'),
                         'Each step runs under its own time limit.')

    def test_only_mirror_and_network_configuration_are_written(self):
        self.assertEqual(0, self.run_installer('chromium').returncode)
        self.assertEqual({'bin', 'probes.txt', 'apt-mirrors.txt', '80-kmp-ci-browser-network'},
                         {p.name for p in self.path.iterdir()})
        mirrors = (self.path / 'apt-mirrors.txt').read_text().splitlines()
        self.assertEqual('https://mirrors.edge.kernel.org/ubuntu/\tpriority:1', mirrors[0])
        self.assertEqual(4, len(mirrors))
        self.assertTrue(any('security.ubuntu.com/ubuntu/' in value for value in mirrors))
        options = (self.path / '80-kmp-ci-browser-network').read_text()
        self.assertIn('APT::Update::Error-Mode "any";', options)
        self.assertNotIn('AllowUnauthenticated', options)
        self.assertNotIn('AllowInsecure', options)

    def test_mirrors_are_probed_through_their_signed_suite_index(self):
        self.assertEqual(0, self.run_installer('chromium').returncode)
        probes = (self.path / 'probes.txt').read_text().splitlines()
        self.assertEqual(4, len(probes))
        for url in probes:
            self.assertRegex(url, r'^https?://[a-z.]+/ubuntu/dists/[a-z]+/InRelease$')

    def test_unresponsive_mirrors_are_left_out_of_the_list(self):
        result = self.run_installer('chromium', UNRESPONSIVE_MIRRORS='mirrors.edge.kernel.org,://archive.ubuntu.com/')
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('Skipping unresponsive Ubuntu mirror: https://mirrors.edge.kernel.org/ubuntu/', result.stderr)
        mirrors = (self.path / 'apt-mirrors.txt').read_text().splitlines()
        self.assertEqual(['http://azure.archive.ubuntu.com/ubuntu/\tpriority:1',
                          'https://security.ubuntu.com/ubuntu/\tpriority:2'], mirrors)

    def test_no_responsive_mirror_blocks_before_installation(self):
        result = self.run_installer('chromium', UNRESPONSIVE_MIRRORS='ubuntu.com,kernel.org')
        self.assertEqual(1, result.returncode)
        self.assertEqual([], self.records('cli.jsonl'))
        self.assertFalse((self.path / 'apt-mirrors.txt').exists())

    def test_dependency_or_download_failure_blocks_the_job(self):
        result = self.run_installer('chromium', DEPS_EXIT='37')
        self.assertEqual(37, result.returncode)
        steps = [call['args'][2] for call in self.records('cli.jsonl')]
        self.assertEqual(['install-deps'] * 3, steps, 'Every dependency attempt fails; no browser download.')

        self.state.joinpath('cli.jsonl').unlink()
        self.state.joinpath('timeout.jsonl').unlink()
        result = self.run_installer('chromium', DOWNLOAD_EXIT='41')
        self.assertEqual(41, result.returncode)
        steps = [call['args'][2] for call in self.records('cli.jsonl')]
        self.assertEqual(['install-deps', 'install', 'install'], steps)

    def test_stalled_dependency_install_retries_with_the_next_mirror_first(self):
        result = self.run_installer('chromium', TIMEOUT_FAILS='1')
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('attempt 1 timed out after 150s (first mirror: https://mirrors.edge.kernel.org/ubuntu/)',
                      result.stderr)
        lists = self.records('mirror-lists.jsonl')
        self.assertEqual(2, len(lists))
        self.assertEqual('https://mirrors.edge.kernel.org/ubuntu/\tpriority:1', lists[0][0])
        self.assertEqual('http://azure.archive.ubuntu.com/ubuntu/\tpriority:1', lists[1][0])
        self.assertEqual('https://mirrors.edge.kernel.org/ubuntu/\tpriority:4', lists[1][-1])
        recovery = self.records('recovery.jsonl')
        self.assertIn(['-TERM', '-x', 'apt-get'], recovery)
        self.assertIn(['-KILL', '-f', '^/usr/lib/apt/methods/'], recovery)
        self.assertEqual(['--kill-after=3', '10', 'dpkg', '--configure', '-a'], recovery[-1])
        self.assertEqual(['install-deps', 'install'], [call['args'][2] for call in self.records('cli.jsonl')],
                         'The stalled attempt never reached npx; the retry and the download did.')

    def test_ordinary_dependency_failure_retries_without_stopping_apt(self):
        script = self.bin / 'npx'
        script.write_text(script.read_text().replace(
            "step = 'DEPS_EXIT'",
            "first = len((state / 'cli.jsonl').read_text().splitlines()) == 1\n"
            "if first and 'install-deps' in sys.argv:\n    sys.exit(100)\nstep = 'DEPS_EXIT'",
        ))
        result = self.run_installer('chromium')
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn('attempt 1 failed with exit 100', result.stderr)
        self.assertEqual([], self.records('recovery.jsonl'))
        self.assertEqual(['install-deps', 'install-deps', 'install'],
                         [call['args'][2] for call in self.records('cli.jsonl')])

    def test_missing_runner_mirror_configuration_blocks_before_installation(self):
        result = self.run_installer('chromium', MISSING_MIRROR='1')
        self.assertNotEqual(0, result.returncode)
        self.assertEqual([], self.records('cli.jsonl'))
        self.assertFalse((self.path / 'apt-mirrors.txt').exists())

    def test_configuration_write_failure_blocks_before_installation(self):
        result = self.run_installer('chromium', CONFIG_WRITE_FAILURE='1')
        self.assertEqual(17, result.returncode)
        self.assertEqual([], self.records('cli.jsonl'))

    def test_every_workflow_install_step_is_time_bounded(self):
        steps = []
        for workflow in sorted((ROOT / '.github/workflows').glob('*.yml')):
            for step in re.split(r'\n(?=\s*- (?:name|uses|run):)', workflow.read_text()):
                if 'install-playwright-browser.sh' in step:
                    steps.append((workflow.name, step))
        self.assertGreaterEqual(len(steps), 3)
        script = INSTALLER.read_text()
        default = lambda name: int(re.search(name + r':-(\d+)\}', script).group(1))
        # Four probes, each attempt's kill delay and bounded dpkg recovery after a stall.
        recovery = default('KMP_BROWSER_KILL_GRACE') + default('KMP_BROWSER_RECOVERY_SECONDS') + 3
        worst = (4 * 10 + default('KMP_BROWSER_DEPS_ATTEMPTS') * (default('KMP_BROWSER_DEPS_SECONDS') + 10 + recovery)
                 + default('KMP_BROWSER_DOWNLOAD_ATTEMPTS') * (default('KMP_BROWSER_DOWNLOAD_SECONDS') + 10))
        for name, step in steps:
            with self.subTest(workflow=name):
                limit = re.search(r'^\s*timeout-minutes:\s*(\d+)\s*$', step, re.M)
                self.assertIsNotNone(limit, 'browser install step has no timeout')
                self.assertLessEqual(int(limit.group(1)), 15)
                self.assertGreater(int(limit.group(1)) * 60, worst,
                                   'the step timeout must leave room for every retry to finish')

    def test_local_invocation_and_invalid_browser_are_rejected_before_mutations(self):
        for browsers, environment in [
            (['chromium'], {'GITHUB_ACTIONS': 'false'}),
            (['chromium'], {'RUNNER_OS': 'Windows'}),
            ([], {}),
            (['--force'], {}),
            (['chromium'], {'KMP_BROWSER_DEPS_ATTEMPTS': '0'}),
            (['chromium'], {'KMP_BROWSER_DOWNLOAD_SECONDS': 'soon'}),
            (['chromium'], {'KMP_BROWSER_RECOVERY_SECONDS': '0'}),
        ]:
            with self.subTest(browsers=browsers, environment=environment):
                self.assertEqual(64, self.run_installer(*browsers, **environment).returncode)
                self.assertEqual({'bin'}, {p.name for p in self.path.iterdir()})


if __name__ == '__main__':
    unittest.main()
