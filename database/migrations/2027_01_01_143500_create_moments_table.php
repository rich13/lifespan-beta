<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A moment is a dated sound from one life. Echoes are matches between
     * moments and another person's age, computed when someone listens.
     */
    public function up(): void
    {
        Schema::create('moments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('fingerprint', 40)->unique();
            $table->foreignUuid('subject_id')->constrained('spans')->cascadeOnDelete();
            $table->string('relation');
            $table->string('edge');
            $table->foreignUuid('event_span_id')->nullable()->constrained('spans')->cascadeOnDelete();
            $table->foreignUuid('other_span_id')->nullable()->constrained('spans')->cascadeOnDelete();
            $table->foreignUuid('phrase_span_id')->nullable()->constrained('spans')->cascadeOnDelete();
            $table->foreignUuid('via_span_id')->nullable()->constrained('spans')->cascadeOnDelete();
            $table->foreignUuid('connection_id')->nullable()->constrained('connections')->cascadeOnDelete();
            $table->foreignUuid('connection_span_id')->nullable()->constrained('spans')->cascadeOnDelete();
            $table->date('d_min');
            $table->date('d_max');
            $table->integer('age_days')->nullable();
            $table->integer('age_margin')->nullable();
            $table->boolean('is_public')->default(false);
            $table->boolean('is_first')->default(false);
            $table->timestamps();

            $table->index(['subject_id', 'd_min']);
            $table->index(['is_public', 'event_span_id']);
            $table->index(['is_public', 'via_span_id']);
            $table->index(['is_public', 'subject_id']);
        });

        Schema::create('moment_rebuilds', function (Blueprint $table) {
            $table->foreignUuid('subject_id')->primary()->constrained('spans')->cascadeOnDelete();
            $table->timestamp('rebuilt_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moments');
        Schema::dropIfExists('moment_rebuilds');
    }
};
