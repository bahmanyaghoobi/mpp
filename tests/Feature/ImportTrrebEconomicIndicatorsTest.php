<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebEconomicIndicatorsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Preserve observation periods, seasonal adjustment and mortgage terms.
     *
     * @return void
     */
    public function test_import_preserves_reference_periods_and_is_idempotent(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        Process::fake(['*' => Process::result(output: json_encode($this->page(), JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2026-11', '--to' => '2026-11'];

        $this->artisan('market:import-trreb-economic', $options)->assertSuccessful();
        $this->artisan('market:import-trreb-economic', $options)->assertSuccessful();

        $this->assertSame(1, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(9, DB::table('market_statistics')->where('report_id', $reportId)->count());
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_metric_label' => 'Real GDP Growth',
            'period_start' => '2026-04-01', 'period_end' => '2026-06-30',
            'period_type' => 'quarterly', 'value' => 3.3,
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_metric_label' => 'Toronto Unemployment Rate (SA)',
            'source_location_label' => 'Toronto', 'period_start' => '2026-09-01',
            'seasonal_adjustment' => 'seasonally_adjusted', 'value' => 6.9,
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'term_months' => 60, 'source_term_label' => '5 Year',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'value' => 6.19,
        ]);
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_economic_indicators.py'), $process->command, true), 1);
    }

    /**
     * Reject a duplicate mortgage term without committing partial observations.
     *
     * @return void
     */
    public function test_invalid_indicator_rolls_back_the_section(): void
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
        $page['observations'][8]['term_months'] = 12;
        Process::fake(['*' => Process::result(output: json_encode($page, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-economic', ['--from' => '2026-11', '--to' => '2026-11'])->assertFailed();

        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
        $this->assertSame(0, DB::table('market_statistics')->where('report_id', $reportId)->count());
    }

    /**
     * Provide observations with distinct reporting periods and rate terms.
     *
     * @return array
     */
    private function page(): array
    {
        $definitions = [
            ['gdp', 'Real GDP Growth', 4, 'quarterly', null, '3.3%', null],
            ['employment', 'Toronto Employment Growth', 9, 'monthly', null, '2.1%', null],
            ['unemployment', 'Toronto Unemployment Rate (SA)', 9, 'monthly', null, '6.9%', 'seasonally_adjusted'],
            ['inflation', 'Inflation (Yr./Yr. CPI Growth)', 9, 'monthly', null, '3.1%', null],
            ['overnight_rate', 'Bank of Canada Overnight Rate', 10, 'monthly', null, '2.5%', null],
            ['prime_rate', 'Prime Rate', 10, 'monthly', null, '4.5%', null],
            ['mortgage_fixed_rate', 'Mortgage Rates 1 Year', 10, 'monthly', 12, '5.49%', null],
            ['mortgage_fixed_rate', 'Mortgage Rates 3 Year', 10, 'monthly', 36, '6.05%', null],
            ['mortgage_fixed_rate', 'Mortgage Rates 5 Year', 10, 'monthly', 60, '6.19%', null],
        ];
        $observations = [];
        foreach ($definitions as [$code, $label, $month, $period, $term, $value, $adjustment]) {
            $observations[] = [
                'code' => $code, 'label' => $label, 'year' => 2026, 'month' => $month,
                'period_type' => $period, 'term_months' => $term, 'value' => $value,
                'seasonal_adjustment' => $adjustment,
            ];
        }

        return ['page' => 1, 'heading' => 'Economic Indicators', 'observations' => $observations, 'warnings' => []];
    }
}
