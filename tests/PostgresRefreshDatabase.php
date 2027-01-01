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
            $this->snapshotReferenceTablesIfNeeded();
            $this->cleanTestTablesBeforeTest();
            $this->restoreReferenceTables();
            RefreshDatabaseState::$lastCleanedClass = $currentTestClass;
            RefreshDatabaseState::$classSeeded = false; // Reset seeding flag for new class
        }

        $this->afterRefreshingDatabase();
    }

    /**
     * Truncate fixture tables once per test class.
     * Snapshot tables and the live reference tables are kept for restore.
     *
     * @return void
     */
    protected function cleanTestTablesBeforeTest()
    {
        \Log::debug('Cleaning tables for test isolation');

        $skipTruncate = [
            'migrations',
            'connection_types',
            'span_types',
            'connection_types_test_snapshot',
            'span_types_test_snapshot',
        ];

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
        // Reference tables are restored from the migration snapshot after this truncate.
        \DB::statement('SET session_replication_role = replica');
        \DB::statement('TRUNCATE TABLE '.implode(', ', $names).' RESTART IDENTITY');
        \DB::statement('SET session_replication_role = DEFAULT');
    }

    /**
     * Capture the migration catalogue once per process, before any test mutates it.
     */
    protected function snapshotReferenceTablesIfNeeded(): void
    {
        $snapshotReady = RefreshDatabaseState::$referenceSnapshotReady
            && \Schema::hasTable('connection_types_test_snapshot')
            && \Schema::hasTable('span_types_test_snapshot');

        if ($snapshotReady) {
            return;
        }

        \DB::statement('DROP TABLE IF EXISTS connection_types_test_snapshot');
        \DB::statement('CREATE TABLE connection_types_test_snapshot AS TABLE connection_types');
        \DB::statement('DROP TABLE IF EXISTS span_types_test_snapshot');
        \DB::statement('CREATE TABLE span_types_test_snapshot AS TABLE span_types');

        RefreshDatabaseState::$referenceSnapshotReady = true;
    }

    /**
     * Put span types and connection types back to the post-migration catalogue.
     * Tests may updateOrCreate these rows; they must not leak into later classes.
     */
    protected function restoreReferenceTables(): void
    {
        // DELETE rather than TRUNCATE: Postgres refuses to truncate a table that
        // another table still references, even when the referencing table is empty.
        \DB::statement('DELETE FROM connection_types');
        \DB::statement('DELETE FROM span_types');
        \DB::statement('INSERT INTO connection_types SELECT * FROM connection_types_test_snapshot');
        \DB::statement('INSERT INTO span_types SELECT * FROM span_types_test_snapshot');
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

    /**
     * Whether the post-migration span type and connection type catalogue has been snapshotted.
     *
     * @var bool
     */
    public static $referenceSnapshotReady = false;
} 