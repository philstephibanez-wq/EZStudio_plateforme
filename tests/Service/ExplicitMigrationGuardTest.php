<?php

declare(strict_types=1);

namespace App\Tests\Service;

use PHPUnit\Framework\TestCase;

/**
 * Fail-closed guard: LAB migrations must declare every SQL statement
 * explicitly via addSql() and must never mutate the Schema object.
 * (Replaces the former runtime guard on the @internal SchemaDiffProvider.)
 */
final class ExplicitMigrationGuardTest extends TestCase
{
    private const MUTATION_PATTERN = '/->(create|drop|rename|change)\w*(Table|Column|Index|ForeignKey|UniqueConstraint|PrimaryKey|Sequence)\s*\(/';

    public function testAllLabMigrationsUseExplicitSqlOnly(): void
    {
        $dir = dirname(__DIR__, 2) . '/apps/ezs_lab/migrations';
        $files = glob($dir . '/Version*.php');
        self::assertNotEmpty($files, 'no LAB migrations found');

        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression(
                self::MUTATION_PATTERN,
                $code,
                basename($file) . ' must not mutate the Schema object (use addSql() only)',
            );
            self::assertStringContainsString(
                'addSql(',
                $code,
                basename($file) . ' must declare its SQL explicitly via addSql()',
            );
        }
    }
}
