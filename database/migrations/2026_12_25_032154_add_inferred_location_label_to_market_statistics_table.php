<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the estimated district without changing the published source label.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('market_statistics', function (Blueprint $table) {
            $table->string('inferred_location_label')->nullable();
        });
    }

    /**
     * Remove the inferred district field.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('market_statistics', function (Blueprint $table) {
            $table->dropColumn('inferred_location_label');
        });
    }
};
