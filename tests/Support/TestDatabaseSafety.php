<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use RuntimeException;

final class TestDatabaseSafety
{
    public static function verifyConnection(Application $app, ?string $name = null): void
    {
        $database = $app->make('db');
        $name ??= $database->getDefaultConnection();
        $config = $app['config']->get('database.connections.'.$name, []);

        if (!empty($config['url']) || isset($config['read']) || isset($config['write'])) {
            throw new RuntimeException('Unsafe test database: database URLs and split connections are unsupported.');
        }

        self::verify($database->connection($name), $app->environment('testing'), $app->configurationIsCached());
    }

    public static function verify(Connection $connection, bool $testing, bool $cachedConfig): void
    {
        $config = $connection->getConfig();

        if (!$testing || $cachedConfig
            || $connection->getDriverName() !== 'sqlite'
            || $connection->getDatabaseName() !== ':memory:'
            || !empty($config['url']) || isset($config['read']) || isset($config['write'])) {
            throw new RuntimeException('Unsafe test database: use uncached testing configuration with SQLite :memory:.');
        }

        $pdo = $connection->getPdo();
        $databases = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? $pdo->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC)
            : [];

        if (!in_array('main', array_column($databases, 'name'), true)
            || array_filter($databases, fn (array $database) => $database['file'] !== ''
                || !in_array($database['name'], ['main', 'temp'], true))) {
            throw new RuntimeException('Unsafe test database: the active PDO must be SQLite with only in-memory main and temporary schemas.');
        }
    }
}
