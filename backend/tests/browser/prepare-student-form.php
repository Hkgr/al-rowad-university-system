<?php

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\StudentDisciplineFixture;
use Tests\Support\StudentFormFixture;

$database = $argv[1] ?? '';
$output = $argv[2] ?? '';
if (! str_starts_with(basename($database), 'student-discipline-form-') || ! str_ends_with($database, '.sqlite') || $output === '') {
    throw new InvalidArgumentException('Use a disposable student-discipline-form-*.sqlite and a private credential path.');
}
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}
if (! file_exists($database)) {
    touch($database);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
StudentFormFixture::install();
$identities = [];
foreach (['operator' => ['registration_officer', 'program'], 'vp' => ['vice_president_administrative', 'university']] as $key => [$role, $scope]) {
    $permissions = ['students.view', 'students.manage'];
    if ($key === 'vp') {
        $permissions[] = 'vice_presidency.administrative.access';
    }
    $actor = StudentDisciplineFixture::actor($role, $permissions, $scope);
    $identities[$key] = ['token' => $actor->createToken('synthetic-student-form')->plainTextToken,
        'user' => ['user_id' => $actor->user_id, 'roles' => [$role], 'permissions' => $permissions, 'access_scopes' => [['type' => $scope, 'id' => 1]]]];
}
file_put_contents($output, json_encode($identities, JSON_THROW_ON_ERROR));
echo "Synthetic fixture ready; credentials written privately.\n";
