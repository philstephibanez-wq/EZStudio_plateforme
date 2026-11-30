"""Exercise the literal UPDATE and claim SQL from the patched QueueManager on SQLite."""
from pathlib import Path
import re
import sqlite3
import unittest

ROOT=Path(__file__).resolve().parents[2]
s=(ROOT/'src/Service/QueueManager.php').read_text(encoding='utf-8')
base=re.search(r'"(UPDATE job_queue SET status = \'waiting\', progress = 0,.*?has_error = 1)"\s*\.\s*\$fence',s).group(1)
fence=re.search(r"\$fence = '( AND attempts = :attempt AND error_message = :expected_error AND worker_pid IS NULL)'",s).group(1)
claim=re.search(r'"(SELECT id FROM job_queue WHERE id = :id AND status = \'waiting\' AND error_message IN .*? LIMIT 1)"',s).group(1)


class RetrySQL(unittest.TestCase):
    def setUp(self):
        self.db=sqlite3.connect(':memory:'); self.addCleanup(self.db.close)
        self.db.execute('CREATE TABLE job_queue (id INTEGER PRIMARY KEY, status TEXT, progress INTEGER, has_error INTEGER, error_message TEXT, worker_pid INTEGER, attempts INTEGER, updated_at TEXT, payload TEXT)')
        self.db.execute("INSERT INTO job_queue VALUES(42,'ended',65,1,'profile_search_timeout',NULL,1,'old','identity42')")
        self.db.execute("INSERT INTO job_queue VALUES(43,'waiting',0,0,NULL,NULL,0,'old','identity43')")
    def auto(self, attempt=1, reason='profile_search_timeout'):
        return self.db.execute(base+fence,{'id':42,'now':'new','marker':'auto_profile_retry_authorized_v1','attempt':attempt,'expected_error':reason}).rowcount
    def row(self,id):
        return self.db.execute('SELECT status,progress,has_error,error_message,worker_pid,attempts,updated_at,payload FROM job_queue WHERE id=?',(id,)).fetchone()
    def test_identity_reset_and_attempt_retained(self):
        self.assertEqual(self.auto(),1)
        self.assertEqual(self.row(42),('waiting',0,0,'auto_profile_retry_authorized_v1',None,1,'new','identity42'))
    def test_stale_attempt_rejected(self):
        self.assertEqual(self.auto(2),0)
        self.assertEqual(self.row(42)[0],'ended')
    def test_stale_error_rejected(self):
        self.assertEqual(self.auto(reason='profile_search_http_503'),0)
    def test_worker_still_attached_rejected(self):
        self.db.execute('UPDATE job_queue SET worker_pid=123 WHERE id=42'); self.assertEqual(self.auto(),0)
    def test_single_rearm(self):
        self.assertEqual(self.auto(),1); self.assertEqual(self.auto(),0)
    def test_only_exact_blocker_claimable(self):
        self.assertEqual(self.auto(),1)
        self.assertEqual(self.db.execute(claim,{'id':42}).fetchone(),(42,))
        self.assertIsNone(self.db.execute(claim,{'id':43}).fetchone())
    def test_manual_compatibility(self):
        self.assertEqual(self.db.execute(base,{'id':42,'now':'new','marker':'manual_retry_authorized_v1'}).rowcount,1)
        self.assertEqual(self.db.execute(claim,{'id':42}).fetchone(),(42,))
    def test_unrelated_job_unchanged(self):
        before=self.row(43); self.auto(); self.assertEqual(self.row(43),before)

if __name__=='__main__': unittest.main(verbosity=2)
