<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebAllHomeTables extends Command
{
    protected $signature = 'market:import-trreb-all-home
        {--from=2015-01 : First reporting month}
        {--to=2026-11 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}';

    protected $description = 'Import all-home tables from archived TRREB reports';

    private const METRICS = [
        'sales' => ['Sales', 'count'],
        'dollar_volume' => ['Dollar Volume', 'CAD'],
        'average_price' => ['Average Price', 'CAD'],
        'median_price' => ['Median Price', 'CAD'],
        'new_listings' => ['New Listings', 'count'],
        'sales_to_new_listings_trend' => ['SNLR (Trend)', 'percent'],
        'active_listings' => ['Active Listings', 'count'],
        'months_of_inventory_trend' => ['Mos. Inv. (Trend)', 'months'],
        'average_sale_to_list_ratio' => ['Avg. SP/LP', 'percent'],
        'average_dom' => ['Avg. DOM', 'days'],
        'average_ldom' => ['Avg. LDOM', 'days'],
        'average_pdom' => ['Avg. PDOM', 'days'],
    ];

    /**
     * Import each previously archived report and report unsupported layouts.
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
     * Validate the archived PDF and import the four table pages atomically.
     *
     * @param  object  $report
     * @return void
     */
    private function importReport(object $report): void
    {
        $existing = DB::table('report_sections')->where('report_id', $report->id)
            ->whereIn('section_type', ['all_home_monthly', 'all_home_year_to_date'])->count();
        if ($existing === 4) {
            $this->line("{$report->reporting_month}: all-home tables already imported.");

            return;
        }
        if ($existing !== 0) {
            throw new RuntimeException('Partial all-home section records require investigation.');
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
            $python, base_path('scripts/extract_trreb_all_home_tables.py'),
            $path, $month->format('Y'), $month->format('n'),
        ]);
        if (! $process->successful()) {
            throw new RuntimeException('PDF extraction failed: '.trim($process->errorOutput()));
        }
        $pages = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($pages) || count($pages) !== 4) {
            throw new RuntimeException('The extractor returned an invalid set of pages.');
        }

        DB::transaction(function () use ($report, $month, $pages): void {
            $metricIds = [];
            foreach (self::METRICS as $code => [$name, $unit]) {
                $metricIds[$code] = DB::table('metric_definitions')->where('code', $code)->value('id')
                    ?? DB::table('metric_definitions')->insertGetId([
                        'code' => $code, 'name' => $name, 'unit' => $unit,
                        'description' => match ($code) {
                            'sales_to_new_listings_trend' => 'Sales-to-new-listings ratio calculated using a 12-month moving average.',
                            'months_of_inventory_trend' => 'Months of inventory calculated using a 12-month moving average.',
                            default => null,
                        },
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
            }
            $statistics = [];
            foreach ($pages as $page) {
                if (! in_array($page['page'], [3, 4, 5, 6], true)
                    || ! in_array($page['period_type'], ['monthly', 'year_to_date'], true)
                    || empty($page['rows']) || empty($page['metrics'])
                    || (isset($page['metric_labels'])
                        && (! is_array($page['metric_labels']) || count($page['metric_labels']) !== count($page['metrics'])
                            || count(array_filter($page['metric_labels'], fn ($label): bool => is_string($label) && $label !== '')) !== count($page['metrics'])))) {
                    throw new RuntimeException('The extractor returned an invalid page.');
                }
                $type = 'all_home_'.$page['period_type'];
                DB::table('report_sections')->insert([
                    'report_id' => $report->id,
                    'source_page' => $page['page'],
                    'section_type' => $type,
                    'heading' => 'All home types',
                    'content' => json_encode($page, JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($page['rows'] as $row) {
                    if (count($row['values']) !== count($page['metrics'])) {
                        throw new RuntimeException('The extractor returned an invalid row.');
                    }
                    foreach ($page['metrics'] as $index => $code) {
                        if (! isset($metricIds[$code])) {
                            throw new RuntimeException("Unexpected metric: {$code}");
                        }
                        $value = $row['values'][$index];
                        $unavailable = $value === null || in_array($value, ['-', '–', '—'], true);
                        $statistics[] = [
                            'report_id' => $report->id,
                            'metric_definition_id' => $metricIds[$code],
                            'source_page' => $page['page'],
                            'source_table' => $type,
                            'source_location_label' => $row['location'],
                            'source_property_type_label' => 'All Home Types',
                            'source_metric_label' => $page['metric_labels'][$index] ?? self::METRICS[$code][0],
                            'population_scope' => 'existing_home_transactions',
                            'period_start' => ($page['period_type'] === 'monthly' ? $month : $month->startOfYear())->toDateString(),
                            'period_end' => $month->endOfMonth()->toDateString(),
                            'period_type' => $page['period_type'],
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
        $this->info("{$report->reporting_month}: imported all-home monthly and year-to-date tables.");
    }
}
