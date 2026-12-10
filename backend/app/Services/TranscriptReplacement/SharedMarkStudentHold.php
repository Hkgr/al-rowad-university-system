<?php

namespace App\Services\TranscriptReplacement;

use App\Exceptions\AcademicCatalogException;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\AcademicRecordGraphLocker;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionDatabase;
use App\Services\StudentCompletion\CompletionProjection;
use App\Services\StudentCompletion\CompletionReceipts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Explicit administrative hold only. Does not transfer a programme or mutate academic work. */
final class SharedMarkStudentHold
{
    public const REVIEW = 'shared-mark-student-hold.review.v1';

    public function __construct(private ExperimentalMarkReset $access, private AcademicCatalogTransaction $catalogue,
        private CompletionDatabase $database, private CompletionProjection $projection, private CompletionReceipts $receipts) {}

    public function preview(User $actor, array $authority): array
    {
        $this->access->authorize($actor);
        if (($authority['contract'] ?? null) !== SharedMarkAuthority::CONTRACT || ! is_array($authority['held_students'] ?? null)) {
            $this->fail('authority_invalid');
        }

        return $this->catalogue->snapshot(function () use ($actor, $authority) {
            $rows = [];
            foreach ($authority['held_students'] as $number => $decision) {
                $state = $this->database->read($actor, [$number]);
                $matches = array_values(array_filter($state['students'], fn ($s) => $s['student_number'] === $number));
                $student = count($matches) === 1 ? $matches[0] : null;
                $expected = $authority['students'][$number] ?? null;
                if (! $student || ! $expected || (int) $student['student_id'] !== $expected['student_id']
                    || (int) $student['academic_program_id'] !== $expected['academic_program_id']
                    || ($decision['proposed_status_code'] ?? null) !== 'frozen' || trim($decision['reason'] ?? '') === '') {
                    $this->fail('identity_changed');
                }
                Gate::forUser($actor)->authorize('update', Student::findOrFail($student['student_id']));
                $statuses = array_column($state['student_statuses'], null, 'student_status_id');
                $current = $statuses[$student['student_status_id']]['status_code'] ?? null;
                $frozen = array_values(array_filter($state['student_statuses'], fn ($s) => $s['status_code'] === 'frozen' && ($s['is_active'] ?? true)));
                $blockers = $this->projection->administrativeStatusBlockers($student, $state);
                if (! in_array($current, ['active', 'frozen'], true) || ! empty($student['deleted_at']) || count($frozen) !== 1) {
                    $blockers['reasons'][] = 'student_status_protected';
                }
                $rows[] = ['student_number' => $number, 'student_id' => (int) $student['student_id'],
                    'academic_program_id' => (int) $student['academic_program_id'], 'student_hash' => CompletionData::hash($student),
                    'from_status_code' => $current, 'from_status_id' => (int) $student['student_status_id'],
                    'to_status_code' => 'frozen', 'to_status_id' => count($frozen) === 1 ? (int) $frozen[0]['student_status_id'] : null,
                    'reason' => $decision['reason'], 'blockers' => $blockers['reasons'], 'registrations' => $blockers['registrations']];
            }

            return CompletionData::canonical(['contract' => self::REVIEW, 'actor_id' => (int) $actor->getKey(),
                'authority' => $authority, 'authority_hash' => CompletionData::hash($authority), 'expected_revision' => $this->catalogue->revision(),
                'students' => $rows, 'status' => $rows !== [] && ! array_filter($rows, fn ($r) => $r['blockers'] !== []) ? 'REVIEW_REQUIRED' : 'BLOCKED',
                'database_writes' => false, 'programme_changes' => false, 'academic_writes' => false]);
        });
    }

