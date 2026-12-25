<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportDetailsSchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Retrieve all supported columns for one property type and location.
     *
     * @return void
     */
    public function test_a_market_row_can_be_reconstructed_from_individual_metrics(): void
    {
        $report = DB::table('reports')->insertGetId([
            'publisher' => 'Example Board',
            'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local',
            'storage_path' => 'reports/example.pdf',
        ]);
        $location = DB::table('locations')->insertGetId([
            'code' => 'example-town',
            'name' => 'Example Town',
            'type' => 'municipality',
        ]);
        $propertyType = DB::table('property_types')->insertGetId([
            'code' => 'detached',
            'name' => 'Detached',
        ]);
        $values = [
            'sales' => 10,
            'dollar_volume' => 12500000,
            'average_price' => 1250000,
            'median_price' => 1200000,
            'new_listings' => 20,
            'active_listings' => 40,
            'sale_to_list_price' => 97,
            'average_ldom' => 25,
        ];

        foreach ($values as $code => $value) {
            $metric = DB::table('metric_definitions')->insertGetId([
                'code' => $code,
                'name' => $code,
                'unit' => 'example',
            ]);
            DB::table('market_statistics')->insert([
                'report_id' => $report,
                'location_id' => $location,
                'property_type_id' => $propertyType,
                'metric_definition_id' => $metric,
                'source_page' => 7,
                'source_table' => 'Detached',
                'source_location_label' => 'Example Town',
                'source_property_type_label' => 'Detached',
                'source_metric_label' => $code,
                'period_start' => '2026-11-01',
                'period_end' => '2026-11-30',
                'period_type' => 'monthly',
                'value' => $value,
            ]);
        }

        $actual = DB::table('market_statistics')
            ->join('metric_definitions', 'metric_definitions.id', '=', 'market_statistics.metric_definition_id')
            ->where('market_statistics.report_id', $report)
            ->where('market_statistics.location_id', $location)
            ->where('market_statistics.property_type_id', $propertyType)
            ->pluck('market_statistics.value', 'metric_definitions.code')
            ->all();

        $this->assertEquals($values, $actual);
        $this->assertDatabaseHas('reports', [
            'id' => $report,
            'storage_disk' => 'local',
            'storage_path' => 'reports/example.pdf',
        ]);
    }

    /**
     * Preserve report dimensions, source attribution, and report sections.
     *
     * @return void
     */
    public function test_statistics_and_sections_preserve_report_details(): void
    {
        $report = DB::table('reports')->insertGetId([
            'publisher' => 'Example Board',
            'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
        ]);
        $source = DB::table('data_sources')->insertGetId(['name' => 'Example Agency']);
        $range = DB::table('price_ranges')->insertGetId([
            'currency' => 'CAD',
            'lower_bound' => 1000000,
            'upper_bound' => null,
        ]);
        $section = DB::table('report_sections')->insertGetId([
            'report_id' => $report,
            'data_source_id' => $source,
            'source_page' => 2,
            'section_type' => 'note',
            'content' => 'Example source note.',
        ]);
        $statistic = DB::table('market_statistics')->insertGetId([
            'report_id' => $report,
            'data_source_id' => $source,
            'price_range_id' => $range,
            'source_page' => 2,
            'source_table' => 'Sales by price range',
            'source_location_label' => 'Example area',
            'source_metric_label' => 'Sales',
            'source_data_source_label' => 'Example Agency',
            'source_price_range_label' => '$1,000,000+',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'period_type' => 'monthly',
            'value' => 10,
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'id' => $statistic,
            'report_id' => $report,
            'data_source_id' => $source,
            'price_range_id' => $range,
            'source_price_range_label' => '$1,000,000+',
        ]);
        $this->assertDatabaseHas('price_ranges', ['id' => $range, 'upper_bound' => null]);
        $this->assertDatabaseHas('report_sections', [
            'id' => $section,
            'report_id' => $report,
            'data_source_id' => $source,
        ]);
    }

    /**
     * Keep statistics with different mortgage terms independently queryable.
     *
     * @return void
     */
    public function test_mortgage_terms_are_distinct(): void
    {
        $report = DB::table('reports')->insertGetId([
            'publisher' => 'Example Board',
            'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
        ]);
        $metric = DB::table('metric_definitions')->insertGetId([
            'code' => 'mortgage_rate',
            'name' => 'Mortgage rate',
            'unit' => 'percent',
        ]);
        $base = [
            'report_id' => $report,
            'metric_definition_id' => $metric,
            'source_page' => 1,
            'source_table' => 'Mortgage rates',
            'source_location_label' => 'Canada',
            'source_metric_label' => 'Mortgage rate',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'period_type' => 'monthly',
        ];
        DB::table('market_statistics')->insert([
            $base + ['term_months' => 12, 'source_term_label' => '1 Year', 'value' => 5.25],
            $base + ['term_months' => 60, 'source_term_label' => '5 Year', 'value' => 6.25],
        ]);

        $rates = DB::table('market_statistics')
            ->where('report_id', $report)
            ->where('metric_definition_id', $metric)
            ->pluck('value', 'term_months')
            ->all();

        $this->assertEquals([12 => 5.25, 60 => 6.25], $rates);
    }

    /**
     * Keep historical location mappings and classification schemes distinct.
     *
     * @return void
     */
    public function test_historical_mappings_and_property_schemes_remain_distinct(): void
    {
        $oldLocation = DB::table('locations')->insertGetId([
            'code' => 'old-area',
            'name' => 'Old Area',
            'type' => 'district',
        ]);
        $newLocation = DB::table('locations')->insertGetId([
            'code' => 'current-area',
            'name' => 'Current Area',
            'type' => 'municipality',
        ]);
        DB::table('location_mappings')->insert([
            [
                'location_id' => $oldLocation,
                'source_label' => 'Area A',
                'valid_from' => '2000-01-01',
                'valid_until' => '2009-12-31',
                'relationship' => 'equivalent',
            ],
            [
                'location_id' => $newLocation,
                'source_label' => 'Area A',
                'valid_from' => '2010-01-01',
                'valid_until' => null,
                'relationship' => 'equivalent',
            ],
        ]);
        $scheme = DB::table('property_type_schemes')->insertGetId([
            'code' => 'example-hpi',
            'name' => 'Example HPI',
        ]);
        $propertyType = DB::table('property_types')->insertGetId([
            'code' => 'example-hpi-attached',
            'name' => 'Attached',
            'property_type_scheme_id' => $scheme,
        ]);

        $this->assertDatabaseHas('location_mappings', [
            'location_id' => $oldLocation,
            'source_label' => 'Area A',
            'valid_until' => '2009-12-31',
        ]);
        $this->assertDatabaseHas('location_mappings', [
            'location_id' => $newLocation,
            'source_label' => 'Area A',
            'valid_from' => '2010-01-01',
        ]);
        $this->assertDatabaseHas('property_types', [
            'id' => $propertyType,
            'property_type_scheme_id' => $scheme,
        ]);
    }
}
