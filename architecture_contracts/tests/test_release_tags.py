"""R5 executable tests: real Git objects, snapshots and independent tag decisions."""
import importlib.util
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

PACKAGE = Path(__file__).resolve().parents[1]
ROOT = PACKAGE.parent


def load(name):
    spec = importlib.util.spec_from_file_location('r5_' + name, PACKAGE / (name + '.py'))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


runner = load('hook_runner')
gate = load('validate')


class ReleaseTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.git('init', '-q')
        self.git('config', 'user.email', 'test@example.invalid')
        self.git('config', 'user.name', 'EZS tests')
        self.git('config', 'core.autocrlf', 'false')
        for rel in ('validate.py', 'rules.json', 'hook_runner.py', 'hooks/pre-commit', 'hooks/pre-push'):
            p = self.root / 'architecture_contracts' / rel
            p.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(PACKAGE / rel, p)
        wf = self.root / '.github/workflows/architecture-contracts.yml'
        wf.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / '.github/workflows/architecture-contracts.yml', wf)
        self.write('apps/ezs_lab/VERSION', '1.7.0.L0a20\n')
        self.write('apps/ezs_orchestrator/VERSION', '4.3.0.O0rc14\n')
        self.git('add', '-A')
        self.git('commit', '-qm', 'fixture')
        self.head = self.git('rev-parse', 'HEAD')
        context = patch.object(runner, 'ROOT', self.root)
        context.start()
        self.addCleanup(context.stop)

    def git(self, *args):
        return subprocess.check_output(['git', *args], cwd=self.root, text=True, encoding='utf-8').strip()

    def write(self, name, data):
        p = self.root / name
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(data, encoding='utf-8', newline='\n')

    def check(self, *args):
        return subprocess.run([sys.executable, str(PACKAGE / 'validate.py'),
                               '--root', str(self.root), *args], text=True,
                              encoding='utf-8', capture_output=True)

    def tag(self, name, annotated=True):
        args = ('tag', '-a', name, '-m', 'R5 test evidence') if annotated else ('tag', name)
        self.git(*args)
        ref = 'refs/tags/' + name
        return ref, self.git('rev-parse', ref)

    def test_development_pass_without_qualification(self):
        result = self.check('--mode', 'index', '--development')
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn('EZS_ARCHITECTURE_NOT_QUALIFIED', result.stdout)
        self.assertIn('profile=development', result.stdout)

    def test_default_and_strict_still_block(self):
        for args in ((), ('--strict-coverage',)):
            result = self.check('--mode', 'ref', '--ref', 'HEAD', *args)
            self.assertNotEqual(0, result.returncode)
            self.assertIn('EZS-GATE-008', result.stdout)

    def test_development_rejects_forged_coverage(self):
        path = self.root / 'architecture_contracts/rules.json'
        cfg = json.loads(path.read_text(encoding='utf-8'))
        cfg['coverage']['EZS-ARCH-009'] = 'complete'
        self.write('architecture_contracts/rules.json', json.dumps(cfg))
        self.git('add', 'architecture_contracts/rules.json')
        result = self.check('--development')
        self.assertNotEqual(0, result.returncode)
        self.assertIn('EZS-GATE-010', result.stdout)

    def test_development_rejects_missing_coverage(self):
        path = self.root / 'architecture_contracts/rules.json'
        cfg = json.loads(path.read_text(encoding='utf-8'))
        cfg['coverage'].pop('EZS-ARCH-002')
        self.write('architecture_contracts/rules.json', json.dumps(cfg))
        self.git('add', 'architecture_contracts/rules.json')
        self.assertIn('EZS-GATE-010', self.check('--development').stdout)

    def test_development_preserves_real_gates(self):
        self.write('apps/ezs_lab/data/imports/bad.mp3', 'fake')
        self.write('apps/ezs_lab/src/Command/AnotherDrain.php', "<?php $p=new Process(['lab:profile:once']);")
        self.write('apps/ezs_orchestrator/src/Bad.php', "<?php $db='H:/data/EZS_Lab.sqlite';")
        self.git('add', '-A')
        result = self.check('--development')
        self.assertNotEqual(0, result.returncode)
        for rule in ('EZS-GATE-002', 'EZS-GATE-004', 'EZS-GATE-012'):
            self.assertIn(rule, result.stdout)

    def test_uninspectable_source_still_blocked_in_development(self):
        path = self.root / 'bad.php'
        path.write_bytes(b'\xff')
        self.git('add', 'bad.php')
        result = self.check('--development')
        self.assertNotEqual(0, result.returncode)
        self.assertIn('EZS-GATE-008', result.stdout)

    def test_alpha_and_rc_annotated_tags(self):
        for name in ('v1.7.0.L0a20', 'v4.3.0.O0rc14'):
            ref, oid = self.tag(name)
            # Real tag and real validator; tagged test execution tested separately.
            with patch.object(runner, 'snapshot_tests') as tests:
                runner.check_tag(ref, oid)
                tests.assert_called_once_with(self.head)

    def test_initial_milestone(self):
        self.write('apps/ezs_lab/VERSION', '1.7.0.L0\n')
        self.git('add', '-A')
        self.git('commit', '-qm', 'initial')
        with patch.object(runner, 'snapshot_tests'):
            runner.check_tag(*self.tag('v1.7.0.L0'))

    def test_stable_rejected_even_if_version_matches(self):
        self.write('apps/ezs_lab/VERSION', '1.7.0.L\n')
        self.git('add', '-A')
        self.git('commit', '-qm', 'stable candidate')
        with patch.object(runner, 'snapshot_tests') as tests:
            with self.assertRaisesRegex(ValueError, 'snapshot rejected'):
                runner.check_tag(*self.tag('v1.7.0.L'))
            tests.assert_not_called()

    def test_lightweight_tag_rejected(self):
        with self.assertRaisesRegex(ValueError, 'annotated tag required'):
            runner.check_tag(*self.tag('v1.7.0.L0a20', annotated=False))

    def test_mismatched_version_rejected(self):
        with self.assertRaisesRegex(ValueError, 'differs from VERSION'):
            runner.check_tag(*self.tag('v1.7.0.L0a21'))

    def test_tag_destination_alias_rejected(self):
        ref, oid = self.tag('v1.7.0.L0a20')
        with self.assertRaisesRegex(ValueError, 'tag name'):
            runner.check_tag('refs/tags/v1.7.0.L0a21', oid)

    def test_unknown_tag_rejected(self):
        with self.assertRaisesRegex(ValueError, 'unknown tag format'):
            runner.check_tag(*self.tag('latest'))

    def test_ungoverned_site_rejected(self):
        with self.assertRaisesRegex(ValueError, 'no governed VERSION path'):
            runner.check_tag(*self.tag('v1.7.0.A0a1'))

    def test_tag_cannot_bypass_real_violation(self):
        self.write('bad.mp3', 'fake')
        self.git('add', '-A')
        self.git('commit', '-qm', 'bad snapshot')
        with self.assertRaisesRegex(ValueError, 'snapshot rejected'):
            runner.check_tag(*self.tag('v1.7.0.L0a20'))

    def test_tag_checks_commit_not_dirty_worktree(self):
        ref, oid = self.tag('v1.7.0.L0a20')
        self.write('apps/ezs_lab/VERSION', 'changed\n')
        with patch.object(runner, 'snapshot_tests') as tests:
            runner.check_tag(ref, oid)
            tests.assert_called_once_with(self.head)

    def test_tag_rewrite_and_delete_are_blocked(self):
        ref, oid = self.tag('v1.7.0.L0a20')
        with self.assertRaisesRegex(ValueError, 'tag rewriting'):
            runner.pre_push([f'{ref} {oid} {ref} {self.head}'])
        with self.assertRaisesRegex(ValueError, 'deletion'):
            runner.pre_push([f'(delete) {"0" * len(oid)} {ref} {oid}'])

    def test_push_uses_destination_ref_not_local_ref(self):
        ref, oid = self.tag('v1.7.0.L0a20')
        with patch.object(runner, 'check_tag') as tag:
            runner.pre_push([f'{ref} {oid} refs/tags/v1.7.0.L0a20 {"0" * len(oid)}'])
            tag.assert_called_once_with('refs/tags/v1.7.0.L0a20', oid)

    def test_branch_push_checks_new_commit(self):
        with patch.object(runner, 'validate') as val:
            runner.pre_push([f'refs/heads/master {self.head} refs/heads/master {"0" * len(self.head)}'])
            val.assert_called_once_with(self.head)

    def test_up_to_date_push_passes_without_update_data(self):
        # Git feeds an empty update list when the push is already up to date;
        # this must not be reported as a blocked push.
        with patch('builtins.print') as out, patch.object(runner, 'validate') as val:
            self.assertEqual(runner.pre_push([]), 0)
            val.assert_not_called()
            self.assertTrue(any('EZS_PREPUSH_PASS' in str(c) for c in out.call_args_list))

    def test_tag_tests_must_exist_in_commit(self):
        with self.assertRaisesRegex(ValueError, 'mandatory tagged test sources absent'):
            runner.snapshot_tests(self.head)

    def test_tag_tests_failure_blocks(self):
        # Supply all mandatory paths, with a failing test in the committed tree.
        for name in ('test_gate.py', 'test_batch_reader.py', 'test_release_tags.py'):
            self.write('architecture_contracts/tests/' + name,
                       'import unittest\nclass Bad(unittest.TestCase):\n def test_no(self): self.fail("intentional R5 negative test")\n')
        self.git('add', '-A')
        self.git('commit', '-qm', 'failing tagged tests')
        with self.assertRaisesRegex(ValueError, 'tagged architecture tests failed'):
            runner.snapshot_tests(self.git('rev-parse', 'HEAD'))


if __name__ == '__main__':
    unittest.main()
