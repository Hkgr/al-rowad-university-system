<?php

namespace App\Console\Commands;

use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\StudentCompletion\CompletionSnapshot;
use App\Services\TranscriptReplacement\SharedMarkAuthorityCompiler;
use Illuminate\Console\Command;

final class PrepareSharedMarkAuthority extends Command
{
    protected $signature = 'transcript-replacement:prepare-mark-authority
        {--source=} {--source-hash=} {--snapshot=} {--snapshot-hash=} {--decisions=} {--decisions-hash=} {--output=}';

    protected $description = 'Compile explicit source-bound decisions locally; SQL is parsed as data, never imported or executed.';

    public function handle(SharedMarkAuthorityCompiler $compiler): int
    {
        try {
            $output = $this->required('output');
            $parent = realpath(dirname($output));
            $root = strtolower(str_replace('\\', '/', realpath(base_path('..'))).'/');
            if (! $parent || file_exists($output) || str_starts_with(strtolower(str_replace('\\', '/', $parent).'/'), $root)) {
                throw new \InvalidArgumentException('Choose a fresh private output outside the checkout.');
            }
            foreach (['source', 'snapshot', 'decisions'] as $name) {
                $this->fingerprint($name);
            }
            $source = json_decode(file_get_contents($this->required('source')), true, flags: JSON_THROW_ON_ERROR);
            $decisions = json_decode(file_get_contents($this->required('decisions')), true, flags: JSON_THROW_ON_ERROR);
            $state = (new CompletionSnapshot)->read($this->required('snapshot'), true, true);
            $authority = $compiler->compile($source, $state, $decisions, $this->required('snapshot-hash'));
            foreach (['source', 'snapshot', 'decisions'] as $name) {
                $this->fingerprint($name);
            }
            CompletionFiles::write($output, $authority);
            $this->line(CompletionData::json(['status' => $authority['status'], 'content_hash' => CompletionData::hash($authority),
                'output_sha256' => hash_file('sha256', $output), 'unresolved_course_source_rows' => count($authority['unresolved_course_source_rows']),
                'database_writes' => false, 'php_peak_bytes' => memory_get_peak_usage(true)]));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(CompletionData::json(['error' => 'approved_mark_preparation_stopped', 'message' => $e->getMessage(), 'database_writes' => false]));

            return self::FAILURE;
        }
    }

    private function fingerprint(string $name): void
    {
        $path = $this->required($name);
        $hash = $this->required($name.'-hash');
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash) || ! is_file($path) || ! hash_equals($hash, hash_file('sha256', $path))) {
            throw new \InvalidArgumentException('Private source fingerprint changed: '.$name);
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
