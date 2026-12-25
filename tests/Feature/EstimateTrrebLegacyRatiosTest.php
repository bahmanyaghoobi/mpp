<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EstimateTrrebLegacyRatiosTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Estimate only supported ratios, retaining the source and uncertainty.
     *
     * @return void
     */
    public function test_estimates_supported_ratio_without_inventing_missing_counts(): void
    {
        [$reportId, $sectionId] = $this->createReport();

        $this->artisan('market:estimate-trreb-legacy-ratios', ['--from' => '2006-01', '--to' => '2006-01'])
            ->expectsOutputToContain('Estimated 1 ratio(s); 2 remain unavailable')->assertSuccessful();
        $this->artisan('market:estimate-trreb-legacy-ratios', ['--from' => '2006-01', '--to' => '2006-01'])
            ->expectsOutputToContain('Estimated 0 ratio(s); 2 remain unavailable')->assertSuccessful();

        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'E01',
            'value' => 97, 'value_status' => 'estimated',
        ]);
        $section = DB::table('report_sections')->where('id', $sectionId)->sole();
        $content = json_decode($section->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $content['unavailable_cells']);
        $estimate = $content['tables'][0]['rows'][0]['estimated_cells'][0];
        $this->assertSame('(blank)', $estimate['source_text']);
        $this->assertSame([95.5, 97.83], $estimate['evidence']['rounding_range_percent']);
        $this->assertSame(96.67, $estimate['evidence']['unrounded_estimate']);
    }

    /**
     * Leave a ratio unavailable when property sales do not match district sales.
     *
     * @return void
     */
    public function test_does_not_estimate_when_property_sales_do_not_match_district(): void
    {
        [$reportId] = $this->createReport(11);

        $this->artisan('market:estimate-trreb-legacy-ratios', ['--from' => '2006-01', '--to' => '2006-01'])
            ->expectsOutputToContain('Estimated 0 ratio(s); 3 remain unavailable')->assertSuccessful();

        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'E01',
            'value' => null, 'value_status' => 'unavailable',
        ]);
    }

    /**
     * Mark an estimate for a synthetic property row as absent from the source.
     *
     * @return void
     */
    public function test_estimates_a_synthetic_row_without_claiming_a_printed_value(): void
    {
        [$reportId, $sectionId] = $this->createReport();
        $section = DB::table('report_sections')->where('id', $sectionId)->sole();
        $content = json_decode($section->content, true, 512, JSON_THROW_ON_ERROR);
        $content['tables'][0]['rows'][0]['synthetic_row'] = true;
        $content['tables'][0]['rows'][0]['source_page'] = 3;
        $content['unavailable_cells'][0]['page'] = 3;
        DB::table('report_sections')->where('id', $sectionId)->update(['content' => json_encode($content, JSON_THROW_ON_ERROR)]);
        DB::table('market_statistics')->where('report_id', $reportId)->update([
            'source_table' => 'legacy_single_family_properties_estimated', 'source_page' => 3,
        ]);

        $this->artisan('market:estimate-trreb-legacy-ratios', ['--from' => '2006-01', '--to' => '2006-01'])
            ->assertSuccessful();

        $section = DB::table('report_sections')->where('id', $sectionId)->sole();
        $content = json_decode($section->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('(row absent)', $content['tables'][0]['rows'][0]['estimated_cells'][0]['source_text']);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_table' => 'legacy_single_family_properties_estimated',
            'value' => 97, 'value_status' => 'estimated',
        ]);
    }

    /**
     * Roll back when section data disagrees with the stored statistic.
     *
     * @return void
     */
    public function test_rejects_an_inconsistent_statistic_without_changing_the_section(): void
    {
        [$reportId, $sectionId] = $this->createReport();
        DB::table('market_statistics')->where('report_id', $reportId)->update(['value' => 90, 'value_status' => 'reported']);

        $this->artisan('market:estimate-trreb-legacy-ratios', ['--from' => '2006-01', '--to' => '2006-01'])
            ->expectsOutputToContain('does not match exactly one unavailable statistic')->assertFailed();

        $section = DB::table('report_sections')->where('id', $sectionId)->sole();
        $this->assertCount(3, json_decode($section->content, true, 512, JSON_THROW_ON_ERROR)['unavailable_cells']);
        $this->assertDatabaseHas('market_statistics', ['report_id' => $reportId, 'value' => 90, 'value_status' => 'reported']);
    }

    /**
     * Accept older imports that predate unavailable-cell tracking and have no ratio columns.
     *
     * @return void
     */
    public function test_skips_older_sections_without_ratio_columns(): void
    {
        [, $sectionId] = $this->createReport();
        $content = ['tables' => [['metrics' => ['sales', 'average_price', 'median_price']]]];
        DB::table('report_sections')->where('id', $sectionId)
            ->update(['content' => json_encode($content, JSON_THROW_ON_ERROR)]);

        $this->artisan('market:estimate-trreb-legacy-ratios', ['--from' => '2006-01', '--to' => '2006-01'])
            ->expectsOutputToContain('Estimated 0 ratio(s); 0 remain unavailable')->assertSuccessful();
    }

    /**
     * Create imported sections with one supported and two unsupported ratios.
     *
     * @param  int  $districtSales
     * @return array{int, int}
     */
    private function createReport(int $districtSales = 10): array
    {
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2006-01-01',
            'source_url' => 'https://example.test/report.pdf', 'import_status' => 'legacy_district_tables_imported',
        ]);
        $metrics = ['sales', 'average_sale_to_list_ratio'];
        $content = [
            'tables' => [
                ['page' => 5, 'property_label' => 'Detached Houses', 'metrics' => $metrics, 'rows' => [
                    ['location' => 'E01', 'values' => ['6', null]],
                    ['location' => 'E02', 'values' => [null, null]],
                ]],
                ['page' => 5, 'property_label' => 'Link', 'metrics' => $metrics, 'rows' => [
                    ['location' => 'E01', 'values' => ['4', '100']],
                ]],
            ],
            'unavailable_cells' => [
                ['page' => 5, 'location' => 'E01', 'property_label' => 'Detached Houses', 'metric' => 'average_sale_to_list_ratio'],
                ['page' => 5, 'location' => 'E02', 'property_label' => 'Detached Houses', 'metric' => 'average_sale_to_list_ratio'],
                ['page' => 5, 'location' => 'E02', 'property_label' => 'Detached Houses', 'metric' => 'legacy_sales_to_active_ratio'],
            ],
        ];
        $sectionId = DB::table('report_sections')->insertGetId([
            'report_id' => $reportId, 'source_page' => 5, 'section_type' => 'legacy_single_family_properties',
            'heading' => 'Properties', 'content' => json_encode($content, JSON_THROW_ON_ERROR),
        ]);
        DB::table('report_sections')->insert([
            'report_id' => $reportId, 'source_page' => 3, 'section_type' => 'legacy_single_family_districts',
            'heading' => 'Districts', 'content' => json_encode(['tables' => [[
                'page' => 3, 'metrics' => $metrics,
                'rows' => [['location' => 'E01', 'values' => [(string) $districtSales, '98']]],
            ]]], JSON_THROW_ON_ERROR),
        ]);
        $metricId = DB::table('metric_definitions')->insertGetId([
            'code' => 'average_sale_to_list_ratio', 'name' => 'Average Sale-to-List Ratio', 'unit' => 'percent',
        ]);
        DB::table('market_statistics')->insert([
            'report_id' => $reportId, 'metric_definition_id' => $metricId, 'source_page' => 5,
            'source_table' => 'legacy_single_family_properties', 'source_location_label' => 'E01',
            'source_property_type_label' => 'Detached Houses', 'source_metric_label' => 'Av. % List',
            'period_start' => '2006-01-01', 'period_end' => '2006-01-31', 'period_type' => 'monthly',
            'value' => null, 'value_status' => 'unavailable',
        ]);

        return [$reportId, $sectionId];
    }
}
