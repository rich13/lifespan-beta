<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The span_connections materialised view is no longer read by the app.
     * Refreshing it after every connection insert, update, or delete made
     * collection removal slow enough for the browser request to fail.
     */
    public function up(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS connection_sync_trigger ON connections');
        DB::statement('DROP FUNCTION IF EXISTS sync_span_connections()');
    }

    public function down(): void
    {
        DB::statement('
            CREATE OR REPLACE FUNCTION sync_span_connections() RETURNS TRIGGER AS $$
            BEGIN
                REFRESH MATERIALIZED VIEW CONCURRENTLY span_connections;
                RETURN COALESCE(NEW, OLD);
            END;
            $$ LANGUAGE plpgsql;
        ');

        DB::statement('
            CREATE TRIGGER connection_sync_trigger
            AFTER INSERT OR UPDATE OR DELETE ON connections
            FOR EACH ROW
            EXECUTE FUNCTION sync_span_connections();
        ');
    }
};
