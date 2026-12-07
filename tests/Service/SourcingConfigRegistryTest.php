<?php

namespace App\Tests\Service;

use Doctrine\DBAL\DriverManager;
use EZSLab\Service\SourcingConfigRegistry;
use EZSLab\Service\SourcingConfigValidator;
use PHPUnit\Framework\TestCase;

class SourcingConfigRegistryTest extends TestCase
{
    private const CONTRACTS = __DIR__ . '/../../apps/ezs_lab/contracts';

    private string $dbPath = '';

    protected function tearDown(): void
    {
        if ($this->dbPath !== '' && is_file($this->dbPath)) {
            unlink($this->dbPath);
        }
    }

    private function registry(): SourcingConfigRegistry
    {
        $this->dbPath = (string) tempnam(sys_get_temp_dir(), 'ezs_src_');
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->dbPath]);

        return new SourcingConfigRegistry($conn, self::CONTRACTS . '/expertise-sourcing.v1.example.json');
    }

    private function example(): array
    {
        return json_decode((string) file_get_contents(self::CONTRACTS . '/expertise-sourcing.v1.example.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testInitializeSeedsActiveRevisionFromContractExample(): void
    {
        $registry = $this->registry();
        $id = $registry->initialize();
        $this->assertSame(1, $id);
        // Idempotent
        $this->assertSame(1, $registry->initialize());

        $active = $registry->active();
        $this->assertNotNull($active);
        $this->assertSame(1, $active['id']);
        $this->assertSame($this->example()['fingerprint']['sha256'], $active['content_sha256']);
        $this->assertSame([], SourcingConfigValidator::validate($active['content']), 'La révision seed doit être valide.');
        $this->assertCount(1, $registry->history());
    }

    public function testCanonicalSha256MatchesPythonFingerprint(): void
    {
        // Cross-check: l'empreinte PHP doit être identique à celle calculée par le validateur Python.
        $example = $this->example();
        $this->assertSame($example['fingerprint']['sha256'], SourcingConfigValidator::canonicalSha256($example));
    }

    public function testCreateRejectsInvalidJsonAndFingerprintMismatch(): void
    {
        $registry = $this->registry();
        $registry->initialize();

        $this->expectException(\InvalidArgumentException::class);
        $registry->create('{"schema":');
    }

    public function testCreateRejectsFingerprintMismatch(): void
    {
        $registry = $this->registry();
        $registry->initialize();
        $config = $this->example();
        $config['fingerprint']['sha256'] = str_repeat('0', 64);

        $this->expectException(\InvalidArgumentException::class);
        $registry->create((string) json_encode($config));
    }

    public function testCreateDoesNotAutoActivateAndActivateIsExplicit(): void
    {
        $registry = $this->registry();
        $registry->initialize();

        $config = $this->example();
        $config['config_version'] = '1.0.1';
        $config['fingerprint']['sha256'] = SourcingConfigValidator::canonicalSha256($config);
        $id = $registry->create((string) json_encode($config), 'bump de test');

        $this->assertSame(2, $id);
        $this->assertSame(1, $registry->active()['id'], 'La création ne doit PAS activer la révision.');

        $registry->activate(2);
        $active = $registry->active();
        $this->assertSame(2, $active['id']);
        $this->assertSame('1.0.1', $active['config_version']);
        $this->assertSame('bump de test', $active['note']);
    }

    public function testCreateFromListsMergesAndRecomputesFingerprint(): void
    {
        $registry = $this->registry();
        $registry->initialize();
        $base = (string) file_get_contents(self::CONTRACTS . '/expertise-sourcing.v1.example.json');

        $wl = [
            ['domain' => 'musicbrainz.org', 'match' => 'exact', 'bonus' => 20, 'items' => '*'],
            ['domain' => 'qobuz.com', 'match' => 'exact', 'bonus' => 15, 'items' => ['2', '4']],
        ];
        $bl = [
            ['domain' => 'spam.example', 'match' => 'subdomains', 'mode' => 'exclude', 'items' => '*'],
        ];
        $id = $registry->createFromLists($base, $wl, $bl, 'test listes');

        $this->assertSame(2, $id);
        $this->assertSame(1, $registry->active()['id'], 'Pas d\'activation automatique.');
        $registry->activate($id);
        $active = $registry->active();
        $this->assertSame($wl, $active['content']['source_policy']['whitelist']);
        $this->assertSame($bl, $active['content']['source_policy']['blacklist']);
        // empreinte recalculée et cohérente
        $this->assertSame(
            SourcingConfigValidator::canonicalSha256($active['content']),
            $active['content_sha256']
        );
        $this->assertSame([], SourcingConfigValidator::validate($active['content']));
    }

    public function testCreateFromListsRejectsInvalidDomainAndPenalizeWithoutPenalty(): void
    {
        $registry = $this->registry();
        $registry->initialize();
        $base = (string) file_get_contents(self::CONTRACTS . '/expertise-sourcing.v1.example.json');

        try {
            $registry->createFromLists($base, [['domain' => 'bad_domain!', 'match' => 'exact', 'bonus' => 20, 'items' => '*']], []);
            $this->fail('Domaine invalide accepté.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('domain', $e->getMessage());
        }

        try {
            $registry->createFromLists($base, [], [['domain' => 'x.example', 'match' => 'exact', 'mode' => 'penalize', 'items' => '*']]);
            $this->fail('penalize sans penalty accepté.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('penalty', $e->getMessage());
        }
    }

    public function testValidatorAcceptsExampleAndRejectsEveryInvalidExample(): void
    {
        $this->assertSame([], SourcingConfigValidator::validate($this->example()));

        $invalid = glob(self::CONTRACTS . '/examples-invalid/expertise-sourcing.v1.*.json') ?: [];
        $this->assertGreaterThanOrEqual(8, count($invalid), 'Les exemples invalides doivent être présents.');
        foreach ($invalid as $file) {
            $config = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $this->assertNotSame([], SourcingConfigValidator::validate($config), basename($file) . ' doit être rejeté.');
        }
    }
}
