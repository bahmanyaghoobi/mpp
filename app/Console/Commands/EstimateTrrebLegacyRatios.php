<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class EstimateTrrebLegacyRatios extends Command
{
    protected $signature = 'market:estimate-trreb-legacy-ratios
        {--from=1996-01 : First reporting month}
        {--to=2011-06 : Last reporting month}';

    protected $description = 'Estimate missing historical sale-to-list ratios from district averages';

    /**
     * Estimate supported missing ratios in already imported reports.
     *
     * @return int
     */
    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $from)
            || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $to)
            || $from < '1996-01' || $to > '2011-06' || $from > $to) {
            $this->error('Provide an ordered range between 1996-01 and 2011-06.');

            return self::FAILURE;
        }

        $reports = DB::table('reports')->where('publisher', 'TRREB')
            ->whereBetween('reporting_month', [$from.'-01', $to.'-01'])
            ->orderBy('reporting_month')->orderBy('id')->get(['id', 'reporting_month']);
        if ($reports->isEmpty()) {
            $this->error('No archived TRREB reports exist in this range.');

            return self::FAILURE;
        }

        $estimated = 0;
        $unavailable = 0;
        $failures = 0;
        foreach ($reports as $report) {
            try {
                [$count, $remaining] = $this->estimateReport($report->id);
                $estimated += $count;
                $unavailable += $remaining;
                if ($count > 0) {
                    $this->info("{$report->reporting_month}: estimated {$count} sale-to-list ratio(s).");
                }
            } catch (Throwable $exception) {
                $failures++;
                $this->error("{$report->reporting_month}: ".$exception->getMessage());
            }
        }
        $this->info("Estimated {$estimated} ratio(s); {$unavailable} remain unavailable; {$failures} report(s) failed.");

        return $failures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Persist supported estimates and their evidence atomically for one report.
     *
     * @param  int  $reportId
     * @return array{int, int}
     */
    private function estimateReport(int $reportId): array
    {
        return DB::transaction(function () use ($reportId): array {
            DB::table('reports')->where('id', $reportId)->lockForUpdate()->first();
            $propertySection = DB::table('report_sections')->where('report_id', $reportId)
                ->where('section_type', 'legacy_single_family_properties')->lockForUpdate()->sole();
            $districtSection = DB::table('report_sections')->where('report_id', $reportId)
                ->where('section_type', 'legacy_single_family_districts')->lockForUpdate()->sole();
            $property = json_decode($propertySection->content, true, 512, JSON_THROW_ON_ERROR);
            $district = json_decode($districtSection->content, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($property['tables'] ?? null) || ! is_array($district['tables'] ?? null)) {
                throw new RuntimeException('Invalid imported section content.');
            }
            if (! array_key_exists('unavailable_cells', $property)) {
                foreach ($property['tables'] as $table) {
                    if (! is_array($table['metrics'] ?? null)
                        || in_array('average_sale_to_list_ratio', $table['metrics'], true)
                        || in_array('legacy_sales_to_active_ratio', $table['metrics'], true)) {
                        throw new RuntimeException('A ratio-bearing section lacks unavailable-cell details.');
                    }
                }

                return [0, 0];
            }
            if (! is_array($property['unavailable_cells'])) {
                throw new RuntimeException('Invalid unavailable-cell details.');
            }

            $estimated = 0;
            $remaining = 0;
            $unavailable = [];
            foreach ($property['unavailable_cells'] as $cell) {
                if (($cell['metric'] ?? null) !== 'average_sale_to_list_ratio') {
                    if (($cell['metric'] ?? null) === 'legacy_sales_to_active_ratio') {
                        $remaining++;
                    }
                    $unavailable[] = $cell;

                    continue;
                }
                $target = $this->findTarget($property['tables'], $cell);
                $estimate = $this->estimateRatio($property['tables'], $district['tables'], $target);
                if ($estimate === null) {
                    $remaining++;
                    $unavailable[] = $cell;

                    continue;
                }

                [$tableIndex, $rowIndex, $ratioIndex] = $target;
                $table = $property['tables'][$tableIndex];
                $row = $table['rows'][$rowIndex];
                $sourceTable = ! empty($row['synthetic_row'])
                    ? 'legacy_single_family_properties_estimated' : 'legacy_single_family_properties';
                $statistics = DB::table('market_statistics')
                    ->join('metric_definitions', 'metric_definitions.id', '=', 'market_statistics.metric_definition_id')
                    ->where('market_statistics.report_id', $reportId)
                    ->where('market_statistics.source_table', $sourceTable)
                    ->where('market_statistics.source_page', $cell['page'])
                    ->where('market_statistics.source_location_label', $cell['location'])
                    ->where('market_statistics.source_property_type_label', $cell['property_label'])
                    ->where('metric_definitions.code', 'average_sale_to_list_ratio')
                    ->select('market_statistics.id', 'market_statistics.value', 'market_statistics.value_status')
                    ->lockForUpdate()->get();
                if ($statistics->count() !== 1 || $statistics->first()->value !== null
                    || $statistics->first()->value_status !== 'unavailable') {
                    throw new RuntimeException('The missing ratio does not match exactly one unavailable statistic.');
                }
                DB::table('market_statistics')->where('id', $statistics->first()->id)->update([
                    'value' => $estimate['value'], 'value_status' => 'estimated', 'updated_at' => now(),
                ]);
                $property['tables'][$tableIndex]['rows'][$rowIndex]['values'][$ratioIndex] = (string) $estimate['value'];
                $property['tables'][$tableIndex]['rows'][$rowIndex]['estimated_cells'][] = [
                    'metric' => 'average_sale_to_list_ratio',
                    'source_text' => ! empty($row['synthetic_row']) ? '(row absent)' : '(blank)',
                    'reason' => 'Estimated by reversing the sales-weighted district average, assuming matching populations and accurate sales counts.',
                    'evidence' => $estimate['evidence'],
                ];
                $estimated++;
            }

            if ($estimated > 0) {
                $property['unavailable_cells'] = $unavailable;
                DB::table('report_sections')->where('id', $propertySection->id)->update([
                    'content' => json_encode($property, JSON_THROW_ON_ERROR), 'updated_at' => now(),
                ]);
            }

            return [$estimated, $remaining];
        });
    }

    /**
     * Find the unique property row referenced by an unavailable cell.
     *
     * @param  array  $tables
     * @param  array  $cell
     * @return array{int, int, int}
     */
    private function findTarget(array $tables, array $cell): array
    {
        $matches = [];
        foreach ($tables as $tableIndex => $table) {
            if (($table['property_label'] ?? null) !== ($cell['property_label'] ?? null)) {
                continue;
            }
            $ratioIndex = array_search('average_sale_to_list_ratio', $table['metrics'], true);
            if ($ratioIndex === false) {
                throw new RuntimeException('The property table lacks the sale-to-list metric.');
            }
            foreach ($table['rows'] as $rowIndex => $row) {
                if (($row['location'] ?? null) === ($cell['location'] ?? null)
                    && ($row['source_page'] ?? $table['page']) === ($cell['page'] ?? null)) {
                    $matches[] = [$tableIndex, $rowIndex, $ratioIndex];
                }
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException('The missing ratio does not identify a unique source row.');
        }

        return $matches[0];
    }

    /**
     * Estimate a ratio and its rounding range from the other property rows.
     *
     * @param  array  $tables
     * @param  array  $districtTables
     * @param  array{int, int, int}  $target
     * @return array{value: int, evidence: array}|null
     */
    private function estimateRatio(array $tables, array $districtTables, array $target): ?array
    {
        [$tableIndex, $rowIndex, $ratioIndex] = $target;
        $targetTable = $tables[$tableIndex];
        $targetRow = $targetTable['rows'][$rowIndex];
        if (($targetRow['values'][$ratioIndex] ?? null) !== null) {
            throw new RuntimeException('The section marks a present ratio as unavailable.');
        }
        $salesIndex = array_search('sales', $targetTable['metrics'], true);
        if ($salesIndex === false) {
            throw new RuntimeException('The property table lacks the sales metric.');
        }
        $targetSales = $this->number($targetRow['values'][$salesIndex]);
        if ($targetSales === null || $targetSales <= 0 || floor($targetSales) !== $targetSales) {
            return null;
        }
        $location = $targetRow['inferred_location'] ?? $targetRow['location'];
        $districtRows = [];
        foreach ($districtTables as $table) {
            $salesIndex = array_search('sales', $table['metrics'], true);
            $districtRatioIndex = array_search('average_sale_to_list_ratio', $table['metrics'], true);
            if ($salesIndex === false || $districtRatioIndex === false) {
                continue;
            }
            foreach ($table['rows'] as $row) {
                if ($row['location'] === $location) {
                    $districtRows[] = [$table['page'], $row['values'][$salesIndex], $row['values'][$districtRatioIndex]];
                }
            }
        }
        if (count($districtRows) !== 1) {
            return null;
        }
        [$page, $rawDistrictSales, $rawDistrictRatio] = $districtRows[0];
        $districtSales = $this->number($rawDistrictSales);
        $districtRatio = $this->number($rawDistrictRatio);
        if ($districtSales === null || $districtRatio === null || $districtSales <= 0) {
            return null;
        }
        $totalSales = 0;
        $weightedRatio = 0;
        $uncertainty = $districtSales * $this->roundingHalfUnit($rawDistrictRatio);
        $supporting = [];
        foreach ($tables as $index => $table) {
            $salesIndex = array_search('sales', $table['metrics'], true);
            $otherRatioIndex = array_search('average_sale_to_list_ratio', $table['metrics'], true);
            if ($salesIndex === false || $otherRatioIndex === false) {
                continue;
            }
            foreach ($table['rows'] as $otherIndex => $row) {
                if (($row['inferred_location'] ?? $row['location']) !== $location) {
                    continue;
                }
                $sales = $this->number($row['values'][$salesIndex]);
                if ($sales === null) {
                    continue;
                }
                if ($sales < 0 || floor($sales) !== $sales) {
                    throw new RuntimeException('Invalid property sales count in section content.');
                }
                $totalSales += $sales;
                if ($sales === 0 || ($index === $tableIndex && $otherIndex === $rowIndex)) {
                    continue;
                }
                $rawRatio = $row['values'][$otherRatioIndex];
                $ratio = $this->number($rawRatio);
                if ($ratio === null) {
                    return null;
                }
                $weightedRatio += $sales * $ratio;
                $uncertainty += $sales * $this->roundingHalfUnit($rawRatio);
                $supporting[] = ['property_label' => $table['property_label'], 'sales' => $sales, 'ratio' => $ratio];
            }
        }
        if ($totalSales !== $districtSales) {
            return null;
        }
        $center = ($districtSales * $districtRatio - $weightedRatio) / $targetSales;
        $range = $uncertainty / $targetSales;
        if ($center < 0) {
            return null;
        }

        return [
            'value' => (int) round($center, 0, PHP_ROUND_HALF_UP),
            'evidence' => [
                'district_page' => $page, 'district_sales' => $districtSales, 'district_ratio' => $districtRatio,
                'target_sales' => $targetSales, 'supporting_rows' => $supporting,
                'unrounded_estimate' => round($center, 2),
                'rounding_range_percent' => [round(max(0, $center - $range), 2), round($center + $range, 2)],
                'assumptions' => 'District and property averages represent the same sales-weighted population; sales counts are accurate. Bounds reflect only rounding of reported ratios, not source errors or estimated counts.',
            ],
        ];
    }

    /**
     * Parse a section value while keeping unavailable cells distinct from zero.
     *
     * @param  string|null  $value
     * @return float|null
     */
    private function number(?string $value): ?float
    {
        if ($value === null || in_array(strtoupper($value), ['-', '–', '—', 'N/A'], true)) {
            return null;
        }
        if (! preg_match('/^\$?[\d,]+(?:\.\d+)?%?$/', $value)) {
            throw new RuntimeException('Invalid numeric value in section content.');
        }

        return (float) str_replace(['$', ',', '%'], '', $value);
    }

    /**
     * Return half the published numeric precision as a rounding interval.
     *
     * @param  string  $value
     * @return float
     */
    private function roundingHalfUnit(string $value): float
    {
        $number = rtrim($value, '%');
        $point = strpos($number, '.');
        $decimals = $point === false ? 0 : strlen($number) - $point - 1;

        return 0.5 * (10 ** -$decimals);
    }
}
