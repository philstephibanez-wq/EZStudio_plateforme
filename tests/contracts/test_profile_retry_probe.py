"""Offline probe contract: no network or Windows credentials used by tests."""
import importlib.util
import io
import json
from pathlib import Path
import tempfile
import unittest
import urllib.error

ROOT = Path(__file__).resolve().parents[2]
PATH = ROOT/'apps/ezs_lab/scripts/profile-retry-probe.py'
if not PATH.exists(): PATH = Path(__file__).with_name('profile-retry-probe.py')
spec = importlib.util.spec_from_file_location('profile_retry_probe', PATH)
m = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)


class Response(io.BytesIO):
    status = 200


class Opener:
    def __init__(self, value=None, error=None):
        self.value = value; self.error = error; self.calls = []
    def open(self, request, timeout):
        self.calls.append((request, timeout))
        if self.error: raise self.error
        return Response(json.dumps(self.value).encode())


class ProbeTests(unittest.TestCase):
    def setUp(self):
        td = tempfile.TemporaryDirectory(); self.addCleanup(td.cleanup)
        self.directory = Path(td.name)
        self.registration = {'client_id':'fake'}
        self.session = {'registration':self.registration, 'expires_at':1000, 'access_token':'fictitious'}
        (self.directory/'registration.json').write_text(json.dumps(self.registration))
        self.save()
        self.models = {'models':[{'display_name':m.MODEL,'visibility':'list','slug':'fake'}]}
    def save(self):
        (self.directory/'profile-session.dpapi').write_text(json.dumps(self.session))
    def check(self, opener):
        return m.probe(self.directory, lambda raw, op: raw, opener, lambda:100)
    def test_ready_read_only(self):
        o = Opener(self.models); before=(self.directory/'profile-session.dpapi').read_bytes()
        self.assertEqual(self.check(o), 0)
        self.assertEqual(len(o.calls),1)
        req,t = o.calls[0]
        self.assertEqual(req.full_url,'https://api.openai.com/v1/models'); self.assertEqual(req.get_method(),'GET')
        self.assertIsNone(req.data); self.assertEqual(t,8)
        self.assertEqual((self.directory/'profile-session.dpapi').read_bytes(),before)
    def test_expired_no_request(self):
        self.session['expires_at']=160; self.save(); o=Opener(self.models)
        self.assertEqual(self.check(o),3); self.assertEqual(o.calls,[])
    def test_identity_mismatch_no_request(self):
        self.session['registration']={'client_id':'other'}; self.save(); o=Opener(self.models)
        self.assertEqual(self.check(o),3); self.assertEqual(o.calls,[])
    def test_missing_session_no_request(self):
        (self.directory/'profile-session.dpapi').unlink(); o=Opener(self.models)
        self.assertEqual(self.check(o),3); self.assertEqual(o.calls,[])
    def test_missing_model(self):
        self.assertEqual(self.check(Opener({'models':[]})),3)
    def test_hidden_model(self):
        self.models['models'][0]['visibility']='hidden'
        self.assertEqual(self.check(Opener(self.models)),3)
    def test_invalid_envelope(self):
        self.assertEqual(self.check(Opener({'data':[]})),3)
    def test_quota_and_auth_block(self):
        for status in (400,401,403,429):
            with self.subTest(status=status):
                self.assertEqual(self.check(Opener(error=urllib.error.HTTPError('https://example.invalid',status,'fake',{},None))),3)
    def test_transient_http(self):
        for status in (500,502,503,504):
            with self.subTest(status=status):
                self.assertEqual(self.check(Opener(error=urllib.error.HTTPError('https://example.invalid',status,'fake',{},None))),2)
    def test_timeout(self):
        self.assertEqual(self.check(Opener(error=TimeoutError())),2)

if __name__ == '__main__': unittest.main(verbosity=2)
