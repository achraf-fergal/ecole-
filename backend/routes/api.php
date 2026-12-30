<?php

use App\Http\Controllers\Api\Auth\AuthController;
use App\Http\Controllers\Api\Auth\EmailVerificationController;
use App\Http\Controllers\Api\Auth\GoogleAuthController;
use App\Http\Controllers\Api\Auth\PasswordResetController;
use App\Http\Controllers\Api\CenterAdminAssistantController;
use App\Http\Controllers\Api\CenterAdminCertificateController;
use App\Http\Controllers\Api\CenterAdminCourseController;
use App\Http\Controllers\Api\CenterAdminDashboardController;
use App\Http\Controllers\Api\CenterAdminEnrollmentBillingController;
use App\Http\Controllers\Api\CenterAdminEnrollmentController;
use App\Http\Controllers\Api\CenterAdminLeadController;
use App\Http\Controllers\Api\CenterAdminPlacementItemBankController;
use App\Http\Controllers\Api\CenterAdminPlacementTestController;
use App\Http\Controllers\Api\CenterAdminStudentController;
use App\Http\Controllers\Api\CenterAdminTeacherController;
use App\Http\Controllers\Api\CenterAdminTimetableSettingsController;
use App\Http\Controllers\Api\CenterAdminWhatsAppController;
use App\Http\Controllers\Api\LeadStudentInvitationController;
use App\Http\Controllers\Api\Learning\AdminCurriculumController;
use App\Http\Controllers\Api\Learning\AdminExerciseController;
use App\Http\Controllers\Api\Learning\CloudflareStreamWebhookController;
use App\Http\Controllers\Api\Learning\CourseFinalExamController;
use App\Http\Controllers\Api\Learning\ExerciseAttemptController;
use App\Http\Controllers\Api\Learning\LearningLessonController;
use App\Http\Controllers\Api\Learning\LearningOverviewController;
use App\Http\Controllers\Api\Learning\LessonAssetAccessController;
use App\Http\Controllers\Api\Learning\LessonAssetManagementController;
use App\Http\Controllers\Api\Learning\LessonContentController;
use App\Http\Controllers\Api\Learning\ModuleAssessmentAttemptController;
use App\Http\Controllers\Api\Learning\ModuleAssessmentManagementController;
use App\Http\Controllers\Api\Learning\StudentMyLearningController;
use App\Http\Controllers\Api\Learning\TeacherLearningController;
use App\Http\Controllers\Api\PlacementPilotController;
use App\Http\Controllers\Api\PlacementStimulusController;
use App\Http\Controllers\Api\PlatformCenterController;
use App\Http\Controllers\Api\PlatformCourseController;
use App\Http\Controllers\Api\PlatformUserController;
use App\Http\Controllers\Api\PublicAssistantController;
use App\Http\Controllers\Api\PublicCenterFaqController;
use App\Http\Controllers\Api\PublicCourseController;
use App\Http\Controllers\Api\PublicCourseDetailsController;
use App\Http\Controllers\Api\PublicLeadController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use App\Http\Controllers\Api\TenantLearningAssignmentController;
use App\Http\Controllers\Api\TenantUserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/

