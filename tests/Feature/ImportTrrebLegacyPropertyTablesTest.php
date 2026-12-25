<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebLegacyPropertyTablesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Preserve source details and warnings without duplicating a repeat import.
     *
     * @return void
     */
    public function test_import_preserves_source_values_and_is_idempotent(): void
    {
        $reportId = $this->createReport();
        Process::fake(['*' => Process::result(
            output: json_encode($this->tables(), JSON_THROW_ON_ERROR),
            errorOutput: 'PDF library warning',
        )]);
        $options = ['--from' => '1996-01', '--to' => '1996-01'];

        $this->artisan('market:import-trreb-legacy-properties', $options)
            ->expectsOutputToContain('1 unextractable property cell')->assertSuccessful();
        $this->artisan('market:import-trreb-legacy-properties', $options)->assertSuccessful();

        $this->assertSame(3, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_page' => 5, 'source_location_label' => 'E-1',
            'source_property_type_label' => 'Detached Houses', 'source_metric_label' => 'Av. Price',
            'value' => 176271, 'population_scope' => 'single_family_residential',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_metric_label' => 'Med. Price',
            'value' => null, 'value_status' => 'unavailable',
        ]);
        $section = DB::table('report_sections')->where('report_id', $reportId)
            ->where('section_type', 'legacy_single_family_properties')->sole();
        $content = json_decode($section->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('PDF library warning', $content['extraction_warnings']);
        $this->assertSame('median_price', $content['unavailable_cells'][0]['metric']);
        $this->assertDatabaseHas('reports', ['id' => $reportId, 'import_status' => 'legacy_district_tables_imported']);
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_legacy_properties.py'), $process->command, true), 1);
    }

    /**
     * Roll back all data if an extracted cell is invalid.
     *
     * @return void
     */
    public function test_invalid_cell_rolls_back_the_section(): void
    {
        $reportId = $this->createReport();
        $tables = $this->tables();
        $tables['tables'][0]['rows'][0]['values'][2] = 'invalid';
        Process::fake(['*' => Process::result(output: json_encode($tables, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-legacy-properties', ['--from' => '1996-01', '--to' => '1996-01'])
            ->expectsOutputToContain('invalid property value')->assertFailed();

        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('property_types')->count());
        $this->assertSame(0, DB::table('metric_definitions')->count());
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_legacy_properties.py'), $process->command, true), 1);
    }

    /**
     * Reject a changed source PDF before running the extractor.
     *
     * @return void
     */
    public function test_checksum_mismatch_does_not_import_data(): void
    {
        $reportId = $this->createReport();
        Storage::disk('local')->put('report.pdf', '%PDF modified');
        Process::fake();

        $this->artisan('market:import-trreb-legacy-properties', ['--from' => '1996-01', '--to' => '1996-01'])
            ->expectsOutputToContain('checksum does not match')->assertFailed();

        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        Process::assertNothingRan();
    }

    /**
     * Reject a report whose extractor detects conflicting source data.
     *
     * @return void
     */
    public function test_conflicting_source_data_is_not_imported(): void
    {
        $reportId = $this->createReport();
        Process::fake(['*' => Process::result(errorOutput: 'Property sales do not match district total', exitCode: 1)]);

        $this->artisan('market:import-trreb-legacy-properties', ['--from' => '1996-01', '--to' => '1996-01'])
            ->expectsOutputToContain('Property sales do not match')->assertFailed();

        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_legacy_properties.py'), $process->command, true), 1);
    }

    /**
     * Preserve the additional columns in the later historical layout.
     *
     * @return void
     */
    public function test_import_preserves_later_property_metrics(): void
    {
        $reportId = $this->createReport('2005-04-01');
        $tables = $this->tables();
        $tables['unavailable_cells'] = [];
        $tables['tables'][0]['metrics'] = ['active_listings', 'sales', 'average_price', 'median_price', 'legacy_sales_to_active_ratio', 'average_sale_to_list_ratio'];
        $tables['tables'][0]['metric_labels'] = ['Act', 'Sales', 'Av. Price', 'Med. Price', '% S-A', 'Av. % List'];
        $tables['tables'][0]['rows'][0]['values'] = ['35', '27', '$430,539', '$392,000', '77.1', '103'];
        Process::fake(['*' => Process::result(output: json_encode($tables, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-legacy-properties', ['--from' => '2005-04', '--to' => '2005-04'])->assertSuccessful();

        $this->assertSame(6, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_metric_label' => '% S-A', 'value' => 77.1,
            'metric_definition_id' => DB::table('metric_definitions')->where('code', 'legacy_sales_to_active_ratio')->value('id'),
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_metric_label' => 'Av. % List', 'value' => 103,
        ]);
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_legacy_properties.py'), $process->command, true), 1);
    }

    /**
     * Require opt-in and retain source evidence when saving an estimated cell.
     *
     * @return void
     */
    public function test_estimated_values_require_opt_in_and_keep_their_source_evidence(): void
    {
        $reportId = $this->createReport('2011-03-01');
        $tables = $this->tables();
        $tables['unavailable_cells'] = [];
        $tables['tables'][0]['metrics'] = ['active_listings', 'sales', 'average_price', 'median_price', 'legacy_sales_to_active_ratio', 'average_sale_to_list_ratio'];
        $tables['tables'][0]['metric_labels'] = ['Act', 'Sales', 'Av. Price', 'Med. Price', '% S-A', 'Av. % List'];
        $tables['tables'][0]['rows'][0]['values'] = ['2', '2', '$267,450', '$267,450', '100.0', '99'];
        $tables['tables'][0]['rows'][0]['estimated_cells'] = [[
            'metric' => 'active_listings', 'source_text' => 's2', 'reason' => 'Agrees with the published ratio.',
        ]];
        Process::fake(['*' => Process::result(output: json_encode($tables, JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2011-03', '--to' => '2011-03'];

        $this->artisan('market:import-trreb-legacy-properties', $options)->assertFailed();
        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->artisan('market:import-trreb-legacy-properties', $options + ['--allow-estimates' => true])
            ->expectsOutputToContain('1 estimated property cell')->assertSuccessful();

        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_metric_label' => 'Act', 'value' => 2, 'value_status' => 'estimated',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_metric_label' => 'Sales', 'value' => 2, 'value_status' => 'reported',
        ]);
        $section = DB::table('report_sections')->where('report_id', $reportId)->sole();
        $content = json_decode($section->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('s2', $content['tables'][0]['rows'][0]['estimated_cells'][0]['source_text']);
        Process::assertRan(fn ($process): bool => in_array('--allow-estimates', $process->command, true));
    }

    /**
     * Preserve printed districts separately from supported district estimates.
     *
     * @return void
     */
    public function test_inferred_districts_require_opt_in_and_preserve_published_labels(): void
    {
        $reportId = $this->createReport();
        $tables = $this->tables();
        $tables['tables'][0]['rows'][0]['inferred_location'] = 'E-2';
        $tables['tables'][0]['rows'][0]['location_estimate'] = [
            'source_label' => 'E-1', 'inferred_label' => 'E-2', 'reason' => 'District sales and volumes agree.',
        ];
        $tables['tables'][0]['rows'][] = [
            'location' => 'E-2', 'inferred_location' => 'E-1',
            'location_estimate' => [
                'source_label' => 'E-2', 'inferred_label' => 'E-1', 'reason' => 'District sales and volumes agree.',
            ],
            'values' => ['2', '200,000', '180,000'],
        ];
        Process::fake(['*' => Process::result(output: json_encode($tables, JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '1996-01', '--to' => '1996-01'];

        $this->artisan('market:import-trreb-legacy-properties', $options)
            ->expectsOutputToContain('unauthorized district estimates')->assertFailed();
        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());

        $this->artisan('market:import-trreb-legacy-properties', $options + ['--allow-estimates' => true])
            ->expectsOutputToContain('2 inferred district row')->assertSuccessful();
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'E-1', 'inferred_location_label' => 'E-2',
            'source_metric_label' => 'Sales', 'value' => 7, 'value_status' => 'reported',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'E-2', 'inferred_location_label' => 'E-1',
            'source_metric_label' => 'Sales', 'value' => 2, 'value_status' => 'reported',
        ]);
        $section = DB::table('report_sections')->where('report_id', $reportId)->sole();
        $content = json_decode($section->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('District sales and volumes agree.', $content['tables'][0]['rows'][0]['location_estimate']['reason']);
        Process::assertRan(fn ($process): bool => in_array('--allow-estimates', $process->command, true));
    }

    /**
     * Reject inferred districts when their evidence is missing.
     *
     * @return void
     */
    public function test_inferred_district_without_evidence_is_rejected(): void
    {
        $reportId = $this->createReport();
        $tables = $this->tables();
        $tables['tables'][0]['rows'][0]['inferred_location'] = 'E-2';
        Process::fake(['*' => Process::result(output: json_encode($tables, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-legacy-properties', [
            '--from' => '1996-01', '--to' => '1996-01', '--allow-estimates' => true,
        ])->expectsOutputToContain('unauthorized district estimates')->assertFailed();

        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
    }

    /**
     * Keep derived district totals separate from their published source values.
     *
     * @return void
     */
    public function test_corrections_and_synthetic_rows_preserve_published_statistics(): void
    {
        $reportId = $this->createReport();
        $metricId = DB::table('metric_definitions')->insertGetId(['code' => 'sales', 'name' => 'Sales', 'unit' => 'count']);
        DB::table('market_statistics')->insert([
            'report_id' => $reportId, 'metric_definition_id' => $metricId, 'source_page' => 3,
            'source_table' => 'legacy_single_family_districts', 'source_location_label' => 'E-1',
            'source_metric_label' => 'Sales', 'period_start' => '1996-01-01', 'period_end' => '1996-01-31',
            'period_type' => 'monthly', 'value' => 9, 'value_status' => 'reported',
        ]);
        $tables = $this->tables();
        $tables['tables'][0]['rows'][0]['synthetic_row'] = true;
        $tables['tables'][0]['rows'][0]['source_page'] = 3;
        $tables['tables'][0]['rows'][0]['estimated_cells'] = [
            ['metric' => 'sales', 'source_text' => '(row absent)', 'reason' => 'Estimated from the district.'],
            ['metric' => 'average_price', 'source_text' => '(row absent)', 'reason' => 'Estimated from the district.'],
        ];
        $tables['tables'][] = $this->tables()['tables'][0];
        $tables['tables'][1]['property_code'] = 'semi_detached';
        $tables['tables'][1]['property_label'] = 'Semi-Detached Houses';
        $tables['corrected_district_totals'] = [[
            'location' => 'E-1', 'metric' => 'sales', 'value' => '7', 'published_value' => '9',
            'source_page' => 3, 'reason' => 'Calculated from property rows.',
        ]];
        Process::fake(['*' => Process::result(output: json_encode($tables, JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '1996-01', '--to' => '1996-01', '--allow-estimates' => true];

        $this->artisan('market:import-trreb-legacy-properties', $options)->assertFailed();
        $this->artisan('market:import-trreb-legacy-properties', $options + ['--correct-district-totals' => true])->assertSuccessful();
        $this->artisan('market:import-trreb-legacy-properties', $options + ['--correct-district-totals' => true])->assertSuccessful();

        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_table' => 'legacy_single_family_districts',
            'value' => 9, 'value_status' => 'reported',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_table' => 'legacy_single_family_districts_property_estimates',
            'metric_definition_id' => $metricId, 'value' => 7, 'value_status' => 'estimated',
        ]);
        $this->assertSame(1, DB::table('market_statistics')->where('report_id', $reportId)
            ->where('source_table', 'legacy_single_family_districts_property_estimates')->count());
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_table' => 'legacy_single_family_properties_estimated',
            'source_page' => 3, 'source_metric_label' => 'Sales', 'value' => 7, 'value_status' => 'estimated',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_table' => 'legacy_single_family_properties_estimated',
            'source_metric_label' => 'Med. Price', 'value' => null, 'value_status' => 'unavailable',
        ]);
        Process::assertRan(fn ($process): bool => in_array('--correct-district-totals', $process->command, true));
    }

    /**
     * Reject a correction when its purported published value does not match the database.
     *
     * @return void
     */
    public function test_correction_without_matching_published_value_rolls_back(): void
    {
        $reportId = $this->createReport();
        $tables = $this->tables();
        $tables['corrected_district_totals'] = [[
            'location' => 'E-1', 'metric' => 'sales', 'value' => '7', 'published_value' => '9',
            'source_page' => 3, 'reason' => 'Calculated from property rows.',
        ]];
        Process::fake(['*' => Process::result(output: json_encode($tables, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-legacy-properties', [
            '--from' => '1996-01', '--to' => '1996-01', '--allow-estimates' => true,
            '--correct-district-totals' => true,
        ])->expectsOutputToContain('does not match its stored published value')->assertFailed();

        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        Process::assertRan(fn ($process): bool => in_array('--correct-district-totals', $process->command, true));
    }

    /**
     * Reject dates beyond the supported property layout.
     *
     * @return void
     */
    public function test_unsupported_property_layout_range_is_rejected(): void
    {
        Process::fake();

        $this->artisan('market:import-trreb-legacy-properties', ['--from' => '2011-06', '--to' => '2011-07'])
            ->expectsOutputToContain('between 1996-01 and 2011-06')->assertFailed();

        Process::assertNothingRan();
    }

    /**
     * Create an archived report with its checksum.
     *
     * @param  string  $month
     * @return int
     */
    private function createReport(string $month = '1996-01-01'): int
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');

        return DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => $month,
            'source_url' => 'https://example.test/report.pdf', 'import_status' => 'legacy_district_tables_imported',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
    }

    /**
     * Provide a property table containing an unavailable source cell.
     *
     * @return array
     */
    private function tables(): array
    {
        return ['unavailable_cells' => [[
            'page' => 5, 'location' => 'E-1', 'property_label' => 'Detached Houses', 'metric' => 'median_price',
        ]], 'tables' => [[
            'page' => 5, 'property_code' => 'detached', 'property_label' => 'Detached Houses',
            'metrics' => ['sales', 'average_price', 'median_price'],
            'metric_labels' => ['Sales', 'Av. Price', 'Med. Price'],
            'rows' => [['location' => 'E-1', 'values' => ['7', '176,271', null]]],
        ]]];
    }
}
