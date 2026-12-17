<?php

declare(strict_types=1);

namespace EZSLab\Command;

use EZSLab\Service\Database;
use EZSLab\Service\ProfileComparisonService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Job FIFO SÉPARÉ de rapprochement analyse × expertise : appelé par l'Orchestrator
 * après qu'une expertise a été persistée (chaînage automatique expertise → rapprochement).
 * Le moteur de comparaison reste indépendant ; ici on ne fait que computeAndPersistCross
 * sur des données déjà persistées (aucun appel API, aucune réanalyse, aucune réexpertise).
 */
#[AsCommand(name: 'lab:profile:rapprochement-job', description: 'Rapprochement analyse × expertise persistée (job FIFO séparé, déclenché automatiquement après expertise)')]
final class ProfileRapprochementJobCommand extends Command
{
    public function __construct(
        private readonly Database $db,
        private readonly ProfileComparisonService $comparison,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        foreach (['queue', 'song', 'run', 'expertise_run'] as $argument) {
            $this->addArgument($argument, InputArgument::REQUIRED);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (int) $input->getArgument('queue');
        $song = (int) $input->getArgument('song');
        $run = (int) $input->getArgument('run');
        $expRun = (int) $input->getArgument('expertise_run');
        if (min($id, $song, $run, $expRun) < 1 || (int) getenv('ORCHESTRATOR_JOB_ID') !== $id) {
            $output->writeln('QUEUE_ERROR ProfileRapprochement: invalid_identity');

            return Command::FAILURE;
        }
        try {
            $this->comparison->computeAndPersistCross($this->db, $song, $run, $expRun);
            $output->writeln('EZS_AUTO_COMPARISON_OK');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('QUEUE_ERROR ProfileRapprochement: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }
}
