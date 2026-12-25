<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebPriceRangesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Save the source values, both periods and blank cells once.
     *
     * @return void
     */
    public function test_import_preserves_ranges_periods_and_unavailable_values(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $pages = $this->pages();
        Process::fake(['*' => Process::result(output: json_encode($pages, JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2026-11', '--to' => '2026-11'];

        $this->artisan('market:import-trreb-price-ranges', $options)
            ->expectsOutputToContain('detached: reported discrepancy')->assertSuccessful();
        $this->artisan('market:import-trreb-price-ranges', $options)->assertSuccessful();

        $this->assertSame(2, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(80, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $rangeId = DB::table('price_ranges')->where('lower_bound', 1250000)->value('id');
        $this->assertDatabaseHas('price_ranges', ['id' => $rangeId, 'upper_bound' => 1499999, 'currency' => 'CAD']);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'price_range_id' => $rangeId, 'source_property_type_label' => 'Detached',
            'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'value' => 287,
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'price_range_id' => $rangeId, 'source_property_type_label' => 'Co-Ownership Apt',
            'period_start' => '2026-01-01', 'period_type' => 'year_to_date',
            'value' => null, 'value_status' => 'unavailable',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'price_range_id' => null, 'source_property_type_label' => 'Total',
            'source_metric_label' => 'Average Price', 'value' => 991853,
        ]);
        $section = DB::table('report_sections')->where('report_id', $reportId)
            ->where('section_type', 'price_range_monthly')->value('content');
        $this->assertSame(['detached: reported discrepancy'], json_decode($section, true, 512, JSON_THROW_ON_ERROR)['warnings']);
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_price_ranges.py'), $process->command, true), 1);
    }

    /**
     * Roll back both sections when the second table has an invalid row.
     *
     * @return void
     */
    public function test_invalid_second_table_does_not_import_partial_report(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $pages = $this->pages();
        $pages[1]['rows'][0]['values'] = ['1'];
        Process::fake(['*' => Process::result(output: json_encode($pages, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-price-ranges', ['--from' => '2026-11', '--to' => '2026-11'])
            ->assertFailed();

        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('price_ranges')->count());
    }

    /**
     * Provide a compact example of both extracted table periods.
     *
     * @return array
     */
    private function pages(): array
    {
        $page = [
            'page' => 2, 'period_type' => 'monthly',
            'property_codes' => [
                'detached', 'semi_detached', 'att_row_townhouse', 'condo_townhouse',
                'condo_apartment', 'link', 'co_op_apartment', 'detached_condo',
                'co_ownership_apartment', 'total',
            ],
            'property_labels' => [
                'Detached', 'Semi-Detached', 'Att/Row/Twnhouse', 'Condo Townhouse',
                'Condo Apt', 'Link', 'Co-Op Apt', 'Det Condo', 'Co-Ownership Apt', 'Total',
            ],
            'rows' => [[
                'label' => '$1,250,000 to $1,499,999', 'lower' => 1250000, 'upper' => 1499999,
                'values' => ['287', '41', '17', '6', '12', '2', '0', '0', null, '365'],
            ]],
            'summaries' => [
                'sales' => ['2,102', '439', '405', '292', '1,163', '57', '6', '5', '2', '4,471'],
                'share_of_sales' => ['47.0%', '9.8%', '9.1%', '6.5%', '26.0%', '1.3%', '0.1%', '0.1%', '0.0%', '100.0%'],
                'average_price' => ['$1,273,964', '$984,120', '$878,287', '$687,779', '$612,726', '$836,802', '$474,000', '$868,000', '$328,000', '$991,853'],
            ],
            'warnings' => ['detached: reported discrepancy'],
        ];
        $yearToDate = $page;
        $yearToDate['period_type'] = 'year_to_date';
        $yearToDate['warnings'] = [];

        return [$page, $yearToDate];
    }
}
