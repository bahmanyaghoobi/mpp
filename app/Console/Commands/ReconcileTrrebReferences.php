<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ReconcileTrrebReferences extends Command
{
    protected $signature = 'market:reconcile-trreb-references';

    protected $description = 'Link archived TRREB statistics to reviewed locations and their report publication';

    /**
     * Reconcile report publication and unambiguous location references.
     *
     * @return int
     */
    public function handle(): int
    {
        $reports = DB::table('reports')->where('publisher', 'TRREB')->orderBy('id')->pluck('id');
        if ($reports->isEmpty()) {
            $this->error('No TRREB reports exist to reconcile.');

            return self::FAILURE;
        }

        [$sourceId, $locationIds] = DB::transaction(function (): array {
            $sources = DB::table('data_sources')->where('name', 'TRREB Market Watch (publication)')->get();
            if ($sources->count() > 1) {
                throw new RuntimeException('Duplicate TRREB Market Watch publication records require investigation.');
            }
            $sourceId = $sources->first()?->id ?? DB::table('data_sources')->insertGetId([
                'name' => 'TRREB Market Watch (publication)',
                'url' => 'https://trreb.ca/',
                'attribution' => 'Publisher of the report; individual figures may originate from other providers.',
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $locationIds = [];
            foreach ($this->locations() as [$name, $type, $labels]) {
                $code = 'trreb_'.Str::slug($name, '_');
                $location = DB::table('locations')->where('code', $code)->first();
                if ($location && ($location->name !== $name || $location->type !== $type)) {
                    throw new RuntimeException("Location code {$code} conflicts with an existing location.");
                }
                $locationId = $location?->id ?? DB::table('locations')->insertGetId([
                    'code' => $code, 'name' => $name, 'type' => $type,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($labels as $label) {
                    if (isset($locationIds[$label])) {
                        throw new RuntimeException("Duplicate location label: {$label}");
                    }
                    $locationIds[$label] = $locationId;
                    $mappings = DB::table('location_mappings')
                        ->where('data_source_id', $sourceId)
                        ->where('source_context', 'TRREB Market Watch')
                        ->where('source_label', $label)->get();
                    if ($mappings->count() > 1 || ($mappings->isNotEmpty() && $mappings->first()->location_id !== $locationId)) {
                        throw new RuntimeException("Location mapping for {$label} conflicts with an existing mapping.");
                    }
                    if ($mappings->isEmpty()) {
                        DB::table('location_mappings')->insert([
                            'location_id' => $locationId, 'data_source_id' => $sourceId,
                            'source_label' => $label, 'source_context' => 'TRREB Market Watch',
                            'relationship' => $label === $name ? 'exact' : 'alias',
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }

            return [$sourceId, $locationIds];
        });

        $locationCount = 0;
        $sourceCount = 0;
        $sectionCount = 0;
        $cases = implode(' ', array_fill(0, count($locationIds), 'WHEN ? THEN ?'));
        $placeholders = implode(', ', array_fill(0, count($locationIds), '?'));
        $caseBindings = [];
        foreach ($locationIds as $label => $id) {
            array_push($caseBindings, $label, $id);
        }

        foreach ($reports as $reportId) {
            [$locations, $statistics, $sections] = DB::transaction(function () use ($reportId, $sourceId, $locationIds, $cases, $placeholders, $caseBindings): array {
                $locations = DB::update(
                    "UPDATE market_statistics SET location_id = CASE source_location_label {$cases} END WHERE report_id = ? AND location_id IS NULL AND inferred_location_label IS NULL AND source_location_label IN ({$placeholders}) AND source_table <> ?",
                    [...$caseBindings, $reportId, ...array_keys($locationIds), 'economic_indicators'],
                );
                $statistics = DB::table('market_statistics')->where('report_id', $reportId)
                    ->whereNull('data_source_id')->update(['data_source_id' => $sourceId]);
                $sections = DB::table('report_sections')->where('report_id', $reportId)
                    ->whereNull('data_source_id')->update(['data_source_id' => $sourceId]);

                return [$locations, $statistics, $sections];
            });
            $locationCount += $locations;
            $sourceCount += $statistics;
            $sectionCount += $sections;
        }

        $this->info("Linked {$locationCount} statistics to locations; linked {$sourceCount} statistics and {$sectionCount} sections to the publication.");
        $unmapped = DB::table('market_statistics')->join('reports', 'reports.id', '=', 'market_statistics.report_id')
            ->where('reports.publisher', 'TRREB')->whereNull('market_statistics.location_id')
            ->select('market_statistics.source_location_label', DB::raw('COUNT(*) AS total'))
            ->groupBy('market_statistics.source_location_label')->orderBy('market_statistics.source_location_label')->get();
        foreach ($unmapped as $row) {
            $this->warn("Unmapped location {$row->source_location_label}: {$row->total} statistic(s).");
        }

        return self::SUCCESS;
    }

    /**
     * Define reviewed location labels without inferring historical boundaries.
     *
     * @return array
     */
    private function locations(): array
    {
        $municipalities = [
            'Ajax', 'Aurora', 'Brampton', 'Brock', 'Burlington', 'Caledon',
            'Clarington', 'Essa', 'Georgina', 'Halton Hills', 'Innisfil', 'King',
            'Markham', 'Milton', 'Mississauga', 'New Tecumseth', 'Newmarket',
            'Oakville', 'Orangeville', 'Oshawa', 'Pickering', 'Richmond Hill',
            'Scugog', 'Uxbridge', 'Vaughan', 'Whitby',
        ];
        $locations = array_map(fn (string $name): array => [$name, 'municipality', [$name]], $municipalities);
        array_push($locations,
            ['Adjala-Tosorontio', 'municipality', ['Adjala-Tosorontio', 'Adjala-Tosoronti', 'Adjala‐Tosorontio']],
            ['Bradford West Gwillimbury', 'municipality', ['Bradford West Gwillimbury', 'Bradford']],
            ['East Gwillimbury', 'municipality', ['East Gwillimbury', 'E. Gwillimbury']],
            ['Whitchurch-Stouffville', 'municipality', ['Whitchurch-Stouffville', 'Stouffville', 'Whitchurch‐Stouffville']],
            ['City of Toronto', 'municipality', ['City of Toronto', 'City of Toronto Total']],
        );
        foreach (['Dufferin County', 'Durham Region', 'Halton Region', 'Peel Region', 'Simcoe County', 'York Region'] as $name) {
            $locations[] = [$name, 'region', [$name]];
        }
        foreach (['Toronto Central', 'Toronto East', 'Toronto West'] as $name) {
            $locations[] = [$name, 'market_area', [$name]];
        }
        foreach (['C' => [1, 2, 3, 4, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15], 'E' => range(1, 11), 'W' => range(1, 10)] as $prefix => $numbers) {
            foreach ($numbers as $number) {
                $name = sprintf('Toronto %s%02d', $prefix, $number);
                $locations[] = [$name, 'market_district', [$name]];
            }
        }
        array_push($locations,
            ['All TRREB Areas', 'market_area', ['All TRREB Areas', 'All TRREB Area']],
            ['TREB Total', 'market_area', ['TREB Total']],
            ['TRREB Total', 'market_area', ['TRREB Total']],
        );

        return $locations;
    }
}
