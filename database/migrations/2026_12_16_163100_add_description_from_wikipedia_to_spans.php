<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spans', function (Blueprint $table) {
            $table->boolean('description_from_wikipedia')->default(false);
        });

        Schema::table('span_versions', function (Blueprint $table) {
            $table->boolean('description_from_wikipedia')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('spans', function (Blueprint $table) {
            $table->dropColumn('description_from_wikipedia');
        });

        Schema::table('span_versions', function (Blueprint $table) {
            $table->dropColumn('description_from_wikipedia');
        });
    }
};
