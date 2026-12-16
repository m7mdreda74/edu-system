<?php

use App\Application\Learning\Services\AcademicAlertService;
use App\Application\Learning\Services\LiveSessionReminderService;
use App\Application\Learning\Services\MissedLiveSessionService;
use App\Application\Subscription\Services\SubscriptionRenewalReminderService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command(
    'subscriptions:send-renewal-reminders',
    function (SubscriptionRenewalReminderService $reminders): void {
        $count = $reminders->sendDueReminders();

        $this->info("Sent {$count} subscription renewal reminder(s).");
    },
)->purpose('Notify students and parents before the final class in a subscription period');

Artisan::command(
    'sessions:send-reminders',
    function (LiveSessionReminderService $reminders): void {
        $count = $reminders->sendDueReminders() + $reminders->sendThirtyMinuteReminders();

        $this->info("Sent {$count} live session reminder(s).");
    },
)->purpose('Notify students, teachers, and parents before scheduled classes');

Artisan::command(
    'academic-alerts:send',
    function (AcademicAlertService $alerts): void {
        $stats = $alerts->send();

        $this->table(
            ['Metric', 'Count'],
            collect($stats)->map(fn (int $value, string $metric): array => [$metric, $value])->values()->all(),
        );
    },
)->purpose('Send deduplicated in-app academic alerts to students and verified parents');

Artisan::command(
    'sessions:cancel-overdue',
    function (MissedLiveSessionService $service): void {
        $count = $service->cancelOverdueSessions();

        $this->info("Cancelled {$count} overdue unstarted live session(s) and logged absence apologies.");
    },
)->purpose('Cancel overdue unstarted live sessions and record pending unexcused absence apologies');

// audit:production-readiness, audit:payment-reconciliation,
// audit:prune-old-logs and sessions:prune-expired live in
// app/Console/Commands (auto-discovered by Laravel 12) so they are
// unit-testable; signatures are unchanged (FINAL_REPORT section 3, M15).
//
// NOTE (H1): the Laravel scheduler does not run on Vercel. Production
// cadence comes from the secret-guarded HTTP cron endpoints in
// routes/web.php + the "crons" block in vercel.json (live-session
// reminders every 15 minutes so the 30-minute reminder can fire).
// The two prune commands have no HTTP endpoint yet: they only run where
// `php artisan schedule:run` is driven externally. Coordinator TODO:
// expose them via a secret-guarded /api/cron/prune endpoint (routes/web.php
// + a daily vercel.json cron), or fold them into an existing daily cron
// controller. Do not enable both Vercel crons and a scheduler for the
// reminder commands, or reminders would be sent twice.
Schedule::command('audit:prune-old-logs')->weekly();
Schedule::command('sessions:prune-expired')->daily();
