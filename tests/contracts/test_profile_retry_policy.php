<?php
declare(strict_types=1);
// Run separately from PHPUnit: these names are explicit test doubles.
namespace App\Service {
    final class QueueManager {
        public function __construct(public \App\Entity\JobQueue $job) {}
        public function findForStoppedCancellation(int $id): ?\App\Entity\JobQueue { return $id === $this->job->getId() ? $this->job : null; }
    }
    final class JobRetryCoordinator {
        public array $calls = [];
        public bool $accept = true;
        public function retry(int $id, ?int $automaticAttempt = null): array {
            $this->calls[] = [$id,$automaticAttempt];
            return ['ok'=>$this->accept];
        }
    }
    final class EzsFifoTrace { public static function log(string $event, array $fields): void {} }
}
namespace {
    use App\Entity\JobQueue;
    use App\Service\{ProfileRetryPolicy as P, ProfileRetryRecovery as R, QueueManager, JobRetryCoordinator, QueueBarrierPaths};
    $root = dirname(__DIR__,2);
    require $root.'/src/Entity/JobQueue.php';
    require $root.'/src/Service/QueueBarrierPaths.php';
    require $root.'/src/Service/ProfileRetryPolicy.php';
    require $root.'/src/Service/ProfileRetryRecovery.php';
    $_SERVER['APP_ENV']='test';
    $dir=sys_get_temp_dir().'/ezs_r3_test_'.bin2hex(random_bytes(6));
    mkdir($dir.'/var',0770,true);
    $barrierPath=QueueBarrierPaths::pause($dir);
    $now=1700000000;
    function makeJob(int $now, string $reason='profile_search_timeout', int $attempt=1, string $status='ended', string $kind='profile_chatgpt'): JobQueue {
        $j=new JobQueue('lab',['job'=>$kind,'song_id'=>1,'run_id'=>2,'prompt_revision_id'=>3]);
        (new ReflectionProperty($j,'id'))->setValue($j,42);
        for($i=0;$i<$attempt;$i++) $j->incrementAttempts();
        $j->setStatus($status)->setHasError(true)->setErrorMessage($reason);
        (new ReflectionProperty($j,'updatedAt'))->setValue($j,new DateTimeImmutable('@'.$now));
        return $j;
    }
    function check(bool $value,string $label): void {
        if (!$value) throw new RuntimeException('FAIL '.$label);
        echo 'PASS '.$label.PHP_EOL;
    }
    $barrier=['schema'=>'ezs.queue.pause_on_ko.v1','global_job_id'=>42,'reason'=>'profile_search_timeout'];
    try {
        file_put_contents($barrierPath,json_encode($barrier));
        $j=makeJob($now);
        check(P::eligible($j,$barrier,$now),'transient eligible');
        check(!P::eligible(makeJob($now,'profile_search_http_429'),$barrier,$now),'quota rejected');
        check(!P::eligible(makeJob($now,'profile_result_invalid_jsonl'),$barrier,$now),'invalid JSONL rejected');
        check(!P::eligible(makeJob($now,'profile_search_authentication_error'),$barrier,$now),'auth rejected');
        check(!P::eligible(makeJob($now,'executor_interrupted'),$barrier,$now),'unclassified interruption rejected');
        check(!P::eligible($j,array_replace($barrier,['reason'=>'manual_pause']),$now),'manual pause rejected');
        check(!P::eligible($j,array_replace($barrier,['global_job_id'=>43]),$now),'other identity rejected');
        check(!P::eligible(makeJob($now,'profile_search_timeout',3),$barrier,$now),'attempt ceiling');
        check(!P::eligible(makeJob($now,'profile_search_timeout',1,'progressing'),$barrier,$now),'running rejected');
        check(!P::eligible(makeJob($now,'profile_search_timeout',1,'ended','stems'),$barrier,$now),'other phase rejected');
        check(!P::eligible($j,$barrier,$now+600),'window bounded');
        check(!P::eligible($j,$barrier,$now-1),'clock backwards fails closed');
        check(P::slot($j,$now+29)===0 && P::slot($j,$now+30)===1 && P::slot($j,$now+90)===2 && P::slot($j,$now+450)===4,'progressive slots');
        $second=makeJob($now,'profile_search_timeout',2);
        check(P::slot($second,$now+59)===0 && P::slot($second,$now+60)===1 && P::slot($second,$now+180)===2,'second retry slower');
        $q=new QueueManager($j);$c=new JobRetryCoordinator();$r=new R($q,$c);$calls=0;
        $probe=function() use (&$calls): string {++$calls; return 'unavailable';};
        check($r->tick($dir,$probe,$now+29) && $calls===0 && $c->calls===[],'no early probe');
        check($r->tick($dir,$probe,$now+30) && $calls===1 && $c->calls===[],'offline probe does not rearm');
        check($r->tick($dir,$probe,$now+31) && $calls===1,'same slot no repeated probe');
        check($r->tick($dir,fn()=> 'ready',$now+90) && $c->calls===[[42,1]],'recovery uses same job and attempt');
        check(file_get_contents($barrierPath)===json_encode($barrier),'barrier not removed by probe');
        $c2=new JobRetryCoordinator();$r2=new R($q,$c2);
        check(!$r2->tick($dir,fn()=> 'blocked',$now+30) && $c2->calls===[],'auth/quota probe blocks');
        check(!$r2->tick($dir,fn()=> 'ready',$now+90) && $c2->calls===[],'blocked attempt not rearmed');
        check(!$r2->tick($dir,fn()=> 'ready',$now+600),'expired drain exits');
        file_put_contents($barrierPath,'invalid json');
        check(!$r2->tick($dir,fn()=> 'ready',$now+30),'corrupt barrier fails closed');
        unlink($barrierPath);
        check(!$r2->tick($dir,fn()=> 'ready',$now+30),'absent barrier no retry');
        echo "R3_POLICY_TESTS_OK=24\n";
    } finally { if(is_file($barrierPath))unlink($barrierPath);rmdir($dir.'/var');rmdir($dir); }
}
