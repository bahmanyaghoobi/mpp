<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create report and market statistic tables.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->string('publisher');
            $table->date('reporting_month');
            $table->date('published_at')->nullable();
            $table->text('source_url');
            $table->char('content_sha256', 64)->nullable();
            $table->string('import_status')->default('pending');
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->index(['publisher', 'reporting_month']);
        });

        Schema::create('market_statistics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('property_type_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('metric_definition_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('source_page');
            $table->string('source_table');
            $table->string('source_location_label');
            $table->string('source_property_type_label')->nullable();
            $table->string('source_metric_label');
            $table->string('population_scope')->nullable();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('period_type');
            $table->decimal('value', 20, 4)->nullable();
            $table->string('value_status')->default('reported');
            $table->timestamps();

            $table->index(['location_id', 'property_type_id', 'metric_definition_id', 'period_start'], 'market_statistics_lookup');
            $table->index(['report_id', 'source_page']);
        });
    }

    /**
     * Remove report and market statistic tables.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('market_statistics');
        Schema::dropIfExists('reports');
    }
};
