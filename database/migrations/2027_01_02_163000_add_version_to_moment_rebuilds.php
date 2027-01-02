<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rebuilds record a version so deploy can refresh stored moments
     * when the kinds of events we keep have changed.
     */
    public function up(): void
    {
        Schema::table('moment_rebuilds', function (Blueprint $table) {
            $table->unsignedSmallInteger('version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('moment_rebuilds', function (Blueprint $table) {
            $table->dropColumn('version');
        });
    }
};