Route::post('/webhooks/cloudflare/stream', CloudflareStreamWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('api.webhooks.cloudflare.stream');

Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
    ->name('api.webhooks.whatsapp.verify');

Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
    ->name('api.webhooks.whatsapp.receive');


Route::prefix('public/centers/{center:slug}')->group(function () {
    Route::get('/faqs', [PublicCenterFaqController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('api.public.centers.faqs.index');

    Route::post('/assistant/messages', [PublicAssistantController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api.public.centers.assistant.messages.store');

    // Public course registration request.
    Route::post('/courses/{course:slug}/leads', [
        PublicLeadController::class,
        'store',
    ])
        ->scopeBindings()
        ->middleware('throttle:10,1')
        ->name('api.public.centers.courses.leads.store');

    // Public courses listing.
    Route::get('/courses', [
        PublicCourseController::class,
        'index',
    ])->name('api.public.centers.courses.index');

    // Public course details.
    Route::get('/courses/{course:slug}', [
        PublicCourseDetailsController::class,
        '__invoke',
    ])
        ->scopeBindings()
        ->name('api.public.centers.courses.show');
});

Route::get('/my-learning', StudentMyLearningController::class)
    ->middleware(['auth.jwt', 'verified.api'])
    ->name('api.student.my-learning');

Route::get('/my-timetable', [StudentMyLearningController::class, 'timetable'])
    ->middleware(['auth.jwt', 'verified.api'])
    ->name('api.student.my-timetable');

Route::get('/public/certificates/{token}', [CourseFinalExamController::class, 'verify'])
    ->middleware('throttle:30,1')
    ->name('api.public.certificates.verify');

// A short-lived signed capability issued only after the student authorization checks below.
Route::get('/placement-media/centers/{centerSlug}/{assignment}/{attempt}/{stimulus}', [PlacementStimulusController::class, 'streamAudio'])
    ->whereNumber(['assignment', 'attempt', 'stimulus'])
    ->middleware(['signed', 'throttle:120,1'])
    ->name('api.placement-media.stream');

Route::get('/placement-item-bank-media/centers/{centerSlug}/{entry}/{revision}', [CenterAdminPlacementItemBankController::class, 'streamAudio'])
    ->whereNumber(['entry', 'revision'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('api.placement-item-bank-media.stream');

/*
|--------------------------------------------------------------------------
| Authentication Routes
|--------------------------------------------------------------------------
*/

Route::prefix('auth')->group(function () {
    // CSRF cookie for browser state-changing requests.
    Route::get('/csrf-cookie', [AuthController::class, 'csrfCookie'])
        ->name('api.auth.csrf-cookie');

    // Public auth endpoints.
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware(['throttle:10,1', 'csrf.api'])
        ->name('api.auth.register');

    Route::post('/login', [AuthController::class, 'login'])
        ->middleware(['csrf.api'])
        ->name('api.auth.login');

    // Google OAuth endpoints.
    Route::get('/google/redirect', [GoogleAuthController::class, 'redirect'])
        ->name('api.auth.google.redirect');

    Route::get('/google/callback', [GoogleAuthController::class, 'callback'])
        ->name('api.auth.google.callback');

    Route::post('/forgot-password', [
        PasswordResetController::class,
        'forgotPassword',
    ])
        ->middleware(['throttle:6,1', 'csrf.api'])
        ->name('api.auth.forgot-password');

    Route::post('/reset-password', [
        PasswordResetController::class,
        'resetPassword',
    ])
        ->middleware(['throttle:6,1', 'csrf.api'])
        ->name('api.auth.reset-password');

    // Email verification via signed link.
    Route::get('/email/verify/{id}/{hash}', [
        EmailVerificationController::class,
        'verify',
    ])->name('verification.verify');

    // Authenticated auth endpoints.
    Route::middleware(['csrf.api', 'auth.jwt'])->group(function () {
        Route::get('/me', [AuthController::class, 'me'])
            ->middleware('throttle:120,1')
            ->name('api.auth.me');

        Route::post('/logout', [AuthController::class, 'logout'])
            ->name('api.auth.logout');

        Route::post('/refresh', [AuthController::class, 'refresh'])
            ->name('api.auth.refresh');

        Route::post('/logout-all', [AuthController::class, 'logoutAll'])
            ->name('api.auth.logout-all');

        Route::post('/email/verification-notification', [
            EmailVerificationController::class,
            'resend',
        ])
            ->middleware('throttle:6,1')
            ->name('api.auth.email.verification-notification');
    });
});

/*
|--------------------------------------------------------------------------
| Protected Tenant & Role-Based Routes
|--------------------------------------------------------------------------
*/

Route::get('/student-invitations/{token}', [LeadStudentInvitationController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]{16,128}')
    ->name('api.student-invitations.show');

Route::post('/student-invitations/{token}/accept', [LeadStudentInvitationController::class, 'accept'])
    ->where('token', '[A-Za-z0-9_-]{16,128}')
    ->middleware(['auth.jwt', 'verified.api', 'csrf.api'])
    ->name('api.student-invitations.accept');

Route::prefix('centers/{center}')
    ->middleware(['auth.jwt', 'verified.api', 'tenant'])
    ->group(function () {
        // Center home / membership validation.
        Route::get('/context', function (Request $request) {
            return response()->json([
                'center' => $request->attributes->get('current_center'),
                'membership' => $request->attributes->get('current_membership'),
            ]);
        })->name('api.centers.context');

        // Center Admin area.
        Route::prefix('admin')
            ->middleware('role:center_admin')
            ->group(function () {
                Route::get('/assistant/metrics', [CenterAdminAssistantController::class, 'metrics'])
                    ->name('api.centers.admin.assistant.metrics');
                Route::get('/assistant/faqs', [CenterAdminAssistantController::class, 'faqs'])
                    ->name('api.centers.admin.assistant.faqs.index');
                Route::get('/assistant/conversations', [CenterAdminAssistantController::class, 'conversations'])
                    ->name('api.centers.admin.assistant.conversations.index');
                Route::get('/assistant/conversations/{conversation}', [CenterAdminAssistantController::class, 'showConversation'])
                    ->whereNumber('conversation')
                    ->name('api.centers.admin.assistant.conversations.show');
                Route::patch('/assistant/conversations/{conversation}', [CenterAdminAssistantController::class, 'updateConversation'])
                    ->whereNumber('conversation')->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.conversations.update');
                Route::post('/assistant/faqs', [CenterAdminAssistantController::class, 'storeFaq'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.faqs.store');
                Route::post('/assistant/faqs/publish-all', [CenterAdminAssistantController::class, 'publishAllFaqs'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.faqs.publish-all');
                Route::post('/assistant/faqs/reindex', [CenterAdminAssistantController::class, 'reindexFaqs'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.faqs.reindex');
                Route::delete('/assistant/faqs/{faq}', [CenterAdminAssistantController::class, 'deleteFaq'])
                    ->whereNumber('faq')->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.faqs.delete');
                Route::patch('/assistant/faqs/{faq}', [CenterAdminAssistantController::class, 'updateFaq'])
                    ->whereNumber('faq')->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.faqs.update');
                Route::post('/assistant/faqs/{faq}/publish', [CenterAdminAssistantController::class, 'publishFaq'])
                    ->whereNumber('faq')->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.faqs.publish');
                Route::post('/assistant/faqs/{faq}/unpublish', [CenterAdminAssistantController::class, 'unpublishFaq'])
                    ->whereNumber('faq')->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.faqs.unpublish');

                Route::get('/assistant/whatsapp-channel', [CenterAdminWhatsAppController::class, 'show'])
                    ->name('api.centers.admin.assistant.whatsapp-channel.show');
                Route::put('/assistant/whatsapp-channel', [CenterAdminWhatsAppController::class, 'save'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.whatsapp-channel.save');
                Route::post('/assistant/whatsapp-channel/verify', [CenterAdminWhatsAppController::class, 'verify'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.whatsapp-channel.verify');
                Route::post('/assistant/whatsapp-channel/verify-subscription', [CenterAdminWhatsAppController::class, 'verifySubscription'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.whatsapp-channel.verify-subscription');
                Route::post('/assistant/whatsapp-channel/confirm-webhook-setup', [CenterAdminWhatsAppController::class, 'confirmWebhookSetup'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.whatsapp-channel.confirm-webhook-setup');
                Route::post('/assistant/whatsapp-channel/register', [CenterAdminWhatsAppController::class, 'register'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.assistant.whatsapp-channel.register');
                Route::get('/courses', [CenterAdminCourseController::class, 'index'])
                    ->name('api.centers.admin.courses.index');

                Route::get('/enrollments', [CenterAdminEnrollmentController::class, 'index'])
                    ->name('api.centers.admin.enrollments.index');

                Route::get('/enrollments/{enrollment}/billing', [CenterAdminEnrollmentBillingController::class, 'show'])
                    ->whereNumber('enrollment')->name('api.centers.admin.enrollments.billing.show');
                Route::post('/enrollments/{enrollment}/billing/activate', [CenterAdminEnrollmentBillingController::class, 'activate'])
                    ->whereNumber('enrollment')->middleware('csrf.api')->name('api.centers.admin.enrollments.billing.activate');
                Route::post('/enrollments/{enrollment}/payments', [CenterAdminEnrollmentBillingController::class, 'storePayment'])
                    ->whereNumber('enrollment')->middleware('csrf.api')->name('api.centers.admin.enrollments.payments.store');
                Route::post('/enrollments/{enrollment}/payments/{payment}/void', [CenterAdminEnrollmentBillingController::class, 'voidPayment'])
                    ->whereNumber('enrollment')->whereNumber('payment')->middleware('csrf.api')->name('api.centers.admin.enrollments.payments.void');
                Route::post('/enrollments/{enrollment}/payments/{payment}/correct', [CenterAdminEnrollmentBillingController::class, 'correctPayment'])
                    ->whereNumber('enrollment')->whereNumber('payment')->middleware('csrf.api')->name('api.centers.admin.enrollments.payments.correct');

                Route::get('/certificates', [CenterAdminCertificateController::class, 'index'])
                    ->name('api.centers.admin.certificates.index');
                Route::patch('/certificates/{certificate}/revoke', [CenterAdminCertificateController::class, 'revoke'])
                    ->whereNumber('certificate')
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.certificates.revoke');

                Route::post('/courses', [CenterAdminCourseController::class, 'store'])
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.courses.store');

                Route::get('/leads', [CenterAdminLeadController::class, 'index'])
                    ->name('api.centers.admin.leads.index');
                Route::get('/leads/{lead}', [CenterAdminLeadController::class, 'show'])
                    ->whereNumber('lead')
                    ->name('api.centers.admin.leads.show');
                Route::patch('/leads/{lead}', [CenterAdminLeadController::class, 'update'])
                    ->whereNumber('lead')
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.leads.update');
                Route::post('/leads/{lead}/activities', [CenterAdminLeadController::class, 'storeActivity'])
                    ->whereNumber('lead')
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.leads.activities.store');
                Route::get('/leads/{lead}/activities/older', [CenterAdminLeadController::class, 'olderActivities'])
                    ->whereNumber('lead')
                    ->name('api.centers.admin.leads.activities.older');
                Route::post('/leads/{lead}/student-invitations', [LeadStudentInvitationController::class, 'store'])
                    ->whereNumber('lead')
                    ->middleware(['csrf.api', 'throttle:20,1'])
                    ->name('api.centers.admin.leads.invitations.store');
                Route::post('/leads/{lead}/student-invitations/resend', [LeadStudentInvitationController::class, 'resend'])
                    ->whereNumber('lead')
                    ->middleware(['csrf.api', 'throttle:20,1'])
                    ->name('api.centers.admin.leads.invitations.resend');
                Route::post('/leads/{lead}/student-invitations/cancel', [LeadStudentInvitationController::class, 'cancel'])
                    ->whereNumber('lead')
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.leads.invitations.cancel');

                Route::get('/students', [CenterAdminStudentController::class, 'index'])
                    ->name('api.centers.admin.students.index');
                Route::get('/students/{studentProfile}', [CenterAdminStudentController::class, 'show'])
                    ->whereNumber('studentProfile')
                    ->name('api.centers.admin.students.show');
                Route::post('/students/{studentProfile}/enrollments', [CenterAdminStudentController::class, 'enroll'])
                    ->whereNumber('studentProfile')
                    ->middleware('csrf.api')
                    ->name('api.centers.admin.students.enrollments.store');
                Route::get(
                    '/timetable/availability',
                    [CenterAdminTimetableSettingsController::class, 'show']
                )->name('api.centers.admin.timetable.availability.show');
                Route::put(
                    '/timetable/availability',
                    [CenterAdminTimetableSettingsController::class, 'update']
                )->middleware('csrf.api')
                    ->name('api.centers.admin.timetable.availability.update');
                Route::get('/placement-item-bank', [CenterAdminPlacementItemBankController::class, 'index'])->name('api.centers.admin.placement-item-bank.index');
                Route::post('/placement-item-bank', [CenterAdminPlacementItemBankController::class, 'store'])->middleware('csrf.api')->name('api.centers.admin.placement-item-bank.store');
                Route::get('/placement-item-bank/{entry}', [CenterAdminPlacementItemBankController::class, 'show'])->whereNumber('entry')->name('api.centers.admin.placement-item-bank.show');
                Route::put('/placement-item-bank/{entry}', [CenterAdminPlacementItemBankController::class, 'update'])->whereNumber('entry')->middleware('csrf.api')->name('api.centers.admin.placement-item-bank.update');
                Route::post('/placement-item-bank/{entry}/retire', [CenterAdminPlacementItemBankController::class, 'retire'])->whereNumber('entry')->middleware(['role:assessment_reviewer', 'csrf.api'])->name('api.centers.admin.placement-item-bank.retire');
                Route::post('/placement-item-bank/{entry}/revisions/{revision}/reviews', [CenterAdminPlacementItemBankController::class, 'review'])->whereNumber(['entry', 'revision'])->middleware(['role:assessment_reviewer', 'csrf.api'])->name('api.centers.admin.placement-item-bank.reviews.store');
                Route::post('/placement-item-bank/{entry}/revisions/{revision}/publish', [CenterAdminPlacementItemBankController::class, 'publish'])->whereNumber(['entry', 'revision'])->middleware(['role:assessment_reviewer', 'csrf.api'])->name('api.centers.admin.placement-item-bank.publish');
                Route::post('/placement-item-bank/{entry}/revisions/{revision}/audio', [CenterAdminPlacementItemBankController::class, 'uploadAudio'])->whereNumber(['entry', 'revision'])->middleware('csrf.api')->name('api.centers.admin.placement-item-bank.audio');
                Route::get('/placement-item-bank/{entry}/revisions/{revision}/audio-preview', [CenterAdminPlacementItemBankController::class, 'audioPreview'])->whereNumber(['entry', 'revision'])->name('api.centers.admin.placement-item-bank.audio-preview');
                Route::post('/placement-tests/{placementTest}/item-bank-imports', [CenterAdminPlacementItemBankController::class, 'import'])->whereNumber('placementTest')->middleware('csrf.api')->name('api.centers.admin.placement-tests.item-bank-imports.store');

                Route::get('/placement-tests', [CenterAdminPlacementTestController::class, 'index'])->name('api.centers.admin.placement-tests.index');
                Route::get('/placement-tests/level-templates', [CenterAdminPlacementTestController::class, 'levelTemplates'])->name('api.centers.admin.placement-tests.level-templates');
                Route::post('/placement-tests', [CenterAdminPlacementTestController::class, 'store'])->middleware('csrf.api')->name('api.centers.admin.placement-tests.store');
                Route::get('/placement-tests/{placementTest}', [CenterAdminPlacementTestController::class, 'show'])->whereNumber('placementTest')->name('api.centers.admin.placement-tests.show');
                Route::get('/placement-tests/{placementTest}/stimuli', [PlacementStimulusController::class, 'index'])->whereNumber('placementTest')->name('api.centers.admin.placement-tests.stimuli.index');
                Route::post('/placement-tests/{placementTest}/stimuli', [PlacementStimulusController::class, 'store'])->whereNumber('placementTest')->middleware('csrf.api')->name('api.centers.admin.placement-tests.stimuli.store');
                Route::put('/placement-tests/{placementTest}/stimuli/{stimulus}', [PlacementStimulusController::class, 'update'])->whereNumber(['placementTest', 'stimulus'])->middleware('csrf.api')->name('api.centers.admin.placement-tests.stimuli.update');
                Route::post('/placement-tests/{placementTest}/stimuli/{stimulus}/audio', [PlacementStimulusController::class, 'uploadAudio'])->whereNumber(['placementTest', 'stimulus'])->middleware('csrf.api')->name('api.centers.admin.placement-tests.stimuli.audio');
                Route::get('/placement-tests/{placementTest}/stimuli/{stimulus}/preview', [PlacementStimulusController::class, 'adminPreview'])->whereNumber(['placementTest', 'stimulus'])->name('api.centers.admin.placement-tests.stimuli.preview');
                Route::put('/placement-tests/{placementTest}', [CenterAdminPlacementTestController::class, 'update'])->whereNumber('placementTest')->middleware('csrf.api')->name('api.centers.admin.placement-tests.update');
                Route::post('/placement-tests/{placementTest}/publish', [CenterAdminPlacementTestController::class, 'publish'])->whereNumber('placementTest')->middleware('csrf.api')->name('api.centers.admin.placement-tests.publish');
                Route::post('/placement-tests/{placementTest}/revisions/{revision}/approve', [CenterAdminPlacementTestController::class, 'approveRevision'])->whereNumber(['placementTest', 'revision'])->middleware(['role:assessment_reviewer', 'csrf.api'])->name('api.centers.admin.placement-tests.revisions.approve');
                Route::get('/placement-tests/{placementTest}/assignments', [CenterAdminPlacementTestController::class, 'assignments'])->whereNumber('placementTest')->name('api.centers.admin.placement-tests.assignments.index');
                Route::post('/placement-tests/{placementTest}/assignments', [CenterAdminPlacementTestController::class, 'assign'])->whereNumber('placementTest')->middleware('csrf.api')->name('api.centers.admin.placement-tests.assignments.store');
                Route::get('/placement-tests/{placementTest}/results', [CenterAdminPlacementTestController::class, 'results'])->whereNumber('placementTest')->name('api.centers.admin.placement-tests.results.index');
                Route::post('/placement-tests/{placementTest}/results/{result}/review', [CenterAdminPlacementTestController::class, 'review'])->whereNumber(['placementTest', 'result'])->middleware(['role:assessment_reviewer', 'csrf.api'])->name('api.centers.admin.placement-tests.results.review');
                Route::get('/placement-pilot-coverage', [PlacementPilotController::class, 'coverage'])->middleware('role:assessment_reviewer')->name('api.centers.admin.placement-pilots.coverage');
                Route::get('/placement-tests/{placementTest}/pilot-runs', [PlacementPilotController::class, 'runs'])->whereNumber('placementTest')->name('api.centers.admin.placement-tests.pilots.index');
                Route::post('/placement-tests/{placementTest}/pilot-runs', [PlacementPilotController::class, 'createRun'])->whereNumber('placementTest')->middleware('csrf.api')->name('api.centers.admin.placement-tests.pilots.store');
                Route::post('/placement-tests/{placementTest}/revisions/{revision}/item-reviews', [PlacementPilotController::class, 'createItemReview'])->whereNumber(['placementTest', 'revision'])->middleware(['role:assessment_reviewer', 'csrf.api'])->name('api.centers.admin.placement-tests.item-reviews.store');
                Route::get('/placement-pilots/{pilotRun}', [PlacementPilotController::class, 'report'])->whereNumber('pilotRun')->middleware('role:assessment_reviewer')->name('api.centers.admin.placement-pilots.show');
                Route::patch('/placement-pilots/{pilotRun}', [PlacementPilotController::class, 'updateRun'])->whereNumber('pilotRun')->middleware('csrf.api')->name('api.centers.admin.placement-pilots.update');
                Route::post('/placement-pilots/{pilotRun}/assignments', [PlacementPilotController::class, 'linkAssignments'])->whereNumber('pilotRun')->middleware('csrf.api')->name('api.centers.admin.placement-pilots.assignments.store');

                Route::get('/teachers', [CenterAdminTeacherController::class, 'index'])
                    ->name('api.centers.admin.teachers.index');
                Route::get('/teachers/{teacher}', [CenterAdminTeacherController::class, 'show'])
                    ->whereNumber('teacher')
                    ->name('api.centers.admin.teachers.show');

                Route::get('/dashboard', [CenterAdminDashboardController::class, 'show'])
                    ->name('api.centers.admin.dashboard');

                // User & Role Management within this center.
                Route::get('/roles', [TenantUserController::class, 'availableRoles'])
                    ->name('api.tenant.roles');

                Route::get('/users', [TenantUserController::class, 'index'])
                    ->name('api.tenant.users.index');

                Route::post('/users', [TenantUserController::class, 'store'])
                    ->middleware('csrf.api')
                    ->name('api.tenant.users.store');

                Route::put('/users/{user}/roles', [
                    TenantUserController::class,
                    'updateRoles',
                ])
                    ->middleware('csrf.api')
                    ->name('api.tenant.users.roles.update');

                Route::put('/users/{user}/status', [
                    TenantUserController::class,
                    'updateStatus',
                ])
                    ->middleware('csrf.api')
                    ->name('api.tenant.users.status.update');

                Route::delete('/users/{user}', [
                    TenantUserController::class,
                    'destroy',
                ])
                    ->middleware('csrf.api')
                    ->name('api.tenant.users.destroy');

                Route::get('/training-assignments', [TenantLearningAssignmentController::class, 'index'])
                    ->name('api.tenant.training-assignments.index');
                Route::get('/timetable', [TenantLearningAssignmentController::class, 'timetable'])
                    ->name('api.tenant.timetable.index');
                Route::get('/courses/{course}/enrollments', [TenantLearningAssignmentController::class, 'enrollCourseStudent'])
                    ->name('api.tenant.courses.enrollments.index');
                Route::post('/courses/{course}/enrollments', [TenantLearningAssignmentController::class, 'enrollCourseStudent'])
                    ->middleware('csrf.api')->name('api.tenant.courses.enrollments.store');
                Route::patch('/enrollments/{enrollment}', [TenantLearningAssignmentController::class, 'updateEnrollment'])
                    ->middleware('csrf.api')->name('api.tenant.enrollments.update');
                Route::get('/courses/{course}/teachers', [TenantLearningAssignmentController::class, 'assignCourseTeacher'])
                    ->name('api.tenant.courses.teachers.index');
                Route::post('/courses/{course}/teachers', [TenantLearningAssignmentController::class, 'assignCourseTeacher'])
                    ->middleware('csrf.api')->name('api.tenant.courses.teachers.store');
                Route::delete('/courses/{course}/teachers/{teacher}', [TenantLearningAssignmentController::class, 'removeCourseTeacher'])
                    ->middleware('csrf.api')->name('api.tenant.courses.teachers.destroy');
                Route::post('/courses/{course}/cohorts', [TenantLearningAssignmentController::class, 'createCohort'])
                    ->middleware('csrf.api')->name('api.tenant.courses.cohorts.store');
                Route::patch('/cohorts/{cohort}', [TenantLearningAssignmentController::class, 'updateCohort'])
                    ->middleware('csrf.api')->name('api.tenant.cohorts.update');
                Route::put('/cohorts/{cohort}/schedules', [TenantLearningAssignmentController::class, 'saveCohortSchedules'])
                    ->middleware('csrf.api')->name('api.tenant.cohorts.schedules.update');
                Route::get('/cohorts/{cohort}/schedule-versions', [TenantLearningAssignmentController::class, 'listScheduleVersions'])
                    ->whereNumber('cohort')->name('api.tenant.cohorts.schedule-versions.index');
                Route::post('/cohorts/{cohort}/schedule-versions', [TenantLearningAssignmentController::class, 'createScheduleVersionDraft'])
                    ->whereNumber('cohort')->middleware('csrf.api')->name('api.tenant.cohorts.schedule-versions.store');
                Route::put('/cohorts/{cohort}/schedule-versions/{version}', [TenantLearningAssignmentController::class, 'updateScheduleVersionDraft'])
                    ->whereNumber(['cohort', 'version'])->middleware('csrf.api')->name('api.tenant.cohorts.schedule-versions.update');
                Route::post('/cohorts/{cohort}/schedule-versions/{version}/publish', [TenantLearningAssignmentController::class, 'publishScheduleVersion'])
                    ->whereNumber(['cohort', 'version'])->middleware('csrf.api')->name('api.tenant.cohorts.schedule-versions.publish');
                Route::post('/cohorts/{cohort}/schedule-versions/{version}/withdraw', [TenantLearningAssignmentController::class, 'withdrawScheduleVersion'])
                    ->whereNumber(['cohort', 'version'])->middleware('csrf.api')->name('api.tenant.cohorts.schedule-versions.withdraw');
                Route::post('/cohorts/{cohort}/schedule-versions/{version}/discard', [TenantLearningAssignmentController::class, 'discardScheduleVersion'])
                    ->whereNumber(['cohort', 'version'])->middleware('csrf.api')->name('api.tenant.cohorts.schedule-versions.discard');
                Route::get('/cohorts/{cohort}/schedule-versions/{version}/slots/{slot}/teaching-assignments', [TenantLearningAssignmentController::class, 'listSlotTeachingAssignments'])
                    ->whereNumber(['cohort', 'version', 'slot'])->name('api.tenant.cohorts.schedule-versions.slots.teaching-assignments.index');
                Route::post('/cohorts/{cohort}/schedule-versions/{version}/slots/{slot}/teaching-assignments', [TenantLearningAssignmentController::class, 'storeSlotTeachingAssignment'])
                    ->whereNumber(['cohort', 'version', 'slot'])->middleware('csrf.api')->name('api.tenant.cohorts.schedule-versions.slots.teaching-assignments.store');
                Route::post('/cohorts/{cohort}/schedule-versions/{version}/slots/{slot}/teaching-assignments/{teachingAssignment}/end', [TenantLearningAssignmentController::class, 'endSlotTeachingAssignment'])
                    ->whereNumber(['cohort', 'version', 'slot', 'teachingAssignment'])->middleware('csrf.api')->name('api.tenant.cohorts.schedule-versions.slots.teaching-assignments.end');
                Route::post('/cohorts/{cohort}/schedule-versions/{version}/slots/{slot}/teaching-assignments/{teachingAssignment}/cancel', [TenantLearningAssignmentController::class, 'cancelSlotTeachingAssignment'])
                    ->whereNumber(['cohort', 'version', 'slot', 'teachingAssignment'])->middleware('csrf.api')->name('api.tenant.cohorts.schedule-versions.slots.teaching-assignments.cancel');
                Route::post('/cohorts/{cohort}/students', [TenantLearningAssignmentController::class, 'enrollStudent'])
                    ->middleware('csrf.api')
                    ->name('api.tenant.cohorts.students.store');
                Route::put('/cohorts/{cohort}/teacher', [TenantLearningAssignmentController::class, 'assignTeacher'])
                    ->middleware('csrf.api')
                    ->name('api.tenant.cohorts.teacher.update');
                Route::get('/courses/{course}/teaching-assignments', [TenantLearningAssignmentController::class, 'listTeachingAssignments'])
                    ->name('api.tenant.courses.teaching-assignments.index');
                Route::post('/courses/{course}/teaching-assignments', [TenantLearningAssignmentController::class, 'storeTeachingAssignment'])
                    ->middleware('csrf.api')
                    ->name('api.tenant.courses.teaching-assignments.store');
                Route::post('/teaching-assignments/{teachingAssignment}/end', [TenantLearningAssignmentController::class, 'endTeachingAssignment'])
                    ->whereNumber('teachingAssignment')
                    ->middleware('csrf.api')
                    ->name('api.tenant.teaching-assignments.end');
                Route::post('/teaching-assignments/{teachingAssignment}/cancel', [TenantLearningAssignmentController::class, 'cancelTeachingAssignment'])
                    ->whereNumber('teachingAssignment')
                    ->middleware('csrf.api')
                    ->name('api.tenant.teaching-assignments.cancel');

                /*
                |--------------------------------------------------------------------------
                | Curriculum Management (Modules & Lessons)
                |--------------------------------------------------------------------------
                */

                Route::prefix('courses/{course}')
                    ->group(function () {
                        Route::get('/curriculum', [AdminCurriculumController::class, 'curriculum'])
                            ->name('api.centers.admin.learning.curriculum.show');

                        Route::patch('/settings', [AdminCurriculumController::class, 'updateCourseSettings'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.course.settings');

                        Route::post('/publish', [AdminCurriculumController::class, 'publishCourse'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.course.publish');

                        Route::post('/unpublish', [AdminCurriculumController::class, 'unpublishCourse'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.course.unpublish');

                        Route::patch('/archive', [AdminCurriculumController::class, 'archiveCourse'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.course.archive');

                        Route::get('/final-exam', [CourseFinalExamController::class, 'adminShow'])
                            ->name('api.centers.admin.learning.course.final-exam.show');
                        Route::put('/final-exam', [CourseFinalExamController::class, 'save'])
                            ->middleware('csrf.api')->name('api.centers.admin.learning.course.final-exam.save');
                        Route::patch('/final-exam/availability', [CourseFinalExamController::class, 'setAvailability'])
                            ->middleware('csrf.api')->name('api.centers.admin.learning.course.final-exam.availability');
                        Route::post('/final-exam/publish', [CourseFinalExamController::class, 'publish'])
                            ->middleware('csrf.api')->name('api.centers.admin.learning.course.final-exam.publish');
                        Route::post('/final-exam/unpublish', [CourseFinalExamController::class, 'unpublish'])
                            ->middleware('csrf.api')->name('api.centers.admin.learning.course.final-exam.unpublish');
                        Route::get('/certificate-settings', [CourseFinalExamController::class, 'certificateSettings'])
                            ->name('api.centers.admin.learning.course.certificate-settings.show');
                        Route::put('/certificate-settings', [CourseFinalExamController::class, 'saveCertificateSettings'])
                            ->middleware('csrf.api')->name('api.centers.admin.learning.course.certificate-settings.save');
                        Route::get('/certificates', [CourseFinalExamController::class, 'certificates'])
                            ->name('api.centers.admin.learning.course.certificates.index');
                        Route::patch('/certificates/{certificate}/revoke', [CourseFinalExamController::class, 'revokeCertificate'])
                            ->middleware('csrf.api')->whereNumber('certificate')->name('api.centers.admin.learning.course.certificates.revoke');

                        Route::post('/restore', [AdminCurriculumController::class, 'restoreCourse'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.course.restore');

                        Route::post('/modules', [AdminCurriculumController::class, 'storeModule'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.modules.store');

                        Route::put('/modules/order', [AdminCurriculumController::class, 'reorderModules'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.modules.reorder');

                        Route::patch('/modules/{module}', [AdminCurriculumController::class, 'updateModule'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.modules.update');

                        Route::post('/modules/{module}/publish', [AdminCurriculumController::class, 'publishModule'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.modules.publish');

                        Route::patch('/modules/{module}/archive', [AdminCurriculumController::class, 'archiveModule'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.modules.archive');

                        Route::post('/modules/{module}/restore', [AdminCurriculumController::class, 'restoreModule'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.modules.restore');

                        Route::get('/modules/{module}/assessment', [ModuleAssessmentManagementController::class, 'show'])
                            ->name('api.centers.admin.learning.module-assessment.show');
                        Route::put('/modules/{module}/assessment', [ModuleAssessmentManagementController::class, 'save'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.module-assessment.save');
                        Route::post('/modules/{module}/assessment/publish', [ModuleAssessmentManagementController::class, 'publish'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.module-assessment.publish');
                        Route::patch('/modules/{module}/assessment/archive', [ModuleAssessmentManagementController::class, 'archive'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.module-assessment.archive');

                        Route::post('/modules/{module}/lessons', [AdminCurriculumController::class, 'storeLesson'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.lessons.store');

                        Route::put('/modules/{module}/lessons/order', [AdminCurriculumController::class, 'reorderLessons'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.lessons.reorder');

                        Route::patch('/lessons/{lesson}', [AdminCurriculumController::class, 'updateLesson'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.lessons.update');

                        Route::post('/lessons/{lesson}/move', [AdminCurriculumController::class, 'moveLesson'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.lessons.move');

                        Route::post('/lessons/{lesson}/duplicate', [AdminCurriculumController::class, 'duplicateLesson'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.lessons.duplicate');

                        Route::patch('/lessons/{lesson}/archive', [AdminCurriculumController::class, 'archiveLesson'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.lessons.archive');

                        Route::post('/lessons/{lesson}/restore', [AdminCurriculumController::class, 'restoreLesson'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.lessons.restore');
                    });

                /*
                |--------------------------------------------------------------------------
                | Lesson Content Management
                |--------------------------------------------------------------------------
                */

                Route::prefix('courses/{course}/lessons/{lesson}/content')
                    ->group(function () {

                        // Retrieve draft and published revisions.
                        Route::get('/', [
                            LessonContentController::class,
                            'show',
                        ])->name('api.centers.admin.learning.content.show');

                        Route::get('/revisions/history', [
                            LessonContentController::class,
                            'revisionHistory',
                        ])->name('api.centers.admin.learning.content.revisions.history');

                        Route::get('/revisions/history/{revision}', [
                            LessonContentController::class,
                            'showHistoricalRevision',
                        ])->name('api.centers.admin.learning.content.revisions.history.show');

                        Route::post('/revisions/{revision}/restore', [
                            LessonContentController::class,
                            'restoreHistoricalRevision',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.revisions.restore');

                        // Create or retrieve the current draft.
                        Route::post('/revisions', [
                            LessonContentController::class,
                            'createDraft',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.revisions.store');

                        // Publish current draft.
                        Route::post('/publish', [
                            LessonContentController::class,
                            'publish',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.publish');

                        Route::post('/revisions/{revision}/publish', [
                            LessonContentController::class,
                            'publish',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.revisions.publish');

                        // Update current draft metadata.
                        Route::patch('/revisions/{revision}', [
                            LessonContentController::class,
                            'updateDraftMetadata',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.revisions.update');

                        // Add text.
                        Route::post('/revisions/{revision}/blocks/text', [
                            LessonContentController::class,
                            'storeTextBlock',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.blocks.text.store');

                        // Add media.
                        Route::post('/revisions/{revision}/blocks/media', [
                            LessonContentController::class,
                            'storeMediaBlock',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.blocks.media.store');

                        // Add exercise.
                        Route::post('/revisions/{revision}/blocks/exercise', [
                            LessonContentController::class,
                            'storeExerciseBlock',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.blocks.exercise.store');

                        // Atomically author, publish, and insert exercise block.
                        Route::post('/revisions/{revision}/blocks/exercise/author-and-insert', [
                            LessonContentController::class,
                            'storeAuthorAndInsertExerciseBlock',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.blocks.exercise.author-and-insert');

                        // Reorder every block.
                        Route::put('/revisions/{revision}/blocks/order', [
                            LessonContentController::class,
                            'reorderBlocks',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.blocks.reorder');

                        // Update block content/settings.
                        Route::patch('/revisions/{revision}/blocks/{block}', [
                            LessonContentController::class,
                            'updateBlock',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.blocks.update');

                        // Delete block.
                        Route::delete('/revisions/{revision}/blocks/{block}', [
                            LessonContentController::class,
                            'deleteBlock',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.content.blocks.destroy');
                    });

                /*
                |--------------------------------------------------------------------------
                | Learning Asset Management
                |--------------------------------------------------------------------------
                |
                | These endpoints use the center tenant context and do not require
                | student enrollment.
                |
                */
                Route::prefix('courses/{course}/lessons/{lesson}/assets')
                    ->group(function () {
                        Route::get('/', [
                            LessonAssetManagementController::class,
                            'index',
                        ])->name('api.centers.admin.learning.assets.index');

                        Route::post('/', [
                            LessonAssetManagementController::class,
                            'store',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.assets.store');

                        Route::post('/video-upload', [
                            LessonAssetManagementController::class,
                            'videoUpload',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.assets.video-upload');

                        Route::post('/external-video', [
                            LessonAssetManagementController::class,
                            'storeExternalVideo',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.assets.external-video');

                        Route::get('/{asset}/status', [
                            LessonAssetManagementController::class,
                            'videoStatus',
                        ])->name('api.centers.admin.learning.assets.status');

                        Route::post('/{asset}/cancel', [
                            LessonAssetManagementController::class,
                            'cancelVideoUpload',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.assets.cancel');

                        Route::patch('/{asset}', [
                            LessonAssetManagementController::class,
                            'update',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.assets.update');

                        Route::patch('/{asset}/archive', [
                            LessonAssetManagementController::class,
                            'archive',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.assets.archive');

                        Route::patch('/{asset}/restore', [
                            LessonAssetManagementController::class,
                            'restore',
                        ])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.assets.restore');
                    });

                /*
                |--------------------------------------------------------------------------
                | Exercise Authoring Management
                |--------------------------------------------------------------------------
                */

                Route::prefix('courses/{course}/lessons/{lesson}/exercises')
                    ->group(function () {
                        Route::get('/', [AdminExerciseController::class, 'index'])
                            ->name('api.centers.admin.learning.exercises.index');

                        Route::post('/', [AdminExerciseController::class, 'store'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.exercises.store');

                        Route::get('/{exercise}', [AdminExerciseController::class, 'show'])
                            ->name('api.centers.admin.learning.exercises.show');

                        Route::match(['put', 'patch'], '/{exercise}', [AdminExerciseController::class, 'update'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.exercises.update');

                        Route::delete('/{exercise}', [AdminExerciseController::class, 'destroy'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.exercises.destroy');

                        Route::post('/{exercise}/publish', [AdminExerciseController::class, 'publish'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.exercises.publish');

                        Route::post('/{exercise}/simulate-grade', [AdminExerciseController::class, 'simulateGrade'])
                            ->middleware('csrf.api')
                            ->name('api.centers.admin.learning.exercises.simulate-grade');
                    });
            });

        // Teacher area.
        Route::prefix('teacher')
            ->middleware('role:teacher')
            ->group(function () {
                Route::get('/courses', [TeacherLearningController::class, 'courses'])
                    ->name('api.centers.teacher.courses.index');
                Route::get('/cohorts', [TeacherLearningController::class, 'cohorts'])
                    ->name('api.centers.teacher.cohorts');
                Route::get('/timetable', [TeacherLearningController::class, 'timetable'])
                    ->name('api.centers.teacher.timetable');
                Route::get('/cohorts/{cohort}/roster', [TeacherLearningController::class, 'cohortRoster'])
                    ->whereNumber('cohort')
                    ->name('api.centers.teacher.cohorts.roster');
                Route::get('/courses/{course}', [TeacherLearningController::class, 'showCourse'])
                    ->name('api.centers.teacher.courses.show');
                Route::get('/courses/{course}/overview', LearningOverviewController::class)
                    ->name('api.centers.teacher.learning.overview');
                Route::get('/courses/{course}/final-exam', [CourseFinalExamController::class, 'adminShow'])
                    ->name('api.centers.teacher.learning.course.final-exam.show');
                Route::put('/courses/{course}/final-exam', [CourseFinalExamController::class, 'save'])
                    ->middleware('csrf.api')->name('api.centers.teacher.learning.course.final-exam.save');
                Route::patch('/courses/{course}/final-exam/availability', [CourseFinalExamController::class, 'setAvailability'])
                    ->middleware('csrf.api')->name('api.centers.teacher.learning.course.final-exam.availability');
                Route::post('/courses/{course}/final-exam/publish', [CourseFinalExamController::class, 'publish'])
                    ->middleware('csrf.api')->name('api.centers.teacher.learning.course.final-exam.publish');
                Route::post('/courses/{course}/final-exam/unpublish', [CourseFinalExamController::class, 'unpublish'])
                    ->middleware('csrf.api')->name('api.centers.teacher.learning.course.final-exam.unpublish');
                Route::get('/courses/{course}/certificate-settings', [CourseFinalExamController::class, 'certificateSettings'])
                    ->name('api.centers.teacher.learning.course.certificate-settings.show');
                Route::put('/courses/{course}/certificate-settings', [CourseFinalExamController::class, 'saveCertificateSettings'])
                    ->middleware('csrf.api')->name('api.centers.teacher.learning.course.certificate-settings.save');
                Route::get('/courses/{course}/lessons/{lesson}', [LearningLessonController::class, 'show'])
                    ->name('api.centers.teacher.learning.lessons.show');
                Route::get('/courses/{course}/lessons/{lesson}/assets/{asset}/access', [LessonAssetAccessController::class, 'show'])
                    ->middleware('throttle:30,1')
                    ->name('api.centers.teacher.learning.lessons.assets.access');
                Route::get('/courses/{course}/lessons/{lesson}/assets/{asset}/download', [LessonAssetAccessController::class, 'download'])
                    ->middleware('throttle:30,1')
                    ->name('api.centers.teacher.learning.lessons.assets.download');

                Route::get('/courses/{course}/modules/{module}/assessment', [ModuleAssessmentManagementController::class, 'show'])
                    ->name('api.centers.teacher.module-assessment.show');
                Route::put('/courses/{course}/modules/{module}/assessment', [ModuleAssessmentManagementController::class, 'save'])
                    ->middleware('csrf.api')
                    ->name('api.centers.teacher.module-assessment.save');
                Route::post('/courses/{course}/modules/{module}/assessment/publish', [ModuleAssessmentManagementController::class, 'publish'])
                    ->middleware('csrf.api')
                    ->name('api.centers.teacher.module-assessment.publish');
            });

        Route::prefix('placement-tests')->middleware('role:student')->group(function (): void {
            Route::get('/assignments', [CenterAdminPlacementTestController::class, 'studentAssignments'])->name('api.centers.placement-tests.assignments.index');
            Route::get('/assignments/{assignment}', [CenterAdminPlacementTestController::class, 'studentAssignment'])->whereNumber('assignment')->name('api.centers.placement-tests.assignments.show');
            Route::get('/assignments/{assignment}/attempts', [CenterAdminPlacementTestController::class, 'studentAttempts'])->whereNumber('assignment')->name('api.centers.placement-tests.attempts.index');
            Route::post('/assignments/{assignment}/attempts', [CenterAdminPlacementTestController::class, 'startAttempt'])->whereNumber('assignment')->middleware('csrf.api')->name('api.centers.placement-tests.attempts.start');
            Route::get('/assignments/{assignment}/attempts/{attempt}', [CenterAdminPlacementTestController::class, 'studentAttempt'])->whereNumber(['assignment', 'attempt'])->name('api.centers.placement-tests.attempts.show');
            Route::patch('/assignments/{assignment}/attempts/{attempt}', [CenterAdminPlacementTestController::class, 'saveAnswers'])->whereNumber(['assignment', 'attempt'])->middleware('csrf.api')->name('api.centers.placement-tests.attempts.save');
            Route::post('/assignments/{assignment}/attempts/{attempt}/submit', [CenterAdminPlacementTestController::class, 'submitAttempt'])->whereNumber(['assignment', 'attempt'])->middleware('csrf.api')->name('api.centers.placement-tests.attempts.submit');
            Route::get('/assignments/{assignment}/attempts/{attempt}/stimuli/{stimulus}/access', [PlacementStimulusController::class, 'studentAudioAccess'])->whereNumber(['assignment', 'attempt', 'stimulus'])->name('api.centers.placement-tests.stimuli.access');
        });

        /*
        |--------------------------------------------------------------------------
        | Student Learning API
        |--------------------------------------------------------------------------
        |
        | Every endpoint here requires:
        | - Authenticated JWT
        | - Verified email
        | - Active tenant access
        | - Student role
        | - Active course enrollment
        |
        */
        /*
        |--------------------------------------------------------------------------
        | Learning Content Read Access
        |--------------------------------------------------------------------------
        |
        | Students:
        | - Must have an active enrollment.
        | - Can access published content only.
        |
        | Center Admins:
        | - Can preview all content in their center.
        |
        | Platform Super Admins:
        | - Can preview content across all centers.
        |
        */

        Route::prefix('courses/{course}/learn')->group(function () {

            // Read-only learning access.
            Route::middleware([
                'role:student,center_admin',
                'enrollment',
            ])->group(function () {

                Route::get('/', LearningOverviewController::class)
                    ->name('api.centers.courses.learn.overview');

                Route::get('/final-exam', [CourseFinalExamController::class, 'studentStatus'])
                    ->name('api.centers.courses.learn.final-exam.status');
                Route::post('/final-exam/attempts', [CourseFinalExamController::class, 'start'])
                    ->middleware(['role:student', 'csrf.api'])->name('api.centers.courses.learn.final-exam.attempts.start');
                Route::get('/final-exam/attempts/{attempt}/status', [CourseFinalExamController::class, 'attemptStatus'])
                    ->middleware('role:student')->whereNumber('attempt')->name('api.centers.courses.learn.final-exam.attempts.status');
                Route::patch('/final-exam/attempts/current', [CourseFinalExamController::class, 'saveAnswers'])
                    ->middleware(['role:student', 'csrf.api'])->name('api.centers.courses.learn.final-exam.attempts.save');
                Route::post('/final-exam/attempts/current/submit', [CourseFinalExamController::class, 'submit'])
                    ->middleware(['role:student', 'csrf.api'])->name('api.centers.courses.learn.final-exam.attempts.submit');
                Route::get('/final-exam/attempts/history', [CourseFinalExamController::class, 'history'])
                    ->middleware('role:student')->name('api.centers.courses.learn.final-exam.attempts.history');

                Route::get('/modules/{module}/assessment', [ModuleAssessmentAttemptController::class, 'show'])
                    ->name('api.centers.courses.learn.module-assessment.show');
                Route::get('/modules/{module}/assessment/attempts/current', [ModuleAssessmentAttemptController::class, 'current'])
                    ->name('api.centers.courses.learn.module-assessment.attempts.current');
                Route::post('/modules/{module}/assessment/attempts', [ModuleAssessmentAttemptController::class, 'start'])
                    ->middleware('csrf.api')
                    ->name('api.centers.courses.learn.module-assessment.attempts.start');
                Route::patch('/modules/{module}/assessment/attempts/current', [ModuleAssessmentAttemptController::class, 'save'])
                    ->middleware('csrf.api')
                    ->name('api.centers.courses.learn.module-assessment.attempts.save');
                Route::post('/modules/{module}/assessment/attempts/current/submit', [ModuleAssessmentAttemptController::class, 'submit'])
                    ->middleware('csrf.api')
                    ->name('api.centers.courses.learn.module-assessment.attempts.submit');
                Route::get('/modules/{module}/assessment/attempts/history', [ModuleAssessmentAttemptController::class, 'history'])
                    ->name('api.centers.courses.learn.module-assessment.attempts.history');

                // Retrieve one authorized lesson.
                Route::get('/lessons/{lesson}', [
                    LearningLessonController::class,
                    'show',
                ])->name('api.centers.courses.learn.lessons.show');

                // Retrieve protected asset preview access.
                Route::get('/lessons/{lesson}/assets/{asset}/access', [
                    LessonAssetAccessController::class,
                    'show',
                ])
                    ->middleware('throttle:30,1')
                    ->name('api.centers.courses.learn.lessons.assets.access');

                // Download authorized assets.
                Route::get('/lessons/{lesson}/assets/{asset}/download', [
                    LessonAssetAccessController::class,
                    'download',
                ])
                    ->middleware('throttle:30,1')
                    ->name('api.centers.courses.learn.lessons.assets.download');
            });

            // Student-only progress updates.
            Route::patch('/lessons/{lesson}/progress', [
                LearningLessonController::class,
                'updateProgress',
            ])
                ->middleware([
                    'role:student',
                    'enrollment',
                    'csrf.api',
                ])
                ->name('api.centers.courses.learn.lessons.progress.update');

            Route::post('/lessons/{lesson}/steps/{step}/complete', [
                LearningLessonController::class,
                'completeStep',
            ])
                ->middleware(['role:student', 'enrollment', 'csrf.api'])
                ->whereNumber('step')
                ->name('api.centers.courses.learn.lessons.steps.complete');

            Route::post('/lessons/{lesson}/steps/{step}/video-heartbeats', [
                LearningLessonController::class,
                'videoHeartbeat',
            ])
                ->middleware(['role:student', 'enrollment', 'csrf.api', 'throttle:60,1'])
                ->whereNumber('step')
                ->name('api.centers.courses.learn.lessons.steps.video-heartbeats');


            // Student exercise assessment lifecycle.
            Route::prefix('lessons/{lesson}/exercises/{exercise}/attempts')
                ->middleware([
                    'role:student',
                    'enrollment',
                ])
                ->group(function () {
                    Route::get('/current', [ExerciseAttemptController::class, 'current'])
                        ->name('api.centers.courses.learn.lessons.exercises.attempts.current');

                    Route::post('/', [ExerciseAttemptController::class, 'start'])
                        ->middleware('csrf.api')
                        ->name('api.centers.courses.learn.lessons.exercises.attempts.start');

                    Route::patch('/current', [ExerciseAttemptController::class, 'save'])
                        ->middleware('csrf.api')
                        ->name('api.centers.courses.learn.lessons.exercises.attempts.save');

                    Route::post('/current/submit', [ExerciseAttemptController::class, 'submit'])
                        ->middleware('csrf.api')
                        ->name('api.centers.courses.learn.lessons.exercises.attempts.submit');

                    Route::post('/{attempt}/submit', [ExerciseAttemptController::class, 'submitAttempt'])
                        ->middleware('csrf.api')
                        ->whereNumber('attempt')
                        ->name('api.centers.courses.learn.lessons.exercises.attempts.submit-specific');

                    Route::get('/history', [ExerciseAttemptController::class, 'history'])
                        ->name('api.centers.courses.learn.lessons.exercises.attempts.history');
                });
        });

        Route::get('/certificates/{certificate}/download', [CourseFinalExamController::class, 'downloadCertificate'])
            ->middleware(['role:student,center_admin', 'throttle:30,1'])
            ->whereNumber('certificate')->name('api.centers.certificates.download');
        // Backward-compatible route used by the existing authentication test.
        Route::get('/player', function (Request $request) {
            return response()->json([
                'message' => 'Course player access granted.',
            ]);
        })
            ->middleware([
                'role:student',
                'enrollment',
            ])
            ->name('api.centers.courses.learn.player');
    });

/*
|--------------------------------------------------------------------------
| Platform Super Admin area
|--------------------------------------------------------------------------
*/

Route::prefix('platform-admin')
    ->middleware(['auth.jwt', 'verified.api', 'platform.admin'])
    ->group(function () {
        Route::get('/stats', function () {
            return response()->json([
                'message' => 'Platform admin access granted.',
            ]);
        })->name('api.platform-admin.stats');

        Route::get('/users', [PlatformUserController::class, 'index'])
            ->name('api.platform.users.index');

        Route::put('/users/{user}/super-admin', [
            PlatformUserController::class,
            'toggleSuperAdmin',
        ])
            ->middleware('csrf.api')
            ->name('api.platform.users.super-admin');

        Route::put('/users/{user}/status', [
            PlatformUserController::class,
            'updateStatus',
        ])
            ->middleware('csrf.api')
            ->name('api.platform.users.status');

        Route::post('/users/{user}/centers', [
            PlatformUserController::class,
            'assignCenter',
        ])
            ->middleware('csrf.api')
            ->name('api.platform.users.assign-center');

        // Global institute directory for Super Admin.
        Route::get('/centers', [
            PlatformCenterController::class,
            'index',
        ])->name('api.platform.centers.index');

        // All course states inside one selected institute.
        Route::get('/centers/{center:slug}/courses', [
            PlatformCenterController::class,
            'courses',
        ])->name('api.platform.centers.courses.index');

        Route::get('/centers/{center:slug}/courses/{courseSlug}', [
            PlatformCourseController::class,
            'show',
        ])
            ->where('courseSlug', '[^/]+')
            ->name('api.platform.centers.courses.show');

        Route::put('/centers/{center:slug}/courses/{courseSlug}', [
            PlatformCourseController::class,
            'update',
        ])
            ->where('courseSlug', '[^/]+')
            ->middleware('csrf.api')
            ->name('api.platform.centers.courses.update');

        Route::get('/centers/{center:slug}/courses/{course}/final-exam', [CourseFinalExamController::class, 'adminShow'])
            ->name('api.platform.centers.courses.final-exam.show');
        Route::get('/centers/{center:slug}/courses/{course}/certificate-settings', [CourseFinalExamController::class, 'certificateSettings'])
            ->name('api.platform.centers.courses.certificate-settings.show');
        Route::put('/centers/{center:slug}/courses/{course}/final-exam', [CourseFinalExamController::class, 'save'])
            ->middleware('csrf.api')->name('api.platform.centers.courses.final-exam.save');
        Route::patch('/centers/{center:slug}/courses/{course}/final-exam/availability', [CourseFinalExamController::class, 'setAvailability'])
            ->middleware('csrf.api')->name('api.platform.centers.courses.final-exam.availability');
        Route::post('/centers/{center:slug}/courses/{course}/final-exam/publish', [CourseFinalExamController::class, 'publish'])
            ->middleware('csrf.api')->name('api.platform.centers.courses.final-exam.publish');
        Route::post('/centers/{center:slug}/courses/{course}/final-exam/unpublish', [CourseFinalExamController::class, 'unpublish'])
            ->middleware('csrf.api')->name('api.platform.centers.courses.final-exam.unpublish');
        Route::put('/centers/{center:slug}/courses/{course}/certificate-settings', [CourseFinalExamController::class, 'saveCertificateSettings'])
            ->middleware('csrf.api')->name('api.platform.centers.courses.certificate-settings.save');
        Route::get('/centers/{center:slug}/courses/{course}/certificates', [CourseFinalExamController::class, 'certificates'])
            ->name('api.platform.centers.courses.certificates.index');
        Route::patch('/centers/{center:slug}/courses/{course}/certificates/{certificate}/revoke', [CourseFinalExamController::class, 'revokeCertificate'])
            ->middleware('csrf.api')->whereNumber('certificate')->name('api.platform.centers.courses.certificates.revoke');
    });
