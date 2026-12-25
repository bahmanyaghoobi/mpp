<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create canonical market reference tables.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('type');
            $table->timestamps();
        });

        Schema::create('property_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('metric_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('unit');
            $table->text('description')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Remove canonical market reference tables.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('metric_definitions');
        Schema::dropIfExists('property_types');
        Schema::dropIfExists('locations');
    }
};
