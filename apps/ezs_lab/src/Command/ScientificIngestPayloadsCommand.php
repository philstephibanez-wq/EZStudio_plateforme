<?php

declare(strict_types=1);

namespace EZSLab\Command;

use EZSLab\Service\AnalysisRunRegistry;
use EZSLab\Service\Database;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One-shot migration of profile_json payloads into the database (issue #32).
 * Idempotent: ingested artifacts are skipped; files are deleted only after
 * a verified ingestion; artifacts with neither file nor payload are purged.
 */
#[AsCommand(name: 'lab:scientific:ingest-payloads', description: 'Ingest profile_json artifacts into the database, then delete the files (single source of truth)')]
final class ScientificIngestPayloadsCommand extends Command
{
    public function __construct(
        private readonly Database $database,
        private readonly AnalysisRunRegistry $runRegistry,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would happen without writing or deleting anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $pdo = $this->database->pdo();
        $rows = $pdo->query(
            "SELECT id, run_id, artifact_id, sha256, metadata_json FROM scientific_artifacts WHERE role='profile_json' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $ingested = $skipped = $purged = $errors = 0;
        foreach ($rows as $row) {
            $artifactId = (string) $row['artifact_id'];
            if ($this->runRegistry->hasPayload($artifactId)) {
                ++$skipped;
                continue;
            }
            $audio = strtolower((string) (json_decode((string) $row['metadata_json'], true)['audio_sha256'] ?? ''));
            $file = null;
            if (preg_match('/^[a-f0-9]{64}$/', $audio) === 1) {
                $candidate = rtrim(
                    (string) ($_ENV['EZSTUDIO_STORAGE_ROOT'] ?? getenv('EZSTUDIO_STORAGE_ROOT') ?: ''),
                    '\\/'
                );
                if ($candidate === '') {
                    $candidate = dirname(__DIR__, 2).'/var/storage';
                }
                $candidate .= '/profile/'.$audio.'/'.sprintf('run-%06d', (int) $row['run_id']).'/profile.json';
                if (is_file($candidate)) {
                    $file = $candidate;
                }
            }

            if ($file === null) {
                // Neither payload nor file: dead reference, purged by decision (issue #32).
                if ($dryRun) {
                    $output->writeln("purge: {$artifactId} (aucun fichier)");
                } else {
                    $stmt = $pdo->prepare('DELETE FROM scientific_artifacts WHERE id=? AND role=\'profile_json\'');
                    $stmt->execute([(int) $row['id']]);
                }
                ++$purged;
                continue;
            }

            $raw = file_get_contents($file);
            if (!is_string($raw)) {
                $output->writeln("<error>lecture impossible: {$file}</error>");
                ++$errors;
                continue;
            }
            if (hash('sha256', $raw) !== strtolower((string) $row['sha256'])) {
                $output->writeln("<error>sha256 different, artefact conserve: {$artifactId} ({$file})</error>");
                ++$errors;
                continue;
            }
            if ($dryRun) {
                $output->writeln("ingest: {$artifactId}");
            } else {
                try {
                    $this->runRegistry->storePayload($artifactId, $raw, (string) $row['sha256']);
                } catch (\RuntimeException $e) {
                    $output->writeln("<error>{$e->getMessage()}: {$artifactId}</error>");
                    ++$errors;
                    continue;
                }
                // Delete only after a verified ingestion.
                if (!@unlink($file)) {
                    $output->writeln("<error>suppression impossible: {$file}</error>");
                    ++$errors;
                    continue;
                }
                @rmdir(dirname($file));
                @rmdir(dirname($file, 2));
            }
            ++$ingested;
        }

        $output->writeln("ingestes: {$ingested}, deja en BDD: {$skipped}, purges: {$purged}, erreurs: {$errors}");
        return $errors === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
