<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebHistoricalTablesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Preserve revised historical values under their respective source reports.
     *
     * @return void
     */
    public function test_import_preserves_revisions_periods_and_unavailable_values(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $page = $this->page();
        Process::fake(['*' => Process::result(output: json_encode($page, JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2026-11', '--to' => '2026-11'];

        $this->artisan('market:import-trreb-historical', $options)->assertSuccessful();
        $this->artisan('market:import-trreb-historical', $options)->assertSuccessful();

        $this->assertSame(1, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(8, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_table' => 'historical_monthly',
            'source_metric_label' => 'Sales', 'period_start' => '2025-01-01',
            'period_end' => '2025-01-31', 'value' => 3819,
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'period_type' => 'year_to_date',
            'period_start' => '2026-01-01', 'period_end' => '2026-11-30',
            'source_metric_label' => 'Average Price', 'value' => 1022600,
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'period_start' => '2026-12-01',
            'source_metric_label' => 'Sales', 'value_status' => 'unavailable', 'value' => null,
        ]);
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_historical_tables.py'), $process->command, true), 1);
    }

    /**
     * Reject inconsistent extracted periods without saving partial data.
     *
     * @return void
     */
    public function test_invalid_year_to_date_period_rolls_back_the_report(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $page = $this->page();
        $page['monthly'][2]['year'] = 2025;
        Process::fake(['*' => Process::result(output: json_encode($page, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-historical', ['--from' => '2026-11', '--to' => '2026-11'])
            ->assertFailed();

        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
    }

    /**
     * Preserve page 25 as the source for historical values in short reports.
     *
     * @return void
     */
    public function test_imports_short_report_historical_tables_only_once(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2011-07-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $page = [
            'page' => 25,
            'annual' => [[
                'label' => '2010', 'year' => 2010, 'month' => null,
                'period_type' => 'annual', 'values' => ['86,170', '$431,463'],
            ]],
            'monthly' => [[
                'label' => 'Year-to-Date', 'year' => 2011, 'month' => null,
                'period_type' => 'year_to_date', 'values' => ['55,863', '$465,777'],
            ]],
        ];
        Process::fake(['*' => Process::result(output: json_encode($page, JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2011-07', '--to' => '2011-07'];

        $this->artisan('market:import-trreb-historical', $options)->assertSuccessful();
        $this->artisan('market:import-trreb-historical', $options)->assertSuccessful();

        $this->assertDatabaseHas('report_sections', [
            'report_id' => $reportId, 'source_page' => 25, 'section_type' => 'historical_statistics',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_page' => 25, 'period_type' => 'year_to_date',
            'period_start' => '2011-01-01', 'period_end' => '2011-07-31',
            'source_metric_label' => 'Sales', 'value' => 55863,
        ]);
        $this->assertSame(4, DB::table('market_statistics')->where('report_id', $reportId)->count());
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_historical_tables.py'), $process->command, true), 1);
    }

    /**
     * Provide a compact example of the extracted historical tables.
     *
     * @return array
     */
    private function page(): array
    {
        return [
            'page' => 27,
            'annual' => [[
                'label' => '2024', 'year' => 2024, 'month' => null,
                'period_type' => 'annual', 'values' => ['70,270', '$1,120,256'],
            ]],
            'monthly' => [
                [
                    'label' => 'January', 'year' => 2025, 'month' => 1,
                    'period_type' => 'monthly', 'values' => ['3,819', '$1,041,187'],
                ],
                [
                    'label' => 'December', 'year' => 2026, 'month' => 12,
                    'period_type' => 'monthly', 'values' => [null, null],
                ],
                [
                    'label' => 'Annual', 'year' => 2026, 'month' => null,
                    'period_type' => 'year_to_date', 'values' => ['57,129', '$1,022,600'],
                ],
            ],
        ];
    }
}
