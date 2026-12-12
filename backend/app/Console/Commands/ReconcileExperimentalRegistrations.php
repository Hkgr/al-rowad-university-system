<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\ExperimentalRegistrationCorrection;
use App\Services\TranscriptReplacement\ExperimentalRegistrationReview;
use Illuminate\Console\Command;

final class ReconcileExperimentalRegistrations extends Command
{
    protected $signature = 'transcript-replacement:experimental-registrations {action : preview|apply|status|verify}
        {--actor=} {--manifest=} {--manifest-sha256=} {--source=} {--source-sha256=} {--authority=} {--authority-sha256=} {--workbook=}
        {--review=} {--review-sha256=} {--review-hash=} {--expected-revision=} {--operation-id=} {--confirm=} {--output=}';

    protected $description = 'Explicitly review and void empty experimental registrations; retain records, components and academic evidence.';

    public function handle(ExperimentalRegistrationCorrection $service, ExperimentalRegistrationReview $policy, ExperimentalMarkReset $access): int
    {
        try {
            $action = $this->argument('action');
            if (! in_array($action, ['preview', 'apply', 'status', 'verify'], true)) {
                throw new \InvalidArgumentException('Use preview, apply, status or verify.');
            }
            $id = $this->required('actor');
            if (! ctype_digit($id)) {
                throw new \InvalidArgumentException('An existing actor ID is required.');
            }
            $actor = User::findOrFail((int) $id);
            $access->authorize($actor);
            $output = $this->required('output');
            $parent = realpath(dirname($output));
            $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
            if (! $parent || ! is_writable($parent) || file_exists($output) || str_starts_with(strtolower(str_replace('\\', '/', $parent).'/'), $root)) {
                throw new \InvalidArgumentException('A fresh private output outside the checkout is required.');
            }
            if (in_array($action, ['status', 'verify'], true)) {
                $result = $action === 'status' ? $service->status($actor, $this->required('operation-id')) : $service->verify($actor, $this->required('operation-id'));
            } else {
                $manifest = $this->artifact('manifest', 'manifest-sha256');
                $bundle = $this->artifact('source', 'source-sha256');
                $authority = $this->artifact('authority', 'authority-sha256');
                if (($manifest['source_file_sha256'] ?? null) !== $this->required('source-sha256') || ($manifest['authority_file_sha256'] ?? null) !== $this->required('authority-sha256')) {
                    throw new \InvalidArgumentException('Manifest source files changed.');
                }
                $current = $policy->currentEnrollment($this->required('workbook'), $bundle['source']['sha256']);
                if ($action === 'preview') {
                    $result = $service->preview($actor, $manifest, $bundle, $authority, $current);
                } else {
                    if ($this->option('confirm') !== 'void-reviewed-empty-experimental-registrations') {
                        throw new \InvalidArgumentException('Explicit --confirm=void-reviewed-empty-experimental-registrations is required.');
                    }
                    $review = $this->artifact('review', 'review-sha256');
                    $result = $service->apply($actor, $manifest, $bundle, $authority, $current, $review, $this->required('review-hash'), $this->required('expected-revision'), $this->required('operation-id'));
                }
            }
            CompletionFiles::write($output, $result);
            $this->line(CompletionData::json(['status' => $result['status'], 'content_hash' => CompletionData::hash($result), 'output_sha256' => hash_file('sha256', $output),
                'expected_revision' => $result['expected_revision'] ?? null, 'voided_registrations' => $result['voided_registrations'] ?? null,
                'reviewed_registrations' => isset($result['actions']) ? count($result['actions']) : null,
                'blocked_registrations' => isset($result['actions']) ? count(array_filter($result['actions'], fn ($r) => ! $r['eligible'])) : null,
                'marks_changed' => $result['marks_changed'] ?? false, 'php_peak_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => 'experimental_registration_correction_stopped', 'code' => $e->errorCode ?? null, 'message' => $e->getMessage(),
                'instruction' => 'Preserve source, manifest, review and the original UUID. Read status after an uncertain response; never automatically retry or rebase.']));

            return self::FAILURE;
        }
    }

    private function artifact(string $name, string $shaName): array
    {
        $file = $this->required($name);
        $sha = $this->required($shaName);
        $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
        if (! preg_match('/^[a-f0-9]{64}$/D', $sha) || ! is_file($file) || ! hash_equals($sha, hash_file('sha256', $file))
            || str_starts_with(strtolower(str_replace('\\', '/', realpath($file))), $root)) {
            throw new \InvalidArgumentException('Immutable private artifact missing or changed: '.$name);
        }
        $value = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new \InvalidArgumentException('A JSON object is required: '.$name);
        }

        return $value;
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
