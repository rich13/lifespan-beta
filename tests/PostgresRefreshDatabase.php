<?php

namespace Tests;

trait PostgresRefreshDatabase
{
    /**
     * Truncate fixture tables when the test class changes.
     *
     * Schema is prepared by scripts/run-pest.sh, which runs migrate:fresh on each
     * database before Pest starts. Migrating again from here follows Telescope onto
     * the pgsql connection while the drop ran on the testing connection.
     *
     * @return void
     */
    public function refreshDatabase()
    {
        $this->beforeRefreshingDatabase();

        \DB::disconnect();
        config(['database.default' => 'testing']);

        // Get the current test class name
        $currentTestClass = get_class($this);

        // Check if this test requires per-test isolation (opt-in via property)
        $requiresPerTestIsolation = property_exists($this, 'requiresPerTestIsolation') 
            && $this->requiresPerTestIsolation === true;

        // Only clean tables if:
        // 1. This is a new test class (different from last cleaned), OR
        // 2. The test explicitly requires per-test isolation
        $shouldClean = RefreshDatabaseState::$lastCleanedClass !== $currentTestClass 
            || $requiresPerTestIsolation;

        if ($shouldClean) {
            // We use a clean isolation approach instead of transactions for Postgres
            // This is more reliable than transactions which can cause issues with
            // certain operations in PostgreSQL
            $this->cleanTestTablesBeforeTest();
            RefreshDatabaseState::$lastCleanedClass = $currentTestClass;
            RefreshDatabaseState::$classSeeded = false; // Reset seeding flag for new class
        }

        $this->afterRefreshingDatabase();
    }

    /**
     * Truncate fixture tables once per test class.
     * Reference data from migrations is left in place.
     *
     * @return void
     */
    protected function cleanTestTablesBeforeTest()
    {
        \Log::debug('Cleaning tables for test isolation');

        $skipTruncate = ['migrations', 'connection_types', 'span_types'];

        $tables = \DB::select("SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = 'public'");

        $names = [];
        foreach ($tables as $table) {
            if (in_array($table->tablename, $skipTruncate, true)) {
                continue;
            }
            $names[] = '"'.str_replace('"', '""', $table->tablename).'"';
        }

        if ($names === []) {
            return;
        }

        // One statement, with triggers off so foreign keys between the truncated tables do not block it.
        // Reference tables (span types, connection types) stay, so the migrations' catalogue is kept.
        \DB::statement('SET session_replication_role = replica');
        \DB::statement('TRUNCATE TABLE '.implode(', ', $names).' RESTART IDENTITY');
        \DB::statement('SET session_replication_role = DEFAULT');
    }

    /**
     * Perform any work that should take place before the database has started refreshing.
     *
     * @return void
     */
    protected function beforeRefreshingDatabase()
    {
        // Add any setup logic here
    }

    /**
     * Perform any work that should take place once the database has finished refreshing.
     *
     * @return void
     */
    protected function afterRefreshingDatabase()
    {
        // Add any cleanup logic here
    }
}

/**
 * State class to track whether migrations have been run and which test class was last cleaned.
 */
class RefreshDatabaseState
{
    /**
     * The name of the test class that last had its tables cleaned.
     * Used to determine if we need to clean again for a new test class.
     *
     * @var string|null
     */
    public static $lastCleanedClass = null;

    /**
     * Indicates if the current test class has been seeded.
     *
     * @var bool
     */
    public static $classSeeded = false;
} 