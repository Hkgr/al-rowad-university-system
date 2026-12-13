<?php

/** Private source package -> authorized, non-locking read only. Never installs the field. */
use AlRowad\Operator\ExperimentalRegistrationPreview\ReadOnlySqlGuard;
use App\Services\StudentBirthplaces\BirthplaceSource;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$start = microtime(true);
try {
    [$script, $backend, $package, $actor, $output] = $argv + array_fill(0, 5, '');
    $backend = realpath($backend);
    $package = realpath($package);
    if (! $backend || ! $package || ! is_file($backend.'/artisan') || ! ctype_digit($actor)) {
        throw new RuntimeException('Explicit backend, private package, actor ID and fresh output filename required.');
    }
    require $backend.'/vendor/autoload.php';
    $manifest = json_decode(file_get_contents($package.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    if (($manifest['contract'] ?? null) !== 'student-birthplaces.operator.v1' || ($manifest['policy'] ?? null) !== BirthplaceSource::POLICY) {
        throw new RuntimeException('Unknown birthplace source package.');
    }
    $args = ['action' => 'preview', '--actor' => $actor, '--output' => $output];
    foreach (['roster', 'transcript', 'source'] as $name) {
        $definition = $manifest['files'][$name];
        if (basename($definition['file']) !== $definition['file'] || ! preg_match('/^[a-f0-9]{64}$/D', $definition['sha256'])
            || ! is_file($package.'/'.$definition['file']) || ! hash_equals($definition['sha256'], hash_file('sha256', $package.'/'.$definition['file']))) {
            throw new RuntimeException('Private source changed: '.$name);
        }
        $args['--'.$name] = $package.'/'.$definition['file'];
        $args['--'.$name.'-sha256'] = $definition['sha256'];
    }
    $app = require $backend.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    require_once $backend.'/tools/experimental-registration-preview/ReadOnlySqlGuard.php';
    $guard = new ReadOnlySqlGuard;
    DB::connection()->beforeExecuting(fn ($sql) => $guard->assertRead($sql));
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $exit = Artisan::call('students:birthplaces', $args);
    echo Artisan::output();
    echo json_encode(['read_only' => true, 'database_writes' => false, 'operation_uuid_created' => false, 'queries' => $queries, 'rejections' => $guard->rejections(), 'elapsed_seconds' => round(microtime(true) - $start, 3), 'php_peak_bytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR).PHP_EOL;
    exit($exit);
} catch (Throwable $e) {
    fwrite(STDERR, 'BIRTHPLACE_PREVIEW_STOPPED: '.$e->getMessage().PHP_EOL);
    exit(1);
}
