<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\RegistrationPublication;
use Illuminate\Console\Command;

/** Private operator surface. A preview never allocates an operation or grants visibility. */
final class PublishHistoricalRegistrations extends Command
{
    protected $signature = 'transcript-replacement:publish-registrations {action : preview|approve|status|verify}
        {--actor=} {--import-operation-id=} {--offering=*} {--hold-registration=*}
        {--review=} {--review-sha256=} {--review-hash=} {--expected-revision=} {--operation-id=} {--confirm=} {--output=}';

    protected $description = 'Review or explicitly publish adopted historical registrations without approving their offering';

    public function handle(RegistrationPublication $service): int
    {
        try {
            $output = $this->required('output');
            if (file_exists($output) || is_link($output) || ! is_writable(dirname($output))) {
                throw new \InvalidArgumentException;
            }
            $actor = User::findOrFail($this->required('actor'));
            $result = match ($this->argument('action')) {
                'preview' => $service->preview($actor, $this->required('import-operation-id'), $this->ids('offering'), $this->ids('hold-registration')),
                'approve' => $this->approve($service, $actor),
                'status' => $service->status($actor, $this->required('operation-id')),
                'verify' => $service->verify($actor, $this->required('operation-id')),
                default => throw new \InvalidArgumentException,
            };
            CompletionFiles::write($output, $result);
            $this->line(CompletionData::json([
                'status' => $result['status'], 'file_sha256' => hash_file('sha256', $output), 'content_hash' => CompletionData::hash($result),
                'expected_revision' => $result['expected_revision'] ?? null, 'selected' => isset($result['selected']) ? count($result['selected']) : null,
                'held' => isset($result['held']) ? count($result['held']) : null, 'published_results' => $result['published_results'] ?? null,
                'operation_id' => $result['operation_id'] ?? null,
            ]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => $e->errorCode ?? 'registration_publication_stopped',
                'instruction' => 'After uncertain approval use status and verify with the original operation ID. Never retry automatically.']));

            return self::FAILURE;
        }
    }

    private function approve(RegistrationPublication $service, User $actor): array
    {
        $path = $this->required('review');
        if ($this->required('confirm') !== 'publish-reviewed-registrations-only' || ! is_file($path) || is_link($path)) {
            throw new \InvalidArgumentException;
        }
        $bytes = file_get_contents($path);
        if (! hash_equals($this->required('review-sha256'), hash('sha256', $bytes))) {
            throw new \InvalidArgumentException;
        }

        return $service->approve($actor, json_decode($bytes, true, flags: JSON_THROW_ON_ERROR), $this->required('review-hash'),
            $this->required('expected-revision'), $this->required('operation-id'));
    }

    private function required(string $name): string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? $value : throw new \InvalidArgumentException;
    }

    private function ids(string $name): array
    {
        return array_map(fn ($id) => preg_match('/^[1-9][0-9]{0,9}$/D', $id) ? (int) $id : throw new \InvalidArgumentException, $this->option($name));
    }
}
