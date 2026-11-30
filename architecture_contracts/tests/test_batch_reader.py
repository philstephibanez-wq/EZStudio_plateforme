import importlib.util
import pathlib
import subprocess
import tempfile
import unittest
from unittest.mock import patch

SCRIPT = pathlib.Path(__file__).resolve().parents[1] / 'validate.py'
spec = importlib.util.spec_from_file_location('ezs_gate_batch', SCRIPT)
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)

class BatchTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = pathlib.Path(tmp.name)
        self.git('init','-q')
    def git(self,*args,data=None):
        return subprocess.check_output(['git','-C',str(self.root),*args],input=data)
    def obj(self,data):
        return self.git('hash-object','-w','--stdin',data=data).decode().strip()
    def test_exact_bytes_and_two_processes(self):
        values=[b'', b'a\n\x00b\r\n', 'é漢字'.encode()] + [str(i).encode()*100 for i in range(100)]
        ids=[self.obj(v) for v in values]
        with patch.object(gate.subprocess,'Popen', wraps=subprocess.Popen) as popen:
            with gate.GitBlobReader(self.root) as reader:
                for sha,value in zip(ids,values):
                    self.assertEqual(value,reader.read(sha,'test.php'))
                self.assertEqual(2,popen.call_count)
                processes=list(reader.processes.values())
            self.assertTrue(all(p.poll()==0 for p in processes))
    def test_missing_fails_closed(self):
        with self.assertRaises(RuntimeError):
            with gate.GitBlobReader(self.root) as reader: reader.read('0'*40,'x')
    def test_oversize_keeps_metadata_reader_synchronized(self):
        large=self.obj(b'x'*100); small=self.obj(b'abc')
        with patch.object(gate,'MAX_SOURCE_BYTES',50):
            with gate.GitBlobReader(self.root) as reader:
                with self.assertRaises(gate.Violation): reader.read(large,'huge.php')
                self.assertNotIn('--batch',reader.processes)
                self.assertEqual(b'abc',reader.read(small,'small.php'))
    def test_nonblob_fails_closed(self):
        tree=self.git('mktree',data=b'').decode().strip()
        with self.assertRaises(RuntimeError):
            with gate.GitBlobReader(self.root) as reader: reader.read(tree,'x')
    def test_invalid_identity_rejected_before_spawn(self):
        with gate.GitBlobReader(self.root) as reader:
            with self.assertRaises(RuntimeError): reader.read('HEAD\nHEAD','x')
            self.assertFalse(reader.processes)
    def test_index_not_worktree(self):
        f=self.root/'test.php'; f.write_bytes(b'old'); self.git('add','test.php'); f.write_bytes(b'new')
        sha=gate.git_entries(self.root,'index','HEAD')['test.php'][1]
        self.assertEqual(b'old',gate.blob(self.root,sha,'test.php'))
    def test_scan_preserves_invalid_encoding_and_size(self):
        entries={'bad.php':('100644',self.obj(b'\xff')), 'big.php':('100644',self.obj(b'x'*100)), 'ok.php':('100644',self.obj(b'abc'))}
        with patch.object(gate,'MAX_SOURCE_BYTES',50):
            findings=gate.scan(self.root,entries,True)
        self.assertEqual({'bad.php','big.php'},{v.path for v in findings if v.rule=='EZS-GATE-008'})
    def test_terminated_reader_fails_closed(self):
        sha=self.obj(b'abc')
        with self.assertRaises((RuntimeError,OSError)):
            with gate.GitBlobReader(self.root) as reader:
                reader.read(sha,'x'); p=reader.processes['--batch']; p.kill(); p.wait(); reader.read(sha,'x')

if __name__=='__main__': unittest.main()
