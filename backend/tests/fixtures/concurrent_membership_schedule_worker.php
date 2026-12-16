<?php

require_once __DIR__.'/../../vendor/autoload.php';

use App\Exceptions\ScheduleVersionConflictException;
use App\Http\Controllers\Api\PlatformUserController;
use App\Http\Controllers\Api\TenantUserController;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\PublishCohortScheduleVersionService;
use App\Services\Learning\TeachingAssignmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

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
        'engine' => 'InnoDB',
    ],
    'database.default' => 'mysql_acceptance',
]);
DB::purge('mysql_acceptance');
DB::setDefaultConnection('mysql_acceptance');

[$script, $action, $centerId, $cohortId, $versionId, $targetUserId, $actorId, $effectiveDate, $readyFile, $releaseFile] = array_pad($argv, 10, null);

if (! $action || ! $centerId || ! $targetUserId || ! $actorId || ! $readyFile || ! $releaseFile) {
    echo json_encode(['status' => 'error', 'message' => 'Missing worker arguments.']);
    exit(1);
}

$center = Center::query()->findOrFail((int) $centerId);
$target = User::query()->findOrFail((int) $targetUserId);
$actor = User::query()->findOrFail((int) $actorId);
$cohort = $cohortId ? Cohort::query()->findOrFail((int) $cohortId) : null;
$version = $versionId ? CohortScheduleVersion::query()->findOrFail((int) $versionId) : null;
$request = Request::create('/', 'PUT', []);
$request->setUserResolver(static fn () => $actor);

touch($readyFile);
$deadline = microtime(true) + 20.0;
while (! file_exists($releaseFile) && microtime(true) < $deadline) {
    usleep(10000);
}
if (! file_exists($releaseFile)) {
    echo json_encode(['status' => 'error', 'message' => 'Timed out waiting for release.']);
    exit(1);
}

try {
    if ($action === 'publish') {
        $published = app(PublishCohortScheduleVersionService::class)->publish(
            $center,
            $cohort,
            $version,
            $actor,
            ['effective_from_date' => $effectiveDate]
        );
        echo json_encode(['status' => 'success', 'version_id' => $published->id]);
        exit(0);
    }

    if ($action === 'assign_cohort_teacher') {
        app(TeachingAssignmentService::class)->assignCohortTeacher(
            $center,
            $cohort,
            $target,
            $actor,
            TeachingAssignment::ROLE_CO_TEACHER,
            ['effective_from' => $effectiveDate]
        );
        echo json_encode(['status' => 'response', 'http_status' => 201]);
        exit(0);
    }

    if ($action === 'assign_schedule_teacher' || $action === 'assign_schedule_teacher_lock1') {
        $slot = CohortSchedule::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('schedule_version_id', $version->id)
            ->orderBy('id')
            ->firstOrFail();

        $attrs = ['effective_from' => $effectiveDate];
        if ($action === 'assign_schedule_teacher_lock1') {
            $attrs['lock_version'] = 1;
        } else {
            $attrs['lock_version'] = (int) $version->lock_version;
        }

        app(TeachingAssignmentService::class)->assignScheduleTeacher(
            $center,
            $cohort,
            $version,
            $slot,
            $target,
            $actor,
            TeachingAssignment::ROLE_LEAD,
            $attrs
        );
        echo json_encode(['status' => 'response', 'http_status' => 201]);
        exit(0);
    }

    if ($action === 'end_schedule_assignment') {
        $slot = CohortSchedule::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('schedule_version_id', $version->id)
            ->orderBy('id')
            ->firstOrFail();

        $assignment = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('cohort_schedule_id', $slot->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->firstOrFail();

        app(TeachingAssignmentService::class)->endAssignment(
            $center,
            $assignment,
            $actor,
            'Concurrent override removal',
            (int) $version->lock_version
        );
        echo json_encode(['status' => 'response', 'http_status' => 200]);
        exit(0);
    }

    if ($action === 'suspend_teacher') {
        $request = Request::create('/', 'PUT', ['status' => 'disabled']);
        $request->setUserResolver(static fn () => $actor);
        $response = app(PlatformUserController::class)->updateStatus($request, $target);
    } elseif ($action === 'remove_teacher_role') {
        $request = Request::create('/', 'PUT', ['roles' => ['student']]);
        $request->setUserResolver(static fn () => $actor);
        $response = app(TenantUserController::class)->updateRoles($request, $center, $target);
    } elseif ($action === 'remove_admin') {
        $request = Request::create('/', 'DELETE', []);
        $request->setUserResolver(static fn () => $actor);
        $response = app(TenantUserController::class)->destroy($request, $center, $target);
    } elseif ($action === 'platform_assign_center') {
        $request = Request::create('/', 'POST', [
            'center_id' => (int) $centerId,
            'roles' => ['student'],
        ]);
        $request->setUserResolver(static fn () => $actor);
        $response = app(PlatformUserController::class)->assignCenter($request, $target);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Unknown worker action.']);
        exit(1);
    }

    echo json_encode(['status' => 'response', 'http_status' => $response->getStatusCode()]);
    exit(0);
} catch (ScheduleVersionConflictException $exception) {
    echo json_encode(['status' => 'conflict', 'http_status' => $exception->statusCode, 'error_code' => $exception->errorCode]);
    exit(0);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 'validation', 'http_status' => 422, 'errors' => $exception->errors()]);
    exit(0);
} catch (Throwable $exception) {
    echo json_encode(['status' => 'exception', 'class' => get_class($exception), 'message' => $exception->getMessage()]);
    exit(1);
}
