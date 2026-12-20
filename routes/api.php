<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Admin\DisorderController;
use App\Http\Controllers\Admin\ExamBuilderController;
use App\Http\Controllers\Patient\ExamController as PatientExamController;
use App\Http\Controllers\Patient\AttemptController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// بثّ ملفات الوسائط مع ترويسات CORS ودعم Range.
// السبب: /storage/* يُقدَّم كملفات ثابتة بدون Access-Control-Allow-Origin،
// فيفشل تشغيل الصوت في المتصفح لأن Web Audio يطلب المصدر بـ crossOrigin=anonymous.
Route::get("/media-file/{path}", [\App\Http\Controllers\MediaStreamController::class, "show"])
    ->where("path", ".*");

Route::options("/media-file/{path}", function () {
    return response("", 204, [
        "Access-Control-Allow-Origin" => "*",
        "Access-Control-Allow-Methods" => "GET, HEAD, OPTIONS",
        "Access-Control-Allow-Headers" => "Range, Content-Type, Authorization, X-Requested-With",
        "Access-Control-Max-Age" => "86400",
    ]);
})->where("path", ".*");

// alias بلا /v1 للنسخ القديمة من التطبيق التي تبني الرابط هكذا
Route::get("/media-file", [\App\Http\Controllers\MediaStreamController::class, "show"]);
Route::options("/media-file", function () {
    return response("", 204, [
        "Access-Control-Allow-Origin" => "*",
        "Access-Control-Allow-Methods" => "GET, HEAD, OPTIONS",
        "Access-Control-Allow-Headers" => "Range, Content-Type, Authorization, X-Requested-With",
        "Access-Control-Max-Age" => "86400",
    ]);
});

