<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Service\QueueManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class QueueDispatchControllerTest extends WebTestCase
{
    private function authServer(): array
    {
        $token = (string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: 'ezs_test_internal_queue_token_2026');
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_X_EZS_QUEUE_TOKEN' => $token];
    }

    private function purgeTestRows(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement("DELETE FROM job_queue WHERE json_extract(payload, '$.functional_test') = 1");
    }

    private function parkExistingActiveRows(EntityManagerInterface $em): void
    {
        $em->getConnection()->executeStatement("UPDATE job_queue SET status = '__test_parked_' || status WHERE status IN ('waiting', 'progressing', 'cancelling')");
    }

    private function restoreParkedRows(EntityManagerInterface $em): void
    {
        $em->getConnection()->executeStatement("UPDATE job_queue SET status = REPLACE(status, '__test_parked_', '') WHERE status LIKE '__test_parked_%'");
    }

    public function testRestSecurityRejectsUnauthorized(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/queue/dispatch', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['source' => 'lab', 'payload' => ['job' => 'stems', 'functional_test' => true]]));
        $this->assertResponseStatusCodeSame(401);

        $client->request('POST', '/api/queue/claim', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_EZS_QUEUE_TOKEN' => 'invalid_token']);
        $this->assertResponseStatusCodeSame(401);
    }
    public function testFunctionalAgnosticLifecycleProgressAndPidGuardedRecovery(): void
    {
        $client = static::createClient();
        $headers = $this->authServer();
        $this->purgeTestRows();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->parkExistingActiveRows($em);

        try {
            $client->request('POST', '/api/queue/dispatch', [], [], $headers, '{invalid');
            $this->assertResponseStatusCodeSame(400);

            $client->request('POST', '/api/queue/dispatch', [], [], $headers, json_encode(['source' => 'unknown_kernel', 'payload' => ['functional_test' => true]]));
            $this->assertResponseStatusCodeSame(422);

            $client->request('POST', '/api/queue/dispatch', [], [], $headers, json_encode(['source' => 'lab', 'payload' => ['job' => 'stems', 'song_id' => 99001, 'functional_test' => true]]));
            $this->assertResponseStatusCodeSame(201);
            $resLab = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('waiting', $resLab['status'] ?? null);
            $this->assertFalse($resLab['deduplicated'] ?? true);
            $labQueueId = (int) ($resLab['queue_id'] ?? 0);

            // Double dispatch STEMS sur song_id=99001 -> dédupliqué (HTTP 200, même queue_id)
            $client->request('POST', '/api/queue/dispatch', [], [], $headers, json_encode(['source' => 'lab', 'payload' => ['job' => 'stems', 'song_id' => 99001, 'functional_test' => true]]));
            $this->assertResponseStatusCodeSame(200);
            $resLabDup = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals($labQueueId, (int) ($resLabDup['queue_id'] ?? 0));
            $this->assertTrue($resLabDup['deduplicated'] ?? false);

            // Dispatch CHORDS sur song_id=99001 -> job distinct (HTTP 201) puis dédupliqué (HTTP 200)
            $client->request('POST', '/api/queue/dispatch', [], [], $headers, json_encode(['source' => 'lab', 'payload' => ['job' => 'chords', 'song_id' => 99001, 'functional_test' => true]]));
            $this->assertResponseStatusCodeSame(201);
            $chordsQueueId = (int) (json_decode((string) $client->getResponse()->getContent(), true)['queue_id'] ?? 0);
            $this->assertNotEquals($labQueueId, $chordsQueueId);

            // Claim + attachement PID + garde recoverInterruptedJobs()
            $client->request('POST', '/api/queue/claim', [], [], $headers);
            $claim1 = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals($labQueueId, $claim1['job']['id'] ?? null);

            $client->request('POST', '/api/queue/' . $labQueueId . '/attach-pid', [], [], $headers, json_encode(['pid' => 45678]));
            $this->assertResponseIsSuccessful();

            $qm = static::getContainer()->get(QueueManager::class);
            $qm->setProcessAliveChecker(static fn(int $pid): bool => $pid === 45678);
            $this->assertSame(0, $qm->recoverInterruptedJobs());

            $qm->setProcessAliveChecker(static fn(int $pid): bool => false);
            $this->assertSame(1, $qm->recoverInterruptedJobs());

            $client->request('POST', '/api/queue/claim', [], [], $headers);
            $this->assertNull(json_decode((string)$client->getResponse()->getContent(),true)['job']);
            $pauseFile=\App\Service\QueueBarrierPaths::pause(dirname(__DIR__,2));
            $this->assertTrue(\App\Service\QueueBarrierPaths::isTest());
            $receipt=json_decode((string)file_get_contents($pauseFile),true,512,JSON_THROW_ON_ERROR);
            $this->assertSame($labQueueId,$receipt['global_job_id']??null);
            $qm=static::getContainer()->get(QueueManager::class);
            $this->assertNotNull($qm->retry($labQueueId,true));
            $client->request('POST', '/api/queue/claim', [], [], $headers);
            $this->assertSame($labQueueId,json_decode((string)$client->getResponse()->getContent(),true)['job']['id']??null);
            $client->request('POST', '/api/queue/' . $labQueueId . '/complete', [], [], $headers);
            $this->assertEquals('ended', json_decode((string) $client->getResponse()->getContent(), true)['status'] ?? null);

            $this->assertTrue(unlink($pauseFile));
            $client->request('POST', '/api/queue/claim', [], [], $headers);
            $this->assertSame($chordsQueueId,json_decode((string)$client->getResponse()->getContent(),true)['job']['id']??null);
            $client->request('POST', '/api/queue/' . $chordsQueueId . '/fail', [], [], $headers, json_encode(['error' => 'simulated_actor_error']));
            $failRes = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('ended', $failRes['status'] ?? null);
            $this->assertTrue($failRes['has_error'] ?? false);
        } finally {
            if (\App\Service\QueueBarrierPaths::isTest()) {
                $testPause=\App\Service\QueueBarrierPaths::pause(dirname(__DIR__,2));
                if (is_file($testPause)) {
                    $receipt=json_decode((string)file_get_contents($testPause),true);
                    if (($receipt['schema']??null)==='ezs.queue.pause_on_ko.v1' && in_array($receipt['global_job_id']??null,[$labQueueId??-1,$chordsQueueId??-1],true)) unlink($testPause);
                }
            }
            $this->purgeTestRows();
            $this->restoreParkedRows($em);
        }
    }

    public function testProfileExpertiseStateReadsEffectiveFifo(): void
    {
        $client = static::createClient();
        $headers = $this->authServer();
        $this->purgeTestRows();
        $song = 99181;
        $run = 99182;
        $path = '/api/queue/profile-expertise-state?song='.$song.'&run='.$run.'&revision=9';
        try {
            $client->request('GET', $path, [], [], ['HTTP_X_EZS_QUEUE_TOKEN'=>'invalid_token']);
            $this->assertResponseStatusCodeSame(401);
            $client->request('GET', $path, [], [], $headers);
            $this->assertResponseIsSuccessful();
            $this->assertNull(json_decode((string)$client->getResponse()->getContent(),true)['state']);
            $client->request('POST','/api/queue/dispatch',[],[],$headers,json_encode(['source'=>'lab','payload'=>[
                'job'=>'profile_chatgpt','song_id'=>$song,'run_id'=>$run,'prompt_revision_id'=>8,'functional_test'=>true]]));
            $this->assertResponseIsSuccessful();
            $id = (int)json_decode((string)$client->getResponse()->getContent(),true)['queue_id'];
            $client->request('GET',$path,[],[],$headers);
            $this->assertResponseIsSuccessful();
            $state = json_decode((string)$client->getResponse()->getContent(),true)['state'];
            $this->assertSame($id,$state['queue_id']);
            $this->assertSame('waiting',$state['status']);
            $this->assertSame(8,$state['prompt_revision_id']);
            $conn = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $conn->executeStatement("UPDATE job_queue SET status='progressing',attempts=2,progress=0 WHERE id=?",[$id]);
            $client->request('GET',$path,[],[],$headers);
            $state = json_decode((string)$client->getResponse()->getContent(),true)['state'];
            $this->assertSame('progressing',$state['status']);
            $this->assertSame(2,$state['attempts']);
            $conn = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $conn->executeStatement("UPDATE job_queue SET status='ended',has_error=1 WHERE id=?",[$id]);
            $client->request('GET',str_replace('revision=9','revision=8',$path),[],[],$headers);
            $state = json_decode((string)$client->getResponse()->getContent(),true)['state'];
            $this->assertSame('ended',$state['status']);
            $this->assertTrue($state['has_error']);
            $client->request('GET',$path,[],[],$headers);
            $this->assertNull(json_decode((string)$client->getResponse()->getContent(),true)['state']);
            $conn = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $this->assertSame(1,(int)$conn->fetchOne("SELECT COUNT(*) FROM job_queue WHERE json_extract(payload,'$.functional_test')=1"));
        } finally {
            $this->purgeTestRows();
        }
    }

    public function testCatalogueBatchProjectionMatchesSingleRead(): void
    {
        $client = static::createClient();
        $headers = $this->authServer();
        $song = 99172; $run = 99173; $revision = 9;
        $identity = ['song'=>$song,'run'=>$run,'revision'=>$revision];
        $url = '/api/queue/profile-expertise-states';
        $body = json_encode(['identities'=>[$identity, ['song'=>99174,'run'=>$run,'revision'=>$revision]]]);
        $this->purgeTestRows();
        try {
            $client->request('POST', $url, [], [], ['CONTENT_TYPE'=>'application/json','HTTP_X_EZS_QUEUE_TOKEN'=>'wrong'], $body);
            $this->assertResponseStatusCodeSame(401);
            $client->request('POST', $url, [], [], $headers, json_encode(['identities'=>[['song'=>0,'run'=>1,'revision'=>1]]]));
            $this->assertResponseStatusCodeSame(422);
            $client->request('POST','/api/queue/dispatch',[],[],$headers,json_encode(['source'=>'lab','payload'=>[
                'job'=>'profile_chatgpt','song_id'=>$song,'run_id'=>$run,'prompt_revision_id'=>$revision,'functional_test'=>true]]));
            $this->assertResponseIsSuccessful();
            $client->request('GET','/api/queue/profile-expertise-state?song='.$song.'&run='.$run.'&revision='.$revision,[],[],$headers);
            $this->assertResponseIsSuccessful();
            $single = json_decode((string)$client->getResponse()->getContent(),true)['state'];
            $this->assertNotNull($single);
            $client->request('POST',$url,[],[],$headers,$body);
            $this->assertResponseIsSuccessful();
            $this->assertSame([$single,null],json_decode((string)$client->getResponse()->getContent(),true)['states']);
        } finally { $this->purgeTestRows(); }
    }

    public function testRemovedActorCannotDispatch(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/queue/dispatch', [], [], $this->authServer(), json_encode(['source'=>'assistant','payload'=>['job'=>'profile.review']]));
        $this->assertResponseStatusCodeSame(422);
    }

}
