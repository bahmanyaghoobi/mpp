<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketStatisticsSchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Preserve separate report versions and unresolved source classifications.
     *
     * @return void
     */
    public function test_statistics_preserve_report_versions_and_source_scope(): void
    {
        $originalReport = DB::table('reports')->insertGetId([
            'publisher' => 'Example Board',
            'reporting_month' => '2025-11-01',
            'source_url' => 'https://example.test/2025-11.pdf',
        ]);
        $laterReport = DB::table('reports')->insertGetId([
            'publisher' => 'Example Board',
            'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/2026-11.pdf',
        ]);
        $metric = DB::table('metric_definitions')->insertGetId([
            'code' => 'sales',
            'name' => 'Sales',
            'unit' => 'count',
        ]);
        $source = [
            'metric_definition_id' => $metric,
            'source_page' => 1,
            'source_table' => 'Market summary',
            'source_location_label' => 'Historical district',
            'source_property_type_label' => 'Single-family dwellings',
            'source_metric_label' => 'Sales',
            'population_scope' => 'Single-family dwellings',
            'period_start' => '2025-11-01',
            'period_end' => '2025-11-30',
            'period_type' => 'monthly',
        ];

        DB::table('market_statistics')->insert([
            $source + ['report_id' => $originalReport, 'value' => 100],
            $source + ['report_id' => $laterReport, 'value' => 95],
        ]);

        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $originalReport,
            'location_id' => null,
            'property_type_id' => null,
            'population_scope' => 'Single-family dwellings',
            'value' => 100,
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $laterReport,
            'source_location_label' => 'Historical district',
            'value' => 95,
        ]);
    }

    /**
     * Prevent a report from being deleted while its statistics remain.
     *
     * @return void
     */
    public function test_report_with_statistics_cannot_be_deleted(): void
    {
        $report = DB::table('reports')->insertGetId([
            'publisher' => 'Example Board',
            'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
        ]);

        DB::table('market_statistics')->insert([
            'report_id' => $report,
            'source_page' => 1,
            'source_table' => 'Market summary',
            'source_location_label' => 'Example area',
            'source_metric_label' => 'Sales',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'period_type' => 'monthly',
            'value' => null,
            'value_status' => 'unavailable',
        ]);

        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $report,
            'value' => null,
            'value_status' => 'unavailable',
        ]);

        $this->expectException(QueryException::class);
        DB::table('reports')->where('id', $report)->delete();
    }
}
