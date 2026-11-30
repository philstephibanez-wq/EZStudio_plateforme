<?php

declare(strict_types=1);
namespace EZSLab\Service;
use Doctrine\DBAL\Connection;
final class ProfileExpertisePrompt
{
    public const INITIAL = 'Expertiser indépendamment chaque ITEM PROFILE pour la version exacte de l’enregistrement. Rechercher des références vérifiables, distinguer les données documentaires des mesures scientifiques et comparer les tempos à unité métrique identique. Pour chaque ITEM : BON, FAUX ou NON TROUVÉ (référence indépendante indisponible), avec justification et sources. Signaler les voix et instruments manquants, surnuméraires ou incertains. Ne pas inventer de tolérance, de référence ni de paramètre. Proposer un preset candidat uniquement à partir du preset réellement exécuté et de paramètres autorisés ; aucune activation automatique.';
    public function __construct(private readonly Connection $connection) {}
    public function active(): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT r.* FROM profile_expertise_prompt_revision r JOIN profile_expertise_prompt_active a ON a.revision_id=r.id WHERE a.id=1');
        return $row === false ? null : $row;
    }
    public function history(): array {
        return $this->connection->fetchAllAssociative('SELECT r.*, a.archived_at FROM profile_expertise_prompt_revision r LEFT JOIN profile_expertise_prompt_archive a ON a.revision_id=r.id ORDER BY r.id DESC');
    }
    public function archive(int $id): void
    {
        $this->connection->transactional(function() use ($id): void {
            $this->connection->executeStatement('UPDATE profile_expertise_prompt_active SET revision_id=revision_id WHERE id=1');
            if ((int)($this->active()['id'] ?? 0)===$id) throw new \InvalidArgumentException('Active revision');
            if (!$this->connection->fetchOne('SELECT 1 FROM profile_expertise_prompt_revision WHERE id=?',[$id])) throw new \InvalidArgumentException('Unknown revision');
            $this->connection->executeStatement('INSERT OR IGNORE INTO profile_expertise_prompt_archive(revision_id,archived_at) VALUES (?,?)',[$id,gmdate('c')]);
        });
    }
    public function restore(int $id): void
    {
        if (!$this->connection->executeStatement('DELETE FROM profile_expertise_prompt_archive WHERE revision_id=?',[$id])) throw new \InvalidArgumentException('Unknown archived revision');
    }
    public function create(string $content): int
    {
        if (trim($content)==='' || strlen($content)>65536 || !preg_match('//u',$content)) throw new \InvalidArgumentException('Invalid prompt content');
        $this->connection->insert('profile_expertise_prompt_revision',['content'=>$content,'sha256'=>hash('sha256',$content),'created_at'=>gmdate('c')]);
        return (int)$this->connection->lastInsertId();
    }
    public function activate(int $id): void
    {
        $this->connection->transactional(function() use ($id): void {
            $this->connection->executeStatement('UPDATE profile_expertise_prompt_active SET revision_id=revision_id WHERE id=1');
            $this->connection->executeStatement('INSERT INTO profile_expertise_prompt_active(id,revision_id) SELECT 1,id FROM profile_expertise_prompt_revision WHERE id=? AND id NOT IN (SELECT revision_id FROM profile_expertise_prompt_archive) ON CONFLICT(id) DO UPDATE SET revision_id=excluded.revision_id',[$id]) ?: throw new \InvalidArgumentException('Unknown or archived revision');
        });
    }
    public function initialize(): int
    {
        return $this->connection->transactional(function(): int {
            // Acquire SQLite write lock before reading, so concurrent initialization cannot duplicate revisions.
            $this->connection->executeStatement('UPDATE profile_expertise_prompt_active SET revision_id=revision_id WHERE id=1');
            $active=$this->active(); if ($active!==null) return (int)$active['id'];
            if ($this->history()!==[]) throw new \LogicException('Existing history without active revision');
            $id=$this->create(self::INITIAL); $this->activate($id); return $id;
        });
    }
}
