#!/usr/bin/env python3
"""Validate development pushes and annotated release tags. Not server enforcement."""
from pathlib import Path
import os
import re
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parent.parent
TAG = re.compile(r'v\d+\.\d+\.\d+\.([LOAE])(0|0?(?:a|rc)\d+)?', re.ASCII)
VERSIONS = {'L': 'apps/ezs_lab/VERSION', 'O': 'apps/ezs_orchestrator/VERSION'}
OID = re.compile(r'(?:[0-9a-f]{40}|[0-9a-f]{64})', re.ASCII)


def run(*args):
    p = subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                       cwd=ROOT, text=True, encoding='utf-8', errors='strict')
    if p.returncode:
        raise ValueError(f'{args[0]} {args[1]} failed: {p.stderr.strip()}')
    return p.stdout.strip()


def zero(oid):
    return set(oid) == {'0'}


def validate(rev, stable=False):
    result = subprocess.run([sys.executable, str(ROOT / 'architecture_contracts/validate.py'),
                             '--root', str(ROOT), '--mode', 'ref', '--ref', rev,
                             '--strict-coverage' if stable else '--development'], cwd=ROOT)
    if result.returncode:
        raise ValueError(f'snapshot rejected: {rev} (status={result.returncode})')


def snapshot_tests(commit):
    # Use the exact tagged tree, not dirty local tests or .gitattributes export rules.
    # Reject unexpected modes; only files needed by this test suite are exported.
    paths = ('architecture_contracts', '.github/workflows/architecture-contracts.yml')
    raw = subprocess.check_output(['git', 'ls-tree', '-rz', commit, '--', *paths], cwd=ROOT)
    with tempfile.TemporaryDirectory(prefix='ezs-tag-tests-') as tmp:
        root = Path(tmp)
        seen = set()
        for item in raw.split(b'\0'):
            if not item:
                continue
            meta, name = item.split(b'\t', 1)
            mode, kind, oid = meta.decode('ascii').split()
            rel = name.decode('utf-8')
            parts = rel.split('/')
            if mode not in ('100644', '100755') or kind != 'blob' or any(
                    p in ('', '.', '..') or '\\' in p or ':' in p for p in parts):
                raise ValueError(f'unsafe test snapshot path: {rel}')
            key = rel.casefold()
            if key in seen:
                raise ValueError(f'ambiguous test snapshot path: {rel}')
            seen.add(key)
            data = subprocess.check_output(['git', 'cat-file', 'blob', oid], cwd=ROOT)
            dst = root.joinpath(*parts)
            dst.parent.mkdir(parents=True, exist_ok=True)
            dst.write_bytes(data)
        required = ('architecture_contracts/tests/test_gate.py',
                    'architecture_contracts/tests/test_batch_reader.py',
                    'architecture_contracts/tests/test_release_tags.py')
        if not all((root / p).is_file() for p in required):
            raise ValueError('mandatory tagged test sources absent')
        env = os.environ.copy()
        # Git may export repository-specific variables inside hooks. Never let
        # temporary test repos inherit the production index or work tree.
        for name in run('git', 'rev-parse', '--local-env-vars').splitlines():
            env.pop(name, None)
        result = subprocess.run([sys.executable, '-B', '-W', 'error::ResourceWarning',
                                 '-m', 'unittest', 'discover', '-s',
                                 'architecture_contracts/tests', '-p', 'test_*.py', '-v'], cwd=root, env=env)
        if result.returncode:
            raise ValueError('tagged architecture tests failed')


def check_tag(ref, oid):
    if not ref.startswith('refs/tags/') or not OID.fullmatch(oid):
        raise ValueError('invalid tag reference')
    name = ref.removeprefix('refs/tags/')
    match = TAG.fullmatch(name)
    if not match:
        raise ValueError(f'unknown tag format: {name}')
    site, stage = match.groups()
    phase = (None if stage is None else
             "initial" if stage == "0" else
             "rc" if "rc" in stage else "alpha")
    if site not in VERSIONS:
        raise ValueError(f'no governed VERSION path for site {site}')
    if run('git', 'cat-file', '-t', oid) != 'tag':
        raise ValueError('annotated tag required')
    header, separator, message = run('git', 'cat-file', '-p', oid).partition('\n\n')
    fields = dict(line.split(' ', 1) for line in header.splitlines() if ' ' in line)
    if fields.get('tag') != name or fields.get('type') != 'commit' or not separator or not message.strip():
        raise ValueError('tag name, target or annotation invalid')
    commit = fields.get('object', '')
    if not OID.fullmatch(commit) or run('git', 'cat-file', '-t', commit) != 'commit':
        raise ValueError('tag does not directly target a commit')
    if run('git', 'show', f'{commit}:{VERSIONS[site]}') != name[1:]:
        raise ValueError(f'tag {name} differs from VERSION in target commit')
    validate(commit, stable=phase is None)
    snapshot_tests(commit)
    print(f'EZS_TAG_GATE_PASS tag={name} profile={phase or "stable"} commit={commit}')


def pre_push(updates):
    if not updates:
        # Git invokes this hook even when the push is already up to date,
        # with an empty update list on stdin. No ref update means no pack is
        # sent, so there is nothing to validate and nothing to refuse.
        print('EZS_PREPUSH_PASS reason=up_to_date')
        return 0
    for line in updates:
        cols = line.split()
        if len(cols) != 4:
            raise ValueError('malformed ref update')
        _, local, remote_ref, remote = cols
        if not OID.fullmatch(local) or not OID.fullmatch(remote) or len(local) != len(remote):
            raise ValueError('malformed object identity')
        if zero(local):
            raise ValueError('ref deletion requires manual governance')
        if remote_ref.startswith('refs/tags/'):
            if not zero(remote) and remote != local:
                raise ValueError('tag rewriting prohibited')
            check_tag(remote_ref, local)
        elif remote_ref.startswith('refs/heads/'):
            if run('git', 'cat-file', '-t', local) != 'commit':
                raise ValueError('branch must target a commit')
            if zero(remote):
                commits = run('git', 'rev-list', local, '--not', '--remotes')
            else:
                # Ref rewrites were not prohibited by R4; preserve policy.
                commits = run('git', 'rev-list', local, '^' + remote)
            for rev in sorted(set(commits.splitlines()) | {local}):
                validate(rev)
        else:
            raise ValueError(f'unsupported destination ref: {remote_ref}')
    return 0


def main():
    if len(sys.argv) >= 2 and sys.argv[1] == 'pre-push':
        return pre_push(sys.stdin.read().splitlines())
    if len(sys.argv) == 3 and sys.argv[1] == 'check-tag':
        ref = sys.argv[2]
        if not ref.startswith('refs/tags/') or not TAG.fullmatch(ref.removeprefix('refs/tags/')):
            raise ValueError('invalid tag ref')
        check_tag(ref, run('git', 'rev-parse', '--verify', ref))
        return 0
    raise ValueError('expected pre-push or check-tag refs/tags/<version>')


if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except (OSError, ValueError, UnicodeError, subprocess.CalledProcessError) as exc:
        print(f'EZS_PREPUSH_BLOCKED: {exc}', file=sys.stderr)
        raise SystemExit(1)
