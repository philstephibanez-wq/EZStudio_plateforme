<?php

declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enforce uniqueness of active FIFO business identities';
    }
    public function up(Schema $schema): void
    {
        $this->abortIf(!($this->connection->getDatabasePlatform() instanceof SQLitePlatform), 'SQLite required');
        $this->addSql(<<<'SQL'
CREATE UNIQUE INDEX ezs_fifo_active_song_uq ON job_queue (source, COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')), CAST(json_extract(payload, '$.song_id') AS TEXT)) WHERE status IN ('waiting','progressing','cancelling') AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) <> '' AND CAST(json_extract(payload, '$.song_id') AS TEXT) <> '' AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) <> 'profile_chatgpt'
SQL
        );
        $this->addSql(<<<'SQL'
CREATE UNIQUE INDEX ezs_fifo_active_expertise_uq ON job_queue (source, COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')), CAST(json_extract(payload, '$.song_id') AS TEXT), COALESCE(CAST(json_extract(payload, '$.run_id') AS INTEGER),0), COALESCE(CAST(json_extract(payload, '$.prompt_revision_id') AS INTEGER),0)) WHERE status IN ('waiting','progressing','cancelling') AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) <> '' AND CAST(json_extract(payload, '$.song_id') AS TEXT) <> '' AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) = 'profile_chatgpt'
SQL
        );
    }
    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX ezs_fifo_active_expertise_uq');
        $this->addSql('DROP INDEX ezs_fifo_active_song_uq');
    }
}
