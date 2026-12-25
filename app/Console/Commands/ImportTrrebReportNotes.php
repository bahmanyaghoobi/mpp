<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportTrrebReportNotes extends Command
{
    protected $signature = 'market:import-trreb-notes
        {--from=2015-01 : First reporting month}
        {--to=2026-11 : Last reporting month}
        {--python= : Python interpreter with PyMuPDF installed}';

    protected $description = 'Import numbered notes from archived TRREB reports';

    /**
     * Import numbered source notes from the requested archived reports.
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
     * Validate the source PDF and store its numbered notes.
     *
     * @param  object  $report
     * @return void
     */
    private function importReport(object $report): void
    {
        $month = CarbonImmutable::parse($report->reporting_month)->startOfMonth();
        $reportingMonth = $month->format('Y-m');
        $pageNumber = $reportingMonth >= '2011-07' && $reportingMonth <= '2012-01' ? 25 : 27;
        $requiredNotes = $reportingMonth >= '2011-07' && $reportingMonth <= '2011-10' ? 7 : 9;
        $existing = DB::table('report_sections')->where('report_id', $report->id)
            ->where('section_type', 'report_notes')->orderBy('source_page')->pluck('source_page')->all();
        if ($existing === [$pageNumber]) {
            $this->line("{$report->reporting_month}: report notes already imported.");

            return;
        }
        if ($existing !== []) {
            throw new RuntimeException('Partial or duplicate report notes require investigation.');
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
            base_path('scripts/extract_trreb_report_notes.py'),
            $path, $month->format('Y'), $month->format('n'),
        ]);
        if (! $process->successful()) {
            throw new RuntimeException('PDF extraction failed: '.trim($process->errorOutput()));
        }
        $page = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($page) || ($page['page'] ?? null) !== $pageNumber || ! is_array($page['notes'] ?? null)) {
            throw new RuntimeException('The extractor returned an invalid report notes section.');
        }
        $numbers = [];
        foreach ($page['notes'] as $note) {
            if (! is_int($note['number'] ?? null) || $note['number'] < 1 || $note['number'] > 10
                || ! is_string($note['text'] ?? null) || trim($note['text']) === ''
                || in_array($note['number'], $numbers, true)) {
                throw new RuntimeException('The extractor returned an invalid or duplicate note.');
            }
            $numbers[] = $note['number'];
        }
        if (array_diff(range(1, $requiredNotes), $numbers)) {
            throw new RuntimeException('The extractor returned incomplete report notes.');
        }
        DB::table('report_sections')->insert([
            'report_id' => $report->id, 'source_page' => $pageNumber,
            'section_type' => 'report_notes', 'heading' => 'Notes',
            'content' => json_encode($page, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->info("{$report->reporting_month}: imported report notes.");
    }
}
