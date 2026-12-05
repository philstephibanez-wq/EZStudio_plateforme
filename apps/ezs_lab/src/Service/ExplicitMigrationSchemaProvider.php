<?php

declare(strict_types=1);
namespace EZSLab\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Provider\SchemaProvider;

/**
 * LAB migrations must declare every SQL statement explicitly (addSql()).
 *
 * The fail-closed guard against Schema mutation lives in the test suite
 * (tests/Service/ExplicitMigrationGuardTest.php): doctrine/migrations marks
 * SchemaDiffProvider as @internal since 3.10, so this provider only
 * implements the public SchemaProvider interface.
 */
final class ExplicitMigrationSchemaProvider implements SchemaProvider
{
    public function __construct(private readonly Connection $connection) {}

    public function createSchema(): Schema
    {
        return $this->connection->createSchemaManager()->introspectSchema();
    }
}
