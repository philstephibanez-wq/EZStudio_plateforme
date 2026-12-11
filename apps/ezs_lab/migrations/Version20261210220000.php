<?php

declare(strict_types=1);

namespace EZSLabMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Remplace l'expertise ChatGPT par le moteur Gemini : les résultats documentaires
 * sont transférés vers profile_gemini_results (historique préservé), l'ancienne
 * table est ensuite supprimée. Idempotent si le schéma runtime a déjà créé la
 * nouvelle table (CREATE IF NOT EXISTS + INSERT OR IGNORE).
 */
final class Version20261210220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'LAB: résultats expertise chatgpt transférés vers profile_gemini_results (moteur gemini)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$schema->hasTable('profile_chatgpt_results'), 'Not a LAB expertise database');
        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS profile_gemini_results (
    song_id INTEGER NOT NULL,
    source_run_id INTEGER NOT NULL,
    prompt_revision_id INTEGER NOT NULL,
    jsonl TEXT NOT NULL,
    PRIMARY KEY(song_id, source_run_id, prompt_revision_id)
)
SQL);
        $this->addSql('INSERT OR IGNORE INTO profile_gemini_results (song_id, source_run_id, prompt_revision_id, jsonl) SELECT song_id, source_run_id, prompt_revision_id, jsonl FROM profile_chatgpt_results');
        $this->addSql('DROP TABLE profile_chatgpt_results');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$schema->hasTable('profile_gemini_results'), 'Not a LAB expertise database');
        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS profile_chatgpt_results (
    song_id INTEGER NOT NULL,
    source_run_id INTEGER NOT NULL,
    prompt_revision_id INTEGER NOT NULL,
    jsonl TEXT NOT NULL,
    PRIMARY KEY(song_id, source_run_id, prompt_revision_id)
)
SQL);
        $this->addSql('INSERT OR IGNORE INTO profile_chatgpt_results (song_id, source_run_id, prompt_revision_id, jsonl) SELECT song_id, source_run_id, prompt_revision_id, jsonl FROM profile_gemini_results');
        $this->addSql('DROP TABLE profile_gemini_results');
    }
}
