<?php

declare(strict_types=1);
namespace EZSLabMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/**
 * LAB: scientific artifact payloads become the single source of truth.
 * The payload BLOB is the authoritative content; the filesystem copy is
 * transitional and removed once every consumer reads from the database.
 */
final class Version20261201090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'LAB: scientific_artifact_payloads table (BLOB payload as single source of truth for profile_json)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$schema->hasTable('scientific_artifacts'), 'Not a LAB scientific-run database');
        $this->addSql(<<<'SQL'
CREATE TABLE scientific_artifact_payloads (
    artifact_id VARCHAR(120) PRIMARY KEY NOT NULL REFERENCES scientific_artifacts(artifact_id) ON DELETE CASCADE,
    payload BLOB NOT NULL,
    sha256 VARCHAR(64) NOT NULL,
    created_at VARCHAR(40) NOT NULL
);
SQL);
        $this->addSql(<<<'SQL'
CREATE TRIGGER scientific_artifact_payload_sha_guard BEFORE INSERT ON scientific_artifact_payloads
WHEN length(NEW.sha256) <> 64 OR NEW.payload IS NULL
BEGIN SELECT RAISE(ABORT, 'artifact_payload_invalid'); END;
SQL);
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Preserve stored payloads; restore a verified backup if required.');
    }
}
