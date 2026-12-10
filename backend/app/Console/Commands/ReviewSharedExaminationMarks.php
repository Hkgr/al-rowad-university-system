<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\StudentCompletion\CompletionSnapshot;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkProjection;
use App\Support\HistoricalExamSchema;
use App\Support\IncompleteOutcomeGuard;
use App\Support\SupplementaryExamTargetGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Review only: a snapshot or read projection cannot authorize deletion or grade adoption. */
final class ReviewSharedExaminationMarks extends Command
{
    protected $signature = 'transcript-replacement:review-marks {mode : snapshot|live}
        {--source=} {--source-hash=} {--workbook=} {--snapshot=} {--snapshot-hash=} {--actor=} {--output=} {--authority=} {--authority-hash=}';

    protected $description = 'Read-only qualified review of all database-2 observations and required historical registrations.';

    public function handle(SharedMarkProjection $projection, SharedExamWorkbookSource $reader, AcademicCatalogTransaction $catalogue): int
    {
        try {
            $mode = $this->argument('mode');
            if (! in_array($mode, ['snapshot', 'live'], true)) {
                throw new \InvalidArgumentException('Use snapshot or live.');
            }
            $output = $this->required('output');
            if (! is_dir(dirname($output)) || file_exists($output)) {
                throw new \InvalidArgumentException('Choose a fresh private output filename.');
            }
            $this->fingerprint('source');
            $source = json_decode(file_get_contents($this->required('source')), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($source)) {
                throw new \InvalidArgumentException('A source bundle is required.');
            }
            $authority = null;
            if ($this->option('authority') !== null) {
                $this->fingerprint('authority');
                $authority = json_decode(file_get_contents($this->required('authority')), true, flags: JSON_THROW_ON_ERROR);
            }
            if ($mode === 'snapshot') {
                $this->fingerprint('snapshot');
                $state = (new CompletionSnapshot)->read($this->required('snapshot'), true, true, true, true);
                $result = $projection->build($source, $state, $authority) + ['basis' => 'SQL_SNAPSHOT_DATA_ONLY_NOT_LIVE_AUTHORIZATION', 'snapshot_sha256' => $this->option('snapshot-hash')];
                $this->fingerprint('snapshot');
            } else {
                $actorId = $this->required('actor');
                if (! ctype_digit($actorId)) {
                    throw new \InvalidArgumentException('An existing actor ID is required.');
                }
                $actor = User::findOrFail((int) $actorId);
                app(ExperimentalMarkReset::class)->authorize($actor);
                // The first operator handoff must expose missing target packages BEFORE any clearing is considered.
                HistoricalExamSchema::requireReady();
                if (IncompleteOutcomeGuard::installed()) {
                    IncompleteOutcomeGuard::assertReady();
                }
                SupplementaryExamTargetGuard::assertCourseOfferingConfigurationsReadable([]);
                $rebuilt = $reader->prepare($this->required('workbook'), $source['source']['sha256']);
                $expected = $source;
                unset($expected['source']['path'], $rebuilt['source']['path']);
                if (! hash_equals(CompletionData::hash($expected), CompletionData::hash($rebuilt))) {
                    throw new \InvalidArgumentException('The immutable source no longer reconstructs.');
                }
                unset($expected, $rebuilt);
                $result = $catalogue->snapshot(function () use ($projection, $source, $actor, $catalogue, $authority) {
                    app(ExperimentalMarkReset::class)->authorize($actor);
                    $state = [];
                    foreach (['courses' => 'course_id', 'colleges' => 'college_id', 'departments' => 'department_id',
                        'course_departments' => 'course_department_id', 'program_courses' => 'program_course_id',
                        'academic_programs' => 'academic_program_id', 'academic_requirement_groups' => 'requirement_group_id',
                        'program_course_requirement_groups' => 'program_course_requirement_group_id', 'academic_levels' => 'academic_level_id',
                        'semesters' => 'semester_id', 'academic_years' => 'academic_year_id', 'students' => 'student_id',
                        'course_offerings' => 'course_offering_id', 'student_course_registrations' => 'student_course_registration_id',
                        'registration_statuses' => 'registration_status_id'] as $table => $pk) {
                        $columns = $table === 'students' ? ['student_id', 'student_number', 'academic_program_id', 'enrollment_date', 'deleted_at'] : ['*'];
                        $state[$table] = DB::table($table)->select($columns)->orderBy($pk)->get()
                            ->map(fn ($r) => array_map(fn ($v) => is_int($v) ? (string) $v : $v, (array) $r))->all();
                    }

                    return $projection->build($source, $state, $authority) + ['basis' => 'AUTHORIZED_LIVE_READ_NOT_APPLY_AUTHORIZATION',
                        'actor_id' => (int) $actor->getKey(), 'expected_revision' => $catalogue->revision()];
                });
            }
            $this->fingerprint('source');
            if ($authority !== null) {
                $this->fingerprint('authority');
            }
            CompletionFiles::write($output, $result);
            $this->line(CompletionData::json(['status' => $result['status'], 'counts' => $result['counts'], 'blocker_counts' => $result['blocker_counts'],
                'content_hash' => CompletionData::hash($result), 'output_sha256' => hash_file('sha256', $output), 'php_peak_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => 'shared_marks_review_stopped', 'message' => $e->getMessage(), 'database_writes' => false]));

            return self::FAILURE;
        }
    }

    private function fingerprint(string $name): void
    {
        $path = $this->required($name);
        $hash = $this->required($name.'-hash');
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash) || ! is_file($path) || ! hash_equals($hash, hash_file('sha256', $path))) {
            throw new \InvalidArgumentException('Fingerprint changed: '.$name);
        }
    }

    private function required(string $name): string
    {
        $value = $this->option($name);
        if (! is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('--'.$name.' is required.');
        }

        return $value;
    }
}
