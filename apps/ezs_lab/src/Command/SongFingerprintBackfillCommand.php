<?php

declare(strict_types=1);

namespace EZSLab\Command;

use EZSLab\Service\AudioFingerprintService;
use EZSLab\Service\AudioSourceResolver;
use EZSLab\Service\Database;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Backfill des empreintes Acoustid pour les chansons déjà au catalogue :
 * calcule en local (fpcalc) une empreinte par audio_sha256 manquant et la persiste.
 * Idempotent : ne touche que les chansons sans empreinte. Aucun appel réseau.
 */
#[AsCommand(name: 'lab:songs:backfill-fingerprints', description: 'Calcule en local (fpcalc) l’empreinte Acoustid des chansons existantes sans empreinte')]
final class SongFingerprintBackfillCommand extends Command
{
    public function __construct(
        private readonly Database $db,
        private readonly AudioFingerprintService $fingerprints,
        private readonly AudioSourceResolver $audioSources,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $bin = $this->fingerprints->binary();
        if ($bin === null) {
            $output->writeln('<error>fpcalc introuvable (installer AcoustID.Chromaprint ou poser FPCALC_PATH).</error>');
            return Command::FAILURE;
        }
        $output->writeln('fpcalc : ' . $bin);
        $done = 0; $skipped = 0; $failed = 0;
        foreach ($this->db->songsWithoutFingerprint() as $row) {
            $id = (int) $row['id'];
            $sha = (string) $row['audio_sha256'];
            try {
                $path = $this->audioSources->findBySha256($sha);
            } catch (\Throwable) {
                $path = null;
            }
            if ($path === null || !is_file($path)) { ++$skipped; $output->writeln("#$id: fichier audio introuvable, ignoré"); continue; }
            $fp = $this->fingerprints->fingerprint($path);
            if ($fp === null) { ++$failed; $output->writeln("#$id: échec fpcalc"); continue; }
            $this->db->setFingerprint($id, $fp);
            ++$done;
            $output->writeln("#$id: empreinte enregistrée (" . substr($fp, 0, 24) . '…)');
        }
        $output->writeln("Terminé : $done calculées, $skipped sans fichier, $failed échecs.");
        return Command::SUCCESS;
    }
}
