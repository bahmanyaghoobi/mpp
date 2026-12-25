<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebHpiTables extends Command
{
    protected $signature = 'market:import-trreb-hpi
        {--from=2015-01 : First reporting month}
        {--to=2026-11 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}';

    protected $description = 'Import MLS HPI tables from archived TRREB reports';

    private const METRICS = [
        'hpi_index' => ['HPI Index', 'index'],
        'hpi_benchmark_price' => ['HPI Benchmark Price', 'CAD'],
        'hpi_year_over_year_change' => ['HPI Year-over-Year Change', 'percent'],
    ];

    private const TYPES = [
        'hpi_composite' => 'Composite',
        'hpi_single_family_detached' => 'Single Family Detached',
        'hpi_single_family_attached' => 'Single Family Attached',
        'hpi_townhouse' => 'Townhouse',
        'hpi_apartment' => 'Apartment',
    ];

    /**
     * Import archived HPI tables and report failures for individual reports.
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
                $this->error($report->reporting_month.": {$exception->getMessage()}");
            }
        }
        $this->info("Processed {$reports->count()} report version(s); {$failures} failed.");

        return $failures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Extract and persist both HPI pages as a single transaction.
     *
     * @param  object  $report
     * @return void
     */
    private function importReport(object $report): void
    {
        $existing = DB::table('report_sections')->where('report_id', $report->id)
            ->where('section_type', 'hpi')->orderBy('source_page')->pluck('source_page')->all();
        if ($existing === [25, 26]) {
            $this->line("{$report->reporting_month}: HPI tables already imported.");

            return;
        }
        if ($existing !== []) {
            throw new RuntimeException('Partial or duplicate HPI section records require investigation.');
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
        $python = $this->option('python') ?: base_path('.venv/bin/python');
        $process = Process::timeout(120)->run([
            $python, base_path('scripts/extract_trreb_hpi_tables.py'),
            $path, $month->format('Y'), $month->format('n'),
        ]);
        if (! $process->successful()) {
            throw new RuntimeException('PDF extraction failed: '.trim($process->errorOutput()));
        }
        $pages = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($pages) || array_column($pages, 'page') !== [25, 26]) {
            throw new RuntimeException('The extractor returned an invalid set of HPI pages.');
        }

        DB::transaction(function () use ($report, $month, $pages): void {
            $scheme = DB::table('property_type_schemes')->where('code', 'trreb_hpi')->value('id')
                ?? DB::table('property_type_schemes')->insertGetId([
                    'code' => 'trreb_hpi', 'name' => 'TRREB MLS HPI',
                    'description' => 'MLS HPI property groupings, distinct from sales table property types.',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            $typeIds = [];
            foreach (self::TYPES as $code => $name) {
                $existingType = DB::table('property_types')->where('code', $code)->first();
                if ($existingType && (int) $existingType->property_type_scheme_id !== (int) $scheme) {
                    throw new RuntimeException("Property type {$code} belongs to another scheme.");
                }
                $typeIds[$code] = $existingType->id ?? DB::table('property_types')->insertGetId([
                    'code' => $code, 'name' => $name, 'property_type_scheme_id' => $scheme,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $metricIds = [];
            foreach (self::METRICS as $code => [$name, $unit]) {
                $metricIds[$code] = DB::table('metric_definitions')->where('code', $code)->value('id')
                    ?? DB::table('metric_definitions')->insertGetId([
                        'code' => $code, 'name' => $name, 'unit' => $unit,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
            }
            $statistics = [];
            foreach ($pages as $page) {
                if (($page['period_type'] ?? null) !== 'monthly'
                    || ($page['metrics'] ?? null) !== array_keys(self::METRICS) || empty($page['rows'])) {
                    throw new RuntimeException('The extractor returned an invalid HPI page.');
                }
                DB::table('report_sections')->insert([
                    'report_id' => $report->id, 'source_page' => $page['page'],
                    'section_type' => 'hpi', 'heading' => 'MLS Home Price Index',
                    'content' => json_encode($page, JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $seen = [];
                foreach ($page['rows'] as $row) {
                    $code = $row['property_code'] ?? '';
                    $location = $row['location'] ?? '';
                    if (! isset($typeIds[$code]) || $row['property_label'] !== self::TYPES[$code]
                        || ! is_string($location) || $location === '' || count($row['values']) !== 3
                        || isset($seen[$location][$code])) {
                        throw new RuntimeException('The extractor returned an invalid or duplicate HPI row.');
                    }
                    $seen[$location][$code] = true;
                    foreach (array_keys(self::METRICS) as $index => $metric) {
                        $value = $row['values'][$index];
                        $unavailable = $value === null || in_array($value, ['-', '–', '—'], true);
                        if (! $unavailable && (! is_string($value)
                            || ! preg_match('/^-?\$?[\d,]+(?:\.\d+)?%?$/', $value))) {
                            throw new RuntimeException('The extractor returned an invalid HPI value.');
                        }
                        $statistics[] = [
                            'report_id' => $report->id, 'property_type_id' => $typeIds[$code],
                            'metric_definition_id' => $metricIds[$metric], 'source_page' => $page['page'],
                            'source_table' => 'hpi', 'source_location_label' => $location,
                            'source_property_type_label' => $row['property_label'],
                            'source_metric_label' => self::METRICS[$metric][0],
                            'period_start' => $month->toDateString(),
                            'period_end' => $month->endOfMonth()->toDateString(), 'period_type' => 'monthly',
                            'value' => $unavailable ? null : str_replace(['$', ',', '%'], '', $value),
                            'value_status' => $unavailable ? 'unavailable' : 'reported',
                            'created_at' => now(), 'updated_at' => now(),
                        ];
                    }
                }
            }
            foreach (array_chunk($statistics, 500) as $chunk) {
                DB::table('market_statistics')->insert($chunk);
            }
        });
        $this->info("{$report->reporting_month}: imported HPI tables.");
    }
}
