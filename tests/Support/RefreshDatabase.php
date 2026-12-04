<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabase as LaravelRefreshDatabase;

trait RefreshDatabase
{
    use LaravelRefreshDatabase {
        restoreInMemoryDatabase as private restoreLaravelInMemoryDatabase;
    }

    protected function restoreInMemoryDatabase()
    {
        $this->restoreLaravelInMemoryDatabase();

        foreach ($this->connectionsToTransact() as $name) {
            TestDatabaseSafety::verifyConnection($this->app, $name);
        }
    }

    protected function migrateDatabases()
    {
        // Laravel can reuse the migrated in-memory PDO between tests. Its first
        // preparation only needs to apply migrations to an empty database.
        $options = $this->migrateFreshUsing();
        unset($options['--drop-views'], $options['--drop-types']);

        $this->artisan('migrate', $options)->assertSuccessful();
    }
}
