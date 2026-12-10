<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use Illuminate\Console\Command;

final class ReplaceExperimentalMarks extends Command
{
    protected $signature = 'transcript-replacement:marks {action : reset-preview|reset|status|verify-reset}
        {--actor=} {--bundle-hash=} {--review=} {--review-sha256=} {--review-hash=}
        {--expected-revision=} {--operation-id=} {--confirm=} {--output=} {--import-preflight=} {--import-preflight-sha256=}';

    protected $description = 'Review and explicitly clear experimental marks; preserves registrations, definitions and audit history.';

    public function handle(ExperimentalMarkReset $service): int
    {
        try {
            $action = $this->argument('action');
            if (! in_array($action, ['reset-preview', 'reset', 'status', 'verify-reset'], true)) {
                throw new \InvalidArgumentException('Unknown marks action.');
            }
            $output = $this->required('output');
            $parent = realpath(dirname($output));
            $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
            if (! $parent || ! is_writable($parent) || file_exists($output)
                || str_starts_with(strtolower(str_replace('\\', '/', $parent).'/'), $root)) {
                throw new \InvalidArgumentException('A fresh private output filename outside the checkout is required.');
            }
            $actorId = $this->required('actor');
            if (! ctype_digit($actorId)) {
                throw new \InvalidArgumentException('An existing actor ID is required.');
            }
            $actor = User::findOrFail((int) $actorId);
            $service->authorize($actor);
            if ($action === 'reset-preview') {
                $result = $service->preview($actor, $this->required('bundle-hash'));
            } elseif ($action === 'reset') {
                if ($this->option('confirm') !== 'clear-all-experimental-marks') {
                    throw new \InvalidArgumentException('Explicit --confirm=clear-all-experimental-marks is required.');
                }
                $path = $this->required('review');
                $sha = $this->required('review-sha256');
                if (! is_file($path) || ! preg_match('/^[a-f0-9]{64}$/D', $sha) || ! hash_equals($sha, hash_file('sha256', $path))) {
                    throw new \InvalidArgumentException('The immutable private reset review/backup is missing or changed.');
                }
                $review = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($review)) {
                    throw new \InvalidArgumentException('Invalid reset review.');
                }
                $preflight = null;
                if ($this->option('import-preflight') !== null) {
                    $pf = $this->required('import-preflight');
                    $pfHash = $this->required('import-preflight-sha256');
                    if (! is_file($pf) || ! preg_match('/^[a-f0-9]{64}$/D', $pfHash) || ! hash_equals($pfHash, hash_file('sha256', $pf))) {
                        throw new \InvalidArgumentException('The immutable import preflight is missing or changed.');
                    }
                    $preflight = json_decode(file_get_contents($pf), true, flags: JSON_THROW_ON_ERROR);
                }
                $result = $service->reset($actor, $review, $this->required('review-hash'), $this->required('expected-revision'),
                    $this->required('operation-id'), $path, $sha, $preflight);
            } else {
                $id = $this->required('operation-id');
                $result = $action === 'status' ? $service->status($actor, $id) : $service->verify($actor, $id);
            }
            CompletionFiles::write($output, $result);
            $this->line(CompletionData::json(['status' => $result['status'], 'output_sha256' => hash_file('sha256', $output),
                'content_hash' => CompletionData::hash($result), 'expected_revision' => $result['expected_revision'] ?? null,
                'counts' => $result['counts'] ?? null, 'blockers' => $result['blockers'] ?? [], 'php_peak_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => 'experimental_marks_stopped', 'code' => $e->errorCode ?? null, 'message' => $e->getMessage(),
                'instruction' => 'Preserve the backup, review and UUID. Read status after an uncertain response. No automatic replay.']));

            return self::FAILURE;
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
