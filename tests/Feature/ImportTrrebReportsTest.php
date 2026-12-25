<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebReportsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Save each reported cell once and retain unavailable cells on retry.
     *
     * @return void
     */
    public function test_import_is_idempotent_and_preserves_unavailable_values(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('%PDF-1.7 fake', 200)]);
        $rows = [[
            'page' => 7,
            'location' => 'Newmarket',
            'property_code' => 'detached',
            'property_label' => 'Detached',
            'sales_label' => 'Sales',
            'days_metric' => 'average_ldom',
            'values' => ['0', null, null, null, '0', '3', null, null],
        ]];
        Process::fake(['*' => Process::sequence()
            ->push('{"pages":27}')
            ->push(json_encode($rows, JSON_THROW_ON_ERROR))
            ->push('{"pages":27}')]);

        $options = ['--from' => '2026-11', '--to' => '2026-11'];
        $this->artisan('market:import-trreb', $options)->assertSuccessful();
        $this->artisan('market:import-trreb', $options)->assertSuccessful();

        $this->assertSame(1, DB::table('reports')->count());
        $this->assertSame(8, DB::table('market_statistics')->count());
        $this->assertDatabaseHas('reports', ['import_status' => 'property_tables_imported']);
        $this->assertDatabaseHas('market_statistics', [
            'source_location_label' => 'Newmarket',
            'source_metric_label' => 'Median Price',
            'value' => null,
            'value_status' => 'unavailable',
        ]);
        $this->assertDatabaseHas('market_statistics', [
            'source_metric_label' => 'Sales',
            'value' => 0,
            'value_status' => 'reported',
        ]);
        $this->assertTrue(Storage::disk('local')->exists(DB::table('reports')->value('storage_path')));
    }

    /**
     * Keep a valid PDF archived when its table layout is unsupported.
     *
     * @return void
     */
    public function test_extraction_failure_leaves_an_archive_only_report(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('%PDF-1.7 fake', 200)]);
        Process::fake(['*' => Process::sequence()
            ->push('{"pages":27}')
            ->push(Process::result(errorOutput: 'unsupported layout', exitCode: 1))]);

        $this->artisan('market:import-trreb', ['--from' => '2026-11', '--to' => '2026-11'])
            ->expectsOutputToContain('unsupported layout')
            ->assertFailed();

        $this->assertDatabaseHas('reports', ['import_status' => 'archived']);
        $this->assertSame(0, DB::table('market_statistics')->count());
        $this->assertTrue(Storage::disk('local')->exists(DB::table('reports')->value('storage_path')));
    }

    /**
     * Show PDF library warnings while preserving an unsupported source PDF.
     *
     * @return void
     */
    public function test_successful_validation_surfaces_pdf_warnings(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('%PDF-1.7 fake', 200)]);
        Process::fake(['*' => Process::sequence()
            ->push(Process::result(output: '{"pages":16}', errorOutput: 'PDF library warning'))
            ->push(Process::result(errorOutput: 'unsupported layout', exitCode: 1))]);

        $this->artisan('market:import-trreb', ['--from' => '2005-01', '--to' => '2005-01'])
            ->expectsOutputToContain('PDF library warning')
            ->assertFailed();

        $this->assertDatabaseHas('reports', ['import_status' => 'archived']);
    }

    /**
     * Retain a revised PDF as a separate version of the same reporting month.
     *
     * @return void
     */
    public function test_a_changed_pdf_is_imported_as_a_separate_report(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::sequence()
            ->push('%PDF-1.7 original')
            ->push('%PDF-1.7 revision')]);
        $rows = [[
            'page' => 7,
            'location' => 'Newmarket',
            'property_code' => 'detached',
            'property_label' => 'Detached',
            'sales_label' => 'Sales',
            'days_metric' => 'average_ldom',
            'values' => ['2', '$200,000', '$100,000', '$100,000', '4', '6', '98%', '25'],
        ]];
        Process::fake(['*' => Process::sequence()
            ->push('{"pages":27}')
            ->push(json_encode($rows, JSON_THROW_ON_ERROR))
            ->push('{"pages":27}')
            ->push(json_encode($rows, JSON_THROW_ON_ERROR))]);

        $options = ['--from' => '2026-11', '--to' => '2026-11'];
        $this->artisan('market:import-trreb', $options)->assertSuccessful();
        $this->artisan('market:import-trreb', $options)->assertSuccessful();

        $this->assertSame(2, DB::table('reports')->count());
        $this->assertSame(16, DB::table('market_statistics')->count());
        $this->assertSame(2, DB::table('reports')->distinct()->count('content_sha256'));
    }

    /**
     * Keep historical DOM separate from the modern LDOM metric.
     *
     * @return void
     */
    public function test_historical_days_on_market_uses_a_distinct_metric(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('%PDF-1.7 fake', 200)]);
        $rows = [[
            'page' => 7,
            'location' => 'Newmarket',
            'property_code' => 'detached',
            'property_label' => 'DETACHED HOUSES',
            'sales_label' => 'Sales',
            'days_metric' => 'average_dom',
            'values' => ['49', '$30,705,745', '$626,648', '$610,000', '67', '54', '99%', '31'],
        ]];
        Process::fake(['*' => Process::sequence()
            ->push('{"pages":27}')
            ->push(json_encode($rows, JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb', ['--from' => '2015-01', '--to' => '2015-01'])->assertSuccessful();

        $domId = DB::table('metric_definitions')->where('code', 'average_dom')->value('id');
        $this->assertNotNull($domId);
        $this->assertDatabaseHas('market_statistics', [
            'metric_definition_id' => $domId,
            'source_metric_label' => 'Avg. DOM',
            'source_location_label' => 'Newmarket',
            'value' => 31,
        ]);
    }
}
