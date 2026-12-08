<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('spare_part_categories')) {
            Schema::create('spare_part_categories', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150)->nullable();
                $table->string('name_fr', 150)->nullable();
                $table->string('name_en', 150)->nullable();
                $table->string('name_es', 150)->nullable();
                $table->string('code', 40)->nullable()->unique();
                $table->string('icon', 80)->nullable()->default('mdi-cog-outline');
                $table->string('color', 32)->nullable()->default('#2563EB');
                $table->text('description')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('spare_part_categories');
    }
};
