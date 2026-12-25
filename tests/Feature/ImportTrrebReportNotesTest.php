<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTrrebReportNotesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Save numbered notes with their source report only once.
     *
     * @return void
     */
    public function test_import_preserves_numbered_notes_and_is_idempotent(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $notes = [];
        foreach (range(1, 9) as $number) {
            $notes[] = ['number' => $number, 'text' => "{$number}. Source note."];
        }
        Process::fake(['*' => Process::result(output: json_encode([
            'page' => 27, 'heading' => 'Notes', 'notes' => $notes,
        ], JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2026-11', '--to' => '2026-11'];

        $this->artisan('market:import-trreb-notes', $options)->assertSuccessful();
        $this->artisan('market:import-trreb-notes', $options)->assertSuccessful();

        $sections = DB::table('report_sections')->where('report_id', $reportId)->get();
        $this->assertCount(1, $sections);
        $this->assertSame('report_notes', $sections[0]->section_type);
        $this->assertSame($notes, json_decode($sections[0]->content, true, 512, JSON_THROW_ON_ERROR)['notes']);
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_report_notes.py'), $process->command, true), 1);
    }

    /**
     * Reject incomplete notes rather than marking the report imported.
     *
     * @return void
     */
    public function test_incomplete_notes_are_not_imported(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2026-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        Process::fake(['*' => Process::result(output: json_encode([
            'page' => 27, 'notes' => [['number' => 1, 'text' => '1. Source note.']],
        ], JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-notes', ['--from' => '2026-11', '--to' => '2026-11'])->assertFailed();

        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
    }

    /**
     * Save the seven published notes on page 25 of the earlier reports.
     *
     * @return void
     */
    public function test_imports_early_seven_note_report_only_once(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2011-07-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $notes = [];
        foreach (range(1, 7) as $number) {
            $notes[] = ['number' => $number, 'text' => "{$number}. Source note."];
        }
        Process::fake(['*' => Process::result(output: json_encode([
            'page' => 25, 'heading' => 'Notes', 'notes' => $notes,
        ], JSON_THROW_ON_ERROR))]);
        $options = ['--from' => '2011-07', '--to' => '2011-07'];

        $this->artisan('market:import-trreb-notes', $options)->assertSuccessful();
        $this->artisan('market:import-trreb-notes', $options)->assertSuccessful();

        $this->assertDatabaseHas('report_sections', [
            'report_id' => $reportId, 'source_page' => 25, 'section_type' => 'report_notes',
        ]);
        $this->assertSame(1, DB::table('report_sections')->where('report_id', $reportId)->count());
        Process::assertRanTimes(fn ($process): bool => in_array(base_path('scripts/extract_trreb_report_notes.py'), $process->command, true), 1);
    }

    /**
     * Reject a short report missing notes introduced in November 2011.
     *
     * @return void
     */
    public function test_rejects_later_short_report_missing_trend_notes(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.pdf', '%PDF fixture');
        $reportId = DB::table('reports')->insertGetId([
            'publisher' => 'TRREB', 'reporting_month' => '2011-11-01',
            'source_url' => 'https://example.test/report.pdf',
            'storage_disk' => 'local', 'storage_path' => 'report.pdf',
            'content_sha256' => hash('sha256', '%PDF fixture'),
        ]);
        $notes = [];
        foreach (range(1, 7) as $number) {
            $notes[] = ['number' => $number, 'text' => "{$number}. Source note."];
        }
        Process::fake(['*' => Process::result(output: json_encode([
            'page' => 25, 'heading' => 'Notes', 'notes' => $notes,
        ], JSON_THROW_ON_ERROR))]);

        $this->artisan('market:import-trreb-notes', ['--from' => '2011-11', '--to' => '2011-11'])
            ->assertFailed();
        $this->assertSame(0, DB::table('report_sections')->where('report_id', $reportId)->count());
    }
}
