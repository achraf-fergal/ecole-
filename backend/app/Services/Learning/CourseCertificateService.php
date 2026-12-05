<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseFinalExamRevision;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\StudentProfile;
use App\Support\CertificateLocale;
use Illuminate\Support\Facades\DB;

class CourseCertificateService
{
    public function __construct(private LearningProgressionService $progression) {}

    public function issueForPassedFinalExam(Course $course, StudentProfile $student, ExerciseAttempt $attempt): ?Certificate
    {
        return DB::transaction(function () use ($course, $student, $attempt): ?Certificate {
            $lockedCourse = Course::query()->forCenter((int) $course->center_id)
                ->whereKey($course->id)->lockForUpdate()->firstOrFail();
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
                ->where('course_final_exam_course_id', $lockedCourse->id)
                ->where('assessment_type', Exercise::TYPE_COURSE_FINAL)->lockForUpdate()->firstOrFail();
            // Eligibility is intentionally tied to the currently published revision.
            // A passed attempt on a superseded revision cannot issue a new certificate.
            $revision = $exam->publishedFinalExamRevision()
                ->where('status', CourseFinalExamRevision::STATUS_PUBLISHED)->lockForUpdate()->first();
            if (! $revision || ! $exam->published_final_exam_revision_id) {
                return null;
            }

            $lockedAttempt = ExerciseAttempt::query()->where('center_id', $lockedCourse->center_id)
                ->where('exercise_id', $exam->id)->where('student_profile_id', $lockedStudent->id)
                ->where('course_final_exam_revision_id', $revision->id)->whereKey($attempt->id)
                ->where('status', ExerciseAttempt::STATUS_GRADED)->where('passed', true)
                ->lockForUpdate()->first();
            if (! $lockedAttempt || (float) $lockedAttempt->percentage < (float) $lockedAttempt->passing_score_snapshot) {
                return null;
            }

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

            $existingForAttempt = Certificate::query()->where('center_id', $lockedCourse->center_id)
                ->where('final_exam_attempt_id', $lockedAttempt->id)->lockForUpdate()->first();
            if ($existingForAttempt) {
                abort_if($existingForAttempt->status === Certificate::STATUS_REVOKED, 409, 'A revoked certificate cannot be reissued from the same attempt.');

                return $existingForAttempt;
            }

            $predecessor = Certificate::query()->where('center_id', $lockedCourse->center_id)
                ->where('course_id', $lockedCourse->id)->where('student_profile_id', $lockedStudent->id)
                ->orderByDesc('issued_at')->lockForUpdate()->first();
            $locale = $this->certificateLocale($lockedCourse);

            return Certificate::query()->create([
                'center_id' => $lockedCourse->center_id,
                'course_id' => $lockedCourse->id,
                'student_profile_id' => $lockedStudent->id,
                'user_id' => $user->id,
                'final_exam_attempt_id' => $lockedAttempt->id,
                'course_final_exam_revision_id' => $revision->id,
                'supersedes_certificate_id' => $predecessor?->id,
                'certificate_number' => 'LC-'.strtoupper(bin2hex(random_bytes(8))),
                'verification_token' => bin2hex(random_bytes(32)),
                'student_name_snapshot' => $user->name,
                'course_title_snapshot' => $lockedCourse->title,
                'center_name_snapshot' => $center->name,
                'center_logo_url_snapshot' => $center->logo_url,
                'certificate_title_snapshot' => $lockedCourse->certificate_title ?: match ($locale) {
                    'ar' => 'شهادة إتمام الدورة',
                    'fr' => 'Certificat de fin de cours',
                    default => 'Certificate of Completion',
                },
                'completion_statement_snapshot' => $lockedCourse->certificate_statement,
                'signatory_name_snapshot' => $lockedCourse->certificate_signatory_name,
                'signatory_title_snapshot' => $lockedCourse->certificate_signatory_title,
                'template_version_snapshot' => config('certificates.template_version', 'v2'),
                'locale_snapshot' => $locale,
                'issued_at' => now(),
                'status' => Certificate::STATUS_ISSUED,
            ]);
        }, 3);
    }

