<?php

namespace App\Console\Commands;

use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\SharedExamWorkbookSource;
use App\Services\TranscriptReplacement\TranscriptWorkbookSource;
use Illuminate\Console\Command;

final class PrepareTranscriptReplacement extends Command
{
    protected $signature = 'transcript-replacement:prepare {--workbook=} {--workbook-hash=} {--output=} {--profile=shared-exam-plan-v3}';

    protected $description = 'Prepare the selected transcript workbook offline; never delete or apply academic data.';

    public function handle(TranscriptWorkbookSource $source): int
    {
        try {
            foreach (['workbook', 'workbook-hash', 'output'] as $name) {
                if (! is_string($this->option($name)) || trim($this->option($name)) === '') {
                    throw new \InvalidArgumentException('--'.$name.' is required.');
                }
            }
            $reader = match ($this->option('profile')) {
                SharedExamWorkbookSource::PROFILE => app(SharedExamWorkbookSource::class),
                'transcript-v2' => $source,
                default => throw new \InvalidArgumentException('Unknown source profile; no fallback is allowed.'),
            };
            $bundle = $reader->prepare($this->option('workbook'), $this->option('workbook-hash'));
            CompletionFiles::write($this->option('output'), $bundle);
            $this->line(CompletionData::json(['status' => $bundle['status'], 'counts' => $bundle['counts'],
                'bundle_sha256' => hash_file('sha256', $this->option('output')), 'database_writes' => false,
                'php_peak_memory_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error(CompletionData::json(['error' => 'transcript_preparation_failed', 'message' => $error->getMessage(),
                'database_writes' => false]));

            return self::FAILURE;
        }
    }
}
