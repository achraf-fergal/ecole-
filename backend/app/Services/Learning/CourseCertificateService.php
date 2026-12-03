<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\StudentProfile;
use Illuminate\Support\Facades\DB;

class CourseCertificateService
{
    public function __construct(private LearningProgressionService $progression) {}

    public function issueForPassedFinalExam(Course $course, StudentProfile $student, ExerciseAttempt $attempt): ?Certificate
    {
        return DB::transaction(function () use ($course, $student, $attempt): ?Certificate {
            $lockedCourse = Course::query()->forCenter((int) $course->center_id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            if (! $lockedCourse->certificate_enabled || ! $lockedCourse->isPublished()) {
                return null;
            }

            $center = Center::query()->whereKey($lockedCourse->center_id)->where('status', 'active')->first();
            if (! $center) {
                return null;
            }

            $lockedStudent = StudentProfile::query()->forCenter((int) $lockedCourse->center_id)
                ->whereKey($student->id)->where('status', StudentProfile::STATUS_ACTIVE)->lockForUpdate()->firstOrFail();
            $exam = Exercise::query()->where('center_id', $lockedCourse->center_id)
                ->where('course_final_exam_course_id', $lockedCourse->id)->where('assessment_type', Exercise::TYPE_COURSE_FINAL)
                ->firstOrFail();
            $lockedAttempt = ExerciseAttempt::query()->where('center_id', $lockedCourse->center_id)
                ->where('exercise_id', $exam->id)->where('student_profile_id', $lockedStudent->id)
                ->whereKey($attempt->id)->where('status', ExerciseAttempt::STATUS_GRADED)->where('passed', true)
                ->lockForUpdate()->firstOrFail();

            $hasEnrollment = Enrollment::query()->forCenter((int) $lockedCourse->center_id)
                ->forStudentProfile($lockedStudent->id)->forCourseAccess($lockedCourse, (int) $lockedCourse->center_id)
                ->activeAt()->exists();
            if (! $hasEnrollment || ! $this->progression->courseCompletionRequirements($lockedCourse, $lockedStudent)['eligible']) {
                return null;
            }

            $user = $lockedStudent->user()->first();
            $hasStudentMembership = $user?->centerMemberships()
                ->where('center_id', $lockedCourse->center_id)->where('status', 'active')
                ->whereHas('roles', static fn ($roles) => $roles->where('key', 'student'))->exists() ?? false;
            if (! $user?->isActive() || ! $hasStudentMembership) {
                return null;
            }

            $existing = Certificate::query()->where('center_id', $lockedCourse->center_id)
                ->where('course_id', $lockedCourse->id)->where('student_profile_id', $lockedStudent->id)->first();
            if ($existing) {
                return $existing;
            }

            return Certificate::query()->create([
                'center_id' => $lockedCourse->center_id,
                'course_id' => $lockedCourse->id,
                'student_profile_id' => $lockedStudent->id,
                'user_id' => $user->id,
                'final_exam_attempt_id' => $lockedAttempt->id,
                'certificate_number' => 'LC-'.strtoupper(bin2hex(random_bytes(8))),
                'verification_token' => bin2hex(random_bytes(32)),
                'student_name_snapshot' => $user->name,
                'course_title_snapshot' => $lockedCourse->title,
                'center_name_snapshot' => $center->name,
                'center_logo_url_snapshot' => $center->logo_url,
                'certificate_title_snapshot' => $lockedCourse->certificate_title ?: 'Certificate of Completion',
                'completion_statement_snapshot' => $lockedCourse->certificate_statement,
                'signatory_name_snapshot' => $lockedCourse->certificate_signatory_name,
                'signatory_title_snapshot' => $lockedCourse->certificate_signatory_title,
                'issued_at' => now(),
                'status' => Certificate::STATUS_ISSUED,
            ]);
        }, 3);
    }
}
