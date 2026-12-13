<?php

namespace App\Services\StudentBirthplaces;

use App\Exceptions\AcademicRecordException;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicCatalogTransaction;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionReceipts;
use App\Support\StudentBirthplace;
use App\Support\TransactionSchemaProof;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Fill explicit empty demographic fields only. No student creation or academic mutations. */
final class BirthplaceReconciliation
{
    public const REVIEW = 'student-birthplaces.review.v1';

    public function __construct(private AcademicCatalogTransaction $catalogue, private CompletionReceipts $receipts) {}

    public function authorize(User $actor, ?Student $student = null): void
    {
        $actor->refresh();
        abort_unless($actor->accountStatus()->value('status_code') === 'active', 403);
        Gate::forUser($actor)->authorize('viewAny', Student::class);
        abort_unless($actor->hasPermission('students.manage'), 403);
        if ($student) {
            Gate::forUser($actor)->authorize('view', $student);
            Gate::forUser($actor)->authorize('update', $student);
        }
    }

    public function preview(User $actor, array $source): array
    {
        $this->authorize($actor);
        if (($source['contract'] ?? null) !== BirthplaceSource::CONTRACT || ($source['policy'] ?? null) !== BirthplaceSource::POLICY) {
            $this->fail('source_invalid');
        }
        if (! is_array($source['rows'] ?? null) || count($source['rows']) > 5000) {
            $this->fail('source_invalid');
        }
        $numbers = [];
        foreach ($source['rows'] as $row) {
            $number = $row['student_number'] ?? '';
            if (! is_string($number) || ! preg_match('/^R[0-9]{8}$/D', $number) || isset($numbers[$number])
                || ! is_bool($row['source_conflict'] ?? null)
                || (! $row['source_conflict'] && (! is_string($row['place_of_birth'] ?? null) || trim($row['place_of_birth']) === '' || mb_strlen($row['place_of_birth']) > 255))) {
                $this->fail('source_invalid');
            }
            $numbers[$number] = true;
        }

        return $this->catalogue->snapshot(function () use ($actor, $source) {
            StudentBirthplace::requireReady();
            $students = Student::withTrashed()->whereIn('student_number', array_column($source['rows'], 'student_number'))->get()->groupBy('student_number');
            $rows = [];
            foreach ($source['rows'] as $s) {
                $matches = $students->get($s['student_number'], collect());
                $student = $matches->count() === 1 ? $matches->first() : null;
                if ($student) {
                    $this->authorize($actor, $student);
                }
                $before = $student ? StudentBirthplace::value($student) : null;
                $reason = match (true) {
                    $s['source_conflict'] => 'source_conflict',
                    ! $student => 'student_missing_or_number_ambiguous',
                    $student->trashed() => 'student_archived',
                    $before === $s['place_of_birth'] => 'already_equal',
                    $before !== null && trim($before) !== '' => 'existing_birthplace_preserved',
                    default => null,
                };
                $rows[] = ['student_number' => $s['student_number'], 'student_id' => $student?->getKey(),
                    'academic_program_id' => $student?->academic_program_id, 'before' => $before, 'after' => $s['place_of_birth'],
                    'before_hash' => $student ? CompletionData::hash($student->getAttributes()) : null,
                    'selection' => $reason === null ? 'FILL_EMPTY' : ($reason === 'already_equal' ? 'UNCHANGED' : 'BLOCKED'), 'reason' => $reason];
            }
            $counts = ['source_rows' => count($rows), 'eligible' => count(array_filter($rows, fn ($r) => $r['selection'] === 'FILL_EMPTY')),
                'unchanged' => count(array_filter($rows, fn ($r) => $r['selection'] === 'UNCHANGED')), 'blocked' => count(array_filter($rows, fn ($r) => $r['selection'] === 'BLOCKED'))];

            return CompletionData::canonical(['contract' => self::REVIEW, 'actor_id' => (int) $actor->getKey(), 'source_hash' => CompletionData::hash($source),
                'expected_revision' => $this->catalogue->revision(), 'rows' => $rows, 'counts' => $counts,
                'status' => $counts['eligible'] ? 'REVIEW_REQUIRED' : 'NO_ELIGIBLE_CHANGES', 'database_writes' => false]);
        });
    }

