<?php

namespace App\Tests\Service;

use App\Service\QueueManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class QueueManagerTest extends KernelTestCase
{
    private function purgeTestRows(EntityManagerInterface $em): void
    {
        $em->getConnection()->executeStatement(
            "DELETE FROM job_queue WHERE source IN ('test_regression_action', 'test_unit_lifecycle')"
        );
    }

    public function testDispatchCreatesJobInDatabase(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $this->purgeTestRows($em);

        /** @var QueueManager $queueManager */
        $queueManager = $container->get(QueueManager::class);

        $job = $queueManager->dispatch('test_regression_action', ['test_key' => 'test_value']);

        $this->assertNotNull($job->getId(), 'Le job doit posséder un ID généré en BDD.');
        $this->assertEquals('waiting', $job->getStatus(), 'Le statut initial doit être waiting.');
        $this->assertEquals(0, $job->getProgress());
        $this->assertFalse($job->hasError());
        $this->assertEquals('test_regression_action', $job->getSource());
        $this->assertEquals(['test_key' => 'test_value'], $job->getPayload());

        $this->purgeTestRows($em);
    }

    public function testClaimAndLifecycleTransitions(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $conn = $em->getConnection();
        $this->purgeTestRows($em);

        // Isoler temporairement les jobs reels actifs pendant le test FIFO
        $conn->executeStatement("UPDATE job_queue SET status = '__test_parked_' || status WHERE status IN ('waiting', 'progressing')");

        try {
            /** @var QueueManager $queueManager */
            $queueManager = $container->get(QueueManager::class);

            $first = $queueManager->dispatch('test_unit_lifecycle', ['step' => 1]);
            $second = $queueManager->dispatch('test_unit_lifecycle', ['step' => 2]);

            // Both durable barriers must fail closed, without touching production receipts.
            $root = dirname(__DIR__, 2);
            $this->assertTrue(\App\Service\QueueBarrierPaths::isTest());
            $barriers = [
                \App\Service\QueueBarrierPaths::stoppedCancellation($root) => '{}',
                \App\Service\QueueBarrierPaths::pause($root) => '{invalid',
            ];
            foreach ($barriers as $path=>$content) {
                $this->assertStringEndsWith('_test.json', $path);
                $this->assertFileDoesNotExist($path);
                $handle=fopen($path, 'xb');
                $this->assertIsResource($handle);
                try {
                    $this->assertSame(strlen($content), fwrite($handle, $content));
                    fclose($handle);
                    clearstatcache(true, $path);
                    $this->assertNull($queueManager->claimNextWaiting());
                } finally {
                    if (is_resource($handle)) fclose($handle);
                    unlink($path);
                    clearstatcache(true, $path);
                }
            }

            $claimed1 = $queueManager->claimNextWaiting();
            $this->assertNotNull($claimed1);
            $this->assertEquals($first->getId(), $claimed1->getId());
            $this->assertEquals('progressing', $claimed1->getStatus());
            $this->assertEquals(1, $claimed1->getAttempts());

            $prog = $queueManager->updateProgress((int) $claimed1->getId(), 55);
            $this->assertEquals(55, $prog?->getProgress());

            $completed = $queueManager->markEnded((int) $claimed1->getId(), false, null);
            $this->assertNotNull($completed);
            $this->assertEquals('ended', $completed->getStatus());
            $this->assertEquals(100, $completed->getProgress());
            $this->assertFalse($completed->hasError());

            $claimed2 = $queueManager->claimNextWaiting();
            $this->assertNotNull($claimed2);
            $this->assertEquals($second->getId(), $claimed2->getId());

            $failed = $queueManager->markEnded((int) $claimed2->getId(), true, 'boom');
            $this->assertNotNull($failed);
            $this->assertEquals('ended', $failed->getStatus());
            $this->assertTrue($failed->hasError());
            $this->assertEquals('boom', $failed->getErrorMessage());

            $this->assertNull($queueManager->claimNextWaiting());
        } finally {
            if (\App\Service\QueueBarrierPaths::isTest()) {
                $testPause=\App\Service\QueueBarrierPaths::pause(dirname(__DIR__,2));
                if (is_file($testPause)) {
                    $receipt=json_decode((string)file_get_contents($testPause),true);
                    if (isset($second) && ($receipt['schema']??null)==='ezs.queue.pause_on_ko.v1' && ($receipt['global_job_id']??null)===$second->getId()) unlink($testPause);
                }
            }
            $this->purgeTestRows($em);
            $conn->executeStatement("UPDATE job_queue SET status = REPLACE(status, '__test_parked_', '') WHERE status LIKE '__test_parked_%'");
        }
    }

    /**
     * Régression deadlock « relance sans barrière » : un job KO relancé manuellement
     * (waiting + manual_retry_authorized_v1) doit pouvoir être réclamé même si le
     * fichier barrière a été nettoyé entre-temps par isPausedOnError().
     */
    public function testClaimWaitingJobWithRetryMarkerWithoutBarrier(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $conn = $em->getConnection();
        $this->purgeTestRows($em);
        $conn->executeStatement("UPDATE job_queue SET status = '__test_parked_' || status WHERE status IN ('waiting', 'progressing')");

        $root = dirname(__DIR__, 2);
        $testPause = \App\Service\QueueBarrierPaths::pause($root);
        try {
            /** @var QueueManager $queueManager */
            $queueManager = $container->get(QueueManager::class);

            $job = $queueManager->dispatch('test_unit_retry_marker', ['step' => 1]);
            $claimed = $queueManager->claimNextWaiting();
            $this->assertNotNull($claimed);
            $failed = $queueManager->markEnded((int) $claimed->getId(), true, 'subprocess_exit_1');
            $this->assertNotNull($failed);
            $this->assertTrue($failed->hasError());

            // Barrière KO posée par markEnded, puis relance manuelle -> waiting + marqueur.
            $this->assertFileExists($testPause);
            $retried = $queueManager->retry((int) $job->getId(), true);
            $this->assertNotNull($retried);
            $this->assertEquals('waiting', $retried->getStatus());
            $this->assertEquals('manual_retry_authorized_v1', $retried->getErrorMessage());

            // La barrière est nettoyée (ex. isPausedOnError() pendant que le job est waiting).
            if (is_file($testPause)) { unlink($testPause); }
            clearstatcache(true, $testPause);

            // Le claim doit reprendre le job malgré l'absence de barrière.
            $reclaimed = $queueManager->claimNextWaiting();
            $this->assertNotNull($reclaimed, 'deadlock: job waiting avec marqueur de relance non réclamé sans barrière');
            $this->assertEquals($job->getId(), $reclaimed->getId());
            $this->assertEquals('progressing', $reclaimed->getStatus());
        } finally {
            if (is_file($testPause)) { unlink($testPause); }
            $this->purgeTestRows($em);
            $conn->executeStatement("UPDATE job_queue SET status = REPLACE(status, '__test_parked_', '') WHERE status LIKE '__test_parked_%'");
        }
    }
}
