<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class ReconcileTrrebReferencesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Link reviewed aliases and the report publication without inventing geographic scope.
     *
     * @return void
     */
    public function test_reconciles_reviewed_references_without_inference_and_is_idempotent(): void
    {
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
        ]);
        $otherReportId = DB::table('reports')->insertGetId([
            'publisher' => 'Other', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/other.pdf',
        ]);
        foreach ([
            [$reportId, 'Newmarket', 'property'],
            [$reportId, 'Bradford', 'property'],
            [$reportId, 'Bradford West Gwillimbury', 'property'],
            [$reportId, 'Whitchurch‐Stouffville', 'property'],
            [$reportId, 'Bradford West', 'property'],
            [$reportId, 'Not specified', 'price_range_monthly'],
            [$reportId, 'Toronto', 'economic_indicators'],
            [$otherReportId, 'Newmarket', 'property'],
        ] as [$id, $label, $table]) {
            DB::table('market_statistics')->insert([
                'report_id' => $id, 'source_page' => 1, 'source_table' => $table,
                'source_location_label' => $label, 'source_metric_label' => 'Sales',
                'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
                'period_type' => 'monthly', 'value' => 1,
            ]);
        }
        DB::table('report_sections')->insert([
            'report_id' => $reportId, 'source_page' => 1,
            'section_type' => 'economic_indicators', 'content' => '{}',
        ]);

        $this->artisan('market:reconcile-trreb-references')->assertSuccessful();
        $this->artisan('market:reconcile-trreb-references')->assertSuccessful();

        $sourceId = DB::table('data_sources')->where('name', 'TRREB Market Watch (publication)')->value('id');
        $newmarketId = DB::table('locations')->where('name', 'Newmarket')->value('id');
        $bradfordId = DB::table('locations')->where('name', 'Bradford West Gwillimbury')->value('id');
        $stouffvilleId = DB::table('locations')->where('name', 'Whitchurch-Stouffville')->value('id');
        $this->assertNotNull($sourceId);
        $this->assertNotNull($newmarketId);
        $this->assertNotNull($bradfordId);
        $this->assertNotNull($stouffvilleId);
        $this->assertSame(1, DB::table('data_sources')->count());
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'Newmarket',
            'location_id' => $newmarketId, 'data_source_id' => $sourceId,
        ]);
        foreach (['Bradford', 'Bradford West Gwillimbury'] as $label) {
            $this->assertDatabaseHas('market_statistics', [
                'report_id' => $reportId, 'source_location_label' => $label, 'location_id' => $bradfordId,
            ]);
        }
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'Whitchurch‐Stouffville',
            'location_id' => $stouffvilleId, 'data_source_id' => $sourceId,
        ]);
        foreach (['Bradford West', 'Not specified', 'Toronto'] as $label) {
            $this->assertDatabaseHas('market_statistics', [
                'report_id' => $reportId, 'source_location_label' => $label,
                'location_id' => null, 'data_source_id' => $sourceId,
            ]);
        }
        $this->assertDatabaseHas('report_sections', ['report_id' => $reportId, 'data_source_id' => $sourceId]);
        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $otherReportId, 'source_location_label' => 'Newmarket',
            'location_id' => null, 'data_source_id' => null,
        ]);
        $this->assertDatabaseHas('location_mappings', [
            'source_label' => 'Bradford', 'location_id' => $bradfordId, 'relationship' => 'alias',
        ]);
    }

    /**
     * Preserve references that were already assigned by another source.
     *
     * @return void
     */
    public function test_existing_statistic_references_are_not_overwritten(): void
    {
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
        ]);
        $sourceId = DB::table('data_sources')->insertGetId(['name' => 'Original provider']);
        $locationId = DB::table('locations')->insertGetId(['code' => 'other', 'name' => 'Other', 'type' => 'other']);
        DB::table('market_statistics')->insert([
            'report_id' => $reportId, 'source_page' => 1, 'source_table' => 'property',
            'source_location_label' => 'Newmarket', 'source_metric_label' => 'Sales',
            'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'period_type' => 'monthly', 'value' => 1,
            'location_id' => $locationId, 'data_source_id' => $sourceId,
        ]);

        $this->artisan('market:reconcile-trreb-references')->assertSuccessful();

        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'Newmarket',
            'location_id' => $locationId, 'data_source_id' => $sourceId,
        ]);
    }

    /**
     * Do not map the printed location when a different district was inferred.
     *
     * @return void
     */
    public function test_reconciliation_does_not_map_an_overridden_source_location(): void
    {
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
        ]);
        DB::table('market_statistics')->insert([
            'report_id' => $reportId, 'source_page' => 1, 'source_table' => 'property',
            'source_location_label' => 'Newmarket', 'inferred_location_label' => 'N07',
            'source_metric_label' => 'Sales', 'period_start' => '2026-11-01',
            'period_end' => '2026-11-30', 'period_type' => 'monthly', 'value' => 1,
        ]);

        $this->artisan('market:reconcile-trreb-references')->assertSuccessful();

        $this->assertDatabaseHas('market_statistics', [
            'report_id' => $reportId, 'source_location_label' => 'Newmarket',
            'inferred_location_label' => 'N07', 'location_id' => null,
        ]);
    }

    /**
     * Reject a conflicting canonical location before changing any references.
     *
     * @return void
     */
    public function test_conflicting_location_code_rolls_back_reference_setup(): void
    {
        DB::table('reports')->insert([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
        ]);
        DB::table('locations')->insert(['code' => 'trreb_ajax', 'name' => 'Different place', 'type' => 'municipality']);

        try {
            $this->artisan('market:reconcile-trreb-references')->run();
            $this->fail('A conflicting location must stop reconciliation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('conflicts with an existing location', $exception->getMessage());
        }

        $this->assertDatabaseMissing('data_sources', ['name' => 'TRREB Market Watch (publication)']);
        $this->assertSame(0, DB::table('location_mappings')->count());
    }
}
