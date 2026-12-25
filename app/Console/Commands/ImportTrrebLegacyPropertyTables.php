<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebLegacyPropertyTables extends Command
{
    protected $signature = 'market:import-trreb-legacy-properties
        {--from=1996-01 : First reporting month}
        {--to=2011-06 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}
        {--allow-estimates : Include supported estimates with their source evidence}
        {--correct-district-totals : Store property-derived district estimates alongside published totals}';

    protected $description = 'Import validated early single-family property breakdowns';

    private const PROPERTY_TYPES = [
        'detached' => 'Detached',
        'semi_detached' => 'Semi-Detached',
        'condo_townhouse' => 'Condo Townhouse',
        'condo_apartment' => 'Condo Apartment',
        'link' => 'Link',
        'att_row_townhouse' => 'Att/Row/Townhouse',
        'co_op_apartment' => 'Co-Op Apartment',
        'detached_condo' => 'Detached Condo',
    ];

    private const METRICS = [
        'sales' => ['Sales', 'count'],
        'average_price' => ['Average Price', 'CAD'],
        'median_price' => ['Median Price', 'CAD'],
        'active_listings' => ['Active Listings', 'count'],
        'legacy_sales_to_active_ratio' => ['Sales-to-Active Ratio', 'percent'],
        'average_sale_to_list_ratio' => ['Average Sale-to-List Ratio', 'percent'],
    ];

    private const COLUMN_LAYOUTS = [
        ['sales', 'average_price', 'median_price'],
        ['active_listings', 'sales', 'average_price', 'median_price', 'legacy_sales_to_active_ratio', 'average_sale_to_list_ratio'],
    ];

    /**
     * Import supported archived reports in the requested date range.
     *
     * @return int
     */
    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');
        if ($this->option('correct-district-totals') && ! $this->option('allow-estimates')) {
            $this->error('Correcting district totals requires --allow-estimates.');

            return self::FAILURE;
        }
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $from)
            || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $to)
            || $from < '1996-01' || $to > '2011-06' || $from > $to) {
            $this->error('Provide an ordered range between 1996-01 and 2011-06.');

            return self::FAILURE;
        }

        $reports = DB::table('reports')->where('publisher', 'TRREB')
            ->whereBetween('reporting_month', [$from.'-01', $to.'-01'])
            ->orderBy('reporting_month')->orderBy('id')->get();
        if ($reports->isEmpty()) {
            $this->error('No archived TRREB reports exist in this range.');

            return self::FAILURE;
        }

        $failures = 0;
        foreach ($reports as $report) {
            try {
                $this->importReport($report);
            } catch (Throwable $exception) {
                $failures++;
                $this->error($report->reporting_month.': '.$exception->getMessage());
            }
        }
        $this->info("Processed {$reports->count()} report version(s); {$failures} failed.");

        return $failures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Verify the archived PDF and save its property breakdowns.
     *
     * @param  object  $report
     * @return void
     */
    private function importReport(object $report): void
    {
        $existing = DB::table('report_sections')->where('report_id', $report->id)
            ->where('section_type', 'legacy_single_family_properties')->count();
        if ($existing === 1) {
            $this->line("{$report->reporting_month}: legacy property tables already imported.");

            return;
        }
        if ($existing !== 0) {
            throw new RuntimeException('Duplicate legacy property sections require investigation.');
        }
        if (! $report->storage_disk || ! $report->storage_path || ! $report->content_sha256) {
            throw new RuntimeException('The report has no archived PDF or checksum.');
        }
        $disk = Storage::disk($report->storage_disk);
        if (! $disk->exists($report->storage_path)) {
            throw new RuntimeException('The archived PDF is missing.');
        }
        $path = $disk->path($report->storage_path);
        if (hash_file('sha256', $path) !== $report->content_sha256) {
            throw new RuntimeException('The archived PDF checksum does not match.');
        }

        $month = CarbonImmutable::parse($report->reporting_month)->startOfMonth();
        $command = [
            $this->option('python') ?: base_path('.venv/bin/python'),
            base_path('scripts/extract_trreb_legacy_properties.py'),
            $path, $month->format('Y'), $month->format('n'),
        ];
        if ($this->option('allow-estimates')) {
            $command[] = '--allow-estimates';
        }
        if ($this->option('correct-district-totals')) {
            $command[] = '--correct-district-totals';
        }
        $process = Process::timeout(120)->run($command);
        if (! $process->successful()) {
            throw new RuntimeException('PDF extraction failed: '.trim($process->errorOutput()));
        }
        $warnings = trim($process->errorOutput());
        if ($warnings !== '') {
            $this->warn($warnings);
        }
        $result = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($result) || ! is_array($result['tables'] ?? null) || empty($result['tables'])
            || ! is_array($result['unavailable_cells'] ?? null)
            || (isset($result['corrected_district_totals']) && ! is_array($result['corrected_district_totals']))) {
            throw new RuntimeException('The extractor returned invalid legacy property tables.');
        }
        $corrections = $result['corrected_district_totals'] ?? [];
        if ($corrections !== [] && ! $this->option('correct-district-totals')) {
            throw new RuntimeException('The extractor returned unauthorized district corrections.');
        }
        if ($result['unavailable_cells'] !== []) {
            $count = count($result['unavailable_cells']);
            $this->warn("{$report->reporting_month}: {$count} unextractable property cell(s) stored as unavailable; see section content.");
        }

        [$estimatedCount, $inferredCount] = DB::transaction(function () use ($report, $month, $result, $warnings): array {
            DB::table('reports')->where('id', $report->id)->lockForUpdate()->first();
            if (DB::table('report_sections')->where('report_id', $report->id)
                ->where('section_type', 'legacy_single_family_properties')->exists()) {
                return [0, 0];
            }
            $metricIds = [];
            $propertyIds = [];
            $statistics = [];
            $correctionStatistics = [];
            $pages = [];
            $seen = [];
            $effectiveSeen = [];
            $estimatedCount = 0;
            $inferredCount = 0;
            foreach ($result['tables'] as $table) {
                $code = $table['property_code'] ?? null;
                if (! is_int($table['page'] ?? null) || $table['page'] < 1
                    || ! is_string($code) || ! isset(self::PROPERTY_TYPES[$code])
                    || ! is_string($table['property_label'] ?? null) || trim($table['property_label']) === ''
                    || ! in_array($table['metrics'] ?? null, self::COLUMN_LAYOUTS, true)
                    || ! is_array($table['metric_labels'] ?? null) || count($table['metric_labels']) !== count($table['metrics'])
                    || ! is_array($table['rows'] ?? null) || empty($table['rows'])) {
                    throw new RuntimeException('The extractor returned an invalid property table.');
                }
                foreach ($table['metric_labels'] as $label) {
                    if (! is_string($label) || trim($label) === '') {
                        throw new RuntimeException('The extractor returned an invalid metric label.');
                    }
                }
                $pages[] = $table['page'];
                $propertyIds[$code] ??= DB::table('property_types')->where('code', $code)->value('id')
                    ?? DB::table('property_types')->insertGetId([
                        'code' => $code, 'name' => self::PROPERTY_TYPES[$code],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                foreach ($table['metrics'] as $key) {
                    [$name, $unit] = self::METRICS[$key];
                    $metricIds[$key] ??= DB::table('metric_definitions')->where('code', $key)->value('id')
                        ?? DB::table('metric_definitions')->insertGetId([
                            'code' => $key, 'name' => $name, 'unit' => $unit,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                }
                foreach ($table['rows'] as $row) {
                    $location = $row['location'] ?? null;
                    if (! is_string($location) || ! preg_match('/^[ECNW]-?\d{1,2}$/i', $location)
                        || isset($seen[$location][$code])
                        || ! is_array($row['values'] ?? null) || count($row['values']) !== count($table['metrics'])) {
                        throw new RuntimeException('The extractor returned an invalid or duplicate property row.');
                    }
                    $seen[$location][$code] = true;
                    $synthetic = $row['synthetic_row'] ?? false;
                    if (! is_bool($synthetic) || ($synthetic && (
                        ! $this->option('correct-district-totals')
                        || ! is_int($row['source_page'] ?? null) || $row['source_page'] < 1
                    ))) {
                        throw new RuntimeException('The extractor returned an invalid or unauthorized synthetic property row.');
                    }
                    $inferredLocation = $row['inferred_location'] ?? null;
                    $locationEstimate = $row['location_estimate'] ?? null;
                    if ($inferredLocation !== null) {
                        if (! $this->option('allow-estimates') || ! is_string($inferredLocation)
                            || ! preg_match('/^[ECNW]-?\d{1,2}$/i', $inferredLocation)
                            || strtoupper($inferredLocation[0]) !== strtoupper($location[0])
                            || $inferredLocation === $location
                            || ! is_array($locationEstimate)
                            || ($locationEstimate['source_label'] ?? null) !== $location
                            || ($locationEstimate['inferred_label'] ?? null) !== $inferredLocation
                            || ! is_string($locationEstimate['reason'] ?? null)
                            || trim($locationEstimate['reason']) === '') {
                            throw new RuntimeException('The extractor returned invalid or unauthorized district estimates.');
                        }
                        $inferredCount++;
                    } elseif ($locationEstimate !== null) {
                        throw new RuntimeException('The extractor returned invalid district estimate details.');
                    }
                    $effectiveLocation = $inferredLocation ?? $location;
                    if (isset($effectiveSeen[$effectiveLocation][$code])) {
                        throw new RuntimeException('The extractor returned duplicate effective property districts.');
                    }
                    $effectiveSeen[$effectiveLocation][$code] = true;
                    $estimatedCells = $row['estimated_cells'] ?? [];
                    if (! is_array($estimatedCells)) {
                        throw new RuntimeException('The extractor returned invalid estimate details.');
                    }
                    $estimatedMetrics = [];
                    foreach ($estimatedCells as $estimate) {
                        if (! is_array($estimate)) {
                            throw new RuntimeException('The extractor returned invalid estimate details.');
                        }
                        $metric = $estimate['metric'] ?? null;
                        if (! $this->option('allow-estimates') || ! is_string($metric)
                            || ! in_array($metric, $table['metrics'], true) || isset($estimatedMetrics[$metric])
                            || ! is_string($estimate['source_text'] ?? null) || trim($estimate['source_text']) === ''
                            || ! is_string($estimate['reason'] ?? null) || trim($estimate['reason']) === '') {
                            throw new RuntimeException('The extractor returned invalid or unauthorized estimate details.');
                        }
                        $estimatedMetrics[$metric] = true;
                        $estimatedCount++;
                    }
                    foreach ($table['metrics'] as $index => $key) {
                        $value = $row['values'][$index];
                        $unavailable = $value === null || (is_string($value) && in_array(strtoupper($value), ['-', '–', '—', 'N/A'], true));
                        if ($unavailable && isset($estimatedMetrics[$key])) {
                            throw new RuntimeException('An estimated property value cannot be unavailable.');
                        }
                        if ($synthetic && ! $unavailable && ! isset($estimatedMetrics[$key])) {
                            throw new RuntimeException('A synthetic property value must be estimated.');
                        }
                        if (! $unavailable && (! is_string($value) || ! preg_match('/^\$?[\d,]+(?:\.\d+)?%?$/', $value))) {
                            throw new RuntimeException('The extractor returned an invalid property value.');
                        }
                        $statistics[] = [
                            'report_id' => $report->id, 'property_type_id' => $propertyIds[$code],
                            'metric_definition_id' => $metricIds[$key], 'source_page' => $synthetic ? $row['source_page'] : $table['page'],
                            'source_table' => $synthetic ? 'legacy_single_family_properties_estimated' : 'legacy_single_family_properties',
                            'source_location_label' => $location, 'inferred_location_label' => $inferredLocation,
                            'source_property_type_label' => $table['property_label'],
                            'source_metric_label' => $table['metric_labels'][$index],
                            'population_scope' => 'single_family_residential',
                            'period_start' => $month->toDateString(), 'period_end' => $month->endOfMonth()->toDateString(),
                            'period_type' => 'monthly', 'value' => $unavailable ? null : str_replace(['$', ',', '%'], '', $value),
                            'value_status' => $unavailable ? 'unavailable' : (isset($estimatedMetrics[$key]) ? 'estimated' : 'reported'),
                            'created_at' => now(), 'updated_at' => now(),
                        ];
                    }
                }
            }
            $correctionKeys = [];
            foreach ($result['corrected_district_totals'] ?? [] as $correction) {
                $location = $correction['location'] ?? null;
                $metric = $correction['metric'] ?? null;
                $value = $correction['value'] ?? null;
                $published = $correction['published_value'] ?? null;
                $sourcePage = $correction['source_page'] ?? null;
                if (! is_string($location) || ! preg_match('/^[ECNW]-?\d{1,2}$/i', $location)
                    || ! is_string($metric) || ! in_array($metric, ['sales', 'dollar_volume', 'average_price', 'active_listings'], true)
                    || isset($correctionKeys[$location][$metric])
                    || ! is_string($value) || ! preg_match('/^\d+(?:\.\d+)?$/', $value)
                    || ! is_string($published) || ! preg_match('/^\$?[\d,]+(?:\.\d+)?%?$/', $published)
                    || ! is_int($sourcePage) || $sourcePage < 1
                    || ! is_string($correction['reason'] ?? null) || trim($correction['reason']) === '') {
                    throw new RuntimeException('The extractor returned invalid district correction evidence.');
                }
                $correctionKeys[$location][$metric] = true;
                $originals = DB::table('market_statistics')
                    ->join('metric_definitions', 'metric_definitions.id', '=', 'market_statistics.metric_definition_id')
                    ->where('market_statistics.report_id', $report->id)
                    ->where('market_statistics.source_table', 'legacy_single_family_districts')
                    ->where('market_statistics.source_location_label', $location)
                    ->where('market_statistics.source_page', $sourcePage)
                    ->where('metric_definitions.code', $metric)
                    ->select('market_statistics.*')->get();
                if ($originals->count() !== 1 || $originals->first()->value === null
                    || (float) $originals->first()->value !== (float) str_replace(['$', ',', '%'], '', $published)) {
                    throw new RuntimeException('A district correction does not match its stored published value.');
                }
                $original = $originals->first();
                $correctionStatistics[] = [
                    'report_id' => $report->id, 'location_id' => $original->location_id,
                    'data_source_id' => $original->data_source_id,
                    'metric_definition_id' => $original->metric_definition_id, 'source_page' => $sourcePage,
                    'source_table' => 'legacy_single_family_districts_property_estimates',
                    'source_location_label' => $location, 'source_metric_label' => 'Property-derived estimate: '.$original->source_metric_label,
                    'population_scope' => 'single_family_residential',
                    'period_start' => $month->toDateString(), 'period_end' => $month->endOfMonth()->toDateString(),
                    'period_type' => 'monthly', 'value' => $value, 'value_status' => 'estimated',
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            $result['extraction_warnings'] = $warnings;
            DB::table('report_sections')->insert([
                'report_id' => $report->id, 'source_page' => min($pages),
                'section_type' => 'legacy_single_family_properties', 'heading' => 'Single-family property breakdowns',
                'content' => json_encode($result, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (array_chunk($statistics, 500) as $chunk) {
                DB::table('market_statistics')->insert($chunk);
            }
            foreach (array_chunk($correctionStatistics, 500) as $chunk) {
                DB::table('market_statistics')->insert($chunk);
            }

            return [$estimatedCount, $inferredCount];
        });
        if ($estimatedCount > 0) {
            $this->warn("{$report->reporting_month}: {$estimatedCount} estimated property cell(s); see section content for source text and evidence.");
        }
        if ($inferredCount > 0) {
            $this->warn("{$report->reporting_month}: {$inferredCount} inferred district row(s); see section content for source labels and evidence.");
        }
        if ($corrections !== []) {
            $this->warn("{$report->reporting_month}: ".count($corrections).' property-derived district estimate(s); published totals remain unchanged.');
        }
        $this->info("{$report->reporting_month}: imported single-family property breakdowns.");
    }
}
