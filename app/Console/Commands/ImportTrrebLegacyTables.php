<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebLegacyTables extends Command
{
    protected $signature = 'market:import-trreb-legacy
        {--from=1996-01 : First reporting month}
        {--to=2011-06 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}';

    protected $description = 'Import validated historical single-family district tables';

    private const METRICS = [
        'listed' => ['legacy_listed_during_month', 'Listed', 'count'],
        'reruns' => ['legacy_reruns', 'Re-runs', 'count'],
        'active_listings' => ['active_listings', 'Active', 'count'],
        'new_listings' => ['new_listings', 'New', 'count'],
        'sales' => ['sales', 'Sales', 'count'],
        'dollar_volume' => ['dollar_volume', 'Dollar Volume', 'CAD'],
        'average_price' => ['average_price', 'Average Price', 'CAD'],
        'median_price' => ['median_price', 'Median Price', 'CAD'],
        'average_dom' => ['average_dom', 'Avg. DOM', 'days'],
        'average_sale_to_list_ratio' => ['average_sale_to_list_ratio', 'Avg. %List', 'percent'],
    ];

    private const COLUMN_LAYOUTS = [
        ['listed', 'reruns', 'sales', 'dollar_volume', 'average_price', 'median_price'],
        ['active_listings', 'new_listings', 'sales', 'dollar_volume', 'average_price', 'median_price', 'average_dom', 'average_sale_to_list_ratio'],
        ['new_listings', 'active_listings', 'sales', 'dollar_volume', 'average_price', 'median_price', 'average_dom', 'average_sale_to_list_ratio'],
    ];

    /**
     * Import archived reports in the requested date range.
     *
     * @return int
     */
    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $from)
            || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $to) || $from > $to) {
            $this->error('Provide a valid ordered range of reporting months.');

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
     * Verify the archived PDF and save its district table observations.
     *
     * @param  object  $report
     * @return void
     */
    private function importReport(object $report): void
    {
        $existing = DB::table('report_sections')->where('report_id', $report->id)
            ->where('section_type', 'legacy_single_family_districts')->count();
        if ($existing === 1) {
            $this->line("{$report->reporting_month}: legacy district tables already imported.");

            return;
        }
        if ($existing !== 0) {
            throw new RuntimeException('Duplicate legacy district sections require investigation.');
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
        $process = Process::timeout(120)->run([
            $this->option('python') ?: base_path('.venv/bin/python'),
            base_path('scripts/extract_trreb_legacy_tables.py'),
            $path, $month->format('Y'), $month->format('n'),
        ]);
        if (! $process->successful()) {
            throw new RuntimeException('PDF extraction failed: '.trim($process->errorOutput()));
        }
        if (trim($process->errorOutput()) !== '') {
            $this->warn(trim($process->errorOutput()));
        }
        $result = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($result) || ! is_array($result['tables'] ?? null) || empty($result['tables'])) {
            throw new RuntimeException('The extractor returned invalid legacy district tables.');
        }

        DB::transaction(function () use ($report, $month, $result): void {
            $metricIds = [];
            $statistics = [];
            $pages = [];
            $locations = [];
            foreach ($result['tables'] as $table) {
                if (! is_int($table['page'] ?? null) || $table['page'] < 1
                    || in_array($table['page'], $pages, true)
                    || ! in_array($table['metrics'] ?? null, self::COLUMN_LAYOUTS, true)
                    || ! is_array($table['rows'] ?? null) || empty($table['rows'])) {
                    throw new RuntimeException('The extractor returned an invalid district table.');
                }
                $pages[] = $table['page'];
                foreach ($table['metrics'] as $key) {
                    if (! isset($metricIds[$key])) {
                        [$code, $name, $unit] = self::METRICS[$key];
                        $metricIds[$key] = DB::table('metric_definitions')->where('code', $code)->value('id')
                            ?? DB::table('metric_definitions')->insertGetId([
                                'code' => $code, 'name' => $name, 'unit' => $unit,
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                    }
                }
                foreach ($table['rows'] as $row) {
                    if (! is_string($row['location'] ?? null) || ! preg_match('/^[ECNW]-?\d{1,2}$/i', $row['location'])
                        || in_array($row['location'], $locations, true)
                        || ! is_array($row['values'] ?? null) || count($row['values']) !== count($table['metrics'])) {
                        throw new RuntimeException('The extractor returned an invalid or duplicate district row.');
                    }
                    $locations[] = $row['location'];
                    foreach ($table['metrics'] as $index => $key) {
                        $value = $row['values'][$index];
                        $unavailable = $value === null || (is_string($value) && in_array(strtoupper($value), ['-', '–', '—', 'N/A'], true));
                        if (! $unavailable && (! is_string($value) || ! preg_match('/^\$?[\d,]+(?:\.\d+)?%?$/', $value))) {
                            throw new RuntimeException('The extractor returned an invalid district value.');
                        }
                        $statistics[] = [
                            'report_id' => $report->id, 'metric_definition_id' => $metricIds[$key],
                            'source_page' => $table['page'], 'source_table' => 'legacy_single_family_districts',
                            'source_location_label' => $row['location'], 'source_metric_label' => self::METRICS[$key][1],
                            'population_scope' => 'single_family_residential',
                            'period_start' => $month->toDateString(), 'period_end' => $month->endOfMonth()->toDateString(),
                            'period_type' => 'monthly', 'value' => $unavailable ? null : str_replace(['$', ',', '%'], '', $value),
                            'value_status' => $unavailable ? 'unavailable' : 'reported',
                            'created_at' => now(), 'updated_at' => now(),
                        ];
                    }
                }
            }
            DB::table('report_sections')->insert([
                'report_id' => $report->id, 'source_page' => min($pages),
                'section_type' => 'legacy_single_family_districts', 'heading' => 'Single-family district statistics',
                'content' => json_encode($result, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (array_chunk($statistics, 500) as $chunk) {
                DB::table('market_statistics')->insert($chunk);
            }
            if ($report->import_status === 'archived') {
                DB::table('reports')->where('id', $report->id)->update([
                    'import_status' => 'legacy_district_tables_imported',
                    'imported_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $this->info("{$report->reporting_month}: imported single-family district tables.");
    }
}
