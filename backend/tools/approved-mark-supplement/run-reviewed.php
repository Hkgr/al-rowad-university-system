<?php

/** Private package launcher. Does not deploy, migrate, reset, change identities or publish offerings. */
use AlRowad\Operator\ExperimentalRegistrationPreview\ReadOnlySqlGuard;
use App\Models\User;
use App\Services\StudentCompletion\CompletionData;
use App\Services\StudentCompletion\CompletionFiles;
use App\Services\TranscriptReplacement\ExperimentalMarkReset;
use App\Services\TranscriptReplacement\SharedMarkImport;
use App\Services\TranscriptReplacement\SharedMarkPublication;
use App\Services\TranscriptReplacement\SharedMarkSupplement;
use App\Services\TranscriptReplacement\SharedMarkSupplementSource;
use App\Support\SharedExaminationOutcome;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$start = microtime(true);
try {
    [$script, $backend, $mode, $package, $output, $reviewDirectory] = $argv + array_fill(0, 6, '');
    $backend = realpath($backend);
    $package = realpath($package);
    $output = realpath($output);
    if (! $backend || ! $package || ! $output || ! is_file($backend.'/artisan')) {
        throw new RuntimeException('Explicit backend, private package and fresh output directories are required.');
    }
    $checkout = strtolower(str_replace('\\', '/', realpath($backend.'/..'))).'/';
    if (str_starts_with(strtolower(str_replace('\\', '/', $package)).'/', $checkout) || str_starts_with(strtolower(str_replace('\\', '/', $output)).'/', $checkout)) {
        throw new RuntimeException('The package and reports must stay outside the checkout/public tree.');
    }
    require $backend.'/vendor/autoload.php';
    if (! class_exists(SharedMarkSupplementSource::class) || SharedMarkSupplementSource::CONTRACT !== 'shared-secondary-whole-attempts.source.v1'
        || ! defined(SharedExaminationOutcome::class.'::SUPPLEMENT_CONTRACT') || ! method_exists(SharedMarkImport::class, 'recordSupplement')) {
        throw new RuntimeException('The supplemental-source implementation is not deployed; this launcher never deploys code.');
    }
    $read = static fn ($path) => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $manifestPath = $package.'/manifest.json';
    $manifest = $read($manifestPath);
    if (($manifest['contract'] ?? null) !== 'approved-whole-supplement.operator.v1' || ! is_int($manifest['actor_id'] ?? null)) {
        throw new RuntimeException('Unknown operator manifest.');
    }
    $input = [];
    foreach ($manifest['files'] as $name => $definition) {
        if (basename($definition['file']) !== $definition['file'] || ! preg_match('/^[a-f0-9]{64}$/D', $definition['sha256'])) {
            throw new RuntimeException('Invalid private input reference.');
        }
        $input[$name] = $package.'/'.$definition['file'];
        if (in_array($mode, ['preview', 'apply', 'explicit-replay'], true)
            && (! is_file($input[$name]) || ! hash_equals($definition['sha256'], hash_file('sha256', $input[$name])))) {
            throw new RuntimeException('Immutable private input changed: '.$name);
        }
    }
    $app = require $backend.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $guard = null;
    $queries = 0;
    $queryMs = 0.0;
    $installReadGuard = function () use (&$guard, $backend) {
        if ($guard !== null) {
            return;
        }
        require_once $backend.'/tools/experimental-registration-preview/ReadOnlySqlGuard.php';
        $guard = new ReadOnlySqlGuard;
        DB::connection()->beforeExecuting(fn ($sql) => $guard->assertRead($sql));
    };
    if (in_array($mode, ['preview', 'status', 'verify', 'remaining'], true)) {
        $installReadGuard();
    }
    DB::listen(function ($q) use (&$queries, &$queryMs) {
        $queries++;
        $queryMs += $q->time;
    });
    $actor = User::findOrFail($manifest['actor_id']);
    app(ExperimentalMarkReset::class)->authorize($actor);
    $run = function (array $args, string $filename) use ($output, $read) {
        echo 'STAGE='.strtoupper($args['action']).PHP_EOL;
        $args['--output'] = $output.'/'.$filename;
        $exit = Artisan::call('transcript-replacement:supplement-marks', $args);
        echo Artisan::output();
        if ($exit !== 0 || ! is_file($args['--output'])) {
            throw new RuntimeException('Supplement stopped; preserve the original UUID/review and read status.');
        }

        return $read($args['--output']);
    };
    if ($mode === 'preview') {
        $previous = app(SharedMarkPublication::class)->status($actor, $manifest['previous_approval_operation_id']);
        if (! hash_equals($manifest['previous_approval_result_hash'], CompletionData::hash($previous))) {
            throw new RuntimeException('Previous publication receipt differs.');
        }
        $base = ['--actor' => (string) $manifest['actor_id'], '--primary-workbook' => $input['primary-workbook'], '--secondary-workbook' => $input['secondary-workbook']];
        foreach (['selection', 'identities', 'authority', 'primary-source', 'source'] as $name) {
            $base['--'.$name] = $input[$name];
            $base['--'.$name.'-sha256'] = $manifest['files'][$name]['sha256'];
        }
        $review = $run($base + ['action' => 'preview', '--previous-approval-operation-id' => $manifest['previous_approval_operation_id']], 'review.json');
        if ($review['status'] !== 'REVIEW_REQUIRED' || $review['counts']['requested'] !== $manifest['selected_count']
            || $review['counts']['selected'] !== $manifest['selected_count'] || $review['counts']['held'] !== 0
            || $review['counts']['resolved_identities'] !== $manifest['resolved_identity_count'] || $review['counts']['changed_identities'] !== 0) {
            throw new RuntimeException('Current live review differs from the exact approved selection or resolved identities. No UUID was created.');
        }
        CompletionFiles::write($output.'/review-context.json', ['contract' => SharedMarkSupplement::REVIEW, 'manifest_sha256' => hash_file('sha256', $manifestPath),
            'review_file_sha256' => hash_file('sha256', $output.'/review.json'), 'review_hash' => CompletionData::hash($review),
            'expected_revision' => $review['expected_revision'], 'base_arguments' => $base, 'selected_count' => $manifest['selected_count']]);
        echo 'PRIVATE_REVIEW_DIRECTORY='.$output.PHP_EOL;
        echo 'READ_ONLY_PREVIEW_FINISHED: no marks, registrations, identities or approvals changed; no operation UUID created.'.PHP_EOL;
    } else {
        $reviewDirectory = realpath($reviewDirectory);
        if (! $reviewDirectory || str_starts_with(strtolower(str_replace('\\', '/', $reviewDirectory)).'/', $checkout)) {
            throw new RuntimeException('Use the exact private review directory printed by preview.');
        }
        $context = $read($reviewDirectory.'/review-context.json');
        if (($context['contract'] ?? null) !== SharedMarkSupplement::REVIEW || ! hash_equals($context['manifest_sha256'], hash_file('sha256', $manifestPath))
            || ! hash_equals($context['review_file_sha256'], hash_file('sha256', $reviewDirectory.'/review.json'))) {
            throw new RuntimeException('Original review context changed.');
        }
        $operationFile = $reviewDirectory.'/supplement-operation.json';
        if ($mode === 'apply') {
            if (file_exists($operationFile)) {
                throw new RuntimeException('An operation already exists. Read status; never create another UUID or automatically retry.');
            }
            $uuid = (string) Str::uuid();
            $args = $context['base_arguments'] + ['action' => 'apply', '--review' => $reviewDirectory.'/review.json', '--review-sha256' => $context['review_file_sha256'],
                '--review-hash' => $context['review_hash'], '--expected-revision' => $context['expected_revision'], '--operation-id' => $uuid,
                '--confirm' => 'append-reviewed-complete-secondary-attempts'];
            CompletionFiles::write($operationFile, ['operation_id' => $uuid, 'review_context_hash' => CompletionData::hash($context), 'arguments' => $args]);
        } else {
            if (! is_file($operationFile)) {
                throw new RuntimeException('No operation was persisted for this review.');
            }
            $operation = $read($operationFile);
            $uuid = $operation['operation_id'];
            $args = $operation['arguments'];
            if (! Str::isUuid($uuid) || ($args['--operation-id'] ?? null) !== $uuid || ($operation['review_context_hash'] ?? null) !== CompletionData::hash($context)
                || ($args['--expected-revision'] ?? null) !== $context['expected_revision'] || ($args['--review-hash'] ?? null) !== $context['review_hash']) {
                throw new RuntimeException('Persisted operation intent differs.');
            }
        }
        $originalArguments = $context['base_arguments'] + ['action' => 'apply', '--review' => $reviewDirectory.'/review.json', '--review-sha256' => $context['review_file_sha256'],
            '--review-hash' => $context['review_hash'], '--expected-revision' => $context['expected_revision'], '--operation-id' => $uuid,
            '--confirm' => 'append-reviewed-complete-secondary-attempts'];
        if (CompletionData::hash($args) !== CompletionData::hash($originalArguments)) {
            throw new RuntimeException('Persisted request arguments changed; no replacement operation is created.');
        }
        echo 'OPERATION_ID='.$uuid.PHP_EOL.'OPERATION_FILE='.$operationFile.PHP_EOL;
        if (in_array($mode, ['apply', 'explicit-replay'], true)) {
            $run($args, $mode.'.json');
            $installReadGuard();
        }
        $readBase = ['--actor' => (string) $manifest['actor_id'], '--operation-id' => $uuid];
        if ($mode === 'status') {
            $run($readBase + ['action' => 'status'], 'status.json');
        } elseif ($mode === 'remaining') {
            $run($readBase + ['action' => 'remaining'], 'remaining.json');
        } else {
            $verified = $run($readBase + ['action' => 'verify'], 'verify.json');
            if ($verified['status'] !== 'VERIFIED') {
                throw new RuntimeException('Current verification is not VERIFIED. Preserve all artifacts; no retry or repair is performed.');
            }
            if ($mode !== 'verify') {
                $run($readBase + ['action' => 'remaining'], 'remaining.json');
            }
        }
    }
    echo CompletionData::json(['elapsed_seconds' => round(microtime(true) - $start, 3), 'queries' => $queries, 'query_ms' => round($queryMs, 3),
        'php_peak_bytes' => memory_get_peak_usage(true), 'read_guard_rejections' => $guard?->rejections() ?? [],
        'write_requested' => in_array($mode, ['apply', 'explicit-replay'], true), 'offering_approval_requested' => false]).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'SUPPLEMENT_STOPPED: '.($e->errorCode ?? get_class($e)).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
