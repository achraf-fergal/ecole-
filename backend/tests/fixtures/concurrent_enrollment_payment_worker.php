<?php

require_once __DIR__.'/../../vendor/autoload.php';

use App\Models\Center;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Billing\EnrollmentPaymentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$host = getenv('ACCEPTANCE_DB_HOST');
$port = getenv('ACCEPTANCE_DB_PORT') ?: '3306';
$database = getenv('ACCEPTANCE_DB_DATABASE');
$username = getenv('ACCEPTANCE_DB_USERNAME');
$password = getenv('ACCEPTANCE_DB_PASSWORD') !== false ? getenv('ACCEPTANCE_DB_PASSWORD') : '';

if (! $host || ! $database || ! $username) {
    fwrite(STDERR, 'Missing acceptance database configuration.');
    exit(1);
}

config(['database.connections.mysql_acceptance' => [
    'driver' => 'mysql',
    'host' => $host,
    'port' => (int) $port,
    'database' => $database,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    'strict' => true,
    'engine' => 'InnoDB',
], 'database.default' => 'mysql_acceptance']);
DB::purge('mysql_acceptance');
DB::setDefaultConnection('mysql_acceptance');

$centerId = (int) ($argv[1] ?? 0);
$enrollmentId = (int) ($argv[2] ?? 0);
$actorId = (int) ($argv[3] ?? 0);
$key = (string) ($argv[4] ?? '');
$readyFile = (string) ($argv[5] ?? '');
$releaseFile = (string) ($argv[6] ?? '');

try {
    $center = Center::query()->findOrFail($centerId);
    $enrollment = Enrollment::query()->findOrFail($enrollmentId);
    $actor = User::query()->findOrFail($actorId);
    DB::connection()->getPdo();
    touch($readyFile);
    $deadline = microtime(true) + 20;
    while (! file_exists($releaseFile) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (! file_exists($releaseFile)) {
        throw new RuntimeException('Payment concurrency barrier timed out.');
    }

    $result = app(EnrollmentPaymentService::class)->record($center, $enrollment, $actor, [
        'months_covered' => 1,
        'amount' => '100.00',
        'payment_method' => 'cash',
        'idempotency_key' => $key,
    ]);
    echo json_encode(['payment_id' => $result['payment']->id, 'replayed' => $result['replayed']], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage());
    exit(1);
}
