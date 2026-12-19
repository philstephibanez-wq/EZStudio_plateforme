<?php

declare(strict_types=1);

namespace Ezs\Web\Command;

use App\Service\QueueManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Pause / reprise VOLONTAIRE de la FIFO.
 *
 *  - pause  : écrit la barrière persistante (var/orchestrator_queue_paused_voluntary.json,
 *             schéma ezs.queue.pause_voluntary.v1) et suspend les jobs 'progressing' (état
 *             'paused', jamais annulés). Tant que la barrière existe, aucun claim.
 *  - resume : lève la barrière (toutes sources, ou seulement --source=ezs_stop) et les jobs
 *             'paused' repartent en 'waiting' (marqueur voluntary_pause_resume) -> réclamés
 *             automatiquement par la FIFO.
 *  - status : affiche l'état de la pause volontaire (lisible aussi par toutes les applis via
 *             App\Service\QueueBarrierPaths::readVoluntaryPause()).
 */
#[AsCommand(name: 'orchestrator:queue:pause', description: 'Pause/reprise volontaire de la FIFO (suspend les jobs en cours, les relance auto au resume)')]
final class QueuePauseCommand extends Command
{
    public function __construct(private readonly QueueManager $queue)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'pause | resume | status');
        $this->addOption('reason', null, InputOption::VALUE_OPTIONAL, 'Motif de la pause', 'pause volontaire');
        $this->addOption('source', null, InputOption::VALUE_OPTIONAL, 'Source de la barrière (manual | ezs_stop) ; au resume, ne lève que cette source (défaut : toutes)', null);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        $reason = (string) $input->getOption('reason');
        $source = (string) $input->getOption('source');

        if ($action === 'status') {
            $state = $this->queue->voluntaryPauseState();
            $output->writeln(json_encode($state ?? ['paused' => false], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return Command::SUCCESS;
        }

        if ($action === 'pause') {
            $r = $this->queue->pauseVoluntary($reason, $source);
            $output->writeln(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return Command::SUCCESS;
        }

        if ($action === 'resume') {
            $r = $this->queue->resumeVoluntary($source === '' ? null : $source);
            $output->writeln(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return Command::SUCCESS;
        }

        $output->writeln('Action inconnue : ' . $action . ' (attendu : pause | resume | status)');
        return Command::INVALID;
    }
}
