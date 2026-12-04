<?php

require_once __DIR__.'/../../vendor/autoload.php';

use App\Models\Center;
use App\Models\Course;
use App\Models\Cohort;
use App\Models\Enrollment;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Admissions\StudentEnrollmentHandoffService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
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

$centerId = (int) ($argv[1] ?? 0);
$profileId = (int) ($argv[2] ?? 0);
$courseId = (int) ($argv[3] ?? 0);
$actorId = (int) ($argv[4] ?? 0);
$cohortId = isset($argv[5]) && $argv[5] !== 'null' ? (int) $argv[5] : null;
$operation = $argv[6] ?? 'enroll';
$operationValue = $argv[7] ?? null;

/** @var StudentEnrollmentHandoffService $service */
$service = $app->make(StudentEnrollmentHandoffService::class);

try {
    $center = Center::query()->findOrFail($centerId);
    $profile = StudentProfile::query()->findOrFail($profileId);
    $course = Course::query()->findOrFail($courseId);
    $actor = User::query()->findOrFail($actorId);

    if ($operation === 'legacy') {
        $result = $service->enrollMember($center, $course, $profile->user, $actor, $cohortId);
    } elseif ($operation === 'move') {
        $result = ['enrollment' => $service->updateEnrollment($center, (int) $operationValue, $actor, Enrollment::STATUS_ACTIVE, $cohortId, true)];
    } elseif ($operation === 'capacity') {
        $service->updateCohort($center, (int) $cohortId, ['capacity' => (int) $operationValue]);
        $result = [];
    } elseif ($operation === 'cancel_cohort') {
        $service->updateCohort($center, (int) $cohortId, ['status' => Cohort::STATUS_CANCELLED]);
        $result = [];
    } elseif ($operation === 'unpublish_course') {
        DB::transaction(function () use ($center, $course): void {
            Center::query()->whereKey($center->id)->lockForUpdate()->firstOrFail();
            $lockedCourse = Course::query()->forCenter($center->id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lockedCourse->update(['status' => 'draft', 'published_at' => null]);
        }, 3);
        $result = [];
    } elseif ($operation === 'suspend_center') {
        DB::transaction(function () use ($center): void {
            Center::query()->whereKey($center->id)->lockForUpdate()->firstOrFail()->update(['status' => 'suspended']);
        }, 3);
        $result = [];
    } else {
        $result = $service->enrollStudent(
            center: $center,
            studentProfile: $profile,
            course: $course,
            actor: $actor,
            cohortId: $cohortId,
            financialConfirmed: false,
            financialNote: null,
        );
    }

    $enrollment = $result['enrollment'] ?? null;

    echo json_encode([
        'status' => 'ok',
        'already_enrolled' => $result['already_enrolled'] ?? null,
        'enrollment_id' => $enrollment?->id,
    ]);
    exit(0);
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
