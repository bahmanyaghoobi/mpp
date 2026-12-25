<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebEconomicIndicators extends Command
{
    protected $signature = 'market:import-trreb-economic
        {--from=2020-01 : First reporting month}
        {--to=2026-11 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}';

    protected $description = 'Import dated economic indicators from archived TRREB reports';

    private const METRICS = [
        'gdp' => ['real_gdp_growth', 'Real GDP Growth'],
        'employment' => ['toronto_employment_growth', 'Toronto Employment Growth'],
        'unemployment' => ['toronto_unemployment_rate', 'Toronto Unemployment Rate'],
        'inflation' => ['inflation_cpi_yoy', 'Inflation (Year-over-Year CPI Growth)'],
        'overnight_rate' => ['bank_of_canada_overnight_rate', 'Bank of Canada Overnight Rate'],
        'prime_rate' => ['prime_rate', 'Prime Rate'],
        'mortgage_fixed_rate' => ['mortgage_fixed_rate', 'Mortgage Fixed Rate'],
    ];

    /**
     * Import dated observations for the requested archived reports.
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
     * Validate the source and persist its economic indicator observations.
     *
     * @param  object  $report
     * @return void
     */
    private function importReport(object $report): void
    {
        $existing = DB::table('report_sections')->where('report_id', $report->id)
            ->where('section_type', 'economic_indicators')->orderBy('source_page')->pluck('source_page')->all();
        if ($existing === [1]) {
            $this->line("{$report->reporting_month}: economic indicators already imported.");

            return;
        }
        if ($existing !== []) {
            throw new RuntimeException('Partial or duplicate economic indicator sections require investigation.');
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
            base_path('scripts/extract_trreb_economic_indicators.py'),
            $path, $month->format('Y'), $month->format('n'),
        ]);
        if (! $process->successful()) {
            throw new RuntimeException('PDF extraction failed: '.trim($process->errorOutput()));
        }
        $page = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($page) || ($page['page'] ?? null) !== 1
            || count($page['observations'] ?? []) !== 9 || ! is_array($page['warnings'] ?? null)) {
            throw new RuntimeException('The extractor returned an invalid economic indicator section.');
        }

        DB::transaction(function () use ($report, $page): void {
            $metricIds = [];
            foreach (self::METRICS as $key => [$code, $name]) {
                $metricIds[$key] = DB::table('metric_definitions')->where('code', $code)->value('id')
                    ?? DB::table('metric_definitions')->insertGetId([
                        'code' => $code, 'name' => $name, 'unit' => 'percent',
                        'description' => match ($key) {
                            'gdp' => 'Quarter-over-quarter GDP growth, annualized, as described in report notes.',
                            'employment' => 'Year-over-year Toronto employment growth, as described in report notes.',
                            default => null,
                        },
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
            }
            DB::table('report_sections')->insert([
                'report_id' => $report->id, 'source_page' => 1,
                'section_type' => 'economic_indicators', 'heading' => 'Economic Indicators',
                'content' => json_encode($page, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $statistics = [];
            $seen = [];
            foreach ($page['observations'] as $row) {
                $code = $row['code'] ?? '';
                $term = $row['term_months'] ?? null;
                $identity = $code.':'.($term ?? '');
                if (! isset($metricIds[$code]) || isset($seen[$identity])
                    || ! is_int($row['year'] ?? null) || $row['year'] < 1900
                    || ! is_int($row['month'] ?? null) || $row['month'] < 1 || $row['month'] > 12
                    || ! is_string($row['label'] ?? null) || ! is_string($row['value'] ?? null)
                    || ! preg_match('/^-?\d+(?:\.\d+)?%$/', $row['value'])
                    || ($code === 'gdp' && (($row['period_type'] ?? null) !== 'quarterly'
                        || ! in_array($row['month'], [1, 4, 7, 10], true)))
                    || ($code !== 'gdp' && ($row['period_type'] ?? null) !== 'monthly')
                    || ($code === 'mortgage_fixed_rate' && ! in_array($term, [12, 36, 60], true))
                    || ($code !== 'mortgage_fixed_rate' && $term !== null)
                    || ! array_key_exists('seasonal_adjustment', $row)
                    || ! in_array($row['seasonal_adjustment'] ?? null, [null, 'seasonally_adjusted'], true)) {
                    throw new RuntimeException('The extractor returned an invalid economic observation.');
                }
                $seen[$identity] = true;
                $start = CarbonImmutable::create($row['year'], $row['month'], 1, 0, 0, 0);
                $end = $row['period_type'] === 'quarterly' ? $start->addMonths(2)->endOfMonth() : $start->endOfMonth();
                $statistics[] = [
                    'report_id' => $report->id, 'metric_definition_id' => $metricIds[$code],
                    'source_page' => 1, 'source_table' => 'economic_indicators',
                    'source_location_label' => in_array($code, ['employment', 'unemployment'], true) ? 'Toronto' : 'Not specified',
                    'source_metric_label' => $row['label'], 'term_months' => $term,
                    'source_term_label' => $term === null ? null : ($term / 12).' Year',
                    'seasonal_adjustment' => $row['seasonal_adjustment'],
                    'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
                    'period_type' => $row['period_type'], 'value' => rtrim($row['value'], '%'),
                    'value_status' => 'reported', 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            DB::table('market_statistics')->insert($statistics);
        });
        foreach ($page['warnings'] as $warning) {
            $this->warn("{$report->reporting_month}: {$warning}");
        }
        $this->info("{$report->reporting_month}: imported economic indicators.");
    }
}