    public function apply(User $actor, array $source, array $review, string $reviewHash, string $expected, string $id): array
    {
        $this->authorize($actor);
        if (! Str::isUuid($id) || ! ctype_digit($expected) || ($review['contract'] ?? null) !== self::REVIEW
            || ($review['actor_id'] ?? null) !== (int) $actor->getKey() || ($review['expected_revision'] ?? null) !== $expected
            || ! hash_equals($reviewHash, CompletionData::hash($review)) || ($review['source_hash'] ?? null) !== CompletionData::hash($source)) {
            $this->fail('review_invalid');
        }
        $intent = ['source_hash' => CompletionData::hash($source), 'review_hash' => $reviewHash, 'expected_revision' => $expected];

        return $this->catalogue->run(fn () => TransactionSchemaProof::within(function () use ($actor, $source, $reviewHash, $expected, $id, $intent) {
            $this->authorize($actor);
            if ($saved = $this->receipts->find('birthplace_result', $id)) {
                if ($saved['actor_id'] !== (int) $actor->getKey() || CompletionData::hash($saved['value']['intent']) !== CompletionData::hash($intent)) {
                    $this->fail('operation_content_changed');
                }
                $this->authorizeResult($actor, $saved['value']['result']);

                return $saved['value']['result'];
            }
            if ($this->receipts->find('birthplace_start', $id)) {
                $this->fail('incomplete_receipt_requires_inspection');
            }
            if ($this->catalogue->revision() !== $expected) {
                $this->fail('stale');
            }
            StudentBirthplace::requireReady();
            $locked = Student::withTrashed()->whereIn('student_number', array_column($source['rows'], 'student_number'))->orderBy('student_id')->lockForUpdate()->get()->keyBy('student_id');
            $fresh = $this->preview($actor, $source);
            if ($fresh['status'] !== 'REVIEW_REQUIRED' || ! hash_equals($reviewHash, CompletionData::hash($fresh))) {
                $this->fail('review_changed');
            }
            $this->receipts->put($actor, 'birthplace_start', $id, $intent);
            $changed = [];
            foreach ($fresh['rows'] as $row) {
                if ($row['selection'] !== 'FILL_EMPTY') {
                    continue;
                }
                $student = $locked[$row['student_id']];
                $this->authorize($actor, $student);
                $before = $student->getAttributes();
                $student->update(['place_of_birth' => $row['after']]);
                $after = $student->fresh()->getAttributes();
                $ignored = array_flip(['place_of_birth', 'updated_at']);
                if (CompletionData::hash(array_diff_key($before, $ignored)) !== CompletionData::hash(array_diff_key($after, $ignored))) {
                    $this->fail('unrelated_student_data_changed');
                }
                $changed[] = $row + ['after_hash' => CompletionData::hash($after)];
            }
            $result = CompletionData::canonical(['operation_id' => $id, 'status' => $fresh['counts']['blocked'] ? 'PARTIAL_COMPLETED' : 'COMPLETED',
                'updated_students' => count($changed), 'blocked_students' => $fresh['counts']['blocked'], 'unchanged_students' => $fresh['counts']['unchanged'],
                'source_hash' => CompletionData::hash($source), 'rows' => $changed, 'blocked' => array_values(array_filter($fresh['rows'], fn ($r) => $r['selection'] === 'BLOCKED')),
                'revision_before' => $expected, 'revision_after' => $this->catalogue->revision(), 'academic_data_changed' => false]);
            $this->receipts->put($actor, 'birthplace_result', $id, ['intent' => $intent, 'result' => $result]);

            return $result;
        }));
    }

    public function status(User $actor, string $id): array
    {
        $this->authorize($actor);
        if (! Str::isUuid($id)) {
            $this->fail('operation_invalid');
        }
        $saved = $this->receipts->find('birthplace_result', $id);
        if (! $saved || $saved['actor_id'] !== (int) $actor->getKey()) {
            $this->fail('result_not_found');
        }
        $this->authorizeResult($actor, $saved['value']['result']);

        return $saved['value']['result'];
    }

    public function verify(User $actor, string $id): array
    {
        return $this->catalogue->snapshot(function () use ($actor, $id) {
            $saved = $this->status($actor, $id);
            $students = Student::withTrashed()->whereKey(array_column($saved['rows'], 'student_id'))->get()->keyBy('student_id');
            $changed = [];
            foreach ($saved['rows'] as $r) {
                $s = $students[$r['student_id']] ?? null;
                if (! $s || $s->student_number !== $r['student_number'] || StudentBirthplace::value($s) !== $r['after']) {
                    $changed[] = $r['student_id'];
                }
            }

            return ['operation_id' => $id, 'status' => $changed === [] ? 'VERIFIED' : 'CHANGED', 'updated_students' => $saved['updated_students'],
                'changed_student_ids' => $changed, 'database_writes' => false];
        });
    }

    private function authorizeResult(User $actor, array $result): void
    {
        $ids = array_values(array_unique(array_filter(array_column([...$result['rows'], ...$result['blocked']], 'student_id'))));
        $students = Student::withTrashed()->whereKey($ids)->get();
        if ($students->count() !== count($ids)) {
            $this->fail('stored_student_missing');
        }
        foreach ($students as $s) {
            $this->authorize($actor, $s);
        }
    }

    private function fail(string $code): never
    {
        throw new AcademicRecordException('Birthplace reconciliation stopped; preserve its source, review and operation UUID.', [], 409, 'student_birthplaces_'.$code);
    }
}
