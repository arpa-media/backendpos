<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('report-sale-scope-cache:prune')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('report-sale-business-dates:sync-recent --days=45')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('report-sale-scopes:warm-common --days=30 --per-outlet=1')
    ->hourly()
    ->withoutOverlapping();

// ERP POS Console I03: Daily/Hourly/Monthly reporting schedules are registered
// only once via ReportingScheduleRegistry in bootstrap/app.php.

// HR ITERATION 10: expire announcements and purge private attachment binaries.
Schedule::command('hr:announcement-expiry-sweep --limit=200')
    ->everyTenMinutes()
    ->withoutOverlapping();

// HR ITERATION 11: effective-dated Contract/SK lifecycle and expiry reminders.
Schedule::command('hr:contract-lifecycle-sweep --limit=300')
    ->dailyAt('00:10')
    ->withoutOverlapping();

// ERP FINANCE V7 I01: submitted Stock Request fallback approval on the next business day at 06:00 WIB.
Schedule::command('warehouse:stock-request-auto-approve')
    ->dailyAt('06:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

// F12-D: Outlet Shopping legacy PO/GR Finance auto-post is DISABLED.
// Keep its outbox/history for audit; native V11 F11 accrual uses GP DRAFT only.
// Do not schedule the legacy command until a separate finance cutover is certified.

// ERP-FZ06:SAFE-SCHEDULE — disabled until explicit UAT cutover flag is true.
if (config('finance_fz06.enabled', false) === true) {
    Schedule::command('erp:fz06-lifecycle --scan --apply --limit=20')
        ->everyFiveMinutes()
        ->withoutOverlapping();
}
