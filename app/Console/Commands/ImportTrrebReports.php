<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebReports extends Command
{
    protected $signature = 'market:import-trreb
        {--from=2020-01 : First reporting month}
        {--to=2026-11 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}';

    protected $description = 'Archive TRREB reports and import validated property tables';

    private const METRICS = [
        ['sales', 'Sales', 'count'],
        ['dollar_volume', 'Dollar Volume', 'CAD'],
        ['average_price', 'Average Price', 'CAD'],
        ['median_price', 'Median Price', 'CAD'],
        ['new_listings', 'New Listings', 'count'],
        ['active_listings', 'Active Listings', 'count'],
        ['average_sale_to_list_ratio', 'Avg. SP/LP', 'percent'],
        ['average_ldom', 'Avg. LDOM', 'days'],
    ];

    private const PROPERTY_TYPES = [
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

    /**
     * Import each requested reporting month and report any failures.
     *
     * @return int
     */
    public function handle(): int
    {
        try {
            $start = $this->month((string) $this->option('from'));
            $end = $this->month((string) $this->option('to'));
            if ($start->greaterThan($end)) {
                throw new RuntimeException('The first month must not be after the last month.');
            }
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $failures = 0;
        for ($month = $start; $month->lessThanOrEqualTo($end); $month = $month->addMonth()) {
            try {
                $this->importMonth($month);
            } catch (Throwable $exception) {
                $failures++;
                $this->error($month->format('Y-m').': '.$exception->getMessage());
            }
        }

        $this->info("Finished with {$failures} failed or archive-only report(s). Other report sections are not yet imported.");

        return $failures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Parse and validate a year-month option.
     *
     * @param  string  $value
     * @return CarbonImmutable
     */
    private function month(string $value): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            throw new RuntimeException("Invalid reporting month: {$value}");
        }

        return CarbonImmutable::createFromFormat('!Y-m', $value);
    }

    /**
     * Download and archive one report, then import its property tables.
     *
     * @param  CarbonImmutable  $month
     * @return void
     */
    private function importMonth(CarbonImmutable $month): void
    {
        $url = 'https://trreb.ca/wp-content/files/market-stats/market-watch/mw'.$month->format('ym').'.pdf';
        $response = Http::timeout(60)->retry(2, 500)->get($url)->throw();
        $content = $response->body();
        if (! str_starts_with($content, '%PDF-')) {
            throw new RuntimeException('The response is not a PDF.');
        }

        $hash = hash('sha256', $content);
        $path = 'market-reports/trreb/'.$month->format('Y/m')."/{$hash}.pdf";
        $disk = Storage::disk('local');
        if (! $disk->exists($path) && ! $disk->put($path, $content)) {
            throw new RuntimeException("Unable to save the PDF at {$path}.");
        }
        if (hash_file('sha256', $disk->path($path)) !== $hash) {
            throw new RuntimeException("Saved PDF checksum does not match: {$path}");
        }

        $this->runExtractor($disk->path($path), $month, true);

        $report = DB::table('reports')
            ->where('publisher', 'TRREB')
            ->whereDate('reporting_month', $month->toDateString())
            ->where('content_sha256', $hash)
            ->first();

        if ($report && $report->import_status === 'property_tables_imported') {
            $this->line($month->format('Y-m').': already imported (other sections pending).');

            return;
        }

        if (! $report) {
            $reportId = DB::table('reports')->insertGetId([
                'publisher' => 'TRREB',
                'reporting_month' => $month->toDateString(),
                'source_url' => $url,
                'content_sha256' => $hash,
                'storage_disk' => 'local',
                'storage_path' => $path,
                'import_status' => 'archived',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $reportId = $report->id;
        }

        $rows = $this->runExtractor($disk->path($path), $month, false);
        $this->storeStatistics($reportId, $month, $rows);
        $this->info($month->format('Y-m').': archived; imported '.count($rows).' property table rows (other sections pending).');
    }

    /**
     * Run the PDF validator or property-table extractor.
     *
     * @param  string  $path
     * @param  CarbonImmutable  $month
     * @param  bool  $validate
     * @return array
     */
    private function runExtractor(string $path, CarbonImmutable $month, bool $validate): array
    {
        $python = $this->option('python') ?: base_path('.venv/bin/python');
        $command = [$python, base_path('scripts/extract_trreb_property_tables.py'), $path, $month->format('Y'), $month->format('n')];
        if ($validate) {
            $command[] = '--validate';
        }
        $process = Process::timeout(120)->run($command);
        if (! $process->successful()) {
            throw new RuntimeException('PDF '.($validate ? 'validation' : 'extraction').' failed: '.trim($process->errorOutput()));
        }
        if (trim($process->errorOutput()) !== '') {
            $this->warn(trim($process->errorOutput()));
        }

        $data = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data) || (! $validate && count($data) === 0)) {
            throw new RuntimeException('The PDF extractor returned an invalid result.');
        }

        return $data;
    }

    /**
     * Persist the extracted cells as individual statistics in one transaction.
     *
     * @param  int  $reportId
     * @param  CarbonImmutable  $month
     * @param  array  $rows
     * @return void
     */
    private function storeStatistics(int $reportId, CarbonImmutable $month, array $rows): void
    {
        DB::transaction(function () use ($reportId, $month, $rows): void {
            $metricIds = [];
            foreach (self::METRICS as [$code, $name, $unit]) {
                $metricIds[] = DB::table('metric_definitions')->where('code', $code)->value('id')
                    ?? DB::table('metric_definitions')->insertGetId([
                        'code' => $code, 'name' => $name, 'unit' => $unit, 'created_at' => now(), 'updated_at' => now(),
                    ]);
            }
            $domId = DB::table('metric_definitions')->where('code', 'average_dom')->value('id')
                ?? DB::table('metric_definitions')->insertGetId([
                    'code' => 'average_dom', 'name' => 'Avg. DOM', 'unit' => 'days', 'created_at' => now(), 'updated_at' => now(),
                ]);
            $propertyIds = [];
            foreach (self::PROPERTY_TYPES as $code => $name) {
                $propertyIds[$code] = DB::table('property_types')->where('code', $code)->value('id')
                    ?? DB::table('property_types')->insertGetId([
                        'code' => $code, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
                    ]);
            }

            $statistics = [];
            foreach ($rows as $row) {
                if (! isset($propertyIds[$row['property_code']]) || count($row['values']) !== count(self::METRICS)
                    || ! in_array($row['days_metric'] ?? null, ['average_dom', 'average_ldom'], true)) {
                    throw new RuntimeException('The PDF extractor returned an invalid property row.');
                }
                foreach (self::METRICS as $index => [, $label]) {
                    $raw = $row['values'][$index];
                    $unavailable = $raw === null || in_array($raw, ['-', '–', '—'], true);
                    $statistics[] = [
                        'report_id' => $reportId,
                        'property_type_id' => $propertyIds[$row['property_code']],
                        'metric_definition_id' => $index === 7 && $row['days_metric'] === 'average_dom' ? $domId : $metricIds[$index],
                        'source_page' => $row['page'],
                        'source_table' => 'Existing home transactions by property type',
                        'source_location_label' => $row['location'],
                        'source_property_type_label' => $row['property_label'],
                        'source_metric_label' => match (true) {
                            $index === 0 => $row['sales_label'],
                            $index === 7 && $row['days_metric'] === 'average_dom' => 'Avg. DOM',
                            default => $label,
                        },
                        'population_scope' => 'existing_home_transactions',
                        'period_start' => $month->toDateString(),
                        'period_end' => $month->endOfMonth()->toDateString(),
                        'period_type' => 'monthly',
                        'value' => $unavailable ? null : str_replace(['$', ',', '%'], '', $raw),
                        'value_status' => $unavailable ? 'unavailable' : 'reported',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }
            foreach (array_chunk($statistics, 500) as $chunk) {
                DB::table('market_statistics')->insert($chunk);
            }
            DB::table('reports')->where('id', $reportId)->update([
                'import_status' => 'property_tables_imported',
                'imported_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }
}
