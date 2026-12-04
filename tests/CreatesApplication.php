<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tests\Support\TestDatabaseSafety;

// Laravel's parallel runner discovers this trait before its process-level
// database setup and teardown callbacks.
trait CreatesApplication
{
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        TestDatabaseSafety::verifyConnection($app);

        return $app;
    }
}
