"""R7C: deny known foreign database identities; allow local test fixtures."""
from pathlib import Path
import os

FOREIGN = ('data/databases/EZS_Orchestrator.sqlite', 'var/orchestrator_test.sqlite',
           'data/ezstudio.sqlite', 'var/ezstudio_test.sqlite',
           'data/ezstudio_dev.sqlite', 'var/ezstudio_dev_test.sqlite')

def assert_lab_path(value, root):
    raw = os.fspath(value)
    if not raw or '\x00' in raw or raw.lower().startswith('file:'):
        raise ValueError('EZS_DB_PATH_INVALID')
    if raw == ':memory:':
        return
    actual = Path(raw).resolve()
    for relative in FOREIGN:
        other = (Path(root) / relative).resolve()
        if actual == other or (actual.exists() and other.exists() and actual.samefile(other)):
            raise ValueError('EZS_DB_CROSS_SITE_DENIED')