Route::prefix('v1')->group(function () {

    // ─── Auth (public) ───
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);

    // ─── Webhooks ───
    Route::post("/webhooks/livekit", [\App\Http\Controllers\LiveKitWebhookController::class, "handle"]);
    Route::post("/webhooks/fawry", [\App\Http\Controllers\Webhooks\FawryWebhookController::class, "handle"])
        ->middleware("webhook.signature:fawry");
    Route::post("/webhooks/instapay", [\App\Http\Controllers\Webhooks\InstaPayWebhookController::class, "handle"])
        ->middleware("webhook.signature:instapay");

    // ─── Scheduler ───
    // بديل cron على Wasmer: نداء خارجي واحد لكل دقيقة، محمي بمفتاح خاص لا بمستخدم.
    // GET مقبول لأن خطط cron المجانية ترسل GET فقط؛ الترويسة هي الباب في الحالتين.
    Route::match(['get', 'post'], '/scheduler/reminders', [\App\Http\Controllers\SchedulerController::class, 'dispatch'])
        ->middleware('scheduler.token');

    // ─── App Info (public) ───
    Route::get('/app/about', [\App\Http\Controllers\ProfileController::class, 'about']);
    Route::get('/app/privacy', [\App\Http\Controllers\ProfileController::class, 'privacy']);
    Route::get('/app/terms', [\App\Http\Controllers\ProfileController::class, 'terms']);

    // نفس بثّ الوسائط أعلاه لكن بمسار بلا نقاط: Wasmer Edge يخدم أي طلب آخر
    // مقطعُه يحتوي نقطة كملف ثابت ولا يمرّره إلى PHP.
    Route::get('/media-file', [\App\Http\Controllers\MediaStreamController::class, 'show']);
    Route::options('/media-file', function () {
        return response("", 204, [
            "Access-Control-Allow-Origin" => "*",
            "Access-Control-Allow-Methods" => "GET, HEAD, OPTIONS",
            "Access-Control-Allow-Headers" => "Range, Content-Type, Authorization, X-Requested-With",
            "Access-Control-Max-Age" => "86400",
        ]);
    });

    // ─── Protected Routes ───
    Route::middleware(['auth:sanctum'])->group(function () {

        // Reverb private-channel auth (Echo → /api/v1/broadcasting/auth).
        \Illuminate\Support\Facades\Broadcast::routes();

        // Auth
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);

        // Profile
        Route::get('/user', [\App\Http\Controllers\ProfileController::class, 'show']);
        Route::put('/user', [\App\Http\Controllers\ProfileController::class, 'update']);
        Route::delete('/user', [\App\Http\Controllers\ProfileController::class, 'destroy']);
        Route::post('/user/avatar', [\App\Http\Controllers\ProfileController::class, 'updateAvatar']);
        Route::post('/user/background', [\App\Http\Controllers\ProfileController::class, 'updateBackground']);
        Route::put('/user/password', [\App\Http\Controllers\ProfileController::class, 'updatePassword']);

        // Profile Settings
        Route::get('/user/settings/notifications', [\App\Http\Controllers\ProfileController::class, 'getNotificationSettings']);
        Route::put('/user/settings/notifications', [\App\Http\Controllers\ProfileController::class, 'updateNotificationSettings']);
        Route::get('/user/settings/language', [\App\Http\Controllers\ProfileController::class, 'getLanguage']);
        Route::put('/user/settings/language', [\App\Http\Controllers\ProfileController::class, 'updateLanguage']);
        Route::get('/user/settings/theme', [\App\Http\Controllers\ProfileController::class, 'getTheme']);
        Route::put('/user/settings/theme', [\App\Http\Controllers\ProfileController::class, 'updateTheme']);

        // Rate App
        Route::post('/app/rate', [\App\Http\Controllers\ProfileController::class, 'rate']);

        // App Updates (authenticated + rate-limited)
        Route::get('/app/update', [\App\Http\Controllers\AppUpdateController::class, 'show'])
            ->middleware('throttle:30,1');

        // Chat & Notifications
        Route::get("/notifications", [\App\Http\Controllers\NotificationController::class, "index"]);
        Route::post("/notifications/{id}/read", [\App\Http\Controllers\NotificationController::class, "read"]);
        Route::post("/notifications/read-all", [\App\Http\Controllers\NotificationController::class, "readAll"]);

        Route::post("/fcm-tokens", [\App\Http\Controllers\FcmTokenController::class, "store"]);
        Route::delete("/fcm-tokens", [\App\Http\Controllers\FcmTokenController::class, "destroy"]);

        Route::get("/chat/threads", [\App\Http\Controllers\ChatController::class, "threads"]);
        Route::get("/chat/threads/{thread}/messages", [\App\Http\Controllers\ChatController::class, "messages"]);
        Route::post("/chat/messages", [\App\Http\Controllers\ChatController::class, "sendMessage"]);
        Route::post("/chat/threads/{thread}/read", [\App\Http\Controllers\ChatController::class, "read"]);

        // Treatment Path — Admin
        Route::apiResource("disorders.media-items", \App\Http\Controllers\MediaItemController::class)->shallow();

        Route::get("/patients/{patient}/paths", [\App\Http\Controllers\PatientPathController::class, "indexAdmin"]);
        Route::get("/patient-paths/{path}", [\App\Http\Controllers\PatientPathController::class, "showAdmin"]);
        Route::post("/patients/{patient}/paths/{disorder}/steps", [\App\Http\Controllers\PathStepController::class, "store"]);
        Route::put("/path-steps/{step}", [\App\Http\Controllers\PathStepController::class, "update"]);
        Route::delete("/path-steps/{step}", [\App\Http\Controllers\PathStepController::class, "destroy"]);
        Route::put("/patient-paths/{path}/reorder", [\App\Http\Controllers\PatientPathController::class, "reorder"]);
        Route::post("/patient-paths/{path}/release-next", [\App\Http\Controllers\PatientPathController::class, "releaseNext"]);
        Route::post("/patient-paths/{path}/schedule-live", [\App\Http\Controllers\PatientPathController::class, "scheduleLive"]);
        Route::post("/path-steps/{step}/reopen", [\App\Http\Controllers\PathStepController::class, "reopen"]);

        Route::get("/path-steps/{step}/assignment", [\App\Http\Controllers\AssignmentController::class, "showAdmin"]);
        Route::post("/assignments/{assignment}/feedback", [\App\Http\Controllers\FeedbackController::class, "store"]);
        Route::put("/assignment-feedback/{feedback}", [\App\Http\Controllers\FeedbackController::class, "update"]);

        // Admin Routes
        Route::middleware('role:admin')->group(function () {
            Route::apiResource('disorders', DisorderController::class);
            Route::apiResource('exams', ExamBuilderController::class);
            Route::get('/exams/{exam}/full', [ExamBuilderController::class, 'full']);

            // Treatment Plans
            Route::get('/disorders/{disorder}/plans', [\App\Http\Controllers\Admin\TreatmentPlanController::class, 'index']);
            Route::post('/disorders/{disorder}/plans', [\App\Http\Controllers\Admin\TreatmentPlanController::class, 'store']);
            Route::get('/plans/{plan}', [\App\Http\Controllers\Admin\TreatmentPlanController::class, 'show']);
            Route::put('/plans/{plan}', [\App\Http\Controllers\Admin\TreatmentPlanController::class, 'update']);
            Route::delete('/plans/{plan}', [\App\Http\Controllers\Admin\TreatmentPlanController::class, 'destroy']);
            Route::post('/disorders/{disorder}/assign', [\App\Http\Controllers\Admin\TreatmentPlanController::class, 'assign']);

            Route::get('/admin/patients', [\App\Http\Controllers\Admin\AdminDashboardController::class, 'patientsIndex']);
            Route::get('/admin/patients/{patient}/attempts', [\App\Http\Controllers\Admin\AdminDashboardController::class, 'patientAttempts']);
            Route::post('/admin/patients/{patient}/exams/{exam}/allow-retake', [\App\Http\Controllers\Admin\AdminDashboardController::class, 'allowRetake']);
            Route::get('/admin/stats', [\App\Http\Controllers\Admin\AdminDashboardController::class, 'stats']);

            // Session Pricing
            Route::get('/admin/pricing', [\App\Http\Controllers\Admin\PricingController::class, 'index']);
            Route::put('/admin/pricing', [\App\Http\Controllers\Admin\PricingController::class, 'update']);
            Route::put('/admin/live-sessions/{session}/pricing', [\App\Http\Controllers\Admin\PricingController::class, 'updateSession']);

            // Session Approvals (Gate 2)
            Route::get('/admin/sessions/approval-queue', [\App\Http\Controllers\Admin\SessionApprovalController::class, 'queue']);
            Route::post('/admin/sessions/{session}/patients/{patient}/approve', [\App\Http\Controllers\Admin\SessionApprovalController::class, 'approve']);
            Route::post('/admin/sessions/{session}/patients/{patient}/reject', [\App\Http\Controllers\Admin\SessionApprovalController::class, 'reject']);

            // Calendar — Admin: قراءة مجمَّعة، أدوات اختيار الوقت، وإسناد عناصر للمريض
            Route::get('/admin/calendar', [\App\Http\Controllers\Calendar\Admin\AdminCalendarController::class, 'index']);
            Route::get('/admin/calendar/availability', [\App\Http\Controllers\Calendar\Admin\AdminScheduleController::class, 'availability']);
            Route::get('/admin/calendar/conflicts', [\App\Http\Controllers\Calendar\Admin\AdminScheduleController::class, 'conflicts']);

            Route::post('/admin/patients/{patient}/events', [\App\Http\Controllers\Calendar\Admin\AdminCalendarItemController::class, 'storeEvent']);
            Route::put('/admin/calendar-events/{event}', [\App\Http\Controllers\Calendar\Admin\AdminCalendarItemController::class, 'updateEvent']);
            Route::delete('/admin/calendar-events/{event}', [\App\Http\Controllers\Calendar\Admin\AdminCalendarItemController::class, 'destroyEvent']);

            Route::post('/admin/patients/{patient}/tasks', [\App\Http\Controllers\Calendar\Admin\AdminCalendarItemController::class, 'storeTask']);
            Route::put('/admin/personal-tasks/{task}', [\App\Http\Controllers\Calendar\Admin\AdminCalendarItemController::class, 'updateTask']);
            Route::delete('/admin/personal-tasks/{task}', [\App\Http\Controllers\Calendar\Admin\AdminCalendarItemController::class, 'destroyTask']);

            Route::put('/admin/path-steps/{step}/schedule', [\App\Http\Controllers\PathStepController::class, 'scheduleDate']);
            Route::delete('/admin/path-steps/{step}/schedule', [\App\Http\Controllers\PathStepController::class, 'clearSchedule']);

            // صحة المُشغِّل: lag والتراكم والإيجارات الميتة وحالة التقليم — أرقام فقط، بلا محتوى.
            Route::get('/admin/reminders/health', \App\Http\Controllers\Calendar\Admin\AdminReminderHealthController::class);
        });

        // Treatment Path — Patient
        Route::get("/me/paths", [\App\Http\Controllers\PatientPathController::class, "myPaths"]);
        Route::get("/me/paths/{path}", [\App\Http\Controllers\PatientPathController::class, "myPathDetail"]);
        Route::get("/me/paths/{path}/current-step", [\App\Http\Controllers\PatientPathController::class, "myCurrentStep"]);
        Route::post("/me/paths/{path}/mark-voice-completed", [\App\Http\Controllers\PatientPathController::class, "markVoiceCompleted"]);
        Route::post("/me/paths/{path}/submit-step", [\App\Http\Controllers\PatientPathController::class, "submitStep"]);
        Route::post("/path-steps/{step}/assignment", [\App\Http\Controllers\AssignmentController::class, "submit"]);
        Route::get("/assignments/{assignment}/feedback", [\App\Http\Controllers\FeedbackController::class, "indexPatient"]);

        // Calendar — Patient (تقويم المريض وأحداثه ومهامه الشخصية)
        Route::middleware('role:patient')->group(function () {
            Route::get('/me/calendar', [\App\Http\Controllers\Calendar\MyCalendarController::class, 'index']);

            Route::get('/me/events', [\App\Http\Controllers\Calendar\MyEventController::class, 'index']);
            Route::post('/me/events', [\App\Http\Controllers\Calendar\MyEventController::class, 'store']);
            Route::get('/me/events/{event}', [\App\Http\Controllers\Calendar\MyEventController::class, 'show']);
            Route::put('/me/events/{event}', [\App\Http\Controllers\Calendar\MyEventController::class, 'update']);
            Route::delete('/me/events/{event}', [\App\Http\Controllers\Calendar\MyEventController::class, 'destroy']);

            Route::get('/me/tasks', [\App\Http\Controllers\Calendar\MyTaskController::class, 'index']);
            Route::post('/me/tasks', [\App\Http\Controllers\Calendar\MyTaskController::class, 'store']);
            Route::get('/me/tasks/{task}', [\App\Http\Controllers\Calendar\MyTaskController::class, 'show']);
            Route::put('/me/tasks/{task}', [\App\Http\Controllers\Calendar\MyTaskController::class, 'update']);
            Route::delete('/me/tasks/{task}', [\App\Http\Controllers\Calendar\MyTaskController::class, 'destroy']);
            Route::post('/me/tasks/{task}/complete', [\App\Http\Controllers\Calendar\MyTaskController::class, 'complete']);
            Route::post('/me/tasks/{task}/reopen', [\App\Http\Controllers\Calendar\MyTaskController::class, 'reopen']);
        });

        // Calendar — مزامنة الإشعارات المحلية: نافذة reminders ليجدولها الجهاز، وإقرار بما خُطِّط.
        // خارج role:patient عمدًا: المعالج طرف في جلساته وله تذكيراتها أيضًا.
        Route::get('/me/reminders', [\App\Http\Controllers\Calendar\MyReminderController::class, 'index']);
        Route::post('/me/reminders/{reminder}/ack', [\App\Http\Controllers\Calendar\MyReminderController::class, 'ack']);

        // Patient Routes
        Route::middleware('role:patient')->group(function () {
            Route::post('/intake/start', [\App\Http\Controllers\Patient\IntakeController::class, 'start']);
            Route::get('/intake/status', [\App\Http\Controllers\Patient\IntakeController::class, 'status']);
            Route::get('/patient/exams', [PatientExamController::class, 'index']);
            Route::get('/patient/exams/{exam}/take', [PatientExamController::class, 'take']);
            Route::post('/patient/exams/{exam}/attempts', [AttemptController::class, 'store']);
            Route::put('/patient/attempts/{attempt}/answers/{question}', [AttemptController::class, 'updateAnswer']);
            Route::post('/patient/attempts/{attempt}/submit', [AttemptController::class, 'submit']);
            Route::get('/patient/attempts/{attempt}/result', [AttemptController::class, 'result']);
            Route::get('/patient/me/attempts', [AttemptController::class, 'history']);
        });

        // Live Sessions
        Route::get("/live-sessions", [\App\Http\Controllers\LiveSessionController::class, "index"]);
        Route::post("/live-sessions", [\App\Http\Controllers\LiveSessionController::class, "store"]);
        Route::delete("/live-sessions/{session}", [\App\Http\Controllers\LiveSessionController::class, "destroy"]);
        Route::post("/live-sessions/{session}/start", [\App\Http\Controllers\LiveSessionController::class, "start"]);
        Route::post("/live-sessions/{session}/end", [\App\Http\Controllers\LiveSessionController::class, "end"]);
        // انتقالات حالة التقويم — كلها عبر SessionScheduleService وبوّابته_one_source_of_truth.
        Route::put("/live-sessions/{session}", [\App\Http\Controllers\LiveSessionController::class, "update"]);
        Route::post("/live-sessions/{session}/confirm", [\App\Http\Controllers\LiveSessionController::class, "confirm"]);
        Route::post("/live-sessions/{session}/cancel", [\App\Http\Controllers\LiveSessionController::class, "cancel"]);
        Route::post("/live-sessions/{session}/reschedule", [\App\Http\Controllers\LiveSessionController::class, "reschedule"]);
        Route::post("/live-sessions/{session}/mark-missed", [\App\Http\Controllers\LiveSessionController::class, "markMissed"]);
        Route::post("/live-sessions/{session}/join-token", [\App\Http\Controllers\LiveSessionController::class, "joinToken"]);
        Route::get("/live-sessions/{session}/participants", [\App\Http\Controllers\LiveSessionController::class, "participants"]);
        Route::post("/live-sessions/{session}/participants/{participant}/audio", [\App\Http\Controllers\LiveSessionController::class, "setAudio"]);
        Route::post("/live-sessions/{session}/participants/{participant}/camera", [\App\Http\Controllers\LiveSessionController::class, "setCamera"]);
        Route::put("/live-sessions/{session}/media-settings", [\App\Http\Controllers\LiveSessionController::class, "updateMediaSettings"]);
        Route::post("/live-sessions/{session}/participants/{participant}/chat-ban", [\App\Http\Controllers\LiveSessionController::class, "banChat"]);

        Route::post("/live-sessions/{session}/screen-share/request", [\App\Http\Controllers\LiveScreenShareController::class, "requestShare"]);
        Route::get("/live-sessions/{session}/screen-share-queue", [\App\Http\Controllers\LiveScreenShareController::class, "queue"]);
        Route::post("/screen-share-requests/{shareRequest}/approve", [\App\Http\Controllers\LiveScreenShareController::class, "approve"]);
        Route::post("/screen-share-requests/{shareRequest}/deny", [\App\Http\Controllers\LiveScreenShareController::class, "deny"]);
        Route::post("/live-sessions/{session}/participants/{participant}/screen-share/stop", [\App\Http\Controllers\LiveScreenShareController::class, "forceStop"]);
        Route::post("/live-sessions/{session}/screen-share/audit", [\App\Http\Controllers\LiveScreenShareController::class, "audit"]);
        Route::post("/live-sessions/{session}/pay", [\App\Http\Controllers\LiveSessionController::class, "pay"]);
        Route::post("/live-sessions/{session}/payments/{payment}/confirm", [\App\Http\Controllers\LiveSessionController::class, "confirmPayment"]);
        Route::post("/live-sessions/{session}/pay/initiate", [\App\Http\Controllers\PaymentController::class, "initiate"]);
        Route::get("/live-sessions/{session}/pay/status", [\App\Http\Controllers\PaymentController::class, "status"]);

        Route::post("/live-sessions/{session}/raise-hand", [\App\Http\Controllers\LiveRaiseHandController::class, "raiseHand"]);
        Route::get("/live-sessions/{session}/raise-hand-queue", [\App\Http\Controllers\LiveRaiseHandController::class, "queue"]);
        Route::post("/raise-hand-requests/{handRequest}/approve", [\App\Http\Controllers\LiveRaiseHandController::class, "approve"]);
        Route::post("/raise-hand-requests/{handRequest}/deny", [\App\Http\Controllers\LiveRaiseHandController::class, "deny"]);
        Route::post("/live-sessions/{session}/participants/{participant}/mute", [\App\Http\Controllers\LiveRaiseHandController::class, "mute"]);

        Route::post("/live-sessions/{session}/chat", [\App\Http\Controllers\LiveChatController::class, "send"]);
        Route::get("/live-sessions/{session}/chat", [\App\Http\Controllers\LiveChatController::class, "index"]);
        Route::post("/live-sessions/{session}/chat/{message}/pin", [\App\Http\Controllers\LiveChatController::class, "togglePin"]);
        Route::delete("/live-sessions/{session}/chat/{message}", [\App\Http\Controllers\LiveChatController::class, "destroy"]);

        // Dev Only
        if (app()->environment('local', 'development', 'testing')) {
            Route::post('/dev/trigger-intake-reminders', function () {
                \Illuminate\Support\Facades\Artisan::call('intake:remind-stalled');
                return response()->json(['message' => \Illuminate\Support\Facades\Artisan::output()]);
            });
        }
    });
});