    public function apply(User $actor, array $review, string $hash, string $expected, string $operation): array
    {
        $this->access->authorize($actor);
        if (! Str::isUuid($operation) || ! ctype_digit($expected) || ($review['contract'] ?? null) !== self::REVIEW
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey() || ($review['expected_revision'] ?? null) !== $expected
            || ! hash_equals($hash, CompletionData::hash($review)) || ($review['status'] ?? null) !== 'REVIEW_REQUIRED') {
            $this->fail('review_invalid');
        }
        $intent = ['actor_id' => (int) $actor->getKey(), 'review_hash' => $hash, 'expected_revision' => $expected];

        return $this->catalogue->run(function () use ($actor, $review, $hash, $expected, $operation, $intent) {
            $this->access->authorize($actor);
            if ($saved = $this->receipts->find('shared_student_hold_result', $operation)) {
                if ($saved['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($saved['value']['intent']) !== CompletionData::hash($intent)) {
                    $this->fail('operation_content_changed');
                }

                return $saved['value']['result'];
            }
            if ($this->catalogue->revision() !== $expected) {
                $this->fail('stale');
            }
            DB::table('academic_plan_control')->where('control_id', 1)->lockForUpdate()->first();
            $ids = array_column($review['students'], 'student_id');
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $id) {
                app(AcademicRecordGraphLocker::class)->lockStudentAcademicGraph($id);
            }
            $fresh = $this->preview($actor, $review['authority']);
            if (! hash_equals($hash, CompletionData::hash($fresh))) {
                $this->fail('review_changed');
            }
            $results = [];
            foreach ($fresh['students'] as $row) {
                $student = Student::findOrFail($row['student_id']);
                Gate::forUser($actor)->authorize('update', $student);
                $before = $student->getAttributes();
                $evidence = $this->database->evidence([$row['student_id']], [$row['academic_program_id']]);
                if ($row['from_status_code'] !== 'frozen') {
                    $student->update(['student_status_id' => $row['to_status_id']]);
                }
                if ($evidence !== $this->database->evidence([$row['student_id']], [$row['academic_program_id']])
                    || array_diff_assoc(array_diff_key($before, array_flip(['student_status_id', 'updated_at'])),
                        array_diff_key($student->fresh()->getAttributes(), array_flip(['student_status_id', 'updated_at']))) !== []) {
                    $this->fail('academic_or_identity_evidence_changed');
                }
                $results[] = $row + ['status' => 'FROZEN'];
            }
            $result = CompletionData::canonical(['operation_id' => $operation, 'status' => 'STUDENTS_FROZEN', 'students' => $results,
                'programme_changes' => false, 'academic_writes' => false, 'revision_after' => $this->catalogue->revision()]);
            $this->receipts->put($actor, 'shared_student_hold_result', $operation, ['intent' => $intent, 'result' => $result]);

            return $result;
        });
    }

    public function status(User $actor, string $operation): array
    {
        $this->access->authorize($actor);
        $saved = Str::isUuid($operation) ? $this->receipts->find('shared_student_hold_result', $operation) : null;
        if (! $saved || $saved['actor_id'] !== (int) $actor->getKey()) {
            $this->fail('result_not_found');
        }

        return $saved['value']['result'];
    }

    public function verify(User $actor, string $operation): array
    {
        return $this->catalogue->snapshot(fn () => $this->verifyCurrent($actor, $operation));
    }

    private function verifyCurrent(User $actor, string $operation): array
    {
        $saved = $this->status($actor, $operation);
        $changed = [];
        foreach ($saved['students'] as $row) {
            $student = Student::with('studentStatus')->find($row['student_id']);
            if (! $student || $student->student_number !== $row['student_number'] || $student->studentStatus?->status_code !== 'frozen'
                || (int) $student->academic_program_id !== $row['academic_program_id']) {
                $changed[] = $row['student_number'];
            }
        }

        return ['operation_id' => $operation, 'status' => $changed === [] ? 'VERIFIED' : 'CHANGED', 'changed_students' => $changed, 'database_writes' => false];
    }

    private function fail(string $code): never
    {
        throw new AcademicCatalogException('Explicit student freeze stopped; preserve the review and UUID.', 'shared_student_hold_'.$code);
    }
}
