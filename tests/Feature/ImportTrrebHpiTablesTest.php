<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebHpiTablesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Preserve HPI classifications, missing values, and source-reported changes on repeat imports.
     *
     * @return void
     */
    public function test_import_preserves_hpi_values_and_is_idempotent(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2025-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $pages = [];
        foreach ([25, 26] as $page) {
            $pages[] = [
                'page' => $page, 'period_type' => 'monthly',
                'metrics' => ['hpi_index', 'hpi_benchmark_price', 'hpi_year_over_year_change'],
                'rows' => [[
                    'location' => 'Toronto W03', 'property_code' => 'hpi_townhouse',
                    'property_label' => 'Townhouse', 'values' => [null, '-', '-100.00%'],
                ]],
            ];
        }
        Process::fake(['*' => Process::result(output: json_encode($pages, JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2025-11', '--to' => '2025-11'];

        $this->artisan('market:import-trreb-hpi', $options)->assertSuccessful();
        $this->artisan('market:import-trreb-hpi', $options)->assertSuccessful();

        $this->assertSame(2, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(6, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $type = DB::table('property_types')->where('code', 'hpi_townhouse')->first();
        $this->assertDatabaseHas('property_type_schemes', ['id' => $type->property_type_scheme_id, 'code' => 'trreb_hpi']);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'property_type_id' => $type->id, 'source_page' => 26,
            'source_metric_label' => 'HPI Year-over-Year Change', 'value' => -100,
            'period_start' => '2025-11-01', 'period_end' => '2025-11-30',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_page' => 26, 'source_metric_label' => 'HPI Benchmark Price',
            'value' => null, 'value_status' => 'unavailable',
        ]);
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_hpi_tables.py'), $process->command, true), 1);
    }

    /**
     * Roll back all page data if the extractor returns an invalid second page.
     *
     * @return void
     */
    public function test_invalid_page_does_not_import_partial_report(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2025-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $page = [
            'page' => 25, 'period_type' => 'monthly',
            'metrics' => ['hpi_index', 'hpi_benchmark_price', 'hpi_year_over_year_change'],
            'rows' => [[
                'location' => 'Newmarket', 'property_code' => 'hpi_composite',
                'property_label' => 'Composite', 'values' => ['330.7', '$1,036,600', '-8.72%'],
            ]],
        ];
        $invalid = $page;
        $invalid['page'] = 26;
        $invalid['rows'][0]['values'] = ['330.7'];
        Process::fake(['*' => Process::result(output: json_encode([$page, $invalid], JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-hpi', ['--from' => '2025-11', '--to' => '2025-11'])->assertFailed();

        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertDatabaseMissing('property_type_schemes', ['code' => 'trreb_hpi']);
    }
}
