<?php

declare(strict_types=1);

namespace App\Tests\Command;

use EZSLab\Command\ProfileRapprochementJobCommand;
use EZSLab\Service\Database;
use EZSLab\Service\ProfileComparisonService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Job FIFO séparé de rapprochement : identité invalide -> échec sans toucher la BDD. */
final class ProfileRapprochementJobCommandTest extends TestCase
{
    public function testRejectsIdentityMismatch(): void
    {
        $path = dirname(__DIR__, 2).'/var/tmp_rapp_test_'.uniqid().'.sqlite';
        $cmd = new ProfileRapprochementJobCommand(new Database($path), new ProfileComparisonService());
        $out = new BufferedOutput();
        // ORCHESTRATOR_JOB_ID non positionné -> mismatch -> FAILURE
        $code = $cmd->run(new ArrayInput(['queue' => '42', 'song' => '1', 'run' => '1', 'expertise_run' => '1']), $out);
        self::assertSame(1, $code);
        self::assertStringContainsString('invalid_identity', $out->fetch());
        @unlink($path);
    }

    public function testCommandName(): void
    {
        $path = dirname(__DIR__, 2).'/var/tmp_rapp_test_'.uniqid().'.sqlite';
        $cmd = new ProfileRapprochementJobCommand(new Database($path), new ProfileComparisonService());
        self::assertSame('lab:profile:rapprochement-job', $cmd->getName());
        @unlink($path);
    }
}
