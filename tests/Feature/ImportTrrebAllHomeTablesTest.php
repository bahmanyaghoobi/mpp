<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebAllHomeTablesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Import the archived table data once with distinct monthly and YTD periods.
     *
     * @return void
     */
    public function test_import_is_idempotent_and_preserves_periods(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2025-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
            'import_status' => 'property_tables_imported',
        ]);
        $pages = [];
        foreach ([3, 4, 5, 6] as $page) {
            $pages[] = [
                'page' => $page,
                'period_type' => $page < 5 ? 'monthly' : 'year_to_date',
                'metrics' => ['sales', 'median_price', 'sales_to_new_listings_trend'],
                'rows' => [['location' => 'Newmarket', 'values' => ['60', '$899,000', '-']]],
            ];
        }
        $pages[0]['metric_labels'] = ['Number of Sales', 'Median Price1', 'SNLR (Trend)8'];
        Process::fake(['*' => Process::result(output: json_encode($pages, JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2025-11', '--to' => '2025-11'];
        $this->artisan('market:import-trreb-all-home', $options)->assertSuccessful();
        $this->artisan('market:import-trreb-all-home', $options)->assertSuccessful();

        $this->assertSame(4, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(12, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_page' => 3, 'source_location_label' => 'Newmarket',
            'period_start' => '2025-11-01', 'period_end' => '2025-11-30',
            'period_type' => 'monthly', 'source_metric_label' => 'Median Price1', 'value' => 899000,
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_page' => 5,
            'period_start' => '2025-01-01', 'period_type' => 'year_to_date',
            'source_metric_label' => 'SNLR (Trend)', 'value_status' => 'unavailable', 'value' => null,
        ]);
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_all_home_tables.py'), $process->command, true), 1);
    }

    /**
     * Leave existing report data untouched when extraction fails.
     *
     * @return void
     */
    public function test_extraction_failure_does_not_import_partial_tables(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2022-05-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        Process::fake(['*' => Process::result(errorOutput: 'ambiguous table', exitCode: 1)]);

        $this->artisan('market:import-trreb-all-home', ['--from' => '2022-05', '--to' => '2022-05'])
            ->expectsOutputToContain('ambiguous table')->assertFailed();
        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
    }

    /**
     * Reject inconsistent source-label arrays without saving partial data.
     *
     * @return void
     */
    public function test_invalid_metric_labels_are_rejected_atomically(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2011-07-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $pages = [];
        foreach ([3, 4, 5, 6] as $page) {
            $pages[] = [
                'page' => $page, 'period_type' => $page < 5 ? 'monthly' : 'year_to_date',
                'metrics' => ['sales'], 'metric_labels' => $page === 4 ? [] : ['Number of Sales'],
                'rows' => [['location' => 'Newmarket', 'values' => ['60']]],
            ];
        }
        Process::fake(['*' => Process::result(output: json_encode($pages, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-all-home', ['--from' => '2011-07', '--to' => '2011-07'])
            ->expectsOutputToContain('invalid page')->assertFailed();
        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
    }
}
