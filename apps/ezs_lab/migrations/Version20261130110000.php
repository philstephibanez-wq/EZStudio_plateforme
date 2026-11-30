<?php

declare(strict_types=1);
namespace EZSLabMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
final class Version20261130110000 extends AbstractMigration
{
    public function getDescription(): string { return 'LAB: protected prompt revision archive and rejected expertise journal'; }
    public function up(Schema $schema): void
    {
        $this->abortIf(!$schema->hasTable('profile_expertise_prompt_revision') || !$schema->hasTable('profile_expertise_prompt_active'), 'Not a LAB prompt database');
        $this->addSql(<<<'SQL'
CREATE TABLE profile_expertise_prompt_archive (
    revision_id INTEGER PRIMARY KEY NOT NULL REFERENCES profile_expertise_prompt_revision(id) ON DELETE RESTRICT,
    archived_at VARCHAR(40) NOT NULL
);
SQL);
        $this->addSql(<<<'SQL'
CREATE TRIGGER profile_expertise_prompt_archive_active_guard BEFORE INSERT ON profile_expertise_prompt_archive
WHEN EXISTS(SELECT 1 FROM profile_expertise_prompt_active WHERE revision_id=NEW.revision_id)
BEGIN SELECT RAISE(ABORT, 'active_prompt_cannot_be_archived'); END;
SQL);
        $this->addSql(<<<'SQL'
CREATE TRIGGER profile_expertise_prompt_archived_activation_guard BEFORE UPDATE ON profile_expertise_prompt_active
WHEN EXISTS(SELECT 1 FROM profile_expertise_prompt_archive WHERE revision_id=NEW.revision_id)
BEGIN SELECT RAISE(ABORT, 'archived_prompt_cannot_be_activated'); END;
SQL);
        $this->addSql(<<<'SQL'
CREATE TRIGGER profile_expertise_prompt_archived_insert_guard BEFORE INSERT ON profile_expertise_prompt_active
WHEN EXISTS(SELECT 1 FROM profile_expertise_prompt_archive WHERE revision_id=NEW.revision_id)
BEGIN SELECT RAISE(ABORT, 'archived_prompt_cannot_be_activated'); END;
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE profile_expertise_rejections (
    job_id INTEGER PRIMARY KEY NOT NULL,
    song_id INTEGER NOT NULL,
    source_run_id INTEGER NOT NULL,
    prompt_revision_id INTEGER NOT NULL,
    raw_response TEXT NOT NULL,
    errors_json TEXT NOT NULL,
    created_at VARCHAR(40) NOT NULL
);
SQL);
    }
    public function down(Schema $schema): void { throw new IrreversibleMigration('Preserve prompt archive history; restore a verified backup if required.'); }
}
