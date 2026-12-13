<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentBirthplaces\BirthplaceReconciliation;
use App\Services\StudentBirthplaces\BirthplaceSource;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use Illuminate\Console\Command;

final class ReconcileStudentBirthplaces extends Command
{
    protected $signature = 'students:birthplaces {action : prepare|preview|apply|status|verify}
        {--actor=} {--roster=} {--roster-sha256=} {--transcript=} {--transcript-sha256=}
        {--source=} {--source-sha256=} {--review=} {--review-sha256=} {--review-hash=}
        {--expected-revision=} {--operation-id=} {--confirm=} {--output=}';

    protected $description = 'Prepare, review and explicitly fill empty student birthplaces by university number only.';

    public function handle(BirthplaceSource $sourceReader, BirthplaceReconciliation $service): int
    {
        try {
            $action = $this->argument('action');
            if (! in_array($action, ['prepare', 'preview', 'apply', 'status', 'verify'], true)) {
                throw new \InvalidArgumentException('Unknown birthplace action.');
            }
            $output = $this->required('output');
            $parent = realpath(dirname($output));
            $root = strtolower(str_replace('\\', '/', realpath(base_path('..')))).'/';
            if (! $parent || file_exists($output) || ! is_writable($parent) || str_starts_with(strtolower(str_replace('\\', '/', $parent)).'/', $root)) {
                throw new \InvalidArgumentException('Use a fresh private output filename outside the checkout.');
            }
            $actor = null;
            if ($action !== 'prepare') {
                $id = $this->required('actor');
                if (! ctype_digit($id)) {
                    throw new \InvalidArgumentException('An existing actor ID is required.');
                }
                $actor = User::findOrFail((int) $id);
                $service->authorize($actor);
            }
            if (in_array($action, ['prepare', 'preview', 'apply'], true)) {
                $prepared = $sourceReader->prepare($this->required('roster'), $this->required('roster-sha256'), $this->required('transcript'), $this->required('transcript-sha256'));
                if ($action === 'prepare') {
                    $result = $prepared;
                } else {
                    $source = $this->read('source');
                    if (! hash_equals(CompletionData::hash($source), CompletionData::hash($prepared))) {
                        throw new \InvalidArgumentException('The immutable source no longer reconstructs.');
                    }
                    unset($prepared);
                    if ($action === 'preview') {
                        $result = $service->preview($actor, $source);
                    } else {
                        if ($this->option('confirm') !== 'fill-reviewed-empty-birthplaces') {
                            throw new \InvalidArgumentException('Explicit --confirm=fill-reviewed-empty-birthplaces is required.');
                        }
                        $result = $service->apply($actor, $source, $this->read('review'), $this->required('review-hash'), $this->required('expected-revision'), $this->required('operation-id'));
                    }
                }
            } else {
                $result = $action === 'status' ? $service->status($actor, $this->required('operation-id')) : $service->verify($actor, $this->required('operation-id'));
            }
            CompletionFiles::write($output, $result);
            $this->line(CompletionData::json(['status' => $result['status'], 'content_hash' => CompletionData::hash($result),
                'output_sha256' => hash_file('sha256', $output), 'counts' => $result['counts'] ?? null,
                'updated_students' => $result['updated_students'] ?? null, 'blocked_students' => $result['blocked_students'] ?? null,
                'expected_revision' => $result['expected_revision'] ?? null, 'php_peak_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => 'student_birthplaces_stopped', 'code' => $e->errorCode ?? null, 'message' => $e->getMessage(),
                'instruction' => 'Preserve the immutable source/review and original UUID; read status after an uncertain result. Never automatically retry or rebase.']));

            return self::FAILURE;
        }
    }

    private function read(string $option): array
    {
        $path = $this->required($option);
        $hash = $this->required($option.'-sha256');
        $root = strtolower(str_replace('\\', '/', realpath(base_path('..')))).'/';
        if (! is_file($path) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)
            || str_starts_with(strtolower(str_replace('\\', '/', realpath($path))), $root)
            || ! hash_equals($hash, hash_file('sha256', $path))) {
            throw new \InvalidArgumentException('Immutable private input changed: '.$option);
        }
        $value = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new \InvalidArgumentException('Expected an object input.');
        }

        return $value;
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
