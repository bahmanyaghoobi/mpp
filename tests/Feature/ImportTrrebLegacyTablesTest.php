<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebLegacyTablesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Store original district labels and unavailable cells once on repeated imports.
     *
     * @return void
     */
    public function test_import_preserves_legacy_columns_and_is_idempotent(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2002-07-01',
            'source_url' => 'https://example.test/report.pdf', 'import_status' => 'archived',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        Process::fake(['*' => Process::result(output: json_encode($this->tables(), JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2002-07', '--to' => '2002-07'];

        $this->artisan('market:import-trreb-legacy', $options)->assertSuccessful();
        $this->artisan('market:import-trreb-legacy', $options)->assertSuccessful();

        $this->assertSame(8, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertDatabaseHas('reports', ['id' => $reportId, 'import_status' => 'legacy_district_tables_imported']);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_page' => 4, 'source_location_label' => 'E01',
            'source_metric_label' => 'Active', 'value' => null, 'value_status' => 'unavailable',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'E01',
            'source_metric_label' => 'Dollar Volume', 'value' => 200000,
            'population_scope' => 'single_family_residential',
        ]);
        $this->assertSame(1, DB::table('report_sections')->where('report_id', $reportId)
            ->where('section_type', 'legacy_single_family_districts')->count());
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_legacy_tables.py'), $process->command, true), 1);
    }

    /**
     * Reject invalid extractor values without persisting partial records.
     *
     * @return void
     */
    public function test_invalid_value_rolls_back_the_section(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2002-07-01',
            'source_url' => 'https://example.test/report.pdf', 'import_status' => 'archived',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $tables = $this->tables();
        $tables['tables'][0]['rows'][0]['values'][3] = 'invalid';
        Process::fake(['*' => Process::result(output: json_encode($tables, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-legacy', ['--from' => '2002-07', '--to' => '2002-07'])->assertFailed();

        $this->assertDatabaseHas('reports', ['id' => $reportId, 'import_status' => 'archived']);
        $this->assertSame(0, DB::table('market_statistics')->count());
        $this->assertSame(0, DB::table('report_sections')->count());
        $this->assertSame(0, DB::table('metric_definitions')->count());
    }

    /**
     * Reject a changed archived PDF before invoking the extractor.
     *
     * @return void
     */
    public function test_checksum_mismatch_does_not_import_data(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF modified');
        DB::table('reports')->insert([
            'publisher' => 'TRREB', 'reporting_month' => '2002-07-01',
            'source_url' => 'https://example.test/report.pdf', 'import_status' => 'archived',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF original'),
        ]);
        Process::fake();

        $this->artisan('market:import-trreb-legacy', ['--from' => '2002-07', '--to' => '2002-07'])
            ->expectsOutputToContain('checksum does not match')->assertFailed();

        Process::assertNothingRan();
        $this->assertSame(0, DB::table('market_statistics')->count());
    }

    /**
     * Provide a district table with an explicitly unavailable source value.
     *
     * @return array
     */
    private function tables(): array
    {
        return ['tables' => [[
            'page' => 4,
            'metrics' => ['new_listings', 'active_listings', 'sales', 'dollar_volume', 'average_price', 'median_price', 'average_dom', 'average_sale_to_list_ratio'],
            'rows' => [[
                'location' => 'E01', 'values' => ['4', 'N/A', '2', '$200,000', '$100,000', '$100,000', '25', '98'],
            ]],
        ]]];
    }
}
