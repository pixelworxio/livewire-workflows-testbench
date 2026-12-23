<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseDriverTest extends TestCase
{
    /**
     * CI sets EXPECTED_DB_DRIVER, so a MySQL or PostgreSQL job cannot fall back to SQLite unnoticed.
     */
    public function test_the_suite_runs_on_the_expected_database(): void
    {
        $connection = DB::connection();

        fwrite(STDERR, sprintf("\nDatabase driver: %s %s\n", $connection->getDriverName(), $connection->getServerVersion()));

        $this->assertSame(env('EXPECTED_DB_DRIVER', 'sqlite'), $connection->getDriverName());
    }
}