    public function issueForCourseCompletion(Course $course, StudentProfile $student): ?Certificate
    {
        return DB::transaction(function () use ($course, $student): ?Certificate {
            $lockedCourse = Course::query()->forCenter((int) $course->center_id)
                ->whereKey($course->id)->lockForUpdate()->firstOrFail();
            if (! $lockedCourse->certificate_enabled || ! $lockedCourse->isPublished()) {
                return null;
            }

            $center = Center::query()->whereKey($lockedCourse->center_id)->where('status', 'active')->first();
            if (! $center) {
                return null;
            }

            $lockedStudent = StudentProfile::query()->forCenter((int) $lockedCourse->center_id)
                ->whereKey($student->id)->where('status', StudentProfile::STATUS_ACTIVE)->lockForUpdate()->firstOrFail();

            $hasEnrollment = Enrollment::query()->forCenter((int) $lockedCourse->center_id)
                ->forStudentProfile($lockedStudent->id)->forCourseAccess($lockedCourse, (int) $lockedCourse->center_id)
                ->activeAt()->exists();
            if (! $hasEnrollment) {
                return null;
            }

            $user = $lockedStudent->user()->first();
            $hasStudentMembership = $user?->centerMemberships()
                ->where('center_id', $lockedCourse->center_id)->where('status', 'active')
                ->whereHas('roles', static fn ($roles) => $roles->where('key', 'student'))->exists() ?? false;
            if (! $user?->isActive() || ! $hasStudentMembership) {
                return null;
            }

            $completion = $this->progression->courseCompletionStatus($lockedCourse, $lockedStudent);
            if (! $completion['eligible']) {
                return null;
            }

            if ($lockedCourse->final_exam_policy === Course::FINAL_EXAM_REQUIRED) {
                $exam = Exercise::query()->where('center_id', $lockedCourse->center_id)
                    ->where('course_final_exam_course_id', $lockedCourse->id)
                    ->where('assessment_type', Exercise::TYPE_COURSE_FINAL)
                    ->first();
                $revisionId = $exam?->published_final_exam_revision_id;
                if (! $exam || ! $revisionId) {
                    return null;
                }

                $passingAttempt = ExerciseAttempt::query()
                    ->where('center_id', $lockedCourse->center_id)
                    ->where('exercise_id', $exam->id)
                    ->where('student_profile_id', $lockedStudent->id)
                    ->where('course_final_exam_revision_id', $revisionId)
                    ->where('status', ExerciseAttempt::STATUS_GRADED)
                    ->where('passed', true)
                    ->whereColumn('percentage', '>=', 'passing_score_snapshot')
                    ->orderByDesc('attempt_number')
                    ->first();

                return $passingAttempt
                    ? $this->issueForPassedFinalExam($lockedCourse, $lockedStudent, $passingAttempt)
                    : null;
            }

            $existing = Certificate::query()
                ->where('center_id', $lockedCourse->center_id)
                ->where('course_id', $lockedCourse->id)
                ->where('student_profile_id', $lockedStudent->id)
                ->orderByDesc('issued_at')
                ->lockForUpdate()
                ->first();
            if ($existing && $existing->status !== Certificate::STATUS_REVOKED) {
                return $existing;
            }

            $locale = $this->certificateLocale($lockedCourse);

            return Certificate::query()->create([
                'center_id' => $lockedCourse->center_id,
                'course_id' => $lockedCourse->id,
                'student_profile_id' => $lockedStudent->id,
                'user_id' => $user->id,
                'final_exam_attempt_id' => null,
                'course_final_exam_revision_id' => null,
                'supersedes_certificate_id' => $existing?->id,
                'certificate_number' => 'LC-'.strtoupper(bin2hex(random_bytes(8))),
                'verification_token' => bin2hex(random_bytes(32)),
                'student_name_snapshot' => $user->name,
                'course_title_snapshot' => $lockedCourse->title,
                'center_name_snapshot' => $center->name,
                'center_logo_url_snapshot' => $center->logo_url,
                'certificate_title_snapshot' => $lockedCourse->certificate_title ?: match ($locale) {
                    'ar' => 'شهادة إتمام الدورة',
                    'fr' => 'Certificat de fin de cours',
                    default => 'Certificate of Completion',
                },
                'completion_statement_snapshot' => $lockedCourse->certificate_statement,
                'signatory_name_snapshot' => $lockedCourse->certificate_signatory_name,
                'signatory_title_snapshot' => $lockedCourse->certificate_signatory_title,
                'template_version_snapshot' => config('certificates.template_version', 'v2'),
                'locale_snapshot' => $locale,
                'issued_at' => now(),
                'status' => Certificate::STATUS_ISSUED,
            ]);
        }, 3);
    }

    private function certificateLocale(Course $course): string
    {
        return CertificateLocale::normalize((string) $course->language()->value('code'));
    }
}
