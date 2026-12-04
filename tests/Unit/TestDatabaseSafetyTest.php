<?php

namespace Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabaseSafety;

class TestDatabaseSafetyTest extends TestCase
{
    #[DataProvider('unsafeTargets')]
    public function test_unsafe_targets_are_rejected_before_opening_pdo(array $config, bool $testing, bool $cached): void
    {
        $connection = new Connection(
            fn () => self::fail('Unsafe target was opened.'),
            $config['database'],
            '',
            $config,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsafe test database');
        TestDatabaseSafety::verify($connection, $testing, $cached);
    }

    public static function unsafeTargets(): array
    {
        $memory = ['driver' => 'sqlite', 'database' => ':memory:'];

        return [
            'local development' => [['driver' => 'mysql', 'database' => 'heroescims_rev6_test'], true, false],
            'external test-looking name' => [['driver' => 'mysql', 'database' => 'disposable_test', 'host' => 'db.example.test'], true, false],
            'production environment' => [$memory, false, false],
            'cached configuration' => [$memory, true, true],
            'sqlite disk file' => [['driver' => 'sqlite', 'database' => 'database.sqlite'], true, false],
            'connection URL' => [$memory + ['url' => 'sqlite:///other.sqlite'], true, false],
            'split connection' => [$memory + ['write' => ['database' => 'other.sqlite']], true, false],
        ];
    }

    public function test_verified_memory_pdo_is_allowed_and_unexpected_attached_schema_is_rejected(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $connection = new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);
        TestDatabaseSafety::verify($connection, true, false);

        $pdo->exec("ATTACH DATABASE ':memory:' AS unexpected");

        $this->expectException(RuntimeException::class);
        TestDatabaseSafety::verify($connection, true, false);
    }
}
