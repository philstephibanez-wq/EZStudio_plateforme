#!/usr/bin/env python3
"""Exercise the exact SQL embedded in the installed Orchestrator controller."""
import argparse
import json
from pathlib import Path
import re
import sqlite3
import unittest

PARSER = argparse.ArgumentParser(add_help=False)
PARSER.add_argument('--root', type=Path, default=Path(__file__).resolve().parents[2])
ARGS, REST = PARSER.parse_known_args()
CONTROLLER = ARGS.root/'apps/ezs_orchestrator/src/Module/Coordination/Controller/QueueDispatchController.php'
SOURCE = CONTROLLER.read_text(encoding='utf-8')
MATCH = re.search(r"function profileExpertiseState\(.*?fetchAssociative\(<<<'SQL'\n(.*?)\nSQL,", SOURCE, re.S)
if not MATCH:
    raise RuntimeError('Missing canonical state query')
SQL = MATCH.group(1)

class CanonicalFifoStateTest(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(':memory:')
        self.addCleanup(self.db.close)
        self.db.row_factory = sqlite3.Row
        self.db.execute('CREATE TABLE job_queue (id INTEGER PRIMARY KEY, source TEXT, status TEXT, progress INTEGER, has_error INTEGER, attempts INTEGER, payload TEXT)')

    def insert(self, id, status='waiting', *, song=21, run=355, revision=9, source='lab', kind='profile_chatgpt', error=0, attempts=0, progress=0):
        self.db.execute('INSERT INTO job_queue VALUES (?,?,?,?,?,?,?)', (id,source,status,progress,error,attempts,json.dumps({'job':kind,'song_id':song,'run_id':run,'prompt_revision_id':revision})))

    def read(self, revision=9):
        row = self.db.execute(SQL, {'song':21,'run':355,'revision':revision}).fetchone()
        return dict(row) if row else None

    def test_idle_no_job(self):
        self.assertIsNone(self.read())

    def test_identity_filters(self):
        self.insert(1, song=22); self.insert(2, run=356); self.insert(3, source='other'); self.insert(4, kind='profile'); self.insert(5,'ended',revision=8)
        self.assertIsNone(self.read())

    def test_waiting_across_revision(self):
        self.insert(1,'waiting',revision=8)
        self.assertEqual(self.read()['prompt_revision_id'],8)
        self.assertEqual(self.read()['status'],'waiting')

    def test_active_beats_terminal_and_queued(self):
        self.insert(1,'progressing',revision=8,attempts=2,progress=37)
        self.insert(2,'waiting'); self.insert(3,'ended')
        state=self.read(); self.assertEqual(state['id'],1); self.assertEqual(state['attempts'],2); self.assertEqual(state['progress'],37)

    def test_waiting_order_is_fifo(self):
        self.insert(1,'waiting',revision=8); self.insert(2,'waiting')
        self.assertEqual(self.read()['id'],1)

    def test_terminal_failure_and_success_distinct(self):
        self.insert(1,'ended',error=1,attempts=1)
        self.assertEqual(self.read()['has_error'],1)
        self.insert(2,'ended',error=0,attempts=2,progress=100)
        self.assertEqual(self.read()['id'],2); self.assertEqual(self.read()['has_error'],0)

    def test_external_retry_same_id(self):
        self.insert(659,'ended',error=1,attempts=1,progress=45)
        self.db.execute("UPDATE job_queue SET status='waiting',has_error=0,progress=0 WHERE id=659")
        state=self.read(); self.assertEqual((state['id'],state['status'],state['progress']),(659,'waiting',0))
        self.db.execute("UPDATE job_queue SET status='progressing',attempts=2 WHERE id=659")
        state=self.read(); self.assertEqual((state['id'],state['status'],state['attempts']),(659,'progressing',2))

    def test_cancelled_and_cancelling(self):
        self.insert(1,'cancelling',revision=8); self.insert(2,'cancelled')
        self.assertEqual(self.read()['status'],'cancelling')
        self.db.execute("UPDATE job_queue SET status='cancelled' WHERE id=1")
        self.assertEqual(self.read()['status'],'cancelled'); self.assertEqual(self.read()['id'],2)

    def test_read_only(self):
        self.insert(1,'progressing',attempts=2,progress=12)
        before=self.db.total_changes
        self.read(); self.read()
        self.assertEqual(self.db.total_changes,before)
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM job_queue').fetchone()[0],1)

if __name__ == '__main__':
    unittest.main(argv=[__file__, *REST], verbosity=2)
