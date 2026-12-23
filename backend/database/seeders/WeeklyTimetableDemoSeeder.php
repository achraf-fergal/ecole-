<?php

namespace Database\Seeders;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortScheduleVersion;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\CohortScheduleVersionService;
use App\Services\Learning\PublishCohortScheduleVersionService;
use App\Services\Learning\TeachingAssignmentService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class WeeklyTimetableDemoSeeder extends Seeder
{
    /**
     * Seed safe, repeatable local demo users, group enrollments and published
     * weekly schedule versions for in-person and hybrid courses.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('WeeklyTimetableDemoSeeder can only run in local/testing.');
        }

        $center = Center::query()->where('slug', 'demo-center')->firstOrFail();
        if (! $center->isActive()) {
            throw new RuntimeException('The demo center must be active.');
        }

        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $this->assertActiveCenterRole($center, $admin, 'center_admin');

        $courses = Course::query()
            ->forCenter((int) $center->id)
            ->published()
            ->whereIn('study_format', ['in_person', 'hybrid'])
            ->where('enrollment_mode', 'cohort_based')
            ->orderBy('title')
            ->get();

        if ($courses->isEmpty()) {
            throw new RuntimeException('Seed the demo center with published in-person or hybrid cohort courses first.');
        }

        $teachers = User::query()
            ->where('status', User::STATUS_ACTIVE)
            ->whereHas('centerMemberships', fn ($memberships) => $memberships
                ->where('center_id', $center->id)
                ->where('status', 'active')
                ->whereHas('roles', fn ($roles) => $roles->where('key', 'teacher')))
            ->orderBy('id')
            ->get();

        if ($teachers->isEmpty()) {
            throw new RuntimeException('At least one active demo-center teacher is required.');
        }

        $studentRole = Role::query()->where('key', 'student')->firstOrFail();
        $today = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        $slotDefinitions = $this->weeklySlotsByCourseSlug();

        $students = DB::transaction(function () use ($center, $admin, $courses, $teachers, $studentRole, $today, $slotDefinitions): array {
            $students = $this->seedStudents($center);

            foreach ($courses as $index => $course) {
                $slots = $slotDefinitions[$course->slug] ?? $this->fallbackSlots($course->study_format, $index);
                $this->assertSlotsFitCourse($course, $slots);

                $cohort = $this->resolveDemoCohort($center, $course);
                $teacher = $teachers[$index % $teachers->count()];
                $this->ensureGroupTeacher($center, $cohort, $teacher, $admin, $today);
                $this->ensurePublishedSchedule($center, $cohort, $admin, $today, $slots);

                $firstStudentIndex = $index % count($students);
                $studentIndexes = array_values(array_unique([
                    $firstStudentIndex,
                    ($firstStudentIndex + 1) % count($students),
                ]));

                foreach ($studentIndexes as $studentIndex) {
                    [$user, $profile] = $students[$studentIndex];
                    $membership = CenterUser::query()->firstOrCreate(
                        ['center_id' => $center->id, 'user_id' => $user->id],
                        ['status' => 'active'],
                    );
                    if ($membership->status !== 'active') {
                        $membership->update(['status' => 'active']);
                    }
                    $membership->roles()->syncWithoutDetaching([$studentRole->id]);

                    $enrollment = Enrollment::query()->firstOrCreate(
                        [
                            'center_id' => $center->id,
                            'student_profile_id' => $profile->id,
                            'cohort_id' => $cohort->id,
                        ],
                        [
                            'course_id' => $course->id,
                            'granted_by_user_id' => $admin->id,
                            'status' => Enrollment::STATUS_ACTIVE,
                            'start_at' => now('UTC')->subWeek(),
                            'end_at' => now('UTC')->addMonths(6),
                        ],
                    );

                    if ((int) $enrollment->course_id !== (int) $course->id) {
                        throw new RuntimeException("Enrollment {$enrollment->id} is linked to a different course than its group.");
                    }
                }
            }

            return $students;
        }, 3);

        $this->command?->info('Weekly timetable demo data is ready for in-person and hybrid courses.');
        $this->command?->table(
            ['Demo student', 'Default password for new accounts', 'Seed behavior'],
            array_map(fn (int $index): array => [
                sprintf('timetable.student%02d@example.test', $index + 1),
                'Password123!@#',
                'linked to two demo groups when available',
            ], array_keys($students)),
        );
        $this->command?->info('Existing published schedule versions are preserved; newly created groups receive versioned schedules.');
    }

    /** @return array<int, array{User, StudentProfile}> */
    private function seedStudents(Center $center): array
    {
        $studentRole = Role::query()->where('key', 'student')->firstOrFail();
        $students = [];
        $definitions = [
            ['name' => 'Yasmine Timetable Demo', 'code' => 'DEMO-TT-001'],
            ['name' => 'Omar Timetable Demo', 'code' => 'DEMO-TT-002'],
            ['name' => 'Salma Timetable Demo', 'code' => 'DEMO-TT-003'],
            ['name' => 'Adam Timetable Demo', 'code' => 'DEMO-TT-004'],
        ];

        foreach ($definitions as $index => $definition) {
            $email = sprintf('timetable.student%02d@example.test', $index + 1);
            $user = User::query()->firstOrCreate(
                ['email' => $email],
                [
                    'name' => $definition['name'],
                    'password' => Hash::make('Password123!@#'),
                    'status' => User::STATUS_ACTIVE,
                    'email_verified_at' => now(),
                    'token_version' => 1,
                ],
            );
            $membership = CenterUser::query()->firstOrCreate(
                ['center_id' => $center->id, 'user_id' => $user->id],
                ['status' => 'active'],
            );
            if ($membership->status !== 'active') {
                $membership->update(['status' => 'active']);
            }
            $membership->roles()->syncWithoutDetaching([$studentRole->id]);

            $profile = StudentProfile::query()->firstOrCreate(
                ['center_id' => $center->id, 'user_id' => $user->id],
                ['student_code' => $definition['code'], 'status' => StudentProfile::STATUS_ACTIVE],
            );
            if (! $profile->isActive()) {
                $profile->update(['status' => StudentProfile::STATUS_ACTIVE]);
            }

            $students[] = [$user, $profile];
        }

        return $students;
    }

    private function resolveDemoCohort(Center $center, Course $course): Cohort
    {
        $legacyDemoCode = $course->slug === 'general-english-a1' ? 'DEMO-GEN-A1-2026' : null;
        $code = $legacyDemoCode ?? 'DEMO-TT-'.strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $course->slug));
        $cohort = Cohort::query()->firstOrCreate(
            ['center_id' => $center->id, 'code' => $code],
            [
                'course_id' => $course->id,
                'name' => $course->title.' - Timetable Demo Group',
                'starts_at' => now('UTC')->subWeek(),
                'ends_at' => now('UTC')->addMonths(6),
                'capacity' => 20,
                'location_label' => 'Demo Room',
                'status' => Cohort::STATUS_IN_PROGRESS,
            ],
        );

        if ((int) $cohort->course_id !== (int) $course->id) {
            throw new RuntimeException("Demo group code {$code} is already used by another course.");
        }
        if (in_array($cohort->status, [Cohort::STATUS_CANCELLED, Cohort::STATUS_COMPLETED], true)) {
            throw new RuntimeException("Demo group {$code} is {$cohort->status}; it was not changed.");
        }

        if ($cohort->status === Cohort::STATUS_DRAFT) {
            $cohort->update(['status' => Cohort::STATUS_IN_PROGRESS]);
        }

        return $cohort->fresh(['course']);
    }

    private function ensureGroupTeacher(Center $center, Cohort $cohort, User $teacher, User $admin, string $today): void
    {
        $hasActualTeacher = TeachingAssignment::query()
            ->forCenter((int) $center->id)
            ->where('cohort_id', $cohort->id)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->effectiveOn($today)
            ->exists();

        if (! $hasActualTeacher) {
            app(TeachingAssignmentService::class)->assignCohortTeacher(
                center: $center,
                cohort: $cohort,
                teacher: $teacher,
                actor: $admin,
                role: TeachingAssignment::ROLE_LEAD,
                attributes: [
                    'effective_from' => $today,
                    'notes' => 'Local weekly timetable demo data.',
                ],
            );
        }
    }

    /** @param array<int, array<string, mixed>> $slots */
    private function ensurePublishedSchedule(Center $center, Cohort $cohort, User $admin, string $today, array $slots): void
    {
        $published = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->exists();
        if ($published) {
            return;
        }

        $prefix = 'weekly-timetable-demo-'.$cohort->id.'-';
        $draft = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_DRAFT)
            ->first();

        if ($draft !== null && ! str_starts_with((string) $draft->create_request_key, $prefix)) {
            throw new RuntimeException("Group {$cohort->code} has an unrelated draft schedule; it was left untouched.");
        }

        if ($draft === null) {
            $nextVersion = ((int) CohortScheduleVersion::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $cohort->id)
                ->max('version_number')) + 1;
            $draft = app(CohortScheduleVersionService::class)->createDraft(
                center: $center,
                cohort: $cohort,
                actor: $admin,
                idempotencyKey: $prefix.$nextVersion,
                payload: [
                    'effective_from_date' => $today,
                    'notes' => 'Local weekly timetable demo schedule.',
                    'slots' => $slots,
                ],
            );
        }

        app(PublishCohortScheduleVersionService::class)->publish(
            center: $center,
            cohort: $cohort,
            version: $draft,
            actor: $admin,
            payload: ['effective_from_date' => $today, 'lock_version' => (int) $draft->lock_version],
        );
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function weeklySlotsByCourseSlug(): array
    {
        return [
            'general-english-a1' => [
                ['day_of_week' => 1, 'start_time' => '16:00', 'end_time' => '17:30', 'delivery_mode' => 'in_person', 'location_label' => 'Room 101'],
                ['day_of_week' => 3, 'start_time' => '16:00', 'end_time' => '17:30', 'delivery_mode' => 'online', 'location_label' => null],
            ],
            'english-communication-a2' => [
                ['day_of_week' => 2, 'start_time' => '16:00', 'end_time' => '17:30', 'delivery_mode' => 'in_person', 'location_label' => 'Room 102'],
                ['day_of_week' => 4, 'start_time' => '16:00', 'end_time' => '17:30', 'delivery_mode' => 'in_person', 'location_label' => 'Room 102'],
            ],
            'english-fluency-b2' => [
                ['day_of_week' => 3, 'start_time' => '17:30', 'end_time' => '19:00', 'delivery_mode' => 'in_person', 'location_label' => 'Room 103'],
                ['day_of_week' => 5, 'start_time' => '17:30', 'end_time' => '19:00', 'delivery_mode' => 'online', 'location_label' => null],
            ],
            'french-beginners-a1' => [
                ['day_of_week' => 4, 'start_time' => '17:30', 'end_time' => '19:00', 'delivery_mode' => 'in_person', 'location_label' => 'Room 104'],
                ['day_of_week' => 6, 'start_time' => '10:00', 'end_time' => '11:30', 'delivery_mode' => 'in_person', 'location_label' => 'Room 104'],
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function fallbackSlots(string $format, int $index): array
    {
        $days = [1, 2, 3, 4, 5, 6, 7];
        $day = $days[$index % count($days)];
        $slots = [[
            'day_of_week' => $day,
            'start_time' => sprintf('%02d:00', 15 + ($index % 4)),
            'end_time' => sprintf('%02d:30', 16 + ($index % 4)),
            'delivery_mode' => 'in_person',
            'location_label' => 'Room '.(110 + $index),
        ]];

        if ($format === 'hybrid') {
            $slots[] = [
                'day_of_week' => $days[($index + 2) % count($days)],
                'start_time' => sprintf('%02d:00', 17 + ($index % 3)),
                'end_time' => sprintf('%02d:30', 18 + ($index % 3)),
                'delivery_mode' => 'online',
                'location_label' => null,
            ];
        }

        return $slots;
    }

    /** @param array<int, array<string, mixed>> $slots */
    private function assertSlotsFitCourse(Course $course, array $slots): void
    {
        foreach ($slots as $slot) {
            if ($course->study_format === 'in_person' && $slot['delivery_mode'] !== 'in_person') {
                throw new RuntimeException("In-person course {$course->slug} has a non in-person demo slot.");
            }
            if ($course->study_format === 'hybrid' && ! in_array($slot['delivery_mode'], ['in_person', 'online'], true)) {
                throw new RuntimeException("Hybrid course {$course->slug} has an unsupported demo slot mode.");
            }
        }
    }

    private function assertActiveCenterRole(Center $center, User $user, string $role): void
    {
        $membership = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereHas('roles', fn ($roles) => $roles->where('key', $role))
            ->first();

        if ($membership === null || ! $user->isActive()) {
            throw new RuntimeException("An active {$role} account in the demo center is required.");
        }
    }
}
