<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedSportsPlanCompletion;
use Illuminate\Console\Command;

final class CompleteSharedSportsPlan extends Command
{
    protected $signature = 'transcript-replacement:shared-sports-plan {action=preview : preview|apply|status|verify}
        {--actor=} {--targets=} {--targets-hash=} {--review=} {--review-sha256=} {--review-hash=}
        {--expected-revision=} {--operation-id=} {--confirm=} {--output=}';

    protected $description = 'Review the approved 140-hour source plan and explicitly assign a bounded reviewed cohort; never resets or imports marks.';

    public function handle(SharedSportsPlanCompletion $service): int
    {
        try {
            $action = $this->argument('action');
            if (! in_array($action, ['preview', 'apply', 'status', 'verify'], true)) {
                throw new \InvalidArgumentException('Unknown source-plan action.');
            }
            $output = $this->required('output');
            $parent = realpath(dirname($output));
            $checkout = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
            if (! $parent || ! is_writable($parent) || file_exists($output) || str_starts_with(strtolower(str_replace('\\', '/', $parent).'/'), $checkout)) {
                throw new \InvalidArgumentException('Use a fresh private output filename outside the checkout.');
            }
            $id = $this->required('actor');
            if (! ctype_digit($id)) {
                throw new \InvalidArgumentException('An existing actor ID is required.');
            }
            $actor = User::findOrFail((int) $id);
            $targets = $this->read('targets', 'targets-hash');
            $result = match ($action) {
                'preview' => $service->preview($actor, $targets),
                'status' => $service->status($actor, $targets, $this->required('operation-id')),
                'verify' => $service->verify($actor, $targets, $this->required('operation-id')),
                'apply' => $this->applyReviewed($service, $actor, $targets),
            };
            CompletionFiles::write($output, $result);
            $summary = array_intersect_key($result, array_flip(['status', 'blockers', 'counts', 'expected_revision', 'revision_after', 'assigned_students', 'academic_plan_version_id', 'total_credit_hours', 'writes_performed']));
            $summary['content_hash'] = CompletionData::hash($result);
            $summary['output_sha256'] = hash_file('sha256', $output);
            $summary['php_peak_bytes'] = memory_get_peak_usage(true);
            $this->line(CompletionData::json($summary));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(($e->errorCode ?? get_class($e)).': '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function applyReviewed(SharedSportsPlanCompletion $service, User $actor, array $targets): array
    {
        if ($this->required('confirm') !== 'PUBLISH_APPROVED_140_HOUR_PLAN_AND_ASSIGN_REVIEWED_STUDENTS') {
            throw new \InvalidArgumentException('Explicit source-plan publication and student assignment confirmation is required.');
        }

        return $service->apply($actor, $targets, $this->read('review', 'review-sha256'), $this->required('review-hash'),
            $this->required('expected-revision'), $this->required('operation-id'));
    }

    private function read(string $option, string $hashOption): array
    {
        $file = $this->required($option);
        $hash = $this->required($hashOption);
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash) || ! is_file($file) || ! hash_equals($hash, hash_file('sha256', $file))) {
            throw new \InvalidArgumentException('Private artifact is missing or changed: '.$option);
        }
        $result = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($result)) {
            throw new \InvalidArgumentException('Private artifact must be a JSON object.');
        }

        return $result;
    }

    private function required(string $name): string
    {
        $value = $this->option($name);
        if (! is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('Missing --'.$name);
        }

        return $value;
    }
}
