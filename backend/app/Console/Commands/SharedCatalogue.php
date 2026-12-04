<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\StudentCompletion\CompletionSnapshot;
use App\Services\TranscriptReplacement\SharedCatalogueProjection;
use App\Services\TranscriptReplacement\SharedCatalogueService;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use Illuminate\Console\Command;

final class SharedCatalogue extends Command
{
    protected $signature = 'transcript-replacement:catalogue {action : snapshot|preview|apply|status|verify}
        {--source=} {--source-hash=} {--workbook=} {--snapshot=} {--snapshot-hash=}
        {--actor=} {--review=} {--review-hash=} {--expected-revision=} {--operation-id=} {--confirm=} {--output=}';

    protected $description = 'Review and explicitly apply source-plan catalogue corrections; never replaces marks or fixed memberships.';

    public function handle(SharedCatalogueProjection $projection, SharedCatalogueService $service, SharedExamWorkbookSource $reader): int
    {
        try {
            $action = $this->argument('action');
            if (! in_array($action, ['snapshot', 'preview', 'apply', 'status', 'verify'], true)) {
                throw new \InvalidArgumentException('Unknown catalogue action.');
            }
            $this->required('output');
            // Refuse an unwritable/existing output before any write, while receipts still recover a later I/O failure.
            $path = $this->option('output');
            $parent = realpath(dirname($path));
            if ($parent === false || ! is_writable($parent) || file_exists($path)
                || str_starts_with(strtolower(str_replace('\\', '/', $parent).'/'), strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/'))) {
                throw new \InvalidArgumentException('Choose a fresh private output filename outside the checkout.');
            }
            if (in_array($action, ['snapshot', 'preview', 'apply'], true)) {
                $source = $this->load('source');
                if ($action !== 'snapshot') {
                    $this->required('workbook');
                    $rebuilt = $reader->prepare($this->option('workbook'), $source['source']['sha256']);
                    // Location is not an academic fact. Every other source fact/policy/row must reconstruct exactly.
                    $expected = $source;
                    unset($expected['source']['path'], $rebuilt['source']['path']);
                    if (! hash_equals(CompletionData::hash($expected), CompletionData::hash($rebuilt))) {
                        throw new \InvalidArgumentException('Source bundle does not reconstruct. Preserve it; do not edit it.');
                    }
                    unset($expected, $rebuilt);
                }
            }
            if ($action === 'snapshot') {
                $this->required('snapshot');
                $this->required('snapshot-hash');
                $this->fingerprint('snapshot');
                $state = (new CompletionSnapshot)->read($this->option('snapshot'), true, true, true, true);
                $result = $projection->build($source, $state) + ['snapshot_sha256' => $this->option('snapshot-hash'), 'basis' => 'LOCAL_SQL_DATA_NOT_LIVE_REVIEW'];
                $this->fingerprint('snapshot');
            } else {
                $this->required('actor');
                if (! ctype_digit($this->option('actor'))) {
                    throw new \InvalidArgumentException('An existing actor ID is required.');
                }
                $actor = User::findOrFail((int) $this->option('actor'));
                if ($action === 'preview') {
                    $result = $service->preview($actor, $source);
                } elseif ($action === 'apply') {
                    foreach (['review', 'review-hash', 'expected-revision', 'operation-id'] as $name) {
                        $this->required($name);
                    }
                    if ($this->option('confirm') !== 'apply-catalogue-only') {
                        throw new \InvalidArgumentException('Explicit --confirm=apply-catalogue-only is required.');
                    }
                    $review = json_decode(file_get_contents($this->option('review')), true, flags: JSON_THROW_ON_ERROR);
                    $result = $service->apply($actor, $source, $review, $this->option('review-hash'), $this->option('expected-revision'), $this->option('operation-id'));
                } else {
                    $this->required('operation-id');
                    $result = $action === 'status' ? $service->status($actor, $this->option('operation-id')) : $service->verify($actor, $this->option('operation-id'));
                }
            }
            if (isset($source)) {
                $this->fingerprint('source');
            }
            CompletionFiles::write($path, $result);
            $this->line(CompletionData::json(['status' => $result['status'], 'output_sha256' => hash_file('sha256', $path),
                'content_hash' => CompletionData::hash($result), 'expected_revision' => $result['expected_revision'] ?? null,
                'changes' => count($result['changes'] ?? $result['proposal']['changes'] ?? []),
                'blocked_rows' => $result['blocked_rows'] ?? $result['proposal']['blocked_rows'] ?? null,
                'title_decisions_profile' => $result['title_decisions_profile'] ?? null,
                'approved_title_rows' => count($result['proposal']['title_decisions'] ?? $result['approved_title_decisions'] ?? []),
                'blockers' => $result['blockers'] ?? [], 'php_peak_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => 'shared_catalogue_stopped', 'message' => $e->getMessage(),
                'instruction' => 'Preserve source/review/UUID. Read status after an uncertain response; never invent a replacement operation.']));

            return self::FAILURE;
        }
    }

    private function load(string $option): array
    {
        $this->required($option);
        $this->required($option.'-hash');
        $this->fingerprint($option);
        $value = json_decode(file_get_contents($this->option($option)), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new \InvalidArgumentException('Source must be a recognized object.');
        }

        return $value;
    }

    private function fingerprint(string $option): void
    {
        $path = $this->option($option);
        $hash = $this->option($option.'-hash');
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash) || ! is_file($path) || ! hash_equals($hash, hash_file('sha256', $path))) {
            throw new \InvalidArgumentException('Source fingerprint changed: '.$option);
        }
    }

    private function required(string $name): void
    {
        if (! is_string($this->option($name)) || trim($this->option($name)) === '') {
            throw new \InvalidArgumentException('--'.$name.' is required.');
        }
    }
}
