<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebPriceRanges extends Command
{
    protected $signature = 'market:import-trreb-price-ranges
        {--from=2015-01 : First reporting month}
        {--to=2026-11 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}';

    protected $description = 'Import price-range tables from archived TRREB reports';

    private const TYPES = [
        'detached' => 'Detached',
        'semi_detached' => 'Semi-Detached',
        'att_row_townhouse' => 'Att/Row/Townhouse',
        'condo_townhouse' => 'Condo Townhouse',
        'condo_apartment' => 'Condo Apartment',
        'link' => 'Link',
        'co_op_apartment' => 'Co-Op Apartment',
        'detached_condo' => 'Detached Condo',
        'co_ownership_apartment' => 'Co-Ownership Apartment',
    ];

    private const METRICS = [
        'sales' => ['Sales', 'count'],
        'share_of_sales' => ['Share of Total Sales', 'percent'],
        'average_price' => ['Average Price', 'CAD'],
    ];

    /**
     * Import price-range tables for the requested archived reports.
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
     * Validate the archived PDF and save both tables atomically.
     *
     * @param  object  $report
     * @return void
     */
    private function importReport(object $report): void
    {
        $sectionTypes = ['price_range_monthly', 'price_range_year_to_date'];
        $existing = DB::table('report_sections')->where('report_id', $report->id)
            ->whereIn('section_type', $sectionTypes)->orderBy('section_type')->pluck('section_type')->all();
        if ($existing === $sectionTypes) {
            $this->line("{$report->reporting_month}: price-range tables already imported.");

            return;
        }
        if ($existing !== []) {
            throw new RuntimeException('Partial or duplicate price-range sections require investigation.');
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
            base_path('scripts/extract_trreb_price_ranges.py'),
            $path, $month->format('Y'), $month->format('n'),
        ]);
        if (! $process->successful()) {
            throw new RuntimeException('PDF extraction failed: '.trim($process->errorOutput()));
        }
        $pages = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($pages) || array_column($pages, 'period_type') !== ['monthly', 'year_to_date']) {
            throw new RuntimeException('The extractor returned an invalid set of price-range tables.');
        }

        DB::transaction(function () use ($report, $month, $pages): void {
            $typeIds = [];
            foreach (self::TYPES as $code => $name) {
                $typeIds[$code] = DB::table('property_types')->where('code', $code)->value('id')
                    ?? DB::table('property_types')->insertGetId([
                        'code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
                    ]);
            }
            $metricIds = [];
            foreach (self::METRICS as $code => [$name, $unit]) {
                $metricCode = $code === 'share_of_sales' ? 'share_of_total_sales' : $code;
                $metricIds[$code] = DB::table('metric_definitions')->where('code', $metricCode)->value('id')
                    ?? DB::table('metric_definitions')->insertGetId([
                        'code' => $metricCode, 'name' => $name, 'unit' => $unit,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
            }
            $statistics = [];
            foreach ($pages as $page) {
                if (($page['page'] ?? null) !== 2
                    || ($page['property_codes'] ?? null) !== [...array_keys(self::TYPES), 'total']
                    || count($page['property_labels'] ?? []) !== 10 || empty($page['rows'])
                    || ! is_array($page['warnings'] ?? null)
                    || array_keys($page['summaries'] ?? []) !== array_keys(self::METRICS)) {
                    throw new RuntimeException('The extractor returned an invalid price-range table.');
                }
                $sectionType = 'price_range_'.$page['period_type'];
                DB::table('report_sections')->insert([
                    'report_id' => $report->id, 'source_page' => 2,
                    'section_type' => $sectionType, 'heading' => 'Sales by price range and house type',
                    'content' => json_encode($page, JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($page['rows'] as $row) {
                    if (! is_int($row['lower'] ?? null) || $row['lower'] < 0
                        || (! is_int($row['upper'] ?? null) && ($row['upper'] ?? null) !== null)
                        || ! is_string($row['label'] ?? null) || count($row['values'] ?? []) !== 10) {
                        throw new RuntimeException('The extractor returned an invalid price range.');
                    }
                    $query = DB::table('price_ranges')->where('currency', 'CAD')->where('lower_bound', $row['lower']);
                    $row['upper'] === null ? $query->whereNull('upper_bound') : $query->where('upper_bound', $row['upper']);
                    $rangeId = $query->value('id') ?? DB::table('price_ranges')->insertGetId([
                        'currency' => 'CAD', 'lower_bound' => $row['lower'], 'upper_bound' => $row['upper'],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    foreach ($page['property_codes'] as $index => $code) {
                        $statistics[] = $this->statistic(
                            $report->id, $month, $page, $typeIds, $metricIds, $index, 'sales',
                            $row['values'][$index], $rangeId, $row['label']
                        );
                    }
                }
                foreach ($page['summaries'] as $metric => $values) {
                    if (count($values) !== 10) {
                        throw new RuntimeException('The extractor returned an invalid price-range summary.');
                    }
                    foreach ($page['property_codes'] as $index => $code) {
                        $statistics[] = $this->statistic(
                            $report->id, $month, $page, $typeIds, $metricIds, $index, $metric, $values[$index]
                        );
                    }
                }
            }
            foreach (array_chunk($statistics, 500) as $chunk) {
                DB::table('market_statistics')->insert($chunk);
            }
        });
        foreach ($pages as $page) {
            foreach ($page['warnings'] as $warning) {
                $this->warn("{$report->reporting_month} {$page['period_type']}: {$warning}");
            }
        }
        $this->info("{$report->reporting_month}: imported price-range tables.");
    }

    /**
     * Build a statistic while retaining its source labels and missing-value status.
     *
     * @param  int  $reportId
     * @param  CarbonImmutable  $month
     * @param  array  $page
     * @param  array  $typeIds
     * @param  array  $metricIds
     * @param  int  $index
     * @param  string  $metric
     * @param  string|null  $value
     * @param  int|null  $rangeId
     * @param  string|null  $rangeLabel
     * @return array
     */
    private function statistic(
        int $reportId, CarbonImmutable $month, array $page, array $typeIds, array $metricIds,
        int $index, string $metric, ?string $value, ?int $rangeId = null, ?string $rangeLabel = null
    ): array {
        $unavailable = $value === null || in_array($value, ['-', '–', '—'], true);
        if (! $unavailable && ! preg_match('/^\$?[\d,]+(?:\.\d+)?%?$/', $value)) {
            throw new RuntimeException('The extractor returned an invalid price-range value.');
        }
        $code = $page['property_codes'][$index];

        return [
            'report_id' => $reportId, 'property_type_id' => $typeIds[$code] ?? null,
            'metric_definition_id' => $metricIds[$metric], 'price_range_id' => $rangeId,
            'source_page' => 2, 'source_table' => 'price_range_'.$page['period_type'],
            'source_location_label' => 'Not specified',
            'source_property_type_label' => $page['property_labels'][$index],
            'source_price_range_label' => $rangeLabel, 'source_metric_label' => self::METRICS[$metric][0],
            'population_scope' => 'existing_home_transactions',
            'period_start' => ($page['period_type'] === 'monthly' ? $month : $month->startOfYear())->toDateString(),
            'period_end' => $month->endOfMonth()->toDateString(), 'period_type' => $page['period_type'],
            'value' => $unavailable ? null : str_replace(['$', ',', '%'], '', $value),
            'value_status' => $unavailable ? 'unavailable' : 'reported',
            'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
