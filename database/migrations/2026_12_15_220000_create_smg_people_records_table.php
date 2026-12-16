<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smg_people_records', function (Blueprint $table) {
            $table->id();
            $table->string('smg_uid', 32)->unique();
            $table->string('name', 512);
            $table->string('kind', 32)->index();
            $table->string('source')->nullable();
            $table->integer('birth_year')->nullable();
            $table->integer('death_year')->nullable();
            $table->text('occupation')->nullable();
            $table->text('nationality')->nullable();
            $table->text('birth_place')->nullable();
            $table->text('description')->nullable();
            $table->text('aliases')->nullable();
            $table->json('record');
            $table->timestamps();

            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smg_people_records');
    }
};
