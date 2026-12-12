<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkSupplement;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource;
use Illuminate\Console\Command;

final class SupplementSharedExaminationMarks extends Command
{
    protected $signature = 'transcript-replacement:supplement-marks {action : prepare|preview|apply|status|verify|remaining}
        {--actor=} {--primary-workbook=} {--secondary-workbook=}
        {--selection=} {--selection-sha256=} {--identities=} {--identities-sha256=} {--authority=} {--authority-sha256=}
        {--primary-source=} {--primary-source-sha256=}
        {--source=} {--source-sha256=} {--previous-approval-operation-id=}
        {--review=} {--review-sha256=} {--review-hash=} {--expected-revision=} {--operation-id=} {--confirm=} {--output=}';

    protected $description = 'Review and append explicitly approved complete secondary attempts without reset, identity writes or publication.';

    public function handle(SharedMarkSupplementSource $reader, SharedMarkSupplement $service, SharedMarkImport $imports): int
    {
        try {
            $action = $this->argument('action');
            if (! in_array($action, ['prepare', 'preview', 'apply', 'status', 'verify', 'remaining'], true)) {
                throw new \InvalidArgumentException('Unknown supplemental marks action.');
            }
            $output = $this->required('output');
            $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
            $parent = realpath(dirname($output));
            if (! $parent || ! is_writable($parent) || file_exists($output) || str_starts_with(strtolower(str_replace('\\', '/', $parent).'/'), $root)) {
                throw new \InvalidArgumentException('A fresh private output filename outside the checkout is required.');
            }
            $actor = null;
            if ($action !== 'prepare') {
                $id = $this->required('actor');
                if (! ctype_digit($id)) {
                    throw new \InvalidArgumentException('An existing actor ID is required.');
                }
                $actor = User::findOrFail((int) $id);
                app(ExperimentalMarkReset::class)->authorize($actor);
            }
            if (in_array($action, ['prepare', 'preview', 'apply'], true)) {
                $selection = $this->json('selection');
                $identities = $this->json('identities');
                $authority = $this->json('authority');
                $primarySource = $this->json('primary-source');
                $prepared = $reader->prepare($this->required('primary-workbook'), $this->required('secondary-workbook'), $selection, $identities, $authority, $primarySource);
                unset($selection, $identities, $authority, $primarySource);
                gc_collect_cycles();
                if ($action === 'prepare') {
                    $result = $prepared;
                } else {
                    $source = $this->json('source');
                    if (! hash_equals(CompletionData::hash($source), CompletionData::hash($prepared))) {
                        throw new \InvalidArgumentException('Immutable supplemental source no longer reconstructs.');
                    }
                    unset($prepared);
                    if ($action === 'preview') {
                        $result = $service->preview($actor, $source, $this->required('previous-approval-operation-id'));
                    } else {
                        if ($this->option('confirm') !== 'append-reviewed-complete-secondary-attempts') {
                            throw new \InvalidArgumentException('Explicit --confirm=append-reviewed-complete-secondary-attempts is required.');
                        }
                        $review = $this->json('review');
                        $artifacts = [['name' => 'source', 'path' => $this->required('source'), 'sha256' => $this->required('source-sha256')],
                            ['name' => 'review', 'path' => $this->required('review'), 'sha256' => $this->required('review-sha256')]];
                        $result = $service->apply($actor, $source, $review, $this->required('review-hash'), $this->required('expected-revision'), $this->required('operation-id'), $artifacts);
                    }
                }
            } else {
                $operation = $this->required('operation-id');
                $saved = $imports->status($actor, $operation);
                if (($saved['supplement_source_contract'] ?? null) !== SharedMarkSupplementSource::CONTRACT) {
                    throw new \InvalidArgumentException('This is not a supplemental marks operation.');
                }
                $result = match ($action) {
                    'status' => $saved, 'verify' => $imports->verify($actor, $operation), 'remaining' => $service->remaining($actor, $operation),
                };
            }
            CompletionFiles::write($output, $result);
            $this->line(CompletionData::json(['status' => $result['status'], 'content_hash' => CompletionData::hash($result),
                'output_sha256' => hash_file('sha256', $output), 'expected_revision' => $result['expected_revision'] ?? $result['current_revision'] ?? null,
                'counts' => $result['counts'] ?? null, 'newly_imported_results' => $result['newly_imported_results'] ?? null,
                'official_approvals_created' => $result['official_approvals_created'] ?? 0, 'php_peak_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => 'shared_supplement_stopped', 'code' => $e->errorCode ?? null, 'message' => $e->getMessage(),
                'instruction' => 'Preserve the immutable source/review and original UUID. Read status after an uncertain result. Never reset, replace the UUID, rebase or retry automatically.']));

            return self::FAILURE;
        }
    }

    private function json(string $name): array
    {
        $path = $this->required($name);
        $hash = $this->required($name.'-sha256');
        $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
        if (! is_file($path) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)
            || str_starts_with(strtolower(str_replace('\\', '/', realpath($path))), $root) || ! hash_equals($hash, hash_file('sha256', $path))) {
            throw new \InvalidArgumentException('Private immutable input changed: '.$name);
        }
        $decoded = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new \InvalidArgumentException('Expected an object input: '.$name);
        }

        return $decoded;
    }

    private function required(string $name): string
    {
        $value = $this->option($name);
        if (! is_string($value) || $value === '') {
            throw new \InvalidArgumentException('Required --'.$name);
        }

        return $value;
    }
}
