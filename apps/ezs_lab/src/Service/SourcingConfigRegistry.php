<?php

declare(strict_types=1);

namespace EZSLab\Service;

use Doctrine\DBAL\Connection;

/**
 * Registre des configurations de sourcing R1I (schéma ezstudio.expertise.sourcing.v1).
 *
 * La configuration active est persistée en BDD, versionnée et éditable depuis le lab :
 * aucune whitelist/blacklist/requête n'est codée en dur côté runtime. Le fichier
 * contracts/expertise-sourcing.v1.example.json du dépôt ne sert que de SEED initial
 * (première initialisation) et d'exemple de contrat ; la source de vérité runtime est
 * la révision active de cette table.
 *
 * Pattern identique aux révisions de prompt (ProfileExpertisePrompt) : création d'une
 * révision sans activation automatique, activation explicite, empreinte sha256 du JSON
 * canonique vérifiée à chaque création.
 */
final class SourcingConfigRegistry
{
    private static array $schemaReady = [];

    private const DEFAULT_SEED = __DIR__ . '/../../contracts/expertise-sourcing.v1.example.json';

    public function __construct(
        private readonly Connection $connection,
        private readonly string $seedFile = self::DEFAULT_SEED,
    ) {
    }

    private function ensureSchema(): void
    {
        $key = spl_object_id($this->connection);
        if (isset(self::$schemaReady[$key])) {
            return;
        }
        $this->connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS expertise_sourcing_config_revision (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_version TEXT NOT NULL,
                content_json TEXT NOT NULL,
                content_sha256 TEXT NOT NULL,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL
            )
            SQL);
        $this->connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS expertise_sourcing_config_active (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                revision_id INTEGER NOT NULL REFERENCES expertise_sourcing_config_revision(id)
            )
            SQL);
        self::$schemaReady[$key] = true;
    }

    /** @return array{id:int,config_version:string,content:array,content_json:string,content_sha256:string,note:string,created_at:string}|null */
    public function active(): ?array
    {
        $this->ensureSchema();
        $row = $this->connection->fetchAssociative(
            'SELECT r.* FROM expertise_sourcing_config_revision r '
            . 'JOIN expertise_sourcing_config_active a ON a.revision_id = r.id WHERE a.id = 1'
        );
        if ($row === false) {
            return null;
        }

        return $this->hydrate($row);
    }

    /** @return list<array{id:int,config_version:string,content:array,content_json:string,content_sha256:string,note:string,created_at:string,is_active:bool}> */
    public function history(): array
    {
        $this->ensureSchema();
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.*, CASE WHEN a.revision_id = r.id THEN 1 ELSE 0 END AS is_active '
            . 'FROM expertise_sourcing_config_revision r '
            . 'LEFT JOIN expertise_sourcing_config_active a ON a.id = 1 '
            . 'ORDER BY r.id DESC'
        );

        return array_map(fn (array $row) => $this->hydrate($row), $rows);
    }

    /**
     * Crée une révision à partir d'un JSON brut. Validation stricte (schéma) +
     * vérification de l'empreinte sha256. La révision créée n'est PAS activée.
     *
     * @throws \InvalidArgumentException si le JSON est invalide
     */
    public function create(string $json, string $note = ''): int
    {
        $this->ensureSchema();
        if (strlen($json) > 262144) {
            throw new \InvalidArgumentException('Configuration trop volumineuse (262144 octets max).');
        }
        try {
            $config = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('JSON invalide : ' . $e->getMessage());
        }
        if (!is_array($config)) {
            throw new \InvalidArgumentException('La configuration doit être un objet JSON.');
        }
        $errors = SourcingConfigValidator::validate($config);
        if ($errors !== []) {
            throw new \InvalidArgumentException('Configuration invalide : ' . implode(' | ', array_slice($errors, 0, 5)));
        }

        return $this->persist($config, $note);
    }

    /**
     * Crée une révision en remplaçant uniquement source_policy.whitelist / blacklist
     * par des listes simples (tableaux édités in-place dans l'UI). L'empreinte sha256
     * est recalculée côté serveur (crypto.subtle indisponible en HTTP) puis la config
     * complète est validée strictement. La révision créée n'est PAS activée.
     *
     * @param list<array<string,mixed>> $whitelist
     * @param list<array<string,mixed>> $blacklist
     *
     * @throws \InvalidArgumentException si la config fusionnée est invalide
     */
    public function createFromLists(string $baseJson, array $whitelist, array $blacklist, string $note = ''): int
    {
        $this->ensureSchema();
        try {
            $config = json_decode($baseJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('JSON de base invalide : ' . $e->getMessage());
        }
        if (!is_array($config) || !isset($config['source_policy']) || !is_array($config['source_policy'])) {
            throw new \InvalidArgumentException('Le JSON de base doit contenir un objet source_policy.');
        }
        $config['source_policy']['whitelist'] = array_values($whitelist);
        $config['source_policy']['blacklist'] = array_values($blacklist);
        $config['fingerprint'] = [
            'algorithm' => 'sha256-canonical-json',
            'sha256' => SourcingConfigValidator::canonicalSha256($config),
        ];
        $errors = SourcingConfigValidator::validate($config);
        if ($errors !== []) {
            throw new \InvalidArgumentException('Configuration invalide : ' . implode(' | ', array_slice($errors, 0, 5)));
        }

        return $this->persist($config, $note);
    }

    /** @param array<string,mixed> $config */
    private function persist(array $config, string $note): int
    {
        $sha = (string) $config['fingerprint']['sha256'];
        $this->connection->insert('expertise_sourcing_config_revision', [
            'config_version' => (string) $config['config_version'],
            'content_json' => (string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            'content_sha256' => $sha,
            'note' => mb_substr($note, 0, 500),
            'created_at' => gmdate('c'),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /** Active une révision existante (activation explicite, jamais automatique). */
    public function activate(int $id): void
    {
        $this->ensureSchema();
        $this->connection->transactional(function () use ($id): void {
            // Verrou d'écriture SQLite avant lecture, comme ProfileExpertisePrompt.
            $this->connection->executeStatement('UPDATE expertise_sourcing_config_active SET revision_id = revision_id WHERE id = 1');
            $exists = $this->connection->fetchOne('SELECT 1 FROM expertise_sourcing_config_revision WHERE id = ?', [$id]);
            if ($exists === false) {
                throw new \InvalidArgumentException('Révision inconnue');
            }
            $this->connection->executeStatement(
                'INSERT INTO expertise_sourcing_config_active(id, revision_id) VALUES (1, ?) '
                . 'ON CONFLICT(id) DO UPDATE SET revision_id = excluded.revision_id',
                [$id]
            );
        });
    }

    /**
     * Initialise le registre depuis le seed du dépôt si aucune révision n'existe.
     * Idempotent et protégé contre la concurrence (verrou SQLite).
     */
    public function initialize(): int
    {
        $this->ensureSchema();

        return $this->connection->transactional(function (): int {
            $this->connection->executeStatement('UPDATE expertise_sourcing_config_active SET revision_id = revision_id WHERE id = 1');
            $active = $this->active();
            if ($active !== null) {
                return $active['id'];
            }
            if ($this->history() !== []) {
                throw new \LogicException('Historique existant sans révision active');
            }
            if (!is_file($this->seedFile)) {
                throw new \LogicException('Seed introuvable : ' . $this->seedFile);
            }
            $id = $this->create((string) file_get_contents($this->seedFile), 'Seed initial (contrat ezstudio.expertise.sourcing.v1)');
            $this->activate($id);

            return $id;
        });
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): array
    {
        $content = json_decode((string) $row['content_json'], true);

        return [
            'id' => (int) $row['id'],
            'config_version' => (string) $row['config_version'],
            'content' => is_array($content) ? $content : [],
            'content_json' => (string) $row['content_json'],
            'content_sha256' => (string) $row['content_sha256'],
            'note' => (string) ($row['note'] ?? ''),
            'created_at' => (string) $row['created_at'],
            'is_active' => (bool) ($row['is_active'] ?? false),
        ];
    }
}
