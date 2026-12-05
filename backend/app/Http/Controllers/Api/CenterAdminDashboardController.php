<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\StudentProfile;
use App\Models\User;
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
        $now = now();
        $periodStart = $now->copy()->subDays($days);
        $inactiveCutoff = $now->copy()->subDays(self::INACTIVE_STUDENT_DAYS);

        // 1. KPIs (aggregate SQL only, strictly center-scoped)
        $newLeadsCount = Lead::query()
            ->forCenter($center->id)
            ->whereIn('status', [Lead::STATUS_NEW, Lead::STATUS_FOLLOW_UP])
            ->count();

        $activeStudentsQuery = StudentProfile::query()
            ->forCenter($center->id)
            ->where('status', StudentProfile::STATUS_ACTIVE)
            ->whereHas('user', fn ($q) => $q->where('status', User::STATUS_ACTIVE))
            ->whereHas('user.centerMemberships', function ($q) use ($center): void {
                $q->where('center_id', $center->id)
                    ->where('status', 'active')
                    ->whereHas('roles', fn ($rq) => $rq->where('key', 'student'));
            });

        $activeStudentsCount = (clone $activeStudentsQuery)->count();

        $activeEnrollmentsCount = Enrollment::query()
            ->forCenter($center->id)
            ->activeAt($now)
            ->count();

        $publishedCoursesCount = Course::query()
            ->forCenter($center->id)
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->count();

        $certificatesIssuedCount = Certificate::query()
            ->where('center_id', $center->id)
            ->whereNull('revoked_at')
            ->where('issued_at', '>=', $periodStart)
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
            ->whereHas('enrollments', fn ($q) => $q->forCenter($center->id)->activeAt($now))
            ->whereDoesntHave('user', function ($uq) use ($center, $inactiveCutoff): void {
                $uq->whereIn('id', function ($sub) use ($center, $inactiveCutoff): void {
                    $sub->select('sp.user_id')
                        ->from('lesson_progresses as lp')
                        ->join('student_profiles as sp', 'sp.id', '=', 'lp.student_profile_id')
                        ->where('lp.center_id', $center->id)
                        ->where('sp.center_id', $center->id)
                        ->where('lp.last_accessed_at', '>=', $inactiveCutoff);
                });
            })
            ->count();

        // 3. Learning Overview (per-course aggregate SQL, zero N+1)
        $courses = Course::query()
            ->forCenter($center->id)
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->withCount([
                'enrollments as active_enrollments_count' => fn ($q) => $q->where('center_id', $center->id)->activeAt($now),
                'certificates as valid_certificates_count' => fn ($q) => $q->where('center_id', $center->id)->whereNull('revoked_at'),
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
            ->groupBy('course_modules.course_id')
            ->selectRaw('course_modules.course_id as course_id, count(*) as total_lessons')
            ->pluck('total_lessons', 'course_id');

        $completedLessonCounts = $courseIds === [] ? collect() : DB::table('lesson_progresses')
            ->join('lessons', 'lessons.id', '=', 'lesson_progresses.lesson_id')
            ->join('course_modules', 'course_modules.id', '=', 'lessons.course_module_id')
            ->where('lesson_progresses.center_id', $center->id)
            ->whereIn('course_modules.course_id', $courseIds)
            ->where('lesson_progresses.status', LessonProgress::STATUS_COMPLETED)
            ->groupBy('course_modules.course_id')
            ->selectRaw('course_modules.course_id as course_id, count(*) as completed_lessons')
            ->pluck('completed_lessons', 'course_id');

        $learningOverview = $courses->map(function (Course $course) use ($publishedLessonCounts, $completedLessonCounts): array {
            $activeEnrollments = (int) $course->active_enrollments_count;
            $totalLessons = (int) ($publishedLessonCounts->get($course->id) ?? 0);
            $completedLessons = (int) ($completedLessonCounts->get($course->id) ?? 0);
            $possibleCompletions = $activeEnrollments * $totalLessons;
            $completionRate = $possibleCompletions > 0
                ? min(100.0, round(($completedLessons / $possibleCompletions) * 100, 1))
                : 0.0;

            return [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'active_enrollments_count' => $activeEnrollments,
                'total_lessons_count' => $totalLessons,
                'completed_lessons_count' => $completedLessons,
                'completion_rate' => $completionRate,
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
                'published_courses' => $publishedCoursesCount,
                'certificates_issued_period' => $certificatesIssuedCount,
            ],
            'needs_attention' => [
                'leads_due_count' => $leadsDueCount,
                'draft_courses_count' => $draftCoursesCount,
                'inactive_students_count' => $inactiveStudentsCount,
            ],
            'learning_overview' => $learningOverview,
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
                    ? 'Student converted: ' . ($activity->lead?->name ?? 'Lead')
                    : 'Enrollment activated: ' . ($activity->lead?->name ?? 'Student'),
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
                'subtitle' => ($cert->course?->title ?? 'Course') . ($cert->studentProfile ? " · {$cert->studentProfile->student_code}" : ''),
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
