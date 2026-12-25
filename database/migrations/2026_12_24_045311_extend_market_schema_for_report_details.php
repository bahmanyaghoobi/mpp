<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add report provenance and supporting statistic dimensions.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('data_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('url')->nullable();
            $table->text('attribution')->nullable();
            $table->timestamps();
        });

        Schema::create('property_type_schemes', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('price_ranges', function (Blueprint $table) {
            $table->id();
            $table->char('currency', 3);
            $table->decimal('lower_bound', 20, 2);
            $table->decimal('upper_bound', 20, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('location_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('data_source_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source_label');
            $table->string('source_context')->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->string('relationship');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['source_label', 'valid_from']);
        });

        Schema::create('report_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->constrained()->restrictOnDelete();
            $table->foreignId('data_source_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('source_page');
            $table->string('section_type');
            $table->string('heading')->nullable();
            $table->longText('content');
            $table->timestamps();

            $table->index(['report_id', 'source_page']);
        });

        Schema::table('reports', function (Blueprint $table) {
            $table->string('storage_disk')->nullable();
            $table->text('storage_path')->nullable();
        });

        Schema::table('property_types', function (Blueprint $table) {
            $table->foreignId('property_type_scheme_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::table('market_statistics', function (Blueprint $table) {
            $table->foreignId('data_source_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('price_range_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source_data_source_label')->nullable();
            $table->string('source_price_range_label')->nullable();
            $table->unsignedSmallInteger('term_months')->nullable();
            $table->string('source_term_label')->nullable();
            $table->string('seasonal_adjustment')->nullable();
        });

    }

    /**
     * Remove report provenance and supporting statistic dimensions.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('market_statistics', function (Blueprint $table) {
            $table->dropConstrainedForeignId('data_source_id');
            $table->dropConstrainedForeignId('price_range_id');
            $table->dropColumn([
                'source_data_source_label',
                'source_price_range_label',
                'term_months',
                'source_term_label',
                'seasonal_adjustment',
            ]);
        });

        Schema::table('property_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('property_type_scheme_id');
        });

        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn(['storage_disk', 'storage_path']);
        });

        Schema::dropIfExists('report_sections');
        Schema::dropIfExists('location_mappings');
        Schema::dropIfExists('price_ranges');
        Schema::dropIfExists('property_type_schemes');
        Schema::dropIfExists('data_sources');
    }
};
