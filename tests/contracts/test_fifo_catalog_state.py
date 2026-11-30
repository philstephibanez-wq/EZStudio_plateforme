#!/usr/bin/env python3
"""Persistent contract tests for the actual installed catalogue projection."""
import argparse, re, subprocess, tempfile, unittest
from pathlib import Path
p=argparse.ArgumentParser(add_help=False);p.add_argument('--root',type=Path,default=Path(__file__).resolve().parents[2]);args,rest=p.parse_known_args();root=args.root
D=(root/'apps/ezs_orchestrator/src/Module/Coordination/Controller/QueueDispatchController.php').read_text(encoding='utf8')
C=(root/'src/Service/OrchestratorQueueClient.php').read_text(encoding='utf8')
J=(root/'apps/ezs_lab/src/Service/ProfileExpertiseJob.php').read_text(encoding='utf8')
T=(root/'apps/ezs_lab/templates/workbench/home.html.twig').read_text(encoding='utf8')
A=(root/'public/js/ezs-profile-expertise-all.js').read_text(encoding='utf8')
def between(s,a,b):return s[s.index(a):s.index(b,s.index(a))]
class CatalogContract(unittest.TestCase):
    def test_single_authority(self):
        self.assertEqual(D.count("FROM job_queue\nWHERE source = 'lab' AND json_extract(payload, '$.job') = 'profile_chatgpt'"),1)
        self.assertEqual(D.count('$this->readProfileExpertiseState('),2)
        self.assertIn('$this->validateProfileExpertiseState($data[\'state\'])',C)
        self.assertIn('$this->validateProfileExpertiseState($state)',C)
    def test_read_only_batch(self):
        batch=between(D,'public function profileExpertiseStates(', 'private function readProfileExpertiseState(')
        self.assertIn('denyIfUnauthorized',batch);self.assertIn('queue_auth_not_configured',batch)
        self.assertIn('transactional',batch);self.assertNotIn('dispatch(',batch)
        self.assertIn('count($identities) > 200',batch)
    def test_one_client_batch_call(self):
        self.assertIn('$this->queue->profileExpertiseStates($identities)',J)
        self.assertIn('array_chunk($identities, 200)',C)
    def test_independent_analysis_badge(self):
        self.assertIn('Analyse : prête',T)
        self.assertIn('Expertise : échec',T)
        self.assertIn('Expertise : job terminé',T)
        self.assertIn('e.has_error',T)
    def test_refresh_reuses_timer(self):
        self.assertEqual(T.count('window.setInterval('),1)
        self.assertIn('updateExpertiseAvailability(false)',T)
        self.assertIn("button.dataset.submitting === '1'",T)
        self.assertIn('AbortSignal.timeout(15000)',T)
    def test_bulk_guard(self):
        self.assertIn("dataset.expertiseAvailable !== '1'",A)
        self.assertIn('delete button.dataset.submitting',A)
    def test_batch_client_behavior(self):
        # Execute actual R2 client methods with an in-process fake HTTP transport.
        methods=between(C,'    /** Authenticated, read-only projection of the effective FIFO.', '    public function attachPid(')
        script='''<?php
class Response { function __construct(private array $data, private int $code=200){} function toArray($throw){return $this->data;} function getStatusCode(){return $this->code;} }
class Http { public array $calls=[]; public array $responses=[]; function request($method,$url,$opts){$this->calls[]=[$method,$url,$opts];return array_shift($this->responses);} }
class Client { public function __construct(public Http $httpClient,private string $orchestratorBaseUrl='http://localhost'){} private function defaultHeaders($json){return ['X-EZS-Queue-Token'=>'test'];}
'''+methods+'''}
function check($b){if(!$b)throw new RuntimeException('check failed');}
function fails($fn){try{$fn();}catch(RuntimeException $e){return;}throw new Exception('expected failure');}
$h=new Http();$c=new Client($h);$id=['song'=>1,'run'=>2,'revision'=>3];
$s=['status'=>'progressing','has_error'=>false,'queue_id'=>4,'prompt_revision_id'=>3,'attempts'=>2,'progress'=>45];
$h->responses=[new Response(['ok'=>true,'states'=>[$s,null]])];check($c->profileExpertiseStates([$id,$id])===[$s,null]);check(count($h->calls)===1);check($h->calls[0][2]['headers']['X-EZS-Queue-Token']==='test');
$h->responses=[new Response(['ok'=>true,'states'=>[null]])];fails(fn()=>$c->profileExpertiseStates([$id,$id]));
$h->responses=[new Response(['ok'=>true,'states'=>[['status'=>'bogus']]])];fails(fn()=>$c->profileExpertiseStates([$id]));
$h->responses=[new Response(['ok'=>false],503)];fails(fn()=>$c->profileExpertiseStates([$id]));
$h->calls=[];$h->responses=[new Response(['ok'=>true,'states'=>array_fill(0,200,null)]),new Response(['ok'=>true,'states'=>[null]])];check(count($c->profileExpertiseStates(array_fill(0,201,$id)))===201);check(count($h->calls)===2);
check($c->profileExpertiseStates([])===[]);check(count($h->calls)===2);
'''
        with tempfile.TemporaryDirectory() as d:
            file=Path(d)/'client.php';file.write_text(script,encoding='utf8');subprocess.run(['php',str(file)],check=True)
if __name__=='__main__':unittest.main(argv=[__file__,*rest],verbosity=2)
