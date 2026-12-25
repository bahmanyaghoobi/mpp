<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebHistoricalTables extends Command
{
    protected $signature = 'market:import-trreb-historical
        {--from=2015-01 : First reporting month}
        {--to=2026-11 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}';

    protected $description = 'Import historical sales and average-price tables from archived TRREB reports';

    private const METRICS = [
        'sales' => ['Sales', 'count'],
        'average_price' => ['Average Price', 'CAD'],
    ];

    /**
     * Import historical tables while retaining each report's revisions.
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
     * Validate the source PDF and persist the historical page transactionally.
     *
     * @param  object  $report
     * @return void
     */
    private function importReport(object $report): void
    {
        $month = CarbonImmutable::parse($report->reporting_month)->startOfMonth();
        $reportingMonth = $month->format('Y-m');
        $pageNumber = $reportingMonth >= '2011-07' && $reportingMonth <= '2012-01' ? 25 : 27;
        $existing = DB::table('report_sections')->where('report_id', $report->id)
            ->where('section_type', 'historical_statistics')->orderBy('source_page')->pluck('source_page')->all();
        if ($existing === [$pageNumber]) {
            $this->line("{$report->reporting_month}: historical tables already imported.");

            return;
        }
        if ($existing !== []) {
            throw new RuntimeException('Partial or duplicate historical sections require investigation.');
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
        $process = Process::timeout(120)->run([
            $this->option('python') ?: base_path('.venv/bin/python'),
            base_path('scripts/extract_trreb_historical_tables.py'),
            $path, $month->format('Y'), $month->format('n'),
        ]);
        if (! $process->successful()) {
            throw new RuntimeException('PDF extraction failed: '.trim($process->errorOutput()));
        }
        $page = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($page) || ($page['page'] ?? null) !== $pageNumber
            || empty($page['annual']) || empty($page['monthly'])) {
            throw new RuntimeException('The extractor returned an invalid historical page.');
        }

        DB::transaction(function () use ($report, $month, $page, $pageNumber): void {
            $metricIds = [];
            foreach (self::METRICS as $code => [$name, $unit]) {
                $metricIds[$code] = DB::table('metric_definitions')->where('code', $code)->value('id')
                    ?? DB::table('metric_definitions')->insertGetId([
                        'code' => $code, 'name' => $name, 'unit' => $unit,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
            }
            DB::table('report_sections')->insert([
                'report_id' => $report->id, 'source_page' => $pageNumber,
                'section_type' => 'historical_statistics', 'heading' => 'Historical sales and average prices',
                'content' => json_encode($page, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $statistics = [];
            foreach (['annual', 'monthly'] as $table) {
                foreach ($page[$table] as $row) {
                    if (! is_int($row['year'] ?? null) || $row['year'] < 1900 || $row['year'] > $month->year
                        || ! is_string($row['label'] ?? null) || count($row['values'] ?? []) !== 2
                        || ! in_array($row['period_type'] ?? null, ['annual', 'monthly', 'year_to_date'], true)
                        || ($row['period_type'] === 'monthly'
                            && (! is_int($row['month'] ?? null) || $row['month'] < 1 || $row['month'] > 12))
                        || ($row['period_type'] !== 'monthly' && ($row['month'] ?? null) !== null)
                        || ($row['period_type'] === 'year_to_date' && $row['year'] !== $month->year)) {
                        throw new RuntimeException('The extractor returned an invalid historical row.');
                    }
                    $start = CarbonImmutable::create($row['year'], $row['month'] ?? 1, 1, 0, 0, 0);
                    $end = match ($row['period_type']) {
                        'monthly' => $start->endOfMonth(),
                        'annual' => $start->endOfYear(),
                        'year_to_date' => $month->endOfMonth(),
                    };
                    foreach (array_keys(self::METRICS) as $index => $code) {
                        $value = $row['values'][$index];
                        $unavailable = $value === null || in_array($value, ['-', '–', '—'], true);
                        if (! $unavailable && (! is_string($value) || ! preg_match('/^\$?[\d,]+$/', $value))) {
                            throw new RuntimeException('The extractor returned an invalid historical value.');
                        }
                        $statistics[] = [
                            'report_id' => $report->id, 'metric_definition_id' => $metricIds[$code],
                            'source_page' => $pageNumber, 'source_table' => 'historical_'.$table,
                            'source_location_label' => 'Not specified',
                            'source_metric_label' => self::METRICS[$code][0],
                            'population_scope' => 'existing_home_transactions',
                            'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
                            'period_type' => $row['period_type'],
                            'value' => $unavailable ? null : str_replace(['$', ','], '', $value),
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
        $this->info("{$report->reporting_month}: imported historical tables.");
    }
}
