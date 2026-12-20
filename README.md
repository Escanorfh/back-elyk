# AALYK Backend (Laravel 12)

REST API (`/api/v1`), clinical scoring engine, payment verification, calendar/reminder scheduler, and real-time WebSocket broadcaster for the **AALYK** group therapy platform.

For the full project overview and Flutter frontend docs, see [../README.md](../README.md).

## Core Modules

- **Auth & Roles:** Laravel Sanctum token authentication (`CheckRole` for `admin` doctor/owner vs `patient`, plus `CheckSlidingTokenExpiry`).
- **Intake & Scoring:** `IntakeController`, `ExamBuilderController`, `Patient\ExamController`, `AttemptController`, and `ExamScoringService` (`Exam → Subscale → SeverityBand → Disorder`).
- **Therapy Paths & Assignments:** `TreatmentPlanController`, `PatientPathController` (`releaseNext`, `scheduleLive`), `PathStepController` (`reopen`), `AssignmentController`, `FeedbackController`, and `MediaStreamController` (`/api/v1/media-file` with CORS + `Range` support).
- **Payments & Gate 2 Approval:** `PaymentController`, `LiveSessionController::confirmPayment` (manual reference-key verification + auto-approval), `SessionApprovalController` (approval queue / reject / refund), `FawryPaymentService`, `InstaPayService`, and `VerifyWebhookSignature`.
- **Live Group Rooms:** `LiveSessionController`, `LiveRaiseHandController`, `LiveChatController`, `LiveKitService`, and `LiveKitWebhookVerifier`.
- **Calendar, Tasks & Reminders:** `Calendar\*` controllers and 14 domain services for availability/conflict detection, personal events/tasks, local reminder sync, and `SchedulerController` (`/api/v1/scheduler/reminders`).
- **Real-Time & Push:** Laravel Reverb channels (`routes/channels.php`), 9 broadcast events (`app/Events/`), 20 notifications (`app/Notifications/`), and `FcmService`.

## Quick Local Run

```powershell
composer install
Copy-Item .env.example .env
New-Item -ItemType File -Path database\database.sqlite -Force
php artisan key:generate
php artisan migrate --seed --force
php artisan serve --host=127.0.0.1 --port=8000
```

Default seeded accounts (`Database\Seeders\UserSeeder`):
- **Admin (Doctor/Owner):** `admin@test.com` / `password`
- **Patient:** `patient@test.com` / `password`

## Tests & Key Commands

```powershell
php artisan test
php artisan intake:remind-stalled
php artisan auth:purge-stale-tokens
```
