<?php

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\StudentDisciplineFixture;
use Tests\Support\StudentStatementFixture;

$database = $argv[1] ?? '';
$output = $argv[2] ?? '';
if (! str_starts_with(basename($database), 'student-discipline-statement-') || ! str_ends_with($database, '.sqlite') || $output === '') {
    throw new InvalidArgumentException('Use a disposable student-discipline-statement-*.sqlite and private credential path.');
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
StudentStatementFixture::install();
$identities = [];
foreach (['operator' => 'registration_officer', 'exam' => 'exam_officer', 'admin' => 'super_admin'] as $key => $role) {
    $actor = StudentDisciplineFixture::actor($role, ['students.view'], 'program');
    $identities[$key] = ['token' => $actor->createToken('synthetic-statement-session')->plainTextToken,
        'user' => ['user_id' => $actor->user_id, 'roles' => [$role], 'permissions' => ['students.view'], 'access_scopes' => [['type' => 'program', 'id' => 1]]]];
}
file_put_contents($output, json_encode($identities, JSON_THROW_ON_ERROR));
echo "Synthetic fixture ready; credentials written privately.\n";
