<?php

require_once __DIR__.'/../../vendor/autoload.php';

use App\Models\Center;
use App\Models\Lead;
use App\Models\User;
use App\Services\Admissions\LeadStudentConversionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$host = getenv('ACCEPTANCE_DB_HOST');
$port = getenv('ACCEPTANCE_DB_PORT') ?: '3306';
$database = getenv('ACCEPTANCE_DB_DATABASE');
$username = getenv('ACCEPTANCE_DB_USERNAME');
$password = getenv('ACCEPTANCE_DB_PASSWORD') !== false ? getenv('ACCEPTANCE_DB_PASSWORD') : '';

if (! $host || ! $database || ! $username) {
    echo json_encode(['status' => 'error', 'message' => 'Missing ACCEPTANCE_DB_* environment variables.']);
    exit(1);
}

config([
    'database.connections.mysql_acceptance' => [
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
        'engine' => null,
    ],
    'database.default' => 'mysql_acceptance',
]);

DB::purge('mysql_acceptance');
DB::setDefaultConnection('mysql_acceptance');
Notification::fake();

$action = $argv[1] ?? '';
$rawToken = $argv[2] ?? '';
$userId = isset($argv[3]) ? (int) $argv[3] : 0;
$centerId = isset($argv[4]) ? (int) $argv[4] : 0;
$leadId = isset($argv[5]) ? (int) $argv[5] : 0;
$actorId = isset($argv[6]) ? (int) $argv[6] : 0;

/** @var LeadStudentConversionService $service */
$service = $app->make(LeadStudentConversionService::class);

try {
    if ($action === 'accept') {
        $user = User::query()->findOrFail($userId);
        $result = $service->acceptInvitation($rawToken, $user);
        echo json_encode([
            'status' => 'ok',
            'already_accepted' => $result['already_accepted'],
            'student_profile_id' => $result['student_profile']->id,
        ]);
        exit(0);
    }

    if ($action === 'cancel') {
        $center = Center::query()->findOrFail($centerId);
        $lead = Lead::query()->findOrFail($leadId);
        $actor = User::query()->findOrFail($actorId);
        $invitation = $service->cancelInvitation($center, $lead, $actor);
        echo json_encode([
            'status' => 'ok',
            'invitation_status' => $invitation->computedStatus(),
        ]);
        exit(0);
    }

    if ($action === 'resend') {
        $center = Center::query()->findOrFail($centerId);
        $lead = Lead::query()->findOrFail($leadId);
        $actor = User::query()->findOrFail($actorId);
        $result = $service->resendInvitation($center, $lead, $actor);
        echo json_encode([
            'status' => 'ok',
            'invitation_id' => $result['invitation']->id,
        ]);
        exit(0);
    }

    echo json_encode(['status' => 'error', 'message' => "Unknown action: {$action}"]);
    exit(1);
} catch (ValidationException $e) {
    echo json_encode([
        'status' => 'validation_error',
        'errors' => $e->errors(),
    ]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode([
        'status' => 'error',
        'class' => get_class($e),
        'message' => $e->getMessage(),
    ]);
    exit(1);
}
