<?php

namespace App\Console\Commands;

use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\StudentCompletion\CompletionSnapshot;
use App\Services\TranscriptReplacement\TranscriptReplacementInventory;
use Illuminate\Console\Command;

/** Offline inventory of the actual old mark scope. This is deliberately not a writer. */
final class InventoryTranscriptReplacement extends Command
{
    protected $signature = 'transcript-replacement:inventory
        {--source=} {--source-hash=} {--snapshot=} {--snapshot-hash=} {--output=}';

    protected $description = 'Inventory all current experimental marks in a local SQL snapshot, without applying it.';

    public function handle(TranscriptReplacementInventory $inventory): int
    {
        try {
            foreach (['source', 'source-hash', 'snapshot', 'snapshot-hash', 'output'] as $option) {
                if (! is_string($this->option($option)) || trim($this->option($option)) === '') {
                    throw new \InvalidArgumentException('--'.$option.' is required.');
                }
            }
            $this->fingerprint('source');
            $this->fingerprint('snapshot');
            $bundle = json_decode(file_get_contents($this->option('source')), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($bundle)) {
                throw new \InvalidArgumentException('The source bundle must be an object.');
            }
            // Read INSERT values as data only. No SQL statements are executed.
            $state = (new CompletionSnapshot)->read($this->option('snapshot'), true, true, true, true);
            $result = $inventory->build($bundle, $state, $this->option('snapshot-hash'));
            $this->fingerprint('source');
            $this->fingerprint('snapshot');
            CompletionFiles::write($this->option('output'), $result);
            $this->line(CompletionData::json([
                'status' => $result['status'],
                'experimental_mark_rows' => array_map(fn (array $table) => $table['rows'], $result['experimental_marks']),
                'related_rows' => array_map(fn (array $table) => $table['rows'], $result['related_records_for_review']),
                'blockers' => $result['blockers'],
                'database_connected' => false, 'database_writes' => false, 'apply_authorized' => false,
                'inventory_sha256' => hash_file('sha256', $this->option('output')),
                'php_peak_memory_bytes' => memory_get_peak_usage(true),
            ]));

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error(CompletionData::json(['error' => 'transcript_inventory_failed', 'message' => $error->getMessage(),
                'database_writes' => false]));

            return self::FAILURE;
        }
    }

    private function fingerprint(string $name): void
    {
        $path = $this->option($name);
        $hash = $this->option($name.'-hash');
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash) || ! is_file($path) || ! hash_equals($hash, hash_file('sha256', $path))) {
            throw new \InvalidArgumentException('The '.$name.' file is missing or its SHA-256 differs.');
        }
    }
}
