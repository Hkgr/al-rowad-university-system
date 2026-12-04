<?php

namespace Tests\Feature;

use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedExamIdentityDecisions;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\TranscriptReplacementInventory;
use App\Services\TranscriptReplacement\TranscriptWorkbookSource;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Tests\Support\TranscriptReplacementFixture;
use Tests\TestCase;

final class TranscriptReplacementInventoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/transcript-inventory-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    private function bundle(): array
    {
        return ['contract' => TranscriptWorkbookSource::CONTRACT, 'policy' => ['excluded_years' => ['2025-2026']],
            'marks' => [['year' => '2023-2024']], 'held_marks' => [['reason' => 'unresolved_year']]];
    }

    private function state(): array
    {
        return [
            'students' => [['student_id' => '1', 'deleted_at' => null], ['student_id' => '2', 'deleted_at' => '2026-01-01']],
            'student_statuses' => [['student_status_id' => '1']],
            'academic_years' => [['academic_year_id' => '1', 'year_name' => '2023-2024'],
                ['academic_year_id' => '2', 'year_name' => '2025-2026']],
            'academic_programs' => [['academic_program_id' => '1']],
            'departments' => [], 'colleges' => [], 'program_courses' => [],
            'courses' => [['course_id' => '1']],
            'course_offerings' => [['course_offering_id' => '1', 'academic_year_id' => '1'],
                ['course_offering_id' => '2', 'academic_year_id' => '2']],
            'student_course_registrations' => [
                ['student_course_registration_id' => '1', 'student_id' => '1', 'course_offering_id' => '1'],
                ['student_course_registration_id' => '2', 'student_id' => '2', 'course_offering_id' => '2'],
            ],
            'student_course_results' => [
                ['student_course_result_id' => '8', 'student_course_registration_id' => '1', 'final_mark' => '0.00'],
                ['student_course_result_id' => '9', 'student_course_registration_id' => '2', 'final_mark' => '81.00'],
            ],
            'student_grade_components' => [
                ['student_grade_component_id' => '3', 'student_course_registration_id' => '2', 'mark' => '0.00'],
                ['student_grade_component_id' => '4', 'student_course_registration_id' => '1', 'mark' => null],
            ],
            'grade_approvals' => [['grade_approval_id' => '1']],
            'grade_part_approvals' => [['grade_part_approval_id' => '1']],
            'grade_audit_logs' => [['grade_audit_log_id' => '1']],
            'grade_part_approval_events' => [['grade_part_approval_event_id' => '1']],
            'academic_plan_versions' => [['academic_plan_version_id' => '1']],
            'student_academic_plan_assignments' => [],
            'student_course_incomplete_cases' => [], 'student_course_incomplete_events' => [],
            'historical_exam_work_items' => [], 'historical_exam_outcomes' => [], 'registration_credit_evidence' => [],
        ];
    }

    public function test_current_source_keeps_all_years_and_does_not_inherit_the_old_identity_profile(): void
    {
        $path = $this->directory.'/shared.xlsm';
        $hash = TranscriptReplacementFixture::writeShared($path);
        $bundle = (new SharedExamWorkbookSource(new TranscriptWorkbookSource))->prepare($path, $hash);
        $r = (new TranscriptReplacementInventory)->build($bundle, $this->state(), str_repeat('a', 64));
        $this->assertSame([], $r['scope']['incoming_excluded_years']);
        $this->assertSame(2, $r['experimental_marks']['student_course_results']['rows']);
        $this->assertSame(SharedExamIdentityDecisions::PROFILE, $r['academic_identity_decisions']['profile']);
        $this->assertSame([], $r['academic_identity_decisions']['decisions']);
        $this->assertContains(['code' => 'new_source_catalogue_identity_review_required'], $r['blockers']);
        $this->assertFalse($r['apply_authorized']);
    }

    public function test_current_credit_authority_cannot_be_replaced_with_observed_mark_row_hours(): void
    {
        $bundle = ['contract' => SharedExamWorkbookSource::CONTRACT, 'authority' => SharedExamWorkbookSource::AUTHORITY,
            'source' => ['marks_sheet' => SharedExamWorkbookSource::MARKS_SHEET, 'curriculum_sheet' => SharedExamWorkbookSource::PLAN_SHEET],
            'policy' => ['excluded_years' => [], 'credits' => 'marks.G']];
        $this->expectException(\InvalidArgumentException::class);
        (new TranscriptReplacementInventory)->build($bundle, $this->state(), str_repeat('a', 64));
    }

    public function test_all_current_marks_include_excluded_years_archived_students_zero_and_missing_values(): void
    {
        $state = $this->state();
        $before = CompletionData::hash($state);
        $r = (new TranscriptReplacementInventory)->build($this->bundle(), $state, str_repeat('a', 64));
        $this->assertSame(2, $r['experimental_marks']['student_course_results']['rows']);
        $this->assertSame(2, $r['experimental_marks']['student_grade_components']['rows']);
        $this->assertSame(['8', '9'], array_column($r['experimental_marks']['student_course_results']['references'], 'id'));
        $this->assertNull($r['scope']['old_marks_year_filter']);
        $this->assertNull($r['scope']['old_marks_source_filter']);
        $this->assertSame(['2025-2026'], $r['scope']['incoming_excluded_years']);
        $this->assertSame(2, $r['related_records_for_review']['student_course_registrations']['rows']);
        $this->assertSame(CompletionData::hash($state['students']), $r['preserved_context']['students']['content_hash']);
        $this->assertSame('preserve', $r['scope']['services_and_old_receipts']);
        $this->assertFalse($r['apply_authorized']);
        $this->assertFalse($r['database_writes']);
        $this->assertSame($before, CompletionData::hash($state));
    }

    public function test_existing_protected_history_is_not_treated_as_deletable_or_missing(): void
    {
        $state = $this->state();
        $state['student_course_incomplete_cases'] = [['case_id' => '1', 'state' => 'expired']];
        $state['historical_exam_outcomes'] = [['historical_outcome_id' => '1']];
        $before = CompletionData::hash($state);
        $r = (new TranscriptReplacementInventory)->build($this->bundle(), $state, str_repeat('a', 64));
        $this->assertCount(2, $r['blockers']);
        $this->assertSame('protected_history_requires_separate_review', $r['blockers'][0]['code']);
        $this->assertArrayNotHasKey('student_course_incomplete_cases', $r['experimental_marks']);
        $this->assertSame($before, CompletionData::hash($state));
        unset($state['student_course_incomplete_cases']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('student_course_incomplete_cases');
        (new TranscriptReplacementInventory)->build($this->bundle(), $state, str_repeat('a', 64));
    }

    public function test_row_order_does_not_change_mark_inventory_but_content_changes_do(): void
    {
        $inventory = new TranscriptReplacementInventory;
        $state = $this->state();
        $old = $inventory->build($this->bundle(), $state, str_repeat('a', 64));
        $state['student_course_results'] = array_reverse($state['student_course_results']);
        $this->assertSame($old['experimental_marks'],
            $inventory->build($this->bundle(), $state, str_repeat('a', 64))['experimental_marks']);
        $state['student_course_results'][0]['final_mark'] = '82.00';
        $this->assertNotSame($old['experimental_marks']['student_course_results']['content_hash'],
            $inventory->build($this->bundle(), $state, str_repeat('a', 64))['experimental_marks']['student_course_results']['content_hash']);
        $state['student_course_results'][] = $state['student_course_results'][0];
        $this->expectException(\InvalidArgumentException::class);
        $inventory->build($this->bundle(), $state, str_repeat('a', 64));
    }

    public function test_persisted_bundle_and_sql_command_read_data_without_database_access_and_never_overwrite(): void
    {
        Event::listen(QueryExecuted::class, fn () => throw new \LogicException('Snapshot inventory must not query a database.'));
        $source = $this->directory.'/source.json';
        $snapshot = $this->directory.'/snapshot.sql';
        $output = $this->directory.'/inventory.json';
        CompletionFiles::write($source, $this->bundle());
        $sql = "-- Synthetic SQL is parsed as data, never executed.\n";
        foreach ($this->state() as $table => $rows) {
            if ($rows === []) {
                continue;
            }
            $sql .= 'INSERT INTO '.$this->quoteIdentifier($table).' ('
                .implode(',', array_map($this->quoteIdentifier(...), array_keys($rows[0]))).") VALUES\n";
            $sql .= implode(",\n", array_map(fn (array $row) => '('.implode(',', array_map(
                fn ($value) => $value === null ? 'NULL' : "'".str_replace("'", "''", $value)."'",
                array_values($row))).')', $rows)).";\n";
        }
        $sql .= "CALL definitely_not_a_real_procedure();\n";
        file_put_contents($snapshot, $sql);
        $sourceHash = hash_file('sha256', $source);
        $snapshotHash = hash_file('sha256', $snapshot);
        $options = ['--source' => $source, '--source-hash' => $sourceHash,
            '--snapshot' => $snapshot, '--snapshot-hash' => $snapshotHash, '--output' => $output];
        $this->artisan('transcript-replacement:inventory', $options)->assertExitCode(0);
        $saved = file_get_contents($output);
        $r = json_decode($saved, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('LOCAL_SQL_SNAPSHOT_NOT_LIVE_REVIEW', $r['basis']);
        $this->assertSame('INVENTORIED_NOT_APPLY_AUTHORIZATION', $r['status']);
        $this->assertSame(2, $r['experimental_marks']['student_course_results']['rows']);
        $this->assertFalse($r['database_connected']);
        $this->assertSame($snapshotHash, $r['snapshot_sha256']);
        $this->artisan('transcript-replacement:inventory', $options)->assertExitCode(1);
        $this->assertSame($saved, file_get_contents($output));
        $this->assertSame($sourceHash, hash_file('sha256', $source));
        $this->assertSame($snapshotHash, hash_file('sha256', $snapshot));
        $options['--output'] = $this->directory.'/bad.json';
        $options['--snapshot-hash'] = str_repeat('0', 64);
        $this->artisan('transcript-replacement:inventory', $options)->assertExitCode(1);
        $this->assertFileDoesNotExist($options['--output']);
    }

    private function quoteIdentifier(string $value): string
    {
        return chr(96).$value.chr(96);
    }
}
