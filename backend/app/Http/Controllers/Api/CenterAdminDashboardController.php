<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LessonProgress;
use App\Models\StudentProfile;
use App\Models\User;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CenterAdminDashboardController extends Controller
{
    private const INACTIVE_STUDENT_DAYS = 14;

    private const CLOSED_LEAD_STATUSES = [
        Lead::STATUS_CONVERTED,
        Lead::STATUS_LOST,
        Lead::STATUS_INVALID,
        Lead::STATUS_DUPLICATE,
    ];

    public function show(Request $request): JsonResponse
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        $validated = $request->validate([
            'period' => ['nullable', 'string', Rule::in(['7d', '30d', '90d'])],
        ]);

        $period = $validated['period'] ?? '30d';
        $days = match ($period) {
            '7d' => 7,
            '90d' => 90,
            default => 30,
        };
        $periodLabel = match ($period) {
            '7d' => 'Last 7 days',
            '90d' => 'Last 90 days',
            default => 'Last 30 days',
        };
        $timezone = is_string($center->timezone) ? trim($center->timezone) : '';
        if ($timezone === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            report(new \InvalidArgumentException("Center {$center->id} has an invalid IANA timezone."));
            abort(500, 'Center timezone configuration is invalid.');
        }

        $centerNow = Carbon::now($timezone);
        $now = $centerNow->copy()->utc();
        $periodStart = $centerNow->copy()->subDays($days)->utc();
        $inactiveCutoff = $centerNow->copy()->subDays(self::INACTIVE_STUDENT_DAYS)->utc();

        // 1. KPIs (aggregate SQL only, strictly center-scoped)
        $newLeadsCount = Lead::query()
            ->forCenter($center->id)
            ->whereIn('status', [Lead::STATUS_NEW, Lead::STATUS_FOLLOW_UP])
            ->count();

        $activeStudentsQuery = StudentProfile::query()
            ->forCenter($center->id)
            ->activeCenterStudent($center->id);

        $activeStudentsCount = (clone $activeStudentsQuery)->count();
        $activeEnrolledStudentsCount = (clone $activeStudentsQuery)
            ->withActiveEnrollmentAt($center->id, $now)
            ->count();

        $activeEnrollmentsCount = Enrollment::query()
            ->forCenter($center->id)
            ->activeAt($now)
            ->whereHas('studentProfile', function ($sq) use ($center): void {
                $sq->where('center_id', $center->id)
                    ->where('status', StudentProfile::STATUS_ACTIVE)
                    ->whereHas('user', fn ($uq) => $uq->where('status', User::STATUS_ACTIVE))
                    ->whereHas('user.centerMemberships', function ($mq) use ($center): void {
                        $mq->where('center_id', $center->id)
                            ->where('status', 'active')
                            ->whereHas('roles', fn ($rq) => $rq->where('key', 'student'));
                    });
            })
            ->count();

        $publishedCoursesCount = Course::query()
            ->forCenter($center->id)
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->count();

        $certificatesIssuedCount = Certificate::query()
            ->where('center_id', $center->id)
            ->where('status', Certificate::STATUS_ISSUED)
            ->whereNull('revoked_at')
            ->where('issued_at', '>=', $periodStart)
            ->where('issued_at', '<=', $now)
            ->count();

        $certificatesTotalValidCount = Certificate::query()
            ->where('center_id', $center->id)
            ->where('status', Certificate::STATUS_ISSUED)
            ->whereNull('revoked_at')
            ->count();

        // 2. Needs Attention
        $leadsDueCount = Lead::query()
            ->forCenter($center->id)
            ->whereNotNull('next_follow_up_at')
            ->where('next_follow_up_at', '<=', $now)
            ->whereNotIn('status', self::CLOSED_LEAD_STATUSES)
            ->count();

        $draftCoursesCount = Course::query()
            ->forCenter($center->id)
            ->where('status', 'draft')
            ->count();

        $inactiveStudentsCount = (clone $activeStudentsQuery)
            ->withActiveEnrollmentAt($center->id, $now)
            ->withoutRecentLearningActivity($center->id, $inactiveCutoff)
            ->count();

        // 3. Learning Overview (per-course aggregate SQL, zero N+1)
        $activeEnrollmentScope = function ($q) use ($center, $now): void {
            $q->where('enrollments.center_id', $center->id)
                ->where('enrollments.status', Enrollment::STATUS_ACTIVE)
                ->where('enrollments.start_at', '<=', $now)
                ->where(function ($sub) use ($now): void {
                    $sub->whereNull('enrollments.end_at')->orWhere('enrollments.end_at', '>=', $now);
                })
                ->whereExists(function ($exists) use ($center): void {
                    $exists->selectRaw('1')
                        ->from('student_profiles as sp')
                        ->join('users as u', 'u.id', '=', 'sp.user_id')
                        ->join('center_user as cu', function ($join) use ($center): void {
                            $join->on('cu.user_id', '=', 'u.id')
                                ->where('cu.center_id', '=', $center->id)
                                ->where('cu.status', '=', 'active');
                        })
                        ->join('center_user_role as cur', 'cur.center_user_id', '=', 'cu.id')
                        ->join('roles as r', function ($join): void {
                            $join->on('r.id', '=', 'cur.role_id')
                                ->where('r.key', '=', 'student');
                        })
                        ->whereColumn('sp.id', 'enrollments.student_profile_id')
                        ->where('sp.center_id', $center->id)
                        ->where('sp.status', StudentProfile::STATUS_ACTIVE)
                        ->where('u.status', User::STATUS_ACTIVE);
                });
        };

        $courses = Course::query()
            ->forCenter($center->id)
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->withCount([
                'enrollments as active_enrollments_count' => $activeEnrollmentScope,
                'certificates as valid_certificates_count' => fn ($q) => $q
                    ->where('center_id', $center->id)
                    ->where('status', Certificate::STATUS_ISSUED)
                    ->whereNull('revoked_at'),
            ])
            ->orderByDesc('active_enrollments_count')
            ->orderBy('title')
            ->limit(10)
            ->get(['id', 'center_id', 'title', 'slug', 'status']);

        $courseIds = $courses->pluck('id')->all();

        $publishedLessonCounts = $courseIds === [] ? collect() : DB::table('lessons')
            ->join('course_modules', 'course_modules.id', '=', 'lessons.course_module_id')
            ->where('lessons.center_id', $center->id)
            ->where('course_modules.center_id', $center->id)
            ->whereIn('course_modules.course_id', $courseIds)
            ->where('course_modules.status', 'published')
            ->where('lessons.status', 'published')
            ->whereNotNull('lessons.published_revision_id')
            ->whereExists(function ($q) use ($center): void {
                $q->selectRaw('1')
                    ->from('lesson_revision_steps as lrs')
                    ->whereColumn('lrs.lesson_revision_id', 'lessons.published_revision_id')
                    ->where('lrs.center_id', $center->id)
                    ->where('lrs.is_required', true);
            })
            ->groupBy('course_modules.course_id')
            ->selectRaw('course_modules.course_id as course_id, count(distinct lessons.id) as total_lessons')
            ->pluck('total_lessons', 'course_id');

        $requiredStepCounts = $courseIds === [] ? collect() : DB::table('lesson_revision_steps as lrs')
            ->join('lessons', function ($join) use ($center): void {
                $join->on('lessons.published_revision_id', '=', 'lrs.lesson_revision_id')
                    ->where('lessons.center_id', '=', $center->id)
                    ->where('lessons.status', '=', 'published');
            })
            ->join('course_modules', function ($join) use ($center): void {
                $join->on('course_modules.id', '=', 'lessons.course_module_id')
                    ->where('course_modules.center_id', '=', $center->id)
                    ->where('course_modules.status', '=', 'published');
            })
            ->where('lrs.center_id', $center->id)
            ->where('lrs.is_required', true)
            ->whereIn('course_modules.course_id', $courseIds)
            ->groupBy('course_modules.course_id')
            ->selectRaw('course_modules.course_id as course_id, count(distinct lrs.id) as total_required_steps')
            ->pluck('total_required_steps', 'course_id');

        $completedRequiredStepCounts = $courseIds === [] ? collect() : DB::query()
            ->fromSub(
                DB::table('lesson_step_progresses as lsp')
                    ->join('lesson_revision_steps as lrs', 'lrs.id', '=', 'lsp.lesson_revision_step_id')
                    ->join('lessons', function ($join) use ($center): void {
                        $join->on('lessons.id', '=', 'lsp.lesson_id')
                            ->on('lessons.published_revision_id', '=', 'lsp.lesson_revision_id')
                            ->where('lessons.center_id', '=', $center->id)
                            ->where('lessons.status', '=', 'published');
                    })
                    ->join('course_modules', function ($join) use ($center): void {
                        $join->on('course_modules.id', '=', 'lessons.course_module_id')
                            ->where('course_modules.center_id', '=', $center->id)
                            ->where('course_modules.status', '=', 'published');
                    })
                    ->join('enrollments as e', function ($join) use ($center, $now): void {
                        $join->on('e.student_profile_id', '=', 'lsp.student_profile_id')
                            ->on('e.course_id', '=', 'course_modules.course_id')
                            ->where('e.center_id', '=', $center->id)
                            ->where('e.status', '=', Enrollment::STATUS_ACTIVE)
                            ->where('e.start_at', '<=', $now)
                            ->where(function ($sub) use ($now): void {
                                $sub->whereNull('e.end_at')->orWhere('e.end_at', '>=', $now);
                            });
                    })
                    ->join('student_profiles as sp', function ($join) use ($center): void {
                        $join->on('sp.id', '=', 'e.student_profile_id')
                            ->where('sp.center_id', '=', $center->id)
                            ->where('sp.status', '=', StudentProfile::STATUS_ACTIVE);
                    })
                    // Match the exact student eligibility used by CenterActiveEnrollmentQuery.
                    ->join('users as eligible_users', function ($join): void {
                        $join->on('eligible_users.id', '=', 'sp.user_id')
                            ->where('eligible_users.status', '=', User::STATUS_ACTIVE);
                    })
                    ->whereExists(function ($membership) use ($center): void {
                        $membership->selectRaw('1')
                            ->from('center_user as cu')
                            ->whereColumn('cu.user_id', 'sp.user_id')
                            ->where('cu.center_id', $center->id)
                            ->where('cu.status', 'active')
                            ->whereExists(function ($studentRole): void {
                                $studentRole->selectRaw('1')
                                    ->from('center_user_role as cur')
                                    ->join('roles as r', 'r.id', '=', 'cur.role_id')
                                    ->whereColumn('cur.center_user_id', 'cu.id')
                                    ->where('r.key', 'student');
                            });
                    })
                    ->where('lsp.center_id', $center->id)
                    ->where('lrs.center_id', $center->id)
                    ->where('lrs.is_required', true)
                    ->where('lsp.status', 'completed')
                    ->whereIn('course_modules.course_id', $courseIds)
                    ->select([
                        'course_modules.course_id as course_id',
                        'lsp.student_profile_id as student_profile_id',
                        'lrs.id as step_id',
                    ])
                    ->distinct(),
                'completed_step_pairs'
            )
            ->groupBy('course_id')
            ->selectRaw('course_id, count(*) as completed_steps')
            ->pluck('completed_steps', 'course_id');

        $completedLessonCounts = $courseIds === [] ? collect() : DB::query()
            ->fromSub(
                DB::table('lesson_progresses as lp')
                    ->join('lessons', function ($join) use ($center): void {
                        $join->on('lessons.id', '=', 'lp.lesson_id')
                            ->where('lessons.center_id', '=', $center->id)
                            ->where('lessons.status', '=', 'published')
                            ->whereNotNull('lessons.published_revision_id');
                    })
                    ->join('course_modules', function ($join) use ($center): void {
                        $join->on('course_modules.id', '=', 'lessons.course_module_id')
                            ->where('course_modules.center_id', '=', $center->id)
                            ->where('course_modules.status', '=', 'published');
                    })
                    ->join('enrollments as e', function ($join) use ($center, $now): void {
                        $join->on('e.student_profile_id', '=', 'lp.student_profile_id')
                            ->on('e.course_id', '=', 'course_modules.course_id')
                            ->where('e.center_id', '=', $center->id)
                            ->where('e.status', '=', Enrollment::STATUS_ACTIVE)
                            ->where('e.start_at', '<=', $now)
                            ->where(function ($sub) use ($now): void {
                                $sub->whereNull('e.end_at')->orWhere('e.end_at', '>=', $now);
                            });
                    })
                    ->join('student_profiles as sp', function ($join) use ($center): void {
                        $join->on('sp.id', '=', 'e.student_profile_id')
                            ->where('sp.center_id', '=', $center->id)
                            ->where('sp.status', '=', StudentProfile::STATUS_ACTIVE);
                    })
                    ->join('users as eligible_users', function ($join): void {
                        $join->on('eligible_users.id', '=', 'sp.user_id')
                            ->where('eligible_users.status', '=', User::STATUS_ACTIVE);
                    })
                    ->whereExists(function ($membership) use ($center): void {
                        $membership->selectRaw('1')
                            ->from('center_user as cu')
                            ->whereColumn('cu.user_id', 'sp.user_id')
                            ->where('cu.center_id', $center->id)
                            ->where('cu.status', 'active')
                            ->whereExists(function ($studentRole): void {
                                $studentRole->selectRaw('1')
                                    ->from('center_user_role as cur')
                                    ->join('roles as r', 'r.id', '=', 'cur.role_id')
                                    ->whereColumn('cur.center_user_id', 'cu.id')
                                    ->where('r.key', 'student');
                            });
                    })
                    ->where('lp.center_id', $center->id)
                    ->where('lp.status', LessonProgress::STATUS_COMPLETED)
                    ->whereNotNull('lp.completed_at')
                    ->whereIn('course_modules.course_id', $courseIds)
                    ->whereExists(function ($req) use ($center): void {
                        $req->selectRaw('1')
                            ->from('lesson_revision_steps as lrs')
                            ->whereColumn('lrs.lesson_revision_id', 'lessons.published_revision_id')
                            ->where('lrs.center_id', $center->id)
                            ->where('lrs.is_required', true);
                    })
                    ->whereNotExists(function ($missing) use ($center): void {
                        $missing->selectRaw('1')
                            ->from('lesson_revision_steps as lrs')
                            ->whereColumn('lrs.lesson_revision_id', 'lessons.published_revision_id')
                            ->where('lrs.center_id', $center->id)
                            ->where('lrs.is_required', true)
                            ->whereNotExists(function ($done) use ($center): void {
                                $done->selectRaw('1')
                                    ->from('lesson_step_progresses as lsp')
                                    ->whereColumn('lsp.lesson_revision_step_id', 'lrs.id')
                                    ->whereColumn('lsp.student_profile_id', 'lp.student_profile_id')
                                    ->where('lsp.center_id', $center->id)
                                    ->where('lsp.status', 'completed');
                            });
                    })
                    ->select([
                        'course_modules.course_id as course_id',
                        'lp.student_profile_id as student_profile_id',
                        'lessons.id as lesson_id',
                    ])
                    ->distinct(),
                'completed_lesson_pairs'
            )
            ->groupBy('course_id')
            ->selectRaw('course_id, count(*) as completed_lessons')
            ->pluck('completed_lessons', 'course_id');

        $learningOverview = $courses->map(function (Course $course) use (
            $publishedLessonCounts,
            $requiredStepCounts,
            $completedRequiredStepCounts,
            $completedLessonCounts
        ): array {
            $activeEnrollments = (int) $course->active_enrollments_count;
            $totalLessons = (int) ($publishedLessonCounts->get($course->id) ?? 0);
            $completedLessons = (int) ($completedLessonCounts->get($course->id) ?? 0);
            $totalRequiredSteps = (int) ($requiredStepCounts->get($course->id) ?? 0);
            $completedRequiredSteps = (int) ($completedRequiredStepCounts->get($course->id) ?? 0);
            $possibleRequiredSteps = $activeEnrollments * $totalRequiredSteps;
            $requiredStepCompletionRate = $possibleRequiredSteps > 0
                ? round(($completedRequiredSteps / $possibleRequiredSteps) * 100, 1)
                : 0.0;
            $possibleLessons = $activeEnrollments * $totalLessons;
            $lessonCompletionRate = $possibleLessons > 0
                ? round(($completedLessons / $possibleLessons) * 100, 1)
                : 0.0;

            return [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'active_enrollments_count' => $activeEnrollments,
                'total_lessons_count' => $totalLessons,
                'completed_lessons_count' => $completedLessons,
                'possible_lessons_count' => $possibleLessons,
                'lesson_completion_rate' => $lessonCompletionRate,
                'total_required_steps' => $totalRequiredSteps,
                'completed_required_steps' => $completedRequiredSteps,
                'possible_required_steps' => $possibleRequiredSteps,
                'required_step_completion_rate' => $requiredStepCompletionRate,
                'completion_rate' => $requiredStepCompletionRate,
                'valid_certificates_count' => (int) $course->valid_certificates_count,
            ];
        })->values()->all();

        // 4. Recent Activity (real records only, no private details)
        $recentActivity = $this->buildRecentActivity($center);

        return response()->json([
            'center' => [
                'id' => $center->id,
                'name' => $center->name,
                'slug' => $center->slug,
                'logo_url' => $center->logo_url,
                'status' => $center->status,
            ],
            'reporting_period' => [
                'key' => $period,
                'label' => $periodLabel,
                'starts_at' => $periodStart->toIso8601String(),
                'ends_at' => $now->toIso8601String(),
                'inactive_student_days' => self::INACTIVE_STUDENT_DAYS,
            ],
            'kpis' => [
                'new_leads_follow_up' => $newLeadsCount,
                'active_students' => $activeStudentsCount,
                'active_enrollments' => $activeEnrollmentsCount,
                'active_enrolled_students' => $activeEnrolledStudentsCount,
                'published_courses' => $publishedCoursesCount,
                'certificates_issued_period' => $certificatesIssuedCount,
                'certificates_total_valid' => $certificatesTotalValidCount,
            ],
            'needs_attention' => [
                'leads_due_count' => $leadsDueCount,
                'draft_courses_count' => $draftCoursesCount,
                'inactive_students_count' => $inactiveStudentsCount,
            ],
            'learning_overview' => $learningOverview,
            'learning_overview_meta' => [
                'total_courses' => $publishedCoursesCount,
                'shown_courses' => count($learningOverview),
                'has_more' => $publishedCoursesCount > count($learningOverview),
            ],
            'recent_activity' => $recentActivity,
        ]);
    }

    /**
     * @return array<int, array{id: string, type: string, title: string, subtitle: string, timestamp: string|null, href: string|null}>
     */
    private function buildRecentActivity(Center $center): array
    {
        $events = collect();

        $recentLeads = Lead::query()
            ->forCenter($center->id)
            ->with('course:id,title')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(4)
            ->get(['id', 'course_id', 'name', 'source', 'created_at']);

        foreach ($recentLeads as $lead) {
            $events->push([
                'id' => "lead-{$lead->id}",
                'type' => 'new_lead',
                'title' => "New inquiry: {$lead->name}",
                'subtitle' => $lead->course ? "Requested {$lead->course->title}" : 'General inquiry',
                'timestamp' => $lead->created_at?->toIso8601String(),
                'href' => "/admin/centers/{$center->slug}/admissions/{$lead->id}",
            ]);
        }

        $recentLeadEvents = LeadActivity::query()
            ->forCenter($center->id)
            ->whereIn('type', [LeadActivity::TYPE_STUDENT_CONVERTED, LeadActivity::TYPE_ENROLLMENT_ACTIVATED])
            ->with('lead:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(4)
            ->get(['id', 'lead_id', 'type', 'body', 'created_at']);

        foreach ($recentLeadEvents as $activity) {
            $events->push([
                'id' => "lead-act-{$activity->id}",
                'type' => $activity->type,
                'title' => $activity->type === LeadActivity::TYPE_STUDENT_CONVERTED
                    ? 'Student converted: '.($activity->lead?->name ?? 'Lead')
                    : 'Enrollment activated: '.($activity->lead?->name ?? 'Student'),
                'subtitle' => (string) ($activity->body ?? ''),
                'timestamp' => $activity->created_at?->toIso8601String(),
                'href' => $activity->lead_id ? "/admin/centers/{$center->slug}/admissions/{$activity->lead_id}" : null,
            ]);
        }

        $recentPublished = Course::query()
            ->forCenter($center->id)
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get(['id', 'title', 'slug', 'published_at']);

        foreach ($recentPublished as $course) {
            $events->push([
                'id' => "course-pub-{$course->id}",
                'type' => 'course_published',
                'title' => "Course published: {$course->title}",
                'subtitle' => 'Available for student enrollment',
                'timestamp' => $course->published_at?->toIso8601String(),
                'href' => "/admin/centers/{$center->slug}/courses/{$course->slug}",
            ]);
        }

        $recentCerts = Certificate::query()
            ->where('center_id', $center->id)
            ->whereNull('revoked_at')
            ->with(['course:id,title', 'studentProfile:id,student_code'])
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get(['id', 'course_id', 'student_profile_id', 'certificate_number', 'issued_at']);

        foreach ($recentCerts as $cert) {
            $events->push([
                'id' => "cert-{$cert->id}",
                'type' => 'certificate_issued',
                'title' => "Certificate issued: {$cert->certificate_number}",
                'subtitle' => ($cert->course?->title ?? 'Course').($cert->studentProfile ? " · {$cert->studentProfile->student_code}" : ''),
                'timestamp' => Carbon::parse($cert->issued_at)->toIso8601String(),
                'href' => "/admin/centers/{$center->slug}/students",
            ]);
        }

        return $events
            ->filter(fn (array $item): bool => $item['timestamp'] !== null)
            ->sortByDesc('timestamp')
            ->take(8)
            ->values()
            ->all();
    }
}
