<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase as LaravelRefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Tests\Support\RefreshDatabase;
use Tests\Support\TestDatabaseSafety;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $traits = $this->traitsUsedByTest;

        if (isset($traits[DatabaseMigrations::class]) || isset($traits[DatabaseTruncation::class])
            || (isset($traits[LaravelRefreshDatabase::class]) && !isset($traits[RefreshDatabase::class]))) {
            throw new RuntimeException('Use Tests\\Support\\RefreshDatabase for database test preparation.');
        }

        $database = $app->make('db');
        $connections = isset($traits[RefreshDatabase::class]) ? $this->connectionsToTransact() : [];

        foreach (array_unique([$database->getDefaultConnection(), ...$connections]) as $name) {
            TestDatabaseSafety::verifyConnection($app, $name);
        }

        return $app;
    }
}
