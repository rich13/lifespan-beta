<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An echo is a computed meeting of existing spans. This table only
     * stores the identity and the short id used in /echoes/{echo-id}.
     */
    public function up(): void
    {
        Schema::create('echoes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('short_id', 8)->unique();
            $table->string('identity_key')->unique();
            $table->foreignUuid('now_span_id')->constrained('spans')->cascadeOnDelete();
            $table->foreignUuid('then_span_id')->constrained('spans')->cascadeOnDelete();
            $table->foreignUuid('event_span_id')->nullable()->constrained('spans')->cascadeOnDelete();
            $table->foreignUuid('via_span_id')->nullable()->constrained('spans')->cascadeOnDelete();
            $table->foreignUuid('connection_id')->nullable()->constrained('connections')->cascadeOnDelete();
            $table->string('relation');
            $table->string('edge');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('echoes');
    }
};
