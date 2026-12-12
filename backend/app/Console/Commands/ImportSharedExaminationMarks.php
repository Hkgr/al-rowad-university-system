<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\SharedMarkContinuationPublication;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use App\Services\TranscriptReplacement\SharedMarkStudentHold;
use Illuminate\Console\Command;

final class ImportSharedExaminationMarks extends Command
{
    protected $signature = 'transcript-replacement:import-marks {action : preflight|preview|append-preview|apply|status|verify|approval-preview|approve|approval-status|verify-approval|hold-preview|freeze|hold-status|verify-hold}
        {--actor=} {--source=} {--source-hash=} {--workbook=} {--reset-operation-id=}
        {--authority=} {--authority-hash=} {--previous-import-operation-id=}
        {--review=} {--review-sha256=} {--review-hash=} {--expected-revision=} {--operation-id=} {--import-operation-id=} {--confirm=} {--output=}
        {--previous-approval-operation-id=} {--registration-correction-operation-id=}';

    protected $description = 'Separately review and explicitly import qualified shared-source results, pending ordinary offering approval.';

    public function handle(SharedMarkImport $service, SharedExamWorkbookSource $reader, ExperimentalMarkReset $access, SharedMarkPublication $publication, SharedMarkStudentHold $holds): int
    {
        try {
            $action = $this->argument('action');
            if (! in_array($action, ['preflight', 'preview', 'append-preview', 'apply', 'status', 'verify', 'approval-preview', 'approve', 'approval-status', 'verify-approval',
                'hold-preview', 'freeze', 'hold-status', 'verify-hold'], true)) {
                throw new \InvalidArgumentException('Unknown shared marks action.');
            }
            $output = $this->required('output');
            $parent = realpath(dirname($output));
            $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
            if (! $parent || ! is_writable($parent) || file_exists($output) || str_starts_with(strtolower(str_replace('\\', '/', $parent).'/'), $root)) {
                throw new \InvalidArgumentException('Choose a fresh private output filename outside the checkout.');
            }
            $id = $this->required('actor');
            if (! ctype_digit($id)) {
                throw new \InvalidArgumentException('An existing actor ID is required.');
            }
            $actor = User::findOrFail((int) $id);
            $access->authorize($actor);
            if ($action === 'hold-preview') {
                $this->fingerprint('authority', 'authority-hash');
                $result = $holds->preview($actor, json_decode(file_get_contents($this->required('authority')), true, flags: JSON_THROW_ON_ERROR));
            } elseif ($action === 'freeze') {
                if ($this->option('confirm') !== 'freeze-reviewed-students-and-hold-import') {
                    throw new \InvalidArgumentException('Explicit --confirm=freeze-reviewed-students-and-hold-import is required.');
                }
                $this->fingerprint('review', 'review-sha256');
                $review = json_decode(file_get_contents($this->required('review')), true, flags: JSON_THROW_ON_ERROR);
                $result = $holds->apply($actor, $review, $this->required('review-hash'), $this->required('expected-revision'), $this->required('operation-id'));
            } elseif (in_array($action, ['hold-status', 'verify-hold'], true)) {
                $result = $action === 'hold-status' ? $holds->status($actor, $this->required('operation-id')) : $holds->verify($actor, $this->required('operation-id'));
            } elseif ($action === 'approval-preview') {
                if ($this->option('previous-approval-operation-id') !== null || $this->option('registration-correction-operation-id') !== null) {
                    $result = app(SharedMarkContinuationPublication::class)->preview($actor, $this->required('previous-approval-operation-id'), $this->required('registration-correction-operation-id'));
                } else {
                    $result = $publication->preview($actor, $this->required('import-operation-id'));
                }
            } elseif ($action === 'approve') {
                if ($this->option('confirm') !== 'approve-reviewed-source-offerings-only') {
                    throw new \InvalidArgumentException('A separate explicit approval is required: --confirm=approve-reviewed-source-offerings-only');
                }
                $this->fingerprint('review', 'review-sha256');
                $review = json_decode(file_get_contents($this->required('review')), true, flags: JSON_THROW_ON_ERROR);
                $writer = ($review['contract'] ?? null) === SharedMarkContinuationPublication::REVIEW ? app(SharedMarkContinuationPublication::class) : $publication;
                $result = $writer->approve($actor, $review, $this->required('review-hash'), $this->required('expected-revision'), $this->required('operation-id'));
            } elseif (in_array($action, ['approval-status', 'verify-approval'], true)) {
                $result = $action === 'approval-status' ? $publication->status($actor, $this->required('operation-id')) : $publication->verify($actor, $this->required('operation-id'));
            } elseif (in_array($action, ['preflight', 'preview', 'append-preview', 'apply'], true)) {
                $this->fingerprint('source', 'source-hash');
                $source = json_decode(file_get_contents($this->required('source')), true, flags: JSON_THROW_ON_ERROR);
                $rebuilt = $reader->prepare($this->required('workbook'), $source['source']['sha256']);
                $original = $source;
                unset($original['source']['path'], $rebuilt['source']['path']);
                if (! hash_equals(CompletionData::hash($original), CompletionData::hash($rebuilt))) {
                    throw new \InvalidArgumentException('The immutable source no longer reconstructs.');
                }
                unset($original, $rebuilt);
                if (in_array($action, ['preflight', 'preview', 'append-preview'], true)) {
                    $authority = null;
                    if (in_array($action, ['preflight', 'append-preview'], true) || $this->option('authority') !== null) {
                        $this->fingerprint('authority', 'authority-hash');
                        $authority = json_decode(file_get_contents($this->required('authority')), true, flags: JSON_THROW_ON_ERROR);
                    }
                    $result = match ($action) {
                        'preflight' => $service->preflight($actor, $source, $authority),
                        'append-preview' => $service->appendPreview($actor, $source, $this->required('previous-import-operation-id'), $authority),
                        default => $service->preview($actor, $source, $this->required('reset-operation-id'), $authority),
                    };
                } else {
                    if ($this->option('confirm') !== 'import-reviewed-results-leave-held-rows') {
                        throw new \InvalidArgumentException('Explicit --confirm=import-reviewed-results-leave-held-rows is required. No offering approval is created.');
                    }
                    $this->fingerprint('review', 'review-sha256');
                    $review = json_decode(file_get_contents($this->required('review')), true, flags: JSON_THROW_ON_ERROR);
                    $artifacts = [['name' => 'source', 'path' => $this->option('source'), 'sha256' => $this->option('source-hash')],
                        ['name' => 'review', 'path' => $this->option('review'), 'sha256' => $this->option('review-sha256')]];
                    $result = $service->apply($actor, $source, $review, $this->required('review-hash'), $this->required('expected-revision'),
                        $this->required('operation-id'), $artifacts);
                }
            } else {
                $operation = $this->required('operation-id');
                $result = $action === 'status' ? $service->status($actor, $operation) : $service->verify($actor, $operation);
            }
            CompletionFiles::write($output, $result);
            $this->line(CompletionData::json(['status' => $result['status'], 'content_hash' => CompletionData::hash($result),
                'output_sha256' => hash_file('sha256', $output), 'expected_revision' => $result['expected_revision'] ?? null,
                'counts' => $result['counts'] ?? $result['proposal']['counts'] ?? null, 'imported_results' => $result['imported_results'] ?? null,
                'blocker_counts' => $result['blocker_counts'] ?? $result['proposal']['blocker_counts'] ?? null,
                'official_approvals_created' => $result['official_approvals_created'] ?? 0, 'php_peak_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => 'shared_marks_stopped', 'code' => $e->errorCode ?? null, 'message' => $e->getMessage(),
                'instruction' => 'Preserve the immutable source/review and original UUID; read status after an uncertain result. Never reset again as a retry.']));

            return self::FAILURE;
        }
    }

    private function fingerprint(string $file, string $hash): void
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $this->required($hash)) || ! is_file($this->required($file))
            || ! hash_equals($this->option($hash), hash_file('sha256', $this->option($file)))) {
            throw new \InvalidArgumentException('Immutable artifact missing or changed: '.$file);
        }
    }

    private function required(string $name): string
    {
        $v = $this->option($name);
        if (! is_string($v) || trim($v) === '') {
            throw new \InvalidArgumentException('--'.$name.' is required.');
        }

        return $v;
    }
}
